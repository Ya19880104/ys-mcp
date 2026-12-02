<?php
/**
 * core：網站概況、指引、清快取
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Guides\YSGuideRepository;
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
				'label' => $pack->label(),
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
				'risk_label' => YSAbilityPolicy::RISK_LABELS[ $entry['risk'] ] ?? $entry['risk'],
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
		$purged = YSCachePurger::purge( [], true );
		return [
			'object_cache' => (bool) $object,
			'page_caches'  => $purged,
			'message'      => [] === $purged ? '已清除物件快取；沒有偵測到頁面快取外掛。' : '已清除物件快取與：' . implode( '、', $purged ) . '。',
		];
	}
}
