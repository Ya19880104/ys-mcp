<?php
/**
 * 連線 AI 助理：我的使用紀錄（共用系統設定的稽核紀錄模板，ctx＝connect）
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp 見 YSAdminMenu::audit_data( 自己 )。
 */

use YangSheep\MCP\Admin\YSAdminMenu;

defined( 'ABSPATH' ) || exit;

YSAdminMenu::include_template( 'admin/audit.php', $ys_mcp );
