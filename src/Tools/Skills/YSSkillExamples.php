<?php
/**
 * SKILLS：.json 區塊範例給 module-block-example 用（0.3.0-beta.1）
 *
 * 站上沒有這個區塊（＋版型）的實例時，module-block-example 先給 skills 的 .json 範例（source=skill），再給模組 profile 的範例。
 * 站上已有實例時，和 profile 範例一樣只補站上沒用過的版型。
 * 不是自建模組的區塊（例如產品型外掛的區塊）有 skill 範例時，module-block-example 也只回 skill 範例（不掃站上實例）。
 *
 * @package YangSheep\MCP\Tools\Skills
 */

namespace YangSheep\MCP\Tools\Skills;

use YangSheep\MCP\Tools\Modules\YSModuleTools;

defined( 'ABSPATH' ) || exit;

final class YSSkillExamples {

	/**
	 * 挑範例（和 YSModuleTools::profile_examples 同一套規則）。
	 * $kind 有給時只回有這個版型的範例；$site_kinds 不是 null（站上已有實例）時只回站上沒用過的版型。
	 * 範例的版型：markup 裡這個區塊的版型屬性值（沒寫用 block.json 預設），加上範例自己寫的 kind。
	 *
	 * @param array<int, array<string, mixed>> $examples   索引的範例。
	 * @param string                           $block      區塊名。
	 * @param string                           $kind_attr  版型屬性（可空）。
	 * @param string                           $kind       要找的版型值（可空）。
	 * @param \WP_Block_Type|null              $type       區塊定義（拿預設值用；可空）。
	 * @param string[]|null                    $site_kinds 站上已有的版型值；null＝站上沒有符合的實例。
	 * @param int                              $limit      最多幾個。
	 * @return array<int, array<string, mixed>>
	 */
	public static function select( array $examples, string $block, string $kind_attr, string $kind, ?\WP_Block_Type $type, ?array $site_kinds, int $limit ): array {
		if ( '' === $block || ( null !== $site_kinds && '' !== $kind ) ) {
			return []; // 站上已有這個版型的實例，用站上的。
		}
		$out = [];
		foreach ( $examples as $example ) {
			if ( ! is_array( $example ) || $block !== ( $example['block'] ?? '' ) ) {
				continue;
			}
			$markup = (string) ( $example['markup'] ?? '' );
			$kinds  = [];
			$found  = false;
			$walk   = static function ( array $blocks, int $level ) use ( &$walk, &$kinds, &$found, $block, $kind_attr, $type ): void {
				foreach ( $blocks as $item ) {
					if ( ! is_array( $item ) || $level > 30 ) {
						continue;
					}
					if ( ( $item['blockName'] ?? '' ) === $block ) {
						$found = true;
						if ( '' !== $kind_attr ) {
							$value = $item['attrs'][ $kind_attr ] ?? ( null !== $type ? ( ( (array) $type->attributes )[ $kind_attr ]['default'] ?? '' ) : '' );
							$value = is_scalar( $value ) ? mb_substr( (string) $value, 0, 60 ) : '';
							$kinds[ '' === $value ? '(未設)' : $value ] = true;
						}
					}
					$walk( (array) ( $item['innerBlocks'] ?? [] ), $level + 1 );
				}
			};
			$walk( parse_blocks( $markup ), 0 );
			if ( ! $found ) {
				continue;
			}
			if ( '' !== (string) ( $example['kind'] ?? '' ) ) {
				// 範例自己寫了 kind：取代「(未設)」（markup 沒寫版型屬性時以範例的說法為準）。
				unset( $kinds['(未設)'] );
				$kinds[ (string) $example['kind'] ] = true;
			}
			$kinds = array_map( 'strval', array_keys( $kinds ) ); // 數字樣式的版型值當鍵會變整數，轉回字串。
			if ( '' !== $kind && ! in_array( $kind, $kinds, true ) ) {
				continue;
			}
			if ( '' === $kind && null !== $site_kinds ) {
				// 站上已有實例：只補站上沒用過的版型（沒有版型屬性就不補，站上的實例已經夠用）。
				if ( '' === $kind_attr || [] === array_diff( $kinds, $site_kinds ) ) {
					continue;
				}
			}
			$out[] = array_filter(
				[
					'source'          => 'skill',
					'path'            => (string) ( $example['source'] ?? '' ),
					'layer'           => (string) ( $example['layer'] ?? '' ),
					'title'           => (string) ( $example['title'] ?? '' ),
					'description'     => (string) ( $example['description'] ?? '' ),
					'kinds'           => '' !== $kind_attr || [] !== $kinds ? $kinds : null,
					'missing_on_site' => '' !== $kind_attr && null !== $site_kinds ? array_values( array_diff( $kinds, $site_kinds ) ) : null,
					'markup'          => $markup,
				],
				static fn( $v ) => null !== $v && '' !== $v
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * module-block-example 用：目前網站的 skill 範例（比對檔案指紋；出錯回空陣列，不影響原本的輸出）。
	 *
	 * @param string              $name       區塊名。
	 * @param string              $kind_attr  版型屬性。
	 * @param string              $kind       版型值。
	 * @param \WP_Block_Type|null $type       區塊定義。
	 * @param string[]|null       $site_kinds 站上已有的版型值；null＝站上沒有符合的實例。
	 * @param int                 $limit      最多幾個。
	 * @return array<int, array<string, mixed>>
	 */
	public static function for_block( string $name, string $kind_attr, string $kind, ?\WP_Block_Type $type, ?array $site_kinds, int $limit ): array {
		try {
			return self::select( (array) ( YSSkillRepository::index( true )['examples'] ?? [] ), $name, $kind_attr, $kind, $type, $site_kinds, $limit );
		} catch ( \Throwable $e ) {
			unset( $e );
			return [];
		}
	}

	/**
	 * 不是自建模組的區塊：有 skill 範例就回只含 skill 範例的結果，沒有回 null（照原本回「找不到」）。
	 *
	 * @param string               $name  區塊名。
	 * @param array<string, mixed> $input module-block-example 的輸入。
	 * @return array<string, mixed>|null
	 */
	public static function non_module( string $name, array $input ): ?array {
		$type = '' !== $name ? \WP_Block_Type_Registry::get_instance()->get_registered( $name ) : null;
		if ( ! $type instanceof \WP_Block_Type ) {
			return null;
		}
		$kind_attr = isset( $input['kind_attribute'] ) && is_string( $input['kind_attribute'] ) ? trim( $input['kind_attribute'] ) : '';
		if ( '' !== $kind_attr && ! isset( ( (array) $type->attributes )[ $kind_attr ] ) ) {
			return null;
		}
		if ( '' === $kind_attr ) {
			$kind_attr = YSModuleTools::default_kind_attribute( (array) $type->attributes );
		}
		$kind     = isset( $input['kind'] ) && is_scalar( $input['kind'] ) ? trim( (string) $input['kind'] ) : '';
		$limit    = max( 1, min( 5, (int) ( $input['limit'] ?? 3 ) ) );
		$examples = self::for_block( $name, $kind_attr, $kind, $type, null, $limit );
		if ( [] === $examples ) {
			return null;
		}
		return array_filter(
			[
				'name'           => $name,
				'kind_attribute' => '' !== $kind_attr ? $kind_attr : null,
				'kind'           => '' !== $kind ? $kind : null,
				'skill_examples' => $examples,
				'note'           => '這個區塊不是本站自建模組的區塊，不掃站上的實例；skill_examples（source=skill）是站方或外掛在 ys-mcp-skills/ 放的 .json 範例，照它的結構組、換內容。相關說明用 skills-list（block=' . $name . '）查。',
			],
			static fn( $v ) => null !== $v
		);
	}
}
