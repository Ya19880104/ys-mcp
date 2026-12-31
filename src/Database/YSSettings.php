<?php
/**
 * 設定存取（自訂資料表 {prefix}ys_mcp_settings，開發準則 §2.8）
 *
 * 值以 JSON 存；讀取時同一請求內快取。每個設定都有預設值與清理規則，寫入前一律經過 sanitize()。
 *
 * @package YangSheep\MCP\Database
 */

namespace YangSheep\MCP\Database;

defined( 'ABSPATH' ) || exit;

final class YSSettings {

	/** 設定鍵與預設值。 */
	public const DEFAULTS = [
		'audit_retention_days' => 90,  // 稽核紀錄保留天數（1～3650）
		'approval_ttl_hours'   => 24,  // 核准單有效時數（1～168），待核准與已核准未使用都算
		'allowed_origins'      => '',  // 允許帶 Origin 標頭呼叫 MCP 的來源（一行一個），空白＝只允許本站
		'purge_on_uninstall'   => 0,   // 刪除外掛時一併刪除所有資料表與設定
		'oauth_dcr_enabled'    => 1,   // 開放 OAuth 動態註冊（claude.ai、ChatGPT 連接器要用）；關閉後已註冊的客戶端照常可用
		'oauth_redirect_hosts' => '',  // 允許的 OAuth 回呼主機（一行一個，可用 *.網域）；空白＝不限制，但不是內建信任的主機時同意頁仍警告
		'media_max_mb'         => 10,  // AI 上傳或從網址下載的媒體檔大小上限 MB（1～1024，另受伺服器上傳上限限制；v0.2）
		'media_allow_svg'      => 0,   // 允許 AI 上傳 SVG（一律先淨化；預設拒收；v0.2）
		'module_allowlist'     => '',  // 自建模組白名單：外掛代稱（或 theme-<stylesheet>），一行一個（v0.2 W3）
		'module_blocklist'     => '',  // 自建模組黑名單：一行一個
		'module_domains'       => '',  // 自家網域（外掛網址指向這些主機＝自建模組），一行一個，含子網域
		'module_authors'       => '',  // 模組作者名（外掛 Author 完全相同＝自建模組），一行一個
		// 0.2.0-beta.2 存取政策（YSAccessPolicy）：哪些角色、使用者可以用 MCP，與各自的權限上限。
		'access_policy'        => \YangSheep\MCP\Policy\YSAccessPolicy::DEFAULT_POLICY,
		// 核准規則（YSApprovalRules）：角色 => self（本人可核准）／admin（只有管理員能核准）／none（1.4.0：不用核准，直接執行）；沒列＝admin。
		'approval_rules'       => \YangSheep\MCP\Policy\YSApprovalRules::DEFAULT_RULES,
		'quick_create_enabled' => 1,   // 快速建立 MCP 與專用帳號精靈（MCP 系統設定 → 快速建立）
		'policy_version'       => 0,   // 政策資料版本（YSPolicyMigration；遷移後 1）
		// 0.3.0-beta.9：允許有 unfiltered_html 的帳號經 MCP 寫入原始 HTML（事件屬性、script、iframe…；YSHtmlGuard）。
		// 預設關；打開後也只有 post-create、post-update、block-insert、block-update 收，而且每次都要核准。
		'allow_raw_html'       => 0,
		// 0.4.0-beta.1：MCP 主控台的存取（YSConsoleAccess）：檢視、管理兩級各自的角色與使用者；manage_options 一律是管理。
		'console_access'       => \YangSheep\MCP\Policy\YSConsoleAccess::DEFAULT_CONFIG,
		// 1.1.0：破壞性操作核准後、執行前先用 UpdraftPlus 備份資料庫（YSPreBackup）；UpdraftPlus 沒啟用時不作用。
		'updraft_pre_backup'             => 1,
		'updraft_pre_backup_always'      => 1, // 1.7.0：「永遠要核准、但不是破壞性」的操作也先備份；關掉就只備份破壞性的
		'updraft_reuse_minutes'          => 10, // 這麼多分鐘內完成過資料庫備份就引用那一次（0～1440；0＝每次都重新備份）
		'updraft_backup_timeout_minutes' => 30, // 備份超過這麼多分鐘還沒完成就算失敗、不執行（5～240）
		// 1.2.0：單一入口模式（YSSingleEntry）：擋掉其他 MCP 端點、MCP 代理與 Abilities API 的執行端點，AI 只能經 YS MCP。預設關。
		'single_entry'                   => 0,
		// 1.6.0：管理員開放給 AI 的自訂欄位（YSOpenFieldList；MCP 系統設定 → 自訂欄位）。
		'open_fields'                    => [],
		// 1.7.0：成功註冊過的自建模組（前綴、永不開放的表、工具的核准等級、AI 連線有沒有收到；YSModuleMemory 自己維護，不是給人填的）。
		'module_memory'                  => [],
		// 1.7.2：AI 經 class-upsert 新增、不是 ys- 開頭的 GreenShift 全域類別名（YSGsClassNames 自己維護，不是給人填的）。
		'gs_class_names'                 => [],
	];

	/**
	 * 只有「完整權限」的管理員能改的設定：放寬 OAuth 回呼主機或打開動態註冊，等於讓外部網站能來要權杖；
	 * 允許原始 HTML（0.3.0-beta.9）等於讓 AI 能在前台放程式。只有 manage_options 的次級管理員不能動（can_change_protected()）。
	 */
	public const PROTECTED_KEYS = [ 'oauth_redirect_hosts', 'oauth_dcr_enabled', 'allow_raw_html' ];

	/** 改 PROTECTED_KEYS 要具備的全部能力（多站另外要超級管理員）。 */
	public const PROTECTED_CAPS = [ 'manage_options', 'unfiltered_html', 'edit_users', 'promote_users', 'create_users', 'delete_users', 'activate_plugins' ];

	/** @var array<string, mixed>|null 同一請求內的快取。 */
	private static ?array $cache = null;

	/**
	 * 讀一個設定；沒存過或資料表還沒建好時回預設值。
	 *
	 * @param string $key 設定鍵（DEFAULTS 裡的鍵）。
	 * @return mixed
	 */
	public static function get( string $key ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : ( self::DEFAULTS[ $key ] ?? null );
	}

	/**
	 * 這個設定有沒有存過（設定表裡有這一列；不看快取）。
	 *
	 * @param string $key 設定鍵。
	 */
	public static function has_stored( string $key ): bool {
		global $wpdb;
		$table = YSTableMaker::table( 'settings' );
		$wpdb->suppress_errors( true );
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE setting_key = %s", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定
		$wpdb->suppress_errors( false );
		return (int) $found > 0;
	}

	/**
	 * 全部設定（預設值＋已存的值）。
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		global $wpdb;
		$values = self::DEFAULTS;
		$table  = YSTableMaker::table( 'settings' );
		$wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( "SELECT setting_key, setting_value FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定
		$wpdb->suppress_errors( false );
		foreach ( (array) $rows as $row ) {
			$key = (string) $row['setting_key'];
			if ( ! array_key_exists( $key, self::DEFAULTS ) ) {
				continue;
			}
			$decoded        = json_decode( (string) $row['setting_value'], true );
			$values[ $key ] = self::sanitize( $key, $decoded );
		}
		self::$cache = $values;
		return $values;
	}

	/**
	 * 寫一個設定（先清理）。
	 *
	 * @param string $key   設定鍵。
	 * @param mixed  $value 新值。
	 */
	public static function set( string $key, $value ): bool {
		if ( ! array_key_exists( $key, self::DEFAULTS ) ) {
			return false;
		}
		global $wpdb;
		$clean = self::sanitize( $key, $value );
		$ok    = false !== $wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			YSTableMaker::table( 'settings' ),
			[
				'setting_key'   => $key,
				'setting_value' => (string) wp_json_encode( $clean ),
				'updated_at'    => gmdate( 'Y-m-d H:i:s' ),
			],
			[ '%s', '%s', '%s' ]
		);
		self::flush_cache();
		return $ok;
	}

	/**
	 * 每個設定的清理規則。
	 *
	 * @param string $key   設定鍵。
	 * @param mixed  $value 原始值。
	 * @return mixed
	 */
	public static function sanitize( string $key, $value ) {
		switch ( $key ) {
			case 'audit_retention_days':
				return max( 1, min( 3650, (int) $value ) );
			case 'approval_ttl_hours':
				return max( 1, min( 168, (int) $value ) );
			case 'purge_on_uninstall':
			case 'oauth_dcr_enabled':
			case 'media_allow_svg':
			case 'allow_raw_html':
				return absint( $value ) ? 1 : 0;
			case 'media_max_mb':
				return max( 1, min( 1024, (int) $value ) );
			case 'allowed_origins':
				return self::sanitize_origins( is_string( $value ) ? $value : '' );
			case 'oauth_redirect_hosts':
				return implode( "\n", \YangSheep\MCP\OAuth\YSRedirectUriPolicy::parse_host_list( is_string( $value ) ? $value : '' ) );
			case 'module_memory':
				return \YangSheep\MCP\Tools\Modules\YSModuleMemory::normalize( $value );
			case 'gs_class_names':
				return \YangSheep\MCP\Tools\GreenShift\YSGsClassNames::normalize( $value );
			case 'module_allowlist':
			case 'module_blocklist':
				return self::sanitize_lines( is_string( $value ) ? $value : '', '/^[a-z0-9][a-z0-9_.\-]{0,119}$/', true );
			case 'module_domains':
				return self::sanitize_lines( (string) preg_replace( '#^[a-z]+://#im', '', is_string( $value ) ? $value : '' ), '/^(?=.{1,253}$)[a-z0-9]([a-z0-9\-]{0,62}[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]{0,62}[a-z0-9])?)+$/', true );
			case 'module_authors':
				return self::sanitize_lines( is_string( $value ) ? $value : '', '', false );
			case 'access_policy':
				return \YangSheep\MCP\Policy\YSAccessPolicy::normalize_policy( $value );
			case 'approval_rules':
				return \YangSheep\MCP\Policy\YSApprovalRules::normalize( $value );
			case 'quick_create_enabled':
				return absint( $value ) ? 1 : 0;
			case 'policy_version':
				return max( 0, min( 1000, (int) $value ) );
			case 'console_access':
				return \YangSheep\MCP\Policy\YSConsoleAccess::normalize( $value );
			case 'open_fields':
				return \YangSheep\MCP\Fields\YSOpenFieldList::normalize( $value );
			case 'updraft_pre_backup':
			case 'updraft_pre_backup_always':
			case 'single_entry':
				return absint( $value ) ? 1 : 0;
			case 'updraft_reuse_minutes':
				return is_numeric( $value ) ? max( 0, min( 1440, (int) $value ) ) : self::DEFAULTS[ $key ];
			case 'updraft_backup_timeout_minutes':
				return is_numeric( $value ) ? max( 5, min( 240, (int) $value ) ) : self::DEFAULTS[ $key ];
		}
		return self::DEFAULTS[ $key ] ?? null;
	}

	/**
	 * 一行一個的清單（自建模組設定）：去空白、去重、最多 50 行；有 $pattern 時不符合的丟掉。
	 *
	 * @param string $raw     使用者輸入。
	 * @param string $pattern 每行要符合的正則（空字串＝只做純文字清理，限 100 字）。
	 * @param bool   $lower   轉小寫。
	 */
	public static function sanitize_lines( string $raw, string $pattern, bool $lower ): string {
		$out = [];
		foreach ( preg_split( '' === $pattern ? '/[\r\n]+/' : '/[\r\n,\s]+/', $raw ) ?: [] as $line ) {
			$line = sanitize_text_field( (string) $line );
			if ( $lower ) {
				$line = strtolower( $line );
			}
			if ( $lower && '' !== $pattern ) {
				$line = (string) preg_replace( '#[/:?].*$#', '', $line );
			}
			$line = '' === $pattern ? mb_substr( $line, 0, 100 ) : $line;
			if ( '' === $line || ( '' !== $pattern && ! preg_match( $pattern, $line ) ) ) {
				continue;
			}
			$out[ $line ] = true;
			if ( count( $out ) >= 50 ) {
				break;
			}
		}
		return implode( "\n", array_keys( $out ) );
	}

	/**
	 * 來源清單：只留 scheme://host[:port]，一行一個、去重。
	 *
	 * @param string $raw 使用者輸入。
	 */
	public static function sanitize_origins( string $raw ): string {
		$out = [];
		foreach ( preg_split( '/[\s,]+/', $raw ) ?: [] as $item ) {
			$item = trim( (string) $item );
			if ( '' === $item ) {
				continue;
			}
			$parts = wp_parse_url( $item );
			if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || ! in_array( strtolower( (string) $parts['scheme'] ), [ 'http', 'https' ], true ) ) {
				continue;
			}
			$origin = strtolower( $parts['scheme'] . '://' . $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
			$out[]  = $origin;
		}
		return implode( "\n", array_values( array_unique( $out ) ) );
	}

	/**
	 * 這個帳號能不能改 PROTECTED_KEYS。
	 * 多站：要超級管理員。單站：PROTECTED_CAPS 全部都要有；網站用 DISALLOW_UNFILTERED_HTML 關掉 unfiltered_html 時
	 * 沒有人有這個能力，就不要求這一項。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function can_change_protected( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( is_multisite() ) {
			return is_super_admin( $user_id );
		}
		foreach ( self::PROTECTED_CAPS as $cap ) {
			if ( 'unfiltered_html' === $cap && defined( 'DISALLOW_UNFILTERED_HTML' ) && DISALLOW_UNFILTERED_HTML ) {
				continue;
			}
			if ( ! user_can( $user_id, $cap ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * 設定頁送來的值要改到 PROTECTED_KEYS 時，檢查操作者的權限。值沒變（或沒送）一律放行。
	 *
	 * @param int                  $user_id   操作者。
	 * @param array<string, mixed> $submitted 送來的值（鍵＝設定鍵；沒送的鍵不要放進來）。
	 * @return true|\WP_Error
	 */
	public static function check_protected_change( int $user_id, array $submitted ) {
		$changed = [];
		foreach ( self::PROTECTED_KEYS as $key ) {
			if ( array_key_exists( $key, $submitted ) && self::sanitize( $key, $submitted[ $key ] ) !== self::get( $key ) ) {
				$changed[] = $key;
			}
		}
		if ( [] === $changed || self::can_change_protected( $user_id ) ) {
			return true;
		}
		return new \WP_Error(
			'ys_mcp_settings_protected',
			is_multisite()
				? __( '「允許的回呼主機」、「動態客戶端註冊」與「允許經 MCP 寫入原始 HTML」只有超級管理員能改；這次沒有儲存任何設定。', 'ys-mcp' )
				: sprintf( /* translators: %s: 能力清單 */ __( '「允許的回呼主機」、「動態客戶端註冊」與「允許經 MCP 寫入原始 HTML」只有具備完整管理員權限（%s）的帳號能改；這次沒有儲存任何設定。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), self::PROTECTED_CAPS ) )
		);
	}

	/** 清掉這個請求記住的設定（存檔之後、測試、解除安裝用）。 */
	public static function flush_cache(): void {
		self::$cache = null;
		\YangSheep\MCP\Fields\YSOpenFieldList::forget();
	}
}
