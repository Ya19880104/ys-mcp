<?php
/**
 * SKILLS：工具回應附 related_skills（0.3.0-beta.1）
 *
 * 只在這幾個工具成功時附：module-block-example、core 的 blocks-get、block-update、block-insert、GreenShift 與 Blocksy 的唯讀工具。
 * 條件：這個代理有 skill-get 的授權；有沒被蓋掉的 skill 的 applies_to.packs 含這個工具包，或 applies_to.blocks 對得上用到的區塊。
 * 只附名稱（最多 10 個），全文由 AI 自己用 skill-get 讀。只讀索引快取、不走資料夾；出任何錯都原樣回傳結果。
 *
 * @package YangSheep\MCP\Tools\Skills
 */

namespace YangSheep\MCP\Tools\Skills;

use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Tools\GreenShift\YSGsBlockText;

defined( 'ABSPATH' ) || exit;

final class YSSkillHints {

	/** 工具 => 工具包。 */
	public const TOOLS = [
		'ys-mcp/module-block-example'        => 'module',
		'ys-mcp/blocks-get'                  => 'core',
		'ys-mcp/block-update'                => 'core',
		'ys-mcp/block-insert'                => 'core',
		'ys-mcp/greenshift-site-info'        => 'greenshift',
		'ys-mcp/greenshift-classes-list'     => 'greenshift',
		'ys-mcp/greenshift-class-get'        => 'greenshift',
		'ys-mcp/greenshift-palette-get'      => 'greenshift',
		'ys-mcp/greenshift-page-read'        => 'greenshift',
		'ys-mcp/greenshift-markup-validate'  => 'greenshift',
		'ys-mcp/greenshift-local-css-audit'  => 'greenshift',
		'ys-mcp/blocksy-settings-get'        => 'blocksy',
		'ys-mcp/blocksy-post-options-get'    => 'blocksy',
	];

	/** 最多看幾個區塊名。 */
	private const MAX_BLOCKS = 100;

	/**
	 * 附 related_skills（YSToolCaller 在稽核之後、遮蔽之前呼叫）。
	 *
	 * @param string $ability ability 名稱。
	 * @param mixed  $input   工具輸入。
	 * @param mixed  $result  工具結果。
	 * @return mixed
	 */
	public static function attach( string $ability, $input, $result ) {
		if ( ! isset( self::TOOLS[ $ability ] ) || ! is_array( $result ) || [] === $result || array_is_list( $result ) || isset( $result['related_skills'] ) ) {
			return $result;
		}
		try {
			if ( ! isset( YSRequestContext::grants()[ YSSkillTools::GET_ABILITY ] ) ) {
				return $result;
			}
			$names = YSSkillRepository::related(
				YSSkillRepository::index( false ),
				self::TOOLS[ $ability ],
				self::blocks_of( $ability, is_array( $input ) ? $input : [], $result )
			);
			if ( [] !== $names ) {
				$result['related_skills'] = $names;
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return $result;
	}

	/**
	 * 這次用到的區塊名。
	 *
	 * @param string               $ability ability 名稱。
	 * @param array<string, mixed> $input   輸入。
	 * @param array<string, mixed> $result  結果。
	 * @return string[]
	 */
	public static function blocks_of( string $ability, array $input, array $result ): array {
		$names = [];
		if ( 'ys-mcp/module-block-example' === $ability && isset( $input['name'] ) && is_string( $input['name'] ) ) {
			$names[ $input['name'] ] = true;
		}
		if ( isset( $input['markup'] ) && is_string( $input['markup'] ) ) {
			foreach ( self::names_in_markup( $input['markup'] ) as $name ) {
				$names[ $name ] = true;
			}
		}
		if ( 'ys-mcp/blocks-get' === $ability ) {
			self::names_in_tree( (array) ( $result['blocks'] ?? [] ), $names, 0 );
		}
		if ( 'ys-mcp/block-update' === $ability && ! isset( $input['markup'] ) && isset( $input['post_id'], $input['path'] ) ) {
			// 沒給 markup：用路徑找被改的那個區塊（更新後的內容，路徑不變）。
			$post = get_post( (int) $input['post_id'] );
			$tree = $post instanceof \WP_Post ? YSGsBlockText::tokenize( (string) $post->post_content ) : [];
			$node = is_array( $tree ) ? YSGsBlockText::find( $tree, '', (string) $input['path'] ) : null;
			if ( null !== $node ) {
				$names[ (string) $node['name'] ] = true;
			}
		}
		return array_slice( array_map( 'strval', array_keys( $names ) ), 0, self::MAX_BLOCKS );
	}

	/**
	 * 區塊標記裡的區塊名（core 區塊補 core/）。
	 *
	 * @param string $markup 區塊標記。
	 * @return string[]
	 */
	public static function names_in_markup( string $markup ): array {
		if ( ! preg_match_all( '#<!--\s+wp:([a-z][a-z0-9_-]*/)?([a-z][a-z0-9_-]*)#', $markup, $m, PREG_SET_ORDER ) ) {
			return [];
		}
		$out = [];
		foreach ( $m as $hit ) {
			$out[ ( '' !== $hit[1] ? $hit[1] : 'core/' ) . $hit[2] ] = true;
			if ( count( $out ) >= self::MAX_BLOCKS ) {
				break;
			}
		}
		return array_keys( $out );
	}

	/**
	 * blocks-get 結果的區塊樹裡的區塊名。
	 *
	 * @param array<int, mixed>   $nodes 節點。
	 * @param array<string, bool> $names 區塊名（累加）。
	 * @param int                 $level 深度。
	 */
	private static function names_in_tree( array $nodes, array &$names, int $level ): void {
		if ( $level > 30 ) {
			return;
		}
		foreach ( $nodes as $node ) {
			if ( count( $names ) >= self::MAX_BLOCKS ) {
				return;
			}
			if ( ! is_array( $node ) ) {
				continue;
			}
			if ( isset( $node['name'] ) && is_string( $node['name'] ) && '' !== $node['name'] ) {
				$names[ false === strpos( $node['name'], '/' ) ? 'core/' . $node['name'] : $node['name'] ] = true;
			}
			self::names_in_tree( (array) ( $node['children'] ?? [] ), $names, $level + 1 );
		}
	}
}
