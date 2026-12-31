<?php
/**
 * 倒出工具註冊時的文字，產生 languages/src/tools.json（1.8.0）。只讀，不寫任何資料。
 *
 * 用法（在裝齊外掛的網站）：
 *   wp eval-file <外掛目錄>/tests/dump-tool-strings.php > 新的.json          這個網站的，加上原本 tools.json 裡的（各站外掛不同，聯集才齊）
 *   wp eval-file <外掛目錄>/tests/dump-tool-strings.php fresh > 新的.json    只有這個網站的（清掉不用的舊字串時，在各站各倒一份再合併）
 * 之後放回 languages/src/tools.json，執行 python bin/i18n.py todo tools en 補譯文，再 build。
 *
 * 內容：原文 => 用在哪裡（label、cat、packlabel、guide＝名稱，三語；desc、packdesc、risk＝說明，三語；schema＝參數說明與只給 AI 的附註，中英）。
 * 沒有依賴的工具包也倒（abilities() 不看外掛在不在）；丟例外的包列在標準錯誤輸出。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Guides\YSGuideRepository;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPackRegistry;

$ys_mcp_out = [];
$ys_mcp_add = static function ( $text, string $kind ) use ( &$ys_mcp_out ): void {
	if ( is_string( $text ) && 1 === preg_match( '/[\x{3000}-\x{303f}\x{3400}-\x{9fff}\x{ff00}-\x{ffef}]/u', $text ) ) {
		$ys_mcp_out[ $text ][ $kind ] = true;
	}
};
$ys_mcp_walk = static function ( $schema ) use ( &$ys_mcp_walk, $ys_mcp_add ): void {
	foreach ( is_array( $schema ) ? $schema : [] as $key => $value ) {
		if ( 'description' === $key || 'title' === $key ) {
			$ys_mcp_add( $value, 'schema' );
		}
		$ys_mcp_walk( $value );
	}
};

foreach ( YSPackRegistry::packs() as $ys_mcp_slug => $ys_mcp_pack ) {
	try {
		$ys_mcp_add( $ys_mcp_pack->label(), 'packlabel' );
		$ys_mcp_add( $ys_mcp_pack->description(), 'packdesc' );
		foreach ( $ys_mcp_pack->categories() as $ys_mcp_text ) {
			$ys_mcp_add( $ys_mcp_text, 'cat' );
		}
		foreach ( $ys_mcp_pack->guide_meta() as $ys_mcp_meta ) {
			foreach ( (array) $ys_mcp_meta as $ys_mcp_text ) {
				$ys_mcp_add( $ys_mcp_text, 'guide' );
			}
		}
		foreach ( $ys_mcp_pack->abilities() as $ys_mcp_def ) {
			$ys_mcp_add( $ys_mcp_def['label'], 'label' );
			$ys_mcp_add( $ys_mcp_def['description'], 'desc' );
			$ys_mcp_add( isset( $ys_mcp_def['risk_reason'] ) ? trim( (string) $ys_mcp_def['risk_reason'] ) : '', 'risk' );
			$ys_mcp_walk( $ys_mcp_def['input_schema'] ?? [] );
		}
	} catch ( \Throwable $e ) {
		fwrite( STDERR, '工具包 ' . $ys_mcp_slug . ' 倒不出來：' . $e->getMessage() . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	}
}
// 內建指引的標題與說明。
foreach ( ( new ReflectionClass( YSGuideRepository::class ) )->getConstant( 'BUILTIN' ) as $ys_mcp_meta ) {
	foreach ( $ys_mcp_meta as $ys_mcp_text ) {
		$ys_mcp_add( $ys_mcp_text, 'guide' );
	}
}
// 代入網站自己的值之前的格式。
foreach ( [ \YangSheep\MCP\Tools\Multilingual\YSMultilingualPack::TARGET_TEXT, \YangSheep\MCP\Tools\Multilingual\YSMultilingualPack::NO_TARGET_TEXT ] as $ys_mcp_text ) {
	$ys_mcp_add( $ys_mcp_text, 'schema' );
}
// 接在工具說明後面、只給 AI 的附註（常數，YSAbilityPolicy::known_*_note()、risk_override_note() 查譯文）。
foreach ( array_merge( YSAbilityPolicy::KNOWN_APPROVAL_NOTES, YSAbilityPolicy::KNOWN_RISK_NOTES, array_column( YSAbilityPolicy::RISK_OVERRIDES, 'why' ), [ YSAbilityPolicy::ELEMENTOR_SITE_PART_NOTE ] ) as $ys_mcp_text ) {
	$ys_mcp_add( $ys_mcp_text, 'schema' );
}

if ( ! in_array( 'fresh', $args ?? [], true ) ) {
	$ys_mcp_old = json_decode( (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'languages/src/tools.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 本外掛自己的檔案
	foreach ( is_array( $ys_mcp_old ) ? $ys_mcp_old : [] as $ys_mcp_text => $ys_mcp_kinds ) {
		foreach ( (array) $ys_mcp_kinds as $ys_mcp_kind ) {
			$ys_mcp_out[ $ys_mcp_text ][ $ys_mcp_kind ] = true;
		}
	}
}

ksort( $ys_mcp_out, SORT_STRING );
$ys_mcp_lines = [];
foreach ( $ys_mcp_out as $ys_mcp_text => $ys_mcp_kinds ) {
	ksort( $ys_mcp_kinds );
	$ys_mcp_lines[] = wp_json_encode( (string) $ys_mcp_text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . ": [\n\"" . implode( "\",\n\"", array_keys( $ys_mcp_kinds ) ) . "\"\n]";
}
echo "{\n" . implode( ",\n", $ys_mcp_lines ) . "\n}\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 命令列輸出的 JSON
