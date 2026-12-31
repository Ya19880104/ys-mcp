<?php
/**
 * YS CART 通知信（1.5.0）：設定工具的 email_switches 區塊（每一封信寄不寄），與信件內容可以用的變數
 *
 * 信件內容（主旨、內文）是一般的設定區塊 email_template，走 YSCartSettingsForm；這裡只管開關、變數與核准單上的提醒。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartEmailTools {

	/** 區塊 => 後台頁、名稱、類別。 */
	public const SECTIONS = [
		'email_switches' => [
			'page'  => 'ys-ec-emails',
			'label' => '通知信開關（每一封信寄不寄）',
			'group' => 'email',
		],
	];

	/** 一次最多切幾封（每一封要開兩次後台頁）。 */
	public const MAX_TOGGLES = 20;

	/** 英文版的範本列（YS CART 3.0.6）：在原來那封信裡一起改，不另外列。 */
	private const ENGLISH = '/__en$/';

	/** 這個版本的 YS CART 有沒有信件範本。 */
	public static function available(): bool {
		return defined( 'YS_ECOMMERCE_TABLE_PREFIX' ) && class_exists( '\YangSheep\Ecommerce\Admin\YSEmailAdmin' );
	}

	/** 信件範本資料表。 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'email_templates';
	}

	/* ───────────── 讀 ───────────── */

	/**
	 * 每一封信（只讀；讀不到回空陣列）。
	 *
	 * @param string $section 區塊（只有一個）。
	 * @return array<string, array{name: string, enabled: bool, admin: bool, subject: string}>
	 */
	public static function all( string $section = 'email_switches' ): array {
		unset( $section );
		if ( ! self::available() ) {
			return [];
		}
		global $wpdb;
		$out = [];
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- 資料表名稱來自 YS CART 的常數。
		foreach ( (array) $wpdb->get_results( 'SELECT email_key, label, recipient_type, subject, is_enabled FROM `' . self::table() . '` ORDER BY id ASC', ARRAY_A ) as $row ) {
			$key = (string) $row['email_key'];
			if ( 1 !== preg_match( self::ENGLISH, $key ) ) {
				$out[ $key ] = [
					'name'    => '' !== (string) $row['label'] ? (string) $row['label'] : $key,
					'enabled' => 1 === (int) $row['is_enabled'],
					'admin'   => 'admin' === (string) $row['recipient_type'],
					'subject' => (string) $row['subject'],
				];
			}
		}
		return $out;
	}

	/**
	 * 讀區塊。
	 *
	 * @param string                $section  區塊。
	 * @param array<string, string> $sections 不用（跟供應商開關同一個介面）。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( string $section, array $sections = [] ) {
		unset( $sections );
		$all = self::all();
		if ( [] === $all ) {
			return new \WP_Error( 'ys_mcp_yscart_form_missing', '讀不到 YS CART 的信件清單。' );
		}
		$fields = [];
		foreach ( $all as $key => $mail ) {
			$fields[] = [
				'name'      => $key,
				'kind'      => 'checkbox',
				'label'     => $mail['name'],
				'value'     => $mail['enabled'],
				'writable'  => true,
				'recipient' => $mail['admin'] ? '店家' : '顧客',
				'subject'   => $mail['subject'],
			];
		}
		return [
			'section'  => $section,
			'label'    => self::SECTIONS[ $section ]['label'],
			'group'    => self::SECTIONS[ $section ]['group'],
			'page_url' => YSCartAdminSession::admin_url( 'admin.php?page=' . self::SECTIONS[ $section ]['page'] ),
			'fields'   => $fields,
			'hash'     => md5( (string) wp_json_encode( array_column( $fields, 'value', 'name' ) ) ),
			'note'     => '每一封信一個開關（true＝會寄）。要改：yscart-settings-update 的 changes 放「代碼 → true／false」，expected 放這裡讀到的 value。要改信件的主旨與內文：section=email_template，item=代碼。',
		];
	}

	/* ───────────── 改（永遠核准） ───────────── */

	/**
	 * 要改的內容對不對。
	 *
	 * @param string               $section  區塊。
	 * @param array<string, mixed> $changes  代碼 → 要不要寄。
	 * @param array<string, mixed> $expected 代碼 → 讀到的現值。
	 * @return array<string, bool>|\WP_Error
	 */
	public static function plan( string $section, array $changes, array $expected ) {
		return YSCartToggles::plan( self::all( $section ), $changes, $expected, self::MAX_TOGGLES, '通知信', '代碼用 yscart-settings-get（section=email_switches）查。' );
	}

	/**
	 * 核准單的內容。
	 *
	 * @param string              $section 區塊。
	 * @param array<string, bool> $plan    plan() 的結果。
	 * @return array{summary: string, rows: array<int, array<string, string>>, warnings: string[]}
	 */
	public static function preview( string $section, array $plan ): array {
		$all      = self::all( $section );
		$who      = [];
		$warnings = [];
		foreach ( $plan as $key => $want ) {
			$who[ $want ? 'on' : 'off' ][ $all[ $key ]['admin'] ? 'shop' : 'customer' ][] = $all[ $key ]['name'];
		}
		$text = [
			/* translators: %s: 信件名稱清單 */
			'on'  => [ 'shop' => __( '打開後會自動寄給店家：%s。', 'ys-mcp' ), 'customer' => __( '打開後會自動寄給顧客：%s。', 'ys-mcp' ) ],
			/* translators: %s: 信件名稱清單 */
			'off' => [ 'shop' => __( '關閉後不會再寄給店家：%s。', 'ys-mcp' ), 'customer' => __( '關閉後不會再寄給顧客：%s。', 'ys-mcp' ) ],
		];
		foreach ( $who as $what => $people ) {
			foreach ( $people as $person => $names ) {
				$warnings[] = sprintf( $text[ $what ][ $person ], implode( __( '、', 'ys-mcp' ), $names ) );
			}
		}
		return YSCartToggles::card( $all, $plan ) + [ 'warnings' => $warnings ];
	}

	/**
	 * 切換。
	 *
	 * @param string                $section  區塊。
	 * @param array<string, bool>   $plan     plan() 的結果。
	 * @param array<string, string> $sections 不用（跟供應商開關同一個介面）。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( string $section, array $plan, array $sections = [] ) {
		unset( $sections );
		$all  = self::all( $section );
		$done = YSCartToggles::run(
			$all,
			$plan,
			static fn( YSCartAdminSession $s, string $key, bool $want ) => YSCartToggles::press( $s, 'admin.php?page=' . self::SECTIONS[ $section ]['page'], [ 'values' => [ 'toggle_email_key' => $key ] ], static fn(): ?bool => self::enabled( $key ), $want, $all[ $key ]['name'] ),
			'YS MCP 切換通知信'
		);
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$rows = [];
		foreach ( $plan as $key => $want ) {
			$rows[] = [
				'item'    => (string) $key,
				'name'    => $all[ $key ]['name'],
				'enabled' => $want,
			];
		}
		return [
			'section' => $section,
			'updated' => true,
			'emails'  => $rows,
		];
	}

	/**
	 * 一封信現在寄不寄；沒有這封信或讀不到回 null。
	 *
	 * @param string $key 代碼。
	 */
	private static function enabled( string $key ): ?bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery -- 資料表名稱來自 YS CART 的常數。
		$now = $wpdb->get_var( $wpdb->prepare( 'SELECT is_enabled FROM `' . self::table() . '` WHERE email_key = %s', $key ) );
		return null === $now ? null : 1 === (int) $now;
	}

	/* ───────────── 信件內容 ───────────── */

	/**
	 * 這封信可以用的變數（類別 => {變數} 清單）；這個版本的 YS CART 沒有清單回空陣列。
	 *
	 * @param string $key 代碼。
	 * @return array<string, string[]>
	 */
	public static function variables( string $key ): array {
		$class = '\YangSheep\Ecommerce\Email\YSEmailVariables';
		return method_exists( $class, 'tokens' ) ? (array) $class::tokens( $key ) : [];
	}

	/**
	 * 改信件內容時，變數有沒有問題（核准單的提醒；純函式）。
	 *
	 * @param array<string, mixed>    $changes   新值。
	 * @param array<string, mixed>    $expected  舊值。
	 * @param array<string, string[]> $variables variables() 的結果；空的不檢查有沒有這個變數。
	 * @return string[]
	 */
	public static function content_warnings( array $changes, array $expected, array $variables ): array {
		$used  = static function ( array $values ): array {
			preg_match_all( '/\{[a-z0-9_]+\}/i', implode( ' ', array_filter( $values, 'is_string' ) ), $hit );
			return array_values( array_unique( $hit[0] ) );
		};
		$new   = $used( $changes );
		$old   = $used( array_intersect_key( $expected, $changes ) );
		$known = array_merge( $old, ...array_values( $variables ) );
		$wrong = [] === $variables ? [] : array_diff( $new, $known );
		$gone  = array_diff( $old, $new );
		$out   = [];
		if ( [] !== $wrong ) {
			$out[] = sprintf( /* translators: %s: 變數清單 */ __( '這封信沒有這些變數，寄出時會照字面印出來：%s。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $wrong ) );
		}
		if ( [] !== $gone ) {
			$out[] = sprintf( /* translators: %s: 變數清單 */ __( '新內容裡少了原本有的變數：%s。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $gone ) );
		}
		return $out;
	}
}
