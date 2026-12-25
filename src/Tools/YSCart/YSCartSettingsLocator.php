<?php
/**
 * 設定區塊在哪裡（1.5.0）：區塊代碼、分頁、哪一筆 → 後台哪一頁、哪一張表單；一頁裡有哪幾筆、哪些分頁
 *
 * 區塊有哪些、每個區塊的規則看 YSCartSettingsMap；這裡只負責找到那一張表單。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartSettingsLocator {

	/** 商店設定的表單。 */
	private const STORE_FORM = [
		'id'        => 'ys-ec-settings-form',
		'has_field' => '_ys_ec_settings_nonce',
	];

	/**
	 * 找一個區塊。
	 *
	 * @param array<string, mixed> $input section、tab、item。
	 * @return array{key:string, label:string, group:string, page:string, tab:string, tabs:bool, item:string, choose:bool, path:string, match:array<string, mixed>}|\WP_Error choose＝這個區塊有很多筆，還沒說是哪一筆。
	 */
	public static function find( array $input ) {
		$key  = sanitize_key( (string) ( $input['section'] ?? '' ) );
		$tab  = sanitize_key( (string) ( $input['tab'] ?? '' ) );
		$item = is_scalar( $input['item'] ?? null ) ? trim( (string) $input['item'] ) : '';
		$def  = 0 === strpos( $key, 'store_' ) ? self::store( substr( $key, 6 ) ) : ( YSCartSettingsMap::sections()[ $key ] ?? null );
		if ( null === $def ) {
			return new \WP_Error( 'ys_mcp_invalid_input', "沒有「{$key}」這個設定區塊，或對應的附加外掛沒有啟用。用 yscart-settings-sections 看這個網站有哪些。" );
		}
		$provider = YSCartEnv::provider_for_page( (string) $def['page'] );
		if ( null !== $provider && ! $provider['enabled'] ) {
			return new \WP_Error( 'ys_mcp_yscart_provider_disabled', self::provider_off( $provider, (string) $def['group'] ) );
		}
		$fixed = (string) ( $def['tab'] ?? '' );
		if ( '' !== $tab && empty( $def['tabs'] ) && $tab !== $fixed ) {
			return new \WP_Error( 'ys_mcp_invalid_input', "「{$def['label']}」沒有分頁，不要帶 tab。" );
		}
		$rule = $def['item'] ?? null;
		if ( '' !== $item && null === $rule ) {
			return new \WP_Error( 'ys_mcp_invalid_input', "「{$def['label']}」只有一份，不要帶 item。" );
		}
		if ( 'new' === $item && ! isset( $def['new'] ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', "「{$def['label']}」不能在這裡新增一筆。" . ( $def['note'] ?? '' ) );
		}
		if ( '' !== $item && 1 !== preg_match( (string) $rule['pattern'], $item ) ) {
			$how = isset( $rule['list'] ) ? "不帶 item 讀一次 yscart-settings-get（section={$key}），會列出有哪些。" : self::item_hint( $rule );
			return new \WP_Error( 'ys_mcp_invalid_input', "item「{$item}」不對：要給{$rule['label']}。{$how}" );
		}
		$tab = '' !== $fixed ? $fixed : $tab;
		return [
			'key'    => $key,
			'label'  => (string) $def['label'],
			'group'  => (string) $def['group'],
			'page'   => (string) $def['page'],
			'tab'    => $tab,
			'tabs'   => ! empty( $def['tabs'] ),
			'item'   => $item,
			'choose' => null !== $rule && '' === $item,
			'path'   => 'admin.php?page=' . $def['page'] . ( '' !== $tab ? '&tab=' . $tab : '' ) . self::fill( 'new' === $item ? $def['new'] : ( $def['query'] ?? '' ), $item ),
			'match'  => self::fill( $def['match'], $item ),
		];
	}

	/**
	 * 那一筆不在了：有的後台頁給了不存在的編號，也照樣畫一張空白的表單（總表 item 的 table），看表單分不出來。
	 *
	 * @param array<string, mixed> $sec find() 的結果。
	 */
	public static function gone( array $sec ): ?\WP_Error {
		$table = (string) ( ( (array) YSCartSettingsMap::rule( $sec['key'] ) )['item']['table'] ?? '' );
		if ( '' === $table || 'new' === $sec['item'] ) {
			return null;
		}
		global $wpdb;
		$table = $wpdb->prefix . ( defined( 'YS_ECOMMERCE_TABLE_PREFIX' ) ? (string) YS_ECOMMERCE_TABLE_PREFIX : 'ys_ec_' ) . $table;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 唯讀，表名是常數
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id = %d", (int) $sec['item'] ) );
		return null !== $found || '' !== (string) $wpdb->last_error ? null : new \WP_Error( 'ys_mcp_not_found', "「{$sec['label']}」沒有編號 {$sec['item']} 的這一筆。不帶 item 讀一次 yscart-settings-get（section={$sec['key']}），會列出有哪些。" );
	}

	/**
	 * 不能列出有哪幾筆的區塊，代號去哪裡查（純函式）。
	 *
	 * @param array<string, mixed> $rule 總表的 item。
	 */
	public static function item_hint( array $rule ): string {
		return (string) ( $rule['hint'] ?? '代碼看 section=' . ( $rule['from'] ?? '' ) . ' 每一列的 name。' );
	}

	/**
	 * 把 {item} 換成那一筆的代號；代號裡「-」後面那一段是 {item2}（純函式）。
	 *
	 * @param mixed  $what 字串，或一層層的陣列。
	 * @param string $item 代號。
	 * @return mixed
	 */
	public static function fill( $what, string $item ) {
		if ( is_array( $what ) ) {
			return array_map( static fn( $one ) => self::fill( $one, $item ), $what );
		}
		[ $first, $second ] = array_pad( explode( '-', $item, 2 ), 2, '' );
		return is_string( $what ) ? strtr( $what, [ '{item}' => $first, '{item2}' => $second ] ) : $what;
	}

	/**
	 * 一個商店設定分頁。YS CART 不認得的分頁一律顯示「基本資料」，所以表單上寫的分頁也要是這一頁。
	 *
	 * @param string $slug 分頁 slug。
	 * @return array<string, mixed>|null
	 */
	private static function store( string $slug ): ?array {
		$tabs = self::store_tabs();
		return ! isset( $tabs[ $slug ] ) ? null : [
			'label' => '商店設定：' . $tabs[ $slug ],
			'group' => self::store_group( $slug ),
			'page'  => YSCartSettingsMap::STORE_PAGE,
			'tab'   => $slug,
			'match' => self::STORE_FORM + [ 'values' => [ 'ys_ec_tab' => $slug ] ],
		];
	}

	/**
	 * 商店設定分頁的類別。
	 *
	 * @param string $slug 分頁 slug。
	 */
	public static function store_group( string $slug ): string {
		return in_array( $slug, [ 'pricing', 'checkout', 'subscription', 'temperature' ], true ) ? 'checkout' : 'store';
	}

	/**
	 * 商店設定分頁（slug => 名稱）：以這一版 YS CART 與附加外掛登記的為準。
	 *
	 * @return array<string, string>
	 */
	public static function store_tabs(): array {
		$class = '\YangSheep\Ecommerce\Admin\YSSettingsAdmin';
		if ( class_exists( $class ) && method_exists( $class, 'get_nav_pages' ) ) {
			try {
				$out = [];
				foreach ( (array) $class::get_nav_pages() as $slug => $page ) {
					if ( is_string( $slug ) && is_array( $page ) && ( ! array_key_exists( 'save', $page ) || null !== $page['save'] ) ) {
						$out[ sanitize_key( $slug ) ] = (string) ( $page['label'] ?? $slug );
					}
				}
				if ( [] !== $out ) {
					return $out + YSCartSettingsMap::late_tabs();
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		return array_combine( YSCartSettingsMap::STORE_TABS, YSCartSettingsMap::STORE_TABS );
	}

	/**
	 * 供應商的開關是關的（區塊列表的 note 與讀寫時的錯誤共用；純函式）。
	 *
	 * @param array{id:string, name:string} $provider 供應商。
	 * @param string                        $group    區塊類別（invoice＝發票供應商）。
	 */
	public static function provider_off( array $provider, string $group ): string {
		$section = 'invoice' === $group ? 'invoice_providers' : 'providers';
		return "「{$provider['name']}」已經安裝，但供應商開關是關的，YS CART 不會產生它的設定頁，讀不到也改不了。要先打開：yscart-settings-update 的 section={$section}，把 {$provider['id']} 改成 true（會影響結帳能用的付款、運送或發票方式，要核准）。";
	}

	/* ───────────── 頁面上有哪些 ───────────── */

	/**
	 * 這個區塊有哪幾筆（開列表頁，從每一筆的連結找代號）。
	 *
	 * @param YSCartAdminSession   $s   工作階段。
	 * @param array<string, mixed> $sec find() 的結果。
	 * @return array<int, array{item:string, label:string}>|\WP_Error
	 */
	public static function items( YSCartAdminSession $s, array $sec ) {
		$rule = (array) ( ( (array) YSCartSettingsMap::rule( (string) $sec['key'] ) )['item'] ?? [] );
		if ( YSCartAppForms::has( (string) $sec['key'] ) ) {
			return YSCartAppForms::items( $s, $sec );
		}
		if ( ! isset( $rule['list'] ) ) {
			return [];
		}
		$res = $s->get_follow( YSCartAdminSession::admin_url( 'admin.php?page=' . $sec['page'] . ( '' !== $sec['tab'] ? '&tab=' . $sec['tab'] : '' ) . (string) ( $rule['page'] ?? '' ) ) );
		$bad = is_wp_error( $res ) ? $res : YSCartAdmin::access_problem( $res );
		return null !== $bad ? $bad : self::items_in( $res['body'], (string) $rule['list'], (string) $rule['pattern'] );
	}

	/**
	 * 頁面上的每一筆（純函式）：連結網址或元素 id 符合 $list 的，括號裡那一段就是代號；說明取同一列的文字。
	 *
	 * @param string $html    頁面。
	 * @param string $list    regex，第一組是代號。
	 * @param string $pattern 代號的格式。
	 * @return array<int, array{item:string, label:string}>
	 */
	public static function items_in( string $html, string $list, string $pattern ): array {
		$dom = YSCartForm::dom( $html );
		if ( null === $dom ) {
			return [];
		}
		$out   = [];
		$xpath = new \DOMXPath( $dom );
		foreach ( $xpath->query( '//*[@href or @id]' ) ?: [] as $el ) {
			foreach ( $el instanceof \DOMElement ? [ $el->getAttribute( 'href' ), $el->getAttribute( 'id' ) ] : [] as $text ) {
				if ( 1 !== preg_match( $list, $text, $hit ) || 1 !== preg_match( $pattern, $hit[1] ) ) {
					continue;
				}
				$label = self::row_text( $xpath, $el );
				if ( '' === ( $out[ $hit[1] ]['label'] ?? '' ) ) {
					$out[ $hit[1] ] = [
						'item'  => $hit[1],
						'label' => $label,
					];
				}
			}
		}
		return array_values( $out );
	}

	/**
	 * 這個元素那一列的文字：表格的列照格子用「｜」分開；表單取第一個文字欄的值；一張一張卡片排的，取卡片的標題。
	 *
	 * @param \DOMXPath   $xpath XPath。
	 * @param \DOMElement $el    元素。
	 */
	private static function row_text( \DOMXPath $xpath, \DOMElement $el ): string {
		$row = $xpath->query( 'ancestor-or-self::*[self::tr or self::li or self::article][1]', $el );
		$row = $row && $row->length > 0 ? $row->item( 0 ) : $el;
		if ( $row === $el ) {
			$first = 'form' === strtolower( $el->nodeName ) ? $xpath->query( './/input[@type="text" or @name="title"]', $el ) : false;
			$name  = $first && $first->item( 0 ) instanceof \DOMElement ? trim( $first->item( 0 )->getAttribute( 'value' ) ) : '';
			$head  = $xpath->query( 'ancestor::*[self::section or contains(@class, "card")][1]//*[self::h2 or self::h3 or self::h4 or self::h5 or self::h6 or self::b or self::strong]', $el );
			$name  = '' === $name && $head && $head->length > 0 ? trim( (string) preg_replace( '/\s+/u', ' ', $head->item( 0 )->textContent ) ) : $name;
			if ( '' !== $name || 'form' === strtolower( $el->nodeName ) ) {
				return mb_substr( $name, 0, 100 );
			}
		}
		$out = [];
		foreach ( $xpath->query( './td|./th', $row ) ?: [] as $cell ) {
			$text = trim( (string) preg_replace( '/\s+/u', ' ', $cell->textContent ) );
			$rest = '';
			foreach ( $xpath->query( './/text()[not(ancestor::a) and not(ancestor::button)]', $cell ) ?: [] as $n ) {
				$rest .= (string) preg_replace( '/\s+/u', '', (string) $n->nodeValue );
			}
			$acts = $xpath->query( './/a|.//button', $cell );
			if ( '' === $rest && $acts && ( $acts->length > 1 || 1 === preg_match( '/^(編輯|修改|刪除|管理|查看|設定)$/u', $text ) ) ) {
				continue; // 只有操作按鈕的那一格。
			}
			$out[] = $text;
		}
		$out = array_values( array_filter( $out, static fn( string $text ): bool => '' !== $text ) );
		return mb_substr( [] !== $out ? implode( '｜', $out ) : trim( (string) preg_replace( '/\s+/u', ' ', $row->textContent ) ), 0, 200 );
	}

	/**
	 * 頁面上的分頁連結（同一個後台頁的 tab 參數；純函式）。
	 *
	 * @param string $html 頁面 HTML。
	 * @param string $page 後台頁 slug。
	 * @return string[]
	 */
	public static function tabs_in( string $html, string $page ): array {
		$out = [];
		if ( preg_match_all( '/href="[^"]*[?&](?:amp;)?page=' . preg_quote( $page, '/' ) . '(?:&amp;|&)tab=([a-z0-9_-]+)/i', $html, $m ) ) {
			foreach ( $m[1] as $t ) {
				$out[ sanitize_key( $t ) ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * 頁面上寫的、要拿去登記到金流或物流公司的網址（純函式）：只有本站的網址，查詢參數（可能帶驗證碼）不回。
	 *
	 * @param string $html 頁面 HTML。
	 * @param string $host 本站主機名稱。
	 * @return array<int, array{label:string, url:string, code?:bool}>
	 */
	public static function callbacks_in( string $html, string $host ): array {
		$dom = '' !== $host && false !== strpos( $html, $host ) ? YSCartForm::dom( $html ) : null;
		if ( null === $dom ) {
			return [];
		}
		$out   = [];
		$xpath = new \DOMXPath( $dom );
		foreach ( $xpath->query( '//code|//input[@readonly]' ) ?: [] as $el ) {
			$text = trim( $el instanceof \DOMElement && 'input' === strtolower( $el->nodeName ) ? $el->getAttribute( 'value' ) : $el->textContent );
			if ( 1 !== preg_match( '#^https?://' . preg_quote( $host, '#' ) . '[^\s"<>]*$#i', $text ) ) {
				continue;
			}
			$box   = $xpath->query( 'preceding::*[self::label or self::th or self::dt or self::legend or self::h3 or self::h4][1]', $el );
			$url   = (string) strtok( $text, '?' );
			$query = (string) wp_parse_url( $text, PHP_URL_QUERY );
			$row   = [
				'label' => $box && $box->length > 0 ? mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', $box->item( 0 )->textContent ) ), 0, 60 ) : '',
				'url'   => $url,
			];
			parse_str( $query, $args );
			unset( $args['wc-api'], $args['rest_route'] );
			if ( [] !== $args ) {
				$row['code'] = true;
			}
			$out[ $url ] ??= $row;
		}
		return array_slice( array_values( $out ), 0, 8 );
	}
}
