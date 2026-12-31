<?php
/**
 * YS CART 供應商總開關（1.5.0）：設定工具的 providers（金流、物流）與 invoice_providers（電子發票）兩個區塊
 *
 * 讀：照 YS CART 的供應商宣告（YSProviderLifecycleRegistry）列出每一家、現在開著還是關著、提供哪些方式，只讀。
 * 改：開 YS CART 自己的「供應商管理」頁，按那一家的開關（每一家一張表單），nonce、權限、第一次打開時把付款與物流方式加進結帳頁、
 * 關閉前先寫好每種方式的開關都照 YS CART 的流程；按完重讀正式開關確認。
 * - 按開關的規則（按一下就反過來、送出前後都讀一次）在 YSCartToggles。
 * - 關閉後會怎樣（close_warnings()）照 YS CART 3.0.6 關閉前確認視窗的內容寫（YSProviderAdmin::close_lines()）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartProviderTools {

	/** 區塊 => 後台頁、名稱、後台位置、類別。 */
	public const SECTIONS = [
		'providers'         => [
			'page'  => 'ys-ec-providers',
			'label' => '金流、物流供應商總開關',
			'where' => '金物流管理 → 供應商管理',
			'group' => 'payment',
		],
		'invoice_providers' => [
			'page'  => 'ys-ec-invoice-providers',
			'label' => '電子發票供應商總開關',
			'where' => '電子發票 → 發票供應商',
			'group' => 'invoice',
		],
	];

	/** 一次最多切幾家（每一家要開三次後台頁）。 */
	public const MAX_TOGGLES = 10;

	/** 方式的類別名稱。 */
	private const DOMAINS = [
		'payment'  => '付款方式',
		'shipping' => '運送方式',
		'invoice'  => '電子發票',
	];

	/** 關閉後本站停止用它自動扣款、已付款的訂單要到金流後台退款的幾家（YS CART 3.0.6 YSProviderAdmin::UNREGISTERED_WHEN_CLOSED）。 */
	private const UNREGISTERED_WHEN_CLOSED = [ 'payuni', 'shopline', 'ys_ecpay', 'ys_newebpay', 'ys_jkopay' ];

	/** 單獨關掉後，YS CART 就不登記、訂閱會停止扣款的付款方式（其他家由附加外掛自己決定）。 */
	private const STOPS_ALONE = [ 'ys_ec_payuni_credit', 'ys_ec_shopline_credit' ];

	/** 這個版本的 YS CART 有沒有供應商管理。 */
	public static function available(): bool {
		return method_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleRegistry', 'all' )
			&& method_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleRegistry', 'domain_items' )
			&& method_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState', 'is_provider_enabled' );
	}

	/* ───────────── 讀 ───────────── */

	/**
	 * 這個區塊的每一家供應商（只讀；讀不到回空陣列）。
	 *
	 * @param string $section providers｜invoice_providers。
	 * @return array<string, array<string, mixed>> 代號 => { id, name, description, enabled, methods, ids, page, url }
	 */
	public static function all( string $section ): array {
		if ( ! self::available() || ! isset( self::SECTIONS[ $section ] ) ) {
			return [];
		}
		$registry = '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleRegistry';
		$state    = '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState';
		$out      = [];
		try {
			foreach ( (array) $registry::all() as $id => $manifest ) {
				if ( ! is_array( $manifest ) || $section !== self::section_of( $manifest ) ) {
					continue;
				}
				$id      = (string) ( $manifest['id'] ?? $id );
				$methods = [];
				$ids     = [];
				foreach ( array_keys( self::DOMAINS ) as $domain ) {
					foreach ( (array) $registry::domain_items( $manifest, $domain ) as $item ) {
						$label = is_array( $item ) ? trim( (string) ( $item['label'] ?? $item['id'] ?? '' ) ) : '';
						if ( '' !== $label ) {
							$methods[ $domain ][] = $label;
							$ids[ $domain ][]     = (string) ( $item['id'] ?? '' );
						}
					}
				}
				$slug       = (string) ( $manifest['admin_page']['slug'] ?? '' );
				$out[ $id ] = [
					'id'          => $id,
					'name'        => (string) ( $manifest['name'] ?? $id ),
					'description' => (string) ( $manifest['description'] ?? '' ),
					'enabled'     => true === (bool) $state::is_provider_enabled( $id, $manifest, true ),
					'methods'     => $methods,
					'ids'         => $ids,
					'page'        => $slug,
					'url'         => '' !== $slug ? 'admin.php?page=' . $slug : (string) ( $manifest['settings_url'] ?? '' ),
				];
			}
		} catch ( \Throwable $e ) {
			error_log( 'YS MCP：讀 YS CART 供應商清單例外 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return [];
		}
		return $out;
	}

	/**
	 * 這一家列在哪一頁（純函式；同 YS CART 的 YSProviderAdmin::provider_matches_group()）：
	 * 歸在電子發票、或只有電子發票的在「發票供應商」，其他在「供應商管理」。
	 *
	 * @param array<string, mixed> $manifest 供應商宣告。
	 */
	public static function section_of( array $manifest ): string {
		$has = static fn( string $domain ): bool => [] !== array_filter( (array) ( $manifest['capabilities'][ $domain ][ 'invoice' === $domain ? 'providers' : 'methods' ] ?? [] ) );
		return 'invoice' === (string) ( $manifest['admin_group'] ?? '' ) || ( $has( 'invoice' ) && ! $has( 'payment' ) && ! $has( 'shipping' ) ) ? 'invoice_providers' : 'providers';
	}

	/**
	 * 讀區塊。
	 *
	 * @param string                $section  區塊。
	 * @param array<string, string> $sections 後台頁 slug => 設定區塊代碼（YSCartSettingsTools 給）。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( string $section, array $sections = [] ) {
		$all = self::all( $section );
		if ( [] === $all ) {
			return new \WP_Error( 'ys_mcp_yscart_form_missing', '讀不到 YS CART 的供應商清單（這個版本沒有供應商管理，或這個網站沒有這一類供應商）。' );
		}
		$fields = [];
		foreach ( $all as $id => $p ) {
			$row = [
				'name'     => $id,
				'kind'     => 'checkbox',
				'label'    => $p['name'],
				'value'    => $p['enabled'],
				'writable' => true,
			];
			if ( '' !== $p['description'] ) {
				$row['note'] = $p['description'];
			}
			foreach ( $p['methods'] as $domain => $labels ) {
				$row['methods'][ self::DOMAINS[ $domain ] ] = $labels;
			}
			if ( isset( $sections[ $p['page'] ] ) ) {
				$row['settings_section'] = $sections[ $p['page'] ];
			}
			if ( '' !== $p['url'] ) {
				$row['settings_page'] = $p['url'];
			}
			$fields[] = $row;
		}
		return [
			'section' => $section,
			'label'   => self::SECTIONS[ $section ]['label'],
			'group'   => self::SECTIONS[ $section ]['group'],
			'fields'  => $fields,
			'hash'    => md5( (string) wp_json_encode( array_map( static fn( array $p ): bool => $p['enabled'], $all ) ) ),
			'note'    => '每一家一個開關（true＝開著）。要改：settings-update 的 changes 放「代號 → true／false」，expected 放這裡讀到的 value。打開後才有它的設定區塊（settings_section），再去看還缺什麼。',
		];
	}

	/* ───────────── 改（永遠核准） ───────────── */

	/**
	 * 要改的內容對不對（只讀；驗證、預覽、執行前共用）。
	 *
	 * @param string               $section  區塊。
	 * @param array<string, mixed> $changes  代號 → 要變成開還是關。
	 * @param array<string, mixed> $expected 代號 → 讀到的現值。
	 * @return array<string, bool>|\WP_Error 整理過的 changes。
	 */
	public static function plan( string $section, array $changes, array $expected ) {
		$all = self::all( $section );
		return YSCartToggles::plan( $all, $changes, $expected, self::MAX_TOGGLES, '供應商', '這個網站有：' . implode( '、', array_keys( $all ) ) . '。它的附加外掛可能還沒安裝或啟用，用 plugins-list 查。' );
	}

	/**
	 * 核准單的內容：每一家開或關、會怎樣。
	 *
	 * @param string              $section 區塊。
	 * @param array<string, bool> $plan    plan() 的結果。
	 * @return array{summary: string, rows: array<int, array<string, string>>, warnings: string[]}
	 */
	public static function preview( string $section, array $plan ): array {
		$all      = self::all( $section );
		$warnings = [];
		foreach ( $plan as $id => $want ) {
			$warnings = array_merge( $warnings, self::warnings( $all[ $id ], $want ) );
		}
		return YSCartToggles::card( $all, $plan ) + [ 'warnings' => $warnings ];
	}

	/**
	 * 打開或關閉一家會怎樣。
	 *
	 * @param array<string, mixed> $p    all() 的一筆。
	 * @param bool                 $want 要變成開還是關。
	 * @return string[]
	 */
	private static function warnings( array $p, bool $want ): array {
		return $want ? self::open_warnings( $p ) : self::close_warnings( $p, self::usage( $p ) );
	}

	/**
	 * 供應商自己設定頁上的「啟用」跟這裡是同一件事：依後台頁找到那一家，說會怎樣；找不到回空陣列。
	 *
	 * @param string $page 後台頁 slug。
	 * @param bool   $want 要變成開還是關。
	 * @return string[]
	 */
	public static function page_warnings( string $page, bool $want ): array {
		foreach ( array_keys( self::SECTIONS ) as $section ) {
			foreach ( self::all( $section ) as $p ) {
				if ( $page === $p['page'] ) {
					return 'quickbuy' === $p['id'] ? [] : self::warnings( $p, $want ); // 倉儲拋單真的停在它自己設定頁的開關，會怎樣寫在 YSCartSettingsImpact。
				}
			}
		}
		return [];
	}

	/**
	 * 打開一家會怎樣（純函式）。
	 *
	 * @param array<string, mixed> $p all() 的一筆。
	 * @return string[]
	 */
	public static function open_warnings( array $p ): array {
		$name = $p['name'];
		$pay  = (array) ( $p['methods']['payment'] ?? [] );
		$ship = (array) ( $p['methods']['shipping'] ?? [] );
		if ( 'quickbuy' === $p['id'] ) {
			return [ sprintf( /* translators: %s: 供應商 */ __( '打開「%s」不會改變結帳頁；倉儲拋單要不要做，看它自己設定頁的開關。', 'ys-mcp' ), $name ) ];
		}
		if ( 'pickup' === $p['id'] ) {
			return [ sprintf( /* translators: %s: 供應商 */ __( '打開「%s」後，結帳頁會多出門市自取；取貨地點與時段要先在物流設置的「門市自取」設定好。', 'ys-mcp' ), $name ) ];
		}
		if ( [] === $pay && [] === $ship ) {
			return isset( $p['methods']['invoice'] )
				? [ sprintf( /* translators: %s: 供應商 */ __( '打開「%s」後，就能選它開立電子發票；要由它開，還要填好它的金鑰，並在電子發票設定選它。', 'ys-mcp' ), $name ) ]
				: [ sprintf( /* translators: %s: 供應商 */ __( '打開「%s」後，後台會多出它的設定頁。', 'ys-mcp' ), $name ) ];
		}
		if ( [] === $ship ) {
			return [
				sprintf( /* translators: 1: 供應商 2: 付款方式 */ __( '打開「%1$s」後，它的付款方式（%2$s）會出現在結帳頁；金鑰還沒填好的不會出現。以前開過的，照關閉前的樣子恢復。', 'ys-mcp' ), $name, self::names( $pay ) ),
				sprintf( /* translators: %s: 供應商 */ __( '沒有和「%s」簽約的方式，打開後請到金流設置關掉，以免顧客選了卻用不了。', 'ys-mcp' ), $name ),
			];
		}
		if ( [] === $pay ) {
			return [
				sprintf( /* translators: 1: 供應商 2: 運送方式 */ __( '打開「%1$s」後，它的運送方式（%2$s）會出現在結帳頁；金鑰還沒填好的不會出現。以前開過的，照關閉前的樣子恢復。', 'ys-mcp' ), $name, self::names( $ship ) ),
				sprintf( /* translators: %s: 供應商 */ __( '沒有和「%s」簽約的方式，打開後請到物流設置關掉，以免顧客選了卻用不了。', 'ys-mcp' ), $name ),
			];
		}
		return [
			sprintf( /* translators: 1: 供應商 2: 付款方式 3: 運送方式 */ __( '打開「%1$s」後，它的付款方式（%2$s）和運送方式（%3$s）會出現在結帳頁；金鑰還沒填好的不會出現。以前開過的，照關閉前的樣子恢復。', 'ys-mcp' ), $name, self::names( $pay ), self::names( $ship ) ),
			sprintf( /* translators: %s: 供應商 */ __( '沒有和「%s」簽約的方式，打開後請到金流設置、物流設置關掉，以免顧客選了卻用不了。', 'ys-mcp' ), $name ),
		];
	}

	/**
	 * 關閉一家會怎樣（純函式）：先講結帳頁，再講已經有的訂單。
	 *
	 * @param array<string, mixed>                             $p     all() 的一筆。
	 * @param array{charging: int|null, paid: bool, known: bool} $usage usage() 的結果。
	 * @return string[]
	 */
	public static function close_warnings( array $p, array $usage ): array {
		$name = $p['name'];
		if ( 'quickbuy' === $p['id'] ) {
			return [ sprintf( /* translators: %s: 供應商 */ __( '關閉「%s」不會停止倉儲拋單；要停請到它自己的設定頁關閉。', 'ys-mcp' ), $name ) ];
		}
		if ( 'pickup' === $p['id'] ) {
			return [ sprintf( /* translators: %s: 供應商 */ __( '關閉「%s」後，結帳頁不再出現門市自取和自取現場付款；已經成立的自取訂單照常處理。', 'ys-mcp' ), $name ) ];
		}
		$pay  = isset( $p['methods']['payment'] );
		$ship = isset( $p['methods']['shipping'] );
		if ( ! $pay && ! $ship ) {
			if ( ! isset( $p['methods']['invoice'] ) ) {
				return [ sprintf( /* translators: %s: 供應商 */ __( '關閉「%s」後，已經填好的設定會保留。', 'ys-mcp' ), $name ) ];
			}
			$out = [ sprintf( /* translators: %s: 供應商 */ __( '關閉「%s」後，不會再用它開立發票；已經開立的發票要作廢時，要先打開。', 'ys-mcp' ), $name ) ];
			if ( ! empty( $usage['issuing'] ) ) {
				array_unshift( $out, sprintf( /* translators: %s: 供應商 */ __( '現在的電子發票就是由「%s」開立，關閉後新訂單不會開發票。', 'ys-mcp' ), $name ) );
			}
			return $out;
		}
		$out = [];
		if ( $pay && $ship ) {
			$out[] = sprintf( /* translators: %s: 供應商 */ __( '關閉「%s」後，結帳頁不再出現這家的付款和運送方式，也不能再建立新的物流單。', 'ys-mcp' ), $name );
		} elseif ( $pay ) {
			$out[] = sprintf( /* translators: %s: 供應商 */ __( '關閉「%s」後，結帳頁不再出現這家的付款方式。', 'ys-mcp' ), $name );
		} else {
			$out[] = sprintf( /* translators: %s: 供應商 */ __( '關閉「%s」後，結帳頁不再出現這家的運送方式，也不能再建立新的物流單。', 'ys-mcp' ), $name );
		}
		if ( $pay ) {
			$out[] = $usage['paid'] ? __( '還沒付款的舊訂單不能再用它付款；已經付款的訂單，退款要到金流後台處理。', 'ys-mcp' ) : __( '還沒付款的舊訂單不能再用它付款。', 'ys-mcp' );
		}
		if ( $ship ) {
			$out[] = __( '已經建立的物流單，不能再從 YS CART 列印、查詢或取消。', 'ys-mcp' );
		}
		$stops = in_array( $p['id'], self::UNREGISTERED_WHEN_CLOSED, true );
		if ( $pay && null === $usage['charging'] ) {
			if ( $usage['known'] ) {
				$out[] = __( '資料庫沒有回覆，讀不到有幾筆訂閱用它自動扣款，核准前請先看訂閱清單。', 'ys-mcp' );
			} else {
				$out[] = $stops ? __( '如果有訂閱用它自動扣款，關閉後會停止扣款，核准前請先看訂閱清單。', 'ys-mcp' ) : __( '如果有訂閱用它自動扣款，核准前請先看訂閱清單。', 'ys-mcp' );
			}
		} elseif ( $pay && $usage['charging'] > 0 ) {
			$out[] = sprintf( $stops ? /* translators: %d: 幾筆 */ __( '目前有 %d 筆訂閱用它自動扣款，關閉後會停止扣款。', 'ys-mcp' ) : /* translators: %d: 幾筆 */ __( '目前有 %d 筆訂閱用它自動扣款。', 'ys-mcp' ), $usage['charging'] );
		}
		return $out;
	}

	/**
	 * 單獨關掉幾種付款方式時，用它們自動扣款的訂閱會怎樣（金流設置、供應商自己的設定頁共用；只讀）。
	 * PayUni、SHOPLINE 的信用卡單獨關掉後，YS CART 不會登記它，訂閱就扣不到款；其他方式由它的附加外掛決定，只寫筆數。
	 *
	 * @param array<string, string> $closed 付款方式代號 => 名稱。
	 * @return string[]
	 */
	public static function method_warnings( array $closed ): array {
		$sub = '\YangSheep\Ecommerce\Models\YSSubscription';
		if ( [] === $closed ) {
			return [];
		}
		$known  = method_exists( $sub, 'count_charging_by_gateway' );
		$counts = null;
		try {
			$counts = $known ? $sub::count_charging_by_gateway( array_map( 'strval', array_keys( $closed ) ) ) : null;
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		$out = [];
		foreach ( $closed as $id => $name ) {
			$stops = in_array( (string) $id, self::STOPS_ALONE, true );
			$many  = is_array( $counts ) ? (int) ( $counts[ $id ] ?? 0 ) : null;
			if ( null === $many && $known ) {
				$out[] = sprintf( /* translators: %s: 付款方式 */ __( '資料庫沒有回覆，讀不到有幾筆訂閱用「%s」自動扣款，核准前請先看訂閱清單。', 'ys-mcp' ), $name );
			} elseif ( null === $many && $stops ) {
				$out[] = sprintf( /* translators: %s: 付款方式 */ __( '如果有訂閱用「%s」自動扣款，關閉後會停止扣款，核准前請先看訂閱清單。', 'ys-mcp' ), $name );
			} elseif ( $many > 0 ) {
				$out[] = sprintf( $stops ? /* translators: 1: 幾筆 2: 付款方式 */ __( '目前有 %1$d 筆訂閱用「%2$s」自動扣款，關閉後會停止扣款。', 'ys-mcp' ) : /* translators: 1: 幾筆 2: 付款方式 */ __( '目前有 %1$d 筆訂閱用「%2$s」自動扣款。', 'ys-mcp' ), $many, $name );
			}
		}
		return $out;
	}

	/**
	 * 一家供應商現在的使用情形（只讀；YS CART 3.0.6 起才查得到訂閱與訂單，舊版 known＝false）。
	 *
	 * @param array<string, mixed> $p all() 的一筆。
	 * @return array{charging: int|null, paid: bool, known: bool, issuing: bool}
	 */
	private static function usage( array $p ): array {
		$sub     = '\YangSheep\Ecommerce\Models\YSSubscription';
		$order   = '\YangSheep\Ecommerce\Models\YSOrder';
		$invoice = '\YangSheep\Ecommerce\Invoice\YSInvoiceRegistry';
		$ids     = array_values( array_filter( (array) ( $p['ids']['payment'] ?? [] ) ) );
		$stops   = in_array( $p['id'], self::UNREGISTERED_WHEN_CLOSED, true );
		$out     = [
			'charging' => null,
			'paid'     => $stops,
			'known'    => false,
			'issuing'  => false,
		];
		try {
			if ( isset( $p['methods']['invoice'] ) && method_exists( $invoice, 'get_active' ) ) {
				$active         = $invoice::get_active();
				$out['issuing'] = is_object( $active ) && in_array( (string) $active->get_id(), (array) ( $p['ids']['invoice'] ?? [] ), true );
			}
			if ( [] !== $ids && method_exists( $sub, 'count_charging_by_gateway' ) ) {
				$out['known']    = true;
				$counts          = $sub::count_charging_by_gateway( $ids );
				$out['charging'] = is_array( $counts ) ? (int) array_sum( $counts ) : null;
			}
			if ( $stops && [] !== $ids && method_exists( $order, 'has_paid_with_gateways' ) ) {
				$out['paid'] = false !== $order::has_paid_with_gateways( $ids );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return $out;
	}

	/**
	 * 方式名稱列成一句（最多 8 個）。
	 *
	 * @param string[] $labels 名稱。
	 */
	private static function names( array $labels ): string {
		$list = implode( __( '、', 'ys-mcp' ), array_slice( $labels, 0, 8 ) );
		return count( $labels ) > 8 ? sprintf( /* translators: 1: 前幾種 2: 總共幾種 */ __( '%1$s 等 %2$d 種', 'ys-mcp' ), $list, count( $labels ) ) : $list;
	}

	/**
	 * 切換。一家一家來；切到一半失敗時，說清楚哪幾家已經切好。
	 *
	 * @param string                $section  區塊。
	 * @param array<string, bool>   $plan     plan() 的結果。
	 * @param array<string, string> $sections 後台頁 slug => 設定區塊代碼。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( string $section, array $plan, array $sections = [] ) {
		$all  = self::all( $section );
		$done = YSCartToggles::run(
			$all,
			$plan,
			static fn( YSCartAdminSession $s, string $id, bool $want ) => YSCartToggles::press( $s, 'admin.php?page=' . self::SECTIONS[ $section ]['page'], [ 'values' => [ 'ys_ec_toggle_provider' => $id ] ], static fn(): ?bool => self::enabled( $id ), $want, $all[ $id ]['name'] ),
			'YS MCP 切換供應商總開關'
		);
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$rows = [];
		foreach ( $done as $id => $said ) {
			$row = [
				'id'      => (string) $id,
				'name'    => $all[ $id ]['name'],
				'enabled' => $plan[ $id ],
			];
			if ( [] !== $said ) {
				$row['messages'] = $said;
			}
			if ( $plan[ $id ] && isset( $sections[ $all[ $id ]['page'] ] ) ) {
				$row['settings_section'] = $sections[ $all[ $id ]['page'] ];
				$row['next']             = '用 yscart-settings-get 讀 settings_section，看還有哪些欄位沒填；金鑰與帳號請使用者到後台填。';
			}
			$rows[] = $row;
		}
		return [
			'section'   => $section,
			'updated'   => true,
			'providers' => $rows,
		];
	}

	/**
	 * 一家現在開著沒有（直接讀設定列，不看快取）；沒有這一家或讀不到回 null。
	 *
	 * @param string $id 供應商代號。
	 */
	private static function enabled( string $id ): ?bool {
		$registry = '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleRegistry';
		$state    = '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState';
		try {
			$manifest = $registry::all()[ $id ] ?? null;
			return is_array( $manifest ) ? (bool) $state::is_provider_enabled( $id, $manifest, true ) : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}
}
