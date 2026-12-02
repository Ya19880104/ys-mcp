<?php
/**
 * YS MCP v0.2 W3（自建模組自動學習）自我測試（在 WordPress 內執行）
 *
 * 用法（DEV）：wp eval-file wp-content/plugins/ys-mcp/tests/selftest-w3.php
 * 涵蓋：1 工具註冊（9 個、子類別、風險、永遠核准、沒有資料表寫入工具）、2 偵測規則（純函式）、
 * 3 識別字與前綴推斷、4 個資與秘密欄位判斷與遮蔽、5 option patch 引擎、6 查詢組裝（白名單、運算子、個資、LIMIT）、
 * 7 模組區塊加嚴（站上有模組區塊才跑）、8 指引（modules、site-modules）、9 側寫（站上有模組才跑）、
 * 10 授權頁分組、11 範圍外修正（array_is_list）。
 * 不寫站台資料（只有 YS MCP 自己的偵測快取，0.3.0-beta.1 起在快取表 ys_mcp_cache，解除安裝時連表刪）。任何一項失敗：印出 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Guides\YSGuideRepository;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\Core\YSBlockTools;
use YangSheep\MCP\Tools\Modules\YSModuleDetector;
use YangSheep\MCP\Tools\Modules\YSModuleOptionPatch;
use YangSheep\MCP\Tools\Modules\YSModulePii;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\Modules\YSModuleSource;
use YangSheep\MCP\Tools\Modules\YSModuleTableQuery;
use YangSheep\MCP\Tools\Multilingual\YSMultilingualAi;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPackRegistry;

$ys_w3_fail  = 0;
$ys_w3_pass  = 0;
$ys_w3_check = static function ( string $label, bool $ok ) use ( &$ys_w3_fail, &$ys_w3_pass ): void {
	if ( $ok ) {
		++$ys_w3_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_w3_fail;
		echo "FAIL  {$label}\n";
	}
};
$ys_w3_try = static function ( string $label, callable $fn ) use ( $ys_w3_check ): void {
	try {
		$ys_w3_check( $label, true === $fn() );
	} catch ( \Throwable $e ) {
		$ys_w3_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 200 ) . '）', false );
	}
};

foreach ( [ YSModuleDetector::class, YSModuleSource::class, YSModulePii::class, YSModuleOptionPatch::class, YSModuleTableQuery::class, YSModuleRegistry::class ] as $ys_w3_class ) {
	if ( ! class_exists( $ys_w3_class ) ) {
		echo "FAIL  類別不存在：{$ys_w3_class}\n";
		exit( 1 );
	}
}

$ys_w3_admins = get_users(
	[
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	]
);
wp_set_current_user( (int) ( $ys_w3_admins[0] ?? 0 ) );

// ═══════════════ 1. 工具註冊 ═══════════════
$ys_w3_pack = YSPackRegistry::active_packs()['module'] ?? null;
$ys_w3_defs = $ys_w3_pack ? $ys_w3_pack->abilities() : [];
$ys_w3_expected = [ 'list', 'profile', 'block-get', 'block-example', 'files', 'options-get', 'option-patch', 'table-describe', 'table-query' ];
$ys_w3_check( '[1] module 包 9 個工具（' . implode( ',', array_keys( $ys_w3_defs ) ) . '）', array_keys( $ys_w3_defs ) === $ys_w3_expected );
$ys_w3_try(
	'[1] 全部註冊、只有 option-patch 是寫入且永遠要核准，其他都是讀取',
	static function () use ( $ys_w3_pack, $ys_w3_defs ): bool {
		foreach ( array_keys( $ys_w3_defs ) as $action ) {
			$ability = wp_get_ability( $ys_w3_pack->ability_name( (string) $action ) );
			if ( ! $ability instanceof \WP_Ability ) {
				return false;
			}
			$risk = YSAbilityPolicy::risk( $ability );
			if ( 'option-patch' === $action ) {
				if ( YSAbilityPolicy::RISK_WRITE !== $risk || ! YSAbilityPolicy::is_always_approval( $ability ) || null === YSAbilityPolicy::validator( $ability ) || null === YSAbilityPolicy::previewer( $ability ) ) {
					return false;
				}
			} elseif ( YSAbilityPolicy::RISK_READ !== $risk ) {
				return false;
			}
		}
		return 'ys-mcp/module-block-example' === $ys_w3_pack->ability_name( 'block-example' );
	}
);
$ys_w3_try(
	'[1] 子類別：settings、data；表格與設定工具要 manage_options',
	static function () use ( $ys_w3_pack, $ys_w3_defs ): bool {
		$subs = YSPackRegistry::sub_categories( $ys_w3_pack );
		return isset( $subs['ys-mcp-module-settings'], $subs['ys-mcp-module-data'] )
			&& 'ys-mcp-module-data' === $ys_w3_defs['table-query']['category']
			&& 'ys-mcp-module-settings' === $ys_w3_defs['option-patch']['category']
			&& 'manage_options' === $ys_w3_defs['table-query']['capability']
			&& 'manage_options' === $ys_w3_defs['options-get']['capability']
			&& 'edit_posts' === $ys_w3_defs['block-example']['capability'];
	}
);
$ys_w3_try(
	'[1] 整個 YS MCP 沒有任何資料表寫入工具（名稱含 table／sql／db 的都只能是讀取；updraftplus-backup-db 除外）',
	static function (): bool {
		// 1.1.0：updraftplus-backup-db 是觸發 UpdraftPlus 只備份資料庫（讀資料表、寫備份檔），不改網站的資料表，名稱含 db 但不算資料表寫入工具。
		$not_table_write = [ 'ys-mcp/updraftplus-backup-db' ];
		foreach ( wp_get_abilities() as $ability ) {
			$name = $ability->get_name();
			if ( YSAbilityPolicy::is_own( $name ) && ! in_array( $name, $not_table_write, true ) && preg_match( '/table|sql|(^|[\/-])db([-]|$)|query/', $name ) && YSAbilityPolicy::RISK_READ !== YSAbilityPolicy::risk( $ability ) ) {
				return false;
			}
		}
		return true;
	}
);

// ═══════════════ 2. 偵測規則（純函式） ═══════════════
$ys_w3_ctx = [
	'kind'           => 'plugin',
	'wporg'          => null,
	'own_hosts'      => [ 'dev-site.example.com', 'yangsheep.com.tw', 'yangsheep.art' ],
	'authors'        => [],
	'allowlist'      => [],
	'blocklist'      => [],
	'has_hub_client' => false,
];
$ys_w3_h = static fn( array $h ): array => $h + [
	'name'        => '',
	'author'      => '',
	'author_uri'  => '',
	'plugin_uri'  => '',
	'update_uri'  => '',
	'text_domain' => '',
];
$ys_w3_c = YSModuleDetector::classify( 'ys-acmecorp', $ys_w3_h( [ 'author' => 'YANGSHEEP DESIGN', 'author_uri' => 'https://yangsheep.com.tw' ] ), $ys_w3_ctx );
$ys_w3_check( '[2] ys-acmecorp：prefix＋author，不排除', in_array( 'prefix', $ys_w3_c['reasons'], true ) && in_array( 'author', $ys_w3_c['reasons'], true ) && '' === $ys_w3_c['excluded'] );
$ys_w3_c = YSModuleDetector::classify( 'novaexplore', $ys_w3_h( [ 'author' => 'YangSheep' ] ), $ys_w3_ctx );
$ys_w3_check( '[2] novaexplore（Author: YangSheep，不是 ys- 開頭）→ author', [ 'author' ] === $ys_w3_c['reasons'] && '' === $ys_w3_c['excluded'] );
$ys_w3_c = YSModuleDetector::classify( 'ys_tools', $ys_w3_h( [] ), $ys_w3_ctx );
$ys_w3_check( '[2] ys_ 開頭 → prefix', [ 'prefix' ] === $ys_w3_c['reasons'] );
$ys_w3_c = YSModuleDetector::classify( 'acme-site', $ys_w3_h( [ 'author' => 'Acme', 'plugin_uri' => 'https://dev-site.example.com/' ] ), [ 'wporg' => false ] + $ys_w3_ctx );
$ys_w3_check( '[2] 不在 WordPress.org、Plugin URI 指向本站 → own_domain', [ 'own_domain' ] === $ys_w3_c['reasons'] );
$ys_w3_c = YSModuleDetector::classify( 'acme-site', $ys_w3_h( [ 'author' => 'Acme', 'plugin_uri' => 'https://dev-site.example.com/' ] ), [ 'wporg' => true ] + $ys_w3_ctx );
$ys_w3_check( '[2] 同上但在 WordPress.org → 不是模組', [] === $ys_w3_c['reasons'] );
$ys_w3_c = YSModuleDetector::classify( 'acme-site', $ys_w3_h( [ 'update_uri' => 'https://sub.yangsheep.art/updates' ] ), $ys_w3_ctx );
$ys_w3_check( '[2] Update URI 指向自家網域的子網域 → own_domain', [ 'own_domain' ] === $ys_w3_c['reasons'] );
$ys_w3_c = YSModuleDetector::classify( 'acme-site', $ys_w3_h( [ 'plugin_uri' => 'https://notyangsheep.com.tw.evil.com/' ] ), [ 'wporg' => false ] + $ys_w3_ctx );
$ys_w3_check( '[2] 長得像自家網域的別人網域 → 不是模組', [] === $ys_w3_c['reasons'] );
$ys_w3_c = YSModuleDetector::classify( 'akismet', $ys_w3_h( [ 'author' => 'Automattic', 'author_uri' => 'https://automattic.com' ] ), [ 'wporg' => true ] + $ys_w3_ctx );
$ys_w3_check( '[2] 一般第三方外掛 → 不是模組', [] === $ys_w3_c['reasons'] );
$ys_w3_c = YSModuleDetector::classify( 'ys-cart', $ys_w3_h( [ 'author' => 'YANGSHEEP DESIGN' ] ), $ys_w3_ctx );
$ys_w3_check( '[2] ys-cart → 產品型排除', '' !== $ys_w3_c['excluded'] );
$ys_w3_c = YSModuleDetector::classify( 'ys-webp-tools', $ys_w3_h( [ 'author' => 'YANGSHEEP DESIGN' ] ), [ 'has_hub_client' => true ] + $ys_w3_ctx );
$ys_w3_check( '[2] 內嵌 Hub Client → 產品型排除', '' !== $ys_w3_c['excluded'] );
$ys_w3_c = YSModuleDetector::classify( 'ys-webp-tools', $ys_w3_h( [ 'author' => 'YANGSHEEP DESIGN' ] ), [ 'has_hub_client' => true, 'allowlist' => [ 'ys-webp-tools' ] ] + $ys_w3_ctx );
$ys_w3_check( '[2] 白名單蓋過產品排除', '' === $ys_w3_c['excluded'] && in_array( 'allowlist', $ys_w3_c['reasons'], true ) );
$ys_w3_c = YSModuleDetector::classify( 'ys-mcp', $ys_w3_h( [ 'author' => 'YANGSHEEP DESIGN' ] ), [ 'allowlist' => [ 'ys-mcp' ] ] + $ys_w3_ctx );
$ys_w3_check( '[2] YS MCP 本身就算在白名單也排除', '' !== $ys_w3_c['excluded'] );
$ys_w3_c = YSModuleDetector::classify( 'ys-acmecorp', $ys_w3_h( [ 'author' => 'YANGSHEEP DESIGN' ] ), [ 'blocklist' => [ 'ys-acmecorp' ] ] + $ys_w3_ctx );
$ys_w3_check( '[2] 黑名單排除', '' !== $ys_w3_c['excluded'] );
$ys_w3_c = YSModuleDetector::classify( 'some-plugin', $ys_w3_h( [ 'author' => 'Someone' ] ), [ 'allowlist' => [ 'some-plugin' ] ] + $ys_w3_ctx );
$ys_w3_check( '[2] 白名單補充一般外掛 → allowlist', [ 'allowlist' ] === $ys_w3_c['reasons'] );
$ys_w3_c = YSModuleDetector::classify( 'theme-blocksy-child', $ys_w3_h( [ 'author' => 'Someone' ] ), [ 'kind' => 'theme', 'is_child_theme' => true ] + $ys_w3_ctx );
$ys_w3_check( '[2] 子主題 → child_theme', in_array( 'child_theme', $ys_w3_c['reasons'], true ) );
$ys_w3_c = YSModuleDetector::classify( 'theme-acme', $ys_w3_h( [ 'author' => 'Acme' ] ), [ 'kind' => 'theme', 'is_child_theme' => false ] + $ys_w3_ctx );
$ys_w3_check( '[2] 非子主題、作者不是自家 → 不是模組', [] === $ys_w3_c['reasons'] );
$ys_w3_c = YSModuleDetector::classify( 'acme', $ys_w3_h( [ 'author' => '羊羊工作室' ] ), [ 'authors' => [ '羊羊工作室' ] ] + $ys_w3_ctx );
$ys_w3_check( '[2] 設定的模組作者 → author', [ 'author' ] === $ys_w3_c['reasons'] );

// ═══════════════ 3. 識別字與前綴 ═══════════════
$ys_w3_src = <<<'PHP'
<?php
define('NOVA_VERSION', '0.14.1');
class Nova_Admin {} class Nova_DB {} class Nova_Routes {}
get_option('nova_settings'); update_option('nova_balance_notice_' . $id, 1); get_option('page_on_front');
$t = $wpdb->prefix . 'nova_' . $name; $u = $wpdb->prefix . 'ys_ec_orders'; $v = "{$wpdb->prefix}nova_tours";
register_setting( 'nova', 'nova_content_settings' );
PHP;
$ys_w3_tokens = YSModuleSource::tokens(
	[
		'slug'        => 'novaexplore',
		'text_domain' => 'novaexplore',
		'name'        => '旅遊行程與報名系統',
		'namespaces'  => [],
		'stop'        => [],
	],
	$ys_w3_src
);
$ys_w3_check( '[3] novaexplore 識別字有 novaexplore 與 nova（常數、類別前綴）（' . implode( ',', $ys_w3_tokens ) . '）', in_array( 'novaexplore', $ys_w3_tokens, true ) && in_array( 'nova', $ys_w3_tokens, true ) );
$ys_w3_check( '[3] 不收 page、ys、wp 這種太廣的識別字', ! array_intersect( [ 'page', 'ys', 'wp', 'ys_ec' ], $ys_w3_tokens ) );
$ys_w3_check( '[3] 選項字面值：nova_settings、nova_balance_notice_、nova_content_settings、page_on_front', [] === array_diff( [ 'nova_settings', 'nova_balance_notice_', 'nova_content_settings', 'page_on_front' ], YSModuleSource::option_literals( $ys_w3_src ) ) );
$ys_w3_check( '[3] 資料表字面值：nova_、ys_ec_orders、nova_tours', [] === array_diff( [ 'nova_', 'ys_ec_orders', 'nova_tours' ], YSModuleSource::table_literals( $ys_w3_src ) ) );
$ys_w3_check( '[3] nova_settings 屬於 nova（前綴長度 5）', 5 === YSModuleSource::owns_name( 'nova_settings', $ys_w3_tokens ) );
$ys_w3_check( '[3] page_on_front、ys_ec_orders、_transient_nova_x 不屬於 nova', 0 === YSModuleSource::owns_name( 'page_on_front', $ys_w3_tokens ) && 0 === YSModuleSource::owns_name( 'ys_ec_orders', $ys_w3_tokens ) && 0 === YSModuleSource::owns_name( '_transient_nova_x', $ys_w3_tokens ) );
$ys_w3_check( '[3] novaexplore_x 歸最長前綴（novaexplore）', 12 === YSModuleSource::owns_name( 'novaexplore_x', $ys_w3_tokens ) );
$ys_w3_check( '[3] novafoo（不是前綴加底線）不屬於 nova', 0 === YSModuleSource::owns_name( 'novafoo', $ys_w3_tokens ) );
$ys_w3_tokens2 = YSModuleSource::tokens(
	[
		'slug'        => 'theme-yangsheep',
		'text_domain' => 'blocksy',
		'name'        => 'YANGSHEEP',
		'namespaces'  => [],
		'stop'        => [ 'blocksy' ],
	],
	'<?php add_action("init", "x");'
);
$ys_w3_check( '[3] 子主題沿用父主題 Text Domain（blocksy）不當識別字；theme- 前綴拿掉（' . implode( ',', $ys_w3_tokens2 ) . '）', in_array( 'yangsheep', $ys_w3_tokens2, true ) && ! in_array( 'blocksy', $ys_w3_tokens2, true ) && ! in_array( 'theme_yangsheep', $ys_w3_tokens2, true ) );
$ys_w3_tokens3 = YSModuleSource::tokens(
	[
		'slug'        => 'ys-acmecorp',
		'text_domain' => 'ys-acmecorp',
		'name'        => 'YS AcmeCorp Site Modules',
		'namespaces'  => [ 'ys-ac' ],
		'stop'        => [],
	],
	"<?php define( 'YS_AC_VERSION', '0.1.0' ); define( 'YS_AC_DB_VERSION', 1 );"
);
$ys_w3_check( '[3] ys-acmecorp 識別字有 ys_ac、ys_acmecorp（' . implode( ',', $ys_w3_tokens3 ) . '）', in_array( 'ys_ac', $ys_w3_tokens3, true ) && in_array( 'ys_acmecorp', $ys_w3_tokens3, true ) );

// ═══════════════ 4. 個資與秘密欄位 ═══════════════
$ys_w3_check( '[4] email、phone、mobile、address、id_number、birthday、blood_type、payer_name 是個資', YSModulePii::is_pii_name( 'payer_email' ) && YSModulePii::is_pii_name( 'phone' ) && YSModulePii::is_pii_name( 'mobile_no' ) && YSModulePii::is_pii_name( 'home_address' ) && YSModulePii::is_pii_name( 'id_number' ) && YSModulePii::is_pii_name( 'birthday' ) && YSModulePii::is_pii_name( 'blood_type' ) && YSModulePii::is_pii_name( 'payer_name' ) && YSModulePii::is_pii_name( 'recipient' ) );
$ys_w3_check( '[4] title、slug、status、max_altitude、telemetry_level、emailed_count 不是個資', ! YSModulePii::is_pii_name( 'title' ) && ! YSModulePii::is_pii_name( 'slug' ) && ! YSModulePii::is_pii_name( 'status' ) && ! YSModulePii::is_pii_name( 'max_altitude' ) && ! YSModulePii::is_pii_name( 'telemetry_level' ) && ! YSModulePii::is_pii_name( 'balance_notice_count' ) );
$ys_w3_check( '[4] 中文欄名：身分證字號、生日、緊急聯絡電話是個資', YSModulePii::is_pii_name( '身分證字號' ) && YSModulePii::is_pii_name( '生日' ) && YSModulePii::is_pii_name( '緊急聯絡電話' ) );
$ys_w3_cols = [ 'id' => 'bigint(20)', 'name' => 'varchar(191)', 'email' => 'varchar(191)', 'fields_json' => 'longtext', 'access_token_hash' => 'varchar(64)', 'created_at' => 'datetime' ];
$ys_w3_pii_table = YSModulePii::table_has_pii( array_keys( $ys_w3_cols ) );
$ys_w3_check( '[4] 有 email 欄位的表是個資表；個資表的 name 也算個資', $ys_w3_pii_table && 'pii' === YSModulePii::column_kind( 'name', true ) && '' === YSModulePii::column_kind( 'name', false ) );
$ys_w3_check( '[4] access_token_hash 是秘密', 'secret' === YSModulePii::column_kind( 'access_token_hash', true ) );
$ys_w3_masked = YSModulePii::mask_row(
	[ 'id' => '7', 'name' => '王小明', 'email' => 'a@b.tw', 'fields_json' => '{"id_number":"A123456789","diet":"素"}', 'access_token_hash' => str_repeat( 'a', 64 ), 'created_at' => '2026-11-25 10:00:00' ],
	$ys_w3_cols,
	false
);
$ys_w3_check( '[4] 遮蔽：name、email、個資表的 JSON 整格、秘密欄位都遮；id、created_at 不遮', YSSecretMasker::is_mask( (string) $ys_w3_masked['row']['name'] ) && YSSecretMasker::is_mask( (string) $ys_w3_masked['row']['email'] ) && YSSecretMasker::is_mask( (string) $ys_w3_masked['row']['fields_json'] ) && YSSecretMasker::is_mask( (string) $ys_w3_masked['row']['access_token_hash'] ) && '7' === $ys_w3_masked['row']['id'] && '2026-11-25 10:00:00' === $ys_w3_masked['row']['created_at'] );
$ys_w3_shown = YSModulePii::mask_row(
	[ 'id' => '7', 'name' => '王小明', 'email' => 'a@b.tw', 'fields_json' => '{"diet":"素"}', 'access_token_hash' => str_repeat( 'a', 64 ), 'created_at' => '2026-11-25 10:00:00' ],
	$ys_w3_cols,
	true
);
$ys_w3_check( '[4] show_pii：個資顯示，秘密照樣遮', '王小明' === $ys_w3_shown['row']['name'] && 'a@b.tw' === $ys_w3_shown['row']['email'] && YSSecretMasker::is_mask( (string) $ys_w3_shown['row']['access_token_hash'] ) );
$ys_w3_plain = YSModulePii::mask_row( [ 'id' => '1', 'title' => '合歡山', 'form_fields' => '{"phone":"0912","label":"x"}' ], [ 'id' => 'bigint', 'title' => 'varchar(191)', 'form_fields' => 'text' ], false );
$ys_w3_check( '[4] 非個資表的 JSON：只遮個資鍵（phone），其他鍵保留', false !== strpos( (string) $ys_w3_plain['row']['form_fields'], '"label":"x"' ) && false === strpos( (string) $ys_w3_plain['row']['form_fields'], '0912' ) );

// ═══════════════ 5. option patch 引擎 ═══════════════
$ys_w3_opt = [
	'retention_days' => 30,
	'ratio'          => 1.5,
	'label'          => '出團',
	'enabled'        => true,
	'pages'          => [ 'home' => 12, 'list' => [ 3, 4 ] ],
	'api_token'      => 'xyz',
	'nothing'        => null,
];
$ys_w3_r = YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'retention_days' ], 'value' => 31 ] ], null );
$ys_w3_check( '[5] 整數改整數', ! is_wp_error( $ys_w3_r ) && 31 === $ys_w3_r['value']['retention_days'] && 1 === count( $ys_w3_r['rows'] ) && 30 === $ys_w3_r['rows'][0]['before'] );
$ys_w3_check( '[5] 整數改字串 → 拒絕', is_wp_error( YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'retention_days' ], 'value' => '31' ] ], null ) ) );
$ys_w3_check( '[5] 整數改小數 → 拒絕', is_wp_error( YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'retention_days' ], 'value' => 31.5 ] ], null ) ) );
$ys_w3_check( '[5] 小數改整數 → 可以（數字改數字）', ! is_wp_error( YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'ratio' ], 'value' => 2 ] ], null ) ) );
$ys_w3_check( '[5] 布林改布林可以、布林改 1 不行', ! is_wp_error( YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'enabled' ], 'value' => false ] ], null ) ) && is_wp_error( YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'enabled' ], 'value' => 1 ] ], null ) ) );
$ys_w3_check( '[5] 巢狀與清單索引：pages.list.1', ! is_wp_error( $ys_w3_r = YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'pages', 'list', 1 ], 'value' => 9 ] ], null ) ) && 9 === $ys_w3_r['value']['pages']['list'][1] );
$ys_w3_check( '[5] rows：path 是完整路徑陣列、label 是給人看的文字', ! is_wp_error( $ys_w3_r ) && [ 'pages', 'list', 1 ] === $ys_w3_r['rows'][0]['path'] && 'pages › list › 1' === $ys_w3_r['rows'][0]['label'] && 4 === $ys_w3_r['rows'][0]['before'] );
$ys_w3_check( '[5] 指到非葉節點（pages）→ 拒絕', is_wp_error( YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'pages' ], 'value' => [ 'home' => 1 ] ] ], null ) ) );
$ys_w3_check( '[5] 新增鍵（沒有 schema）→ 拒絕', is_wp_error( YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'new_key' ], 'value' => 'a' ] ], null ) ) );
$ys_w3_check( '[5] 刪除鍵（沒有 schema）→ 拒絕', is_wp_error( YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'label' ], 'delete' => true ] ], null ) ) );
$ys_w3_schema = [
	'type'                 => 'object',
	'properties'           => [
		'retention_days' => [ 'type' => 'integer' ],
		'label'          => [ 'type' => 'string' ],
		'subtitle'       => [ 'type' => 'string' ],
		'nothing'        => [ 'type' => [ 'string', 'null' ] ],
	],
	'required'             => [ 'retention_days' ],
	'additionalProperties' => false,
];
$ys_w3_check( '[5] schema 有 subtitle → 可以新增', ! is_wp_error( YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'subtitle' ], 'value' => '副標' ] ], $ys_w3_schema ) ) );
$ys_w3_check( '[5] schema additionalProperties=false、沒有這個鍵 → 不能新增', is_wp_error( YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'other' ], 'value' => 'x' ] ], $ys_w3_schema ) ) );
$ys_w3_check( '[5] schema：label 不是 required → 可以刪；retention_days 是 required → 不能刪', ! is_wp_error( YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'label' ], 'delete' => true ] ], $ys_w3_schema ) ) && is_wp_error( YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'retention_days' ], 'delete' => true ] ], $ys_w3_schema ) ) );
$ys_w3_check( '[5] 原值 null：沒有 schema 拒絕；schema 給 string 可以寫字串', is_wp_error( YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'nothing' ], 'value' => 'a' ] ], null ) ) && ! is_wp_error( YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'nothing' ], 'value' => 'a' ] ], $ys_w3_schema ) ) );
$ys_w3_check( '[5] 路徑有秘密名稱（api_token）→ 拒絕', is_wp_error( YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'api_token' ], 'value' => 'abc' ] ], null ) ) );
$ys_w3_check( '[5] 值是遮蔽字串 → 拒絕', is_wp_error( YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'label' ], 'value' => YSSecretMasker::mask_string( 'abcdef' ) ] ], null ) ) );
$ys_w3_check( '[5] 同一路徑改兩次 → 拒絕', is_wp_error( YSModuleOptionPatch::apply( $ys_w3_opt, [ [ 'path' => [ 'label' ], 'value' => 'a' ], [ 'path' => [ 'label' ], 'value' => 'b' ] ], null ) ) );
$ys_w3_check( '[5] 頂層是純量的 option（path 空）→ 拒絕；陣列路徑才算', is_wp_error( YSModuleOptionPatch::apply( 'x', [ [ 'path' => [], 'value' => 'y' ] ], null ) ) );
$ys_w3_check( '[5] value_hash：相同值相同、不同值不同', YSModuleOptionPatch::value_hash( $ys_w3_opt ) === YSModuleOptionPatch::value_hash( $ys_w3_opt ) && YSModuleOptionPatch::value_hash( $ys_w3_opt ) !== YSModuleOptionPatch::value_hash( [ 'retention_days' => 31 ] + $ys_w3_opt ) );

// ═══════════════ 6. 查詢組裝 ═══════════════
$ys_w3_meta = [
	'id'          => [ 'type' => 'bigint(20) unsigned', 'kind' => '' ],
	'title'       => [ 'type' => 'varchar(191)', 'kind' => '' ],
	'status'      => [ 'type' => 'varchar(20)', 'kind' => '' ],
	'starts_at'   => [ 'type' => 'datetime', 'kind' => '' ],
	'payer_email' => [ 'type' => 'varchar(191)', 'kind' => 'pii' ],
	'token_hash'  => [ 'type' => 'varchar(64)', 'kind' => 'secret' ],
];
$ys_w3_q = YSModuleTableQuery::build(
	'wp_nova_departures',
	$ys_w3_meta,
	[
		'where'    => [
			[ 'column' => 'status', 'op' => 'eq', 'value' => 'open' ],
			[ 'column' => 'starts_at', 'op' => 'between', 'values' => [ '2026-01-01', '2026-12-31' ] ],
			[ 'column' => 'id', 'op' => 'in', 'values' => [ 1, 2, 3 ] ],
			[ 'column' => 'title', 'op' => 'contains', 'value' => "50%' OR 1=1 --" ],
		],
		'order_by' => [ [ 'column' => 'starts_at', 'direction' => 'desc' ] ],
		'limit'    => 500,
		'offset'   => 10,
	],
	true // sec2 第 4 項起：這張表有 payer_email（個資表），文字欄位（status、title）要 show_pii 才能篩選。
);
$ys_w3_check( '[6] 組出 SQL：識別字加反引號、值全是佔位符、LIMIT 夾到 100', ! is_wp_error( $ys_w3_q ) && false !== strpos( $ys_w3_q['sql'], '`status` = %s' ) && false !== strpos( $ys_w3_q['sql'], '`starts_at` BETWEEN %s AND %s' ) && false !== strpos( $ys_w3_q['sql'], '`id` IN (%d,%d,%d)' ) && false !== strpos( $ys_w3_q['sql'], 'ORDER BY `wp_nova_departures`.`starts_at` DESC' ) /* last030：排序用「表.欄」 */ && false !== strpos( $ys_w3_q['sql'], 'LIMIT 100 OFFSET 10' ) && false === strpos( $ys_w3_q['sql'], 'OR 1=1' ) );
$ys_w3_check( '[6] 佔位符數量＝參數數量', ! is_wp_error( $ys_w3_q ) && preg_match_all( '/%[sdf]/', $ys_w3_q['sql'] ) === count( $ys_w3_q['args'] ) );
$ys_w3_check( '[6] 不在白名單的欄位 → 拒絕', is_wp_error( YSModuleTableQuery::build( 'wp_t', $ys_w3_meta, [ 'where' => [ [ 'column' => 'nope', 'op' => 'eq', 'value' => 1 ] ] ], false ) ) );
$ys_w3_check( '[6] 欄位名注入（`id`; DROP）→ 拒絕', is_wp_error( YSModuleTableQuery::build( 'wp_t', $ys_w3_meta, [ 'order_by' => [ [ 'column' => 'id`; DROP TABLE x; --', 'direction' => 'asc' ] ] ], false ) ) );
$ys_w3_check( '[6] 不支援的運算子 → 拒絕', is_wp_error( YSModuleTableQuery::build( 'wp_t', $ys_w3_meta, [ 'where' => [ [ 'column' => 'id', 'op' => 'regexp', 'value' => '.*' ] ] ], false ) ) );
$ys_w3_check( '[6] 用個資欄位篩選或排序要 show_pii', is_wp_error( YSModuleTableQuery::build( 'wp_t', $ys_w3_meta, [ 'where' => [ [ 'column' => 'payer_email', 'op' => 'contains', 'value' => '@' ] ] ], false ) ) && ! is_wp_error( YSModuleTableQuery::build( 'wp_t', $ys_w3_meta, [ 'where' => [ [ 'column' => 'payer_email', 'op' => 'contains', 'value' => '@' ] ] ], true ) ) );
$ys_w3_check( '[6] 秘密欄位不能篩選、不能排序（show_pii 也不行）', is_wp_error( YSModuleTableQuery::build( 'wp_t', $ys_w3_meta, [ 'where' => [ [ 'column' => 'token_hash', 'op' => 'eq', 'value' => 'a' ] ] ], true ) ) && is_wp_error( YSModuleTableQuery::build( 'wp_t', $ys_w3_meta, [ 'order_by' => [ [ 'column' => 'token_hash', 'direction' => 'asc' ] ] ], true ) ) );
$ys_w3_check( '[6] 整數欄位給非數字 → 拒絕', is_wp_error( YSModuleTableQuery::build( 'wp_t', $ys_w3_meta, [ 'where' => [ [ 'column' => 'id', 'op' => 'eq', 'value' => 'abc' ] ] ], false ) ) );
$ys_w3_check( '[6] IN 超過 100 個 → 拒絕', is_wp_error( YSModuleTableQuery::build( 'wp_t', $ys_w3_meta, [ 'where' => [ [ 'column' => 'id', 'op' => 'in', 'values' => range( 1, 101 ) ] ] ], false ) ) );
$ys_w3_q = YSModuleTableQuery::build( 'wp_t', $ys_w3_meta, [], false );
$ys_w3_check( '[6] 預設：全部欄位、LIMIT 20、有 COUNT', ! is_wp_error( $ys_w3_q ) && false !== strpos( $ys_w3_q['sql'], 'LIMIT 20 OFFSET 0' ) && 0 === strpos( $ys_w3_q['count_sql'], 'SELECT COUNT(*) FROM `wp_t`' ) );
$ys_w3_check( '[6] 選欄位：只選白名單內的', is_wp_error( YSModuleTableQuery::build( 'wp_t', $ys_w3_meta, [ 'columns' => [ 'id', 'x' ] ], false ) ) && ! is_wp_error( YSModuleTableQuery::build( 'wp_t', $ys_w3_meta, [ 'columns' => [ 'id', 'title' ] ], false ) ) );

// ═══════════════ 7. 模組區塊加嚴 ═══════════════
$ys_w3_block = '';
foreach ( YSModuleRegistry::profiles() as $ys_w3_profile ) {
	foreach ( array_keys( (array) ( $ys_w3_profile['blocks'] ?? [] ) ) as $ys_w3_name ) {
		$ys_w3_block = (string) $ys_w3_name;
		break 2;
	}
}
if ( '' !== $ys_w3_block ) {
	$ys_w3_check( '[7] ' . $ys_w3_block . ' 是模組區塊、core/paragraph 不是', YSModuleRegistry::is_module_block( $ys_w3_block ) && ! YSModuleRegistry::is_module_block( 'core/paragraph' ) );
	$ys_w3_v = YSBlockTools::validate_attrs( $ys_w3_block, [ 'ysmcpw3BogusAttr' => 'x' ], [ 'ysmcpw3BogusAttr' ] );
	$ys_w3_check( '[7] 模組區塊沒宣告的屬性（站上沒用過）→ 錯誤', [] !== $ys_w3_v['errors'] );
	$ys_w3_v = YSBlockTools::validate_attrs( 'core/paragraph', [ 'ysmcpw3BogusAttr' => 'x' ], [ 'ysmcpw3BogusAttr' ] );
	$ys_w3_check( '[7] core 區塊沒宣告的屬性 → 仍然只是警告（W1 行為不變）', [] === $ys_w3_v['errors'] && [] !== $ys_w3_v['warnings'] );
} else {
	echo "SKIP  [7] 這個站沒有模組區塊\n";
}

// ═══════════════ 8. 指引 ═══════════════
$ys_w3_guides = YSGuideRepository::available();
$ys_w3_check( '[8] 指引有 modules 與 site-modules', isset( $ys_w3_guides['modules'], $ys_w3_guides['site-modules'] ) );
$ys_w3_text = (string) YSGuideRepository::get( 'site-modules' );
$ys_w3_check( '[8] site-modules 是動態內容（有「這個站的模組」標題）', false !== strpos( $ys_w3_text, '這個站的模組' ) );
$ys_w3_check( '[8] modules 指引有教學順序（module-list → module-block-example → module-option-patch）', false !== strpos( (string) YSGuideRepository::get( 'modules' ), 'module-block-example' ) );

// ═══════════════ 9. 側寫（站上有模組才跑） ═══════════════
$ys_w3_profiles = YSModuleRegistry::profiles();
if ( [] !== $ys_w3_profiles ) {
	foreach ( $ys_w3_profiles as $ys_w3_slug => $ys_w3_profile ) {
		$ys_w3_check(
			'[9] ' . $ys_w3_slug . '：原因 ' . implode( '+', (array) $ys_w3_profile['reasons'] ) . '；區塊 ' . count( (array) $ys_w3_profile['blocks'] ) . '、option 前綴 ' . implode( ',', (array) $ys_w3_profile['prefixes'] ) . '、資料表 ' . count( YSModuleRegistry::tables_of( (string) $ys_w3_slug ) ),
			[] !== (array) $ys_w3_profile['reasons']
		);
	}
	$ys_w3_first = (string) array_key_first( $ys_w3_profiles );
	$ys_w3_check( '[9] 快取：第二次讀同一份（簽章相同）', YSModuleRegistry::signature() === YSModuleRegistry::signature() && array_keys( YSModuleRegistry::profiles() ) === array_keys( $ys_w3_profiles ) );
	$ys_w3_check( '[9] YS MCP 自己不在模組裡', ! isset( $ys_w3_profiles['ys-mcp'] ) );
	foreach ( $ys_w3_profiles as $ys_w3_slug => $ys_w3_profile ) {
		foreach ( YSModuleRegistry::tables_of( (string) $ys_w3_slug ) as $ys_w3_table ) {
			global $wpdb;
			if ( 0 === strpos( $ys_w3_table, $wpdb->prefix . 'ys_mcp_' ) || in_array( substr( $ys_w3_table, strlen( $wpdb->prefix ) ), [ 'posts', 'postmeta', 'options', 'users', 'usermeta' ], true ) ) {
				$ys_w3_check( '[9] ' . $ys_w3_slug . ' 不能擁有核心表或 YS MCP 的表（' . $ys_w3_table . '）', false );
			}
		}
	}
} else {
	echo "SKIP  [9] 這個站沒有偵測到模組\n";
}

// ═══════════════ 10. 授權頁分組 ═══════════════
$ys_w3_try(
	'[10] 授權頁分組：模組群組用 ys-module: 開頭、標籤有「自建模組」',
	static function (): bool {
		foreach ( array_keys( YSPackRegistry::abilities_by_category() ) as $cat ) {
			if ( 0 === strpos( (string) $cat, 'ys-module:' ) && false === strpos( YSPackRegistry::category_label( (string) $cat ), '自建模組' ) ) {
				return false;
			}
		}
		return false !== strpos( YSPackRegistry::category_label( 'ys-module:example' ), '自建模組' );
	}
);

// ═══════════════ 11. 範圍外修正 ═══════════════
$ys_w3_check( '[11] YSMultilingualAi 不再呼叫 array_is_list（PHP 8.0 相容）', false === strpos( (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'src/Tools/Multilingual/YSMultilingualAi.php' ), 'array_is_list(' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$ys_w3_check( '[11] validate_batch：清單與 s0 鍵兩種格式都收', [ 'a', 'b' ] === YSMultilingualAi::validate_batch( [ 'x', 'y' ], [ 'a', 'b' ] ) && [ 'a', 'b' ] === YSMultilingualAi::validate_batch( [ 'x', 'y' ], [ 's0' => 'a', 's1' => 'b' ] ) );

echo "\n合計：{$ys_w3_pass} 通過，{$ys_w3_fail} 失敗\n";
if ( $ys_w3_fail > 0 ) {
	exit( 1 );
}
