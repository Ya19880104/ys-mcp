<?php
/**
 * YS MCP 0.4.0-beta.5 自我測試：MCP 主控台選單位置、主控台效能（批次與先分頁）、總覽統計卡、後台樣式回到中央。
 * 1.4.2 起主控台一律放側欄頂層（站主在工具箱裡找不到核准單），第 1、5 段的預期跟著改；新行為（待核准數）見 selftest-142.php。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-040b5.php --user=<管理員>
 * 涵蓋（編號＝測項分組）：
 * 1 選單：工具箱在不在、管理員或被指定檢視級的編輯，主控台都在頂層（位置 2.2）、不在任何子選單；沒被指定的編輯沒有；
 *   最後用 WordPress 自己的 wp-admin/menu.php 跑一次檢視級編輯的完整選單流程（真的 Hub client 工具箱＋整理器、YS MCP 三個選單）：
 *   側欄有頂層主控台、user_can_access_admin_page() 放行、工具箱底下沒有主控台、沒有系統設定。
 * 2 效能：全部連線、帳號兩個分頁的輸出跟 0.4.0-beta.4 的算法（本檔內的參照實作）逐筆相同（各種篩選、排序、分頁）；
 *   全部連線的查詢數不隨連線數增加（不再逐連線查授權與 OAuth 連線數）。
 * 3 總覽統計卡：一排四張；標題不是連結；每張後方一個箭頭連結（中央按鈕元件 ysca-btn--ghost ysca-btn--icon-sm、aria-label 寫要去哪）；
 *   六個數字都還在（啟用中、被拒寫在卡片第二行）。
 * 4 樣式：ys-mcp-admin.css 不再自己加粗（600／700）、不用 --wp-admin-theme-color 與寫死的 #3858e9；內附中央樣式跟 YS Admin Menu 內附的一樣（有裝才比）。
 * 5 文字：README、主控台類別說明、主控台存取說明不再寫「YS 工具箱 → MCP 主控台」；麵包屑是「YS MCP」。
 * V 版本與文件。
 * 自建資料一律 ysmcp03-b5t- 前綴（帳號、連線、OAuth 權杖列）；console_access 設定先備份原始列、結束逐列還原；結束時讀回沒有殘留。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。紅的那輪（還沒修）新行為不存在時記 FAIL，不中斷整個檔。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSConnectPage;
use YangSheep\MCP\Admin\YSConsolePage;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\OAuth\YSTokenRepository;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Policy\YSConsoleAccess;
use YangSheep\MCP\Policy\YSToolScope;

// eval-file 在函式範圍執行：選單相關的全域變數要宣告（第 1 段最後跑 wp-admin/menu.php）。
global $wpdb, $menu, $submenu, $admin_page_hooks, $_registered_pages, $_parent_pages, $_wp_menu_nopriv, $_wp_submenu_nopriv,
	$_wp_real_parent_file, $menu_order, $default_menu_order, $self, $parent_file, $submenu_file, $plugin_page, $pagenow, $typenow,
	$taxnow, $_wp_last_object_menu, $_wp_last_utility_menu, $wp_locale, $hook_suffix, $page_hook, $title, $compat, $awaiting_mod,
	$ptype, $ptype_obj, $ptype_file, $ptype_for_id, $ptype_menu_id, $ptype_menu_position, $menu_icon, $edit_tags_file, $tax,
	$count_users, $change_theme, $appearance_cap, $customize_url, $submenu_file_compat, $update_title, $total_update_count;

require_once ABSPATH . 'wp-admin/includes/admin.php';

$b5_fail  = 0;
$b5_pass  = 0;
$b5_skip  = 0;
$b5_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$b5_fail, &$b5_pass ): void {
	if ( $ok ) {
		++$b5_pass;
		echo "PASS  {$label}\n";
	} else {
		++$b5_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 1500 ) . ')' : '' ) . "\n";
	}
};
$b5_try     = static function ( string $label, callable $fn ) use ( $b5_check ): void {
	try {
		$r = $fn();
		$b5_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$b5_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$b5_skipped = static function ( string $label, string $why ) use ( &$b5_skip ): void {
	++$b5_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$b5_json    = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$b5_read    = static fn( string $rel ): string => is_readable( YS_MCP_PLUGIN_DIR . $rel ) ? (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

$b5_admin = get_current_user_id();
if ( ! user_can( $b5_admin, 'manage_options' ) ) {
	echo "FAIL  要用管理員跑（--user）\n";
	exit( 1 );
}

$b5_settings = YSTableMaker::table( 'settings' );
$b5_tokens_t = YSTableMaker::table( 'tokens' );
$b5_backup   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$b5_settings} WHERE setting_key = %s", 'console_access' ), ARRAY_A ); // phpcs:ignore WordPress.DB
$b5_users    = [];
$b5_agents   = [];
$b5_menu_bak = [ $menu, $submenu, $admin_page_hooks, $_registered_pages, $_parent_pages ];

$b5_mkuser = static function ( string $login, string $role ) use ( &$b5_users ): int {
	$existing = get_user_by( 'login', $login );
	if ( $existing ) {
		wp_delete_user( (int) $existing->ID );
	}
	$id = wp_insert_user(
		[
			'user_login'   => $login,
			'user_pass'    => wp_generate_password( 32, true, true ),
			'user_email'   => $login . '@example.invalid',
			'display_name' => 'B5T ' . $login,
			'role'         => $role,
		]
	);
	if ( is_wp_error( $id ) ) {
		throw new \RuntimeException( '建立測試帳號 ' . $login . '：' . $id->get_error_message() );
	}
	$b5_users[] = (int) $id;
	return (int) $id;
};
$b5_reset_menu = static function (): void {
	$GLOBALS['menu']               = [];
	$GLOBALS['submenu']            = [];
	$GLOBALS['admin_page_hooks']   = [];
	$GLOBALS['_registered_pages']  = [];
	$GLOBALS['_parent_pages']      = [];
	$GLOBALS['_wp_menu_nopriv']    = [];
	$GLOBALS['_wp_submenu_nopriv'] = [];
};
$b5_sub_slugs = static fn( string $parent ): array => array_values( array_map( static fn( $i ) => (string) ( $i[2] ?? '' ), (array) ( $GLOBALS['submenu'][ $parent ] ?? [] ) ) );
$b5_top_slugs = static fn(): array => array_values( array_map( static fn( $i ) => (string) ( $i[2] ?? '' ), (array) $GLOBALS['menu'] ) );
// 模擬 Hub client 的工具箱（第 1 段直接呼叫用；完整流程那項用真的 Hub client）。
$b5_fake_toolbox = static function (): void {
	add_menu_page( '電商工具箱', '電商工具箱', 'manage_options', 'ys-toolbox', '__return_null', 'dashicons-store', 56 );
	add_submenu_page( 'ys-toolbox', 'YS 外掛市集', '外掛市集', 'manage_options', 'ys-toolbox', '__return_null' );
	add_submenu_page( 'ys-toolbox', 'ysmcp03 其他外掛', 'ysmcp03 其他外掛', 'manage_options', 'ysmcp03-b5t-other', '__return_null' );
};

try {
	$b5_owner1 = $b5_mkuser( 'ysmcp03-b5t-own1', 'administrator' );
	$b5_owner2 = $b5_mkuser( 'ysmcp03-b5t-own2', 'administrator' );
	$b5_viewer = $b5_mkuser( 'ysmcp03-b5t-viewer', 'editor' );
	$b5_none   = $b5_mkuser( 'ysmcp03-b5t-none', 'editor' );
	YSConsoleAccess::save(
		[
			YSConsoleAccess::VIEW   => [
				'roles' => [],
				'users' => [ $b5_viewer ],
			],
			YSConsoleAccess::MANAGE => [
				'roles' => [],
				'users' => [],
			],
		]
	);

	/* ───────────── 1 選單 ───────────── */
	$b5_try(
		'[1] 工具箱在：管理員看到的主控台也在頂層（位置 2.2），工具箱底下沒有主控台；hook 名稱讓樣式照樣載入',
		static function () use ( $b5_reset_menu, $b5_fake_toolbox, $b5_sub_slugs, $b5_top_slugs, $b5_admin, $b5_json ) {
			wp_set_current_user( $b5_admin );
			$b5_reset_menu();
			$b5_fake_toolbox();
			YSAdminMenu::register_menu();
			YSConsolePage::register_menu();
			$pos = null;
			foreach ( (array) $GLOBALS['menu'] as $p => $item ) {
				if ( YSConsolePage::PAGE_SLUG === ( $item[2] ?? '' ) ) {
					$pos = (string) $p;
				}
			}
			$subs = $b5_sub_slugs( 'ys-toolbox' );
			$hook = get_plugin_page_hookname( YSConsolePage::PAGE_SLUG, '' );
			$ok   = (string) YSConsolePage::POSITION === $pos && in_array( 'ys-mcp', $subs, true ) && ! in_array( YSConsolePage::PAGE_SLUG, $subs, true ) && false !== strpos( $hook, '_page_' . YSConsolePage::PAGE_SLUG );
			return $ok ? true : $b5_json( [ 'subs' => $subs, 'top' => $b5_top_slugs(), 'pos' => $pos, 'hook' => $hook ] );
		}
	);
	$b5_try(
		'[1] 工具箱不在：主控台退回頂層（位置 2.2），不是任何子選單',
		static function () use ( $b5_reset_menu, $b5_top_slugs, $b5_admin, $b5_json ) {
			wp_set_current_user( $b5_admin );
			$b5_reset_menu();
			YSAdminMenu::register_menu();
			YSConsolePage::register_menu();
			$pos = null;
			foreach ( (array) $GLOBALS['menu'] as $p => $item ) {
				if ( YSConsolePage::PAGE_SLUG === ( $item[2] ?? '' ) ) {
					$pos = (string) $p;
				}
			}
			$in_sub = false;
			foreach ( (array) $GLOBALS['submenu'] as $items ) {
				foreach ( (array) $items as $item ) {
					$in_sub = $in_sub || YSConsolePage::PAGE_SLUG === ( $item[2] ?? '' );
				}
			}
			return (string) YSConsolePage::POSITION === $pos && ! $in_sub ? true : $b5_json( [ 'top' => $b5_top_slugs(), 'pos' => $pos, 'in_sub' => $in_sub ] );
		}
	);
	$b5_try(
		'[1] 工具箱在：被指定檢視級的編輯開不了工具箱首頁，主控台放頂層（權限 ys_mcp_console_view、不在工具箱底下）；沒被指定的編輯沒有主控台',
		static function () use ( $b5_reset_menu, $b5_fake_toolbox, $b5_sub_slugs, $b5_viewer, $b5_none, $b5_json ) {
			$got = [];
			foreach ( [ 'viewer' => $b5_viewer, 'none' => $b5_none ] as $k => $uid ) {
				wp_set_current_user( $uid );
				$b5_reset_menu();
				$b5_fake_toolbox();
				YSAdminMenu::register_menu();
				YSConsolePage::register_menu();
				$top = '';
				foreach ( (array) $GLOBALS['menu'] as $pos => $item ) {
					if ( YSConsolePage::PAGE_SLUG === ( $item[2] ?? '' ) ) {
						$top = (string) $item[1] . '@' . $pos;
					}
				}
				$got[ $k ] = [ $top, in_array( YSConsolePage::PAGE_SLUG, $b5_sub_slugs( 'ys-toolbox' ), true ) ];
			}
			return [ YSConsoleAccess::CAP_VIEW . '@' . YSConsolePage::POSITION, false ] === $got['viewer'] && [ '', false ] === $got['none'] ? true : $b5_json( $got );
		}
	);

	/* ───────────── 2 效能：跟 beta.4 算法逐筆相同、查詢數固定 ───────────── */
	// 測試資料：8 個連線（兩個擁有者），狀態、到期、最後使用、IP、授權（含已不在的工具）、OAuth 權杖都不一樣。
	$b5_known = array_keys( YSConsolePage::known_tools() );
	sort( $b5_known );
	$b5_now = time();
	for ( $i = 1; $i <= 8; $i++ ) {
		$r = YSAgentRepository::create(
			[
				'name'         => sprintf( 'ysmcp03-b5t-a%02d', $i ),
				'description'  => 0 === $i % 3 ? 'ysmcp03 說明 needle' : '',
				'user_id'      => 1 === $i % 2 ? $b5_owner1 : $b5_owner2,
				'ip_allowlist' => 0 === $i % 4 ? "192.0.2.10\n198.51.100.0/24" : '',
			],
			$b5_admin
		);
		if ( is_wp_error( $r ) ) {
			throw new \RuntimeException( '建立測試連線：' . $r->get_error_message() );
		}
		$aid         = (int) $r[0];
		$b5_agents[] = $aid;
		$grants      = [];
		foreach ( array_slice( $b5_known, $i * 3, 4 + $i * 5 ) as $k => $ability ) {
			$grants[ $ability ] = 0 === ( $k + $i ) % 2 ? 'auto' : 'approval';
		}
		YSGrantRepository::replace( $aid, $grants, YSGrantRepository::SET_BY_ADMIN );
		if ( 0 === $i % 2 ) {
			// 已不在的工具：直接寫一列（走 replace() 會查 ability 而觸發 WordPress 的 _doing_it_wrong 通知）。
			$wpdb->insert( // phpcs:ignore WordPress.DB
				YSTableMaker::table( 'grants' ),
				[
					'agent_id'      => $aid,
					'resource_type' => YSGrantRepository::TYPE_ABILITY,
					'ability'       => 'ysmcp03-b5t/gone-tool',
					'mode'          => 'approval',
					'set_by'        => YSGrantRepository::SET_BY_ADMIN,
					'created_at'    => gmdate( 'Y-m-d H:i:s' ),
					'updated_at'    => gmdate( 'Y-m-d H:i:s' ),
				]
			);
		}
		$fields = [];
		if ( 1 === $i ) {
			$fields['expires_at'] = gmdate( 'Y-m-d H:i:s', $b5_now + 2 * DAY_IN_SECONDS );
		} elseif ( 2 === $i ) {
			$fields['expires_at'] = gmdate( 'Y-m-d H:i:s', $b5_now - DAY_IN_SECONDS );
		} elseif ( 5 === $i ) {
			$fields['expires_at'] = gmdate( 'Y-m-d H:i:s', $b5_now + 30 * DAY_IN_SECONDS );
		}
		if ( 0 === $i % 2 || 3 === $i ) {
			$fields['last_used_at'] = gmdate( 'Y-m-d H:i:s', $b5_now - $i * 600 );
			$fields['last_used_ip'] = '192.0.2.' . $i;
		}
		if ( $fields ) {
			$wpdb->update( YSTableMaker::table( 'agents' ), $fields, [ 'id' => $aid ] ); // phpcs:ignore WordPress.DB
		}
		if ( 6 === $i ) {
			YSAgentRepository::set_status( $aid, YSAgentRepository::STATUS_DISABLED, $b5_admin );
		} elseif ( 7 === $i ) {
			YSAgentRepository::revoke( $aid );
		}
	}
	// OAuth 權杖列：a01 兩條有效的鏈＋一條過期；a03 一條有效＋一條撤銷。
	$b5_tok = static function ( int $agent, int $user, string $status, int $refresh_offset ) use ( $wpdb, $b5_tokens_t ): void {
		$wpdb->insert( // phpcs:ignore WordPress.DB
			$b5_tokens_t,
			[
				'family_id'          => substr( md5( 'ysmcp03-b5t' . wp_rand() . microtime() ), 0, 32 ),
				'parent_id'          => 0,
				'client_id'          => 'ysmcp03-b5t-client',
				'agent_id'           => $agent,
				'user_id'            => $user,
				'access_hash'        => hash( 'sha256', 'a' . wp_rand() . microtime() ),
				'access_expires_at'  => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
				'refresh_hash'       => hash( 'sha256', 'r' . wp_rand() . microtime() ),
				'refresh_expires_at' => gmdate( 'Y-m-d H:i:s', time() + $refresh_offset ),
				'status'             => $status,
				'created_at'         => gmdate( 'Y-m-d H:i:s' ),
			]
		);
	};
	$b5_tok( $b5_agents[0], $b5_owner1, YSTokenRepository::STATUS_ACTIVE, 30 * DAY_IN_SECONDS );
	$b5_tok( $b5_agents[0], $b5_owner1, YSTokenRepository::STATUS_ACTIVE, 10 * DAY_IN_SECONDS );
	$b5_tok( $b5_agents[0], $b5_owner1, YSTokenRepository::STATUS_ACTIVE, -DAY_IN_SECONDS );
	$b5_tok( $b5_agents[2], $b5_owner1, YSTokenRepository::STATUS_ACTIVE, 5 * DAY_IN_SECONDS );
	$b5_tok( $b5_agents[2], $b5_owner1, YSTokenRepository::STATUS_REVOKED, 5 * DAY_IN_SECONDS );

	// 0.4.0-beta.4 的算法（參照實作，照抄當時的 connections_data／accounts_data／state／owner_choices）。
	$b5_state = static function ( array $agent ): array {
		$status = (string) $agent['status'];
		if ( YSAgentRepository::STATUS_ACTIVE !== $status ) {
			return [ $status, false ];
		}
		$exp = empty( $agent['expires_at'] ) ? 0 : (int) strtotime( $agent['expires_at'] . ' UTC' );
		if ( $exp > 0 && $exp <= time() ) {
			return [ 'expired', false ];
		}
		return [ 'active', $exp > 0 && $exp <= time() + YSConsolePage::EXPIRING_DAYS * DAY_IN_SECONDS ];
	};
	$b5_owner_choices = static function ( array $agents ): array {
		$out = [];
		foreach ( $agents as $agent ) {
			$uid = (int) $agent['user_id'];
			if ( $uid > 0 && ! isset( $out[ $uid ] ) ) {
				$out[ $uid ] = YSAdminMenu::user_label( $uid );
			}
		}
		asort( $out, SORT_STRING );
		return $out;
	};
	$b5_ref_connections = static function ( array $query ) use ( $b5_state, $b5_owner_choices ): array {
		$str     = static fn( string $k ): string => isset( $query[ $k ] ) && is_string( $query[ $k ] ) ? sanitize_text_field( $query[ $k ] ) : '';
		$filters = [
			'status'  => $str( 'status' ),
			'user_id' => isset( $query['user_id'] ) && is_scalar( $query['user_id'] ) ? absint( $query['user_id'] ) : 0,
			'q'       => mb_substr( $str( 'q' ), 0, 100 ),
			'sort'    => $str( 'sort' ),
			'order'   => $str( 'order' ),
		];
		if ( ! isset( YSConsolePage::STATUS_FILTERS[ $filters['status'] ] ) ) {
			$filters['status'] = '';
		}
		if ( ! isset( YSConsolePage::SORTS[ $filters['sort'] ] ) ) {
			$filters['sort'] = 'created';
		}
		if ( ! in_array( $filters['order'], [ 'asc', 'desc' ], true ) ) {
			$filters['order'] = 'desc';
		}
		$agents = YSAgentRepository::all();
		$rows   = [];
		$known  = YSConsolePage::known_tools();
		foreach ( $agents as $agent ) {
			[ $state, $soon ] = $b5_state( $agent );
			$uid              = (int) $agent['user_id'];
			$user             = $uid > 0 ? get_userdata( $uid ) : false;
			$creator          = (int) $agent['created_by'] > 0 ? get_userdata( (int) $agent['created_by'] ) : false;
			if ( '' !== $filters['status'] && ! ( $filters['status'] === $state || ( 'expiring' === $filters['status'] && $soon ) ) ) {
				continue;
			}
			if ( $filters['user_id'] > 0 && $filters['user_id'] !== $uid ) {
				continue;
			}
			if ( '' !== $filters['q'] ) {
				$hay = implode( "\n", [ (string) $agent['name'], (string) $agent['description'], $user ? $user->user_login . "\n" . $user->display_name : '', $creator ? $creator->user_login : '' ] );
				if ( false === mb_stripos( $hay, $filters['q'] ) ) {
					continue;
				}
			}
			$counts = YSConsolePage::grant_counts( $uid, YSGrantRepository::for_agent( (int) $agent['id'] ), $known );
			$ips    = array_values( array_filter( array_map( 'trim', preg_split( '/[\r\n]+/', (string) $agent['ip_allowlist'] ) ?: [] ) ) );
			$rows[] = YSConsolePage::safe_agent( $agent ) + [
				'state'         => $state,
				'expiring'      => $soon,
				'user_label'    => YSAdminMenu::user_label( $uid ),
				'user_login'    => $user ? (string) $user->user_login : '',
				'creator_label' => (int) $agent['created_by'] > 0 ? YSAdminMenu::user_label( (int) $agent['created_by'] ) : 'WP-CLI',
				'grants'        => $counts['grants'],
				'effective'     => $counts['effective'],
				'gone'          => count( $counts['gone'] ),
				'ips'           => $ips,
				'oauth'         => YSTokenRepository::count_connections( (int) $agent['id'] ),
			];
		}
		$order = [ 'active' => 0, 'expired' => 1, 'disabled' => 2, 'revoked' => 3 ];
		$key   = static function ( array $row ) use ( $filters, $order ) {
			switch ( $filters['sort'] ) {
				case 'name':
					return mb_strtolower( (string) $row['name'] );
				case 'user':
					return mb_strtolower( (string) $row['user_label'] );
				case 'status':
					return $order[ $row['state'] ] ?? 9;
				case 'expires':
					return empty( $row['expires_at'] ) ? '9999' : (string) $row['expires_at'];
				case 'last_used':
					return (string) $row['last_used_at'];
				case 'grants':
					return (int) $row['effective'];
			}
			return (int) $row['id'];
		};
		usort(
			$rows,
			static function ( array $a, array $b ) use ( $key, $filters ): int {
				$cmp = $key( $a ) <=> $key( $b );
				if ( 0 === $cmp ) {
					$cmp = (int) $a['id'] <=> (int) $b['id'];
				}
				return 'desc' === $filters['order'] ? -$cmp : $cmp;
			}
		);
		$page = isset( $query['paged'] ) && is_scalar( $query['paged'] ) ? max( 1, absint( $query['paged'] ) ) : 1;
		return [
			'filters'  => $filters,
			'rows'     => array_slice( $rows, ( $page - 1 ) * YSConsolePage::PER_PAGE, YSConsolePage::PER_PAGE ),
			'total'    => count( $rows ),
			'page'     => $page,
			'per_page' => YSConsolePage::PER_PAGE,
			'users'    => $b5_owner_choices( $agents ),
		];
	};
	$b5_ref_accounts = static function ( array $query ) use ( $b5_state ): array {
		$agents = YSAgentRepository::all();
		$by     = [];
		foreach ( $agents as $agent ) {
			$uid = (int) $agent['user_id'];
			if ( ! isset( $by[ $uid ] ) ) {
				$by[ $uid ] = [
					'total'     => 0,
					'active'    => 0,
					'last_used' => '',
				];
			}
			++$by[ $uid ]['total'];
			if ( 'active' === $b5_state( $agent )[0] ) {
				++$by[ $uid ]['active'];
			}
			if ( (string) $agent['last_used_at'] > $by[ $uid ]['last_used'] ) {
				$by[ $uid ]['last_used'] = (string) $agent['last_used_at'];
			}
		}
		$names = YSAdminMenu::role_names();
		$rows  = [];
		foreach ( $by as $uid => $counts ) {
			$user    = $uid > 0 ? get_userdata( $uid ) : false;
			$ceiling = YSAccessPolicy::ceiling( $uid );
			$rows[]  = $counts + [
				'user_id'      => $uid,
				'label'        => YSAdminMenu::user_label( $uid ),
				'exists'       => (bool) $user,
				'roles'        => $user ? array_map( static fn( $r ) => $names[ (string) $r ] ?? (string) $r, array_values( (array) $user->roles ) ) : [],
				'allowed'      => YSAccessPolicy::user_allowed( $uid ),
				'ceiling'      => null === $ceiling ? '' : YSToolScope::summary( $ceiling ),
				'sources'      => YSConsolePage::ceiling_sources( $uid ),
				'self_approve' => YSApprovalRules::can_self_approve( $uid ),
				'console'      => YSConsoleAccess::level( $uid ),
			];
		}
		usort( $rows, static fn( array $a, array $b ): int => strcmp( mb_strtolower( (string) $a['label'] ), mb_strtolower( (string) $b['label'] ) ) );
		$page = isset( $query['paged'] ) && is_scalar( $query['paged'] ) ? max( 1, absint( $query['paged'] ) ) : 1;
		return [
			'rows'     => array_slice( $rows, ( $page - 1 ) * YSConsolePage::PER_PAGE, YSConsolePage::PER_PAGE ),
			'total'    => count( $rows ),
			'page'     => $page,
			'per_page' => YSConsolePage::PER_PAGE,
		];
	};

	wp_set_current_user( $b5_admin );
	$b5_total_agents = count( YSAgentRepository::all() );
	$b5_try(
		'[2] 全部連線：各種排序×方向、各狀態、帳號篩選、搜尋（名稱、說明、帳號）、第 1／2／9 頁的輸出跟 beta.4 算法逐筆相同（站上連線 ' . $b5_total_agents . ' 個）',
		static function () use ( $b5_ref_connections, $b5_admin, $b5_owner2, $b5_json ) {
			$cases = [];
			foreach ( array_keys( YSConsolePage::SORTS ) as $sort ) {
				foreach ( [ 'asc', 'desc' ] as $order ) {
					$cases[] = [ 'sort' => $sort, 'order' => $order ];
					$cases[] = [ 'sort' => $sort, 'order' => $order, 'paged' => '2' ];
				}
			}
			foreach ( array_keys( YSConsolePage::STATUS_FILTERS ) as $status ) {
				$cases[] = [ 'status' => (string) $status ];
				$cases[] = [ 'status' => (string) $status, 'sort' => 'grants', 'order' => 'asc' ];
			}
			$cases[] = [ 'user_id' => (string) $b5_owner2 ];
			$cases[] = [ 'user_id' => (string) $b5_owner2, 'sort' => 'grants' ];
			$cases[] = [ 'q' => 'b5t-a0' ];
			$cases[] = [ 'q' => 'NEEDLE', 'sort' => 'name', 'order' => 'asc' ];
			$cases[] = [ 'q' => 'b5t-own2' ];
			$cases[] = [ 'q' => 'ysmcp03-b5t', 'status' => 'active', 'sort' => 'last_used' ];
			$cases[] = [ 'paged' => '9' ];
			$cases[] = [ 'sort' => 'bogus', 'order' => 'sideways', 'status' => 'bogus', 'paged' => '-3' ];
			$bad     = [];
			foreach ( $cases as $q ) {
				$q   = [ 'tab' => 'connections' ] + $q;
				$new = YSConsolePage::data_for( 'connections', $b5_admin, $q );
				unset( $new['missing'] );
				$old = $b5_ref_connections( $q );
				if ( $b5_json( $new ) !== $b5_json( $old ) ) {
					$bad[] = $b5_json( $q ) . ' new=' . mb_substr( $b5_json( $new ), 0, 300 ) . ' old=' . mb_substr( $b5_json( $old ), 0, 300 );
				}
			}
			return [] === $bad ? true : count( $bad ) . '/' . count( $cases ) . ' 不同：' . implode( ' ｜ ', array_slice( $bad, 0, 2 ) );
		}
	);
	$b5_try(
		'[2] 帳號：第 1／2 頁輸出跟 beta.4 算法逐筆相同（權限上限、來源、自己核准、主控台等級）',
		static function () use ( $b5_ref_accounts, $b5_admin, $b5_json ) {
			$bad = [];
			foreach ( [ [], [ 'paged' => '2' ], [ 'paged' => 'x' ] ] as $q ) {
				$q   = [ 'tab' => 'accounts' ] + $q;
				$new = YSConsolePage::data_for( 'accounts', $b5_admin, $q );
				$old = $b5_ref_accounts( $q );
				if ( $b5_json( $new ) !== $b5_json( $old ) ) {
					$bad[] = $b5_json( $q ) . ' new=' . mb_substr( $b5_json( $new ), 0, 400 ) . ' old=' . mb_substr( $b5_json( $old ), 0, 400 );
				}
			}
			return [] === $bad ? true : implode( ' ｜ ', $bad );
		}
	);
	$b5_try(
		'[2] 全部連線的查詢數固定（不逐連線查授權與 OAuth 連線數）：連線 ' . $b5_total_agents . ' 個時一次載入 ≤ 12 個查詢；排序「工具數」也一樣',
		static function () use ( $wpdb, $b5_admin, $b5_json ) {
			YSConsolePage::data_for( 'connections', $b5_admin, [ 'tab' => 'connections' ] ); // 先暖 abilities 與使用者快取，只算這頁自己的查詢。
			$got = [];
			foreach ( [ [], [ 'sort' => 'grants' ], [ 'status' => 'active', 'sort' => 'user', 'order' => 'asc' ] ] as $q ) {
				wp_cache_flush_runtime();
				$q0    = $wpdb->num_queries;
				YSConsolePage::data_for( 'connections', $b5_admin, [ 'tab' => 'connections' ] + $q );
				$got[] = $wpdb->num_queries - $q0;
			}
			return max( $got ) <= 12 ? true : $b5_json( $got );
		}
	);

	/* ───────────── 3 總覽統計卡 ───────────── */
	$b5_try(
		'[3] 總覽：一排四張統計卡；標題不是連結；每張後方一個箭頭連結（ysca-btn--ghost ysca-btn--icon-sm、aria-label 寫要去哪）；六個數字都在',
		static function () use ( $b5_admin, $b5_json ) {
			wp_set_current_user( $b5_admin );
			$_GET = [
				'page' => YSConsolePage::PAGE_SLUG,
				'tab'  => 'overview',
			];
			ob_start();
			YSConsolePage::render();
			$html  = (string) ob_get_clean();
			$data  = YSConsolePage::data_for( 'overview', $b5_admin, [] );
			$cards = substr_count( $html, 'class="ysca-kpi-card"' ) + substr_count( $html, 'class="ysca-kpi-card ' );
			$label_link = 1 === preg_match( '/ysca-kpi-card__label[^>]*>\s*<a\b/', $html );
			preg_match_all( '/<a\b[^>]*class="ysca-btn ysca-btn--ghost ysca-btn--icon-sm[^"]*"[^>]*aria-label="([^"]+)"[^>]*>/u', $html, $arrows );
			$want_aria = [ '查看全部連線', '查看 7 天內到期的連線', '查看待核准的核准單', '查看最近的使用紀錄' ];
			$nums      = [ $data['total'], $data['active'], $data['expiring_count'], $data['pending'], $data['calls_7d'], $data['denied_7d'] ];
			$text      = wp_strip_all_tags( $html );
			$missing   = [];
			foreach ( [ '啟用中 ' . number_format_i18n( (int) $data['active'] ), '被拒 ' . number_format_i18n( (int) $data['denied_7d'] ) ] as $needle ) {
				if ( false === strpos( $text, $needle ) ) {
					$missing[] = $needle;
				}
			}
			$ok = 4 === $cards && ! $label_link && $want_aria === array_map( 'html_entity_decode', $arrows[1] ) && [] === $missing;
			return $ok ? true : $b5_json( [ 'cards' => $cards, 'label_link' => $label_link, 'aria' => $arrows[1], 'missing' => $missing, 'nums' => $nums ] );
		}
	);

	/* ───────────── 4 樣式 ───────────── */
	$b5_try(
		'[4] ys-mcp-admin.css 不自己加粗（沒有 font-weight 600／700）、不用 --wp-admin-theme-color 與 #3858e9',
		static function () use ( $b5_read ) {
			$css = $b5_read( 'assets/css/ys-mcp-admin.css' );
			$bad = [];
			// 核准單展開區塊的小標題與欄名（.ys-mcp-detail-row）跟表格欄名同樣式，是定案的樣子；其他地方不加粗。
			preg_match_all( '/([^{}]+)\{[^{}]*font-weight\s*:\s*(?:600|700|bold)/i', $css, $m );
			$bold = array_filter( $m[1], static fn( string $sel ): bool => 0 !== strpos( trim( (string) preg_replace( '#/\*.*?\*/#s', '', $sel ) ), '.ys-mcp-detail-row ' ) );
			if ( [] !== $bold ) {
				$bad[] = 'font-weight×' . count( $bold );
			}
			foreach ( [ '--wp-admin-theme-color', '#3858e9' ] as $needle ) {
				if ( false !== stripos( $css, $needle ) ) {
					$bad[] = $needle;
				}
			}
			return '' !== $css && [] === $bad ? true : implode( '、', $bad ?: [ '讀不到 CSS' ] );
		}
	);
	$b5_yam = WP_PLUGIN_DIR . '/ys-admin-menu/assets/ys-admin-ui/';
	$b5_ver = static fn( string $css ): string => 1 === preg_match( '/@version\s+([\d.]+)/', $css, $m ) ? $m[1] : '';
	$b5_two = [ $b5_ver( $b5_read( 'assets/ys-admin-ui/ys-admin-ui.css' ) ), is_readable( $b5_yam . 'ys-admin-ui.css' ) ? $b5_ver( (string) file_get_contents( $b5_yam . 'ys-admin-ui.css' ) ) : '' ]; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	if ( is_dir( $b5_yam ) && $b5_two[0] !== $b5_two[1] ) {
		$b5_skipped( '[4] 內附中央樣式跟 YS Admin Menu 比對', '兩邊版本不同（' . implode( '／', $b5_two ) . '）' );
	} elseif ( is_dir( $b5_yam ) ) {
		$b5_try(
			'[4] 內附中央樣式四支跟 YS Admin Menu 內附的一樣（去掉 CSS 註解後比；換行一律算 LF）',
			static function () use ( $b5_yam, $b5_read ) {
				$diff = [];
				foreach ( [ 'ys-admin-ui.css', 'ysca-tokens.css', 'ysca-admin-base.css', 'ys-cart-admin-components.css' ] as $f ) {
					// 註解不比：本外掛內附的版本拿掉了註解裡的內部設計文件路徑與舉例的外掛名稱，規則本身要跟 YS Admin Menu 一樣。
					$strip = static fn( string $css ): string => (string) preg_replace( '#/\*.*?\*/#s', '', str_replace( "\r\n", "\n", $css ) );
					$mine  = $strip( $b5_read( 'assets/ys-admin-ui/' . $f ) );
					$yam   = is_readable( $b5_yam . $f ) ? $strip( (string) file_get_contents( $b5_yam . $f ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
					if ( '' === trim( $mine ) || $mine !== $yam ) {
						$diff[] = $f;
					}
				}
				return [] === $diff ? true : '不同：' . implode( '、', $diff );
			}
		);
	} else {
		$b5_skipped( '[4] 內附中央樣式跟 YS Admin Menu 比對', '這個站沒有裝 YS Admin Menu' );
	}

	/* ───────────── 5 文字 ───────────── */
	$b5_try(
		'[5] README、主控台類別說明、主控台存取說明不再寫「YS 工具箱 → MCP 主控台」；工具箱在的時候麵包屑也是「YS MCP」',
		static function () use ( $b5_read, $b5_reset_menu, $b5_fake_toolbox, $b5_admin, $b5_json ) {
			$readme = $b5_read( 'README.md' );
			$class  = $b5_read( 'src/Admin/YSConsolePage.php' );
			$tpl    = $b5_read( 'templates/admin/console-access.php' );
			$need   = 'YS 工具箱 → MCP 主控台';
			$miss   = [];
			foreach ( [ 'README' => $readme, 'YSConsolePage' => $class, 'console-access' => $tpl ] as $k => $body ) {
				if ( '' === $body ) {
					$miss[] = $k . ' 讀不到';
				}
				if ( false !== strpos( $body, $need ) ) {
					$miss[] = $k . ' 還寫工具箱';
				}
			}
			wp_set_current_user( $b5_admin );
			$b5_reset_menu();
			$b5_fake_toolbox();
			YSAdminMenu::register_menu();
			YSConsolePage::register_menu();
			$_GET = [
				'page' => YSConsolePage::PAGE_SLUG,
				'tab'  => 'accounts',
			];
			ob_start();
			YSConsolePage::render();
			$html = (string) ob_get_clean();
			if ( 1 !== preg_match( '/ysca-page-head[\s\S]{0,600}YS MCP[\s\S]{0,400}MCP 主控台/u', $html ) || 1 === preg_match( '/ysca-page-head[\s\S]{0,600}YS 工具箱/u', $html ) ) {
				$miss[] = '麵包屑不是 YS MCP';
			}
			return [] === $miss ? true : $b5_json( $miss );
		}
	);

	/* ───────────── V 版本 ───────────── */
	$b5_try(
		'[V] 版本不早於 0.4.0-beta.5（外掛標頭、README 跟常數一致）；CHANGELOG 的 1.0.0 段寫到 YS 工具箱、MCP 主控台',
		static function () use ( $b5_read ) {
			$main   = $b5_read( 'ys-mcp.php' );
			$readme = $b5_read( 'README.md' );
			$log    = $b5_read( 'CHANGELOG.md' );
			$from   = strpos( $log, '## 1.0.0（2026-12-02）' );
			$sec    = false !== $from ? substr( $log, $from ) : '';
			$ok     = defined( 'YS_MCP_VERSION' ) && version_compare( YS_MCP_VERSION, '0.4.0-beta.5', '>=' ) && 1 === preg_match( '/\*\s*Version:\s*' . preg_quote( YS_MCP_VERSION, '/' ) . '\s*$/m', $main ) && false !== strpos( $readme, '版本：' . YS_MCP_VERSION );
			foreach ( [ 'YS 工具箱', 'MCP 主控台' ] as $word ) {
				$ok = $ok && false !== strpos( $sec, $word );
			}
			return $ok ? true : 'YS_MCP_VERSION=' . ( defined( 'YS_MCP_VERSION' ) ? YS_MCP_VERSION : '—' ) . ' 小節=' . ( '' !== $sec ? 'yes' : 'no' );
		}
	);

	/* ───────────── 1（最後）WordPress 完整選單流程：檢視級編輯 ───────────── */
	// wp-admin/includes/menu.php 宣告函式，一個程序只能跑一次，所以放最後、只跑檢視級；它在沒權限時會 wp_die，這裡改成丟例外。
	$b5_hub    = '\\YangSheep\\PluginHubClient\\YSPluginHubClient';
	$b5_norm   = '\\YangSheep\\PluginHubClient\\Admin\\YSToolboxMenuNormalizer';
	if ( ! class_exists( $b5_hub ) || function_exists( 'add_menu_classes' ) ) {
		$b5_skipped( '[1] 完整選單流程（檢視級編輯）', class_exists( $b5_hub ) ? '這個程序已經跑過 wp-admin/menu.php' : '沒有載入 Hub client' );
	} else {
		$b5_try(
			'[1] 完整選單流程（真的 Hub client 工具箱＋整理器、YS MCP 三個選單、wp-admin/menu.php）：檢視級編輯的側欄有頂層「MCP 主控台」、user_can_access_admin_page() 放行、工具箱底下沒有主控台、看不到系統設定',
			static function () use ( $b5_reset_menu, $b5_viewer, $b5_hub, $b5_norm, $b5_json ) {
				global $menu, $submenu, $admin_page_hooks, $_registered_pages, $_parent_pages, $_wp_menu_nopriv, $_wp_submenu_nopriv,
					$_wp_real_parent_file, $menu_order, $default_menu_order, $self, $parent_file, $submenu_file, $plugin_page, $pagenow, $typenow,
					$taxnow, $_wp_last_object_menu, $_wp_last_utility_menu, $wp_locale, $hook_suffix, $page_hook, $title, $compat, $awaiting_mod,
					$ptype, $ptype_obj, $ptype_file, $ptype_for_id, $ptype_menu_id, $ptype_menu_position, $menu_icon, $edit_tags_file, $tax,
					$count_users, $change_theme, $appearance_cap, $customize_url, $submenu_file_compat, $update_title, $total_update_count;
				wp_set_current_user( $b5_viewer );
				$b5_reset_menu();
				foreach ( [ '_admin_menu', 'admin_menu', 'custom_menu_order', 'menu_order', 'add_menu_classes' ] as $h ) {
					remove_all_filters( $h );
				}
				add_action( 'admin_menu', [ $b5_hub::instance(), 'register_menu' ], 20 );
				if ( class_exists( $b5_norm ) ) {
					add_action( 'admin_menu', [ $b5_norm, 'normalize' ], PHP_INT_MAX );
				}
				add_action( 'admin_menu', [ YSAdminMenu::class, 'register_menu' ], 26 );
				add_action( 'admin_menu', [ YSConnectPage::class, 'register_menu' ], 26 );
				add_action( 'admin_menu', [ YSConsolePage::class, 'register_menu' ], 27 );
				add_filter(
					'wp_die_handler',
					static fn() => static function ( $message ) {
						throw new \RuntimeException( 'wp_die：' . wp_strip_all_tags( is_wp_error( $message ) ? $message->get_error_message() : (string) $message ) );
					},
					PHP_INT_MAX
				);
				$pagenow     = 'admin.php';
				$plugin_page = YSConsolePage::PAGE_SLUG;
				$_GET        = [ 'page' => YSConsolePage::PAGE_SLUG ];
				$self        = 'admin.php';
				$typenow     = '';
				$taxnow      = '';
				require ABSPATH . 'wp-admin/menu.php';
				$access = user_can_access_admin_page();
				$top    = array_values( array_map( static fn( $i ) => (string) ( $i[2] ?? '' ), (array) $menu ) );
				$subs   = array_values( array_map( static fn( $i ) => (string) $i[2], (array) ( $submenu['ys-toolbox'] ?? [] ) ) );
				ob_start();
				require ABSPATH . 'wp-admin/menu-header.php'; // 定義並呼叫 _wp_menu_output()，輸出側欄。
				$side = (string) ob_get_clean();
				$ok   = $access && in_array( YSConsolePage::PAGE_SLUG, $top, true ) && ! in_array( YSConsolePage::PAGE_SLUG, $subs, true ) && ! in_array( 'ys-mcp', $subs, true )
					&& 1 === preg_match( '/<li[^>]*toplevel_page_' . preg_quote( YSConsolePage::PAGE_SLUG, '/' ) . '[\s\S]*?href=[\'"]admin\.php\?page=' . preg_quote( YSConsolePage::PAGE_SLUG, '/' ) . '[\'"]/', $side )
					&& false === strpos( $side, "page=ys-mcp'" ) && false === strpos( $side, 'page=ys-mcp"' );
				return $ok ? true : $b5_json( [ 'access' => $access, 'top_has_console' => in_array( YSConsolePage::PAGE_SLUG, $top, true ), 'subs' => $subs, 'side_has_console' => false !== strpos( $side, 'page=' . YSConsolePage::PAGE_SLUG ) ] );
			}
		);
	}
} catch ( \Throwable $b5_e ) {
	$b5_check( '設定測試資料（例外 ' . get_class( $b5_e ) . '：' . mb_substr( $b5_e->getMessage(), 0, 300 ) . ' @' . basename( $b5_e->getFile() ) . ':' . $b5_e->getLine() . '）', false );
} finally {
	wp_set_current_user( $b5_admin );
	[ $menu, $submenu, $admin_page_hooks, $_registered_pages, $_parent_pages ] = $b5_menu_bak;
	foreach ( $b5_agents as $b5_id ) {
		YSGrantRepository::delete_for_agent( $b5_id );
		YSTokenRepository::delete_for_agent( $b5_id );
		$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $b5_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $b5_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		YSAgentRepository::revoke( $b5_id ); // 啟用中的不能直接刪。
		YSAgentRepository::delete( $b5_id );
	}
	$wpdb->delete( $b5_tokens_t, [ 'client_id' => 'ysmcp03-b5t-client' ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	foreach ( $b5_users as $b5_uid ) {
		$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'user_id' => $b5_uid ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		wp_delete_user( $b5_uid );
	}
	if ( is_array( $b5_backup ) ) {
		$wpdb->replace( $b5_settings, $b5_backup ); // phpcs:ignore WordPress.DB
	} else {
		$wpdb->delete( $b5_settings, [ 'setting_key' => 'console_access' ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	YSConsoleAccess::flush();
	$b5_left_agents = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'agents' ) . ' WHERE name LIKE %s', $wpdb->esc_like( 'ysmcp03-b5t-' ) . '%' ) ); // phpcs:ignore WordPress.DB
	$b5_left_users  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( 'ysmcp03-b5t-' ) . '%' ) );
	$b5_left_tokens = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$b5_tokens_t} WHERE client_id = %s", 'ysmcp03-b5t-client' ) ); // phpcs:ignore WordPress.DB
	$b5_after       = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$b5_settings} WHERE setting_key = %s", 'console_access' ), ARRAY_A ); // phpcs:ignore WordPress.DB
	$b5_check(
		'清理：ysmcp03-b5t- 的連線、帳號、OAuth 權杖列都刪乾淨；console_access 設定列跟測前一樣（測試帳號 ' . implode( ',', $b5_users ) . '）',
		0 === $b5_left_agents && 0 === $b5_left_users && 0 === $b5_left_tokens && $b5_after === $b5_backup,
		$b5_json( [ $b5_left_agents, $b5_left_users, $b5_left_tokens, $b5_after === $b5_backup ] )
	);
}

echo "\n合計：{$b5_pass} 通過，{$b5_fail} 失敗，{$b5_skip} 略過\n";
if ( $b5_fail > 0 ) {
	exit( 1 );
}
