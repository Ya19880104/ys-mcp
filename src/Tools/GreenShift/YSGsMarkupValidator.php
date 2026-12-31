<?php
/**
 * GreenShift：區塊標記檢查（page-create、page-write、block-update、markup-validate 共用，規格 §1.3）
 *
 * 一律拒收（不受模式影響）：<style、<script、on* 事件屬性、javascript:／vbscript:／data:text/html 網址、customJs、
 * Unicode 私用區字元、區塊 JSON 解析失敗、開關註解不平衡、不在白名單的區塊、沒有 unfiltered_html 卻用 core/html。
 * 依模式（預設 strict＝拒收；warn＝只警告）：HTML style=、區塊 JSON 的 style、
 * styleAttributes、inlineCssStyles、CSSRender、isVariation:"stylemanager"。
 * 警告：className 裡沒定義的類別（unknown_class；ctx unknown_class=error 時改拒收）。全域類別、本頁 local 類別、
 * 模組用 ys_mcp_register 宣告的樣式類別與修飾類別（0.3.0-beta.4，ctx module_names）都算有定義。
 * 沒定義的類別用了模組的保留前綴（0.3.0-beta.6，ctx reserved_prefixes）時，訊息改成「這是模組 X 的保留前綴，由模組自己輸出，
 * 不要手寫」（代碼與嚴重度不變）。
 * 0.4.0-beta.4：保留前綴開頭、又不是模組宣告的類別，寫入工具另外用 YSModuleBlockRules 拒收（module_reserved_prefix，
 * GreenShift 全域類別裡有也一樣；markup-validate 也跑），這裡的 unknown_class 警告照舊。
 *
 * @package YangSheep\MCP\Tools\GreenShift
 */

namespace YangSheep\MCP\Tools\GreenShift;

use YangSheep\MCP\Admin\YSAdminUi;

defined( 'ABSPATH' ) || exit;

final class YSGsMarkupValidator {

	/** 不必定義就能用的類別前綴（GreenShift 雜湊、WP、GreenShift 元件、主題、狀態）。 */
	private const FREE_PREFIXES = [ 'gsbp-', 'wp-', 'gs_', 'ct-', 'is-' ];

	/** 不必定義就能用的類別。 */
	private const FREE_CLASSES = [ 'alignfull', 'alignwide', 'aligncenter' ];

	/** 逐區塊樣式的屬性鍵。 */
	private const STYLE_KEYS = [ 'styleAttributes', 'inlineCssStyles', 'CSSRender' ];

	/**
	 * 檢查。
	 *
	 * @param string               $markup 區塊標記。
	 * @param array<string, mixed> $ctx    mode（strict／warn）、global_names、local_names、module_names（模組樣式類別名 => 代稱，
	 *                                     0.3.0-beta.4）、reserved_prefixes（保留前綴 => 模組，0.3.0-beta.6）、unfiltered_html、
	 *                                     allowed_blocks（額外允許的區塊名）、unknown_class（warning／error）。
	 * @return array{errors: array<int, array<string, string>>, warnings: array<int, array<string, string>>}
	 */
	public static function validate( string $markup, array $ctx = [] ): array {
		$errors   = [];
		$warnings = [];
		$strict   = 'warn' !== ( $ctx['mode'] ?? 'strict' );
		$style    = static function ( string $path, string $message ) use ( &$errors, &$warnings, $strict ): void {
			$item = self::item( 'inline_style_rejected', $path, YSAdminUi::sentences( [ $message, __( '請改用類別；需要新樣式用 greenshift-local-css-set 或 greenshift-class-upsert。', 'ys-mcp' ) ] ) );
			if ( $strict ) {
				$errors[] = $item;
			} else {
				$warnings[] = $item;
			}
		};

		if ( '' === trim( $markup ) ) {
			return [
				'errors'   => [ self::item( 'markup_empty', '', '內容是空的。' ) ],
				'warnings' => [],
			];
		}
		if ( ! wp_check_invalid_utf8( $markup ) && '' !== $markup ) {
			return [
				'errors'   => [ self::item( 'markup_invalid_utf8', '', '內容不是有效的 UTF-8。' ) ],
				'warnings' => [],
			];
		}
		if ( preg_match( '/[\x{E000}-\x{F8FF}]/u', $markup ) ) {
			$errors[] = self::item( 'private_use_char', '', '內容裡有 Unicode 私用區字元（U+E000–U+F8FF，常見於元件外掛的編輯模式記號），請拿掉。' );
		}

		$tree = YSGsBlockText::tokenize( $markup );
		if ( is_wp_error( $tree ) ) {
			// 0.3.0-beta.11：區塊註解太大、有 \x0B、最上層有沒配對的結尾註解（WordPress 從那裡起原樣輸出）：code 是 blockparse，
			// 寫入工具會回 ys_mcp_unsafe_html（details kind=blockparse），跟 post-create／update 那條一樣。
			$errors[] = YSGsBlockText::is_parse_error( $tree )
				? self::item( 'blockparse', '', $tree->get_error_message() ) + [ 'reason' => (string) $tree->get_error_code() ]
				: self::item( 'block_unbalanced', '', $tree->get_error_message() );
			return [
				'errors'   => $errors,
				'warnings' => $warnings,
			];
		}

		// 區塊註解以外的 HTML（含區塊之間的 freeform 文字）。
		// 0.3.0-beta.11：原本用 preg_replace('/<!--.*?-->/s')，沒關好的 <!-- 後面超過約 1MB 時 PCRE 跑不完回 null，
		// 整份變成空字串、<script> 也看不到。改成逐段找（語意一樣：<!-- 到它之後第一個 -->；找不到就保留到結尾）。
		$html = self::strip_comments( $markup );
		self::check_html( $html, '', $errors, $style );

		$known    = array_fill_keys( array_map( 'strval', array_merge( (array) ( $ctx['global_names'] ?? [] ), (array) ( $ctx['local_names'] ?? [] ) ) ), true )
			+ array_fill_keys( array_map( 'strval', array_keys( (array) ( $ctx['module_names'] ?? [] ) ) ), true );
		$reserved = (array) ( $ctx['reserved_prefixes'] ?? [] );
		foreach ( YSGsBlockText::flatten( $tree ) as $node ) {
			$path  = (string) $node['path'];
			$name  = (string) $node['name'];
			$attrs = (array) $node['attrs'];

			if ( ! $node['json_ok'] ) {
				$errors[] = self::item( 'block_json_invalid', $path, 'wp:' . $name . ' 的 JSON 解析失敗：' . mb_substr( (string) $node['attrs_raw'], 0, 120 ) );
				continue;
			}
			if ( ! self::block_allowed( $name, $ctx ) ) {
				$errors[] = self::item( 'block_not_allowed', $path, '不允許的區塊 wp:' . $name . '：只能用 greenshift-blocks/*、core/*、這站已註冊的 ys-* 區塊。' );
				continue;
			}
			if ( 'core/html' === $name && empty( $ctx['unfiltered_html'] ) ) {
				$errors[] = self::item( 'block_not_allowed', $path, '綁定的帳號沒有 unfiltered_html 權限，不能用 core/html（自訂 HTML）區塊。' );
				continue;
			}

			if ( isset( $attrs['customJs'] ) || isset( $attrs['customJsEnabled'] ) ) {
				$errors[] = self::item( 'script_rejected', $path, '區塊不能帶 customJs（自訂 JS）。' );
			}
			foreach ( self::STYLE_KEYS as $key ) {
				if ( array_key_exists( $key, $attrs ) ) {
					$style( $path, sprintf( /* translators: %s: 鍵名 */ __( '區塊 JSON 不能帶 %s（逐區塊樣式）。', 'ys-mcp' ), $key ) );
				}
			}
			if ( isset( $attrs['isVariation'] ) && 'stylemanager' === $attrs['isVariation'] ) {
				$style( $path, __( '不能用 Style Manager 區塊。', 'ys-mcp' ) );
			}
			if ( array_key_exists( 'style', $attrs ) ) {
				$style( $path, sprintf( /* translators: %s: 區塊名稱 */ __( 'wp:%s 的 JSON 帶 style（前台會輸出 inline style）。', 'ys-mcp' ), $name ) );
			}
			if ( isset( $attrs['dynamicAttributes'] ) && is_array( $attrs['dynamicAttributes'] ) ) {
				foreach ( $attrs['dynamicAttributes'] as $da ) {
					$da_name = is_array( $da ) && isset( $da['name'] ) ? strtolower( trim( (string) $da['name'] ) ) : '';
					if ( 'style' === $da_name ) {
						$style( $path, __( 'dynamicAttributes 不能設 style。', 'ys-mcp' ) );
					} elseif ( 0 === strpos( $da_name, 'on' ) ) {
						$errors[] = self::item( 'script_rejected', $path, 'dynamicAttributes 不能設事件屬性 ' . $da_name . '。' );
					}
				}
			}
			// 屬性值裡的字串（例 textContent、icon svg）也要過 HTML 檢查。
			foreach ( self::strings( $attrs ) as $text ) {
				if ( false !== strpos( $text, '<' ) || false !== stripos( $text, 'script:' ) || false !== stripos( $text, 'data:text/html' ) ) {
					self::check_html( $text, $path, $errors, $style );
				}
			}

			if ( isset( $attrs['className'] ) && is_string( $attrs['className'] ) ) {
				foreach ( preg_split( '/\s+/', trim( $attrs['className'] ) ) ?: [] as $token ) {
					if ( '' === $token || self::free_class( $token ) || isset( $known[ $token ] ) ) {
						continue;
					}
					$owner = [] === $reserved ? null : YSGsEnvironment::reserved_prefix_for( $token, $reserved );
					$item  = null === $owner
						? self::item( 'unknown_class', $path, sprintf( /* translators: %s: 類別 */ __( '類別 %s 沒有定義（不是全域類別、模組宣告的類別、本頁 local 類別或 gsbp-*）。請改用 greenshift-classes-list 裡的（source=global 或 module），或先用 local_css／greenshift-local-css-set 定義。', 'ys-mcp' ), $token ) )
						// 0.3.0-beta.6：模組的保留前綴開頭、但模組沒宣告這個類別：不要手寫，也不要用 local CSS 補。
						: self::item( 'unknown_class', $path, sprintf( /* translators: 1: 類別 2: 前綴 3: 模組名稱 */ __( '類別 %1$s 沒有定義：%2$s 是模組「%3$s」的保留前綴，由模組自己輸出，不要手寫（也不能用 local CSS 或全域類別定義這個開頭的類別）。要用模組的類別請查 greenshift-classes-list 的 source=module；要本頁樣式請另取本頁前綴（例 pg-）的 local 類別。', 'ys-mcp' ), $token, $owner['prefix'], YSGsEnvironment::module_label( $owner ) ) );
					if ( 'error' === ( $ctx['unknown_class'] ?? 'warning' ) ) {
						$errors[] = $item;
					} else {
						$warnings[] = $item;
					}
				}
			}
		}

		return [
			'errors'   => self::unique( $errors ),
			'warnings' => self::unique( $warnings ),
		];
	}

	/**
	 * className 的類別是否不必定義。
	 *
	 * @param string $token 類別。
	 */
	public static function free_class( string $token ): bool {
		if ( in_array( $token, self::FREE_CLASSES, true ) ) {
			return true;
		}
		foreach ( self::FREE_PREFIXES as $prefix ) {
			if ( 0 === strpos( $token, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 區塊白名單：greenshift-blocks/*、core/*、已註冊的 ys-*／*，以及 filter 加的。
	 *
	 * @param string               $name 區塊名。
	 * @param array<string, mixed> $ctx  ctx。
	 */
	public static function block_allowed( string $name, array $ctx = [] ): bool {
		if ( 0 === strpos( $name, 'greenshift-blocks/' ) || 0 === strpos( $name, 'core/' ) ) {
			return true;
		}
		if ( in_array( $name, (array) ( $ctx['allowed_blocks'] ?? [] ), true ) ) {
			return true;
		}
		if ( 1 === preg_match( '/^ys-[a-z0-9-]*\//', $name ) && class_exists( '\WP_Block_Type_Registry' ) ) {
			return \WP_Block_Type_Registry::get_instance()->is_registered( $name );
		}
		/**
		 * 額外允許 GreenShift 寫入工具使用的區塊。
		 *
		 * @param string[] $blocks 區塊名。
		 */
		$extra = (array) apply_filters( 'ys_mcp_greenshift_allowed_blocks', [] );
		return in_array( $name, $extra, true );
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * HTML 片段檢查。
	 *
	 * @param string                            $html   HTML。
	 * @param string                            $path   位置。
	 * @param array<int, array<string, string>> $errors 錯誤（累加）。
	 * @param callable                          $style  inline style 處理。
	 */
	private static function check_html( string $html, string $path, array &$errors, callable $style ): void {
		// 0.3.0-beta.11：任何一條正則跑不完（回 false）都算錯：不能當作沒找到。
		$failed = false;
		$match  = static function ( string $re ) use ( $html, &$failed ): bool {
			$r = preg_match( $re, $html );
			if ( false === $r ) {
				$failed = true;
			}
			return 1 === $r;
		};
		if ( $match( '/<\s*script\b/i' ) ) {
			$errors[] = self::item( 'script_rejected', $path, '不能放 ‹script›。' );
		}
		if ( $match( '/<\s*style\b/i' ) ) {
			$errors[] = self::item( 'style_tag_rejected', $path, '不能放 ‹style›；樣式寫成類別（local 或全域）。' );
		}
		if ( $match( '/(?:java|vb)script\s*:|data\s*:\s*text\/html/i' ) ) {
			$errors[] = self::item( 'script_rejected', $path, '不能用 javascript:／vbscript:／data:text/html 網址。' );
		}
		$tags = [];
		$all  = preg_match_all( '/<[a-z][a-z0-9-]*\b[^>]*>/i', $html, $tags );
		if ( false === $all ) {
			$failed = true;
		}
		if ( $all ) {
			foreach ( $tags[0] as $tag ) {
				$on = preg_match( '/[\s"\'\/]on[a-z]+\s*=/i', $tag );
				$st = preg_match( '/[\s"\'\/]style\s*=/i', $tag );
				if ( false === $on || false === $st ) {
					$failed = true;
				}
				if ( 1 === $on ) {
					$errors[] = self::item( 'script_rejected', $path, '不能用 on* 事件屬性（例 onclick）：' . self::shown( $tag ) );
				}
				if ( 1 === $st ) {
					$style( $path, sprintf( /* translators: %s: 標籤 */ __( 'HTML 不能有 style="…"：%s。', 'ys-mcp' ), self::shown( $tag ) ) );
				}
			}
		}
		if ( $failed ) {
			$errors[] = self::item( 'markup_too_complex', $path, '內容太長或太複雜，HTML 檢查跑不完，沒有處理；請分段寫入。' );
		}
	}

	/**
	 * 0.3.0-beta.11：訊息裡要引用的標籤：截 80 字、‹› 換掉 <>（錯誤訊息會拿掉標籤，原樣放會整段不見）。
	 *
	 * @param string $tag 標籤原文。
	 */
	private static function shown( string $tag ): string {
		return strtr( mb_substr( $tag, 0, 80 ), [ '<' => '‹', '>' => '›' ] );
	}

	/**
	 * 0.3.0-beta.11：拿掉 HTML 註解（同 preg_replace('/<!--.*?-->/s', '')：<!-- 到它之後第一個 -->；沒關好的保留到結尾）。
	 * 不用正則：沒關好的 <!-- 後面很長時 PCRE 會跑不完回 null。
	 *
	 * @param string $markup 內容。
	 */
	public static function strip_comments( string $markup ): string {
		$out = '';
		$at  = 0;
		$len = strlen( $markup );
		while ( $at < $len ) {
			$open = strpos( $markup, '<!--', $at );
			if ( false === $open ) {
				break;
			}
			$close = strpos( $markup, '-->', $open + 4 );
			if ( false === $close ) {
				break;
			}
			$out .= substr( $markup, $at, $open - $at );
			$at   = $close + 3;
		}
		return $out . substr( $markup, $at );
	}

	/**
	 * 屬性裡所有字串值（遞迴）。
	 *
	 * @param mixed $value 值。
	 * @return string[]
	 */
	private static function strings( $value ): array {
		if ( is_string( $value ) ) {
			return [ $value ];
		}
		if ( ! is_array( $value ) ) {
			return [];
		}
		$out = [];
		foreach ( $value as $item ) {
			foreach ( self::strings( $item ) as $s ) {
				$out[] = $s;
			}
		}
		return $out;
	}

	/**
	 * 去重。
	 *
	 * @param array<int, array<string, string>> $items 項目。
	 * @return array<int, array<string, string>>
	 */
	private static function unique( array $items ): array {
		$seen = [];
		$out  = [];
		foreach ( $items as $item ) {
			$key = $item['code'] . '|' . $item['path'] . '|' . $item['message'];
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$out[]        = $item;
			}
		}
		return $out;
	}

	/**
	 * 項目。
	 *
	 * @param string $code    代碼。
	 * @param string $path    區塊路徑。
	 * @param string $message 訊息。
	 * @return array<string, string>
	 */
	private static function item( string $code, string $path, string $message ): array {
		return [
			'code'    => $code,
			'path'    => $path,
			'message' => '' !== $path ? sprintf( /* translators: 1: 區塊位置 2: 說明 */ __( '區塊 %1$s：%2$s', 'ys-mcp' ), $path, $message ) : $message,
		];
	}
}
