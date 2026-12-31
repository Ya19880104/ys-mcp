<?php
/**
 * Blocksy 主題設定能改的範圍（白名單）與值的規則（1.1.0）
 *
 * 只開放這幾類 theme_mod（其他一律拒收）：
 * - builder：header_placements、footer_placements（頁首、頁尾建構器）。結構不能動（最上層鍵、版本 sections 的數量與 id、
 *   每個版本的列與格子），只准動白名單內的元件（ITEMS）：設定值（items[].values）、擺在哪一格、順序、拿掉或放上去。
 *   每一格裡不在白名單的元件（列本身、第三方元件）順序不能變，也不能搬走或新增；Blocksy 內部用的 __ 開頭鍵不能加。
 *   版本的 settings 只開放 SECTION_SETTINGS（黏住頁首、透明頁首、背景）；顯示條件（*_conditions）不開放。
 * - palette：colorPalette（調色盤）。
 * - typography：rootTypography、h1Typography～h6Typography（字型）。
 * - layout：maxSiteWidth、narrowContainerWidth、wideOffset（容器寬度）。
 * - page：{頁型}_structure、_content_style、_content_area_spacing、_has_sidebar、_sidebar_position（各頁型的內容樣式與側欄；
 *   主視覺 hero、相關文章、留言、卡片這類子元件的前綴不算頁型）。
 * 值的規則只看這次改到的葉子（跟現在的值一樣的部分不再檢查）：
 * - header_text、copyright_text（文字或 HTML 元件）：跑不安全 HTML 規則（YSHtmlGuard::check_document，舊內容就有的只警告）；
 * - 選單元件的 menu：blocksy_location（照選單位置）或站上存在的選單（ID 或代稱）；
 * - color：#色碼、rgb()/hsl()、調色盤變數 var(--theme-palette-color-N)、其他 --theme-* 變數、transparent、Blocksy 的 CT_CSS_SKIP_RULE；
 * - attachment_id：站上存在的圖片（或空）；*url／*link／*href：http(s)、站內路徑、#、mailto:、tel:，再跑危險網址檢查；
 * - 文字（*text、*label、*title、*placeholder…）：不安全 HTML 規則；其他字串只收 CSS 值會用到的字元（不能有 ; { } < > \ `、url(、expression( 等）；
 * - 鍵名含 condition、popup、content_block、hook 的不開放（顯示條件、彈出視窗、內容區塊）。
 * 白名單通過之後，呼叫端再跑 Blocksy 自己註冊的 validate／sanitize（WP_Customize_Setting）。
 *
 * @package YangSheep\MCP\Tools\Blocksy
 */

namespace YangSheep\MCP\Tools\Blocksy;

use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Security\YSCanonicalJson;
use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Security\YSSecretMasker;

defined( 'ABSPATH' ) || exit;

final class YSBlocksyWhitelist {

	/** 錯誤種類：不在白名單。 */
	public const NOT_ALLOWED = 'not_allowed';

	/** 錯誤種類：值不合法。 */
	public const INVALID = 'invalid';

	/** 錯誤種類：不安全的 HTML。 */
	public const UNSAFE = 'unsafe';

	/** 建構器設定 => 頁首或頁尾。 */
	public const BUILDER_KEYS = [
		'header_placements' => 'header',
		'footer_placements' => 'footer',
	];

	/** 調色盤。 */
	public const PALETTE_KEY = 'colorPalette';

	/** 字型。 */
	public const TYPOGRAPHY_KEYS = [ 'rootTypography', 'h1Typography', 'h2Typography', 'h3Typography', 'h4Typography', 'h5Typography', 'h6Typography' ];

	/** 容器寬度。 */
	public const LAYOUT_KEYS = [ 'maxSiteWidth', 'narrowContainerWidth', 'wideOffset' ];

	/** 頁型設定（{頁型}_欄位）。 */
	private const PAGE_PATTERN = '/^([a-z0-9_]{1,60})_(structure|content_style|content_area_spacing|has_sidebar|sidebar_position)$/';

	/** 不是頁型的子元件前綴（主視覺、相關文章、留言、卡片、分享、上下篇、作者框）。 */
	private const PAGE_EXCLUDE = '/(^|_)(hero|related|comments|card|share_box|post_nav|author_box)(_|$)/';

	/** 頁首、頁尾建構器裡開放的元件（基底 id；「id:複本」算同一個基底）。列（top-row 等）與第三方元件不開放。 */
	public const ITEMS = [
		'logo',
		'offcanvas-logo',
		'menu',
		'menu-secondary',
		'menu-tertiary',
		'mobile-menu',
		'button',
		'search',
		'cart',
		'account',
		'socials',
		'text',
		'copyright',
		'language-switcher',
		'offcanvas',
		'trigger',
		'widget-area-1',
		'widget-area-2',
		'widget-area-3',
		'widget-area-4',
		'widget-area-5',
		'widget-area-6',
	];

	/** 版本（sections[]）的 settings 裡開放的鍵：黏住頁首、透明頁首、背景。 */
	public const SECTION_SETTINGS = [
		'has_sticky_header',
		'sticky_rows',
		'sticky_effect',
		'sticky_animation_speed',
		'sticky_offset',
		'sticky_behaviour',
		'has_transparent_header',
		'transparent_behaviour',
		'headerBackground',
		'transparentHeaderBackground',
		'stickyHeaderBackground',
	];

	/** 文字或 HTML 元件的內容（Blocksy 存 HTML）。 */
	public const HTML_KEYS = [ 'header_text', 'copyright_text' ];

	/** 選單元件（基底 id）。 */
	public const MENU_ITEMS = [ 'menu', 'menu-secondary', 'menu-tertiary', 'mobile-menu' ];

	/** 值最多幾層。 */
	private const MAX_DEPTH = 10;

	/** 最多記幾個錯誤。 */
	private const MAX_ERRORS = 30;

	/**
	 * 設定 ID 屬於哪一類（不在白名單回空字串）。
	 *
	 * @param string $id 設定 ID。
	 */
	public static function classify( string $id ): string {
		if ( isset( self::BUILDER_KEYS[ $id ] ) ) {
			return 'builder';
		}
		if ( self::PALETTE_KEY === $id ) {
			return 'palette';
		}
		if ( in_array( $id, self::TYPOGRAPHY_KEYS, true ) ) {
			return 'typography';
		}
		if ( in_array( $id, self::LAYOUT_KEYS, true ) ) {
			return 'layout';
		}
		if ( preg_match( self::PAGE_PATTERN, $id, $m ) && ! preg_match( self::PAGE_EXCLUDE, $m[1] ) ) {
			return 'page';
		}
		return '';
	}

	/**
	 * 檢查一個設定的新值（跟現在的值比）。
	 *
	 * @param string                    $id         設定 ID。
	 * @param mixed                     $new        新值。
	 * @param mixed                     $old        現在的值（沒存過時是 Blocksy 的預設）。
	 * @param array<string, string[]>|null $registered Blocksy 註冊的建構器元件（header／footer => id 清單；讀不到時 null，只收原本就有的元件）。
	 * @return array{errors: array<int, array{path: string, kind: string, message: string}>, warnings: string[]}
	 */
	public static function check( string $id, $new, $old, ?array $registered ): array {
		$out = [
			'errors'   => [],
			'warnings' => [],
		];
		$kind = self::classify( $id );
		if ( '' === $kind ) {
			self::err( $out, $id, self::NOT_ALLOWED, '不在可以改的範圍（白名單：頁首頁尾建構器、調色盤、字型、容器寬度、各頁型的內容樣式與側欄）' );
			return $out;
		}
		if ( ! YSCanonicalJson::depth_ok( $new ) || self::depth( $new ) > self::MAX_DEPTH ) {
			self::err( $out, $id, self::INVALID, '值太深（最多 ' . self::MAX_DEPTH . ' 層）' );
			return $out;
		}
		if ( YSSecretMasker::holds_mask( $new ) ) {
			self::err( $out, $id, self::INVALID, '值裡有遮蔽字串（[ys-mcp-masked…]），請照原值送回或拿掉那個鍵' );
			return $out;
		}
		if ( 'builder' === $kind ) {
			self::builder( $out, $id, self::BUILDER_KEYS[ $id ], $new, $old, $registered );
		} else {
			self::leaves( $out, $id, $new, $old, '', 0 );
		}
		return $out;
	}

	/**
	 * 錯誤清單 → WP_Error（不安全 HTML 優先，再來不在白名單，最後值不合法）。
	 *
	 * @param array<int, array{path: string, kind: string, message: string}> $errors 錯誤。
	 * @param string                                                         $head   開頭。
	 */
	public static function to_error( array $errors, string $head ): \WP_Error {
		$kinds = array_column( $errors, 'kind' );
		if ( in_array( self::UNSAFE, $kinds, true ) ) {
			$code = 'ys_mcp_unsafe_html';
		} elseif ( in_array( self::NOT_ALLOWED, $kinds, true ) ) {
			$code = 'ys_mcp_blocksy_not_allowed';
		} else {
			$code = 'ys_mcp_blocksy_invalid_value';
		}
		$lines = array_map( static fn( array $e ): string => $e['path'] . '：' . $e['message'], array_slice( $errors, 0, 6 ) );
		$text  = $head . implode( '；', $lines ) . ( count( $errors ) > 6 ? '…共 ' . count( $errors ) . ' 項' : '' ) . '。整批都沒有存。';
		return new \WP_Error( $code, $text, [ 'details' => array_slice( $errors, 0, 20 ) ] );
	}

	/**
	 * 兩個值一樣嗎（陣列照鍵排序後比）。
	 *
	 * @param mixed $a 值。
	 * @param mixed $b 值。
	 */
	public static function same( $a, $b ): bool {
		return YSCanonicalJson::encode( $a ) === YSCanonicalJson::encode( $b );
	}

	/**
	 * 逐葉差異（給 AI 與核准單看的「舊值 → 新值」）。純字串的清單當一個葉子。
	 *
	 * @param mixed                            $new     新值。
	 * @param mixed                            $old     舊值。
	 * @param string                           $path    路徑。
	 * @param array<int, array<string, mixed>> $changes 結果。
	 * @param int                              $limit   最多幾項。
	 */
	public static function diff( $new, $old, string $path, array &$changes, int $limit = 60 ): void {
		if ( count( $changes ) >= $limit || self::same( $new, $old ) ) {
			return;
		}
		$leaf = static fn( $v ): bool => ! is_array( $v ) || ( YSCanonicalJson::is_list( $v ) && [] === array_filter( $v, 'is_array' ) );
		if ( is_array( $new ) && is_array( $old ) && ! ( $leaf( $new ) && $leaf( $old ) ) ) {
			foreach ( array_unique( array_merge( array_map( 'strval', array_keys( $old ) ), array_map( 'strval', array_keys( $new ) ) ) ) as $key ) {
				self::diff( $new[ $key ] ?? null, $old[ $key ] ?? null, '' === $path ? $key : $path . '.' . $key, $changes, $limit );
			}
			return;
		}
		$changes[] = [
			'path' => $path,
			'old'  => self::short( $old ),
			'new'  => self::short( $new ),
		];
	}

	/**
	 * 差異裡的值：字串 300 字、陣列轉 JSON 後 600 字。
	 *
	 * @param mixed $value 值。
	 * @return mixed
	 */
	public static function short( $value ) {
		if ( is_string( $value ) ) {
			return mb_strlen( $value ) > 300 ? mb_substr( $value, 0, 300 ) . '…' : $value;
		}
		if ( is_array( $value ) ) {
			$json = (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			return mb_strlen( $json ) > 600 ? mb_substr( $json, 0, 600 ) . '…' : $value;
		}
		return $value;
	}

	/**
	 * Blocksy 註冊的建構器元件 id（讀不到回 null）。
	 *
	 * @return array<string, string[]>|null
	 */
	public static function registered_items(): ?array {
		if ( ! function_exists( 'blocksy_manager' ) ) {
			return null;
		}
		try {
			$manager = blocksy_manager();
			$builder = is_object( $manager ) && isset( $manager->builder ) ? $manager->builder : null;
			if ( ! is_object( $builder ) || ! method_exists( $builder, 'get_registered_items_by' ) ) {
				return null;
			}
			$out = [];
			foreach ( [ 'header', 'footer' ] as $place ) {
				$ids = [];
				foreach ( (array) $builder->get_registered_items_by( $place ) as $item ) {
					if ( is_array( $item ) && isset( $item['id'] ) && is_string( $item['id'] ) ) {
						$ids[] = $item['id'];
					}
				}
				$out[ $place ] = $ids;
			}
			return $out;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/* ───────────── 建構器 ───────────── */

	/**
	 * 頁首或頁尾建構器。
	 *
	 * @param array<string, mixed>         $out        結果。
	 * @param string                       $id         設定 ID。
	 * @param string                       $place      header 或 footer。
	 * @param mixed                        $new        新值。
	 * @param mixed                        $old        現在的值。
	 * @param array<string, string[]>|null $registered 註冊的元件。
	 */
	private static function builder( array &$out, string $id, string $place, $new, $old, ?array $registered ): void {
		if ( ! is_array( $new ) ) {
			self::err( $out, $id, self::INVALID, '要是物件（照 blocksy-settings-get keys 讀到的原值改）' );
			return;
		}
		$old = is_array( $old ) ? $old : [];
		foreach ( array_diff( array_map( 'strval', array_keys( $new ) ), array_map( 'strval', array_keys( $old ) ) ) as $key ) {
			self::err( $out, $id . '.' . $key, self::NOT_ALLOWED, '不能新增最上層的鍵（Blocksy 內部用的 __ 開頭鍵也不行）' );
		}
		foreach ( array_diff( array_map( 'strval', array_keys( $old ) ), array_map( 'strval', array_keys( $new ) ) ) as $key ) {
			self::err( $out, $id . '.' . $key, self::NOT_ALLOWED, '不能拿掉最上層的鍵' );
		}
		foreach ( $old as $key => $value ) {
			if ( 'sections' !== (string) $key && array_key_exists( $key, $new ) && ! self::same( $new[ $key ], $value ) ) {
				self::err( $out, $id . '.' . $key, self::NOT_ALLOWED, '不能改（只能改各版本的元件、擺放與黏住／透明頁首設定）' );
			}
		}
		$sections = $new['sections'] ?? null;
		$olds     = is_array( $old['sections'] ?? null ) ? array_values( $old['sections'] ) : [];
		if ( ! is_array( $sections ) || ! YSCanonicalJson::is_list( $sections ) ) {
			self::err( $out, $id . '.sections', self::INVALID, '要是陣列（照原值改）' );
			return;
		}
		if ( count( $sections ) !== count( $olds ) ) {
			self::err( $out, $id . '.sections', self::NOT_ALLOWED, '不能新增或刪除' . ( 'header' === $place ? '頁首' : '頁尾' ) . '版本（現在有 ' . count( $olds ) . ' 個）' );
			return;
		}
		foreach ( $olds as $i => $old_section ) {
			$section = $sections[ $i ];
			$path    = $id . '.sections.' . $i;
			if ( ! is_array( $section ) || ! is_array( $old_section ) ) {
				self::err( $out, $path, self::INVALID, '要是物件' );
				continue;
			}
			if ( ( $section['id'] ?? null ) !== ( $old_section['id'] ?? null ) ) {
				self::err( $out, $path . '.id', self::NOT_ALLOWED, '版本的 id 與順序不能改' );
				continue;
			}
			self::section( $out, $path, $place, $section, $old_section, $registered );
		}
	}

	/**
	 * 一個版本（sections[]）。
	 *
	 * @param array<string, mixed>         $out        結果。
	 * @param string                       $path       路徑。
	 * @param string                       $place      header 或 footer。
	 * @param array<string, mixed>         $new        新值。
	 * @param array<string, mixed>         $old        現在的值。
	 * @param array<string, string[]>|null $registered 註冊的元件。
	 */
	private static function section( array &$out, string $path, string $place, array $new, array $old, ?array $registered ): void {
		$open = 'header' === $place ? [ 'items', 'desktop', 'mobile', 'settings' ] : [ 'items', 'rows', 'settings' ];
		foreach ( array_unique( array_merge( array_map( 'strval', array_keys( $old ) ), array_map( 'strval', array_keys( $new ) ) ) ) as $key ) {
			if ( in_array( $key, $open, true ) ) {
				continue;
			}
			if ( ! array_key_exists( $key, $new ) || ! array_key_exists( $key, $old ) || ! self::same( $new[ $key ], $old[ $key ] ) ) {
				self::err( $out, $path . '.' . $key, self::NOT_ALLOWED, '不能改、新增或拿掉' );
			}
		}
		// settings：只開放 SECTION_SETTINGS。
		$settings     = $new['settings'] ?? null;
		$old_settings = is_array( $old['settings'] ?? null ) ? $old['settings'] : [];
		if ( null !== $settings && ! is_array( $settings ) ) {
			self::err( $out, $path . '.settings', self::INVALID, '要是物件' );
		} elseif ( ! self::same( (array) $settings, $old_settings ) ) {
			$settings = (array) $settings;
			foreach ( array_unique( array_merge( array_map( 'strval', array_keys( $old_settings ) ), array_map( 'strval', array_keys( $settings ) ) ) ) as $key ) {
				if ( array_key_exists( $key, $settings ) && array_key_exists( $key, $old_settings ) && self::same( $settings[ $key ], $old_settings[ $key ] ) ) {
					continue;
				}
				if ( ! in_array( $key, self::SECTION_SETTINGS, true ) ) {
					self::err( $out, $path . '.settings.' . $key, self::NOT_ALLOWED, '不在可以改的範圍（版本設定只開放黏住頁首、透明頁首與背景：' . implode( '、', self::SECTION_SETTINGS ) . '；顯示條件不開放）' );
					continue;
				}
				self::leaves( $out, $path . '.settings.' . $key, $settings[ $key ] ?? null, $old_settings[ $key ] ?? null, '', 1 );
			}
		}
		// items：元件設定。
		$items     = self::items_map( $out, $path . '.items', $new['items'] ?? [] );
		$old_items = self::items_map( $out, '', $old['items'] ?? [] );
		if ( null === $items ) {
			return;
		}
		$old_items = (array) $old_items;
		foreach ( array_unique( array_merge( array_keys( $old_items ), array_keys( $items ) ) ) as $item_id ) {
			$item_id = (string) $item_id;
			$item    = $items[ $item_id ] ?? null;
			$was     = $old_items[ $item_id ] ?? null;
			if ( null !== $item && null !== $was && self::same( $item, $was ) ) {
				continue;
			}
			$base = (string) strtok( $item_id, ':' );
			$ipath = $path . '.items.' . $item_id;
			if ( ! in_array( $base, self::ITEMS, true ) ) {
				self::err( $out, $ipath, self::NOT_ALLOWED, '這個元件的設定不在可以改的範圍（列與第三方元件不開放；開放的元件：' . implode( '、', array_slice( self::ITEMS, 0, 16 ) ) . '…）' );
				continue;
			}
			if ( null === $was && ! self::known_item( $item_id, $place, $registered ) ) {
				self::err( $out, $ipath, self::INVALID, '這個站的 Blocksy 沒有註冊元件 ' . $item_id . '（複本、沒啟用的擴充都不能新增）' );
				continue;
			}
			if ( null === $item ) {
				continue; // 拿掉元件設定＝回到 Blocksy 預設。
			}
			$extra = array_diff( array_map( 'strval', array_keys( $item ) ), [ 'id', 'values' ] );
			if ( [] !== $extra || $item_id !== (string) ( $item['id'] ?? '' ) ) {
				self::err( $out, $ipath, self::INVALID, '元件要寫成 {"id": "' . $item_id . '", "values": {…}}' );
				continue;
			}
			$values = $item['values'] ?? [];
			if ( ! is_array( $values ) ) {
				self::err( $out, $ipath . '.values', self::INVALID, '要是物件' );
				continue;
			}
			self::leaves( $out, $ipath . '.values', $values, is_array( $was['values'] ?? null ) ? $was['values'] : [], $base, 1 );
		}
		// 擺放。
		if ( 'header' === $place ) {
			foreach ( [ 'desktop', 'mobile' ] as $device ) {
				self::header_rows( $out, $path . '.' . $device, $new[ $device ] ?? null, $old[ $device ] ?? null, $registered );
			}
		} else {
			self::footer_rows( $out, $path . '.rows', $new['rows'] ?? null, $old['rows'] ?? null, $registered );
		}
	}

	/**
	 * items（頁首是 [{id, values}]、頁尾是 {id: {id, values}}）→ id => 元件。格式不對回 null（$path 空字串時不記錯）。
	 *
	 * @param array<string, mixed> $out   結果。
	 * @param string               $path  路徑。
	 * @param mixed                $items items。
	 * @return array<string, array<string, mixed>>|null
	 */
	private static function items_map( array &$out, string $path, $items ): ?array {
		if ( ! is_array( $items ) ) {
			if ( '' !== $path ) {
				self::err( $out, $path, self::INVALID, '要是陣列或物件' );
			}
			return null;
		}
		$map = [];
		foreach ( $items as $key => $item ) {
			$id = is_array( $item ) && isset( $item['id'] ) && is_string( $item['id'] ) ? $item['id'] : ( YSCanonicalJson::is_list( $items ) ? '' : (string) $key );
			if ( '' === $id || ! is_array( $item ) ) {
				if ( '' !== $path ) {
					self::err( $out, $path . '.' . $key, self::INVALID, '元件要寫成 {"id": …, "values": {…}}' );
				}
				return null;
			}
			if ( isset( $map[ $id ] ) ) {
				if ( '' !== $path ) {
					self::err( $out, $path . '.' . $id, self::INVALID, '同一個元件出現兩次' );
				}
				return null;
			}
			$map[ $id ] = $item;
		}
		return $map;
	}

	/**
	 * 新放上去的元件：白名單、不是複本、Blocksy 有註冊。
	 *
	 * @param string                       $id         元件 id。
	 * @param string                       $place      header 或 footer。
	 * @param array<string, string[]>|null $registered 註冊的元件。
	 */
	private static function known_item( string $id, string $place, ?array $registered ): bool {
		if ( false !== strpos( $id, ':' ) || ! in_array( $id, self::ITEMS, true ) ) {
			return false;
		}
		return null === $registered || in_array( $id, (array) ( $registered[ $place ] ?? [] ), true );
	}

	/**
	 * 頁首的列（desktop／mobile）：列與格子的數量、id、順序不變，只檢查每一格的元件。
	 *
	 * @param array<string, mixed>         $out        結果。
	 * @param string                       $path       路徑。
	 * @param mixed                        $new        新值。
	 * @param mixed                        $old        現在的值。
	 * @param array<string, string[]>|null $registered 註冊的元件。
	 */
	private static function header_rows( array &$out, string $path, $new, $old, ?array $registered ): void {
		if ( self::same( $new, $old ) ) {
			return;
		}
		$old = is_array( $old ) ? array_values( $old ) : [];
		if ( ! is_array( $new ) || ! YSCanonicalJson::is_list( $new ) || count( $new ) !== count( $old ) ) {
			self::err( $out, $path, self::NOT_ALLOWED, '列的數量與順序不能改（只能動格子裡的白名單元件）' );
			return;
		}
		$placed = self::placed_ids( $old, 'placements' );
		$seen   = [];
		foreach ( $old as $i => $old_row ) {
			$row = $new[ $i ];
			if ( ! is_array( $row ) || ! is_array( $old_row ) || ( $row['id'] ?? null ) !== ( $old_row['id'] ?? null ) ) {
				self::err( $out, $path . '.' . $i, self::NOT_ALLOWED, '列的 id 與順序不能改' );
				continue;
			}
			if ( ! self::same_except( $row, $old_row, 'placements' ) ) {
				self::err( $out, $path . '.' . $i, self::NOT_ALLOWED, '列本身的設定不能改（只能動 placements 裡的元件）' );
				continue;
			}
			$cells     = $row['placements'] ?? [];
			$old_cells = is_array( $old_row['placements'] ?? null ) ? array_values( $old_row['placements'] ) : [];
			if ( ! is_array( $cells ) || ! YSCanonicalJson::is_list( $cells ) || count( $cells ) !== count( $old_cells ) ) {
				self::err( $out, $path . '.' . $i . '.placements', self::NOT_ALLOWED, '格子的數量與順序不能改' );
				continue;
			}
			foreach ( $old_cells as $j => $old_cell ) {
				$cell = $cells[ $j ];
				if ( ! is_array( $cell ) || ! is_array( $old_cell ) || ( $cell['id'] ?? null ) !== ( $old_cell['id'] ?? null ) || ! self::same_except( $cell, $old_cell, 'items' ) ) {
					self::err( $out, $path . '.' . $i . '.placements.' . $j, self::NOT_ALLOWED, '格子的 id 與設定不能改（只能動 items）' );
					continue;
				}
				self::cell( $out, $path . '.' . $i . '.placements.' . $j . '.items', $cell['items'] ?? [], $old_cell['items'] ?? [], $placed, $seen, 'header', $registered );
			}
		}
	}

	/**
	 * 頁尾的列（rows[].columns）：列與欄的數量、id、順序不變，只檢查每一欄的元件。
	 *
	 * @param array<string, mixed>         $out        結果。
	 * @param string                       $path       路徑。
	 * @param mixed                        $new        新值。
	 * @param mixed                        $old        現在的值。
	 * @param array<string, string[]>|null $registered 註冊的元件。
	 */
	private static function footer_rows( array &$out, string $path, $new, $old, ?array $registered ): void {
		if ( self::same( $new, $old ) ) {
			return;
		}
		$old = is_array( $old ) ? array_values( $old ) : [];
		if ( ! is_array( $new ) || ! YSCanonicalJson::is_list( $new ) || count( $new ) !== count( $old ) ) {
			self::err( $out, $path, self::NOT_ALLOWED, '列的數量與順序不能改（只能動欄裡的白名單元件）' );
			return;
		}
		$placed = [];
		foreach ( $old as $old_row ) {
			foreach ( (array) ( is_array( $old_row ) ? ( $old_row['columns'] ?? [] ) : [] ) as $column ) {
				foreach ( (array) $column as $item_id ) {
					$placed[ (string) $item_id ] = true;
				}
			}
		}
		$seen = [];
		foreach ( $old as $i => $old_row ) {
			$row = $new[ $i ];
			if ( ! is_array( $row ) || ! is_array( $old_row ) || ( $row['id'] ?? null ) !== ( $old_row['id'] ?? null ) || ! self::same_except( $row, $old_row, 'columns' ) ) {
				self::err( $out, $path . '.' . $i, self::NOT_ALLOWED, '列的 id、順序與設定不能改（只能動 columns 裡的元件）' );
				continue;
			}
			$columns     = $row['columns'] ?? [];
			$old_columns = is_array( $old_row['columns'] ?? null ) ? array_values( $old_row['columns'] ) : [];
			if ( ! is_array( $columns ) || ! YSCanonicalJson::is_list( $columns ) || count( $columns ) !== count( $old_columns ) ) {
				self::err( $out, $path . '.' . $i . '.columns', self::NOT_ALLOWED, '欄的數量不能改' );
				continue;
			}
			foreach ( $old_columns as $j => $old_column ) {
				self::cell( $out, $path . '.' . $i . '.columns.' . $j, $columns[ $j ], $old_column, $placed, $seen, 'footer', $registered );
			}
		}
	}

	/**
	 * 一格（或一欄）的元件清單：不在白名單的元件子序列不變；新放上的元件要白名單、Blocksy 有註冊；同一個裝置不重複。
	 *
	 * @param array<string, mixed>         $out        結果。
	 * @param string                       $path       路徑。
	 * @param mixed                        $new        新的清單。
	 * @param mixed                        $old        現在的清單。
	 * @param array<string, bool>          $placed     現在這個裝置擺著的元件。
	 * @param array<string, bool>          $seen       這個裝置已經看過的元件。
	 * @param string                       $place      header 或 footer。
	 * @param array<string, string[]>|null $registered 註冊的元件。
	 */
	private static function cell( array &$out, string $path, $new, $old, array $placed, array &$seen, string $place, ?array $registered ): void {
		if ( ! is_array( $new ) || ! YSCanonicalJson::is_list( $new ) || [] !== array_filter( $new, static fn( $v ): bool => ! is_string( $v ) ) ) {
			self::err( $out, $path, self::INVALID, '要是元件 id 的字串陣列' );
			return;
		}
		$old    = is_array( $old ) ? array_values( array_map( 'strval', $old ) ) : [];
		$fixed  = static fn( array $ids ): array => array_values( array_filter( $ids, static fn( string $id ): bool => ! in_array( (string) strtok( $id, ':' ), self::ITEMS, true ) ) );
		$keep   = $fixed( $old );
		$now    = $fixed( $new );
		if ( $keep !== $now ) {
			self::err( $out, $path, self::NOT_ALLOWED, '這一格裡不在白名單的元件（' . implode( '、', array_slice( array_unique( array_merge( $keep, $now ) ), 0, 6 ) ) . '）不能移動、拿掉或新增，只能動白名單內的元件' );
			return;
		}
		foreach ( $new as $item_id ) {
			if ( isset( $seen[ $item_id ] ) ) {
				self::err( $out, $path, self::INVALID, '元件 ' . $item_id . ' 在同一個裝置擺了兩次' );
				continue;
			}
			$seen[ $item_id ] = true;
			if ( ! isset( $placed[ $item_id ] ) && in_array( (string) strtok( $item_id, ':' ), self::ITEMS, true ) && ! self::known_item( $item_id, $place, $registered ) ) {
				self::err( $out, $path, self::INVALID, '這個站的 Blocksy 沒有註冊元件 ' . $item_id . '（複本、沒啟用的擴充都不能放上去）' );
			}
		}
	}

	/**
	 * 頁首一個裝置擺著的所有元件 id。
	 *
	 * @param array<int, mixed> $rows 列。
	 * @param string            $key  格子的鍵。
	 * @return array<string, bool>
	 */
	private static function placed_ids( array $rows, string $key ): array {
		$out = [];
		foreach ( $rows as $row ) {
			foreach ( (array) ( is_array( $row ) ? ( $row[ $key ] ?? [] ) : [] ) as $cell ) {
				foreach ( (array) ( is_array( $cell ) ? ( $cell['items'] ?? [] ) : [] ) as $item_id ) {
					$out[ (string) $item_id ] = true;
				}
			}
		}
		return $out;
	}

	/**
	 * 除了某個鍵，其他都一樣。
	 *
	 * @param array<string, mixed> $a   值。
	 * @param array<string, mixed> $b   值。
	 * @param string               $key 不比的鍵。
	 */
	private static function same_except( array $a, array $b, string $key ): bool {
		unset( $a[ $key ], $b[ $key ] );
		return self::same( $a, $b );
	}

	/* ───────────── 值 ───────────── */

	/**
	 * 逐葉檢查改到的值。
	 *
	 * @param array<string, mixed> $out   結果。
	 * @param string               $path  路徑。
	 * @param mixed                $new   新值。
	 * @param mixed                $old   現在的值。
	 * @param string               $base  所在元件的基底 id（不在元件裡是空字串）。
	 * @param int                  $depth 第幾層。
	 */
	private static function leaves( array &$out, string $path, $new, $old, string $base, int $depth ): void {
		if ( count( $out['errors'] ) >= self::MAX_ERRORS ) {
			return;
		}
		if ( is_array( $new ) ) {
			if ( $depth > self::MAX_DEPTH ) {
				self::err( $out, $path, self::INVALID, '值太深' );
				return;
			}
			foreach ( $new as $key => $value ) {
				$key = (string) $key;
				if ( ! preg_match( '/^[A-Za-z0-9_\-]{1,80}$/', $key ) ) {
					self::err( $out, $path . '.' . $key, self::INVALID, '鍵名只能有英數、底線、連字號（80 字內）' );
					continue;
				}
				$exists = is_array( $old ) && array_key_exists( $key, $old );
				$was    = $exists ? $old[ $key ] : null;
				if ( $exists && self::same( $value, $was ) ) {
					continue;
				}
				if ( preg_match( '/condition|popup|content_block|hook/i', $key ) ) {
					self::err( $out, $path . '.' . $key, self::NOT_ALLOWED, '顯示條件、彈出視窗、內容區塊、hook 不開放' );
					continue;
				}
				self::leaves( $out, $path . '.' . $key, $value, $was, $base, $depth + 1 );
			}
			return;
		}
		if ( self::same( $new, $old ) ) {
			return;
		}
		$key = (string) substr( (string) strrchr( '.' . $path, '.' ), 1 );
		self::leaf( $out, $path, $key, $new, $old, $base );
	}

	/**
	 * 一個葉子。
	 *
	 * @param array<string, mixed> $out  結果。
	 * @param string               $path 路徑。
	 * @param string               $key  鍵名。
	 * @param mixed                $new  新值。
	 * @param mixed                $old  現在的值。
	 * @param string               $base 所在元件的基底 id。
	 */
	private static function leaf( array &$out, string $path, string $key, $new, $old, string $base ): void {
		if ( 'menu' === $key && in_array( $base, self::MENU_ITEMS, true ) ) {
			if ( ! is_scalar( $new ) ) {
				self::err( $out, $path, self::INVALID, '選單要填 blocksy_location（照選單位置）或選單的 ID、代稱' );
				return;
			}
			$value = (string) $new;
			if ( '' === $value || 'blocksy_location' === $value ) {
				return;
			}
			$menu = wp_get_nav_menu_object( ctype_digit( $value ) ? (int) $value : $value );
			if ( ! $menu instanceof \WP_Term ) {
				self::err( $out, $path, self::INVALID, '選單「' . mb_substr( $value, 0, 60 ) . '」不存在（用 menus-list 看站上的選單，或填 blocksy_location 照選單位置）' );
			}
			return;
		}
		if ( 'attachment_id' === $key ) {
			if ( null === $new || '' === $new || 0 === $new || '0' === $new ) {
				return;
			}
			$aid = is_int( $new ) || ( is_string( $new ) && ctype_digit( $new ) ) ? (int) $new : 0;
			if ( $aid <= 0 || ! wp_attachment_is_image( $aid ) ) {
				self::err( $out, $path, self::INVALID, '要是站上存在的圖片 ID（媒體庫）' );
			}
			return;
		}
		if ( null === $new || is_bool( $new ) || is_int( $new ) || is_float( $new ) ) {
			return;
		}
		if ( ! is_string( $new ) ) {
			self::err( $out, $path, self::INVALID, '值的型別不對' );
			return;
		}
		if ( in_array( $key, self::HTML_KEYS, true ) ) {
			if ( mb_strlen( $new ) > 20000 ) {
				self::err( $out, $path, self::INVALID, '太長（最多 20,000 字）' );
				return;
			}
			$guard = YSHtmlGuard::check_document( $new, is_string( $old ) ? $old : '', $path );
			if ( is_wp_error( $guard ) ) {
				self::err( $out, $path, self::UNSAFE, self::guard_message( $guard ) );
				return;
			}
			$out['warnings'] = array_merge( $out['warnings'], (array) $guard );
			return;
		}
		if ( 'color' === $key ) {
			if ( ! self::is_color( $new ) ) {
				self::err( $out, $path, self::INVALID, '顏色只收 #色碼、rgb()/rgba()/hsl()/hsla()、調色盤變數 var(--theme-palette-color-1) 或 transparent，收到「' . mb_substr( $new, 0, 60 ) . '」' );
			}
			return;
		}
		if ( preg_match( '/(url|link|href)$/i', $key ) ) {
			if ( '' === $new ) {
				return;
			}
			if ( mb_strlen( $new ) > 2000 || ! preg_match( '#^(https?://|/|\#|\?|mailto:|tel:)#i', $new ) || preg_match( '/[\s"\'<>\\\\`]/', $new ) ) {
				self::err( $out, $path, self::INVALID, '網址只收 http(s)://、站內路徑（/ 開頭）、#錨點、mailto:、tel:，不能有空白、引號或角括號' );
				return;
			}
			$url = YSHtmlGuard::check_url( $new, $path );
			if ( is_wp_error( $url ) ) {
				self::err( $out, $path, self::UNSAFE, self::guard_message( $url ) );
				return;
			}
			// 1.4.0 第五次審查 F1：網址也不收會讀資料的短代碼（Blocksy 照原字串存，不經 esc_url_raw；跟目前存的值比）。
			// 1.4.0 第六次審查 B1：走網址共用的 check_url（帳號密碼段、主機有方括號的也擋）。
			$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_url( $new, is_string( $old ) ? $old : '', $path );
			if ( is_wp_error( $sc ) ) {
				self::err( $out, $path, self::UNSAFE, self::guard_message( $sc ) );
				return;
			}
			$out['warnings'] = array_merge( $out['warnings'], $sc );
			return;
		}
		if ( preg_match( '/(text|label|title|placeholder|heading|description|caption|tooltip|message)$/i', $key ) || preg_match( '/(Text|Label|Title|Placeholder)$/', $key ) ) {
			if ( mb_strlen( $new ) > 1000 ) {
				self::err( $out, $path, self::INVALID, '文字太長（最多 1,000 字）' );
				return;
			}
			$guard = YSHtmlGuard::check_value( $new, is_string( $old ) ? $old : null, $path );
			if ( is_wp_error( $guard ) ) {
				self::err( $out, $path, self::UNSAFE, self::guard_message( $guard ) );
				return;
			}
			$out['warnings'] = array_merge( $out['warnings'], (array) $guard );
			return;
		}
		if ( mb_strlen( $new ) > 300 || preg_match( '/[;{}<>\\\\`]/', $new ) || preg_match( '/url\s*\(|expression\s*\(|javascript\s*:|vbscript\s*:|data\s*:|@import|\/\*|\*\//i', $new ) ) {
			self::err( $out, $path, self::INVALID, '設定值只收樣式值會用到的字元（不能有 ; { } < > \\ `、url(、expression(、註解；300 字內），收到「' . mb_substr( $new, 0, 60 ) . '」' );
			return;
		}
		// 1.4.0 第五次審查 F1：其他字串鍵也不收會讀資料的短代碼（跟目前存的值比，舊的照收並警告）。
		$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_value( $new, is_string( $old ) ? $old : null, $path );
		if ( is_wp_error( $sc ) ) {
			self::err( $out, $path, self::UNSAFE, self::guard_message( $sc ) );
			return;
		}
		$out['warnings'] = array_merge( $out['warnings'], $sc );
	}

	/**
	 * 顏色。
	 *
	 * @param string $value 值。
	 */
	public static function is_color( string $value ): bool {
		$value = trim( $value );
		if ( '' === $value || in_array( strtolower( $value ), [ 'transparent', 'inherit', 'initial', 'currentcolor' ], true ) ) {
			return true;
		}
		return 1 === preg_match( '/^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $value )
			|| 1 === preg_match( '/^(rgb|rgba|hsl|hsla)\(\s*[0-9.%\s,\/deg]+\)$/i', $value )
			|| 1 === preg_match( '/^var\(--[a-z0-9\-]{1,60}(\s*,\s*#([0-9a-f]{3,8}))?\)$/i', $value )
			|| 1 === preg_match( '/^CT_CSS_SKIP_RULE[A-Z_]*$/', $value );
	}

	/**
	 * 不安全 HTML 檢查的訊息（去掉句尾的句號）。
	 *
	 * @param \WP_Error $error 錯誤。
	 */
	private static function guard_message( \WP_Error $error ): string {
		return (string) preg_replace( '/。+$/u', '', mb_substr( (string) $error->get_error_message(), 0, YSApprovalPreview::room( 200 ) ) );
	}

	/**
	 * 值有幾層。
	 *
	 * @param mixed $value 值。
	 * @param int   $level 目前層數。
	 */
	private static function depth( $value, int $level = 0 ): int {
		if ( ! is_array( $value ) || $level > 20 ) {
			return $level;
		}
		$max = $level;
		foreach ( $value as $child ) {
			$max = max( $max, self::depth( $child, $level + 1 ) );
		}
		return $max;
	}

	/**
	 * 記一個錯誤。
	 *
	 * @param array<string, mixed> $out     結果。
	 * @param string               $path    路徑。
	 * @param string               $kind    種類。
	 * @param string               $message 說明。
	 */
	private static function err( array &$out, string $path, string $kind, string $message ): void {
		if ( count( $out['errors'] ) < self::MAX_ERRORS ) {
			$out['errors'][] = [
				'path'    => $path,
				'kind'    => $kind,
				'message' => $message,
			];
		}
	}
}
