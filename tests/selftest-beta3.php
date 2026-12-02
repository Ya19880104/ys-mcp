<?php
/**
 * YS MCP 0.2.0-beta.3 自我測試（在 WordPress 內執行，要用管理員帳號）
 *
 * 用法（DEV）：wp eval-file wp-content/plugins/ys-mcp/tests/selftest-beta3.php --user=<管理員>
 * 涵蓋：
 * 1 不公開的自訂類型（public=false 且 publicly_queryable=false）預設不給文章工具：判斷、例外、清單／讀取／修訂／meta／
 *   REST 通道（GET 也擋）／留言／媒體使用處／post-types-list 的 closed_private_types、filter 與模組 open_post_types 開放、交易類型開放不了。
 * 2 register_setting 寫常數（self::、static::、Foo::、\Ns\Foo::、define、檔案層級 const）還原成 option 名稱；模組 e2e。
 * 3 靜態掃描快取的檔案指紋：略過 vendor／node_modules、改檔加檔換指紋、只有 module-* 工具呼叫時才比對與計算。
 * 4 rankmath-term-seo-get／update：權限、樂觀鎖、robots 白名單、canonical 只准本站、reset、讀回、預覽、條件核准；工具包與預設組合。
 * 5 blocksy 工具包：選單層數、下拉預設、遮蔽、輸出上限、keys／section、單篇設定（read_post、不公開類型與交易類型排除）、指引句子。
 * 6 module-block-example：kind／kind_attribute 篩選、站上沒有實例時回 profile 的 extra.examples（source=profile）、只補站上沒用過的版型。
 * 7 CLI --pack 選擇器：core-blocks 與 ys-mcp-core-blocks 都收、找不到時列出可用名稱。
 * 8 版本。
 * 自建的資料一律帶 ysmcpb3 前綴（文章、附件、留言、分類項目、option、暫存資料夾），結束時讀回名稱確認後刪除。
 * 假模組只存在這個程序（filter ys_mcp_modules），它讓靜態掃描快取多一筆，結束時刪掉。任何一項失敗：印出 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\Blocksy\YSBlocksyPack;
use YangSheep\MCP\Tools\Blocksy\YSBlocksyTools;
use YangSheep\MCP\Tools\Core\YSCommentTools;
use YangSheep\MCP\Tools\Core\YSCorePack;
use YangSheep\MCP\Tools\Core\YSMediaWriteTools;
use YangSheep\MCP\Tools\Core\YSPostLifecycleTools;
use YangSheep\MCP\Tools\Core\YSPostMetaTools;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Core\YSRestRoutes;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\Modules\YSModuleSource;
use YangSheep\MCP\Tools\Modules\YSModulesPack;
use YangSheep\MCP\Tools\Modules\YSModuleTools;
use YangSheep\MCP\Tools\RankMath\YSRankMathPack;
use YangSheep\MCP\Tools\RankMath\YSRankMathTermTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPackRegistry;
use YangSheep\MCP\Policy\YSToolScope;

$b3_fail  = 0;
$b3_pass  = 0;
$b3_skip  = 0;
$b3_check = static function ( string $label, bool $ok ) use ( &$b3_fail, &$b3_pass ): void {
	if ( $ok ) {
		++$b3_pass;
		echo "PASS  {$label}\n";
	} else {
		++$b3_fail;
		echo "FAIL  {$label}\n";
	}
};
$b3_try = static function ( string $label, callable $fn ) use ( $b3_check ): void {
	try {
		$b3_check( $label, true === $fn() );
	} catch ( \Throwable $e ) {
		$b3_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$b3_skipped = static function ( string $label, string $why ) use ( &$b3_skip ): void {
	++$b3_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$b3_code = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : '（不是錯誤）';
$b3_priv = static function ( string $class, string $method, array $args ) {
	$ref = new \ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$ref->setAccessible( true );
	}
	return $ref->invokeArgs( null, $args );
};
$b3_static = static function ( string $class, string $prop ) {
	$ref = new \ReflectionProperty( $class, $prop );
	if ( PHP_VERSION_ID < 80100 ) {
		$ref->setAccessible( true );
	}
	return $ref->getValue();
};
$b3_set_static = static function ( string $class, string $prop, $value ): void {
	$ref = new \ReflectionProperty( $class, $prop );
	if ( PHP_VERSION_ID < 80100 ) {
		$ref->setAccessible( true );
	}
	$ref->setValue( null, $value );
};

if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行：wp eval-file … --user=<管理員>\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
$b3_admin = get_current_user_id();

// ─── 建測試資料（全部帶 ysmcpb3）───
$b3_created = [
	'posts'    => [],
	'comments' => [],
	'terms'    => [],
	'options'  => [],
	'dirs'     => [],
];
$b3_rmdir   = static function ( string $dir ) use ( &$b3_rmdir ): void {
	if ( ! is_dir( $dir ) || false === strpos( basename( $dir ), 'ysmcpb3' ) && false === strpos( $dir, '/ysmcpb3' ) ) {
		return;
	}
	foreach ( (array) scandir( $dir ) as $item ) {
		if ( '.' === $item || '..' === $item ) {
			continue;
		}
		$path = $dir . '/' . $item;
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			$b3_rmdir( $path );
		} else {
			unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}
	rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
};
$b3_write  = static function ( string $path, string $text ): void {
	if ( ! is_dir( dirname( $path ) ) ) {
		mkdir( dirname( $path ), 0700, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
	}
	file_put_contents( $path, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
};

register_post_type(
	'ysmcpb3_private',
	[
		'label'              => 'ysmcpb3 private',
		'public'             => false,
		'publicly_queryable' => false,
		'show_ui'            => true,
		'show_in_rest'       => true,
		'rest_base'          => 'ysmcpb3-private',
		'supports'           => [ 'title', 'editor', 'revisions', 'custom-fields', 'comments' ],
	]
);
register_post_type(
	'ysmcpb3_modtype',
	[
		'label'              => 'ysmcpb3 module type',
		'public'             => false,
		'publicly_queryable' => false,
		'show_ui'            => true,
	]
);
register_post_type(
	'ysmcpb3_public',
	[
		'label'   => 'ysmcpb3 public',
		'public'  => true,
		'show_ui' => true,
	]
);
YSPostTools::reset_type_cache();
YSRestRoutes::reset();

$b3_att = (int) wp_insert_attachment(
	[
		'post_title'     => 'ysmcpb3-att',
		'post_mime_type' => 'image/png',
		'post_status'    => 'inherit',
	],
	false,
	0,
	true
);
if ( $b3_att > 0 ) {
	$b3_created['posts'][] = $b3_att;
}
$b3_hidden = (int) wp_insert_post(
	[
		'post_type'    => 'ysmcpb3_private',
		'post_title'   => 'ysmcpb3-private-post',
		'post_status'  => 'draft',
		'post_content' => '<!-- wp:qqb3/card {"kind":"split"} /-->' . "\n" . '<img class="wp-image-' . $b3_att . '" src="x.png">',
	]
);
$b3_created['posts'][] = $b3_hidden;
$b3_public = (int) wp_insert_post(
	[
		'post_type'    => 'post',
		'post_title'   => 'ysmcpb3-public-post',
		'post_status'  => 'draft',
		'post_content' => '<!-- wp:paragraph --><p><img class="wp-image-' . $b3_att . '" src="x.png"></p><!-- /wp:paragraph -->',
	]
);
$b3_created['posts'][] = $b3_public;

// ═══════════════ 1. 不公開的自訂類型 ═══════════════
$b3_try(
	'[1] 判斷：ysmcpb3_private 不公開；ysmcpb3_public、post、page 不是；沒註冊的類型算不公開；elementor_component 是例外',
	static function (): bool {
		return YSPostTools::is_hidden_type( 'ysmcpb3_private' )
			&& ! YSPostTools::is_hidden_type( 'ysmcpb3_public' )
			&& ! YSPostTools::is_hidden_type( 'post' )
			&& ! YSPostTools::is_hidden_type( 'page' )
			&& YSPostTools::is_hidden_type( 'ysmcpb3_ghost' )
			&& ! YSPostTools::is_hidden_type( 'elementor_component' )
			&& YSPostTools::is_restricted_type( 'ysmcpb3_private' )
			&& in_array( 'ysmcpb3_private', YSPostTools::hidden_types(), true );
	}
);
$b3_try(
	'[1] allowed_post_types／taxonomy_source_types 不含不公開類型，含公開的自訂類型',
	static function (): bool {
		return ! in_array( 'ysmcpb3_private', YSPostTools::allowed_post_types(), true )
			&& in_array( 'ysmcpb3_public', YSPostTools::allowed_post_types(), true )
			&& ! in_array( 'ysmcpb3_private', YSPostTools::taxonomy_source_types(), true );
	}
);
$b3_try(
	'[1] 讀取入口：post-get、posts-list（post_type=ysmcpb3_private）、post-revisions、post-meta-get 都拒絕',
	static function () use ( $b3_hidden ): bool {
		$get  = YSPostTools::get_post( [ 'post_id' => $b3_hidden ] );
		$list = YSPostTools::list_posts( [ 'post_type' => 'ysmcpb3_private' ] );
		$rev  = YSPostLifecycleTools::list_revisions( [ 'post_id' => $b3_hidden ] );
		$meta = YSPostMetaTools::get_meta( [ 'post_id' => $b3_hidden ] );
		return is_wp_error( YSPostTools::resolve( [ 'post_id' => $b3_hidden ] ) ) && is_wp_error( $get ) && is_wp_error( $list ) && is_wp_error( $rev ) && is_wp_error( $meta );
	}
);
$b3_try(
	'[1] posts-list 的搜尋（post_type=any 或預設）不會帶出不公開類型的文章',
	static function () use ( $b3_hidden ): bool {
		$list = YSPostTools::list_posts( [ 'search' => 'ysmcpb3-private-post', 'status' => 'any' ] );
		if ( is_wp_error( $list ) ) {
			return true; // 拒絕也算沒帶出。
		}
		foreach ( (array) ( $list['items'] ?? [] ) as $item ) {
			if ( (int) ( $item['id'] ?? 0 ) === $b3_hidden ) {
				return false;
			}
		}
		return true;
	}
);
$b3_try(
	'[1] REST 通道：/wp/v2/ysmcpb3-private（含 /{id}）GET 也封鎖；/wp/v2/posts 照舊',
	static function (): bool {
		$a = YSRestRoutes::blocked( '/wp/v2/ysmcpb3-private', 'GET' );
		$b = YSRestRoutes::blocked( '/wp/v2/ysmcpb3-private/123', 'GET' );
		$c = YSRestRoutes::blocked( '/wp/v2/ysmcpb3-private', 'POST' );
		return false !== strpos( $a, 'ysmcpb3_private' ) && '' !== $b && '' !== $c && '' === YSRestRoutes::blocked( '/wp/v2/posts', 'GET' );
	}
);
$b3_try(
	'[1] $wpdb 直查的排除片段含不公開類型與交易類型',
	static function (): bool {
		[ $sql, $types ] = YSPostTools::restricted_types_sql();
		return false !== strpos( $sql, 'NOT IN' ) && in_array( 'ysmcpb3_private', $types, true ) && in_array( 'shop_order', $types, true ) && ! in_array( 'ysmcpb3_public', $types, true );
	}
);
$b3_try(
	'[1] post-types-list：items 不含、closed_private_types 列出 ysmcpb3_private（只名稱）',
	static function (): bool {
		$out   = YSPostLifecycleTools::list_types();
		$names = array_column( (array) $out['items'], 'name' );
		return ! in_array( 'ysmcpb3_private', $names, true ) && in_array( 'ysmcpb3_private', (array) ( $out['closed_private_types'] ?? [] ), true );
	}
);
$b3_comment_hidden = (int) wp_insert_comment(
	[
		'comment_post_ID'  => $b3_hidden,
		'comment_content'  => 'ysmcpb3-comment-hidden',
		'comment_approved' => 0,
		'comment_type'     => 'comment',
	]
);
$b3_comment_public = (int) wp_insert_comment(
	[
		'comment_post_ID'  => $b3_public,
		'comment_content'  => 'ysmcpb3-comment-public',
		'comment_approved' => 0,
		'comment_type'     => 'comment',
	]
);
$b3_created['comments'] = array_filter( [ $b3_comment_hidden, $b3_comment_public ] );
$b3_try(
	'[1] comments-list：不公開類型文章的留言不列，一般文章的照列',
	static function (): bool {
		$hidden = YSCommentTools::list_comments( [ 'search' => 'ysmcpb3-comment-hidden' ] );
		$public = YSCommentTools::list_comments( [ 'search' => 'ysmcpb3-comment-public' ] );
		return 0 === (int) $hidden['total'] && 1 === (int) $public['total'];
	}
);
$b3_try(
	'[1] 媒體「用在哪裡」：不公開類型只留類型、不給標題；一般文章照給標題',
	static function () use ( $b3_priv, $b3_att, $b3_hidden, $b3_public ): bool {
		$usage = $b3_priv( YSMediaWriteTools::class, 'usage', [ $b3_att ] );
		$rows  = [];
		foreach ( (array) $usage['content'] as $row ) {
			$rows[ (int) $row['id'] ] = $row;
		}
		return isset( $rows[ $b3_hidden ], $rows[ $b3_public ] ) && '（不公開的內容）' === $rows[ $b3_hidden ]['title'] && 'ysmcpb3-public-post' === $rows[ $b3_public ]['title'];
	}
);
$b3_open = static fn( array $types ): array => array_merge( $types, [ 'ysmcpb3_private', 'shop_order' ] );
add_filter( 'ys_mcp_open_post_types', $b3_open );
YSPostTools::reset_type_cache();
YSRestRoutes::reset();
$b3_try(
	'[1] filter ys_mcp_open_post_types 開放：清單、讀取、REST 都恢復；交易類型（shop_order）開放不了',
	static function () use ( $b3_hidden ): bool {
		return ! YSPostTools::is_hidden_type( 'ysmcpb3_private' )
			&& in_array( 'ysmcpb3_private', YSPostTools::allowed_post_types(), true )
			&& ! is_wp_error( YSPostTools::resolve( [ 'post_id' => $b3_hidden ] ) )
			&& '' === YSRestRoutes::blocked( '/wp/v2/ysmcpb3-private', 'GET' )
			&& YSPostTools::is_restricted_type( 'shop_order' );
	}
);
remove_filter( 'ys_mcp_open_post_types', $b3_open );
YSPostTools::reset_type_cache();
YSRestRoutes::reset();
$b3_try(
	'[1] 拿掉 filter 後又關回去',
	static fn(): bool => YSPostTools::is_hidden_type( 'ysmcpb3_private' ) && is_wp_error( YSPostTools::resolve( [ 'post_id' => $b3_hidden ] ) )
);
$b3_try(
	'[1] 模組 profile 的 open_post_types：只收合法名稱、最多 20 個',
	static function () use ( $b3_priv ): bool {
		$names = [ 'ysmcpb3_private', 'Bad Name!', str_repeat( 'a', 21 ) ];
		for ( $i = 0; $i < 25; $i++ ) {
			$names[] = 'ysmcpb3_t' . $i;
		}
		$clean = $b3_priv( YSModuleRegistry::class, 'clean_extra', [ [ 'open_post_types' => $names ] ] );
		return 'ysmcpb3_private' === $clean['open_post_types'][0] && ! in_array( 'Bad Name!', $clean['open_post_types'], true ) && count( $clean['open_post_types'] ) <= 20;
	}
);

// ═══════════════ 2. register_setting 寫常數 ═══════════════
$b3_try(
	'[2] setting_constants：self::／static::／\\Ns\\Foo::／Foo::（帶型別）／define／檔案層級 const 都還原；同名常數取對的類別；變數不算',
	static function (): bool {
		$src  = "<?php\nnamespace Acme\\Admin;\nclass Settings {\n\tconst OPTION = 'ysmcpb3_c_self';\n\tpublic function r() {\n\t\tregister_setting( 'g', self::OPTION );\n\t\tregister_setting( self::GROUP, static::OTHER, [ 'type' => 'array' ] );\n\t}\n\tconst OTHER = 'ysmcpb3_c_static';\n}\n";
		$src .= "<?php\nclass Other { const OPTION = 'ysmcpb3_c_wrong'; }\nclass Uses {\n\tfunction r() {\n\t\tregister_setting( 'g', \\Acme\\Admin\\Settings::OPTION );\n\t\tregister_setting( 'g', Foo::KEY );\n\t\tregister_setting( 'g', YSMCPB3_DEF );\n\t\tregister_setting( 'g', YSMCPB3_FILE_CONST );\n\t\tregister_setting( 'g', \$dynamic );\n\t\tregister_setting( 'g', 'ysmcpb3_c_literal' );\n\t}\n}\nclass Foo { const string KEY = 'ysmcpb3_c_typed'; }\n";
		$src .= "<?php\nconst YSMCPB3_FILE_CONST = 'ysmcpb3_c_file';\ndefine( 'YSMCPB3_DEF', 'ysmcpb3_c_define' );\n";
		$got = YSModuleSource::setting_constants( $src );
		sort( $got );
		$want = [ 'ysmcpb3_c_define', 'ysmcpb3_c_file', 'ysmcpb3_c_self', 'ysmcpb3_c_static', 'ysmcpb3_c_typed' ];
		$all  = YSModuleSource::setting_literals( $src );
		return $want === $got && in_array( 'ysmcpb3_c_literal', $all, true ) && in_array( 'ysmcpb3_c_self', $all, true ) && ! in_array( 'ysmcpb3_c_wrong', $all, true );
	}
);
$b3_try(
	'[2] 找不到類別時退回同名常數的值（之後由 get_registered_settings 過濾）；沒有 register_setting 的原始碼回空',
	static function (): bool {
		$src = "<?php\nclass A { const OPT = 'ysmcpb3_c_fallback'; }\nclass B { function r() { register_setting( 'g', Missing::OPT ); } }\n";
		return [ 'ysmcpb3_c_fallback' ] === YSModuleSource::setting_constants( $src ) && [] === YSModuleSource::setting_constants( "<?php\nconst X = 'ysmcpb3_c_x';\n" );
	}
);
$b3_try(
	'[2] docs/module-contract.md 有「字串最可靠、也支援常數」的段落與 open_post_types',
	static function (): bool {
		$doc = (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'docs/module-contract.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return false !== strpos( $doc, '直接寫字串最可靠' ) && false !== strpos( $doc, 'self::OPTION' ) && false !== strpos( $doc, 'open_post_types' );
	}
);

// ═══════════════ 3. 檔案指紋（純函式） ═══════════════
$b3_fp_dir                = trailingslashit( get_temp_dir() ) . 'ysmcpb3-fp-' . wp_generate_password( 6, false, false );
$b3_created['dirs'][]     = $b3_fp_dir;
$b3_write( $b3_fp_dir . '/main.php', "<?php\n// ysmcpb3 main\n" );
$b3_write( $b3_fp_dir . '/inc/a.php', "<?php\n// a\n" );
$b3_write( $b3_fp_dir . '/vendor/v.php', "<?php\n// v\n" );
$b3_write( $b3_fp_dir . '/node_modules/n.php', "<?php\n// n\n" );
$b3_write( $b3_fp_dir . '/blocks/x/block.json', '{"name":"ysmcpb3/x"}' );
$b3_try(
	'[3] 指紋：同樣的檔案同樣的值；改 vendor、node_modules 不換；改 includes 的修改時間、加檔、改 block.json 都換',
	static function () use ( $b3_fp_dir, $b3_write ): bool {
		$main = $b3_fp_dir . '/main.php';
		$f0   = YSModuleSource::fingerprint( $b3_fp_dir, $main );
		$ok   = '' !== $f0 && $f0 === YSModuleSource::fingerprint( $b3_fp_dir, $main );
		$b3_write( $b3_fp_dir . '/vendor/v.php', "<?php\n// v changed, longer\n" );
		$b3_write( $b3_fp_dir . '/node_modules/n.php', "<?php\n// n changed, longer\n" );
		$ok = $ok && $f0 === YSModuleSource::fingerprint( $b3_fp_dir, $main );
		touch( $b3_fp_dir . '/inc/a.php', time() + 30 );
		$f1 = YSModuleSource::fingerprint( $b3_fp_dir, $main );
		$b3_write( $b3_fp_dir . '/inc/b.php', "<?php\n// b\n" );
		$f2 = YSModuleSource::fingerprint( $b3_fp_dir, $main );
		$b3_write( $b3_fp_dir . '/blocks/x/block.json', '{"name":"ysmcpb3/x","title":"changed"}' );
		$f3 = YSModuleSource::fingerprint( $b3_fp_dir, $main );
		return $ok && $f1 !== $f0 && $f2 !== $f1 && $f3 !== $f2;
	}
);
$b3_try(
	'[3] 單檔模組只看主檔；上限 2000 檔、深度 6',
	static function () use ( $b3_fp_dir, $b3_write ): bool {
		$main = $b3_fp_dir . '/main.php';
		$s0   = YSModuleSource::fingerprint( '', $main );
		$b3_write( $main, "<?php\n// ysmcpb3 main changed\n" );
		$s1 = YSModuleSource::fingerprint( '', $main );
		return '' !== $s0 && $s0 !== $s1 && 2000 === YSModuleSource::FINGERPRINT_MAX_FILES && 6 === YSModuleSource::FINGERPRINT_DEPTH && in_array( 'vendor', YSModuleSource::SKIP_DIRS, true ) && in_array( 'node_modules', YSModuleSource::SKIP_DIRS, true );
	}
);

// ═══════════════ 假模組（2、3、6 的 e2e） ═══════════════
$b3_mod_dir            = trailingslashit( get_temp_dir() ) . 'ysmcpb3-mod-' . wp_generate_password( 6, false, false );
$b3_created['dirs'][]  = $b3_mod_dir;
$b3_mod_main           = $b3_mod_dir . '/qq-b3mod.php';
$b3_write( $b3_mod_main, "<?php\n/**\n * Plugin Name: QQ B3 test module\n * Version: 1.0.0\n * Text Domain: qq-b3mod\n */\n" );
$b3_write( $b3_mod_dir . '/includes/settings.php', "<?php\nnamespace QqB3;\nclass Settings {\n\tconst OPTION = 'ysmcpb3_const_setting';\n\tpublic function init() {\n\t\tregister_setting( 'qq_b3', self::OPTION, [ 'type' => 'array' ] );\n\t}\n}\n" );
$b3_write( $b3_mod_dir . '/blocks/card/block.json', (string) wp_json_encode( [ 'apiVersion' => 3, 'name' => 'qqb3/card', 'title' => 'qqb3 card', 'category' => 'widgets', 'attributes' => [ 'kind' => [ 'type' => 'string', 'enum' => [ 'basic', 'split' ], 'default' => 'basic' ], 'title' => [ 'type' => 'string' ] ] ] ) );
$b3_mod_entry = [
	'slug'        => 'qq-b3mod',
	'kind'        => 'plugin',
	'name'        => 'QQ B3 test module',
	'version'     => '1.0.0',
	'author'      => '',
	'text_domain' => 'qq-b3mod',
	'file'        => $b3_mod_main,
	'dir'         => $b3_mod_dir,
	'mtime'       => (int) filemtime( $b3_mod_main ),
	'reasons'     => [ 'allowlist' ],
	'excluded'    => '',
	'product'     => false,
	'update_uri'  => '',
	'stop'        => [],
];
$b3_modules_filter = static function ( $out ) use ( $b3_mod_entry ) {
	$out             = is_array( $out ) ? $out : [];
	$out['qq-b3mod'] = $b3_mod_entry;
	return $out;
};
$b3_profile_filter = static function ( $extra, $slug ) {
	if ( 'qq-b3mod' !== $slug ) {
		return $extra;
	}
	$extra                    = is_array( $extra ) ? $extra : [];
	$extra['examples']        = [
		[
			'title'       => 'ysmcpb3 split',
			'description' => '左右分欄版型',
			'markup'      => "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:qqb3/card {\"kind\":\"split\",\"title\":\"A\"} /--></div>\n<!-- /wp:group -->",
		],
		[
			'title'  => 'ysmcpb3 basic',
			'markup' => '<!-- wp:qqb3/card {"title":"B"} /-->',
		],
		[
			'title'  => 'ysmcpb3 unrelated',
			'markup' => '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->',
		],
	];
	$extra['open_post_types'] = [ 'ysmcpb3_modtype' ];
	return $extra;
};
add_filter( 'ys_mcp_modules', $b3_modules_filter );
add_filter( 'ys_mcp_module_profile', $b3_profile_filter, 10, 2 );
$b3_block_registered = register_block_type( $b3_mod_dir . '/blocks/card' );
register_setting( 'qq_b3', 'ysmcpb3_const_setting', [ 'type' => 'array' ] );
add_option( 'ysmcpb3_const_setting', [ 'k' => 'v' ], '', false );
$b3_created['options'][] = 'ysmcpb3_const_setting';
YSModuleRegistry::verify_sources( false );
YSModuleRegistry::reset();
YSPostTools::reset_type_cache();

$b3_try(
	'[e2e] 假模組被偵測到、區塊歸給它',
	static fn(): bool => null !== YSModuleRegistry::info( 'qq-b3mod' ) && $b3_block_registered instanceof \WP_Block_Type && 'qq-b3mod' === YSModuleRegistry::module_of_block( 'qqb3/card' )
);
$b3_try(
	'[1] 模組 open_post_types 開放自己的不公開類型（ysmcpb3_modtype），其他不公開類型照樣關',
	static fn(): bool => ! YSPostTools::is_hidden_type( 'ysmcpb3_modtype' ) && YSPostTools::is_hidden_type( 'ysmcpb3_private' ) && in_array( 'ysmcpb3_modtype', YSPostTools::opened_types(), true )
);
$b3_try(
	'[2] e2e：模組用 self::OPTION 註冊的設定出現在 module-options-get（options_of）',
	static function (): bool {
		$opts = YSModuleRegistry::options_of( 'qq-b3mod' );
		return isset( $opts['ysmcpb3_const_setting'] );
	}
);

// ═══════════════ 3. 指紋與快取（e2e） ═══════════════
$b3_try(
	'[3] 不是 module-* 工具的請求：讀快取不算指紋（fingerprints 沒被計算）、cache_state 只看簽章',
	static function () use ( $b3_static ): bool {
		YSModuleRegistry::verify_sources( false );
		YSModuleRegistry::reset();
		YSModuleRegistry::profiles();
		YSModuleRegistry::options_of( 'qq-b3mod' );
		return null === $b3_static( YSModuleRegistry::class, 'fingerprints' ) && 'cached' === YSModuleRegistry::cache_state();
	}
);
$b3_try(
	'[3] module-* 工具呼叫時（verify_sources）：快取沒有指紋或指紋不同就是 stale，讀一次後重掃並存指紋',
	static function (): bool {
		YSModuleRegistry::verify_sources( true );
		$before = YSModuleRegistry::cache_state();
		YSModuleRegistry::profiles();
		return 'stale' === $before && 'cached' === YSModuleRegistry::cache_state();
	}
);
$b3_write( $b3_mod_dir . '/includes/more.php', "<?php\nnamespace QqB3;\nclass More {\n\tconst KEY = 'ysmcpb3_const_second';\n\tpublic function init() {\n\t\tregister_setting( 'qq_b3', self::KEY );\n\t}\n}\n" );
touch( $b3_mod_dir . '/includes/more.php', time() + 5 );
register_setting( 'qq_b3', 'ysmcpb3_const_second' );
add_option( 'ysmcpb3_const_second', 'ysmcpb3', '', false );
$b3_created['options'][] = 'ysmcpb3_const_second';
$b3_try(
	'[3] 同版本、主檔沒動、只加了 includes/more.php：一般請求照用舊快取（看不到新設定）',
	static function (): bool {
		YSModuleRegistry::verify_sources( false );
		YSModuleRegistry::reset();
		return ! isset( YSModuleRegistry::options_of( 'qq-b3mod' )['ysmcpb3_const_second'] );
	}
);
$b3_try(
	'[3] module-* 工具呼叫時比對指紋發現不同 → 重掃，看得到新設定',
	static function (): bool {
		YSModuleRegistry::verify_sources( true );
		$state = YSModuleRegistry::cache_state();
		$opts  = YSModuleRegistry::options_of( 'qq-b3mod' );
		return 'stale' === $state && isset( $opts['ysmcpb3_const_second'] ) && 'cached' === YSModuleRegistry::cache_state();
	}
);
$b3_try(
	'[3] module-* 工具的 execute 會打開 verify_sources（其他包的工具不會）',
	static function () use ( $b3_static ): bool {
		YSModuleRegistry::verify_sources( false );
		$defs = ( new YSModulesPack() )->abilities();
		$res  = call_user_func( $defs['list']['execute'], [] );
		return is_array( $res ) && true === $b3_static( YSModuleRegistry::class, 'verify_sources' );
	}
);

// ═══════════════ 6. module-block-example 的 profile 範例 ═══════════════
YSModuleRegistry::verify_sources( true );
YSModuleRegistry::reset();
$b3_try(
	'[6] 版型屬性：預設找 kind（不拿 align）；kind_of 沒寫時用預設值',
	static function (): bool {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( 'qqb3/card' );
		return 'kind' === YSModuleTools::default_kind_attribute( [ 'align' => [ 'type' => 'string' ], 'kind' => [ 'type' => 'string' ] ] )
			&& '' === YSModuleTools::default_kind_attribute( [ 'align' => [ 'type' => 'string' ] ] )
			&& 'tone' === YSModuleTools::default_kind_attribute( [ 'tone' => [ 'type' => 'string', 'enum' => [ 'a' ] ] ] )
			&& 'basic' === YSModuleTools::kind_of( [ 'attrs' => [] ], 'kind', $type )
			&& 'split' === YSModuleTools::kind_of( [ 'attrs' => [ 'kind' => 'split' ] ], 'kind', $type );
	}
);
$b3_try(
	'[6] 站上沒有實例：回 profile_examples（source=profile，含版型值），不相干的範例不回',
	static function (): bool {
		$out = YSModuleTools::block_example( [ 'name' => 'qqb3/card', 'post_status' => 'any' ] );
		if ( ! is_array( $out ) || [] !== $out['examples'] ) {
			return false;
		}
		$p = (array) ( $out['profile_examples'] ?? [] );
		return 2 === count( $p ) && 'profile' === $p[0]['source'] && [ 'split' ] === $p[0]['kinds'] && [ 'basic' ] === $p[1]['kinds'] && 'kind' === $out['kind_attribute']
			&& false !== strpos( (string) $out['note'], 'module-profile 的 extra.examples' );
	}
);
$b3_try(
	'[6] kind=split：只回 split 的 profile 範例；不公開類型文章裡的 split 實例不算站上實例',
	static function (): bool {
		$out = YSModuleTools::block_example( [ 'name' => 'qqb3/card', 'kind' => 'split', 'post_status' => 'any' ] );
		$p   = (array) ( $out['profile_examples'] ?? [] );
		return is_array( $out ) && [] === $out['examples'] && 1 === count( $p ) && 'ysmcpb3 split' === $p[0]['title'] && 0 === (int) $out['total_uses'];
	}
);
$b3_try(
	'[6] kind_attribute 不是宣告的屬性 → 錯誤',
	static fn(): bool => 'ys_mcp_module_kind_attribute' === $b3_code( YSModuleTools::block_example( [ 'name' => 'qqb3/card', 'kind_attribute' => 'nope' ] ) )
);
$b3_card_post          = (int) wp_insert_post(
	[
		'post_type'    => 'post',
		'post_title'   => 'ysmcpb3-card-basic',
		'post_status'  => 'draft',
		'post_content' => '<!-- wp:qqb3/card {"kind":"basic","title":"S"} /-->',
	]
);
$b3_created['posts'][] = $b3_card_post;
YSModuleRegistry::reset();
$b3_try(
	'[6] 站上有 basic 實例：examples 是站上的，profile_examples 只補站上沒用過的 split（missing_on_site）',
	static function (): bool {
		$out = YSModuleTools::block_example( [ 'name' => 'qqb3/card', 'post_status' => 'any' ] );
		$p   = (array) ( $out['profile_examples'] ?? [] );
		return is_array( $out ) && 1 === count( $out['examples'] ) && 1 === count( $p ) && [ 'split' ] === $p[0]['missing_on_site'] && 1 === (int) ( (array) $out['site_kinds'] )['basic'];
	}
);
$b3_try(
	'[6] kind=basic：站上有，不回 profile 範例；kind=split：站上沒有，回 profile 的 split',
	static function (): bool {
		$basic = YSModuleTools::block_example( [ 'name' => 'qqb3/card', 'kind' => 'basic', 'post_status' => 'any' ] );
		$split = YSModuleTools::block_example( [ 'name' => 'qqb3/card', 'kind' => 'split', 'post_status' => 'any' ] );
		return 1 === count( $basic['examples'] ) && ! isset( $basic['profile_examples'] ) && [] === $split['examples'] && 1 === count( (array) $split['profile_examples'] ) && 0 === (int) $split['matched_uses'] && 1 === (int) $basic['matched_uses'];
	}
);
$b3_try(
	'[6] guides/modules.md 有「要看完整範例，請查 module-profile 的 extra.examples」',
	static fn(): bool => false !== strpos( (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'guides/modules.md' ), '要看完整範例，請查 module-profile 的 extra.examples' ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
);

// ═══════════════ 4. Rank Math 分類項目 SEO ═══════════════
$b3_try(
	'[4] 工具包定義：term-seo-get（唯讀）、term-seo-update（寫入，有 validate、preview、approval_when）；robots 白名單在 schema',
	static function (): bool {
		$defs = ( new YSRankMathPack() )->abilities();
		$upd  = $defs['term-seo-update'] ?? [];
		return isset( $defs['term-seo-get'] ) && YSAbilityPolicy::RISK_READ === $defs['term-seo-get']['risk'] && YSAbilityPolicy::RISK_WRITE === ( $upd['risk'] ?? '' )
			&& is_callable( $upd['validate'] ?? null ) && is_callable( $upd['preview'] ?? null ) && is_callable( $upd['approval_when'] ?? null )
			&& [ 'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'noimageindex', 'nosnippet' ] === $upd['input_schema']['properties']['robots']['items']['enum'];
	}
);
$b3_try(
	'[4] 條件核准：改 robots 或 canonical（含 reset）一律核准；只改標題不強制',
	static fn(): bool => ! YSRankMathTermTools::approval_when( [ 'title' => 'x' ] ) && YSRankMathTermTools::approval_when( [ 'robots' => [ 'noindex' ] ] ) && YSRankMathTermTools::approval_when( [ 'canonical_url' => 'https://x' ] ) && YSRankMathTermTools::approval_when( [ 'reset' => [ 'canonical_url' ] ] ) && ! YSRankMathTermTools::approval_when( [ 'reset' => [ 'title' ] ] )
);
$b3_try(
	'[4] 分類法：category 可以；nav_menu、不存在的、YS CART 前綴不行',
	static function (): bool {
		$allowed = YSRankMathTermTools::allowed_taxonomies();
		foreach ( $allowed as $tax ) {
			if ( 0 === strpos( $tax, 'ys_cart' ) || 0 === strpos( $tax, 'ys_ec_' ) ) {
				return false;
			}
		}
		return in_array( 'category', $allowed, true ) && ! in_array( 'nav_menu', $allowed, true )
			&& 'ys_mcp_rm_taxonomy_not_allowed' === ( is_wp_error( YSRankMathTermTools::resolve_term( [ 'taxonomy' => 'nav_menu', 'term_id' => 1 ] ) ) ? YSRankMathTermTools::resolve_term( [ 'taxonomy' => 'nav_menu', 'term_id' => 1 ] )->get_error_code() : '' );
	}
);
$b3_term = wp_insert_term( 'ysmcpb3-term', 'category', [ 'slug' => 'ysmcpb3-term' ] );
$b3_tid  = is_array( $b3_term ) ? (int) $b3_term['term_id'] : 0;
if ( $b3_tid > 0 ) {
	$b3_created['terms'][] = $b3_tid;
}
$b3_tin = [
	'taxonomy' => 'category',
	'term_id'  => $b3_tid,
];
$b3_try(
	'[4] term-seo-get：來源標示、hash；訪客（沒登入）不能讀',
	static function () use ( $b3_tin, $b3_admin ): bool {
		$out = YSRankMathTermTools::get( $b3_tin );
		wp_set_current_user( 0 );
		$guest = YSRankMathTermTools::can_read( $b3_tin );
		wp_set_current_user( $b3_admin );
		return is_array( $out ) && 'template' === $out['title']['source'] && 32 === strlen( (string) $out['hash'] ) && is_wp_error( $guest ) && true === YSRankMathTermTools::can_read( $b3_tin );
	}
);
$b3_try(
	'[4] 驗證：hash 不對、robots 不認得或矛盾、canonical 指向別站、同欄位又給值又 reset、空的 robots 都拒絕',
	static function () use ( $b3_tin, $b3_code ): bool {
		$hash = YSRankMathTermTools::get( $b3_tin )['hash'];
		$base = $b3_tin + [ 'expected_hash' => $hash ];
		return 'ys_mcp_rm_content_changed' === $b3_code( YSRankMathTermTools::validate( $b3_tin + [ 'expected_hash' => 'x', 'title' => 'a' ] ) )
			&& 'ys_mcp_rm_robots_invalid' === $b3_code( YSRankMathTermTools::validate( $base + [ 'robots' => [ 'foo' ] ] ) )
			&& 'ys_mcp_rm_robots_conflict' === $b3_code( YSRankMathTermTools::validate( $base + [ 'robots' => [ 'index', 'noindex' ] ] ) )
			&& 'ys_mcp_rm_canonical_offsite' === $b3_code( YSRankMathTermTools::validate( $base + [ 'canonical_url' => 'https://example.com/x' ] ) )
			&& 'ys_mcp_rm_bad_reset' === $b3_code( YSRankMathTermTools::validate( $base + [ 'title' => 'a', 'reset' => [ 'title' ] ] ) )
			&& 'ys_mcp_rm_empty' === $b3_code( YSRankMathTermTools::validate( $base + [ 'robots' => [] ] ) )
			&& 'ys_mcp_rm_nothing' === $b3_code( YSRankMathTermTools::validate( $base ) )
			&& true === YSRankMathTermTools::validate( $base + [ 'title' => 'ok' ] );
	}
);
$b3_try(
	'[4] 預覽：每個欄位「前 → 後」，robots 標 warning；noindex 有警告',
	static function () use ( $b3_tin ): bool {
		$hash = YSRankMathTermTools::get( $b3_tin )['hash'];
		$pre  = YSRankMathTermTools::preview( $b3_tin + [ 'expected_hash' => $hash, 'title' => 'ysmcpb3 標題', 'robots' => [ 'noindex', 'follow' ] ] );
		$rows = [];
		foreach ( $pre['rows'] as $row ) {
			$rows[ $row['label'] ] = $row;
		}
		return isset( $rows['title'], $rows['robots'] ) && false !== strpos( $rows['robots']['value'], 'noindex, follow' ) && 'warning' === ( $rows['robots']['tone'] ?? '' ) && [] !== $pre['warnings'];
	}
);
$b3_try(
	'[4] term-seo-update：寫入、讀回、hash 換新；robots 存成陣列、canonical 存本站網址、關鍵字逗號分隔',
	static function () use ( $b3_tin, $b3_tid ): bool {
		$hash = YSRankMathTermTools::get( $b3_tin )['hash'];
		$link = (string) get_term_link( $b3_tid, 'category' );
		$out  = YSRankMathTermTools::update(
			$b3_tin + [
				'expected_hash'  => $hash,
				'title'          => 'ysmcpb3 %term% %sep% %sitename%',
				'description'    => '<b>ysmcpb3</b> 描述',
				'focus_keywords' => [ 'ysmcpb3a', 'ysmcpb3b', 'ysmcpb3a' ],
				'robots'         => [ 'follow', 'noindex' ],
				'canonical_url'  => $link,
			]
		);
		wp_cache_delete( $b3_tid, 'term_meta' );
		return is_array( $out ) && 'ysmcpb3 %term% %sep% %sitename%' === get_term_meta( $b3_tid, 'rank_math_title', true )
			&& 'ysmcpb3 描述' === get_term_meta( $b3_tid, 'rank_math_description', true )
			&& 'ysmcpb3a,ysmcpb3b' === get_term_meta( $b3_tid, 'rank_math_focus_keyword', true )
			&& [ 'noindex', 'follow' ] === get_term_meta( $b3_tid, 'rank_math_robots', true )
			&& $link === get_term_meta( $b3_tid, 'rank_math_canonical_url', true )
			&& $out['hash'] === YSRankMathTermTools::get( $b3_tin )['hash'] && $out['hash'] !== $hash
			&& 'meta' === YSRankMathTermTools::get( $b3_tin )['robots']['source'];
	}
);
$b3_try(
	'[4] reset：robots、title、canonical 回到模板（meta 刪掉）；舊 hash 再用會被拒',
	static function () use ( $b3_tin, $b3_tid, $b3_code ): bool {
		$hash = YSRankMathTermTools::get( $b3_tin )['hash'];
		$out  = YSRankMathTermTools::update( $b3_tin + [ 'expected_hash' => $hash, 'reset' => [ 'robots', 'title', 'canonical_url' ] ] );
		wp_cache_delete( $b3_tid, 'term_meta' );
		$again = YSRankMathTermTools::update( $b3_tin + [ 'expected_hash' => $hash, 'title' => 'x' ] );
		return is_array( $out ) && '' === get_term_meta( $b3_tid, 'rank_math_robots', true ) && '' === get_term_meta( $b3_tid, 'rank_math_title', true ) && '' === get_term_meta( $b3_tid, 'rank_math_canonical_url', true )
			&& 'ys_mcp_rm_content_changed' === $b3_code( $again );
	}
);
if ( defined( 'RANK_MATH_VERSION' ) && function_exists( 'wp_get_ability' ) ) {
	$b3_try(
		'[4] Rank Math 啟用：兩個工具已註冊；term-seo-update 帶 ys_approval_when；在「SEO」組合、不在「內容編輯」；term-seo-get 在「唯讀」',
		static function (): bool {
			$get = wp_get_ability( 'ys-mcp/rankmath-term-seo-get' );
			$upd = wp_get_ability( 'ys-mcp/rankmath-term-seo-update' );
			return $get instanceof \WP_Ability && $upd instanceof \WP_Ability && is_callable( YSAbilityPolicy::approval_when( $upd ) )
				&& YSToolScope::preset_matches( 'seo', $upd ) && ! YSToolScope::preset_matches( 'content', $upd ) && YSToolScope::preset_matches( 'read', $get ) && ! YSToolScope::preset_matches( 'read', $upd );
		}
	);
	$b3_try(
		'[4] Rank Math 啟用：管理員有 rank_math_onpage_general／advanced，改 robots 的權限檢查通過；作者（沒有 edit_terms）被拒',
		static function () use ( $b3_tin, $b3_admin ): bool {
			$ok    = YSRankMathTermTools::can_update( $b3_tin + [ 'robots' => [ 'noindex' ] ] );
			$users = get_users( [ 'role' => 'author', 'number' => 1, 'fields' => 'ID' ] );
			$deny  = true;
			if ( [] !== $users ) {
				wp_set_current_user( (int) $users[0] );
				$deny = is_wp_error( YSRankMathTermTools::can_update( $b3_tin + [ 'title' => 'x' ] ) );
				wp_set_current_user( $b3_admin );
			}
			return true === $ok && $deny;
		}
	);
} else {
	$b3_skipped( '[4] Rank Math 註冊與權限', '這個站沒有啟用 Rank Math（在 Blocksy＋Rank Math 站跑）' );
}

// ═══════════════ 5. Blocksy ═══════════════
$b3_try(
	'[5] 選單層數：depth、頂層數、有子選單的項目數（含循環防護）',
	static function (): bool {
		$a = YSBlocksyTools::depth_from_parents( [ 1 => 0, 2 => 1, 3 => 2, 4 => 0, 5 => 4 ] );
		$b = YSBlocksyTools::depth_from_parents( [ 1 => 2, 2 => 1 ] );
		$c = YSBlocksyTools::depth_from_parents( [] );
		return 3 === $a['depth'] && 2 === $a['top_level'] && 3 === $a['with_children'] && 5 === $a['items'] && $b['depth'] <= 20 && 0 === $c['depth'];
	}
);
$b3_try(
	'[5] 選單元件：沒存的下拉設定給 Blocksy 預設（寬 200、hover）並標 default；存過的標 theme_mod；手機選單不給下拉預設',
	static function (): bool {
		$a = YSBlocksyTools::item( 'menu', [] );
		$b = YSBlocksyTools::item( 'menu-secondary', [ 'dropdownMenuWidth' => 260, 'menu' => 'blocksy_location' ] );
		$m = YSBlocksyTools::item( 'mobile-menu', [] );
		return 200 === $a['dropdown']['dropdownMenuWidth']['value'] && 'default' === $a['dropdown']['dropdownMenuWidth']['source'] && 'hover' === $a['dropdown']['dropdown_interaction']['value']
			&& 260 === $b['dropdown']['dropdownMenuWidth']['value'] && 'theme_mod' === $b['dropdown']['dropdownMenuWidth']['source']
			&& 'location' === $a['menu']['binding'] && 'menu_1' === $a['menu']['location'] && [] === $m['dropdown'] && 'menu_mobile' === $m['menu']['location'];
	}
);
$b3_try(
	'[5] 頁首建構器：擺上但沒存設定的選單元件也回（values_saved=false、下拉預設）；存了設定但沒擺上的標 placed=false',
	static function (): bool {
		$fake = static fn() => [
			'current_section' => 'type-1',
			'sections'        => [
				[
					'id'      => 'type-1',
					'desktop' => [
						[
							'id'         => 'middle-row',
							'placements' => [
								[ 'id' => 'start', 'items' => [ 'logo' ] ],
								[ 'id' => 'end', 'items' => [ 'menu', 'menu-secondary' ] ],
							],
						],
					],
					'mobile'  => [
						[
							'id'         => 'offcanvas',
							'placements' => [ [ 'id' => 'start', 'items' => [ 'mobile-menu' ] ] ],
						],
					],
					'items'   => [
						[ 'id' => 'menu-secondary', 'values' => [ 'dropdownMenuWidth' => 240 ] ],
						[ 'id' => 'menu:ysmcpb3', 'values' => [ 'dropdownMenuWidth' => 300 ] ],
					],
				],
			],
		];
		add_filter( 'theme_mod_header_placements', $fake );
		try {
			$h = YSBlocksyTools::section( 'header' );
		} finally {
			remove_filter( 'theme_mod_header_placements', $fake );
		}
		$by = [];
		foreach ( (array) ( $h['sections'][0]['items'] ?? [] ) as $item ) {
			$by[ $item['id'] ] = $item;
		}
		return 'theme_mod' === $h['source']
			&& isset( $by['menu'], $by['menu-secondary'], $by['menu:ysmcpb3'], $by['mobile-menu'] ) && ! isset( $by['logo'] )
			&& true === $by['menu']['placed'] && false === $by['menu']['values_saved'] && 200 === $by['menu']['dropdown']['dropdownMenuWidth']['value'] && 'default' === $by['menu']['dropdown']['dropdownMenuWidth']['source']
			&& true === $by['menu-secondary']['placed'] && ! isset( $by['menu-secondary']['values_saved'] ) && 240 === $by['menu-secondary']['dropdown']['dropdownMenuWidth']['value']
			&& false === $by['menu:ysmcpb3']['placed']
			&& true === $by['mobile-menu']['placed'] && [] === $by['mobile-menu']['dropdown'];
	}
);
$b3_try(
	'[5] 非選單元件的值經遮蔽（api_key、token 類）；字串截 300 字',
	static function (): bool {
		$i = YSBlocksyTools::item( 'button', [ 'api_key' => 'ysmcpb3-secret-value-123456', 'label' => str_repeat( '字', 400 ) ] );
		$v = (array) $i['values'];
		return YSSecretMasker::is_mask( (string) $v['api_key'] ) && mb_strlen( (string) $v['label'] ) <= 301 && in_array( 'api_key', $i['value_keys'], true );
	}
);
$b3_try(
	'[5] keys 檢查與輸出上限：不合法的鍵拒絕、超過 30 個拒絕；超過約 60 KB 的段落換成 truncated 提示',
	static function () use ( $b3_code ): bool {
		$big = YSBlocksyTools::cap_output(
			[
				'theme'  => [ 'template' => 'blocksy' ],
				'header' => [ 'x' => str_repeat( 'a', 70000 ) ],
				'colors' => [ 'palette' => [ 'color1' => '#000' ] ],
			]
		);
		return 'ys_mcp_blocksy_keys' === $b3_code( YSBlocksyTools::clean_keys( [ 'bad key!' ] ) ) && 'ys_mcp_blocksy_keys' === $b3_code( YSBlocksyTools::clean_keys( array_fill( 0, 31, 'a' ) ) )
			&& [ 'maxSiteWidth' ] === YSBlocksyTools::clean_keys( [ 'maxSiteWidth', 'maxSiteWidth' ] )
			&& true === $big['header']['truncated'] && isset( $big['colors']['palette'] ) && true === $big['output_truncated']
			&& strlen( (string) wp_json_encode( $big ) ) <= YSBlocksyTools::OUTPUT_MAX;
	}
);
$b3_try(
	'[5] 工具包：只在 Blocksy（或子主題）啟用時有依賴；兩個工具都唯讀；settings-get 要 edit_theme_options；說明含下拉判斷句',
	static function (): bool {
		$pack = new YSBlocksyPack();
		$defs = $pack->abilities();
		return ( 'blocksy' === get_template() ) === $pack->dependency()
			&& YSAbilityPolicy::RISK_READ === $defs['settings-get']['risk'] && YSAbilityPolicy::RISK_READ === $defs['post-options-get']['risk']
			&& 'edit_theme_options' === $defs['settings-get']['capability']
			&& false !== strpos( $defs['settings-get']['description'], '判斷下拉選單對齊或翻轉時，看 dropdown 寬度與選單層數' )
			&& in_array( YSBlocksyPack::class, YSPackRegistry::DEFAULT_PACKS, true );
	}
);
$b3_try(
	'[5] guides/blocksy.md 有「判斷下拉選單對齊或翻轉時，看 dropdown 寬度與選單層數」',
	static fn(): bool => false !== strpos( (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'guides/blocksy.md' ), '判斷下拉選單對齊或翻轉時，看 dropdown 寬度與選單層數' ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
);
$b3_bpost = (int) wp_insert_post(
	[
		'post_type'   => 'post',
		'post_title'  => 'ysmcpb3-blocksy-post',
		'post_status' => 'draft',
	]
);
$b3_created['posts'][] = $b3_bpost;
update_post_meta(
	$b3_bpost,
	'blocksy_post_meta_options',
	[
		'page_structure_type' => 'type-4',
		'content_style'       => 'boxed',
		'ysmcpb3_api_token'   => 'ysmcpb3-secret-token-9876543210',
	]
);
$b3_try(
	'[5] post-options-get：回單篇設定、秘密遮蔽、keys 篩選與 missing；不公開類型、交易類型、訪客都拒絕',
	static function () use ( $b3_bpost, $b3_hidden, $b3_admin, $b3_code ): bool {
		$all  = YSBlocksyTools::post_options_get( [ 'post_id' => $b3_bpost ] );
		$opts = (array) $all['options'];
		$some = YSBlocksyTools::post_options_get( [ 'post_id' => $b3_bpost, 'keys' => [ 'content_style', 'nope' ] ] );
		wp_set_current_user( 0 );
		$guest = YSBlocksyTools::can_read_post( [ 'post_id' => $b3_bpost ] );
		wp_set_current_user( $b3_admin );
		return true === $all['has_options'] && 'boxed' === $opts['content_style'] && YSSecretMasker::is_mask( (string) $opts['ysmcpb3_api_token'] )
			&& [ 'content_style' ] === array_keys( (array) $some['options'] ) && [ 'nope' ] === $some['missing']
			&& 'ys_mcp_blocksy_not_a_post' === $b3_code( YSBlocksyTools::post_options_get( [ 'post_id' => $b3_hidden ] ) )
			&& 'ys_mcp_blocksy_not_a_post' === $b3_code( YSBlocksyTools::can_read_post( [ 'post_id' => $b3_hidden ] ) )
			&& YSPostTools::is_restricted_type( 'shop_order' ) && YSPostTools::is_restricted_type( 'shop_coupon' )
			&& is_wp_error( $guest ) && true === YSBlocksyTools::can_read_post( [ 'post_id' => $b3_bpost ] );
	}
);
if ( 'blocksy' === get_template() && function_exists( 'wp_get_ability' ) ) {
	$b3_try(
		'[5] Blocksy 啟用：兩個工具已註冊、在「唯讀」組合；settings-get 回 header／footer／colors／layout／content，section 與 keys 篩選正確',
		static function () use ( $b3_code ): bool {
			$a   = wp_get_ability( 'ys-mcp/blocksy-settings-get' );
			$b   = wp_get_ability( 'ys-mcp/blocksy-post-options-get' );
			$all = YSBlocksyTools::settings_get( [] );
			$lay = YSBlocksyTools::settings_get( [ 'section' => 'layout' ] );
			$key = YSBlocksyTools::settings_get( [ 'keys' => [ 'maxSiteWidth', 'ysmcpb3_missing' ] ] );
			return $a instanceof \WP_Ability && $b instanceof \WP_Ability && YSToolScope::preset_matches( 'read', $a ) && YSToolScope::preset_matches( 'read', $b )
				&& isset( $all['header'], $all['footer'], $all['colors'], $all['layout'], $all['content'] ) && isset( $lay['layout']['maxSiteWidth'] ) && ! isset( $lay['header'] )
				&& false === $key['keys']['ysmcpb3_missing']['exists'] && ! isset( $key['header'] )
				&& 'ys_mcp_blocksy_section' === $b3_code( YSBlocksyTools::settings_get( [ 'section' => 'nope' ] ) )
				&& strlen( (string) wp_json_encode( $all ) ) <= YSBlocksyTools::OUTPUT_MAX + 4096;
		}
	);
	$b3_try(
		'[5] Blocksy 啟用：頁首若有選單元件，回選單綁定、層數與下拉寬度',
		static function (): bool {
			$header = YSBlocksyTools::section( 'header' );
			if ( 'theme_mod' !== ( $header['source'] ?? '' ) ) {
				return 'default' === ( $header['source'] ?? '' );
			}
			// 擺在桌機列上的選單元件（menu、menu-secondary，含複本 menu:xxx）都要出現在 items，且有綁定與下拉寬度（沒存過就是預設）；
			// 手機選單不給下拉預設。
			foreach ( (array) $header['sections'] as $section ) {
				$desktop = [];
				foreach ( (array) ( $section['rows']['desktop'] ?? [] ) as $cells ) {
					foreach ( (array) $cells as $ids ) {
						foreach ( (array) $ids as $placed_id ) {
							if ( in_array( (string) strtok( (string) $placed_id, ':' ), [ 'menu', 'menu-secondary' ], true ) ) {
								$desktop[ (string) $placed_id ] = false;
							}
						}
					}
				}
				foreach ( (array) $section['items'] as $item ) {
					$base = (string) strtok( (string) $item['id'], ':' );
					if ( isset( $desktop[ (string) $item['id'] ] ) ) {
						if ( true !== ( $item['placed'] ?? null ) || ! isset( $item['dropdown']['dropdownMenuWidth']['value'], $item['menu']['binding'] ) ) {
							return false;
						}
						$desktop[ (string) $item['id'] ] = true;
					}
					if ( 'mobile-menu' === $base && 'default' === ( $item['dropdown']['dropdownMenuWidth']['source'] ?? '' ) ) {
						return false;
					}
				}
				if ( in_array( false, $desktop, true ) ) {
					return false;
				}
			}
			return true;
		}
	);
} else {
	$b3_skipped( '[5] Blocksy 註冊與 settings-get 實讀', '這個站的主題不是 Blocksy' );
}

// ═══════════════ 7. CLI --pack 選擇器 ═══════════════
$b3_try(
	'[7] core-blocks 與 ys-mcp-core-blocks（大小寫不拘）選到同一組，全部是 ys-mcp-core-blocks 類別',
	static function (): bool {
		$a = YSPackRegistry::resolve_pack_selector( 'core-blocks' );
		$b = YSPackRegistry::resolve_pack_selector( 'ys-mcp-core-blocks' );
		$c = YSPackRegistry::resolve_pack_selector( 'CORE-BLOCKS' );
		if ( is_wp_error( $a ) || is_wp_error( $b ) || is_wp_error( $c ) || [] === $a['names'] ) {
			return false;
		}
		foreach ( $a['names'] as $name ) {
			$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
			if ( ! $ability instanceof \WP_Ability || 'ys-mcp-core-blocks' !== $ability->get_category() ) {
				return false;
			}
		}
		return $a['names'] === $b['names'] && $a['names'] === $c['names'];
	}
);
$b3_try(
	'[7] core 與 ys-mcp-core 都是整個 core 工具包',
	static function (): bool {
		$a = YSPackRegistry::resolve_pack_selector( 'core' );
		$b = YSPackRegistry::resolve_pack_selector( 'ys-mcp-core' );
		return ! is_wp_error( $a ) && ! is_wp_error( $b ) && count( $a['names'] ) === count( ( new YSCorePack() )->abilities() ) && $a['names'] === $b['names'];
	}
);
$b3_try(
	'[7] 找不到時：錯誤訊息列出可用的工具包與類別',
	static function (): bool {
		$e = YSPackRegistry::resolve_pack_selector( 'ysmcpb3-nope' );
		if ( ! is_wp_error( $e ) ) {
			return false;
		}
		$msg = $e->get_error_message();
		return false !== strpos( $msg, 'core-blocks' ) && false !== strpos( $msg, 'module' ) && false !== strpos( $msg, 'core、' );
	}
);
$b3_try(
	'[7] CLI 說明含 --pack=core-blocks 與 --pack=ys-mcp-core-blocks',
	static function (): bool {
		$src = (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'src/Cli/YSMcpCommand.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return false !== strpos( $src, '--pack=core-blocks' ) && false !== strpos( $src, '--pack=ys-mcp-core-blocks' ) && false !== strpos( $src, 'resolve_pack_selector' );
	}
);

// ═══════════════ 8. 版本 ═══════════════
$b3_try(
	'[8] 版本：常數等於外掛標頭、不早於 0.2.0-beta.3、CHANGELOG 有 1.0.0 段',
	static function (): bool {
		$head = get_file_data( YS_MCP_PLUGIN_FILE, [ 'v' => 'Version' ] );
		$log  = is_readable( YS_MCP_PLUGIN_DIR . 'CHANGELOG.md' ) ? (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'CHANGELOG.md' ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return YS_MCP_VERSION === $head['v'] && version_compare( YS_MCP_VERSION, '0.2.0-beta.3', '>=' ) && ( '' === $log || false !== strpos( $log, '## 1.0.0（2026-12-02）' ) );
	}
);

// ═══════════════ 清理 ═══════════════
// 假模組的靜態掃描快取（簽章含假模組，是這次測試才有的快取列，0.3.0-beta.1 起在 YSCacheStore）：還掛著 filter 時刪掉。
$b3_fake_key = YSModuleRegistry::CACHE_PREFIX . YSModuleRegistry::signature();
YSModuleRegistry::refresh();
$b3_cleanup_ok = null === \YangSheep\MCP\Database\YSCacheStore::get( $b3_fake_key );
remove_filter( 'ys_mcp_modules', $b3_modules_filter );
remove_filter( 'ys_mcp_module_profile', $b3_profile_filter, 10 );
YSModuleRegistry::verify_sources( false );
YSModuleRegistry::reset();
if ( \WP_Block_Type_Registry::get_instance()->is_registered( 'qqb3/card' ) ) {
	unregister_block_type( 'qqb3/card' );
}
unregister_setting( 'qq_b3', 'ysmcpb3_const_setting' );
unregister_setting( 'qq_b3', 'ysmcpb3_const_second' );
foreach ( $b3_created['comments'] as $b3_cid ) {
	$b3_c = get_comment( (int) $b3_cid );
	if ( $b3_c instanceof \WP_Comment && 0 === strpos( (string) $b3_c->comment_content, 'ysmcpb3-' ) ) {
		$b3_cleanup_ok = wp_delete_comment( (int) $b3_cid, true ) && $b3_cleanup_ok;
	}
}
foreach ( $b3_created['posts'] as $b3_pid ) {
	$b3_p = get_post( (int) $b3_pid );
	if ( $b3_p instanceof \WP_Post && 0 === strpos( (string) $b3_p->post_title, 'ysmcpb3-' ) ) {
		$b3_done       = 'attachment' === $b3_p->post_type ? wp_delete_attachment( (int) $b3_pid, true ) : wp_delete_post( (int) $b3_pid, true );
		$b3_cleanup_ok = (bool) $b3_done && $b3_cleanup_ok;
	}
}
foreach ( $b3_created['terms'] as $b3_tid_del ) {
	$b3_t = get_term( (int) $b3_tid_del, 'category' );
	if ( $b3_t instanceof \WP_Term && 'ysmcpb3-term' === $b3_t->name ) {
		$b3_cleanup_ok = true === wp_delete_term( (int) $b3_tid_del, 'category' ) && $b3_cleanup_ok;
	}
}
foreach ( $b3_created['options'] as $b3_opt ) {
	if ( 0 === strpos( $b3_opt, 'ysmcpb3_' ) ) {
		delete_option( $b3_opt );
	}
}
foreach ( $b3_created['dirs'] as $b3_dir ) {
	$b3_rmdir( $b3_dir );
}
unregister_post_type( 'ysmcpb3_private' );
unregister_post_type( 'ysmcpb3_modtype' );
unregister_post_type( 'ysmcpb3_public' );
YSPostTools::reset_type_cache();
YSRestRoutes::reset();
$b3_try(
	'[清理] 測試文章、附件、留言、分類項目、option、暫存資料夾、假模組快取都刪掉了',
	static function () use ( $b3_created, $b3_cleanup_ok ): bool {
		foreach ( $b3_created['posts'] as $id ) {
			if ( get_post( (int) $id ) instanceof \WP_Post ) {
				return false;
			}
		}
		foreach ( $b3_created['comments'] as $id ) {
			if ( get_comment( (int) $id ) instanceof \WP_Comment ) {
				return false;
			}
		}
		foreach ( $b3_created['terms'] as $id ) {
			if ( get_term( (int) $id, 'category' ) instanceof \WP_Term ) {
				return false;
			}
		}
		foreach ( $b3_created['options'] as $name ) {
			if ( false !== get_option( $name, false ) ) {
				return false;
			}
		}
		foreach ( $b3_created['dirs'] as $dir ) {
			if ( is_dir( $dir ) ) {
				return false;
			}
		}
		return $b3_cleanup_ok;
	}
);

echo "\n合計：{$b3_pass} 通過，{$b3_fail} 失敗，{$b3_skip} 略過\n";
if ( $b3_fail > 0 ) {
	exit( 1 );
}
