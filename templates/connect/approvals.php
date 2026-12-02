<?php
/**
 * 連線 AI 助理：我的核准單（共用系統設定的核准佇列模板，ctx＝connect）
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp 見 YSAdminMenu::approvals_data( 自己 )。
 */

use YangSheep\MCP\Admin\YSAdminMenu;

defined( 'ABSPATH' ) || exit;

YSAdminMenu::include_template( 'admin/approvals.php', $ys_mcp );
