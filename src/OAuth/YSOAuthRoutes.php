<?php
/**
 * OAuth 的 REST 路由（ys-mcp/v1/oauth/…）
 *
 * - POST register：動態註冊（RFC 7591）
 * - POST token：權杖端點
 * - GET authorize：轉到真正的授權端點（admin-post.php，要用登入 cookie）
 * - GET protected-resource、authorization-server：探索文件的 REST 備援（主機沒把 /.well-known/ 交給 WordPress 時）
 *
 * 這些路由本身公開（permission_callback 一律放行），安全檢查都在各端點裡做。
 *
 * @package YangSheep\MCP\OAuth
 */

namespace YangSheep\MCP\OAuth;

defined( 'ABSPATH' ) || exit;

final class YSOAuthRoutes {

	/** rest_api_init。 */
	public static function register(): void {
		$routes = [
			'/oauth/register'              => [ 'POST', [ YSRegistrationEndpoint::class, 'handle' ] ],
			'/oauth/token'                 => [ 'POST', [ YSTokenEndpoint::class, 'handle' ] ],
			'/oauth/authorize'             => [ 'GET', [ YSAuthorizeEndpoint::class, 'rest_redirect' ] ],
			'/oauth/protected-resource'    => [ 'GET', [ YSDiscovery::class, 'rest_protected_resource' ] ],
			'/oauth/authorization-server'  => [ 'GET', [ YSDiscovery::class, 'rest_authorization_server' ] ],
		];
		foreach ( $routes as $route => [ $methods, $callback ] ) {
			register_rest_route(
				YS_MCP_REST_NAMESPACE,
				$route,
				[
					'methods'             => $methods,
					'callback'            => $callback,
					'permission_callback' => '__return_true',
				]
			);
		}
	}
}
