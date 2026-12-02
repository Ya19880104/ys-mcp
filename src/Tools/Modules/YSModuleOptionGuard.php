<?php
/**
 * 自建模組設定的寫入判斷
 *
 * module-option-patch 可以改「被偵測為自建模組、而且 option 屬於該模組」的 ys_* 設定（核心 option-update 照舊封鎖 ys_*）。
 * 以下一律封鎖：
 * - 模組本身是產品型外掛：YS CART 與其 add-on、YS MENU、YS MCP、YS 翻譯外掛、ys-admin-cache 等（YSModuleDetector::PRODUCTS）、
 *   內嵌 YS Plugin Hub Client、Update URI 指向自家網域、在 Hub 已知清單的外掛；就算設定的模組白名單蓋過了偵測排除，設定仍不放行
 *   （REST 寫入與資料表查詢用同一個 is_product_module 判斷）。
 * - option 在 YSOptionGuard 的模組模式下仍封鎖（核心、金流物流、ys_mcp_、ys_hub_、ys_ec_、ys_cart_、ys_admin_menu_…）。
 * - option 名稱也屬於任何已安裝（含停用）的產品型外掛的識別字（代稱、Text Domain、主檔常數前綴，例 YS CART 多溫層的 YS_MT → ys_mt_）：
 *   歸屬不明確就不放行。
 * 這裡只判斷能不能寫；核准、遮蔽、遮蔽值不准寫回、型別與 schema 檢查仍在 YSModuleOptionTools／YSModuleOptionPatch。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

use YangSheep\MCP\Security\YSOptionGuard;

defined( 'ABSPATH' ) || exit;

final class YSModuleOptionGuard {

	/** 主檔只讀前面這麼多位元組找常數前綴。 */
	private const HEAD_BYTES = 65536;

	/** 識別字太短或太廣就不算（避免把所有 ys_ 都算成產品的）。 */
	private const GENERIC = [ 'ys', 'wp', 'wc', 'yangsheep', 'plugin', 'admin' ];

	/** @var array<string, string[]>|null 本次請求的產品型識別字快取（外掛代稱 => 識別字）。 */
	private static ?array $tokens = null;

	/** @var string[]|null 本次請求的產品型識別字（合併）快取。 */
	private static ?array $flat = null;

	/**
	 * 判斷（純函式）：回封鎖原因，空字串＝可以寫。
	 *
	 * @param string   $option         option 名稱。
	 * @param bool     $product_module 模組本身是不是產品型外掛。
	 * @param string[] $product_tokens 已安裝產品型外掛的識別字。
	 */
	public static function classify( string $option, bool $product_module, array $product_tokens ): string {
		if ( $product_module ) {
			return '產品型外掛（YS CART 與其 add-on、YS MENU、YS MCP、內嵌 Hub Client 的外掛）的設定一律不能用 MCP 修改，請到該外掛的後台頁或專用工具包處理';
		}
		if ( YSOptionGuard::is_write_blocked( $option, true ) ) {
			return 'YS MCP 保護清單（核心、金流物流、YS MCP／Hub／YS CART／YS MENU 等設定）';
		}
		if ( YSModuleSource::owns_name( $option, $product_tokens ) > 0 ) {
			return '名稱也符合產品型外掛（YS CART add-on、YS MENU 等）的設定前綴，歸屬不明確，不能用 MCP 修改';
		}
		return '';
	}

	/**
	 * 某模組的某個 option 能不能寫：回封鎖原因，空字串＝可以寫。
	 *
	 * @param string $option option 名稱。
	 * @param string $slug   模組代稱。
	 */
	public static function blocked_reason( string $option, string $slug ): string {
		return self::classify( $option, self::is_product_module( $slug ), self::product_tokens() );
	}

	/**
	 * 模組是不是產品型外掛（內建清單、Hub 已知清單、偵測時標成產品或因產品／Hub Client／Update URI／本外掛被排除、
	 * 或資料夾裡有 Hub Client）。白名單蓋過排除時 product 標記仍在：設定、REST 寫入（YSModuleRegistry::owns_rest_namespace）、
	 * 資料表查詢（YSModuleTableTools）都用這個判斷，三處一致。
	 *
	 * @param string $slug 模組代稱。
	 */
	public static function is_product_module( string $slug ): bool {
		$slug = strtolower( $slug );
		if ( 'ys-mcp' === $slug || YSModuleDetector::is_product( $slug ) || in_array( $slug, YSModuleDetector::hub_known_slugs(), true ) ) {
			return true;
		}
		$info = YSModuleDetector::candidates()[ $slug ] ?? null;
		if ( is_array( $info ) ) {
			if ( '' !== (string) ( $info['product'] ?? '' ) || in_array( (string) ( $info['excluded'] ?? '' ), array_merge( [ 'self' ], YSModuleDetector::PRODUCT_CODES ), true ) ) {
				return true;
			}
			$dir = (string) ( $info['dir'] ?? '' );
			if ( '' !== $dir && is_dir( $dir . '/' . YSModuleDetector::HUB_CLIENT_DIR ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 已安裝（含停用）的產品型外掛的識別字：代稱、Text Domain、主檔的常數與類別前綴（YSModuleSource::tokens），
	 * 再加上不經停用字過濾的代稱與 Text Domain（ys_mcp、ys_admin_menu 這類）。
	 *
	 * @return string[]
	 */
	public static function product_tokens(): array {
		if ( null !== self::$flat ) {
			return self::$flat;
		}
		$out = [];
		foreach ( self::product_tokens_by_plugin() as $tokens ) {
			foreach ( $tokens as $token ) {
				$out[ $token ] = true;
			}
		}
		$out = array_keys( $out );
		sort( $out );
		self::$flat = $out;
		return $out;
	}

	/**
	 * 同 product_tokens()，但依外掛分開（外掛代稱 => 識別字）。註冊點核對前綴時要排除模組自己（0.3.0-beta.1）。
	 *
	 * @return array<string, string[]>
	 */
	public static function product_tokens_by_plugin(): array {
		if ( null !== self::$tokens ) {
			return self::$tokens;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$out       = [];
		$hub_known = YSModuleDetector::hub_known_slugs();
		foreach ( (array) get_plugins() as $basename => $data ) {
			$basename = (string) $basename;
			if ( false !== strpos( $basename, '..' ) ) {
				continue;
			}
			$parts = explode( '/', $basename );
			$slug  = strtolower( 1 === count( $parts ) ? (string) preg_replace( '/\.php$/', '', $parts[0] ) : $parts[0] );
			$dir   = 1 === count( $parts ) ? '' : WP_PLUGIN_DIR . '/' . $parts[0];
			$hub   = '' !== $dir && is_dir( $dir . '/' . YSModuleDetector::HUB_CLIENT_DIR );
			// 跟 YSModuleDetector::classify 同一套產品規則：內建清單、內嵌 Hub Client、Update URI 指向自家網域、Hub 已知清單。
			$uri = (string) ( is_array( $data ) ? ( $data['UpdateURI'] ?? '' ) : '' );
			if ( 'ys-mcp' !== $slug && ! $hub && ! YSModuleDetector::is_product( $slug ) && ! YSModuleDetector::host_is_own( $uri, YSModuleDetector::OWN_HOSTS ) && ! in_array( $slug, $hub_known, true ) ) {
				continue;
			}
			$domain = (string) ( is_array( $data ) ? ( $data['TextDomain'] ?? '' ) : '' );
			$name   = (string) ( is_array( $data ) ? ( $data['Name'] ?? '' ) : '' );
			$head   = '';
			$file   = WP_PLUGIN_DIR . '/' . $basename;
			if ( is_file( $file ) && is_readable( $file ) ) {
				$head = (string) file_get_contents( $file, false, null, 0, self::HEAD_BYTES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 讀本機外掛主檔開頭
			}
			$found = YSModuleSource::tokens(
				[
					'slug'                  => $slug,
					'text_domain'           => $domain,
					'name'                  => $name,
					// 封鎖用：常數前綴全收（YS_MT_VERSION → ys_mt），不套認領用的代稱比對。
					'all_constant_prefixes' => true,
				],
				$head
			);
			foreach ( [ $slug, $domain ] as $raw ) {
				$found[] = YSModuleSource::normalize( (string) $raw );
			}
			foreach ( $found as $token ) {
				$token = (string) $token;
				if ( strlen( $token ) >= 3 && ! in_array( $token, self::GENERIC, true ) && preg_match( '/^[a-z][a-z0-9_]*$/', $token ) ) {
					$out[ $slug ][ $token ] = true;
				}
			}
		}
		foreach ( $out as $slug => $tokens ) {
			$tokens = array_keys( $tokens );
			sort( $tokens );
			$out[ $slug ] = $tokens;
		}
		ksort( $out );
		self::$tokens = $out;
		return $out;
	}

	/** 清同一請求內的快取。 */
	public static function reset(): void {
		self::$tokens = null;
		self::$flat   = null;
	}
}
