<?php
/**
 * core：內容類型、範本、複製、排程、還原、永久刪除、精選圖片、修訂版本（v0.2）
 *
 * 類型一律經 YSPostTools::allowed_post_types()（交易類型、YS CART、結構性類型都不開放）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSPostLifecycleTools {

	/** 複製時不帶過去的 meta。 */
	private const DUPLICATE_SKIP_META = [
		'_edit_lock',
		'_edit_last',
		'_wp_old_slug',
		'_wp_old_date',
		'_wp_trash_meta_status',
		'_wp_trash_meta_time',
		'_wp_desired_post_slug',
		'_wp_trash_meta_comments_status',
		YSPreviewLinks::META,
	];

	/** revision-compare 每個欄位最多回幾行差異。 */
	private const DIFF_MAX_LINES = 200;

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
		$obj     = static function ( array $props, array $required = [] ): array {
			$schema = [
				'type'                 => 'object',
				'properties'           => $props,
				'additionalProperties' => false,
			];
			if ( [] !== $required ) {
				$schema['required'] = $required;
			} else {
				$schema['default'] = [];
			}
			return $schema;
		};
		return [
			'post-types-list'         => [
				'label'        => '列出內容類型',
				'description'  => '列出開放給 YS MCP 的內容類型（文章、頁面、自訂類型）：支援項目、分類法、能不能設上層與範本、可以用 post-meta-update 寫的已註冊欄位與型別。訂單、優惠券、訂閱、YS CART 等交易資料不開放。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => $obj( [] ),
				'execute'      => [ self::class, 'list_types' ],
				'permission'   => static fn() => YSPermission::cap( 'edit_posts', '讀取內容類型' ),
			],
			'post-templates-list'     => [
				'label'        => '列出可用的頁面範本',
				'description'  => '某個內容類型可用的範本（傳統主題的 Template Name 檔案、區塊主題的自訂範本）。用 post-update 的 template 參數套用；空字串＝預設範本。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => $obj(
					[
						'post_type' => [ 'type' => 'string', 'default' => 'page', 'description' => '內容類型，預設 page。' ],
						'post_id'   => [ 'type' => 'integer', 'minimum' => 1, 'description' => '選填：某一篇（有些範本只限特定文章）。' ],
					]
				),
				'execute'      => [ self::class, 'list_templates' ],
				'permission'   => [ YSPostTools::class, 'can_list' ],
			],
			'post-duplicate'          => [
				'label'        => '複製文章或頁面',
				'description'  => '把一篇複製成新的草稿：內容、摘要、分類標籤、自訂欄位、精選圖片、範本、上層頁面都帶過去；編輯鎖、舊網址、垃圾桶紀錄、預覽連結不帶。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'idempotent'   => false,
				'input_schema' => $obj(
					[
						'post_id' => $post_id,
						'title'   => [ 'type' => 'string', 'description' => '新標題；沒給＝原標題加「（複本）」。' ],
					],
					[ 'post_id' ]
				),
				'execute'      => [ self::class, 'duplicate' ],
				'permission'   => [ self::class, 'can_duplicate' ],
			],
			'post-schedule'           => [
				'label'        => '排程發佈',
				'description'  => '把草稿、待審或已排程的內容排在未來某個時間發佈（網站時區）。已發佈的不收（要改發佈時間請用 post-update 的 date）。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'publish_posts',
				'idempotent'   => true,
				'input_schema' => $obj(
					[
						'post_id' => $post_id,
						'date'    => [ 'type' => 'string', 'description' => '發佈時間（網站時區 YYYY-MM-DD HH:MM[:SS]），必須是未來。' ],
					],
					[ 'post_id', 'date' ]
				),
				'execute'      => [ self::class, 'schedule' ],
				'permission'   => [ self::class, 'can_schedule' ],
			],
			'post-restore'            => [
				'label'        => '從垃圾桶還原',
				'description'  => '把垃圾桶裡的內容還原。預設回到草稿（WordPress 的預設行為）；status=previous 回到移進垃圾桶前的狀態（原本是發佈要有發佈權限）。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'idempotent'   => true,
				'input_schema' => $obj(
					[
						'post_id' => $post_id,
						'status'  => [ 'type' => 'string', 'enum' => [ 'draft', 'previous' ], 'default' => 'draft', 'description' => 'draft＝回草稿；previous＝回原狀態。' ],
					],
					[ 'post_id' ]
				),
				'execute'      => [ self::class, 'restore' ],
				'permission'   => [ self::class, 'can_restore' ],
			],
			'post-delete'             => [
				'label'        => '永久刪除（只限垃圾桶）',
				'description'  => '永久刪除一篇已在垃圾桶裡的內容（連同修訂版本與留言，無法復原）。不在垃圾桶的請先用 post-trash。附加的媒體檔不會被刪。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'delete_posts',
				'idempotent'   => true,
				'input_schema' => $obj( [ 'post_id' => $post_id ], [ 'post_id' ] ),
				'execute'      => [ self::class, 'delete' ],
				'permission'   => [ YSPostTools::class, 'can_delete' ],
				'validate'     => [ self::class, 'validate_delete' ],
				'preview'      => [ self::class, 'preview_delete' ],
			],
			'post-featured-image-set' => [
				'label'        => '設定精選圖片',
				'description'  => '設定或移除一篇內容的精選圖片（media_id=0＝移除）。先用 media-upload／media-sideload 上傳或 media-list 找 ID。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'idempotent'   => true,
				'input_schema' => $obj(
					[
						'post_id'  => $post_id,
						'media_id' => [ 'type' => 'integer', 'minimum' => 0, 'description' => '圖片的媒體 ID；0＝移除。' ],
					],
					[ 'post_id', 'media_id' ]
				),
				'execute'      => [ self::class, 'set_featured' ],
				'permission'   => [ YSPostTools::class, 'can_edit' ],
			],
			'revisions-list'          => [
				'label'        => '列出修訂版本',
				'description'  => '列出一篇內容的修訂版本（ID、時間、作者、標題、是否自動儲存）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => $obj(
					[
						'post_id'  => $post_id,
						'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20 ],
						'page'     => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
					],
					[ 'post_id' ]
				),
				'execute'      => [ self::class, 'list_revisions' ],
				'permission'   => [ YSPostTools::class, 'can_edit' ],
			],
			'revision-compare'        => [
				'label'        => '比較修訂版本',
				'description'  => '比較兩個修訂版本（或 current＝目前內容）的標題、內文、摘要，逐行列出差異（每欄最多 200 行）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => $obj(
					[
						'post_id' => $post_id,
						'from'    => [ 'type' => 'string', 'description' => '修訂版 ID，或 current。' ],
						'to'      => [ 'type' => 'string', 'default' => 'current', 'description' => '修訂版 ID，或 current（預設）。' ],
					],
					[ 'post_id', 'from' ]
				),
				'execute'      => [ self::class, 'compare' ],
				'permission'   => [ YSPostTools::class, 'can_edit' ],
			],
			'revision-restore'        => [
				'label'        => '還原修訂版本',
				'description'  => '把內容還原成某個修訂版本（標題、內文、摘要）。還原前會先把目前內容存成一個修訂版本，可以再還原回來。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'idempotent'   => true,
				'input_schema' => $obj(
					[
						'post_id'     => $post_id,
						'revision_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => '修訂版 ID（revisions-list）。' ],
					],
					[ 'post_id', 'revision_id' ]
				),
				'execute'      => [ self::class, 'restore_revision' ],
				'permission'   => [ YSPostTools::class, 'can_edit' ],
				'validate'     => [ self::class, 'validate_restore_revision' ],
			],
		];
	}

	/* ───────────── 權限 ───────────── */

	/**
	 * post-duplicate：原文的 edit_post，加上該類型的 create_posts。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_duplicate( $input = null ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$check = YSPermission::object_cap( 'edit_post', $post->ID, '讀取原文' );
		if ( true !== $check ) {
			return $check;
		}
		$type = get_post_type_object( $post->post_type );
		return YSPermission::cap( $type instanceof \WP_Post_Type ? $type->cap->create_posts : 'edit_posts', '建立新內容' );
	}

	/**
	 * post-schedule：edit_post＋publish_posts。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_schedule( $input = null ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$check = YSPermission::object_cap( 'edit_post', $post->ID, '編輯這篇內容' );
		if ( true !== $check ) {
			return $check;
		}
		$type = get_post_type_object( $post->post_type );
		return YSPermission::cap( $type instanceof \WP_Post_Type ? $type->cap->publish_posts : 'publish_posts', '排程發佈' );
	}

	/**
	 * post-restore：delete_post（WordPress 還原垃圾桶用同一個能力）；回原狀態且原本是發佈時還要 publish_posts。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_restore( $input = null ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$check = YSPermission::object_cap( 'delete_post', $post->ID, '從垃圾桶還原' );
		if ( true !== $check ) {
			return $check;
		}
		if ( 'previous' === YSPostTools::str_arg( $input, 'status', 'draft' ) ) {
			$previous = (string) get_post_meta( $post->ID, '_wp_trash_meta_status', true );
			if ( in_array( $previous, [ 'publish', 'future', 'private' ], true ) ) {
				$type = get_post_type_object( $post->post_type );
				return YSPermission::cap( $type instanceof \WP_Post_Type ? $type->cap->publish_posts : 'publish_posts', '還原成發佈狀態' );
			}
		}
		return true;
	}

	/* ───────────── 執行 ───────────── */

	/**
	 * post-types-list。
	 *
	 * @return array<string, mixed>
	 */
	public static function list_types(): array {
		$items = [];
		foreach ( YSPostTools::allowed_post_types() as $name ) {
			$type = get_post_type_object( $name );
			if ( ! $type instanceof \WP_Post_Type || ! current_user_can( $type->cap->edit_posts ) ) {
				continue;
			}
			$items[] = [
				'name'          => $name,
				'label'         => (string) $type->labels->name,
				'hierarchical'  => (bool) $type->hierarchical,
				'public'        => (bool) $type->public,
				'supports'      => array_keys( get_all_post_type_supports( $name ) ),
				'taxonomies'    => array_values( get_object_taxonomies( $name, 'names' ) ),
				'can_publish'   => current_user_can( $type->cap->publish_posts ),
				'templates'     => array_keys( wp_get_theme()->get_page_templates( null, $name ) ),
				'registered_meta' => YSPostMetaTools::registered_summary( $name ),
			];
		}
		// 後台有畫面的不公開類型（只列名稱，讓 AI 知道它存在但不開放）。
		$closed = array_values( array_filter( YSPostTools::hidden_types(), static fn( string $t ): bool => (bool) ( get_post_type_object( $t )->show_ui ?? false ) ) );
		return array_filter(
			[
				'items'                => $items,
				'closed_private_types' => [] !== $closed ? $closed : null,
				'note'                 => '訂單、退款、優惠券、訂閱、YS CART 與結構性類型（範本、選單、修訂版本）不開放；商品請用 WooCommerce 或 YS CART 工具包。'
					. ( [] !== $closed ? 'closed_private_types 是不公開的自訂類型（前台看不到，常是表單收到的姓名、電話、Email），預設不開放給任何工具；模組要開放請在 ys_mcp_module_profile 宣告 open_post_types。' : '' ),
			],
			static fn( $v ) => null !== $v
		);
	}

	/**
	 * post-templates-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_templates( $input = null ) {
		$type = YSPostTools::type_object( YSPostTools::str_arg( $input, 'post_type', 'page' ) );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		$post    = null;
		$post_id = YSPermission::int_arg( $input, 'post_id' );
		if ( $post_id > 0 ) {
			$post = YSPostTools::resolve( $input );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			if ( ! current_user_can( 'edit_post', $post->ID ) ) {
				return YSPermission::deny( 'edit_post #' . $post->ID, '讀取這篇內容' );
			}
		}
		$templates = wp_get_theme()->get_page_templates( $post, $type->name );
		$items     = [
			[
				'template' => '',
				'name'     => '預設範本',
			],
		];
		foreach ( $templates as $file => $name ) {
			$items[] = [
				'template' => (string) $file,
				'name'     => (string) $name,
			];
		}
		return [
			'post_type'   => $type->name,
			'block_theme' => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme(),
			'items'       => $items,
			'current'     => $post instanceof \WP_Post ? (string) get_page_template_slug( $post ) : null,
		];
	}

	/**
	 * post-duplicate。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function duplicate( $input = null ) {
		$source = YSPostTools::resolve( $input );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		if ( 'trash' === $source->post_status ) {
			return new \WP_Error( 'ys_mcp_post_trashed', '這篇在垃圾桶裡，請先還原再複製。' );
		}
		$title = trim( YSPostTools::str_arg( $input, 'title' ) );
		if ( '' === $title ) {
			$title = $source->post_title . '（複本）';
		}
		// 0.3.0-beta.9：新標題跑不安全 HTML 檢查（跟原文的標題比：沿用原標題裡就有的只警告）；
		// 內文、摘要照原文複製，原文就有的不安全 HTML 只警告（「既有內容含不安全 HTML」），不擋複製。
		$unsafe = \YangSheep\MCP\Security\YSHtmlGuard::check_document( $title, (string) $source->post_title, 'title' );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		$copy_warnings = array_merge(
			$unsafe,
			\YangSheep\MCP\Security\YSHtmlGuard::check_document( (string) $source->post_content, (string) $source->post_content, 'content' ),
			\YangSheep\MCP\Security\YSHtmlGuard::check_document( (string) $source->post_excerpt, (string) $source->post_excerpt, 'excerpt' )
		);
		$postarr = [
			'post_type'      => $source->post_type,
			'post_status'    => 'draft',
			'post_title'     => $title,
			'post_content'   => (string) $source->post_content,
			'post_excerpt'   => (string) $source->post_excerpt,
			'post_parent'    => (int) $source->post_parent,
			'menu_order'     => (int) $source->menu_order,
			'comment_status' => $source->comment_status,
			'ping_status'    => $source->ping_status,
			'post_password'  => $source->post_password,
			'post_author'    => get_current_user_id(),
		];
		$new_id  = wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $new_id ) ) {
			return $new_id;
		}
		$new_id = (int) $new_id;
		$stored = YSContentWriter::stored_content( $new_id );
		if ( ! YSContentWriter::readback_matches( (string) $source->post_content, $stored ) ) {
			wp_delete_post( $new_id, true );
			return YSContentWriter::kses_error( (string) $source->post_content, $stored );
		}

		// 分類法。
		foreach ( get_object_taxonomies( $source->post_type, 'names' ) as $taxonomy ) {
			$ids = wp_get_object_terms( $source->ID, $taxonomy, [ 'fields' => 'ids' ] );
			if ( ! is_wp_error( $ids ) && [] !== $ids ) {
				wp_set_object_terms( $new_id, array_map( 'intval', $ids ), $taxonomy, false );
			}
		}
		// 自訂欄位（含精選圖片 _thumbnail_id、範本 _wp_page_template）。
		$copied = 0;
		$metas  = [];
		foreach ( get_post_meta( $source->ID ) as $key => $values ) {
			$key = (string) $key;
			if ( in_array( $key, self::DUPLICATE_SKIP_META, true ) || 0 === strpos( $key, '_wp_trash_' ) ) {
				continue;
			}
			foreach ( (array) $values as $value ) {
				$metas[ $key ][] = maybe_unserialize( $value );
				add_post_meta( $new_id, $key, wp_slash( maybe_unserialize( $value ) ) );
				++$copied;
			}
		}
		// 1.4.0 補審：複製的自訂欄位也跑會讀資料的短代碼檢查。跟內文、摘要一樣以原文為準（原文就有、原樣複製的只警告）：
		// 參數一個字都沒變，複本讀到的跟原文一樣；擋下來反而不能複製用 ACF、Elementor 短代碼的頁面。
		if ( [] !== $metas ) {
			$meta_warn = \YangSheep\MCP\Security\YSShortcodeGuard::check_value( $metas, $metas, 'meta' );
			if ( is_array( $meta_warn ) ) {
				$copy_warnings = array_merge( $copy_warnings, $meta_warn );
			}
		}
		$post = get_post( $new_id );
		$out  = [
			'message'      => '已複製 #' . $source->ID . ' 成草稿 #' . $new_id . '「' . $title . '」（' . $copied . ' 個自訂欄位值）。',
			'post_id'      => $new_id,
			'source_id'    => $source->ID,
			'edit_url'     => admin_url( 'post.php?post=' . $new_id . '&action=edit' ),
			'preview_url'  => (string) get_preview_post_link( $new_id ),
			'content_hash' => md5( $stored ),
			'post'         => $post instanceof \WP_Post ? YSPostTools::detail( $post, false ) : null,
		];
		if ( [] !== $copy_warnings ) {
			$out['warnings'] = array_values( $copy_warnings );
		}
		return $out;
	}

	/**
	 * post-schedule。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function schedule( $input = null ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! in_array( $post->post_status, [ 'draft', 'pending', 'future' ], true ) ) {
			return new \WP_Error( 'ys_mcp_bad_status', '只能排程草稿、待審或已排程的內容（目前：' . YSPostTools::status_label( $post->post_status ) . '）。已發佈的請用 post-update 改 date。' );
		}
		$date = self::parse_local_date( YSPostTools::str_arg( $input, 'date' ) );
		if ( is_wp_error( $date ) ) {
			return $date;
		}
		$gmt = get_gmt_from_date( $date );
		if ( strtotime( $gmt . ' UTC' ) <= time() + 60 ) {
			return new \WP_Error( 'ys_mcp_date_past', '排程時間要在未來（至少一分鐘後；網站時區 ' . wp_timezone_string() . '）。' );
		}
		$updated = wp_update_post(
			[
				'ID'            => $post->ID,
				'post_status'   => 'future',
				'post_date'     => $date,
				'post_date_gmt' => $gmt,
				'edit_date'     => true,
			],
			true
		);
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		$fresh = get_post( $post->ID );
		if ( ! $fresh instanceof \WP_Post || 'future' !== $fresh->post_status ) {
			return new \WP_Error( 'ys_mcp_schedule_failed', '排程沒有生效（狀態：' . ( $fresh instanceof \WP_Post ? $fresh->post_status : '?' ) . '）。' );
		}
		return [
			'message' => '已排程 #' . $post->ID . ' 在 ' . $fresh->post_date . '（' . wp_timezone_string() . '）發佈。',
			'post_id' => $post->ID,
			'status'  => 'future',
			'date'    => $fresh->post_date,
		];
	}

	/**
	 * post-restore。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function restore( $input = null ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'trash' !== $post->post_status ) {
			return new \WP_Error( 'ys_mcp_not_trashed', '#' . $post->ID . ' 不在垃圾桶裡（目前：' . YSPostTools::status_label( $post->post_status ) . '）。' );
		}
		$previous = (string) get_post_meta( $post->ID, '_wp_trash_meta_status', true );
		$target   = 'previous' === YSPostTools::str_arg( $input, 'status', 'draft' ) && '' !== $previous ? $previous : 'draft';
		$filter   = static fn() => $target;
		add_filter( 'wp_untrash_post_status', $filter, 99 );
		$result = wp_untrash_post( $post->ID );
		remove_filter( 'wp_untrash_post_status', $filter, 99 );
		if ( ! $result ) {
			return new \WP_Error( 'ys_mcp_restore_failed', '無法還原 #' . $post->ID . '（可能被其他外掛擋下）。' );
		}
		$fresh = get_post( $post->ID );
		return [
			'message' => '已還原 #' . $post->ID . '「' . get_the_title( $post ) . '」，狀態：' . YSPostTools::status_label( $fresh instanceof \WP_Post ? $fresh->post_status : $target ) . '。',
			'post_id' => $post->ID,
			'status'  => $fresh instanceof \WP_Post ? $fresh->post_status : $target,
		];
	}

	/**
	 * post-delete 的核准前驗證：存在、在垃圾桶裡。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_delete( $input = null ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'trash' !== $post->post_status ) {
			return new \WP_Error( 'ys_mcp_not_trashed', '永久刪除只收垃圾桶裡的內容；#' . $post->ID . ' 目前是' . YSPostTools::status_label( $post->post_status ) . '，請先用 post-trash。' );
		}
		return true;
	}

	/**
	 * post-delete 的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_delete( $input = null ) {
		$checked = self::validate_delete( $input );
		if ( true !== $checked ) {
			return $checked;
		}
		$post      = YSPostTools::resolve( $input );
		$revisions = count( wp_get_post_revisions( $post->ID, [ 'fields' => 'ids' ] ) );
		$comments  = (int) get_comments(
			[
				'post_id' => $post->ID,
				'count'   => true,
				'status'  => 'all',
			]
		);
		$children  = get_children(
			[
				'post_parent' => $post->ID,
				'post_type'   => 'any',
				'post_status' => 'any',
				'fields'      => 'ids',
			]
		);
		$media     = 0;
		$kids      = 0;
		foreach ( (array) $children as $child_id ) {
			if ( 'attachment' === get_post_type( (int) $child_id ) ) {
				++$media;
			} elseif ( 'revision' !== get_post_type( (int) $child_id ) ) {
				++$kids;
			}
		}
		$rows = [
			[ 'label' => __( '永久刪除', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 編號 2: 標題 3: 類型 */ __( '#%1$s「%2$s」（%3$s，垃圾桶）', 'ys-mcp' ), $post->ID, $post->post_title, $post->post_type ), 'tone' => 'danger' ],
			[ 'label' => __( '一起刪除的修訂版本', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 數量 */ __( '%s 個', 'ys-mcp' ), $revisions ) ],
			[ 'label' => __( '一起刪除的留言', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 數量 */ __( '%s 則', 'ys-mcp' ), $comments ), 'tone' => $comments > 0 ? 'warning' : 'normal' ],
		];
		if ( $kids > 0 ) {
			$rows[] = [ 'label' => __( '子頁面', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 數量 */ __( '%s 個（不會刪，會改掛到上一層）', 'ys-mcp' ), $kids ), 'tone' => 'warning' ];
		}
		if ( $media > 0 ) {
			$rows[] = [ 'label' => __( '附加的媒體', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 數量 */ __( '%s 個（不會刪）', 'ys-mcp' ), $media ) ];
		}
		return [
			'summary'  => sprintf( /* translators: 1: 編號 2: 標題 */ __( '永久刪除 #%1$s「%2$s」', 'ys-mcp' ), $post->ID, mb_substr( $post->post_title, 0, 60 ) ),
			'rows'     => $rows,
			'warnings' => [ __( '永久刪除無法復原。', 'ys-mcp' ) ],
		];
	}

	/**
	 * post-trash 的核准單預覽（v0.1 的工具，W1 補上）：對象、目前狀態，已發佈、首頁、選單用到時提醒。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_trash( $input = null ) {
		$checked = YSPostTools::validate_trash( $input );
		if ( true !== $checked ) {
			return $checked;
		}
		$post     = YSPostTools::resolve( $input );
		$rows     = [
			[ 'label' => __( '移到垃圾桶', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 編號 2: 標題 3: 類型 */ __( '#%1$s「%2$s」（%3$s）', 'ys-mcp' ), $post->ID, $post->post_title, $post->post_type ), 'tone' => 'warning' ],
			[ 'label' => __( '目前狀態', 'ys-mcp' ), 'value' => YSPostTools::status_label( $post->post_status ) ],
		];
		$warnings = [];
		if ( in_array( $post->post_status, [ 'publish', 'private' ], true ) ) {
			$rows[]     = [ 'label' => __( '網址', 'ys-mcp' ), 'value' => (string) get_permalink( $post ) ];
			$warnings[] = __( '這篇已發佈，移到垃圾桶後前台就看不到了。', 'ys-mcp' );
		}
		if ( 'page' === $post->post_type && in_array( $post->ID, [ (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ], true ) ) {
			$warnings[] = __( '這頁是網站的首頁或文章頁，移到垃圾桶會讓首頁設定失效。', 'ys-mcp' );
		}
		$menu_items = get_posts(
			[
				'post_type'      => 'nav_menu_item',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => 50,
				'no_found_rows'  => true,
				'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- 核准預覽，一次性
					[
						'key'   => '_menu_item_object_id',
						'value' => (string) $post->ID,
					],
					[
						'key'   => '_menu_item_type',
						'value' => 'post_type',
					],
				],
			]
		);
		if ( [] !== $menu_items ) {
			$rows[]     = [ 'label' => __( '選單項目', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 數量 */ __( '%s 個指向這篇', 'ys-mcp' ), count( $menu_items ) ), 'tone' => 'warning' ];
			$warnings[] = __( '選單裡指向這篇的項目會跟著消失。', 'ys-mcp' );
		}
		$warnings[] = sprintf( /* translators: %s: 天數 */ __( '可從後台垃圾桶還原；%s 天後自動永久刪除。', 'ys-mcp' ), (int) EMPTY_TRASH_DAYS );
		return [
			'summary'  => sprintf( /* translators: 1: 編號 2: 標題 */ __( '把 #%1$s「%2$s」移到垃圾桶', 'ys-mcp' ), $post->ID, mb_substr( $post->post_title, 0, 60 ) ),
			'rows'     => $rows,
			'warnings' => $warnings,
		];
	}

	/**
	 * post-delete。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete( $input = null ) {
		$checked = self::validate_delete( $input );
		if ( true !== $checked ) {
			return $checked;
		}
		$post   = YSPostTools::resolve( $input );
		$title  = $post->post_title;
		$result = wp_delete_post( $post->ID, true );
		if ( ! $result ) {
			return new \WP_Error( 'ys_mcp_delete_failed', '無法刪除 #' . $post->ID . '（可能被其他外掛擋下）。' );
		}
		return [
			'message' => '已永久刪除 #' . $post->ID . '「' . $title . '」。',
			'post_id' => $post->ID,
			'deleted' => true,
		];
	}

	/**
	 * post-featured-image-set。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function set_featured( $input = null ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! post_type_supports( $post->post_type, 'thumbnail' ) ) {
			return new \WP_Error( 'ys_mcp_no_thumbnail', '這個內容類型不支援精選圖片（' . $post->post_type . '）。' );
		}
		$media = YSPermission::int_arg( $input, 'media_id' );
		if ( 0 === $media ) {
			delete_post_thumbnail( $post->ID );
			return [
				'message'  => '已移除 #' . $post->ID . ' 的精選圖片。',
				'post_id'  => $post->ID,
				'media_id' => 0,
			];
		}
		if ( ! wp_attachment_is_image( $media ) ) {
			return new \WP_Error( 'ys_mcp_bad_media', '媒體 #' . $media . ' 不存在或不是圖片。' );
		}
		set_post_thumbnail( $post->ID, $media );
		if ( (int) get_post_thumbnail_id( $post->ID ) !== $media ) {
			return new \WP_Error( 'ys_mcp_thumbnail_failed', '精選圖片沒有設定成功。' );
		}
		return [
			'message'  => '已把媒體 #' . $media . ' 設為 #' . $post->ID . ' 的精選圖片。',
			'post_id'  => $post->ID,
			'media_id' => $media,
			'url'      => (string) wp_get_attachment_url( $media ),
		];
	}

	/**
	 * revisions-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_revisions( $input = null ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$per_page = max( 1, min( 50, YSPermission::int_arg( $input, 'per_page' ) ?: 20 ) );
		$page     = max( 1, YSPermission::int_arg( $input, 'page' ) ?: 1 );
		$all      = wp_get_post_revisions( $post->ID, [ 'order' => 'DESC' ] );
		$slice    = array_slice( array_values( $all ), ( $page - 1 ) * $per_page, $per_page );
		$items    = [];
		foreach ( $slice as $rev ) {
			if ( ! $rev instanceof \WP_Post ) {
				continue;
			}
			$author  = get_userdata( (int) $rev->post_author );
			$items[] = [
				'id'       => $rev->ID,
				'date'     => $rev->post_modified,
				'author'   => $author instanceof \WP_User ? $author->display_name : '',
				'title'    => $rev->post_title,
				'autosave' => wp_is_post_autosave( $rev ) ? true : false,
				'length'   => strlen( (string) $rev->post_content ),
			];
		}
		return [
			'post_id'      => $post->ID,
			'enabled'      => wp_revisions_enabled( $post ),
			'page'         => $page,
			'per_page'     => $per_page,
			'total'        => count( $all ),
			'items'        => $items,
			'content_hash' => md5( (string) $post->post_content ),
		];
	}

	/**
	 * revision-compare。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function compare( $input = null ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$from = self::revision_or_current( $post, YSPostTools::str_arg( $input, 'from' ) );
		if ( is_wp_error( $from ) ) {
			return $from;
		}
		$to = self::revision_or_current( $post, YSPostTools::str_arg( $input, 'to', 'current' ) );
		if ( is_wp_error( $to ) ) {
			return $to;
		}
		$fields = [];
		foreach ( [ 'post_title' => 'title', 'post_content' => 'content', 'post_excerpt' => 'excerpt' ] as $field => $label ) {
			$a = (string) $from->{$field};
			$b = (string) $to->{$field};
			if ( $a === $b ) {
				continue;
			}
			$fields[ $label ] = self::line_diff( $a, $b );
		}
		return [
			'post_id'   => $post->ID,
			'from'      => $from->ID === $post->ID ? 'current' : $from->ID,
			'to'        => $to->ID === $post->ID ? 'current' : $to->ID,
			'identical' => [] === $fields,
			'changes'   => $fields,
		];
	}

	/**
	 * revision-restore。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function restore_revision( $input = null ) {
		$plan = self::plan_restore_revision( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$post   = $plan['post'];
		$rev    = $plan['rev'];
		$saved  = wp_revisions_enabled( $post ) ? wp_save_post_revision( $post->ID ) : 0;
		$before = is_int( $saved ) ? $saved : YSContentWriter::latest_revision( $post->ID );
		// 1.4.0 複審 D1：還原也是一次存檔（kses、其他外掛的 filter）：存完讀回再檢查會讀資料的短代碼，不過就整列換回還原前。
		// 1.4.0 複審 D2 S5：wp_restore_post_revision 也寫回 meta（核心的 revisioned meta、Elementor 的 _elementor_data 等、ACF 的欄位）：
		// 這些鍵寫入前先記下原始列，存完一起讀回再檢查；不過（文章列或 meta 任一個）就條件換回兩者（資料庫還是這次寫進去的才換）。
		$keys        = self::restored_meta_keys( $post, $rev );
		$meta_before = YSPostRollback::meta_rows( $post->ID, $keys );
		$snap        = YSPostRollback::snapshot( $post->ID );
		if ( null !== $snap ) {
			YSPostRollback::arm(
				$post->ID,
				$snap,
				'文章',
				static fn( array $meta ): string => YSPostRollback::meta_restore_if( $post->ID, $meta_before, $meta ),
				$keys
			);
		}
		$result = wp_restore_post_revision( $rev->ID );
		if ( ! $result || is_wp_error( $result ) ) {
			YSPostRollback::disarm( $post->ID );
			return new \WP_Error( 'ys_mcp_revision_restore_failed', '還原修訂版失敗' . ( is_wp_error( $result ) ? '：' . $result->get_error_message() : '。' ) );
		}
		if ( null !== $snap ) {
			$label      = '文章 #' . $post->ID;
			$text       = null;
			$meta_after = YSPostRollback::meta_rows( $post->ID, $keys );
			$errors     = array_filter(
				[
					YSPostRollback::find(
						$post->ID,
						$snap,
						[
							'post_content' => (string) $rev->post_content,
							'post_title'   => (string) $rev->post_title,
							'post_excerpt' => (string) $rev->post_excerpt,
						],
						$label,
						null,
						$text
					),
					$meta_after === $meta_before ? null : \YangSheep\MCP\Security\YSShortcodeGuard::recheck_stored(
						self::decode_meta( $meta_after ),
						self::decode_meta( $meta_before ),
						self::decode_meta( YSPostRollback::meta_rows( $rev->ID, $keys ) ),
						$label . ' 還原時一起寫回的 meta',
						null,
						get_post( $post->ID ) // 1.4.0 複審 D3：實際執行偵測時 global $post 是這一篇。
					),
				]
			);
			if ( [] !== $errors ) {
				$undo = YSPostRollback::meta_restore_if( $post->ID, $meta_before, $meta_after ) . YSPostRollback::undo( $post->ID, $snap, $text );
				YSPostRollback::disarm( $post->ID );
				return \YangSheep\MCP\Security\YSShortcodeGuard::with_outcome( \YangSheep\MCP\Security\YSShortcodeGuard::combine( ...array_values( $errors ) ), $undo );
			}
			YSPostRollback::disarm( $post->ID );
		}
		$stored = YSContentWriter::stored_content( $post->ID );
		$warn   = YSContentWriter::readback_matches( (string) $rev->post_content, $stored ) ? [] : [ '還原後的內容和修訂版不完全相同（綁定帳號沒有 unfiltered_html，WordPress 存檔時過濾了部分標籤）。' ];
		$warn   = array_values( array_merge( $plan['warnings'], $warn ) );
		return [
			'message'            => '已把 #' . $post->ID . ' 還原成修訂版 #' . $rev->ID . '（' . $rev->post_modified . '）。還原前的內容存成修訂版 #' . (int) $before . '。',
			'post_id'            => $post->ID,
			'revision_id'        => $rev->ID,
			'before_revision_id' => (int) $before,
			'content_hash'       => md5( $stored ),
			'warnings'           => $warn,
		];
	}

	/**
	 * revision-restore 的核准前驗證（0.3.0-beta.10）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_restore_revision( $input = null ) {
		$plan = self::plan_restore_revision( $input );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * revision-restore 的計畫（驗證與執行共用；不寫入）。
	 *
	 * 0.3.0-beta.10：修訂版的標題、內文、摘要跟目前的比（YSHtmlGuard）：目前內容就有的不安全 HTML 只警告，
	 * 修訂版裡有、目前沒有的（還原會重新放回去的）拒收。以前不查，舊修訂版裡的 ‹script› 可以經 MCP 還原回來。
	 * 1.4.0 補審：修訂版的 meta（還原時一起寫回）也查會讀資料的短代碼。
	 *
	 * @param mixed $input 輸入。
	 * @return array{post: \WP_Post, rev: \WP_Post, warnings: string[]}|\WP_Error
	 */
	private static function plan_restore_revision( $input ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'trash' === $post->post_status ) {
			return new \WP_Error( 'ys_mcp_post_trashed', '這篇在垃圾桶裡，請先用 post-restore 還原。' );
		}
		$rev_id = YSPermission::int_arg( $input, 'revision_id' ); // wp_get_post_revision() 參數是傳參考，要先放進變數。
		$rev    = wp_get_post_revision( $rev_id );
		if ( ! $rev instanceof \WP_Post || (int) $rev->post_parent !== $post->ID ) {
			return new \WP_Error( 'ys_mcp_revision_not_found', '找不到這篇的修訂版 #' . YSPermission::int_arg( $input, 'revision_id' ) . '（用 revisions-list 查）。' );
		}
		$warnings = [];
		foreach ( [ 'post_title' => 'title', 'post_content' => 'content', 'post_excerpt' => 'excerpt' ] as $column => $label ) {
			$check = YSHtmlGuard::check_document( (string) $rev->{$column}, (string) $post->{$column}, '修訂版 #' . $rev->ID . ' 的 ' . $label );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			$warnings = array_merge( $warnings, $check );
		}
		// 1.4.0 補審：還原也會寫回修訂版存的 meta（wp_post_revision_meta_keys 登錄的鍵；ACF、Elementor 會把自己的欄位、_elementor_data 存在修訂版、
		// 還原時寫回）。修訂版的 meta 跟目前的值比，檢查會讀資料的短代碼：目前就有的只警告，修訂版裡有、目前沒有的拒收。
		$rev_meta = [];
		$now_meta = [];
		foreach ( get_post_meta( $rev->ID ) as $key => $values ) {
			$key              = (string) $key;
			$rev_meta[ $key ] = array_map( 'maybe_unserialize', (array) $values );
			$now_meta[ $key ] = get_post_meta( $post->ID, $key, false );
		}
		if ( [] !== $rev_meta ) {
			$check = \YangSheep\MCP\Security\YSShortcodeGuard::check_value( $rev_meta, $now_meta, '修訂版 #' . $rev->ID . ' 的 meta' );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			$warnings = array_merge( $warnings, $check );
		}
		return [
			'post'     => $post,
			'rev'      => $rev,
			'warnings' => $warnings,
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 1.4.0 複審 D2 S5：wp_restore_post_revision 可能寫回的 meta 鍵：修訂版上有的鍵（Elementor、ACF 照修訂版複製）加上這個類型的
	 * revisioned meta（核心會整個鍵換成修訂版的，修訂版沒有就刪掉）。編輯鎖、Elementor 自己會重產的 CSS 與元素快取不算。
	 *
	 * @param \WP_Post $post 文章。
	 * @param \WP_Post $rev  修訂版。
	 * @return string[]
	 */
	private static function restored_meta_keys( \WP_Post $post, \WP_Post $rev ): array {
		$keys = array_map( 'strval', array_keys( (array) get_post_meta( $rev->ID ) ) );
		if ( function_exists( 'wp_post_revision_meta_keys' ) ) {
			$keys = array_merge( $keys, array_map( 'strval', (array) wp_post_revision_meta_keys( $post->post_type ) ) );
		}
		return array_values( array_diff( array_unique( $keys ), [ '_edit_lock', '_edit_last', '_elementor_css', '_elementor_element_cache' ] ) );
	}

	/**
	 * meta 原始列解序列化（短代碼檢查用）。
	 *
	 * @param array<string, array<int, string|null>> $rows YSPostRollback::meta_rows()（1.4.0 複審 D3：NULL 的列是 null）。
	 * @return array<string, array<int, mixed>>
	 */
	private static function decode_meta( array $rows ): array {
		return array_map( static fn( array $values ): array => array_map( 'maybe_unserialize', $values ), $rows );
	}

	/**
	 * 網站時區的日期字串 → Y-m-d H:i:s。
	 *
	 * @param string $raw 輸入。
	 * @return string|\WP_Error
	 */
	public static function parse_local_date( string $raw ) {
		$date = str_replace( 'T', ' ', trim( $raw ) );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $date ) ) {
			return new \WP_Error( 'ys_mcp_bad_date', '日期格式要是 YYYY-MM-DD HH:MM[:SS]（網站時區）。' );
		}
		if ( 16 === strlen( $date ) ) {
			$date .= ':00';
		}
		$dt = \DateTime::createFromFormat( 'Y-m-d H:i:s', $date, wp_timezone() );
		if ( ! $dt || $dt->format( 'Y-m-d H:i:s' ) !== $date ) {
			return new \WP_Error( 'ys_mcp_bad_date', '不是有效的日期時間：' . $date . '。' );
		}
		return $date;
	}

	/**
	 * 修訂版或目前內容。
	 *
	 * @param \WP_Post $post 文章。
	 * @param string   $ref  修訂版 ID 或 current。
	 * @return \WP_Post|\WP_Error
	 */
	private static function revision_or_current( \WP_Post $post, string $ref ) {
		if ( 'current' === $ref || '' === $ref ) {
			return $post;
		}
		$rev_id = ctype_digit( $ref ) ? (int) $ref : 0; // wp_get_post_revision() 參數是傳參考，要先放進變數。
		$rev    = $rev_id > 0 ? wp_get_post_revision( $rev_id ) : null;
		if ( ! $rev instanceof \WP_Post || (int) $rev->post_parent !== $post->ID ) {
			return new \WP_Error( 'ys_mcp_revision_not_found', '找不到這篇的修訂版 ' . mb_substr( $ref, 0, 20 ) . '（用 revisions-list 查，或用 current）。' );
		}
		return $rev;
	}

	/**
	 * 逐行差異（用 WordPress 內建的 Text_Diff）。
	 *
	 * @param string $a 舊。
	 * @param string $b 新。
	 * @return array<string, mixed>
	 */
	public static function line_diff( string $a, string $b ): array {
		if ( ! class_exists( '\Text_Diff', false ) ) {
			require_once ABSPATH . WPINC . '/Text/Diff.php';
		}
		$lines_a = explode( "\n", str_replace( "\r\n", "\n", $a ) );
		$lines_b = explode( "\n", str_replace( "\r\n", "\n", $b ) );
		$diff    = new \Text_Diff( 'native', [ $lines_a, $lines_b ] );
		$out     = [];
		$count   = 0;
		$added   = 0;
		$removed = 0;
		$line_a  = 1;
		$line_b  = 1;
		foreach ( $diff->getDiff() as $op ) {
			$orig  = is_array( $op->orig ) ? $op->orig : [];
			$final = is_array( $op->final ) ? $op->final : [];
			if ( $op instanceof \Text_Diff_Op_copy ) {
				$line_a += count( $orig );
				$line_b += count( $final );
				continue;
			}
			$removed += count( $orig );
			$added   += count( $final );
			if ( $count < self::DIFF_MAX_LINES ) {
				$out[] = [
					'at'      => $line_a . '→' . $line_b,
					'removed' => array_map( static fn( $l ) => mb_substr( (string) $l, 0, 500 ), array_slice( $orig, 0, 50 ) ),
					'added'   => array_map( static fn( $l ) => mb_substr( (string) $l, 0, 500 ), array_slice( $final, 0, 50 ) ),
				];
				$count += min( 50, count( $orig ) ) + min( 50, count( $final ) );
			}
			$line_a += count( $orig );
			$line_b += count( $final );
		}
		return [
			'lines_added'   => $added,
			'lines_removed' => $removed,
			'hunks'         => $out,
			'truncated'     => $count >= self::DIFF_MAX_LINES,
		];
	}
}
