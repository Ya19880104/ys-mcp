<?php
/**
 * 自建模組註冊點：傳給 ys_mcp_register 回呼的物件（0.3.0-beta.1 模組註冊）
 *
 *     add_action( 'ys_mcp_register', function ( $registrar ) {
 *         $registrar->module( 'my-module', [ 'contract' => 1, 'name' => '我的模組', … ] );
 *     } );
 *
 * module() 用呼叫位置的檔案判斷是誰在註冊（YSModuleOwnership::owner_of_file），代稱要等於那個外掛（資料夾）、
 * mu-plugin 或子主題（theme-<stylesheet>）的代稱，不信任自報。完整的鍵與規則見 docs/module-contract.md。
 * 只在 YS MCP 收集註冊的那一刻有效（YSModuleRegistrations::collect()）；把物件存起來之後再呼叫會被拒收。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

defined( 'ABSPATH' ) || exit;

final class YSModuleRegistrar {

	/** @var \Closure 收件口（YSModuleRegistrations 給的）。 */
	private \Closure $sink;

	/**
	 * 建構。
	 *
	 * @param \Closure $sink 收件口：fn( string $file, int $line, string $slug, array $args ): bool。
	 */
	public function __construct( \Closure $sink ) {
		$this->sink = $sink;
	}

	/**
	 * 註冊一個模組。
	 *
	 * @param string               $slug 模組代稱（外掛資料夾名、mu-plugin 檔名或子資料夾名、子主題是 theme-<stylesheet>）。
	 * @param array<string, mixed> $args 宣告（contract 必填，其他見 docs/module-contract.md）。
	 * @return bool 有沒有收下（收下不代表每一項宣告都採用；被拒收的項目與原因在後台「模組註冊」分頁）。
	 */
	public function module( string $slug, array $args = [] ): bool {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- 只取呼叫位置的檔名判斷是誰在註冊，不輸出。
		$frame = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 1 )[0] ?? [];
		return (bool) ( $this->sink )( (string) ( $frame['file'] ?? '' ), (int) ( $frame['line'] ?? 0 ), $slug, $args );
	}

	/** 註冊點的契約版本（模組可以用來判斷 YS MCP 支援到哪一版）。 */
	public function contract(): int {
		return YSModuleRegistrations::CONTRACT;
	}
}
