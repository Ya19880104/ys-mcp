<?php
/**
 * core：網站概況、指引、清快取
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Guides\YSGuideRepository;
use YangSheep\MCP\I18n\YSI18n;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCachePurger;
use YangSheep\MCP\Tools\YSPackRegistry;

defined( 'ABSPATH' ) || exit;

final class YSSiteTools {

	/**
	 * 概況資料（工具與 site-overview 指引共用）。
	 *
	 * @return array{site: array<string, string>, theme: array<string, string>, packs: array<int, array<string, string>>, agent: array<string, string>, tools: array<int, array<string, string>>}
	 */
	public static function overview_data(): array {
		$theme  = wp_get_theme();
		$parent = $theme->parent();
		$user   = wp_get_current_user();

		$packs = [];
		foreach ( YSPackRegistry::active_packs() as $slug => $pack ) {
			$packs[] = [
				'slug'  => (string) $slug,
				'label' => YSI18n::label( $pack->label() ),
			];
		}

		$tools = [];
		foreach ( YSToolCatalog::exposed() as $entry ) {
			/** @var \WP_Ability $ability */
			$ability = $entry['ability'];
			$tools[] = [
				'name'       => YSAbilityPolicy::tool_name( $ability->get_name() ),
				'title'      => (string) $ability->get_label(),
				'risk'       => $entry['risk'],
				'risk_label' => YSAbilityPolicy::risk_label( (string) $entry['risk'] ),
				'mode'       => $entry['mode'],
			];
		}

		return [
			'site'  => [
				'name'      => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				'tagline'   => wp_specialchars_decode( (string) get_bloginfo( 'description' ), ENT_QUOTES ),
				'url'       => home_url( '/' ),
				'wordpress' => (string) get_bloginfo( 'version' ),
				'locale'    => (string) get_locale(),
				'timezone'  => (string) wp_timezone_string(),
			],
			'theme' => [
				'name'   => (string) $theme->get( 'Name' ),
				'parent' => $parent instanceof \WP_Theme ? (string) $parent->get( 'Name' ) : '',
			],
			'packs' => $packs,
			'agent' => [
				'name' => YSRequestContext::agent_name(),
				'user' => $user instanceof \WP_User && $user->exists() ? (string) $user->user_login : '',
			],
			'tools' => $tools,
		];
	}

	/**
	 * site-overview 工具。
	 *
	 * @param mixed $input 輸入（不使用）。
	 * @return array<string, mixed>
	 */
	public static function overview( $input = null ): array {
		unset( $input );
		$data           = self::overview_data();
		$data['guides'] = array_keys( YSGuideRepository::available() );
		return $data;
	}

	/**
	 * guide-get 工具。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, string>|\WP_Error
	 */
	public static function guide( $input = null ) {
		$name = is_array( $input ) && isset( $input['name'] ) && is_string( $input['name'] ) ? $input['name'] : '';
		$text = preg_match( '/^[a-z0-9-]{1,64}$/', $name ) ? YSGuideRepository::get( $name ) : null;
		if ( null === $text ) {
			return new \WP_Error(
				'ys_mcp_guide_not_found',
				'找不到這份指引。可用的指引：' . implode( '、', array_keys( YSGuideRepository::available() ) ) . '。'
			);
		}
		return [
			'name'    => $name,
			'content' => $text,
		];
	}

	/**
	 * cache-flush 工具：物件快取＋頁面快取全站清除。
	 *
	 * @param mixed $input 輸入（不使用）。
	 * @return array<string, mixed>
	 */
	public static function flush_cache( $input = null ): array {
		unset( $input );
		$object = wp_cache_flush();
		$purged = YSCachePurger::manual( 'site', [], [] )['caches']; // 使用者要求清的：網站關掉「自動清除」也照清（1.4.9）。
		return [
			'object_cache' => (bool) $object,
			'page_caches'  => $purged,
			'message'      => [] === $purged ? '已清除物件快取；沒有偵測到頁面快取外掛。' : '已清除物件快取與：' . implode( '、', $purged ) . '。',
		];
	}

	/**
	 * cache-purge 的核准前驗證：scope=page 要 url 或 post_id 其中一個（網址要是本站的、文章要已公開）；scope=site 不收 url、post_id。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_purge_cache( $input ) {
		$input   = is_array( $input ) ? $input : [];
		$scope   = (string) ( $input['scope'] ?? '' );
		$has_url = isset( $input['url'] ) && '' !== (string) $input['url'];
		$has_id  = isset( $input['post_id'] ) && (int) $input['post_id'] > 0;
		if ( 'site' === $scope ) {
			return $has_url || $has_id ? new \WP_Error( 'ys_mcp_invalid_input', 'scope=site 清整站，不用給 url 或 post_id；只清一頁請用 scope=page。' ) : true;
		}
		if ( 'page' !== $scope ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'scope 只能是 page 或 site。' );
		}
		if ( $has_url === $has_id ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'scope=page 要給 url 或 post_id 其中一個（不能兩個都給或都不給）。' );
		}
		if ( $has_url ) {
			$url = YSCachePurger::own_url( (string) $input['url'] );
			return is_wp_error( $url ) ? $url : true;
		}
		$post = get_post( (int) $input['post_id'] );
		if ( ! $post instanceof \WP_Post || ! is_post_publicly_viewable( $post ) ) {
			return new \WP_Error( 'ys_mcp_cache_post_not_public', '#' . (int) $input['post_id'] . ' 不存在或還沒公開（草稿、私密、排程或不公開的類型），沒有頁面快取要清。' );
		}
		return true;
	}

	/**
	 * cache-purge 工具：清一頁或整站的頁面快取，回傳每一層的結果。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function purge_cache( $input ) {
		$ok = self::can_purge_cache( $input );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$input = (array) $input;
		if ( 'site' === $input['scope'] ) {
			$report = YSCachePurger::manual( 'site', [], [] );
		} elseif ( isset( $input['url'] ) && '' !== (string) $input['url'] ) {
			$url    = (string) YSCachePurger::own_url( (string) $input['url'] );
			$id     = url_to_postid( $url );
			$report = YSCachePurger::manual( 'page', [ $url ], $id > 0 ? [ $id ] : [] );
		} else {
			$id     = (int) $input['post_id'];
			$report = YSCachePurger::manual( 'page', YSCachePurger::post_urls( $id ), [ $id ] );
		}

		$results = $report['results'];
		$errors  = array_values( array_filter( $results, static fn( array $r ): bool => 'error' === $r['status'] ) );
		if ( [] !== $results && count( $errors ) === count( $results ) ) {
			return new \WP_Error( 'ys_mcp_cache_purge_failed', '頁面快取沒有清掉：' . implode( '；', array_unique( array_map( static fn( array $r ): string => $r['layer'] . '：' . $r['message'], $errors ) ) ) );
		}
		$out = [
			'scope'   => $report['scope'],
			'urls'    => $report['urls'],
			'cleared' => $report['caches'],
			'results' => $results,
		];
		if ( [] === $results ) {
			$out['message'] = '沒有偵測到頁面快取外掛（YS CACHE、LiteSpeed Cache、WP Rocket、W3 Total Cache、WP Super Cache、SiteGround Optimizer、FlyingPress、Cache Enabler、WP Fastest Cache、Breeze、Nginx Helper），沒有清任何東西。';
			return $out;
		}
		if ( [] === $report['caches'] ) {
			$out['message'] = '沒有清任何東西：' . implode( '；', array_unique( array_map( static fn( array $r ): string => $r['layer'] . '：' . $r['message'], $results ) ) );
			return $out;
		}
		$out['message'] = 'site' === $report['scope']
			? '已清除整站的頁面快取：' . implode( '、', $report['caches'] ) . '。所有頁面會重新生成。'
			: '已清除 ' . count( $report['urls'] ) . ' 個網址的頁面快取：' . implode( '、', $report['caches'] ) . '。';
		if ( [] !== $errors ) {
			$layers         = array_values( array_unique( array_map( static fn( array $r ): string => $r['layer'], $errors ) ) );
			$out['message'] .= '有幾層沒有清掉：' . implode( '、', $layers ) . '（見 results）。';
			if ( 'page' === $report['scope'] && array_filter( $layers, static fn( string $l ): bool => 'YS CACHE' !== $l ) ) {
				$out['hint'] = '有的快取層只能整站清除；那一層也要清時用 scope=site（整站清除會讓所有頁面重新生成）。';
			}
		}
		return $out;
	}
}
