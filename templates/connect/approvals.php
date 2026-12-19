<?php
/**
 * 連線 AI 助理：我的核准單（共用 templates/admin/approvals.php，ctx＝connect；能在主控台核准的人沒有這一頁）
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp 見 YSAdminMenu::approvals_data( 自己 )。
 */

use YangSheep\MCP\Admin\YSAdminMenu;

defined( 'ABSPATH' ) || exit;

YSAdminMenu::include_template( 'admin/approvals.php', $ys_mcp );
