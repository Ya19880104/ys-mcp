<?php
/**
 * 自建模組：動態指引 site-modules（這個站的模組手冊）（設計稿 §2.3）
 *
 * 每次讀都即時組：各模組的偵測原因、區塊（名稱、標題、動態、主要屬性、放哪裡、站上用幾次）、pattern、短代碼、CPT、REST、
 * Abilities、模組提供的說明（filter）。option、資料表、後台頁要綁定帳號有 manage_options 才列。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

defined( 'ABSPATH' ) || exit;

final class YSModuleGuide {

	/** 整份上限（字元）。 */
	private const MAX_CHARS = 60000;

	/** Markdown。 */
	public static function render(): string {
		$lines    = [ '# 這個站的模組（即時）', '' ];
		$profiles = YSModuleRegistry::profiles();
		if ( [] === $profiles ) {
			$lines[] = '這個站沒有偵測到自建模組。組頁請用核心區塊或頁面建構器工具包。';
			return implode( "\n", $lines );
		}
		$manage  = current_user_can( 'manage_options' );
		$lines[] = '以下是 YS MCP 自動找到的自建模組（不是寫死的清單）。先照「modules」指引的順序：讀這份 → module-block-example 看真實寫法 → 照範例組頁。';
		$lines[] = '';
		foreach ( $profiles as $slug => $profile ) {
			$lines[] = '## ' . $profile['name'] . '（`' . $slug . '`' . ( '' !== $profile['version'] ? ' v' . $profile['version'] : '' ) . '）';
			$lines[] = '';
			$reasons = array_map( static fn( $r ) => YSModuleDetector::REASON_LABELS[ $r ] ?? $r, (array) $profile['reasons'] );
			$lines[] = '- 偵測原因：' . implode( '、', $reasons );
			// 0.3.0-beta.1：註冊點註冊的模組。
			$registration = YSModuleRegistrations::is_active( (string) $slug ) ? YSModuleRegistrations::module( (string) $slug ) : null;
			if ( null !== $registration ) {
				$declared = [];
				foreach ( [
					'post_types'     => '開放的不公開類型',
					'content_models' => '內容模型',
					'abilities'      => '認領的工具',
				] as $key => $label ) {
					if ( [] !== (array) $registration[ $key ] ) {
						$declared[] = $label . ' `' . implode( '`、`', array_slice( array_keys( 'post_types' === $key ? array_flip( (array) $registration[ $key ] ) : (array) $registration[ $key ] ), 0, 20 ) ) . '`';
					}
				}
				$lines[] = '- 已註冊（ys_mcp_register，契約 ' . (int) $registration['contract'] . '）：option、資料表、工具只看模組宣告的' . ( [] !== $declared ? '；' . implode( '；', $declared ) : '' );
			}
			$lines[] = '- 識別字（option／資料表前綴）：' . ( [] !== $profile['prefixes'] ? '`' . implode( '`、`', $profile['prefixes'] ) . '`' : '（無）' );
			$extra   = YSModuleRegistry::extra( (string) $slug );
			if ( '' !== (string) ( $extra['summary'] ?? '' ) ) {
				$lines[] = '- 模組說明：' . str_replace( "\n", ' ', (string) $extra['summary'] );
			}
			$counts = YSModuleRegistry::block_usage_counts( (string) $slug );
			if ( [] !== $profile['blocks'] ) {
				$lines[] = '';
				$lines[] = '### 區塊（' . count( $profile['blocks'] ) . '）';
				$lines[] = '';
				foreach ( $profile['blocks'] as $name => $block ) {
					$attrs = array_slice( array_keys( (array) ( $block['attributes'] ?? [] ) ), 0, 10 );
					$where = [];
					if ( ! empty( $block['parent'] ) ) {
						$where[] = '只能放在 ' . implode( '／', (array) $block['parent'] );
					}
					if ( ! empty( $block['ancestor'] ) ) {
						$where[] = '要在 ' . implode( '／', (array) $block['ancestor'] ) . ' 裡';
					}
					$lines[] = '- `' . $name . '`：' . ( (string) ( $block['title'] ?? '' ) ) . ( ! empty( $block['dynamic'] ) ? '（動態）' : '（靜態，要內部 HTML）' )
						. '，站上用 ' . (int) ( $counts[ $name ] ?? 0 ) . ' 次'
						. ( [] !== $attrs ? '；屬性 ' . implode( '、', $attrs ) : '' )
						. ( [] !== $where ? '；' . implode( '，', $where ) : '' );
				}
			}
			foreach ( [
				'patterns'   => '版型（pattern）',
				'shortcodes' => '短代碼',
				'post_types' => '內容類型',
				'taxonomies' => '分類',
			] as $key => $label ) {
				if ( [] !== (array) $profile[ $key ] ) {
					$lines[] = '';
					$lines[] = '### ' . $label;
					$lines[] = '';
					$lines[] = '- `' . implode( '`、`', array_slice( array_keys( (array) $profile[ $key ] ), 0, 40 ) ) . '`';
				}
			}
			if ( [] !== $profile['abilities'] || [] !== $profile['rest_routes'] ) {
				$lines[] = '';
				$lines[] = '### 資料操作（模組自己提供的）';
				$lines[] = '';
				foreach ( $profile['abilities'] as $ability ) {
					$lines[] = '- 工具 `' . $ability['tool'] . '`：' . $ability['label'] . '（' . $ability['risk'] . ( '' !== $ability['granted'] ? '，已授權' : '，這個代理未授權' ) . '）';
				}
				foreach ( array_slice( $profile['rest_routes'], 0, 30 ) as $route ) {
					$lines[] = '- REST `' . $route['route'] . '`（' . implode( '、', array_map( static fn( $k, $v ) => $k . '=' . $v, array_keys( $route['access'] ), $route['access'] ) ) . '）';
				}
			} else {
				$lines[] = '';
				$lines[] = '- 這個模組沒有註冊 Abilities 或 REST 路由：它的資料只能讀（module-table-query），不能經 MCP 修改。';
			}
			foreach ( (array) ( $extra['operations'] ?? [] ) as $op ) {
				$lines[] = '- ' . ( $op['ability'] ?? $op['route'] ?? '' ) . '：' . ( $op['description'] ?? '' );
			}
			if ( $manage ) {
				$options = YSModuleRegistry::options_of( (string) $slug );
				$tables  = YSModuleRegistry::tables_of( (string) $slug );
				$pages   = YSModuleRegistry::admin_pages_of( (string) $slug );
				$lines[] = '';
				$lines[] = '### 設定、資料表、後台頁（管理員）';
				$lines[] = '';
				$lost    = YSModuleMemory::lost( (string) $slug ); // 1.7.0
				$none    = '' !== $lost ? '（不開放：這個模組的註冊沒有生效，' . $lost . '）' : '（無）';
				$lines[] = '- option（' . count( $options ) . '）：' . ( [] !== $options ? '`' . implode( '`、`', array_slice( array_keys( $options ), 0, 30 ) ) . '`' : $none );
				$lines[] = '- 資料表（' . count( $tables ) . '）：' . ( [] !== $tables ? '`' . implode( '`、`', $tables ) . '`' : $none );
				$lines[] = '- 後台頁（' . ( 'snapshot' === $pages['source'] ? '後台快照' : '原始碼掃描' ) . '）：' . ( [] !== $pages['pages'] ? implode( '、', array_map( static fn( $p ) => (string) ( $p['title'] ?? $p['slug'] ?? '' ), array_slice( $pages['pages'], 0, 20 ) ) ) : '（無）' );
			}
			if ( '' !== (string) ( $extra['docs'] ?? '' ) ) {
				$lines[] = '';
				$lines[] = '### 模組提供的說明';
				$lines[] = '';
				$lines[] = (string) $extra['docs'];
			}
			$lines[] = '';
		}
		if ( ! $manage ) {
			$lines[] = '（綁定帳號沒有 manage_options：設定、資料表、後台頁不列。）';
		}
		$text = implode( "\n", $lines );
		return mb_strlen( $text ) > self::MAX_CHARS ? mb_substr( $text, 0, self::MAX_CHARS ) . "\n\n（內容太長已截斷；用 module-profile 看單一模組。）" : $text;
	}
}
