<?php
/**
 * 單一入口模式（1.2.0，MCP 系統設定，預設關）
 *
 * 開啟後擋掉 YS MCP 以外、能讓 AI 直接執行 ability 的 REST 端點，AI 只能經 YS MCP（逐工具授權、核准、稽核）用這些能力：
 * - 其他 MCP 伺服器：路徑有一段剛好是 mcp（Elementor 的 /elementor/mcp、MCP Adapter 的 /mcp/<伺服器>）；YS MCP 自己的 /ys-mcp/… 除外。
 * - MCP 代理：mcp-proxy、mcp-media-upload（Elementor 編輯器裡的瀏覽器 AI 用的端點）。
 * - WordPress Abilities API 的執行端點 /wp-abilities/v1/abilities/<名稱>/run（清單與說明端點不擋）。
 * 不靠關掉 Elementor 的 MCP 開關：那會讓 ability 根本不註冊，YS MCP 也拿不到。YS MCP 在 PHP 裡直接執行 ability，不經這些端點。
 * Elementor 的 MCP 設定開關（/elementor-mcp-composer/…/mcp-settings，後台管理員用）不擋。
 * 用兩個 hook：rest_pre_dispatch 看請求路徑（還沒跑任何權限回呼前），rest_dispatch_request 看實際分派到的路由樣板（編碼、大小寫、
 * 多餘斜線繞過不了）。開關關著時路徑先做字串判斷，不符合的請求不讀設定。
 * 不擋 WP-CLI 的 STDIO 傳輸（要主機命令列權限）。
 *
 * @package YangSheep\MCP\Server
 */

namespace YangSheep\MCP\Server;

use YangSheep\MCP\Database\YSSettings;

defined( 'ABSPATH' ) || exit;

final class YSSingleEntry {

	/** 設定鍵。 */
	public const SETTING = 'single_entry';

	/** 錯誤代碼。 */
	public const ERROR_CODE = 'ys_mcp_single_entry';

	/** 不擋的命名空間（YS MCP 自己）。 */
	private const OWN_PREFIX = '/ys-mcp';

	/** MCP 代理的路徑段（任何命名空間底下）。 */
	private const PROXY_SEGMENTS = [ 'mcp-proxy', 'mcp-media-upload' ];

	/**
	 * 這條路由（請求路徑或註冊的樣板）在單一入口模式下要不要擋（純函式）。
	 *
	 * @param string $route 路徑或路由樣板。
	 */
	public static function blocked_route( string $route ): bool {
		$path = strtolower( '/' . trim( (string) preg_replace( '#/+#', '/', $route ), '/' ) );
		if ( self::OWN_PREFIX === $path || 0 === strpos( $path, self::OWN_PREFIX . '/' ) ) {
			return false;
		}
		// Abilities API：只擋執行（…/run），清單與單一 ability 的說明不擋。
		if ( 0 === strpos( $path, '/wp-abilities/' ) ) {
			return 1 === preg_match( '#/run$#', $path );
		}
		foreach ( explode( '/', $path ) as $segment ) {
			if ( 'mcp' === $segment || in_array( $segment, self::PROXY_SEGMENTS, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 開關是否開著。
	 */
	public static function enabled(): bool {
		return 1 === (int) YSSettings::get( self::SETTING );
	}

	/**
	 * rest_pre_dispatch：用請求路徑擋（權限回呼還沒跑）。
	 *
	 * @param mixed            $result  前面 filter 的結果。
	 * @param \WP_REST_Server  $server  伺服器。
	 * @param \WP_REST_Request $request 請求。
	 * @return mixed
	 */
	public static function pre_dispatch( $result, $server, $request ) {
		unset( $server );
		if ( null !== $result || ! $request instanceof \WP_REST_Request ) {
			return $result;
		}
		return self::deny_if_blocked( (string) $request->get_route(), $result );
	}

	/**
	 * rest_dispatch_request：用實際分派到的路由樣板再擋一次（請求路徑換了編碼或大小寫也逃不掉）。
	 *
	 * @param mixed            $result  前面 filter 的結果（null＝照常呼叫回呼）。
	 * @param \WP_REST_Request $request 請求。
	 * @param string           $route   分派到的路由樣板。
	 * @param array            $handler 處理器。
	 * @return mixed
	 */
	public static function dispatch_request( $result, $request, $route, $handler ) {
		unset( $request, $handler );
		if ( null !== $result ) {
			return $result;
		}
		return self::deny_if_blocked( (string) $route, $result );
	}

	/**
	 * 路由要擋而且開關開著就回 403，否則原樣回傳。
	 *
	 * @param string $route  路徑或樣板。
	 * @param mixed  $result 原本的結果。
	 * @return mixed
	 */
	private static function deny_if_blocked( string $route, $result ) {
		if ( ! self::blocked_route( $route ) || ! self::enabled() ) {
			return $result;
		}
		return new \WP_Error(
			self::ERROR_CODE,
			'這個網站開了 YS MCP 的單一入口模式：AI 只能經 YS MCP 使用網站的能力，這個端點（其他 MCP 伺服器、MCP 代理或 Abilities API 的執行端點）已停用。請改用 YS MCP 的連線；網站管理員可以在「YS 工具箱 → MCP 系統設定」關掉單一入口模式。',
			[ 'status' => 403 ]
		);
	}
}
