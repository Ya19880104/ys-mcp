<?php
/**
 * core：任何區塊的區塊層級編輯（v0.2）
 *
 * 讀：區塊樹（路徑 0.2.1、名稱、屬性（{} 保留）、自己的 HTML、文字預覽、content_hash）。
 * 寫：依路徑改屬性或內部 HTML、整塊替換、插入、移動、複製、刪除、插入 pattern。
 *
 * 做法（設計稿 §2.4）：
 * - 位置式替換（YSGsBlockText，WordPress 區塊解析器同一條正則）：只動目標區塊那一段文字，其他字元一個都不動；
 *   改屬性用 YSGsBlockText::replace_attrs（原本是 {} 的照原型別寫回）；新寫的物件型屬性依區塊 schema 把 [] 換回 {}。
 * - 寫入前用 WP_Block_Type_Registry 的屬性 schema 驗證型別（rich-text 當 string）：型別不對拒收；
 *   取自 HTML 的屬性（source）寫在註解不會生效→警告；沒註冊的區塊、沒宣告的屬性→警告不擋。
 *   parent／ancestor／allowed_blocks 限制不符拒收。
 * - markup 裡有 greenshift-blocks/* 時跑 GreenShift 的 YSGsMarkupValidator（拒收 inline style、script、事件屬性），
 *   錯誤訊息提示改用 greenshift 工具包。複製 GreenShift 區塊不收（id 會重複）。
 * - 0.3.0-beta.8：整篇內容的寫入工具（post-create／post-update、GreenShift 頁面、媒體說明、商品描述、rest-request）
 *   用 check_content() 跑同一段逐區塊檢查（check_nodes）；沒有區塊標記的內容照原行為。
 * - 區塊數 fail-closed：改後總數＝舊總數－舊子樹＋新子樹，對不上就不寫。
 * - 寫入走 YSContentWriter（expected_hash、編輯鎖、寫前修訂版、讀回比對、不符還原）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\I18n\YSI18n;
use YangSheep\MCP\Security\YSCanonicalJson;
use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Tools\GreenShift\YSGsBlockText;
use YangSheep\MCP\Tools\GreenShift\YSGsEnvironment;
use YangSheep\MCP\Tools\GreenShift\YSGsJson;
use YangSheep\MCP\Tools\GreenShift\YSGsMarkupValidator;
use YangSheep\MCP\Tools\GreenShift\YSGsWriteTools;
use YangSheep\MCP\Tools\Modules\YSModuleBlockRules;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSBlockTools {

	/** blocks-get 最多列幾個區塊。 */
	private const MAX_NODES = 400;

	/** 每個區塊自己的 HTML 最多回幾個字（預設）。 */
	private const DEFAULT_HTML_CHARS = 1000;

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$post_id = [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '文章或頁面 ID。',
		];
		$hash    = [
			'type'        => 'string',
			'minLength'   => 32,
			'maxLength'   => 32,
			'description' => 'blocks-get 回傳的 content_hash（樂觀鎖：讀取後被別人改過就拒絕）。',
		];
		$path    = [
			'type'        => 'string',
			'pattern'     => '^[0-9]+(\\.[0-9]+)*$',
			'description' => '區塊路徑（blocks-get 的 path，例 0.2.1）。',
		];
		$where   = [
			'parent_path' => [
				'type'        => 'string',
				'pattern'     => '^([0-9]+(\\.[0-9]+)*)?$',
				'description' => '放進哪個區塊裡（空字串或不給＝最外層）。',
			],
			'index'       => [ 'type' => 'integer', 'minimum' => 0, 'description' => '放在第幾個位置（0 起；不給＝最後）。' ],
			'after_path'  => array_merge( $path, [ 'description' => '放在這個區塊之後（和 parent_path／index 擇一）。' ] ),
		];
		$cat     = 'ys-mcp-core-blocks';
		return [
			'block-types-list'     => [
				'label'        => '列出區塊類型',
				'description'  => '列出這個網站已註冊的區塊（名稱、標題、分類、parent 限制）。給 name 回完整屬性 schema（型別、預設值、哪些取自 HTML）與 supports。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'name'      => [ 'type' => 'string', 'description' => '區塊名稱（例 core/heading），給了就回完整 schema。' ],
						'search'    => [ 'type' => 'string', 'description' => '名稱或標題關鍵字。' ],
						'namespace' => [ 'type' => 'string', 'description' => '只列某個命名空間（例 core、greenshift-blocks）。' ],
						'page'      => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
						'per_page'  => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 100 ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ self::class, 'list_types' ],
				'permission'   => static fn() => YSPermission::cap( 'edit_posts', '讀取區塊類型' ),
			],
			'block-patterns-list'  => [
				'label'        => '列出區塊樣式（pattern）',
				'description'  => '列出已註冊的 pattern（主題與外掛提供）與同步 pattern（可重複使用的區塊，wp_block）。給 name 回 pattern 的完整 markup。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'name'     => [ 'type' => 'string', 'description' => '已註冊 pattern 名稱（給了就回 markup）。' ],
						'search'   => [ 'type' => 'string' ],
						'category' => [ 'type' => 'string', 'description' => 'pattern 分類。' ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ self::class, 'list_patterns' ],
				'permission'   => static fn() => YSPermission::cap( 'edit_posts', '讀取區塊樣式' ),
			],
			'blocks-get'           => [
				'label'        => '讀取區塊樹',
				'description'  => '讀一篇內容的區塊樹：每個區塊的路徑（例 0.2.1）、名稱、屬性、自己的 HTML（不含子區塊）、文字預覽，以及整篇的 content_hash（寫入工具要帶 expected_hash）。給 path 只讀那個區塊與它的子區塊。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'    => $post_id,
						'path'       => $path,
						'html_chars' => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 20000, 'default' => self::DEFAULT_HTML_CHARS, 'description' => '每個區塊的 HTML 最多回幾個字（0＝不回 HTML）。' ],
					],
					'required'             => [ 'post_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'get_blocks' ],
				'permission'   => [ YSPostTools::class, 'can_edit' ],
			],
			'block-update'         => [
				'label'        => '修改一個區塊',
				'description'  => '依路徑修改一個區塊，其他內容一個字元都不動。三種用法擇一：attributes（attrs_mode=merge 只改給的鍵、null＝刪掉該鍵；replace＝整份換掉）、inner_html（只限沒有子區塊的區塊，換掉它自己的 HTML，可以和 attributes 一起給）、markup（整塊換成另一段區塊標記，可含子區塊）。注意：取自 HTML 的屬性（例如段落文字）要改 inner_html，改註解裡的屬性不會生效。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'       => $post_id,
						'expected_hash' => $hash,
						'path'          => $path,
						'attributes'    => [ 'type' => 'object', 'additionalProperties' => true, 'description' => '要寫的屬性。' ],
						'attrs_mode'    => [ 'type' => 'string', 'enum' => [ 'merge', 'replace' ], 'default' => 'merge' ],
						'inner_html'    => [ 'type' => 'string', 'description' => '新的內部 HTML（不含區塊註解）。' ],
						'markup'        => [ 'type' => 'string', 'description' => '整塊替換的區塊標記（最外層剛好一個區塊）。' ],
					],
					'required'             => [ 'post_id', 'expected_hash', 'path' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'update' ],
				'permission'   => [ YSPostTools::class, 'can_edit' ],
				'validate'     => [ self::class, 'validate_update' ],
			],
			'block-insert'         => [
				'label'        => '插入區塊',
				'description'  => '把一段區塊標記（可多個區塊）插到指定位置：parent_path＋index（不給 index＝最後），或 after_path（放在某個區塊之後）。區塊的 parent／ancestor 限制不符會拒收。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'category'     => $cat,
				'idempotent'   => false,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => array_merge(
						[
							'post_id'       => $post_id,
							'expected_hash' => $hash,
							'markup'        => [ 'type' => 'string', 'minLength' => 1, 'description' => '區塊標記（<!-- wp:… -->）。' ],
						],
						$where
					),
					'required'             => [ 'post_id', 'expected_hash', 'markup' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'insert' ],
				'permission'   => [ YSPostTools::class, 'can_edit' ],
				'validate'     => [ self::class, 'validate_insert' ],
			],
			'block-move'           => [
				'label'        => '移動區塊',
				'description'  => '把一個區塊（連同子區塊）移到另一個位置。注意：parent_path、index、after_path 都以「移動前」的區塊樹為準（index＝放在原本第 index 個之前；例 0、1、2 三個區塊把 0 移到最後要給 index 3，不是 2）；或用 after_path。回傳的 path 是原本的位置，new_path 是移動後實際的位置（之後的操作請用 new_path 或重新 blocks-get）。不能移進自己裡面。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'category'     => $cat,
				'idempotent'   => false,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => array_merge(
						[
							'post_id'       => $post_id,
							'expected_hash' => $hash,
							'path'          => $path,
						],
						$where
					),
					'required'             => [ 'post_id', 'expected_hash', 'path' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'move' ],
				'permission'   => [ YSPostTools::class, 'can_edit' ],
			],
			'block-duplicate'      => [
				'label'        => '複製區塊',
				'description'  => '把一個區塊（連同子區塊）複製一份放在它後面。GreenShift 區塊不收（區塊 id 會重複，請用 greenshift 工具）。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'category'     => $cat,
				'idempotent'   => false,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'       => $post_id,
						'expected_hash' => $hash,
						'path'          => $path,
					],
					'required'             => [ 'post_id', 'expected_hash', 'path' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'duplicate' ],
				'permission'   => [ YSPostTools::class, 'can_edit' ],
			],
			'block-delete'         => [
				'label'        => '刪除區塊',
				'description'  => '刪掉一個區塊（連同子區塊）。刪除前的內容會存成修訂版本，可用 revision-restore 還原。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'edit_posts',
				'category'     => $cat,
				'idempotent'   => false,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'       => $post_id,
						'expected_hash' => $hash,
						'path'          => $path,
					],
					'required'             => [ 'post_id', 'expected_hash', 'path' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'delete' ],
				'permission'   => [ YSPostTools::class, 'can_edit' ],
				'validate'     => [ self::class, 'validate_delete' ],
				'preview'      => [ self::class, 'preview_delete' ],
			],
			'block-pattern-insert' => [
				'label'        => '插入區塊樣式（pattern）',
				'description'  => '把已註冊的 pattern（name）或同步 pattern（synced_id，插入的是參照，改原 pattern 會一起變）插到指定位置。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'category'     => $cat,
				'idempotent'   => false,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => array_merge(
						[
							'post_id'       => $post_id,
							'expected_hash' => $hash,
							'pattern'       => [ 'type' => 'string', 'description' => '已註冊 pattern 名稱（block-patterns-list）。' ],
							'synced_id'     => [ 'type' => 'integer', 'minimum' => 1, 'description' => '同步 pattern（wp_block）ID。' ],
						],
						$where
					),
					'required'             => [ 'post_id', 'expected_hash' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'insert_pattern' ],
				'permission'   => [ YSPostTools::class, 'can_edit' ],
			],
		];
	}

	/* ───────────── 讀 ───────────── */

	/**
	 * block-types-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_types( $input = null ) {
		$registry = \WP_Block_Type_Registry::get_instance();
		$name     = YSPostTools::str_arg( $input, 'name' );
		if ( '' !== $name ) {
			$type = $registry->get_registered( $name );
			if ( ! $type instanceof \WP_Block_Type ) {
				return new \WP_Error( 'ys_mcp_block_type_not_found', '沒有註冊這個區塊：' . mb_substr( $name, 0, 80 ) . '。' );
			}
			return [
				'name'           => $type->name,
				'title'          => (string) $type->title,
				'description'    => (string) $type->description,
				'category'       => (string) $type->category,
				'parent'         => $type->parent,
				'ancestor'       => $type->ancestor,
				'allowed_blocks' => property_exists( $type, 'allowed_blocks' ) ? $type->allowed_blocks : null,
				'attributes'     => self::attributes_schema( $type ),
				'supports'       => is_array( $type->supports ) ? $type->supports : [],
				'styles'         => is_array( $type->styles ) ? array_values( array_map( static fn( $s ) => is_array( $s ) ? ( $s['name'] ?? '' ) : '', $type->styles ) ) : [],
				'dynamic'        => $type->is_dynamic(),
				'note'           => 'attributes 裡有 source 的屬性取自 HTML：改它要用 block-update 的 inner_html 或 markup，寫在區塊註解裡不會生效。',
			];
		}
		$search    = strtolower( YSPostTools::str_arg( $input, 'search' ) );
		$namespace = strtolower( trim( YSPostTools::str_arg( $input, 'namespace' ), '/' ) );
		$items     = [];
		foreach ( $registry->get_all_registered() as $type ) {
			if ( '' !== $namespace && 0 !== strpos( $type->name, $namespace . '/' ) ) {
				continue;
			}
			if ( '' !== $search && false === strpos( strtolower( $type->name . ' ' . $type->title ), $search ) ) {
				continue;
			}
			$items[] = [
				'name'     => $type->name,
				'title'    => (string) $type->title,
				'category' => (string) $type->category,
				'parent'   => $type->parent,
				'inserter' => ! ( is_array( $type->supports ) && isset( $type->supports['inserter'] ) && false === $type->supports['inserter'] ),
			];
		}
		usort( $items, static fn( $a, $b ) => strcmp( $a['name'], $b['name'] ) );
		$per_page = max( 1, min( 200, YSPermission::int_arg( $input, 'per_page' ) ?: 100 ) );
		$page     = max( 1, YSPermission::int_arg( $input, 'page' ) ?: 1 );
		return [
			'page'     => $page,
			'per_page' => $per_page,
			'total'    => count( $items ),
			'items'    => array_slice( $items, ( $page - 1 ) * $per_page, $per_page ),
		];
	}

	/**
	 * block-patterns-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_patterns( $input = null ) {
		$registry = \WP_Block_Patterns_Registry::get_instance();
		$name     = YSPostTools::str_arg( $input, 'name' );
		if ( '' !== $name ) {
			$pattern = $registry->get_registered( $name );
			if ( ! is_array( $pattern ) ) {
				return new \WP_Error( 'ys_mcp_pattern_not_found', '沒有註冊這個 pattern：' . mb_substr( $name, 0, 120 ) . '。' );
			}
			return [
				'name'        => (string) $pattern['name'],
				'title'       => (string) ( $pattern['title'] ?? '' ),
				'description' => (string) ( $pattern['description'] ?? '' ),
				'categories'  => (array) ( $pattern['categories'] ?? [] ),
				'content'     => (string) ( $pattern['content'] ?? '' ),
			];
		}
		$search   = strtolower( YSPostTools::str_arg( $input, 'search' ) );
		$category = YSPostTools::str_arg( $input, 'category' );
		$items    = [];
		foreach ( $registry->get_all_registered() as $pattern ) {
			$cats = (array) ( $pattern['categories'] ?? [] );
			if ( '' !== $category && ! in_array( $category, $cats, true ) ) {
				continue;
			}
			if ( '' !== $search && false === strpos( strtolower( ( $pattern['name'] ?? '' ) . ' ' . ( $pattern['title'] ?? '' ) ), $search ) ) {
				continue;
			}
			if ( isset( $pattern['inserter'] ) && false === $pattern['inserter'] ) {
				continue;
			}
			$items[] = [
				'name'       => (string) ( $pattern['name'] ?? '' ),
				'title'      => (string) ( $pattern['title'] ?? '' ),
				'categories' => $cats,
			];
			if ( count( $items ) >= 300 ) {
				break;
			}
		}
		$synced = [];
		$args   = [
			'post_type'      => 'wp_block',
			'post_status'    => 'publish',
			'posts_per_page' => 50,
			'orderby'        => 'title',
			'order'          => 'ASC',
		];
		if ( '' !== $search ) {
			$args['s'] = mb_substr( $search, 0, 100 );
		}
		foreach ( get_posts( $args ) as $block ) {
			if ( $block instanceof \WP_Post && current_user_can( 'read_post', $block->ID ) ) {
				$synced[] = [
					'id'     => $block->ID,
					'title'  => $block->post_title,
					'synced' => 'unsynced' !== get_post_meta( $block->ID, 'wp_pattern_sync_status', true ),
				];
			}
		}
		return [
			'registered' => $items,
			'synced'     => $synced,
			'note'       => '插入用 block-pattern-insert（pattern＝已註冊名稱；synced_id＝同步 pattern）。',
		];
	}

	/**
	 * blocks-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_blocks( $input = null ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$content = (string) $post->post_content;
		$tree    = YSGsBlockText::tokenize( $content );
		if ( is_wp_error( $tree ) ) {
			return new \WP_Error( 'ys_mcp_blocks_unparsable', '這篇的區塊結構解析失敗：' . $tree->get_error_message() . '。可以用 post-get 讀原文、post-update 整份改寫。' );
		}
		$chars = is_array( $input ) && isset( $input['html_chars'] ) ? max( 0, min( 20000, (int) $input['html_chars'] ) ) : self::DEFAULT_HTML_CHARS;
		$path  = YSPostTools::str_arg( $input, 'path' );
		$nodes = $tree;
		if ( '' !== $path ) {
			$node = YSGsBlockText::find( $tree, '', $path );
			if ( null === $node ) {
				return new \WP_Error( 'ys_mcp_block_not_found', '找不到路徑 ' . $path . ' 的區塊。' );
			}
			$nodes = [ $node ];
		}
		$count  = 0;
		$cut    = false;
		$blocks = self::export_nodes( $content, $nodes, $chars, $count, $cut );
		return [
			'post_id'      => $post->ID,
			'title'        => $post->post_title,
			'status'       => $post->post_status,
			'content_hash' => md5( $content ),
			'block_count'  => YSGsBlockText::count( $tree ),
			'freeform'     => '' !== trim( self::outside_text( $content, $tree ) ),
			'blocks'       => $blocks,
			'truncated'    => $cut,
			'note'         => [] === $tree ? '這篇沒有區塊（傳統編輯器內容）；可以用 block-insert 從最外層插入，或用 post-update 整份改寫。' : '',
		];
	}

	/* ───────────── 寫 ───────────── */

	/**
	 * block-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$plan = self::plan_update( is_array( $input ) ? $input : [], true );
		return is_wp_error( $plan ) ? $plan : self::commit( $plan, '已修改區塊（路徑 ' . $plan['path'] . '）。' );
	}

	/**
	 * block-insert。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function insert( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$plan  = self::plan_insert( $input, (string) ( $input['markup'] ?? '' ), true );
		return is_wp_error( $plan ) ? $plan : self::commit( $plan, '已插入 ' . $plan['new_top'] . ' 個區塊（位置 ' . $plan['path'] . '）。' );
	}

	/**
	 * block-move。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function move( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$ctx   = self::prepare( $input, true );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		$target = self::target( $ctx['tree'], $input );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$dest = self::destination( $ctx['content'], $ctx['tree'], $input );
		if ( is_wp_error( $dest ) ) {
			return $dest;
		}
		if ( $dest['offset'] > (int) $target['start'] && $dest['offset'] < (int) $target['end'] ) {
			return new \WP_Error( 'ys_mcp_block_move_into_self', '不能把區塊移進它自己裡面。' );
		}
		$constraint = self::check_placement( [ $target ], $dest['parent_name'], $dest['ancestors'] );
		if ( is_wp_error( $constraint ) ) {
			return $constraint;
		}
		$content = $ctx['content'];
		$text    = substr( $content, (int) $target['start'], (int) $target['end'] - (int) $target['start'] );
		$removed = self::remove_range( $content, (int) $target['start'], (int) $target['end'] );
		$offset  = $dest['offset'];
		$gone    = strlen( $content ) - strlen( $removed ); // 區塊本身＋後面一起拿掉的空行
		if ( $offset >= (int) $target['start'] + $gone ) {
			$offset -= $gone;
		} elseif ( $offset >= (int) $target['end'] ) {
			$offset = (int) $target['start'];
		}
		$new_content = self::splice( $removed, $offset, $text, '' === $dest['parent_path'] );
		$plan        = self::finish_plan( $ctx, $new_content, YSGsBlockText::count( $ctx['tree'] ), [], (string) $target['path'] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		// 0.3.0-beta.9：移動後的實際位置（splice 在區塊前面放了分隔換行）。
		$new_path = self::path_at( $new_content, $offset + ( '' === $dest['parent_path'] ? 2 : 1 ) );
		$result   = self::commit( $plan, '已移動區塊 ' . $target['path'] . '（' . $target['name'] . '）' . ( '' !== $new_path ? '，現在的位置是 ' . $new_path : '' ) . '。' );
		if ( is_array( $result ) ) {
			$result['new_path'] = $new_path;
		}
		return $result;
	}

	/**
	 * 從某個位置開始的區塊的路徑（0.3.0-beta.9，block-move 的 new_path）；找不到回空字串。
	 *
	 * @param string $content 內容。
	 * @param int    $start   區塊開頭註解的位置。
	 */
	private static function path_at( string $content, int $start ): string {
		$tree = YSGsBlockText::tokenize( $content );
		if ( is_wp_error( $tree ) ) {
			return '';
		}
		foreach ( YSGsBlockText::flatten( $tree ) as $node ) {
			if ( (int) $node['start'] === $start ) {
				return (string) $node['path'];
			}
		}
		return '';
	}

	/**
	 * block-duplicate。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function duplicate( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$ctx   = self::prepare( $input, true );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		$target = self::target( $ctx['tree'], $input );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		foreach ( YSGsBlockText::flatten( [ $target ] ) as $node ) {
			if ( 0 === strpos( (string) $node['name'], 'greenshift-blocks/' ) ) {
				return new \WP_Error( 'ys_mcp_block_gs_duplicate', '這個區塊含 GreenShift 區塊，直接複製會讓區塊 id 重複。請用 greenshift 工具包（greenshift-page-read 讀出後用 greenshift-block-update／page-write 寫一份新的）。' );
			}
		}
		$content  = $ctx['content'];
		$text     = substr( $content, (int) $target['start'], (int) $target['end'] - (int) $target['start'] );
		$warnings = [];
		foreach ( YSGsBlockText::flatten( [ $target ] ) as $node ) {
			if ( isset( $node['attrs']['anchor'] ) || preg_match( '/\sid="[^"]+"/', YSGsBlockText::own_html( $content, $node ) ) ) {
				$warnings[] = '複製的區塊有 HTML id（anchor），頁面上會出現重複的 id，請改掉其中一個。';
				break;
			}
		}
		$is_top      = false === strpos( (string) $target['path'], '.' );
		$new_content = self::splice( $content, (int) $target['end'], $text, $is_top );
		$plan        = self::finish_plan( $ctx, $new_content, YSGsBlockText::count( $ctx['tree'] ) + YSGsBlockText::count( [ $target ] ), $warnings, (string) $target['path'] );
		return is_wp_error( $plan ) ? $plan : self::commit( $plan, '已複製區塊 ' . $target['path'] . '（' . $target['name'] . '），新的在它後面。' );
	}

	/**
	 * block-update 的核准前驗證（0.3.0-beta.9；不看編輯鎖）：跟執行同一份計畫，不合規不開核准單；
	 * 允許原始 HTML 打開時在這裡記下要核准的不安全 HTML（YSHtmlGuard）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_update( $input = null ) {
		$plan = self::plan_update( is_array( $input ) ? $input : [], false );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * block-insert 的核准前驗證（0.3.0-beta.9；不看編輯鎖，同 validate_update）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_insert( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$plan  = self::plan_insert( $input, (string) ( $input['markup'] ?? '' ), false );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * block-delete 的核准前驗證（不看編輯鎖）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_delete( $input = null ) {
		$plan = self::plan_delete( is_array( $input ) ? $input : [], false );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * block-delete 的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_delete( $input = null ) {
		$plan = self::plan_delete( is_array( $input ) ? $input : [], false );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$target = $plan['target'];
		$post   = $plan['post'];
		$sub    = YSGsBlockText::count( [ $target ] ) - 1;
		$text   = YSContentWriter::text_preview( substr( $plan['old_content'], (int) $target['start'], (int) $target['end'] - (int) $target['start'] ), 300 );
		$rows   = [
			[ 'label' => __( '內容', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 編號 2: 標題 3: 狀態 */ __( '#%1$s「%2$s」（%3$s）', 'ys-mcp' ), $post->ID, $post->post_title, $post->post_status ) ],
			[ 'label' => __( '刪除的區塊', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 區塊位置 2: 區塊名 */ __( '%1$s：%2$s', 'ys-mcp' ), $target['path'], $target['name'] ), 'tone' => 'danger' ],
			[ 'label' => __( '連同子區塊', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 數量 */ __( '%s 個', 'ys-mcp' ), $sub ), 'tone' => $sub > 0 ? 'warning' : 'normal' ],
		];
		if ( '' !== $text ) {
			$rows[] = [ 'label' => __( '會消失的文字', 'ys-mcp' ), 'value' => $text ];
		}
		return [
			'summary'  => sprintf( /* translators: 1: 文章編號 2: 區塊位置 3: 區塊名 4: 子區塊數量 */ __( '#%1$s：刪除區塊 %2$s（%3$s）與 %4$s 個子區塊', 'ys-mcp' ), $post->ID, $target['path'], $target['name'], $sub ),
			'rows'     => $rows,
			'warnings' => 'publish' === $post->post_status ? [ __( '這篇已發佈，核准後前台立即生效（可用 revision-restore 還原）。', 'ys-mcp' ) ] : [],
		];
	}

	/**
	 * block-delete。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete( $input = null ) {
		$plan = self::plan_delete( is_array( $input ) ? $input : [], true );
		return is_wp_error( $plan ) ? $plan : self::commit( $plan, '已刪除區塊 ' . $plan['path'] . '（' . $plan['target']['name'] . '）。' );
	}

	/**
	 * block-pattern-insert。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function insert_pattern( $input = null ) {
		$input  = is_array( $input ) ? $input : [];
		$name   = trim( (string) ( $input['pattern'] ?? '' ) );
		$synced = (int) ( $input['synced_id'] ?? 0 );
		if ( ( '' === $name ) === ( 0 === $synced ) ) {
			return new \WP_Error( 'ys_mcp_pattern_required', 'pattern（已註冊名稱）與 synced_id（同步 pattern）要給一個，而且只能給一個。' );
		}
		if ( $synced > 0 ) {
			$block = get_post( $synced );
			if ( ! $block instanceof \WP_Post || 'wp_block' !== $block->post_type || 'publish' !== $block->post_status || ! current_user_can( 'read_post', $block->ID ) ) {
				return new \WP_Error( 'ys_mcp_pattern_not_found', '找不到同步 pattern #' . $synced . '（block-patterns-list 的 synced）。' );
			}
			$markup = '<!-- wp:block {"ref":' . $block->ID . '} /-->';
		} else {
			$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( $name );
			if ( ! is_array( $pattern ) || '' === trim( (string) ( $pattern['content'] ?? '' ) ) ) {
				return new \WP_Error( 'ys_mcp_pattern_not_found', '沒有註冊這個 pattern：' . mb_substr( $name, 0, 120 ) . '。' );
			}
			$markup = trim( (string) $pattern['content'] );
		}
		$plan = self::plan_insert( $input, $markup, true, false );
		return is_wp_error( $plan ) ? $plan : self::commit( $plan, '已插入 pattern（' . ( $synced > 0 ? '同步 #' . $synced : $name ) . '，位置 ' . $plan['path'] . '）。' );
	}

	/* ───────────── 計畫 ───────────── */

	/**
	 * 寫入前的共同準備：文章、權限內的可寫檢查、區塊樹。
	 *
	 * @param array<string, mixed> $input      輸入。
	 * @param bool                 $check_lock 是否看編輯鎖。
	 * @return array{post: \WP_Post, content: string, tree: array<int, array<string, mixed>>}|\WP_Error
	 */
	private static function prepare( array $input, bool $check_lock ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$ok = YSContentWriter::check_writable( $post, (string) ( $input['expected_hash'] ?? '' ), $check_lock );
		if ( true !== $ok ) {
			return $ok;
		}
		$content = (string) $post->post_content;
		$tree    = YSGsBlockText::tokenize( $content );
		if ( is_wp_error( $tree ) ) {
			return new \WP_Error( 'ys_mcp_blocks_unparsable', '這篇的區塊結構解析失敗（' . $tree->get_error_message() . '），不能用區塊工具；請用 post-update 整份改寫。' );
		}
		return [
			'post'    => $post,
			'content' => $content,
			'tree'    => $tree,
		];
	}

	/**
	 * 依 path 找目標區塊。
	 *
	 * @param array<int, array<string, mixed>> $tree  區塊樹。
	 * @param array<string, mixed>             $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function target( array $tree, array $input ) {
		$path = trim( (string) ( $input['path'] ?? '' ) );
		$node = '' !== $path ? YSGsBlockText::find( $tree, '', $path ) : null;
		if ( null === $node ) {
			return new \WP_Error( 'ys_mcp_block_not_found', '找不到路徑 ' . mb_substr( $path, 0, 40 ) . ' 的區塊（先用 blocks-get 確認）。' );
		}
		return $node;
	}

	/**
	 * block-update 的計畫。
	 *
	 * @param array<string, mixed> $input      輸入。
	 * @param bool                 $check_lock 是否看編輯鎖。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function plan_update( array $input, bool $check_lock ) {
		$ctx = self::prepare( $input, $check_lock );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		$target = self::target( $ctx['tree'], $input );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$content   = $ctx['content'];
		$has_attrs = array_key_exists( 'attributes', $input );
		$has_inner = array_key_exists( 'inner_html', $input );
		$has_mark  = array_key_exists( 'markup', $input );
		if ( $has_mark && ( $has_attrs || $has_inner ) ) {
			return new \WP_Error( 'ys_mcp_block_update_mode', 'markup 不能和 attributes／inner_html 一起給。' );
		}
		if ( ! $has_mark && ! $has_attrs && ! $has_inner ) {
			return new \WP_Error( 'ys_mcp_block_update_mode', '要給 attributes、inner_html 或 markup 其中一種。' );
		}
		$warnings = [];
		$old_n    = YSGsBlockText::count( $ctx['tree'] );
		$sub_old  = YSGsBlockText::count( [ $target ] );

		$old_block = substr( $content, (int) $target['start'], (int) $target['end'] - (int) $target['start'] );
		if ( $has_mark ) {
			$markup = trim( (string) $input['markup'] );
			// 0.3.0-beta.9：跟被換掉的舊區塊逐塊比，沒變的子區塊不合規只警告。
			$check = self::check_markup( $markup, true, true, $old_block );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			$placement = self::check_placement( $check['tree'], self::parent_name( $ctx['tree'], (string) $target['path'] ), self::ancestors( $ctx['tree'], (string) $target['path'] ) );
			if ( is_wp_error( $placement ) ) {
				return $placement;
			}
			$new_content = substr( $content, 0, (int) $target['start'] ) . $markup . substr( $content, (int) $target['end'] );
			return self::finish_plan( $ctx, $new_content, $old_n - $sub_old + YSGsBlockText::count( $check['tree'] ), $check['warnings'], (string) $target['path'], 'raw' );
		}

		$new_block = $old_block;
		$local     = $target;
		// 把節點的位置換成相對於這一段。
		foreach ( [ 'start', 'opener_end', 'closer_start', 'end' ] as $k ) {
			$local[ $k ] = (int) $target[ $k ] - (int) $target['start'];
		}
		if ( (int) $target['attrs_offset'] >= 0 ) {
			$local['attrs_offset'] = (int) $target['attrs_offset'] - (int) $target['start'];
		}

		if ( $has_inner ) {
			if ( $target['void'] ) {
				return new \WP_Error( 'ys_mcp_block_void', '這個區塊是自閉合的（沒有內部 HTML），請改用 attributes 或 markup。' );
			}
			if ( [] !== $target['children'] ) {
				return new \WP_Error( 'ys_mcp_block_has_children', '這個區塊有子區塊，inner_html 只限沒有子區塊的區塊；請改子區塊，或用 markup 整塊替換。' );
			}
			$inner = (string) $input['inner_html'];
			if ( preg_match( '/<!--\s*\/?wp:/', $inner ) ) {
				return new \WP_Error( 'ys_mcp_block_inner_has_blocks', 'inner_html 不能含區塊註解（<!-- wp:… -->）；要放子區塊請用 block-insert 或 markup。' );
			}
			$new_block = substr( $new_block, 0, (int) $local['opener_end'] ) . $inner . substr( $new_block, (int) $local['closer_start'] );
			// inner 換掉不影響註解 JSON 的位置（在 opener 裡）。
		}
		if ( $has_attrs ) {
			$attrs = is_array( $input['attributes'] ) ? $input['attributes'] : [];
			$mode  = (string) ( $input['attrs_mode'] ?? 'merge' );
			$final = self::merge_attrs( (array) $target['attrs'], $attrs, $mode );
			if ( is_wp_error( $final ) ) {
				return $final;
			}
			// 這次送來、有值的鍵照規則擋（null＝刪鍵、點路徑只用來刪子鍵，不用驗）。
			$sent  = array_keys( array_filter( $attrs, static fn( $v, $k ) => null !== $v && false === strpos( (string) $k, '.' ), ARRAY_FILTER_USE_BOTH ) );
			// 0.3.0-beta.12：跟區塊原本的屬性比（merge、replace 都比）：送來的值裡跟原本一樣的部分（整個值、物件的子鍵、
			// 陣列項目的子欄位）不合規只警告；新加的、值有改的照擋。
			$check = self::validate_attrs( (string) $target['name'], $final, $sent, (array) $target['attrs'] );
			if ( [] !== $check['errors'] ) {
				return new \WP_Error( 'ys_mcp_block_attrs_invalid', '屬性不符合區塊的 schema：' . implode( '；', $check['errors'] ) );
			}
			$warnings = array_merge( $warnings, $check['warnings'] );
			if ( [] !== $check['legacy'] ) {
				$warnings[] = self::legacy_attrs_warning( $check['legacy'], $check['residual'] );
			}
			// 0.3.0-beta.9：merge 沿用的舊鍵（這次沒送、值沒變）不合規只警告，寫明是哪些鍵、怎麼清。
			if ( 'replace' !== $mode ) {
				$left = array_values( array_diff( array_map( 'strval', array_keys( $final ) ), array_map( 'strval', $sent ) ) );
				if ( [] !== $left ) {
					$old_check = self::validate_attrs( (string) $target['name'], $final, $left );
					if ( [] !== $old_check['errors'] ) {
						$warnings[] = '沿用的舊鍵不合規（這次沒送、沒有擋，值照舊）：' . implode( '；', array_map( static fn( $e ) => self::no_period( $e ), array_slice( $old_check['errors'], 0, 6 ) ) ) . ( count( $old_check['errors'] ) > 6 ? '…' : '' )
							. '。要清掉：attrs_mode=replace 整份換掉，或把該鍵設成 null（例 {"lead": null}；物件裡的子鍵用點路徑，例 {"x.category": null}）。';
					}
				}
			}
			$final     = self::objectify( (string) $target['name'], $final );
			$new_block = YSGsBlockText::replace_attrs( $new_block, $local, $final );
		}
		// 0.3.0-beta.9：GreenShift 規則跟舊區塊比，沒變的子區塊不合規只警告（只改內部 HTML 或屬性時，它自己一定算改過）。
		$check = self::check_markup( $new_block, true, false, $old_block );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$warnings    = array_merge( $warnings, $check['warnings'] );
		$new_content = substr( $content, 0, (int) $target['start'] ) . $new_block . substr( $content, (int) $target['end'] );
		return self::finish_plan( $ctx, $new_content, $old_n, $warnings, (string) $target['path'], 'raw' );
	}

	/**
	 * 0.3.0-beta.12：送來的屬性裡跟原本一樣、但不合規的部分（validate_attrs 的 legacy）的警告：寫明是哪些、殘留的鍵與怎麼清。
	 *
	 * @param string[] $legacy   錯誤訊息。
	 * @param string[] $residual 殘留鍵的點路徑（例 x.core）。
	 */
	private static function legacy_attrs_warning( array $legacy, array $residual ): string {
		$example = $residual[0] ?? 'x.子鍵';
		return '送來的值裡跟原本一樣的部分不合規（沿用的，這次沒擋，值照舊）：'
			. implode( '；', array_map( static fn( $e ) => self::no_period( (string) $e ), array_slice( $legacy, 0, 6 ) ) ) . ( count( $legacy ) > 6 ? '…' : '' ) . '。'
			. ( [] !== $residual ? '殘留的鍵：' . implode( '、', array_slice( $residual, 0, 10 ) ) . ( count( $residual ) > 10 ? '…' : '' ) . '。' : '' )
			. '要清掉：attrs_mode=merge 用點路徑設成 null（例 {"' . $example . '": null}），或 attrs_mode=replace 送不含它的完整屬性。';
	}

	/**
	 * block-update 的屬性合併（0.3.0-beta.9 整理）。
	 *
	 * - replace：整份換掉（null 的鍵拿掉；點路徑不收）。
	 * - merge：最外層合併；null＝刪掉那個鍵；點路徑（例 "x.category": null）刪物件屬性裡的子鍵（只收 null，
	 *   要改子鍵的值請送整個物件）。物件值裡有 null、而原本的物件還有沒送的子鍵時拒收：merge 只合併最外層，
	 *   {"x": {"a": null}} 會把整個 x 換掉（其他子鍵一起不見），不是刪 x.a。
	 *
	 * @param array<string, mixed> $old  原本的屬性。
	 * @param array<string, mixed> $sent 送來的屬性。
	 * @param string               $mode merge／replace。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function merge_attrs( array $old, array $sent, string $mode ) {
		$dotted = [];
		foreach ( $sent as $key => $value ) {
			$key = (string) $key;
			if ( false !== strpos( $key, '.' ) ) {
				if ( 'replace' === $mode ) {
					return new \WP_Error( 'ys_mcp_block_attrs_path', '點路徑（' . mb_substr( $key, 0, 60 ) . '）只能在 attrs_mode=merge 用來刪子鍵；replace 請直接送完整的屬性。' );
				}
				if ( null !== $value ) {
					return new \WP_Error( 'ys_mcp_block_attrs_path', '點路徑（' . mb_substr( $key, 0, 60 ) . '）只能給 null 刪子鍵；要改子鍵的值請送整個物件（例 {"x": {…}}）。' );
				}
				$dotted[] = $key;
				continue;
			}
			// 物件裡有 null、而且原本的物件還有這次沒送的子鍵：多半是想刪子鍵，照 merge 寫下去會把那些子鍵一起清掉。
			$was = $old[ $key ] ?? null;
			if ( 'replace' !== $mode && is_array( $value ) && [] !== $value && ! YSCanonicalJson::is_list( $value ) && self::has_null( $value )
				&& is_array( $was ) && [] !== array_diff_key( $was, $value ) ) {
				return new \WP_Error(
					'ys_mcp_block_attrs_path',
					'attributes.' . mb_substr( $key, 0, 40 ) . ' 裡有 null：merge 只合併最外層，送物件會把整個 ' . mb_substr( $key, 0, 40 ) . ' 換掉，不會只刪子鍵。要刪子鍵請用點路徑（例 {"' . mb_substr( $key, 0, 40 ) . '.子鍵": null}），要整個換掉請拿掉 null。'
				);
			}
		}
		$final = 'replace' === $mode ? $sent : array_merge( $old, array_diff_key( $sent, array_flip( $dotted ) ) );
		$final = array_filter( $final, static fn( $v ) => null !== $v );
		foreach ( $dotted as $key ) {
			$parts = explode( '.', $key );
			$top   = (string) array_shift( $parts );
			if ( ! isset( $final[ $top ] ) || ! is_array( $final[ $top ] ) ) {
				continue; // 本來就沒有：當作已經刪掉。
			}
			$final[ $top ] = self::unset_path( $final[ $top ], $parts );
		}
		return $final;
	}

	/**
	 * 物件（關聯陣列）裡任一層有沒有 null。
	 *
	 * @param array<mixed> $value 值。
	 */
	private static function has_null( array $value ): bool {
		foreach ( $value as $v ) {
			if ( null === $v || ( is_array( $v ) && ! YSCanonicalJson::is_list( $v ) && self::has_null( $v ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 刪掉巢狀陣列裡的一個路徑（不存在就不動）。
	 *
	 * @param array<mixed> $value 值。
	 * @param string[]     $parts 路徑（第一層以下）。
	 * @return array<mixed>
	 */
	private static function unset_path( array $value, array $parts ): array {
		$head = (string) array_shift( $parts );
		if ( ! array_key_exists( $head, $value ) ) {
			return $value;
		}
		if ( [] === $parts ) {
			unset( $value[ $head ] );
			return $value;
		}
		if ( is_array( $value[ $head ] ) ) {
			$value[ $head ] = self::unset_path( $value[ $head ], $parts );
		}
		return $value;
	}

	/**
	 * block-insert／block-pattern-insert 的計畫。
	 *
	 * @param array<string, mixed> $input       輸入。
	 * @param string               $markup      要插的標記。
	 * @param bool                 $check_lock  是否看編輯鎖。
	 * @param bool                 $check_attrs 是否驗證全部屬性（主題提供的 pattern 不驗）。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function plan_insert( array $input, string $markup, bool $check_lock, bool $check_attrs = true ) {
		$ctx = self::prepare( $input, $check_lock );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		$markup = trim( $markup );
		$check  = self::check_markup( $markup, false, $check_attrs );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$dest = self::destination( $ctx['content'], $ctx['tree'], $input );
		if ( is_wp_error( $dest ) ) {
			return $dest;
		}
		$placement = self::check_placement( $check['tree'], $dest['parent_name'], $dest['ancestors'] );
		if ( is_wp_error( $placement ) ) {
			return $placement;
		}
		$new_content = self::splice( $ctx['content'], $dest['offset'], $markup, '' === $dest['parent_path'] );
		$plan        = self::finish_plan( $ctx, $new_content, YSGsBlockText::count( $ctx['tree'] ) + YSGsBlockText::count( $check['tree'] ), $check['warnings'], $dest['label'], $check_attrs ? 'raw' : 'off' );
		if ( is_array( $plan ) ) {
			$plan['new_top'] = count( $check['tree'] );
		}
		return $plan;
	}

	/**
	 * block-delete 的計畫。
	 *
	 * @param array<string, mixed> $input      輸入。
	 * @param bool                 $check_lock 是否看編輯鎖。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function plan_delete( array $input, bool $check_lock ) {
		$ctx = self::prepare( $input, $check_lock );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		$target = self::target( $ctx['tree'], $input );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$new_content = self::remove_range( $ctx['content'], (int) $target['start'], (int) $target['end'] );
		$plan        = self::finish_plan( $ctx, $new_content, YSGsBlockText::count( $ctx['tree'] ) - YSGsBlockText::count( [ $target ] ), [], (string) $target['path'] );
		if ( is_array( $plan ) ) {
			$plan['target'] = $target;
		}
		return $plan;
	}

	/**
	 * 收尾：新內容要能解析、區塊數對得上。
	 *
	 * @param array<string, mixed> $ctx         prepare() 的結果。
	 * @param string               $new_content 新內容。
	 * @param int                  $expected    預期區塊總數。
	 * @param string[]             $warnings    警告。
	 * @param string               $path        回報用的路徑。
	 * @param string               $guard       0.3.0-beta.9 不安全 HTML 檢查（整篇新舊比對，YSHtmlGuard）：strict（預設）、
	 *                                          raw（block-insert／block-update：接受「允許原始 HTML」＋核准）、off（主題或外掛提供的 pattern；
	 *                                          1.4.0 補審起只查會讀資料的短代碼）。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function finish_plan( array $ctx, string $new_content, int $expected, array $warnings, string $path, string $guard = 'strict' ) {
		$after = YSGsBlockText::tokenize( $new_content );
		if ( is_wp_error( $after ) || YSGsBlockText::count( $after ) !== $expected ) {
			return new \WP_Error( 'ys_mcp_block_count_mismatch', '改完後的區塊結構對不上（預期 ' . $expected . ' 個區塊' . ( is_wp_error( $after ) ? '，' . $after->get_error_message() : '，實際 ' . YSGsBlockText::count( $after ) . ' 個' ) . '），已中止，內容沒有改。' );
		}
		if ( 'off' !== $guard ) {
			// 整篇比：區塊之間接起來才形成的、搬動或複製出來的不安全 HTML 也算新的。
			$unsafe = YSHtmlGuard::check_document( $new_content, (string) $ctx['content'], 'content', 'raw' === $guard );
			if ( is_wp_error( $unsafe ) ) {
				return $unsafe;
			}
			$warnings = array_merge( $warnings, $unsafe );
		} else {
			// 1.4.0 補審：主題或外掛提供的 pattern 不看不安全 HTML，但會讀資料的短代碼照查（跟目前內容比；遠端 pattern 目錄的也會註冊進來）。
			$data = \YangSheep\MCP\Security\YSShortcodeGuard::check_document( $new_content, (string) $ctx['content'], 'content' );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			$warnings = array_merge( $warnings, $data );
		}
		return [
			'post'        => $ctx['post'],
			'old_content' => $ctx['content'],
			'new_content' => $new_content,
			'warnings'    => array_values( array_unique( $warnings ) ),
			'path'        => $path,
		];
	}

	/**
	 * 寫入並回報。
	 *
	 * @param array<string, mixed> $plan    計畫。
	 * @param string               $message 成功訊息。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function commit( array $plan, string $message ) {
		$result = YSContentWriter::commit( $plan['post'], $plan['new_content'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return [
			'message' => $message . ( ! empty( $result['unchanged'] ) ? '（內容沒有變化）' : '' ),
			'post_id' => $plan['post']->ID,
			'path'    => $plan['path'],
		] + $result + [ 'warnings' => $plan['warnings'] ];
	}

	/* ───────────── 檢查 ───────────── */

	/**
	 * 檢查要寫進去的區塊標記：能解析、（single 時）最外層剛好一個區塊、區塊外沒有別的內容、屬性型別、GreenShift 規則。
	 *
	 * @param string $markup      標記。
	 * @param bool   $single      是否必須剛好一個區塊。
	 * @param bool   $check_attrs 是否逐區塊驗證全部屬性（新寫的標記要；只改既有區塊的一部分時，既有屬性不重驗）。
	 * @param string $old         0.3.0-beta.9：被換掉的舊區塊（block-update；沒變的子區塊不合規只警告），新插入的給空字串。
	 * @return array{tree: array<int, array<string, mixed>>, warnings: string[]}|\WP_Error
	 */
	private static function check_markup( string $markup, bool $single, bool $check_attrs = true, string $old = '' ) {
		if ( '' === trim( $markup ) ) {
			return new \WP_Error( 'ys_mcp_markup_empty', 'markup 是空的。' );
		}
		$tree = YSGsBlockText::tokenize( $markup );
		if ( YSGsBlockText::is_parse_error( $tree ) ) {
			// 0.3.0-beta.11：解析不了（太大、\x0B、沒配對的最上層結尾註解）＝不安全，跟 post-create／update 同一個 code。
			return YSHtmlGuard::blockparse_error( $tree, 'markup' );
		}
		if ( is_wp_error( $tree ) ) {
			return new \WP_Error( 'ys_mcp_markup_invalid', 'markup 的區塊結構不對：' . $tree->get_error_message() );
		}
		if ( [] === $tree ) {
			return new \WP_Error( 'ys_mcp_markup_no_block', 'markup 裡沒有區塊（要用 <!-- wp:名稱 --> … <!-- /wp:名稱 --> 包起來）。' );
		}
		if ( $single && 1 !== count( $tree ) ) {
			return new \WP_Error( 'ys_mcp_markup_single', 'markup 最外層必須剛好是一個區塊（可含子區塊）。' );
		}
		if ( '' !== trim( self::outside_text( $markup, $tree ) ) ) {
			return new \WP_Error( 'ys_mcp_markup_outside', 'markup 在區塊註解之外還有內容；所有 HTML 都要包在區塊裡。' );
		}
		$warnings = self::check_nodes( $markup, $tree, $check_attrs, true, $old );
		if ( is_wp_error( $warnings ) ) {
			return $warnings;
		}
		return [
			'tree'     => $tree,
			'warnings' => $warnings,
		];
	}

	/**
	 * 0.3.0-beta.8：整篇內容（post_content）的區塊檢查，跟 block-insert 用同一段逐區塊檢查（check_nodes）。
	 * post-create／post-update、GreenShift 的 page-create／page-write／block-update、媒體說明、商品描述、rest-request 共用。
	 *
	 * - 沒有區塊標記（純 HTML、傳統內容、空字串）：checked=false，照原行為，不檢查。
	 * - 區塊開關不平衡：拒收（WordPress 的解析器很寬鬆，沒關的區塊照樣輸出，不擋就能繞過屬性檢查）。
	 * - 區塊外的文字（freeform）照收：整篇內容本來就可以混傳統內容（block-insert 的 markup 才要全部包在區塊裡）。
	 * - 每個區塊（含原本就在文章裡的）核屬性：JSON、型別、模組區塊沒宣告的屬性、陣列子欄位、物件子鍵；
	 *   有 greenshift-blocks/* 時跑 GreenShift 規則（strict）。呼叫端自己跑過 GreenShift 驗證器時傳 greenshift=false。
	 * 錯誤碼沿用 block-insert（ys_mcp_block_attrs_invalid、ys_mcp_greenshift_rules、ys_mcp_markup_invalid），訊息加上欄位名、
	 * 位置的讀法與怎麼改。
	 *
	 * 0.3.0-beta.9：
	 * - 先跑不安全 HTML 檢查（YSHtmlGuard，不管有沒有區塊標記、不看 unfiltered_html），錯誤碼 ys_mcp_unsafe_html；
	 * - 給了 old（資料庫裡的舊內容）時只擋這次新增或改動的部分：跟舊內容逐塊比對（old_signatures()），沒變的區塊
	 *   屬性不合規、GreenShift 規則不合只警告；不安全 HTML 舊內容就有的只警告「既有內容含不安全 HTML」。
	 *
	 * @param string                                                                         $content 內容。
	 * @param array{greenshift?: bool, field?: string, update?: bool, old?: string, raw?: bool} $opts greenshift（預設 true）、field（訊息裡的欄位名，預設 content）、
	 *                                                                                                 update（true＝改既有內容）、old（舊內容）、
	 *                                                                                                 raw（這個工具接受「允許原始 HTML」，見 YSHtmlGuard）。
	 * @return array{checked: bool, warnings: string[]}|\WP_Error
	 */
	public static function check_content( string $content, array $opts = [] ) {
		$field = (string) ( $opts['field'] ?? 'content' );
		$old   = (string) ( $opts['old'] ?? '' );
		$guard = YSHtmlGuard::check_document( $content, $old, $field, ! empty( $opts['raw'] ) );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		if ( '' === trim( $content ) || false === strpos( $content, '<!--' ) ) {
			return [
				'checked'  => false,
				'warnings' => $guard,
			];
		}
		$tree = YSGsBlockText::tokenize( $content );
		if ( YSGsBlockText::is_parse_error( $tree ) ) {
			// 0.3.0-beta.11：舊內容原本就解析不了時 check_document() 只警告，走到這裡一樣拒收（code 統一 ys_mcp_unsafe_html）。
			return YSHtmlGuard::blockparse_error( $tree, $field );
		}
		if ( is_wp_error( $tree ) ) {
			return new \WP_Error(
				'ys_mcp_markup_invalid',
				$field . ' 的區塊結構不對，沒有寫入：' . $tree->get_error_message() . '。每個 <!-- wp:名稱 --> 都要有對應的 <!-- /wp:名稱 -->（或寫成 <!-- wp:名稱 /--> 自己關起來）。',
				[
					'details' => [
						[
							'kind'    => 'markup',
							'field'   => $field,
							'reason'  => $tree->get_error_code(),
							'message' => mb_substr( $tree->get_error_message(), 0, 200 ),
						],
					],
				]
			);
		}
		if ( [] === $tree ) {
			return [
				'checked'  => false,
				'warnings' => $guard,
			];
		}
		$warnings = self::check_nodes( $content, $tree, true, ! isset( $opts['greenshift'] ) || false !== $opts['greenshift'], $old );
		if ( is_wp_error( $warnings ) ) {
			// 回給 AI 的錯誤訊息會被 YSErrorSanitizer 截到 500 字（端點實測）：位置與怎麼改的說明放在錯誤清單前面，清單太長時只截掉後面幾項。
			// 每項錯誤自己已經寫怎麼改（模組區塊指到 module-block-get／module-block-example，GreenShift 指到 guide greenshift），這裡不再重複。
			$head = $field . ' 有區塊不符合規則，沒有寫入（每項開頭的 0、1.0 是 blocks-get 的 path：最外層從 0 起算，子區塊用 . 接）。';
			if ( ! empty( $opts['update'] ) ) {
				$head .= '' !== $old
					? '只擋這次新增或改動的區塊（跟資料庫逐塊比對，沒變的舊區塊不合規只警告）。'
					: '讀不到資料庫裡的舊內容，整篇都檢查（原本就在文章裡的區塊也算；舊區塊有錯時用 block-update 先修）。';
			}
			// 0.3.0-beta.10：保留原錯誤的 data（details），每項補上欄位名。
			$data = $warnings->get_error_data();
			if ( is_array( $data ) && isset( $data['details'] ) && is_array( $data['details'] ) ) {
				$data['details'] = array_map( static fn( $d ) => is_array( $d ) ? array_merge( [ 'field' => $field ], $d ) : $d, $data['details'] );
			}
			return null === $data ? new \WP_Error( $warnings->get_error_code(), $head . $warnings->get_error_message() ) : new \WP_Error( $warnings->get_error_code(), $head . $warnings->get_error_message(), $data );
		}
		return [
			'checked'  => true,
			'warnings' => array_values( array_unique( array_merge( $guard, $warnings ) ) ),
		];
	}

	/**
	 * 0.3.0-beta.10：一項錯誤的 data.details（區塊路徑、名稱、說明）。
	 *
	 * @param string $kind    種類（block_json、block_attrs、greenshift）。
	 * @param string $path    blocks-get 的 path。
	 * @param string $block   區塊名稱。
	 * @param string $message 說明。
	 * @return array<string, string>
	 */
	private static function detail( string $kind, string $path, string $block, string $message ): array {
		$out = [
			'kind'    => $kind,
			'message' => mb_substr( $message, 0, 200 ),
		];
		if ( '' !== $path ) {
			$out['block_path'] = $path;
		}
		if ( '' !== $block ) {
			$out['block'] = $block;
		}
		return $out;
	}

	/**
	 * 區塊的簽章（0.3.0-beta.9，判斷「沒變的區塊」）：名稱、屬性（遞迴照鍵排序後的 JSON；解不開時用原字串）、自己的 HTML（不含子區塊）。
	 * 用自己的 HTML 而不是整段：改了子區塊時，外層容器本身沒變，不算改動。
	 *
	 * @param string               $content 原文。
	 * @param array<string, mixed> $node    節點。
	 */
	private static function node_signature( string $content, array $node ): string {
		$attrs = $node['json_ok'] ? (string) wp_json_encode( self::sort_deep( (array) $node['attrs'] ) ) : 'raw:' . (string) $node['attrs_raw'];
		return md5( (string) $node['name'] . "\0" . $attrs . "\0" . YSGsBlockText::own_html( $content, $node ) );
	}

	/**
	 * 舊內容每個區塊的簽章 => 個數（解析失敗或沒有區塊回空陣列）。
	 *
	 * @param string $old 舊內容。
	 * @return array<string, int>
	 */
	private static function old_signatures( string $old ): array {
		if ( '' === trim( $old ) || false === strpos( $old, '<!--' ) ) {
			return [];
		}
		$tree = YSGsBlockText::tokenize( $old );
		if ( is_wp_error( $tree ) ) {
			return [];
		}
		$out = [];
		foreach ( YSGsBlockText::flatten( $tree ) as $node ) {
			$sig         = self::node_signature( $old, $node );
			$out[ $sig ] = ( $out[ $sig ] ?? 0 ) + 1;
		}
		return $out;
	}

	/**
	 * 0.4.0-beta.3：舊內容的 className 類別（多重集合）：「區塊名\0類別」=> 個數。屬性 JSON 解不開的不算；
	 * 同一個區塊裡重複的類別只算一次（同 YSModuleBlockRules::block_class_tokens()）。解析失敗或沒有區塊回空陣列。
	 * 0.4.0-beta.4：greenshift-blocks/* 也算，連 dynamicGClasses 的類別一起（同一條保留前綴規則）。
	 *
	 * @param string $old 舊內容。
	 * @return array<string, int>
	 */
	private static function old_class_pool( string $old ): array {
		if ( '' === trim( $old ) || ( false === strpos( $old, 'className' ) && false === strpos( $old, 'dynamicGClasses' ) ) ) {
			return [];
		}
		$tree = YSGsBlockText::tokenize( $old );
		if ( is_wp_error( $tree ) ) {
			return [];
		}
		$out = [];
		foreach ( YSGsBlockText::flatten( $tree ) as $node ) {
			$name = (string) $node['name'];
			if ( empty( $node['json_ok'] ) ) {
				continue;
			}
			foreach ( array_keys( YSModuleBlockRules::block_class_tokens( $name, (array) $node['attrs'] ) ) as $token ) {
				$key         = $name . "\0" . (string) $token;
				$out[ $key ] = ( $out[ $key ] ?? 0 ) + 1;
			}
		}
		return $out;
	}

	/**
	 * 陣列遞迴照鍵排序（清單不排）。
	 *
	 * @param array<mixed> $value 值。
	 * @return array<mixed>
	 */
	private static function sort_deep( array $value ): array {
		foreach ( $value as $k => $v ) {
			if ( is_array( $v ) ) {
				$value[ $k ] = self::sort_deep( $v );
			}
		}
		if ( ! YSCanonicalJson::is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}
		return $value;
	}

	/**
	 * 逐區塊檢查（check_markup 與 check_content 共用）：屬性 JSON、屬性 schema、GreenShift 規則。
	 *
	 * @param string                           $markup      原文（GreenShift 規則要看整段）。
	 * @param array<int, array<string, mixed>> $tree        YSGsBlockText::tokenize 的結果（非空）。
	 * @param bool                             $check_attrs 是否逐區塊驗證全部屬性。
	 * @param bool                             $greenshift  有 GreenShift 區塊時要不要跑 GreenShift 規則。
	 * @param string                           $old         0.3.0-beta.9：舊內容（同一段的舊版本；空字串＝全部是新的）。
	 *                                                      簽章跟舊內容某個區塊相同（沒變）的區塊，錯誤降成警告。
	 * @return string[]|\WP_Error 警告。
	 */
	private static function check_nodes( string $markup, array $tree, bool $check_attrs, bool $greenshift, string $old = '' ) {
		$warnings = [];
		$errors   = [];
		$details  = []; // 0.3.0-beta.10：錯誤的 data.details（區塊路徑、名稱、說明）。
		$legacy   = [];
		$has_gs   = false;
		$names    = [];
		$pool     = self::old_signatures( $old );
		$kept     = [];
		// 0.4.0-beta.3：className 用了模組保留前綴的區塊。
		$class_hits = [];
		foreach ( YSGsBlockText::flatten( $tree ) as $node ) {
			$name    = (string) $node['name'];
			$names[] = $name;
			if ( 0 === strpos( $name, 'greenshift-blocks/' ) ) {
				$has_gs = true;
			}
			$same = false;
			if ( [] !== $pool ) {
				$sig = self::node_signature( $markup, $node );
				if ( ( $pool[ $sig ] ?? 0 ) > 0 ) {
					--$pool[ $sig ];
					$same                            = true;
					$kept[ (string) $node['path'] ] = true;
				}
			}
			if ( ! $node['json_ok'] ) {
				if ( $same ) {
					$legacy[] = sprintf( /* translators: 1: 區塊位置 2: 區塊名 */ __( '%1$s wp:%2$s 的屬性 JSON 解析失敗', 'ys-mcp' ), $node['path'], $name );
				} else {
					$errors[]  = $node['path'] . ' wp:' . $name . ' 的屬性 JSON 解析失敗';
					$details[] = self::detail( 'block_json', (string) $node['path'], $name, '屬性 JSON 解析失敗' );
				}
				continue;
			}
			if ( ! $check_attrs ) {
				continue;
			}
			// 0.4.0-beta.3：className 的保留前綴另外收集，迴圈後跟舊內容的類別（多重集合）比。
			// 0.4.0-beta.4：GreenShift 區塊也收（連 dynamicGClasses）；非 GreenShift 區塊另收模組前台 CSS 的類別（只警告）。
			$hits  = YSModuleBlockRules::reserved_hits( $name, (array) $node['attrs'] );
			$front = YSModuleBlockRules::front_hits( $name, (array) $node['attrs'] );
			if ( [] !== $hits || [] !== $front ) {
				$class_hits[] = [
					'path'  => (string) $node['path'],
					'name'  => $name,
					'same'  => $same,
					'hits'  => $hits,
					'front' => $front,
				];
			}
			$check = self::validate_attrs( $name, (array) $node['attrs'], array_keys( (array) $node['attrs'] ), null, false );
			if ( $same ) {
				$legacy = array_merge( $legacy, array_map( static fn( $e ) => $node['path'] . ' ' . $e, $check['errors'] ) );
			} else {
				$errors = array_merge( $errors, array_map( static fn( $e ) => $node['path'] . ' ' . $e, $check['errors'] ) );
				foreach ( $check['errors'] as $e ) {
					$details[] = self::detail( 'block_attrs', (string) $node['path'], $name, (string) $e );
				}
			}
			$warnings = array_merge( $warnings, $check['warnings'] );
		}
		// 0.4.0-beta.3：className 的保留前綴。舊內容的類別當多重集合（鍵＝區塊名＋類別）：沒變的區塊先抵（只警告）；
		// 改過或新增的區塊抵得到的算舊的（只警告），抵不到才拒收。刪掉的區塊不看。
		// 0.4.0-beta.4：模組前台 CSS 的類別用同一個多重集合：抵得到的（舊內容就有）不警告，抵不到的才警告。
		$class_legacy = [];
		$front_warns  = [];
		if ( [] !== $class_hits ) {
			$class_pool = self::old_class_pool( $old );
			foreach ( [ true, false ] as $pass_same ) {
				foreach ( $class_hits as $row ) {
					if ( $row['same'] !== $pass_same ) {
						continue;
					}
					// 變數名別用 $kept（上面記 GreenShift 沒變的區塊路徑，後面 greenshift_check() 要用）。
					$new_hits  = [];
					$kept_hits = [];
					foreach ( $row['hits'] as $hit ) {
						$k = $row['name'] . "\0" . $hit['token'];
						if ( ( $class_pool[ $k ] ?? 0 ) > 0 ) {
							--$class_pool[ $k ];
							$kept_hits[] = $hit;
						} else {
							$new_hits[] = $hit;
						}
					}
					$new_front = [];
					foreach ( $row['front'] as $hit ) {
						$k = $row['name'] . "\0" . $hit['token'];
						if ( ( $class_pool[ $k ] ?? 0 ) > 0 ) {
							--$class_pool[ $k ];
						} else {
							$new_front[] = $hit;
						}
					}
					if ( $row['same'] ) {
						// 簽章沒變的區塊：類別一定在舊內容裡，照其他屬性一樣算沒變動的既有區塊（前台 CSS 的類別不再警告）。
						if ( [] !== $row['hits'] ) {
							$legacy[] = $row['path'] . ' ' . YSModuleBlockRules::class_message( $row['name'], $row['hits'] );
						}
						continue;
					}
					if ( [] !== $new_front ) {
						$front_warns[] = $row['path'] . ' ' . YSModuleBlockRules::front_message( $row['name'], $new_front );
					}
					if ( [] !== $kept_hits ) {
						$class_legacy[] = $row['path'] . ' ' . YSModuleBlockRules::class_message( $row['name'], $kept_hits );
					}
					if ( [] !== $new_hits ) {
						$message      = YSModuleBlockRules::class_message( $row['name'], $new_hits );
						$errors[]     = $row['path'] . ' ' . $message;
						$item         = self::detail( 'block_attrs', $row['path'], $row['name'], $message );
						$item['rule'] = YSModuleBlockRules::CLASS_RULE;
						$details[]    = $item;
					}
				}
			}
		}
		if ( [] !== $errors ) {
			return new \WP_Error( 'ys_mcp_block_attrs_invalid', '區塊屬性不符合 schema：' . implode( '；', array_slice( $errors, 0, 10 ) ), [ 'details' => array_slice( $details, 0, 20 ) ] );
		}
		if ( [] !== $legacy ) {
			$warnings[] = self::legacy_warning( $legacy );
		}
		if ( [] !== $class_legacy ) {
			$warnings[] = sprintf( /* translators: %s: 哪些區塊與類別 */ __( '舊內容原本就有的類別用了模組保留前綴（這次沒擋，內容照舊）：%s。要清掉：block-update 送新的 className（拿掉這些類別）。', 'ys-mcp' ), implode( __( '；', 'ys-mcp' ), array_map( static fn( $e ) => self::no_period( $e ), array_slice( $class_legacy, 0, 6 ) ) ) . ( count( $class_legacy ) > 6 ? '…' : '' ) );
		}
		// 0.4.0-beta.4：模組前台 CSS 的類別手寫在 className（每個區塊一則，最多 6 則）。
		foreach ( array_slice( $front_warns, 0, 6 ) as $w ) {
			$warnings[] = $w;
		}
		if ( count( $front_warns ) > 6 ) {
			$warnings[] = sprintf( /* translators: %s: 數量 */ __( '另外還有 %s 個區塊的 className 用了模組前台 CSS 的類別（同上，這次沒擋）。', 'ys-mcp' ), count( $front_warns ) - 6 );
		}
		if ( $has_gs && $greenshift ) {
			$gs = self::greenshift_check( $markup, $names, $kept, $old );
			if ( is_wp_error( $gs ) ) {
				return $gs;
			}
			$warnings = array_merge( $warnings, $gs );
		}
		return $warnings;
	}

	/**
	 * 沒變的舊區塊不合規的警告（0.3.0-beta.9）。
	 *
	 * @param string[] $items 不合規的地方（含路徑）。
	 */
	private static function legacy_warning( array $items ): string {
		return sprintf( /* translators: %s: 哪些區塊與原因 */ __( '沒有變動的既有區塊不合規（這次沒擋，內容照舊）：%s。要清掉：block-update 用 attrs_mode=replace 整份換掉，或把那個鍵設成 null（子鍵用 "x.子鍵": null）。', 'ys-mcp' ), implode( __( '；', 'ys-mcp' ), array_map( static fn( $e ) => self::no_period( $e ), array_slice( $items, 0, 8 ) ) ) . ( count( $items ) > 8 ? sprintf( /* translators: %s: 總數 */ __( '…共 %s 項', 'ys-mcp' ), count( $items ) ) : '' ) );
	}

	/**
	 * 去掉句尾的「。」（錯誤訊息接進警告句子時不會變成「。。」；用 /u 正則，不用 rtrim 以免切壞多位元組字元）。
	 *
	 * @param mixed $text 一項錯誤。
	 */
	private static function no_period( $text ): string {
		// 1.8.0：英文的句點也去掉；中文、日文照舊只去「。」。
		return (string) preg_replace( 'en' === YSI18n::current() ? '/(?:。+|(?<!\.)\.)$/u' : '/。+$/u', '', (string) $text );
	}

	/**
	 * 含 GreenShift 區塊時跑 GreenShift 的檢查（inline style、script、事件屬性一律拒收）。
	 *
	 * 0.3.0-beta.9：$kept（沒變的區塊路徑）裡的區塊出錯只警告；沒有路徑的錯誤（整段的，例如私用區字元）舊內容也有同一種就只警告。
	 *
	 * @param string              $markup 標記。
	 * @param string[]            $names  標記裡的區塊名（都允許，名稱限制交給一般規則）。
	 * @param array<string, bool> $kept   沒變的區塊路徑。
	 * @param string              $old    舊內容。
	 * @return string[]|\WP_Error 警告。
	 */
	private static function greenshift_check( string $markup, array $names, array $kept = [], string $old = '' ) {
		if ( ! class_exists( YSGsMarkupValidator::class ) ) {
			return [];
		}
		$globals               = YSGsEnvironment::global_map();
		$ctx                   = YSGsWriteTools::markup_ctx( array_keys( $globals ), [] );
		$ctx['mode']           = 'strict';
		$ctx['allowed_blocks'] = array_values( array_unique( $names ) );
		$result                = YSGsMarkupValidator::validate( $markup, $ctx );
		$errors                = [];
		$details               = [];
		$legacy                = [];
		$old_codes             = null;
		foreach ( $result['errors'] as $e ) {
			$path = (string) ( $e['path'] ?? '' );
			$text = trim( $path . ' ' . (string) ( $e['message'] ?? '' ) );
			$item = self::detail( 'greenshift', $path, (string) ( $e['block'] ?? '' ), (string) ( $e['message'] ?? '' ) );
			if ( '' !== (string) ( $e['code'] ?? '' ) ) {
				$item['rule'] = (string) $e['code'];
			}
			if ( '' !== $path && isset( $kept[ $path ] ) ) {
				$legacy[] = $text;
				continue;
			}
			if ( '' === $path && '' !== $old ) {
				// 舊內容的同一種錯誤當成多重集合抵掉（舊的有幾個抵幾個）；私用區字元另外比個數，變多了就算新的。
				if ( null === $old_codes ) {
					$old_codes = array_count_values( array_map( static fn( $o ) => (string) ( $o['code'] ?? '' ), YSGsMarkupValidator::validate( $old, $ctx )['errors'] ) );
				}
				$code = (string) ( $e['code'] ?? '' );
				$more = 'private_use_char' === $code && preg_match_all( '/[\x{E000}-\x{F8FF}]/u', $markup ) > preg_match_all( '/[\x{E000}-\x{F8FF}]/u', $old );
				if ( ! $more && ( $old_codes[ $code ] ?? 0 ) > 0 ) {
					--$old_codes[ $code ];
					$legacy[] = $text;
					continue;
				}
			}
			$errors[]  = $text;
			$details[] = $item;
		}
		if ( [] !== $errors ) {
			return new \WP_Error( 'ys_mcp_greenshift_rules', 'GreenShift 區塊不符合 GreenShift 工具包的規則（不收 inline style、script、事件屬性）：' . implode( '；', array_slice( $errors, 0, 8 ) ) . '。GreenShift 頁面請改用 greenshift-* 工具（先讀 guide greenshift）。', [ 'details' => array_slice( $details, 0, 20 ) ] );
		}
		$warnings = array_map( static fn( $w ) => (string) ( $w['message'] ?? '' ), $result['warnings'] );
		if ( [] !== $legacy ) {
			$warnings[] = sprintf( /* translators: %s: 哪些區塊與原因 */ __( '沒有變動的既有 GreenShift 區塊不符合 GreenShift 規則（這次沒擋）：%s。', 'ys-mcp' ), implode( __( '；', 'ys-mcp' ), array_map( static fn( $e ) => self::no_period( $e ), array_slice( $legacy, 0, 6 ) ) ) . ( count( $legacy ) > 6 ? '…' : '' ) );
		}
		return $warnings;
	}

	/**
	 * 依區塊註冊的屬性 schema 檢查。
	 *
	 * 0.3.0-beta.7：GreenShift 啟用時，greenshift-blocks/* 在伺服器端只宣告一小部分屬性（element 一個都沒有，id、localId、tag…
	 * 都在編輯器 JS），沒宣告的屬性不再警告「沒有宣告屬性」，屬性規則交給 GreenShift 驗證器（呼叫端的 check_markup 一定會跑
	 * greenshift_check，inline style、script、事件屬性照樣拒收）；有宣告的屬性照樣核型別。GreenShift 沒啟用時照舊。
	 * 模組區塊的陣列屬性另外核子欄位（YSModuleBlockRules::item_check），物件屬性核子鍵（object_check，0.3.0-beta.8）。
	 *
	 * 0.3.0-beta.12：給 $old（區塊原本的屬性）時，跟原本一樣的部分不合規只算 legacy（呼叫端降成警告）：
	 * 整個值跟原本一樣的鍵，它的錯誤全部算 legacy；物件的子鍵、陣列項目的子欄位跟原本一樣的也算（object_check／item_check）。
	 * residual 列出殘留（沒宣告、跟原本一樣）的鍵的點路徑（例 x.core、items.0.price）。
	 *
	 * 0.4.0-beta.3：className 用了模組保留前綴、又不是模組宣告的 style_classes 的類別拒收（YSModuleBlockRules::class_check()；
	 * 任何區塊，沒註冊的也看）；給 $old 時原本就有的類別只算 legacy。check_nodes() 自己跨區塊
	 * 跟舊內容比，呼叫時傳 $class_rule=false。
	 * 0.4.0-beta.4：greenshift-blocks/* 也套，動到 className 或 dynamicGClasses 都看（YSModuleBlockRules::class_check_attrs()）；
	 * 非 GreenShift 區塊的 className 用了模組前台 CSS 的類別時給警告（原本就有的不再警告）。
	 *
	 * @param string                    $name       區塊名。
	 * @param array<string, mixed>      $attrs      完整屬性。
	 * @param string[]                  $touched    這次有動到的鍵（只檢查這些）。
	 * @param array<string, mixed>|null $old        0.3.0-beta.12：區塊原本的屬性（null＝不比）。
	 * @param bool                      $class_rule 0.4.0-beta.3：要不要核 className 的保留前綴。
	 * @return array{errors: string[], warnings: string[], legacy: string[], residual: string[]}
	 */
	public static function validate_attrs( string $name, array $attrs, array $touched, ?array $old = null, bool $class_rule = true ): array {
		$errors   = [];
		$warnings = [];
		$legacy   = [];
		$residual = [];
		$rules    = YSModuleBlockRules::class;
		// 0.4.0-beta.4：動到的、會輸出成 class 的屬性（className；GreenShift 區塊另有 dynamicGClasses）。
		$class_keys = array_values( array_filter( array_intersect( $rules::CLASS_KEYS, array_map( 'strval', $touched ) ), static fn( string $k ): bool => array_key_exists( $k, $attrs ) ) );
		if ( $class_rule && [] !== $class_keys ) {
			$class    = $rules::class_check_attrs( $name, $attrs, $class_keys, $old );
			$errors   = $class['errors'];
			$warnings = $class['warnings'];
			$legacy   = $class['legacy'];
			$residual = $class['residual'];
		}
		$type = class_exists( '\WP_Block_Type_Registry' ) ? \WP_Block_Type_Registry::get_instance()->get_registered( $name ) : null;
		if ( ! $type instanceof \WP_Block_Type ) {
			$warnings[] = sprintf( /* translators: %s: 區塊名 */ __( 'wp:%s 沒有在這個網站註冊（前台可能顯示不出來），屬性沒有驗證。', 'ys-mcp' ), $name );
			return [
				'errors'   => $errors,
				'warnings' => $warnings,
				'legacy'   => $legacy,
				'residual' => $residual,
			];
		}
		$schema   = is_array( $type->attributes ) ? $type->attributes : [];
		$gs_owned = 0 === strpos( $name, 'greenshift-blocks/' ) && YSGsEnvironment::available();
		foreach ( $touched as $key ) {
			$key = (string) $key;
			if ( ! array_key_exists( $key, $attrs ) ) {
				continue;
			}
			// 0.3.0-beta.12：原本就有這個鍵時拿原本的值；整個值一樣＝沿用的（錯誤全部算 legacy）。
			$was  = null !== $old && array_key_exists( $key, $old ) ? $old[ $key ] : null;
			$same = null !== $was && $rules::same( $was, $attrs[ $key ] );
			if ( ! isset( $schema[ $key ] ) ) {
				if ( $gs_owned ) {
					continue; // 0.3.0-beta.7：交給 GreenShift 驗證器。
				}
				// W3：自建模組區塊沒宣告、站上也沒用過的屬性拒收。
				$module_error = $rules::undeclared_error( $name, $key );
				if ( '' !== $module_error ) {
					if ( $same ) {
						$legacy[]   = $module_error;
						$residual[] = $key;
					} else {
						$errors[] = $module_error;
					}
					continue;
				}
				$warnings[] = sprintf( /* translators: 1: 區塊名 2: 屬性 */ __( 'wp:%1$s 沒有宣告屬性 %2$s（可能被編輯器忽略）。', 'ys-mcp' ), $name, $key );
				continue;
			}
			$def = (array) $schema[ $key ];
			if ( isset( $def['source'] ) ) {
				$warnings[] = sprintf( /* translators: 1: 區塊名 2: 屬性 3: 來源 */ __( 'wp:%1$s 的 %2$s 取自 HTML（source=%3$s），寫在區塊註解裡不會生效；要改請用 inner_html 或 markup。', 'ys-mcp' ), $name, $key, $def['source'] );
				continue;
			}
			$check = self::attr_schema( $def );
			if ( [] === $check ) {
				continue;
			}
			$valid = rest_validate_value_from_schema( $attrs[ $key ], $check, $key );
			if ( is_wp_error( $valid ) ) {
				$message = sprintf( /* translators: 1: 區塊名 2: 屬性 3: 原因 */ __( 'wp:%1$s 的 %2$s：%3$s', 'ys-mcp' ), $name, $key, $valid->get_error_message() );
				if ( $same ) {
					$legacy[] = $message;
				} else {
					$errors[] = $message;
				}
				continue;
			}
			// 0.3.0-beta.7：模組區塊陣列屬性的子欄位（有定義就拒收沒宣告的、核型別；只能看站上用法時給警告）。
			// 0.3.0-beta.8：模組區塊物件屬性的子鍵（同上）。0.3.0-beta.12：都帶原本的值，跟原本一樣的子欄位、子鍵只算 legacy。
			foreach ( [ $rules::item_check( $name, $key, $attrs[ $key ], $def, $attrs, $was ), $rules::object_check( $name, $key, $attrs[ $key ], $def, $attrs, $was ) ] as $sub ) {
				$errors   = array_merge( $errors, $same ? [] : $sub['errors'] );
				$legacy   = array_merge( $legacy, $same ? $sub['errors'] : [], $sub['legacy'] ?? [] );
				$warnings = array_merge( $warnings, $sub['warnings'] );
				$residual = array_merge( $residual, $sub['residual'] ?? [] );
			}
		}
		return [
			'errors'   => $errors,
			'warnings' => $warnings,
			'legacy'   => $legacy,
			'residual' => array_values( array_unique( $residual ) ),
		];
	}

	/**
	 * 區塊屬性定義 → 可以給 rest_validate_value_from_schema 的 schema（rich-text 當 string；沒有 type 就不驗）。
	 *
	 * @param array<string, mixed> $def 屬性定義。
	 * @return array<string, mixed>
	 */
	private static function attr_schema( array $def ): array {
		if ( ! isset( $def['type'] ) && ! isset( $def['enum'] ) ) {
			return [];
		}
		$out = [];
		if ( isset( $def['type'] ) ) {
			$types = array_map( static fn( $t ) => 'rich-text' === $t ? 'string' : (string) $t, (array) $def['type'] );
			$types = array_values( array_intersect( $types, [ 'string', 'number', 'integer', 'boolean', 'object', 'array', 'null' ] ) );
			if ( [] === $types ) {
				return [];
			}
			$out['type'] = 1 === count( $types ) ? $types[0] : $types;
		}
		if ( isset( $def['enum'] ) && is_array( $def['enum'] ) ) {
			$out['enum'] = $def['enum'];
		}
		return $out;
	}

	/**
	 * 區塊註冊的屬性（給 block-types-list）。
	 *
	 * @param \WP_Block_Type $type 區塊類型。
	 * @return array<string, mixed>
	 */
	private static function attributes_schema( \WP_Block_Type $type ): array {
		$out = [];
		foreach ( (array) $type->attributes as $key => $def ) {
			$def         = (array) $def;
			$out[ $key ] = array_intersect_key( $def, array_flip( [ 'type', 'enum', 'default', 'source', 'selector', 'attribute', 'role' ] ) );
		}
		return $out;
	}

	/**
	 * 新寫的屬性：schema 是 object、值是空陣列或清單的換回物件（{} 不能變 []）。
	 *
	 * @param string               $name  區塊名。
	 * @param array<string, mixed> $attrs 屬性。
	 * @return array<string, mixed>
	 */
	private static function objectify( string $name, array $attrs ): array {
		$type   = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
		$schema = $type instanceof \WP_Block_Type && is_array( $type->attributes ) ? $type->attributes : [];
		foreach ( $attrs as $key => $value ) {
			$t = isset( $schema[ $key ]['type'] ) ? (array) $schema[ $key ]['type'] : [];
			if ( is_array( $value ) && [ 'object' ] === array_values( $t ) && ( [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 ) ) ) {
				$attrs[ $key ] = (object) $value;
			}
		}
		return $attrs;
	}

	/**
	 * 區塊放到這個父層合不合規（parent、ancestor、父層的 allowed_blocks）。
	 *
	 * @param array<int, array<string, mixed>> $nodes       要放的最外層區塊。
	 * @param string                           $parent_name 父區塊名（最外層＝空字串）。
	 * @param string[]                         $ancestors   祖先區塊名（含父層）。
	 * @return true|\WP_Error
	 */
	private static function check_placement( array $nodes, string $parent_name, array $ancestors ) {
		$registry = \WP_Block_Type_Registry::get_instance();
		$parent   = '' !== $parent_name ? $registry->get_registered( $parent_name ) : null;
		foreach ( $nodes as $node ) {
			$name = (string) $node['name'];
			$type = $registry->get_registered( $name );
			if ( $type instanceof \WP_Block_Type ) {
				if ( is_array( $type->parent ) && [] !== $type->parent && ! in_array( $parent_name, $type->parent, true ) ) {
					return new \WP_Error( 'ys_mcp_block_parent', 'wp:' . $name . ' 只能直接放在 ' . implode( '、', $type->parent ) . ' 裡面。' );
				}
				if ( is_array( $type->ancestor ) && [] !== $type->ancestor && [] === array_intersect( $type->ancestor, $ancestors ) ) {
					return new \WP_Error( 'ys_mcp_block_ancestor', 'wp:' . $name . ' 只能放在 ' . implode( '、', $type->ancestor ) . ' 裡面（任何一層）。' );
				}
			}
			if ( $parent instanceof \WP_Block_Type && property_exists( $parent, 'allowed_blocks' ) && is_array( $parent->allowed_blocks ) && [] !== $parent->allowed_blocks && ! in_array( $name, $parent->allowed_blocks, true ) ) {
				return new \WP_Error( 'ys_mcp_block_not_allowed_here', 'wp:' . $parent_name . ' 裡面只能放 ' . implode( '、', $parent->allowed_blocks ) . '。' );
			}
		}
		return true;
	}

	/* ───────────── 位置 ───────────── */

	/**
	 * 插入（或移動）的目的地：偏移量、父層、祖先。
	 *
	 * @param string                           $content 原文。
	 * @param array<int, array<string, mixed>> $tree    區塊樹。
	 * @param array<string, mixed>             $input   輸入（parent_path、index、after_path）。
	 * @return array{offset: int, parent_path: string, parent_name: string, ancestors: string[], label: string}|\WP_Error
	 */
	private static function destination( string $content, array $tree, array $input ) {
		$after = trim( (string) ( $input['after_path'] ?? '' ) );
		if ( '' !== $after ) {
			if ( ( isset( $input['parent_path'] ) && '' !== (string) $input['parent_path'] ) || isset( $input['index'] ) ) {
				return new \WP_Error( 'ys_mcp_block_where', 'after_path 不能和 parent_path／index 一起給。' );
			}
			$node = YSGsBlockText::find( $tree, '', $after );
			if ( null === $node ) {
				return new \WP_Error( 'ys_mcp_block_not_found', '找不到 after_path ' . mb_substr( $after, 0, 40 ) . ' 的區塊。' );
			}
			$parent_path = false === strrpos( $after, '.' ) ? '' : substr( $after, 0, (int) strrpos( $after, '.' ) );
			return [
				'offset'      => (int) $node['end'],
				'parent_path' => $parent_path,
				'parent_name' => self::parent_name( $tree, $after ),
				'ancestors'   => self::ancestors( $tree, $after ),
				'label'       => $after . ' 之後',
			];
		}
		$parent_path = trim( (string) ( $input['parent_path'] ?? '' ) );
		$index       = isset( $input['index'] ) && is_numeric( $input['index'] ) ? max( 0, (int) $input['index'] ) : null;
		if ( '' === $parent_path ) {
			if ( null !== $index && $index < count( $tree ) ) {
				$offset = (int) $tree[ $index ]['start'];
			} else {
				$offset = [] === $tree ? strlen( rtrim( $content ) ) : (int) $tree[ count( $tree ) - 1 ]['end'];
			}
			return [
				'offset'      => $offset,
				'parent_path' => '',
				'parent_name' => '',
				'ancestors'   => [],
				'label'       => '最外層第 ' . ( null === $index ? count( $tree ) : min( $index, count( $tree ) ) ) . ' 個',
			];
		}
		$parent = YSGsBlockText::find( $tree, '', $parent_path );
		if ( null === $parent ) {
			return new \WP_Error( 'ys_mcp_block_not_found', '找不到 parent_path ' . mb_substr( $parent_path, 0, 40 ) . ' 的區塊。' );
		}
		if ( $parent['void'] ) {
			return new \WP_Error( 'ys_mcp_block_void', 'wp:' . $parent['name'] . ' 是自閉合區塊，不能放子區塊。' );
		}
		$children = (array) $parent['children'];
		if ( null !== $index && $index < count( $children ) ) {
			$offset = (int) $children[ $index ]['start'];
		} elseif ( [] !== $children ) {
			$offset = (int) $children[ count( $children ) - 1 ]['end'];
		} else {
			// 空的容器：放在它最後一個結尾標籤之前（例 <div class="wp-block-group"></div> 的 </div> 前）。
			$inner  = substr( $content, (int) $parent['opener_end'], (int) $parent['closer_start'] - (int) $parent['opener_end'] );
			$pos    = strrpos( $inner, '</' );
			$offset = false === $pos ? (int) $parent['closer_start'] : (int) $parent['opener_end'] + (int) $pos;
		}
		return [
			'offset'      => $offset,
			'parent_path' => $parent_path,
			'parent_name' => (string) $parent['name'],
			'ancestors'   => array_merge( self::ancestors( $tree, $parent_path ), [ (string) $parent['name'] ] ),
			'label'       => $parent_path . ' 裡第 ' . ( null === $index ? count( $children ) : min( $index, count( $children ) ) ) . ' 個',
		];
	}

	/**
	 * 某路徑的父區塊名（最外層＝空字串）。
	 *
	 * @param array<int, array<string, mixed>> $tree 區塊樹。
	 * @param string                           $path 路徑。
	 */
	private static function parent_name( array $tree, string $path ): string {
		$pos = strrpos( $path, '.' );
		if ( false === $pos ) {
			return '';
		}
		$parent = YSGsBlockText::find( $tree, '', substr( $path, 0, $pos ) );
		return null === $parent ? '' : (string) $parent['name'];
	}

	/**
	 * 某路徑的全部祖先區塊名（不含自己）。
	 *
	 * @param array<int, array<string, mixed>> $tree 區塊樹。
	 * @param string                           $path 路徑。
	 * @return string[]
	 */
	private static function ancestors( array $tree, string $path ): array {
		$parts = explode( '.', $path );
		array_pop( $parts );
		$out = [];
		$cur = '';
		foreach ( $parts as $part ) {
			$cur  = '' === $cur ? $part : $cur . '.' . $part;
			$node = YSGsBlockText::find( $tree, '', $cur );
			if ( null !== $node ) {
				$out[] = (string) $node['name'];
			}
		}
		return $out;
	}

	/**
	 * 在 offset 插入一段區塊文字（最外層前後加空行，裡面加換行）。
	 *
	 * @param string $content 原文。
	 * @param int    $offset  位置。
	 * @param string $text    區塊文字。
	 * @param bool   $top     是否最外層。
	 */
	private static function splice( string $content, int $offset, string $text, bool $top ): string {
		$sep = $top ? "\n\n" : "\n";
		return substr( $content, 0, $offset ) . $sep . trim( $text ) . $sep . substr( $content, $offset );
	}

	/**
	 * 拿掉一段（連同後面多出來的空行）。
	 *
	 * @param string $content 原文。
	 * @param int    $start   起點。
	 * @param int    $end     終點。
	 */
	private static function remove_range( string $content, int $start, int $end ): string {
		$after = substr( $content, $end );
		$after = (string) preg_replace( '/^\R{1,2}/', '', $after );
		return substr( $content, 0, $start ) . $after;
	}

	/**
	 * 區塊註解之外的文字（freeform）。
	 *
	 * @param string                           $content 原文。
	 * @param array<int, array<string, mixed>> $tree    最外層區塊。
	 */
	private static function outside_text( string $content, array $tree ): string {
		$out    = '';
		$cursor = 0;
		foreach ( $tree as $node ) {
			$out   .= substr( $content, $cursor, (int) $node['start'] - $cursor );
			$cursor = (int) $node['end'];
		}
		return $out . substr( $content, $cursor );
	}

	/**
	 * 任何一段區塊內容的樹（Navigation 工具共用）。
	 *
	 * @param string $content 內容。
	 * @param int    $chars   HTML 最多幾個字。
	 * @return array{blocks: array<int, array<string, mixed>>, block_count: int, truncated: bool}|\WP_Error
	 */
	public static function export_tree( string $content, int $chars = self::DEFAULT_HTML_CHARS ) {
		$tree = YSGsBlockText::tokenize( $content );
		if ( is_wp_error( $tree ) ) {
			return $tree;
		}
		$count = 0;
		$cut   = false;
		return [
			'blocks'      => self::export_nodes( $content, $tree, $chars, $count, $cut ),
			'block_count' => YSGsBlockText::count( $tree ),
			'truncated'   => $cut,
		];
	}

	/**
	 * 新寫的一段區塊標記能不能用（Navigation 工具共用；不限一個區塊）。
	 *
	 * @param string $markup 標記。
	 * @return array{tree: array<int, array<string, mixed>>, warnings: string[]}|\WP_Error
	 */
	public static function check_new_markup( string $markup, string $old = '' ) {
		// 0.3.0-beta.9：不安全 HTML（跟舊內容比，舊的只警告）；屬性也跟舊內容逐塊比。
		$unsafe = YSHtmlGuard::check_document( $markup, $old, 'markup' );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		$check = self::check_markup( $markup, false, true, $old );
		if ( is_array( $check ) ) {
			$check['warnings'] = array_values( array_unique( array_merge( $unsafe, $check['warnings'] ) ) );
		}
		return $check;
	}

	/**
	 * 區塊樹 → 輸出格式。
	 *
	 * @param string                           $content 原文。
	 * @param array<int, array<string, mixed>> $nodes   節點。
	 * @param int                              $chars   HTML 最多幾個字。
	 * @param int                              $count   已輸出幾個（累加）。
	 * @param bool                             $cut     是否截斷（累加）。
	 * @return array<int, array<string, mixed>>
	 */
	private static function export_nodes( string $content, array $nodes, int $chars, int &$count, bool &$cut ): array {
		$out = [];
		foreach ( $nodes as $node ) {
			if ( $count >= self::MAX_NODES ) {
				$cut = true;
				break;
			}
			++$count;
			$html  = YSGsBlockText::own_html( $content, $node );
			$attrs = '' !== (string) $node['attrs_raw'] && $node['json_ok'] ? YSGsJson::template( (string) $node['attrs_raw'] ) : null;
			$item  = [
				'path'       => (string) $node['path'],
				'name'       => (string) $node['name'],
				'attributes' => null !== $attrs ? $attrs : new \stdClass(),
			];
			if ( ! $node['json_ok'] ) {
				$item['attributes_error'] = '屬性 JSON 解析失敗：' . mb_substr( (string) $node['attrs_raw'], 0, 200 );
			}
			if ( $chars > 0 && '' !== trim( $html ) ) {
				$trim         = trim( $html );
				$item['html'] = mb_strlen( $trim ) > $chars ? mb_substr( $trim, 0, $chars ) . '…' : $trim;
			}
			$text = YSContentWriter::text_preview( $html, 120 );
			if ( '' !== $text ) {
				$item['text'] = $text;
			}
			if ( [] !== $node['children'] ) {
				$item['children'] = self::export_nodes( $content, (array) $node['children'], $chars, $count, $cut );
			}
			$out[] = $item;
		}
		return $out;
	}
}
