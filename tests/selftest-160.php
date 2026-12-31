<?php
/**
 * YS MCP 1.6.0 自我測試：不屬於哪一塊新功能的修正。
 *
 * 各塊新功能有自己的測試：selftest-160-sheet.php（試算表）、-fields（自訂欄位）、-yscart-file（YS CART 檔案匯入）、
 * -cards（優惠的核准單）、-yscache（YS CACHE 設定）。
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-160.php --user=<管理員>；本機沒有 WordPress：php tests/selftest-160.php
 * U 上傳：二進位檔剛好出現 <?= 三個位元組照收，藏了 PHP 程式碼的照樣拒收。
 * L 核准單的字：商品匯入的欄位與值寫中文；只有網站管理員能核准的原因是白話，不寫程式裡的名稱；價格、庫存排最前面，
 *   多規格商品逐一寫出每個規格的價格怎麼變。
 * H 自己的表格：一格放好幾項、分隔的字跟設定不同時會提醒；先檢查就不合格的商品，核准單寫得出來。
 * V 後台畫面：手機看核准單不用左右捲。
 * S 網站地圖：AI 發布、改分類、刪除之後，Rank Math 存著的網站地圖會更新（要 Rank Math）。
 * N 不收輸入的工具（別的外掛寫 type: null）：AI 不用帶東西，帶了也能執行（要 WordPress）。
 * P 只預覽的呼叫（dry_run）：授權設「每次核准」也直接回結果、寫不進資料庫；真的要寫的照樣核准（要 WordPress）。
 *
 * @package YangSheep\MCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
	require_once __DIR__ . '/fixtures/i18n-stubs.php';
	class WP_Error { // phpcs:ignore -- 本機沒有 WordPress 時的替身。
		private string $code;
		private string $message;
		public function __construct( $code = '', $message = '' ) {
			$this->code    = (string) $code;
			$this->message = (string) $message;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_message() {
			return $this->message;
		}
	}
	function is_wp_error( $thing ) { // phpcs:ignore
		return $thing instanceof WP_Error;
	}
	function apply_filters( $hook, $value ) { // phpcs:ignore
		return $value;
	}
	function attachment_url_to_postid( $url ) { // phpcs:ignore
		return 0;
	}
	spl_autoload_register(
		static function ( string $class ): void {
			$prefix = 'YangSheep\\MCP\\';
			$file   = dirname( __DIR__ ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( 0 === strpos( $class, $prefix ) && is_file( $file ) ) {
				require $file;
			}
		}
	);
}

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Approvals\YSPreBackup;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Import\YSImportListHint;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\Core\YSMediaUploader;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportCsv;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportFields;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportFileTools;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportLabels;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportPlanner;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportRankMath;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCart\YSCartImportSheet;
use YangSheep\MCP\Tools\YSPackRegistry;

$t_fail = 0;
$t_pass = 0;
$t_skip = 0;
$t_try  = static function ( string $label, callable $run ) use ( &$t_fail, &$t_pass ): void {
	try {
		$out = $run();
		$bad = is_array( $out ) ? implode( '、', array_map( 'strval', array_keys( array_filter( $out, static fn( $ok ): bool => true !== $ok ) ) ) ) : ( true === $out ? '' : (string) $out );
	} catch ( \Throwable $e ) {
		$bad = get_class( $e ) . '：' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine();
	}
	'' === $bad ? ++$t_pass : ++$t_fail;
	echo ( '' === $bad ? 'PASS  ' : 'FAIL  ' ) . $label . ( '' === $bad ? '' : '  (' . mb_substr( $bad, 0, 1000 ) . ')' ) . "\n";
};

$t_try(
	'[U1] 上傳檢查：圖片與壓縮檔裡剛好出現 <?= 三個位元組照收；後面接得上程式碼的、文字檔裡的、<?php 照樣拒收',
	static function () {
		$check = new \ReflectionMethod( YSMediaUploader::class, 'php_check' );
		PHP_VERSION_ID < 80100 && $check->setAccessible( true );
		$file  = (string) tempnam( sys_get_temp_dir(), 'ysmcp03' );
		$holds = static function ( string $data, bool $text = false ) use ( $check, $file ): bool {
			file_put_contents( $file, $data ); // phpcs:ignore
			return is_wp_error( $check->invoke( null, $file, $text ) );
		};
		$junk  = str_repeat( "\xFF\xD8\x00\x01\x9Ca<b?", 700 );
		$short = '<' . '?=';
		$long  = '<' . '?php';
		$out   = [
			'照收：<?= 後面是亂碼'                 => ! $holds( $junk . $short . "\x8F\x02a1\xE3\x00\x7F\x90" . $junk ),
			'照收：後面只有四個字看得懂'           => ! $holds( $junk . $short . "ab12\x00\x81\x82\x83\x84" . $junk ),
			'照收：檔案最後剛好是 <?='             => ! $holds( $junk . $short ),
			'照收：前 64 KB 之後的（跟以前一樣）'  => ! $holds( str_repeat( "\x00", 70000 ) . $short . '`$_GET[0]`' ),
			'拒收：最短的一種程式碼'               => $holds( $junk . $short . '`$_GET[0]`' . $junk ),
			'拒收：換行再寫'                       => $holds( $junk . $short . "\n\t" . '$x($y);' . $junk ),
			'拒收：<?php 在哪裡都一樣'             => $holds( str_repeat( "\x00", 1048570 ) . $long . ' echo 1;' ),
			'拒收：<?PHP 大寫'                     => $holds( $junk . strtoupper( $long ) . ' echo 1;' ),
			'拒收：文字檔裡的 <?=，後面是中文也算' => $holds( 'a,b' . "\n" . $short . '甲', true ),
			'照收：一般文字檔'                     => ! $holds( "a,b\n1 < 2 ? = 3,<b>\n", true ),
		];
		// 隨機的二進位資料：以前每 256 個 64 KB 的檔就擋掉一個。這裡固定放一個 <?= 進去，跑 400 個。
		mt_srand( 160 );
		$hit = 0;
		for ( $i = 0; $i < 400; $i++ ) {
			$tail = '';
			for ( $j = 0; $j < 64; $j++ ) {
				$tail .= chr( mt_rand( 0, 255 ) );
			}
			$hit += $holds( "PK\x03\x04" . $short . $tail ) ? 1 : 0;
		}
		$out[ "照收：隨機資料（400 個擋掉 {$hit} 個）" ] = $hit <= 1;
		unlink( $file ); // phpcs:ignore
		return $out;
	}
);

$t_try(
	'[H1] 一格放好幾項、分隔的字跟 list_separator 不同：說是哪一欄、幾格、像是用什麼分開；拆得開的、本來就一項的不說',
	static function () {
		$say = static function ( string $sep, array $cells, bool $slash = false ): string {
			$hint = new YSImportListHint( $sep );
			foreach ( $cells as $cell ) {
				$hint->look( '欄', $cell, $slash );
			}
			return implode( '｜', $hint->notes() );
		};
		$two = $say( '|', [ '上衣、外套', '褲子、短褲', '帽子，圍巾', '襪子', '', '鞋|靴' ] );
		$img = $say( '|', [ 'https://a.example/1.jpg, https://a.example/2.jpg' ] );
		return [
			'格數、例子、像是用什麼（' . $two . '）' => str_contains( $two, '「欄」有 3 格' ) && str_contains( $two, '「上衣、外套」' ) && str_contains( $two, '不是用「|」分開' ) && str_contains( $two, 'list_separator 設成「、」' ) && ! str_contains( $two, '｜' ),
			'換成那個字之後就不說'                   => '' === $say( '、', [ '上衣、外套', '襪子' ] ),
			'換行分開的'                             => str_contains( $say( '|', [ "上衣\n外套" ] ), 'list_separator 設成換行' ),
			'好幾個圖片網址'                         => str_contains( $img, 'list_separator 設成「,」' ),
			'一個圖片網址裡的逗號不算'               => '' === $say( '|', [ 'https://a.example/w=1,h=2/3.jpg' ] ),
			'斜線：分類不說，屬性選項才說'           => '' === $say( '|', [ 'T恤/上衣' ] ) && str_contains( $say( '|', [ 'S/M/L' ], true ), 'list_separator 設成「/」' ),
			'前後多一個分隔字、只有一項的不說'       => '' === $say( '|', [ '上衣、', '、外套', '，' ] ),
			'例子太長會截短'                         => mb_strlen( $say( '|', [ str_repeat( '很長的分類', 30 ) . '、外套' ] ) ) < 200,
		];
	}
);

$t_try(
	'[H2] 兩種商品匯入都會提醒：WooCommerce 與 YS CART 的分類、圖片、屬性選項；規格那一列的屬性是一個值，不看',
	static function () {
		$rows = static function ( array $list ): array {
			$out = [];
			foreach ( $list as $i => $cells ) {
				$out[] = [
					'line'  => $i + 2,
					'cells' => $cells,
				];
			}
			return $out;
		};
		$header = [ '貨號', '品名', '分類', '圖片', '尺寸', '上層' ];
		$data   = [
			[ 'A1', '上衣', '男裝、女裝', 'https://a.example/1.jpg;https://a.example/2.jpg', 'S,M,L', '' ],
			[ 'A1-S', '', '', '', 'S,寬版', 'A1' ],
			[ 'A2', '襪子', '襪子', 'https://a.example/3.jpg', '單一尺寸', '' ],
		];
		$woo     = new \ReflectionMethod( YSWooImportCsv::class, 'convert_custom' );
		PHP_VERSION_ID < 80100 && $woo->setAccessible( true );
		$columns = [
			'used'    => [],
			'ignored' => [],
		];
		$warn    = [];
		$run     = static function ( string $sep ) use ( $woo, $header, $data, $rows, &$columns, &$warn ): string {
			$warn = [];
			$map  = [ '貨號' => 'sku', '品名' => 'name', '分類' => 'categories', '圖片' => 'images', '尺寸' => 'attribute.尺寸', '上層' => 'parent' ];
			$args = [ $header, $rows( $data ), $map, $sep, 'skip', &$columns, &$warn ];
			$got  = $woo->invokeArgs( null, $args );
			return is_wp_error( $got ) ? '失敗：' . $got->get_error_message() : implode( "\n", $warn );
		};
		$bar   = $run( '|' );
		$comma = $run( ',' );
		$recs  = $rows( $data );
		$cart  = YSCartImportSheet::items( $header, $recs, [ 'format' => 'custom', 'mapping' => [ '貨號' => 'sku', '品名' => 'title', '分類' => 'category_ids', '圖片' => 'gallery', '尺寸' => 'attribute.尺寸', '上層' => 'parent' ] ] );
		$ys    = is_wp_error( $cart ) ? '失敗：' . $cart->get_error_message() : implode( "\n", $cart['warnings'] );
		return [
			'WooCommerce 三欄都說（' . $bar . '）'     => str_contains( $bar, '「分類」有 1 格' ) && str_contains( $bar, '「圖片」有 1 格' ) && str_contains( $bar, '「尺寸」有 1 格' ),
			'WooCommerce 用逗號時尺寸不說（' . $comma . '）' => ! str_contains( $comma, '「尺寸」' ) && str_contains( $comma, '「分類」有 1 格' ),
			'YS CART 三欄都說（' . $ys . '）'          => str_contains( $ys, '「分類」有 1 格' ) && str_contains( $ys, '「圖庫」有 1 格' ) && str_contains( $ys, '「尺寸」有 1 格' ),
		];
	}
);

if ( ! class_exists( '\RankMath\Sitemap\Cache' ) || ! \YangSheep\MCP\Tools\RankMath\YSRankMathPack::module_active( 'sitemap' ) || ! \RankMath\Sitemap\Sitemap::is_cache_enabled() ) {
	echo "SKIP  [S1] Rank Math 的網站地圖（要 Rank Math、網站地圖模組與快取開著）\n";
} else {
	$t_try(
		'[S1] 網站地圖：草稿改成發布、刪除、改分類，存著的那一份會清掉；沒改到的類型不清',
		static function () {
			$cache = new \RankMath\Sitemap\Cache();
			$fill  = static function () use ( $cache ): void {
				foreach ( [ '1', 'page', 'post', 'category' ] as $type ) {
					$cache->store_sitemap( $type, 1, 'ysmcp03-' . $type );
				}
			};
			// 哪幾份不見了（Rank Math 在 shutdown 才清，這裡直接叫同一支）。
			$gone = static function () use ( $cache ): string {
				\RankMath\Sitemap\Cache_Watcher::clear_queued();
				return implode( ',', array_filter( [ '1', 'page', 'post', 'category' ], static fn( string $type ): bool => 'ysmcp03-' . $type !== $cache->get_sitemap( $type, 1 ) ) );
			};
			$run   = static function ( callable $fn ) use ( $fill, $gone ): string {
				$fill();
				\YangSheep\MCP\Tools\YSCachePurger::begin();
				$fn();
				\YangSheep\MCP\Tools\YSCachePurger::end( true );
				return $gone();
			};
			$id    = (int) wp_insert_post( [ 'post_title' => 'ysmcp03-s1', 'post_type' => 'page', 'post_status' => 'draft' ] );
			$term  = 0;
			try {
				$publish = $run( static fn() => wp_update_post( [ 'ID' => $id, 'post_status' => 'publish' ] ) );
				$delete  = $run( static fn() => wp_delete_post( $id, true ) );
				$id      = 0;
				$cat     = $run(
					static function () use ( &$term ): void {
						$made = wp_insert_term( 'ysmcp03-s1', 'category' );
						$term = is_wp_error( $made ) ? 0 : (int) $made['term_id'];
					}
				);
				$read    = $run( static fn() => get_posts( [ 'numberposts' => 1 ] ) );
			} finally {
				$id > 0 && wp_delete_post( $id, true );
				$term > 0 && wp_delete_term( $term, 'category' );
				\RankMath\Sitemap\Cache::invalidate_storage();
			}
			return [
				'發布頁面（清了 ' . $publish . '）' => str_contains( $publish, 'page' ) && str_contains( $publish, '1' ) && ! str_contains( $publish, 'post' ),
				'刪除頁面（清了 ' . $delete . '）'  => str_contains( $delete, 'page' ),
				'新增分類（清了 ' . $cat . '）'     => str_contains( $cat, 'category' ) && ! str_contains( $cat, 'page' ),
				'只讀不清（清了 ' . $read . '）'    => '' === $read,
			];
		}
	);
}

if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_product_id_by_sku' ) || ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'upload_files' ) ) {
	echo "SKIP  [H3] WooCommerce 檔案匯入的核准單（要 WooCommerce、用管理員跑）\n";
} else {
	$t_try(
		'[H3] WooCommerce 檔案匯入：先檢查就不合格的，摘要、內容、試算都說幾個；整份沒有可以寫的不開單，直接說原因',
		static function () {
			$made = [];
			$ask  = static function ( array $rows, array $more = [] ) use ( &$made ): array {
				$tag  = 'ysmcp03-h3-' . strtolower( wp_generate_password( 6, false, false ) );
				$text = "貨號,品名,類型,尺寸,售價,上層\n";
				foreach ( $rows as $r ) {
					$text .= str_replace( 'TAG', $tag, $r ) . "\n";
				}
				$up     = wp_upload_bits( $tag . '.csv', null, $text );
				$id     = (int) wp_insert_attachment( [ 'post_title' => $tag, 'post_mime_type' => 'text/csv', 'post_status' => 'inherit' ], (string) ( $up['file'] ?? '' ) );
				$made[] = $id;
				$input  = $more + [ 'attachment_id' => $id, 'format' => 'custom', 'mapping' => [ '貨號' => 'sku', '品名' => 'name', '類型' => 'type', '尺寸' => 'attribute.尺寸', '售價' => 'regular_price', '上層' => 'parent' ] ];
				$card   = YSWooImportFileTools::approval_preview( $input );
				$dry    = YSWooImportFileTools::import_file( [ 'dry_run' => true ] + $input );
				return [
					'card' => is_wp_error( $card ) ? $card->get_error_code() . '：' . $card->get_error_message() : $card['summary'] . "\n" . implode( "\n", array_map( static fn( array $row ): string => $row['label'] . '：' . $row['value'], $card['rows'] ) ),
					'dry'  => is_wp_error( $dry ) ? [ 'next' => $dry->get_error_message() ] : $dry,
				];
			};
			$good = 'TAG-1,ysmcp03 帽子,,,390,';
			$bad  = [ 'TAG-2,ysmcp03 上衣,variable,"S,M",,', 'TAG-2S,,,S,590,TAG-2', 'TAG-2M,,,M,590,TAG-2' ];
			try {
				$ok    = $ask( [ $good ] );
				$mixed = $ask( array_merge( [ $good ], $bad ) );
				$none  = $ask( $bad );
				$skip  = $ask( [ $good ], [ 'on_missing' => 'skip' ] );
				$long  = $ask( array_merge( $bad, array_map( static fn( int $i ): string => "TAG-L{$i},ysmcp03 長 {$i},,,100,", range( 1, 24 ) ) ) );
			} finally {
				foreach ( $made as $id ) {
					wp_delete_attachment( $id, true );
				}
			}
			return [
				'都合格：不多說（' . $ok['card'] . '）'               => str_contains( $ok['card'], '建立 1' ) && ! str_contains( $ok['card'], '不合格' ) && ! isset( $ok['dry']['estimate']['invalid_in_preview'] ),
				'有不合格的（' . $mixed['card'] . '）'                => str_contains( $mixed['card'], '建立 2、更新 0、略過 0；有 1 個不合格，不會寫；' ) && str_contains( $mixed['card'], '不合格（不會寫）：有 1 個' ),
				'試算也說（' . $mixed['dry']['next'] . '）'           => 1 === ( $mixed['dry']['estimate']['invalid_in_preview'] ?? 0 ) && str_starts_with( $mixed['dry']['next'], '有 1 個商品不合格' ),
				'試算提醒尺寸沒有分開'                                => str_contains( implode( "\n", $mixed['dry']['warnings'] ?? [] ), '「尺寸」有 1 格' ),
				'整份都不合格：不開單（' . $none['card'] . '）'       => str_starts_with( $none['card'], 'ys_mcp_import_nothing' ) && str_contains( $none['card'], '不合格 1 個' ) && str_contains( $none['card'], '沒有選項「S」' ),
				'整份都略過：不開單（' . $skip['card'] . '）'         => str_starts_with( $skip['card'], 'ys_mcp_import_nothing' ) && str_contains( $skip['card'], '略過 1 個' ),
				'超過 20 個：說只先檢查 20 個（' . mb_substr( $long['card'], 0, 200 ) . '）' => str_contains( $long['card'], '先檢查的 20 個裡有 1 個不合格，不會寫' ),
			];
		}
	);
}

$t_try(
	'[L1] 商品匯入的核准單：欄位與值寫中文；新的商品只寫填了什麼，既有的寫改前 → 改後',
	static function () {
		$new = static fn( string $f, string $v ): string => YSWooImportLabels::line( $f, '', $v, true );
		$old = static fn( string $f, string $b, string $a ): string => YSWooImportLabels::line( $f, $b, $a, false );
		$got = [
			[ $new( 'name', '帆布袋' ), '商品名稱：帆布袋' ],
			[ $new( 'status', 'draft' ), '狀態：草稿' ],
			[ $new( 'manage_stock', 'true' ), '管理庫存：是' ],
			[ $new( 'date_on_sale_from', '2026-12-31 00:00:00' ), '特價開始：2026-12-31' ],
			[ $new( 'date_on_sale_to', '2027-01-02 23:59:59' ), '特價結束：2027-01-02' ],
			[ $new( 'date_on_sale_to', '2027-01-02 12:00:00' ), '特價結束：2027-01-02 12:00:00' ],
			[ $new( 'rank_math_robots', '["noindex","nofollow","x-new"]' ), '搜尋引擎收錄：不收錄、不跟著頁面上的連結走、x-new' ],
			[ $new( 'rank_math_schema_Product', '{"a":1}' ), '結構化資料 Product：{"a":1}' ],
			[ $new( 'tax_class', '' ), '稅率類別：標準' ],
			[ $new( 'purchase_note', '' ), '購買備註：（空）' ],
			[ $old( 'regular_price', '590', '650' ), '原價：590 → 650' ],
			[ $old( 'sale_price', '490', '' ), '特價：490 → （空）' ],
			[ $old( 'sku', '', 'A-1' ), '貨號：（空） → A-1' ],
			[ $old( 'status', 'publish', 'private' ), '狀態：已發佈 → 私人' ],
			[ $old( 'backorders', 'no', 'notify' ), '缺貨時能不能下單：不可以 → 可以，會告訴顧客' ],
			[ $old( 'featured', 'true', 'false' ), '精選商品：是 → 否' ],
			// 名稱剛好叫 true 或 draft 的，照原樣寫。
			[ $new( 'name', 'true' ), '商品名稱：true' ],
			[ $new( 'sku', 'draft' ), '貨號：draft' ],
			// 不認得的欄位照代號寫，不猜。
			[ $new( 'something_new', '1' ), 'something_new：1' ],
		];
		$bad = array_filter( $got, static fn( array $x ): bool => $x[0] !== $x[1] );
		return [] === $bad ? true : (string) json_encode( array_values( $bad ), JSON_UNESCAPED_UNICODE );
	}
);

$t_try(
	'[L2] 匯入會寫的每一個欄位都有中文名稱',
	static function () {
		// 列格式的鍵跟商品屬性名稱不同的：核准單用的是商品屬性名稱。
		$rename = [
			'sale_from'      => [ 'date_on_sale_from' ],
			'sale_to'        => [ 'date_on_sale_to' ],
			'dimensions'     => [ 'length', 'width', 'height' ],
			'shipping_class' => [ 'shipping_class_id' ],
			'external_url'   => [ 'product_url' ],
			'comment_status' => [ 'reviews_allowed' ],
			'rank_math'      => array_diff( YSWooImportRankMath::META_KEYS, [ 'rank_math_twitter_image', 'rank_math_facebook_image' ] ),
			'fields'         => [],
			YSWooImportPlanner::CSV_META => [],
		];
		$keys = array_keys( YSWooImportFields::PROPS );
		foreach ( YSWooImportPlanner::GROUPS as $group ) {
			foreach ( $group as $key ) {
				$keys = array_merge( $keys, $rename[ $key ] ?? [ $key ] );
			}
		}
		$none = array_filter( array_unique( $keys ), static fn( string $k ): bool => 1 !== preg_match( '/\p{Han}|SEO/u', YSWooImportLabels::field( $k ) ) );
		return [] === $none && count( $keys ) > 50 ? true : '沒有中文名稱：' . implode( '、', $none ) . '（共 ' . count( $keys ) . ' 個）';
	}
);

$t_try(
	'[L6] 名稱、貨號、狀態、價格、庫存排在最前面；每個規格寫出價格怎麼變，超過 12 個的寫範圍',
	static function () {
		$sort  = static fn( array $keys ): array => array_column( YSWooImportLabels::sort( array_map( static fn( string $k ): array => [ $k, '', '1' ], $keys ) ), 0 );
		$v     = static fn( int $id, string $name, array $changes ): array => [
			'id'      => $id,
			'name'    => $name,
			'changes' => $changes,
		];
		$few   = YSWooImportLabels::variations(
			[
				$v( 11, '紅 / M', [ [ 'weight', '1', '2' ], [ 'sale_price', '490', '' ], [ 'regular_price', '590', '650' ] ] ),
				$v( 12, '紅 / L', [ [ 'weight', '1', '2' ] ] ),
				$v( 13, '黑 / L', [ [ 'status', 'publish', 'private' ] ] ),
				$v( 0, '藍 / M', [ [ 'status', '', 'publish' ], [ 'regular_price', '', '600' ], [ 'stock_quantity', '', '5' ] ] ),
				$v( 0, '藍 / L', [ [ 'status', '', 'private' ] ] ),
			]
		);
		$many  = YSWooImportLabels::variations( array_map( static fn( int $i ): array => $v( $i, "S{$i}", [ [ 'regular_price', '1', (string) ( 100 * $i ) ], [ 'sale_price', '1', $i > 13 ? '90' : '' ] ] ), range( 1, 15 ) ) );
		$row   = YSWooImportTools::approval_row(
			[
				'action'     => 'update',
				'product_id' => 9,
				'line'       => 2,
				'name'       => '上衣',
				'sku'        => 'T-1',
				'errors'     => [],
				'live'       => true,
				'changes'    => array_merge( array_map( static fn( int $i ): array => [ "x{$i}", '', '1' ], range( 1, 30 ) ), [ [ 'variations', '2 個', '新增 0、更新 1' ], [ 'regular_price', '10', '12' ] ] ),
				'variations' => [ $v( 11, '紅', [ [ 'regular_price', '590', '650' ] ] ) ],
			]
		);
		$lines = explode( "\n", $row['value'] );
		return [
			'順序，其他照原樣接著' => [ 'name', 'sku', 'status', 'regular_price', 'sale_price', 'stock_quantity', 'variations', 'categories', 'fields.a', 'images' ] === $sort( [ 'categories', 'fields.a', 'variations', 'stock_quantity', 'sale_price', 'images', 'regular_price', 'status', 'sku', 'name' ] ),
			'規格逐一寫'           => [ '規格「紅 / M」原價：590 → 650、特價：490 → （空）', '規格「黑 / L」狀態：已發佈 → 私人', '新增規格「藍 / M」原價：600、庫存數量：5', '新增規格「藍 / L」狀態：私人', '另外 1 個規格的價格、庫存不變' ] === $few,
			'一律叫規格，不叫變體' => '規格：4 個 → 新增 0、更新 3（其他 1 個規格不動）' === YSWooImportLabels::line( 'variations', '4 個', '新增 0、更新 3（其他 1 個既有變體不動）', false ) && '屬性：尺寸：M｜L（用來分規格）' === YSWooImportLabels::line( 'attributes', '', '尺寸：M｜L（變體）', true ),
			'超過 12 個寫範圍'     => 13 === count( $many ) && '…還有 3 個規格、原價改成 1300～1500、特價改成 90' === end( $many ),
			'三十項以上，價格與規格也在前面' => [ '原價：10 → 12', '規格：2 個 → 新增 0、更新 1', '規格「紅」原價：590 → 650' ] === array_slice( $lines, 0, 3 ),
		];
	}
);

$t_try(
	'[V1] 核准單窄螢幕一張單一塊：每一格都有標籤或類別，樣式也都用到；分頁列放不下會換行',
	static function () {
		$tpl  = (string) file_get_contents( dirname( __DIR__ ) . '/templates/admin/approvals.php' );
		$css  = (string) file_get_contents( dirname( __DIR__ ) . '/assets/css/ys-mcp-admin.css' );
		$row  = (string) strstr( (string) strstr( $tpl, '<td class="ys-mcp-approval-id">' ), '<tr class="ys-mcp-detail-row"', true );
		$out  = [ '一列七格' => 7 === substr_count( $row, '<td' ) && 7 === preg_match_all( '/<td (?:class="ys-mcp-approval-[a-z]+"(?: data-label="[^"]+")?|data-label="[^"]+")>/', $row ) ];
		foreach ( [ 'id', 'content', 'state', 'act' ] as $cell ) {
			$out[ $cell ] = false !== strpos( $row, 'class="ys-mcp-approval-' . $cell . '"' ) && false !== strpos( $css, '.ys-mcp-approval-' . $cell . ' {' );
		}
		foreach ( [ 'YSAdminMenu', 'YSConsolePage' ] as $page ) {
			$out[ $page . ' 分頁列' ] = false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . "/src/Admin/{$page}.php" ), 'ysca-tabs--navigation ys-mcp-tabs"' );
		}
		return $out + [ '分頁列換行' => 1 === preg_match( '/\.ys-mcp-tabs\.ysca-tabs \{\s*flex-wrap: wrap;/', $css ) ];
	}
);

$t_try(
	'[V2] 手機上放不下的表格改成一列一塊：量過才改、欄名取自表頭；有自己寫法的兩張表不碰',
	static function () {
		$js  = (string) file_get_contents( dirname( __DIR__ ) . '/assets/js/ys-mcp-admin.js' );
		$css = (string) file_get_contents( dirname( __DIR__ ) . '/assets/css/ys-mcp-admin.css' );
		preg_match( "/table\.matches\( '([^']+)' \)/", $js, $own );
		$own = array_map( static fn( string $one ): string => ltrim( trim( $one ), '.' ), explode( ',', $own[1] ?? '' ) );
		$tpl = file_get_contents( dirname( __DIR__ ) . '/templates/admin/approvals.php' ) . file_get_contents( dirname( __DIR__ ) . '/templates/admin/fields.php' );
		return [
			'比外框寬才改'     => false !== strpos( $js, 'frame.scrollWidth > frame.clientWidth + 1' ) && false !== strpos( $js, "classList.add( 'ys-mcp-stack' )" ),
			'樣式有寫欄名'     => 1 === preg_match( '/\.ys-mcp-stack > tbody > tr > \[data-label\]::before \{\s*content: attr\(data-label\);/', $css ),
			'不碰的兩張表都在' => 2 === count( $own ) && [] === array_filter( $own, static fn( string $one ): bool => false === strpos( $tpl, $one ) || false === strpos( $css, '.' . $one ) ),
		];
	}
);

$t_try(
	'[L3] 只有網站管理員能核准的原因：寫工具給的白話，沒寫用一般說法；備份提醒也不寫「破壞性」',
	static function () {
		$warn = static fn( string $why ): string => (string) ( YSApprovalPreview::with_escalation( null, $why )['warnings'][0] ?? '' );
		$meta = YSPackRegistry::optional_meta( [ 'risk_reason' => ' 會改到已上架的商品 ', 'preview_when' => 'is_array', 'risk_when' => 'ysmcp03_no_such' ] );
		return [
			'照工具寫的'           => '會改到已上架的商品。這張單只有網站管理員能核准。' === $warn( '會改到已上架的商品' ),
			'工具定義帶得進 meta'  => [ 'ys_risk_reason' => '會改到已上架的商品', 'ys_preview_when' => 'is_array' ] == $meta, // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
			'空的、不是字的不帶'   => [] === YSPackRegistry::optional_meta( [ 'risk_reason' => '  ' ] ) && [] === YSPackRegistry::optional_meta( [ 'risk_reason' => [ 'x' ] ] ),
			'一般說法看得懂'       => 1 !== preg_match( '/ys_|破壞性|輸入/u', YSApprovalPreview::ESCALATED . YSPreBackup::NOTE_SUGGEST ),
			'主控台與我的核准單'   => '會改到已上架的商品' === YSApprovalRules::admin_only_why( [ 'ability' => 'ysmcp03/x', 'human_preview' => (string) json_encode( YSApprovalPreview::with_escalation( null, '會改到已上架的商品' ), JSON_UNESCAPED_UNICODE ) ] ),
		];
	}
);

if ( ! class_exists( 'WP_Ability' ) ) {
	++$t_skip;
	echo "SKIP  [N] 不收輸入的工具（要 WordPress 6.9 起）\n";
} else {
	$t_try(
		'[N1] 別的外掛寫 type: null（不收輸入）的工具：說明裡沒有要帶的東西，AI 帶空的或多帶都能執行；其他型別照舊包成 input',
		static function () {
			$make = static fn( array $schema ): \WP_Ability => new \WP_Ability(
				'ysmcp03/no-input',
				[
					'label'               => '測試',
					'description'         => '測試',
					'category'            => 'ysmcp03',
					'input_schema'        => $schema,
					'execute_callback'    => static fn( $in = null ): array => [ 'got' => $in ],
					'permission_callback' => '__return_true',
				]
			);
			$none = $make( [ 'type' => 'null' ] );
			$text = $make( [ 'type' => 'string' ] );
			$see  = YSToolCatalog::input_schema( $none, 'auto' );
			$old  = YSToolCatalog::input_schema( $text, 'auto' );
			$run  = static fn( array $args ) => $none->execute( YSToolCatalog::build_input( $none, $args ) );
			return [
				'說明裡沒有要帶的' => 'object' === $see['type'] && ! isset( ( (array) $see['properties'] )['input'] ) && ! isset( $see['required'] ),
				'什麼都不帶'       => [ 'got' => null ] === $run( [] ),
				'帶空物件'         => [ 'got' => null ] === $run( [ 'input' => [] ] ),
				'其他型別照舊'     => isset( ( (array) $old['properties'] )['input'] ) && [ 'input' ] === $old['required'] && 'a' === YSToolCatalog::build_input( $text, [ 'input' => 'a' ] ),
			];
		}
	);
}
if ( ! function_exists( 'wp_register_ability' ) || ! class_exists( YSAgentRepository::class ) || ! current_user_can( 'manage_options' ) ) {
	++$t_skip;
	echo "SKIP  [P] 只預覽的呼叫（要 WordPress 6.9 起、啟用外掛、用管理員跑）\n";
} else {
	$t_try(
		'[L4] 每個會依內容升級成「只有網站管理員能核准」的工具都寫了原因，看得懂、不帶程式裡的名稱',
		static function () {
			$bad = [];
			$n   = 0;
			foreach ( wp_get_abilities() as $ability ) {
				if ( ! YSAbilityPolicy::is_own( $ability->get_name() ) || null === $ability->get_meta_item( 'ys_risk_when', null ) ) {
					continue;
				}
				++$n;
				$why = (string) $ability->get_meta_item( 'ys_risk_reason', '' );
				if ( '' === $why || 1 === preg_match( '/ys_|破壞性|輸入|[a-z]+_[a-z]+/u', $why ) || mb_strlen( $why ) > 40 ) {
					$bad[] = $ability->get_name() . '「' . $why . '」';
				}
			}
			return [] === $bad && $n >= 2 ? true : "{$n} 支；" . implode( '、', $bad );
		}
	);
	if ( class_exists( 'WooCommerce' ) ) {
		$t_try(
			'[L5] 商品匯入的核准單（真的規劃一列）：沒有英文代號，值是中文；給 AI 的 dry_run 照舊用代號',
			static function () {
				$plan = YSWooImportPlanner::plan( [ [ 'name' => 'ysmcp03 標籤測試', 'regular_price' => '100', 'sale_price' => '80', 'sale_from' => '2030-01-01', 'manage_stock' => true, 'stock_quantity' => 5, 'status' => 'draft', 'backorders' => 'notify', 'dimensions' => [ 'length' => '3' ] ] ], YSWooImportPlanner::options( [] ) );
				$row  = YSWooImportTools::approval_row( $plan['rows'][0] );
				$ai   = (string) wp_json_encode( YSWooImportTools::row_summary( $plan['rows'][0], true ), JSON_UNESCAPED_UNICODE );
				$want = [ '商品名稱：ysmcp03 標籤測試', '原價：100', '特價：80', '特價開始：2030-01-01', '管理庫存：是', '庫存數量：5', '狀態：草稿', '缺貨時能不能下單：可以，會告訴顧客', '長：3' ];
				$miss = array_diff( $want, explode( "\n", $row['value'] ) );
				return [
					'每一項都寫中文：缺 ' . implode( '、', $miss ) . '｜' . $row['value'] => [] === $miss,
					'沒有英文代號' => 1 !== preg_match( '/[a-z]+_[a-z]+|→/u', $row['value'] ),
					'AI 拿到的還是代號' => false !== strpos( $ai, 'regular_price' ) && false !== strpos( $ai, 'manage_stock' ),
				];
			}
		);
		$t_try(
			'[L7] 多規格商品（真的一件）：改一個規格的價格、加一個規格，核准單與 dry_run 都寫得出是哪個規格、從多少改成多少',
			static function () {
				$parent = new \WC_Product_Variable();
				$attr   = new \WC_Product_Attribute();
				$attr->set_name( '尺寸' );
				$attr->set_options( [ 'M', 'L', 'XL' ] );
				$attr->set_visible( true );
				$attr->set_variation( true );
				$parent->set_name( 'ysmcp03 規格核准單' );
				$parent->set_status( 'draft' );
				$parent->set_attributes( [ $attr ] );
				$pid  = $parent->save();
				$vids = [];
				try {
					foreach ( [ 'M' => '590', 'L' => '600' ] as $size => $price ) {
						$child = new \WC_Product_Variation();
						$child->set_parent_id( $pid );
						$child->set_attributes( [ sanitize_title( '尺寸' ) => $size ] );
						$child->set_regular_price( $price );
						$vids[ $size ] = $child->save();
					}
					$plan = YSWooImportPlanner::plan(
						[
							[
								'id'         => $pid,
								'variations' => [
									[ 'attributes' => [ '尺寸' => 'M' ], 'regular_price' => '650' ],
									[ 'id' => $vids['L'], 'regular_price' => '600', 'weight' => '2' ],
									[ 'attributes' => [ '尺寸' => 'XL' ], 'regular_price' => '700' ],
								],
							],
						],
						YSWooImportPlanner::options( [ 'match_by' => 'id' ] )
					);
					$text = YSWooImportTools::approval_row( $plan['rows'][0] )['value'];
					$ai   = YSWooImportTools::row_summary( $plan['rows'][0], true )['variations'] ?? [];
					return [
						'規劃沒有錯誤：' . implode( '、', (array) $plan['rows'][0]['errors'] ) => [] === $plan['rows'][0]['errors'],
						'核准單寫出兩個規格的價格：' . $text => false !== strpos( $text, "規格「M」原價：590 → 650\n新增規格「XL」原價：700" ),
						'不叫變體' => false === strpos( $text, '變體' ),
						'價格沒有動的規格只寫有幾個' => false === strpos( $text, '「L」' ) && false !== strpos( $text, '另外 1 個規格的價格、庫存不變' ),
						'dry_run 一樣有：' . wp_json_encode( $ai, JSON_UNESCAPED_UNICODE ) => [ $vids['M'], null ] === array_column( $ai['changes'] ?? [], 'id' ) && [ 'field' => 'regular_price', 'before' => '590', 'after' => '650' ] === ( $ai['changes'][0]['changes'][0] ?? null ),
					];
				} finally {
					foreach ( $vids as $vid ) {
						wp_delete_post( $vid, true );
					}
					wp_delete_post( $pid, true );
				}
			}
		);
	}

	global $wpdb, $wp_current_filter;
	$t_tag   = 'ysmcp03-160-' . strtolower( wp_generate_password( 5, false, false ) );
	$t_opt   = str_replace( '-', '_', $t_tag );
	$t_me    = get_current_user_id();
	$t_agent = 0;
	$t_defs  = [
		// 名稱 => meta；ysmcp03-x/ 是別的外掛的。
		'ys-mcp/ysmcp03-prev'   => [ 'ys_preview_when' => static fn( $i ): bool => ! empty( $i['dry'] ) ],
		'ys-mcp/yscart-ysmcp03-prev' => [ 'ys_preview_when' => static fn( $i ): bool => ! empty( $i['dry'] ) ],
		'ys-mcp/ysmcp03-always' => [ 'ys_preview_when' => static fn( $i ): bool => ! empty( $i['dry'] ), 'ys_always_approval' => true ],
		'ys-mcp/ysmcp03-esc'    => [ 'ys_preview_when' => static fn( $i ): bool => ! empty( $i['dry'] ), 'ys_risk_when' => static fn( $i ): string => 'destructive' ],
		'ys-mcp/ysmcp03-cond'   => [ 'ys_preview_when' => static fn( $i ): bool => ! empty( $i['dry'] ), 'ys_approval_when' => static fn( $i ): bool => true ],
		'ys-mcp/ysmcp03-one'    => [ 'ys_preview_when' => static fn( $i ): int => 1 ],
		'ys-mcp/ysmcp03-boom'   => [
			'ys_preview_when' => static function ( $i ) {
				throw new \RuntimeException( 'ysmcp03' );
			},
		],
		'ysmcp03-x/prev'        => [ 'ys_preview_when' => static fn( $i ): bool => true ],
	];
	try {
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 只在註冊測試工具時
		try {
			foreach ( $t_defs as $t_name => $t_meta ) {
				wp_register_ability(
					$t_name,
					[
						'label'               => 'ysmcp03 160',
						'description'         => 'ysmcp03 測試用（只在這個程序註冊）。',
						'category'            => (string) wp_get_ability( 'ys-mcp/site-overview' )->get_category(),
						'input_schema'        => [ 'type' => 'object', 'properties' => [ 'dry' => [ 'type' => 'boolean' ] ], 'additionalProperties' => false ],
						'execute_callback'    => static function () use ( $t_opt ) {
							global $wpdb;
							// 故意每次都寫：只預覽的呼叫要被唯讀防護擋下來。
							$wpdb->insert( $wpdb->options, [ 'option_name' => $t_opt, 'option_value' => '1', 'autoload' => 'no' ] ); // phpcs:ignore WordPress.DB
							// 故意查一個不存在的 YS CART 資料表：名稱是 yscart- 開頭的工具，只預覽時也要說讀取失敗。
							$quiet = $wpdb->suppress_errors( true );
							$wpdb->get_var( "SELECT 1 FROM {$wpdb->prefix}ys_ec_ysmcp03_none" ); // phpcs:ignore WordPress.DB
							$wpdb->suppress_errors( $quiet );
							return [ 'ran' => true ];
						},
						'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
						'meta'                => [ 'annotations' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ], 'show_in_rest' => false, 'ys_pack' => 'core' ] + $t_meta,
					]
				);
			}
		} finally {
			array_pop( $wp_current_filter );
		}
		$t_made = YSAgentRepository::create( [ 'name' => $t_tag, 'user_id' => $t_me ], $t_me );
		if ( is_wp_error( $t_made ) ) {
			throw new \RuntimeException( $t_made->get_error_message() );
		}
		$t_agent = (int) $t_made[0];
		YSGrantRepository::replace( $t_agent, array_fill_keys( array_keys( $t_defs ), 'approval' ), YSGrantRepository::SET_BY_ADMIN );
		YSRequestContext::set( (array) YSAgentRepository::find( $t_agent ), '127.0.0.1' );
		$t_rows = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $t_opt ) ); // phpcs:ignore WordPress.DB
		$t_call = static function ( string $name, bool $dry ) use ( $t_agent, $wpdb ): string {
			$count = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $t_agent ) ); // phpcs:ignore WordPress.DB
			$n     = $count();
			$r     = YSToolCaller::call( 1, [ 'name' => YSAbilityPolicy::tool_name( $name ), 'arguments' => [ 'dry' => $dry ] ] );
			$data  = (array) ( $r['result']['structuredContent'] ?? [] );
			return ( ! empty( $data['ran'] ) ? '有結果' . ( empty( $data['read_warning'] ) ? '' : '、說了讀取失敗' ) : (string) ( $data['code'] ?? wp_json_encode( $r ) ) ) . '，開單 ' . ( $count() - $n );
		};
		if ( YSApprovalRules::skips_approval( $t_me ) ) {
			++$t_skip;
			echo "SKIP  [P1] 這個帳號的核准規則是「不用核准」，測不到\n";
		} else {
			$t_try(
				'[P1] 只預覽的呼叫：授權設「每次核准」也直接回結果，途中想寫資料庫會被擋；YS CART 讀取失敗會說；真的要寫的照樣核准',
				static function () use ( $t_call, $t_rows ) {
					$dry  = $t_call( 'ys-mcp/ysmcp03-prev', true );
					$kept = $t_rows();
					$real = $t_call( 'ys-mcp/ysmcp03-prev', false );
					$cart = $t_call( 'ys-mcp/yscart-ysmcp03-prev', true );
					return [
						'預覽：' . $dry      => '有結果，開單 0' === $dry,
						'YS CART 的預覽：' . $cart => '有結果、說了讀取失敗，開單 0' === $cart,
						"沒有寫進去（{$kept}）" => 0 === $kept,
						'真的要寫：' . $real => 'approval_required，開單 1' === $real && 0 === $t_rows(),
					];
				}
			);
			$t_try(
				'[P2] 不能拿「只預覽」跳過核准：永遠要核准、依內容升級、工具說要核准、回的不是 true、判斷出錯、別的外掛宣告的，都照樣開單',
				static function () use ( $t_call, $t_rows, $t_defs ) {
					$out = [];
					foreach ( array_diff( array_keys( $t_defs ), [ 'ys-mcp/ysmcp03-prev', 'ys-mcp/yscart-ysmcp03-prev' ] ) as $name ) {
						$got                   = $t_call( $name, true );
						$out[ $name . '：' . $got ] = 'approval_required，開單 1' === $got;
					}
					return $out + [ '都沒有執行' => 0 === $t_rows() ];
				}
			);
			$t_try(
				'[P3] 商品檔案匯入（WooCommerce、YS CART）的 dry_run 是只預覽，正式執行不是',
				static function () {
					$bad = [];
					foreach ( [ 'ys-mcp/woocommerce-products-import-file', 'ys-mcp/yscart-products-import-file' ] as $name ) {
						if ( ! wp_has_ability( $name ) ) {
							continue;
						}
						$when = YSAbilityPolicy::preview_when( wp_get_ability( $name ) );
						if ( null === $when || true !== $when( [ 'dry_run' => true ] ) || false !== $when( [ 'dry_run' => false ] ) || false !== $when( [] ) || false !== $when( [ 'dry_run' => 'true' ] ) ) {
							$bad[] = $name;
						}
					}
					return [] === $bad ? true : implode( '、', $bad );
				}
			);
		}
	} catch ( \Throwable $e ) {
		++$t_fail;
		echo 'FAIL  [P] 測具出錯：' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . "\n"; // phpcs:ignore
	} finally {
		YSRequestContext::clear();
		wp_set_current_user( $t_me );
		foreach ( array_keys( $t_defs ) as $t_name ) {
			wp_has_ability( $t_name ) && wp_unregister_ability( $t_name );
		}
		$wpdb->delete( $wpdb->options, [ 'option_name' => $t_opt ] ); // phpcs:ignore WordPress.DB
		if ( $t_agent > 0 ) {
			YSAgentRepository::revoke( $t_agent );
			YSAgentRepository::delete( $t_agent );
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $t_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $t_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		}
		$t_try( '[清理] 測試代理刪掉', static fn(): bool => 0 === $t_agent || null === YSAgentRepository::find( $t_agent ) );
	}
}

echo "\n{$t_pass} PASS，{$t_fail} FAIL，{$t_skip} SKIP\n";
if ( $t_fail > 0 ) {
	exit( 1 );
}
