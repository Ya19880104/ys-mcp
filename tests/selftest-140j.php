<?php
/**
 * YS MCP 1.4.0 自我測試：JetEngine 工具包（jetengine）與 meta box 欄位提供者。
 *
 * 用法（測試站，JetEngine 啟用、CCT 模組開著）：
 * wp eval-file selftest-140j.php --user=<管理員>
 *
 * 涵蓋（編號＝測項分組）：
 * 1 註冊：12 個工具、風險、能力、核准宣告、validate／preview／risk_when、子分類、指引、欄位提供者；CCT 模組關著時 CCT 工具不出現。
 * 2 meta box 欄位提供者（文章）：每種欄位類型的定義與型別；寫入格式跟 JetEngine 後台儲存（Cherry_X_Post_Meta::save_meta_option）逐欄比對；
 *   讀回格式、讀到的值原樣送回存的值不變、清空、驗證拒絕、唯讀欄位、個資與秘密、顯示條件（指定文章、角色、文章有分類詞）、
 *   跟 meta 提供者去重、寫入失敗退回。
 * 3 分類項目與使用者的 meta box：跟 Cherry_X_Term_Meta::save_meta、使用者 meta box 的 sanitize_meta 比對；角色條件、個資、秘密。
 * 4 CCT（暫時內容類型＋暫時資料表）：新增、修改、JetEngine 的 hook、樂觀鎖、驗證、預覽、讀回不一致還原、刪除、各欄位類型存法、
 *   不安全 HTML、個資與秘密、存時間戳的時間欄位、整列雜湊鎖、風險升級。
 * 5 選項頁（記憶體註冊的暫時頁）：default／separate 儲存、repeater item-N、樂觀鎖、驗證、預覽、讀回不一致還原、option 保護、媒體與文章權限。
 * 6 關聯（jet_post_types 暫時關聯，用自己的連結表）：列表、讀子／父、加刪連結、一對多取代、樂觀鎖、權限、寫入失敗退回、風險升級。
 * 7 Query Builder、Listing 清單。
 * 8 權限：低權限帳號被拒；JetEngine 的 CCT 能力 filter 放行。
 * 9 端到端（YSToolCaller）：核准單、只能用一次、驗證失敗不開單、授權自動時的破壞性升級、核准後資料被改過。
 *
 * 對外 HTTP 一律擋（pre_http_request）。自建資料一律 ysmcp03-140j 開頭（meta 鍵 ysmcp03j_、option 含 ysmcp03_140j）；
 * jet_engine_meta_boxes 還原成原本的值並讀回；jet_post_types 的暫時關聯、連結表、CCT 資料表刪掉並讀回。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Fields\YSFieldRegistry;
use YangSheep\MCP\Guides\YSGuideRepository;
use YangSheep\MCP\Security\YSCanonicalJson;
use YangSheep\MCP\Security\YSReadOnlyGuard;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\JetEngine\YSJetEnv;
use YangSheep\MCP\Tools\JetEngine\YSJetFields;
use YangSheep\MCP\Tools\JetEngine\YSJetMetaProvider;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPackRegistry;

$t_pass = 0;
$t_fail = 0;
$t_skip = 0;
$t_ok   = static function ( string $label, bool $ok, string $why = '' ) use ( &$t_pass, &$t_fail ): void {
	$ok ? ++$t_pass : ++$t_fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || '' === $why ? '' : ' — ' . $why ) . PHP_EOL;
};
$t_skipf = static function ( string $label, string $why ) use ( &$t_skip ): void {
	++$t_skip;
	echo 'SKIP ' . $label . ' — ' . $why . PHP_EOL;
};
$t_msg     = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() . '：' . $r->get_error_message() : mb_substr( (string) wp_json_encode( $r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), 0, 700 );
$t_err_has = static fn( $r, string $code, string $needle = '' ): bool => is_wp_error( $r ) && $code === $r->get_error_code() && ( '' === $needle || false !== mb_strpos( $r->get_error_message(), $needle ) );
$t_json    = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

if ( get_current_user_id() <= 0 || ! current_user_can( 'manage_options' ) ) {
	echo "FAIL 要帶 --user=<管理員>\n";
	exit( 1 );
}
if ( ! function_exists( 'jet_engine' ) || ! class_exists( '\Jet_Engine\Modules\Custom_Content_Types\Module' ) ) {
	echo "FAIL 要先啟用 JetEngine（CCT 模組開著）\n";
	exit( 1 );
}
if ( ! function_exists( 'wp_get_ability' ) || ! class_exists( YSFieldRegistry::class ) ) {
	echo "FAIL 這個 WordPress 沒有 Abilities API，或 YS MCP 沒有欄位層\n";
	exit( 1 );
}

global $wpdb;
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

$P       = 'ysmcp03-140j';
$R       = strtolower( wp_generate_password( 5, false, false ) );
$T       = $P . '-' . $R;
$K       = 'ysmcp03j_';
$OPT_TAG = 'ysmcp03_140j';
$t_admin = get_current_user_id();
$NS      = 'ys-mcp/jetengine-';
$A       = [];
foreach ( [ 'cct-list', 'cct-items-list', 'cct-item-save', 'cct-item-delete', 'options-pages-list', 'options-get', 'options-update', 'relations-list', 'relation-get', 'relation-update', 'queries-list', 'listings-list' ] as $t_short ) {
	$A[ $t_short ] = $NS . $t_short;
}

$t_ab   = static fn( string $n ) => wp_get_ability( $n );
$t_meta = static function ( string $n, string $k ) use ( $t_ab ) {
	$a = $t_ab( $n );
	return $a ? ( $a->get_meta()[ $k ] ?? null ) : null;
};
$t_run  = static function ( string $n, array $in ) use ( $t_ab ) {
	$a = $t_ab( $n );
	return $a ? $a->execute( $in ) : new \WP_Error( 'ysmcp03_missing', '沒註冊 ' . $n );
};
$t_val  = static function ( string $n, array $in ) use ( $t_meta ) {
	$cb = $t_meta( $n, 'ys_validate' );
	return is_callable( $cb ) ? $cb( $in ) : new \WP_Error( 'ysmcp03_no_validate', '沒有 ys_validate' );
};
$t_pre  = static function ( string $n, array $in ) use ( $t_meta ) {
	$cb = $t_meta( $n, 'ys_preview' );
	return is_callable( $cb ) ? $cb( $in ) : new \WP_Error( 'ysmcp03_no_preview', '沒有 ys_preview' );
};
$t_rw   = static function ( string $n, array $in ) use ( $t_meta ) {
	$cb = $t_meta( $n, 'ys_risk_when' );
	return is_callable( $cb ) ? $cb( $in ) : 'ysmcp03_no_risk_when';
};
$t_perm = static function ( string $n, array $in ) use ( $t_ab ) {
	$a = $t_ab( $n );
	return $a ? $a->check_permissions( $in ) : new \WP_Error( 'ysmcp03_missing', '沒註冊 ' . $n );
};
// 欄位層 prepare() 的錯誤列裡有沒有這個名稱＋錯誤碼。
$t_ferr = static function ( array $prep, string $name, string $code, string $needle = '' ): bool {
	foreach ( (array) ( $prep['errors'] ?? [] ) as $e ) {
		if ( $name === ( $e['name'] ?? null ) && $code === ( $e['code'] ?? null ) && ( '' === $needle || false !== mb_strpos( (string) ( $e['message'] ?? '' ), $needle ) ) ) {
			return true;
		}
	}
	return false;
};
$t_fmsg = static fn( array $prep ): string => mb_substr( (string) wp_json_encode( $prep['errors'] ?? [], JSON_UNESCAPED_UNICODE ), 0, 700 );
// 兩個物件同一批 meta 鍵存的值逐欄比（嚴格：序列化後一樣）。
$t_cmp_meta = static function ( string $type, int $a, int $b, array $keys ) use ( $t_json ): array {
	$bad = [];
	foreach ( $keys as $k ) {
		$va = get_metadata( $type, $a, $k, true );
		$vb = get_metadata( $type, $b, $k, true );
		if ( maybe_serialize( $va ) !== maybe_serialize( $vb ) ) {
			$bad[] = $k . ' 提供者=' . $t_json( $va ) . ' JetEngine=' . $t_json( $vb );
		}
	}
	return $bad;
};

$t_filters = [];
$t_add     = static function ( string $hook, callable $fn, int $prio = 10, int $args = 1 ) use ( &$t_filters ): void {
	add_filter( $hook, $fn, $prio, $args );
	$t_filters[] = [ $hook, $fn, $prio ];
};
$t_remove  = static function ( string $hook, callable $fn, int $prio = 10 ) use ( &$t_filters ): void {
	remove_filter( $hook, $fn, $prio );
	foreach ( $t_filters as $i => $f ) {
		if ( $f[0] === $hook && $f[1] === $fn ) {
			unset( $t_filters[ $i ] );
		}
	}
};

// 對外 HTTP 一律擋（本站放行）。
$t_add(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		$mine = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		return '' !== $host && $host === $mine ? $pre : new \WP_Error( 'ysmcp03_blocked', '測具擋掉對外連線：' . $host );
	},
	PHP_INT_MAX,
	3
);

$t_mgr      = \Jet_Engine\Modules\Custom_Content_Types\Module::instance()->manager;
$t_ops      = jet_engine()->options_pages;
$t_pt_table = class_exists( '\Jet_Engine_DB' ) ? (string) \Jet_Engine_DB::tables( 'post_types', 'name' ) : $wpdb->prefix . 'jet_post_types';
$t_mb_opt   = is_object( jet_engine()->meta_boxes->data ?? null ) && is_string( jet_engine()->meta_boxes->data->option_name ?? null ) ? jet_engine()->meta_boxes->data->option_name : 'jet_engine_meta_boxes';
$t_none     = '__ysmcp03_none__';

/**
 * 前一次沒清乾淨的自建資料（只動 ysmcp03-140j 開頭的）：文章與附件、分類項目、帳號、暫時關聯與連結表、CCT 資料表、option。
 * 回傳每一類找到幾筆（結尾讀回時要全是 0）。
 */
$t_sweep = static function ( bool $delete ) use ( $wpdb, $P, $OPT_TAG, $t_pt_table ): array {
	$out = [];
	$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s", $wpdb->esc_like( $P ) . '%' ) ) ); // phpcs:ignore WordPress.DB
	$out['posts'] = count( $ids );
	if ( $delete ) {
		foreach ( $ids as $id ) {
			$p = get_post( $id );
			if ( $p && 'attachment' === $p->post_type ) {
				wp_delete_attachment( $id, true );
			} elseif ( $p ) {
				wp_delete_post( $id, true );
			}
		}
	}
	$terms = (array) $wpdb->get_results( $wpdb->prepare( "SELECT t.term_id, tt.taxonomy FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE t.name LIKE %s", $wpdb->esc_like( $P ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB
	$out['terms'] = count( $terms );
	if ( $delete ) {
		foreach ( $terms as $row ) {
			wp_delete_term( (int) $row['term_id'], (string) $row['taxonomy'] );
		}
	}
	$users = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( $P ) . '%' ) ) ); // phpcs:ignore WordPress.DB
	$out['users'] = count( $users );
	if ( $delete ) {
		foreach ( $users as $uid ) {
			wp_delete_user( $uid );
		}
	}
	$rels = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t_pt_table} WHERE status = 'relation' AND args LIKE %s", '%' . $wpdb->esc_like( $P ) . '%' ) ) ); // phpcs:ignore WordPress.DB
	$out['relations'] = count( $rels );
	$tables = [];
	foreach ( $rels as $rid ) {
		$tables[] = $wpdb->prefix . 'jet_rel_' . $rid;
		$tables[] = $wpdb->prefix . 'jet_rel_' . $rid . '_meta';
	}
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'jet_cct_' . $OPT_TAG ) . '%' ) ) as $tbl ) { // phpcs:ignore WordPress.DB
		$tables[] = (string) $tbl;
	}
	$found = 0;
	foreach ( array_unique( $tables ) as $tbl ) {
		if ( $tbl === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $tbl ) ) ) ) { // phpcs:ignore WordPress.DB
			++$found;
			if ( $delete ) {
				$wpdb->query( "DROP TABLE IF EXISTS `{$tbl}`" ); // phpcs:ignore WordPress.DB
			}
		}
	}
	$out['tables'] = $found;
	if ( $delete ) {
		foreach ( $rels as $rid ) {
			$wpdb->delete( $t_pt_table, [ 'id' => $rid ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		}
	}
	$opts = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", '%' . $wpdb->esc_like( $OPT_TAG ) . '%', $wpdb->esc_like( $P ) . '%' ) ); // phpcs:ignore WordPress.DB
	$out['options'] = count( $opts );
	if ( $delete ) {
		foreach ( $opts as $name ) {
			delete_option( (string) $name );
		}
	}
	return $out;
};
$t_sweep( true );

// jet_engine_meta_boxes 的原值（拿掉前一次沒清掉的 ysmcp03-140j meta box）。
$t_mb_raw = get_option( $t_mb_opt, $t_none );
if ( is_array( $t_mb_raw ) ) {
	foreach ( array_keys( $t_mb_raw ) as $t_k ) {
		if ( 0 === strpos( (string) $t_k, $P ) ) {
			unset( $t_mb_raw[ $t_k ] );
		}
	}
}

$t_atts     = [];
$t_users    = [];
$t_agent    = 0;
$t_updraft  = null;
$t_mods_rp  = null;
$t_mods_av  = null;
$t_tc       = null;
$t_tc_table = '';
$t_rel_id   = 0;
$t_reg_meta = false;
$t_pages    = [];

$t_png = static function ( string $name, int $w, int $h, array $rgb ) use ( &$t_atts ): int {
	$up   = wp_upload_dir();
	$file = trailingslashit( $up['path'] ) . $name . '.png';
	if ( function_exists( 'imagecreatetruecolor' ) ) {
		$im = imagecreatetruecolor( $w, $h );
		imagefill( $im, 0, 0, imagecolorallocate( $im, $rgb[0], $rgb[1], $rgb[2] ) );
		imagepng( $im, $file );
	} else {
		file_put_contents( $file, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' ) ); // phpcs:ignore
	}
	$id = wp_insert_attachment(
		[
			'post_title'     => $name,
			'post_mime_type' => 'image/png',
			'post_status'    => 'inherit',
			'guid'           => trailingslashit( $up['url'] ) . $name . '.png',
		],
		$file
	);
	if ( ! $id || is_wp_error( $id ) ) {
		throw new \RuntimeException( '建立測試圖片失敗' );
	}
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
	$t_atts[] = (int) $id;
	return (int) $id;
};
$t_user_make = static function ( string $suffix, string $role ) use ( $T, &$t_users ): int {
	$id = wp_insert_user(
		[
			'user_login'   => $T . '-' . $suffix,
			'user_pass'    => wp_generate_password( 24 ),
			'user_email'   => $T . '-' . $suffix . '@example.invalid',
			'display_name' => $T . '-' . $suffix,
			'role'         => $role,
		]
	);
	if ( is_wp_error( $id ) || (int) $id <= 0 ) {
		throw new \RuntimeException( '建立測試帳號失敗：' . $suffix );
	}
	$t_users[] = (int) $id;
	return (int) $id;
};

// JetEngine 自己的欄位定義（儲存規則）：Jet_Engine_CPT_Meta::prepare_meta_fields()。
$t_cherry = static function ( array $raw ): array {
	if ( ! class_exists( '\Jet_Engine_CPT_Meta' ) ) {
		require_once jet_engine()->meta_boxes->component_path( 'post.php' );
	}
	$i   = new \Jet_Engine_CPT_Meta();
	$out = $i->prepare_meta_fields( $raw );
	remove_action( 'admin_enqueue_scripts', [ $i, 'enqueue_date_assets' ] );
	return is_array( $out ) ? $out : [];
};
// 後台文章儲存（對照組）：Cherry_X_Post_Meta::save_meta_option()，$_POST 跟後台一樣是加了反斜線的。
$t_cx_post = static function ( int $id, array $cherry, array $form ): void {
	if ( ! class_exists( '\Cherry_X_Post_Meta' ) ) {
		throw new \RuntimeException( 'Cherry_X_Post_Meta 沒載入' );
	}
	$cx       = new \Cherry_X_Post_Meta( [] );
	$cx->args = [
		'id'     => 'ysmcp03-oracle',
		'page'   => [ 'post' ],
		'single' => false,
		'fields' => array_intersect_key( $cherry, $form ),
	];
	$keep  = $_POST; // phpcs:ignore WordPress.Security.NonceVerification
	$_POST = wp_slash( $form );
	try {
		$cx->save_meta_option( $id );
	} finally {
		$_POST = $keep;
	}
};
// 後台分類項目儲存（對照組）：Cherry_X_Term_Meta::save_meta()。
$t_cx_term = static function ( int $term_id, array $cherry, array $form ): void {
	if ( ! class_exists( '\Cherry_X_Term_Meta' ) ) {
		throw new \RuntimeException( 'Cherry_X_Term_Meta 沒載入' );
	}
	$cx                 = new \Cherry_X_Term_Meta( [] );
	$cx->args['fields'] = array_intersect_key( $cherry, $form );
	$keep               = $_POST; // phpcs:ignore WordPress.Security.NonceVerification
	$_POST              = wp_slash( $form );
	try {
		$cx->save_meta( $term_id );
	} finally {
		$_POST = $keep;
	}
};
// 後台使用者儲存（對照組）：照 Jet_Engine_CPT_User_Meta::update_meta() 的流程，用它自己的 sanitize_meta()。
$t_cx_user = static function ( int $uid, array $raw_fields, array $form ): void {
	if ( ! class_exists( '\Jet_Engine_CPT_Meta' ) ) {
		require_once jet_engine()->meta_boxes->component_path( 'post.php' );
	}
	if ( ! class_exists( '\Jet_Engine_CPT_User_Meta' ) ) {
		require_once jet_engine()->meta_boxes->component_path( 'user.php' );
	}
	$um     = new \Jet_Engine_CPT_User_Meta( [ 'object_type' => 'user' ], $raw_fields ); // 非後台：建構子不掛 hook。
	$cherry = $um->prepare_meta_fields( $raw_fields );
	remove_action( 'admin_enqueue_scripts', [ $um, 'enqueue_date_assets' ] );
	foreach ( $form as $key => $value ) {
		if ( '' === $value ) {
			update_user_meta( $uid, $key, false );
			continue;
		}
		update_user_meta( $uid, $key, $um->sanitize_meta( $cherry[ $key ], wp_unslash( wp_slash( $value ) ) ) );
	}
};

$t_opts = static function ( array $map ): array {
	$out = [];
	foreach ( $map as $k => $v ) {
		$out[] = [
			'key'   => (string) $k,
			'value' => (string) $v,
		];
	}
	return $out;
};
$t_f = static function ( string $name, string $type, array $extra = [] ) use ( $K ): array {
	return array_merge(
		[
			'title'       => $name,
			'name'        => $K . $name,
			'object_type' => 'field',
			'type'        => $type,
		],
		$extra
	);
};
$t_by_name = static function ( array $schema ): array {
	$o = [];
	foreach ( $schema as $def ) {
		$o[ (string) $def['name'] ] = $def;
	}
	return $o;
};

try {
	$t_att1 = $t_png( $T . '-a', 320, 240, [ 200, 30, 30 ] );
	$t_att2 = $t_png( $T . '-b', 320, 240, [ 30, 30, 200 ] );
	$up     = wp_upload_dir();
	$t_txtf = trailingslashit( $up['path'] ) . $T . '-doc.txt';
	file_put_contents( $t_txtf, 'ysmcp03' ); // phpcs:ignore
	$t_txt    = (int) wp_insert_attachment(
		[
			'post_title'     => $T . '-doc',
			'post_mime_type' => 'text/plain',
			'post_status'    => 'inherit',
		],
		$t_txtf
	);
	$t_atts[] = $t_txt;
	$t_url1   = (string) wp_get_attachment_url( $t_att1 );
	$t_url2   = (string) wp_get_attachment_url( $t_att2 );
	$t_thumb1 = (string) ( wp_get_attachment_image_src( $t_att1, 'thumbnail' )[0] ?? $t_url1 );

	/* ───── 1 註冊 ───── */
	// 沒跑 packs() 前 providers() 就有 jetengine：把工具包快取（只在這個程序裡）清成 null 再讀，讀完 packs 仍是 null 就證明沒經過工具包。
	$t_rp_packs = new \ReflectionProperty( YSPackRegistry::class, 'packs' );
	$t_rp_saved = $t_rp_packs->getValue();
	$t_rp_packs->setValue( null, null );
	try {
		$t_prov_np = YSFieldRegistry::providers();
		$t_np_left = $t_rp_packs->getValue();
	} finally {
		$t_rp_packs->setValue( null, $t_rp_saved );
	}
	$t_ok( '[1] 沒跑 YSPackRegistry::packs() 前 YSFieldRegistry::providers() 就有 jetengine（主檔 plugins_loaded 掛的，priority 5）', isset( $t_prov_np['jetengine'] ) && $t_prov_np['jetengine'] instanceof YSJetMetaProvider && null === $t_np_left && 5 === has_filter( 'ys_mcp_field_providers', [ \YangSheep\MCP\Tools\JetEngine\YSJetEnginePack::class, 'field_providers' ] ), implode( ',', array_keys( $t_prov_np ) ) . ' packs=' . ( null === $t_np_left ? 'null' : 'built' ) );
	$t_prov_before = isset( YSFieldRegistry::providers()['jetengine'] );
	$t_packs       = YSPackRegistry::packs();
	$exp           = [
		'cct-list'           => [ 'read', 'read', false, false, 'ys-mcp-jetengine-cct' ],
		'cct-items-list'     => [ 'read', 'read', false, false, 'ys-mcp-jetengine-cct' ],
		'cct-item-save'      => [ 'write', 'read', false, true, 'ys-mcp-jetengine-cct' ],
		'cct-item-delete'    => [ 'destructive', 'read', true, false, 'ys-mcp-jetengine-cct' ],
		'options-pages-list' => [ 'read', 'read', false, false, 'ys-mcp-jetengine-options' ],
		'options-get'        => [ 'read', 'read', false, false, 'ys-mcp-jetengine-options' ],
		'options-update'     => [ 'write', 'read', false, true, 'ys-mcp-jetengine-options' ],
		'relations-list'     => [ 'read', 'edit_posts', false, false, 'ys-mcp-jetengine-relations' ],
		'relation-get'       => [ 'read', 'edit_posts', false, false, 'ys-mcp-jetengine-relations' ],
		'relation-update'    => [ 'write', 'edit_posts', false, true, 'ys-mcp-jetengine-relations' ],
		'queries-list'       => [ 'read', 'manage_options', false, false, 'ys-mcp-jetengine' ],
		'listings-list'      => [ 'read', 'edit_posts', false, false, 'ys-mcp-jetengine' ],
	];
	foreach ( $exp as $short => [ $risk, $cap, $always, $def_appr, $cat ] ) {
		$a  = $t_ab( $A[ $short ] );
		$ok = $a instanceof \WP_Ability
			&& $risk === $t_meta( $A[ $short ], 'ys_risk' )
			&& $cap === $t_meta( $A[ $short ], 'ys_capability' )
			&& $always === $t_meta( $A[ $short ], 'ys_always_approval' )
			&& $def_appr === $t_meta( $A[ $short ], 'ys_default_approval' )
			&& 'jetengine' === $t_meta( $A[ $short ], 'ys_pack' )
			&& $cat === $a->get_category();
		$t_ok( '[1] ' . $A[ $short ] . '：風險 ' . $risk . '、能力 ' . $cap . '、分類 ' . $cat, $ok, $a instanceof \WP_Ability ? $t_json( [ $t_meta( $A[ $short ], 'ys_risk' ), $t_meta( $A[ $short ], 'ys_capability' ), $t_meta( $A[ $short ], 'ys_always_approval' ), $t_meta( $A[ $short ], 'ys_default_approval' ), $a->get_category() ] ) : '沒註冊' );
	}
	$ok = true;
	foreach ( [ 'cct-item-save', 'cct-item-delete', 'options-update', 'relation-update' ] as $short ) {
		$ok = $ok && is_callable( $t_meta( $A[ $short ], 'ys_validate' ) ) && is_callable( $t_meta( $A[ $short ], 'ys_preview' ) );
	}
	$t_ok( '[1] 4 個寫入工具都有 ys_validate 與 ys_preview', $ok );
	$t_ok( '[1] save、options-update、relation-update 有 ys_risk_when', is_callable( $t_meta( $A['cct-item-save'], 'ys_risk_when' ) ) && is_callable( $t_meta( $A['options-update'], 'ys_risk_when' ) ) && is_callable( $t_meta( $A['relation-update'], 'ys_risk_when' ) ) );
	$ann = static fn( string $n ): array => (array) ( $t_meta( $n, 'annotations' ) ?? [] );
	$ok  = true;
	foreach ( $exp as $short => $row ) {
		$ok = $ok && ( 'read' === $row[0] ) === ( true === ( $ann( $A[ $short ] )['readonly'] ?? null ) );
	}
	$t_ok( '[1] annotations：讀取工具 readonly、寫入工具不是', $ok && true === ( $ann( $A['cct-item-delete'] )['destructive'] ?? null ) && true === ( $ann( $A['relation-update'] )['idempotent'] ?? null ) );
	$a_save = $t_ab( $A['cct-item-save'] );
	$a_del  = $t_ab( $A['cct-item-delete'] );
	$a_get  = $t_ab( $A['options-get'] );
	if ( $a_save && $a_del && $a_get ) {
		$t_ok( '[1] 預設模式：存＝要核准、刪＝永遠要核准、讀＝自動', YSAbilityPolicy::MODE_APPROVAL === YSAbilityPolicy::default_mode_for( $a_save ) && YSAbilityPolicy::is_always_approval( $a_del ) && YSAbilityPolicy::MODE_AUTO === YSAbilityPolicy::default_mode_for( $a_get ) );
	}
	$guide = YSGuideRepository::get( 'jetengine' );
	$t_ok( '[1] 指引 jetengine 可讀，寫到每個工具', is_string( $guide ) && false !== strpos( $guide, 'jetengine-relation-update' ) && false !== strpos( $guide, 'jetengine-cct-item-save' ) && false !== strpos( $guide, 'jet:' ), is_string( $guide ) ? (string) mb_strlen( $guide ) : 'null' );
	$provs = YSFieldRegistry::providers();
	$t_ok( '[1] 欄位層有 jetengine 提供者（YSJetMetaProvider，排在 meta 後面）', isset( $provs['jetengine'] ) && $provs['jetengine'] instanceof YSJetMetaProvider && 'meta' === array_key_first( $provs ), implode( ',', array_keys( $provs ) ) . '（packs() 之前：' . ( $t_prov_before ? '有' : '沒有' ) . '）' );
	$t_ok( '[1] 提供者只支援 post／term／user，不支援 option', ( new YSJetMetaProvider() )->supports( 'post', 'post' ) && ( new YSJetMetaProvider() )->supports( 'term', 'category' ) && ( new YSJetMetaProvider() )->supports( 'user', '' ) && ! ( new YSJetMetaProvider() )->supports( 'option', 'x' ) );
	// CCT 模組關著（反射改 JetEngine 模組清單，只在這個程序裡；結束一定還原）。
	$mods = jet_engine()->modules;
	$pack = $t_packs['jetengine'] ?? null;
	if ( null !== $pack && is_object( $mods ) && property_exists( $mods, 'active_modules' ) ) {
		$t_mods_rp = new \ReflectionProperty( $mods, 'active_modules' );
		$t_mods_av = $t_mods_rp->getValue( $mods );
		$t_mods_rp->setValue( $mods, array_values( array_diff( (array) $t_mods_av, [ 'custom-content-types' ] ) ) );
		try {
			$defs = $pack->abilities();
			$t_ok( '[1] CCT 模組關著：CCT 工具不出現、選項頁與關聯工具還在', ! isset( $defs['cct-item-save'] ) && ! isset( $defs['cct-list'] ) && isset( $defs['options-update'] ) && isset( $defs['relation-update'] ) && isset( $defs['listings-list'] ), implode( ',', array_keys( $defs ) ) );
			$p = $t_perm( $A['cct-items-list'], [ 'cct' => 'ysmcp03_x' ] );
			$t_ok( '[1] CCT 模組關著：已註冊的 CCT 工具回清楚的錯誤', $t_err_has( $p, 'ys_mcp_jet_cct_inactive' ), $t_msg( $p ) );
		} finally {
			$t_mods_rp->setValue( $mods, $t_mods_av );
			$t_mods_rp = null;
		}
		$t_ok( '[1] CCT 模組開著：12 個工具定義都在', 12 === count( $pack->abilities() ) );
	} else {
		$t_skipf( '[1] CCT 模組關著的情境', 'JetEngine 模組清單的屬性不在（版本不同）' );
	}

	/* ───── 2 meta box 欄位提供者（文章） ───── */
	$t_pa  = (int) wp_insert_post( [ 'post_title' => $T . '-post-a', 'post_status' => 'publish', 'post_type' => 'post' ] );
	$t_pb  = (int) wp_insert_post( [ 'post_title' => $T . '-post-b', 'post_status' => 'publish', 'post_type' => 'post' ] );
	$t_pc  = (int) wp_insert_post( [ 'post_title' => $T . '-post-c', 'post_status' => 'publish', 'post_type' => 'post' ] );
	$t_pg1 = (int) wp_insert_post( [ 'post_title' => $T . '-page-1', 'post_status' => 'publish', 'post_type' => 'page' ] );
	$t_pg2 = (int) wp_insert_post( [ 'post_title' => $T . '-page-2', 'post_status' => 'publish', 'post_type' => 'page' ] );
	$t_cat1 = wp_insert_term( $T . '-cat-1', 'category' );
	$t_cat2 = wp_insert_term( $T . '-cat-2', 'category' );
	if ( is_wp_error( $t_cat1 ) || is_wp_error( $t_cat2 ) || $t_pa <= 0 || $t_pb <= 0 || $t_pg1 <= 0 ) {
		throw new \RuntimeException( '建立測試文章或分類失敗' );
	}
	$t_cat1 = (int) $t_cat1['term_id'];
	$t_cat2 = (int) $t_cat2['term_id'];
	wp_set_post_terms( $t_pa, [ $t_cat1 ], 'category' );
	$t_u1  = $t_user_make( 'author-1', 'author' );
	$t_u2  = $t_user_make( 'author-2', 'author' );
	$t_ued = $t_user_make( 'editor', 'editor' );
	$t_usb = $t_user_make( 'subscriber', 'subscriber' );

	$abc        = $t_opts( [ 'a' => 'A', 'b' => 'B', 'c' => 'C' ] );
	$post_raw   = [
		$t_f( 'text', 'text' ),
		$t_f( 'link', 'text', [ 'title' => '連結' ] ),
		$t_f( 'note', 'textarea' ),
		$t_f( 'body', 'wysiwyg' ),
		$t_f( 'num', 'number', [ 'min_value' => '0', 'max_value' => '100', 'step_value' => '1' ] ),
		$t_f( 'day', 'date' ),
		$t_f( 'day_ts', 'date', [ 'is_timestamp' => true ] ),
		$t_f( 'at', 'time' ),
		$t_f( 'at_ts', 'time', [ 'is_timestamp' => true ] ),
		$t_f( 'dtl', 'datetime-local' ),
		$t_f( 'dtl_ts', 'datetime-local', [ 'is_timestamp' => true ] ),
		$t_f( 'on', 'switcher' ),
		$t_f( 'check_arr', 'checkbox', [ 'is_array' => true, 'options_source' => 'manual', 'options' => $abc ] ),
		$t_f( 'check_map', 'checkbox', [ 'options_source' => 'manual', 'options' => $t_opts( [ 'x' => 'X', 'y' => 'Y' ] ) ] ),
		$t_f( 'radio', 'radio', [ 'options_source' => 'manual', 'options' => $t_opts( [ 'p' => 'P', 'q' => 'Q' ] ) ] ),
		$t_f( 'sel', 'select', [ 'options_source' => 'manual', 'options' => $t_opts( [ 's1' => 'S1', 's2' => 'S2' ] ) ] ),
		$t_f( 'sel_multi', 'select', [ 'is_multiple' => true, 'options_source' => 'manual', 'options' => $t_opts( [ 'm1' => 'M1', 'm2' => 'M2', 'm3' => 'M3' ] ) ] ),
		$t_f( 'color', 'colorpicker' ),
		$t_f( 'icon', 'iconpicker' ),
		$t_f( 'media_id', 'media', [ 'value_format' => 'id' ] ),
		$t_f( 'media_url', 'media', [ 'value_format' => 'url' ] ),
		$t_f( 'media_both', 'media', [ 'value_format' => 'both' ] ),
		$t_f( 'gal_id', 'gallery', [ 'value_format' => 'id' ] ),
		$t_f( 'gal_url', 'gallery', [ 'value_format' => 'url' ] ),
		$t_f( 'gal_both', 'gallery', [ 'value_format' => 'both' ] ),
		$t_f( 'post_one', 'posts', [ 'search_post_type' => [ 'page' ] ] ),
		$t_f( 'post_many', 'posts', [ 'is_multiple' => true ] ),
		$t_f(
			'rep',
			'repeater',
			[
				'repeater-fields' => [
					[ 'title' => '名稱', 'name' => 'label', 'type' => 'text' ],
					[ 'title' => '圖', 'name' => 'pic', 'type' => 'media', 'value_format' => 'url' ],
					[
						'title'           => '內層',
						'name'            => 'inner',
						'type'            => 'repeater',
						'repeater-fields' => [ [ 'title' => '值', 'name' => 'v', 'type' => 'text' ] ],
					],
				],
			]
		),
		$t_f( 'rep_sep', 'repeater', [ 'repeater_save_separate' => true, 'repeater-fields' => [ [ 'title' => '值', 'name' => 'v', 'type' => 'text' ] ] ] ),
		$t_f( 'req', 'text', [ 'is_required' => true ] ),
		$t_f( 'phone', 'text', [ 'title' => '電話' ] ),
		$t_f( 'api_key', 'text', [ 'title' => 'API Key' ] ),
		$t_f( 'loc', 'map' ),
		$t_f( 'html', 'html', [ 'html' => '<p>說明</p>' ] ),
		[ 'title' => '受保護', 'name' => 'ys_mcp_ysmcp03j_guard', 'object_type' => 'field', 'type' => 'text' ],
	];
	$term_raw   = [
		$t_f( 't_text', 'text' ),
		$t_f( 't_img', 'media' ),
		$t_f( 't_on', 'switcher' ),
		$t_f( 't_multi', 'select', [ 'is_multiple' => true, 'options_source' => 'manual', 'options' => $t_opts( [ 'm1' => 'M1', 'm2' => 'M2' ] ) ] ),
		$t_f( 't_day', 'date', [ 'is_timestamp' => true ] ),
		$t_f( 't_rep', 'repeater', [ 'repeater-fields' => [ [ 'title' => '值', 'name' => 'v', 'type' => 'text' ] ] ] ),
	];
	$user_raw   = [
		$t_f( 'u_text', 'text' ),
		$t_f( 'u_check', 'checkbox', [ 'is_array' => true, 'options_source' => 'manual', 'options' => $t_opts( [ 'a' => 'A', 'b' => 'B' ] ) ] ),
		$t_f( 'u_day', 'date', [ 'is_timestamp' => true ] ),
		$t_f( 'u_phone', 'text', [ 'title' => '電話' ] ),
		$t_f( 'u_api_token', 'text', [ 'title' => '權杖' ] ),
	];
	$t_box      = static fn( string $id, array $args, array $fields ): array => [
		'id'          => $id,
		'args'        => $args + [ 'name' => $id ],
		'meta_fields' => $fields,
	];
	$t_boxes    = [
		$T . '-post'    => $t_box( $T . '-post', [ 'object_type' => 'post', 'allowed_post_type' => [ 'post' ] ], $post_raw ),
		$T . '-only'    => $t_box( $T . '-only', [ 'object_type' => 'post', 'allowed_post_type' => [ 'post' ], 'active_conditions' => [ 'allowed_posts' ], 'allowed_posts' => [ (string) $t_pa ] ], [ $t_f( 'only', 'text' ) ] ),
		$T . '-role'    => $t_box( $T . '-role', [ 'object_type' => 'post', 'allowed_post_type' => [ 'post' ], 'active_conditions' => [ 'include_roles' ], 'include_roles' => [ 'editor' ] ], [ $t_f( 'role_only', 'text' ) ] ),
		$T . '-hasterm' => $t_box( $T . '-hasterm', [ 'object_type' => 'post', 'allowed_post_type' => [ 'post' ], 'active_conditions' => [ 'post_has_terms' ], 'post_has_terms__tax' => 'category', 'post_has_terms__terms' => [ (string) $t_cat1 ] ], [ $t_f( 'has_cat', 'text' ) ] ),
		$T . '-term'    => $t_box( $T . '-term', [ 'object_type' => 'taxonomy', 'allowed_tax' => [ 'category' ] ], $term_raw ),
		$T . '-user'    => $t_box( $T . '-user', [ 'object_type' => 'user', 'active_conditions' => [ 'include_roles' ], 'include_roles' => [ 'author' ] ], $user_raw ),
	];
	update_option( $t_mb_opt, array_merge( is_array( $t_mb_raw ) ? $t_mb_raw : [], $t_boxes ) );
	$t_ok( '[2] 暫時 meta box 寫進 ' . $t_mb_opt, 6 === count( array_filter( array_keys( (array) get_option( $t_mb_opt, [] ) ), static fn( $k ) => 0 === strpos( (string) $k, $T ) ) ) );

	$sch = $t_by_name( YSFieldRegistry::schema( 'post', 'post', $t_pa ) );
	$typ = [
		'text'      => 'text',
		'link'      => 'url',
		'note'      => 'textarea',
		'body'      => 'wysiwyg',
		'num'       => 'number',
		'day'       => 'date',
		'at'        => 'time',
		'dtl_ts'    => 'datetime',
		'on'        => 'boolean',
		'check_arr' => 'checkbox',
		'radio'     => 'radio',
		'sel'       => 'select',
		'sel_multi' => 'multiselect',
		'color'     => 'color',
		'icon'      => 'text',
		'media_url' => 'image',
		'gal_both'  => 'gallery',
		'post_one'  => 'post',
		'post_many' => 'posts',
		'rep'       => 'repeater',
		'loc'       => 'json',
	];
	$bad = [];
	foreach ( $typ as $n => $want ) {
		$def = $sch[ $K . $n ] ?? null;
		if ( ! is_array( $def ) || 'jetengine' !== $def['provider'] || $want !== $def['type'] || [ 'kind' => 'jet', 'key' => $K . $n ] !== $def['storage'] ) {
			$bad[] = $n . '=' . ( is_array( $def ) ? $def['provider'] . '/' . $def['type'] : '沒有' );
		}
	}
	$t_ok( '[2] fields-schema：每種欄位類型的型別、提供者 jetengine、storage {kind: jet}', [] === $bad, implode( '；', $bad ) );
	$t_ok( '[2] html 欄位不列；選項、必填、schema 有帶', ! isset( $sch[ $K . 'html' ] ) && [ 'a' => 'A', 'b' => 'B', 'c' => 'C' ] === ( $sch[ $K . 'check_arr' ]['options'] ?? null ) && true === ( $sch[ $K . 'req' ]['required'] ?? null ) && 'array' === ( $sch[ $K . 'rep' ]['schema']['type'] ?? '' ) && 100 === ( $sch[ $K . 'num' ]['schema']['maximum'] ?? null ), $t_json( [ $sch[ $K . 'check_arr' ]['options'] ?? null, $sch[ $K . 'rep' ]['schema'] ?? null ] ) );
	$ro  = [];
	foreach ( [ 'rep_sep', 'api_key', 'loc' ] as $n ) {
		if ( false !== ( $sch[ $K . $n ]['writable'] ?? null ) || '' === (string) ( $sch[ $K . $n ]['readonly_reason'] ?? '' ) ) {
			$ro[] = $n;
		}
	}
	$t_ok( '[2] 唯讀欄位（repeater 分開存、名稱像秘密、map 類型）標 writable:false 並寫原因', [] === $ro, implode( ',', $ro ) );
	$t_ok( '[2] 受保護的 meta 鍵（ys_mcp_ 開頭）標唯讀', false === ( $sch['ys_mcp_ysmcp03j_guard']['writable'] ?? null ), $t_json( $sch['ys_mcp_ysmcp03j_guard'] ?? null ) );
	$t_ok( '[2] 個資與秘密標記：電話 pii、api_key secret', true === ( $sch[ $K . 'phone' ]['pii'] ?? null ) && true === ( $sch[ $K . 'api_key' ]['secret'] ?? null ) && false === ( $sch[ $K . 'text' ]['pii'] ?? null ) );
	$t_ok( '[2] time 設成 is_timestamp 在 meta box 照樣能寫（JetEngine 的 meta box 只轉 date、datetime-local）', true === ( $sch[ $K . 'at_ts' ]['writable'] ?? null ) );

	// 寫入：提供者寫 A，JetEngine 後台儲存寫 B，逐欄比對存的值。
	$text_v = 'ysmcp03 A & B "q" a\\b';
	$vals   = [
		$K . 'text'      => $text_v,
		$K . 'link'      => 'https://example.com/ysmcp03?x=1&y=2',
		$K . 'note'      => "第一行\n第二行 \"引號\"",
		$K . 'body'      => '<p>段落 <strong>粗</strong> <a href="https://example.com/">連結</a></p>',
		$K . 'num'       => 42,
		$K . 'day'       => '2026-12-08',
		$K . 'day_ts'    => '2026-12-08',
		$K . 'at'        => '10:30',
		$K . 'at_ts'     => '10:30',
		$K . 'dtl'       => '2026-12-09T10:30',
		$K . 'dtl_ts'    => '2026-12-09T10:30',
		$K . 'on'        => true,
		$K . 'check_arr' => [ 'a', 'c' ],
		$K . 'check_map' => [ 'y' ],
		$K . 'radio'     => 'q',
		$K . 'sel'       => 's2',
		$K . 'sel_multi' => [ 'm3', 'm1' ],
		$K . 'color'     => '#336699',
		$K . 'icon'      => 'fa fa-star',
		$K . 'media_id'  => $t_att1,
		$K . 'media_url' => $t_att1,
		$K . 'media_both' => $t_att1,
		$K . 'gal_id'    => [ $t_att1, $t_att2 ],
		$K . 'gal_url'   => [ $t_att1, $t_att2 ],
		$K . 'gal_both'  => [ $t_att2, $t_att1 ],
		$K . 'post_one'  => $t_pg1,
		$K . 'post_many' => [ $t_pc, $t_pb ],
		$K . 'rep'       => [
			[
				'label' => '一',
				'pic'   => $t_att1,
				'inner' => [ [ 'v' => 'x' ], [ 'v' => 'y' ] ],
			],
			[ 'label' => '二' ],
		],
		$K . 'req'       => 'r',
		$K . 'phone'     => '0912345678',
	];
	$form   = [
		$K . 'text'      => $text_v,
		$K . 'link'      => 'https://example.com/ysmcp03?x=1&y=2',
		$K . 'note'      => "第一行\n第二行 \"引號\"",
		$K . 'body'      => '<p>段落 <strong>粗</strong> <a href="https://example.com/">連結</a></p>',
		$K . 'num'       => '42',
		$K . 'day'       => '2026-12-08',
		$K . 'day_ts'    => '2026-12-08',
		$K . 'at'        => '10:30',
		$K . 'at_ts'     => '10:30',
		$K . 'dtl'       => '2026-12-09T10:30',
		$K . 'dtl_ts'    => '2026-12-09T10:30',
		$K . 'on'        => 'true',
		$K . 'check_arr' => [ 'a' => 'true', 'b' => 'false', 'c' => 'true' ],
		$K . 'check_map' => [ 'x' => 'false', 'y' => 'true' ],
		$K . 'radio'     => 'q',
		$K . 'sel'       => 's2',
		$K . 'sel_multi' => [ 'm3', 'm1' ],
		$K . 'color'     => '#336699',
		$K . 'icon'      => 'fa fa-star',
		$K . 'media_id'  => (string) $t_att1,
		$K . 'media_url' => $t_url1,
		$K . 'media_both' => (string) wp_json_encode( [ 'id' => $t_att1, 'url' => $t_url1 ] ),
		$K . 'gal_id'    => $t_att1 . ',' . $t_att2,
		$K . 'gal_url'   => $t_url1 . ',' . $t_url2,
		$K . 'gal_both'  => (string) wp_json_encode( [ [ 'id' => $t_att2, 'url' => $t_url2 ], [ 'id' => $t_att1, 'url' => $t_url1 ] ] ),
		$K . 'post_one'  => (string) $t_pg1,
		$K . 'post_many' => [ (string) $t_pc, (string) $t_pb ],
		$K . 'rep'       => [
			'item-0' => [
				'label' => '一',
				'pic'   => $t_url1,
				'inner' => [
					'item-0' => [ 'v' => 'x' ],
					'item-1' => [ 'v' => 'y' ],
				],
			],
			'item-1' => [
				'label' => '二',
				'pic'   => '',
				'inner' => [],
			],
		],
		$K . 'req'       => 'r',
		$K . 'phone'     => '0912345678',
	];
	$prep = YSFieldRegistry::prepare( 'post', 'post', $t_pa, $vals, [ 'include_pii' => true ] );
	$t_ok( '[2] prepare：沒有錯誤、每欄都交給 jetengine 提供者', [] === $prep['errors'] && count( $vals ) === count( (array) ( $prep['prepared']['jetengine'] ?? [] ) ), $t_fmsg( $prep ) );
	$t_ok( '[2] prepare：文字被 JetEngine 清理（& → &amp;）時回警告', [] !== array_filter( (array) $prep['warnings'], static fn( $w ) => false !== mb_strpos( (string) $w, $K . 'text' ) ), $t_json( $prep['warnings'] ) );
	$com = YSFieldRegistry::commit( 'post', 'post', $t_pa, $prep );
	$t_ok( '[2] commit 成功', true === $com, $t_msg( $com ) );
	$t_cx_post( $t_pb, $t_cherry( $post_raw ), $form );
	$diff = $t_cmp_meta( 'post', $t_pa, $t_pb, array_keys( $form ) );
	$t_ok( '[2] 存的值跟 JetEngine 後台儲存（Cherry save_meta_option）逐欄一樣（' . count( $form ) . ' 欄）', [] === $diff, implode( '；', array_slice( $diff, 0, 6 ) ) );
	$day_ts = get_post_meta( $t_pa, $K . 'day_ts', true );
	$t_ok( '[2] date／datetime-local 設 is_timestamp 存時間戳；time 不轉', is_numeric( $day_ts ) && (int) $day_ts > 1700000000 && is_numeric( get_post_meta( $t_pa, $K . 'dtl_ts', true ) ) && '10:30' === get_post_meta( $t_pa, $K . 'at_ts', true ), $t_json( [ $day_ts, get_post_meta( $t_pa, $K . 'dtl_ts', true ), get_post_meta( $t_pa, $K . 'at_ts', true ) ] ) );
	$t_ok( '[2] checkbox：is_array 存 key 陣列、否則存 key => true／false', [ 'a', 'c' ] === get_post_meta( $t_pa, $K . 'check_arr', true ) && [ 'x' => 'false', 'y' => 'true' ] === get_post_meta( $t_pa, $K . 'check_map', true ) );
	$t_ok( '[2] media／gallery 照 value_format 存（id、url、both）', (string) $t_att1 === get_post_meta( $t_pa, $K . 'media_id', true ) && $t_url1 === get_post_meta( $t_pa, $K . 'media_url', true ) && $t_att1 === (int) ( get_post_meta( $t_pa, $K . 'media_both', true )['id'] ?? 0 ) && $t_att1 . ',' . $t_att2 === get_post_meta( $t_pa, $K . 'gal_id', true ) && $t_url1 . ',' . $t_url2 === get_post_meta( $t_pa, $K . 'gal_url', true ) && $t_att2 === (int) ( get_post_meta( $t_pa, $K . 'gal_both', true )[0]['id'] ?? 0 ) );
	$rep_raw = get_post_meta( $t_pa, $K . 'rep', true );
	$t_ok( '[2] repeater 存成 item-0、item-1（巢狀也是）、圖片照子欄位存網址', is_array( $rep_raw ) && [ 'item-0', 'item-1' ] === array_keys( $rep_raw ) && $t_url1 === ( $rep_raw['item-0']['pic'] ?? '' ) && [ 'item-0', 'item-1' ] === array_keys( (array) ( $rep_raw['item-0']['inner'] ?? [] ) ), $t_json( $rep_raw ) );
	$t_ok( '[2] 反斜線、引號照原樣存（文字、多行文字）', false !== strpos( (string) get_post_meta( $t_pa, $K . 'text', true ), 'a\\b' ) && false !== strpos( (string) get_post_meta( $t_pa, $K . 'note', true ), '"引號"' ), $t_json( get_post_meta( $t_pa, $K . 'text', true ) ) );

	$got  = YSFieldRegistry::get( 'post', 'post', $t_pa, [], [ 'include_pii' => true ] );
	$want = [
		'text'       => wp_kses_post( $text_v ),
		'link'       => wp_kses_post( 'https://example.com/ysmcp03?x=1&y=2' ),
		'num'        => 42,
		'day'        => '2026-12-08',
		'day_ts'     => '2026-12-08',
		'at_ts'      => '10:30',
		'dtl'        => '2026-12-09T10:30',
		'dtl_ts'     => '2026-12-09T10:30',
		'on'         => true,
		'check_arr'  => [ 'a', 'c' ],
		'check_map'  => [ 'y' ],
		'sel_multi'  => [ 'm3', 'm1' ],
		'media_id'   => $t_att1,
		'media_url'  => [ 'id' => $t_att1, 'url' => $t_url1 ],
		'media_both' => [ 'id' => $t_att1, 'url' => $t_url1 ],
		'gal_id'     => [ $t_att1, $t_att2 ],
		'gal_url'    => [ [ 'id' => $t_att1, 'url' => $t_url1 ], [ 'id' => $t_att2, 'url' => $t_url2 ] ],
		'gal_both'   => [ [ 'id' => $t_att2, 'url' => $t_url2 ], [ 'id' => $t_att1, 'url' => $t_url1 ] ],
		'post_one'   => $t_pg1,
		'post_many'  => [ $t_pc, $t_pb ],
		'rep'        => [
			[
				'label' => '一',
				'pic'   => [ 'id' => $t_att1, 'url' => $t_url1 ],
				'inner' => [ [ 'v' => 'x' ], [ 'v' => 'y' ] ],
			],
			[
				'label' => '二',
				'pic'   => null,
				'inner' => [],
			],
		],
		'phone'      => '0912345678',
	];
	$bad  = [];
	foreach ( $want as $n => $w ) {
		if ( $t_json( $w ) !== $t_json( $got[ $K . $n ] ?? '__missing__' ) ) {
			$bad[] = $n . ' 讀到 ' . $t_json( $got[ $K . $n ] ?? '__missing__' ) . ' 預期 ' . $t_json( $w );
		}
	}
	$t_ok( '[2] fields get：讀回給 AI 的格式（數字、布林、key 陣列、{id,url}、文章 ID、repeater 物件陣列、日期）', [] === $bad, implode( '；', array_slice( $bad, 0, 5 ) ) );
	$aft = [];
	foreach ( (array) $prep['after'] as $n => $v ) {
		if ( $t_json( $v ) !== $t_json( $got[ $n ] ?? '__missing__' ) ) {
			$aft[] = $n;
		}
	}
	$t_ok( '[2] prepare 的 after 跟寫完讀回的一樣', [] === $aft && [] !== (array) $prep['after'], implode( ',', $aft ) );

	// 讀到的值原樣送回：存的值不變。
	$writable = array_keys( array_filter( $t_by_name( YSFieldRegistry::schema( 'post', 'post', $t_pa ) ), static fn( $d ) => $d['writable'] && 'jetengine' === $d['provider'] && 0 === strpos( (string) $d['name'], 'ysmcp03j_' ) ) );
	$back     = array_intersect_key( $got, array_flip( $writable ) );
	// 原始值（沒有這筆 meta 跟存了空字串要分得出來：讀到 null 原樣送回不能多出一筆空的 meta）。
	$t_raw_of = static fn( int $id, string $k ) => metadata_exists( 'post', $id, $k ) ? get_post_meta( $id, $k, true ) : '__none__';
	$raw0     = [];
	foreach ( array_keys( $back ) as $k ) {
		$raw0[ $k ] = $t_raw_of( $t_pa, $k );
	}
	$nulls = array_keys( array_filter( $back, static fn( $v ) => null === $v ) );
	$prep2 = YSFieldRegistry::prepare( 'post', 'post', $t_pa, $back, [ 'include_pii' => true ] );
	$com2  = [] === $prep2['errors'] ? YSFieldRegistry::commit( 'post', 'post', $t_pa, $prep2 ) : null;
	$chg   = [];
	foreach ( $raw0 as $k => $v ) {
		$now = $t_raw_of( $t_pa, $k );
		if ( maybe_serialize( $now ) !== maybe_serialize( $v ) ) {
			$chg[] = $k . ' ' . $t_json( $v ) . ' → ' . $t_json( $now );
		}
	}
	$t_ok( '[2] 讀到的值原樣送回（' . count( $back ) . ' 欄，含沒存過值的 ' . count( $nulls ) . ' 欄）：沒有錯誤、存的值完全不變、沒多出空的 meta', true === $com2 && [] === $chg && [] !== $nulls, $t_fmsg( $prep2 ) . ' commit=' . $t_msg( $com2 ) . ' ' . implode( '；', array_slice( $chg, 0, 6 ) ) );
	$g_after = YSFieldRegistry::get( 'post', 'post', $t_pa, array_keys( $back ), [ 'include_pii' => true ] );
	$g_diff  = [];
	foreach ( $back as $k => $v ) {
		if ( ! array_key_exists( $k, $g_after ) || $t_json( $v ) !== $t_json( $g_after[ $k ] ) ) {
			$g_diff[] = $k . ' ' . $t_json( $v ) . ' → ' . $t_json( $g_after[ $k ] ?? '__missing__' );
		}
	}
	$t_ok( '[2] 原樣送回後再讀：跟送回前讀到的一樣（沒存過值的照樣是 null）', [] === $g_diff, implode( '；', array_slice( $g_diff, 0, 5 ) ) );
	$p_new = YSFieldRegistry::prepare( 'post', 'post', 0, [ $K . 'text' => null, $K . 'check_arr' => [] ], [] );
	$t_ok( '[2] 新文章（ID 0）清空欄位：不排寫入、after 是 null', [] === $p_new['errors'] && [] === (array) ( $p_new['prepared']['jetengine'] ?? [] ) && array_key_exists( $K . 'text', (array) $p_new['after'] ) && null === $p_new['after'][ $K . 'text' ], $t_json( $p_new ) );

	// 個資、秘密。
	update_post_meta( $t_pa, $K . 'api_key', 'tok-ysmcp03-hidden' );
	$g_mask = YSFieldRegistry::get( 'post', 'post', $t_pa, [ $K . 'phone', $K . 'api_key' ] );
	$g_pii  = YSFieldRegistry::get( 'post', 'post', $t_pa, [ $K . 'phone', $K . 'api_key' ], [ 'include_pii' => true ] );
	$t_ok( '[2] 個資預設遮蔽、include_pii 才回原值；秘密一律遮蔽', false === strpos( $t_json( $g_mask ), '0912345678' ) && false !== strpos( $t_json( $g_mask ), 'masked' ) && '0912345678' === ( $g_pii[ $K . 'phone' ] ?? '' ) && false === strpos( $t_json( $g_pii ), 'tok-ysmcp03' ), $t_json( [ $g_mask, $g_pii ] ) );
	$t_rs = ( new YSJetMetaProvider() )->read( 'post', 'post', $t_pa, [ $K . 'api_key' ], [ 'raw_secrets' => true ] );
	$hs1  = YSFieldRegistry::hash( 'post', 'post', $t_pa );
	update_post_meta( $t_pa, $K . 'api_key', 'tok-ysmcp03-hiddeX' );
	$hs2 = YSFieldRegistry::hash( 'post', 'post', $t_pa );
	$t_ok( '[2] raw_secrets（只給欄位層算 hash）：秘密不遮；秘密改成同長度的值 hash 也會變', 'tok-ysmcp03-hidden' === ( $t_rs[ $K . 'api_key' ] ?? '' ) && '' !== $hs1 && $hs1 !== $hs2, $t_json( [ $t_rs, $hs1, $hs2 ] ) );
	$pm = YSFieldRegistry::prepare( 'post', 'post', $t_pa, [ $K . 'phone' => (string) ( $g_mask[ $K . 'phone' ] ?? '' ) ] );
	$t_ok( '[2] 遮蔽字串不能寫回', $t_ferr( $pm, $K . 'phone', 'ys_mcp_masked_value' ), $t_fmsg( $pm ) );

	// 驗證拒絕（每一條都不能寫）。
	$h0   = YSFieldRegistry::hash( 'post', 'post', $t_pa );
	$rejs = [
		'未知名稱'            => [ $K . 'nope', 'x', 'ys_mcp_fields_unknown' ],
		'repeater 分開存唯讀'   => [ $K . 'rep_sep', [ [ 'v' => 'a' ] ], 'ys_mcp_fields_readonly' ],
		'秘密唯讀'            => [ $K . 'api_key', 'x', 'ys_mcp_fields_readonly' ],
		'map 唯讀'          => [ $K . 'loc', [ 'lat' => 1 ], 'ys_mcp_fields_readonly' ],
		'受保護鍵唯讀'          => [ 'ys_mcp_ysmcp03j_guard', 'x', 'ys_mcp_fields_readonly' ],
		'數字超過上限'          => [ $K . 'num', 101, 'ys_mcp_jet_out_of_range' ],
		'數字不是整數'          => [ $K . 'num', 2.5, 'ys_mcp_jet_invalid_type' ],
		'日期不存在'           => [ $K . 'day', '2026-02-30', 'ys_mcp_jet_invalid_date' ],
		'日期時間格式'          => [ $K . 'dtl_ts', '2026/12/09 10:30', 'ys_mcp_jet_invalid_date' ],
		'checkbox 不在選項'   => [ $K . 'check_arr', [ 'zz' ], 'ys_mcp_jet_invalid_option' ],
		'radio 不在選項'      => [ $K . 'radio', 'zz', 'ys_mcp_jet_invalid_option' ],
		'多選不在選項'          => [ $K . 'sel_multi', [ 'm9' ], 'ys_mcp_jet_invalid_option' ],
		'開關不是布林'          => [ $K . 'on', 'yes', 'ys_mcp_jet_invalid_value' ],
		'顏色格式'            => [ $K . 'color', 'red', 'ys_mcp_jet_invalid_value' ],
		'圖示有 <'           => [ $K . 'icon', '<i>', 'ys_mcp_jet_invalid_value' ],
		'圖片是文件'           => [ $K . 'media_id', $t_txt, 'ys_mcp_jet_media_unusable' ],
		'圖庫有不存在的圖'        => [ $K . 'gal_id', [ $t_att1, 999999999 ], 'ys_mcp_jet_media_unusable' ],
		'圖片不是 ID'         => [ $K . 'media_both', 'abc', 'ys_mcp_jet_invalid_media' ],
		'文章類型不符（只收 page）' => [ $K . 'post_one', $t_pb, 'ys_mcp_jet_post_unusable' ],
		'文字有 <'           => [ $K . 'text', 'a <b>x</b>', 'ys_mcp_jet_unsafe_html' ],
		'網址 javascript:'   => [ $K . 'link', 'javascript:alert(1)', 'ys_mcp_jet_unsafe_html' ],
		'網址格式'            => [ $K . 'link', 'not a url', 'ys_mcp_jet_invalid_url' ],
		'wysiwyg on* 屬性'  => [ $K . 'body', '<p onclick="x()">a</p>', 'ys_mcp_unsafe_html' ],
		'repeater 未知子欄位'   => [ $K . 'rep', [ [ 'nope' => 1 ] ], 'ys_mcp_jet_unknown_field' ],
		'repeater 子欄位有 <'  => [ $K . 'rep', [ [ 'label' => '<i>x</i>' ] ], 'ys_mcp_jet_unsafe_html' ],
		'必填給空字串'          => [ $K . 'req', '', 'ys_mcp_jet_required' ],
		'文字給陣列'           => [ $K . 'text', [ 'a' ], 'ys_mcp_jet_invalid_type' ],
	];
	foreach ( $rejs as $label => [ $name, $value, $code ] ) {
		$pr = YSFieldRegistry::prepare( 'post', 'post', $t_pa, [ $name => $value ] );
		$t_ok( '[2] 拒絕（' . $label . '）：' . $code, $t_ferr( $pr, $name, $code ), $t_fmsg( $pr ) );
	}
	$pr = YSFieldRegistry::prepare( 'post', 'post', $t_pa, [ $K . 'num' => 101, $K . 'text' => 'ok' ] );
	$cm = YSFieldRegistry::commit( 'post', 'post', $t_pa, $pr );
	$t_ok( '[2] 有錯誤時 commit 拒寫，物件的值完全沒變', $t_err_has( $cm, 'ys_mcp_fields_has_errors' ) && $h0 === YSFieldRegistry::hash( 'post', 'post', $t_pa ), $t_msg( $cm ) );

	// 顯示條件：指定文章、文章有分類詞、角色。
	$sb  = $t_by_name( YSFieldRegistry::schema( 'post', 'post', $t_pb ) );
	$s0  = $t_by_name( YSFieldRegistry::schema( 'post', 'post', 0 ) );
	$sa  = $t_by_name( YSFieldRegistry::schema( 'post', 'post', $t_pa ) );
	$t_ok( '[2] 條件「指定文章」：只有 A 有；B、新文章（ID 0）沒有', isset( $sa[ $K . 'only' ] ) && ! isset( $sb[ $K . 'only' ] ) && ! isset( $s0[ $K . 'only' ] ) );
	$t_ok( '[2] 條件「文章有分類詞」：A（有）有、B（沒有）沒有、新文章先算成立', isset( $sa[ $K . 'has_cat' ] ) && ! isset( $sb[ $K . 'has_cat' ] ) && isset( $s0[ $K . 'has_cat' ] ) );
	$pb_only = YSFieldRegistry::prepare( 'post', 'post', $t_pb, [ $K . 'only' => 'x' ] );
	$t_ok( '[2] 條件不符的欄位不能寫', $t_ferr( $pb_only, $K . 'only', 'ys_mcp_fields_unknown' ), $t_fmsg( $pb_only ) );
	$t_ok( '[2] 條件「角色 editor」：管理員看不到', ! isset( $sa[ $K . 'role_only' ] ) );
	wp_set_current_user( $t_ued );
	$se = $t_by_name( YSFieldRegistry::schema( 'post', 'post', $t_pa ) );
	wp_set_current_user( $t_admin );
	$t_ok( '[2] 條件「角色 editor」：編輯帳號看得到', isset( $se[ $K . 'role_only' ] ) );

	// 跟 meta 提供者去重：同一個 meta 鍵也註冊成 show_in_rest 的 meta，只列一次、算 jetengine 的。
	$t_reg_meta = register_post_meta(
		'post',
		$K . 'text',
		[
			'type'         => 'string',
			'single'       => true,
			'show_in_rest' => true,
		]
	);
	$dup = array_values( array_filter( YSFieldRegistry::schema( 'post', 'post', $t_pa ), static fn( $d ) => false !== strpos( (string) $d['name'], $K . 'text' ) ) );
	$t_ok( '[2] 同一個 meta 鍵被 meta 提供者也認領：只列一次、提供者 jetengine、沒有 jet: 前綴', $t_reg_meta && 1 === count( $dup ) && 'jetengine' === $dup[0]['provider'] && $K . 'text' === $dup[0]['name'], $t_json( array_map( static fn( $d ) => [ $d['name'], $d['provider'] ], $dup ) ) );
	unregister_post_meta( 'post', $K . 'text' );
	$t_reg_meta = false;

	// 清空：跟後台清空後按儲存一樣。
	$clear = [
		$K . 'text'      => null,
		$K . 'check_arr' => null,
		$K . 'media_id'  => null,
		$K . 'rep'       => [],
		$K . 'on'        => false,
		$K . 'sel_multi' => [],
		$K . 'post_one'  => null,
	];
	$pc_ = YSFieldRegistry::prepare( 'post', 'post', $t_pa, $clear );
	$cc  = [] === $pc_['errors'] ? YSFieldRegistry::commit( 'post', 'post', $t_pa, $pc_ ) : null;
	$t_cx_post(
		$t_pb,
		$t_cherry( $post_raw ),
		[
			$K . 'text'      => '',
			$K . 'check_arr' => [ 'a' => 'false', 'b' => 'false', 'c' => 'false' ],
			$K . 'media_id'  => '',
			$K . 'rep'       => '',
			$K . 'on'        => 'false',
			$K . 'sel_multi' => '',
			$K . 'post_one'  => '',
		]
	);
	$diff = $t_cmp_meta( 'post', $t_pa, $t_pb, array_keys( $clear ) );
	$gc   = YSFieldRegistry::get( 'post', 'post', $t_pa, array_keys( $clear ) );
	$t_ok( '[2] 清空：存的值跟後台清空後儲存一樣', true === $cc && [] === $diff, $t_fmsg( $pc_ ) . ' ' . implode( '；', $diff ) );
	$t_ok( '[2] 清空後讀回：空字串、[]、null、false', '' === $gc[ $K . 'text' ] && [] === $gc[ $K . 'check_arr' ] && null === $gc[ $K . 'media_id' ] && [] === $gc[ $K . 'rep' ] && false === $gc[ $K . 'on' ] && [] === $gc[ $K . 'sel_multi' ] && null === $gc[ $K . 'post_one' ], $t_json( $gc ) );

	// 寫入失敗退回：第二欄被別的程式擋下（update_post_metadata 短路），第一欄還原。
	$before_text = get_post_meta( $t_pa, $K . 'note', true );
	$block       = static function ( $check, $object_id, $meta_key ) use ( $t_pa, $K ) {
		return (int) $object_id === $t_pa && $K . 'num' === $meta_key ? true : $check;
	};
	$t_add( 'update_post_metadata', $block, 10, 3 );
	$pf = YSFieldRegistry::prepare( 'post', 'post', $t_pa, [ $K . 'note' => '改過的說明', $K . 'num' => 7 ] );
	$cf = YSFieldRegistry::commit( 'post', 'post', $t_pa, $pf );
	$t_remove( 'update_post_metadata', $block, 10 );
	$t_ok( '[2] 寫入讀回不一致：回 ys_mcp_fields_write_failed、已寫的欄位還原', $t_err_has( $cf, 'ys_mcp_fields_write_failed' ) && $before_text === get_post_meta( $t_pa, $K . 'note', true ) && '42' === (string) get_post_meta( $t_pa, $K . 'num', true ), $t_msg( $cf ) );

	/* ───── 3 分類項目與使用者 ───── */
	$tv    = [
		$K . 't_text'  => 'ysmcp03 詞 & 1',
		$K . 't_img'   => $t_att1,
		$K . 't_on'    => true,
		$K . 't_multi' => [ 'm2' ],
		$K . 't_day'   => '2026-12-08',
		$K . 't_rep'   => [ [ 'v' => 'a' ], [ 'v' => 'b' ] ],
	];
	$tform = [
		$K . 't_text'  => 'ysmcp03 詞 & 1',
		$K . 't_img'   => (string) $t_att1,
		$K . 't_on'    => 'true',
		$K . 't_multi' => [ 'm2' ],
		$K . 't_day'   => '2026-12-08',
		$K . 't_rep'   => [
			'item-0' => [ 'v' => 'a' ],
			'item-1' => [ 'v' => 'b' ],
		],
	];
	$ts  = $t_by_name( YSFieldRegistry::schema( 'term', 'category', $t_cat1 ) );
	$t_ok( '[3] 分類項目（category）有 meta box 的欄位', isset( $ts[ $K . 't_rep' ] ) && 'jetengine' === $ts[ $K . 't_rep' ]['provider'] && 'image' === $ts[ $K . 't_img' ]['type'] );
	$tp = YSFieldRegistry::prepare( 'term', 'category', $t_cat1, $tv );
	$tc = [] === $tp['errors'] ? YSFieldRegistry::commit( 'term', 'category', $t_cat1, $tp ) : null;
	$t_cx_term( $t_cat2, $t_cherry( $term_raw ), $tform );
	$diff = $t_cmp_meta( 'term', $t_cat1, $t_cat2, array_keys( $tform ) );
	$t_ok( '[3] 分類項目：存的值跟 Cherry_X_Term_Meta::save_meta 一樣', true === $tc && [] === $diff, $t_fmsg( $tp ) . ' ' . implode( '；', $diff ) );
	$tg = YSFieldRegistry::get( 'term', 'category', $t_cat1, array_keys( $tv ) );
	$t_ok( '[3] 分類項目讀回：圖片 ID、布林、多選、日期、repeater', $t_att1 === $tg[ $K . 't_img' ] && true === $tg[ $K . 't_on' ] && [ 'm2' ] === $tg[ $K . 't_multi' ] && '2026-12-08' === $tg[ $K . 't_day' ] && [ [ 'v' => 'a' ], [ 'v' => 'b' ] ] === $tg[ $K . 't_rep' ], $t_json( $tg ) );
	$t_ok( '[3] 文章的 meta box 不會出現在分類項目上', ! isset( $ts[ $K . 'text' ] ) );

	$uv    = [
		$K . 'u_text'  => 'ysmcp03 使用者 & 1',
		$K . 'u_check' => [ 'b' ],
		$K . 'u_day'   => '2026-12-08',
		$K . 'u_phone' => '0911222333',
	];
	$uform = [
		$K . 'u_text'  => 'ysmcp03 使用者 & 1',
		$K . 'u_check' => [ 'a' => 'false', 'b' => 'true' ],
		$K . 'u_day'   => '2026-12-08',
		$K . 'u_phone' => '0911222333',
	];
	$us  = $t_by_name( YSFieldRegistry::schema( 'user', '', $t_u1 ) );
	$usa = $t_by_name( YSFieldRegistry::schema( 'user', '', $t_admin ) );
	$t_ok( '[3] 使用者：角色條件看被編輯的使用者（author 有、管理員沒有）', isset( $us[ $K . 'u_text' ] ) && ! isset( $usa[ $K . 'u_text' ] ) );
	$t_ok( '[3] 使用者：電話標 pii、權杖標 secret 而且唯讀', true === ( $us[ $K . 'u_phone' ]['pii'] ?? null ) && true === ( $us[ $K . 'u_api_token' ]['secret'] ?? null ) && false === ( $us[ $K . 'u_api_token' ]['writable'] ?? null ) );
	$up_ = YSFieldRegistry::prepare( 'user', '', $t_u1, $uv );
	$uc  = [] === $up_['errors'] ? YSFieldRegistry::commit( 'user', '', $t_u1, $up_ ) : null;
	$t_cx_user( $t_u2, $user_raw, $uform );
	$diff = $t_cmp_meta( 'user', $t_u1, $t_u2, array_keys( $uform ) );
	$t_ok( '[3] 使用者：存的值跟使用者 meta box 的 sanitize_meta 一樣', true === $uc && [] === $diff, $t_fmsg( $up_ ) . ' ' . implode( '；', $diff ) );
	update_user_meta( $t_u1, $K . 'u_api_token', 'tok-ysmcp03-user' );
	$ug  = YSFieldRegistry::get( 'user', '', $t_u1, array_keys( $uv ) + [ 99 => $K . 'u_api_token' ] );
	$ugp = YSFieldRegistry::get( 'user', '', $t_u1, [ $K . 'u_phone', $K . 'u_api_token' ], [ 'include_pii' => true ] );
	$t_ok( '[3] 使用者讀回：checkbox key 陣列、日期；個資預設遮蔽、秘密一律遮蔽', [ 'b' ] === $ug[ $K . 'u_check' ] && '2026-12-08' === $ug[ $K . 'u_day' ] && false === strpos( $t_json( $ug ), '0911222333' ) && '0911222333' === ( $ugp[ $K . 'u_phone' ] ?? '' ) && false === strpos( $t_json( $ugp ), 'tok-ysmcp03' ), $t_json( [ $ug, $ugp ] ) );
	$ua = YSFieldRegistry::prepare( 'user', '', $t_admin, [ $K . 'u_text' => 'x' ] );
	$t_ok( '[3] 使用者：條件不符（管理員不是 author）不能寫', $t_ferr( $ua, $K . 'u_text', 'ys_mcp_fields_unknown' ), $t_fmsg( $ua ) );

	/* ───── 4 CCT（暫時內容類型） ───── */
	$cslug = $OPT_TAG . '_' . $R;
	if ( ! class_exists( '\Jet_Engine\Modules\Custom_Content_Types\Factory' ) ) {
		// 網站上還沒有任何 CCT 時 JetEngine 不載入這幾個類別（manager::register_instances 才 require）。
		$t_cct_mod = \Jet_Engine\Modules\Custom_Content_Types\Module::instance();
		require_once $t_cct_mod->module_path( 'single-item-factory.php' );
		require_once $t_cct_mod->module_path( 'factory.php' );
		require_once $t_cct_mod->module_path( 'type-pages.php' );
	}
	$t_tc = new \Jet_Engine\Modules\Custom_Content_Types\Factory(
		[
			'slug'                => $cslug,
			'name'                => $T . ' 測試類型',
			'capability'          => 'manage_options',
			'has_single'          => false,
			'rest_get_enabled'    => false,
			'rest_put_enabled'    => false,
			'rest_post_enabled'   => false,
			'rest_delete_enabled' => false,
		],
		[
			[ 'title' => '標題', 'name' => 'title', 'object_type' => 'field', 'type' => 'text', 'is_required' => true ],
			[ 'title' => '日期', 'name' => 'event_date', 'object_type' => 'field', 'type' => 'date' ],
			[ 'title' => '來源', 'name' => 'source', 'object_type' => 'field', 'type' => 'text' ],
			[ 'title' => '連結', 'name' => 'link', 'object_type' => 'field', 'type' => 'text' ],
			[ 'title' => '圖', 'name' => 'img', 'object_type' => 'field', 'type' => 'media' ],
			[ 'title' => '標籤', 'name' => 'tags', 'object_type' => 'field', 'type' => 'checkbox', 'is_array' => true, 'options_source' => 'manual', 'options' => $abc ],
			[ 'title' => '旗標', 'name' => 'flags', 'object_type' => 'field', 'type' => 'checkbox', 'options_source' => 'manual', 'options' => $t_opts( [ 'x' => 'X', 'y' => 'Y' ] ) ],
			[ 'title' => '圖庫', 'name' => 'pics', 'object_type' => 'field', 'type' => 'gallery' ],
			[
				'title'           => '列',
				'name'            => 'slides',
				'object_type'     => 'field',
				'type'            => 'repeater',
				'repeater-fields' => [
					[ 'title' => '名稱', 'name' => 'label', 'type' => 'text' ],
					[ 'title' => '圖', 'name' => 'pic', 'type' => 'media', 'value_format' => 'url' ],
				],
			],
			[ 'title' => '啟用', 'name' => 'enabled', 'object_type' => 'field', 'type' => 'switcher' ],
			[ 'title' => '數量', 'name' => 'amount', 'object_type' => 'field', 'type' => 'number' ],
			[ 'title' => '日', 'name' => 'day', 'object_type' => 'field', 'type' => 'date', 'is_timestamp' => true ],
			[ 'title' => '說明', 'name' => 'body', 'object_type' => 'field', 'type' => 'wysiwyg' ],
			[ 'title' => 'Email', 'name' => 'contact_email', 'object_type' => 'field', 'type' => 'text' ],
			[ 'title' => '電話', 'name' => 'phone', 'object_type' => 'field', 'type' => 'text' ],
			[ 'title' => '姓名', 'name' => 'person', 'object_type' => 'field', 'type' => 'text' ],
			[ 'title' => '權杖', 'name' => 'api_token', 'object_type' => 'field', 'type' => 'text' ],
			[ 'title' => '時刻', 'name' => 'at_time', 'object_type' => 'field', 'type' => 'time', 'is_timestamp' => true ],
		],
		0
	);
	$t_tc->db->create_table();
	$t_mgr->register_instance( $cslug, $t_tc );
	$t_tc_table = (string) $t_tc->db->table();
	$t_ok( '[4] 暫時資料表建好', $t_tc_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t_tc_table ) ), $t_tc_table ); // phpcs:ignore WordPress.DB
	$t_raw   = static fn( int $id ): ?array => $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t_tc_table} WHERE _ID = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
	$t_count = static fn( string $like ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_tc_table} WHERE title LIKE %s", $wpdb->esc_like( $like ) . '%' ) ); // phpcs:ignore WordPress.DB

	$r  = $t_run( $A['cct-list'], [ 'cct' => $cslug ] );
	$ct = is_array( $r ) ? ( $r['content_types'][0] ?? null ) : null;
	$fm = [];
	foreach ( (array) ( $ct['fields'] ?? [] ) as $f ) {
		$fm[ $f['name'] ] = $f;
	}
	$t_ok( '[4] cct-list：欄位、筆數 0、需要的能力', is_array( $ct ) && $cslug === $ct['slug'] && 0 === (int) $ct['count'] && 'manage_options' === $ct['capability'] && isset( $fm['title'], $fm['slides'], $fm['at_time'] ), $t_msg( $r ) );
	$t_ok( '[4] cct-list：img 是 media（存 id）、link 標成網址、都能寫', 'media' === ( $fm['img']['type'] ?? '' ) && 'id' === ( $fm['img']['value_format'] ?? '' ) && true === ( $fm['link']['url'] ?? null ) && true === ( $fm['img']['writable'] ?? null ) );
	$t_ok( '[4] cct-list：pii（Email、電話、姓名）、secret（權杖，不能寫）、存時間戳的時間欄位不能寫', true === ( $fm['contact_email']['pii'] ?? null ) && true === ( $fm['phone']['pii'] ?? null ) && true === ( $fm['person']['pii'] ?? null ) && false === ( $fm['title']['pii'] ?? null ) && true === ( $fm['api_token']['secret'] ?? null ) && false === ( $fm['api_token']['writable'] ?? null ) && false === ( $fm['at_time']['writable'] ?? null ) );
	$r = $t_run( $A['cct-list'], [ 'cct' => 'ysmcp03_nope' ] );
	$t_ok( '[4] cct-list：指定不存在的 CCT 回錯', $t_err_has( $r, 'ys_mcp_jet_cct_not_found' ), $t_msg( $r ) );

	$hk = [
		'created' => 0,
		'updated' => 0,
		'update'  => 0,
		'delete'  => 0,
	];
	$t_add( 'jet-engine/custom-content-types/created-item/' . $cslug, static function () use ( &$hk ) { ++$hk['created']; }, 10, 0 );
	$t_add( 'jet-engine/custom-content-types/updated-item/' . $cslug, static function () use ( &$hk ) { ++$hk['updated']; }, 10, 0 );
	$t_add( 'jet-engine/custom-content-types/update-item/' . $cslug, static function () use ( &$hk ) { ++$hk['update']; }, 10, 0 );
	$t_add( 'jet-engine/custom-content-types/delete-item/' . $cslug, static function () use ( &$hk ) { ++$hk['delete']; }, 10, 0 );

	$new = [
		'cct'    => $cslug,
		'status' => 'draft',
		'fields' => [
			'title'      => $T . '-新增',
			'event_date' => '2026-12-08',
			'source'     => $T . '-來源',
			'link'       => 'https://example.com/' . $T,
			'img'        => $t_att1,
		],
	];
	$c   = $t_run( $A['cct-item-save'], $new );
	$id1 = (int) ( is_array( $c ) ? ( $c['item']['_ID'] ?? 0 ) : 0 );
	$db1 = $id1 > 0 ? $t_raw( $id1 ) : null;
	$t_ok( '[4] 新增：回 created、讀回欄位、狀態 draft、圖片附網址', is_array( $c ) && 'created' === $c['action'] && $id1 > 0 && $T . '-新增' === $c['item']['fields']['title'] && (string) $t_att1 === (string) $c['item']['fields']['img'] && 'draft' === $c['item']['cct_status'] && $t_att1 === (int) ( $c['item']['media'][0]['attachment_id'] ?? 0 ) && $t_url1 === ( $c['item']['media'][0]['url'] ?? '' ), $t_msg( $c ) );
	$t_ok( '[4] 新增：資料庫讀回（img 存附件 id、作者是目前帳號）', is_array( $db1 ) && (string) $t_att1 === (string) $db1['img'] && 'https://example.com/' . $T === $db1['link'] && $t_admin === (int) $db1['cct_author_id'] );
	$t_ok( '[4] 新增：觸發 JetEngine 的 created-item 與 updated-item hook', 1 === $hk['created'] && 1 === $hk['updated'], $t_json( $hk ) );
	$mod1 = (string) ( $db1['cct_modified'] ?? '' );
	$u    = $t_run( $A['cct-item-save'], [ 'cct' => $cslug, 'item_id' => $id1, 'expected_modified' => $mod1, 'fields' => [ 'title' => $T . '-改過', 'img' => $t_att2 ] ] );
	$db1  = $t_raw( $id1 );
	$t_ok( '[4] 修改：只改給的欄位、其他不變、狀態不變', is_array( $u ) && 'updated' === $u['action'] && $T . '-改過' === $db1['title'] && (string) $t_att2 === (string) $db1['img'] && $T . '-來源' === $db1['source'] && 'draft' === $db1['cct_status'], $t_msg( $u ) );
	$t_ok( '[4] 修改：觸發 update-item 與 updated-item hook', 1 === $hk['update'] && 2 === $hk['updated'], $t_json( $hk ) );
	$s = $t_run( $A['cct-item-save'], [ 'cct' => $cslug, 'item_id' => $id1, 'expected_modified' => '2000-01-01 00:00:00', 'fields' => [ 'title' => $T . '-不該寫入' ] ] );
	$t_ok( '[4] 樂觀鎖過期：拒絕、沒寫入', $t_err_has( $s, 'ys_mcp_jet_stale' ) && $T . '-改過' === $t_raw( $id1 )['title'], $t_msg( $s ) );
	$s = $t_run( $A['cct-item-save'], [ 'cct' => $cslug, 'item_id' => $id1, 'fields' => [ 'title' => 'x' ] ] );
	$t_ok( '[4] 修改沒帶鎖：拒絕', $t_err_has( $s, 'ys_mcp_jet_expected_modified_required' ), $t_msg( $s ) );
	$s = $t_run( $A['cct-item-save'], [ 'cct' => $cslug, 'item_id' => 999999999, 'expected_modified' => '2000-01-01 00:00:00', 'fields' => [ 'title' => 'x' ] ] );
	$t_ok( '[4] 修改不存在的資料：拒絕', $t_err_has( $s, 'ys_mcp_jet_item_not_found' ), $t_msg( $s ) );

	$before = $t_count( $T );
	$bad    = [
		'未知欄位'          => [ [ 'nope' => 'x' ], 'nope' ],
		'系統欄位'          => [ [ 'cct_author_id' => 1 ], '系統欄位' ],
		'網址格式（一般字）'     => [ [ 'link' => 'not a url' ], 'link' ],
		'網址格式（ftp）'     => [ [ 'link' => 'ftp://example.com/x' ], 'link' ],
		'javascript: 網址' => [ [ 'link' => 'javascript:alert(1)' ], 'link' ],
		'文字有 script'     => [ [ 'title' => '<script>alert(1)</script>' ], '不安全' ],
		'on* 屬性'         => [ [ 'source' => '<img src=x onerror=alert(1)>' ], '不安全' ],
		'圖片不存在'          => [ [ 'img' => 999999999 ], '不能用' ],
		'附件不是圖片'         => [ [ 'img' => $t_txt ], '不能用' ],
		'圖片不是 ID'        => [ [ 'img' => 'abc' ], '附件 ID' ],
		'文字欄位給陣列'        => [ [ 'title' => [ 'a' ] ], '要是字串' ],
	];
	foreach ( $bad as $label => [ $fields, $needle ] ) {
		$in = [
			'cct'    => $cslug,
			'fields' => array_merge( [ 'title' => $T . '-拒絕' ], $fields ),
		];
		$v  = $t_val( $A['cct-item-save'], $in );
		$x  = $t_run( $A['cct-item-save'], $in );
		$t_ok( '[4] 拒絕（' . $label . '）：ys_validate 與執行都擋、沒寫入', $t_err_has( $v, 'ys_mcp_jet_invalid_fields', $needle ) && $t_err_has( $x, 'ys_mcp_jet_invalid_fields', $needle ) && $before === $t_count( $T ), $t_msg( $v ) );
	}
	$v = $t_val( $A['cct-item-save'], [ 'cct' => $cslug, 'fields' => [] ] );
	$t_ok( '[4] 拒絕（新增沒給欄位）', $t_err_has( $v, 'ys_mcp_jet_no_fields' ), $t_msg( $v ) );
	$x = $t_run( $A['cct-item-save'], [ 'cct' => $cslug, 'status' => 'trash', 'fields' => [ 'title' => $T . '-x' ] ] );
	$t_ok( '[4] 拒絕（狀態不在 enum）：schema 擋', is_wp_error( $x ) && $before === $t_count( $T ), $t_msg( $x ) );
	$x = $t_run( $A['cct-item-save'], [ 'cct' => 'Bad Slug', 'fields' => [ 'title' => $T . '-x' ] ] );
	$t_ok( '[4] 拒絕（CCT 代稱格式）：schema 擋', is_wp_error( $x ), $t_msg( $x ) );
	$v = $t_val( $A['cct-item-save'], [ 'cct' => 'ysmcp03_nope', 'fields' => [ 'title' => 'x' ] ] );
	$t_ok( '[4] 拒絕（CCT 不存在）', $t_err_has( $v, 'ys_mcp_jet_cct_not_found' ), $t_msg( $v ) );

	$cur = (string) $t_raw( $id1 )['cct_modified'];
	$p   = $t_pre( $A['cct-item-save'], [ 'cct' => $cslug, 'item_id' => $id1, 'expected_modified' => $cur, 'fields' => [ 'img' => $t_att1, 'title' => $T . '-預覽' ] ] );
	$pj  = is_array( $p ) ? $t_json( $p ) : '';
	$t_ok( '[4] 預覽（修改）：summary、每欄前→後、圖片附縮圖網址', is_array( $p ) && false !== mb_strpos( (string) $p['summary'], '修改' ) && false !== strpos( $pj, '→' ) && false !== strpos( $pj, $t_thumb1 ) && false !== mb_strpos( $pj, $T . '-預覽' ), mb_substr( $pj, 0, 500 ) );
	$p = $t_pre( $A['cct-item-save'], $new );
	$t_ok( '[4] 預覽（新增）', is_array( $p ) && false !== mb_strpos( (string) $p['summary'], '新增' ) && count( (array) $p['rows'] ) >= 5, $t_msg( $p ) );
	$p = $t_pre( $A['cct-item-save'], [ 'cct' => $cslug, 'fields' => [ 'nope' => 1 ] ] );
	$t_ok( '[4] 預覽：輸入不合法回錯誤', is_wp_error( $p ), $t_msg( $p ) );

	// 讀回不一致（別的程式在 JetEngine 的 item-to-update filter 改了值）：還原、回錯。
	$tamper = static function ( $item ) use ( $T ) {
		if ( isset( $item['title'] ) && is_string( $item['title'] ) && false !== mb_strpos( $item['title'], $T . '-竄改' ) ) {
			$item['title'] .= '-X';
		}
		return $item;
	};
	$t_add( 'jet-engine/custom-content-types/item-to-update', $tamper, 10, 1 );
	$cur = (string) $t_raw( $id1 )['cct_modified'];
	$m1  = $t_run( $A['cct-item-save'], [ 'cct' => $cslug, 'item_id' => $id1, 'expected_modified' => $cur, 'fields' => [ 'title' => $T . '-竄改', 'source' => $T . '-竄改來源' ] ] );
	$db1 = $t_raw( $id1 );
	$t_ok( '[4] 讀回不一致（修改）：回錯、還原成寫入前的值', $t_err_has( $m1, 'ys_mcp_jet_readback_mismatch' ) && $T . '-改過' === $db1['title'] && $T . '-來源' === $db1['source'], $t_msg( $m1 ) . ' / ' . $db1['title'] );
	$del0 = $hk['delete'];
	$m2   = $t_run( $A['cct-item-save'], [ 'cct' => $cslug, 'fields' => [ 'title' => $T . '-竄改新增' ] ] );
	$t_ok( '[4] 讀回不一致（新增）：回錯、用 JetEngine 的刪除把新增的那筆刪掉', $t_err_has( $m2, 'ys_mcp_jet_readback_mismatch' ) && 0 === $t_count( $T . '-竄改新增' ) && $del0 + 1 === $hk['delete'], $t_msg( $m2 ) );
	$t_remove( 'jet-engine/custom-content-types/item-to-update', $tamper, 10 );

	$st = $t_run( $A['cct-item-save'], [ 'cct' => $cslug, 'item_id' => $id1, 'expected_modified' => (string) $t_raw( $id1 )['cct_modified'], 'status' => 'publish' ] );
	$t_ok( '[4] 只改狀態（draft → publish）', is_array( $st ) && 'publish' === $t_raw( $id1 )['cct_status'], $t_msg( $st ) );

	// 讀取：分頁、ids、狀態、每筆的鍵。
	$t_run( $A['cct-item-save'], [ 'cct' => $cslug, 'status' => 'draft', 'fields' => [ 'title' => $T . '-第二筆' ] ] );
	$r     = $t_run( $A['cct-items-list'], [ 'cct' => $cslug, 'search' => $T, 'per_page' => 50 ] );
	$items = is_array( $r ) ? (array) ( $r['items'] ?? [] ) : [];
	$keys  = isset( $items[0] ) ? array_keys( $items[0] ) : [];
	sort( $keys );
	$t_ok( '[4] items-list：關鍵字找到 2 筆；每筆只有 _ID、狀態、作者 id、時間、hash、fields、media', 2 === count( $items ) && [ '_ID', 'cct_author_id', 'cct_created', 'cct_modified', 'cct_status', 'fields', 'hash', 'media' ] === $keys && is_int( $items[0]['cct_author_id'] ?? null ), $t_msg( $r ) );
	$r1 = $t_run( $A['cct-items-list'], [ 'cct' => $cslug, 'per_page' => 1 ] );
	$t_ok( '[4] items-list：分頁（per_page 1 → has_more、total）', is_array( $r1 ) && 1 === count( (array) $r1['items'] ) && true === $r1['has_more'] && 2 === (int) $r1['total'], $t_msg( $r1 ) );
	$r2 = $t_run( $A['cct-items-list'], [ 'cct' => $cslug, 'ids' => [ $id1 ] ] );
	$t_ok( '[4] items-list：ids 篩選', is_array( $r2 ) && 1 === count( (array) $r2['items'] ) && $id1 === (int) $r2['items'][0]['_ID'], $t_msg( $r2 ) );
	$r3 = $t_run( $A['cct-items-list'], [ 'cct' => $cslug, 'status' => 'draft' ] );
	$t_ok( '[4] items-list：狀態篩選（draft 只有第二筆）', is_array( $r3 ) && 1 === count( (array) $r3['items'] ) && 'draft' === $r3['items'][0]['cct_status'], $t_msg( $r3 ) );

	$cur = (string) $t_raw( $id1 )['cct_modified'];
	$p   = $t_pre( $A['cct-item-delete'], [ 'cct' => $cslug, 'item_id' => $id1, 'expected_modified' => $cur ] );
	$pj  = is_array( $p ) ? $t_json( $p ) : '';
	$t_ok( '[4] 刪除預覽：列內容、警告不能復原', is_array( $p ) && false !== mb_strpos( $pj, $T . '-改過' ) && [] !== (array) $p['warnings'], mb_substr( $pj, 0, 400 ) );
	$d = $t_run( $A['cct-item-delete'], [ 'cct' => $cslug, 'item_id' => $id1, 'expected_modified' => '2000-01-01 00:00:00' ] );
	$t_ok( '[4] 刪除樂觀鎖過期：拒絕、沒刪', $t_err_has( $d, 'ys_mcp_jet_stale' ) && null !== $t_raw( $id1 ), $t_msg( $d ) );
	$del0 = $hk['delete'];
	$d    = $t_run( $A['cct-item-delete'], [ 'cct' => $cslug, 'item_id' => $id1, 'expected_modified' => $cur ] );
	$t_ok( '[4] 刪除：資料庫沒有了、觸發 delete-item hook、回刪掉前的內容', is_array( $d ) && true === $d['deleted'] && null === $t_raw( $id1 ) && $del0 + 1 === $hk['delete'] && $T . '-改過' === ( $d['deleted_item']['fields']['title'] ?? '' ), $t_msg( $d ) );
	$d = $t_run( $A['cct-item-delete'], [ 'cct' => $cslug, 'item_id' => $id1, 'expected_modified' => $cur ] );
	$t_ok( '[4] 刪除不存在的資料：拒絕', $t_err_has( $d, 'ys_mcp_jet_item_not_found' ), $t_msg( $d ) );

	// 各欄位類型的存法。
	$tcr = $t_run(
		$A['cct-item-save'],
		[
			'cct'    => $cslug,
			'fields' => [
				'title'   => $T . '-類型',
				'tags'    => [ 'a', 'c' ],
				'flags'   => [ 'y' ],
				'pics'    => [ $t_att1, $t_att2 ],
				'slides'  => [
					[
						'label' => '一',
						'pic'   => $t_att1,
					],
					[ 'label' => '二' ],
				],
				'enabled' => true,
				'amount'  => 7,
				'day'     => '2026-12-08',
				'body'    => '<p>內容</p>',
			],
		]
	);
	$tid = (int) ( is_array( $tcr ) ? ( $tcr['item']['_ID'] ?? 0 ) : 0 );
	$row = $tid > 0 ? YSJetEnv::cct_item( $t_tc, $tid ) : null;
	$day = (string) apply_filters( 'jet-engine/custom-content-types/strtotime', strtotime( '2026-12-08' ), '2026-12-08' );
	$t_ok(
		'[4] 新增：checkbox（陣列與對照表）、圖庫、repeater（item-N、圖片存網址）、開關、數字、timestamp 日期、wysiwyg 照 JetEngine 存',
		is_array( $row ) && [ 'a', 'c' ] === $row['tags'] && [ 'x' => 'false', 'y' => 'true' ] === $row['flags'] && $t_att1 . ',' . $t_att2 === $row['pics']
			&& YSJetFields::same( [ 'item-0' => [ 'label' => '一', 'pic' => $t_url1 ], 'item-1' => [ 'label' => '二', 'pic' => null ] ], $row['slides'] )
			&& 'true' === $row['enabled'] && '7' === (string) $row['amount'] && $day === (string) $row['day'] && jet_engine_sanitize_wysiwyg( '<p>內容</p>' ) === $row['body'],
		$t_msg( $tcr ) . ' row=' . $t_json( $row )
	);
	$tl    = $t_run( $A['cct-items-list'], [ 'cct' => $cslug, 'ids' => [ $tid ] ] );
	$paths = is_array( $tl ) ? array_column( (array) ( $tl['items'][0]['media'] ?? [] ), 'path' ) : [];
	$t_ok( '[4] items-list：圖庫兩張與 repeater 裡的圖都附網址', [ 'pics.0', 'pics.1', 'slides.item-0.pic' ] === $paths, $t_json( $paths ) );
	$tu2  = $t_run( $A['cct-item-save'], [ 'cct' => $cslug, 'item_id' => $tid, 'expected_modified' => (string) ( $row['cct_modified'] ?? '' ), 'fields' => [ 'slides' => [ [ 'label' => '只剩一項' ] ] ] ] );
	$row2 = YSJetEnv::cct_item( $t_tc, $tid );
	$t_ok( '[4] 修改 repeater：整份取代、其他欄位不變', is_array( $tu2 ) && is_array( $row2 ) && [ 'item-0' ] === array_keys( (array) $row2['slides'] ) && '只剩一項' === $row2['slides']['item-0']['label'] && [ 'a', 'c' ] === $row2['tags'], $t_msg( $tu2 ) );
	$bad = [
		'必填沒給'            => [ [ 'tags' => [ 'a' ] ], '必填' ],
		'checkbox 不在選項'   => [ [ 'title' => 'x', 'tags' => [ 'd' ] ], '不是這個欄位的選項' ],
		'repeater 未知子欄位'   => [ [ 'title' => 'x', 'slides' => [ [ 'nope' => 1 ] ] ], 'nope' ],
		'repeater 圖不是圖'    => [ [ 'title' => 'x', 'slides' => [ [ 'pic' => $t_txt ] ] ], '不能用' ],
		'數字給文字'           => [ [ 'title' => 'x', 'amount' => 'abc' ], '數字' ],
		'日期格式'            => [ [ 'title' => 'x', 'day' => '12/08/2026' ], '日期' ],
		'wysiwyg 含 script' => [ [ 'title' => 'x', 'body' => '<p>a</p><script>x</script>' ], '不安全' ],
		'存時間戳的時間欄位'       => [ [ 'title' => 'x', 'at_time' => '10:30' ], '時間戳' ],
		'秘密欄位'            => [ [ 'title' => 'x', 'api_token' => 'new' ], 'api_token' ],
	];
	foreach ( $bad as $label => [ $fields, $needle ] ) {
		$v = $t_val( $A['cct-item-save'], [ 'cct' => $cslug, 'fields' => $fields ] );
		$t_ok( '[4] 拒絕（' . $label . '）', $t_err_has( $v, 'ys_mcp_jet_invalid_fields', $needle ), $t_msg( $v ) );
	}
	$xss = [
		'details ontoggle'      => [ 'body', '<details/open/ontoggle=alert(1)>x</details>' ],
		'img 屬性黏在一起'          => [ 'body', '<img src="x"onerror=alert(1)>' ],
		'實體編碼的 javascript:'   => [ 'body', '<a href="jav&#x61;script:alert(1)">x</a>' ],
		'tab 拆開的 javascript:'  => [ 'body', "<a href=\"java\tscript:alert(1)\">x</a>" ],
		'svg 包 script'         => [ 'body', '<svg><script>alert(1)</script></svg>' ],
		'iframe srcdoc'        => [ 'body', '<iframe srcdoc="x"></iframe>' ],
		'一般文字有 <'             => [ 'title', 'a <b>bold</b>' ],
		'一般文字實體編碼 javascript:' => [ 'title', 'jav&#x61;script:alert(1)' ],
		'repeater 子欄位文字有 <'    => [ 'slides', [ [ 'label' => '<i>x</i>' ] ] ],
	];
	foreach ( $xss as $label => [ $f, $val ] ) {
		$v = $t_val( $A['cct-item-save'], [ 'cct' => $cslug, 'fields' => array_merge( [ 'title' => $T . '-xss' ], [ $f => $val ] ) ] );
		$t_ok( '[4] 不安全 HTML 拒絕（' . $label . '）', $t_err_has( $v, 'ys_mcp_jet_invalid_fields' ) && ( false !== mb_strpos( $v->get_error_message(), '不安全' ) ), $t_msg( $v ) );
	}
	$v = $t_val( $A['cct-item-save'], [ 'cct' => $cslug, 'fields' => [ 'title' => 'A & B > C', 'body' => '<p>段落 <strong>粗</strong> <a href="https://example.com/?a=1&amp;b=2">連結</a><img src="https://example.com/x.png" alt="x"></p>' ] ] );
	$t_ok( '[4] 正常的文字與 HTML 照收', true === $v, $t_msg( $v ) );
	// 1.4.0 第五次審查 F1：text、textarea（含 repeater 子欄位）與其他存字串的欄位也不收會讀資料的短代碼（以前只有 wysiwyg 過 YSHtmlGuard）。
	$sc_opt = '[jet_engine component="option" page="ysmcp03j-none" field="ysmcp03j_none"]';
	$sc_bad = [
		'text 寫 [jet_engine …]'          => [ 'source' => $sc_opt ],
		'text 開頭是名稱 jet_engine …]'      => [ 'source' => 'jet_engine component=option page=ysmcp03j-none field=ysmcp03j_none]' ],
		'text 結尾單獨一個 ['               => [ 'source' => $T . ' 價格 [' ],
		'repeater 子欄位 text 寫 [acf …]'   => [ 'slides' => [ [ 'label' => '[acf field="ysmcp03j_x" post_id="option"]' ] ] ],
	];
	$sc_count = $t_count( $T );
	foreach ( $sc_bad as $label => $fields ) {
		$in = [
			'cct'    => $cslug,
			'fields' => array_merge( [ 'title' => $T . '-短代碼' ], $fields ),
		];
		$v  = $t_val( $A['cct-item-save'], $in );
		$x  = $t_run( $A['cct-item-save'], $in );
		$t_ok( '[4] F1 短代碼拒絕（' . $label . '）：ys_validate 與執行都回 ys_mcp_data_shortcode、沒寫入（舊版寫得進去）', $t_err_has( $v, 'ys_mcp_data_shortcode' ) && $t_err_has( $x, 'ys_mcp_data_shortcode' ) && $sc_count === $t_count( $T ), $t_msg( $v ) );
		if ( $sc_count !== $t_count( $T ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$t_tc_table} WHERE title = %s", $T . '-短代碼' ) ); // phpcs:ignore WordPress.DB -- 舊版寫進去了：刪掉。
		}
	}
	// 其他存字串的欄位（直接呼叫 prepare）：textarea、iconpicker、可自訂值的 radio、可自訂值的 checkbox（存成「選項 => true」，鍵也看）。
	YSJetFields::html_begin( [], [] );
	$sc_direct = [
		'textarea'            => YSJetFields::prepare( [ 'name' => 'ta', 'type' => 'textarea' ], "說明\n" . $sc_opt, 'ta' ),
		'iconpicker'          => YSJetFields::prepare( [ 'name' => 'ic', 'type' => 'iconpicker' ], 'acf field=ysmcp03j_x post_id=option]', 'ic' ),
		'radio 自訂值'           => YSJetFields::prepare( [ 'name' => 'ra', 'type' => 'radio', 'allow_custom' => true, 'options' => $t_opts( [ 'a' => 'A' ] ) ], '[acf field=ysmcp03j_x post_id=option]', 'ra' ),
		'checkbox 自訂值（鍵）'     => YSJetFields::prepare( [ 'name' => 'cb', 'type' => 'checkbox', 'allow_custom' => true, 'options' => $t_opts( [ 'a' => 'A' ] ) ], [ 'a', $sc_opt ], 'cb' ),
	];
	$sc_miss = array_keys( array_filter( $sc_direct, static fn( $r ) => ! ( is_wp_error( $r ) && 'ys_mcp_data_shortcode' === $r->get_error_code() ) ) );
	$sc_ok   = YSJetFields::prepare( [ 'name' => 'ta', 'type' => 'textarea' ], "價格 [ 元\nACF 教學", 'ta' );
	$t_ok( '[4] F1 prepare：textarea、iconpicker、可自訂的 radio 與 checkbox 有短代碼 → ys_mcp_data_shortcode；「價格 [ 元」「ACF 教學」照收', [] === $sc_miss && is_string( $sc_ok ), $t_json( [ $sc_miss, is_wp_error( $sc_ok ) ? $sc_ok->get_error_code() : $sc_ok ] ) );
	// 舊值本來就有的照收並警告，改成別的短代碼就擋。
	$sc_new = $t_run( $A['cct-item-save'], [ 'cct' => $cslug, 'fields' => [ 'title' => $T . '-舊短代碼' ] ] );
	$sc_id  = (int) ( is_array( $sc_new ) ? ( $sc_new['item']['_ID'] ?? 0 ) : 0 );
	if ( $sc_id > 0 ) {
		$sc_old = '[acf field="ysmcp03j_old" post_id="option"]';
		$wpdb->update( $t_tc_table, [ 'source' => $sc_old ], [ '_ID' => $sc_id ] ); // phpcs:ignore WordPress.DB
		$sc_mod = (string) $t_raw( $sc_id )['cct_modified'];
		$sc_in  = [ 'cct' => $cslug, 'item_id' => $sc_id, 'expected_modified' => $sc_mod, 'fields' => [ 'title' => $T . '-舊短代碼-改', 'source' => $sc_old ] ];
		$sc_p   = $t_pre( $A['cct-item-save'], $sc_in );
		$sc_v   = $t_val( $A['cct-item-save'], $sc_in );
		$sc_b   = $t_val( $A['cct-item-save'], [ 'cct' => $cslug, 'item_id' => $sc_id, 'expected_modified' => $sc_mod, 'fields' => [ 'source' => '[acf field="ysmcp03j_new" post_id="option"]' ] ] );
		$t_ok(
			'[4] F1 舊值本來就有的短代碼照收、預覽附警告；改成新的短代碼 → ys_mcp_data_shortcode',
			true === $sc_v && is_array( $sc_p ) && false !== mb_strpos( $t_json( $sc_p['warnings'] ?? [] ), '既有內容' ) && $t_err_has( $sc_b, 'ys_mcp_data_shortcode' ),
			$t_msg( $sc_v ) . ' / ' . $t_json( is_array( $sc_p ) ? ( $sc_p['warnings'] ?? [] ) : $sc_p ) . ' / ' . $t_msg( $sc_b )
		);
		$wpdb->delete( $t_tc_table, [ '_ID' => $sc_id ] ); // phpcs:ignore WordPress.DB
	} else {
		$t_ok( '[4] F1 舊值測項：建立暫時資料', false, $t_msg( $sc_new ) );
	}

	// 個資與秘密、readable filter。
	$pc9  = $t_run( $A['cct-item-save'], [ 'cct' => $cslug, 'fields' => [ 'title' => $T . '-pii' ] ] );
	$pid9 = (int) ( is_array( $pc9 ) ? ( $pc9['item']['_ID'] ?? 0 ) : 0 );
	$wpdb->update( $t_tc_table, [ 'contact_email' => 'ysmcp03-pii@example.invalid', 'phone' => '0912345678', 'person' => '王小明', 'api_token' => 'tok-ysmcp03-hidden' ], [ '_ID' => $pid9 ] ); // phpcs:ignore WordPress.DB
	$il = $t_run( $A['cct-items-list'], [ 'cct' => $cslug, 'ids' => [ $pid9 ] ] );
	$ij = $t_json( $il );
	$t_ok( '[4] items-list 預設遮個資與秘密', is_array( $il ) && false === strpos( $ij, 'ysmcp03-pii@' ) && false === strpos( $ij, '0912345678' ) && false === mb_strpos( $ij, '王小明' ) && false === strpos( $ij, 'tok-ysmcp03' ) && false !== strpos( $ij, 'masked' ), mb_substr( $ij, 0, 600 ) );
	$ip  = $t_run( $A['cct-items-list'], [ 'cct' => $cslug, 'ids' => [ $pid9 ], 'include_pii' => true ] );
	$ipj = $t_json( $ip );
	$t_ok( '[4] include_pii：管理員看得到個資、秘密照遮', is_array( $ip ) && false !== strpos( $ipj, 'ysmcp03-pii@' ) && false !== strpos( $ipj, '0912345678' ) && false === strpos( $ipj, 'tok-ysmcp03' ), mb_substr( $ipj, 0, 600 ) );
	$sr = $t_run( $A['cct-items-list'], [ 'cct' => $cslug, 'search' => '0912345678' ] );
	$sp = $t_run( $A['cct-items-list'], [ 'cct' => $cslug, 'search' => '0912345678', 'include_pii' => true ] );
	$t_ok( '[4] 搜尋：沒有 include_pii 不搜個資欄位，有才搜', is_array( $sr ) && [] === $sr['items'] && is_array( $sp ) && 1 === count( $sp['items'] ), $t_msg( $sr ) );
	$rf = static function ( $names, $kind, $slug ) use ( $cslug ) {
		return 'cct' === $kind && $cslug === $slug ? array_values( array_diff( (array) $names, [ 'phone' ] ) ) : $names;
	};
	$t_add( 'ys_mcp_jetengine_readable_fields', $rf, 10, 3 );
	$il = $t_run( $A['cct-items-list'], [ 'cct' => $cslug, 'ids' => [ $pid9 ], 'include_pii' => true ] );
	$lf = $t_run( $A['cct-list'], [ 'cct' => $cslug ] );
	$v  = $t_val( $A['cct-item-save'], [ 'cct' => $cslug, 'fields' => [ 'title' => 'x', 'phone' => '1' ] ] );
	$t_remove( 'ys_mcp_jetengine_readable_fields', $rf, 10 );
	$phone_def = is_array( $lf ) ? ( array_values( array_filter( (array) $lf['content_types'][0]['fields'], static fn( $f ) => 'phone' === $f['name'] ) )[0] ?? [] ) : [];
	$t_ok( '[4] filter ys_mcp_jetengine_readable_fields：限制的欄位讀不到、不給寫、清單標出', is_array( $il ) && ! array_key_exists( 'phone', (array) ( $il['items'][0]['fields'] ?? [ 'phone' => 1 ] ) ) && false === ( $phone_def['readable'] ?? null ) && $t_err_has( $v, 'ys_mcp_jet_invalid_fields', 'phone' ), $t_msg( $v ) );

	// 讀回不一致的還原：跟寫入前整列快照比（含沒送的欄位）。
	$t_tc->db->reset_found_items_cache();
	$snap = (array) $t_tc->db->get_item( $pid9 );
	$tam9 = static function ( $item ) use ( $T ) {
		if ( isset( $item['title'] ) && is_string( $item['title'] ) && false !== mb_strpos( $item['title'], $T . '-竄改9' ) ) {
			$item['title'] .= '-X';
		}
		return $item;
	};
	$t_add( 'jet-engine/custom-content-types/item-to-update', $tam9, 10, 1 );
	$m9 = $t_run( $A['cct-item-save'], [ 'cct' => $cslug, 'item_id' => $pid9, 'expected_modified' => (string) ( $snap['cct_modified'] ?? '' ), 'fields' => [ 'title' => $T . '-竄改9', 'tags' => [ 'b' ], 'day' => '2026-12-10', 'body' => '<p>改</p>' ] ] );
	$t_remove( 'jet-engine/custom-content-types/item-to-update', $tam9, 10 );
	$t_tc->db->reset_found_items_cache();
	$now9  = $t_tc->db->get_item( $pid9 );
	$same9 = is_array( $now9 );
	foreach ( [ 'title', 'tags', 'body', 'contact_email', 'phone', 'person', 'api_token', 'cct_status' ] as $col ) {
		$same9 = $same9 && YSJetFields::same( $snap[ $col ] ?? null, $now9[ $col ] ?? null );
	}
	$same9 = $same9 && (int) ( $snap['day'] ?? 0 ) === (int) ( $now9['day'] ?? 0 );
	$t_ok( '[4] 讀回不一致：還原後整列跟寫入前一樣、訊息說已改回', $t_err_has( $m9, 'ys_mcp_jet_readback_mismatch', '已改回' ) && $same9, $t_msg( $m9 ) );

	// 整列 hash 鎖（cct_modified 是 NULL 也能改、能刪）。
	$li = $t_run( $A['cct-items-list'], [ 'cct' => $cslug, 'ids' => [ $pid9 ] ] );
	$hh = (string) ( is_array( $li ) ? ( $li['items'][0]['hash'] ?? '' ) : '' );
	$s9 = $t_run( $A['cct-item-save'], [ 'cct' => $cslug, 'item_id' => $pid9, 'expected_hash' => $hh, 'fields' => [ 'source' => $T . '-src2' ] ] );
	$nh = (string) ( is_array( $s9 ) ? ( $s9['item']['hash'] ?? '' ) : '' );
	$t_ok( '[4] 只帶 expected_hash 就能改，回新的 hash', 1 === preg_match( '/^[a-f0-9]{32}$/', $hh ) && is_array( $s9 ) && $T . '-src2' === $t_raw( $pid9 )['source'] && '' !== $nh && $nh !== $hh, $t_msg( $s9 ) );
	$s9 = $t_run( $A['cct-item-save'], [ 'cct' => $cslug, 'item_id' => $pid9, 'expected_hash' => $hh, 'fields' => [ 'source' => $T . '-src3' ] ] );
	$t_ok( '[4] 舊 hash：拒絕', $t_err_has( $s9, 'ys_mcp_jet_stale' ) && $T . '-src2' === $t_raw( $pid9 )['source'], $t_msg( $s9 ) );
	$s9 = $t_run( $A['cct-item-save'], [ 'cct' => $cslug, 'item_id' => $pid9, 'expected_hash' => $nh, 'expected_modified' => '2000-01-01 00:00:00', 'fields' => [ 'source' => $T . '-src3' ] ] );
	$t_ok( '[4] 兩個鎖都給、其中一個不對：拒絕', $t_err_has( $s9, 'ys_mcp_jet_stale' ), $t_msg( $s9 ) );
	$wpdb->update( $t_tc_table, [ 'cct_modified' => null ], [ '_ID' => $pid9 ] ); // phpcs:ignore WordPress.DB
	$li = $t_run( $A['cct-items-list'], [ 'cct' => $cslug, 'ids' => [ $pid9 ] ] );
	$hn = (string) ( is_array( $li ) ? ( $li['items'][0]['hash'] ?? '' ) : '' );
	$s9 = $t_run( $A['cct-item-save'], [ 'cct' => $cslug, 'item_id' => $pid9, 'expected_hash' => $hn, 'fields' => [ 'source' => $T . '-src4' ] ] );
	$t_ok( '[4] cct_modified 是 NULL：用 hash 能改', '' !== $hn && is_array( $s9 ) && $T . '-src4' === $t_raw( $pid9 )['source'], $t_msg( $s9 ) );

	// 依輸入升級風險、唯讀守門。
	$hm = (string) $t_raw( $pid9 )['cct_modified'];
	$t_ok( '[4] risk_when：清空原本有值的欄位 → destructive', 'destructive' === $t_rw( $A['cct-item-save'], [ 'cct' => $cslug, 'item_id' => $pid9, 'expected_modified' => $hm, 'fields' => [ 'source' => '' ] ] ) );
	$t_ok( '[4] risk_when：改成別的值、新增 → 不升級', in_array( $t_rw( $A['cct-item-save'], [ 'cct' => $cslug, 'item_id' => $pid9, 'expected_modified' => $hm, 'fields' => [ 'source' => 'x' ] ] ), [ null, '' ], true ) && in_array( $t_rw( $A['cct-item-save'], [ 'cct' => $cslug, 'fields' => [ 'title' => 'x' ] ] ), [ null, '' ], true ) );
	$blocked = [];
	$cin     = [ 'cct' => $cslug, 'item_id' => $pid9, 'expected_modified' => $hm, 'fields' => [ 'source' => '' ] ];
	foreach ( [ [ 'cct-item-save', 'ys_validate', $cin ], [ 'cct-item-save', 'ys_preview', $cin ], [ 'cct-item-save', 'ys_risk_when', $cin ], [ 'cct-item-delete', 'ys_validate', [ 'cct' => $cslug, 'item_id' => $pid9, 'expected_modified' => $hm ] ], [ 'cct-item-delete', 'ys_preview', [ 'cct' => $cslug, 'item_id' => $pid9, 'expected_modified' => $hm ] ] ] as [ $short, $k, $in ] ) {
		$cb  = $t_meta( $A[ $short ], $k );
		$run = is_callable( $cb ) ? YSReadOnlyGuard::run( $cb, $in ) : [ 'blocked' => -1 ];
		if ( 0 !== (int) $run['blocked'] ) {
			$blocked[] = $short . ' ' . $k . '=' . $run['blocked'];
		}
	}
	$t_ok( '[4] CCT 的驗證、預覽、風險判斷在唯讀守門下擋下 0 次寫入', [] === $blocked, implode( '；', $blocked ) );
	$wpdb->update( $t_tc_table, [ 'cct_modified' => null ], [ '_ID' => $pid9 ] ); // phpcs:ignore WordPress.DB
	$li = $t_run( $A['cct-items-list'], [ 'cct' => $cslug, 'ids' => [ $pid9 ] ] );
	$hn = (string) ( is_array( $li ) ? ( $li['items'][0]['hash'] ?? '' ) : '' );
	$d9 = $t_run( $A['cct-item-delete'], [ 'cct' => $cslug, 'item_id' => $pid9, 'expected_hash' => $hn ] );
	$t_ok( '[4] cct_modified 是 NULL：用 hash 能刪', is_array( $d9 ) && null === $t_raw( $pid9 ), $t_msg( $d9 ) );

	/* ───── 5 選項頁 ───── */
	$hslug = $T . '-home';
	$t_ops->register_new_options_page(
		[
			'slug'             => $hslug,
			'labels'           => [ 'name' => $T . ' 首頁設定' ],
			'parent'           => '',
			'icon'             => '',
			'capability'       => 'manage_options',
			'position'         => null,
			'storage_type'     => 'default',
			'option_prefix'    => false,
			'autoload_option'  => false,
			'hide_field_names' => false,
			'fields'           => [
				[
					'title'           => '輪播',
					'name'            => 'slide',
					'object_type'     => 'field',
					'type'            => 'repeater',
					'repeater-fields' => [
						[ 'title' => '圖', 'name' => 'slide-image', 'type' => 'media' ],
						[ 'title' => '網址', 'name' => 'slide-url', 'type' => 'text' ],
					],
				],
				[ 'title' => '標語', 'name' => 'banner', 'object_type' => 'field', 'type' => 'text' ],
			],
		]
	);
	$t_pages[] = $hslug;
	$r  = $t_run( $A['options-pages-list'], [] );
	$hs = null;
	foreach ( (array) ( is_array( $r ) ? ( $r['pages'] ?? [] ) : [] ) as $pg ) {
		if ( $hslug === ( $pg['slug'] ?? '' ) ) {
			$hs = $pg;
		}
	}
	$slide = is_array( $hs ) ? ( $hs['fields'][0] ?? [] ) : [];
	$kids  = array_column( (array) ( $slide['fields'] ?? [] ), 'type', 'name' );
	$t_ok( '[5] options-pages-list：暫時頁（default 儲存、manage_options、option 名＝代稱）', is_array( $hs ) && 'default' === $hs['storage_type'] && 'manage_options' === $hs['capability'] && [ $hslug ] === $hs['option_names'], $t_msg( $hs ) );
	$t_ok( '[5] options-pages-list：slide 是 repeater，子欄位 slide-image（media）、slide-url（text）', 'slide' === ( $slide['name'] ?? '' ) && 'repeater' === ( $slide['type'] ?? '' ) && [ 'slide-image' => 'media', 'slide-url' => 'text' ] === $kids );
	$h_up = 0;
	$t_add( 'jet-engine/options-pages/updated/' . $hslug, static function () use ( &$h_up ) { ++$h_up; }, 10, 0 );
	$g0 = $t_run( $A['options-get'], [ 'page' => $hslug ] );
	$g0b = $t_run( $A['options-get'], [ 'page' => $hslug ] );
	$t_ok( '[5] options-get：values、hash（32 位十六進位、沒改就一樣）、media 陣列', is_array( $g0 ) && array_key_exists( 'slide', (array) $g0['values'] ) && 1 === preg_match( '/^[a-f0-9]{32}$/', (string) $g0['hash'] ) && is_array( $g0['media'] ) && is_array( $g0b ) && $g0['hash'] === $g0b['hash'], $t_msg( $g0 ) );
	$url_a = 'https://example.com/' . $T . '-a?x=1&y=2';
	$upd   = [
		'page'          => $hslug,
		'expected_hash' => (string) ( $g0['hash'] ?? '' ),
		'values'        => [
			'slide' => [
				[
					'slide-image' => $t_att1,
					'slide-url'   => $url_a,
				],
				[
					'slide-image' => $t_att2,
					'slide-url'   => '/' . $T . '-b/',
				],
				[ 'slide-url' => '' ],
			],
		],
	];
	$p  = $t_pre( $A['options-update'], $upd );
	$pj = is_array( $p ) ? $t_json( $p ) : '';
	$t_ok( '[5] 預覽：每一項一列、附縮圖網址、說明整份取代', is_array( $p ) && count( (array) $p['rows'] ) >= 3 && false !== mb_strpos( $pj, '第 1 項' ) && false !== strpos( $pj, $t_thumb1 ) && false !== mb_strpos( $pj, '整份取代' ), mb_substr( $pj, 0, 600 ) );
	$u   = $t_run( $A['options-update'], $upd );
	$raw = get_option( $hslug );
	$t_ok( '[5] 修改輪播：存成 item-0..2、圖片存附件 id 字串、網址照 JetEngine 過濾', is_array( $u ) && is_array( $raw ) && [ 'item-0', 'item-1', 'item-2' ] === array_keys( (array) $raw['slide'] ) && (string) $t_att1 === $raw['slide']['item-0']['slide-image'] && (string) $t_att2 === $raw['slide']['item-1']['slide-image'] && '' === $raw['slide']['item-2']['slide-image'] && wp_unslash( wp_kses_post( wp_slash( $url_a ) ) ) === wp_unslash( $raw['slide']['item-0']['slide-url'] ), $t_msg( $u ) . ' raw=' . $t_json( $raw['slide'] ?? null ) );
	$g1 = $t_run( $A['options-get'], [ 'page' => $hslug ] );
	$t_ok( '[5] 修改後 hash 變了、跟回傳的一樣；media 附網址與位置', is_array( $u ) && is_array( $g1 ) && $g0['hash'] !== $u['hash'] && $g1['hash'] === $u['hash'] && in_array( $t_url1, array_column( (array) $g1['media'], 'url' ), true ) && in_array( 'slide.item-0.slide-image', array_column( (array) $g1['media'], 'path' ), true ) );
	$t_ok( '[5] 觸發 JetEngine 的 options-pages/updated hook', 1 === $h_up, (string) $h_up );
	$s = $t_run( $A['options-update'], $upd );
	$t_ok( '[5] 樂觀鎖（舊 hash）：拒絕、沒寫入', $t_err_has( $s, 'ys_mcp_jet_stale' ) && is_array( $g1 ) && $g1['hash'] === ( $t_run( $A['options-get'], [ 'page' => $hslug ] )['hash'] ?? '' ), $t_msg( $s ) );
	$o = $t_run(
		$A['options-update'],
		[
			'page'          => $hslug,
			'expected_hash' => (string) ( $g1['hash'] ?? '' ),
			'values'        => [
				'slide' => [
					'item-9' => [
						'slide-image' => (string) $t_att1,
						'slide-url'   => '',
					],
					'item-5' => [
						'slide-image' => $t_att2,
						'slide-url'   => '/' . $T . '-c/',
					],
				],
			],
		]
	);
	$raw = get_option( $hslug );
	$t_ok( '[5] 物件形式（item-N 為鍵）照數字排序、重新編成 item-0、item-1', is_array( $o ) && [ 'item-0', 'item-1' ] === array_keys( (array) $raw['slide'] ) && (string) $t_att2 === $raw['slide']['item-0']['slide-image'], $t_msg( $o ) );
	$h2   = (string) ( is_array( $o ) ? $o['hash'] : '' );
	$base = [
		'page'          => $hslug,
		'expected_hash' => $h2,
	];
	$bad  = [
		'未知欄位'              => [ [ 'nope' => 1 ], 'nope' ],
		'未知子欄位'             => [ [ 'slide' => [ [ 'slide-title' => 'x' ] ] ], 'slide-title' ],
		'圖片不是圖片'            => [ [ 'slide' => [ [ 'slide-image' => $t_txt ] ] ], '不能用' ],
		'網址 javascript:'     => [ [ 'slide' => [ [ 'slide-url' => 'javascript:alert(1)' ] ] ], 'slide-url' ],
		'網址 ftp'            => [ [ 'slide' => [ [ 'slide-url' => 'ftp://example.com/' ] ] ], 'slide-url' ],
		'repeater 不是陣列'     => [ [ 'slide' => 'abc' ], '物件陣列' ],
		'repeater 項目不是物件'   => [ [ 'slide' => [ [ 'a', 'b' ] ] ], '要是物件' ],
		'repeater 鍵不是 item-N' => [ [ 'slide' => [ 'x' => [ 'slide-url' => '' ] ] ], 'item-' ],
		'repeater 重複的數字鍵'    => [ [ 'slide' => [ 'item-1' => [ 'slide-url' => '/a/' ], 'item-01' => [ 'slide-url' => '/b/' ] ] ], '重複' ],
		'repeater 超過 100 項'   => [ [ 'slide' => array_fill( 0, 101, [ 'slide-url' => '' ] ) ], '100' ],
		'文字有 <'             => [ [ 'banner' => '<b>x</b>' ], 'banner' ],
	];
	foreach ( $bad as $label => [ $values, $needle ] ) {
		$v = $t_val( $A['options-update'], $base + [ 'values' => $values ] );
		$t_ok( '[5] 拒絕（' . $label . '）', $t_err_has( $v, 'ys_mcp_jet_invalid_fields', $needle ), $t_msg( $v ) );
	}
	$x = $t_run( $A['options-update'], $base + [ 'values' => [] ] );
	$t_ok( '[5] 拒絕（values 空的）：schema 擋', is_wp_error( $x ), $t_msg( $x ) );
	$x = $t_run( $A['options-update'], [ 'page' => $hslug, 'expected_hash' => 'abc', 'values' => [ 'slide' => [] ] ] );
	$t_ok( '[5] 拒絕（hash 格式）：schema 擋', is_wp_error( $x ), $t_msg( $x ) );
	$v = $t_val( $A['options-update'], [ 'page' => 'ysmcp03-nope', 'expected_hash' => $h2, 'values' => [ 'slide' => [] ] ] );
	$t_ok( '[5] 拒絕（選項頁不存在）', $t_err_has( $v, 'ys_mcp_jet_page_not_found' ), $t_msg( $v ) );
	$t_ok( '[5] risk_when：項目變少 → destructive；數目不變只改網址 → 不升級；清空原本有值的網址 → destructive', 'destructive' === $t_rw( $A['options-update'], $base + [ 'values' => [ 'slide' => [ [ 'slide-url' => '/x/' ] ] ] ] ) && in_array( $t_rw( $A['options-update'], $base + [ 'values' => [ 'slide' => [ [ 'slide-image' => $t_att2, 'slide-url' => '/x1/' ], [ 'slide-image' => $t_att1, 'slide-url' => '/x2/' ] ] ] ] ), [ null, '' ], true ) && 'destructive' === $t_rw( $A['options-update'], $base + [ 'values' => [ 'slide' => [ [ 'slide-image' => $t_att2, 'slide-url' => '' ], [ 'slide-image' => $t_att1, 'slide-url' => '' ] ] ] ] ) );
	$esc = YSToolCaller::input_escalation( $t_ab( $A['options-update'] ), $base + [ 'values' => [ 'slide' => [] ] ], 'write' );
	$t_ok( '[5] YS MCP 讀到升級：風險變 destructive、附原因', 'destructive' === ( $esc['risk'] ?? '' ) && '' !== (string) ( $esc['reason'] ?? '' ), $t_json( $esc ) );
	$blocked = [];
	foreach ( [ 'ys_validate', 'ys_preview', 'ys_risk_when' ] as $k ) {
		$run = YSReadOnlyGuard::run( $t_meta( $A['options-update'], $k ), $base + [ 'values' => [ 'slide' => [] ] ] );
		if ( 0 !== (int) $run['blocked'] ) {
			$blocked[] = $k;
		}
	}
	$t_ok( '[5] 選項頁的驗證、預覽、風險判斷在唯讀守門下擋下 0 次寫入', [] === $blocked, implode( ',', $blocked ) );
	$p9    = $t_pre( $A['options-update'], $base + [ 'values' => [ 'slide' => [ [ 'slide-image' => $t_att2, 'slide-url' => '/' . $T . '-c/' ], [ 'slide-image' => $t_att1, 'slide-url' => '/' . $T . '-changed/' ] ] ] ] );
	$rows9 = is_array( $p9 ) ? array_values( (array) $p9['rows'] ) : [];
	$t_ok( '[5] 預覽：改的那項排第一列', isset( $rows9[0] ) && false !== mb_strpos( $rows9[0]['label'] . $rows9[0]['value'], '第 2 項' ), $t_msg( $p9 ) );
	// 讀回不一致：存進去前被別的程式改掉 → 還原成寫入前的原始 option。
	$before_raw = get_option( $hslug );
	$tamper_o   = static function ( $value ) use ( $T ) {
		if ( isset( $value['slide']['item-0']['slide-url'] ) && false !== strpos( (string) $value['slide']['item-0']['slide-url'], $T . '-tamper' ) ) {
			$value['slide']['item-0']['slide-url'] = '/changed/';
		}
		return $value;
	};
	$t_add( 'pre_update_option_' . $hslug, $tamper_o, 10, 1 );
	$m = $t_run( $A['options-update'], $base + [ 'values' => [ 'slide' => [ [ 'slide-url' => '/' . $T . '-tamper/' ] ] ] ] );
	$t_remove( 'pre_update_option_' . $hslug, $tamper_o, 10 );
	$t_ok( '[5] 讀回不一致：回錯、option 還原成寫入前', $t_err_has( $m, 'ys_mcp_jet_readback_mismatch' ) && maybe_serialize( $before_raw ) === maybe_serialize( get_option( $hslug ) ), $t_msg( $m ) );
	$e = $t_run( $A['options-update'], $base + [ 'values' => [ 'slide' => [] ] ] );
	$t_ok( '[5] 清空輪播（[]）', is_array( $e ) && [] === get_option( $hslug )['slide'], $t_msg( $e ) );
	// 1.4.0 第五次審查 F1：選項頁的 text 欄位也不收會讀資料的短代碼；本來就有的照收並警告。
	$sg = $t_run( $A['options-get'], [ 'page' => $hslug ] );
	$sb = [
		'page'          => $hslug,
		'expected_hash' => (string) ( is_array( $sg ) ? $sg['hash'] : '' ),
	];
	$so = get_option( $hslug );
	foreach (
		[
			'text 寫 [jet_engine …]'     => '[jet_engine component="option" page="ysmcp03j-none" field="ysmcp03j_none"]',
			'text 開頭是名稱 acf …]'       => 'acf field=ysmcp03j_x post_id=option]',
			'text 寫 [jet-engine_data …]' => '[jet-engine_data dynamic_field_source="object" object_context="current_user"]',
		] as $label => $val
	) {
		$v = $t_val( $A['options-update'], $sb + [ 'values' => [ 'banner' => $val ] ] );
		$x = $t_run( $A['options-update'], $sb + [ 'values' => [ 'banner' => $val ] ] );
		$t_ok( '[5] F1 短代碼拒絕（' . $label . '）：ys_validate 與執行都回 ys_mcp_data_shortcode、option 沒動（舊版寫得進去）', $t_err_has( $v, 'ys_mcp_data_shortcode' ) && $t_err_has( $x, 'ys_mcp_data_shortcode' ) && maybe_serialize( $so ) === maybe_serialize( get_option( $hslug ) ), $t_msg( $v ) );
		if ( maybe_serialize( $so ) !== maybe_serialize( get_option( $hslug ) ) ) {
			update_option( $hslug, $so ); // 舊版寫進去了：還原。
		}
	}
	$so_old = '[acf field="ysmcp03j_old" post_id="option"]';
	update_option( $hslug, array_merge( is_array( $so ) ? $so : [], [ 'banner' => $so_old ] ) );
	$sg2 = $t_run( $A['options-get'], [ 'page' => $hslug ] );
	$sb2 = [
		'page'          => $hslug,
		'expected_hash' => (string) ( is_array( $sg2 ) ? $sg2['hash'] : '' ),
	];
	$sp  = $t_pre( $A['options-update'], $sb2 + [ 'values' => [ 'banner' => $so_old ] ] );
	$sv  = $t_val( $A['options-update'], $sb2 + [ 'values' => [ 'banner' => $so_old ] ] );
	$sx  = $t_val( $A['options-update'], $sb2 + [ 'values' => [ 'banner' => '[acf field="ysmcp03j_new" post_id="option"]' ] ] );
	$t_ok( '[5] F1 選項頁舊值本來就有的短代碼照收、預覽附警告；改成新的 → ys_mcp_data_shortcode', true === $sv && is_array( $sp ) && false !== mb_strpos( $t_json( $sp['warnings'] ?? [] ), '既有內容' ) && $t_err_has( $sx, 'ys_mcp_data_shortcode' ), $t_msg( $sv ) . ' / ' . $t_msg( $sx ) );
	update_option( $hslug, $so );

	// separate 儲存：每個欄位一個 option。
	$sslug = $T . '-sep';
	$t_ops->register_new_options_page(
		[
			'slug'             => $sslug,
			'labels'           => [ 'name' => $T . ' 分開存' ],
			'parent'           => '',
			'icon'             => '',
			'capability'       => 'manage_options',
			'position'         => null,
			'storage_type'     => 'separate',
			'option_prefix'    => true,
			'autoload_option'  => false,
			'hide_field_names' => false,
			'fields'           => [
				[ 'title' => '數量', 'name' => 't_num', 'object_type' => 'field', 'type' => 'number', 'min_value' => '1', 'max_value' => '10', 'step_value' => '1' ],
				[ 'title' => '顏色', 'name' => 't_color', 'object_type' => 'field', 'type' => 'colorpicker' ],
				[ 'title' => '開關', 'name' => 't_switch', 'object_type' => 'field', 'type' => 'switcher' ],
				[ 'title' => '日期', 'name' => 't_date', 'object_type' => 'field', 'type' => 'date' ],
				[ 'title' => '單選', 'name' => 't_select', 'object_type' => 'field', 'type' => 'select', 'options_source' => 'manual', 'options' => $t_opts( [ 'a' => '甲', 'b' => '乙' ] ) ],
				[ 'title' => '多選', 'name' => 't_check', 'object_type' => 'field', 'type' => 'checkbox', 'is_array' => true, 'options_source' => 'manual', 'options' => $t_opts( [ 'x' => 'X', 'y' => 'Y', 'z' => 'Z' ] ) ],
				[ 'title' => '圖片', 'name' => 't_media', 'object_type' => 'field', 'type' => 'media', 'value_format' => 'both' ],
				[ 'title' => '圖庫', 'name' => 't_gallery', 'object_type' => 'field', 'type' => 'gallery' ],
				[ 'title' => '必填', 'name' => 't_req', 'object_type' => 'field', 'type' => 'text', 'is_required' => true ],
			],
		]
	);
	$t_pages[] = $sslug;
	$opt = static fn( string $f ) => get_option( $sslug . '_' . $f, '__none__' );
	$tg  = $t_run( $A['options-get'], [ 'page' => $sslug ] );
	$tu  = $t_run( $A['options-update'], [ 'page' => $sslug, 'expected_hash' => is_array( $tg ) ? (string) $tg['hash'] : '', 'values' => [ 't_num' => 5, 't_color' => '#ff0000', 't_switch' => true, 't_date' => '2026-12-08', 't_select' => 'b', 't_check' => [ 'x', 'z' ], 't_media' => $t_att1, 't_gallery' => [ $t_att1, $t_att2 ], 't_req' => 'r' ] ] );
	$md  = $opt( 't_media' );
	$t_ok( '[5] separate 儲存：每個欄位各存一個 option（數字、開關、日期、單選、多選 key 陣列、圖片 both、圖庫逗號串）', is_array( $tu ) && '5' === $opt( 't_num' ) && 'true' === $opt( 't_switch' ) && '2026-12-08' === $opt( 't_date' ) && 'b' === $opt( 't_select' ) && [ 'x', 'z' ] === $opt( 't_check' ) && is_array( $md ) && $t_att1 === (int) $md['id'] && $t_url1 === $md['url'] && $t_att1 . ',' . $t_att2 === $opt( 't_gallery' ) && '#ff0000' === $opt( 't_color' ), $t_msg( $tu ) );
	$tg  = $t_run( $A['options-get'], [ 'page' => $sslug ] );
	$th  = is_array( $tg ) ? (string) $tg['hash'] : '';
	$bad = [
		'數字超過上限'   => [ 't_num', 11, '不能大於' ],
		'數字不是整數'   => [ 't_num', 2.5, '整數' ],
		'顏色格式'     => [ 't_color', 'red', '顏色' ],
		'單選不在選項'   => [ 't_select', 'c', '不是這個欄位的選項' ],
		'多選不在選項'   => [ 't_check', [ 'w' ], '不是這個欄位的選項' ],
		'日期不存在'    => [ 't_date', '2026-02-30', '日期' ],
		'開關不是布林'   => [ 't_switch', 'yes', 'true 或 false' ],
		'必填給空字串'   => [ 't_req', '', '必填' ],
		'圖片 both 給文件' => [ 't_media', $t_txt, '不能用' ],
		'圖庫有不存在的圖' => [ 't_gallery', [ $t_att1, 999999999 ], '不能用' ],
	];
	foreach ( $bad as $label => [ $f, $value, $needle ] ) {
		$v = $t_val( $A['options-update'], [ 'page' => $sslug, 'expected_hash' => $th, 'values' => [ $f => $value ] ] );
		$t_ok( '[5] separate 拒絕（' . $label . '）', $t_err_has( $v, 'ys_mcp_jet_invalid_fields', $needle ), $t_msg( $v ) );
	}
	$tc = $t_run( $A['options-update'], [ 'page' => $sslug, 'expected_hash' => $th, 'values' => [ 't_check' => [], 't_media' => null, 't_switch' => false ] ] );
	$t_ok( '[5] separate 清空：多選存空陣列、圖片存空值、開關 false', is_array( $tc ) && [] === $opt( 't_check' ) && in_array( $opt( 't_media' ), [ '', null ], true ) && 'false' === $opt( 't_switch' ), $t_msg( $tc ) );

	// option 名稱保護、媒體與文章權限（capability edit_posts、不加前綴）。
	$gslug   = $T . '-guard';
	$g_def   = 'wc_' . $OPT_TAG . '_def';
	$g_role  = get_option( 'default_role' );
	$t_ops->register_new_options_page(
		[
			'slug'            => $gslug,
			'labels'          => [ 'name' => $T . ' 保護測試頁' ],
			'parent'          => '',
			'icon'            => '',
			'capability'      => 'edit_posts',
			'position'        => null,
			'storage_type'    => 'separate',
			'option_prefix'   => false,
			'autoload_option' => false,
			'fields'          => [
				[ 'title' => 'WC 設定', 'name' => 'woocommerce_' . $OPT_TAG . '_x', 'object_type' => 'field', 'type' => 'text' ],
				[ 'title' => 'YS 設定', 'name' => 'ys_' . $OPT_TAG . '_y', 'object_type' => 'field', 'type' => 'text' ],
				[ 'title' => '預設角色', 'name' => 'default_role', 'object_type' => 'field', 'type' => 'text' ],
				[ 'title' => 'API 秘密', 'name' => $OPT_TAG . '_api_secret', 'object_type' => 'field', 'type' => 'text' ],
				[ 'title' => '一般', 'name' => $OPT_TAG . '_ok', 'object_type' => 'field', 'type' => 'text' ],
				[ 'title' => '圖（網址）', 'name' => $OPT_TAG . '_img_url', 'object_type' => 'field', 'type' => 'media', 'value_format' => 'url' ],
				[ 'title' => '圖庫（both）', 'name' => $OPT_TAG . '_pics', 'object_type' => 'field', 'type' => 'gallery', 'value_format' => 'both' ],
				[ 'title' => '文章', 'name' => $OPT_TAG . '_post', 'object_type' => 'field', 'type' => 'posts' ],
				[ 'title' => '多選', 'name' => $OPT_TAG . '_multi', 'object_type' => 'field', 'type' => 'select', 'is_multiple' => true, 'options_source' => 'manual', 'options' => $abc ],
				[ 'title' => '單選鈕', 'name' => $OPT_TAG . '_radio', 'object_type' => 'field', 'type' => 'radio', 'options_source' => 'manual', 'options' => $t_opts( [ 'p' => 'P', 'q' => 'Q' ] ) ],
				[ 'title' => '日期時間', 'name' => $OPT_TAG . '_dt', 'object_type' => 'field', 'type' => 'datetime-local' ],
			],
		]
	);
	$t_ops->register_new_options_page(
		[
			'slug'            => $g_def,
			'labels'          => [ 'name' => $T . ' default 頁' ],
			'parent'          => '',
			'icon'            => '',
			'capability'      => 'manage_options',
			'position'        => null,
			'storage_type'    => 'default',
			'autoload_option' => false,
			'fields'          => [ [ 'title' => 'x', 'name' => 'x', 'object_type' => 'field', 'type' => 'text' ] ],
		]
	);
	$t_pages[] = $gslug;
	$t_pages[] = $g_def;
	$pl  = $t_run( $A['options-pages-list'], [] );
	$pgs = [];
	foreach ( (array) ( is_array( $pl ) ? $pl['pages'] : [] ) as $pg ) {
		$fs = [];
		foreach ( (array) $pg['fields'] as $f ) {
			$fs[ $f['name'] ] = $f;
		}
		$pgs[ $pg['slug'] ] = $fs;
	}
	$gf = $pgs[ $gslug ] ?? [];
	$t_ok( '[5] pages-list：option 受保護的欄位（woocommerce_、ys_、核心）標不能寫並寫原因', false === ( $gf[ 'woocommerce_' . $OPT_TAG . '_x' ]['writable'] ?? null ) && '' !== (string) ( $gf[ 'woocommerce_' . $OPT_TAG . '_x' ]['blocked_reason'] ?? '' ) && false === ( $gf[ 'ys_' . $OPT_TAG . '_y' ]['writable'] ?? null ) && false === ( $gf['default_role']['writable'] ?? null ) && true === ( $gf[ $OPT_TAG . '_ok' ]['writable'] ?? null ), mb_substr( $t_json( $gf ), 0, 600 ) );
	$t_ok( '[5] pages-list：秘密名稱的欄位標 secret、不能寫', true === ( $gf[ $OPT_TAG . '_api_secret' ]['secret'] ?? null ) && false === ( $gf[ $OPT_TAG . '_api_secret' ]['writable'] ?? null ) );
	$t_ok( '[5] pages-list：default 儲存的頁面代稱受保護（wc_）→ 欄位都不能寫', false === ( $pgs[ $g_def ]['x']['writable'] ?? null ) && '' !== (string) ( $pgs[ $g_def ]['x']['blocked_reason'] ?? '' ) );
	update_option( $OPT_TAG . '_api_secret', 'topsecret-ysmcp03-value', false );
	$gg  = $t_run( $A['options-get'], [ 'page' => $gslug ] );
	$t_ok( '[5] options-get：秘密欄位遮蔽', is_array( $gg ) && false === strpos( $t_json( $gg ), 'topsecret' ) && false !== strpos( (string) ( $gg['values'][ $OPT_TAG . '_api_secret' ] ?? '' ), 'masked' ), mb_substr( $t_json( $gg ), 0, 400 ) );
	$gh = (string) ( is_array( $gg ) ? $gg['hash'] : '' );
	foreach ( [ 'woocommerce_' . $OPT_TAG . '_x' => 'x', 'ys_' . $OPT_TAG . '_y' => 'y', 'default_role' => (string) $g_role, $OPT_TAG . '_api_secret' => 'new' ] as $f => $val ) {
		$v = $t_run( $A['options-update'], [ 'page' => $gslug, 'expected_hash' => $gh, 'values' => [ $f => $val ] ] );
		$t_ok( '[5] 拒絕寫入 ' . $f, $t_err_has( $v, 'ys_mcp_jet_invalid_fields', $f ), $t_msg( $v ) );
	}
	$t_ok( '[5] 被擋的 option 沒被建立或改動', '__none__' === get_option( 'woocommerce_' . $OPT_TAG . '_x', '__none__' ) && '__none__' === get_option( 'ys_' . $OPT_TAG . '_y', '__none__' ) && $g_role === get_option( 'default_role' ) && 'topsecret-ysmcp03-value' === get_option( $OPT_TAG . '_api_secret' ) );
	$gd = $t_run( $A['options-get'], [ 'page' => $g_def ] );
	$v  = $t_run( $A['options-update'], [ 'page' => $g_def, 'expected_hash' => (string) ( is_array( $gd ) ? $gd['hash'] : '' ), 'values' => [ 'x' => 'y' ] ] );
	$t_ok( '[5] default 儲存的頁面代稱受保護：拒絕、沒寫', $t_err_has( $v, 'ys_mcp_jet_invalid_fields' ) && '__none__' === get_option( $g_def, '__none__' ), $t_msg( $v ) );
	$rfo = static function ( $names, $kind, $slug ) use ( $gslug, $OPT_TAG ) {
		return 'options' === $kind && $gslug === $slug ? array_values( array_diff( (array) $names, [ $OPT_TAG . '_ok' ] ) ) : $names;
	};
	$t_add( 'ys_mcp_jetengine_readable_fields', $rfo, 10, 3 );
	$gr = $t_run( $A['options-get'], [ 'page' => $gslug ] );
	$v  = $t_val( $A['options-update'], [ 'page' => $gslug, 'expected_hash' => (string) ( is_array( $gr ) ? $gr['hash'] : '' ), 'values' => [ $OPT_TAG . '_ok' => 'z' ] ] );
	$t_remove( 'ys_mcp_jetengine_readable_fields', $rfo, 10 );
	$t_ok( '[5] 選項頁也吃 ys_mcp_jetengine_readable_fields：讀不到、不給寫', is_array( $gr ) && ! array_key_exists( $OPT_TAG . '_ok', (array) $gr['values'] ) && $t_err_has( $v, 'ys_mcp_jet_invalid_fields', $OPT_TAG . '_ok' ), $t_msg( $v ) );
	$t_blk = (int) wp_insert_post( [ 'post_title' => $T . '-block', 'post_status' => 'publish', 'post_type' => 'wp_block', 'post_content' => '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' ] );
	$cv    = [
		$OPT_TAG . '_ok'      => 'ok',
		$OPT_TAG . '_img_url' => $t_att1,
		$OPT_TAG . '_pics'    => [ $t_att2, $t_att1 ],
		$OPT_TAG . '_post'    => $t_pc,
		$OPT_TAG . '_multi'   => [ 'c', 'a' ],
		$OPT_TAG . '_radio'   => 'q',
		$OPT_TAG . '_dt'      => '2026-12-09T10:30',
	];
	wp_set_current_user( $t_ued );
	$t_ok( '[5] 選項頁 capability 是 edit_posts：編輯帳號能讀改這頁、不能動 manage_options 的頁', true === $t_perm( $A['options-get'], [ 'page' => $gslug ] ) && true === $t_perm( $A['options-update'], [ 'page' => $gslug, 'expected_hash' => str_repeat( 'a', 32 ), 'values' => [ $OPT_TAG . '_ok' => 'x' ] ] ) && $t_err_has( $t_perm( $A['options-get'], [ 'page' => $hslug ] ), 'ys_mcp_jet_forbidden' ) );
	$gg2 = $t_run( $A['options-get'], [ 'page' => $gslug ] );
	$cw  = $t_run( $A['options-update'], [ 'page' => $gslug, 'expected_hash' => (string) ( is_array( $gg2 ) ? $gg2['hash'] : '' ), 'values' => $cv ] );
	wp_set_current_user( $t_admin );
	$pics = get_option( $OPT_TAG . '_pics' );
	$t_ok( '[5] 編輯帳號寫入：media 存網址、gallery both 照順序、posts、select 多選、radio、datetime-local', is_array( $cw ) && $t_url1 === get_option( $OPT_TAG . '_img_url' ) && is_array( $pics ) && $t_att2 === (int) ( $pics[0]['id'] ?? 0 ) && $t_att1 === (int) ( $pics[1]['id'] ?? 0 ) && (string) $t_pc === (string) get_option( $OPT_TAG . '_post' ) && [ 'c', 'a' ] === get_option( $OPT_TAG . '_multi' ) && 'q' === get_option( $OPT_TAG . '_radio' ) && '2026-12-09T10:30' === get_option( $OPT_TAG . '_dt' ), $t_msg( $cw ) );
	$gg3     = $t_run( $A['options-get'], [ 'page' => $gslug ] );
	$gh3     = (string) ( is_array( $gg3 ) ? $gg3['hash'] : '' );
	$deny_id = 0;
	$deny    = static function ( $caps, $cap, $uid, $args ) use ( &$deny_id ) {
		return 'read_post' === $cap && isset( $args[0] ) && (int) $args[0] === $deny_id ? [ 'do_not_allow' ] : $caps;
	};
	$t_add( 'map_meta_cap', $deny, 10, 4 );
	$fcase = [
		'圖片沒有 read_post 權限'   => [ $t_att2, $OPT_TAG . '_img_url', $t_att2, 'image/' ],
		'文章沒有 read_post 權限'   => [ $t_pc, $OPT_TAG . '_post', $t_pc, 'post' ],
		'文章類型不公開（wp_block）' => [ 0, $OPT_TAG . '_post', $t_blk, 'wp_block' ],
		'附件不是圖片'             => [ 0, $OPT_TAG . '_img_url', $t_txt, 'text/plain' ],
	];
	foreach ( $fcase as $label => [ $did, $f, $val, $leak ] ) {
		$deny_id = $did;
		$v       = $t_val( $A['options-update'], [ 'page' => $gslug, 'expected_hash' => $gh3, 'values' => [ $f => $val ] ] );
		$msg     = is_wp_error( $v ) ? $v->get_error_message() : '';
		$t_ok( '[5] 拒絕（' . $label . '）：只說不能用、不帶 mime 或文章類型', $t_err_has( $v, 'ys_mcp_jet_invalid_fields', '不能用' ) && false === strpos( str_replace( $f, '', $msg ), $leak ), $t_msg( $v ) );
	}
	$deny_id = 0;
	$t_remove( 'map_meta_cap', $deny, 10 );
	$nest = [
		'name'            => 'outer',
		'type'            => 'repeater',
		'repeater-fields' => [
			[ 'name' => 'label', 'type' => 'text' ],
			[
				'name'            => 'inner',
				'type'            => 'repeater',
				'repeater-fields' => [ [ 'name' => 'v', 'type' => 'text' ] ],
			],
		],
	];
	$np = YSJetFields::prepare( $nest, [ 'item-1' => [ 'label' => 'B', 'inner' => [ 'item-3' => [ 'v' => 'b3' ], 'item-1' => [ 'v' => 'b1' ] ] ], 'item-0' => [ 'label' => 'A' ] ], 'outer' );
	$t_ok( '[5] 巢狀 repeater 兩層都照 item-N 的數字排序', is_array( $np ) && [ 'item-0', 'item-1' ] === array_keys( $np ) && 'A' === $np['item-0']['label'] && 'b1' === ( $np['item-1']['inner']['item-0']['v'] ?? '' ) && 'b3' === ( $np['item-1']['inner']['item-1']['v'] ?? '' ), $t_msg( $np ) );
	$t_ok( '[5] 前提：YS MCP 的核准雜湊不看物件鍵的順序（所以只能照 item-N 的數字排）', YSCanonicalJson::hash( [ 's' => [ 'item-1' => 1, 'item-0' => 0 ] ] ) === YSCanonicalJson::hash( [ 's' => [ 'item-0' => 0, 'item-1' => 1 ] ] ) );

	/* ───── 6 關聯 ───── */
	$rels = jet_engine()->relations ?? null;
	if ( ! is_object( $rels ) || ! method_exists( $rels, 'add_active_relation' ) ) {
		$t_skipf( '[6] 關聯', 'JetEngine 的關聯元件沒有載入' );
	} else {
		if ( ! class_exists( '\Jet_Engine\Relations\Relation' ) ) {
			require_once $rels->component_path( 'storage/ordering.php' );
			require_once $rels->component_path( 'relation.php' );
		}
		$rel_args = [
			'name'                => $T . ' 關聯',
			'parent_object'       => 'posts::post',
			'child_object'        => 'posts::page',
			'parent_rel'          => null,
			'type'                => 'one_to_many',
			'db_table'            => true,
			'is_legacy'           => false,
			'parent_control'      => true,
			'child_control'       => true,
			'parent_manager'      => true,
			'child_manager'       => true,
			'parent_allow_delete' => false,
			'child_allow_delete'  => false,
			'rest_get_enabled'    => false,
			'rest_post_enabled'   => false,
			'labels'              => [ 'name' => $T . ' 關聯' ],
		];
		$wpdb->insert( $t_pt_table, [ 'slug' => '', 'status' => 'relation', 'labels' => maybe_serialize( [ 'name' => $T . ' 關聯' ] ), 'args' => maybe_serialize( $rel_args ), 'meta_fields' => maybe_serialize( [] ) ] ); // phpcs:ignore WordPress.DB
		$t_rel_id = (int) $wpdb->insert_id;
		$t_ok( '[6] jet_post_types 寫入暫時關聯', $t_rel_id > 0, (string) $wpdb->last_error );
		$rel = new \Jet_Engine\Relations\Relation( $t_rel_id, $rel_args + [ 'id' => $t_rel_id ] );
		$rels->add_active_relation( $t_rel_id, $rel );
		$links = static function () use ( $wpdb, $t_rel_id ): array {
			$tbl = $wpdb->prefix . 'jet_rel_' . $t_rel_id;
			if ( $tbl !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl ) ) ) { // phpcs:ignore WordPress.DB
				return [];
			}
			$out = [];
			foreach ( (array) $wpdb->get_results( "SELECT parent_object_id, child_object_id FROM `{$tbl}` ORDER BY _ID", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB
				$out[] = (int) $row['parent_object_id'] . '-' . (int) $row['child_object_id'];
			}
			sort( $out );
			return $out;
		};
		$rl  = $t_run( $A['relations-list'], [] );
		$mine = null;
		foreach ( (array) ( is_array( $rl ) ? $rl['relations'] : [] ) as $one ) {
			if ( $t_rel_id === (int) $one['id'] ) {
				$mine = $one;
			}
		}
		$t_ok( '[6] relations-list：暫時關聯（父 posts::post、子 posts::page、one_to_many、子物件只能有一個父、自己的表）', is_array( $mine ) && 'posts::post' === $mine['parent_object'] && 'posts::page' === $mine['child_object'] && 'one_to_many' === $mine['type'] && true === $mine['single_parent'] && false === $mine['single_child'] && true === $mine['own_table'] && in_array( $mine['links'], [ 0, null ], true ), $t_msg( $mine ?? $rl ) );
		$g = $t_run( $A['relation-get'], [ 'relation' => $t_rel_id, 'object_id' => $t_pa, 'side' => 'children' ] );
		$t_ok( '[6] relation-get：還沒有連結、回 hash', is_array( $g ) && 0 === $g['total'] && [] === $g['items'] && 1 === preg_match( '/^[a-f0-9]{32}$/', (string) $g['hash'] ), $t_msg( $g ) );
		$add = [ 'relation' => $t_rel_id, 'add' => [ [ 'parent_id' => $t_pa, 'child_id' => $t_pg1 ], [ 'parent_id' => $t_pa, 'child_id' => $t_pg2 ] ] ];
		$t_ok( '[6] risk_when：只加連結 → 不升級', in_array( $t_rw( $A['relation-update'], $add ), [ null, '' ], true ) );
		$p  = $t_pre( $A['relation-update'], $add );
		$t_ok( '[6] 預覽：列出要加的連結（標題）', is_array( $p ) && false !== mb_strpos( $t_json( $p ), $T . '-page-1' ) && false !== mb_strpos( $t_json( $p ), '加入' ), $t_msg( $p ) );
		$u = $t_run( $A['relation-update'], $add );
		$t_ok( '[6] relation-update 加 2 條：讀回、資料表裡有', is_array( $u ) && 2 === count( $u['added'] ) && [ $t_pa . '-' . $t_pg1, $t_pa . '-' . $t_pg2 ] === $links(), $t_msg( $u ) );
		$u2 = $t_run( $A['relation-update'], $add );
		$t_ok( '[6] 同樣的連結再加一次：不重複（existing）', is_array( $u2 ) && 0 === count( $u2['added'] ) && 2 === count( $u2['existing'] ) && 2 === count( $links() ), $t_msg( $u2 ) );
		$gc = $t_run( $A['relation-get'], [ 'relation' => $t_rel_id, 'object_id' => $t_pa, 'side' => 'children' ] );
		$gp = $t_run( $A['relation-get'], [ 'relation' => $t_rel_id, 'object_id' => $t_pg1, 'side' => 'parents' ] );
		$t_ok( '[6] relation-get：A 的子是兩個頁面（附標題）、頁面 1 的父是 A', is_array( $gc ) && 2 === $gc['total'] && [ $t_pg1, $t_pg2 ] === array_map( 'intval', array_column( (array) $gc['items'], 'id' ) ) && $T . '-page-1' === ( $gc['items'][0]['title'] ?? '' ) && is_array( $gp ) && [ $t_pa ] === array_map( 'intval', array_column( (array) $gp['items'], 'id' ) ), $t_msg( $gc ) );
		$gpage = $t_run( $A['relation-get'], [ 'relation' => $t_rel_id, 'object_id' => $t_pa, 'side' => 'children', 'per_page' => 1, 'page' => 2 ] );
		$t_ok( '[6] relation-get：分頁', is_array( $gpage ) && 1 === count( $gpage['items'] ) && $t_pg2 === (int) $gpage['items'][0]['id'] && false === $gpage['has_more'], $t_msg( $gpage ) );
		// 一對多：頁面 1 已經有父 A，加 (B, 頁面 1) 會取代。
		$rep = [ 'relation' => $t_rel_id, 'add' => [ [ 'parent_id' => $t_pb, 'child_id' => $t_pg1 ] ] ];
		$v   = $t_val( $A['relation-update'], $rep );
		$t_ok( '[6] 一對多會取代舊連結：沒帶 allow_replace 拒絕', $t_err_has( $v, 'ys_mcp_jet_relation_replace' ), $t_msg( $v ) );
		$t_ok( '[6] risk_when：會取代 → destructive', 'destructive' === $t_rw( $A['relation-update'], $rep + [ 'allow_replace' => true ] ) );
		$u3 = $t_run( $A['relation-update'], $rep + [ 'allow_replace' => true ] );
		$t_ok( '[6] allow_replace：A-頁面1 被拿掉、B-頁面1 加上（JetEngine 自己的一對多規則）', is_array( $u3 ) && 1 === count( $u3['replaced'] ) && [ $t_pa . '-' . $t_pg2, $t_pb . '-' . $t_pg1 ] === $links(), $t_msg( $u3 ) . ' ' . $t_json( $links() ) );
		// 樂觀鎖。
		$gh = $t_run( $A['relation-get'], [ 'relation' => $t_rel_id, 'object_id' => $t_pa, 'side' => 'children' ] );
		$hh = (string) ( is_array( $gh ) ? $gh['hash'] : '' );
		$v  = $t_val( $A['relation-update'], [ 'relation' => $t_rel_id, 'remove' => [ [ 'parent_id' => $t_pa, 'child_id' => $t_pg2 ] ], 'expected_hash' => $hh ] );
		$t_ok( '[6] expected_hash 沒帶 hash_for：拒絕', $t_err_has( $v, 'ys_mcp_jet_relation_hash_for' ), $t_msg( $v ) );
		$v = $t_val( $A['relation-update'], [ 'relation' => $t_rel_id, 'remove' => [ [ 'parent_id' => $t_pa, 'child_id' => $t_pg2 ] ], 'expected_hash' => $gc['hash'] ?? str_repeat( 'a', 32 ), 'hash_for' => [ 'object_id' => $t_pa, 'side' => 'children' ] ] );
		$t_ok( '[6] 舊的 hash（讀完之後被改過）：拒絕', $t_err_has( $v, 'ys_mcp_jet_stale' ), $t_msg( $v ) );
		$v = $t_val( $A['relation-update'], [ 'relation' => $t_rel_id, 'add' => [ [ 'parent_id' => $t_pa, 'child_id' => $t_pg2 ] ], 'remove' => [ [ 'parent_id' => $t_pa, 'child_id' => $t_pg2 ] ] ] );
		$t_ok( '[6] 同一組同時加又刪：拒絕', $t_err_has( $v, 'ys_mcp_jet_relation_conflict' ), $t_msg( $v ) );
		$objs = [
			'父不存在'      => [ 999999999, $t_pg1 ],
			'父類型不對（頁面）' => [ $t_pg2, $t_pg1 ],
			'子類型不對（文章）' => [ $t_pa, $t_pb ],
		];
		foreach ( $objs as $label => [ $par, $chi ] ) {
			$v = $t_perm( $A['relation-update'], [ 'relation' => $t_rel_id, 'add' => [ [ 'parent_id' => $par, 'child_id' => $chi ] ] ] );
			$t_ok( '[6] 物件不能用（' . $label . '）：同一種錯誤', $t_err_has( $v, 'ys_mcp_jet_relation_object_unusable' ), $t_msg( $v ) );
		}
		$v = $t_perm( $A['relation-get'], [ 'relation' => 999999999, 'object_id' => $t_pa, 'side' => 'children' ] );
		$t_ok( '[6] 關聯不存在：拒絕', $t_err_has( $v, 'ys_mcp_jet_relation_not_found' ), $t_msg( $v ) );
		// 寫入失敗退回：刪一條、加一條，加的那條被 JetEngine 的 filter 擋下 → 刪掉的那條補回來。
		$stop = static function ( $allow, $parent, $child ) use ( $t_pa, $t_pg1 ) {
			return (int) $parent === $t_pa && (int) $child === $t_pg1 ? false : $allow;
		};
		$t_add( 'jet-engine/relation/update/allow_update', $stop, 10, 3 );
		$before_links = $links();
		$f6           = $t_run( $A['relation-update'], [ 'relation' => $t_rel_id, 'remove' => [ [ 'parent_id' => $t_pa, 'child_id' => $t_pg2 ] ], 'add' => [ [ 'parent_id' => $t_pa, 'child_id' => $t_pg1 ] ], 'allow_replace' => true ] );
		$t_remove( 'jet-engine/relation/update/allow_update', $stop, 10 );
		$t_ok( '[6] 寫入讀回不一致：回 ys_mcp_jet_relation_failed、連結還原成寫入前', $t_err_has( $f6, 'ys_mcp_jet_relation_failed' ) && $before_links === $links(), $t_msg( $f6 ) . ' ' . $t_json( [ $before_links, $links() ] ) );
		// 移除。
		$rm = [ 'relation' => $t_rel_id, 'remove' => [ [ 'parent_id' => $t_pa, 'child_id' => $t_pg2 ], [ 'parent_id' => $t_pc, 'child_id' => $t_pg2 ] ] ];
		$t_ok( '[6] risk_when：移除 → destructive', 'destructive' === $t_rw( $A['relation-update'], $rm ) );
		$p = $t_pre( $A['relation-update'], $rm );
		$t_ok( '[6] 預覽：移除標紅、本來就沒有的另列', is_array( $p ) && [] !== array_filter( (array) $p['rows'], static fn( $r ) => 'danger' === ( $r['tone'] ?? '' ) ) && false !== mb_strpos( $t_json( $p ), '本來就沒有' ), $t_msg( $p ) );
		$u4 = $t_run( $A['relation-update'], $rm );
		$t_ok( '[6] 移除：拿掉存在的、不存在的列在 missing、不出錯', is_array( $u4 ) && 1 === count( $u4['removed'] ) && 1 === count( $u4['missing'] ) && [ $t_pb . '-' . $t_pg1 ] === $links(), $t_msg( $u4 ) );
		$v = $t_val( $A['relation-update'], [ 'relation' => $t_rel_id ] );
		$t_ok( '[6] add、remove 都沒給：拒絕', is_wp_error( $v ), $t_msg( $v ) );
		$blocked = [];
		foreach ( [ 'ys_validate', 'ys_preview', 'ys_risk_when' ] as $k ) {
			$run = YSReadOnlyGuard::run( $t_meta( $A['relation-update'], $k ), $rm );
			if ( 0 !== (int) $run['blocked'] ) {
				$blocked[] = $k;
			}
		}
		$t_ok( '[6] 關聯的驗證、預覽、風險判斷在唯讀守門下擋下 0 次寫入', [] === $blocked, implode( ',', $blocked ) );
		// 權限：author 不能編輯管理員的文章；subscriber 沒有 edit_posts。
		wp_set_current_user( $t_u1 );
		$pa1 = $t_perm( $A['relation-get'], [ 'relation' => $t_rel_id, 'object_id' => $t_pb, 'side' => 'children' ] );
		$pa2 = $t_perm( $A['relation-update'], [ 'relation' => $t_rel_id, 'add' => [ [ 'parent_id' => $t_pb, 'child_id' => $t_pg2 ] ] ] );
		wp_set_current_user( $t_usb );
		$ps1 = $t_perm( $A['relation-get'], [ 'relation' => $t_rel_id, 'object_id' => $t_pb, 'side' => 'children' ] );
		$ps2 = $t_perm( $A['relations-list'], [] );
		wp_set_current_user( $t_admin );
		$t_ok( '[6] author 讀、改別人的文章的關聯：拒絕（同一種錯誤）', $t_err_has( $pa1, 'ys_mcp_jet_relation_object_unusable' ) && $t_err_has( $pa2, 'ys_mcp_jet_relation_object_unusable' ), $t_msg( $pa1 ) );
		$t_ok( '[6] subscriber：關聯工具全拒（沒有 edit_posts）', is_wp_error( $ps1 ) && is_wp_error( $ps2 ), $t_msg( $ps2 ) );
	}

	/* ───── 7 Query Builder、Listing ───── */
	$q  = $t_run( $A['queries-list'], [] );
	$ok = is_array( $q ) && is_array( $q['queries'] ?? null );
	foreach ( (array) ( $q['queries'] ?? [] ) as $one ) {
		$ok = $ok && isset( $one['id'], $one['name'], $one['query_type'], $one['summary'] ) && is_array( $one['used_by'] );
	}
	$t_ok( '[7] queries-list：每個查詢有 id、名稱、類型、摘要、使用位置（站上 ' . count( (array) ( $q['queries'] ?? [] ) ) . ' 個）', $ok, $t_msg( $q ) );
	$lpt  = \YangSheep\MCP\Tools\JetEngine\YSJetListingTools::post_type();
	$t_li = (int) wp_insert_post(
		[
			'post_title'  => $T . '-listing',
			'post_status' => 'publish',
			'post_type'   => $lpt,
			'meta_input'  => [
				'_listing_data' => [
					'source'    => 'posts',
					'post_type' => 'post',
				],
				'_listing_type' => 'elementor',
			],
		]
	);
	$ll = $t_run( $A['listings-list'], [ 'search' => $T ] );
	$lb = $t_run( $A['listings-list'], [ 'search' => $T, 'builder' => 'blocks' ] );
	$lo = is_array( $ll ) ? ( $ll['listings'][0] ?? [] ) : [];
	$t_ok( '[7] listings-list：找到暫時 listing（elementor、來源 posts、listing_data 摘要）', $t_li > 0 && is_array( $ll ) && 1 === (int) $ll['total'] && $t_li === (int) ( $lo['id'] ?? 0 ) && 'elementor' === ( $lo['builder'] ?? '' ) && 'posts' === ( $lo['source'] ?? '' ) && 'post' === ( (array) ( $lo['listing_data'] ?? [] ) )['post_type'] ?? '', $t_msg( $ll ) );
	$t_ok( '[7] listings-list：builder 篩選', is_array( $lb ) && 0 === (int) $lb['total'], $t_msg( $lb ) );

	/* ───── 8 權限 ───── */
	wp_set_current_user( $t_ued );
	$deny8 = [
		'cct-list'           => [ $A['cct-list'], [] ],
		'cct-items-list'     => [ $A['cct-items-list'], [ 'cct' => $cslug ] ],
		'cct-item-save'      => [ $A['cct-item-save'], [ 'cct' => $cslug, 'fields' => [ 'title' => 'x' ] ] ],
		'cct-item-delete'    => [ $A['cct-item-delete'], [ 'cct' => $cslug, 'item_id' => 1, 'expected_modified' => '2000-01-01 00:00:00' ] ],
		'options-get'        => [ $A['options-get'], [ 'page' => $hslug ] ],
		'options-update'     => [ $A['options-update'], [ 'page' => $hslug, 'expected_hash' => str_repeat( 'a', 32 ), 'values' => [ 'banner' => 'x' ] ] ],
		'queries-list'       => [ $A['queries-list'], [] ],
	];
	foreach ( $deny8 as $label => [ $n, $in ] ) {
		$p = $t_perm( $n, $in );
		$t_ok( '[8] 編輯帳號被拒：' . $label, $t_err_has( $p, 'ys_mcp_jet_forbidden' ), $t_msg( $p ) );
	}
	$pl8 = $t_run( $A['options-pages-list'], [] );
	$t_ok( '[8] 編輯帳號的選項頁清單只有能動的頁（edit_posts 的保護測試頁）', is_array( $pl8 ) && in_array( $gslug, array_column( (array) $pl8['pages'], 'slug' ), true ) && ! in_array( $hslug, array_column( (array) $pl8['pages'], 'slug' ), true ), $t_msg( $pl8 ) );
	$cap = static fn() => 'edit_posts';
	$t_add( 'jet-engine/custom-content-types/user-capability', $cap, 10, 0 );
	$p8  = $t_perm( $A['cct-items-list'], [ 'cct' => $cslug ] );
	$ls8 = $t_run( $A['cct-list'], [] );
	$ie  = $t_run( $A['cct-items-list'], [ 'cct' => $cslug, 'include_pii' => true ] );
	$t_remove( 'jet-engine/custom-content-types/user-capability', $cap, 10 );
	wp_set_current_user( $t_admin );
	$t_ok( '[8] JetEngine 的 CCT 能力 filter 放行 edit_posts：編輯帳號可以讀', true === $p8 && is_array( $ls8 ) && in_array( $cslug, array_column( (array) $ls8['content_types'], 'slug' ), true ), $t_msg( $p8 ) );
	$t_ok( '[8] 沒有 manage_options 不能帶 include_pii', $t_err_has( $ie, 'ys_mcp_jet_pii_forbidden' ), $t_msg( $ie ) );
	wp_set_current_user( $t_usb );
	$l8 = $t_perm( $A['listings-list'], [] );
	wp_set_current_user( $t_admin );
	$t_ok( '[8] subscriber：listings-list 被拒', $t_err_has( $l8, 'ys_mcp_jet_forbidden' ), $t_msg( $l8 ) );

	/* ───── 9 端到端（YSToolCaller） ───── */
	if ( class_exists( 'UpdraftPlus' ) ) {
		$t_updraft = YSSettings::get( 'updraft_pre_backup' );
		YSSettings::set( 'updraft_pre_backup', 0 );
	}
	$made = YSAgentRepository::create( [ 'name' => $T . '-agent', 'user_id' => $t_admin ], $t_admin );
	if ( is_wp_error( $made ) ) {
		throw new \RuntimeException( '建立測試代理失敗：' . $made->get_error_message() );
	}
	$t_agent = (int) $made[0];
	$grants  = [
		$A['cct-items-list']  => 'auto',
		$A['options-get']     => 'auto',
		$A['relation-get']    => 'auto',
		$A['cct-item-save']   => 'approval',
		$A['cct-item-delete'] => 'approval',
		$A['options-update']  => 'approval',
		$A['relation-update'] => 'approval',
	];
	YSGrantRepository::replace( $t_agent, $grants, YSGrantRepository::SET_BY_ADMIN );
	YSRequestContext::set( YSAgentRepository::find( $t_agent ), '127.0.0.1' );
	$listed = array_column( YSToolCatalog::list_tools(), 'name' );
	if ( ! in_array( YSAbilityPolicy::tool_name( $A['cct-item-save'] ), $listed, true ) ) {
		$t_skipf( '[9] 端到端', '管理員的權限上限不含 jetengine 工具（站上的存取政策）' );
	} else {
		$t_call = static function ( string $ability, array $args ): array {
			$res = YSToolCaller::call( 140, [ 'name' => YSAbilityPolicy::tool_name( $ability ), 'arguments' => $args ] );
			$r   = (array) ( $res['result'] ?? [] );
			return [
				'error'       => true === ( $r['isError'] ?? null ),
				'code'        => (string) ( $r['structuredContent']['code'] ?? '' ),
				'approval_id' => (int) ( $r['structuredContent']['approval_id'] ?? 0 ),
				'sc'          => (array) ( $r['structuredContent'] ?? [] ),
				'text'        => (string) ( $r['content'][0]['text'] ?? '' ),
			];
		};
		$e1 = $t_call( $A['cct-items-list'], [ 'cct' => $cslug ] );
		$t_ok( '[9] 讀取：授權自動，直接回資料', false === $e1['error'] && is_array( $e1['sc']['items'] ?? null ), $e1['code'] . ' ' . mb_substr( $e1['text'], 0, 200 ) );
		$args = [
			'cct'    => $cslug,
			'fields' => [
				'title' => $T . '-e2e',
				'link'  => 'https://example.com/' . $T . '-e2e',
				'img'   => $t_att1,
			],
		];
		$e2   = $t_call( $A['cct-item-save'], $args );
		$t_ok( '[9] 新增：開核准單、沒有寫入', 'approval_required' === $e2['code'] && $e2['approval_id'] > 0 && 0 === $t_count( $T . '-e2e' ), $e2['code'] . ' ' . mb_substr( $e2['text'], 0, 200 ) );
		$arow = $e2['approval_id'] > 0 ? YSApprovalRepository::find( $e2['approval_id'] ) : null;
		$hp   = is_array( $arow ) ? (string) $arow['human_preview'] : '';
		$t_ok( '[9] 核准單預覽有欄位與圖片網址', false !== mb_strpos( $hp, $T . '-e2e' ) && false !== strpos( $hp, wp_basename( $t_thumb1 ) ), mb_substr( $hp, 0, 300 ) );
		$e3 = $t_call( $A['cct-item-save'], array_merge( $args, [ 'fields' => [ 'nope' => 1 ] ] ) );
		$t_ok( '[9] 驗證失敗：直接回錯、不開單', true === $e3['error'] && 'ys_mcp_jet_invalid_fields' === $e3['code'] && 0 === $e3['approval_id'], $e3['code'] . ' ' . $e3['text'] );
		YSApprovalRepository::approve( $e2['approval_id'], $t_admin, 24 );
		$e4  = $t_call( $A['cct-item-save'], $args + [ YSToolCatalog::APPROVAL_ARG => $e2['approval_id'] ] );
		$eid = (int) ( $e4['sc']['item']['_ID'] ?? 0 );
		$t_ok( '[9] 核准後帶 _ys_approval_id 重送：寫入、回讀回的值', false === $e4['error'] && $eid > 0 && 1 === $t_count( $T . '-e2e' ), $e4['code'] . ' ' . mb_substr( $e4['text'], 0, 200 ) );
		$e5 = $t_call( $A['cct-item-save'], $args + [ YSToolCatalog::APPROVAL_ARG => $e2['approval_id'] ] );
		$t_ok( '[9] 同一張核准單不能再用一次、沒有多寫一筆', ( 'approval_required' === $e5['code'] || true === $e5['error'] ) && 1 === $t_count( $T . '-e2e' ), $e5['code'] );

		// 選項頁修改走核准。
		$eg   = $t_call( $A['options-get'], [ 'page' => $hslug ] );
		$uarg = [ 'page' => $hslug, 'expected_hash' => (string) ( $eg['sc']['hash'] ?? '' ), 'values' => [ 'slide' => [ [ 'slide-image' => $t_att2, 'slide-url' => '/' . $T . '-e2e/' ] ] ] ];
		$e6   = $t_call( $A['options-update'], $uarg );
		$t_ok( '[9] 選項頁修改：開核准單、沒有寫入', 'approval_required' === $e6['code'] && $e6['approval_id'] > 0 && [] === ( get_option( $hslug )['slide'] ?? null ), $e6['code'] . ' ' . mb_substr( $e6['text'], 0, 200 ) );
		YSApprovalRepository::approve( $e6['approval_id'], $t_admin, 24 );
		$e7  = $t_call( $A['options-update'], $uarg + [ YSToolCatalog::APPROVAL_ARG => $e6['approval_id'] ] );
		$t_ok( '[9] 選項頁核准後重送：寫入', false === $e7['error'] && (string) $t_att2 === ( get_option( $hslug )['slide']['item-0']['slide-image'] ?? '' ), $e7['code'] . ' ' . mb_substr( $e7['text'], 0, 200 ) );

		// 關聯加連結走核准。
		if ( $t_rel_id > 0 ) {
			$rarg = [ 'relation' => $t_rel_id, 'add' => [ [ 'parent_id' => $t_pc, 'child_id' => $t_pg2 ] ] ];
			$e8   = $t_call( $A['relation-update'], $rarg );
			$t_ok( '[9] 關聯加連結：開核准單、沒有寫入', 'approval_required' === $e8['code'] && $e8['approval_id'] > 0 && ! in_array( $t_pc . '-' . $t_pg2, $links(), true ), $e8['code'] . ' ' . mb_substr( $e8['text'], 0, 200 ) );
			YSApprovalRepository::approve( $e8['approval_id'], $t_admin, 24 );
			$e9 = $t_call( $A['relation-update'], $rarg + [ YSToolCatalog::APPROVAL_ARG => $e8['approval_id'] ] );
			$t_ok( '[9] 關聯核准後重送：寫入', false === $e9['error'] && in_array( $t_pc . '-' . $t_pg2, $links(), true ), $e9['code'] . ' ' . mb_substr( $e9['text'], 0, 200 ) );
		}

		// 授權改成自動：不破壞的直接執行，破壞性的一定開核准單。
		YSGrantRepository::replace( $t_agent, array_merge( $grants, [ $A['options-update'] => 'auto', $A['relation-update'] => 'auto' ] ), YSGrantRepository::SET_BY_ADMIN );
		YSRequestContext::set( YSAgentRepository::find( $t_agent ), '127.0.0.1' );
		$eg2 = $t_call( $A['options-get'], [ 'page' => $hslug ] );
		$ea  = $t_call( $A['options-update'], [ 'page' => $hslug, 'expected_hash' => (string) ( $eg2['sc']['hash'] ?? '' ), 'values' => [ 'slide' => [ [ 'slide-image' => $t_att1, 'slide-url' => '/' . $T . '-auto/' ] ] ] ] );
		$t_ok( '[9] 授權自動：項目數不變的修改直接執行', false === $ea['error'] && 0 === $ea['approval_id'] && false !== strpos( (string) ( get_option( $hslug )['slide']['item-0']['slide-url'] ?? '' ), '-auto' ), $ea['code'] . ' ' . mb_substr( $ea['text'], 0, 200 ) );
		$eg3  = $t_call( $A['options-get'], [ 'page' => $hslug ] );
		$eb   = $t_call( $A['options-update'], [ 'page' => $hslug, 'expected_hash' => (string) ( $eg3['sc']['hash'] ?? '' ), 'values' => [ 'slide' => [] ] ] );
		$brow = $eb['approval_id'] > 0 ? YSApprovalRepository::find( $eb['approval_id'] ) : null;
		$t_ok( '[9] 授權自動：清空輪播升成破壞性、開核准單、沒有寫入', 'approval_required' === $eb['code'] && is_array( $brow ) && 'destructive' === (string) ( $brow['risk'] ?? '' ) && 1 === count( (array) ( get_option( $hslug )['slide'] ?? [] ) ), $eb['code'] . ' ' . $t_json( [ $brow['risk'] ?? null ] ) . ' ' . mb_substr( $eb['text'], 0, 200 ) );
		if ( $t_rel_id > 0 ) {
			$er   = $t_call( $A['relation-update'], [ 'relation' => $t_rel_id, 'remove' => [ [ 'parent_id' => $t_pc, 'child_id' => $t_pg2 ] ] ] );
			$rrow = $er['approval_id'] > 0 ? YSApprovalRepository::find( $er['approval_id'] ) : null;
			$t_ok( '[9] 授權自動：關聯移除連結升成破壞性、開核准單、沒有移除', 'approval_required' === $er['code'] && is_array( $rrow ) && 'destructive' === (string) ( $rrow['risk'] ?? '' ) && in_array( $t_pc . '-' . $t_pg2, $links(), true ), $er['code'] . ' ' . mb_substr( $er['text'], 0, 200 ) );
		}

		// 核准後資料被改過：重送時樂觀鎖擋下。
		$erow = $t_raw( $eid );
		$sarg = [ 'cct' => $cslug, 'item_id' => $eid, 'expected_modified' => (string) ( $erow['cct_modified'] ?? '' ), 'fields' => [ 'source' => $T . '-e2e-來源' ] ];
		$e10  = $t_call( $A['cct-item-save'], $sarg );
		YSApprovalRepository::approve( $e10['approval_id'], $t_admin, 24 );
		$wpdb->update( $t_tc_table, [ 'cct_modified' => '2001-01-01 00:00:00' ], [ '_ID' => $eid ], [ '%s' ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		$e11 = $t_call( $A['cct-item-save'], $sarg + [ YSToolCatalog::APPROVAL_ARG => $e10['approval_id'] ] );
		$t_ok( '[9] 核准後資料被改過：重送被樂觀鎖擋下、沒寫入', 'approval_required' === $e10['code'] && true === $e11['error'] && 'ys_mcp_jet_stale' === $e11['code'] && '' === (string) $t_raw( $eid )['source'], $e11['code'] . ' ' . $e11['text'] );
		// 刪除一律要核准。
		$darg = [ 'cct' => $cslug, 'item_id' => $eid, 'expected_modified' => '2001-01-01 00:00:00' ];
		$e12  = $t_call( $A['cct-item-delete'], $darg );
		$t_ok( '[9] 刪除：開核准單、沒有刪', 'approval_required' === $e12['code'] && null !== $t_raw( $eid ), $e12['code'] );
		YSApprovalRepository::approve( $e12['approval_id'], $t_admin, 24 );
		$e13 = $t_call( $A['cct-item-delete'], $darg + [ YSToolCatalog::APPROVAL_ARG => $e12['approval_id'] ] );
		$t_ok( '[9] 刪除核准後重送：刪掉', false === $e13['error'] && null === $t_raw( $eid ), $e13['code'] . ' ' . mb_substr( $e13['text'], 0, 200 ) );
	}
	YSRequestContext::clear();
} catch ( \Throwable $e ) {
	$t_ok( '[例外] ' . get_class( $e ), false, $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
} finally {
	/* ───── 清理 ───── */
	if ( class_exists( YSRequestContext::class ) ) {
		YSRequestContext::clear();
	}
	wp_set_current_user( $t_admin );
	if ( null !== $t_mods_rp ) {
		$t_mods_rp->setValue( jet_engine()->modules, $t_mods_av );
	}
	foreach ( $t_filters as $f ) {
		remove_filter( $f[0], $f[1], $f[2] );
	}
	if ( $t_reg_meta ) {
		unregister_post_meta( 'post', $K . 'text' );
	}
	// meta box 設定還原並讀回。
	if ( $t_none === $t_mb_raw ) {
		delete_option( $t_mb_opt );
		$mb_back = $t_none === get_option( $t_mb_opt, $t_none );
	} else {
		update_option( $t_mb_opt, $t_mb_raw );
		wp_cache_delete( $t_mb_opt, 'options' );
		$mb_back = maybe_serialize( $t_mb_raw ) === maybe_serialize( get_option( $t_mb_opt ) );
	}
	$t_ok( '[清理] ' . $t_mb_opt . ' 還原成原本的值並讀回（沒有 ysmcp03-140j 的 meta box）', $mb_back && [] === array_filter( array_keys( (array) get_option( $t_mb_opt, [] ) ), static fn( $k ) => 0 === strpos( (string) $k, $P ) ) );
	// 暫時 CCT。
	if ( null !== $t_tc ) {
		$t_tc->db->drop_table();
		$t_mgr->register_instance( $t_tc->get_arg( 'slug' ), null );
	}
	// 暫時選項頁（記憶體）。
	foreach ( $t_pages as $slug ) {
		unset( $t_ops->registered_pages[ $slug ] );
	}
	// 代理、核准單、稽核。
	if ( $t_agent > 0 ) {
		$ag = YSAgentRepository::find( $t_agent );
		if ( is_array( $ag ) && $T . '-agent' === $ag['name'] ) {
			YSAgentRepository::revoke( $t_agent );
			YSAgentRepository::delete( $t_agent );
		}
		$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $t_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $t_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		$left_a = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $t_agent ) ) // phpcs:ignore WordPress.DB
			+ (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d', $t_agent ) ); // phpcs:ignore WordPress.DB
		$t_ok( '[清理] 測試代理、核准單、稽核紀錄刪掉', null === YSAgentRepository::find( $t_agent ) && 0 === $left_a );
	}
	if ( null !== $t_updraft ) {
		YSSettings::set( 'updraft_pre_backup', $t_updraft );
	}
	// 文章、附件、分類項目、帳號、關聯與連結表、CCT 資料表、option：刪掉再讀回。
	$t_sweep( true );
	$left = $t_sweep( false );
	$t_ok( '[清理] ysmcp03-140j 的文章與附件、分類項目、帳號、暫時關聯、連結表與 CCT 資料表、option 都刪掉（讀回全 0）', 0 === array_sum( $left ), $t_json( $left ) );
	if ( $t_rel_id > 0 ) {
		$t_ok( '[清理] jet_post_types 沒有暫時關聯、連結表不在', 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_pt_table} WHERE id = %d", $t_rel_id ) ) && null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'jet_rel_' . $t_rel_id ) ) ); // phpcs:ignore WordPress.DB
	}
	if ( '' !== $t_tc_table ) {
		$t_ok( '[清理] 暫時 CCT 資料表刪掉', null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t_tc_table ) ) ); // phpcs:ignore WordPress.DB
	}
	$left_m = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( $K ) . '%' ) ) // phpcs:ignore WordPress.DB
		+ (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->termmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( $K ) . '%' ) ) // phpcs:ignore WordPress.DB
		+ (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( $K ) . '%' ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[清理] ysmcp03j_ 的 meta（文章、分類項目、使用者）都沒有了', 0 === $left_m, (string) $left_m );
}

echo "小計：PASS {$t_pass}／FAIL {$t_fail}／SKIP {$t_skip}\n";
if ( $t_fail > 0 ) {
	exit( 1 );
}
