<?php
/**
 * YS MCP 1.1.0（A 件）自我測試：用自訂器草稿（customize_changeset）安全地改 Blocksy 主題設定與小工具。
 *
 * 用法（DEV，要有 Blocksy 主題；不要帶 --skip-themes）：wp eval-file <外掛目錄>/tests/selftest-110a.php --user=<管理員>
 * 涵蓋（編號＝測項分組）：
 * 1 註冊：Blocksy 寫入工具與小工具工具的風險、能力（edit_theme_options）、永遠要核准（1.4.0：只剩還原，發布改寫入）、授權分組（改全站外觀）；
 *   一般設定工具照樣不能寫 theme_mods_、widget_、sidebars_widgets。
 * 2 讀取：blocksy-settings-get、blocksy-post-options-get、widgets-list 附 revision；blocksy-changeset-get 列草稿、備份、Pro 偵測。
 * 3 反例（都不能留下草稿、不能改到站上設定）：不在白名單的鍵、不合法的值、based_on_revision 過期、不存在的選單、
 *   不安全的 HTML、移動不在白名單的元件、內部鍵、小工具（不安全 HTML、不存在的小工具區、revision 過期）、單篇設定（鍵、值、revision）。
 * 4 草稿：頁首加按鈕並改按鈕文字、加社群元件、改調色盤、改頁尾版權文字 → 一份草稿；站上設定不變；預覽網址；更新草稿；
 *   changeset_revision 不對就拒收；匿名用前台預覽網址看得到草稿的內容。
 * 5 發布：授權設要核准時開核准單（沒有核准不發布）；核准後發布、存快照、逐鍵讀回；1.4.0 授權設自動時直接發布（照樣存快照、讀回）；
 *   同一個鍵的另一份草稿變成過期。
 * 6 還原：從快照還原（一定要核准），站上設定回到發布前。
 * 7 小工具：加一個區塊小工具（草稿 → 發布 → 還原）；移動、丟棄草稿。
 * 8 單篇的 Blocksy 設定：blocksy-post-options-update 只改白名單鍵。
 * 9 說明文件：guides/blocksy.md 的先讀再改流程與範例。
 * R 審查修正：R1 自訂器不自動接上 YS 草稿、從 preview_url 打開時不能發布或存檔；R2 草稿更新與發布的條件式寫入（CAS）、
 *   發布後核對實際發布的內容，不符自動還原；R3 還原只還原這次改到的鍵（發布後別人改的保留，full=true 才整份）；
 *   R4 terms-list 不放寬過頭；R5 共用的 manager 不綁到任何草稿；R6 發布出錯附快照、核准單的長度與雜湊、7 天自動丟棄、建立者。
 * V 版本不低於 1.1.0（外掛標頭與常數一致）；CHANGELOG 有 1.1.0 段且在 1.0.0 段之上；README 提到 1.1.0。
 * 自建資料一律 ysmcp03- 前綴（代理、測試頁、草稿裡的文字）；草稿、快照、核准單、稽核只刪本輪建的（讀回確認）。
 * 結束時 theme_mods_<主題>、sidebars_widgets、widget_* 逐鍵比對要跟測前一樣；Blocksy 的動態樣式檔拿掉暫時類型後重產，讀回沒有 ysmcp03。
 * 執行前備份（UpdraftPlus）由 110b、110d 測：這裡測試期間關掉 updraft_pre_backup，結束時照原始列還原，讀回沒有派備份。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Security\YSOptionGuard;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\Content\YSContentBackups;

global $wpdb;

$v1a_fail  = 0;
$v1a_pass  = 0;
$v1a_skip  = 0;
$v1a_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$v1a_fail, &$v1a_pass ): void {
	if ( $ok ) {
		++$v1a_pass;
		echo "PASS  {$label}\n";
	} else {
		++$v1a_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 1500 ) . ')' : '' ) . "\n";
	}
};
$v1a_skipped = static function ( string $label, string $why ) use ( &$v1a_skip ): void {
	++$v1a_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$v1a_try = static function ( string $label, callable $fn ) use ( $v1a_check ): void {
	try {
		$r = $fn();
		$v1a_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$v1a_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$v1a_json = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$v1a_read = static fn( string $rel ): string => is_readable( YS_MCP_PLUGIN_DIR . $rel ) ? (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

$v1a_runner = get_current_user_id();
if ( ! user_can( $v1a_runner, 'manage_options' ) || ! user_can( $v1a_runner, 'edit_theme_options' ) ) {
	echo "FAIL  要用管理員跑（--user）\n";
	exit( 1 );
}

// ─── 測前狀態（逐鍵比對用；只讀）───
$v1a_option_raw = static function ( string $name ) use ( $wpdb ): ?string {
	$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB
	return null === $raw ? null : (string) $raw;
};
$v1a_state_names = static function () use ( $wpdb ): array {
	$names   = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'widget\\_%' OR option_name = 'sidebars_widgets'" ); // phpcs:ignore WordPress.DB
	$names[] = 'theme_mods_' . get_stylesheet();
	$names   = array_values( array_unique( array_map( 'strval', $names ) ) );
	sort( $names, SORT_STRING );
	return $names;
};
$v1a_state = static function () use ( $v1a_state_names, $v1a_option_raw ): array {
	$out = [];
	foreach ( $v1a_state_names() as $name ) {
		$raw          = $v1a_option_raw( $name );
		$out[ $name ] = null === $raw ? null : maybe_unserialize( $raw );
	}
	return $out;
};
$v1a_before      = $v1a_state();
$v1a_before_raw  = [];
foreach ( array_keys( $v1a_before ) as $v1a_n ) {
	$v1a_before_raw[ $v1a_n ] = $v1a_option_raw( $v1a_n );
}
$v1a_backups_tbl = YSContentBackups::table();
$v1a_bk_start    = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$v1a_backups_tbl}" ); // phpcs:ignore WordPress.DB
$v1a_cs_start    = (int) $wpdb->get_var( "SELECT COALESCE(MAX(ID),0) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB
$v1a_settings    = YSTableMaker::table( 'settings' );
$v1a_policy_row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$v1a_settings} WHERE setting_key = %s", 'access_policy' ), ARRAY_A ); // phpcs:ignore WordPress.DB
$v1a_is_blocksy  = 'blocksy' === get_template();
// 執行前備份（UpdraftPlus）不在這裡測（110b、110d 測）：測試期間關掉 updraft_pre_backup，站上有 UpdraftPlus 時核准發布、還原
// 才不會真的備份資料庫（留下備份檔，也要等備份排上排程才執行）。結束時照原始列還原，讀回這個測試沒有派備份。
$v1a_ubk_row    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$v1a_settings} WHERE setting_key = %s", 'updraft_pre_backup' ), ARRAY_A ); // phpcs:ignore WordPress.DB
$v1a_ubk_jobs   =static fn(): array => array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT cache_key FROM ' . \YangSheep\MCP\Database\YSCacheStore::table() . ' WHERE cache_key LIKE %s', 'updraft\_job:%' ) ) ); // phpcs:ignore WordPress.DB
$v1a_ubk_hist   = static function () use ( $v1a_option_raw ): array {
	$h = maybe_unserialize( (string) $v1a_option_raw( 'updraft_backup_history' ) );
	return is_array( $h ) ? array_map( 'strval', array_keys( $h ) ) : [];
};
$v1a_ubk_before = [ $v1a_ubk_jobs(), $v1a_ubk_hist() ];
YSSettings::set( 'updraft_pre_backup', 0 );

$v1a_created = [
	'agent'      => 0,
	'changesets' => [],
	'backups'    => [],
	'posts'      => [],
];
// [R] 審查修正用：別人（不是 YS MCP）在自訂器存的草稿（只在本輪建立、結束時刪）。
$v1a_f_id   = 0;
$v1a_f_uuid = '';

$v1a_tools = [
	'ys-mcp/blocksy-settings-get',
	'ys-mcp/blocksy-post-options-get',
	'ys-mcp/blocksy-post-options-update',
	'ys-mcp/blocksy-changeset-draft',
	'ys-mcp/blocksy-changeset-get',
	'ys-mcp/blocksy-changeset-discard',
	'ys-mcp/blocksy-changeset-publish',
	'ys-mcp/blocksy-restore',
	'ys-mcp/widgets-list',
	'ys-mcp/widgets-changeset-draft',
];

// ─── A2／A3 用的暫時類型（只在這個程序註冊；要在 REST 路由表建立之前註冊）───
// ysmcp03_hid：不公開的自訂類型（public=false），掛分類法 ysmcp03_tax（show_ui、show_in_rest，public=false）：重現 terms-list 讀不到。
// ysmcp03_pub：公開的自訂類型（show_in_rest），rest-request 寫入內容要跑完整的區塊檢查。
register_post_type(
	'ysmcp03_hid',
	[
		'public'             => false,
		'publicly_queryable' => false,
		'show_ui'            => true,
		'show_in_rest'       => false,
		'label'              => 'ysmcp03 hidden',
	]
);
register_post_type(
	'ysmcp03_pub',
	[
		'public'       => true,
		'show_ui'      => true,
		'show_in_rest' => true,
		'supports'     => [ 'title', 'editor' ],
		'label'        => 'ysmcp03 public',
	]
);
register_taxonomy(
	'ysmcp03_tax',
	[ 'ysmcp03_hid' ],
	[
		'public'       => false,
		'show_ui'      => true,
		'show_in_rest' => true,
		'label'        => 'ysmcp03 tax',
	]
);
\YangSheep\MCP\Tools\Core\YSPostTools::reset_type_cache();
// 暫時模組（保留前綴 ysmcp03a110r-、區塊 ysmcp03a110/sec）：照 selftest-030b12 的做法，WP_PLUGIN_DIR 底下的資料夾、沒有外掛標頭、只 include 進這個程序。
$v1a_mod_slug  = 'ysmcp03-110a-blk';
$v1a_mod_dir   = WP_PLUGIN_DIR . '/' . $v1a_mod_slug;
$v1a_mod_block = 'ysmcp03a110/sec';
$v1a_mod_made  = false;

$v1a_count_changesets = static function () use ( $wpdb, $v1a_cs_start ): int {
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'customize_changeset' AND ID > %d", $v1a_cs_start ) ); // phpcs:ignore WordPress.DB
};

try {
	if ( ! $v1a_is_blocksy ) {
		$v1a_skipped( '整套', '這個站沒有啟用 Blocksy（A 件要在有 Blocksy 的測試站跑）' );
		throw new \RuntimeException( 'no-blocksy' );
	}

	// ─── 1 註冊 ───
	$v1a_try(
		'[1] 新工具都註冊了',
		static function () use ( $v1a_tools ) {
			$missing = [];
			foreach ( $v1a_tools as $name ) {
				if ( ! wp_get_ability( $name ) instanceof \WP_Ability ) {
					$missing[] = $name;
				}
			}
			return [] === $missing ? true : '沒註冊：' . implode( '、', $missing );
		}
	);
	$v1a_try(
		'[1] 風險、能力、永遠要核准',
		static function () {
			$want = [
				'ys-mcp/blocksy-changeset-draft'     => [ 'write', false ],
				'ys-mcp/blocksy-changeset-get'       => [ 'read', false ],
				'ys-mcp/blocksy-changeset-discard'   => [ 'write', false ],
				'ys-mcp/blocksy-changeset-publish'   => [ 'write', false ], // 1.4.0：寫入、不在永遠要核准。

				'ys-mcp/blocksy-restore'             => [ 'destructive', true ],
				'ys-mcp/blocksy-post-options-update' => [ 'write', false ],
				'ys-mcp/widgets-list'                => [ 'read', false ],
				'ys-mcp/widgets-changeset-draft'     => [ 'write', false ],
			];
			$bad = [];
			foreach ( $want as $name => [ $risk, $always ] ) {
				$a = wp_get_ability( $name );
				if ( ! $a instanceof \WP_Ability ) {
					$bad[] = $name . ' 沒註冊';
					continue;
				}
				if ( $risk !== $a->get_meta_item( 'ys_risk' ) || 'edit_theme_options' !== $a->get_meta_item( 'ys_capability' ) || $always !== (bool) $a->get_meta_item( 'ys_always_approval' ) ) {
					$bad[] = $name . '：' . $a->get_meta_item( 'ys_risk' ) . '／' . $a->get_meta_item( 'ys_capability' ) . '／' . var_export( $a->get_meta_item( 'ys_always_approval' ), true );
				}
			}
			return [] === $bad ? true : implode( '；', $bad );
		}
	);
	$v1a_try(
		'[1] 授權分組標出「改全站外觀」：Blocksy 寫入工具與小工具工具',
		static function () {
			$cats = [
				'ys-mcp/blocksy-changeset-draft'   => 'ys-mcp-blocksy-appearance',
				'ys-mcp/blocksy-changeset-publish' => 'ys-mcp-blocksy-appearance',
				'ys-mcp/blocksy-restore'           => 'ys-mcp-blocksy-appearance',
				'ys-mcp/widgets-list'              => 'ys-mcp-core-appearance',
				'ys-mcp/widgets-changeset-draft'   => 'ys-mcp-core-appearance',
			];
			foreach ( $cats as $name => $cat ) {
				$a = wp_get_ability( $name );
				if ( ! $a instanceof \WP_Ability || $cat !== $a->get_category() ) {
					return $name . ' 的類別是 ' . ( $a instanceof \WP_Ability ? $a->get_category() : '（沒註冊）' );
				}
				$c = function_exists( 'wp_get_ability_category' ) ? wp_get_ability_category( $cat ) : null;
				if ( $c && false === mb_strpos( (string) $c->get_label(), '改全站外觀' ) ) {
					return $cat . ' 的名稱沒寫「改全站外觀」：' . $c->get_label();
				}
			}
			return true;
		}
	);
	$v1a_try(
		'[1] 一般設定工具照樣不能寫 theme_mods_、widget_、sidebars_widgets',
		static fn() => YSOptionGuard::is_write_blocked( 'theme_mods_blocksy' ) && YSOptionGuard::is_write_blocked( 'widget_block' ) && YSOptionGuard::is_write_blocked( 'sidebars_widgets' ) ? true : 'YSOptionGuard 沒擋'
	);
	$v1a_try(
		'[1] 寫入工具不在「內容編輯」組合、讀取工具在「唯讀」組合',
		static function () {
			$scope_content = [ 'presets' => [ 'content' ], 'tools' => [] ];
			$scope_read    = [ 'presets' => [ 'read' ], 'tools' => [] ];
			if ( \YangSheep\MCP\Policy\YSToolScope::covers( $scope_content, 'ys-mcp/blocksy-changeset-draft' ) || \YangSheep\MCP\Policy\YSToolScope::covers( $scope_content, 'ys-mcp/widgets-changeset-draft' ) ) {
				return '內容編輯組合含寫入工具';
			}
			return \YangSheep\MCP\Policy\YSToolScope::covers( $scope_read, 'ys-mcp/widgets-list' ) && \YangSheep\MCP\Policy\YSToolScope::covers( $scope_read, 'ys-mcp/blocksy-changeset-get' ) ? true : '唯讀組合不含讀取工具';
		}
	);

	// ─── 代理與授權（全部設自動，證明還原照樣要核准）───
	// 1.4.0：發布不在永遠要核准（寫入、預設自動）。這裡先把發布設成「要核准」（管理員照樣可以這樣設），既有的核准流程照測；
	// [5] 兩份草稿那一項改成自動，證明授權自動時直接發布、照樣存快照與逐鍵讀回。
	if ( ! YSAccessPolicy::covers( $v1a_runner, 'ys-mcp/blocksy-changeset-publish' ) ) {
		YSAccessPolicy::save( array_merge_recursive( YSAccessPolicy::policy(), [ 'users' => [ $v1a_runner => [ 'presets' => [ 'all' ], 'tools' => [] ] ] ] ) );
	}
	$v1a_made = YSAgentRepository::create( [ 'name' => 'ysmcp03-110a-agent', 'user_id' => $v1a_runner ], $v1a_runner );
	if ( is_wp_error( $v1a_made ) ) {
		throw new \RuntimeException( '建立測試代理失敗：' . $v1a_made->get_error_message() );
	}
	$v1a_created['agent'] = (int) $v1a_made[0];
	YSGrantRepository::replace( $v1a_created['agent'], array_fill_keys( array_merge( $v1a_tools, [ 'ys-mcp/rest-request', 'ys-mcp/terms-list', 'ys-mcp/term-create' ] ), 'auto' ) );
	YSGrantRepository::set( $v1a_created['agent'], 'ys-mcp/blocksy-changeset-publish', 'approval', YSGrantRepository::SET_BY_ADMIN );
	YSRequestContext::set( YSAgentRepository::find( $v1a_created['agent'] ), '127.0.0.1' );
	$v1a_call = static function ( int $rpc, string $tool, array $args ) use ( &$v1a_created ): array {
		$res  = YSToolCaller::call( $rpc, [ 'name' => 'ys-mcp__' . $tool, 'arguments' => $args ] );
		$text = (string) ( $res['result']['content'][0]['text'] ?? '' );
		preg_match( '/核准單 #(\d+)/u', $text, $m );
		$data = $res['result']['structuredContent'] ?? null;
		if ( is_array( $data ) ) {
			if ( isset( $data['changeset_uuid'] ) && is_string( $data['changeset_uuid'] ) ) {
				$v1a_created['changesets'][ $data['changeset_uuid'] ] = true;
			}
			if ( isset( $data['backup_id'] ) ) {
				$v1a_created['backups'][] = (int) $data['backup_id'];
			}
		}
		return [
			'error'    => true === ( $res['result']['isError'] ?? null ),
			'text'     => $text,
			'code'     => is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '',
			'approval' => isset( $m[1] ) ? (int) $m[1] : 0,
			'data'     => $data,
		];
	};
	$v1a_approve = static function ( int $approval ) use ( $v1a_runner ): void {
		YSApprovalRepository::approve( $approval, $v1a_runner, 24 );
	};
	$v1a_names = array_column( YSToolCatalog::list_tools(), 'name' );
	if ( ! in_array( 'ys-mcp__blocksy-changeset-draft', $v1a_names, true ) || ! in_array( 'ys-mcp__widgets-changeset-draft', $v1a_names, true ) ) {
		$v1a_check( '[1] 代理的 tools/list 有 Blocksy 寫入工具與小工具工具', false, implode( ',', array_filter( $v1a_names, static fn( $n ) => false !== strpos( $n, 'blocksy' ) || false !== strpos( $n, 'widget' ) ) ) );
	} else {
		$v1a_check( '[1] 代理的 tools/list 有 Blocksy 寫入工具與小工具工具', true );
	}

	// ─── 2 讀取 ───
	$v1a_theme_rev = static function (): string {
		$r = YSToolCaller::call( 1, [ 'name' => 'ys-mcp__blocksy-settings-get', 'arguments' => [ 'section' => 'colors' ] ] );
		return (string) ( $r['result']['structuredContent']['revision'] ?? '' );
	};
	$v1a_widgets_rev = static function (): string {
		$r = YSToolCaller::call( 2, [ 'name' => 'ys-mcp__widgets-list', 'arguments' => [] ] );
		return (string) ( $r['result']['structuredContent']['revision'] ?? '' );
	};
	$v1a_rev0 = $v1a_theme_rev();
	$v1a_check( '[2] blocksy-settings-get 附 revision（64 碼）', 1 === preg_match( '/^[a-f0-9]{64}$/', $v1a_rev0 ), $v1a_rev0 );
	$v1a_try(
		'[2] settings-get 的 keys 回 header_placements、footer_placements 原值（給草稿用）',
		static function () use ( $v1a_call ) {
			$r = $v1a_call( 3, 'blocksy-settings-get', [ 'keys' => [ 'header_placements', 'footer_placements', 'colorPalette' ] ] );
			$k = $r['data']['keys'] ?? [];
			return ! $r['error'] && isset( $k['header_placements']['value']['sections'] ) && isset( $k['footer_placements']['value']['sections'] ) && empty( $k['header_placements']['truncated'] ) ? true : $r['text'];
		}
	);
	$v1a_wrev0 = $v1a_widgets_rev();
	$v1a_try(
		'[2] widgets-list：列出小工具區與區塊小工具的內容、附 revision',
		static function () use ( $v1a_call ) {
			$r = $v1a_call( 4, 'widgets-list', [] );
			if ( $r['error'] || ! preg_match( '/^[a-f0-9]{64}$/', (string) ( $r['data']['revision'] ?? '' ) ) ) {
				return $r['text'];
			}
			$ids = array_column( (array) ( $r['data']['sidebars'] ?? [] ), 'id' );
			if ( ! in_array( 'sidebar-1', $ids, true ) ) {
				return '沒有 sidebar-1：' . implode( ',', $ids );
			}
			foreach ( (array) $r['data']['sidebars'] as $sb ) {
				foreach ( (array) ( $sb['widgets'] ?? [] ) as $w ) {
					if ( 'block' === ( $w['kind'] ?? '' ) && isset( $w['content'] ) ) {
						return true;
					}
				}
			}
			return '沒有回區塊小工具的內容';
		}
	);
	$v1a_try(
		'[2] blocksy-changeset-get（不給 uuid）：列草稿、備份、revision、Pro 偵測',
		static function () use ( $v1a_call ) {
			$r = $v1a_call( 5, 'blocksy-changeset-get', [] );
			$d = $r['data'] ?? [];
			return ! $r['error'] && isset( $d['drafts'], $d['backups'], $d['revisions']['theme'], $d['revisions']['widgets'], $d['pro'] ) && array_key_exists( 'active', (array) $d['pro'] ) ? true : $r['text'];
		}
	);

	// 測試頁（單篇設定用）。
	$v1a_page = wp_insert_post(
		[
			'post_type'   => 'page',
			'post_status' => 'draft',
			'post_title'  => 'ysmcp03-110a-page',
		],
		true
	);
	if ( is_wp_error( $v1a_page ) ) {
		throw new \RuntimeException( '建立測試頁失敗：' . $v1a_page->get_error_message() );
	}
	$v1a_created['posts'][] = (int) $v1a_page;
	$v1a_try(
		'[2] blocksy-post-options-get 附 revision',
		static function () use ( $v1a_call, $v1a_page ) {
			$r = $v1a_call( 6, 'blocksy-post-options-get', [ 'post_id' => (int) $v1a_page ] );
			return ! $r['error'] && 1 === preg_match( '/^[a-f0-9]{64}$/', (string) ( $r['data']['revision'] ?? '' ) ) ? true : $r['text'];
		}
	);

	// 讀現在的值（下面的草稿照這份改）。
	$v1a_hp = get_theme_mod( 'header_placements' );
	$v1a_fp = get_theme_mod( 'footer_placements' );
	$v1a_cp = get_theme_mod( 'colorPalette' );
	if ( ! is_array( $v1a_hp ) || ! is_array( $v1a_fp ) || ! is_array( $v1a_cp ) ) {
		throw new \RuntimeException( '這個站的 header_placements／footer_placements／colorPalette 沒存過，測試假設不成立' );
	}

	// ─── 3 反例 ───
	$v1a_neg = static function ( string $label, string $tool, array $args, string $want_code, string $want_text = '' ) use ( $v1a_call, $v1a_try, $v1a_count_changesets, $v1a_theme_rev, $v1a_rev0 ): void {
		$v1a_try(
			$label,
			static function () use ( $v1a_call, $tool, $args, $want_code, $want_text, $v1a_count_changesets, $v1a_theme_rev, $v1a_rev0 ) {
				$before = $v1a_count_changesets();
				$r      = $v1a_call( 30, $tool, $args );
				if ( ! $r['error'] ) {
					return '沒有拒收：' . $r['text'];
				}
				if ( '' !== $want_code && $want_code !== $r['code'] ) {
					return '錯誤碼 ' . $r['code'] . '：' . $r['text'];
				}
				if ( '' !== $want_text && false === mb_strpos( $r['text'], $want_text ) ) {
					return '訊息沒寫「' . $want_text . '」：' . $r['text'];
				}
				if ( $before !== $v1a_count_changesets() ) {
					return '拒收了卻留下草稿';
				}
				return $v1a_rev0 === $v1a_theme_rev() ? true : '站上的主題設定被改了';
			}
		);
	};
	$v1a_neg( '[3] 不在白名單的鍵（nav_menu_locations）拒收，寫明鍵名', 'blocksy-changeset-draft', [ 'based_on_revision' => $v1a_rev0, 'settings' => [ 'nav_menu_locations' => [ 'menu_1' => 3 ] ] ], 'ys_mcp_blocksy_not_allowed', 'nav_menu_locations' );
	$v1a_neg( '[3] 不在白名單的鍵（custom_css_post_id）拒收', 'blocksy-changeset-draft', [ 'based_on_revision' => $v1a_rev0, 'settings' => [ 'custom_css_post_id' => 1 ] ], 'ys_mcp_blocksy_not_allowed', 'custom_css_post_id' );
	$v1a_bad_palette                    = $v1a_cp;
	$v1a_bad_palette['color1']['color'] = 'red;background:url(https://example.com/x.png)';
	$v1a_neg( '[3] 不合法的顏色拒收，寫明哪個鍵', 'blocksy-changeset-draft', [ 'based_on_revision' => $v1a_rev0, 'settings' => [ 'colorPalette' => $v1a_bad_palette ] ], 'ys_mcp_blocksy_invalid_value', 'colorPalette.color1.color' );
	$v1a_good_palette                    = $v1a_cp;
	$v1a_good_palette['color2']['color'] = '#123456';
	$v1a_neg( '[3] based_on_revision 過期拒收、提示先重讀', 'blocksy-changeset-draft', [ 'based_on_revision' => str_repeat( 'a', 64 ), 'settings' => [ 'colorPalette' => $v1a_good_palette ] ], 'ys_mcp_revision_stale', '重讀' );
	$v1a_find_item = static function ( array $section, string $id ): ?int {
		foreach ( (array) ( $section['items'] ?? [] ) as $i => $item ) {
			if ( is_array( $item ) && $id === ( $item['id'] ?? null ) ) {
				return (int) $i;
			}
		}
		return null;
	};
	$v1a_bad_menu = $v1a_hp;
	$v1a_mi       = $v1a_find_item( $v1a_bad_menu['sections'][0], 'menu' );
	if ( null === $v1a_mi ) {
		$v1a_bad_menu['sections'][0]['items'][] = [
			'id'     => 'menu',
			'values' => [ 'menu' => 'ysmcp03-no-such-menu' ],
		];
	} else {
		$v1a_bad_menu['sections'][0]['items'][ $v1a_mi ]['values']['menu'] = 'ysmcp03-no-such-menu';
	}
	$v1a_neg( '[3] 不存在的選單拒收', 'blocksy-changeset-draft', [ 'based_on_revision' => $v1a_rev0, 'settings' => [ 'header_placements' => $v1a_bad_menu ] ], 'ys_mcp_blocksy_invalid_value', 'ysmcp03-no-such-menu' );
	$v1a_set_copyright = static function ( array $fp, string $text ): array {
		foreach ( $fp['sections'] as $si => $section ) {
			if ( ( $section['id'] ?? '' ) !== ( $fp['current_section'] ?? 'type-1' ) ) {
				continue;
			}
			$items = is_array( $section['items'] ?? null ) ? $section['items'] : [];
			if ( ! isset( $items['copyright'] ) ) {
				$items['copyright'] = [
					'id'     => 'copyright',
					'values' => [],
				];
			}
			$items['copyright']['values']['copyright_text'] = $text;
			$fp['sections'][ $si ]['items']                  = $items;
		}
		return $fp;
	};
	$v1a_neg( '[3] 不安全的 HTML（版權文字有 onerror）拒收', 'blocksy-changeset-draft', [ 'based_on_revision' => $v1a_rev0, 'settings' => [ 'footer_placements' => $v1a_set_copyright( $v1a_fp, '<p>ysmcp03 <img src="x" onerror="alert(1)"></p>' ) ] ], 'ys_mcp_unsafe_html' );
	$v1a_neg( '[3] 不安全的 HTML（script）拒收', 'blocksy-changeset-draft', [ 'based_on_revision' => $v1a_rev0, 'settings' => [ 'footer_placements' => $v1a_set_copyright( $v1a_fp, '<script>alert(1)</script>' ) ] ], 'ys_mcp_unsafe_html' );
	// 移動不在白名單的元件（第三方元件，例 ys-cart-cart）：找一格有非白名單元件的位置，換順序。
	$v1a_move_fixed = null;
	foreach ( $v1a_hp['sections'][0]['desktop'] ?? [] as $v1a_ri => $v1a_row ) {
		foreach ( $v1a_row['placements'] ?? [] as $v1a_pi => $v1a_pl ) {
			$v1a_items = array_values( (array) ( $v1a_pl['items'] ?? [] ) );
			$v1a_third = array_values( array_filter( $v1a_items, static fn( $id ) => 0 === strpos( (string) $id, 'ys-' ) ) );
			if ( count( $v1a_third ) >= 2 ) {
				$v1a_move_fixed = $v1a_hp;
				$v1a_move_fixed['sections'][0]['desktop'][ $v1a_ri ]['placements'][ $v1a_pi ]['items'] = array_reverse( $v1a_items );
				break 2;
			}
		}
	}
	if ( null === $v1a_move_fixed ) {
		$v1a_skipped( '[3] 移動不在白名單的元件拒收', '頁首沒有同一格放兩個以上的第三方元件' );
	} else {
		$v1a_neg( '[3] 移動不在白名單的元件（第三方頁首元件）拒收', 'blocksy-changeset-draft', [ 'based_on_revision' => $v1a_rev0, 'settings' => [ 'header_placements' => $v1a_move_fixed ] ], 'ys_mcp_blocksy_not_allowed' );
	}
	$v1a_internal                             = $v1a_hp;
	$v1a_internal['__should_refresh__']       = true;
	$v1a_neg( '[3] Blocksy 的內部鍵拒收', 'blocksy-changeset-draft', [ 'based_on_revision' => $v1a_rev0, 'settings' => [ 'header_placements' => $v1a_internal ] ], '' );
	$v1a_new_section                          = $v1a_hp;
	$v1a_new_section['sections'][]            = array_merge( $v1a_hp['sections'][0], [ 'id' => 'ysmcp03-extra' ] );
	$v1a_neg( '[3] 新增頁首版本拒收', 'blocksy-changeset-draft', [ 'based_on_revision' => $v1a_rev0, 'settings' => [ 'header_placements' => $v1a_new_section ] ], '' );
	$v1a_trans = $v1a_hp;
	$v1a_trans['sections'][0]['settings']                           = is_array( $v1a_trans['sections'][0]['settings'] ?? null ) ? $v1a_trans['sections'][0]['settings'] : [];
	$v1a_trans['sections'][0]['settings']['transparent_conditions'] = [ [ 'type' => 'include', 'rule' => 'everywhere' ] ];
	$v1a_neg( '[3] 顯示條件（transparent_conditions）不在白名單', 'blocksy-changeset-draft', [ 'based_on_revision' => $v1a_rev0, 'settings' => [ 'header_placements' => $v1a_trans ] ], 'ys_mcp_blocksy_not_allowed', 'transparent_conditions' );
	$v1a_neg( '[3] 小工具：不安全的區塊內容拒收', 'widgets-changeset-draft', [ 'based_on_revision' => $v1a_wrev0, 'ops' => [ [ 'op' => 'add', 'sidebar' => 'sidebar-1', 'content' => '<!-- wp:html --><script>alert(1)</script><!-- /wp:html -->' ] ] ], 'ys_mcp_unsafe_html' );
	$v1a_neg( '[3] 小工具：不存在的小工具區拒收', 'widgets-changeset-draft', [ 'based_on_revision' => $v1a_wrev0, 'ops' => [ [ 'op' => 'add', 'sidebar' => 'ysmcp03-no-such-sidebar', 'content' => '<!-- wp:paragraph --><p>ysmcp03</p><!-- /wp:paragraph -->' ] ] ], 'ys_mcp_widgets_invalid', 'ysmcp03-no-such-sidebar' );
	$v1a_neg( '[3] 小工具：based_on_revision 過期拒收', 'widgets-changeset-draft', [ 'based_on_revision' => str_repeat( 'b', 64 ), 'ops' => [ [ 'op' => 'add', 'sidebar' => 'sidebar-1', 'content' => '<!-- wp:paragraph --><p>ysmcp03</p><!-- /wp:paragraph -->' ] ] ], 'ys_mcp_revision_stale' );
	$v1a_neg( '[3] 小工具：不存在的小工具拒收', 'widgets-changeset-draft', [ 'based_on_revision' => $v1a_wrev0, 'ops' => [ [ 'op' => 'delete', 'widget_id' => 'block-999999' ] ] ], 'ys_mcp_widgets_invalid', 'block-999999' );
	$v1a_prev0 = (string) ( $v1a_call( 31, 'blocksy-post-options-get', [ 'post_id' => (int) $v1a_page ] )['data']['revision'] ?? '' );
	$v1a_neg( '[3] 單篇設定：不在白名單的鍵拒收', 'blocksy-post-options-update', [ 'post_id' => (int) $v1a_page, 'based_on_revision' => $v1a_prev0, 'options' => [ 'ysmcp03_unknown' => 'x' ] ], 'ys_mcp_blocksy_not_allowed', 'ysmcp03_unknown' );
	$v1a_neg( '[3] 單篇設定：不合法的值拒收', 'blocksy-post-options-update', [ 'post_id' => (int) $v1a_page, 'based_on_revision' => $v1a_prev0, 'options' => [ 'disable_header' => 'maybe' ] ], 'ys_mcp_blocksy_invalid_value', 'disable_header' );
	$v1a_neg( '[3] 單篇設定：revision 過期拒收', 'blocksy-post-options-update', [ 'post_id' => (int) $v1a_page, 'based_on_revision' => str_repeat( 'c', 64 ), 'options' => [ 'disable_header' => 'yes' ] ], 'ys_mcp_revision_stale' );

	// ─── 4 草稿（頁首按鈕＋社群、調色盤、頁尾版權）───
	$v1a_add_to_header = static function ( array $hp, array $ids ): array {
		$section = $hp['sections'][0];
		// 站上的頁首已經擺了的元件不再加（同一個裝置擺兩次會被拒收）；沒擺的才加到中間列開頭。
		$placed = [];
		foreach ( $section['desktop'] as $row ) {
			foreach ( (array) ( $row['placements'] ?? [] ) as $pl ) {
				$placed = array_merge( $placed, array_map( 'strval', (array) ( $pl['items'] ?? [] ) ) );
			}
		}
		$ids = array_values( array_diff( $ids, $placed ) );
		foreach ( $section['desktop'] as $ri => $row ) {
			if ( 'middle-row' !== ( $row['id'] ?? '' ) ) {
				continue;
			}
			foreach ( $row['placements'] as $pi => $pl ) {
				if ( 'start' === ( $pl['id'] ?? '' ) ) {
					$hp['sections'][0]['desktop'][ $ri ]['placements'][ $pi ]['items'] = array_values( array_merge( (array) $pl['items'], $ids ) );
				}
			}
		}
		return $hp;
	};
	$v1a_hp_new = $v1a_add_to_header( $v1a_hp, [ 'button', 'socials' ] );
	$v1a_bi     = $v1a_find_item( $v1a_hp_new['sections'][0], 'button' );
	if ( null === $v1a_bi ) {
		$v1a_hp_new['sections'][0]['items'][] = [
			'id'     => 'button',
			'values' => [ 'header_button_text' => 'ysmcp03 按鈕', 'header_button_link' => 'https://example.com/ysmcp03' ],
		];
	} else {
		$v1a_hp_new['sections'][0]['items'][ $v1a_bi ]['values']['header_button_text'] = 'ysmcp03 按鈕';
		$v1a_hp_new['sections'][0]['items'][ $v1a_bi ]['values']['header_button_link'] = 'https://example.com/ysmcp03';
	}
	$v1a_fp_new = $v1a_set_copyright( $v1a_fp, '<p>ysmcp03 版權 © example.com</p>' );
	$v1a_draft  = null;
	$v1a_try(
		'[4] 一份草稿：頁首加按鈕與社群、改按鈕文字、改調色盤、改頁尾版權；回預覽網址與逐鍵差異',
		static function () use ( $v1a_call, $v1a_rev0, $v1a_hp_new, $v1a_fp_new, $v1a_good_palette, &$v1a_draft ) {
			$r = $v1a_call(
				40,
				'blocksy-changeset-draft',
				[
					'based_on_revision' => $v1a_rev0,
					'settings'          => [
						'header_placements' => $v1a_hp_new,
						'colorPalette'      => $v1a_good_palette,
						'footer_placements' => $v1a_fp_new,
					],
				]
			);
			if ( $r['error'] ) {
				return $r['text'];
			}
			$d         = $r['data'];
			$v1a_draft = $d;
			if ( ! wp_is_uuid( (string) ( $d['changeset_uuid'] ?? '' ) ) || ! preg_match( '/^[a-f0-9]{64}$/', (string) ( $d['changeset_revision'] ?? '' ) ) ) {
				return '沒有 uuid 或 changeset_revision：' . $r['text'];
			}
			if ( false === strpos( (string) ( $d['preview_url'] ?? '' ), 'customize.php?changeset_uuid=' . $d['changeset_uuid'] ) || false === strpos( (string) ( $d['front_preview_url'] ?? '' ), 'customize_changeset_uuid=' . $d['changeset_uuid'] ) ) {
				return '預覽網址不對：' . $r['text'];
			}
			$keys = array_column( (array) ( $d['settings'] ?? [] ), 'setting' );
			sort( $keys );
			if ( [ 'colorPalette', 'footer_placements', 'header_placements' ] !== $keys ) {
				return '差異的鍵：' . implode( ',', $keys );
			}
			$flat = wp_json_encode( $d['settings'], JSON_UNESCAPED_UNICODE );
			return false !== strpos( (string) $flat, '#123456' ) && false !== strpos( (string) $flat, 'ysmcp03 按鈕' ) ? true : '差異沒有新值：' . mb_substr( (string) $flat, 0, 600 );
		}
	);
	$v1a_uuid = (string) ( $v1a_draft['changeset_uuid'] ?? '' );
	$v1a_try(
		'[4] 草稿是 customize_changeset（draft），站上設定沒變',
		static function () use ( $wpdb, $v1a_uuid, $v1a_theme_rev, $v1a_rev0 ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT ID, post_status, post_content FROM {$wpdb->posts} WHERE post_type = 'customize_changeset' AND post_name = %s", $v1a_uuid ), ARRAY_A ); // phpcs:ignore WordPress.DB
			if ( ! is_array( $row ) || 'draft' !== $row['post_status'] ) {
				return '沒有草稿：' . wp_json_encode( $row );
			}
			$data = json_decode( (string) $row['post_content'], true );
			$ss   = get_stylesheet();
			if ( ! isset( $data[ $ss . '::header_placements' ]['value'], $data[ $ss . '::colorPalette' ]['value'], $data[ $ss . '::footer_placements' ]['value'] ) || 'theme_mod' !== ( $data[ $ss . '::colorPalette' ]['type'] ?? '' ) ) {
				return '草稿內容格式不對：' . mb_substr( (string) $row['post_content'], 0, 400 );
			}
			return $v1a_rev0 === $v1a_theme_rev() ? true : '站上的主題設定被改了';
		}
	);
	$v1a_try(
		'[4] blocksy-changeset-get：逐鍵差異、revision、預覽網址',
		static function () use ( $v1a_call, $v1a_uuid, &$v1a_draft ) {
			$r = $v1a_call( 41, 'blocksy-changeset-get', [ 'changeset_uuid' => $v1a_uuid ] );
			$d = $r['data'] ?? [];
			return ! $r['error'] && ( $d['changeset_revision'] ?? '' ) === ( $v1a_draft['changeset_revision'] ?? '-' ) && 'draft' === ( $d['status'] ?? '' ) && 3 === count( (array) ( $d['settings'] ?? [] ) ) ? true : $r['text'];
		}
	);
	$v1a_try(
		'[4] 更新草稿：changeset_revision 不對就拒收',
		static function () use ( $v1a_call, $v1a_uuid, $v1a_rev0, $v1a_good_palette ) {
			$r = $v1a_call( 42, 'blocksy-changeset-draft', [ 'based_on_revision' => $v1a_rev0, 'changeset_uuid' => $v1a_uuid, 'changeset_revision' => str_repeat( 'd', 64 ), 'settings' => [ 'colorPalette' => $v1a_good_palette ] ] );
			return $r['error'] && 'ys_mcp_revision_stale' === $r['code'] ? true : $r['text'];
		}
	);
	$v1a_try(
		'[4] 更新草稿：改同一份（調色盤再改一色），差異合併',
		static function () use ( $v1a_call, $v1a_uuid, $v1a_rev0, $v1a_good_palette, &$v1a_draft ) {
			$p                    = $v1a_good_palette;
			$p['color3']['color'] = 'var(--theme-palette-color-1)';
			$r                    = $v1a_call( 43, 'blocksy-changeset-draft', [ 'based_on_revision' => $v1a_rev0, 'changeset_uuid' => $v1a_uuid, 'changeset_revision' => (string) ( $v1a_draft['changeset_revision'] ?? '' ), 'settings' => [ 'colorPalette' => $p ] ] );
			if ( $r['error'] ) {
				return $r['text'];
			}
			$v1a_draft = $r['data'];
			return $v1a_uuid === ( $r['data']['changeset_uuid'] ?? '' ) && 3 === count( (array) ( $r['data']['settings'] ?? [] ) ) && false !== strpos( (string) wp_json_encode( $r['data']['settings'] ), 'var(--theme-palette-color-1)' ) ? true : $r['text'];
		}
	);
	$v1a_fetch = static function ( string $url ): ?string {
		$res = wp_remote_get(
			$url,
			[
				'timeout'   => 25,
				'sslverify' => false,
				'headers'   => [ 'Cache-Control' => 'no-cache' ],
			]
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}
		return (string) wp_remote_retrieve_body( $res );
	};
	$v1a_front = add_query_arg( 'ysmcp03', (string) time(), home_url( '/' ) );
	$v1a_html0 = $v1a_fetch( $v1a_front );
	if ( null === $v1a_html0 ) {
		$v1a_skipped( '[4] 匿名開前台預覽網址看得到草稿', '本機連不到自己的網站（loopback）' );
	} else {
		$v1a_try(
			'[4] 匿名開前台預覽網址看得到草稿（按鈕文字、版權）；前台本身沒變',
			static function () use ( $v1a_fetch, $v1a_draft, $v1a_html0 ) {
				$html = $v1a_fetch( (string) ( $v1a_draft['front_preview_url'] ?? '' ) );
				if ( null === $html ) {
					return '預覽網址打不開';
				}
				if ( false === strpos( $html, 'ysmcp03 按鈕' ) || false === strpos( $html, 'ysmcp03 版權' ) ) {
					return '預覽裡沒有草稿的內容';
				}
				return false === strpos( $v1a_html0, 'ysmcp03 按鈕' ) ? true : '前台本身已經有草稿內容';
			}
		);
	}

	// ─── 5 發布 ───
	$v1a_pub_args = static fn(): array => [ 'changeset_uuid' => $v1a_uuid, 'changeset_revision' => (string) ( $v1a_draft['changeset_revision'] ?? '' ) ];
	$v1a_pub1     = null;
	$v1a_try(
		'[5] 發布：授權設要核准時開核准單、沒核准不發布',
		static function () use ( $v1a_call, $v1a_pub_args, $v1a_theme_rev, $v1a_rev0, &$v1a_pub1 ) {
			$r        = $v1a_call( 50, 'blocksy-changeset-publish', $v1a_pub_args() );
			$v1a_pub1 = $r;
			if ( ! $r['error'] || $r['approval'] <= 0 ) {
				return '沒有開核准單：' . $r['text'];
			}
			$row = YSApprovalRepository::find( $r['approval'] );
			if ( ! is_array( $row ) || false === mb_strpos( (string) $row['human_preview'], 'colorPalette' ) ) {
				return '核准單沒有預覽';
			}
			return $v1a_rev0 === $v1a_theme_rev() ? true : '沒核准就改了站上設定';
		}
	);
	$v1a_backup1 = 0;
	$v1a_try(
		'[5] 核准後發布：存快照、逐鍵讀回、草稿不再是 draft',
		static function () use ( $v1a_call, $v1a_pub_args, $v1a_approve, &$v1a_pub1, &$v1a_backup1, $wpdb, $v1a_uuid, $v1a_backups_tbl ) {
			if ( ! is_array( $v1a_pub1 ) || $v1a_pub1['approval'] <= 0 ) {
				return '前一步沒有核准單';
			}
			$v1a_approve( $v1a_pub1['approval'] );
			$r = $v1a_call( 51, 'blocksy-changeset-publish', $v1a_pub_args() + [ YSToolCatalog::APPROVAL_ARG => $v1a_pub1['approval'] ] );
			if ( $r['error'] ) {
				return $r['text'];
			}
			$v1a_backup1 = (int) ( $r['data']['backup_id'] ?? 0 );
			if ( $v1a_backup1 <= 0 || 'ok' !== ( $r['data']['readback'] ?? '' ) ) {
				return '沒有快照或讀回不 ok：' . $r['text'];
			}
			$bk = $wpdb->get_row( $wpdb->prepare( "SELECT post_id, model FROM {$v1a_backups_tbl} WHERE id = %d", $v1a_backup1 ), ARRAY_A ); // phpcs:ignore WordPress.DB
			if ( ! is_array( $bk ) || 0 !== (int) $bk['post_id'] || 'appearance' !== $bk['model'] ) {
				return '快照列不對：' . wp_json_encode( $bk );
			}
			$status = $wpdb->get_var( $wpdb->prepare( "SELECT post_status FROM {$wpdb->posts} WHERE post_type = 'customize_changeset' AND post_name = %s", $v1a_uuid ) ); // phpcs:ignore WordPress.DB
			return 'draft' !== $status ? true : '草稿還是 draft';
		}
	);
	$v1a_try(
		'[5] 站上的值變了：按鈕與社群擺上頁首、按鈕文字、調色盤、版權文字',
		static function () use ( $v1a_hp_new, $v1a_fp_new ) {
			$hp = get_theme_mod( 'header_placements' );
			$fp = get_theme_mod( 'footer_placements' );
			$cp = get_theme_mod( 'colorPalette' );
			if ( wp_json_encode( $hp ) !== wp_json_encode( $v1a_hp_new ) ) {
				return 'header_placements 跟草稿不一樣';
			}
			if ( wp_json_encode( $fp ) !== wp_json_encode( $v1a_fp_new ) ) {
				return 'footer_placements 跟草稿不一樣';
			}
			return '#123456' === ( $cp['color2']['color'] ?? '' ) && 'var(--theme-palette-color-1)' === ( $cp['color3']['color'] ?? '' ) ? true : '調色盤沒變：' . wp_json_encode( $cp );
		}
	);
	// Blocksy 把調色盤等動態樣式寫成 uploads/blocksy/css/global.css；發布、還原後要用新的值重產（不能用同一個程序裡讀過的舊值）。
	$v1a_css_file = static function (): ?string {
		$dir  = wp_upload_dir();
		$file = trailingslashit( (string) ( $dir['basedir'] ?? '' ) ) . 'blocksy/css/global.css';
		clearstatcache( true, $file );
		return is_readable( $file ) ? (string) file_get_contents( $file ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	};
	$v1a_css_color = static function ( string $css, string $slot ): string {
		return preg_match( '/--theme-palette-' . preg_quote( $slot, '/' ) . '\s*:\s*([^;]+);/i', $css, $m ) ? strtolower( trim( $m[1] ) ) : '';
	};
	if ( null === $v1a_css_file() ) {
		$v1a_skipped( '[5] 主題的動態樣式檔跟著重產', '這個站的 Blocksy 沒有用樣式檔（global.css 不存在）' );
	} else {
		$v1a_try(
			'[5] 主題的動態樣式檔跟著重產：global.css 的調色盤是發布後的顏色',
			static function () use ( $v1a_css_file, $v1a_css_color ) {
				$got = $v1a_css_color( (string) $v1a_css_file(), 'color-2' );
				return '#123456' === $got ? true : 'global.css 的 color-2 還是 ' . $got;
			}
		);
	}
	if ( null !== $v1a_html0 ) {
		$v1a_try(
			'[5] 前台看得到發布後的按鈕文字與版權',
			static function () use ( $v1a_fetch ) {
				$html = $v1a_fetch( add_query_arg( 'ysmcp03', 'p' . time(), home_url( '/' ) ) );
				return null !== $html && false !== strpos( $html, 'ysmcp03 按鈕' ) && false !== strpos( $html, 'ysmcp03 版權' ) ? true : '前台沒有發布後的內容';
			}
		);
	}
	$v1a_try(
		'[5] 已發布的草稿不能再發布或丟棄',
		static function () use ( $v1a_call, $v1a_pub_args ) {
			$r = $v1a_call( 52, 'blocksy-changeset-discard', $v1a_pub_args() );
			return $r['error'] ? true : '丟棄了已發布的草稿：' . $r['text'];
		}
	);
	// 同一個鍵的另一份草稿：另一份先發布後變成過期。1.4.0：這一項把發布授權暫時改成自動，先發布的那份直接發布（不開單）。
	$v1a_try(
		'[5] 授權設自動時直接發布（1.4.0：不開核准單、照樣存快照與逐鍵讀回）；兩份草稿改同一個鍵：先發布一份，另一份發布時拒收（過期）',
		static function () use ( $v1a_call, $v1a_theme_rev, &$v1a_created ) {
			$rev = $v1a_theme_rev();
			$cp  = get_theme_mod( 'colorPalette' );
			$a   = $cp;
			$b   = $cp;
			$a['color4']['color'] = '#0a0a0a';
			$b['color4']['color'] = '#0b0b0b';
			$ra = $v1a_call( 53, 'blocksy-changeset-draft', [ 'based_on_revision' => $rev, 'settings' => [ 'colorPalette' => $a ] ] );
			$rb = $v1a_call( 54, 'blocksy-changeset-draft', [ 'based_on_revision' => $rev, 'settings' => [ 'colorPalette' => $b ] ] );
			if ( $ra['error'] || $rb['error'] ) {
				return $ra['text'] . ' / ' . $rb['text'];
			}
			$args_a = [ 'changeset_uuid' => $ra['data']['changeset_uuid'], 'changeset_revision' => $ra['data']['changeset_revision'] ];
			$args_b = [ 'changeset_uuid' => $rb['data']['changeset_uuid'], 'changeset_revision' => $rb['data']['changeset_revision'] ];
			YSGrantRepository::set( $v1a_created['agent'], 'ys-mcp/blocksy-changeset-publish', 'auto', YSGrantRepository::SET_BY_ADMIN );
			YSRequestContext::set( YSAgentRepository::find( $v1a_created['agent'] ), '127.0.0.1' );
			try {
				$pa = $v1a_call( 55, 'blocksy-changeset-publish', $args_a );
			} finally {
				YSGrantRepository::set( $v1a_created['agent'], 'ys-mcp/blocksy-changeset-publish', 'approval', YSGrantRepository::SET_BY_ADMIN );
				YSRequestContext::set( YSAgentRepository::find( $v1a_created['agent'] ), '127.0.0.1' );
			}
			if ( $pa['error'] || $pa['approval'] > 0 ) {
				return '授權自動卻沒有直接發布：' . $pa['text'];
			}
			if ( (int) ( $pa['data']['backup_id'] ?? 0 ) <= 0 || 'ok' !== ( $pa['data']['readback'] ?? '' ) ) {
				return '直接發布沒有快照或讀回不 ok：' . $pa['text'];
			}
			$pb = $v1a_call( 57, 'blocksy-changeset-publish', $args_b );
			if ( ! $pb['error'] || 'ys_mcp_revision_stale' !== $pb['code'] ) {
				return '第二份沒有以過期拒收（開單前就要擋）：' . $pb['code'] . ' ' . $pb['text'];
			}
			$d = $v1a_call( 58, 'blocksy-changeset-discard', $args_b );
			return ! $d['error'] && true === ( $d['data']['discarded'] ?? null ) ? true : '丟棄失敗：' . $d['text'];
		}
	);

	// ─── 6 還原 ───
	$v1a_try(
		'[6] 還原（一定要核准）：回到第一次發布前，站上設定跟測前一樣',
		static function () use ( $v1a_call, $v1a_approve, &$v1a_backup1, $v1a_before ) {
			$list = $v1a_call( 60, 'blocksy-changeset-get', [] );
			$rev  = '';
			foreach ( (array) ( $list['data']['backups'] ?? [] ) as $b ) {
				if ( (int) ( $b['backup_id'] ?? 0 ) === $v1a_backup1 ) {
					$rev = (string) ( $b['restore_revision'] ?? '' );
				}
			}
			if ( '' === $rev ) {
				return '備份清單裡沒有第一次發布的快照：' . $list['text'];
			}
			$args = [ 'backup_id' => $v1a_backup1, 'based_on_revision' => $rev ];
			$bad  = $v1a_call( 61, 'blocksy-restore', [ 'backup_id' => $v1a_backup1, 'based_on_revision' => str_repeat( 'e', 64 ) ] );
			if ( ! $bad['error'] || 'ys_mcp_revision_stale' !== $bad['code'] ) {
				return 'revision 不對沒有拒收：' . $bad['text'];
			}
			$r1 = $v1a_call( 62, 'blocksy-restore', $args );
			if ( ! $r1['error'] || $r1['approval'] <= 0 ) {
				return '還原沒有開核准單：' . $r1['text'];
			}
			// 第一次發布之後，第二份草稿又改了 colorPalette：核准單要用紅色列標出來（R3）。
			$row  = YSApprovalRepository::find( $r1['approval'] );
			$pv   = is_array( $row ) ? json_decode( (string) $row['human_preview'], true ) : null;
			$reds = array_filter( (array) ( $pv['rows'] ?? [] ), static fn( $x ) => is_array( $x ) && 'danger' === ( $x['tone'] ?? '' ) && false !== mb_strpos( (string) ( $x['label'] ?? '' ) . (string) ( $x['value'] ?? '' ), 'colorPalette' ) );
			if ( [] === $reds ) {
				return '核准單沒有用紅色列標出發布後被改過的 colorPalette：' . wp_json_encode( $pv['rows'] ?? null, JSON_UNESCAPED_UNICODE );
			}
			$v1a_approve( $r1['approval'] );
			$r2 = $v1a_call( 63, 'blocksy-restore', $args + [ YSToolCatalog::APPROVAL_ARG => $r1['approval'] ] );
			if ( $r2['error'] || 'ok' !== ( $r2['data']['readback'] ?? '' ) ) {
				return $r2['text'];
			}
			$name = 'theme_mods_' . get_stylesheet();
			$now  = get_option( $name );
			return wp_json_encode( $now ) === wp_json_encode( $v1a_before[ $name ] ) ? true : '還原後的 theme_mods 跟測前不一樣';
		}
	);
	if ( null !== $v1a_css_file() ) {
		$v1a_try(
			'[6] 還原後動態樣式檔也回到原色',
			static function () use ( $v1a_css_file, $v1a_css_color, $v1a_cp ) {
				$want = strtolower( (string) ( $v1a_cp['color2']['color'] ?? '' ) );
				$got  = $v1a_css_color( (string) $v1a_css_file(), 'color-2' );
				return '' !== $want && $want === $got ? true : 'global.css 的 color-2 是 ' . $got . '，測前是 ' . $want;
			}
		);
	}

	// ─── 7 小工具 ───
	$v1a_wdraft = null;
	$v1a_try(
		'[7] 小工具草稿：在 sidebar-1 加一個區塊小工具；站上沒變',
		static function () use ( $v1a_call, $v1a_widgets_rev, &$v1a_wdraft ) {
			$rev = $v1a_widgets_rev();
			$r   = $v1a_call( 70, 'widgets-changeset-draft', [ 'based_on_revision' => $rev, 'ops' => [ [ 'op' => 'add', 'sidebar' => 'sidebar-1', 'content' => '<!-- wp:paragraph --><p>ysmcp03 小工具</p><!-- /wp:paragraph -->', 'position' => 0 ] ] ] );
			if ( $r['error'] ) {
				return $r['text'];
			}
			$v1a_wdraft = $r['data'];
			$sw         = get_option( 'sidebars_widgets' );
			$new_id     = (string) ( $r['data']['added'][0] ?? '' );
			if ( ! preg_match( '/^block-\d+$/', $new_id ) ) {
				return '沒有回新小工具的 id：' . $r['text'];
			}
			return ! in_array( $new_id, (array) ( $sw['sidebar-1'] ?? [] ), true ) && $rev === $v1a_widgets_rev() ? true : '草稿就改到站上了';
		}
	);
	$v1a_try(
		'[7] 小工具：核准後發布 → sidebar-1 最前面是新小工具；還原 → 回到原樣',
		static function () use ( $v1a_call, $v1a_approve, &$v1a_wdraft, $v1a_before ) {
			if ( ! is_array( $v1a_wdraft ) ) {
				return '前一步沒有草稿';
			}
			$args = [ 'changeset_uuid' => $v1a_wdraft['changeset_uuid'], 'changeset_revision' => $v1a_wdraft['changeset_revision'] ];
			$p1   = $v1a_call( 71, 'blocksy-changeset-publish', $args );
			if ( $p1['approval'] <= 0 ) {
				return '沒有開核准單：' . $p1['text'];
			}
			$v1a_approve( $p1['approval'] );
			$p2 = $v1a_call( 72, 'blocksy-changeset-publish', $args + [ YSToolCatalog::APPROVAL_ARG => $p1['approval'] ] );
			if ( $p2['error'] ) {
				return $p2['text'];
			}
			$new_id = (string) $v1a_wdraft['added'][0];
			$sw     = get_option( 'sidebars_widgets' );
			$num    = (int) substr( $new_id, 6 );
			$wb     = get_option( 'widget_block' );
			if ( $new_id !== ( $sw['sidebar-1'][0] ?? '' ) || false === strpos( (string) ( $wb[ $num ]['content'] ?? '' ), 'ysmcp03 小工具' ) ) {
				return '發布後站上沒有新小工具：' . wp_json_encode( $sw['sidebar-1'] ?? null );
			}
			$list = $v1a_call( 73, 'blocksy-changeset-get', [] );
			$rev  = '';
			foreach ( (array) ( $list['data']['backups'] ?? [] ) as $b ) {
				if ( (int) ( $b['backup_id'] ?? 0 ) === (int) ( $p2['data']['backup_id'] ?? -1 ) ) {
					$rev = (string) $b['restore_revision'];
				}
			}
			$ra = [ 'backup_id' => (int) $p2['data']['backup_id'], 'based_on_revision' => $rev ];
			$r1 = $v1a_call( 74, 'blocksy-restore', $ra );
			$v1a_approve( $r1['approval'] );
			$r2 = $v1a_call( 75, 'blocksy-restore', $ra + [ YSToolCatalog::APPROVAL_ARG => $r1['approval'] ] );
			if ( $r2['error'] ) {
				return '還原失敗：' . $r2['text'];
			}
			foreach ( [ 'sidebars_widgets', 'widget_block' ] as $name ) {
				if ( wp_json_encode( get_option( $name, null ) ) !== wp_json_encode( $v1a_before[ $name ] ?? null ) ) {
					return $name . ' 還原後跟測前不一樣';
				}
			}
			return true;
		}
	);
	$v1a_try(
		'[7] 小工具草稿：移動（同區換位置）與刪除後丟棄草稿；站上沒變',
		static function () use ( $v1a_call, $v1a_widgets_rev ) {
			$rev = $v1a_widgets_rev();
			$sw  = get_option( 'sidebars_widgets' );
			$ids = array_values( (array) ( $sw['sidebar-1'] ?? [] ) );
			if ( count( $ids ) < 2 ) {
				return true;
			}
			$r = $v1a_call( 76, 'widgets-changeset-draft', [ 'based_on_revision' => $rev, 'ops' => [ [ 'op' => 'move', 'widget_id' => $ids[0], 'sidebar' => 'sidebar-1', 'position' => 1 ], [ 'op' => 'delete', 'widget_id' => $ids[1] ] ] ] );
			if ( $r['error'] ) {
				return $r['text'];
			}
			$d = $v1a_call( 77, 'blocksy-changeset-discard', [ 'changeset_uuid' => $r['data']['changeset_uuid'], 'changeset_revision' => $r['data']['changeset_revision'] ] );
			return ! $d['error'] && $rev === $v1a_widgets_rev() ? true : $d['text'];
		}
	);

	// ─── 8 單篇設定 ───
	$v1a_try(
		'[8] blocksy-post-options-update：關頁首（yes）→ 再設回預設（null）',
		static function () use ( $v1a_call, $v1a_page ) {
			$rev = (string) ( $v1a_call( 80, 'blocksy-post-options-get', [ 'post_id' => (int) $v1a_page ] )['data']['revision'] ?? '' );
			$r   = $v1a_call( 81, 'blocksy-post-options-update', [ 'post_id' => (int) $v1a_page, 'based_on_revision' => $rev, 'options' => [ 'disable_header' => 'yes', 'content_style' => [ 'desktop' => 'boxed', 'tablet' => 'wide', 'mobile' => 'wide' ] ] ] );
			if ( $r['error'] ) {
				return $r['text'];
			}
			$meta = get_post_meta( (int) $v1a_page, 'blocksy_post_meta_options', true );
			if ( 'yes' !== ( $meta['disable_header'] ?? '' ) || 'boxed' !== ( $meta['content_style']['desktop'] ?? '' ) ) {
				return '沒寫進去：' . wp_json_encode( $meta );
			}
			$r2 = $v1a_call( 82, 'blocksy-post-options-update', [ 'post_id' => (int) $v1a_page, 'based_on_revision' => (string) ( $r['data']['revision'] ?? '' ), 'options' => [ 'disable_header' => null ] ] );
			$m2 = get_post_meta( (int) $v1a_page, 'blocksy_post_meta_options', true );
			return ! $r2['error'] && ! array_key_exists( 'disable_header', (array) $m2 ) ? true : $r2['text'];
		}
	);

	// ─── R 審查修正 ───
	$v1a_store     = \YangSheep\MCP\Tools\Customizer\YSChangesetStore::class;
	$v1a_ctx       = \YangSheep\MCP\Tools\Customizer\YSCustomizerContext::class;
	$v1a_theme_opt = 'theme_mods_' . get_stylesheet();
	$v1a_mods      = static function () use ( $v1a_option_raw, $v1a_theme_opt ): array {
		$raw  = $v1a_option_raw( $v1a_theme_opt );
		$mods = null === $raw ? [] : maybe_unserialize( $raw );
		return is_array( $mods ) ? $mods : [];
	};
	$v1a_cs_row = static function ( string $uuid ) use ( $wpdb ): ?array {
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT ID, post_status, post_content, post_date FROM {$wpdb->posts} WHERE post_type = 'customize_changeset' AND post_name = %s ORDER BY ID DESC LIMIT 1", $uuid ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return is_array( $row ) ? $row : null;
	};
	// 新的主題設定草稿：只改 colorPalette 的 color2。
	$v1a_new_theme_draft = static function ( int $rpc, string $color ) use ( $v1a_call, $v1a_theme_rev, $v1a_mods ): array {
		$cp = $v1a_mods()['colorPalette'] ?? null;
		if ( ! is_array( $cp ) ) {
			throw new \RuntimeException( '讀不到 colorPalette' );
		}
		$cp['color2']['color'] = $color;
		$r                     = $v1a_call( $rpc, 'blocksy-changeset-draft', [ 'based_on_revision' => $v1a_theme_rev(), 'settings' => [ 'colorPalette' => $cp ] ] );
		if ( $r['error'] ) {
			throw new \RuntimeException( '建草稿失敗：' . $r['text'] );
		}
		return $r['data'];
	};
	// 開核准單 → 核准 → 照同樣的參數執行。
	$v1a_publish_approved = static function ( int $rpc, array $args, string $tool = 'blocksy-changeset-publish' ) use ( $v1a_call, $v1a_approve ): array {
		$p1 = $v1a_call( $rpc, $tool, $args );
		if ( $p1['approval'] <= 0 ) {
			return [
				'first' => $p1,
				'final' => $p1,
			];
		}
		$v1a_approve( $p1['approval'] );
		return [
			'first' => $p1,
			'final' => $v1a_call( $rpc + 1, $tool, $args + [ YSToolCatalog::APPROVAL_ARG => $p1['approval'] ] ),
		];
	};
	$v1a_backup_item = static function ( int $backup ) use ( $v1a_call ): array {
		$list = $v1a_call( 100, 'blocksy-changeset-get', [] );
		foreach ( (array) ( $list['data']['backups'] ?? [] ) as $b ) {
			if ( (int) ( $b['backup_id'] ?? 0 ) === $backup ) {
				return (array) $b;
			}
		}
		return [];
	};
	$v1a_preview = static function ( int $approval ): array {
		$row = YSApprovalRepository::find( $approval );
		$p   = is_array( $row ) ? json_decode( (string) $row['human_preview'], true ) : null;
		return is_array( $p ) ? $p : [];
	};
	$v1a_red_rows = static function ( array $preview, string $needle ): array {
		return array_values( array_filter( (array) ( $preview['rows'] ?? [] ), static fn( $x ) => is_array( $x ) && 'danger' === ( $x['tone'] ?? '' ) && false !== mb_strpos( (string) ( $x['label'] ?? '' ) . ' ' . (string) ( $x['value'] ?? '' ), $needle ) ) );
	};
	$v1a_details_backup = static function ( array $r ): int {
		foreach ( (array) ( $r['data']['details'] ?? [] ) as $d ) {
			if ( is_array( $d ) && isset( $d['backup_id'] ) ) {
				return (int) $d['backup_id'];
			}
		}
		return 0;
	};
	// 照核心 _wp_customize_include() 的方式建一個自訂器（customize.php 沒帶 changeset_uuid 時是 false、不開 branching）。
	$v1a_core_manager = static function ( $uuid ): \WP_Customize_Manager {
		$skip = static fn() => [];
		add_filter( 'customize_loaded_components', $skip, PHP_INT_MAX );
		try {
			return new \WP_Customize_Manager(
				[
					'changeset_uuid'     => $uuid,
					'branching'          => false,
					'settings_previewed' => false,
				]
			);
		} finally {
			remove_filter( 'customize_loaded_components', $skip, PHP_INT_MAX );
		}
	};
	// 模擬自訂器的 admin-ajax customize_save（wp_die 改成丟例外、輸出收起來）。
	$v1a_ajax_save = static function ( string $uuid, string $status ) use ( $v1a_core_manager ): array {
		global $wp_customize;
		$prev         = $wp_customize;
		$wp_customize = $v1a_core_manager( $uuid ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$_POST['customize_changeset_status'] = $status; // phpcs:ignore WordPress.Security.NonceVerification
		$doing = static fn() => true;
		$die   = static fn() => static function () {
			throw new \RuntimeException( 'ysmcp03-ajax-die' );
		};
		add_filter( 'wp_doing_ajax', $doing, PHP_INT_MAX );
		add_filter( 'wp_die_ajax_handler', $die, PHP_INT_MAX );
		ob_start();
		$died  = false;
		$other = null;
		try {
			do_action( 'wp_ajax_customize_save' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllNames.NonPrefixedHooknameFound
		} catch ( \Throwable $e ) {
			if ( 'ysmcp03-ajax-die' === $e->getMessage() ) {
				$died = true;
			} else {
				$other = $e;
			}
		}
		$out = (string) ob_get_clean();
		remove_filter( 'wp_doing_ajax', $doing, PHP_INT_MAX );
		remove_filter( 'wp_die_ajax_handler', $die, PHP_INT_MAX );
		unset( $_POST['customize_changeset_status'] );
		$wp_customize = $prev; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		if ( $other instanceof \Throwable ) {
			throw $other;
		}
		$json = json_decode( $out, true );
		return [
			'died' => $died,
			'json' => is_array( $json ) ? $json : null,
			'raw'  => $out,
		];
	};
	$v1a_same_mods = static function ( ?string $a, ?string $b ): bool {
		return wp_json_encode( null === $a ? null : maybe_unserialize( $a ) ) === wp_json_encode( null === $b ? null : maybe_unserialize( $b ) );
	};
	$v1a_orig_c2 = strtolower( (string) ( $v1a_before[ $v1a_theme_opt ]['colorPalette']['color2']['color'] ?? '' ) );

	// R1：自訂器不自動接上 YS 草稿；從 preview_url 打開時不能發布或存檔。
	$v1a_y      = $v1a_new_theme_draft( 110, '#2b2b2b' );
	$v1a_y_uuid = (string) $v1a_y['changeset_uuid'];
	$v1a_try(
		'[R1] 最新的未發布草稿是 YS 的：「外觀 → 自訂」（沒帶 changeset_uuid）開一份新的，不接上 YS 草稿',
		static function () use ( $v1a_core_manager, $v1a_y_uuid ) {
			$m = $v1a_core_manager( false );
			$u = $m->changeset_uuid();
			return $u !== $v1a_y_uuid && null === $m->changeset_post_id() ? true : '接上了 YS 草稿 ' . $u;
		}
	);
	// 別人在自訂器存的草稿（比 YS 草稿新）：核心照原本的行為接上它。
	$v1a_f_uuid = wp_generate_uuid4();
	$v1a_f_made = wp_insert_post(
		[
			'post_type'    => 'customize_changeset',
			'post_status'  => 'draft',
			'post_name'    => $v1a_f_uuid,
			'post_title'   => 'ysmcp03-110a-foreign',
			'post_content' => '{}',
			'post_date'    => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', time() + 120 ) ),
		],
		true
	);
	if ( is_wp_error( $v1a_f_made ) ) {
		throw new \RuntimeException( '建立別人的草稿失敗：' . $v1a_f_made->get_error_message() );
	}
	$v1a_f_id = (int) $v1a_f_made;
	$v1a_try(
		'[R1] 對照：最新的未發布草稿是別人的，自訂器照核心原本的行為接上它',
		static function () use ( $v1a_core_manager, $v1a_f_uuid ) {
			$m = $v1a_core_manager( false );
			return $v1a_f_uuid === $m->changeset_uuid() ? true : '沒有接上別人的草稿：' . $m->changeset_uuid();
		}
	);
	// 別人的草稿改成一天前（之後的測項不受影響）。
	$wpdb->update( $wpdb->posts, [ 'post_date' => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) ], [ 'ID' => $v1a_f_id ] ); // phpcs:ignore WordPress.DB
	clean_post_cache( $v1a_f_id );
	foreach ( [ 'publish', 'future', 'draft' ] as $v1a_status ) {
		$v1a_try(
			'[R1] 在自訂器對 YS 草稿送出 ' . $v1a_status . '：伺服器拒收（ys_mcp_pending_draft）、草稿還是 draft、站上沒變',
			static function () use ( $v1a_ajax_save, $v1a_y_uuid, $v1a_status, $v1a_cs_row, $v1a_option_raw, $v1a_theme_opt, $v1a_same_mods ) {
				$before = $v1a_option_raw( $v1a_theme_opt );
				$r      = $v1a_ajax_save( $v1a_y_uuid, $v1a_status );
				$row    = $v1a_cs_row( $v1a_y_uuid );
				if ( ! $r['died'] || ! is_array( $r['json'] ) || false !== ( $r['json']['success'] ?? null ) || 'ys_mcp_pending_draft' !== ( $r['json']['data']['code'] ?? '' ) ) {
					return '沒有拒收：' . mb_substr( $r['raw'], 0, 300 );
				}
				if ( false === mb_strpos( (string) ( $r['json']['data']['message'] ?? '' ), 'MCP' ) ) {
					return '訊息沒說要用 MCP 發布：' . mb_substr( $r['raw'], 0, 300 );
				}
				if ( 'draft' !== ( $row['post_status'] ?? '' ) ) {
					return '草稿狀態變成 ' . (string) ( $row['post_status'] ?? '（沒有）' );
				}
				return $v1a_same_mods( $before, $v1a_option_raw( $v1a_theme_opt ) ) ? true : '站上的主題設定被改了';
			}
		);
	}
	$v1a_try(
		'[R1] 對照：別人的草稿不是 YS MCP 擋的（照核心處理）',
		static function () use ( $v1a_ajax_save, $v1a_f_uuid ) {
			$r = $v1a_ajax_save( $v1a_f_uuid, 'publish' );
			return $r['died'] && 'ys_mcp_pending_draft' !== ( $r['json']['data']['code'] ?? '' ) ? true : '被擋了：' . mb_substr( $r['raw'], 0, 300 );
		}
	);
	$v1a_try(
		'[R1] 從 preview_url 打開 YS 草稿：自訂器顯示「外觀草稿，請用 MCP 發布」提示、攔下發布與存檔（前端腳本）；別人的草稿不加',
		static function () use ( $v1a_core_manager, $v1a_y_uuid, $v1a_f_uuid ) {
			$js = \YangSheep\MCP\Tools\Customizer\YSCustomizerGuard::script_for( $v1a_core_manager( $v1a_y_uuid ) );
			// 1.4.0：發布不一定要核准，提示改成「外觀草稿，請用 MCP 發布」（YSCustomizerGuard::NOTICE）。
			foreach ( [ '這是 YS MCP 的外觀草稿，請用 MCP 發布', 'api.previewer.save', 'requestChangesetUpdate', '#save' ] as $want ) {
				if ( false === mb_strpos( $js, $want ) ) {
					return '腳本沒有：' . $want;
				}
			}
			$none = \YangSheep\MCP\Tools\Customizer\YSCustomizerGuard::script_for( $v1a_core_manager( $v1a_f_uuid ) );
			return '' === $none ? true : '別人的草稿也加了提示';
		}
	);

	// R2：條件式寫入（CAS）。
	$v1a_try(
		'[R2] 草稿更新是條件式寫入：檢查之後、寫入之前被別人改過 → 拒收（ys_mcp_revision_stale），別人的內容沒被蓋掉',
		static function () use ( $wpdb, $v1a_store, $v1a_ctx, $v1a_y_uuid, $v1a_cs_row ) {
			$found = $v1a_store::find( $v1a_y_uuid );
			if ( is_wp_error( $found ) ) {
				return $found->get_error_message();
			}
			$manager = $v1a_ctx::manager();
			if ( is_wp_error( $manager ) ) {
				return $manager->get_error_message();
			}
			$old_rev = $v1a_store::revision( $found['post'] );
			$key     = get_stylesheet() . '::colorPalette';
			$other   = $found['data'];
			$other[ $key ]['value']['color2']['color'] = '#3b3b3b';
			$wpdb->update( $wpdb->posts, [ 'post_content' => (string) wp_json_encode( $other, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) ], [ 'ID' => (int) $found['post']->ID ] ); // phpcs:ignore WordPress.DB
			clean_post_cache( (int) $found['post']->ID );
			$mine = $found['data'];
			$mine[ $key ]['value']['color2']['color'] = '#4c4c4c';
			$r   = $v1a_store::save( $manager, $found['post'], $mine, $found['meta'], $old_rev );
			$row = $v1a_cs_row( $v1a_y_uuid );
			if ( ! is_wp_error( $r ) || 'ys_mcp_revision_stale' !== $r->get_error_code() ) {
				return '沒有拒收（' . ( is_wp_error( $r ) ? $r->get_error_code() : '存進去了' ) . '）';
			}
			return false !== strpos( (string) $row['post_content'], '#3b3b3b' ) && false === strpos( (string) $row['post_content'], '#4c4c4c' ) ? true : '別人的內容被蓋掉了';
		}
	);
	$v1a_try(
		'[R2] 帶最新的 changeset_revision 照樣可以更新草稿',
		static function () use ( $v1a_call, $v1a_y_uuid, $v1a_mods, $v1a_theme_rev, $v1a_cs_row ) {
			$cur = $v1a_call( 111, 'blocksy-changeset-get', [ 'changeset_uuid' => $v1a_y_uuid ] );
			$cp  = $v1a_mods()['colorPalette'];
			$cp['color2']['color'] = '#4d4d4d';
			$r   = $v1a_call( 112, 'blocksy-changeset-draft', [ 'based_on_revision' => $v1a_theme_rev(), 'changeset_uuid' => $v1a_y_uuid, 'changeset_revision' => (string) ( $cur['data']['changeset_revision'] ?? '' ), 'settings' => [ 'colorPalette' => $cp ] ] );
			if ( $r['error'] ) {
				return $r['text'];
			}
			$row = $v1a_cs_row( $v1a_y_uuid );
			return hash( 'sha256', (string) $row['post_content'] ) === ( $r['data']['changeset_revision'] ?? '' ) && false !== strpos( (string) $row['post_content'], '#4d4d4d' ) ? true : '回的 changeset_revision 跟存進去的對不上';
		}
	);
	$v1a_try(
		'[R2] 發布前先鎖住草稿（draft → pending，內容雜湊要等於核准的 revision）；雜湊不對或已經鎖住就鎖不到',
		static function () use ( $v1a_store, $v1a_y_uuid, $v1a_cs_row ) {
			$row = $v1a_cs_row( $v1a_y_uuid );
			$id  = (int) $row['ID'];
			$rev = hash( 'sha256', (string) $row['post_content'] );
			if ( $v1a_store::claim( $id, str_repeat( 'f', 64 ) ) ) {
				$v1a_store::release( $id );
				return '雜湊不對也鎖到了';
			}
			if ( 'draft' !== ( $v1a_cs_row( $v1a_y_uuid )['post_status'] ?? '' ) ) {
				return '沒鎖到卻改了狀態';
			}
			if ( ! $v1a_store::claim( $id, $rev ) ) {
				return '雜湊對了卻鎖不到（SQL 的 SHA2 跟 PHP 的 sha256 對不上？）';
			}
			$locked = (string) ( $v1a_cs_row( $v1a_y_uuid )['post_status'] ?? '' );
			$again  = $v1a_store::claim( $id, $rev );
			$v1a_store::release( $id );
			$back = (string) ( $v1a_cs_row( $v1a_y_uuid )['post_status'] ?? '' );
			return 'pending' === $locked && ! $again && 'draft' === $back ? true : "locked={$locked} again=" . var_export( $again, true ) . " back={$back}";
		}
	);
	$v1a_try(
		'[R2] 核准之後、核心發布之前草稿被改：發現實際發布的內容跟核准的不同 → 自動還原快照、回 ys_mcp_publish_mismatch（附 backup_id）',
		static function () use ( $wpdb, $v1a_call, $v1a_approve, $v1a_y_uuid, $v1a_cs_row, $v1a_option_raw, $v1a_theme_opt, $v1a_same_mods, $v1a_details_backup, $v1a_css_file, $v1a_css_color, $v1a_orig_c2 ) {
			$cur  = $v1a_call( 120, 'blocksy-changeset-get', [ 'changeset_uuid' => $v1a_y_uuid ] );
			$args = [
				'changeset_uuid'     => $v1a_y_uuid,
				'changeset_revision' => (string) ( $cur['data']['changeset_revision'] ?? '' ),
			];
			$p1   = $v1a_call( 121, 'blocksy-changeset-publish', $args );
			if ( $p1['approval'] <= 0 ) {
				return '沒開核准單：' . $p1['text'];
			}
			$v1a_approve( $p1['approval'] );
			$before   = $v1a_option_raw( $v1a_theme_opt );
			$row      = $v1a_cs_row( $v1a_y_uuid );
			$id       = (int) $row['ID'];
			$tampered = json_decode( (string) $row['post_content'], true );
			$tampered[ get_stylesheet() . '::colorPalette' ]['value']['color2']['color'] = '#5e5e5e';
			$tbl   = YSContentBackups::table();
			$fired = false;
			// 發布流程存快照（寫入備份表）的那一刻，模擬另一條路徑改了草稿。
			$hook = static function ( $sql ) use ( &$fired, $wpdb, $id, $tampered, $tbl ) {
				if ( ! $fired && is_string( $sql ) && 0 === stripos( ltrim( $sql ), 'INSERT INTO `' . $tbl . '`' ) ) {
					$fired = true;
					$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_content = %s WHERE ID = %d", (string) wp_json_encode( $tampered, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ), $id ) ); // phpcs:ignore WordPress.DB
					clean_post_cache( $id );
				}
				return $sql;
			};
			add_filter( 'query', $hook );
			try {
				$p2 = $v1a_call( 122, 'blocksy-changeset-publish', $args + [ YSToolCatalog::APPROVAL_ARG => $p1['approval'] ] );
			} finally {
				remove_filter( 'query', $hook );
			}
			if ( ! $fired ) {
				return '模擬沒有觸發（沒有存快照？）：' . $p2['text'];
			}
			if ( ! $p2['error'] || 'ys_mcp_publish_mismatch' !== $p2['code'] ) {
				return '錯誤碼 ' . $p2['code'] . '：' . $p2['text'];
			}
			$bk = $v1a_details_backup( $p2 );
			if ( $bk <= 0 || false === mb_strpos( $p2['text'], '#' . $bk ) ) {
				return '沒附快照 ID：' . $p2['text'];
			}
			wp_cache_delete( 'alloptions', 'options' );
			if ( ! $v1a_same_mods( $before, $v1a_option_raw( $v1a_theme_opt ) ) ) {
				return '站上的主題設定沒有還原（color2＝' . (string) ( maybe_unserialize( (string) $v1a_option_raw( $v1a_theme_opt ) )['colorPalette']['color2']['color'] ?? '' ) . '）';
			}
			$css = $v1a_css_file();
			return null === $css || $v1a_orig_c2 === $v1a_css_color( $css, 'color-2' ) ? true : 'global.css 的 color-2 是 ' . $v1a_css_color( (string) $css, 'color-2' );
		}
	);

	// R3：還原只還原這次改到的鍵（主題設定）。
	$v1a_b1 = 0;
	$v1a_try(
		'[R3] 發布後別人加了一個主題設定鍵：changeset-get 的 backups[].changed_since 列出它',
		static function () use ( $v1a_new_theme_draft, $v1a_publish_approved, $v1a_backup_item, $v1a_mods, $v1a_theme_opt, &$v1a_b1 ) {
			$d   = $v1a_new_theme_draft( 130, '#5d5d5d' );
			$pub = $v1a_publish_approved( 131, [ 'changeset_uuid' => $d['changeset_uuid'], 'changeset_revision' => $d['changeset_revision'] ] );
			if ( $pub['final']['error'] ) {
				return '發布失敗：' . $pub['final']['text'];
			}
			$v1a_b1 = (int) ( $pub['final']['data']['backup_id'] ?? 0 );
			$mods   = $v1a_mods();
			$mods['ysmcp03_probe'] = 'x';
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( $v1a_theme_opt, 'options' );
			update_option( $v1a_theme_opt, $mods );
			$b = $v1a_backup_item( $v1a_b1 );
			return in_array( 'ysmcp03_probe', (array) ( $b['changed_since'] ?? [] ), true ) ? true : '沒列出：' . wp_json_encode( $b, JSON_UNESCAPED_UNICODE );
		}
	);
	$v1a_try(
		'[R3] 有差異時預設只還原這次草稿改到的鍵：核准單用紅色列標出被別人改過的鍵；colorPalette 回原值、別人加的鍵保留',
		static function () use ( $v1a_call, $v1a_approve, $v1a_backup_item, $v1a_preview, $v1a_red_rows, $v1a_mods, $v1a_before, $v1a_theme_opt, &$v1a_b1 ) {
			$b    = $v1a_backup_item( $v1a_b1 );
			$args = [
				'backup_id'         => $v1a_b1,
				'based_on_revision' => (string) ( $b['restore_revision'] ?? '' ),
			];
			$r1   = $v1a_call( 133, 'blocksy-restore', $args );
			if ( $r1['approval'] <= 0 ) {
				return '沒開核准單：' . $r1['text'];
			}
			if ( [] === $v1a_red_rows( $v1a_preview( $r1['approval'] ), 'ysmcp03_probe' ) ) {
				return '核准單沒有用紅色列標出 ysmcp03_probe：' . wp_json_encode( $v1a_preview( $r1['approval'] )['rows'] ?? null, JSON_UNESCAPED_UNICODE );
			}
			$v1a_approve( $r1['approval'] );
			$r2 = $v1a_call( 134, 'blocksy-restore', $args + [ YSToolCatalog::APPROVAL_ARG => $r1['approval'] ] );
			if ( $r2['error'] ) {
				return $r2['text'];
			}
			$mods = $v1a_mods();
			if ( 'partial' !== ( $r2['data']['mode'] ?? '' ) ) {
				return 'mode 不是 partial：' . $r2['text'];
			}
			if ( 'x' !== ( $mods['ysmcp03_probe'] ?? null ) ) {
				return '別人加的鍵被蓋掉了';
			}
			return wp_json_encode( $mods['colorPalette'] ?? null ) === wp_json_encode( $v1a_before[ $v1a_theme_opt ]['colorPalette'] ?? null ) ? true : 'colorPalette 沒回到原值';
		}
	);
	$v1a_try(
		'[R3] full=true 才整份換回快照（別人加的鍵也一起蓋掉）：主題設定回到測前',
		static function () use ( $v1a_call, $v1a_approve, $v1a_backup_item, $v1a_preview, $v1a_mods, $v1a_before, $v1a_theme_opt, &$v1a_b1 ) {
			$b    = $v1a_backup_item( $v1a_b1 );
			$args = [
				'backup_id'         => $v1a_b1,
				'based_on_revision' => (string) ( $b['restore_revision'] ?? '' ),
				'full'              => true,
			];
			$r1   = $v1a_call( 135, 'blocksy-restore', $args );
			if ( $r1['approval'] <= 0 ) {
				return '沒開核准單：' . $r1['text'];
			}
			if ( false === mb_strpos( (string) wp_json_encode( $v1a_preview( $r1['approval'] ), JSON_UNESCAPED_UNICODE ), '整份' ) ) {
				return '核准單沒寫整份換回';
			}
			$v1a_approve( $r1['approval'] );
			$r2 = $v1a_call( 136, 'blocksy-restore', $args + [ YSToolCatalog::APPROVAL_ARG => $r1['approval'] ] );
			if ( $r2['error'] || 'full' !== ( $r2['data']['mode'] ?? '' ) ) {
				return $r2['text'];
			}
			return wp_json_encode( $v1a_mods() ) === wp_json_encode( $v1a_before[ $v1a_theme_opt ] ) ? true : '主題設定跟測前不一樣';
		}
	);
	$v1a_try(
		'[R3] 小工具也一樣：發布後別人加的 widget_block 其他編號，在預設還原時保留；小工具區回到原樣',
		static function () use ( $v1a_call, $v1a_widgets_rev, $v1a_publish_approved, $v1a_backup_item, $v1a_preview, $v1a_red_rows, $v1a_approve, $v1a_option_raw, $v1a_before ) {
			$r = $v1a_call( 140, 'widgets-changeset-draft', [ 'based_on_revision' => $v1a_widgets_rev(), 'ops' => [ [ 'op' => 'add', 'sidebar' => 'sidebar-1', 'content' => '<!-- wp:paragraph --><p>ysmcp03 R3 小工具</p><!-- /wp:paragraph -->', 'position' => 0 ] ] ] );
			if ( $r['error'] ) {
				return $r['text'];
			}
			$num = (int) substr( (string) $r['data']['added'][0], 6 );
			$pub = $v1a_publish_approved( 141, [ 'changeset_uuid' => $r['data']['changeset_uuid'], 'changeset_revision' => $r['data']['changeset_revision'] ] );
			if ( $pub['final']['error'] ) {
				return '發布失敗：' . $pub['final']['text'];
			}
			$bw    = (int) ( $pub['final']['data']['backup_id'] ?? 0 );
			$other = $num + 50;
			$wb    = maybe_unserialize( (string) $v1a_option_raw( 'widget_block' ) );
			$wb[ $other ] = [ 'content' => '<!-- wp:paragraph --><p>ysmcp03 other</p><!-- /wp:paragraph -->' ];
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'widget_block', 'options' );
			update_option( 'widget_block', $wb );
			$b    = $v1a_backup_item( $bw );
			$args = [
				'backup_id'         => $bw,
				'based_on_revision' => (string) ( $b['restore_revision'] ?? '' ),
			];
			$r1   = $v1a_call( 143, 'blocksy-restore', $args );
			$keep = '';
			if ( $r1['approval'] <= 0 ) {
				$keep = '沒開核准單：' . $r1['text'];
			} elseif ( [] === $v1a_red_rows( $v1a_preview( $r1['approval'] ), 'widget_block[' . $other . ']' ) ) {
				$keep = '核准單沒有用紅色列標出 widget_block[' . $other . ']：' . wp_json_encode( $v1a_preview( $r1['approval'] )['rows'] ?? null, JSON_UNESCAPED_UNICODE );
			} else {
				$v1a_approve( $r1['approval'] );
				$r2 = $v1a_call( 144, 'blocksy-restore', $args + [ YSToolCatalog::APPROVAL_ARG => $r1['approval'] ] );
				$sw = maybe_unserialize( (string) $v1a_option_raw( 'sidebars_widgets' ) );
				$w2 = maybe_unserialize( (string) $v1a_option_raw( 'widget_block' ) );
				if ( $r2['error'] ) {
					$keep = $r2['text'];
				} elseif ( wp_json_encode( $sw ) !== wp_json_encode( $v1a_before['sidebars_widgets'] ?? null ) ) {
					$keep = 'sidebars_widgets 沒回到原樣';
				} elseif ( isset( $w2[ $num ] ) ) {
					$keep = '這次加的小工具還在';
				} elseif ( ! isset( $w2[ $other ] ) ) {
					$keep = '別人加的 widget_block[' . $other . '] 被蓋掉了';
				}
			}
			// 收尾：拿掉模擬的「別人加的」那一筆。
			$w3 = maybe_unserialize( (string) $v1a_option_raw( 'widget_block' ) );
			if ( is_array( $w3 ) && isset( $w3[ $other ] ) && false !== strpos( (string) ( $w3[ $other ]['content'] ?? '' ), 'ysmcp03 other' ) ) {
				unset( $w3[ $other ] );
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'widget_block', 'options' );
				update_option( 'widget_block', $w3 );
			}
			return '' === $keep ? true : $keep;
		}
	);

	// R6：發布中途出錯；R5：共用的 manager 不綁到任何草稿。
	$v1a_z = $v1a_new_theme_draft( 150, '#6e6e6e' );
	$v1a_try(
		'[R6] 發布中途拋出例外：回 ys_mcp_publish_failed、附快照 backup_id；站上沒變時草稿回到 draft',
		static function () use ( $v1a_call, $v1a_approve, $v1a_z, $v1a_cs_row, $v1a_option_raw, $v1a_theme_opt, $v1a_same_mods, $v1a_details_backup ) {
			$args = [
				'changeset_uuid'     => (string) $v1a_z['changeset_uuid'],
				'changeset_revision' => (string) $v1a_z['changeset_revision'],
			];
			$p1   = $v1a_call( 151, 'blocksy-changeset-publish', $args );
			if ( $p1['approval'] <= 0 ) {
				return '沒開核准單：' . $p1['text'];
			}
			$v1a_approve( $p1['approval'] );
			$before = $v1a_option_raw( $v1a_theme_opt );
			$thrown = false;
			$boom   = static function () use ( &$thrown ): void {
				if ( ! $thrown ) {
					$thrown = true;
					throw new \RuntimeException( 'ysmcp03 模擬發布中途出錯' );
				}
			};
			add_action( 'customize_save', $boom, 1 );
			try {
				$p2 = $v1a_call( 152, 'blocksy-changeset-publish', $args + [ YSToolCatalog::APPROVAL_ARG => $p1['approval'] ] );
			} finally {
				remove_action( 'customize_save', $boom, 1 );
			}
			if ( ! $thrown ) {
				return '模擬沒有觸發：' . $p2['text'];
			}
			if ( 'ys_mcp_publish_failed' !== $p2['code'] ) {
				return '錯誤碼 ' . $p2['code'] . '：' . $p2['text'];
			}
			$bk = $v1a_details_backup( $p2 );
			if ( $bk <= 0 || false === mb_strpos( $p2['text'], '#' . $bk ) ) {
				return '沒附快照 ID：' . $p2['text'];
			}
			if ( ! $v1a_same_mods( $before, $v1a_option_raw( $v1a_theme_opt ) ) ) {
				return '站上的主題設定被改了';
			}
			$st = (string) ( $v1a_cs_row( (string) $v1a_z['changeset_uuid'] )['post_status'] ?? '' );
			return 'draft' === $st ? true : '草稿狀態是 ' . $st;
		}
	);
	$v1a_try(
		'[R5] 共用的 manager 沒有綁到任何草稿（發布出錯之後也一樣）',
		static function () use ( $v1a_ctx ) {
			$m = $v1a_ctx::manager();
			if ( is_wp_error( $m ) ) {
				return $m->get_error_message();
			}
			$id = $m->changeset_post_id();
			return null === $id ? true : '綁到了草稿 #' . (int) $id;
		}
	);
	$v1a_try(
		'[R5] 這個請求的全域自訂器綁著別的草稿（網址帶 customize_changeset_uuid）：YS MCP 不借用它',
		static function () use ( $v1a_ctx, $v1a_core_manager, &$v1a_f_uuid, &$v1a_f_id ) {
			global $wp_customize;
			$get   = \Closure::bind( static fn() => self::$manager, null, $v1a_ctx );
			$set   = \Closure::bind(
				static function ( $m ): void {
					self::$manager = $m;
				},
				null,
				$v1a_ctx
			);
			$saved = $get();
			$prev  = $wp_customize;
			$set( null );
			$wp_customize = $v1a_core_manager( $v1a_f_uuid ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			try {
				$m = $v1a_ctx::manager();
			} finally {
				$set( $saved );
				$wp_customize = $prev; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
			if ( is_wp_error( $m ) ) {
				echo '資訊  拒用原文（' . $m->get_error_code() . '）：' . $m->get_error_message() . "\n";
				return true;
			}
			return (int) $m->changeset_post_id() === (int) $v1a_f_id ? '借用了綁著別人草稿的全域自訂器' : true;
		}
	);
	$v1a_try(
		'[R6] 出錯後回到 draft 的草稿可以照常丟棄',
		static function () use ( $v1a_call, $v1a_z ) {
			$cur = $v1a_call( 153, 'blocksy-changeset-get', [ 'changeset_uuid' => (string) $v1a_z['changeset_uuid'] ] );
			$d   = $v1a_call( 154, 'blocksy-changeset-discard', [ 'changeset_uuid' => (string) $v1a_z['changeset_uuid'], 'changeset_revision' => (string) ( $cur['data']['changeset_revision'] ?? '' ) ] );
			return ! $d['error'] ? true : $d['text'];
		}
	);
	$v1a_try(
		'[R6] 小工具核准單附完整長度與 sha256（畫面截斷時也能核對全文）',
		static function () use ( $v1a_call, $v1a_widgets_rev, $v1a_preview ) {
			$long = '<!-- wp:paragraph --><p>ysmcp03 ' . str_repeat( '長內容', 120 ) . '</p><!-- /wp:paragraph -->';
			$r    = $v1a_call( 160, 'widgets-changeset-draft', [ 'based_on_revision' => $v1a_widgets_rev(), 'ops' => [ [ 'op' => 'add', 'sidebar' => 'sidebar-1', 'content' => $long ] ] ] );
			if ( $r['error'] ) {
				return $r['text'];
			}
			$args = [
				'changeset_uuid'     => $r['data']['changeset_uuid'],
				'changeset_revision' => $r['data']['changeset_revision'],
			];
			$p1   = $v1a_call( 161, 'blocksy-changeset-publish', $args );
			$new  = '';
			foreach ( (array) ( $r['data']['settings'] ?? [] ) as $e ) {
				if ( 'widget' === ( $e['kind'] ?? '' ) && is_string( $e['new'] ?? null ) ) {
					$new = $e['new'];
				}
			}
			$flat = $p1['approval'] > 0 ? (string) wp_json_encode( $v1a_preview( $p1['approval'] ), JSON_UNESCAPED_UNICODE ) : '';
			$v1a_call( 162, 'blocksy-changeset-discard', $args );
			if ( '' === $new || '' === $flat ) {
				return '沒有核准單或讀不到新內容：' . $p1['text'];
			}
			if ( false === mb_strpos( $flat, hash( 'sha256', $new ) ) ) {
				return '核准單沒有 sha256';
			}
			return false !== mb_strpos( $flat, (string) mb_strlen( $new ) . ' 字' ) ? true : '核准單沒有完整長度（' . mb_strlen( $new ) . ' 字）';
		}
	);
	$v1a_g = null;
	$v1a_try(
		'[R6] changeset-get 標出建立者（代理、使用者）與草稿放了幾天、到期時間（時間都是站台時間）；核准單也列建立者',
		static function () use ( $v1a_call, $v1a_new_theme_draft, $v1a_preview, $v1a_runner, &$v1a_created, &$v1a_g ) {
			$v1a_g = $v1a_new_theme_draft( 170, '#7a7a7a' );
			$uuid  = (string) $v1a_g['changeset_uuid'];
			$one   = $v1a_call( 171, 'blocksy-changeset-get', [ 'changeset_uuid' => $uuid ] );
			$cb    = (array) ( $one['data']['created_by'] ?? [] );
			if ( (int) ( $cb['agent_id'] ?? 0 ) !== (int) $v1a_created['agent'] || 'ysmcp03-110a-agent' !== ( $cb['agent'] ?? '' ) || (int) ( $cb['user_id'] ?? 0 ) !== (int) $v1a_runner ) {
				return '單一草稿沒有建立者：' . $one['text'];
			}
			if ( 0 !== ( $one['data']['age_days'] ?? null ) || '' === (string) ( $one['data']['expires_at'] ?? '' ) ) {
				return '單一草稿沒有天數或到期時間：' . $one['text'];
			}
			// 剛建的草稿：updated_at 與 created_at 應該只差幾秒（同一份回應的時間都用站台時間）。
			$skew = abs( (int) strtotime( (string) ( $one['data']['updated_at'] ?? '' ) ) - (int) strtotime( (string) ( $one['data']['created_at'] ?? '' ) ) );
			if ( $skew > 300 ) {
				return '同一份回應的 updated_at 與 created_at 時區不同（差 ' . $skew . ' 秒）：' . $one['text'];
			}
			$list = $v1a_call( 172, 'blocksy-changeset-get', [] );
			$hit  = null;
			foreach ( (array) ( $list['data']['drafts'] ?? [] ) as $d ) {
				if ( $uuid === ( $d['changeset_uuid'] ?? '' ) ) {
					$hit = $d;
				}
			}
			if ( ! is_array( $hit ) || 'ysmcp03-110a-agent' !== ( $hit['created_by']['agent'] ?? '' ) || ! array_key_exists( 'age_days', $hit ) ) {
				return '草稿清單沒有建立者或天數：' . wp_json_encode( $hit, JSON_UNESCAPED_UNICODE );
			}
			if ( abs( (int) strtotime( (string) ( $hit['updated_at'] ?? '' ) ) - (int) strtotime( (string) ( $hit['created_at'] ?? '' ) ) ) > 300 ) {
				return '草稿清單的 updated_at 與 created_at 時區不同：' . wp_json_encode( $hit, JSON_UNESCAPED_UNICODE );
			}
			$p1 = $v1a_call( 173, 'blocksy-changeset-publish', [ 'changeset_uuid' => $uuid, 'changeset_revision' => (string) $v1a_g['changeset_revision'] ] );
			if ( $p1['approval'] <= 0 ) {
				return '沒開核准單：' . $p1['text'];
			}
			$flat = (string) wp_json_encode( $v1a_preview( $p1['approval'] ), JSON_UNESCAPED_UNICODE );
			return false !== mb_strpos( $flat, '建立者' ) && false !== mb_strpos( $flat, 'ysmcp03-110a-agent' ) ? true : '核准單沒列建立者';
		}
	);
	$v1a_try(
		'[R6] 超過 7 天的 YS 草稿由每日清理自動丟棄（changeset-get 標出天數）；未滿 7 天的不動',
		static function () use ( $wpdb, $v1a_call, $v1a_new_theme_draft, $v1a_cs_row, $v1a_store, $v1a_read, &$v1a_created, &$v1a_g ) {
			if ( false === strpos( $v1a_read( 'src/Audit/YSAuditCleanup.php' ), 'YSChangesetStore::purge_expired' ) ) {
				return '每日清理沒有呼叫 YSChangesetStore::purge_expired';
			}
			$e      = $v1a_new_theme_draft( 180, '#7b7b7b' );
			$e_uuid = (string) $e['changeset_uuid'];
			$e_row  = $v1a_cs_row( $e_uuid );
			$wpdb->update( $wpdb->posts, [ 'post_date' => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS ) ) ], [ 'ID' => (int) $e_row['ID'] ] ); // phpcs:ignore WordPress.DB
			clean_post_cache( (int) $e_row['ID'] );
			// 站上有別人的、已經過期的 YS 草稿就不跑清理（只准動本輪建的）。
			$cut    = get_date_from_gmt( gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) );
			$others = $wpdb->get_col( $wpdb->prepare( "SELECT p.post_name FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_ys_mcp_changeset' WHERE p.post_type = 'customize_changeset' AND p.post_status IN ('draft','pending') AND p.post_date < %s", $cut ) ); // phpcs:ignore WordPress.DB
			$others = array_values( array_filter( (array) $others, static fn( $n ) => ! isset( $v1a_created['changesets'][ (string) $n ] ) ) );
			if ( [] !== $others ) {
				return '站上有別人過期的 YS 草稿（' . count( $others ) . ' 份），不跑清理';
			}
			$list = $v1a_call( 181, 'blocksy-changeset-get', [] );
			$age  = null;
			foreach ( (array) ( $list['data']['drafts'] ?? [] ) as $d ) {
				if ( $e_uuid === ( $d['changeset_uuid'] ?? '' ) ) {
					$age = $d['age_days'] ?? null;
				}
			}
			if ( ! is_int( $age ) || $age < 8 ) {
				return '清單的天數不對：' . var_export( $age, true );
			}
			$n      = $v1a_store::purge_expired();
			$e_st   = (string) ( $v1a_cs_row( $e_uuid )['post_status'] ?? '' );
			$g_st   = is_array( $v1a_g ) ? (string) ( $v1a_cs_row( (string) $v1a_g['changeset_uuid'] )['post_status'] ?? '' ) : 'draft';
			return 1 === $n && 'trash' === $e_st && 'draft' === $g_st ? true : "purged={$n} e={$e_st} g={$g_st}";
		}
	);
	if ( is_array( $v1a_g ) ) {
		$v1a_g_now = $v1a_call( 182, 'blocksy-changeset-get', [ 'changeset_uuid' => (string) $v1a_g['changeset_uuid'] ] );
		$v1a_call( 183, 'blocksy-changeset-discard', [ 'changeset_uuid' => (string) $v1a_g['changeset_uuid'], 'changeset_revision' => (string) ( $v1a_g_now['data']['changeset_revision'] ?? '' ) ] );
	}

	// ─── A2 rest-request 寫小工具繞過區塊檢查；小工具工具的區塊內容走完整檢查 ───
	$v1a_put = static function ( string $path, string $body ): bool {
		return wp_mkdir_p( dirname( $path ) ) && false !== file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	};
	if ( file_exists( $v1a_mod_dir ) || \WP_Block_Type_Registry::get_instance()->is_registered( $v1a_mod_block ) ) {
		throw new \RuntimeException( '暫時模組資料夾或區塊已經存在（上次沒清乾淨？）：' . $v1a_mod_dir );
	}
	$v1a_mod_src  = "<?php\n/**\n * ysmcp03 自我測試的暫時模組（tests/selftest-110a.php 建立、結束時刪除；沒有外掛標頭）。\n */\n"
		. "defined( 'ABSPATH' ) || exit;\n\n"
		. "add_action(\n\t'ys_mcp_register',\n\tstatic function ( \$registrar ) {\n"
		. "\t\t\$cfg = \$GLOBALS['ysmcp03_110a_cfg'] ?? null;\n"
		. "\t\tif ( is_array( \$cfg ) ) {\n\t\t\t\$GLOBALS['ysmcp03_110a_result'] = \$registrar->module( 'ysmcp03-110a-blk', \$cfg );\n\t\t}\n\t}\n);\n";
	$v1a_mod_json = [
		'$schema'    => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name'       => $v1a_mod_block,
		'title'      => 'ysmcp03 110a 區段',
		'category'   => 'widgets',
		'attributes' => [
			'kind'  => [
				'type'    => 'string',
				'default' => '',
			],
			'title' => [ 'type' => 'string' ],
		],
	];
	// class_prefixes 要模組資料夾的 .css 真的有用這個前綴的類別，才會收下（YSModuleRegistrations::check_class_prefixes）。
	$v1a_mod_made = $v1a_put( $v1a_mod_dir . '/' . $v1a_mod_slug . '.php', $v1a_mod_src )
		&& $v1a_put( $v1a_mod_dir . '/assets/css/front.css', ".ysmcp03a110r-x{margin:0}\n.ysmcp03a110r-box{padding:0}\n" )
		&& $v1a_put( $v1a_mod_dir . '/blocks/sec/block.json', (string) wp_json_encode( $v1a_mod_json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
	if ( ! $v1a_mod_made ) {
		throw new \RuntimeException( '建不了暫時模組檔' );
	}
	require_once $v1a_mod_dir . '/' . $v1a_mod_slug . '.php';
	$v1a_mod_type = register_block_type( $v1a_mod_dir . '/blocks/sec' );
	\YangSheep\MCP\Tools\Modules\YSModuleRegistry::verify_sources( false );
	$GLOBALS['ysmcp03_110a_cfg']    = [
		'contract'       => 1,
		'name'           => 'ysmcp03 110a 模組',
		'class_prefixes' => [ 'ysmcp03a110r-' ],
		'block_docs'     => [ $v1a_mod_block => "區段。欄位：kind、title。\n" ],
	];
	$GLOBALS['ysmcp03_110a_result'] = null;
	\YangSheep\MCP\Tools\Modules\YSModuleRegistrations::reset( true );
	\YangSheep\MCP\Tools\Modules\YSModuleRegistry::reset();
	\YangSheep\MCP\Tools\Modules\YSModuleDetector::reset();
	\YangSheep\MCP\Tools\Modules\YSModuleOptionGuard::reset();
	\YangSheep\MCP\Tools\Content\YSContentModels::reset();
	\YangSheep\MCP\Tools\Core\YSPostTools::reset_type_cache();
	\YangSheep\MCP\Tools\Modules\YSModuleBlockRules::reset();
	\YangSheep\MCP\Tools\Modules\YSModuleRegistrations::collect();
	$v1a_mod_row = \YangSheep\MCP\Tools\Modules\YSModuleRegistrations::module( $v1a_mod_slug );
	$v1a_check(
		'[A2] 前提：暫時模組收下（保留前綴 ysmcp03a110r-、區塊 ysmcp03a110/sec 歸給模組）',
		true === ( $GLOBALS['ysmcp03_110a_result'] ?? null ) && 'active' === ( $v1a_mod_row['status'] ?? '' ) && $v1a_mod_type instanceof \WP_Block_Type && $v1a_mod_slug === \YangSheep\MCP\Tools\Modules\YSModuleRegistry::module_of_block( $v1a_mod_block )
			&& array_key_exists( 'ysmcp03a110r-', (array) ( $v1a_mod_row['class_prefixes'] ?? [] ) ) && [] === (array) ( $v1a_mod_row['rejected'] ?? [] ),
		$v1a_json( [ $GLOBALS['ysmcp03_110a_result'] ?? null, $v1a_mod_row['status'] ?? null, $v1a_mod_row['class_prefixes'] ?? null, $v1a_mod_row['rejected'] ?? null ] )
	);
	// 五種反例（加上兩種小工具才擋的）。
	$v1a_bad_blocks = [
		'保留前綴 className'      => '<!-- wp:paragraph {"className":"ysmcp03a110r-x"} --><p class="ysmcp03a110r-x">ysmcp03</p><!-- /wp:paragraph -->',
		'模組區塊沒宣告的屬性'     => '<!-- wp:ysmcp03a110/sec {"ysmcp03Bogus":1} /-->',
		'核心區塊沒宣告的屬性'     => '<!-- wp:paragraph {"ysmcp03Bogus":1} --><p>ysmcp03</p><!-- /wp:paragraph -->',
		'屬性型別錯'              => '<!-- wp:paragraph {"dropCap":"yes"} --><p>ysmcp03</p><!-- /wp:paragraph -->',
		'不存在的區塊'            => '<!-- wp:ysmcp03/no-such-block --><p>ysmcp03</p><!-- /wp:ysmcp03/no-such-block -->',
		'行內 style（HTML）'      => '<!-- wp:paragraph --><p style="color:red">ysmcp03</p><!-- /wp:paragraph -->',
		'行內 style（區塊設定）'   => '<!-- wp:paragraph {"style":{"color":{"text":"#ff0000"}}} --><p class="has-text-color" style="color:#ff0000">ysmcp03</p><!-- /wp:paragraph -->',
	];
	$v1a_widget_codes = [
		'保留前綴 className'      => 'ys_mcp_block_attrs_invalid',
		'模組區塊沒宣告的屬性'     => 'ys_mcp_block_attrs_invalid',
		'核心區塊沒宣告的屬性'     => 'ys_mcp_widget_block_rules',
		'屬性型別錯'              => 'ys_mcp_block_attrs_invalid',
		'不存在的區塊'            => 'ys_mcp_widget_block_rules',
		'行內 style（HTML）'      => 'ys_mcp_widget_block_rules',
		'行內 style（區塊設定）'   => 'ys_mcp_widget_block_rules',
	];
	$v1a_wrev_a2 = $v1a_widgets_rev();
	// 小工具草稿的反例：要拒收、錯誤碼對、沒留下草稿、站上的小工具沒變。
	$v1a_neg_w = static function ( string $label, array $args, string $want_code ) use ( $v1a_call, $v1a_try, $v1a_count_changesets, $v1a_widgets_rev ): void {
		$v1a_try(
			$label,
			static function () use ( $v1a_call, $args, $want_code, $v1a_count_changesets, $v1a_widgets_rev ) {
				$before = $v1a_count_changesets();
				$wrev   = $v1a_widgets_rev();
				$r      = $v1a_call( 31, 'widgets-changeset-draft', $args );
				if ( ! $r['error'] ) {
					return '沒有拒收：' . $r['text'];
				}
				if ( $want_code !== $r['code'] ) {
					return '錯誤碼 ' . $r['code'] . '：' . $r['text'];
				}
				if ( $before !== $v1a_count_changesets() ) {
					return '拒收了卻留下草稿';
				}
				if ( $wrev !== $v1a_widgets_rev() ) {
					return '站上的小工具被改了';
				}
				echo '資訊  拒收原文（' . $r['code'] . '）：' . str_replace( "\n", ' ', mb_substr( $r['text'], 0, 500 ) ) . "\n";
				return true;
			}
		);
	};
	foreach ( $v1a_bad_blocks as $v1a_label => $v1a_markup ) {
		// rest-request：/wp/v2/widgets、/wp/v2/sidebars 的寫入一律拒收，錯誤訊息指向小工具工具。
		$v1a_try(
			'[A2] rest-request POST /wp/v2/widgets（' . $v1a_label . '）拒收、指向 widgets-changeset-draft',
			static function () use ( $v1a_call, $v1a_markup ) {
				$r = $v1a_call( 90, 'rest-request', [ 'method' => 'POST', 'path' => '/wp/v2/widgets', 'params' => [ 'id_base' => 'block', 'sidebar' => 'sidebar-1', 'instance' => [ 'raw' => [ 'content' => $v1a_markup ] ] ] ] );
				return $r['error'] && 'ys_mcp_rest_blocked' === $r['code'] && false !== mb_strpos( $r['text'], 'widgets-changeset-draft' ) ? true : $r['code'] . '：' . $r['text'];
			}
		);
		// 小工具工具：跟 block-update 同一套（加上小工具的規則）。
		$v1a_neg_w( '[A2] widgets-changeset-draft add（' . $v1a_label . '）拒收', [ 'based_on_revision' => $v1a_wrev_a2, 'ops' => [ [ 'op' => 'add', 'sidebar' => 'sidebar-1', 'content' => $v1a_markup ] ] ], $v1a_widget_codes[ $v1a_label ] );
	}
	$v1a_neg_w( '[A2] widgets-changeset-draft：區塊外有文字拒收', [ 'based_on_revision' => $v1a_wrev_a2, 'ops' => [ [ 'op' => 'add', 'sidebar' => 'sidebar-1', 'content' => 'ysmcp03 <!-- wp:paragraph --><p>ysmcp03</p><!-- /wp:paragraph -->' ] ] ], 'ys_mcp_widget_block_rules' );
	// 改既有小工具（update）也一樣：保留前綴拒收。
	$v1a_neg_w( '[A2] widgets-changeset-draft update block-2（保留前綴 className）拒收', [ 'based_on_revision' => $v1a_wrev_a2, 'ops' => [ [ 'op' => 'update', 'widget_id' => 'block-2', 'content' => $v1a_bad_blocks['保留前綴 className'] ] ] ], 'ys_mcp_block_attrs_invalid' );
	foreach (
		[
			[ 'PUT', '/wp/v2/widgets/block-2', [ 'instance' => [ 'raw' => [ 'content' => '<!-- wp:paragraph --><p>ysmcp03</p><!-- /wp:paragraph -->' ] ] ] ],
			[ 'PATCH', '/wp/v2/widgets/block-2', [ 'sidebar' => 'sidebar-1' ] ],
			[ 'DELETE', '/wp/v2/widgets/block-2', [] ],
			[ 'POST', '/wp/v2/sidebars/sidebar-1', [ 'widgets' => [] ] ],
			[ 'PUT', '/wp/v2/sidebars/sidebar-1', [ 'widgets' => [] ] ],
		] as [ $v1a_m, $v1a_p, $v1a_params ]
	) {
		$v1a_try(
			'[A2] rest-request ' . $v1a_m . ' ' . $v1a_p . ' 拒收',
			static function () use ( $v1a_call, $v1a_m, $v1a_p, $v1a_params ) {
				$r = $v1a_call( 91, 'rest-request', [ 'method' => $v1a_m, 'path' => $v1a_p, 'params' => $v1a_params ] );
				return $r['error'] && 'ys_mcp_rest_blocked' === $r['code'] && false !== mb_strpos( $r['text'], 'widgets-list' ) ? true : $r['code'] . '：' . $r['text'];
			}
		);
	}
	$v1a_try(
		'[A2] rest-request GET /wp/v2/widgets、/wp/v2/sidebars 照舊不封鎖（讀）',
		static function () {
			$a = \YangSheep\MCP\Tools\Core\YSRestRoutes::blocked( '/wp/v2/widgets', 'GET' );
			$b = \YangSheep\MCP\Tools\Core\YSRestRoutes::blocked( '/wp/v2/sidebars', 'GET' );
			return '' === $a && '' === $b ? true : $a . ' / ' . $b;
		}
	);
	// 其他會存區塊標記的核心路由：拒收（封鎖）或走同一套 check_content；印出每條的處理方式。
	$v1a_routes = [
		'/wp/v2/posts',
		'/wp/v2/pages',
		'/wp/v2/ysmcp03_pub',
		'/wp/v2/blocks',
		'/wp/v2/navigation',
		'/wp/v2/template-parts',
		'/wp/v2/templates',
		'/wp/v2/menu-items',
		'/wp/v2/widgets',
		'/wp/v2/sidebars/sidebar-1',
		'/wp/v2/media/1',
	];
	foreach ( $v1a_routes as $v1a_route ) {
		$v1a_try(
			'[A2] rest-request POST ' . $v1a_route . '：保留前綴 className、屬性型別錯一律不收（封鎖或區塊檢查）',
			static function () use ( $v1a_route, $v1a_bad_blocks ) {
				$how = [];
				foreach ( [ '保留前綴 className', '屬性型別錯', '模組區塊沒宣告的屬性' ] as $label ) {
					$field = '/wp/v2/media/1' === $v1a_route ? 'description' : 'content';
					$r     = \YangSheep\MCP\Tools\Core\YSRestTools::validate(
						[
							'method' => 'POST',
							'path'   => $v1a_route,
							'params' => [
								'title' => 'ysmcp03-110a',
								'slug'  => 'ysmcp03-110a',
								$field  => $v1a_bad_blocks[ $label ],
							],
						]
					);
					if ( true === $r ) {
						return $label . ' 照收';
					}
					if ( ! in_array( $r->get_error_code(), [ 'ys_mcp_rest_blocked', 'ys_mcp_block_attrs_invalid' ], true ) ) {
						return $label . '：' . $r->get_error_code() . ' ' . $r->get_error_message();
					}
					$how[ $r->get_error_code() ] = true;
				}
				echo '資訊  ' . $v1a_route . ' → ' . implode( '、', array_keys( $how ) ) . "\n";
				return true;
			}
		);
	}
	// 盤點：/wp/v2 底下所有接受寫入方法的路由，列出 rest-request 的處理方式（封鎖、區塊檢查 check_content、只查不安全 HTML）。
	$v1a_try(
		'[A2] 盤點 /wp/v2 的寫入路由：小工具、小工具區一律封鎖；文章類、範本類走 check_content（逐條印出）',
		static function () {
			$bad = [];
			$out = [];
			foreach ( rest_get_server()->get_routes() as $route => $handlers ) {
				if ( 0 !== strpos( (string) $route, '/wp/v2/' ) ) {
					continue;
				}
				foreach ( (array) $handlers as $h ) {
					$methods = array_keys( array_filter( (array) ( $h['methods'] ?? [] ) ) );
					if ( [] === array_intersect( $methods, [ 'POST', 'PUT', 'PATCH' ] ) ) {
						continue;
					}
					$cb      = $h['callback'] ?? null;
					$owner   = is_array( $cb ) && isset( $cb[0] ) && is_object( $cb[0] ) ? $cb[0] : null;
					$cls     = is_object( $owner ) ? get_class( $owner ) : '（非控制器）';
					$why     = \YangSheep\MCP\Tools\Core\YSRestRoutes::blocked( (string) $route, 'POST' );
					$is_post = $owner instanceof \WP_REST_Posts_Controller || $owner instanceof \WP_REST_Templates_Controller;
					$how     = '' !== $why ? '封鎖' : ( $is_post ? ( $owner instanceof \WP_REST_Attachments_Controller ? 'check_content（description）' : 'check_content（content）' ) : '只查不安全 HTML' );
					$out[ $route . ' ' . implode( '/', array_intersect( $methods, [ 'POST', 'PUT', 'PATCH' ] ) ) ] = $how . '｜' . $cls;
					if ( '封鎖' !== $how && 1 === preg_match( '#^/wp/v2/(widgets|sidebars)#', (string) $route ) ) {
						$bad[] = $route;
					}
				}
			}
			foreach ( $out as $k => $v ) {
				echo '資訊  盤點 ' . $k . ' → ' . $v . "\n";
			}
			return [] === $bad ? true : '沒封鎖：' . implode( '、', $bad );
		}
	);
	$v1a_try(
		'[A2] 小工具工具：改既有的區塊小工具，原本的區塊沒動、只在後面加一段乾淨的段落 → 照收（舊的只警告），丟棄草稿',
		static function () use ( $v1a_call, $v1a_widgets_rev ) {
			$rev  = $v1a_widgets_rev();
			$list = $v1a_call( 92, 'widgets-list', [] );
			$pick = null;
			foreach ( (array) ( $list['data']['sidebars'] ?? [] ) as $sb ) {
				foreach ( (array) ( $sb['widgets'] ?? [] ) as $w ) {
					if ( null === $pick && 'block' === ( $w['kind'] ?? '' ) && empty( $w['content_truncated'] ) ) {
						$pick = $w;
					}
				}
			}
			if ( null === $pick ) {
				return '站上沒有區塊小工具可以測';
			}
			$r = $v1a_call( 93, 'widgets-changeset-draft', [ 'based_on_revision' => $rev, 'ops' => [ [ 'op' => 'update', 'widget_id' => $pick['id'], 'content' => $pick['content'] . "\n\n<!-- wp:paragraph --><p>ysmcp03 加一段</p><!-- /wp:paragraph -->" ] ] ] );
			if ( $r['error'] ) {
				return $r['text'];
			}
			$d = $v1a_call( 94, 'blocksy-changeset-discard', [ 'changeset_uuid' => $r['data']['changeset_uuid'], 'changeset_revision' => $r['data']['changeset_revision'] ] );
			return ! $d['error'] && $rev === $v1a_widgets_rev() ? true : $d['text'];
		}
	);

	// ─── A3 terms-list 讀得到不公開類型上的自訂分類法；寫入不放寬 ───
	$v1a_term = wp_insert_term( 'ysmcp03-110a-term', 'ysmcp03_tax' );
	if ( is_wp_error( $v1a_term ) ) {
		throw new \RuntimeException( '建立測試分類項目失敗：' . $v1a_term->get_error_message() );
	}
	$v1a_try(
		'[A3] terms-list taxonomy=ysmcp03_tax（不公開類型上的分類法，show_in_rest）讀得到項目',
		static function () use ( $v1a_call, $v1a_term ) {
			$r = $v1a_call( 95, 'terms-list', [ 'taxonomy' => 'ysmcp03_tax' ] );
			if ( $r['error'] ) {
				return $r['code'] . '：' . $r['text'];
			}
			return false !== strpos( (string) wp_json_encode( $r['data'] ), 'ysmcp03-110a-term' ) && false !== strpos( (string) wp_json_encode( $r['data'] ), (string) (int) $v1a_term['term_id'] ) ? true : mb_substr( $r['text'], 0, 400 );
		}
	);
	$v1a_try(
		'[A3] 寫入不放寬：term-create 到 ysmcp03_tax 照舊拒收、沒有新增項目',
		static function () use ( $v1a_call ) {
			$before = (int) wp_count_terms( [ 'taxonomy' => 'ysmcp03_tax', 'hide_empty' => false ] );
			$r      = $v1a_call( 96, 'term-create', [ 'taxonomy' => 'ysmcp03_tax', 'name' => 'ysmcp03-110a-term-2' ] );
			$after  = (int) wp_count_terms( [ 'taxonomy' => 'ysmcp03_tax', 'hide_empty' => false ] );
			return $r['error'] && $before === $after && false === in_array( 'ysmcp03_tax', \YangSheep\MCP\Tools\Core\YSTermWriteTools::writable_taxonomies(), true ) ? true : $r['code'] . '：' . $r['text'];
		}
	);
	// R4：terms-list 不放寬過頭。
	register_taxonomy(
		'ysmcp03_tax2',
		[ 'ysmcp03_hid' ],
		[
			'show_ui' => true,
			'label'   => 'ysmcp03 tax2',
		]
	);
	$v1a_try(
		'[R4] 掛的類型都不公開、只是 public 預設 true（沒明確設 show_in_rest）的分類法不收',
		static function () use ( $v1a_call ) {
			$r = $v1a_call( 99, 'terms-list', [ 'taxonomy' => 'ysmcp03_tax2' ] );
			return $r['error'] && ! in_array( 'ysmcp03_tax2', \YangSheep\MCP\Tools\Core\YSTermTools::readable_taxonomies(), true ) ? true : '收了：' . mb_substr( $r['text'], 0, 300 );
		}
	);
	$v1a_try(
		'[R4] ys_mcp_core_taxonomies 拿掉的分類法，讀取也不會被加回來（category、ysmcp03_tax）',
		static function () use ( $v1a_call ) {
			$drop = static fn( $t ) => array_values( array_diff( (array) $t, [ 'category', 'ysmcp03_tax' ] ) );
			add_filter( 'ys_mcp_core_taxonomies', $drop );
			try {
				$a = $v1a_call( 99, 'terms-list', [ 'taxonomy' => 'category' ] );
				$b = $v1a_call( 99, 'terms-list', [ 'taxonomy' => 'ysmcp03_tax' ] );
			} finally {
				remove_filter( 'ys_mcp_core_taxonomies', $drop );
			}
			$c = $v1a_call( 99, 'terms-list', [ 'taxonomy' => 'category' ] );
			return $a['error'] && $b['error'] && ! $c['error'] ? true : 'category=' . ( $a['error'] ? '拒' : '收' ) . ' ysmcp03_tax=' . ( $b['error'] ? '拒' : '收' ) . ' 拿掉濾鏡後 category=' . ( $c['error'] ? '拒' : '收' );
		}
	);
	$v1a_try(
		'[R4] 最後套用的 ys_mcp_readable_taxonomies 可以再收窄',
		static function () use ( $v1a_call ) {
			$drop = static fn( $t ) => array_values( array_diff( (array) $t, [ 'ysmcp03_tax' ] ) );
			add_filter( 'ys_mcp_readable_taxonomies', $drop );
			try {
				$r = $v1a_call( 99, 'terms-list', [ 'taxonomy' => 'ysmcp03_tax' ] );
			} finally {
				remove_filter( 'ys_mcp_readable_taxonomies', $drop );
			}
			$again = $v1a_call( 99, 'terms-list', [ 'taxonomy' => 'ysmcp03_tax' ] );
			return $r['error'] && ! $again['error'] ? true : '濾鏡沒有作用：' . mb_substr( $r['text'], 0, 200 );
		}
	);
	$v1a_try(
		'[A3] 結構性分類法照舊不收（nav_menu、wp_theme）',
		static function () use ( $v1a_call ) {
			$a = $v1a_call( 97, 'terms-list', [ 'taxonomy' => 'nav_menu' ] );
			$b = $v1a_call( 98, 'terms-list', [ 'taxonomy' => 'wp_theme' ] );
			return $a['error'] && $b['error'] ? true : $a['text'] . ' / ' . $b['text'];
		}
	);

	// ─── 9 說明文件 ───
	$v1a_try(
		'[9] guides/blocksy.md：先讀、看懂結構、小步修改、給人預覽、核准發布；頁首、頁尾、調色盤範例；小工具',
		static function () use ( $v1a_read ) {
			$g = $v1a_read( 'guides/blocksy.md' );
			foreach ( [ '先讀', '預覽', '核准', 'based_on_revision', 'blocksy-changeset-draft', 'blocksy-changeset-publish', 'blocksy-restore', 'header_placements', 'footer_placements', 'colorPalette', 'widgets-changeset-draft' ] as $want ) {
				if ( false === mb_strpos( $g, $want ) ) {
					return '沒寫：' . $want;
				}
			}
			return false === mb_strpos( $g, '這一版只有讀取工具' ) ? true : '還寫著只有讀取工具';
		}
	);
} catch ( \RuntimeException $e ) {
	if ( 'no-blocksy' !== $e->getMessage() ) {
		$v1a_check( '[整套] 中止：' . $e->getMessage(), false );
	}
} finally {
	// ─── 清理（只刪本輪自建、讀回確認）───
	YSRequestContext::clear();
	wp_set_current_user( $v1a_runner );
	$v1a_agent = (int) $v1a_created['agent'];
	// 本輪的草稿：post_name 對得上、有本外掛的標記、建立者是本輪的代理。
	$v1a_cs_ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'customize_changeset' AND ID > %d", $v1a_cs_start ) ); // phpcs:ignore WordPress.DB
	foreach ( array_map( 'intval', (array) $v1a_cs_ids ) as $v1a_id ) {
		$v1a_meta = get_post_meta( $v1a_id, '_ys_mcp_changeset', true );
		$v1a_p    = get_post( $v1a_id );
		if ( $v1a_p instanceof \WP_Post && is_array( $v1a_meta ) && $v1a_agent > 0 && (int) ( $v1a_meta['agent_id'] ?? 0 ) === $v1a_agent && isset( $v1a_created['changesets'][ $v1a_p->post_name ] ) ) {
			wp_delete_post( $v1a_id, true );
		}
	}
	if ( $v1a_agent > 0 ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$v1a_backups_tbl} WHERE id > %d AND agent_id = %d AND post_id IN (0, %d)", $v1a_bk_start, $v1a_agent, (int) ( $v1a_created['posts'][0] ?? 0 ) ) ); // phpcs:ignore WordPress.DB
	}
	foreach ( $v1a_created['posts'] as $v1a_id ) {
		$v1a_p = get_post( (int) $v1a_id );
		if ( $v1a_p instanceof \WP_Post && 0 === strpos( (string) $v1a_p->post_title, 'ysmcp03-' ) ) {
			wp_delete_post( (int) $v1a_id, true );
		}
	}
	if ( $v1a_agent > 0 ) {
		$v1a_row = YSAgentRepository::find( $v1a_agent );
		if ( is_array( $v1a_row ) && 'ysmcp03-110a-agent' === $v1a_row['name'] ) {
			YSAgentRepository::revoke( $v1a_agent );
			YSAgentRepository::delete( $v1a_agent );
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $v1a_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $v1a_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		}
	}
	// A3：分類項目（讀回名稱確認 ysmcp03- 開頭再刪）、暫時分類法與類型（只在這個程序註冊）。
	if ( taxonomy_exists( 'ysmcp03_tax' ) ) {
		foreach ( (array) get_terms( [ 'taxonomy' => 'ysmcp03_tax', 'hide_empty' => false ] ) as $v1a_t ) {
			if ( $v1a_t instanceof \WP_Term && 0 === strpos( $v1a_t->name, 'ysmcp03-' ) ) {
				wp_delete_term( $v1a_t->term_id, 'ysmcp03_tax' );
			}
		}
	}
	$v1a_left_terms = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = 'ysmcp03_tax'" ); // phpcs:ignore WordPress.DB
	$v1a_left_tnames = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->terms} WHERE name LIKE 'ysmcp03-110a%'" ); // phpcs:ignore WordPress.DB
	if ( taxonomy_exists( 'ysmcp03_tax' ) ) {
		unregister_taxonomy( 'ysmcp03_tax' );
	}
	if ( taxonomy_exists( 'ysmcp03_tax2' ) ) {
		unregister_taxonomy( 'ysmcp03_tax2' );
	}
	// R1：別人的草稿（本輪建的：ID、UUID、標題都對得上才刪）。
	if ( $v1a_f_id > 0 ) {
		$v1a_p = get_post( $v1a_f_id );
		if ( $v1a_p instanceof \WP_Post && 'customize_changeset' === $v1a_p->post_type && $v1a_f_uuid === $v1a_p->post_name && 'ysmcp03-110a-foreign' === $v1a_p->post_title ) {
			wp_delete_post( $v1a_f_id, true );
		}
	}
	unset( $_POST['customize_changeset_status'] );
	foreach ( [ 'ysmcp03_hid', 'ysmcp03_pub' ] as $v1a_pt ) {
		if ( post_type_exists( $v1a_pt ) ) {
			unregister_post_type( $v1a_pt );
		}
	}
	$v1a_left_pt = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('ysmcp03_hid','ysmcp03_pub')" ); // phpcs:ignore WordPress.DB
	$v1a_check( '清理：A3 的分類項目、暫時分類法與類型都清掉（資料庫沒留）', 0 === $v1a_left_terms && 0 === $v1a_left_tnames && 0 === $v1a_left_pt && ! taxonomy_exists( 'ysmcp03_tax' ) && ! post_type_exists( 'ysmcp03_hid' ) && ! post_type_exists( 'ysmcp03_pub' ), "term_taxonomy={$v1a_left_terms} terms={$v1a_left_tnames} posts={$v1a_left_pt}" );
	// A2：暫時模組（區塊、資料夾、註冊結果、快取表裡提到它的列）。
	if ( \WP_Block_Type_Registry::get_instance()->is_registered( $v1a_mod_block ) ) {
		unregister_block_type( $v1a_mod_block );
	}
	$v1a_rm = static function ( string $dir, string $base ) use ( &$v1a_rm ): void {
		if ( ! is_dir( $dir ) || is_link( $dir ) || false === strpos( $dir, '/' . $base ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$v1a_rm( $path, $base );
			} else {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	};
	if ( $v1a_mod_made && 0 === strpos( basename( $v1a_mod_dir ), 'ysmcp03-110a-' ) && dirname( $v1a_mod_dir ) === WP_PLUGIN_DIR ) {
		$v1a_rm( $v1a_mod_dir, basename( $v1a_mod_dir ) );
	}
	unset( $GLOBALS['ysmcp03_110a_cfg'], $GLOBALS['ysmcp03_110a_result'] );
	\YangSheep\MCP\Tools\Modules\YSModuleRegistrations::reset( true );
	\YangSheep\MCP\Tools\Modules\YSModuleRegistry::reset();
	\YangSheep\MCP\Tools\Modules\YSModuleDetector::reset();
	\YangSheep\MCP\Tools\Modules\YSModuleOptionGuard::reset();
	\YangSheep\MCP\Tools\Content\YSContentModels::reset();
	\YangSheep\MCP\Tools\Modules\YSModuleBlockRules::reset();
	$v1a_cache       = \YangSheep\MCP\Database\YSCacheStore::table();
	$v1a_cache_where = [];
	$v1a_cache_args  = [];
	foreach ( [ 'ysmcp03-110a', 'ysmcp03_110a', 'ysmcp03a110' ] as $v1a_word ) {
		$v1a_like          = '%' . $wpdb->esc_like( $v1a_word ) . '%';
		$v1a_cache_where[] = 'cache_key LIKE %s OR cache_value LIKE %s';
		$v1a_cache_args[]  = $v1a_like;
		$v1a_cache_args[]  = $v1a_like;
	}
	$v1a_cache_sql = $wpdb->prepare( "SELECT cache_key FROM {$v1a_cache} WHERE " . implode( ' OR ', $v1a_cache_where ), $v1a_cache_args ); // phpcs:ignore WordPress.DB
	foreach ( (array) $wpdb->get_col( $v1a_cache_sql ) as $v1a_key ) { // phpcs:ignore WordPress.DB
		$wpdb->delete( $v1a_cache, [ 'cache_key' => (string) $v1a_key ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	$v1a_left_cache = count( (array) $wpdb->get_col( $v1a_cache_sql ) ); // phpcs:ignore WordPress.DB
	$v1a_check( '清理：A2 的暫時模組（資料夾、區塊、快取列）都清掉', ! file_exists( $v1a_mod_dir ) && ! \WP_Block_Type_Registry::get_instance()->is_registered( $v1a_mod_block ) && 0 === $v1a_left_cache, 'dir=' . ( file_exists( $v1a_mod_dir ) ? 'left' : 'gone' ) . " cache={$v1a_left_cache}" );
	// 存取政策：照原始列還原。
	$v1a_now_policy =$wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$v1a_settings} WHERE setting_key = %s", 'access_policy' ), ARRAY_A ); // phpcs:ignore WordPress.DB
	if ( wp_json_encode( $v1a_now_policy ) !== wp_json_encode( $v1a_policy_row ) ) {
		if ( is_array( $v1a_policy_row ) ) {
			$wpdb->replace( $v1a_settings, $v1a_policy_row ); // phpcs:ignore WordPress.DB
		} else {
			$wpdb->delete( $v1a_settings, [ 'setting_key' => 'access_policy' ] ); // phpcs:ignore WordPress.DB
		}
		YSAccessPolicy::flush();
	}
	// 執行前備份：設定照原始列還原；讀回這個測試沒有派 UpdraftPlus 備份（沒有新的備份工作、UpdraftPlus 的備份紀錄沒有新項目）。
	if ( is_array( $v1a_ubk_row ) ) {
		$wpdb->replace( $v1a_settings, $v1a_ubk_row ); // phpcs:ignore WordPress.DB
	} else {
		$wpdb->delete( $v1a_settings, [ 'setting_key' => 'updraft_pre_backup' ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	YSSettings::flush_cache();
	$v1a_ubk_back = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$v1a_settings} WHERE setting_key = %s", 'updraft_pre_backup' ), ARRAY_A ); // phpcs:ignore WordPress.DB
	$v1a_ubk_new  = [ array_values( array_diff( $v1a_ubk_jobs(), $v1a_ubk_before[0] ) ), array_values( array_diff( $v1a_ubk_hist(), $v1a_ubk_before[1] ) ) ];
	$v1a_check( '清理：沒有派 UpdraftPlus 備份（沒有新的備份工作與備份紀錄），執行前備份的設定照原始列還原', [ [], [] ] === $v1a_ubk_new && $v1a_ubk_back === $v1a_ubk_row, $v1a_json( [ $v1a_ubk_new, $v1a_ubk_row, $v1a_ubk_back ] ) );
	if ( $v1a_is_blocksy ) {
		$v1a_left_cs =(int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_ys_mcp_changeset' WHERE p.post_type = 'customize_changeset' AND p.ID > %d", $v1a_cs_start ) ); // phpcs:ignore WordPress.DB
		$v1a_left_bk = $v1a_agent > 0 ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$v1a_backups_tbl} WHERE id > %d AND agent_id = %d", $v1a_bk_start, $v1a_agent ) ) : 0; // phpcs:ignore WordPress.DB
		$v1a_left_p  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE 'ysmcp03-110a%'" ); // phpcs:ignore WordPress.DB
		$v1a_left_all = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'customize_changeset' AND ID > %d", $v1a_cs_start ) ); // phpcs:ignore WordPress.DB
		$v1a_check( '清理：本輪的草稿（含別人的草稿）、快照、測試頁都刪乾淨', 0 === $v1a_left_cs && 0 === $v1a_left_bk && 0 === $v1a_left_p && 0 === $v1a_left_all, "changesets={$v1a_left_cs} backups={$v1a_left_bk} posts={$v1a_left_p} all_changesets={$v1a_left_all}" );
		// 逐鍵比對：主題設定與小工具跟測前一樣。
		wp_cache_flush();
		$v1a_after = $v1a_state();
		$v1a_diff  = [];
		foreach ( array_unique( array_merge( array_keys( $v1a_before ), array_keys( $v1a_after ) ) ) as $v1a_n ) {
			$v1a_b = $v1a_before[ $v1a_n ] ?? null;
			$v1a_a = $v1a_after[ $v1a_n ] ?? null;
			if ( is_array( $v1a_b ) && is_array( $v1a_a ) ) {
				foreach ( array_unique( array_merge( array_keys( $v1a_b ), array_keys( $v1a_a ) ) ) as $v1a_k ) {
					if ( wp_json_encode( $v1a_b[ $v1a_k ] ?? null ) !== wp_json_encode( $v1a_a[ $v1a_k ] ?? null ) || array_key_exists( $v1a_k, $v1a_b ) !== array_key_exists( $v1a_k, $v1a_a ) ) {
						$v1a_diff[] = $v1a_n . '[' . $v1a_k . ']';
					}
				}
			} elseif ( wp_json_encode( $v1a_b ) !== wp_json_encode( $v1a_a ) ) {
				$v1a_diff[] = $v1a_n;
			}
		}
		$v1a_check( '收尾：theme_mods、sidebars_widgets、widget_* 逐鍵跟測前一樣', [] === $v1a_diff, implode( '、', array_slice( $v1a_diff, 0, 30 ) ) );
		$v1a_bytes = [];
		foreach ( $v1a_before_raw as $v1a_n => $v1a_raw ) {
			if ( $v1a_raw !== $v1a_option_raw( $v1a_n ) ) {
				$v1a_bytes[] = $v1a_n;
			}
		}
		echo '資訊  逐位元組相同：' . ( [] === $v1a_bytes ? '全部' : '不同的有 ' . implode( '、', $v1a_bytes ) ) . "\n";
		// 保險：中途失敗留下改動時，把測前的原始值寫回（只寫測前就有的這幾個選項），讓站上回到測前狀態。
		if ( [] !== $v1a_bytes ) {
			foreach ( $v1a_bytes as $v1a_n ) {
				if ( null === $v1a_before_raw[ $v1a_n ] ) {
					$wpdb->delete( $wpdb->options, [ 'option_name' => $v1a_n ] ); // phpcs:ignore WordPress.DB
				} else {
					$wpdb->update( $wpdb->options, [ 'option_value' => $v1a_before_raw[ $v1a_n ] ], [ 'option_name' => $v1a_n ] ); // phpcs:ignore WordPress.DB
				}
				wp_cache_delete( $v1a_n, 'options' );
			}
			wp_cache_delete( 'alloptions', 'options' );
			\YangSheep\MCP\Tools\Customizer\YSCustomizerContext::after_save();
			$v1a_still = [];
			foreach ( $v1a_bytes as $v1a_n ) {
				if ( $v1a_before_raw[ $v1a_n ] !== $v1a_option_raw( $v1a_n ) ) {
					$v1a_still[] = $v1a_n;
				}
			}
			echo '資訊  已把測前的原始值寫回：' . implode( '、', $v1a_bytes ) . ( [] === $v1a_still ? '（讀回相同）' : '（讀回仍不同：' . implode( '、', $v1a_still ) . '）' ) . "\n";
		}
		// Blocksy 的動態樣式檔不能留下暫時類型（ysmcp03_pub）的樣式：測試裡的發布、還原是在這個公開類型還註冊著的時候重產的。
		// 類型已經拿掉，但 Blocksy 只在註冊類型時清它的類型清單快取（拿掉時不清），所以先清再重產一次。
		$v1a_bm = function_exists( 'blocksy_manager' ) ? blocksy_manager() : null;
		if ( is_object( $v1a_bm ) && isset( $v1a_bm->post_types ) && is_object( $v1a_bm->post_types ) && method_exists( $v1a_bm->post_types, 'wipe_caches' ) ) {
			$v1a_bm->post_types->wipe_caches();
		}
		\YangSheep\MCP\Tools\Customizer\YSCustomizerContext::after_save( false );
		$v1a_css      =wp_get_upload_dir()['basedir'] . '/blocksy/css/global.css';
		clearstatcache( true, $v1a_css );
		$v1a_css_hits = is_file( $v1a_css ) ? substr_count( (string) file_get_contents( $v1a_css ), 'ysmcp03' ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$v1a_check( '清理：Blocksy 的動態樣式檔沒有暫時類型的樣式（ysmcp03）', 0 === $v1a_css_hits, "hits={$v1a_css_hits}" );
	}
}

// ─── V 版本 ───
$v1a_check( '[V] 外掛標頭與常數一致且不低於 1.1.0', version_compare( YS_MCP_VERSION, '1.1.0', '>=' ) && false !== strpos( $v1a_read( 'ys-mcp.php' ), 'Version:     ' . YS_MCP_VERSION ), YS_MCP_VERSION );
$v1a_check( '[V] CHANGELOG 有 1.1.0 段且在 1.0.0 段之上', 1 === preg_match( '/^##\s*1\.1\.0/m', $v1a_read( 'CHANGELOG.md' ) ) && strpos( $v1a_read( 'CHANGELOG.md' ), '## 1.1.0' ) < strpos( $v1a_read( 'CHANGELOG.md' ), '## 1.0.0' ) );
$v1a_check( '[V] README 提到 1.1.0', false !== strpos( $v1a_read( 'README.md' ), '1.1.0' ) );

echo "\n合計：PASS {$v1a_pass}、FAIL {$v1a_fail}、SKIP {$v1a_skip}\n";
if ( $v1a_fail > 0 ) {
	exit( 1 );
}
