<?php
/**
 * 這次 MCP 請求的身分：哪個代理、綁哪個使用者、從哪個 IP 來、授權了哪些工具。
 *
 * 只在通過 YSAuthenticator 之後才有值；其他請求一律是空的。
 *
 * @package YangSheep\MCP\Auth
 */

namespace YangSheep\MCP\Auth;

use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Policy\YSAccessPolicy;

defined( 'ABSPATH' ) || exit;

final class YSRequestContext {

	/** @var array<string, mixed>|null 代理資料列。 */
	private static ?array $agent = null;

	private static string $ip = '';

	/** @var array<string, string>|null ability => mode。 */
	private static ?array $grants = null;

	/** @var array<string, string>|null 資料庫裡的授權（沒經過存取政策）。 */
	private static ?array $raw_grants = null;

	/** @var array<string, string>|null REST 路由授權（同一請求內快取）。 */
	private static ?array $route_grants = null;

	/**
	 * 設定身分（驗證通過時）。
	 *
	 * @param array<string, mixed> $agent 代理資料列。
	 * @param string               $ip    用戶端 IP。
	 */
	public static function set( array $agent, string $ip ): void {
		self::$agent        = $agent;
		self::$ip           = $ip;
		self::$grants       = null;
		self::$raw_grants   = null;
		self::$route_grants = null;
	}

	/** 清除（測試與 CLI 用）。 */
	public static function clear(): void {
		self::$agent        = null;
		self::$ip           = '';
		self::$grants       = null;
		self::$raw_grants   = null;
		self::$route_grants = null;
	}

	/** 是否已驗證。 */
	public static function authenticated(): bool {
		return null !== self::$agent;
	}

	/**
	 * 代理資料列。
	 *
	 * @return array<string, mixed>|null
	 */
	public static function agent(): ?array {
		return self::$agent;
	}

	public static function agent_id(): int {
		return null === self::$agent ? 0 : (int) self::$agent['id'];
	}

	public static function agent_name(): string {
		return null === self::$agent ? '' : (string) self::$agent['name'];
	}

	public static function user_id(): int {
		return null === self::$agent ? 0 : (int) self::$agent['user_id'];
	}

	public static function ip(): string {
		return self::$ip;
	}

	/**
	 * 這個代理「有效」的授權（同一請求內快取）：資料庫的授權再經存取政策過濾（0.2.0-beta.2，設計稿 §5）。
	 * 綁定帳號不被政策允許時是空的；超出權限上限的工具拿掉。被拿掉的原因用 raw_grants() 判斷。
	 *
	 * @return array<string, string>
	 */
	public static function grants(): array {
		if ( null === self::$agent ) {
			return [];
		}
		if ( null === self::$grants ) {
			self::$grants = YSAccessPolicy::filter_grants( (int) self::$agent['user_id'], self::raw_grants() );
		}
		return self::$grants;
	}

	/**
	 * 這個代理在資料庫裡的授權（沒經過存取政策；只給判斷拒絕原因用，不能拿來放行）。
	 *
	 * @return array<string, string>
	 */
	public static function raw_grants(): array {
		if ( null === self::$agent ) {
			return [];
		}
		if ( null === self::$raw_grants ) {
			self::$raw_grants = YSGrantRepository::for_agent( (int) self::$agent['id'] );
		}
		return self::$raw_grants;
	}

	/**
	 * 這個代理的 REST 路由授權：路由鍵 => mode（同一請求內快取）。
	 *
	 * @return array<string, string>
	 */
	public static function route_grants(): array {
		if ( null === self::$agent ) {
			return [];
		}
		if ( null === self::$route_grants ) {
			self::$route_grants = YSGrantRepository::routes_for_agent( (int) self::$agent['id'] );
		}
		return self::$route_grants;
	}
}
