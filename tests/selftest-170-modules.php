<?php
/**
 * YS MCP 1.7.0 自我測試：核准的地方照看畫面的人、個資字詞、訂單與會員表單遮個資、註冊失效不開放資料表、備份設定分開
 *
 * 用法：
 * - 本機（不用 WordPress）：php tests/selftest-170-modules.php
 * - 測試站：wp eval-file <外掛目錄>/tests/selftest-170-modules.php --user=<管理員>
 * 涵蓋：
 * A 連線說明、建立連線的彈窗、單一連線頁：開得了主控台核准的人寫「MCP 主控台 → 核准單」，其他人寫「連線 AI 助理 → 我的核准單」；
 *   依核准規則不能自己核准的人，寫明由網站管理員核准。
 * B 個資字詞：病史、過敏、飲食、用藥、LINE（欄名、註解、JSON 裡的標籤、試算表）；online、deadline、line_height、pipeline、LINE Pay、訂單明細的 line_id 不算；
 *   商品自己的欄位（過敏原標示、飲食建議、用藥提醒、適合懷孕婦女、素食）不算，商品 Excel、JetEngine、ACF 都一樣。
 * C 讀 YS CART 後台表單（yscart-admin-form-get）：訂單的地址、聯絡資料與會員生日預設遮掉，include_pii 才顯示；其他表單照舊；遮過的字不能寫進訂單、會員，也不能拿來比對。
 * D 自建模組的資料表：註冊可以宣告「永不開放的表」；成功註冊過的模組，後來註冊沒有生效時資料表一律不開放（別的模組也查不到）；後台看得到原因、可以解除。
 * F 同上，註冊沒有生效時：宣告過永遠要核准的工具照樣永遠要核准；不知道宣告了什麼的，自己的非唯讀工具一律永遠要核准；設定的讀寫也不開放。
 * G 只在後台頁面掛註冊的模組：後台看得到「AI 連線時沒有註冊到」、可以改回自動偵測；AI 連線收到之後自動消失。
 * H 後台「模組註冊」：說明、用字、手機表格。
 * E 「永遠要核准、但不是破壞性」的操作要不要先備份，另外一個設定；預設照舊（會備份）、破壞性的規則不變；已經開的單照現在的設定；設定頁與存檔。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	if ( 'cli' !== PHP_SAPI ) {
		exit;
	}
	define( 'ABSPATH', __DIR__ . '/' );
	require_once __DIR__ . '/fixtures/i18n-stubs.php';
	spl_autoload_register(
		static function ( string $class ): void {
			$prefix = 'YangSheep\\MCP\\';
			$file   = dirname( __DIR__ ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( 0 === strncmp( $prefix, $class, strlen( $prefix ) ) && is_file( $file ) ) {
				require_once $file;
			}
		}
	);
}
require_once __DIR__ . '/fixtures/modules-170-fakes.php';

use YangSheep\MCP\Admin\YSAdminAjax;
use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSApprovalRoute;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Approvals\YSPreBackup;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Fields\YSAcfFieldProvider;
use YangSheep\MCP\Import\Sheet\YSSheet;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Server\YSMcpServer;
use YangSheep\MCP\Tools\Core\YSSheetLabel;
use YangSheep\MCP\Tools\JetEngine\YSJetGuard;
use YangSheep\MCP\Tools\Modules\YSModuleGuide;
use YangSheep\MCP\Tools\Modules\YSModuleMemory;
use YangSheep\MCP\Tools\Modules\YSModuleOptionTools;
use YangSheep\MCP\Tools\Modules\YSModulePii;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\Modules\YSModuleTableTools;
use YangSheep\MCP\Tools\Modules\YSModuleTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCart\YSCartCustomerTools;
use YangSheep\MCP\Tools\YSCart\YSCartOrderTools;
use YangSheep\MCP\Tools\YSCart\YSCartPack;
use YangSheep\MCP\Tools\YSCart\YSCartSettingsTools;

$r_wp   = ! defined( 'YS_FAKE170_NO_WP' );
$r_root = dirname( __DIR__ );
$r_fail = 0;
$r_pass = 0;
$r_skip = 0;
$r_try  = static function ( string $label, callable $fn ) use ( &$r_fail, &$r_pass ): void {
	try {
		$r = $fn();
	} catch ( \Throwable $e ) {
		$r = '例外 ' . get_class( $e ) . '：' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine();
	}
	if ( true === $r ) {
		++$r_pass;
		echo "PASS  {$label}\n";
		return;
	}
	++$r_fail;
	echo "FAIL  {$label}\n      " . str_replace( "\n", "\n      ", mb_substr( is_string( $r ) ? $r : (string) wp_json_encode( $r, 320 ), 0, 3000 ) ) . "\n";
};
$r_skipped = static function ( string $label, string $why ) use ( &$r_skip ): void {
	++$r_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
/** 逐項核對：[ 名稱 => [ 收到的, 要的 ] ]；都一樣回 true，不一樣的列出來。 */
$r_same = static function ( array $all ) {
	$bad = [];
	foreach ( $all as $name => [ $got, $want ] ) {
		if ( $got !== $want ) {
			$bad[] = "{$name}\n  收到：" . ( is_string( $got ) ? $got : wp_json_encode( $got, 320 ) ) . "\n  要的：" . ( is_string( $want ) ? $want : wp_json_encode( $want, 320 ) );
		}
	}
	return [] === $bad ? true : implode( "\n", $bad );
};
$r_code = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : '';
$r_text = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_message() : '（沒有錯誤）' . wp_json_encode( $r, 320 );
$r_has  = static fn( string $text, array $parts ): bool => [] === array_filter( $parts, static fn( string $one ): bool => false === mb_strpos( $text, $one ) );

/* ───────────── A 核准的地方 ───────────── */

echo "== A 核准的地方 ==\n";
/** 用某個人的身分輸出一個樣板。 */
$r_page = static function ( string $template, bool $console ) use ( $r_wp ): string {
	$before = get_current_user_id();
	$agent  = [
		'id'             => 1,
		'name'           => '測試連線',
		'description'    => '',
		'status'         => 'active',
		'user_id'        => $before,
		'key_hash'       => null,
		'key_prefix'     => '',
		'key_created_at' => null,
		'last_used_at'   => null,
		'last_used_ip'   => '',
		'expires_at'     => null,
		'ip_allowlist'   => '',
	];
	$data   = [
		'guide'         => YSAdminMenu::guide_data(),
		'approval_rule' => '',
		'clients'       => [],
		'grant_groups'  => [],
		'lock'          => false,
		'summary'       => '',
		'ctx'           => 'connect',
		'agent'         => $agent,
		'grants'        => [],
		'ceiling'       => [],
		'allowed'       => true,
		'effective'     => 0,
		'connections'   => [],
		'oauth_clients' => [],
	];
	if ( $r_wp ) {
		wp_set_current_user( $console ? $before : 0 );
	} else {
		$GLOBALS['ys_fake170']['user'] = $console ? 1 : 2;
	}
	$data['guide'] = YSAdminMenu::guide_data(); // 說明頁的連結照看畫面的人。
	ob_start();
	try {
		YSAdminMenu::include_template( $template, $data );
	} finally {
		$html = (string) ob_get_clean();
		if ( $r_wp ) {
			wp_set_current_user( $before );
		} else {
			$GLOBALS['ys_fake170']['user'] = 1;
		}
	}
	return $html;
};
/** 換編輯的核准規則（本機替身；空字串＝沒存過，照預設：只有管理員能核准）。 */
$r_rule = static function ( string $rule, string $admin = 'self' ): void {
	$rows = '' === $rule ? [] : [ 'approval_rules' => [ 'setting_key' => 'approval_rules', 'setting_value' => (string) json_encode( [ 'administrator' => $admin, 'editor' => $rule ] ), 'updated_at' => '2026-12-30 00:00:00' ] ];
	$GLOBALS['wpdb']->rows['wp_ys_mcp_settings'] = $rows;
	YSSettings::flush_cache();
};
foreach ( [
	'連線說明'         => [ 'connect/guide.php', 'AI 會先送核准單，', '看內容再決定' ],
	'建立連線的彈窗'   => [ 'partials/connect-modal.php', '先送核准單，', '核准後才執行' ],
	'單一連線頁'       => [ 'partials/agent-detail.php', '先建核准單，', '核准後 AI 重送才執行' ],
] as $r_name => [ $r_file, $r_head, $r_tail ] ) {
	$r_try(
		"[A1] {$r_name}：開得了主控台核准的人看到主控台；不能自己核准的人看到單子列在哪裡、由網站管理員核准；規則准他自己核准的照舊",
		static function () use ( $r_page, $r_same, $r_file, $r_head, $r_tail, $r_rule, $r_wp ) {
			$admin = $r_page( $r_file, true );
			$other = $r_page( $r_file, false );
			$self  = [];
			foreach ( $r_wp ? [] : [ 'self', 'none' ] as $rule ) { // 測試站不改真的規則。
				$r_rule( $rule );
				$self[] = substr_count( $r_page( $r_file, false ), $r_head . '到' . YSApprovalRoute::MINE_PLACE . $r_tail );
				$r_rule( '' );
			}
			if ( ! $r_wp ) { // 規則把管理員也設成「只有管理員能核准」：網站管理員還是什麼單都能核准。
				$r_rule( 'admin', 'admin' );
				$admin .= $r_page( $r_file, true );
				$r_rule( '' );
			}
			return $r_same(
				[
					'管理員'               => [ substr_count( $admin, $r_head . '到' . YSApprovalRoute::CONSOLE_PLACE . $r_tail ), $r_wp ? 1 : 2 ],
					'管理員沒有舊的說法'   => [ false !== mb_strpos( $admin, '「我的核准單」' ), false ],
					'其他人'               => [ substr_count( $other, $r_head . '列在' . YSApprovalRoute::MINE_PLACE . '，由網站管理員' . $r_tail ), 1 ],
					'其他人沒有叫他去核准' => [ [ false !== mb_strpos( $other, '到' . YSApprovalRoute::MINE_PLACE ), false !== mb_strpos( $other, YSApprovalRoute::CONSOLE_PLACE ) ], [ false, false ] ],
					'規則准他自己核准'     => [ $self, $r_wp ? [] : [ 1, 1 ] ],
				]
			);
		}
	);
}
$r_try(
	'[A2] 各家 AI 的步驟：ChatGPT 那一頁的連結與名稱照看畫面的人；不能自己核准的人寫由網站管理員核准',
	static function () use ( $r_page, $r_same, $r_rule, $r_wp ) {
		$admin = $r_page( 'partials/client-guide.php', true );
		$other = $r_page( 'partials/client-guide.php', false );
		if ( ! $r_wp ) {
			$r_rule( 'self' );
		}
		$self  = $r_page( 'partials/client-guide.php', false );
		if ( ! $r_wp ) {
			$r_rule( '' );
		}
		$link  = '「<a href="[^"]*page=ys-mcp-connect[^"]*tab=approvals[^"]*">我的核准單</a>」';
		return $r_same(
			[
				'管理員' => [ 1 === preg_match( '#照樣要到「<a href="[^"]*page=ys-mcp-console[^"]*tab=approvals[^"]*">MCP 主控台 → 核准單</a>」核准後才會執行。#u', $admin ), true ],
				'其他人' => [ [ preg_match( "#照樣要由網站管理員核准後才會執行（核准單列在{$link}）。#u", $other ), preg_match( "#照樣要到{$link}核准#u", $other ) ], [ 1, 0 ] ],
				'規則准他自己核准' => [ $r_wp ? 1 : preg_match( "#照樣要到{$link}核准後才會執行。#u", $self ), 1 ],
			]
		);
	}
);

/* ───────────── B 個資字詞 ───────────── */

echo "== B 個資字詞 ==\n";
/** 一串字裡判斷結果不是 $want 的。 */
$r_wrong = static fn( array $all, $want, callable $test ): array => array_values( array_filter( $all, static fn( string $one ): bool => $test( $one ) !== $want ) );
$r_try(
	'[B1] 欄名：健康類中文與英文、LINE 帳號都算個資',
	static function () use ( $r_same, $r_wrong ) {
		$is = [ YSModulePii::class, 'is_pii_name' ];
		return $r_same(
			[
				'中文健康類' => [ $r_wrong( [ '病史', '過敏', '過敏史', '食物過敏', '飲食', '飲食禁忌', '用藥', '目前用藥' ], true, $is ), [] ],
				'英文健康類' => [ $r_wrong( [ 'allergy', 'allergies', 'food_allergies', 'medical_history', 'medicalHistory', 'medical_conditions', 'medication', 'medications', 'diet', 'diet_note', 'dietary_restrictions' ], true, $is ), [] ],
				'LINE 中文'  => [ $r_wrong( [ 'LINE', 'Line', 'LINE ID', 'Line ID', 'line id', 'LINE 帳號', 'LINE帳號', 'Line帳號', 'line 帳號', '您的 LINE', '聯絡人LINE', 'LINE（選填）', 'LINE ID（選填）', 'LINE／IG', 'LINE 暱稱', '家長的 LINE ID' ], true, $is ), [] ],
				'LINE 欄名'  => [ $r_wrong( [ 'line_id', 'lineid', 'lineId', 'line-id', 'line_user_id', 'lineUserId', 'line_uid', 'line_account', 'line_display_name', 'user_line_id', 'customer_line', 'contact_line_id', '_ys_line_user_id', '_billing_line_id', 'ys_line_id' ], true, $is ), [] ],
			]
		);
	}
);
$r_try(
	'[B2] 不是個資的不可以誤判',
	static function () use ( $r_same, $r_wrong ) {
		$no = [
			'online', 'Online', '線上 online', 'online_id', 'offline', 'deadline', 'DEADLINE', 'headline', 'pipeline', 'pipeline_id', 'timeline', 'timeline_id', 'baseline', 'inline', 'outline', 'guideline', 'airline', 'hotline_text',
			'line', 'lines', 'line_height', 'line-height', 'LINE HEIGHT', 'Line height', 'line_total', 'line_subtotal', 'line_items', 'line_item_id', 'line_no', 'line_number', 'line_type', 'line_1', 'Line 1', 'product_line', 'PRODUCT LINE',
			'order_line_id', 'invoice_line_id', 'shipping_line_id', 'product_line_id', 'tax_line_id',
			'LINE Pay', 'LINE Pay 交易序號', 'LINE Pay ID', 'line_pay_enabled', 'linepay_id', 'LINE 官方帳號網址', '是否用 LINE 通知', 'LINE 推播時間', 'line_notify_enabled', 'line_id_verified',
			'medium', 'media', 'medal', 'audience', 'digest', 'editor', 'edit', 'medical_supplies', 'credit',
		];
		return $r_same(
			[
				'欄名' => [ $r_wrong( $no, false, [ YSModulePii::class, 'is_pii_name' ] ), [] ],
				'註解' => [ $r_wrong( $no, '', [ YSModulePii::class, 'comment_kind' ] ), [] ],
			]
		);
	}
);
$r_try(
	'[B3] 欄位註解、JSON 裡的標籤也用同一套；整張表跟著當成個資表',
	static function () use ( $r_same, $r_wrong ) {
		$cols = [ 'id' => 'bigint(20)', 'c1' => 'varchar(200)', 'c2' => 'varchar(200)', 'title' => 'varchar(200)' ];
		$row  = YSModulePii::mask_row( [ 'id' => '1', 'c1' => '氣喘', 'c2' => 'abc123', 'title' => '團名' ], $cols, false, [ 'c1' => '旅客病史', 'c2' => '旅客的 LINE ID', 'title' => '行程 deadline' ] );
		$json = YSModulePii::mask_row(
			[ 'body' => (string) wp_json_encode( [ [ 'key' => 'q_1', 'label' => 'LINE', 'value' => 'abc123' ], [ 'key' => 'question', 'label' => 'LINE ID', 'value' => 'abc124' ], [ 'key' => 'q_2', 'label' => '用藥', 'value' => '阿斯匹靈' ], [ 'key' => 'q_3', 'label' => 'LINE Pay', 'value' => 'paid' ], [ 'key' => 'q_4', 'label' => 'Line height', 'value' => '1.5' ], [ 'allergies' => '花生', 'line_total' => '120' ] ], JSON_UNESCAPED_UNICODE ) ],
			[ 'body' => 'longtext' ],
			false
		);
		$text = (string) $json['row']['body'];
		$left = static fn( array $all ): array => array_values( array_filter( $all, static fn( string $one ): bool => false !== mb_strpos( $text, $one ) ) );
		return $r_same(
			[
				'註解'             => [ $r_wrong( [ '旅客病史', '有沒有過敏', '飲食需求（素、不吃牛）', '目前用藥', '旅客的 LINE ID', '聯絡用 LINE', 'medical history', 'food allergies', 'LINE user id' ], 'pii', [ YSModulePii::class, 'comment_kind' ] ), [] ],
				'遮掉的欄位'       => [ $row['masked'], [ 'c1', 'c2' ] ],
				'沒遮的'           => [ $row['row']['title'], '團名' ],
				'JSON 裡要遮的'    => [ $left( [ 'abc123', 'abc124', '阿斯匹靈', '花生' ] ), [] ],
				'JSON 裡不用遮的'  => [ $left( [ 'paid', '1.5', '120' ] ), [ 'paid', '1.5', '120' ] ],
			]
		);
	}
);
$r_try(
	'[B4] 試算表：欄名列跟其他工具同一套；資料列整格是名稱才算；商品的過敏原標示、分類不算',
	static function () use ( $r_same, $r_wrong ) {
		$head = static fn( string $one ): string => YSSheetLabel::kind( $one, true );
		$body = static fn( string $one ): string => YSSheetLabel::kind( $one, false );
		return $r_same(
			[
				'欄名列'             => [ $r_wrong( [ '病史', '過敏', '飲食禁忌', '用藥', 'LINE', 'LINE ID', 'LINE 帳號', '您的 LINE ID（選填）', 'line_id', 'Allergies', 'Medical history' ], 'pii', $head ), [] ],
				'資料列'             => [ $r_wrong( [ '病史', '過敏史', '食物過敏', '藥物過敏', '飲食禁忌', '飲食限制', '用藥狀況', '旅客病史（必填）', 'LINE ID', 'LINE 帳號：', '家長 LINE ID', 'Medical history', 'Allergies' ], 'pii', $body ), [] ],
				'欄名列不算'         => [ $r_wrong( [ '過敏原', '過敏原標示', '含過敏原', '商品過敏原資訊', '飲食類型', 'LINE Pay', 'deadline', 'Online price', '上線日' ], '', $head ), [] ],
				'資料列不算'         => [ $r_wrong( [ '過敏', '飲食', '用藥', '懷孕', '素食', '葷素', 'LINE', '抗過敏枕頭', '飲食文化', '飲食控制食譜', 'LINE FRIENDS 熊大杯', 'LINE 貼圖代碼卡', 'LINE Pay', 'Online course', 'Pipeline', '過敏原' ], '', $body ), [] ],
			]
		);
	}
);
/** 商品自己的欄位（講的是東西，不是人）。 */
$r_goods = [
	'過敏原', '過敏原標示', '過敏原資訊', '過敏原資訊（含）', '過敏原說明', '過敏原成分', '過敏原警語', '過敏原提示', '含過敏原', '商品過敏原資訊', '過敏原 標示',
	'過敏警語', '過敏提醒', '過敏說明', '過敏注意事項', '過敏警語（含花生）', '過敏 警語', '抗過敏', '低過敏配方', '防過敏枕頭',
	'飲食建議', '飲食說明', '飲食類型', '飲食文化', '飲食區', '飲食店名稱', '適合飲食', '用藥提醒', '用藥說明', '用藥注意事項', '用藥須知文章', '建議用藥間隔',
	'其他過敏原標示', '是否有過敏原標示', '其他飲食建議', '其他用藥提醒', '特殊用藥警語', '幼兒飲食建議', '寶寶飲食說明', '寶寶過敏原標示', '幼兒過敏原成分', '長輩用藥提醒', '原住民飲食文化', '花生過敏原',
	'過敏原（請見包裝）', '過敏原（含牛奶、花生）', '過敏原（如有疑慮請洽客服）', '個人化飲食建議',
	'適合懷孕婦女', '懷孕婦女禁用', '如有特殊疾病請先詢問醫師', '特殊疾病注意事項', '懷孕用品', '素食', '葷素', '素食標示', '是否素食', '葷素選擇', '適合素食者', '電池健康狀況', '網站健康狀況',
];
/** 顧客自己的狀況。 */
$r_people = [
	'過敏', '過敏史', '食物過敏', '藥物過敏', '過敏食物', '有沒有過敏', '過敏狀況', '旅客過敏原', '您的過敏原', '過敏原檢測結果', '過敏原（您對什麼過敏）',
	'飲食', '飲食禁忌', '飲食限制', '飲食習慣', '飲食需求', '飲食需求（素、不吃牛）', '旅客飲食說明', '用藥', '用藥狀況', '用藥紀錄', '用藥情形', '目前用藥',
	'特殊疾病', '有無特殊疾病', '如有特殊疾病請註明', '您的健康狀況', '健康狀況', '健康狀況（自填）', '身體狀況', '目前身體狀況', '懷孕', '是否懷孕', '目前是否懷孕', '懷孕週數', '是否懷孕或哺乳', '旅客葷素', '葷素需求', '素食需求', '是否吃素', '1. 健康狀況', '【必填】是否懷孕',
];
/** 問顧客的：前面寫是誰的、或是在問的話（跟商品欄位用同樣的字）。 */
$r_asked = array_merge(
	array_map( static fn( string $who ): string => $who . '過敏原', [ '病患', '病人', '患者', '學生', '幼兒', '孩子', '寶寶', '家人', '同行者', '同行人', '住民', '長輩', '個案', '訂購人', '收件人', '入住者', '使用者', '員工', '賓客', '來賓', '受試者' ] ),
	[
		'病患用藥說明', '學生飲食說明', '患者飲食注意事項', '同行者的過敏原', '同行者 1 過敏原', '旅客1：過敏原', '旅客特殊飲食說明', '病患特殊飲食建議', '旅客適合飲食', '病患目前用藥說明', '目前用藥說明',
		'有無過敏原', '是否有過敏原', '請填寫過敏原', '請告知過敏原', '請說明過敏原', '請問有無過敏原', '如有過敏原請告知', '請填寫過敏原資訊', '已知過敏原',
		'過敏原（如有請填寫）', '過敏原：請註明', '過敏原檢查結果', '特殊飲食說明', '特殊過敏說明', '其他過敏說明', '學生葷素', '病患健康狀況',
	]
);
/** 英文欄名：前面寫是誰的。 */
$r_asked_en = [ 'patient_medication_plan', 'customer_diet_plan', 'user_allergy_notice', 'patient_allergy_statement', 'student_diet_guide', 'members_diet_plan', 'guest_1_allergy_notice', 'patient_current_medication_plan', 'Patient medication plan', "Patient's medication plan" ];
$r_try(
	'[B6] 商品自己的欄位不算個資；問人的照樣算（欄名、註解同一套）',
	static function () use ( $r_same, $r_wrong, $r_goods, $r_people ) {
		return $r_same(
			[
				'商品：欄名'   => [ $r_wrong( $r_goods, false, [ YSModulePii::class, 'is_pii_name' ] ), [] ],
				'商品：註解'   => [ $r_wrong( $r_goods, '', [ YSModulePii::class, 'comment_kind' ] ), [] ],
				'商品：英文'   => [ $r_wrong( [ 'allergen', 'allergen_info', 'allergy_warning', 'allergy_advice', 'product_allergy_statement', 'vegan_diet_plan', 'diet_plan', 'medication_plan', 'user_guide_medication_reminder', 'diet_plan_price', 'diet_tips', 'dietary_supplement', 'dietary_fiber', 'medication_reminder', 'health_check_url', 'health_status', 'medical_supplies' ], false, [ YSModulePii::class, 'is_pii_name' ] ), [] ],
				'商品帶電話的' => [ $r_wrong( [ '過敏原諮詢電話', '用藥提醒 email', '飲食建議收件人姓名' ], true, [ YSModulePii::class, 'is_pii_name' ] ), [] ],
				'問人：欄名'   => [ $r_wrong( $r_people, true, [ YSModulePii::class, 'is_pii_name' ] ), [] ],
				'問人：註解'   => [ $r_wrong( $r_people, 'pii', [ YSModulePii::class, 'comment_kind' ] ), [] ],
				'問人：英文'   => [ $r_wrong( [ 'dietary', 'guest_dietary', 'dietary_notes', 'diet_type', 'health_notes', 'health_note', '_ys_bk_health_notes', 'medical_notes', 'medicalNotes', 'allergy_note', 'health_condition' ], true, [ YSModulePii::class, 'is_pii_name' ] ), [] ],
			]
		);
	}
);
$r_try(
	'[B10] 過敏原、飲食說明、用藥說明前面寫是誰的、或是在問的：照樣算個資（欄名、註解、JetEngine、讀出來的值）；商品的標示照樣看得到',
	static function () use ( $r_same, $r_wrong, $r_asked, $r_asked_en ) {
		$name = [ YSModulePii::class, 'is_pii_name' ];
		$note = [ YSModulePii::class, 'comment_kind' ];
		$form = [];
		foreach ( [ '同行者過敏原' => '花生、蝦', '學生飲食說明' => '不吃牛', 'patient_medication_plan' => '降血壓藥', '過敏原標示' => '含牛奶', '飲食建議' => '早餐後食用', 'medication_reminder' => '飯後' ] as $label => $value ) {
			$form[] = [ 'label' => $label, 'value' => $value ];
		}
		$text = (string) YSModulePii::mask_row( [ 'body' => (string) wp_json_encode( $form, JSON_UNESCAPED_UNICODE ) ], [ 'body' => 'longtext' ], false )['row']['body'];
		$row  = YSModulePii::mask_row( [ 'id' => '1', 'c1' => '花生', 'c2' => '含牛奶' ], [ 'id' => 'bigint(20)', 'c1' => 'varchar(200)', 'c2' => 'varchar(200)' ], false, [ 'c1' => '學生過敏原', 'c2' => '商品過敏原標示' ] );
		return $r_same(
			[
				'欄名'       => [ $r_wrong( $r_asked, true, $name ), [] ],
				'註解'       => [ $r_wrong( $r_asked, 'pii', $note ), [] ],
				'JetEngine'  => [ $r_wrong( $r_asked, true, static fn( string $title ): bool => YSJetGuard::is_pii_field( [ 'name' => 'f1', 'title' => $title ] ) ), [] ],
				'英文欄名'   => [ $r_wrong( $r_asked_en, true, $name ), [] ],
				'英文註解'   => [ $r_wrong( $r_asked_en, 'pii', $note ), [] ],
				'表單裡看得到的' => [ array_values( array_filter( [ '花生、蝦', '不吃牛', '降血壓藥', '含牛奶', '早餐後食用', '飯後' ], static fn( string $one ): bool => false !== mb_strpos( $text, $one ) ) ), [ '含牛奶', '早餐後食用', '飯後' ] ],
				'看註解遮掉的'   => [ $row['masked'], [ 'c1' ] ],
			]
		);
	}
);
$r_try(
	'[B11] 名稱裡有壞掉的字元（截斷、轉碼壞掉）：電話、地址、身分證照樣遮',
	static function () use ( $r_same, $r_wrong ) {
		$bad  = [ "收件人電話\xE9", "\xA4身分證", "聯絡地址\xF0\x9F", "用藥狀況\xE9" ];
		$body = static function ( $value ): string {
			return (string) YSModulePii::mask_row( [ 'body' => serialize( $value ) ], [ 'body' => 'longtext' ], false )['row']['body']; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- 測試資料。
		};
		$keys  = $body( [ "收件人電話\xE9" => '甲甲甲', "聯絡地址\xF0\x9F" => '乙乙乙', "備註\xE9" => '丙丙丙' ] );
		$pair  = $body( [ [ 'label' => "phone \xE9 status", 'value' => '丁丁丁' ], [ 'label' => "size \xE9 status", 'value' => '戊戊戊' ], [ 'label' => "api_token\xE9", 'value' => '己己己' ] ] );
		$found = static fn( string $text, array $all ): array => array_values( array_filter( $all, static fn( string $one ): bool => false !== strpos( $text, $one ) ) );
		return $r_same(
			[
				'欄名'           => [ array_map( 'bin2hex', array_filter( $bad, static fn( string $one ): bool => ! YSModulePii::is_pii_name( $one ) ) ), [] ],
				'註解'           => [ array_map( 'bin2hex', array_filter( $bad, static fn( string $one ): bool => 'pii' !== YSModulePii::comment_kind( $one ) ) ), [] ],
				'鍵名壞掉的格子' => [ $found( $keys, [ '甲甲甲', '乙乙乙', '丙丙丙' ] ), [ '丙丙丙' ] ],
				'標籤要拆開看的' => [ $found( $pair, [ '丁丁丁', '戊戊戊', '己己己' ] ), [ '戊戊戊' ] ],
			]
		);
	}
);
$r_try(
	'[B12] 很長的名稱（顧客自己填的）不會讓遮蔽變慢',
	static function () {
		$long  = str_repeat( '過敏原 請', 9000 );
		$start = microtime( true );
		YSModulePii::is_pii_name( $long );
		$took = microtime( true ) - $start;
		return $took < 1.0 ? true : '花了 ' . round( $took, 2 ) . ' 秒';
	}
);
$r_try(
	'[B7] 食品、保健品的商品 Excel：過敏原、飲食建議、用藥提醒看得到；同一張表有顧客欄位時只遮那幾欄',
	static function () use ( $r_same ) {
		$csv  = "商品名稱,貨號,售價,過敏原標示,過敏警語,過敏原資訊（含）,飲食建議,飲食說明,用藥提醒,適合懷孕婦女,素食,收件人電話,用藥狀況\n"
			. "原味優格,Y001,120,含牛奶,乳糖不耐者請斟酌,奶類,早餐後食用,可冷藏七天,服用抗凝血藥者請先問醫師,可,蛋奶素,0912345678,降血壓藥\n"
			. "魚油膠囊,F002,680,含魚類,對魚類過敏者勿食,魚類,隨餐食用,每日一粒,手術前停用,請先問醫師,葷,0922333444,無\n";
		$page = YSSheet::page( [ 'raw' => $csv, 'ext' => 'csv' ], [ 'header_row' => 1, 'limit' => 5, 'private' => [ YSSheetLabel::class, 'kind' ], 'show_pii' => false ] );
		if ( is_wp_error( $page ) ) {
			return $page->get_error_message();
		}
		return $r_same(
			[
				'遮掉的欄位' => [ array_values( array_filter( $page['header'], static fn( int $col ): bool => $page['mask']->hides( 2, $col ), ARRAY_FILTER_USE_KEY ) ), [ '收件人電話', '用藥狀況' ] ],
			]
		);
	}
);
$r_try(
	'[B8] JetEngine 的欄位標題：跟欄名同一套',
	static function () use ( $r_same, $r_wrong, $r_goods, $r_people ) {
		$is = static fn( string $title ): bool => YSJetGuard::is_pii_field( [ 'name' => 'f1', 'title' => $title ] );
		return $r_same(
			[
				'商品' => [ $r_wrong( $r_goods, false, $is ), [] ],
				'問人' => [ $r_wrong( $r_people, true, $is ), [] ],
			]
		);
	}
);
if ( $r_wp ) {
	$r_skipped( '[B9] ACF 的欄位標題', '本機用替身跑；測試站的 ACF 欄位由其他測試看' );
} else {
	$r_try(
		'[B9] ACF 的欄位標題：跟欄名同一套（替身沒有商品這個類型，借會員的畫面；判斷的是同一行）',
		static function () use ( $r_same, $r_wrong, $r_goods, $r_people ) {
			$is = static function ( string $label ): bool {
				$GLOBALS['ys_fake170']['acf'] = [ [ 'key' => 'field_1', 'name' => 'f1', 'label' => $label, 'type' => 'text' ] ];
				$fields                    = ( new YSAcfFieldProvider() )->fields( 'user', '' );
				unset( $GLOBALS['ys_fake170']['acf'] );
				return $fields[0]['pii'];
			};
			return $r_same(
				[
					'商品' => [ $r_wrong( $r_goods, false, $is ), [] ],
					'問人' => [ $r_wrong( $r_people, true, $is ), [] ],
				]
			);
		}
	);
}
$r_try(
	'[B5] 說明文件寫到新的字詞',
	static function () use ( $r_root, $r_same, $r_has ) {
		$want = [ '病史', '過敏', '飲食', '用藥', 'LINE' ];
		return $r_same(
			[
				'指引'   => [ $r_has( (string) file_get_contents( $r_root . '/guides/modules.md' ), array_merge( $want, [ '過敏原標示', '同行者過敏原' ] ) ), true ],
				'欄位'   => [ $r_has( (string) file_get_contents( $r_root . '/guides/fields.md' ), [ '用藥狀況', '過敏原標示' ] ), true ],
				'規範'   => [ $r_has( (string) file_get_contents( $r_root . '/docs/module-contract.md' ), [ '過敏原標示', '請自己列在 `pii`', '同行者過敏原', '有無過敏原' ] ), true ],
				'README' => [ $r_has( (string) file_get_contents( $r_root . '/README.md' ), $want ), true ],
			]
		);
	}
);

/* ───────────── C 讀表單遮個資 ───────────── */

echo "== C 讀訂單與會員表單 ==\n";
if ( $r_wp ) {
	$r_skipped( '[C1～C4] 用替身讀表單、寫回', '測試站用真的訂單與會員跑，看 [C6]' );
	$r_db  = $GLOBALS['wpdb'];
	$r_yec = class_exists( '\YangSheep\Ecommerce\Models\YSOrder' );
	$r_oid = $r_yec ? (int) $r_db->get_var( "SELECT id FROM {$r_db->prefix}ys_ec_orders WHERE billing_name <> '' AND billing_phone <> '' AND status <> 'trash' ORDER BY id DESC LIMIT 1" ) : 0; // phpcs:ignore WordPress.DB
	$r_mid = $r_yec ? (int) $r_db->get_var( "SELECT id FROM {$r_db->prefix}ys_ec_customers WHERE birthday IS NOT NULL ORDER BY id DESC LIMIT 1" ) : 0; // phpcs:ignore WordPress.DB
	if ( 0 === $r_oid ) {
		$r_skipped( '[C6] 真的訂單', '沒有 YS CART，或沒有帶姓名、電話的訂單' );
	} else {
		$r_try(
			'[C6] 真的訂單 #' . $r_oid . '：地址表單預設遮、include_pii 才跟資料庫一樣；狀態表單沒有遮；遮過的字寫不回去（只讀，不改訂單）',
			static function () use ( $r_same, $r_code, $r_db, $r_oid ) {
				$row  = (array) $r_db->get_row( $r_db->prepare( "SELECT * FROM {$r_db->prefix}ys_ec_orders WHERE id = %d", $r_oid ), ARRAY_A ); // phpcs:ignore WordPress.DB
				$read = static fn( string $section, bool $pii ) => YSCartSettingsTools::form_get( [ 'kind' => 'order', 'id' => $r_oid, 'section' => $section, 'include_pii' => $pii ] );
				$hide = $read( 'address', false );
				$show = $read( 'address', true );
				foreach ( [ $hide, $show ] as $one ) {
					if ( is_wp_error( $one ) ) {
						return $one->get_error_message();
					}
				}
				$hide_all = array_column( $hide['fields'], 'value', 'name' );
				$show_all = array_column( $show['fields'], 'value', 'name' );
				$filled   = array_filter( $row, static fn( $value, string $name ): bool => 1 === preg_match( '/^(billing|shipping)_/', $name ) && isset( $show_all[ $name ] ) && '' !== (string) $value, ARRAY_FILTER_USE_BOTH );
				$status   = $read( 'status', false );
				$same     = [ array_intersect_key( $show_all, $filled ), array_map( 'strval', $filled ) ];
				ksort( $same[0] );
				ksort( $same[1] ); // 表單跟資料表的欄位順序不一定一樣，只比內容。
				return $r_same(
					[
						'帶 include_pii：跟資料庫一樣' => $same,
						'預設：每一格都不是真的內容'   => [ array_keys( array_filter( $filled, static fn( $value, string $name ): bool => (string) $value === (string) $hide_all[ $name ], ARRAY_FILTER_USE_BOTH ) ), [] ],
						'預設：沒有雜湊'               => [ isset( $hide['hash'] ), false ],
						'狀態表單沒有遮'               => [ is_wp_error( $status ) ? $status->get_error_message() : [ array_column( $status['fields'], 'masked' ), isset( $status['hash'] ) ], [ [], true ] ],
						'遮過的字寫不回去'             => [ $r_code( YSCartOrderTools::validate_customer( [ 'order_id' => $r_oid, 'fields' => [ 'billing_name' => $hide_all['billing_name'] ] ] ) ), 'ys_mcp_masked_value' ],
					]
				);
			}
		);
	}
	if ( 0 === $r_mid ) {
		$r_skipped( '[C7] 真的會員', '沒有 YS CART，或沒有填生日的會員' );
	} else {
		$r_try(
			'[C7] 真的會員 #' . $r_mid . '：生日預設遮、include_pii 才顯示；遮過的字不能拿來比對（只讀，不改會員）',
			static function () use ( $r_same, $r_code, $r_db, $r_mid ) {
				$real = substr( (string) $r_db->get_var( $r_db->prepare( "SELECT birthday FROM {$r_db->prefix}ys_ec_customers WHERE id = %d", $r_mid ) ), 0, 10 ); // phpcs:ignore WordPress.DB
				$read = static function ( bool $pii ) use ( $r_mid ) {
					$out = YSCartSettingsTools::form_get( [ 'kind' => 'member', 'id' => $r_mid, 'include_pii' => $pii ] );
					return is_wp_error( $out ) ? $out->get_error_message() : ( array_column( $out['fields'], 'value', 'name' )['birthday'] ?? '沒有這一欄' );
				};
				return $r_same(
					[
						'預設'               => [ $read( false ), '＊＊＊' ],
						'帶 include_pii'     => [ $read( true ), $real ],
						'遮過的字不能比對'   => [ $r_code( YSCartCustomerTools::validate_birthday( [ 'customer_id' => $r_mid, 'birthday' => $real, 'reason' => '測試', 'expected_birthday' => '＊＊＊' ] ) ), 'ys_mcp_masked_value' ],
					]
				);
			}
		);
	}
} else {
	/** YS CART 3.0.6 訂單詳情頁與會員詳情頁的表單（只留欄位）。 */
	$r_input = static fn( string $label, string $name, string $value, string $type = 'text' ): string => '<label for="f-' . $name . '">' . $label . '</label><input type="' . $type . '" id="f-' . $name . '" name="' . $name . '" value="' . esc_attr( $value ) . '">';
	$r_order = [ 'id' => '88', 'order_number' => 'A0088', 'status' => 'pending', 'billing_name' => '王小明', 'billing_email' => 'ming@example.com', 'billing_phone' => '0912-345-678', 'billing_postcode' => '100', 'billing_city' => '臺北市', 'billing_district' => '中正區', 'billing_address' => '忠孝東路一段1號', 'shipping_name' => '李大華', 'shipping_phone' => '', 'shipping_postcode' => '300', 'shipping_city' => '新竹市', 'shipping_district' => '東區', 'shipping_address' => '光復路二段2號' ];
	$r_box   = static function ( array $names ) use ( $r_input, $r_order ): string {
		return implode( '', array_map( static fn( string $n ): string => $r_input( $n, $n, $r_order[ $n ] ), $names ) );
	};
	$GLOBALS['wpdb']->rows['wp_ys_ec_orders']['88']   = $r_order;
	$GLOBALS['wpdb']->rows['wp_ys_ec_customers']['7'] = [ 'id' => '7', 'birthday' => '1990-05-06' ];
	$GLOBALS['ys_fake170']['pages'] = [
		'action=view&id=88'  => '<html><body>'
			. '<form method="post"><input type="hidden" name="change_status_order_id" value="88"><input type="hidden" name="expected_status" value="pending"><select name="new_status"><option value="pending" selected>待付款</option><option value="processing">處理中</option></select><button type="submit" name="go">更新</button></form>'
			. '<form method="post"><input type="hidden" name="admin_note_order_id" value="88"><textarea name="admin_note"></textarea></form>'
			. '<form method="post"><input type="hidden" name="manual_shipping_order_id" value="88">' . $r_input( '物流商', 'manual_carrier', '黑貓' ) . $r_input( '追蹤號', 'manual_tracking', 'TW123' ) . '</form>'
			. '<form method="post"><input type="hidden" name="update_address_order_id" value="88">' . $r_box( array_slice( array_keys( $r_order ), 3 ) ) . '<button type="submit" name="update_address">儲存地址</button></form>'
			. '<form method="post"><input type="hidden" name="update_customer_info_order_id" value="88">' . $r_box( [ 'billing_name', 'billing_email', 'billing_phone' ] ) . $r_input( '備用信箱', 'other_contact', 'x1' ) . '</form>'
			. '</body></html>',
		'action=detail&id=7' => '<html><body><form method="post"><input type="hidden" name="ys_ec_member_action" value="update_birthday"><input type="hidden" name="customer_id" value="7">'
			. $r_input( '修改生日', 'birthday', '1990-05-06', 'date' ) . '<textarea name="birthday_reason"></textarea><button type="submit">更新生日</button></form></body></html>',
	];
	/** 讀一張表單，回 [ 欄名 => 值 ] 與整份結果。 */
	$r_form = static function ( array $input ): array {
		$out = YSCartSettingsTools::form_get( $input );
		return [ is_wp_error( $out ) ? $out->get_error_message() : array_column( $out['fields'], 'value', 'name' ), $out ];
	};
	$r_addr = [ 'kind' => 'order', 'id' => 88, 'section' => 'address' ];
	$r_try(
		'[C1] 訂單的地址、聯絡資料與會員生日：預設遮掉，空的照實說是空的，不回可以拿來猜的雜湊',
		static function () use ( $r_same, $r_form, $r_addr, $r_has ) {
			[ $addr, $all ] = $r_form( $r_addr );
			[ $info ]       = $r_form( [ 'kind' => 'order', 'id' => 88, 'section' => 'customer_info' ] );
			[ $who, $one ]  = $r_form( [ 'kind' => 'member', 'id' => 7 ] );
			$star           = '＊＊＊';
			return $r_same(
				[
					'地址'                   => [ $addr, [ 'update_address_order_id' => '88', 'billing_name' => '王＊＊', 'billing_email' => '＊＊＊@example.com', 'billing_phone' => '＊＊＊678', 'billing_postcode' => $star, 'billing_city' => $star, 'billing_district' => $star, 'billing_address' => $star, 'shipping_name' => '李＊＊', 'shipping_phone' => '', 'shipping_postcode' => $star, 'shipping_city' => $star, 'shipping_district' => $star, 'shipping_address' => $star ] ],
					'遮掉的欄位有註明'       => [ array_column( $all['fields'], 'masked', 'name' ), array_fill_keys( array_keys( array_diff_key( $addr, [ 'update_address_order_id' => 1, 'shipping_phone' => 1 ] ) ), true ) ],
					'聯絡資料（多的欄也遮）' => [ $info, [ 'update_customer_info_order_id' => '88', 'billing_name' => '王＊＊', 'billing_email' => '＊＊＊@example.com', 'billing_phone' => '＊＊＊678', 'other_contact' => $star ] ],
					'會員'                   => [ $who, [ 'ys_ec_member_action' => 'update_birthday', 'customer_id' => '7', 'birthday' => $star, 'birthday_reason' => '' ] ],
					'沒有雜湊'               => [ [ isset( $all['hash'] ), isset( $one['hash'] ) ], [ false, false ] ],
					'說明寫下一步'           => [ [ $r_has( $all['note'], [ '遮', 'include_pii=true', '不能寫' ] ), $r_has( $one['note'], [ '遮', 'include_pii=true' ] ) ], [ true, true ] ],
					'整份都沒有真的內容'     => [ array_filter( [ '小明', '大華', 'ming', '0912', '345', '臺北', '忠孝', '光復', '1990', '05-06' ], static fn( string $s ): bool => false !== strpos( (string) wp_json_encode( [ $all, $one ], 320 ), $s ) ), [] ],
				]
			);
		}
	);
	$r_try(
		'[C2] 帶 include_pii=true 才回完整內容；只認真的 true',
		static function () use ( $r_same, $r_form, $r_addr, $r_order, $r_has ) {
			[ $addr, $all ] = $r_form( $r_addr + [ 'include_pii' => true ] );
			[ $who, $one ]  = $r_form( [ 'kind' => 'member', 'id' => 7, 'include_pii' => true ] );
			return $r_same(
				[
					'地址'       => [ $addr, [ 'update_address_order_id' => '88' ] + array_slice( $r_order, 3 ) ],
					'會員'       => [ $who['birthday'], '1990-05-06' ],
					'有雜湊'     => [ [ 32 === strlen( $all['hash'] ?? '' ), 32 === strlen( $one['hash'] ?? '' ) ], [ true, true ] ],
					'沒有註明遮' => [ array_column( $all['fields'], 'masked' ), [] ],
					'說明照舊'   => [ $r_has( $all['note'], [ '把這裡的 value 原樣放進 expected' ] ), true ],
					'字串不算'   => [ $r_form( $r_addr + [ 'include_pii' => '1' ] )[0]['billing_name'], '王＊＊' ],
				]
			);
		}
	);
	$r_try(
		'[C3] 沒有個資的訂單表單照舊：內容、雜湊、說明都一樣',
		static function () use ( $r_same, $r_form ) {
			$out = [];
			foreach ( [ 'status', 'note', 'shipping' ] as $section ) {
				$in               = [ 'kind' => 'order', 'id' => 88, 'section' => $section ];
				[ $value, $all ]  = $r_form( $in );
				$out[ $section ]  = [ [ $all, 32 === strlen( $all['hash'] ?? '' ) ], [ $r_form( $in + [ 'include_pii' => true ] )[1], true ] ];
				$out[ $section . ' 的值' ] = [ $value, [ 'status' => [ 'change_status_order_id' => '88', 'expected_status' => 'pending', 'new_status' => 'pending' ], 'note' => [ 'admin_note_order_id' => '88', 'admin_note' => '' ], 'shipping' => [ 'manual_shipping_order_id' => '88', 'manual_carrier' => '黑貓', 'manual_tracking' => 'TW123' ] ][ $section ] ];
			}
			return $r_same( $out );
		}
	);
	$r_try(
		'[C4] 遮過的字不能寫進訂單或會員，也不能當成現值比對；訊息寫怎麼重讀；真的內容照常',
		static function () use ( $r_same, $r_code, $r_text, $r_has ) {
			$order = static fn( array $fields ) => YSCartOrderTools::validate_customer( [ 'order_id' => 88, 'fields' => $fields ] );
			$who   = static fn( array $more ) => YSCartCustomerTools::validate_birthday( [ 'customer_id' => 7, 'reason' => '填錯' ] + $more );
			$out   = [];
			foreach ( [ 'billing_name' => '王＊＊', 'billing_phone' => '＊＊＊678', 'billing_email' => '＊＊＊@example.com', 'shipping_address' => '＊＊＊', 'shipping_name' => '王**' ] as $name => $value ) {
				$no                       = $order( [ 'shipping_city' => '新竹市', $name => $value ] );
				$out[ $name . $value ]    = [ [ $r_code( $no ), $r_has( $r_text( $no ), [ $name, 'yscart-admin-form-get', 'section=address', 'id=88', 'include_pii=true' ] ) ], [ 'ys_mcp_masked_value', true ] ];
			}
			foreach ( [ '新的生日' => [ 'birthday' => '＊＊＊' ], '現值' => [ 'birthday' => '1991-01-02', 'expected_birthday' => '＊＊＊' ] ] as $what => $more ) {
				$no                    = $who( $more );
				$out[ '會員：' . $what ] = [ [ $r_code( $no ), $r_has( $r_text( $no ), [ 'yscart-admin-form-get', 'kind=member', 'id=7', 'include_pii=true' ] ) ], [ 'ys_mcp_masked_value', true ] ];
			}
			$out['送出的那一步也擋']   = [ $r_code( YSCartOrderTools::update_customer( [ 'order_id' => 88, 'fields' => [ 'billing_name' => '王＊＊' ] ] ) ), 'ys_mcp_masked_value' ];
			$out['核准單也不開']       = [ $r_code( YSCartOrderTools::preview_customer( [ 'order_id' => 88, 'fields' => [ 'billing_name' => '王＊＊' ] ] ) ), 'ys_mcp_masked_value' ];
			$out['沒有送出任何表單']   = [ array_filter( $GLOBALS['ys_fake170']['sent'] ?? [], static fn( array $one ): bool => 'GET' !== $one[0] ), [] ];
			$out['真的內容']           = [ [ $order( [ 'billing_name' => '王大明', 'shipping_address' => '光復路 2 號 *請按電鈴' ] ), $who( [ 'birthday' => '1991-01-02', 'expected_birthday' => '1990-05-06' ] ), $who( [ 'birthday' => '' ] ) ], [ true, true, true ] ];
			$out['生日真的不同才說不同'] = [ $r_code( $who( [ 'birthday' => '1991-01-02', 'expected_birthday' => '1980-01-01' ] ) ), 'ys_mcp_yscart_content_changed' ];
			$GLOBALS['wpdb']->rows['wp_ys_ec_orders']['88']['shipping_address'] = '光復路 2 號 **請按電鈴**';
			$out['原本就有星號的那一欄可以改'] = [ $order( [ 'shipping_address' => '光復路 3 號 **請按電鈴**' ] ), true ];
			$out['原本就有星號，遮過的照樣擋'] = [ $r_code( $order( [ 'shipping_address' => '＊＊＊' ] ) ), 'ys_mcp_masked_value' ];
			return $r_same( $out );
		}
	);
}
$r_try(
	'[C5] 工具定義與指引寫到遮個資、include_pii',
	static function () use ( $r_same, $r_has, $r_root, $r_wp ) {
		$guide = (string) file_get_contents( $r_root . '/guides/yscart.md' );
		$line  = static fn( string $start ): string => (string) current( array_filter( explode( "\n", $guide ), static fn( string $one ): bool => 0 === strpos( $one, $start ) ) );
		$out   = [
			'表單工具那一列' => [ $r_has( $line( '| `yscart-admin-form-get` |' ), [ 'include_pii: true', '遮' ] ), true ],
			'改訂單那一列'   => [ $r_has( $line( '| `yscart-order-customer-update` |' ), [ 'include_pii: true' ] ), true ],
			'改生日那一列'   => [ $r_has( $line( '| `yscart-customer-birthday-update` |' ), [ 'include_pii: true' ] ), true ],
			'錯誤說明'       => [ $r_has( $line( '| 遮蔽字樣（`ys_mcp_masked_value`）' ), [ '＊＊', 'include_pii: true' ] ), true ],
		];
		$code = (string) file_get_contents( $r_root . '/src/Tools/YSCart/YSCartPack.php' );
		$at   = strpos( $code, "\$t['admin-form-get'] = [" );
		$out['工具定義'] = [ $r_has( substr( $code, (int) $at, 2600 ), [ "'include_pii' => \$pii", '個資預設遮蔽' ] ), true ];
		return $r_same( $out );
	}
);


/* ───────────── E 備份設定分開 ───────────── */

echo "== E 永遠要核准的操作要不要先備份 ==\n";
$r_del  = YSAbilityPolicy::RISK_DESTRUCTIVE;
$r_edit = YSAbilityPolicy::RISK_WRITE;
$r_try(
	'[E1] 要不要備份：新設定只管「永遠要核准、不是破壞性」的；破壞性的、原本的總開關、沒有 UpdraftPlus 都照舊',
	static function () use ( $r_same, $r_del, $r_edit ) {
		return $r_same(
			[
				'預設：永遠要核准的會備份'         => [ YSPreBackup::needs( $r_edit, true, true, true ), true ],
				'新設定打開：會備份'               => [ YSPreBackup::needs( $r_edit, true, true, true, true ), true ],
				'新設定關掉：不備份'               => [ YSPreBackup::needs( $r_edit, true, true, true, false ), false ],
				'新設定關掉：核准單不寫備份'       => [ YSPreBackup::preview_note( $r_edit, true, true, true, false ), '' ],
				'破壞性、新設定關掉：照樣備份'     => [ YSPreBackup::needs( $r_del, false, true, true, false ), true ],
				'破壞性又永遠要核准：照樣備份'     => [ YSPreBackup::needs( $r_del, true, true, true, false ), true ],
				'破壞性：核准單照樣寫'             => [ YSPreBackup::preview_note( $r_del, true, true, true, false ), YSPreBackup::NOTE_WILL_BACKUP ],
				'總開關關掉：新設定打開也不備份'   => [ YSPreBackup::needs( $r_edit, true, false, true, true ), false ],
				'沒有 UpdraftPlus：不備份'         => [ YSPreBackup::needs( $r_edit, true, true, false, true ), false ],
				'不用核准的一般寫入：本來就不備份' => [ YSPreBackup::needs( $r_edit, false, true, true, true ), false ],
			]
		);
	}
);
$r_try(
	'[E2] 設定：預設打開、只存 0 或 1；原本的總開關預設與清理規則沒有變',
	static function () use ( $r_same ) {
		return $r_same(
			[
				'新設定預設'       => [ YSSettings::DEFAULTS['updraft_pre_backup_always'] ?? null, 1 ],
				'新設定清理'       => [ [ YSSettings::sanitize( 'updraft_pre_backup_always', '7' ), YSSettings::sanitize( 'updraft_pre_backup_always', '0' ) ], [ 1, 0 ] ],
				'總開關預設'       => [ YSSettings::DEFAULTS['updraft_pre_backup'], 1 ],
				'總開關清理'       => [ [ YSSettings::sanitize( 'updraft_pre_backup', '7' ), YSSettings::sanitize( 'updraft_pre_backup', 0 ) ], [ 1, 0 ] ],
			]
		);
	}
);
if ( $r_wp ) {
	$r_skipped( '[E3～E5] 開單、已經開的單、設定頁與存檔', '測試站不改真的設定；本機用替身跑，測試站跑 110b、110d' );
} else {
	/** 換一組存過的設定。 */
	$r_set = static function ( array $all ): void {
		$rows = [];
		foreach ( $all as $key => $value ) {
			$rows[ $key ] = [ 'setting_key' => $key, 'setting_value' => (string) json_encode( $value ), 'updated_at' => '2026-12-30 00:00:00' ];
		}
		$GLOBALS['wpdb']->rows['wp_ys_mcp_settings'] = $rows;
		YSSettings::flush_cache();
	};
	$r_try(
		'[E3] 開單時：照網站存的設定決定；只存過原本總開關的網站，行為不變',
		static function () use ( $r_same, $r_set, $r_del, $r_edit ) {
			$GLOBALS['updraftplus'] = new \UpdraftPlus();
			$always                 = new \WP_Ability( 'acme/rename', [ 'ys_always_approval' => true ] );
			$plain                  = new \WP_Ability( 'acme/remove' );
			try {
				$r_set( [ 'updraft_pre_backup' => 1 ] );
				$old = [ YSPreBackup::plan( $always, $r_edit ), YSPreBackup::plan( $plain, $r_del ) ];
				$r_set( [ 'updraft_pre_backup' => 0 ] );
				$off = YSPreBackup::plan( $always, $r_edit );
				$r_set( [ 'updraft_pre_backup' => 1, 'updraft_pre_backup_always' => 0 ] );
				$new = [ YSPreBackup::plan( $always, $r_edit ), YSPreBackup::plan( $always, $r_del ), YSPreBackup::plan( $plain, $r_del ) ];
			} finally {
				unset( $GLOBALS['updraftplus'] );
				$r_set( [] );
			}
			$yes = [ 'required' => true, 'note' => YSPreBackup::NOTE_WILL_BACKUP ];
			$no  = [ 'required' => false, 'note' => '' ];
			return $r_same(
				[
					'只存過總開關（開）' => [ $old, [ $yes, $yes ] ],
					'只存過總開關（關）' => [ $off, $no ],
					'關掉新設定'         => [ $new, [ $no, $yes, $yes ] ],
				]
			);
		}
	);
	$r_try(
		'[E4] 已經開的單：關掉新設定之後，永遠要核准的不等備份直接執行；破壞性的照樣要先備份',
		static function () use ( $r_same, $r_set, $r_del, $r_edit ) {
			$gate = static function ( string $risk, string $state ) {
				$GLOBALS['wpdb']->rows['wp_ys_mcp_approvals'] = [
					'9' => [ 'id' => '9', 'agent_id' => '3', 'user_id' => '1', 'ability' => 'acme/x', 'input_hash' => 'h', 'risk' => $risk, 'status' => YSApprovalRepository::STATUS_APPROVED, 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ), 'backup_state' => $state, 'backup_job' => '', 'backup_note' => '原本的說明' ],
				];
				$r = YSPreBackup::gate( 9, 3, 1, 'acme/x', 'h' );
				return [ is_wp_error( $r ) ? $r->get_error_code() : 'ok', $GLOBALS['wpdb']->rows['wp_ys_mcp_approvals']['9']['backup_state'] ];
			};
			$r_set( [ 'updraft_pre_backup' => 1, 'updraft_pre_backup_always' => 0 ] );
			$off = [ $gate( $r_edit, 'required' ), $gate( $r_edit, 'failed' ), $gate( $r_del, 'required' ), $gate( $r_del, 'failed' ) ];
			$r_set( [ 'updraft_pre_backup' => 1 ] );
			$on = [ $gate( $r_edit, 'required' ), $gate( $r_edit, 'failed' ) ];
			$r_set( [] );
			return $r_same(
				[
					'關掉新設定' => [ $off, [ [ 'ok', 'skipped' ], [ 'ok', 'skipped' ], [ 'approval_backup_failed', 'failed' ], [ 'approval_backup_failed', 'failed' ] ] ],
					'新設定沒動' => [ $on, [ [ 'approval_backup_failed', 'failed' ], [ 'approval_backup_failed', 'failed' ] ] ],
				]
			);
		}
	);
	$r_try(
		'[E5] 設定頁：開關放在原本那個的下面、照存的值顯示；存檔會存；沒送這一欄就不動原本的值',
		static function () use ( $r_same, $r_set ) {
			$page = static function () use ( $r_set ): string {
				ob_start();
				YSAdminMenu::include_template( 'admin/settings.php', [ 'settings' => YSSettings::all() ] );
				return (string) ob_get_clean();
			};
			$save = static function ( array $post ): array {
				$_POST = $post;
				try {
					YSAdminAjax::settings_save();
				} catch ( \YSFake170Json $e ) {
					return [ $e->ok, YSSettings::get( 'updraft_pre_backup' ), YSSettings::get( 'updraft_pre_backup_always' ) ];
				} finally {
					$_POST = [];
				}
				return [ 'no answer' ];
			};
			$box  = '<input type="checkbox" name="updraft_pre_backup_always" value="1" ';
			$base = [ 'updraft_pre_backup' => '1', 'updraft_reuse_minutes' => '10', 'updraft_backup_timeout_minutes' => '30' ];
			$r_set( [] );
			$on    = $page();
			$saved = $save( $base + [ 'updraft_pre_backup_always' => '0' ] );
			$off   = $page();
			$keep  = $save( $base );
			$back  = $save( $base + [ 'updraft_pre_backup_always' => '1' ] );
			$r_set( [] );
			$first = (int) strpos( $on, 'type="checkbox" name="updraft_pre_backup"' );
			$next  = (int) strpos( $on, $box );
			return $r_same(
				[
					'預設打開'           => [ false !== strpos( $on, $box . ' checked="checked"' ), true ],
					'沒勾也會送出 0'     => [ substr_count( $on, '<input type="hidden" name="updraft_pre_backup_always" value="0">' ), 1 ],
					'在原本那個的下面'   => [ $first > 0 && $next > $first && $next < (int) strpos( $on, 'name="updraft_reuse_minutes"' ), true ],
					'存成關掉'           => [ $saved, [ true, 1, 0 ] ],
					'關掉後顯示沒有勾'   => [ false !== strpos( $off, $box . '>' ), true ],
					'沒送這一欄：不動'   => [ $keep, [ true, 1, 0 ] ],
					'再打開'             => [ $back, [ true, 1, 1 ] ],
				]
			);
		}
	);
}
$r_try(
	'[E6] 說明文件與工具寫到新設定',
	static function () use ( $r_root, $r_same, $r_has ) {
		$name = '永遠要核准、但不是破壞性的操作，也先備份';
		return $r_same(
			[
				'設定頁'          => [ $r_has( (string) file_get_contents( $r_root . '/templates/admin/settings.php' ), [ $name ] ), true ],
				'UpdraftPlus 指引' => [ $r_has( (string) file_get_contents( $r_root . '/guides/updraftplus.md' ), [ $name ] ), true ],
				'README'          => [ $r_has( (string) file_get_contents( $r_root . '/README.md' ), [ $name ] ), true ],
				'備份狀態工具'    => [ $r_has( (string) file_get_contents( $r_root . '/src/Tools/UpdraftPlus/YSUpdraftTools.php' ), [ "'updraft_pre_backup_always'" ] ), true ],
			]
		);
	}
);

/* ───────────── D 註冊失效時資料表不開放 ───────────── */

echo "== D 模組資料表：永不開放、註冊失效 ==\n";
/** 建一個暫時的模組外掛檔；include 它得到註冊用的回呼，怎麼註冊看 $GLOBALS['ys_fake170_reg'][代稱]。$r_domain＝Text Domain（空的＝跟代稱一樣）。 */
$r_plugin = static function ( string $r_slug, string $r_name, string $r_const, string $r_domain = '' ): void {
	$r_domain = '' === $r_domain ? $r_slug : $r_domain;
	mkdir( WP_PLUGIN_DIR . '/' . $r_slug );
	file_put_contents(
		WP_PLUGIN_DIR . '/' . $r_slug . '/' . $r_slug . '.php',
		"<?php\n/*\nPlugin Name: {$r_name}\nText Domain: {$r_domain}\nVersion: 1.0\nAuthor: YANGSHEEP DESIGN\n*/\ndefined( '{$r_const}_VERSION' ) || define( '{$r_const}_VERSION', '1.0' );\n"
		. "return static function ( \$registrar ): void {\n\t\$do = \$GLOBALS['ys_fake170_reg']['{$r_slug}'];\n\tif ( 'throw' === \$do ) {\n\t\tthrow new \\RuntimeException( '讀不到自己的設定' );\n\t}\n"
		. "\tif ( 'late' === \$do ) {\n\t\t\$GLOBALS['ys_fake170_late'] = static function () use ( \$registrar ): void {\n\t\t\t\$registrar->module( '{$r_slug}', [ 'contract' => 1 ] );\n\t\t};\n\t\treturn;\n\t}\n\t\$registrar->module( \$do[0], \$do[1] );\n};\n"
	);
};
if ( $r_wp ) {
	$r_skipped( '[D1～D10、D13～D15] 註冊、失效、解除的各種情況', '本機用替身跑；測試站用真的資料庫走一次，看 [D12]' );
} else {
	// 兩個模組外掛：診所（ys_care_clinic_*、ys_cc_*）與前綴比較短的照護（ys_care_*）。
	foreach ( [ 'ys-care-clinic' => [ '診所預約', 'YS_CC' ], 'ys-care' => [ '照護', 'YS_CARE' ] ] as $r_slug => [ $r_name, $r_const ] ) {
		$r_plugin( $r_slug, $r_name, $r_const );
	}
	file_put_contents( WP_PLUGIN_DIR . '/ys-care/settings.php', "<?php\nfunction ys_care_settings(): void {\n\tregister_setting( 'ys_care', 'ys_care_clinic_rules' );\n}\n" ); // [F4] 用。
	$r_col = [ 'id' => '', 'title' => '' ];
	$GLOBALS['wpdb']->made = [ 'wp_ys_care_clinic_patients' => $r_col, 'wp_ys_care_clinic_slots' => $r_col, 'wp_ys_cc_notes' => $r_col, 'wp_ys_care_doctors' => $r_col ];
	/** 診所的註冊。 */
	$r_clinic = static fn( array $more = [] ): array => [ 'ys-care-clinic', $more + [ 'contract' => 1, 'name' => '診所預約', 'prefixes' => [ 'ys_cc' ], 'tables' => [ 'ys_care_clinic_slots' => [] ] ] ];
	/** 換一個請求：哪些外掛啟用、各自怎麼註冊（null＝沒有掛）。 */
	$r_boot = static function ( array $reg ): void {
		$GLOBALS['ys_fake170_reg']      = $reg;
		$GLOBALS['ys_fake170']['active'] = array_map( static fn( string $slug ): string => "{$slug}/{$slug}.php", array_keys( $reg ) );
		// 照護外掛只在要用時放進外掛資料夾：它裝著的話，診所的前綴 ys_care_clinic 會因為跟它的 ys_care 重疊而被拒收。
		$folder = [ WP_CONTENT_DIR . '/off-ys-care', WP_PLUGIN_DIR . '/ys-care' ];
		$on     = array_key_exists( 'ys-care', $reg );
		if ( is_dir( $folder[ $on ? 0 : 1 ] ) ) {
			rename( $folder[ $on ? 0 : 1 ], $folder[ $on ? 1 : 0 ] );
		}
		remove_all_filters( 'ys_mcp_register' );
		foreach ( $reg as $slug => $do ) {
			if ( null !== $do ) {
				add_action( 'ys_mcp_register', include WP_PLUGIN_DIR . "/{$slug}/{$slug}.php" );
			}
		}
		YSSettings::flush_cache();
		YSModuleRegistrations::reset( true );
		YSModuleRegistry::reset();
		foreach ( empty( $GLOBALS['ys_fake170_quiet'] ) ? array_keys( $reg ) : [] as $slug ) {
			YSModuleRegistrations::module( $slug ); // 真的請求裡，內容模型與工具清單會問到。
		}
	};
	/** 忘掉全部紀錄。 */
	$r_forget = static function (): void {
		unset( $GLOBALS['wpdb']->rows['wp_ys_mcp_settings']['module_memory'] );
		$GLOBALS['wpdb']->writes = [];
	};
	$r_writes = static fn(): int => $GLOBALS['wpdb']->writes['module_memory'] ?? 0;
	$r_tables = static fn( string $slug ): array => array_map( static fn( string $t ): string => substr( $t, 3 ), YSModuleRegistry::tables_of( $slug ) );
	/** 用工具查一張表：回錯誤代碼，查得到回空字串。 */
	$r_query = static fn( string $slug, string $table ): string => $r_code( YSModuleTableTools::describe( [ 'module' => $slug, 'table' => $table ] ) );
	$r_all   = [ 'ys_care_clinic_patients', 'ys_care_clinic_slots' ]; // ys_cc 是註冊時才宣告的前綴，自動偵測看不出來。

	$r_try(
		'[D1] 從來沒有註冊過的模組照舊自動偵測；沒有新鍵的舊註冊照舊；成功的註冊記一次，內容沒變不再寫、變了才寫',
		static function () use ( $r_same, $r_boot, $r_forget, $r_writes, $r_tables, $r_clinic, $r_all, $r_query ) {
			$out = [];
			$r_forget();
			$r_boot( [ 'ys-care-clinic' => null, 'ys-care' => null ] );
			$out['自動偵測']       = [ [ $r_tables( 'ys-care-clinic' ), $r_tables( 'ys-care' ), $r_query( 'ys-care-clinic', 'ys_care_clinic_patients' ), $r_writes() ], [ $r_all, [ 'ys_care_doctors' ], '', 0 ] ];
			$r_boot( [ 'ys-care-clinic' => $r_clinic() ] );
			$out['舊註冊照舊']     = [ [ YSModuleRegistrations::module( 'ys-care-clinic' )['status'], $r_tables( 'ys-care-clinic' ), YSModuleRegistrations::errors() ], [ 'active', [ 'ys_care_clinic_slots' ], [] ] ];
			$out['記一次']         = [ $r_writes(), 1 ];
			$r_boot( [ 'ys-care-clinic' => $r_clinic() ] );
			$r_boot( [ 'ys-care-clinic' => $r_clinic( [ 'description' => '換說明不算變' ] ) ] );
			$out['沒變不再寫']     = [ $r_writes(), 1 ];
			$r_boot( [ 'ys-care-clinic' => $r_clinic( [ 'closed_tables' => [ 'ys_care_clinic_patients' ] ] ) ] );
			$out['變了才寫']       = [ $r_writes(), 2 ];
			$out['契約版本沒有動'] = [ YSModuleRegistrations::CONTRACT, 1 ];
			$out['記的身分']       = [ array_keys( (array) YSSettings::get( 'module_memory' ) ), [ 'plugin:ys-care-clinic/' ] ];
			return $r_same( $out );
		}
	);
	$r_try(
		'[D2] 成功註冊過、後來失效（例外、沒有掛、代稱寫錯、契約版本、太晚、撞名）：資料表一律不開放，錯誤寫原因與下一步',
		static function () use ( $r_same, $r_boot, $r_forget, $r_tables, $r_clinic, $r_has, $r_text, $r_query ) {
			$out  = [];
			$ways = [
				'例外'         => [ 'throw', '註冊程式執行時出錯' ],
				'沒有掛'       => [ null, '每個請求都執行' ],
				'代稱寫錯'     => [ [ 'ys-clinic', [ 'contract' => 1 ] ], '代稱不是自己的' ],
				'契約版本太新' => [ [ 'ys-care-clinic', [ 'contract' => 9 ] ], '契約版本不支援' ],
				'沒寫契約版本' => [ [ 'ys-care-clinic', [] ], '沒寫契約版本' ],
				'太晚'         => [ 'late', '收集結束後才註冊' ],
				'撞名'         => [ $r_clinic(), '撞名' ],
			];
			foreach ( $ways as $what => [ $do, $why ] ) {
				$r_forget();
				$r_boot( [ 'ys-care-clinic' => $r_clinic() ] );
				$twin = WPMU_PLUGIN_DIR . '/ys-care-clinic.php';
				if ( '撞名' === $what ) {
					file_put_contents( $twin, "<?php\n/* Plugin Name: 另一個 */\n" );
				}
				$r_boot( [ 'ys-care-clinic' => $do ] );
				if ( 'late' === $do ) {
					$GLOBALS['ys_fake170_late']();
				}
				$no                  = YSModuleTableTools::query( [ 'module' => 'ys-care-clinic', 'table' => 'ys_care_clinic_slots' ] );
				$out[ $what ]        = [ [ $r_tables( 'ys-care-clinic' ), $r_query( 'ys-care-clinic', 'ys_cc_notes' ), $r_query( 'ys-care-clinic', 'ys_care_clinic_patients' ) ], [ [], 'ys_mcp_module_registration_lost', 'ys_mcp_module_registration_lost' ] ];
				$out[ $what . '：訊息' ] = [ $r_has( $r_text( $no ), [ $why, '模組註冊', '改回自動偵測' ] ) ? '' : $r_text( $no ), '' ];
				if ( is_file( $twin ) ) {
					unlink( $twin );
				}
			}
			$r_boot( [ 'ys-care-clinic' => $r_clinic() ] );
			$out['註冊修好就恢復'] = [ $r_tables( 'ys-care-clinic' ), [ 'ys_care_clinic_slots' ] ];
			return $r_same( $out );
		}
	);
	$r_try(
		'[D3] 沒有成功註冊過，但這次看得出它要註冊、只是出錯：一樣不開放',
		static function () use ( $r_same, $r_boot, $r_forget, $r_tables, $r_query ) {
			$r_forget();
			$r_boot( [ 'ys-care-clinic' => 'throw', 'ys-care' => null ] );
			return $r_same(
				[
					'出錯的'       => [ [ $r_tables( 'ys-care-clinic' ), $r_query( 'ys-care-clinic', 'ys_cc_notes' ) ], [ [], 'ys_mcp_module_registration_lost' ] ],
					'別的模組照舊' => [ $r_tables( 'ys-care' ), [ 'ys_care_doctors' ] ],
				]
			);
		}
	);
	$r_try(
		'[D4] 永不開放的表：同時列在 tables 以不開放為準；寫法檢查；失效、停用、別的模組（自動偵測或註冊宣告）都查不到',
		static function () use ( $r_same, $r_boot, $r_forget, $r_tables, $r_clinic, $r_query, $r_has ) {
			$out    = [];
			$closed = $r_clinic( [ 'tables' => [ 'ys_care_clinic_slots' => [], 'wp_ys_care_clinic_patients' => [] ], 'closed_tables' => [ 'WP_YS_Care_Clinic_Patients', 'ys_cc_notes' => '病歷', 'ys_care_clinic_later', 'users', 'ys_mcp_agents', 'ys_care_doctors', 'a b', [] ] ] );
			$r_forget();
			$r_boot( [ 'ys-care-clinic' => $closed ] );
			$mod           = YSModuleRegistrations::module( 'ys-care-clinic' );
			$bad           = array_column( array_filter( $mod['rejected'], static fn( array $row ): bool => 'closed_tables' === $row['section'] ), 'reason', 'item' );
			$out['收下的'] = [ $mod['closed_tables'] ?? null, [ 'ys_care_clinic_patients', 'ys_cc_notes', 'ys_care_clinic_later' ] ];
			$out['不收的'] = [ array_map( 'strval', array_keys( $bad ) ), [ 'users', 'ys_mcp_agents', 'ys_care_doctors', 'a b', 'array' ] ];
			$both          = array_values( array_filter( $mod['rejected'], static fn( array $row ): bool => 'tables' === $row['section'] ) );
			$out['重複列'] = [ [ count( $both ), $both[0]['item'] ?? '', $r_has( $both[0]['reason'] ?? '', [ 'closed_tables', '不開放為準' ] ) ], [ 1, 'ys_care_clinic_patients', true ] ];
			$out['自己']   = [ [ $r_tables( 'ys-care-clinic' ), $r_query( 'ys-care-clinic', 'ys_care_clinic_slots' ), $r_query( 'ys-care-clinic', 'ys_care_clinic_patients' ), $r_query( 'ys-care-clinic', 'wp_ys_cc_notes' ) ], [ [ 'ys_care_clinic_slots' ], '', 'ys_mcp_table_closed', 'ys_mcp_table_closed' ] ];
			$r_boot( [ 'ys-care-clinic' => 'throw', 'ys-care' => null ] );
			$out['失效']   = [ [ $r_tables( 'ys-care-clinic' ), $r_tables( 'ys-care' ) ], [ [], [ 'ys_care_doctors' ] ] ];
			$r_boot( [ 'ys-care' => null ] );
			$out['診所停用、別的模組自動偵測'] = [ [ $r_tables( 'ys-care' ), $r_query( 'ys-care', 'ys_care_clinic_patients' ), $r_query( 'ys-care', 'ys_care_clinic_slots' ) ], [ [ 'ys_care_doctors' ], 'ys_mcp_table_closed', 'ys_mcp_table_held' ] ];
			$r_boot( [ 'ys-care' => [ 'ys-care', [ 'contract' => 1, 'tables' => [ 'ys_care_doctors' => [] ] + [ 'ys_care_clinic_patients' => [] ] ] ] ] );
			$out['別的模組註冊宣告同一張'] = [ [ in_array( 'ys_care_clinic_patients', $r_tables( 'ys-care' ), true ), in_array( 'ys_care_doctors', $r_tables( 'ys-care' ), true ), '' !== $r_query( 'ys-care', 'ys_care_clinic_patients' ) ], [ false, true, true ] ];
			return $r_same( $out );
		}
	);
	$r_try(
		'[D5] 模組在黑名單：註冊的「永不開放」照樣有效，它前綴的表也不會算到別的模組',
		static function () use ( $r_same, $r_boot, $r_forget, $r_tables, $r_clinic, $r_set, $r_query ) {
			$r_forget();
			$r_set( [ 'module_blocklist' => 'ys-care-clinic' ] );
			$r_boot( [ 'ys-care-clinic' => $r_clinic( [ 'closed_tables' => [ 'ys_care_clinic_patients' ] ] ), 'ys-care' => null ] );
			$got = [ YSModuleRegistrations::module( 'ys-care-clinic' )['status'], $r_tables( 'ys-care' ), $r_query( 'ys-care', 'ys_care_clinic_patients' ) ];
			$r_set( [] );
			return $r_same( [ '黑名單' => [ $got, [ 'inactive', [ 'ys_care_doctors' ], 'ys_mcp_table_closed' ] ] ] );
		}
	);
	$r_try(
		'[D6] 核准前驗證與預覽不寫；資料庫讀不到紀錄時不寫、自動偵測的表先不開放',
		static function () use ( $r_same, $r_boot, $r_forget, $r_tables, $r_writes, $r_clinic, $r_query ) {
			$out = [];
			$r_forget();
			\YangSheep\MCP\Security\YSReadOnlyGuard::run( static function () use ( $r_boot, $r_clinic ): void {
				$r_boot( [ 'ys-care-clinic' => $r_clinic() ] );
			} );
			$out['唯讀時不寫']       = [ $r_writes(), 0 ];
			$r_boot( [ 'ys-care-clinic' => $r_clinic() ] );
			$GLOBALS['wpdb']->broken = "'module_memory'";
			$r_boot( [ 'ys-care-clinic' => $r_clinic( [ 'closed_tables' => [ 'ys_cc_notes' ] ] ), 'ys-care' => null ] );
			$out['讀不到時不寫']     = [ $r_writes(), 1 ];
			$out['讀不到時不開放']   = [ [ $r_tables( 'ys-care' ), $r_query( 'ys-care', 'ys_care_doctors' ) ], [ [], 'ys_mcp_module_registration_lost' ] ];
			$r_boot( [ 'ys-care-clinic' => $r_clinic() ] );
			$out['有註冊的照註冊']   = [ $r_tables( 'ys-care-clinic' ), [ 'ys_care_clinic_slots' ] ];
			$GLOBALS['wpdb']->broken = '';
			$r_boot( [ 'ys-care-clinic' => $r_clinic(), 'ys-care' => null ] );
			$out['恢復後照舊']       = [ $r_tables( 'ys-care' ), [ 'ys_care_doctors' ] ];
			return $r_same( $out );
		}
	);
	$r_ajax = static function ( array $post ) use ( $r_boot ): array {
		$_POST = $post;
		try {
			YSAdminAjax::module_release();
		} catch ( \YSFake170Json $done ) {
			return [ $done->ok, (string) ( $done->data['message'] ?? '' ) ];
		} finally {
			$_POST = [];
		}
		return [ false, '沒有回應' ];
	};
	$r_page_m = static function () use ( $r_root ): string {
		$ys_mcp = YSModuleRegistrations::admin_data();
		ob_start();
		include $r_root . '/templates/admin/modules.php';
		return (string) ob_get_clean();
	};
	$r_try(
		'[D7] 後台：列出失效的模組、原因、永不開放的表；先改回自動偵測，永不開放的表另外清；重新註冊成功就恢復照註冊',
		static function () use ( $r_same, $r_boot, $r_forget, $r_tables, $r_clinic, $r_ajax, $r_page_m, $r_has, $r_query, $r_all ) {
			$out    = [];
			$closed = $r_clinic( [ 'closed_tables' => [ 'ys_care_clinic_patients' ] ] );
			$id     = 'plugin:ys-care-clinic/';
			$button = static fn( string $page, string $step ): bool => 1 === preg_match( '/<button type="button"[^>]*data-ys-mcp-action="ys_mcp_module_release"[^>]*data-module="' . preg_quote( $id, '/' ) . '"[^>]*data-step="' . $step . '"[^>]*data-confirm="/', $page );
			$r_forget();
			$r_boot( [ 'ys-care-clinic' => $closed ] );
			$page = $r_page_m();
			$out['採用中：明細列出、沒有解除鈕'] = [ [ $r_has( $page, [ '永不開放的表', 'ys_care_clinic_patients' ] ), $button( $page, 'detect' ) ], [ true, false ] ];
			$r_boot( [ 'ys-care-clinic' => 'throw' ] );
			$page = $r_page_m();
			$out['失效：原因與按鈕']   = [ [ $r_has( $page, [ '註冊沒有生效', '診所預約', '模組的註冊程式執行時出錯', '永不開放的表：ys_care_clinic_patients', '<td class="ys-mcp-nowrap">先不開放</td>' ] ), $button( $page, 'detect' ), $button( $page, 'clear' ) ], [ true, true, false ] ];
			$out['先清永不開放：不准'] = [ [ $r_ajax( [ 'module' => $id, 'step' => 'clear' ] )[0], $r_query( 'ys-care-clinic', 'ys_care_clinic_patients' ) ], [ false, 'ys_mcp_module_registration_lost' ] ];
			$out['沒有這個模組']       = [ $r_ajax( [ 'module' => 'plugin:nobody/', 'step' => 'detect' ] )[0], false ];
			$out['改回自動偵測']       = [ [ $r_ajax( [ 'module' => $id, 'step' => 'detect' ] )[0], $r_tables( 'ys-care-clinic' ), $r_query( 'ys-care-clinic', 'ys_care_clinic_patients' ) ], [ true, [ 'ys_care_clinic_slots' ], 'ys_mcp_table_closed' ] ];
			$r_boot( [ 'ys-care-clinic' => null ] );
			$page = $r_page_m();
			$out['下一個請求也一樣']   = [ [ $r_tables( 'ys-care-clinic' ), $button( $page, 'detect' ), $button( $page, 'clear' ), $r_has( $page, [ '已改回自動偵測' ] ) ], [ [ 'ys_care_clinic_slots' ], false, true, true ] ];
			$out['清永不開放的表']     = [ [ $r_ajax( [ 'module' => $id, 'step' => 'clear' ] )[0], $r_tables( 'ys-care-clinic' ) ], [ true, $r_all ] ];
			$r_boot( [ 'ys-care-clinic' => $closed ] );
			$out['重新註冊：照註冊']   = [ $r_tables( 'ys-care-clinic' ), [ 'ys_care_clinic_slots' ] ];
			YSModuleMemory::note_connection(); // AI 連線也收到了：解除到這裡為止（後台收到不算，見 [G3]）。
			$r_boot( [ 'ys-care-clinic' => null ] );
			$out['再失效：又不開放']   = [ $r_tables( 'ys-care-clinic' ), [] ];
			$GLOBALS['ys_fake170']['caps'][1] = [];
			$out['不是管理員不准']         = [ $r_ajax( [ 'module' => $id, 'step' => 'detect' ] )[0], false ];
			$GLOBALS['ys_fake170']['caps'][1] = [ 'manage_options' ];
			$r_boot( [ 'ys-care-clinic' => $closed ] );
			$out['還在註冊的不能解除']     = [ [ $r_ajax( [ 'module' => $id, 'step' => 'detect' ] )[0], $r_tables( 'ys-care-clinic' ) ], [ false, [ 'ys_care_clinic_slots' ] ] ];
			return $r_same( $out );
		}
	);
	$r_try(
		'[D8] 後台：從沒成功過的、停用的、已經移除的模組也列得出來、解得開；沒有失效的不多一張卡',
		static function () use ( $r_same, $r_boot, $r_forget, $r_tables, $r_clinic, $r_ajax, $r_page_m, $r_has ) {
			$out = [];
			$id  = 'plugin:ys-care-clinic/';
			$r_forget();
			$r_boot( [ 'ys-care' => null ] );
			$out['沒有失效']         = [ $r_has( $r_page_m(), [ '註冊沒有生效' ] ), false ];
			$r_boot( [ 'ys-care-clinic' => 'throw' ] );
			$out['從沒成功過']       = [ [ $r_has( $r_page_m(), [ '註冊沒有生效', 'data-module="' . $id . '"' ] ), $r_ajax( [ 'module' => $id, 'step' => 'detect' ] )[0], count( $r_tables( 'ys-care-clinic' ) ) ], [ true, true, 2 ] ];
			$r_boot( [ 'ys-care-clinic' => 'throw' ] );
			$out['還在出錯也照解除'] = [ count( $r_tables( 'ys-care-clinic' ) ), 2 ];
			$r_boot( [ 'ys-care-clinic' => $r_clinic() ] );
			YSModuleMemory::note_connection(); // AI 連線收到，解除到這裡為止。
			$r_boot( [ 'ys-care' => null ] );
			$out['停用中']           = [ $r_has( $r_page_m(), [ '診所預約', '沒有啟用' ] ), true ];
			$folder = WP_PLUGIN_DIR . '/ys-care-clinic';
			rename( $folder, WP_CONTENT_DIR . '/away' );
			$r_boot( [ 'ys-care' => null ] );
			$out['已經移除']         = [ [ $r_has( $r_page_m(), [ '診所預約', '不在站上' ] ), $r_tables( 'ys-care' ), $r_ajax( [ 'module' => $id, 'step' => 'detect' ] )[0], $r_tables( 'ys-care' ), (array) YSSettings::get( 'module_memory' ) ], [ true, [ 'ys_care_doctors' ], true, [ 'ys_care_clinic_patients', 'ys_care_clinic_slots', 'ys_care_doctors' ], [] ] ];
			rename( WP_CONTENT_DIR . '/away', $folder );
			return $r_same( $out );
		}
	);
	$r_try(
		'[D13] 附加外掛記下的前綴跟母外掛一樣長，但那是母外掛的本名（Text Domain 寫母外掛的、prefixes 宣告母外掛的）：附加外掛出錯、停用、移除之後，母外掛的表與設定照樣查得到；附加外掛自己的（前綴比較長）才擋',
		static function () use ( $r_same, $r_boot, $r_forget, $r_tables, $r_query, $r_plugin, $r_col ) {
			$out    = [];
			$made   = $GLOBALS['wpdb']->made;
			$folder = WP_PLUGIN_DIR . '/ys-care-report';
			$GLOBALS['wpdb']->made = [ 'wp_ys_care_doctors' => $r_col, 'wp_ys_care_report_rows' => $r_col ];
			add_option( 'ys_care_hours', [ 'a' => 1 ] );
			add_option( 'ys_care_report_days', [ 'a' => 1 ] );
			$see  = static fn(): array => [ $r_tables( 'ys-care' ), array_keys( YSModuleRegistry::options_of( 'ys-care' ) ), $r_query( 'ys-care', 'ys_care_doctors' ), $r_query( 'ys-care', 'ys_care_report_rows' ) ];
			$want = [ [ 'ys_care_doctors' ], [ 'ys_care_hours' ], '', 'ys_mcp_table_held' ];
			foreach ( [ 'Text Domain' => [ 'ys-care', [] ], 'prefixes' => [ '', [ 'prefixes' => [ 'ys_care' ] ] ] ] as $what => [ $domain, $more ] ) {
				$r_plugin( 'ys-care-report', '照護報表', 'YS_CARE_REPORT', $domain );
				$r_forget();
				$r_boot( [ 'ys-care' => null, 'ys-care-report' => [ 'ys-care-report', $more + [ 'contract' => 1, 'name' => '照護報表', 'tables' => [ 'ys_care_report_rows' => [] ] ] ] ] );
				$out[ $what . '：記下的前綴' ] = [ in_array( 'ys_care', ( (array) YSSettings::get( 'module_memory' ) )['plugin:ys-care-report/']['prefixes'], true ), true ];
				$out[ $what . '：啟用中' ]     = [ array_slice( $see(), 0, 3 ), array_slice( $want, 0, 3 ) ];
				$r_boot( [ 'ys-care' => null, 'ys-care-report' => 'throw' ] );
				$out[ $what . '：出錯' ]       = [ $see(), $want ];
				$r_boot( [ 'ys-care' => null ] );
				$out[ $what . '：停用' ]       = [ $see(), $want ];
				unlink( $folder . '/ys-care-report.php' );
				rmdir( $folder );
				$r_boot( [ 'ys-care' => null ] );
				$out[ $what . '：移除' ]       = [ $see(), $want ];
			}
			delete_option( 'ys_care_hours' );
			delete_option( 'ys_care_report_days' );
			$GLOBALS['wpdb']->made = $made;
			return $r_same( $out );
		}
	);
	$r_try(
		'[D15] 反過來：註冊沒有生效的模組，代稱就是那個前綴（它的本名）時，前綴一樣長也擋——同一外掛的另一份、代稱排在前面的附加外掛、換了資料夾名；改回自動偵測就照舊',
		static function () use ( $r_same, $r_boot, $r_forget, $r_tables, $r_query, $r_plugin, $r_ajax, $r_col ) {
			$out   = [];
			$made  = $GLOBALS['wpdb']->made;
			$home  = WP_PLUGIN_DIR . '/ys-care';
			$away  = WP_CONTENT_DIR . '/away';
			$close = static function ( string $slug ): void {
				unlink( WP_PLUGIN_DIR . "/{$slug}/{$slug}.php" );
				rmdir( WP_PLUGIN_DIR . '/' . $slug );
			};
			$GLOBALS['wpdb']->made = [ 'wp_ys_care_doctors' => $r_col, 'wp_ys_care_patients' => $r_col ];
			add_option( 'ys_care_hours', [ 'a' => 1 ] );
			$care = [ 'ys-care', [ 'contract' => 1, 'name' => '照護', 'tables' => [ 'ys_care_doctors' => [ 'pii' => [ 'title' ] ] ], 'options' => [ 'ys_care_hours' => [ 'writable' => false ] ], 'closed_tables' => [ 'ys_care_patients' ] ] ];
			$see  = static function ( string $slug ) use ( $r_tables, $r_query ): array {
				$error = YSModuleMemory::held_option_error( $slug, 'ys_care_hours' );
				return [ $r_tables( $slug ), array_keys( YSModuleRegistry::options_of( $slug ) ), $r_query( $slug, 'ys_care_doctors' ), $r_query( $slug, 'ys_care_patients' ), null === $error ? '' : $error->get_error_code() ];
			};
			$held = [ [], [], 'ys_mcp_table_held', 'ys_mcp_table_closed', 'ys_mcp_module_option_held' ];
			// 站上有同一外掛的兩份：有註冊的停用，改用 Text Domain 一樣、沒有寫註冊的舊版。
			$r_plugin( 'ys-care-old', '照護（舊版）', 'YS_CARE', 'ys-care' );
			$r_forget();
			$r_boot( [ 'ys-care' => $care ] );
			$r_boot( [ 'ys-care-old' => null ] );
			$out['同一外掛的另一份'] = [ $see( 'ys-care-old' ), $held ];
			$out['改回自動偵測'] = [ $r_ajax( [ 'module' => 'plugin:ys-care/', 'step' => 'detect' ] )[0], true ];
			$r_boot( [ 'ys-care-old' => null ] );
			$out['改回之後照舊'] = [ $see( 'ys-care-old' ), [ [ 'ys_care_doctors' ], [ 'ys_care_hours' ], '', 'ys_mcp_table_closed', '' ] ];
			$close( 'ys-care-old' );
			// 附加外掛的 Text Domain 寫母外掛的、代稱又排在前面：母外掛不用停用，註冊出錯就會算到它。
			$r_plugin( 'care-report', '照護報表', 'CARE_REPORT', 'ys-care' );
			$r_forget();
			$r_boot( [ 'ys-care' => $care, 'care-report' => null ] );
			$r_boot( [ 'ys-care' => 'throw', 'care-report' => null ] );
			$out['附加外掛：母外掛出錯'] = [ $see( 'care-report' ), $held ];
			$r_boot( [ 'ys-care' => null, 'care-report' => null ] );
			$out['附加外掛：母外掛沒收到註冊'] = [ $see( 'care-report' ), $held ];
			$r_boot( [ 'care-report' => null ] );
			$out['附加外掛：母外掛停用'] = [ $see( 'care-report' ), $held ];
			rename( WP_CONTENT_DIR . '/off-ys-care', $away );
			$r_boot( [ 'care-report' => null ] );
			$out['附加外掛：母外掛移除'] = [ $see( 'care-report' ), $held ];
			$close( 'care-report' );
			// 換資料夾名：新的資料夾沒有掛上註冊時，舊資料夾記下的還要擋；註冊正常就照它自己宣告的。
			$r_plugin( 'ys-care-main', '照護', 'YS_CARE', 'ys-care' );
			$r_boot( [ 'ys-care-main' => null ] );
			$out['換資料夾名'] = [ $see( 'ys-care-main' ), $held ];
			$r_boot( [ 'ys-care-main' => [ 'ys-care-main', [ 'closed_tables' => [] ] + $care[1] ] ] );
			$out['換資料夾名、註冊正常'] = [ array_diff_key( $see( 'ys-care-main' ), [ 3 => '' ] ), [ [ 'ys_care_doctors' ], [ 'ys_care_hours' ], '', 4 => '' ] ];
			// 佈景的代稱多一段 theme-，本名是後面那段。
			$rows = [ 'theme:ys-care' => [ 'slug' => 'theme-ys-care' ] + YSSettings::get( 'module_memory' )['plugin:ys-care/'] ];
			YSSettings::set( 'module_memory', $rows );
			$r_boot( [ 'ys-care-main' => null ] );
			$out['換掉的佈景'] = [ $see( 'ys-care-main' ), $held ];
			$close( 'ys-care-main' );
			rename( $away, WP_CONTENT_DIR . '/off-ys-care' );
			delete_option( 'ys_care_hours' );
			$GLOBALS['wpdb']->made = $made;
			return $r_same( $out );
		}
	);
	$r_try(
		'[D14] 宣告永不開放的模組停用、整個移除之後，另一個有註冊的模組宣告同一張表：還是查不到',
		static function () use ( $r_same, $r_boot, $r_forget, $r_tables, $r_clinic, $r_query ) {
			$out = [];
			$r_forget();
			$r_boot( [ 'ys-care-clinic' => $r_clinic( [ 'closed_tables' => [ 'ys_care_clinic_patients' ] ] ) ] );
			$other  = [ 'ys-care' => [ 'ys-care', [ 'contract' => 1, 'tables' => [ 'ys_care_doctors' => [], 'ys_care_clinic_patients' => [] ] ] ] ];
			$folder = WP_PLUGIN_DIR . '/ys-care-clinic';
			$see    = static fn(): array => [ YSModuleRegistrations::module( 'ys-care' )['status'], $r_tables( 'ys-care' ), $r_query( 'ys-care', 'ys_care_clinic_patients' ), $r_query( 'ys-care', 'ys_care_doctors' ) ];
			$want   = [ 'active', [ 'ys_care_doctors' ], 'ys_mcp_table_closed', '' ];
			$r_boot( $other );
			$out['停用'] = [ $see()[2], 'ys_mcp_table_closed' ];
			rename( $folder, WP_CONTENT_DIR . '/away' );
			$r_boot( $other );
			$out['移除'] = [ $see(), $want ];
			$out['真的是宣告了才擋'] = [ in_array( 'wp_ys_care_clinic_patients', YSModuleRegistrations::tables_of( 'ys-care' ), true ), true ];
			rename( WP_CONTENT_DIR . '/away', $folder );
			return $r_same( $out );
		}
	);
	$r_try(
		'[D9] 模組清單、模組說明、站台手冊：管理員看得到「註冊沒有生效」，沒有失效時不出現',
		static function () use ( $r_same, $r_boot, $r_forget, $r_clinic, $r_has ) {
			$out  = [];
			$read = static function (): array {
				$list = array_column( YSModuleTools::list_modules()['modules'], null, 'slug' );
				return [ $list['ys-care-clinic'], (string) wp_json_encode( YSModuleTools::profile( [ 'module' => 'ys-care-clinic', 'sections' => [ 'tables' ] ] ), 320 ), YSModuleGuide::render() ];
			};
			$r_forget();
			$r_boot( [ 'ys-care-clinic' => $r_clinic() ] );
			[ $one, $profile, $guide ] = $read();
			$out['採用中'] = [ [ isset( $one['registration_lost'] ), $r_has( $profile, [ 'registration_lost' ] ), $r_has( $guide, [ '註冊沒有生效' ] ), $one['counts']['tables'] ], [ false, false, false, 1 ] ];
			$r_boot( [ 'ys-care-clinic' => 'throw' ] );
			[ $one, $profile, $guide ] = $read();
			$out['失效']   = [ [ $r_has( (string) ( $one['registration_lost'] ?? '' ), [ '模組的註冊程式執行時出錯' ] ), $r_has( $profile, [ 'registration_lost', '模組工具先不能讀寫它的設定' ] ), $r_has( $guide, [ '註冊沒有生效' ] ), $one['counts']['tables'] ], [ true, true, true, 0 ] ];
			$GLOBALS['ys_fake170']['caps'][1] = [ 'edit_posts' ];
			[ $one, $profile, $guide ] = $read();
			$out['不是管理員不列'] = [ [ isset( $one['registration_lost'] ), $r_has( $profile, [ 'registration_lost' ] ), $r_has( $guide, [ '註冊沒有生效' ] ) ], [ false, false, false ] ];
			$GLOBALS['ys_fake170']['caps'][1] = [ 'manage_options' ];
			return $r_same( $out );
		}
	);
	$r_try(
		'[D10] 設定清理：壞的紀錄丟掉、最多 200 筆；設定鍵存在',
		static function () use ( $r_same ) {
			$ok   = [ 'slug' => 'ys-a', 'name' => '甲', 'prefixes' => [ 'ys_a' ], 'closed' => [ 'ys_a_x' ], 'tools' => [ 'ys-a/del' => 'always', 'ys-a/edit' => 'approval' ], 'released' => 0, 'missed' => 3, 'met' => 2, 'time' => 5 ];
			$many = [];
			for ( $i = 0; $i < 230; $i++ ) {
				$many[ 'plugin:m' . $i . '/' ] = [ 'time' => $i ] + $ok;
			}
			$kept = YSSettings::sanitize( 'module_memory', $many );
			return $r_same(
				[
					'預設'       => [ YSSettings::DEFAULTS['module_memory'] ?? null, [] ],
					'照樣存'     => [ YSSettings::sanitize( 'module_memory', [ 'plugin:ys-a/' => $ok ] ), [ 'plugin:ys-a/' => $ok ] ],
					'壞的丟掉'   => [ YSSettings::sanitize( 'module_memory', [ 'plugin:ys-a/' => '不是陣列', 7 => $ok, 'plugin:b/' => [ 'slug' => 'b', 'prefixes' => 'x', 'closed' => [ 'B B', 3, 'b_ok' ] ] ] ), [ 'plugin:b/' => [ 'slug' => 'b', 'name' => 'b', 'prefixes' => [], 'closed' => [ 'b_ok' ], 'tools' => null, 'released' => 0, 'missed' => 0, 'met' => 0, 'time' => 0 ] ] ],
					'工具清理'   => [ YSSettings::sanitize( 'module_memory', [ 'plugin:ys-a/' => [ 'tools' => [ 'ys-a/z' => 'always', 'ys-a/auto' => 'auto', '不是名稱' => 'always', 5 => 'always', 'ys-a/b' => 'approval' ] ] + $ok ] )['plugin:ys-a/']['tools'], [ 'ys-a/b' => 'approval', 'ys-a/z' => 'always' ] ],
					'不是陣列'   => [ YSSettings::sanitize( 'module_memory', 'x' ), [] ],
					'太多留新的' => [ [ count( $kept ), isset( $kept['plugin:m229/'] ), isset( $kept['plugin:m0/'] ) ], [ 200, true, false ] ],
				]
			);
		}
	);

	/* ───────────── F 註冊失效時：工具的核准等級、設定 ───────────── */

	echo "== F 註冊失效時：工具的核准等級、設定 ==\n";
	/** 放一個工具；執行回呼是那個外掛檔裡的函式（空字串＝不在任何模組裡）。 */
	$r_tool = static function ( string $name, bool $read, string $slug ): void {
		$GLOBALS['ys_fake170']['abilities'][ $name ] = new \WP_Ability( $name, [ 'annotations' => [ 'readonly' => $read, 'destructive' => false ] ], '' === $slug ? 'strlen' : include WP_PLUGIN_DIR . "/{$slug}/{$slug}.php" );
	};
	$r_boot( [ 'ys-care-clinic' => null, 'ys-care' => null ] );
	$r_tool( 'ys-care-clinic/patient-delete', false, 'ys-care-clinic' ); // 宣告 always。
	$r_tool( 'ys-care-clinic/slot-update', false, 'ys-care-clinic' );    // 宣告 approval。
	$r_tool( 'ys-care-clinic/note-add', false, 'ys-care-clinic' );       // 沒有宣告。
	$r_tool( 'ys-care-clinic/slot-list', true, 'ys-care-clinic' );       // 唯讀。
	$r_tool( 'other-name/export', false, 'ys-care-clinic' );             // 診所的，但命名空間看不出來。
	$r_tool( 'ys-care/doctor-update', false, 'ys-care' );
	$r_tool( 'acme/sync', false, '' );
	$r_claims = [ 'ys-care-clinic/patient-delete' => [ 'approval' => 'always' ], 'ys-care-clinic/slot-update' => [ 'approval' => 'approval' ] ];
	/**
	 * 每個工具實際的規則（只列有規則的）：always＝永遠要核准（授權存「自動」也要核准、限網站管理員）、approval＝剛授權時預設要核准。
	 */
	$r_level = static function (): array {
		$out = [];
		foreach ( $GLOBALS['ys_fake170']['abilities'] as $name => $ability ) {
			$always = YSAbilityPolicy::is_always_approval( $ability );
			$now    = [ $always, YSApprovalRules::admin_only_ability( $name ), YSAbilityPolicy::effective_mode( YSAbilityPolicy::risk( $ability ), 'auto', $always ), YSAbilityPolicy::sanitize_mode( $name, 'auto' ), YSAbilityPolicy::default_mode_for( $ability ) ];
			$kind   = array_search( $now, [ 'always' => [ true, true, 'approval', 'approval', 'approval' ], 'approval' => [ false, false, 'auto', 'auto', 'approval' ], '' => [ false, false, 'auto', 'auto', 'auto' ] ], true );
			$out[ $name ] = false === $kind ? $now : $kind;
		}
		return array_filter( $out );
	};
	$r_told  = [ 'ys-care-clinic/patient-delete' => 'always', 'ys-care-clinic/slot-update' => 'approval' ];
	$r_vague = array_fill_keys( [ 'ys-care-clinic/patient-delete', 'ys-care-clinic/slot-update', 'ys-care-clinic/note-add', 'other-name/export' ], 'always' );

	$r_try(
		'[F1] 宣告過「永遠要核准」的工具：註冊失效時照樣永遠要核准、限網站管理員，授權存「自動」也一樣；宣告「預設要核准」的也照舊，沒宣告的不變',
		static function () use ( $r_same, $r_boot, $r_forget, $r_clinic, $r_level, $r_claims, $r_told, $r_vague, $r_writes ) {
			$reg = $r_clinic( [ 'abilities' => $r_claims ] );
			$out = [];
			$r_forget();
			$r_boot( [ 'ys-care-clinic' => null ] );
			$out['從來沒有註冊過'] = [ $r_level(), [] ];
			foreach ( [ '例外' => 'throw', '沒有掛' => null, '代稱寫錯' => [ 'ys-clinic', [ 'contract' => 1 ] ], '契約版本太新' => [ 'ys-care-clinic', [ 'contract' => 9 ] ], '太晚' => 'late', '撞名' => $reg ] as $what => $do ) {
				$r_forget();
				$r_boot( [ 'ys-care-clinic' => $reg ] );
				$out[ $what . '：之前' ] = [ [ $r_level(), YSModuleRegistrations::module( 'ys-care-clinic' )['rejected'] ], [ $r_told, [] ] ];
				$twin                    = WPMU_PLUGIN_DIR . '/ys-care-clinic.php';
				if ( '撞名' === $what ) {
					file_put_contents( $twin, "<?php\n/* Plugin Name: 另一個 */\n" );
				}
				$r_boot( [ 'ys-care-clinic' => $do ] );
				// 撞名時不知道另一個宣告了什麼，命名空間是這個代稱的非唯讀工具都算嚴的。
				$out[ $what . '：失效' ] = [ $r_level(), '撞名' === $what ? array_diff_key( $r_vague, [ 'other-name/export' => 1 ] ) : $r_told ];
				if ( is_file( $twin ) ) {
					unlink( $twin );
				}
			}
			$r_boot( [ 'ys-care' => null ] );
			$out['停用、外掛不在清單'] = [ $r_level(), $r_told ];
			// 宣告的是別人的工具：診所還在用就照樣算，停用之後不算。
			$more = $r_clinic( [ 'abilities' => $r_claims + [ 'ys-care/doctor-update' => [ 'approval' => 'always' ] ] ] );
			$both = [];
			foreach ( [ [ 'ys-care-clinic' => $more, 'ys-care' => null ], [ 'ys-care-clinic' => 'throw', 'ys-care' => null ], [ 'ys-care' => null ] ] as $one ) {
				$r_boot( $one );
				$both[] = $r_level()['ys-care/doctor-update'] ?? '';
			}
			$out['宣告別人的工具'] = [ $both, [ 'always', 'always', '' ] ];
			// 有收到註冊時只看現在的宣告；放鬆了，記的也跟著換。
			$r_forget();
			$r_boot( [ 'ys-care-clinic' => $reg ] );
			$r_boot( [ 'ys-care-clinic' => $reg ] );
			$out['沒變不再寫'] = [ $r_writes(), 1 ];
			$r_boot( [ 'ys-care-clinic' => $r_clinic( [ 'abilities' => [ 'ys-care-clinic/patient-delete' => [ 'approval' => 'approval' ] ] ] ) ] );
			$out['改了宣告']       = [ [ $r_level(), $r_writes() ], [ [ 'ys-care-clinic/patient-delete' => 'approval' ], 2 ] ];
			$r_boot( [ 'ys-care-clinic' => 'throw' ] );
			$out['改了之後失效']   = [ $r_level(), [ 'ys-care-clinic/patient-delete' => 'approval' ] ];
			return $r_same( $out );
		}
	);
	$r_try(
		'[F2] 不知道它宣告了什麼（從來沒有成功過只是出錯、舊格式的紀錄、紀錄讀不到）：自己的非唯讀工具一律永遠要核准，唯讀的與別人的不變',
		static function () use ( $r_same, $r_boot, $r_forget, $r_clinic, $r_level, $r_claims, $r_told, $r_vague ) {
			$out = [];
			$r_forget();
			$r_boot( [ 'ys-care-clinic' => 'throw', 'ys-care' => null ] );
			$out['沒有成功過、出錯'] = [ $r_level(), $r_vague ];
			$r_boot( [ 'ys-care-clinic' => null, 'ys-care' => null ] );
			$out['沒有註冊的照舊']   = [ $r_level(), [] ];
			$old = [ 'plugin:ys-care-clinic/' => [ 'slug' => 'ys-care-clinic', 'name' => '診所預約', 'prefixes' => [ 'ys_care_clinic', 'ys_cc' ], 'closed' => [], 'released' => 0, 'time' => 5 ] ];
			$GLOBALS['wpdb']->rows['wp_ys_mcp_settings']['module_memory'] = [ 'setting_key' => 'module_memory', 'setting_value' => wp_json_encode( $old ) ];
			$r_boot( [ 'ys-care-clinic' => null, 'ys-care' => null ] );
			$out['舊格式的紀錄']     = [ $r_level(), $r_vague ];
			$r_boot( [ 'ys-care-clinic' => $r_clinic( [ 'abilities' => $r_claims ] ) ] );
			$out['有收到註冊']       = [ $r_level(), $r_told ];
			$r_boot( [ 'ys-care-clinic' => null, 'ys-care' => null ] );
			$out['補齊之後失效']     = [ $r_level(), $r_told ];
			$GLOBALS['wpdb']->broken = "'module_memory'";
			$r_boot( [ 'ys-care-clinic' => null, 'ys-care' => null ] );
			$out['紀錄讀不到']       = [ [ $r_level(), YSModuleRegistrations::ability_approval( 'ys-mcp/posts-list' ) ], [ $r_vague + [ 'ys-care/doctor-update' => 'always' ], '' ] ];
			$GLOBALS['wpdb']->broken = '';
			return $r_same( $out );
		}
	);
	$r_try(
		'[F3] 改回自動偵測之後，宣告過永遠要核准的照樣永遠要核准；再清掉保留的限制才解除；畫面寫得出來',
		static function () use ( $r_same, $r_boot, $r_forget, $r_clinic, $r_level, $r_claims, $r_told, $r_vague, $r_ajax, $r_page_m, $r_has ) {
			$out = [];
			$id  = 'plugin:ys-care-clinic/';
			$r_forget();
			$r_boot( [ 'ys-care-clinic' => $r_clinic( [ 'abilities' => $r_claims ] ) ] );
			$r_boot( [ 'ys-care-clinic' => 'throw' ] );
			$line               = '永遠要核准的工具：ys-care-clinic/patient-delete';
			$out['畫面']         = [ $r_has( $r_page_m(), [ $line, '宣告過永遠要核准的工具照樣永遠要核准。', 'data-step="detect"' ] ), true ];
			$out['改回自動偵測'] = [ [ $r_ajax( [ 'module' => $id, 'step' => 'detect' ] )[0], $r_level() ], [ true, $r_told ] ];
			$r_boot( [ 'ys-care-clinic' => 'throw' ] );
			$out['下一個請求']   = [ [ $r_level(), $r_has( $r_page_m(), [ $line, '已改回自動偵測', 'data-step="clear"' ] ) ], [ $r_told, true ] ];
			$out['清掉']         = [ [ $r_ajax( [ 'module' => $id, 'step' => 'clear' ] )[0], $r_level(), $r_has( $r_page_m(), [ '註冊沒有生效' ] ) ], [ true, [], false ] ];
			$r_forget();
			$r_boot( [ 'ys-care-clinic' => 'throw' ] );
			$out['不知道宣告：畫面'] = [ $r_has( $r_page_m(), [ '它自己的非唯讀工具全部', '它的工具改照一般的核准規則。' ] ), true ];
			$out['不知道宣告：解除'] = [ [ $r_level() === $r_vague, $r_ajax( [ 'module' => $id, 'step' => 'detect' ] )[0], $r_level() ], [ true, true, [] ] ];
			return $r_same( $out );
		}
	);
	$r_try(
		'[F4] 設定：註冊失效時讀寫都不開放（不列沒宣告的、不能改唯讀的），也不算到別的模組；改回自動偵測才照名稱開放',
		static function () use ( $r_same, $r_boot, $r_forget, $r_clinic, $r_code, $r_text, $r_has, $r_ajax ) {
			$out  = [];
			$all  = [ 'ys_care_clinic_extra', 'ys_care_clinic_fixed', 'ys_care_clinic_rules' ];
			$reg  = $r_clinic( [ 'options' => [ 'ys_care_clinic_rules' => [ 'writable' => true, 'schema' => [ 'type' => 'object', 'properties' => [ 'a' => [ 'type' => 'integer' ] ] ] ], 'ys_care_clinic_fixed' => [ 'writable' => false ] ] ] );
			$list = static function ( string $slug ) use ( $r_code ) {
				$got = YSModuleOptionTools::get( [ 'module' => $slug ] );
				return is_wp_error( $got ) ? $r_code( $got ) : array_keys( (array) $got['options'] );
			};
			$edit = static fn( string $name, string $how = 'validate' ): string => $r_code( YSModuleOptionTools::$how( [ 'module' => 'ys-care-clinic', 'option' => $name, 'expected_hash' => 'x', 'changes' => [ [ 'path' => [ 'a' ], 'action' => 'set', 'value' => 2 ] ] ] ) );
			$lost = 'ys_mcp_module_registration_lost';
			foreach ( array_merge( $all, [ 'ys_care_theme' ] ) as $name ) {
				add_option( $name, [ 'a' => 1 ] );
			}
			$GLOBALS['ys_fake170']['settings'] = [ 'ys_care_clinic_rules' => [ 'type' => 'object' ] ]; // 照護的程式也寫了 register_setting 這一個。
			$r_forget();
			$r_boot( [ 'ys-care-clinic' => null, 'ys-care' => null ] );
			$out['從來沒有註冊過：照名稱'] = [ [ $list( 'ys-care-clinic' ), $list( 'ys-care' ), $edit( 'ys_care_clinic_extra' ) ], [ $all, [ 'ys_care_clinic_rules', 'ys_care_theme' ], 'ys_mcp_module_option_changed' ] ];
			$r_boot( [ 'ys-care' => null ] );
			$out['沒有紀錄、診所停用：照名稱'] = [ $list( 'ys-care' ), array_merge( $all, [ 'ys_care_theme' ] ) ];
			$r_boot( [ 'ys-care-clinic' => $reg ] );
			$out['註冊']                   = [ [ $list( 'ys-care-clinic' ), array_map( $edit, $all ) ], [ [ 'ys_care_clinic_fixed', 'ys_care_clinic_rules' ], [ 'ys_mcp_module_option_not_owned', 'ys_mcp_module_option_readonly', 'ys_mcp_module_option_changed' ] ] ];
			$r_boot( [ 'ys-care-clinic' => 'throw' ] );
			$one                           = YSModuleOptionTools::get( [ 'module' => 'ys-care-clinic', 'option' => 'ys_care_clinic_extra' ] );
			$out['出錯']                   = [ [ $list( 'ys-care-clinic' ), $r_code( $one ), array_map( $edit, $all ), $edit( 'ys_care_clinic_rules', 'preview' ), YSModuleRegistry::options_of( 'ys-care-clinic' ) ], [ $lost, $lost, [ $lost, $lost, $lost ], $lost, [] ] ];
			$out['訊息']                   = [ $r_has( $r_text( $one ), [ '模組的註冊程式執行時出錯', '模組工具先不能讀寫它的設定、查它的資料表', '模組註冊', '改回自動偵測' ] ), true ];
			$r_boot( [ 'ys-care-clinic' => null, 'ys-care' => null ] );
			$out['沒有掛、不算到別的模組'] = [ [ $list( 'ys-care-clinic' ), $list( 'ys-care' ) ], [ $lost, [ 'ys_care_theme' ] ] ];
			$r_boot( [ 'ys-care' => null ] );
			$out['停用、不算到別的模組']   = [ $list( 'ys-care' ), [ 'ys_care_theme' ] ];
			$r_boot( [ 'ys-care-clinic' => 'throw' ] );
			$out['改回自動偵測']           = [ [ $r_ajax( [ 'module' => 'plugin:ys-care-clinic/', 'step' => 'detect' ] )[0], $list( 'ys-care-clinic' ), $edit( 'ys_care_clinic_extra' ) ], [ true, $all, 'ys_mcp_module_option_changed' ] ];
			foreach ( array_merge( $all, [ 'ys_care_theme' ] ) as $name ) {
				delete_option( $name );
			}
			unset( $GLOBALS['ys_fake170']['settings'] );
			return $r_same( $out );
		}
	);

	$r_try(
		'[F5] 設定被註冊沒有生效的別的模組擋住時，讀與改都寫出原因與處理的地方；沒有被擋時不寫',
		static function () use ( $r_same, $r_boot, $r_forget, $r_clinic, $r_text, $r_has, $r_ajax, $r_root ) {
			$out  = [];
			$ask  = static fn( array $more = [] ) => YSModuleOptionTools::get( [ 'module' => 'ys-care' ] + $more );
			$edit = static fn( string $name ) => YSModuleOptionTools::validate( [ 'module' => 'ys-care', 'option' => $name, 'expected_hash' => 'x', 'changes' => [ [ 'path' => [ 'a' ], 'action' => 'set', 'value' => 2 ] ] ] );
			$why  = [ '診所預約', '註冊現在沒有生效', 'MCP 系統設定 → 模組註冊' ];
			$see  = static function ( $got ) use ( $r_text, $r_has, $why ): array {
				return [ is_wp_error( $got ) ? $got->get_error_code() : 'ok', $r_has( $r_text( $got ), $why ) ];
			};
			foreach ( [ 'ys_care_clinic_extra', 'ys_care_clinic_rules', 'ys_care_theme' ] as $name ) {
				add_option( $name, [ 'a' => 1 ] );
			}
			$r_forget();
			$r_boot( [ 'ys-care' => null ] );
			$out['沒有被擋']           = [ [ $see( $ask() ), $see( $ask( [ 'option' => 'ys_care_clinic_extra' ] ) ), count( (array) $ask()['options'] ) ], [ [ 'ok', false ], [ 'ok', false ], 3 ] ];
			$r_boot( [ 'ys-care-clinic' => $r_clinic() ] );
			$r_boot( [ 'ys-care' => null ] );
			$list                      = $ask();
			$out['清單：說有幾個沒列'] = [ [ $see( $list ), array_keys( (array) $list['options'] ), $r_has( (string) $list['note'], [ '2 個設定' ] ), $r_has( $r_text( $list ), [ 'ys_care_clinic_extra' ] ) ], [ [ 'ok', true ], [ 'ys_care_theme' ], true, false ] ];
			$out['指定一個']           = [ $see( $ask( [ 'option' => 'ys_care_clinic_extra' ] ) ), [ 'ys_mcp_module_option_held', true ] ];
			$out['改']                 = [ $see( $edit( 'ys_care_clinic_extra' ) ), [ 'ys_mcp_module_option_held', true ] ];
			$out['自己的照舊']         = [ [ $see( $ask( [ 'option' => 'ys_care_theme' ] ) ), $see( $edit( 'ys_care_theme' ) ), $see( $edit( 'ys_care_nothing' ) ), $see( $ask( [ 'option' => 'blogname' ] ) ) ], [ [ 'ok', false ], [ 'ys_mcp_module_option_changed', false ], [ 'ys_mcp_module_option_not_owned', false ], [ 'ys_mcp_module_option_not_owned', false ] ] ];
			$r_boot( [ 'ys-care' => [ 'ys-care', [ 'contract' => 1, 'options' => [ 'ys_care_theme' => [] ] ] ] ] );
			$out['自己有註冊的照宣告'] = [ [ $see( $ask() ), $see( $edit( 'ys_care_clinic_extra' ) ) ], [ [ 'ok', false ], [ 'ys_mcp_module_option_not_owned', false ] ] ];
			$r_forget(); // 照護自己也註冊過了，重來。
			$r_boot( [ 'ys-care-clinic' => $r_clinic() ] );
			$r_boot( [ 'ys-care' => null ] );
			$r_ajax( [ 'module' => 'plugin:ys-care-clinic/', 'step' => 'detect' ] );
			$r_boot( [ 'ys-care' => null ] );
			$out['解除之後']           = [ [ $see( $ask() ), count( (array) $ask()['options'] ) ], [ [ 'ok', false ], 3 ] ];
			foreach ( [ 'ys_care_clinic_extra', 'ys_care_clinic_rules', 'ys_care_theme' ] as $name ) {
				delete_option( $name );
			}
			$out['說明文件'] = [ [ $r_has( (string) file_get_contents( $r_root . '/guides/modules.md' ), [ 'ys_mcp_module_option_held' ] ), $r_has( (string) file_get_contents( $r_root . '/docs/module-contract.md' ), [ 'ys_mcp_module_option_held', '前綴一樣長時看那是誰的本名' ] ) ], [ true, true ] ];
			return $r_same( $out );
		}
	);

	/* ───────────── G 只在後台頁面掛註冊的模組 ───────────── */

	echo "== G AI 連線時沒有收到註冊：後台看得到、處理得了 ==\n";
	$r_reg_g = $r_clinic( [ 'closed_tables' => [ 'ys_care_clinic_patients' ], 'abilities' => $r_claims ] );
	$r_row   = static fn(): array => (array) YSSettings::get( 'module_memory' )['plugin:ys-care-clinic/'];
	/** 一次 AI 連線（$do＝那時候怎麼註冊）。 */
	$r_ai    = static function ( $do ) use ( $r_boot ): void {
		$r_boot( [ 'ys-care-clinic' => $do ] );
		YSModuleMemory::note_connection();
	};
	/** 把紀錄的時間往前挪（秒）。 */
	$r_shift = static function ( string $key, int $seconds ): void {
		$row = &$GLOBALS['wpdb']->rows['wp_ys_mcp_settings']['module_memory'];
		$all = json_decode( $row['setting_value'], true );
		foreach ( $all as &$one ) {
			$one[ $key ] -= $seconds;
		}
		$row['setting_value'] = wp_json_encode( $all );
	};
	$r_try(
		'[G1] AI 連線沒有收到註冊：記一次，之後的連線不再寫；收到就清掉；剛收到過的十分鐘內不記；停用的、改回自動偵測的、沒有註冊過的不記',
		static function () use ( $r_same, $r_forget, $r_writes, $r_ai, $r_shift, $r_reg_g, $r_row, $r_boot, $r_ajax ) {
			$out = [];
			$r_forget();
			$r_ai( null );
			$out['沒有註冊過'] = [ $r_writes(), 0 ];
			$r_ai( $r_reg_g );
			$out['收到']       = [ [ $r_writes(), $r_row()['missed'] ], [ 1, 0 ] ];
			$r_ai( null );
			$first             = $r_row()['missed'];
			$r_ai( null );
			$r_ai( null );
			$out['沒收到：只寫一次'] = [ [ $r_writes(), $first >= time() - 5, $r_row()['missed'] ], [ 2, true, $first ] ];
			$r_shift( 'missed', 90000 );
			$r_ai( null );
			$r_ai( null );
			$out['隔一天才更新時間'] = [ [ $r_writes(), $r_row()['missed'] >= time() - 5 ], [ 3, true ] ];
			$r_ai( $r_reg_g );
			$r_ai( $r_reg_g );
			$out['收到就清掉、也只寫一次'] = [ [ $r_writes(), $r_row()['missed'], $r_row()['met'] >= time() - 5 ], [ 4, 0, true ] ];
			$r_ai( null );
			$out['剛收到過不記']   = [ [ $r_writes(), $r_row()['missed'] ], [ 4, 0 ] ];
			$r_shift( 'met', 700 );
			$r_boot( [ 'ys-care' => null ] );
			YSModuleMemory::note_connection();
			$out['停用中不記']     = [ $r_writes(), 4 ];
			$r_ai( null );
			$out['十分鐘後才記']   = [ [ $r_writes(), $r_row()['missed'] > 0 ], [ 5, true ] ];
			$r_ajax( [ 'module' => 'plugin:ys-care-clinic/', 'step' => 'detect' ] );
			$now = $r_writes();
			$r_ai( null );
			$out['改回自動偵測之後不記'] = [ [ $r_writes() - $now, $r_row()['missed'] ], [ 0, 0 ] ];
			return $r_same( $out );
		}
	);
	$r_try(
		'[G2] 後台收得到註冊時，也列出「AI 連線時沒有註冊到」與處理方法，不寫成採用中；AI 連線收到之後自動消失；七天都沒再發生就不提',
		static function () use ( $r_same, $r_forget, $r_ai, $r_shift, $r_reg_g, $r_boot, $r_page_m, $r_has, $r_tables ) {
			$out   = [];
			$badge = static fn( string $page, string $text ): bool => 1 === preg_match( '/<span class="ysca-badge [a-z\- ]+">' . $text . '<\/span>/', $page );
			$count = static fn( string $page ): string => 1 === preg_match( '/採用中<\/div><div class="ysca-kpi-card__value">(\d+)</', $page, $m ) ? $m[1] : '';
			$see   = static function () use ( $r_boot, $r_reg_g, $r_page_m, $r_has, $badge, $count ): array {
				$r_boot( [ 'ys-care-clinic' => $r_reg_g ] ); // 後台頁面這一個請求收得到。
				$page = $r_page_m();
				return [ $r_has( $page, [ '註冊沒有生效的模組', 'AI 連線時沒有註冊到（' . gmdate( 'Y-m-d' ), '請把這段文字轉給模組的開發者：註冊程式要在每個請求都執行', '永不開放的表：ys_care_clinic_patients', 'data-module="plugin:ys-care-clinic/" data-step="detect"' ] ), $badge( $page, 'AI 連線沒有收到' ), $badge( $page, '採用中' ), $count( $page ), $r_has( $page, [ '註冊沒有生效' ] ) ];
			};
			$fine  = [ false, false, true, '1', false ];
			$r_forget();
			$r_ai( $r_reg_g );
			$out['都收得到']       = [ $see(), $fine ];
			$r_shift( 'met', 700 );
			$r_ai( null );
			$out['AI 沒收到']      = [ [ $r_tables( 'ys-care-clinic' ), $see() ], [ [], [ true, true, false, '0', true ] ] ];
			$out['重新整理還在']   = [ $see()[0], true ];
			$r_ai( $r_reg_g );
			$out['AI 收到就消失']  = [ $see(), $fine ];
			$r_shift( 'met', 700 );
			$r_ai( null );
			$r_shift( 'missed', 691200 );
			$out['八天前的不再提'] = [ $see(), $fine ];
			return $r_same( $out );
		}
	);
	$r_try(
		'[G3] 後台收得到註冊的也能改回自動偵測：AI 連線照自動偵測、留著的限制照樣有效；後台再收到不會把它改回來；AI 連線收到才恢復照註冊',
		static function () use ( $r_same, $r_forget, $r_ai, $r_reg_g, $r_boot, $r_page_m, $r_has, $r_tables, $r_query, $r_ajax, $r_level, $r_told, $r_row, $r_clinic, $r_claims ) {
			$out = [];
			$id  = 'plugin:ys-care-clinic/';
			$r_forget();
			$r_boot( [ 'ys-care-clinic' => $r_reg_g ] );
			$r_ai( null );
			$r_boot( [ 'ys-care-clinic' => $r_reg_g ] );
			$out['先清：不准']       = [ $r_ajax( [ 'module' => $id, 'step' => 'clear' ] )[0], false ];
			$out['改回自動偵測']     = [ $r_ajax( [ 'module' => $id, 'step' => 'detect' ] )[0], true ];
			$auto                    = [ [ 'ys_care_clinic_slots' ], 'ys_mcp_table_closed', $r_told ];
			$see                     = static fn(): array => [ $r_tables( 'ys-care-clinic' ), $r_query( 'ys-care-clinic', 'ys_care_clinic_patients' ), $r_level() ];
			$r_ai( null );
			$out['AI 連線']          = [ $see(), $auto ];
			$r_boot( [ 'ys-care-clinic' => $r_reg_g ] );
			$page                    = $r_page_m();
			$out['後台：狀態、沒有按鈕'] = [ [ $r_has( $page, [ '已改回自動偵測', 'AI 連線還沒有收到' ] ), $r_has( $page, [ 'data-ys-mcp-action="ys_mcp_module_release"' ] ), $r_ajax( [ 'module' => $id, 'step' => 'clear' ] )[0] ], [ true, false, false ] ];
			$r_ai( null );
			$out['後台收到不算']     = [ [ $see(), $r_row()['released'] ], [ $auto, 1 ] ];
			$r_boot( [ 'ys-care-clinic' => $r_clinic( [ 'closed_tables' => [ 'ys_care_clinic_patients', 'ys_cc_notes' ], 'abilities' => $r_claims ] ) ] );
			$out['後台收到新的宣告'] = [ [ $r_row()['released'], $r_row()['closed'] ], [ 1, [ 'ys_care_clinic_patients', 'ys_cc_notes' ] ] ];
			$r_ai( $r_reg_g );
			$out['AI 收到：照註冊']  = [ [ $r_row()['released'], $r_has( $r_page_m(), [ '註冊沒有生效' ] ) ], [ 0, false ] ];
			$r_ai( null );
			$out['之後又沒收到']     = [ $r_tables( 'ys-care-clinic' ), [] ];
			return $r_same( $out );
		}
	);
	$r_try(
		'[G5] 還沒有記過的模組：AI 連線收到註冊就補記一次（那次沒有程式問到模組也一樣），之後不再寫；下一次沒掛上就擋得住；紀錄讀不到時不補',
		static function () use ( $r_same, $r_forget, $r_reg_g, $r_boot, $r_row, $r_writes, $r_tables, $r_query ) {
			$out  = [];
			$ping = static function ( $do, string $broken = '' ) use ( $r_boot ): void {
				$GLOBALS['ys_fake170_quiet'] = true; // 這個請求只有 ping，沒有程式問到模組。
				$r_boot( [ 'ys-care-clinic' => $do ] );
				unset( $GLOBALS['ys_fake170_quiet'] );
				$GLOBALS['wpdb']->broken = $broken;
				YSMcpServer::dispatch( [ 'jsonrpc' => '2.0', 'id' => 7, 'method' => 'ping' ] );
				$GLOBALS['wpdb']->broken = '';
			};
			$r_forget();
			$ping( $r_reg_g, "'module_memory'" );
			$out['讀不到時不補'] = [ $r_writes(), 0 ];
			$ping( $r_reg_g );
			$out['補記一次']     = [ [ $r_writes(), $r_row()['closed'], $r_row()['tools'] ], [ 1, [ 'ys_care_clinic_patients' ], [ 'ys-care-clinic/patient-delete' => 'always', 'ys-care-clinic/slot-update' => 'approval' ] ] ];
			$ping( $r_reg_g );
			$ping( $r_reg_g );
			$seen                = [ $r_writes(), array_key_exists( 'ys-care-clinic', ( new \ReflectionProperty( YSModuleRegistrations::class, 'validated' ) )->getValue() ) ];
			$out['之後不再寫、不再驗證'] = [ $seen, [ 1, false ] ];
			$ping( null );
			$out['下一次沒掛上'] = [ [ $r_tables( 'ys-care-clinic' ), $r_query( 'ys-care-clinic', 'ys_care_clinic_patients' ) ], [ [], 'ys_mcp_module_registration_lost' ] ];
			$r_forget();
			$ping( null );
			$ping( 'throw' );
			$out['沒有收到的不記'] = [ $r_writes(), 0 ];
			return $r_same( $out );
		}
	);
	$r_try(
		'[G4] 真的從 AI 連線的入口記；寫不進資料庫、讀取出錯都不影響回應；通知與壞的請求不記',
		static function () use ( $r_same, $r_forget, $r_reg_g, $r_boot, $r_row, $r_writes ) {
			$out  = [];
			$ping = [ 'jsonrpc' => '2.0', 'id' => 7, 'method' => 'ping' ];
			$ok   = static fn( array $message ) => array_key_exists( 'result', (array) YSMcpServer::dispatch( $message ) );
			$r_forget();
			$r_boot( [ 'ys-care-clinic' => $r_reg_g ] );
			$r_boot( [ 'ys-care-clinic' => null ] );
			$out['通知、壞的請求'] = [ [ YSMcpServer::dispatch( [ 'jsonrpc' => '2.0', 'method' => 'ping' ] ), $ok( [ 'id' => 1 ] ), $r_row()['missed'] ], [ null, false, 0 ] ];
			$log                   = ini_set( 'error_log', WP_CONTENT_DIR . '/errors.log' );
			foreach ( [ 'REPLACE', '!module_memory' ] as $broken ) {
				$GLOBALS['wpdb']->broken = $broken;
				$r_boot( [ 'ys-care-clinic' => null ] );
				$out[ '資料庫壞掉 ' . $broken ] = [ $ok( $ping ), true ];
			}
			$GLOBALS['wpdb']->broken = '';
			ini_set( 'error_log', (string) $log );
			$out['出錯有寫進記錄'] = [ false !== strpos( (string) file_get_contents( WP_CONTENT_DIR . '/errors.log' ), '模組註冊的連線狀態沒有記下來' ), true ];
			$r_boot( [ 'ys-care-clinic' => null ] );
			$out['記下來']         = [ [ $ok( $ping ), $r_writes(), $r_row()['missed'] > 0 ], [ true, 2, true ] ];
			return $r_same( $out );
		}
	);
}
$r_try(
	'[D12] 用真的外掛檔、資料表、設定表走一次：自動偵測 → 註冊 → 出錯 → 沒有掛 → 改回自動偵測 → 清掉保留的限制（暫時的東西都刪掉）',
	static function () use ( $r_same, $r_wp, $r_plugin, $r_code, $r_has, $r_root ) {
		$db    = $GLOBALS['wpdb'];
		$slug  = 'ysmcp03-fake-clinic';
		$id    = 'plugin:' . $slug . '/';
		$dir   = WP_PLUGIN_DIR . '/' . $slug;
		$names = [ 'ysmcp03_fake_clinic_notes', 'ysmcp03_fake_clinic_slots' ];
		$set   = YSTableMaker::table( 'settings' );
		if ( file_exists( $dir ) ) {
			return '暫時的外掛資料夾已經在了（上次沒有清乾淨？），請先看過再刪：' . $slug;
		}
		$row    = static fn() => $db->get_row( $db->prepare( "SELECT * FROM {$set} WHERE setting_key = %s", 'module_memory' ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$before = $row();
		$active = static fn( $list ): array => array_merge( (array) $list, [ "{$slug}/{$slug}.php" ] );
		$hook   = null;
		$boot   = static function ( $do ) use ( &$hook, $slug ): void {
			$GLOBALS['ys_fake170_reg'][ $slug ] = $do;
			remove_action( 'ys_mcp_register', $hook );
			if ( null !== $do ) {
				add_action( 'ys_mcp_register', $hook );
			}
			YSSettings::flush_cache();
			YSModuleRegistrations::reset( true );
			YSModuleRegistry::reset();
			YSModuleRegistrations::module( $slug );
		};
		$opts   = [ 'ysmcp03_fake_clinic_rules', 'ysmcp03_fake_clinic_extra' ];
		$level  = static fn(): string => YSModuleRegistrations::ability_approval( $slug . '/patient-delete' );
		/** 設定：讀清單（回名稱或錯誤代碼）、改沒宣告過的那一個（錯誤代碼）。 */
		$conf   = static function () use ( $slug, $opts, $r_code ): array {
			$list = YSModuleOptionTools::get( [ 'module' => $slug ] );
			return [ is_wp_error( $list ) ? $r_code( $list ) : array_keys( (array) $list['options'] ), $r_code( YSModuleOptionTools::validate( [ 'module' => $slug, 'option' => $opts[1], 'expected_hash' => 'x', 'changes' => [ [ 'path' => [ 'a' ], 'action' => 'set', 'value' => 2 ] ] ] ) ) ];
		};
		$see    = static fn(): array => [
			array_map( static fn( string $t ): string => substr( $t, strlen( $db->prefix ) ), YSModuleRegistry::tables_of( $slug ) ),
			$r_code( YSModuleTableTools::describe( [ 'module' => $slug, 'table' => $names[0] ] ) ),
			$r_code( YSModuleTableTools::query( [ 'module' => $slug, 'table' => $names[1] ] ) ),
		];
		$out    = [];
		try {
			$r_plugin( $slug, 'ysmcp03 測試診所', 'YSMCP03_FAKE_CLINIC' );
			$hook = include "{$dir}/{$slug}.php";
			foreach ( $names as $name ) {
				if ( $r_wp ) {
					$db->query( "CREATE TABLE `{$db->prefix}{$name}` ( id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, title VARCHAR(100) NOT NULL DEFAULT '', PRIMARY KEY (id) )" ); // phpcs:ignore WordPress.DB
				} else {
					$db->made[ $db->prefix . $name ] = [ 'id' => '', 'title' => '' ];
				}
			}
			foreach ( $opts as $name ) {
				add_option( $name, [ 'a' => 1 ], '', false );
			}
			add_filter( 'option_active_plugins', $active );
			wp_cache_delete( 'plugins', 'plugins' );
			$boot( null );
			$auto                          = [ [ $opts[1], $opts[0] ], 'ys_mcp_module_option_changed' ];
			$out['沒有註冊過：自動偵測']   = [ [ $see(), $conf(), $level() ], [ [ $names, '', '' ], $auto, '' ] ];
			$reg                           = [ $slug, [ 'contract' => 1, 'name' => 'ysmcp03 測試診所', 'tables' => [ $names[1] => [] ], 'closed_tables' => [ $names[0] ], 'options' => [ $opts[0] => [ 'writable' => false ] ], 'abilities' => [ $slug . '/patient-delete' => [ 'approval' => 'always' ] ] ] ];
			$boot( $reg );
			$out['註冊']                   = [ [ $see(), $conf(), $level() ], [ [ [ $names[1] ], 'ys_mcp_table_closed', '' ], [ [ $opts[0] ], 'ys_mcp_module_option_not_owned' ], 'always' ] ];
			$saved                         = json_decode( (string) ( $row()['setting_value'] ?? '' ), true )[ $id ] ?? [];
			$out['存進設定表']             = [ [ $saved['slug'] ?? '', $saved['prefixes'] ?? [], $saved['closed'] ?? [], $saved['tools'] ?? null, $saved['released'] ?? null ], [ $slug, [ 'ysmcp03_fake_clinic' ], [ $names[0] ], [ $slug . '/patient-delete' => 'always' ], 0 ] ];
			$lost                          = [ [ [], 'ys_mcp_module_registration_lost', 'ys_mcp_module_registration_lost' ], [ 'ys_mcp_module_registration_lost', 'ys_mcp_module_registration_lost' ], 'always' ];
			$boot( 'throw' );
			$out['回呼出錯']               = [ [ $see(), $conf(), $level() ], $lost ];
			$boot( null );
			$out['沒有掛']                 = [ [ $see(), $conf(), $level() ], $lost ];
			$ys_mcp                        = YSModuleRegistrations::admin_data();
			ob_start();
			include $r_root . '/templates/admin/modules.php';
			$out['後台列得出來']           = [ $r_has( (string) ob_get_clean(), [ '註冊沒有生效', 'ysmcp03 測試診所', 'data-module="' . $id . '" data-step="detect"' ] ), true ];
			YSModuleMemory::note_connection(); // 當成一次 AI 連線。
			$boot( $reg );
			$seen                          = YSModuleMemory::admin_rows()[ $id ] ?? [];
			$out['後台收得到、AI 沒收到'] = [ [ $seen['here'] ?? null, $seen['step'] ?? null, $r_has( $seen['why'] ?? '', [ 'AI 連線時沒有註冊到', '每個請求都執行' ] ) ], [ true, 'detect', true ] ];
			YSModuleMemory::note_connection();
			$out['AI 收到就消失']          = [ isset( YSModuleMemory::admin_rows()[ $id ] ), false ];
			$boot( null );
			$out['改回自動偵測']           = [ [ YSModuleMemory::release( $id, 'detect' ), YSModuleRegistry::reset(), $see() ], [ true, null, [ [ $names[1] ], 'ys_mcp_table_closed', '' ] ] ];
			$boot( null );
			$out['下一個請求也一樣']       = [ [ $see(), $conf(), $level() ], [ [ [ $names[1] ], 'ys_mcp_table_closed', '' ], $auto, 'always' ] ];
			$out['清掉保留的限制']         = [ [ YSModuleMemory::release( $id, 'clear' ), YSModuleRegistry::reset(), $see(), $level() ], [ true, null, [ $names, '', '' ], '' ] ];
		} finally {
			remove_filter( 'option_active_plugins', $active );
			if ( null !== $hook ) {
				remove_action( 'ys_mcp_register', $hook );
			}
			foreach ( $names as $name ) {
				if ( $r_wp ) {
					$db->query( "DROP TABLE IF EXISTS `{$db->prefix}{$name}`" ); // phpcs:ignore WordPress.DB
				} else {
					unset( $db->made[ $db->prefix . $name ] );
				}
			}
			foreach ( $opts as $name ) {
				delete_option( $name );
			}
			if ( is_file( "{$dir}/{$slug}.php" ) ) {
				unlink( "{$dir}/{$slug}.php" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
			if ( is_dir( $dir ) ) {
				rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
			wp_cache_delete( 'plugins', 'plugins' );
			// 紀錄照測試前的那一列放回去。
			if ( null === $before ) {
				$db->delete( $set, [ 'setting_key' => 'module_memory' ] ); // phpcs:ignore WordPress.DB
			} else {
				$db->replace( $set, $before ); // phpcs:ignore WordPress.DB
			}
			YSSettings::flush_cache();
			YSModuleRegistrations::reset( true );
			YSModuleRegistry::reset();
		}
		$out['清理'] = [ [ file_exists( $dir ), $row(), array_filter( $names, static fn( string $name ): bool => null !== $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $db->prefix . $name ) ) ) ) ], [ false, $before, [] ] ]; // phpcs:ignore WordPress.DB
		return $r_same( $out );
	}
);
$r_try(
	'[D11] 說明文件寫到 closed_tables、註冊失效、每個請求都要掛、工具的核准等級、AI 連線時沒有註冊到',
	static function () use ( $r_same, $r_has, $r_root ) {
		$read = static fn( string $file ): string => (string) file_get_contents( $r_root . '/' . $file );
		return $r_same(
			[
				'規格文件' => [ $r_has( $read( 'docs/module-contract.md' ), [ "'closed_tables'", '| `closed_tables` |', '以不開放為準', '每個請求', '改回自動偵測', '工具的核准等級照上一次成功的宣告', '清掉保留的限制', 'AI 連線時沒有註冊到', '通用的 `option-get` 是另外授權的工具' ] ), true ],
				'後台範例' => [ $r_has( $read( 'templates/admin/modules.php' ), [ "'closed_tables'", '每個請求', '模組工具先不能讀寫它的設定、查它的資料表', '宣告過永遠要核准的工具' ] ), true ],
				'指引'     => [ $r_has( $read( 'guides/modules.md' ), [ '設定讀寫都先不開放', 'ys_mcp_table_closed', 'registration_lost' ] ), true ],
				'README'   => [ $r_has( $read( 'README.md' ), [ '`closed_tables`', '改回自動偵測', '宣告過永遠要核准的工具照樣永遠要核准', 'AI 連線時沒有註冊到', '通用的 `option-get` 另外授權' ] ), true ],
				'沒有說得太滿' => [ array_filter( [ 'docs/module-contract.md', 'README.md', 'guides/modules.md', 'templates/admin/modules.php', 'src/Tools/Modules/YSModuleMemory.php', 'src/Tools/Modules/YSModuleTools.php' ], static fn( string $file ): bool => 1 === preg_match( '/設定與資料表(一律|先|會)?不開放/u', $read( $file ) ) ), [] ],
			]
		);
	}
);

/* ───────────── H 後台「模組註冊」的畫面 ───────────── */

echo "== H 後台「模組註冊」的畫面 ==\n";
if ( $r_wp ) {
	$r_skipped( '[H1～H2] 註冊沒有生效的模組那張表、註冊問題', '要換註冊；本機用替身跑' );
} else {
	$r_try(
		'[H1] 註冊沒有生效的模組：說明寫到兩個步驟；操作的表頭不折行、名稱與代稱之間沒有空行、一張表一行；沒有模組註冊成功時不說沒有人註冊',
		static function () use ( $r_same, $r_boot, $r_forget, $r_clinic, $r_page_m, $r_has ) {
			$two = $r_clinic( [ 'closed_tables' => [ 'ys_care_clinic_patients', 'ys_care_clinic_notes' ] ] );
			$r_forget();
			$none = $r_page_m();
			$r_boot( [ 'ys-care-clinic' => $two ] );
			$r_boot( [ 'ys-care-clinic' => 'throw' ] );
			$page = $r_page_m();
			return $r_same(
				[
					'說明：兩個步驟'       => [ $r_has( $page, [ '改回自動偵測之後，永不開放的表與永遠要核准的工具還是照舊；確定不需要了，再按「清掉保留的限制」。', '模組工具先不能讀寫它的設定、查它的資料表' ] ), true ],
					'拿掉不成立的說法'     => [ false === mb_strpos( $page, '不管有沒有改回自動偵測' ), true ],
					'操作表頭'             => [ $r_has( $page, [ '<th scope="col" class="ys-mcp-nowrap">操作</th>' ] ), true ],
					'名稱與代稱'           => [ $r_has( $page, [ '<td><strong>診所預約</strong><code>ys-care-clinic</code></td>' ] ), true ],
					'一張表一行'           => [ $r_has( $page, [ '<div>永不開放的表：<br>ys_care_clinic_notes<br>ys_care_clinic_patients</div>' ] ) || $r_has( $page, [ '<div>永不開放的表：<br>ys_care_clinic_patients<br>ys_care_clinic_notes</div>' ] ), true ],
					'有失效的，空清單'     => [ [ $r_has( $page, [ '現在沒有模組註冊成功；註冊沒有生效的列在上面那張表。' ] ), $r_has( $page, [ '目前沒有模組用註冊點註冊' ] ) ], [ true, false ] ],
					'真的沒有人註冊，照舊' => [ [ $r_has( $none, [ '目前沒有模組用註冊點註冊' ] ), $r_has( $none, [ '現在沒有模組註冊成功' ] ) ], [ true, false ] ],
				]
			);
		}
	);
	$r_try(
		'[H2] 註冊問題那張表：先寫白話說明，錯誤代碼用小字',
		static function () use ( $r_same, $r_boot, $r_forget, $r_page_m, $r_has ) {
			$r_forget();
			$r_boot( [ 'ys-care-clinic' => 'throw' ] );
			$page = $r_page_m();
			return $r_same(
				[
					'標題與數字' => [ $r_has( $page, [ '<h3 class="ysca-card__title">註冊問題</h3>', '<div class="ysca-kpi-card__label">註冊問題</div><div class="ysca-kpi-card__value">1</div>' ] ), true ],
					'說明在前'   => [ $r_has( $page, [ '<td>模組的註冊程式執行時出錯<br><small><code>exception</code></small></td>' ] ), true ],
					'原因'       => [ $r_has( $page, [ '模組的註冊程式執行時出錯（詳細說明在下面的「註冊問題」）' ] ), true ],
				]
			);
		}
	);
}
$r_try(
	'[H3] 用字：畫面、文件不再寫「收件錯誤」「拋出例外」「每個請求都掛」',
	static function () use ( $r_same, $r_root ) {
		$bad = [];
		foreach ( [ 'templates/admin/modules.php', 'src/Tools/Modules/YSModuleMemory.php', 'src/Tools/Modules/YSModuleRegistrations.php', 'docs/module-contract.md', 'README.md' ] as $file ) {
			// 只看畫面與文件的字：PHP 的 // 與 /** */ 註解不算。
			$text = (string) file_get_contents( $r_root . '/' . $file );
			$text = '.php' === substr( $file, -4 ) ? implode( '', array_map( static fn( $t ): string => is_array( $t ) ? ( in_array( $t[0], [ T_COMMENT, T_DOC_COMMENT ], true ) ? '' : $t[1] ) : $t, token_get_all( $text ) ) ) : $text;
			foreach ( 'README.md' === $file || 'docs/module-contract.md' === $file ? [ '收件錯誤' ] : [ '收件錯誤', '拋出例外', '拋出的例外', '每個請求都掛' ] as $word ) {
				if ( false !== mb_strpos( $text, $word ) ) {
					$bad[] = "{$file}：{$word}";
				}
			}
		}
		return $r_same( [ '還有舊的說法' => [ $bad, [] ] ] );
	}
);
$r_try(
	'[H4] 樣式與程式：明細的名稱欄有最小寬度、鍵名不在字中間折行、手機上「操作」對齊按鈕；建立連線換步驟時彈窗捲回最上面',
	static function () use ( $r_same, $r_root ) {
		$css = (string) file_get_contents( $r_root . '/assets/css/ys-mcp-admin.css' );
		$js  = (string) file_get_contents( $r_root . '/assets/js/ys-mcp-admin.js' );
		$go  = 1 === preg_match( '/function go\( step \) \{.*?\n\t\t\}\n/s', $js, $m ) ? $m[0] : '';
		$has = static fn( string $rule ): bool => 1 === preg_match( $rule, $css );
		return $r_same(
			[
				'名稱欄'     => [ $has( '/\.ys-mcp-reg-table td:nth-child\(2\) \{\s*min-width: 150px;/' ), true ],
				'鍵名'       => [ [ $has( '/\.ys-mcp-key-table \.ys-mcp-code-wrap \{\s*overflow-wrap: break-word;\s*word-break: normal;/' ), false !== strpos( (string) file_get_contents( $r_root . '/templates/admin/modules.php' ), 'ys-admin-table--compact ys-mcp-key-table' ) ], [ true, true ] ],
				'操作對齊'   => [ $has( '/\.ys-mcp-stack > tbody > tr > \[data-label\] > \.ys-admin-actions \{\s*margin-top: 0;/' ) && $has( '/\[data-label\]:has\(> \.ys-admin-actions\)::before \{\s*top: 7px;/' ), true ],
				'捲回最上面' => [ 1 === preg_match( "/focusInto\\(.*?\\);\\s*modal\\.querySelector\\( '\\.ysca-modal' \\)\\.scrollTop = 0;/s", $go ), true ],
			]
		);
	}
);
echo "\n";
echo "PASS {$r_pass}  FAIL {$r_fail}  SKIP {$r_skip}\n";
if ( $r_fail > 0 ) {
	exit( 1 );
}
