<?php
/**
 * 這次要改什麼：檢查輸入、比對現值、組要送的內容、試算
 *
 * 開核准單之前、產生核准單時、真的送出之前都跑這一份，每次都用當下讀到的設定，所以讀取之後被改過就不會寫。
 *
 * @package YangSheep\MCP\Tools\YSCache
 */

namespace YangSheep\MCP\Tools\YSCache;

defined( 'ABSPATH' ) || exit;

final class YSCachePlan {

	/** CDN 一格的名稱：providers.cdn[第幾層-識別碼].格子。 */
	private const LAYER_NAME = '/^(providers\.cdn\[\d+-[0-9a-f]+\]\.)\w+$/D';

	/**
	 * 做計畫。
	 *
	 * @param array<string, mixed>|\WP_Error $site  YSCacheEnv::site()；讀不到設定時是 WP_Error，原樣回，不能往下做。
	 * @param array<string, mixed>           $input 工具的輸入（changes、expected）。
	 * @return array{changes: array<string, mixed>, fields: array<string, array<string, mixed>>, site: array<string, mixed>, payload: array<string, mixed>, also: array<string, array<string, mixed>>}|\WP_Error also＝YS CACHE 每次儲存都會自己換掉的格子
	 */
	public static function make( $site, array $input ) {
		if ( is_wp_error( $site ) ) {
			return $site;
		}
		$changes  = $input['changes'] ?? null;
		$expected = $input['expected'] ?? null;
		if ( ! is_array( $changes ) || [] === $changes ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'changes 要放要改的格子：{ 名稱: 新的值 }。名稱照 yscache-settings-get 回傳的 name。' );
		}
		if ( null !== $site['locked'] ) {
			return new \WP_Error( 'ys_mcp_yscache_update_needed', $site['locked'] );
		}
		$fields = YSCacheFields::all( $site );
		$clean  = [];
		foreach ( $changes as $name => $value ) {
			$one = self::one( (string) $name, $value, is_array( $expected ) ? $expected : [], $fields );
			if ( is_wp_error( $one ) ) {
				return $one;
			}
			if ( ! YSCacheInput::same( $fields[ $name ], $one, $fields[ $name ]['value'] ) ) {
				$clean[ (string) $name ] = $one;
			}
		}
		if ( [] === $clean ) {
			return new \WP_Error( 'ys_mcp_yscache_nothing_to_change', '這幾格現在就是這個值，沒有要改的。' );
		}
		$problem = YSCacheChecks::refusal( $site, $clean, $fields );
		$payload = YSCacheGroups::payload( $site, $clean );
		$after   = null === $problem ? YSCacheGroups::trial( $site['settings'], $payload ) : null;
		$also    = [];
		if ( null !== $after ) {
			$after   = YSCacheFields::all( [ 'settings' => $after ] + $site );
			$idle    = YSCacheGroups::trial( $site['settings'], YSCacheGroups::unchanged( $site, $payload ) ) ?? $site['settings'];
			$idle    = YSCacheFields::all( [ 'settings' => $idle ] + $site );
			$also    = YSCacheChecks::every_save( $fields, $after, $idle ) + YSCacheFields::leftover( $site );
			$problem = YSCacheChecks::trial_problem( $fields, $after, $idle, $clean );
		}
		return $problem ?? [
			'changes' => $clean,
			'fields'  => $fields,
			'site'    => $site,
			'payload' => $payload,
			'also'    => $also,
		];
	}

	/**
	 * 檢查一格，回整理好的值。
	 *
	 * @param string                              $name     名稱。
	 * @param mixed                               $value    新的值。
	 * @param array<string, mixed>                $expected 讀到的現值。
	 * @param array<string, array<string, mixed>> $fields   現在的每一格。
	 * @return mixed|\WP_Error
	 */
	private static function one( string $name, $value, array $expected, array $fields ) {
		$m = $fields[ $name ] ?? null;
		if ( null === $m || isset( $m['why'] ) ) {
			return self::not_open( $name, $m, $fields );
		}
		if ( YSCacheInput::is_masked( $value ) || YSCacheInput::is_masked( $expected[ $name ] ?? null ) ) {
			return new \WP_Error( 'ys_mcp_yscache_masked_value', "「{$m['label']}」（{$name}）的值裡有遮蔽的字樣（•••• 或 ****），不是真的內容，不能存回去。什麼都沒有改；請給完整的內容。" );
		}
		if ( ! array_key_exists( $name, $expected ) ) {
			return new \WP_Error( 'ys_mcp_yscache_expected_missing', "expected 少了「{$m['label']}」（{$name}）。請把 yscache-settings-get 讀到的 value 原樣放進 expected。" );
		}
		if ( ! YSCacheInput::same( $m, $expected[ $name ], $m['value'] ) ) {
			return new \WP_Error( 'ys_mcp_yscache_changed', "「{$m['label']}」（{$name}）在你讀取之後被改過了，現在是：" . YSCacheCard::text( $m, $m['value'] ) . '。什麼都沒有改；請重讀 yscache-settings-get，跟使用者確認後再送。' );
		}
		[ $clean, $why ] = YSCacheInput::clean( $m, $value );
		return '' === $why ? $clean : YSCacheChecks::bad_value( $m, $why );
	}

	/**
	 * 這一格不能改的說明。
	 *
	 * @param string                              $name   名稱。
	 * @param array<string, mixed>|null           $m      這一格（網站上沒有時是 null）。
	 * @param array<string, array<string, mixed>> $fields 現在的每一格。
	 */
	private static function not_open( string $name, ?array $m, array $fields ): \WP_Error {
		$closed = YSCacheCatalog::CLOSED[ YSCacheCatalog::key( $name ) ] ?? null;
		if ( null !== $m || null !== $closed ) {
			[ $tab, $why ] = $closed ?? [ $m['tab'], $m['why'] ];
			$label = null === $m ? "「{$name}」" : "「{$m['label']}」（{$name}）";
			return new \WP_Error( 'ys_mcp_yscache_field_not_allowed', "{$label}不能經 MCP 改：{$why}後台的位置：" . YSCacheEnv::page_url( $tab ) );
		}
		if ( 1 === preg_match( self::LAYER_NAME, $name, $hit ) ) {
			$here = array_filter( array_keys( $fields ), static fn( $one ): bool => 0 === strpos( (string) $one, $hit[1] ) );
			if ( [] === $here ) {
				return new \WP_Error( 'ys_mcp_yscache_layer_changed', "CDN 層在你讀取之後變了（順序、供應商、網域或編號），找不到「{$name}」。什麼都沒有改；請重讀 yscache-settings-get。" );
			}
		}
		return new \WP_Error( 'ys_mcp_yscache_unknown_field', "這個網站的 YS CACHE 沒有「{$name}」這一格。名稱要照 yscache-settings-get 回傳的 name。" );
	}
}
