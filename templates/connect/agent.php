<?php
/**
 * 連線 AI 助理：我的連線 → 單一連線（?tab=connections&agent=ID，只限自己的）
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp 見 YSAdminMenu::agent_detail_data()（ctx＝connect）。
 */

use YangSheep\MCP\Admin\YSAdminMenu;

defined( 'ABSPATH' ) || exit;

YSAdminMenu::include_template( 'partials/agent-detail.php', $ys_mcp );
