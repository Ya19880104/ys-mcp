<?php
/**
 * 系統設定：全站連線 → 單一代理（?tab=connections&agent=ID）
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp 見 YSAdminMenu::agent_detail_data()。
 */

use YangSheep\MCP\Admin\YSAdminMenu;

defined( 'ABSPATH' ) || exit;

YSAdminMenu::include_template( 'partials/agent-detail.php', $ys_mcp );
