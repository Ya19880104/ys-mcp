<?php
/**
 * 結構化內容工具：content-models-list、content-get、content-update、content-restore（0.3.0-beta.1）
 *
 * 寫入流程（content-update）：
 *  1. 找文章與模型（交易類型、不公開類型一律當找不到；一個類型有多個模型時要指定 model）。
 *  2. 拿這篇這個模型的寫入鎖（MySQL／MariaDB 的 GET_LOCK，最多等 LOCK_WAIT 秒；拿不到回 ys_mcp_content_busy、不寫入）。
 *     下面 3～9 都在鎖裡做，做完（不管成功失敗）在 finally 放掉。同一個請求裡巢狀再寫同一篇（例如存檔回呼又呼叫 content-update）也回 busy。
 *  3. 樂觀鎖：鎖裡重新讀，expected_hash 要等於目前 meta 原始字串的 md5（content-get 的 content_hash）。
 *  4. 依序套用 ops（YSContentOps）：未宣告的欄位、型別不符、含遮蔽字串一律拒收。
 *  5. 清理：模型有 sanitize 用它（例：ys-product-builder 的 BuilderMetabox::sanitize_blocks），沒有就依 schema 清理改到的欄位。
 *     清理後塊數或型別順序變了＝會弄丟內容，不寫入；欄位被清理改掉、或沒動的區塊被連帶改到，都列成警示。
 *  6. 跟目前內容一樣就不寫。
 *  7. 寫前備份（YS MCP 自己的資料表 ys_mcp_backups，不放 wp_options）；備份存不進去就不寫。
 *  8. 寫入（模型有 save 用它，否則 update_post_meta，格式照原樣）→ 讀回比對 → 模型有 render_preview 時跑一次渲染檢查。
 *     任一步失敗要寫回原字串：只在目前的內容還是這次寫進去的那份時才寫回；已經被別人改過就不蓋掉、留著這次的備份，錯誤訊息附備份編號。
 *  9. 寫入成功才清舊備份（每篇每個模型留最新 20 份）、清這篇的頁面快取，回傳新的 content_hash、新的 uids、備份編號與前台網址。
 *
 * content-restore 一定要給 backup_id（核准單綁定確切的那份備份），流程同上（鎖、鎖裡重讀比對、寫前備份、有條件寫回）；
 * 清舊備份時不刪正在還原的那份。
 *
 * 核准：已發佈（不是草稿、待審）的文章任何改動、或 ops 裡有 delete，一律要核准（approval_when）；content-restore 一律要核准。
 * 核准單預覽列出每個操作的改前改後（長欄位截短）、清理的警示、塊數變化。
 * 編輯鎖（別人正在後台開著這篇）只在執行時檢查，核准前驗證與預覽不看。
 *
 * @package YangSheep\MCP\Tools\Content
 */

namespace YangSheep\MCP\Tools\Content;

use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Tools\Core\YSContentWriter;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\YSCachePurger;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSContentTools {

	/** content-update 的 ability 名稱（備份記錄用）。 */
	public const ABILITY_UPDATE = 'ys-mcp/content-update';

	/** content-restore 的 ability 名稱。 */
	public const ABILITY_RESTORE = 'ys-mcp/content-restore';

	/** 不用核准就能改的狀態（其他狀態＝已發佈、排程、私密：任何改動都要核准）。 */
	public const DRAFT_STATUSES = [ 'draft', 'pending', 'auto-draft' ];

	/** content-get 的 uids 篩選上限。 */
	public const MAX_UIDS = 100;

	/** 核准預覽每一側（改前、改後）的字數上限。 */
	private const PREVIEW_CHARS = 160;

	/** 清理警示最多幾則。 */
	private const MAX_WARNINGS = 15;

	/** 寫入鎖最多等幾秒（GET_LOCK 的 timeout）。 */
	public const LOCK_WAIT = 5;

	/** 0.3.0-beta.12：不安全 HTML 檢查的 url_depth（清單 0 → 區塊 1 → data／style 2 → 欄位值 3）。 */
	private const URL_DEPTH = 3;

	/**
	 * 這個請求已經拿著的寫入鎖（鎖名 => true）。
	 * GET_LOCK 在同一條資料庫連線上可重入（同一個請求再拿一次會直接成功），要自己記才擋得住同一個請求裡的巢狀寫入。
	 *
	 * @var array<string, bool>
	 */
	private static $held = [];

	/* ───────────── 權限 ───────────── */

	/**
	 * content-models-list：edit_posts。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_list( $input = null ) {
		unset( $input );
		return YSPermission::cap( 'edit_posts', '讀取結構化內容模型' );
	}

	/**
	 * content-get：這篇的 edit_post（跟 post-get 一樣）。
	 * 不用 read_post：已發佈的文章 read_post 只要 read，設了密碼的文章也一樣讀得到；結構化內容是編輯用的原始資料，要能改這篇才給讀。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_read( $input = null ) {
		$target = self::resolve( $input );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		return YSPermission::object_cap( 'edit_post', (int) $target['post']->ID, '讀取這篇的結構化內容' );
	}

	/**
	 * content-update、content-restore：這篇的 edit_post。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_edit( $input = null ) {
		$target = self::resolve( $input );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		return YSPermission::object_cap( 'edit_post', (int) $target['post']->ID, '修改這篇的結構化內容' );
	}

	/**
	 * content-update 這一次是不是一定要核准：文章不是草稿或待審（已發佈、排程、私密），或 ops 裡有 delete。
	 * 找不到文章時回 true（只會更嚴；之後的驗證會擋下）。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function update_approval_when( $input = null ): bool {
		$input = is_array( $input ) ? $input : [];
		foreach ( (array) ( $input['ops'] ?? [] ) as $op ) {
			if ( is_array( $op ) && 'delete' === ( $op['op'] ?? '' ) ) {
				return true;
			}
		}
		$post = get_post( YSPermission::int_arg( $input, 'post_id' ) );
		if ( ! $post instanceof \WP_Post ) {
			return true;
		}
		return ! in_array( $post->post_status, self::DRAFT_STATUSES, true );
	}

	/**
	 * content-restore 一律要核准。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function restore_approval_when( $input = null ): bool {
		unset( $input );
		return true;
	}

	/* ───────────── content-models-list ───────────── */

	/**
	 * content-models-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function models_list( $input = null ) {
		$input      = is_array( $input ) ? $input : [];
		$want_model = is_string( $input['model'] ?? null ) ? trim( (string) $input['model'] ) : '';
		$want_type  = is_string( $input['type'] ?? null ) ? trim( (string) $input['type'] ) : '';
		$compact    = ! empty( $input['compact'] );
		$all        = YSContentModels::all();
		if ( '' !== $want_model && ! isset( $all[ $want_model ] ) ) {
			return new \WP_Error( 'ys_mcp_content_no_model', '沒有「' . mb_substr( $want_model, 0, 40 ) . '」這個內容模型。這個站有：' . ( [] === $all ? '（沒有）' : implode( '、', array_keys( $all ) ) ) . '。' );
		}
		$out = [];
		foreach ( $all as $slug => $model ) {
			if ( '' !== $want_model && $slug !== $want_model ) {
				continue;
			}
			$types  = YSContentModels::types( $model );
			$common = YSContentModels::common_style( $model );
			if ( '' !== $want_type ) {
				if ( ! isset( $types[ $want_type ] ) ) {
					if ( '' !== $want_model ) {
						return new \WP_Error( 'ys_mcp_content_undeclared_type', '模型「' . $slug . '」沒有「' . mb_substr( $want_type, 0, 40 ) . '」這個區塊型別。可以用的：' . implode( '、', array_keys( $types ) ) . '。' );
					}
					continue;
				}
				$types = [ $want_type => $types[ $want_type ] ];
			}
			$post_types = [];
			foreach ( $model['post_types'] as $type ) {
				$object       = get_post_type_object( $type );
				$post_types[] = [
					'post_type' => $type,
					'label'     => $object instanceof \WP_Post_Type ? (string) $object->labels->name : $type,
				];
			}
			$export = [];
			foreach ( $types as $type => $def ) {
				$own = array_diff_key( $def['style'], $common );
				$row = [
					'label'      => $def['label'],
					'insertable' => $def['insertable'],
				];
				if ( '' !== $def['description'] ) {
					$row['description'] = $def['description'];
				}
				if ( '' !== $def['hint'] ) {
					$row['hint'] = $def['hint'];
				}
				if ( $compact ) {
					$row['fields'] = array_keys( $def['fields'] );
					if ( [] !== $own ) {
						$row['style_fields'] = array_keys( $own );
					}
				} else {
					$row['fields'] = array_map( [ YSContentSchema::class, 'export_def' ], $def['fields'] );
					if ( [] !== $own ) {
						$row['style_fields'] = array_map( [ YSContentSchema::class, 'export_def' ], $own );
					}
				}
				$export[ $type ] = $row;
			}
			$entry = [
				'model'          => $slug,
				'label'          => $model['label'],
				'description'    => $model['description'],
				'source'         => $model['source'],
				'post_types'     => $post_types,
				'meta_key'       => $model['meta_key'],
				'format'         => $model['format'],
				'persistent_ids' => '' !== (string) $model['keys']['id'],
				'has_style'      => '' !== (string) $model['keys']['style'],
				'sanitize'       => is_callable( $model['sanitize'] ) ? 'model' : 'schema',
				'save'           => is_callable( $model['save'] ) ? 'model' : 'update_post_meta',
				'render_check'   => is_callable( $model['render_preview'] ),
				'types'          => $export,
			];
			if ( [] !== $model['blocked_post_types'] ) {
				$entry['blocked_post_types'] = $model['blocked_post_types'];
			}
			if ( [] !== $common && '' !== (string) $model['keys']['style'] ) {
				$entry['style_fields'] = $compact ? array_keys( $common ) : array_map( [ YSContentSchema::class, 'export_def' ], $common );
			}
			$out[] = $entry;
		}
		return [
			'models' => $out,
			'count'  => count( $out ),
			'hint'   => '讀一篇：content-get（post_id）。改：content-update（post_id、expected_hash、ops）。欄位只收 schema 宣告過的；style_fields 是每個區塊都能用的樣式欄位，型別底下的 style_fields 是那個型別多出來的。',
		];
	}

	/* ───────────── content-get ───────────── */

	/**
	 * content-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$input  = is_array( $input ) ? $input : [];
		$target = self::resolve( $input );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$post   = $target['post'];
		$model  = $target['model'];
		$loaded = YSContentStore::load( $model, (int) $post->ID );
		if ( is_wp_error( $loaded ) ) {
			return $loaded;
		}
		$types   = YSContentModels::types( $model );
		$uids    = YSContentOps::uids( $model, $loaded['items'] );
		$summary = ! empty( $input['summary'] );
		$filter  = [];
		foreach ( array_slice( (array) ( $input['uids'] ?? [] ), 0, self::MAX_UIDS ) as $uid ) {
			if ( is_string( $uid ) && '' !== $uid ) {
				$filter[ $uid ] = true;
			}
		}
		$items = [];
		foreach ( $loaded['items'] as $i => $item ) {
			if ( [] !== $filter && ! isset( $filter[ $uids[ $i ] ] ) ) {
				continue;
			}
			unset( $filter[ $uids[ $i ] ] );
			$type = YSContentOps::type_of( $model, $item );
			$row  = [
				'index' => $i,
				'uid'   => $uids[ $i ],
				'type'  => $type,
				'label' => $types[ $type ]['label'] ?? '（schema 沒有宣告的型別）',
			];
			if ( ! isset( $types[ $type ] ) ) {
				$row['declared'] = false;
			}
			$row['text_preview'] = YSContentOps::text_preview( $model, $item, 120 );
			if ( ! $summary ) {
				$row['data'] = self::object_out( YSContentOps::data_of( $model, $item ) );
				if ( '' !== (string) $model['keys']['style'] ) {
					$row['style'] = self::object_out( YSContentOps::style_of( $model, $item ) );
				}
			}
			$items[] = $row;
		}
		$out = [
			'post'           => self::post_info( $post ),
			'model'          => $model['slug'],
			'model_label'    => $model['label'],
			'meta_key'       => $model['meta_key'],
			'format'         => $model['format'],
			'content_hash'   => $loaded['hash'],
			'has_content'    => $loaded['exists'],
			'count'          => count( $loaded['items'] ),
			'items'          => $items,
			'persistent_ids' => '' !== (string) $model['keys']['id'],
		];
		if ( [] !== $filter ) {
			$out['missing_uids'] = array_keys( $filter );
		}
		if ( ! $out['persistent_ids'] ) {
			$out['uid_note'] = '這個模型不存區塊 ID，uid 是依區塊內容推導的：區塊被改過之後 uid 會變。content-update 成功後用回傳的 uids，或重新 content-get。';
		}
		$extras = self::extras( $model, $post );
		if ( null !== $extras ) {
			$out['extras'] = $extras;
		}
		$out['backups'] = YSContentBackups::list_for( (int) $post->ID, (string) $model['slug'], 5 );
		$out['next']    = 'content-update：post_id、expected_hash（＝content_hash）、ops。'
			. ( in_array( $post->post_status, self::DRAFT_STATUSES, true ) ? 'ops 有 delete 時要核准。' : '這篇已發佈，任何改動都要核准。' );
		return $out;
	}

	/* ───────────── content-update ───────────── */

	/**
	 * content-update 的核准前驗證（與執行共用 plan）。改完跟現在一樣時也回錯，不開沒有意義的核准單。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_update( $input = null ) {
		$plan = self::plan_update( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( $plan['unchanged'] ) {
			return new \WP_Error( 'ys_mcp_content_unchanged', '送來的改動套用並清理之後，跟目前的內容一樣，不用寫入。' );
		}
		return true;
	}

	/**
	 * content-update 的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_update( $input = null ) {
		$plan = self::plan_update( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$post    = $plan['post'];
		$model   = $plan['model'];
		$types   = YSContentModels::types( $model );
		$entries = $plan['applied']['entries'];
		$at      = [];
		foreach ( $entries as $i => $entry ) {
			$at[ $entry['uid'] ] = $i;
		}
		$rows   = [];
		$rows[] = [
			'label' => __( '對象', 'ys-mcp' ),
			'value' => self::post_line( $post ),
			'tone'  => 'normal',
		];
		$rows[] = [
			'label' => __( '內容模型', 'ys-mcp' ),
			'value' => sprintf( /* translators: 1: 模型名稱 2: 代稱 3: meta 鍵 4: 格式 */ __( '%1$s（%2$s，meta %3$s，%4$s）', 'ys-mcp' ), $model['label'], $model['slug'], $model['meta_key'], $model['format'] ),
			'tone'  => 'normal',
		];
		$counts = [];
		foreach ( $plan['applied']['log'] as $n => $entry ) {
			$counts[ $entry['kind'] ] = ( $counts[ $entry['kind'] ] ?? 0 ) + 1;
			$index                    = $at[ $entry['ref'] ] ?? null;
			$after                    = null === $index ? null : $plan['clean'][ $index ];
			$rows[]                   = self::op_row( $n + 1, $entry, $model, $types, $after );
		}
		$rows[] = [
			'label' => __( '區塊數', 'ys-mcp' ),
			'value' => count( $plan['loaded']['items'] ) . ' → ' . count( $plan['clean'] ),
			'tone'  => count( $plan['clean'] ) < count( $plan['loaded']['items'] ) ? 'warning' : 'normal',
		];
		$warnings = [];
		if ( ! in_array( $post->post_status, self::DRAFT_STATUSES, true ) ) {
			$warnings[] = sprintf( /* translators: %s: 文章狀態 */ __( '這篇是「%s」，核准後前台立即生效（寫前會存備份，可用 content-restore 還原）。', 'ys-mcp' ), YSPostTools::status_label( $post->post_status ) );
		}
		if ( $plan['unchanged'] ) {
			$warnings[] = __( '套用並清理之後跟目前的內容一樣，核准後不會寫入。', 'ys-mcp' );
		}
		foreach ( $plan['warnings'] as $warning ) {
			$warnings[] = $warning;
		}
		$words = [ 'update' => __( '更新', 'ys-mcp' ), 'insert' => __( '新增', 'ys-mcp' ), 'move' => __( '移動', 'ys-mcp' ), 'delete' => __( '刪除', 'ys-mcp' ) ];
		$parts = [];
		foreach ( $words as $kind => $word ) {
			if ( isset( $counts[ $kind ] ) ) {
				$parts[] = $word . ' ' . $counts[ $kind ];
			}
		}
		return [
			'summary'  => sprintf( /* translators: 1: 標題 2: 編號 3: 模型名稱 4: 各種操作的數量 */ __( '改「%1$s」（#%2$s）的%3$s區塊：%4$s', 'ys-mcp' ), self::title( $post ), (int) $post->ID, $model['label'], implode( __( '、', 'ys-mcp' ), $parts ) ),
			'rows'     => $rows,
			'warnings' => $warnings,
		];
	}

	/**
	 * content-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$target = self::resolve( $input );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$name = self::acquire( (int) $target['post']->ID, (string) $target['model']['slug'] );
		if ( is_wp_error( $name ) ) {
			return $name;
		}
		try {
			return self::update_locked( $input );
		} finally {
			self::release( $name );
		}
	}

	/**
	 * content-update 在寫入鎖裡的部分：重新讀、比對 expected_hash、套用、寫入。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function update_locked( $input ) {
		$plan = self::plan_update( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$post  = $plan['post'];
		$model = $plan['model'];
		$lock  = self::lock_error( (int) $post->ID );
		if ( null !== $lock ) {
			return $lock;
		}
		if ( $plan['unchanged'] ) {
			return [
				'unchanged'    => true,
				'post'         => self::post_info( $post ),
				'model'        => $model['slug'],
				'content_hash' => $plan['loaded']['hash'],
				'message'      => '套用並清理之後跟目前的內容一樣，沒有寫入。',
			];
		}
		$result = self::commit( $model, $post, $plan['loaded'], $plan['clean'], self::ABILITY_UPDATE );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$changes = [];
		foreach ( $plan['applied']['log'] as $entry ) {
			$change = [
				'op'   => $entry['kind'],
				'uid'  => $entry['uid'],
				'type' => $entry['type'],
			];
			if ( isset( $entry['data'] ) && [] !== $entry['data'] ) {
				$change['data'] = $entry['data'];
			}
			if ( isset( $entry['style'] ) && [] !== $entry['style'] ) {
				$change['style'] = $entry['style'];
			}
			if ( 'insert' === $entry['kind'] ) {
				$change['position'] = $entry['position'];
			}
			if ( 'move' === $entry['kind'] ) {
				$change['from'] = $entry['from'];
				$change['to']   = $entry['to'];
			}
			$changes[] = $change;
		}
		$result['changes'] = $changes;
		if ( [] !== $plan['warnings'] ) {
			$result['warnings'] = array_merge( $result['warnings'] ?? [], $plan['warnings'] );
		}
		return $result;
	}

	/* ───────────── content-restore ───────────── */

	/**
	 * content-restore 的核准前驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_restore( $input = null ) {
		$plan = self::plan_restore( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( $plan['same'] ) {
			return new \WP_Error( 'ys_mcp_content_unchanged', '備份 #' . (int) $plan['backup']['id'] . ' 跟目前的內容一樣，不用還原。' );
		}
		return true;
	}

	/**
	 * content-restore 的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_restore( $input = null ) {
		$plan = self::plan_restore( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$post   = $plan['post'];
		$model  = $plan['model'];
		$types  = YSContentModels::types( $model );
		$backup = $plan['backup'];
		$user   = get_userdata( (int) $backup['user_id'] );
		$list   = static function ( array $items ) use ( $model, $types ): string {
			if ( [] === $items ) {
				return __( '（沒有區塊）', 'ys-mcp' );
			}
			$names = [];
			foreach ( $items as $i => $item ) {
				$type    = YSContentOps::type_of( $model, $item );
				$names[] = sprintf( /* translators: 1: 編號與區塊名稱 2: 內容 */ __( '%1$s：%2$s', 'ys-mcp' ), ( $i + 1 ) . '. ' . ( $types[ $type ]['label'] ?? $type ), YSContentOps::text_preview( $model, $item, 40 ) );
			}
			return implode( "\n", array_slice( $names, 0, 40 ) ) . ( count( $names ) > 40 ? "\n" . sprintf( /* translators: %s: 數量 */ __( '…（共 %s 塊）', 'ys-mcp' ), count( $names ) ) : '' );
		};
		$rows     = [
			[
				'label' => __( '對象', 'ys-mcp' ),
				'value' => self::post_line( $post ),
				'tone'  => 'normal',
			],
			[
				'label' => __( '還原成', 'ys-mcp' ),
				'value' => sprintf(
					$plan['had'] ? /* translators: 1: 備份編號 2: 時間 3: 使用者 4: 工具名稱 */ __( '備份 #%1$s（%2$s，%3$s，%4$s 寫入前存的）', 'ys-mcp' ) : /* translators: 1: 備份編號 2: 時間 3: 使用者 4: 工具名稱 */ __( '備份 #%1$s（%2$s，%3$s，%4$s 寫入前存的）：當時還沒有內容，還原＝刪掉這個 meta', 'ys-mcp' ),
					(int) $backup['id'],
					get_date_from_gmt( (string) $backup['created_at'], 'Y-m-d H:i:s' ),
					$user instanceof \WP_User ? $user->display_name : '—',
					(string) $backup['ability']
				),
				'tone'  => 'warning',
			],
			[
				'label' => __( '區塊數', 'ys-mcp' ),
				'value' => count( $plan['loaded']['items'] ) . ' → ' . count( $plan['items'] ),
				'tone'  => 'normal',
			],
			[
				'label' => __( '目前', 'ys-mcp' ),
				'value' => $list( $plan['loaded']['items'] ),
				'tone'  => 'normal',
			],
			[
				'label' => __( '還原後', 'ys-mcp' ),
				'value' => $list( $plan['items'] ),
				'tone'  => 'normal',
			],
		];
		$warnings = array_merge( [ __( '還原前會先把目前的內容另存一份備份，之後可以再還原回來。', 'ys-mcp' ) ], $plan['warnings'] );
		if ( ! in_array( $post->post_status, self::DRAFT_STATUSES, true ) ) {
			$warnings[] = sprintf( /* translators: %s: 文章狀態 */ __( '這篇是「%s」，核准後前台立即生效。', 'ys-mcp' ), YSPostTools::status_label( $post->post_status ) );
		}
		if ( $plan['same'] ) {
			$warnings[] = __( '這份備份跟目前的內容一樣，核准後不會寫入。', 'ys-mcp' );
		}
		return [
			'summary'  => sprintf( /* translators: 1: 標題 2: 編號 3: 模型名稱 4: 備份編號 */ __( '把「%1$s」（#%2$s）的%3$s區塊還原成備份 #%4$s', 'ys-mcp' ), self::title( $post ), (int) $post->ID, $model['label'], (int) $backup['id'] ),
			'rows'     => $rows,
			'warnings' => $warnings,
		];
	}

	/**
	 * content-restore。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function restore( $input = null ) {
		$target = self::resolve( $input );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$name = self::acquire( (int) $target['post']->ID, (string) $target['model']['slug'] );
		if ( is_wp_error( $name ) ) {
			return $name;
		}
		try {
			return self::restore_locked( $input );
		} finally {
			self::release( $name );
		}
	}

	/**
	 * content-restore 在寫入鎖裡的部分。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function restore_locked( $input ) {
		$plan = self::plan_restore( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$post   = $plan['post'];
		$model  = $plan['model'];
		$loaded = $plan['loaded'];
		$lock   = self::lock_error( (int) $post->ID );
		if ( null !== $lock ) {
			return $lock;
		}
		if ( $plan['same'] ) {
			return [
				'unchanged'    => true,
				'post'         => self::post_info( $post ),
				'content_hash' => $loaded['hash'],
				'message'      => '備份跟目前的內容一樣，沒有寫入。',
			];
		}
		$backup_id = YSContentBackups::create( (int) $post->ID, (string) $model['slug'], (string) $model['meta_key'], $loaded['exists'], $loaded['raw'], self::ABILITY_RESTORE );
		if ( is_wp_error( $backup_id ) ) {
			return $backup_id;
		}
		$raw = (string) $plan['backup']['raw_value'];
		if ( ! $plan['had'] ) {
			$ok = YSContentStore::put_raw( $model, (int) $post->ID, false, '' );
		} elseif ( is_callable( $model['save'] ) ) {
			$written = YSContentStore::write( $model, (int) $post->ID, $plan['items'], $loaded['raw'] );
			$after   = is_wp_error( $written ) ? $written : YSContentStore::load( $model, (int) $post->ID );
			$ok      = ! is_wp_error( $after ) && YSContentOps::loose( $after['items'] ) === YSContentOps::loose( $plan['items'] );
		} else {
			$ok = YSContentStore::put_raw( $model, (int) $post->ID, true, $raw );
		}
		// 這次寫進去之後的樣子（之後要寫回時，用它判斷內容是不是又被別人改過）。
		$ours = YSContentStore::read_raw( (int) $post->ID, (string) $model['meta_key'] );
		if ( ! $ok ) {
			return self::rollback( $model, $post, $loaded, $ours, $backup_id, 'ys_mcp_content_restore_failed', '還原後讀回的內容跟備份不一樣。' );
		}
		$render = self::render_check( $model, $post, $plan['items'] );
		if ( is_wp_error( $render ) ) {
			return self::rollback( $model, $post, $loaded, $ours, $backup_id, $render->get_error_code(), $render->get_error_message() );
		}
		YSContentBackups::mark_restored( (int) $plan['backup']['id'] );
		YSContentBackups::prune( (int) $post->ID, (string) $model['slug'], (int) $plan['backup']['id'] );
		YSCachePurger::on_post( (int) $post->ID );
		$now = YSContentStore::read_raw( (int) $post->ID, (string) $model['meta_key'] );
		$out = [
			'ok'             => true,
			'post'           => self::post_info( $post ),
			'model'          => $model['slug'],
			'restored_from'  => (int) $plan['backup']['id'],
			'content_hash'   => YSContentStore::hash( $now['raw'] ),
			'previous_hash'  => $loaded['hash'],
			'byte_identical' => $now['exists'] === $plan['had'] && $now['raw'] === ( $plan['had'] ? $raw : '' ),
			'backup_id'      => $backup_id,
			'count'          => count( $plan['items'] ),
			'uids'           => self::uid_list( $model, $plan['items'] ),
			'message'        => '已還原。還原前的內容存成備份 #' . $backup_id . '，要反悔可以再用 content-restore 指定這個 backup_id。',
		];
		if ( null !== $render ) {
			$out['render_check'] = $render;
		}
		if ( [] !== $plan['warnings'] ) {
			$out['warnings'] = $plan['warnings'];
		}
		return $out;
	}

	/* ───────────── 計畫 ───────────── */

	/**
	 * 0.3.0-beta.12：不安全 HTML 檢查的純文字路徑：每個區塊的型別宣告成 text／richtext（或每筆是 text／richtext 的 list）、
	 * 鍵名也是純文字（title、text、desc、notes…，YSHtmlGuard::text_key）的 data 欄位（[ 第幾個, data 鍵, 欄位 ]，清單再加 '*'）。
	 * 兩個條件都要：型別是模型自己說的、鍵名是第二道訊號
	 * （宣告成 text 的 link 欄位照看網址）。依據：ys-product-builder（d0a8c27）的 BlockRenderer 把這類欄位用 esc_html()／
	 * 只留 br、strong 的 wp_kses() 輸出，不放進 href、src。內容模型存在模型的 meta 裡（陣列或 JSON 字串），區塊綁定拿到的是整份，不是單一欄位。
	 *
	 * @param array<string, mixed> $model 模型。
	 * @param mixed                $items 區塊清單。
	 * @return array<int, array<int, string|int>>
	 */
	private static function text_paths( array $model, $items ): array {
		if ( ! is_array( $items ) ) {
			return [];
		}
		$types     = YSContentModels::types( $model );
		$type_key  = (string) ( $model['keys']['type'] ?? 'type' );
		$data_key  = (string) ( $model['keys']['data'] ?? 'data' );
		$paths     = [];
		foreach ( $items as $i => $item ) {
			$item = is_object( $item ) ? (array) $item : $item;
			if ( ! is_array( $item ) || ! is_string( $item[ $type_key ] ?? null ) ) {
				continue;
			}
			foreach ( (array) ( $types[ $item[ $type_key ] ]['fields'] ?? [] ) as $field => $def ) {
				if ( ! YSHtmlGuard::text_key( (string) $field ) ) {
					continue;
				}
				$kind = (string) ( $def['type'] ?? '' );
				if ( in_array( $kind, [ 'text', 'richtext' ], true ) ) {
					$paths[] = [ (string) $i, $data_key, (string) $field ];
				} elseif ( 'list' === $kind && in_array( (string) ( $def['items']['type'] ?? '' ), [ 'text', 'richtext' ], true ) ) {
					$paths[] = [ (string) $i, $data_key, (string) $field, '*' ]; // 文字清單（例 notes）的每一筆。
				}
			}
		}
		return $paths;
	}

	/**
	 * content-update 的計畫（驗證、預覽、執行共用；不寫入）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function plan_update( $input ) {
		$input  = is_array( $input ) ? $input : [];
		$target = self::resolve( $input );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$post  = $target['post'];
		$model = $target['model'];
		if ( 'trash' === $post->post_status ) {
			return new \WP_Error( 'ys_mcp_post_trashed', '這篇在垃圾桶裡，請先用 post-restore 還原。' );
		}
		$loaded = YSContentStore::load( $model, (int) $post->ID );
		if ( is_wp_error( $loaded ) ) {
			return $loaded;
		}
		$changed = self::hash_error( $input, $loaded['hash'] );
		if ( null !== $changed ) {
			return $changed;
		}
		$ops     = isset( $input['ops'] ) && is_array( $input['ops'] ) ? array_values( $input['ops'] ) : [];
		$applied = YSContentOps::apply( $model, $loaded['items'], $ops );
		if ( is_wp_error( $applied ) ) {
			return $applied;
		}
		$clean = self::sanitize( $model, (int) $post->ID, $applied['entries'] );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		// 0.3.0-beta.9：不安全 HTML 檢查（YSHtmlGuard，嚴格）看送來的資料（清理前）：一律拒收、不靠 sanitize 偷偷拿掉
		// （模型的 sanitize 不一定會清，模組前台可能原樣輸出）。跟寫入前的資料比：原本就有的只警告，這次的 ops 新寫進去的拒收。
		// 0.3.0-beta.12：區塊的欄位值（第 3 層：清單 → 區塊 → data／style → 欄位）不管鍵名都看危險網址（url_depth 3），
		// 只有模型宣告成 text／richtext、鍵名也是純文字的欄位不看（text_paths()）。
		$items  = array_column( $applied['entries'], 'item' );
		$unsafe = YSHtmlGuard::check_value( $items, $loaded['items'], 'data', false, self::URL_DEPTH, self::text_paths( $model, $items ) );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		// 0.3.0-beta.10：清理（模型的 sanitize）之後才是要存的資料：再跟寫入前的資料比一次
		// （清理可能把拆開的字串接成新的標籤或屬性，例如拿掉中間的標籤）。
		$after = YSHtmlGuard::check_value( $clean, $loaded['items'], 'data', false, self::URL_DEPTH, self::text_paths( $model, $clean ) );
		if ( is_wp_error( $after ) ) {
			return $after;
		}
		return [
			'post'      => $post,
			'model'     => $model,
			'loaded'    => $loaded,
			'applied'   => $applied,
			'clean'     => $clean,
			'warnings'  => array_values( array_unique( array_merge( self::sanitize_warnings( $model, $applied['entries'], $clean ), $unsafe, $after ) ) ),
			'unchanged' => YSContentOps::loose( $clean ) === YSContentOps::loose( $loaded['items'] ),
		];
	}

	/**
	 * content-restore 的計畫。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function plan_restore( $input ) {
		$input  = is_array( $input ) ? $input : [];
		$target = self::resolve( $input );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$post  = $target['post'];
		$model = $target['model'];
		if ( 'trash' === $post->post_status ) {
			return new \WP_Error( 'ys_mcp_post_trashed', '這篇在垃圾桶裡，請先用 post-restore 還原。' );
		}
		$loaded = YSContentStore::load( $model, (int) $post->ID );
		if ( is_wp_error( $loaded ) ) {
			return $loaded;
		}
		$changed = self::hash_error( $input, $loaded['hash'] );
		if ( null !== $changed ) {
			return $changed;
		}
		// 一定要指定備份：核准單只綁定輸入，沒給 backup_id 時「最新的一份」在核准後可能換成別份，核准的就不是執行的。
		$backup_id = YSPermission::int_arg( $input, 'backup_id' );
		if ( $backup_id <= 0 ) {
			return new \WP_Error( 'ys_mcp_content_backup_required', '請用 backup_id 指定要還原哪一份備份（content-get 的 backups 列出可用的，第一筆是最新的）。核准單綁定確切的那份備份，不接受「最新的一份」。' );
		}
		$backup = YSContentBackups::find( $backup_id, (int) $post->ID, (string) $model['slug'] );
		if ( null === $backup ) {
			return new \WP_Error(
				'ys_mcp_content_no_backup',
				'找不到備份 #' . $backup_id . '（要是這篇、這個模型的備份；備份每篇只留最新 ' . YSContentBackups::KEEP_PER_POST . ' 份、最多 ' . YSContentBackups::KEEP_DAYS . ' 天）。content-get 的 backups 列出可用的。'
			);
		}
		$had   = 1 === (int) $backup['had_value'];
		$raw   = (string) $backup['raw_value'];
		$items = $had ? YSContentStore::decode( (string) $model['format'], $raw ) : [];
		if ( is_wp_error( $items ) ) {
			return new \WP_Error( 'ys_mcp_content_backup_unreadable', '備份 #' . (int) $backup['id'] . ' 的內容解不開（' . $items->get_error_message() . '）。模型的格式可能改過，不能還原。' );
		}
		// 0.3.0-beta.11：備份裡的資料也跑不安全 HTML 檢查（同 post-revision-restore 的 plan_restore_revision）：跟目前的內容比，
		// 目前就有的只警告；目前沒有、只在備份裡的拒收（以前直接寫回，備份可以把清掉的不安全 HTML 帶回來）。
		// validate_restore()（核准前）、preview_restore()、restore() 都經過這裡。
		$warnings = [];
		if ( [] !== $items ) {
			$unsafe = YSHtmlGuard::check_value( $items, $loaded['items'], 'data', false, self::URL_DEPTH, self::text_paths( $model, $items ) );
			if ( is_wp_error( $unsafe ) ) {
				return $unsafe;
			}
			$warnings = $unsafe;
		}
		return [
			'post'     => $post,
			'model'    => $model,
			'loaded'   => $loaded,
			'backup'   => $backup,
			'had'      => $had,
			'items'    => $items,
			'same'     => $had === $loaded['exists'] && $raw === $loaded['raw'],
			'warnings' => $warnings,
		];
	}

	/* ───────────── 寫入 ───────────── */

	/**
	 * 寫前備份 → 寫入 → 讀回比對 → 渲染檢查 → 清舊備份、清快取。失敗時有條件寫回原字串（見 rollback）。
	 * 呼叫端要拿著這篇的寫入鎖。
	 *
	 * @param array<string, mixed> $model   模型。
	 * @param \WP_Post             $post    文章。
	 * @param array<string, mixed> $loaded  寫入前（YSContentStore::load）。
	 * @param array<int, mixed>    $items   要寫的區塊（已清理）。
	 * @param string               $ability 哪個工具。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function commit( array $model, \WP_Post $post, array $loaded, array $items, string $ability ) {
		$id        = (int) $post->ID;
		$backup_id = YSContentBackups::create( $id, (string) $model['slug'], (string) $model['meta_key'], $loaded['exists'], $loaded['raw'], $ability );
		if ( is_wp_error( $backup_id ) ) {
			return $backup_id;
		}
		$written = YSContentStore::write( $model, $id, $items, $loaded['raw'] );
		// 這次寫進去之後的樣子（之後要寫回時，用它判斷內容是不是又被別人改過）。
		$ours = YSContentStore::read_raw( $id, (string) $model['meta_key'] );
		if ( is_wp_error( $written ) ) {
			return self::rollback( $model, $post, $loaded, $ours, $backup_id, (string) $written->get_error_code(), $written->get_error_message() );
		}
		$after = YSContentStore::load( $model, $id );
		if ( is_wp_error( $after ) || YSContentOps::loose( $after['items'] ) !== YSContentOps::loose( $items ) ) {
			return self::rollback( $model, $post, $loaded, $ours, $backup_id, 'ys_mcp_content_readback_mismatch', '寫入後讀回的內容跟要寫的不一樣（可能有其他外掛在存檔時改了內容）。' );
		}
		$render = self::render_check( $model, $post, $items );
		if ( is_wp_error( $render ) ) {
			return self::rollback( $model, $post, $loaded, $ours, $backup_id, $render->get_error_code(), $render->get_error_message() );
		}
		YSContentBackups::prune( $id, (string) $model['slug'] );
		YSCachePurger::on_post( $id );
		$out = [
			'ok'            => true,
			'post'          => self::post_info( $post ),
			'model'         => $model['slug'],
			'content_hash'  => $after['hash'],
			'previous_hash' => $loaded['hash'],
			'backup_id'     => $backup_id,
			'count'         => count( $after['items'] ),
			'uids'          => self::uid_list( $model, $after['items'] ),
			'message'       => '已寫入並讀回確認。寫入前的內容存成備份 #' . $backup_id . '（content-restore 可還原）。',
		];
		if ( null !== $render ) {
			$out['render_check'] = $render;
			if ( false === $render['ok'] ) {
				$out['warnings'] = [ '渲染檢查沒有通過：' . $render['message'] . '（內容已寫入，請開前台確認）。' ];
			}
		}
		return $out;
	}

	/**
	 * 寫入失敗時有條件地寫回寫入前的原字串：
	 *  - 目前的內容已經是寫入前的樣子（寫入沒生效）：不用寫回，丟掉這次的備份。
	 *  - 目前的內容還是這次寫進去的那份：寫回原字串；寫回成功就丟掉這次的備份。
	 *  - 都不是（寫入之後又被別人改過，例如後台存檔）：不蓋掉別人的修改，留著這次的備份，錯誤訊息附備份編號。
	 *
	 * @param array<string, mixed> $model     模型。
	 * @param \WP_Post             $post      文章。
	 * @param array<string, mixed> $loaded    寫入前。
	 * @param array<string, mixed> $ours      這次寫入之後讀到的原始值（YSContentStore::read_raw）。
	 * @param int                  $backup_id 這次的備份。
	 * @param string               $code      錯誤碼。
	 * @param string               $why       原因。
	 */
	private static function rollback( array $model, \WP_Post $post, array $loaded, array $ours, int $backup_id, string $code, string $why ): \WP_Error {
		$id   = (int) $post->ID;
		$code = '' !== $code ? $code : 'ys_mcp_content_write_failed';
		$now  = YSContentStore::read_raw( $id, (string) $model['meta_key'] );
		if ( self::same_raw( $now, $loaded ) ) {
			YSContentBackups::discard( $backup_id );
			YSContentStore::forget_cache( $id );
			return new \WP_Error( $code, $why . '內容沒有變動。' );
		}
		if ( ! self::same_raw( $now, $ours ) ) {
			YSContentStore::forget_cache( $id );
			YSCachePurger::on_post( $id );
			return new \WP_Error(
				$code,
				$why . '要寫回原本的內容時，發現這篇已經被別人改過（不是這次寫進去的內容），為了不蓋掉別人的修改沒有寫回。寫入前的內容在備份 #' . $backup_id . '，確認後可以用 content-restore（backup_id=' . $backup_id . '）還原。'
			);
		}
		$restored = YSContentStore::put_raw( $model, $id, (bool) $loaded['exists'], (string) $loaded['raw'] );
		if ( $restored ) {
			YSContentBackups::discard( $backup_id );
			YSCachePurger::on_post( $id );
		}
		return new \WP_Error(
			$code,
			$why . ( $restored ? '已寫回原本的內容，沒有變動。' : '寫回原本的內容也失敗了：寫入前的內容在備份 #' . $backup_id . '，請用 content-restore（backup_id=' . $backup_id . '）還原，或通知網站管理員。' )
		);
	}

	/**
	 * 兩個原始值是不是同一份（有沒有這個 meta、字串一樣）。
	 *
	 * @param array<string, mixed> $a 原始值（read_raw 或 load 的 exists、raw）。
	 * @param array<string, mixed> $b 原始值。
	 */
	private static function same_raw( array $a, array $b ): bool {
		return (bool) $a['exists'] === (bool) $b['exists'] && (string) $a['raw'] === (string) $b['raw'];
	}

	/**
	 * 渲染檢查（模型有 render_preview 才跑）。回呼拋例外＝前台會壞，回 WP_Error（呼叫端寫回原內容）；
	 * 回 WP_Error＝只當警示；回字串＝通過。
	 *
	 * @param array<string, mixed> $model 模型。
	 * @param \WP_Post             $post  文章。
	 * @param array<int, mixed>    $items 剛寫入的區塊。
	 * @return array{ok: bool, bytes?: int, message?: string}|\WP_Error|null
	 */
	private static function render_check( array $model, \WP_Post $post, array $items ) {
		if ( ! is_callable( $model['render_preview'] ) ) {
			return null;
		}
		$previous        = $GLOBALS['post'] ?? null;
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 渲染檢查期間暫時設成這篇（渲染器用 get_the_ID()），結束還原
		setup_postdata( $post );
		$level  = ob_get_level();
		$result = null;
		$error  = null;
		ob_start();
		try {
			$result = call_user_func( $model['render_preview'], (int) $post->ID, $items );
		} catch ( \Throwable $e ) {
			$error = $e;
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			$GLOBALS['post'] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			if ( $previous instanceof \WP_Post ) {
				setup_postdata( $previous );
			}
		}
		if ( null !== $error ) {
			error_log( 'YS MCP：內容模型 ' . $model['slug'] . ' 的渲染檢查拋出例外 ' . get_class( $error ) . '：' . $error->getMessage() . ' @ ' . basename( $error->getFile() ) . ':' . $error->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			// 上一行已寫 error_log；回給 AI 的是固定文字，不帶例外原文。
			return new \WP_Error( 'ys_mcp_content_render_failed', '寫入後的渲染檢查出錯（詳細內容只記在伺服器的錯誤紀錄，不回給 AI），前台可能會壞掉。' );
		}
		if ( is_wp_error( $result ) ) {
			return [
				'ok'      => false,
				'message' => mb_substr( $result->get_error_message(), 0, 200 ),
			];
		}
		return [
			'ok'    => true,
			'bytes' => is_string( $result ) ? strlen( $result ) : 0,
		];
	}

	/* ───────────── 清理 ───────────── */

	/**
	 * 清理套用後的區塊：模型有 sanitize 用它；沒有就依 schema 清理改到的欄位（新增的區塊清全部欄位）。
	 * 清理後塊數或型別順序不一樣＝會弄丟內容，回錯。
	 *
	 * @param array<string, mixed>             $model   模型。
	 * @param int                              $post_id 文章 ID。
	 * @param array<int, array<string, mixed>> $entries 套用後的工作清單。
	 * @return array<int, mixed>|\WP_Error
	 */
	private static function sanitize( array $model, int $post_id, array $entries ) {
		$proposed = array_values( array_column( $entries, 'item' ) );
		if ( is_callable( $model['sanitize'] ) ) {
			try {
				$clean = call_user_func( $model['sanitize'], $proposed, $post_id );
			} catch ( \Throwable $e ) {
				// 例外原文只寫 error_log，回給 AI 的是固定文字。
				return \YangSheep\MCP\Security\YSErrorSanitizer::from_exception( 'ys_mcp_content_sanitize_failed', '模型的清理回呼出錯（詳細內容只記在伺服器的錯誤紀錄，不回給 AI），沒有寫入。', '內容模型 ' . (string) ( $model['slug'] ?? '' ) . ' 的清理回呼', $e );
			}
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
			if ( ! is_array( $clean ) || ( [] !== $clean && ! array_is_list( $clean ) ) ) {
				return new \WP_Error( 'ys_mcp_content_sanitize_failed', '模型的清理回呼沒有回傳區塊清單，沒有寫入。' );
			}
		} else {
			$clean = self::schema_sanitize( $model, $entries );
		}
		if ( count( $clean ) !== count( $proposed ) ) {
			return new \WP_Error( 'ys_mcp_content_sanitize_dropped', '清理把區塊從 ' . count( $proposed ) . ' 塊變成 ' . count( $clean ) . ' 塊（通常是這篇有模型不認得的區塊型別，清理時會被丟掉）。為了不弄丟內容，沒有寫入；請先到後台檢查這篇。' );
		}
		foreach ( $clean as $i => $item ) {
			if ( ! is_array( $item ) || YSContentOps::type_of( $model, $item ) !== YSContentOps::type_of( $model, $proposed[ $i ] ) ) {
				return new \WP_Error( 'ys_mcp_content_sanitize_dropped', '清理後第 ' . ( $i + 1 ) . ' 塊的型別跟清理前不一樣（區塊被丟掉或換了順序），沒有寫入。' );
			}
		}
		return $clean;
	}

	/**
	 * 依 schema 清理：只清改到的欄位（新增的區塊清全部宣告過的欄位），沒動的區塊原樣保留。
	 *
	 * @param array<string, mixed>             $model   模型。
	 * @param array<int, array<string, mixed>> $entries 工作清單。
	 * @return array<int, mixed>
	 */
	private static function schema_sanitize( array $model, array $entries ): array {
		$types = YSContentModels::types( $model );
		$keys  = $model['keys'];
		$out   = [];
		foreach ( $entries as $entry ) {
			$item = $entry['item'];
			$def  = $types[ YSContentOps::type_of( $model, $item ) ] ?? null;
			if ( $entry['touched'] && is_array( $item ) && null !== $def ) {
				foreach ( [ 'data' => 'fields', 'style' => 'style' ] as $part => $which ) {
					$key = (string) $keys[ $part ];
					if ( '' === $key || ! array_key_exists( $key, $item ) ) {
						continue;
					}
					$was_object = $item[ $key ] instanceof \stdClass;
					$values     = YSContentOps::as_map( $item[ $key ] );
					foreach ( $values as $name => $value ) {
						if ( ! $entry['new'] && ! isset( $entry['patch'][ $part ][ (string) $name ] ) ) {
							continue;
						}
						if ( isset( $def[ $which ][ $name ] ) ) {
							$values[ $name ] = YSContentSchema::sanitize_value( $def[ $which ][ $name ], $value );
						}
					}
					$item[ $key ] = ( [] === $values && $was_object ) ? new \stdClass() : $values;
				}
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * 清理造成的差異 → 警示（改到的欄位被清理改掉；沒動的區塊被連帶改到）。
	 *
	 * @param array<string, mixed>             $model   模型。
	 * @param array<int, array<string, mixed>> $entries 套用後的工作清單（清理前）。
	 * @param array<int, mixed>                $clean   清理後。
	 * @return string[]
	 */
	private static function sanitize_warnings( array $model, array $entries, array $clean ): array {
		$types    = YSContentModels::types( $model );
		$warnings = [];
		$more     = 0;
		foreach ( $entries as $i => $entry ) {
			if ( YSContentOps::loose( $entry['item'] ) === YSContentOps::loose( $clean[ $i ] ?? null ) ) {
				continue;
			}
			$paths = [];
			self::diff_paths( $entry['item'], $clean[ $i ] ?? null, '', $paths, 0 );
			$type  = YSContentOps::type_of( $model, $entry['item'] );
			$label = sprintf( /* translators: 1: 第幾塊 2: 區塊名稱 */ __( '第 %1$s 塊（%2$s）', 'ys-mcp' ), $i + 1, ( $types[ $type ]['label'] ?? $type ) );
			if ( $entry['touched'] ) {
				foreach ( $paths as $diff ) {
					if ( count( $warnings ) >= self::MAX_WARNINGS ) {
						++$more;
						continue;
					}
					$warnings[] = sprintf( /* translators: 1: 第幾塊 2: 欄位 3: 清理前 4: 清理後 */ __( '%1$s的 %2$s 被清理改掉：%3$s → %4$s', 'ys-mcp' ), $label, $diff['path'], YSContentOps::fmt( $diff['before'], 80 ), $diff['removed'] ? __( '（拿掉）', 'ys-mcp' ) : YSContentOps::fmt( $diff['after'], 80 ) );
				}
				continue;
			}
			if ( count( $warnings ) >= self::MAX_WARNINGS ) {
				++$more;
				continue;
			}
			$names      = array_map( static fn( array $d ): string => $d['removed'] ? sprintf( /* translators: %s: 欄位 */ __( '%s（拿掉）', 'ys-mcp' ), $d['path'] ) : $d['path'], array_slice( $paths, 0, 6 ) );
			$warnings[] = sprintf( /* translators: 1: 第幾塊 2: 欄位名單 */ __( '%1$s沒有要改，但模型的清理會連帶改到：%2$s（在後台存檔也會這樣）。', 'ys-mcp' ), $label, count( $paths ) > 6 ? sprintf( /* translators: 1: 欄位名單 2: 總數 */ __( '%1$s 等 %2$s 處', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $names ), count( $paths ) ) : implode( __( '、', 'ys-mcp' ), $names ) );
		}
		if ( $more > 0 ) {
			$warnings[] = sprintf( /* translators: %s: 數量 */ __( '另外還有 %s 處被清理改到，沒有逐一列出。', 'ys-mcp' ), $more );
		}
		return $warnings;
	}

	/**
	 * 兩個值的差異路徑（寬鬆比較：1 與 "1" 一樣）。
	 *
	 * @param mixed                            $a      清理前。
	 * @param mixed                            $b      清理後。
	 * @param string                           $prefix 路徑。
	 * @param array<int, array<string, mixed>> $out    收集。
	 * @param int                              $depth  深度。
	 */
	private static function diff_paths( $a, $b, string $prefix, array &$out, int $depth ): void {
		if ( count( $out ) >= 20 || YSContentOps::loose( $a ) === YSContentOps::loose( $b ) ) {
			return;
		}
		$a_map = is_array( $a ) || $a instanceof \stdClass;
		$b_map = is_array( $b ) || $b instanceof \stdClass;
		if ( $a_map && $b_map && $depth < 6 ) {
			$a = YSContentOps::as_map( $a );
			$b = YSContentOps::as_map( $b );
			foreach ( array_unique( array_merge( array_keys( $a ), array_keys( $b ) ) ) as $key ) {
				$path = '' === $prefix ? (string) $key : $prefix . '.' . $key;
				if ( ! array_key_exists( $key, $b ) ) {
					$out[] = [ 'path' => $path, 'before' => $a[ $key ], 'after' => null, 'removed' => true ];
				} elseif ( ! array_key_exists( $key, $a ) ) {
					$out[] = [ 'path' => $path, 'before' => null, 'after' => $b[ $key ], 'removed' => false ];
				} else {
					self::diff_paths( $a[ $key ], $b[ $key ], $path, $out, $depth + 1 );
				}
			}
			return;
		}
		$out[] = [ 'path' => '' === $prefix ? __( '（整塊）', 'ys-mcp' ) : $prefix, 'before' => $a, 'after' => $b, 'removed' => false ];
	}

	/* ───────────── 共用 ───────────── */

	/**
	 * 找文章與模型。交易類型、不公開類型一律當找不到。
	 *
	 * @param mixed $input 輸入。
	 * @return array{post: \WP_Post, model: array<string, mixed>}|\WP_Error
	 */
	private static function resolve( $input ) {
		$input = is_array( $input ) ? $input : [];
		$id    = YSPermission::int_arg( $input, 'post_id' );
		$post  = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || YSPostTools::is_restricted_type( $post->post_type ) ) {
			return new \WP_Error( 'ys_mcp_content_not_found', '找不到文章 #' . $id . '（結構化內容工具不處理交易類型與不公開的類型）。' );
		}
		$models = YSContentModels::for_post_type( $post->post_type );
		$want   = is_string( $input['model'] ?? null ) ? trim( (string) $input['model'] ) : '';
		if ( '' !== $want ) {
			if ( ! isset( $models[ $want ] ) ) {
				return new \WP_Error( 'ys_mcp_content_no_model', '這篇的類型（' . $post->post_type . '）沒有「' . mb_substr( $want, 0, 40 ) . '」這個內容模型' . ( [] === $models ? '。' : '；可以用：' . implode( '、', array_keys( $models ) ) . '。' ) );
			}
			return [
				'post'  => $post,
				'model' => $models[ $want ],
			];
		}
		if ( [] === $models ) {
			return new \WP_Error( 'ys_mcp_content_no_model', '這篇的類型（' . $post->post_type . '）沒有宣告結構化內容模型。一般文章與頁面請用 post-get、blocks-get；content-models-list 列出哪些類型有模型。' );
		}
		if ( count( $models ) > 1 ) {
			return new \WP_Error( 'ys_mcp_content_model_required', '這篇的類型有不只一個內容模型（' . implode( '、', array_keys( $models ) ) . '），請用 model 指定。' );
		}
		return [
			'post'  => $post,
			'model' => reset( $models ),
		];
	}

	/**
	 * expected_hash 不符的錯誤（相符回 null）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @param string               $hash  目前的 content_hash。
	 */
	private static function hash_error( array $input, string $hash ): ?\WP_Error {
		$expected = is_string( $input['expected_hash'] ?? null ) ? (string) $input['expected_hash'] : '';
		if ( '' !== $expected && hash_equals( $hash, $expected ) ) {
			return null;
		}
		return new \WP_Error( 'ys_mcp_content_changed', 'content_changed：內容在你讀取之後被改過（或 expected_hash 不對）。請重新 content-get，在新內容上重做。' );
	}

	/**
	 * 編輯鎖（別人正在後台開著這篇）；沒有回 null。
	 *
	 * @param int $post_id 文章 ID。
	 */
	private static function lock_error( int $post_id ): ?\WP_Error {
		$locked = YSContentWriter::locked_by( $post_id );
		return '' === $locked ? null : new \WP_Error( 'ys_mcp_post_locked', 'post_locked：' . $locked . ' 正在後台編輯這篇，請等對方存檔離開再改（不然對方存檔會蓋掉這次的修改）。' );
	}

	/**
	 * 寫入鎖的名稱：ys_mcp_content_<站台>_<blog>_<post_id>_<model>。
	 * GET_LOCK 的鎖名是整台資料庫伺服器共用的，加上這個站台（資料庫名＋資料表前綴）的短雜湊，同一台伺服器上的別的站不會互卡。
	 * MySQL 鎖名最長 64 字，超過就改用整串的 md5（ys_mcp_content_ 加 32 字）。
	 *
	 * @param int    $post_id 文章 ID。
	 * @param string $model   模型代稱。
	 */
	public static function lock_name( int $post_id, string $model ): string {
		global $wpdb;
		$site = substr( md5( DB_NAME . '|' . $wpdb->base_prefix ), 0, 6 );
		$name = 'ys_mcp_content_' . $site . '_' . get_current_blog_id() . '_' . $post_id . '_' . $model;
		return strlen( $name ) <= 64 ? $name : 'ys_mcp_content_' . md5( $name );
	}

	/**
	 * 拿這篇這個模型的寫入鎖（最多等 LOCK_WAIT 秒）。拿到回鎖名，拿不到回 ys_mcp_content_busy。
	 * 同一個請求已經拿著同一把鎖（巢狀寫入）時直接回 busy，不等。
	 *
	 * @param int    $post_id 文章 ID。
	 * @param string $model   模型代稱。
	 * @return string|\WP_Error
	 */
	private static function acquire( int $post_id, string $model ) {
		$name = self::lock_name( $post_id, $model );
		$busy = 'content_busy：這篇的結構化內容正在被另一個請求寫入';
		if ( isset( self::$held[ $name ] ) ) {
			return new \WP_Error( 'ys_mcp_content_busy', $busy . '（同一個請求裡還沒寫完），沒有寫入。請等那次寫完，重新 content-get，在最新的內容上重做。' );
		}
		// 讀寫分離的 drop-in 會把 SELECT GET_LOCK 送到副本，鎖就不互斥了：YSDbLock 先把讀取送主庫（sec030）。
		$got = \YangSheep\MCP\Database\YSDbLock::get( $name, self::LOCK_WAIT );
		if ( '1' === (string) $got ) {
			self::$held[ $name ] = true;
			return $name;
		}
		if ( '0' === (string) $got ) {
			return new \WP_Error( 'ys_mcp_content_busy', $busy . '（等了 ' . self::LOCK_WAIT . ' 秒還沒寫完），沒有寫入。請稍後重新 content-get，在最新的內容上重做。' );
		}
		return new \WP_Error( 'ys_mcp_content_lock_failed', '拿不到這篇的寫入鎖（資料庫的 GET_LOCK 沒有回應），為了不跟別的寫入互相蓋掉，沒有寫入。等幾秒再送一次；一直拿不到鎖請網站管理員檢查資料庫。' );
	}

	/**
	 * 放掉寫入鎖。
	 *
	 * @param string $name 鎖名（acquire 回的）。
	 */
	private static function release( string $name ): void {
		unset( self::$held[ $name ] );
		\YangSheep\MCP\Database\YSDbLock::release( $name );
	}

	/**
	 * 核准預覽的一列（一個操作）。
	 *
	 * @param int                                 $no    第幾個操作。
	 * @param array<string, mixed>                $entry 操作紀錄。
	 * @param array<string, mixed>                $model 模型。
	 * @param array<string, array<string, mixed>> $types 型別。
	 * @param mixed                               $after 這塊清理後的樣子（被後面的操作刪掉時是 null）。
	 * @return array{label: string, value: string, tone: string}
	 */
	private static function op_row( int $no, array $entry, array $model, array $types, $after ): array {
		$name = $types[ $entry['type'] ]['label'] ?? $entry['type'];
		switch ( $entry['kind'] ) {
			case 'update':
				$lines = [];
				foreach ( [ 'data', 'style' ] as $part ) {
					$before_map = 'data' === $part ? YSContentOps::data_of( $model, $entry['before'] ) : YSContentOps::style_of( $model, $entry['before'] );
					$after_map  = null === $after ? null : ( 'data' === $part ? YSContentOps::data_of( $model, $after ) : YSContentOps::style_of( $model, $after ) );
					foreach ( $entry[ $part ] as $key ) {
						$lines[] = sprintf(
							/* translators: 1: 欄位 2: 值前後 */
							__( '%1$s：%2$s', 'ys-mcp' ),
							$part . '.' . $key,
							YSContentOps::fmt( $before_map[ $key ] ?? null, self::PREVIEW_CHARS )
								. ' → ' . ( null === $after_map ? __( '（後面的操作刪掉了這塊）', 'ys-mcp' ) : ( array_key_exists( $key, $after_map ) ? YSContentOps::fmt( $after_map[ $key ], self::PREVIEW_CHARS ) : __( '（拿掉）', 'ys-mcp' ) ) )
						);
					}
				}
				return [
					'label' => sprintf( /* translators: 1: 第幾個操作 2: 區塊名稱 3: uid */ __( '%1$s. 更新 %2$s（%3$s）', 'ys-mcp' ), $no, $name, $entry['uid'] ),
					'value' => implode( "\n", $lines ),
					'tone'  => 'normal',
				];
			case 'insert':
				$lines = [ sprintf( /* translators: %s: 第幾塊 */ __( '放在第 %s 塊（以這個操作當下的順序計）；沒給的欄位用預設值', 'ys-mcp' ), (int) $entry['position'] + 1 ) ];
				$data  = null === $after ? [] : YSContentOps::data_of( $model, $after );
				$style = null === $after ? [] : YSContentOps::style_of( $model, $after );
				foreach ( $entry['data'] as $key ) {
					$lines[] = sprintf( /* translators: 1: 欄位 2: 值 */ __( '%1$s：%2$s', 'ys-mcp' ), 'data.' . $key, YSContentOps::fmt( $data[ $key ] ?? null, self::PREVIEW_CHARS ) );
				}
				foreach ( $entry['style'] as $key ) {
					$lines[] = sprintf( /* translators: 1: 欄位 2: 值 */ __( '%1$s：%2$s', 'ys-mcp' ), 'style.' . $key, YSContentOps::fmt( $style[ $key ] ?? null, self::PREVIEW_CHARS ) );
				}
				return [
					'label' => sprintf( /* translators: 1: 第幾個操作 2: 區塊名稱 */ __( '%1$s. 新增 %2$s', 'ys-mcp' ), $no, $name ),
					'value' => implode( "\n", $lines ),
					'tone'  => 'normal',
				];
			case 'move':
				return [
					'label' => sprintf( /* translators: 1: 第幾個操作 2: 區塊名稱 3: uid */ __( '%1$s. 移動 %2$s（%3$s）', 'ys-mcp' ), $no, $name, $entry['uid'] ),
					'value' => sprintf( /* translators: 1: 原本第幾塊 2: 之後第幾塊 */ __( '第 %1$s 塊 → 第 %2$s 塊（以這個操作當下的順序計）', 'ys-mcp' ), (int) $entry['from'] + 1, (int) $entry['to'] + 1 ),
					'tone'  => 'normal',
				];
			default:
				return [
					'label' => sprintf( /* translators: 1: 第幾個操作 2: 區塊名稱 3: uid */ __( '%1$s. 刪除 %2$s（%3$s）', 'ys-mcp' ), $no, $name, $entry['uid'] ),
					'value' => sprintf( /* translators: 1: 第幾塊 2: 內容 */ __( '第 %1$s 塊（以這個操作當下的順序計）。內容：%2$s', 'ys-mcp' ), (int) $entry['from'] + 1, YSContentOps::text_preview( $model, $entry['before'], 300 ) )
						. "\n" . sprintf( /* translators: %s: 資料 */ __( '資料：%s', 'ys-mcp' ), YSContentOps::fmt( YSContentOps::data_of( $model, $entry['before'] ), 400 ) ),
					'tone'  => 'danger',
				];
		}
	}

	/**
	 * 模型的唯讀附帶資料（extras 回呼）。
	 *
	 * @param array<string, mixed> $model 模型。
	 * @param \WP_Post             $post  文章。
	 * @return array<string, mixed>|null
	 */
	private static function extras( array $model, \WP_Post $post ): ?array {
		if ( ! is_callable( $model['extras'] ) ) {
			return null;
		}
		try {
			$values = call_user_func( $model['extras'], (int) $post->ID );
		} catch ( \Throwable $e ) {
			return [
				'readonly' => true,
				'error'    => '讀取附帶資料時出錯。',
			];
		}
		if ( ! is_array( $values ) || [] === $values ) {
			return null;
		}
		return [
			'readonly' => true,
			'note'     => '只供參考：content 工具不會改這些欄位（要改請到後台）。',
			'values'   => $values,
		];
	}

	/**
	 * 寫入後的 uid 清單。
	 *
	 * @param array<string, mixed> $model 模型。
	 * @param array<int, mixed>    $items 區塊。
	 * @return array<int, array{index: int, uid: string, type: string}>
	 */
	private static function uid_list( array $model, array $items ): array {
		$uids = YSContentOps::uids( $model, $items );
		$out  = [];
		foreach ( array_values( $items ) as $i => $item ) {
			$out[] = [
				'index' => $i,
				'uid'   => $uids[ $i ],
				'type'  => YSContentOps::type_of( $model, $item ),
			];
		}
		return $out;
	}

	/**
	 * 文章資訊（含前台網址：已發佈＝永久連結；其他狀態＝登入後才看得到的預覽網址＋怎麼拿公開預覽連結）。
	 *
	 * @param \WP_Post $post 文章。
	 * @return array<string, mixed>
	 */
	private static function post_info( \WP_Post $post ): array {
		$out = [
			'id'           => (int) $post->ID,
			'title'        => self::title( $post ),
			'post_type'    => $post->post_type,
			'status'       => $post->post_status,
			'status_label' => YSPostTools::status_label( $post->post_status ),
		];
		if ( 'publish' === $post->post_status ) {
			$link            = get_permalink( $post );
			$out['view_url'] = is_string( $link ) ? $link : '';
		} else {
			$link               = get_preview_post_link( $post );
			$out['preview_url'] = is_string( $link ) ? $link : '';
			$out['preview_hint'] = '這個預覽網址要登入有權限的帳號才看得到；要給沒登入的人看，用 preview-link-create 產生公開預覽連結。';
		}
		return $out;
	}

	/**
	 * 一行文章描述（核准預覽用）。
	 *
	 * @param \WP_Post $post 文章。
	 */
	private static function post_line( \WP_Post $post ): string {
		$type = get_post_type_object( $post->post_type );
		return sprintf( /* translators: 1: 標題 2: 編號 3: 類型 4: 狀態 */ __( '「%1$s」#%2$s（%3$s，%4$s）', 'ys-mcp' ), self::title( $post ), (int) $post->ID, $type instanceof \WP_Post_Type ? $type->labels->singular_name : $post->post_type, YSPostTools::status_label( $post->post_status ) );
	}

	/**
	 * 標題（空白時用「（無標題）」）。
	 *
	 * @param \WP_Post $post 文章。
	 */
	private static function title( \WP_Post $post ): string {
		$title = trim( wp_strip_all_tags( (string) $post->post_title ) );
		return '' === $title ? __( '（無標題）', 'ys-mcp' ) : mb_substr( $title, 0, 80 );
	}

	/**
	 * 輸出用：空陣列 → {}（data／style 是物件，不是清單）。
	 *
	 * @param array<mixed> $value 值。
	 * @return array<mixed>|\stdClass
	 */
	private static function object_out( array $value ) {
		return [] === $value ? new \stdClass() : $value;
	}
}
