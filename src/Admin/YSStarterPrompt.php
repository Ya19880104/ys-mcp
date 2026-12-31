<?php
/**
 * 開工提示詞（1.7.2）：使用者連上 AI 後貼給它的第一段話（templates/partials/starter-prompt.php 顯示）。
 *
 * @package YangSheep\MCP\Admin
 */

namespace YangSheep\MCP\Admin;

defined( 'ABSPATH' ) || exit;

final class YSStarterPrompt {

	/** 提示詞全文（純文字，輸出時要 escape）。 */
	public static function text(): string {
		$site = trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		$text = implode(
			"\n",
			[
				'' === $site
					? __( '請使用這個網站的 YS MCP，開始前先做好準備：', 'ys-mcp' )
					/* translators: %s: 網站名稱 */
					: sprintf( __( '請使用「%s」的 YS MCP，開始前先做好準備：', 'ys-mcp' ), $site ),
				__( '1. 讀「site-overview」指引，了解這個網站和你可以用的工具。', 'ys-mcp' ),
				__( '2. 列出網站提供的 SKILLS，把跟內容、網頁和這次工作有關的全部讀完。你的環境可以安裝 SKILLS 的話，也請一併安裝；內容以網站上的最新版為準。', 'ys-mcp' ),
				'',
				__( '接下來請依照這些 SKILLS，協助我製作內容與網頁：', 'ys-mcp' ),
				__( '- 優先使用網站現有的區塊、樣式和元件，讓新頁面跟原本的風格一致。', 'ys-mcp' ),
				__( '- 新內容先存成草稿，給我預覽連結。', 'ys-mcp' ),
				__( '- 發佈、刪除，或會影響整個網站的修改，先問過我再做。', 'ys-mcp' ),
				'',
				__( '準備好之後，簡單告訴我你讀了哪些 SKILLS、可以幫我做什麼，再問我想先做哪一件。', 'ys-mcp' ),
			]
		);
		/**
		 * 後台「連上 AI 後，先貼這段話」的內容。
		 *
		 * @param string $text 提示詞（純文字）。
		 */
		return (string) apply_filters( 'ys_mcp_starter_prompt', $text );
	}
}
