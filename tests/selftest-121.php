<?php
/**
 * YS MCP 1.2.1（未發布）自我測試：Blocksy 2.1.61 起自訂器草稿不能用的修正。
 *
 * 用法（DEV，要有 Blocksy 主題；不要帶 --skip-themes）：wp eval-file <外掛目錄>/tests/selftest-121.php --user=<管理員>
 *
 * 缺陷：Blocksy 2.1.61 把 blocksy_sanitize_builder_value 從 inc/customizer/validator.php 移到每次都載入的 inc/helpers.php（外面包 function_exists），
 * 舊的判斷看到這個函式存在就以為 Blocksy 的自訂器程式已經載過、不載 inc/customizer/init.php，manager 只有核心的設定，
 * blocksy-changeset-draft 對所有白名單鍵都回 ys_mcp_blocksy_not_allowed（blocksy-settings-get 照常）。
 * 修正：YSCustomizerContext 改看「sync.php 的函式存在」或「blocksy_sanitize_builder_value 定義在 validator.php」（defined_in()）。
 *
 * 涵蓋（編號＝測項分組）：
 * 1 新方法（只有修正後的程式有）：YSCustomizerContext::defined_in()（純函式：不存在、內建函式、核心函式對與不對的檔名結尾）；
 *   theme_customizer_loaded()（反射）：這個程序還沒載 Blocksy 的自訂器程式時是 false（2.1.61 的 helpers.php 版本不算），manager() 之後是 true；
 *   載過之後再叫 load_theme_customizer() 不會重載。
 * 2 註冊：manager() 之後 Blocksy 的自訂器程式載入（blocksy_customizer_register_options、Blocksy_Group_Title、core 區段），
 *   manager 註冊得到 maxSiteWidth、colorPalette、rootTypography、header_placements、footer_placements（theme_mod）；
 *   customize_register 只跑一次、validator.php／sync.php／init.php／class-ct-group-title.php 各只載一次；同一個程序再拿到同一個 manager。
 * 3 工具（客戶站的症狀）：blocksy-settings-get 對沒存過的白名單鍵附 Blocksy 預設值；blocksy-changeset-draft 對 maxSiteWidth、colorPalette、
 *   rootTypography 各建一份草稿（不回 ys_mcp_blocksy_not_allowed、草稿裡是送的值、站上設定不變），再用 blocksy-changeset-discard 丟棄；
 *   widgets-changeset-draft 在同一個程序（Blocksy 的自訂器程式已載）照樣能建草稿、丟棄。
 * [2]、[3] 跟外掛版本無關：修正前的外掛在舊版 Blocksy 綠、在 2.1.61 紅；[1] 是修正新增的方法，修正前的外掛一律紅。
 *
 * 自建資料一律 ysmcp03- 前綴（代理、草稿裡的文字）；草稿、代理、授權、稽核、核准單只刪本輪建的（讀回確認）。
 * 結束時 theme_mods_<主題>、sidebars_widgets、widget_* 與 Blocksy 的動態樣式檔逐位元組跟測前一樣、本輪的草稿 0 筆。
 * 每項印 PASS／FAIL／SKIP，最後印各組小計；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\Customizer\YSAppearanceState;
use YangSheep\MCP\Tools\Customizer\YSChangesetStore;
use YangSheep\MCP\Tools\Customizer\YSCustomizerContext;

global $wpdb;

$t121_fail   = 0;
$t121_pass   = 0;
$t121_skip   = 0;
$t121_groups = [];
$t121_check  = static function ( string $label, bool $ok, string $extra = '' ) use ( &$t121_fail, &$t121_pass, &$t121_groups ): void {
	$group = preg_match( '/^\[(\w+)\]/u', $label, $m ) ? $m[1] : ( 0 === strpos( $label, '清理' ) ? '清理' : '其他' );
	if ( ! isset( $t121_groups[ $group ] ) ) {
		$t121_groups[ $group ] = [ 0, 0 ];
	}
	if ( $ok ) {
		++$t121_pass;
		++$t121_groups[ $group ][0];
		echo "PASS  {$label}\n";
	} else {
		++$t121_fail;
		++$t121_groups[ $group ][1];
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 1500 ) . ')' : '' ) . "\n";
	}
};
$t121_skipped = static function ( string $label, string $why ) use ( &$t121_skip ): void {
	++$t121_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$t121_try = static function ( string $label, callable $fn ) use ( $t121_check ): void {
	try {
		$r = $fn();
		$t121_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$t121_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$t121_json = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );

$t121_runner = get_current_user_id();
if ( ! user_can( $t121_runner, 'manage_options' ) || ! user_can( $t121_runner, 'edit_theme_options' ) ) {
	echo "FAIL  要用管理員跑（--user）\n";
	exit( 1 );
}

$t121_ctx        = YSCustomizerContext::class;
$t121_is_blocksy = 'blocksy' === get_template();
$t121_validator  = '/inc/customizer/validator.php';
$t121_has_new    = method_exists( $t121_ctx, 'defined_in' );
// 叫 YSCustomizerContext 的私有靜態方法（只在測試裡用反射）。方法不存在時回 null。
$t121_private = static function ( string $method ) use ( $t121_ctx ) {
	if ( ! method_exists( $t121_ctx, $method ) ) {
		return null;
	}
	$ref = new \ReflectionMethod( $t121_ctx, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$ref->setAccessible( true );
	}
	return $ref->invoke( null );
};
// 函式定義在哪個檔（相對主題目錄；不存在回 none）。
$t121_where = static function ( string $fn ): string {
	if ( ! function_exists( $fn ) ) {
		return 'none';
	}
	$file = (string) ( new \ReflectionFunction( $fn ) )->getFileName();
	$file = str_replace( '\\', '/', $file );
	$root = str_replace( '\\', '/', get_template_directory() );
	return 0 === strpos( $file, $root . '/' ) ? substr( $file, strlen( $root ) + 1 ) : basename( $file );
};
// 這個程序載入過幾次結尾是 $suffix 的檔案。
$t121_included = static function ( string $suffix ): int {
	$n = 0;
	foreach ( get_included_files() as $f ) {
		$f = str_replace( '\\', '/', (string) $f );
		if ( substr( $f, -strlen( $suffix ) ) === $suffix ) {
			++$n;
		}
	}
	return $n;
};

// ─── 測前狀態（逐位元組比對用；只讀）───
$t121_option_raw = static function ( string $name ) use ( $wpdb ): ?string {
	$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB
	return null === $raw ? null : (string) $raw;
};
$t121_state = static function () use ( $wpdb, $t121_option_raw ): array {
	$names   = (array) $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'widget\\_%' OR option_name = 'sidebars_widgets'" ); // phpcs:ignore WordPress.DB
	$names[] = 'theme_mods_' . get_stylesheet();
	$names   = array_values( array_unique( array_map( 'strval', $names ) ) );
	sort( $names, SORT_STRING );
	$out = [];
	foreach ( $names as $name ) {
		$out[ $name ] = $t121_option_raw( $name );
	}
	return $out;
};
$t121_css = static function (): array {
	$out = [];
	foreach ( (array) glob( wp_get_upload_dir()['basedir'] . '/blocksy/css/*' ) as $f ) {
		clearstatcache( true, (string) $f );
		$out[ basename( (string) $f ) ] = is_file( (string) $f ) ? hash_file( 'sha256', (string) $f ) : '';
	}
	ksort( $out );
	return $out;
};
$t121_before     = $t121_state();
$t121_css_before = $t121_css();
$t121_cs_start   = (int) $wpdb->get_var( "SELECT COALESCE(MAX(ID),0) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB
$t121_settings   = YSTableMaker::table( 'settings' );
$t121_policy_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t121_settings} WHERE setting_key = %s", 'access_policy' ), ARRAY_A ); // phpcs:ignore WordPress.DB
$t121_agent      = 0;
$t121_uuids      = [];
$t121_tools      = [
	'ys-mcp/blocksy-settings-get',
	'ys-mcp/blocksy-changeset-draft',
	'ys-mcp/blocksy-changeset-get',
	'ys-mcp/blocksy-changeset-discard',
	'ys-mcp/widgets-list',
	'ys-mcp/widgets-changeset-draft',
];

try {
	// ─── 1 新方法：defined_in()（純函式，不需要 Blocksy）───
	if ( ! $t121_has_new ) {
		$t121_check( '[1] YSCustomizerContext::defined_in() 存在', false, '這版外掛還沒有這個方法（修正前）' );
	} else {
		$t121_try( '[1] defined_in：不存在的函式回 false', static fn() => false === YSCustomizerContext::defined_in( 'ysmcp03_121_no_such_function', '/x.php' ) ? true : '回了 true' );
		$t121_try( '[1] defined_in：PHP 內建函式（沒有檔名）回 false', static fn() => false === YSCustomizerContext::defined_in( 'strlen', '/strlen.php' ) && false === YSCustomizerContext::defined_in( 'strlen', '' ) ? true : '回了 true' );
		$t121_try(
			'[1] defined_in：核心函式 wp_parse_args 在 /wp-includes/functions.php（對的結尾 true，別的檔 false，大小寫不同 false）',
			static function () {
				$ok   = YSCustomizerContext::defined_in( 'wp_parse_args', '/wp-includes/functions.php' );
				$bad  = YSCustomizerContext::defined_in( 'wp_parse_args', '/wp-includes/plugin.php' );
				$case = YSCustomizerContext::defined_in( 'wp_parse_args', '/WP-INCLUDES/functions.php' );
				return true === $ok && false === $bad && false === $case ? true : 'ok=' . var_export( $ok, true ) . ' bad=' . var_export( $bad, true ) . ' case=' . var_export( $case, true );
			}
		);
		$t121_try(
			'[1] defined_in：函式名稱大小寫不拘（跟 PHP 一樣）',
			static fn() => true === YSCustomizerContext::defined_in( 'WP_PARSE_ARGS', '/wp-includes/functions.php' ) ? true : '回了 false'
		);
	}
	// 兩個判斷函式都要看「定義在哪個檔」：Blocksy 2.1.61 把 validator.php 的函式搬到每次都載入的 helpers.php，
	// sync.php 的函式以後也可能這樣搬；只看存不存在會再誤判成載過（同一個缺陷）。
	$t121_try(
		'[1] 判斷「載過」的兩個函式都看定義在哪個檔：blocksy_get_frontend_selector_for_prefix→sync.php、blocksy_sanitize_builder_value→validator.php',
		static function () use ( $t121_ctx, $t121_json ) {
			$ref = new \ReflectionClass( $t121_ctx );
			if ( ! $ref->hasConstant( 'LOADED_SENTINELS' ) ) {
				return '沒有 LOADED_SENTINELS（判斷寫死在程式裡，sync.php 的函式只看存不存在）';
			}
			$got  = (array) $ref->getConstant( 'LOADED_SENTINELS' );
			$want = [
				'blocksy_get_frontend_selector_for_prefix' => '/inc/customizer/sync.php',
				'blocksy_sanitize_builder_value'           => '/inc/customizer/validator.php',
			];
			ksort( $got );
			ksort( $want );
			return $got === $want ? true : $t121_json( $got );
		}
	);

	if ( ! $t121_is_blocksy ) {
		$t121_skipped( '[1]～[3] Blocksy 相關測項', '這個站沒有啟用 Blocksy（要在有 Blocksy 的測試站跑）' );
		throw new \RuntimeException( 'no-blocksy' );
	}
	$t121_fresh = ! did_action( 'customize_register' ) && ! function_exists( 'blocksy_customizer_register_options' );
	echo '資訊  Blocksy ' . wp_get_theme( get_template() )->get( 'Version' ) . '；blocksy_sanitize_builder_value 定義在 ' . $t121_where( 'blocksy_sanitize_builder_value' )
		. '；blocksy_get_frontend_selector_for_prefix 定義在 ' . $t121_where( 'blocksy_get_frontend_selector_for_prefix' ) . '；這個程序' . ( $t121_fresh ? '還沒' : '已經' ) . "載入 Blocksy 的自訂器程式\n";

	// ─── 1 theme_customizer_loaded()：測前（Blocksy 的自訂器程式還沒載）───
	if ( ! method_exists( $t121_ctx, 'theme_customizer_loaded' ) ) {
		$t121_check( '[1] YSCustomizerContext::theme_customizer_loaded() 存在', false, '這版外掛還沒有這個方法（修正前）' );
	} elseif ( ! $t121_fresh ) {
		$t121_skipped( '[1] 測前 theme_customizer_loaded() 是 false', '這個程序已經載入過 Blocksy 的自訂器程式' );
	} else {
		$t121_try(
			'[1] 測前 theme_customizer_loaded() 是 false（blocksy_sanitize_builder_value 不存在、或定義在 validator.php 以外的檔都不算載過）',
			static function () use ( $t121_private, $t121_where ) {
				return false === $t121_private( 'theme_customizer_loaded' ) ? true : '回了 true；blocksy_sanitize_builder_value 在 ' . $t121_where( 'blocksy_sanitize_builder_value' );
			}
		);
	}

	// ─── 代理與授權（全部設自動）───
	if ( ! YSAccessPolicy::covers( $t121_runner, 'ys-mcp/blocksy-changeset-draft' ) ) {
		YSAccessPolicy::save( array_merge_recursive( YSAccessPolicy::policy(), [ 'users' => [ $t121_runner => [ 'presets' => [ 'all' ], 'tools' => [] ] ] ] ) );
	}
	$t121_made = YSAgentRepository::create( [ 'name' => 'ysmcp03-121-agent', 'user_id' => $t121_runner ], $t121_runner );
	if ( is_wp_error( $t121_made ) ) {
		throw new \RuntimeException( '建立測試代理失敗：' . $t121_made->get_error_message() );
	}
	$t121_agent = (int) $t121_made[0];
	YSGrantRepository::replace( $t121_agent, array_fill_keys( $t121_tools, 'auto' ) );
	YSRequestContext::set( YSAgentRepository::find( $t121_agent ), '127.0.0.1' );
	$t121_call = static function ( int $rpc, string $tool, array $args ) use ( &$t121_uuids ): array {
		$res  = YSToolCaller::call( $rpc, [ 'name' => 'ys-mcp__' . $tool, 'arguments' => $args ] );
		$text = (string) ( $res['result']['content'][0]['text'] ?? ( $res['error']['message'] ?? '' ) );
		$data = $res['result']['structuredContent'] ?? null;
		if ( is_array( $data ) && isset( $data['changeset_uuid'] ) && is_string( $data['changeset_uuid'] ) ) {
			$t121_uuids[ $data['changeset_uuid'] ] = true;
		}
		return [
			'error' => true === ( $res['result']['isError'] ?? null ) || isset( $res['error'] ),
			'text'  => $text,
			'code'  => is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '',
			'data'  => $data,
		];
	};

	// ─── 3 讀取：revision 與各鍵現在的值（沒存過的附 Blocksy 預設值；這一步就會建 manager）───
	$t121_rev0 = (string) ( $t121_call( 1, 'blocksy-settings-get', [ 'section' => 'colors' ] )['data']['revision'] ?? '' );
	$t121_check( '[3] blocksy-settings-get 附 revision（64 碼）', 1 === preg_match( '/^[a-f0-9]{64}$/', $t121_rev0 ), $t121_rev0 );
	$t121_keys_r = $t121_call( 2, 'blocksy-settings-get', [ 'keys' => [ 'maxSiteWidth', 'colorPalette', 'rootTypography', 'header_placements' ] ] );
	$t121_keys   = is_array( $t121_keys_r['data']['keys'] ?? null ) ? $t121_keys_r['data']['keys'] : [];
	$t121_value  = static function ( string $key ) use ( $t121_keys ) {
		$k = $t121_keys[ $key ] ?? [];
		if ( ! empty( $k['exists'] ) ) {
			return $k['value'] ?? null;
		}
		return $k['default'] ?? null;
	};
	$t121_try(
		'[3] blocksy-settings-get keys：存過的回原值、沒存過的白名單鍵附 Blocksy 註冊的預設值',
		static function () use ( $t121_keys, $t121_keys_r, $t121_json ) {
			if ( $t121_keys_r['error'] || [] === $t121_keys ) {
				return '讀取失敗：' . $t121_keys_r['text'];
			}
			$bad = [];
			foreach ( [ 'maxSiteWidth', 'colorPalette', 'rootTypography', 'header_placements' ] as $key ) {
				$k = $t121_keys[ $key ] ?? null;
				if ( ! is_array( $k ) ) {
					$bad[] = $key . ' 沒回';
				} elseif ( empty( $k['exists'] ) && ! array_key_exists( 'default', $k ) ) {
					$bad[] = $key . ' 沒存過也沒附預設值';
				}
			}
			$exists = [];
			foreach ( $t121_keys as $key => $k ) {
				$exists[] = $key . '=' . ( empty( $k['exists'] ) ? 'default' : 'theme_mod' );
			}
			echo '資訊  ' . implode( '、', $exists ) . "\n";
			return [] === $bad ? true : implode( '；', $bad ) . ' ' . mb_substr( $t121_json( $t121_keys ), 0, 400 );
		}
	);

	// ─── 2 註冊 ───
	$t121_manager = YSCustomizerContext::manager();
	$t121_check( '[2] manager() 建得起來', $t121_manager instanceof \WP_Customize_Manager, is_wp_error( $t121_manager ) ? $t121_manager->get_error_message() : '' );
	if ( ! $t121_manager instanceof \WP_Customize_Manager ) {
		throw new \RuntimeException( 'no-manager' );
	}
	$t121_try(
		'[2] Blocksy 的自訂器程式載入了：blocksy_customizer_register_options、Blocksy_Group_Title、core 區段',
		static function () use ( $t121_manager ) {
			$miss = [];
			if ( ! function_exists( 'blocksy_customizer_register_options' ) ) {
				$miss[] = 'blocksy_customizer_register_options';
			}
			if ( ! class_exists( 'Blocksy_Group_Title', false ) ) {
				$miss[] = 'Blocksy_Group_Title';
			}
			$core = $t121_manager->get_section( 'core' );
			if ( ! $core instanceof \WP_Customize_Section || ! is_a( $core, 'Blocksy_Group_Title' ) ) {
				$miss[] = 'core 區段';
			}
			return [] === $miss ? true : '沒有：' . implode( '、', $miss );
		}
	);
	$t121_try(
		'[2] manager 註冊得到 maxSiteWidth、colorPalette、rootTypography、header_placements、footer_placements（theme_mod）',
		static function () use ( $t121_manager ) {
			$bad = [];
			foreach ( [ 'maxSiteWidth', 'colorPalette', 'rootTypography', 'header_placements', 'footer_placements' ] as $id ) {
				$s = $t121_manager->get_setting( $id );
				if ( ! $s instanceof \WP_Customize_Setting ) {
					$bad[] = $id . ' 沒註冊';
				} elseif ( 'theme_mod' !== $s->type ) {
					$bad[] = $id . ' 是 ' . $s->type;
				}
			}
			return [] === $bad ? true : implode( '、', $bad ) . '（manager 共 ' . count( $t121_manager->settings() ) . ' 個設定）';
		}
	);
	$t121_try(
		'[2] customize_register 只跑一次；validator.php、sync.php、init.php、class-ct-group-title.php 各只載一次；再叫 manager() 拿到同一個',
		static function () use ( $t121_manager, $t121_included ) {
			$counts = [
				'customize_register'      => did_action( 'customize_register' ),
				'validator.php'           => $t121_included( '/inc/customizer/validator.php' ),
				'sync.php'                => $t121_included( '/inc/customizer/sync.php' ),
				'init.php'                => $t121_included( '/inc/customizer/init.php' ),
				'class-ct-group-title.php' => $t121_included( '/inc/classes/class-ct-group-title.php' ),
			];
			$same = YSCustomizerContext::manager() === $t121_manager;
			return [ 1 ] === array_values( array_unique( $counts ) ) && $same ? true : wp_json_encode( $counts ) . ' same=' . var_export( $same, true );
		}
	);

	// ─── 1 theme_customizer_loaded()：manager() 之後；再叫 load_theme_customizer() 不重載 ───
	if ( method_exists( $t121_ctx, 'theme_customizer_loaded' ) ) {
		$t121_try(
			'[1] manager() 之後 theme_customizer_loaded() 是 true；sync.php 的函式由 defined_in 認得出來',
			static function () use ( $t121_private, $t121_has_new ) {
				$loaded = $t121_private( 'theme_customizer_loaded' );
				$sync   = $t121_has_new && YSCustomizerContext::defined_in( 'blocksy_get_frontend_selector_for_prefix', '/inc/customizer/sync.php' );
				return true === $loaded && $sync ? true : 'loaded=' . var_export( $loaded, true ) . ' sync=' . var_export( $sync, true );
			}
		);
		$t121_try(
			'[1] 載過之後再叫 load_theme_customizer() 不會重載（validator.php、sync.php 仍各一次）',
			static function () use ( $t121_private, $t121_included ) {
				$t121_private( 'load_theme_customizer' );
				$v = $t121_included( '/inc/customizer/validator.php' );
				$s = $t121_included( '/inc/customizer/sync.php' );
				return 1 === $v && 1 === $s ? true : "validator={$v} sync={$s}";
			}
		);
	}

	// ─── 3 草稿：三個白名單鍵各建一份、讀回內容、站上設定不變、丟棄 ───
	$t121_cp = $t121_value( 'colorPalette' );
	if ( is_array( $t121_cp ) ) {
		$t121_slot = isset( $t121_cp['color2']['color'] ) ? 'color2' : '';
		foreach ( $t121_cp as $t121_k => $t121_v ) {
			if ( '' === $t121_slot && is_array( $t121_v ) && isset( $t121_v['color'] ) ) {
				$t121_slot = (string) $t121_k;
			}
		}
		if ( '' !== $t121_slot ) {
			$t121_cp[ $t121_slot ]['color'] = '#123456' === strtolower( (string) $t121_cp[ $t121_slot ]['color'] ) ? '#123457' : '#123456';
		}
	}
	$t121_typo = $t121_value( 'rootTypography' );
	if ( is_array( $t121_typo ) ) {
		$t121_typo['letter-spacing'] = '0.01em' === ( $t121_typo['letter-spacing'] ?? '' ) ? '0.02em' : '0.01em';
	}
	$t121_width = $t121_value( 'maxSiteWidth' );
	$t121_width = is_numeric( $t121_width ) ? (int) $t121_width + 10 : 1300;
	if ( $t121_width > 1900 ) {
		$t121_width -= 20;
	}
	$t121_cases = [
		'maxSiteWidth'   => $t121_width,
		'colorPalette'   => is_array( $t121_cp ) ? $t121_cp : [ 'color2' => [ 'color' => '#123456' ] ],
		'rootTypography' => is_array( $t121_typo ) ? $t121_typo : [ 'family' => 'System Default', 'variation' => 'n4', 'size' => '16px', 'line-height' => '1.65', 'letter-spacing' => '0.01em', 'text-transform' => 'none', 'text-decoration' => 'none' ],
	];
	$t121_rpc = 10;
	foreach ( $t121_cases as $t121_id => $t121_new ) {
		$t121_try(
			'[3] blocksy-changeset-draft：' . $t121_id . ' 建得出草稿（不回 ys_mcp_blocksy_not_allowed），草稿裡是送的值，站上設定不變；丟棄後是 trash',
			static function () use ( $t121_call, $t121_id, $t121_new, $t121_rev0, &$t121_rpc, $t121_json ) {
				++$t121_rpc;
				$r = $t121_call( $t121_rpc, 'blocksy-changeset-draft', [ 'based_on_revision' => $t121_rev0, 'settings' => [ $t121_id => $t121_new ] ] );
				if ( $r['error'] ) {
					return '沒建草稿：' . $r['code'] . ' ' . $r['text'];
				}
				$uuid = (string) ( $r['data']['changeset_uuid'] ?? '' );
				if ( '' === $uuid ) {
					return '沒回 changeset_uuid：' . mb_substr( $t121_json( $r['data'] ), 0, 300 );
				}
				$found = YSChangesetStore::find( $uuid );
				if ( is_wp_error( $found ) ) {
					return '讀不到草稿：' . $found->get_error_message();
				}
				$entry = $found['data'][ YSChangesetStore::theme_key( $t121_id ) ] ?? null;
				if ( ! is_array( $entry ) || wp_json_encode( $entry['value'] ?? null ) !== wp_json_encode( $t121_new ) || 'draft' !== $found['post']->post_status ) {
					return '草稿內容不對：' . mb_substr( $t121_json( [ $found['post']->post_status, $entry ] ), 0, 400 );
				}
				if ( ! hash_equals( $t121_rev0, YSAppearanceState::theme_revision() ) ) {
					return '建草稿就改到站上的主題設定';
				}
				++$t121_rpc;
				$d = $t121_call( $t121_rpc, 'blocksy-changeset-discard', [ 'changeset_uuid' => $uuid, 'changeset_revision' => (string) ( $r['data']['changeset_revision'] ?? '' ) ] );
				if ( $d['error'] || true !== ( $d['data']['discarded'] ?? null ) ) {
					return '丟棄失敗：' . $d['text'];
				}
				clean_post_cache( (int) $found['post']->ID );
				$post = get_post( (int) $found['post']->ID );
				return ( ! $post instanceof \WP_Post || 'trash' === $post->post_status ) ? true : '丟棄後狀態 ' . $post->post_status;
			}
		);
	}

	// ─── 3 小工具：同一個程序（Blocksy 的自訂器程式已載）照樣能建草稿、丟棄 ───
	$t121_try(
		'[3] widgets-changeset-draft：同一個程序照樣能建草稿（sidebar-1 加一個段落區塊），站上小工具不變；丟棄後是 trash',
		static function () use ( $t121_call, $t121_json ) {
			$wrev = (string) ( $t121_call( 30, 'widgets-list', [] )['data']['revision'] ?? '' );
			if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $wrev ) ) {
				return 'widgets-list 沒回 revision';
			}
			$r = $t121_call( 31, 'widgets-changeset-draft', [ 'based_on_revision' => $wrev, 'ops' => [ [ 'op' => 'add', 'sidebar' => 'sidebar-1', 'content' => '<!-- wp:paragraph --><p>ysmcp03-121 小工具</p><!-- /wp:paragraph -->', 'position' => 0 ] ] ] );
			if ( $r['error'] ) {
				return '沒建草稿：' . $r['code'] . ' ' . $r['text'];
			}
			$uuid  = (string) ( $r['data']['changeset_uuid'] ?? '' );
			$found = YSChangesetStore::find( $uuid );
			if ( is_wp_error( $found ) || YSChangesetStore::KIND_WIDGETS !== ( $found['meta']['kind'] ?? '' ) || false === strpos( (string) $found['post']->post_content, 'ysmcp03-121' ) ) {
				return '草稿不對：' . mb_substr( $t121_json( is_wp_error( $found ) ? $found->get_error_message() : $found['meta'] ), 0, 300 );
			}
			if ( ! hash_equals( $wrev, YSAppearanceState::widgets_revision() ) ) {
				return '建草稿就改到站上的小工具';
			}
			$d = $t121_call( 32, 'blocksy-changeset-discard', [ 'changeset_uuid' => $uuid, 'changeset_revision' => (string) ( $r['data']['changeset_revision'] ?? '' ) ] );
			if ( $d['error'] || true !== ( $d['data']['discarded'] ?? null ) ) {
				return '丟棄失敗：' . $d['text'];
			}
			clean_post_cache( (int) $found['post']->ID );
			$post = get_post( (int) $found['post']->ID );
			return ( ! $post instanceof \WP_Post || 'trash' === $post->post_status ) ? true : '丟棄後狀態 ' . $post->post_status;
		}
	);
} catch ( \Throwable $e ) {
	if ( ! in_array( $e->getMessage(), [ 'no-blocksy', 'no-manager' ], true ) ) {
		$t121_check( '執行中斷（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
} finally {
	// ─── 清理（只刪本輪自建、讀回確認）───
	YSRequestContext::clear();
	wp_set_current_user( $t121_runner );
	// 本輪的草稿：ID 大於測前、post_name 在本輪清單、有本外掛的標記且建立者是本輪的代理。
	$t121_cs_ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'customize_changeset' AND ID > %d", $t121_cs_start ) ); // phpcs:ignore WordPress.DB
	foreach ( array_map( 'intval', $t121_cs_ids ) as $t121_id ) {
		$t121_meta = get_post_meta( $t121_id, YSChangesetStore::META, true );
		$t121_p    = get_post( $t121_id );
		if ( $t121_p instanceof \WP_Post && is_array( $t121_meta ) && $t121_agent > 0 && (int) ( $t121_meta['agent_id'] ?? 0 ) === $t121_agent && isset( $t121_uuids[ (string) preg_replace( '/__trashed$/', '', $t121_p->post_name ) ] ) ) {
			wp_delete_post( $t121_id, true );
		}
	}
	if ( $t121_agent > 0 ) {
		$t121_row = YSAgentRepository::find( $t121_agent );
		if ( is_array( $t121_row ) && 'ysmcp03-121-agent' === $t121_row['name'] ) {
			YSAgentRepository::revoke( $t121_agent );
			YSAgentRepository::delete( $t121_agent );
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $t121_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $t121_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		}
	}
	// 存取政策：照原始列還原。
	$t121_now_policy = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t121_settings} WHERE setting_key = %s", 'access_policy' ), ARRAY_A ); // phpcs:ignore WordPress.DB
	if ( wp_json_encode( $t121_now_policy ) !== wp_json_encode( $t121_policy_row ) ) {
		if ( is_array( $t121_policy_row ) ) {
			$wpdb->replace( $t121_settings, $t121_policy_row ); // phpcs:ignore WordPress.DB
		} else {
			$wpdb->delete( $t121_settings, [ 'setting_key' => 'access_policy' ] ); // phpcs:ignore WordPress.DB
		}
		YSAccessPolicy::flush();
	}
	$t121_policy_back = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t121_settings} WHERE setting_key = %s", 'access_policy' ), ARRAY_A ); // phpcs:ignore WordPress.DB
	$t121_left_cs     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'customize_changeset' AND ID > %d", $t121_cs_start ) ); // phpcs:ignore WordPress.DB
	$t121_left_agent  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'agents' ) . ' WHERE name = %s', 'ysmcp03-121-agent' ) ); // phpcs:ignore WordPress.DB
	$t121_left_audit  = $t121_agent > 0 ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d', $t121_agent ) ) : 0; // phpcs:ignore WordPress.DB
	$t121_left_grant  = $t121_agent > 0 ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'grants' ) . ' WHERE agent_id = %d', $t121_agent ) ) : 0; // phpcs:ignore WordPress.DB
	$t121_check(
		'清理：本輪的草稿 0 筆、測試代理與它的授權、稽核都刪了、存取政策照原始列',
		0 === $t121_left_cs && 0 === $t121_left_agent && 0 === $t121_left_audit && 0 === $t121_left_grant && wp_json_encode( $t121_policy_back ) === wp_json_encode( $t121_policy_row ),
		"changesets={$t121_left_cs} agents={$t121_left_agent} audit={$t121_left_audit} grants={$t121_left_grant}"
	);
	wp_cache_flush();
	$t121_after = $t121_state();
	$t121_diff  = [];
	foreach ( array_unique( array_merge( array_keys( $t121_before ), array_keys( $t121_after ) ) ) as $t121_n ) {
		if ( ( $t121_before[ $t121_n ] ?? null ) !== ( $t121_after[ $t121_n ] ?? null ) ) {
			$t121_diff[] = $t121_n;
		}
	}
	$t121_check( '清理：theme_mods、sidebars_widgets、widget_* 逐位元組跟測前一樣', [] === $t121_diff, implode( '、', $t121_diff ) );
	$t121_css_after = $t121_css();
	$t121_check( '清理：Blocksy 的動態樣式檔跟測前一樣（雜湊）', $t121_css_after === $t121_css_before, $t121_json( [ $t121_css_before, $t121_css_after ] ) );
}

ksort( $t121_groups );
foreach ( $t121_groups as $t121_g => [ $t121_p, $t121_f ] ) {
	echo "小計  [{$t121_g}] PASS {$t121_p}、FAIL {$t121_f}\n";
}
echo "\n合計：PASS {$t121_pass}、FAIL {$t121_fail}、SKIP {$t121_skip}\n";
if ( $t121_fail > 0 ) {
	exit( 1 );
}
