<?php
/**
 * GreenShift：寫入工具（page-create、block-update、local-css-set、page-write、class-upsert）
 *
 * 共通流程（規格 §0.4）：輸入驗證 → 樂觀鎖（content_hash／css_hash／option hash）→ 編輯鎖 → 執行 → 讀回逐字比對（不符就還原）
 * → 修訂版（_gspb_post_css 只在本工具寫入期間加進 wp_post_revision_meta_keys）→ 清快取（核心 YSCachePurger）。
 * 核准後重送時同一套檢查會再跑一次：核准期間內容被改過，鎖值不符就失敗，不會拿舊輸入蓋新內容。
 *
 * 寫入內容用 wp_update_post( wp_slash() )：保留修訂版、save_post 等 hook 與編輯器相同的 kses；
 * 還原（讀回不符時）才用 $wpdb 直接寫回原文，避免還原時又被 kses 改掉。
 *
 * @package YangSheep\MCP\Tools\GreenShift
 */

namespace YangSheep\MCP\Tools\GreenShift;

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Tools\Core\YSBlockTools;
use YangSheep\MCP\Tools\YSCachePurger;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSGsWriteTools {

	/** GreenShift 自己的類別清單（0.3.0-beta.8 起 class-upsert 跟著同步；見 sync_copy()）。 */
	private const COPY_OPTION = 'greenshift_global_classes';

	/** local 類別名格式。 */
	private const LOCAL_NAME = '/^[a-z][a-z0-9-]{2,40}$/';

	/* ───────────── 權限 ───────────── */

	/**
	 * page-create：該類型的 create_posts。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_create( $input = null ) {
		$type = self::post_type_object( is_array( $input ) ? (string) ( $input['post_type'] ?? 'page' ) : 'page' );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		return YSPermission::cap( $type->cap->create_posts, '建立' . $type->labels->singular_name );
	}

	/**
	 * class-upsert：edit_theme_options（等同改外觀設定）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_upsert( $input = null ) {
		unset( $input );
		return YSPermission::cap( 'edit_theme_options', '修改全站共用的 GreenShift 全域類別' );
	}

	/* ───────────── 共用 ───────────── */

	/** local 類別名撞到保留前綴時建議的本頁前綴（0.3.0-beta.6；這個也被保留時改用第二個）。 */
	private const LOCAL_PREFIX_HINTS = [ 'pg-', 'page-' ];

	/**
	 * 區塊檢查的 ctx（markup-validate 與所有寫入工具共用）。模組用 ys_mcp_register 宣告的樣式類別與修飾類別
	 * 一律算已知（0.3.0-beta.4，module_names）；模組的保留前綴（0.3.0-beta.6，reserved_prefixes）讓沒定義的類別訊息寫明是誰的前綴。
	 *
	 * @param string[] $global_names 全域類別名。
	 * @param string[] $local_names  本頁 local 類別名。
	 * @return array<string, mixed>
	 */
	public static function markup_ctx( array $global_names, array $local_names ): array {
		return [
			'mode'              => YSGsEnvironment::validator_mode(),
			'global_names'      => $global_names,
			'local_names'       => $local_names,
			'module_names'      => YSGsEnvironment::module_class_names(),
			'reserved_prefixes' => YSGsEnvironment::reserved_prefix_map(),
			'unfiltered_html'   => current_user_can( 'unfiltered_html' ),
		];
	}

	/**
	 * local 類別名撞到保留前綴時，建議改成的本頁名稱（0.3.0-beta.6）：把模組的前綴換成 pg-（pg- 也被保留時用 page-），
	 * 去掉前綴後沒剩東西時用 pg-about-hero 當例子。
	 *
	 * @param string                                                    $name     local 類別名。
	 * @param string                                                    $prefix   撞到的保留前綴。
	 * @param array<string, array{module: string, module_name: string}> $reserved 保留前綴。
	 */
	private static function local_name_hint( string $name, string $prefix, array $reserved ): string {
		$rest = trim( substr( $name, strlen( $prefix ) ), '-' );
		foreach ( self::LOCAL_PREFIX_HINTS as $hint ) {
			$try = $hint . ( '' !== $rest ? $rest : 'about-hero' );
			if ( null === YSGsEnvironment::reserved_prefix_for( $try, $reserved ) && preg_match( self::LOCAL_NAME, $try ) ) {
				return $try;
			}
		}
		return 'pg-about-hero';
	}

	/**
	 * 檢查一個 local 類別輸入（name、css、extra_css、remove）。
	 *
	 * 0.3.0-beta.6：名稱用模組的保留前綴開頭拒收（local_name_is_module_prefix）；刪除（remove: true）不擋，舊頁面留下的這種類別可以刪掉。
	 * 0.3.0-beta.9：名稱是模組前台 .css 裡的類別選擇器只警告（local_name_in_module_css）。
	 *
	 * @param mixed                $item 輸入項。
	 * @param array<string, mixed> $ctx  global_names、module_names（模組樣式類別名 => 代稱，0.3.0-beta.4）、
	 *                                   reserved_prefixes（保留前綴 => 模組，0.3.0-beta.6）、
	 *                                   front_classes（模組前台 .css 的類別 => 模組名稱，0.3.0-beta.9）、palette。
	 * @param string               $path 位置。
	 * @return array{errors: array<int, array<string, string>>, warnings: array<int, array<string, string>>}
	 */
	public static function check_local_class( $item, array $ctx, string $path ): array {
		$errors   = [];
		$warnings = [];
		if ( ! is_array( $item ) ) {
			return [
				'errors'   => [ self::item( 'local_css_invalid', $path, '每一筆要是物件 {name, css}。' ) ],
				'warnings' => [],
			];
		}
		$name = (string) ( $item['name'] ?? '' );
		if ( ! preg_match( self::LOCAL_NAME, $name ) ) {
			$errors[] = self::item( 'local_name_invalid', $path, 'local 類別名要是小寫英數與 -、英文開頭、3～41 字（例 pg-about-hero）：' . mb_substr( $name, 0, 50 ) );
		} elseif ( in_array( $name, (array) ( $ctx['global_names'] ?? [] ), true ) ) {
			$errors[] = self::item( 'local_name_is_global', $path, $name . ' 是全域類別，不能當本頁 local 類別名；要改全站樣式用 greenshift-class-upsert。' );
		} elseif ( isset( $ctx['module_names'][ $name ] ) ) {
			$errors[] = self::item( 'local_name_is_module', $path, $name . ' 是模組「' . (string) $ctx['module_names'][ $name ] . '」宣告的樣式類別（樣式在模組自己的 CSS），不能當本頁 local 類別名；要微調請另取本頁類別名（例 pg-about-card）加在同一個區塊的 className。' );
		} elseif ( empty( $item['remove'] ) ) {
			$reserved = (array) ( $ctx['reserved_prefixes'] ?? [] );
			$hit      = [] === $reserved ? null : YSGsEnvironment::reserved_prefix_for( $name, $reserved );
			if ( null !== $hit ) {
				$errors[] = self::item(
					'local_name_is_module_prefix',
					$path,
					$name . ' 用了模組「' . YSGsEnvironment::module_label( $hit ) . '」的保留前綴 ' . $hit['prefix'] . '（這個開頭的類別由模組自己輸出），不能當本頁 local 類別名；'
						. '請改用本頁前綴，例 ' . self::local_name_hint( $name, $hit['prefix'], $reserved ) . '。要用模組的類別請查 greenshift-classes-list 的 source=module。'
				);
			}
		}
		if ( ! empty( $item['remove'] ) ) {
			return [
				'errors'   => $errors,
				'warnings' => $warnings,
			];
		}
		// 0.3.0-beta.9：名稱撞到偵測到的模組前台 .css 裡的類別選擇器（模組沒宣告成樣式類別、也不是保留前綴）只警告不擋。
		if ( [] === $errors && isset( $ctx['front_classes'][ $name ] ) ) {
			$warnings[] = self::item( 'local_name_in_module_css', $path, sprintf( /* translators: 1: 類別 2: 模組名稱 */ __( '%1$s：這是模組「%2$s」的前台類別，改了會影響它的區塊樣式（模組前台 CSS 裡有 .%1$s 選擇器；用到這個類別的區塊都會套到本頁的設定）。只想改本頁的話請另取類別名（例 pg-%1$s）。', 'ys-mcp' ), $name, (string) $ctx['front_classes'][ $name ] ) );
		}
		$css   = (string) ( $item['css'] ?? '' );
		$extra = (string) ( $item['extra_css'] ?? '' );
		if ( '' === trim( $css ) && '' === trim( $extra ) ) {
			$errors[] = self::item( 'local_css_invalid', $path, $name . ' 沒有 css（要刪掉這個類別請送 remove: true）。' );
		}
		if ( [] === $errors && '' !== trim( $css ) ) {
			$res      = YSGsCssValidator::validate( $css, $name, 'local', $ctx + [ 'path' => $path ] );
			$errors   = array_merge( $errors, $res['errors'] );
			$warnings = array_merge( $warnings, $res['warnings'] );
		}
		if ( [] === $errors && '' !== trim( $extra ) ) {
			$res      = YSGsCssValidator::validate_extra( $extra, $ctx + [ 'path' => $path . '.extra_css' ] );
			$errors   = array_merge( $errors, $res['errors'] );
			$warnings = array_merge( $warnings, $res['warnings'] );
		}
		return [
			'errors'   => $errors,
			'warnings' => $warnings,
		];
	}

	/**
	 * 正規化整段標記：parse_blocks → 補 dGC（全域複製 option、local 用給的定義）→ serialize_blocks。
	 * $locals 裡 originalID／tag 空白的，會填成第一個使用它的區塊。
	 *
	 * @param string                              $markup  標記。
	 * @param array<string, array<string, mixed>> $globals 全域類別。
	 * @param array<string, array<string, mixed>> $locals  local 類別（會被填 originalID）。
	 * @return array{content: string, warnings: array<int, array<string, string>>, used_locals: string[]}
	 */
	public static function normalize_markup( string $markup, array $globals, array &$locals ): array {
		$blocks   = parse_blocks( $markup );
		$warnings = [];
		$used     = [];
		$blocks   = self::walk_normalize( $blocks, '', $globals, $locals, $warnings, $used );
		// parse_blocks 把 {} 解成 []：序列化前照原始 JSON 把空物件還原（YSGsJson）。
		$tree = YSGsBlockText::tokenize( $markup );
		if ( is_array( $tree ) ) {
			$blocks = self::restore_objects( $blocks, $tree );
		}
		return [
			'content'     => serialize_blocks( $blocks ),
			'warnings'    => $warnings,
			'used_locals' => array_keys( $used ),
		];
	}

	/**
	 * 依 tokenize 的節點（有原始 JSON）把 parse_blocks 結構裡的屬性還原型別。兩邊依序對應（跳過沒有名稱的 HTML 片段），
	 * 名稱對不上就停止還原（只會少還原，不會套錯）。
	 *
	 * @param array<int, array<string, mixed>> $blocks parse_blocks 結構。
	 * @param array<int, array<string, mixed>> $nodes  YSGsBlockText::tokenize 的節點。
	 * @return array<int, array<string, mixed>>
	 */
	private static function restore_objects( array $blocks, array $nodes ): array {
		return YSGsJson::restore_tree( $blocks, $nodes );
	}

	/**
	 * 寫入後讀回的內容算不算「就是要寫的那份」。
	 * 綁定帳號沒有 unfiltered_html 時，WordPress 存檔會用 kses 重新序列化每個區塊的屬性（{} 會變成 []，這是 WordPress 本身的行為）；
	 * 這種只差在序列化的不算被改。標籤、屬性值真的被 kses 拿掉時，正規化後仍然不同。
	 *
	 * @param string $intended 要寫的內容。
	 * @param string $stored   讀回的內容。
	 */
	private static function readback_matches( string $intended, string $stored ): bool {
		if ( $stored === $intended ) {
			return true;
		}
		if ( current_user_can( 'unfiltered_html' ) ) {
			return false; // 沒跑 kses，任何不同都是真的不同。
		}
		return serialize_blocks( parse_blocks( $stored ) ) === serialize_blocks( parse_blocks( $intended ) );
	}

	/* ───────────── 工具 ───────────── */

	/**
	 * greenshift-page-create：存成草稿。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function page_create( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$type  = self::post_type_object( (string) ( $input['post_type'] ?? 'page' ) );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		$title = trim( (string) ( $input['title'] ?? '' ) );
		if ( '' === $title ) {
			return new \WP_Error( 'ys_mcp_gs_title_required', '要給標題（title）。' );
		}
		// 0.3.0-beta.9：標題也跑不安全 HTML 檢查（同 post-create；管理員有 unfiltered_html 時 WordPress 不會過濾標題）。
		$unsafe = YSHtmlGuard::check_document( $title, '', 'title' );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		$globals = YSGsEnvironment::global_map();
		$prep    = self::prepare_locals( (array) ( $input['local_css'] ?? [] ), $globals );
		if ( is_wp_error( $prep ) ) {
			return $prep;
		}
		$locals   = $prep['entries'];
		$warnings = $prep['warnings'];

		$check = YSGsMarkupValidator::validate( (string) ( $input['markup'] ?? '' ), self::markup_ctx( array_keys( $globals ), array_keys( $locals ) ) );
		if ( [] !== $check['errors'] ) {
			return self::validation_error( $check['errors'] );
		}
		$attrs = self::block_attrs_check( (string) $input['markup'] );
		if ( is_wp_error( $attrs ) ) {
			return $attrs;
		}
		$warnings = array_merge( $warnings, $check['warnings'], $attrs );
		$norm     = self::normalize_markup( (string) $input['markup'], $globals, $locals );
		$warnings = array_merge( $warnings, $norm['warnings'], self::unused_locals( $prep['css'], $norm['used_locals'] ) );
		// 0.3.0-beta.10：正規化（併入 local 類別定義，例如 local_css 的 tag）之後才是要存的內容，再查一次不安全 HTML。
		$unsafe = YSHtmlGuard::check_document( $norm['content'], '', 'markup' );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}

		$postarr = [
			'post_type'    => $type->name,
			'post_status'  => 'draft',
			'post_title'   => $title,
			'post_content' => $norm['content'],
			'post_author'  => get_current_user_id(),
		];
		if ( isset( $input['parent'] ) && (int) $input['parent'] > 0 ) {
			$parent = get_post( (int) $input['parent'] );
			if ( ! $parent instanceof \WP_Post || $parent->post_type !== $type->name || ! is_post_type_hierarchical( $type->name ) ) {
				return new \WP_Error( 'ys_mcp_gs_bad_parent', '上層 #' . (int) $input['parent'] . ' 不存在、類型不同，或這個類型不能設上層。' );
			}
			$postarr['post_parent'] = $parent->ID;
		}
		if ( isset( $input['template'] ) && '' !== (string) $input['template'] && 'default' !== (string) $input['template'] ) {
			$templates = wp_get_theme()->get_page_templates( null, $type->name );
			if ( ! isset( $templates[ (string) $input['template'] ] ) ) {
				return new \WP_Error( 'ys_mcp_gs_bad_template', '這個主題沒有範本 ' . mb_substr( (string) $input['template'], 0, 80 ) . '。可用的：' . ( [] === $templates ? '（無）' : implode( '、', array_keys( $templates ) ) ) . '。' );
			}
			$postarr['page_template'] = (string) $input['template'];
		}

		$post_id = wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}
		$post_id = (int) $post_id;
		$css     = self::css_with_locals( '', $prep['css'] );
		if ( '' !== $css ) {
			update_post_meta( $post_id, YSGsEnvironment::POST_CSS_META, wp_slash( $css ) );
		}
		$stored     = self::stored_content( $post_id );
		$stored_css = self::stored_css( $post_id );
		if ( ! self::readback_matches( $norm['content'], $stored ) || $stored_css !== $css ) {
			wp_delete_post( $post_id, true );
			return self::kses_error( $norm['content'], $stored );
		}
		return [
			'message'      => '已建立草稿 #' . $post_id . '「' . $title . '」。請把預覽網址給使用者看；發佈由使用者決定。',
			'post_id'      => $post_id,
			'status'       => 'draft',
			'edit_url'     => admin_url( 'post.php?post=' . $post_id . '&action=edit' ),
			'preview_url'  => (string) get_preview_post_link( $post_id ),
			'content_hash' => md5( $stored ),
			'css_hash'     => md5( $stored_css ),
			'warnings'     => self::messages( $warnings ),
		];
	}

	/**
	 * greenshift-block-update：只換一個區塊。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function block_update( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$post  = self::writable_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$content = (string) $post->post_content;
		$tree    = YSGsBlockText::tokenize( $content );
		if ( is_wp_error( $tree ) ) {
			return new \WP_Error( 'ys_mcp_gs_page_unparsable', '這頁的區塊結構解析失敗（' . $tree->get_error_message() . '），不能用位置式替換；請改用 greenshift-page-write。' );
		}
		$block_id = trim( (string) ( $input['block_id'] ?? '' ) );
		$path     = trim( (string) ( $input['block_path'] ?? '' ) );
		if ( '' === $block_id && '' === $path ) {
			return new \WP_Error( 'ys_mcp_gs_target_required', '要給 block_id（區塊的 id／localId）或 block_path（例 0.2.1）。' );
		}
		$target = YSGsBlockText::find( $tree, $block_id, '' !== $block_id ? '' : $path );
		if ( null === $target ) {
			return new \WP_Error( 'ys_mcp_gs_block_not_found', '找不到要改的區塊（' . ( '' !== $block_id ? 'id ' . $block_id : '路徑 ' . $path ) . '）。先用 greenshift-page-read 確認。' );
		}

		$globals = YSGsEnvironment::global_map();
		$locals  = YSGsEnvironment::local_definitions( $tree );
		$markup  = (string) ( $input['markup'] ?? '' );
		$check   = YSGsMarkupValidator::validate( $markup, self::markup_ctx( array_keys( $globals ), array_keys( $locals ) ) );
		if ( [] !== $check['errors'] ) {
			return self::validation_error( $check['errors'] );
		}
		$new_tree = YSGsBlockText::tokenize( $markup );
		$outside  = is_array( $new_tree ) && 1 === count( $new_tree ) ? trim( substr( $markup, 0, (int) $new_tree[0]['start'] ) . substr( $markup, (int) $new_tree[0]['end'] ) ) : 'x';
		if ( ! is_array( $new_tree ) || 1 !== count( $new_tree ) || '' !== $outside ) {
			return new \WP_Error( 'ys_mcp_gs_single_block', 'markup 最外層必須剛好是一個區塊（可含子區塊），前後不能有其他內容。' );
		}
		// 只核換上去的區塊（跟 block-update 一樣；頁面其他區塊不動，不在這裡核）。0.3.0-beta.9：跟被換掉的舊區塊比。
		$attrs = self::block_attrs_check( $markup, substr( $content, (int) $target['start'], (int) $target['end'] - (int) $target['start'] ) );
		if ( is_wp_error( $attrs ) ) {
			return $attrs;
		}
		$norm        = self::normalize_markup( $markup, $globals, $locals );
		$replacement = trim( $norm['content'] );
		$new_content = substr( $content, 0, (int) $target['start'] ) . $replacement . substr( $content, (int) $target['end'] );
		// 0.3.0-beta.9：整頁新舊比（跟前後區塊接起來才形成的不安全 HTML 也算新的）。
		$unsafe = YSHtmlGuard::check_document( $new_content, $content, 'markup' );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		$attrs = array_merge( $attrs, array_map( static fn( string $w ): array => self::item( 'unsafe_html', '', $w ), $unsafe ) );

		// fail-closed：區塊總數差異要等於新舊子樹差異。
		$after = YSGsBlockText::tokenize( $new_content );
		$old_n = YSGsBlockText::count( $tree );
		$sub_o = YSGsBlockText::count( [ $target ] );
		$sub_n = YSGsBlockText::count( $new_tree );
		if ( ! is_array( $after ) || YSGsBlockText::count( $after ) !== $old_n - $sub_o + $sub_n ) {
			return new \WP_Error( 'ys_mcp_gs_count_mismatch', '替換後的區塊數對不上（預期 ' . ( $old_n - $sub_o + $sub_n ) . '），已中止，內容沒有改。' );
		}
		$result = self::commit( $post, $new_content, null );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return [
			'message' => '已更新區塊（路徑 ' . $target['path'] . '）。',
			'path'    => $target['path'],
		] + $result + [ 'warnings' => self::messages( array_merge( $check['warnings'], $attrs, $norm['warnings'] ) ) ];
	}

	/**
	 * greenshift-local-css-set：新增／修改／刪除本頁 local 類別。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function local_css_set( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$post  = self::writable_post( $input, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$items = (array) ( $input['classes'] ?? [] );
		if ( [] === $items || count( $items ) > 20 ) {
			return new \WP_Error( 'ys_mcp_gs_classes_count', 'classes 要有 1～20 筆。' );
		}
		$content = (string) $post->post_content;
		$tree    = YSGsBlockText::tokenize( $content );
		if ( is_wp_error( $tree ) ) {
			return new \WP_Error( 'ys_mcp_gs_page_unparsable', '這頁的區塊結構解析失敗（' . $tree->get_error_message() . '）。' );
		}
		$globals = YSGsEnvironment::global_map();
		$prep    = self::prepare_locals( $items, $globals );
		if ( is_wp_error( $prep ) ) {
			return $prep;
		}
		$warnings = $prep['warnings'];
		$managed  = $prep['names'];

		// 每個要管的類別，找第一個使用它的區塊當 originalID 與 tag。
		$flat = YSGsBlockText::flatten( $tree );
		foreach ( $prep['entries'] as $name => &$entry ) {
			foreach ( $flat as $node ) {
				if ( in_array( $name, YSGsEnvironment::class_tokens( $node['attrs'] ), true ) ) {
					$entry['originalID'] = (string) ( $node['attrs']['id'] ?? $node['attrs']['localId'] ?? '' );
					$entry['tag']        = (string) ( $node['attrs']['tag'] ?? $entry['tag'] );
					break;
				}
			}
		}
		unset( $entry );

		// 併入（或移除）每個使用它的區塊的 dynamicGClasses；由後往前改，前面的位置不受影響。
		$attached = [];
		$targets  = array_filter( $flat, static fn( $n ) => [] !== array_intersect( $managed, YSGsEnvironment::class_tokens( $n['attrs'] ) ) || self::dgc_has( $n['attrs'], $managed ) );
		usort( $targets, static fn( $a, $b ) => $b['start'] <=> $a['start'] );
		$new_content = $content;
		foreach ( $targets as $node ) {
			$attrs  = $node['attrs'];
			$tokens = YSGsEnvironment::class_tokens( $attrs );
			$dgc    = array_values( array_filter( (array) ( $attrs['dynamicGClasses'] ?? [] ), static fn( $e ) => ! ( is_array( $e ) && in_array( (string) ( $e['value'] ?? '' ), $managed, true ) ) ) );
			foreach ( $managed as $name ) {
				if ( in_array( $name, $tokens, true ) && isset( $prep['entries'][ $name ] ) ) {
					$dgc[]               = $prep['entries'][ $name ];
					$attached[ $name ][] = (string) ( $attrs['id'] ?? $node['path'] );
				}
			}
			if ( [] === $dgc ) {
				unset( $attrs['dynamicGClasses'] );
			} else {
				$attrs['dynamicGClasses'] = $dgc;
			}
			$new_content = YSGsBlockText::replace_attrs( $new_content, $node, $attrs );
		}
		foreach ( $prep['entries'] as $name => $entry ) {
			if ( ! isset( $attached[ $name ] ) ) {
				$warnings[] = self::item( 'class_unused', $name, '本頁沒有區塊的 className 用到 ' . $name . '：樣式已存，但要先在區塊的 className 加上它才會生效，且之後在編輯器存檔可能被丟掉。' );
			}
		}
		foreach ( $prep['removed'] as $name ) {
			foreach ( $flat as $node ) {
				if ( in_array( $name, YSGsEnvironment::class_tokens( $node['attrs'] ), true ) ) {
					$warnings[] = self::item( 'class_still_used', $name, $name . ' 已刪除，但區塊 ' . $node['path'] . ' 的 className 還在用。' );
					break;
				}
			}
		}

		$old_css = (string) get_post_meta( $post->ID, YSGsEnvironment::POST_CSS_META, true );
		$new_css = $old_css;
		foreach ( $managed as $name ) {
			$new_css = YSGsCssParser::remove_class_rules( $new_css, $name );
		}
		$new_css = self::css_with_locals( $new_css, $prep['css'] );
		// 0.3.0-beta.10：併入 local 類別定義（含 tag）之後的整頁內容跟原本的比，新的不安全 HTML 拒收。
		$unsafe = YSHtmlGuard::check_document( $new_content, $content, 'content' );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		$warnings = array_merge( $warnings, array_map( static fn( string $w ): array => self::item( 'unsafe_html', '', $w ), $unsafe ) );

		$result = self::commit( $post, $new_content, $new_css );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return [
			'message'          => '已更新本頁 local 類別：' . implode( '、', $managed ) . '。',
			'attached_blocks'  => $attached,
		] + $result + [ 'warnings' => self::messages( $warnings ) ];
	}

	/**
	 * greenshift-page-write：整頁替換。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function page_write( $input = null ) {
		$plan = self::plan_page_write( is_array( $input ) ? $input : [], true );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$post   = $plan['post'];
		$result = self::commit( $post, $plan['content'], $plan['css'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return [
			'message'      => '已整頁替換 #' . $post->ID . '。修改前的內容在修訂版本 #' . (int) $result['before_revision_id'] . '。',
			'diff_summary' => self::diff_summary( $plan['old_tree'], $plan['new_tree'] ),
		] + $result + [ 'warnings' => self::messages( $plan['warnings'] ) ];
	}

	/**
	 * page-write 的核准前驗證：樂觀鎖、區塊與 local CSS 檢查、縮減保護（不看暫時的編輯鎖，執行時再檢查）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_page_write( $input = null ) {
		$plan = self::plan_page_write( is_array( $input ) ? $input : [], false );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * page-write 的核准單預覽：區塊數改之前與改之後、頂層保留／新增／移除、local 類別變動（唯讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_page_write( $input = null ) {
		$plan = self::plan_page_write( is_array( $input ) ? $input : [], false );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$post   = $plan['post'];
		$diff   = self::diff_summary( $plan['old_tree'], $plan['new_tree'] );
		$shrink = $plan['old_n'] > 0 && $plan['new_n'] * 2 < $plan['old_n'];
		$rows   = [
			[ 'label' => __( '頁面', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: ID 2: 標題 3: 狀態 */ __( '#%1$s「%2$s」（%3$s）', 'ys-mcp' ), $post->ID, get_the_title( $post ), $post->post_status ) ],
			[ 'label' => __( '區塊數', 'ys-mcp' ), 'value' => $plan['old_n'] . ' → ' . $plan['new_n'], 'tone' => $shrink ? 'danger' : 'warning' ],
			[ 'label' => __( '頂層區塊', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 原本的數量 2: 之後的數量 3: 保留 4: 新增 5: 移除 */ __( '原本 %1$s、之後 %2$s（保留 %3$s、新增 %4$s、移除 %5$s）', 'ys-mcp' ), $diff['top_level_before'], $diff['top_level_after'], $diff['kept'], $diff['added'], $diff['removed'] ), 'tone' => $diff['removed'] > 0 ? 'warning' : 'normal' ],
		];
		if ( [] !== $plan['local_names'] ) {
			$rows[] = [ 'label' => __( '改動的 local 類別', 'ys-mcp' ), 'value' => implode( __( '、', 'ys-mcp' ), $plan['local_names'] ) ];
		}
		$warnings = self::messages( array_slice( $plan['warnings'], 0, 10 ) );
		if ( $shrink ) {
			array_unshift( $warnings, __( '新內容的區塊數不到原本一半（allow_shrink=true）：大部分內容會被換掉。', 'ys-mcp' ) );
		}
		if ( 'publish' === $post->post_status ) {
			$warnings[] = __( '這頁已發佈，核准後前台立即生效（寫前會存修訂版，可還原）。', 'ys-mcp' );
		}
		return [
			'summary'  => $diff['removed'] > 0 ? sprintf( /* translators: 1: ID 2: 原本的數量 3: 之後的數量 4: 移除的數量 */ __( '頁面 #%1$s 整頁替換：區塊 %2$s → %3$s，移除 %4$s 個頂層區塊', 'ys-mcp' ), $post->ID, $plan['old_n'], $plan['new_n'], $diff['removed'] ) : sprintf( /* translators: 1: ID 2: 原本的數量 3: 之後的數量 */ __( '頁面 #%1$s 整頁替換：區塊 %2$s → %3$s', 'ys-mcp' ), $post->ID, $plan['old_n'], $plan['new_n'] ),
			'rows'     => $rows,
			'warnings' => array_values( array_filter( $warnings, static fn( string $w ): bool => '' !== $w ) ),
		];
	}

	/**
	 * page-write 的檢查與要寫的內容（驗證、預覽、執行共用；只讀）。
	 *
	 * @param array<string, mixed> $input      輸入。
	 * @param bool                 $check_lock 是否檢查編輯鎖（執行時才檢查）。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function plan_page_write( array $input, bool $check_lock ) {
		$has_local = ! empty( $input['local_css'] );
		$post      = self::writable_post( $input, $has_local, $check_lock );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$old_tree = YSGsBlockText::tokenize( (string) $post->post_content );
		$globals  = YSGsEnvironment::global_map();
		$locals   = is_array( $old_tree ) ? YSGsEnvironment::local_definitions( $old_tree ) : [];
		$prep     = self::prepare_locals( (array) ( $input['local_css'] ?? [] ), $globals );
		if ( is_wp_error( $prep ) ) {
			return $prep;
		}
		foreach ( $prep['removed'] as $name ) {
			unset( $locals[ $name ] );
		}
		$locals   = array_merge( $locals, $prep['entries'] );
		$warnings = $prep['warnings'];

		$markup = (string) ( $input['markup'] ?? '' );
		$check  = YSGsMarkupValidator::validate( $markup, self::markup_ctx( array_keys( $globals ), array_keys( $locals ) ) );
		if ( [] !== $check['errors'] ) {
			return self::validation_error( $check['errors'] );
		}
		$attrs = self::block_attrs_check( $markup, (string) $post->post_content );
		if ( is_wp_error( $attrs ) ) {
			return $attrs;
		}
		$warnings = array_merge( $warnings, $check['warnings'], $attrs );
		$norm     = self::normalize_markup( $markup, $globals, $locals );
		$warnings = array_merge( $warnings, $norm['warnings'] );
		// 0.3.0-beta.10：正規化（併入 local 類別定義）之後才是要存的內容：跟資料庫裡的舊內容比，新的不安全 HTML 拒收。
		$unsafe = YSHtmlGuard::check_document( $norm['content'], (string) $post->post_content, 'markup' );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		$warnings = array_merge( $warnings, array_map( static fn( string $w ): array => self::item( 'unsafe_html', '', $w ), $unsafe ) );

		$new_tree = YSGsBlockText::tokenize( $norm['content'] );
		$old_n    = is_array( $old_tree ) ? YSGsBlockText::count( $old_tree ) : 0;
		$new_n    = is_array( $new_tree ) ? YSGsBlockText::count( $new_tree ) : 0;
		if ( $old_n > 0 && $new_n * 2 < $old_n && empty( $input['allow_shrink'] ) ) {
			return new \WP_Error( 'ys_mcp_gs_shrink_blocked', 'shrink_blocked：新內容只有 ' . $new_n . ' 個區塊，不到原本 ' . $old_n . ' 個的一半。確定要刪掉大部分內容，請加 allow_shrink: true 再送。' );
		}

		$new_css = null;
		if ( $has_local ) {
			$new_css = (string) get_post_meta( $post->ID, YSGsEnvironment::POST_CSS_META, true );
			foreach ( $prep['names'] as $name ) {
				$new_css = YSGsCssParser::remove_class_rules( $new_css, $name );
			}
			$new_css = self::css_with_locals( $new_css, $prep['css'] );
		}
		return [
			'post'        => $post,
			'content'     => $norm['content'],
			'css'         => $new_css,
			'old_tree'    => is_array( $old_tree ) ? $old_tree : [],
			'new_tree'    => is_array( $new_tree ) ? $new_tree : [],
			'old_n'       => $old_n,
			'new_n'       => $new_n,
			'local_names' => array_values( array_map( 'strval', (array) $prep['names'] ) ),
			'warnings'    => $warnings,
		];
	}

	/**
	 * greenshift-class-upsert：新增或修改全域類別（全站生效；破壞性，新授權預設要核准）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function class_upsert( $input = null ) {
		global $wpdb;
		$plan = self::plan_class_upsert( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$value    = $plan['value'];
		$raw      = $plan['raw'];
		$settings = $plan['settings'];
		$classes  = $plan['classes'];
		$index    = $plan['index'];
		$entry    = $plan['entry'];
		$warnings = $plan['warnings'];
		if ( null !== $index ) {
			$classes[ $index ] = $entry;
		} else {
			$classes[] = $entry;
		}
		$settings['global_classes'] = $classes;
		$new_raw                    = maybe_serialize( $settings );

		// 比對原值再寫：只有在 option 仍是讀到的那一份時才寫入（影響 1 列才算成功）。
		if ( null === $raw ) {
			$affected = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'auto')", YSGsEnvironment::OPTION, $new_raw ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$affected = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s", $new_raw, YSGsEnvironment::OPTION, $raw ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		wp_cache_delete( YSGsEnvironment::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		if ( 1 !== (int) $affected ) {
			return new \WP_Error( 'ys_mcp_gs_content_changed', 'content_changed：寫入時全域設定剛好被別人改了，沒有寫入。請重新讀取再送。' );
		}
		$check = YSGsEnvironment::global_map();
		if ( ! isset( $check[ $value ] ) || YSGsEnvironment::entry_hash( $check[ $value ] ) !== YSGsEnvironment::entry_hash( $entry ) ) {
			// 讀回不符：寫回原值。
			if ( null === $raw ) {
				$wpdb->delete( $wpdb->options, [ 'option_name' => YSGsEnvironment::OPTION ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			} else {
				$wpdb->update( $wpdb->options, [ 'option_value' => $raw ], [ 'option_name' => YSGsEnvironment::OPTION ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			wp_cache_delete( YSGsEnvironment::OPTION, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			return new \WP_Error( 'ys_mcp_gs_readback_failed', '寫入後讀回不一致，已還原，沒有改動。' );
		}
		// 1.7.2：記下新增的名稱，之後才認得是自己建的、改得動。
		if ( null === $index && ! YSGsClassNames::remember( $value ) ) {
			$warnings[] = self::item( 'class_name_not_recorded', $value, '類別已經新增，但名稱沒有記下來；之後要改它會被當成站上原本就有的類別而拒收。請告訴使用者。' );
		}
		YSCachePurger::on_site_wide( __( 'GreenShift 全域類別', 'ys-mcp' ) );
		// 0.3.0-beta.8：GreenShift 自己的類別清單（greenshift_global_classes）跟著換掉或補上（主設定已經寫好，這份失敗不還原主設定）。
		$copy = self::sync_copy( $value, $entry );
		if ( 'changed' === $copy ) {
			$warnings[] = self::item( 'global_classes_copy_changed', $value, 'greenshift_global_classes（GreenShift 自己的 abilities 讀的類別清單）在寫入時剛好被別人改了，這份沒有同步；前台與編輯器照 gspb_global_settings，不受影響。之後再 upsert 一次這個類別會補上。' );
		} elseif ( 'unreadable' === $copy ) {
			$warnings[] = self::item( 'global_classes_copy_unreadable', $value, 'greenshift_global_classes（GreenShift 自己的 abilities 讀的類別清單）格式無法辨識，為了安全沒有同步；前台與編輯器照 gspb_global_settings，不受影響。在 GreenShift 設定頁存一次會重寫這份。' );
		}

		$usage      = YSGsReadTools::usage( $value, 20 );
		$warnings[] = self::item( 'dgc_copies_not_synced', $value, '頁面區塊裡內嵌的 dynamicGClasses 副本不會跟著改（前台以全域設定為準）；使用者在編輯器打開那些頁面時，GreenShift 會用新定義。' );
		return [
			'message'             => ( null === $index ? '已新增' : '已修改' ) . '全域類別 ' . $value . '，全站生效。',
			'created'             => null === $index,
			'hash'                => YSGsEnvironment::classes_hash( YSGsEnvironment::settings() ),
			'class_hash'          => YSGsEnvironment::entry_hash( $entry ),
			'global_classes_copy' => $copy,
			'usage_total'         => $usage['total'],
			'external_refs'       => YSGsReadTools::external_refs( $value ),
			'warnings'            => self::messages( $warnings ),
		];
	}

	/**
	 * 0.3.0-beta.8：GreenShift 自己的類別清單 greenshift_global_classes（GreenShift 13 的設定頁存檔時整份寫入；
	 * 編輯器與前台只讀 gspb_global_settings，這份只有 GreenShift 的 abilities greenshift/get-custom-classes、add-custom-classes 讀寫）。
	 * 照 add-custom-classes 的合併法：依 value 換掉最後一筆同名的，沒有就補在最後；只在這份裡的條目不動。
	 * 這份不存在就不建（不新增 wp_options 列；GreenShift 也只在設定頁存檔時才建）。寫法同主設定：比對原值再寫，寫完讀回。
	 *
	 * @param string               $value 類別名。
	 * @param array<string, mixed> $entry 寫進主設定的條目。
	 * @return string synced（已一致）／absent（這份不存在）／changed（寫入時被改了，沒寫）／unreadable（不是陣列，沒寫）
	 */
	private static function sync_copy( string $value, array $entry ): string {
		global $wpdb;
		$state = self::copy_state( $value );
		if ( 'ready' !== $state['state'] ) {
			return $state['state'];
		}
		$list = $state['list'];
		if ( null !== $state['index'] ) {
			$list[ $state['index'] ] = $entry;
		} else {
			$list[] = $entry;
		}
		$new_raw = maybe_serialize( $list );
		if ( $new_raw === $state['raw'] ) {
			return 'synced';
		}
		$affected = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s", $new_raw, self::COPY_OPTION, $state['raw'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( self::COPY_OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		if ( 1 !== (int) $affected ) {
			return 'changed';
		}
		$after = self::copy_state( $value );
		return 'ready' === $after['state'] && null !== $after['index'] && YSGsEnvironment::entry_hash( (array) $after['list'][ $after['index'] ] ) === YSGsEnvironment::entry_hash( $entry ) ? 'synced' : 'changed';
	}

	/**
	 * greenshift_global_classes 現在的樣子（直接讀資料表，不經 option 快取）。
	 *
	 * @param string $value 類別名。
	 * @return array{state: string, raw: ?string, list: array<int|string, mixed>, index: int|string|null}
	 */
	private static function copy_state( string $value ): array {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::COPY_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$out = [
			'state' => 'absent',
			'raw'   => null,
			'list'  => [],
			'index' => null,
		];
		if ( null === $raw ) {
			return $out;
		}
		$list = maybe_unserialize( (string) $raw );
		if ( ! is_array( $list ) ) {
			$out['state'] = 'unreadable';
			return $out;
		}
		$index = null;
		foreach ( $list as $i => $item ) {
			if ( is_array( $item ) && $value === (string) ( $item['value'] ?? '' ) ) {
				$index = $i; // 同名有好幾筆時換最後一筆（同 GreenShift 的 add-custom-classes）。
			}
		}
		return [
			'state' => 'ready',
			'raw'   => (string) $raw,
			'list'  => $list,
			'index' => $index,
		];
	}

	/**
	 * class-upsert 的核准前驗證：名稱與前綴、兩個樂觀鎖、CSS 檢查（執行時會再檢查一次）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_class_upsert( $input = null ) {
		$plan = self::plan_class_upsert( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * class-upsert 的核准單預覽：新增或修改、全站多少頁在用、外部參照、CSS 改之前與改之後（唯讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_class_upsert( $input = null ) {
		$plan = self::plan_class_upsert( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$value    = $plan['value'];
		$creating = null === $plan['index'];
		$usage    = YSGsReadTools::usage( $value, 10 );
		$refs     = YSGsReadTools::external_refs( $value );
		$pages    = [];
		foreach ( (array) ( $usage['items'] ?? [] ) as $item ) {
			$pages[] = sprintf( /* translators: 1: ID 2: 標題 3: 次數 */ __( '#%1$s「%2$s」×%3$s', 'ys-mcp' ), (int) ( $item['id'] ?? 0 ), (string) ( $item['title'] ?? '' ), (int) ( $item['count'] ?? 0 ) );
		}
		$old_css = (string) ( $plan['old']['css'] ?? '' );
		$new_css = (string) $plan['entry']['css'];
		$rows    = [
			[ 'label' => YSAdminUi::pick( __( '類別|CSS', 'ys-mcp' ) ), 'value' => $value ],
			[ 'label' => YSAdminUi::pick( __( '動作|核准單', 'ys-mcp' ) ), 'value' => $creating ? __( '新增', 'ys-mcp' ) : __( '修改', 'ys-mcp' ), 'tone' => $creating ? 'normal' : 'warning' ],
			[ 'label' => __( '用到的頁面', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 數量 */ __( '%s 頁', 'ys-mcp' ), (int) ( $usage['total'] ?? 0 ) ) . ( [] !== $pages ? "\n" . implode( "\n", $pages ) : '' ), 'tone' => ! $creating && (int) ( $usage['total'] ?? 0 ) > 0 ? 'warning' : 'normal' ],
		];
		if ( [] !== $refs ) {
			$rows[] = [ 'label' => __( '外部 CSS 也用到', 'ys-mcp' ), 'value' => implode( __( '、', 'ys-mcp' ), $refs ) ];
		}
		if ( ! $creating ) {
			$rows[] = [ 'label' => __( '原本的 CSS', 'ys-mcp' ), 'value' => $old_css ];
		}
		$rows[] = [ 'label' => $creating ? 'CSS' : __( '新的 CSS', 'ys-mcp' ), 'value' => $new_css, 'tone' => ! $creating && $old_css !== $new_css ? 'warning' : 'normal' ];
		// 0.3.0-beta.8：GreenShift 自己的類別清單會不會跟著改。
		$copy   = self::copy_state( $value );
		$rows[] = [
			'label' => __( 'GreenShift 類別清單副本', 'ys-mcp' ),
			'value' => 'absent' === $copy['state'] ? __( 'greenshift_global_classes 不存在，不建立（前台與編輯器只讀 gspb_global_settings）', 'ys-mcp' )
				: ( 'unreadable' === $copy['state'] ? __( 'greenshift_global_classes 格式無法辨識，不會同步（前台與編輯器只讀 gspb_global_settings）', 'ys-mcp' )
				: ( null !== $copy['index'] ? __( 'greenshift_global_classes 會跟著換成新版（GreenShift 自己的 abilities 讀這份）', 'ys-mcp' ) : __( 'greenshift_global_classes 會跟著補上這一筆（GreenShift 自己的 abilities 讀這份）', 'ys-mcp' ) ) ),
			'tone'  => 'unreadable' === $copy['state'] ? 'warning' : 'normal',
		];
		$warnings = self::messages( array_slice( $plan['warnings'], 0, 10 ) );
		if ( ! $creating ) {
			array_unshift( $warnings, sprintf( /* translators: %s: 類別 */ __( '全域類別改了全站立即生效：所有用到 %s 的頁面都會變。', 'ys-mcp' ), $value ) );
		}
		return [
			'summary'  => $creating ? sprintf( /* translators: %s: 類別 */ __( '新增全域類別 %s', 'ys-mcp' ), $value ) : sprintf( /* translators: 1: 類別 2: 數量 */ __( '修改全域類別 %1$s（%2$s 頁在用）', 'ys-mcp' ), $value, (int) ( $usage['total'] ?? 0 ) ),
			'rows'     => $rows,
			'warnings' => array_values( array_filter( $warnings, static fn( string $w ): bool => '' !== $w ) ),
		];
	}

	/**
	 * class-upsert 的檢查與要寫的類別（驗證、預覽、執行共用；只讀）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function plan_class_upsert( array $input ) {
		$value    = (string) ( $input['value'] ?? '' );
		// 0.3.0-beta.4：模組宣告的樣式類別（含修飾類別；模組被排除時也算，它的 CSS 照樣在前台）不准建立或修改同名的全域類別。
		$module = self::module_owner( $value );
		if ( '' !== $module ) {
			return new \WP_Error( 'ys_mcp_gs_class_is_module', 'class_is_module：' . $value . ' 是模組「' . $module . '」用 ys_mcp_register 宣告的樣式類別，樣式在模組自己的 CSS；不能建立或修改同名的全域類別（會蓋掉或打架模組的樣式）。要用它就直接在 className 引用；要不同的樣子請另取' . YSGsClassNames::hint() . '的新名稱，或請模組開發者改模組的 CSS。' );
		}
		// 0.3.0-beta.6：模組的保留前綴（模組被排除時也算，它的 CSS 照樣在前台）開頭的全域類別不准建立或修改。
		$reserved = self::reserved_owner( $value );
		if ( null !== $reserved ) {
			return new \WP_Error( 'ys_mcp_gs_class_is_module_prefix', self::reserved_upsert_message( $value, $reserved ) );
		}
		// 0.4.0-beta.1：模組前台 .css 裡的類別選擇器（模組沒宣告成樣式類別、也不是保留前綴，例如 ys-sec）一律拒收：
		// 同名的全域類別會蓋掉或打架模組自己的樣式。
		$front = self::front_css_owner( $value );
		if ( null !== $front ) {
			return new \WP_Error( 'ys_mcp_gs_class_in_module_css', self::front_css_upsert_message( $value, $front ) );
		}
		$name_problem = self::name_problem( $value );
		if ( '' !== $name_problem ) {
			return new \WP_Error( 'ys_mcp_gs_class_name', $name_problem );
		}

		$raw      = YSGsEnvironment::raw_option();
		$settings = YSGsEnvironment::settings( $raw );
		if ( null !== $raw && ! is_array( maybe_unserialize( $raw ) ) ) {
			return new \WP_Error( 'ys_mcp_gs_option_unreadable', 'GreenShift 全域設定的格式無法辨識，為了安全不寫入。' );
		}
		if ( (string) ( $input['expected_option_hash'] ?? '' ) !== YSGsEnvironment::classes_hash( $settings ) ) {
			return new \WP_Error( 'ys_mcp_gs_content_changed', 'content_changed：全域類別在你讀取之後被改過，請重新呼叫 greenshift-classes-list 拿新的 hash 再送。' );
		}
		$classes = isset( $settings['global_classes'] ) && is_array( $settings['global_classes'] ) ? array_values( $settings['global_classes'] ) : [];
		$index   = null;
		foreach ( $classes as $i => $entry ) {
			if ( is_array( $entry ) && ( $entry['value'] ?? null ) === $value ) {
				$index = $i;
				break;
			}
		}
		// 1.7.2：站上原本就有的類別（不是 class-upsert 新增的）唯讀，也不准用它的名稱新增。
		if ( ! YSGsClassNames::is_managed( $value ) ) {
			if ( null !== $index || self::is_site_class( $value, $settings ) ) {
				return new \WP_Error( 'ys_mcp_gs_class_readonly', self::readonly_message( $value ) );
			}
		}
		$expected_class = (string) ( $input['expected_class_hash'] ?? '' );
		if ( 'new' === $expected_class && null !== $index ) {
			return new \WP_Error( 'ys_mcp_gs_class_exists', $value . ' 已經存在；要修改請先 greenshift-class-get 拿 hash，填進 expected_class_hash。' );
		}
		if ( 'new' !== $expected_class && ( null === $index || YSGsEnvironment::entry_hash( (array) $classes[ $index ] ) !== $expected_class ) ) {
			return new \WP_Error( 'ys_mcp_gs_content_changed', null === $index ? $value . ' 不存在；新增請把 expected_class_hash 填 "new"。' : 'content_changed：' . $value . ' 在你讀取之後被改過，請重新 greenshift-class-get。' );
		}

		// 驗證 CSS（主規則＋子選擇器＋extra）。
		$global_names = array_map( static fn( $e ) => (string) ( $e['value'] ?? '' ), array_filter( $classes, 'is_array' ) );
		$ctx          = [
			'global_names' => $global_names,
			'palette'      => YSGsEnvironment::palette(),
		];
		$css          = (string) ( $input['css'] ?? '' );
		$errors       = [];
		$warnings     = [];
		$res          = YSGsCssValidator::validate( $css, $value, 'global', $ctx + [ 'path' => 'css' ] );
		$errors       = array_merge( $errors, $res['errors'] );
		$warnings     = array_merge( $warnings, $res['warnings'] );
		$all_css      = $css;
		foreach ( (array) ( $input['selectors'] ?? [] ) as $i => $sel ) {
			$sel_value = is_array( $sel ) ? (string) ( $sel['value'] ?? '' ) : '';
			$sel_css   = is_array( $sel ) ? (string) ( $sel['css'] ?? '' ) : '';
			if ( '' === $sel_value || ! in_array( $sel_value[0], [ ' ', ':', '.', '>', '[' ], true ) ) {
				$errors[] = self::item( 'selector_invalid', 'selectors[' . $i . ']', '子選擇器的 value 要以空白（後代，例 " li"）或 : 開頭。' );
				continue;
			}
			$res      = YSGsCssValidator::validate( $sel_css, $value, 'global', $ctx + [ 'path' => 'selectors[' . $i . ']' ] );
			$errors   = array_merge( $errors, $res['errors'] );
			$warnings = array_merge( $warnings, $res['warnings'] );
			$all_css .= $sel_css;
		}
		$extra = (string) ( $input['extra_css'] ?? '' );
		if ( '' !== trim( $extra ) ) {
			$res      = YSGsCssValidator::validate_extra( $extra, $ctx + [ 'path' => 'extra_css' ] );
			$errors   = array_merge( $errors, $res['errors'] );
			$warnings = array_merge( $warnings, $res['warnings'] );
		}
		if ( [] !== $errors ) {
			return self::validation_error( $errors );
		}

		$built = YSGsCssParser::rebuild_entry( $value, $all_css, YSGsEnvironment::slot_map() );
		$sa    = $built['style_attributes'];
		if ( '' !== trim( $extra ) ) {
			$sa['customCSS_Extra'] = ( $sa['customCSS_Extra'] ?? '' ) . $extra;
		}
		$old   = null !== $index ? (array) $classes[ $index ] : [];
		$entry = [
			'value'         => $value,
			'type'          => 'global',
			'label'         => $value,
			'css'           => YSGsCssParser::main_css( $value, $all_css ) . YSGsCssParser::render_extra( $extra, $value ),
			'attributes'    => [ 'styleAttributes' => $sa ],
			'originalID'    => (string) ( $old['originalID'] ?? ( 'gsbp-' . substr( md5( $value ), 0, 7 ) ) ),
			'originalBlock' => 'greenshift-blocks/element',
			'tag'           => preg_match( '/^[a-z][a-z0-9]*$/', (string) ( $input['tag'] ?? '' ) ) ? (string) $input['tag'] : (string) ( $old['tag'] ?? 'div' ),
			'selectors'     => $built['selectors'],
		];
		return [
			'value'    => $value,
			'raw'      => $raw,
			'settings' => $settings,
			'classes'  => $classes,
			'index'    => $index,
			'old'      => $old,
			'entry'    => $entry,
			'warnings' => $warnings,
		];
	}

	/**
	 * 全域類別名撞到哪個模組宣告的樣式類別（0.3.0-beta.4；class-upsert 與 markup-validate 的 global_css 共用）。
	 * 收下的註冊都算（模組被黑名單或 ys_mcp_modules 排除時，它的 CSS 照樣在前台）。
	 *
	 * @param string $value 類別名。
	 * @return string 模組代稱；沒有撞名回空字串。
	 */
	public static function module_owner( string $value ): string {
		if ( '' === $value ) {
			return '';
		}
		return (string) ( YSGsEnvironment::module_class_names( true )[ $value ] ?? '' );
	}

	/**
	 * 全域類別名不合命名法則時的說明（1.7.2；class-upsert 與 markup-validate 的 global_css 共用）。可以用回空字串。
	 *
	 * @param string $value 類別名。
	 */
	public static function name_problem( string $value ): string {
		$why = isset( YSGsEnvironment::global_map()[ $value ] ) ? '' : YSGsClassNames::problem( $value );
		return '' === $why ? '' : 'class_name：全域類別名「' . mb_substr( $value, 0, 80 ) . '」不能用：' . $why . '。' . YSGsClassNames::rules();
	}

	/**
	 * 這個名稱是不是站上原本就有的全域類別（1.7.2；不是 class-upsert 管的，class-upsert 與 markup-validate 共用）。
	 * 主設定的類別、只有 CSS 的舊條目，以及 greenshift_global_classes 那份都算。
	 *
	 * @param string               $value    類別名。
	 * @param array<string, mixed> $settings GreenShift 全域設定。
	 */
	public static function is_site_class( string $value, array $settings ): bool {
		if ( '' === $value || YSGsClassNames::is_managed( $value ) ) {
			return false;
		}
		if ( isset( YSGsEnvironment::global_map()[ $value ] ) || null !== self::copy_state( $value )['index'] ) {
			return true;
		}
		foreach ( YSGsEnvironment::legacy_classes( $settings ) as $row ) {
			if ( in_array( $value, $row['names'], true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 站上原本就有的類別拒收時的說明。
	 *
	 * @param string $value 類別名。
	 */
	public static function readonly_message( string $value ): string {
		return 'class_readonly：' . $value . ' 是站上原本就有的全域類別（不是 AI 建的），工具不改。要用它的樣子就直接在 className 引用；要不同的樣子請另取一個新名稱，或請使用者在 GreenShift 編輯器改。';
	}

	/**
	 * 全域類別名用了哪個模組的保留前綴（0.3.0-beta.6；class-upsert 與 markup-validate 的 global_css 共用）。
	 * 收下的註冊都算（模組被排除在模組清單外時，它的 CSS 照樣在前台）。
	 *
	 * @param string $value 類別名。
	 * @return array{prefix: string, module: string, module_name: string}|null 沒有回 null。
	 */
	public static function reserved_owner( string $value ): ?array {
		return '' === $value ? null : YSGsEnvironment::reserved_prefix_for( $value );
	}

	/**
	 * 全域類別名是不是模組前台 .css 裡的類別選擇器（0.4.0-beta.1；class-upsert 與 markup-validate 的 global_css 共用）。
	 * 偵測到的模組，加上收下註冊、但被排除的模組（CSS 照樣在前台）。
	 *
	 * @param string $value 類別名。
	 * @return array{slug: string, module: string, file: string}|null 沒有回 null。
	 */
	public static function front_css_owner( string $value ): ?array {
		if ( '' === $value ) {
			return null;
		}
		$hit = YSGsEnvironment::module_front_class_sources()[ $value ] ?? null;
		return is_array( $hit ) ? $hit : null;
	}

	/**
	 * class-upsert 撞到模組前台 CSS 類別的說明（0.4.0-beta.1）。
	 *
	 * @param string                                           $value 類別名。
	 * @param array{slug: string, module: string, file: string} $hit   front_css_owner() 的結果。
	 */
	public static function front_css_upsert_message( string $value, array $hit ): string {
		return 'class_in_module_css：' . $value . ' 是模組「' . (string) $hit['module'] . '」前台 CSS（' . (string) $hit['file'] . '）裡的類別選擇器 .' . $value
			. '；建立或修改同名的全域類別會蓋掉或打架模組自己的樣式，一律不收。要用模組的樣子就直接在 className 引用；要全站樣式請另取'
			. YSGsClassNames::hint() . '、不在模組 CSS 裡的名稱（先用 greenshift-classes-list 查）。';
	}

	/**
	 * class-upsert 撞到保留前綴的說明（0.3.0-beta.6）。
	 *
	 * @param string                                                 $value 類別名。
	 * @param array{prefix: string, module: string, module_name: string} $hit   reserved_owner() 的結果。
	 */
	public static function reserved_upsert_message( string $value, array $hit ): string {
		return 'class_is_module_prefix：' . $value . ' 用了模組「' . YSGsEnvironment::module_label( $hit ) . '」的保留前綴 ' . $hit['prefix']
			. '（模組宣告了自己的類別，這個開頭的類別由模組自己輸出）；不能建立或修改這個開頭的全域類別（會跟模組的樣式打架）。'
			. '要用模組的類別就直接在 className 引用（greenshift-classes-list 的 source=module）；要全站樣式請另取'
			. YSGsClassNames::hint() . '、不是保留前綴（site-info 的 reserved_prefixes）的名稱。';
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 可寫入的文章：存在、樂觀鎖（content_hash、需要時 css_hash）、沒有別人在編輯器開著。
	 *
	 * @param array<string, mixed> $input      輸入。
	 * @param bool                 $check_css  也要比對 expected_css_hash。
	 * @param bool                 $check_lock 檢查編輯鎖（核准前驗證與預覽不看這種暫時的鎖，執行時再檢查）。
	 * @return \WP_Post|\WP_Error
	 */
	private static function writable_post( array $input, bool $check_css = false, bool $check_lock = true ) {
		$post = YSGsEnvironment::resolve_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'trash' === $post->post_status ) {
			return new \WP_Error( 'ys_mcp_gs_trashed', '這篇在垃圾桶裡，請先從後台還原。' );
		}
		if ( (string) ( $input['expected_hash'] ?? '' ) !== md5( (string) $post->post_content ) ) {
			return new \WP_Error( 'ys_mcp_gs_content_changed', 'content_changed：頁面在你讀取之後被改過（或 expected_hash 不對）。請重新 greenshift-page-read，在新內容上重做。' );
		}
		if ( $check_css && (string) ( $input['expected_css_hash'] ?? '' ) !== md5( (string) get_post_meta( $post->ID, YSGsEnvironment::POST_CSS_META, true ) ) ) {
			return new \WP_Error( 'ys_mcp_gs_content_changed', 'content_changed：本頁 local CSS 在你讀取之後被改過（或 expected_css_hash 不對）。請重新 greenshift-page-read。' );
		}
		$locked = $check_lock ? YSGsEnvironment::locked_by( $post->ID ) : '';
		if ( '' !== $locked ) {
			return new \WP_Error( 'ys_mcp_gs_post_locked', 'post_locked：' . $locked . ' 正在編輯器開著這頁，請等對方存檔離開再改。' );
		}
		return $post;
	}

	/**
	 * 寫入內容與 local CSS，讀回比對，不符就還原。
	 *
	 * @param \WP_Post    $post        文章。
	 * @param string      $new_content 新內容。
	 * @param string|null $new_css     新的 _gspb_post_css（null＝不動）。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function commit( \WP_Post $post, string $new_content, ?string $new_css ) {
		global $wpdb;
		$id          = $post->ID;
		$old_content = (string) $post->post_content;
		$had_css     = metadata_exists( 'post', $id, YSGsEnvironment::POST_CSS_META );
		$old_css     = self::stored_css( $id );
		$content_chg = $new_content !== $old_content;
		$css_chg     = null !== $new_css && $new_css !== $old_css;
		if ( ! $content_chg && ! $css_chg ) {
			return [
				'content_hash'       => md5( $old_content ),
				'css_hash'           => md5( $old_css ),
				'revision_id'        => 0,
				'before_revision_id' => 0,
				'unchanged'          => true,
			];
		}

		// _gspb_post_css 只在這次寫入期間進修訂版。
		$revision_meta = static function ( $keys ) {
			$keys   = is_array( $keys ) ? $keys : [];
			$keys[] = YSGsEnvironment::POST_CSS_META;
			return array_values( array_unique( $keys ) );
		};
		add_filter( 'wp_post_revision_meta_keys', $revision_meta );
		$before = wp_revisions_enabled( $post ) ? wp_save_post_revision( $id ) : 0;
		$before = is_int( $before ) ? $before : self::latest_revision( $id );

		if ( $css_chg ) {
			if ( '' === $new_css ) {
				delete_post_meta( $id, YSGsEnvironment::POST_CSS_META );
			} else {
				update_post_meta( $id, YSGsEnvironment::POST_CSS_META, wp_slash( $new_css ) );
			}
		}
		$error = null;
		if ( $content_chg ) {
			$updated = wp_update_post(
				wp_slash(
					[
						'ID'           => $id,
						'post_content' => $new_content,
					]
				),
				true
			);
			if ( is_wp_error( $updated ) ) {
				$error = $updated;
			}
		} elseif ( wp_revisions_enabled( $post ) ) {
			wp_save_post_revision( $id );
		}
		remove_filter( 'wp_post_revision_meta_keys', $revision_meta );

		$stored     = self::stored_content( $id );
		$stored_css = self::stored_css( $id );
		$expect_css = null !== $new_css ? $new_css : $old_css;
		if ( null !== $error || ! self::readback_matches( $new_content, $stored ) || $stored_css !== $expect_css ) {
			// 還原：直接寫回原文（避免還原時又被 kses 改掉）。
			$wpdb->update( $wpdb->posts, [ 'post_content' => $old_content ], [ 'ID' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $had_css ) {
				update_post_meta( $id, YSGsEnvironment::POST_CSS_META, wp_slash( $old_css ) );
			} else {
				delete_post_meta( $id, YSGsEnvironment::POST_CSS_META );
			}
			clean_post_cache( $id );
			if ( null !== $error ) {
				return new \WP_Error( 'ys_mcp_gs_write_failed', '寫入失敗，已還原：' . $error->get_error_message() );
			}
			if ( $stored_css !== $expect_css ) {
				return new \WP_Error( 'ys_mcp_gs_readback_failed', '本頁 local CSS 寫入後讀回不一致，已還原，沒有改動。' );
			}
			return self::kses_error( $new_content, $stored );
		}
		return [
			'content_hash'       => md5( $stored ),
			'css_hash'           => md5( $stored_css ),
			'revision_id'        => self::latest_revision( $id ),
			'before_revision_id' => (int) $before,
		];
	}

	/**
	 * 讀回被改掉時的錯誤（多半是綁定帳號沒有 unfiltered_html，kses 拿掉了某些標籤或屬性）。
	 *
	 * @param string $intended 要寫的內容。
	 * @param string $stored   實際存下的內容。
	 */
	private static function kses_error( string $intended, string $stored ): \WP_Error {
		$count = static function ( string $html ): array {
			preg_match_all( '/<([a-z][a-z0-9-]*)\b/i', $html, $m );
			return array_count_values( array_map( 'strtolower', $m[1] ) );
		};
		$a       = $count( $intended );
		$b       = $count( $stored );
		$missing = [];
		foreach ( $a as $tag => $n ) {
			if ( ( $b[ $tag ] ?? 0 ) < $n ) {
				$missing[] = '<' . $tag . '>';
			}
		}
		return new \WP_Error(
			'ys_mcp_gs_kses_stripped',
			'kses_stripped：WordPress 存檔時改掉了部分內容（綁定帳號的 HTML 權限不足' . ( [] !== $missing ? '，被拿掉的標籤：' . implode( '、', array_slice( $missing, 0, 10 ) ) : '' ) . '），已還原，沒有改動。請換成允許的寫法（例如用圖片取代 svg），或請管理員處理。'
		);
	}

	/**
	 * 整理 local_css 輸入：驗證、產 dGC 條目、要寫進 meta 的 CSS。
	 *
	 * @param array<int, mixed>                   $items   輸入。
	 * @param array<string, array<string, mixed>> $globals 全域類別。
	 * @return array{entries: array<string, array<string, mixed>>, css: array<string, string>, names: string[], removed: string[], warnings: array<int, array<string, string>>}|\WP_Error
	 */
	private static function prepare_locals( array $items, array $globals ) {
		$ctx      = [
			'global_names'      => array_keys( $globals ),
			'module_names'      => [] === $items ? [] : YSGsEnvironment::module_class_names(),
			'reserved_prefixes' => [] === $items ? [] : YSGsEnvironment::reserved_prefix_map(),
			'front_classes'     => [] === $items ? [] : YSGsEnvironment::module_front_classes(),
			'palette'           => YSGsEnvironment::palette(),
		];
		$errors   = [];
		$warnings = [];
		$entries  = [];
		$css      = [];
		$names    = [];
		$removed  = [];
		foreach ( array_values( $items ) as $i => $item ) {
			$res      = self::check_local_class( $item, $ctx, 'local_css[' . $i . ']' );
			$errors   = array_merge( $errors, $res['errors'] );
			$warnings = array_merge( $warnings, $res['warnings'] );
			if ( [] !== $res['errors'] ) {
				continue;
			}
			$name = (string) $item['name'];
			if ( in_array( $name, $names, true ) ) {
				$errors[] = self::item( 'local_name_duplicate', 'local_css[' . $i . ']', $name . ' 重複了。' );
				continue;
			}
			$names[] = $name;
			if ( ! empty( $item['remove'] ) ) {
				$removed[] = $name;
				continue;
			}
			$item_css         = (string) ( $item['css'] ?? '' );
			$extra            = (string) ( $item['extra_css'] ?? '' );
			$entries[ $name ] = YSGsEnvironment::local_entry( $name, $item_css, $extra, '', (string) ( $item['tag'] ?? '' ) );
			$css[ $name ]     = $item_css . YSGsCssParser::render_extra( $extra, $name );
		}
		if ( [] !== $errors ) {
			return self::validation_error( $errors );
		}
		return [
			'entries'  => $entries,
			'css'      => $css,
			'names'    => $names,
			'removed'  => $removed,
			'warnings' => $warnings,
		];
	}

	/**
	 * 把 local 類別的 CSS 接到既有 CSS 後面。
	 *
	 * @param string                $css    既有 CSS。
	 * @param array<string, string> $locals 類別 => CSS。
	 */
	private static function css_with_locals( string $css, array $locals ): string {
		foreach ( $locals as $chunk ) {
			$css .= $chunk;
		}
		return $css;
	}

	/**
	 * 有 local_css 但沒有區塊用到的類別。
	 *
	 * @param array<string, string> $locals 類別 => CSS。
	 * @param string[]              $used   用到的 local 類別。
	 * @return array<int, array<string, string>>
	 */
	private static function unused_locals( array $locals, array $used ): array {
		$out = [];
		foreach ( array_keys( $locals ) as $name ) {
			if ( ! in_array( $name, $used, true ) ) {
				$out[] = self::item( 'class_unused', $name, 'local_css 的 ' . $name . ' 沒有區塊用到（className 沒有它）。' );
			}
		}
		return $out;
	}

	/**
	 * 遞迴補 dGC（parse_blocks 結構）。
	 *
	 * @param array<int, array<string, mixed>>    $blocks   區塊。
	 * @param string                              $prefix   父路徑。
	 * @param array<string, array<string, mixed>> $globals  全域類別。
	 * @param array<string, array<string, mixed>> $locals   local 類別。
	 * @param array<int, array<string, string>>   $warnings 警告。
	 * @param array<string, bool>                 $used     用到的 local。
	 * @return array<int, array<string, mixed>>
	 */
	private static function walk_normalize( array $blocks, string $prefix, array $globals, array &$locals, array &$warnings, array &$used ): array {
		$index = 0;
		foreach ( $blocks as $k => $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}
			$path  = '' === $prefix ? (string) $index : $prefix . '.' . $index;
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : [];
			foreach ( YSGsEnvironment::class_tokens( $attrs ) as $token ) {
				if ( isset( $locals[ $token ] ) && ! isset( $globals[ $token ] ) ) {
					$used[ $token ] = true;
					if ( '' === (string) ( $locals[ $token ]['originalID'] ?? '' ) ) {
						$locals[ $token ]['originalID'] = (string) ( $attrs['id'] ?? $attrs['localId'] ?? '' );
						$locals[ $token ]['tag']        = (string) ( $attrs['tag'] ?? ( $locals[ $token ]['tag'] ?? 'div' ) );
					}
				}
			}
			if ( 0 === strpos( (string) $block['blockName'], 'greenshift-blocks/' ) ) {
				$res                     = YSGsEnvironment::normalize_dgc( $attrs, $globals, $locals, $path );
				$blocks[ $k ]['attrs']   = $res['attrs'];
				$warnings                = array_merge( $warnings, $res['warnings'] );
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $k ]['innerBlocks'] = self::walk_normalize( $block['innerBlocks'], $path, $globals, $locals, $warnings, $used );
			}
			++$index;
		}
		return $blocks;
	}

	/**
	 * 區塊的 dGC 是否含要管的類別。
	 *
	 * @param array<string, mixed> $attrs   屬性。
	 * @param string[]             $managed 類別。
	 */
	private static function dgc_has( array $attrs, array $managed ): bool {
		foreach ( (array) ( $attrs['dynamicGClasses'] ?? [] ) as $entry ) {
			if ( is_array( $entry ) && in_array( (string) ( $entry['value'] ?? '' ), $managed, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 頂層區塊的增減摘要。
	 *
	 * @param array<int, array<string, mixed>> $old 舊樹。
	 * @param array<int, array<string, mixed>> $new 新樹。
	 * @return array<string, int>
	 */
	private static function diff_summary( array $old, array $new ): array {
		$key = static fn( array $n, int $i ): string => (string) ( $n['attrs']['id'] ?? $n['attrs']['localId'] ?? ( $n['name'] . '#' . $i ) );
		$o   = [];
		foreach ( $old as $i => $n ) {
			$o[ $key( $n, $i ) ] = true;
		}
		$kept  = 0;
		$added = 0;
		foreach ( $new as $i => $n ) {
			if ( isset( $o[ $key( $n, $i ) ] ) ) {
				++$kept;
				unset( $o[ $key( $n, $i ) ] );
			} else {
				++$added;
			}
		}
		return [
			'top_level_before' => count( $old ),
			'top_level_after'  => count( $new ),
			'kept'             => $kept,
			'added'            => $added,
			'removed'          => count( $o ),
		];
	}

	/**
	 * 可用來建頁的類型（page、post，或公開且有編輯畫面的自訂類型）。
	 *
	 * @param string $type 類型。
	 * @return \WP_Post_Type|\WP_Error
	 */
	private static function post_type_object( string $type ) {
		$object = get_post_type_object( $type );
		$ok     = $object instanceof \WP_Post_Type && ( in_array( $type, [ 'page', 'post' ], true ) || ( $object->public && $object->show_ui && 0 !== strpos( $type, 'wp_' ) && ! in_array( $type, [ 'attachment', 'gspbstylebook', 'elementor_library' ], true ) && 0 !== strpos( $type, 'ys_ec_' ) ) );
		if ( ! $ok ) {
			return new \WP_Error( 'ys_mcp_gs_post_type', '不能用這個類型建頁：' . mb_substr( $type, 0, 40 ) . '（可用 page、post 或公開的自訂類型）。' );
		}
		return $object;
	}

	/**
	 * 資料庫裡的內容（不經快取）。
	 *
	 * @param int $id 文章 ID。
	 */
	private static function stored_content( int $id ): string {
		global $wpdb;
		clean_post_cache( $id );
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 資料庫裡的 _gspb_post_css（不經快取）。
	 *
	 * @param int $id 文章 ID。
	 */
	private static function stored_css( int $id ): string {
		global $wpdb;
		wp_cache_delete( $id, 'post_meta' );
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1", $id, YSGsEnvironment::POST_CSS_META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 最新的修訂版 ID。
	 *
	 * @param int $id 文章 ID。
	 */
	private static function latest_revision( int $id ): int {
		$revisions = wp_get_post_revisions(
			$id,
			[
				'numberposts' => 1,
				'fields'      => 'ids',
			]
		);
		return [] === $revisions ? 0 : (int) reset( $revisions );
	}

	/**
	 * 0.3.0-beta.8：GreenShift 驗證器之後，跟 block-insert 一樣逐區塊核屬性（模組區塊自創的屬性、陣列子欄位、物件子鍵、型別）。
	 * GreenShift 規則 YSGsMarkupValidator 已經跑過，這裡不重跑（greenshift=false）。
	 *
	 * 0.3.0-beta.9：check_content 先跑不安全 HTML 檢查（YSHtmlGuard，一律嚴格、不接受允許原始 HTML）；給了 $old 時
	 * 跟舊內容逐塊比，沒變的區塊屬性不合規只警告、舊內容原本就有的不安全 HTML 只警告。
	 *
	 * @param string $markup 送來的 markup。
	 * @param string $old    舊內容（page-write：整頁；block-update：被換掉的那個區塊；page-create：空字串）。
	 * @return array<int, array<string, string>>|\WP_Error 警告項目。
	 */
	private static function block_attrs_check( string $markup, string $old = '' ) {
		$check = YSBlockTools::check_content(
			$markup,
			[
				'greenshift' => false,
				'field'      => 'markup',
				'old'        => $old,
				'update'     => '' !== $old,
			]
		);
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		return array_map( static fn( string $w ): array => self::item( 'block_attrs', '', $w ), $check['warnings'] );
	}

	/**
	 * 驗證沒過的錯誤。
	 *
	 * @param array<int, array<string, string>> $errors 錯誤。
	 */
	private static function validation_error( array $errors ): \WP_Error {
		foreach ( $errors as $e ) {
			if ( 'blockparse' === ( $e['code'] ?? '' ) ) {
				// 0.3.0-beta.11：區塊註解解析不了＝不安全，回 ys_mcp_unsafe_html（details kind=blockparse），跟 post-create／update、block-insert 同一個 code。
				return YSHtmlGuard::blockparse_error( new \WP_Error( (string) ( $e['reason'] ?? 'blockparse' ), (string) $e['message'] ), 'markup' );
			}
		}
		$lines = [];
		foreach ( array_slice( $errors, 0, 20 ) as $e ) {
			$lines[] = '- ' . $e['code'] . '：' . $e['message'];
		}
		if ( count( $errors ) > 20 ) {
			$lines[] = '- …另外還有 ' . ( count( $errors ) - 20 ) . ' 項';
		}
		return new \WP_Error( 'ys_mcp_gs_validation', "內容沒通過檢查，沒有寫入：\n" . implode( "\n", $lines ) );
	}

	/**
	 * 警告轉成「代碼：訊息」字串清單。
	 *
	 * @param array<int, array<string, string>> $items 警告。
	 * @return string[]
	 */
	private static function messages( array $items ): array {
		$out = [];
		foreach ( $items as $item ) {
			$out[] = sprintf( __( '%1$s：%2$s', 'ys-mcp' ), $item['code'], $item['message'] );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * 項目。
	 *
	 * @param string $code    代碼。
	 * @param string $path    位置。
	 * @param string $message 訊息。
	 * @return array<string, string>
	 */
	private static function item( string $code, string $path, string $message ): array {
		return [
			'code'    => $code,
			'path'    => $path,
			'message' => $message,
		];
	}
}
