<?php
/**
 * YS MCP 0.3.0-beta.1 自我測試：結構化內容（content 工具包）
 *
 * 用法（DEV）：wp eval-file <外掛或原始碼目錄>/tests/selftest-content.php --user=<管理員>
 * 涵蓋：
 * 1 契約：filter 宣告、文章類型擋交易與不公開類型、保留 meta 不收、格式不對不收、同一類型多模型要指定。
 * 2 JSON 格式來回保持原樣（\/ 跳脫、中文不跳脫、空物件 {}、縮排）。
 * 3 PHP 序列化格式來回保持原樣（反斜線、自訂鍵名 kind／props、沒有 style）；還原後逐位元組相同。
 * 4 錯誤：hash 衝突、未宣告欄位、型別錯誤（各型別）、超過上限、uid 找不到、型別不能新增、位置參數、格式不符、多列 meta。
 * 5 ops 語意：insert 帶預設值與位置、move、delete、null 刪欄位、object 合併一層、list 整份取代、沒變不寫。
 * 6 核准：已發佈／排程／私密任何改動要核准、delete 要核准、restore 一律要核准；核准單預覽（改前改後、截短、紅色列、警示）；
 *   有註冊工具時走完整的 YSToolCaller：開單 → 核准 → 帶單號重送 → 寫入。
 * 7 讀回與還原：讀回不符就寫回原字串並丟掉備份；渲染檢查拋例外就還原；備份、還原、原本沒有 meta 的還原。
 * 8 權限與不公開類型：訂閱者讀不到草稿、改不了；不公開類型與交易類型找不到。
 * 9 權限上限預設組合：唯讀只含 list、get；內容編輯與全部含讀寫；SEO、商店不含。
 * 10 ys-product-builder 模型（要 ys-product-builder 1.32.0 以上啟用才測；它用 ys_mcp_register 自己註冊）：註冊狀態、schema 來源、
 *    預設值、外掛自己的清理、序列化格式、反斜線、連帶清掉的樣式鍵警示、渲染檢查、前台渲染、還原逐位元組相同、唯讀附帶卡片欄位、
 *    註冊的模型優先於 filter 的同代稱與同類型＋meta。
 * 11 發布前審查修正：寫入鎖（同一程序巢狀寫入、另一條資料庫連線拿著鎖）、還原不蓋掉別人寫的、content-restore 要 backup_id、
 *    content-get 要 edit_post、被刪 uid 不重用、備份寫入成功後才清、遮蔽字串不能寫回、post-update 改已發佈文章的狀態要核准。
 * 自建的資料一律帶 ysmcp03 前綴（文章、附件、使用者、代理），結束時讀回名稱確認後刪除；備份、核准單、稽核只刪這些文章與代理的列。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Policy\YSToolScope;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\Content\YSContentBackups;
use YangSheep\MCP\Tools\Content\YSContentModels;
use YangSheep\MCP\Tools\Content\YSContentOps;
use YangSheep\MCP\Tools\Content\YSContentPack;
use YangSheep\MCP\Tools\Content\YSContentStore;
use YangSheep\MCP\Tools\Content\YSContentTools;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;

$ct_fail  = 0;
$ct_pass  = 0;
$ct_skip  = 0;
$ct_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$ct_fail, &$ct_pass ): void {
	if ( $ok ) {
		++$ct_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ct_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 600 ) . ')' : '' ) . "\n";
	}
};
$ct_try = static function ( string $label, callable $fn ) use ( $ct_check ): void {
	try {
		$r = $fn();
		$ct_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$ct_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$ct_skipped = static function ( string $label, string $why ) use ( &$ct_skip ): void {
	++$ct_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$ct_code = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : '（不是錯誤）';
$ct_why  = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() . '：' . $r->get_error_message() : (string) wp_json_encode( $r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行：wp eval-file … --user=<管理員>\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
$ct_admin = get_current_user_id();

// ─── 測試用的類型與模型（只存在這個程序）───
register_post_type( 'ysmcp03_page', [ 'label' => 'ysmcp03 page', 'public' => true, 'show_ui' => true, 'supports' => [ 'title', 'custom-fields' ] ] );
register_post_type( 'ysmcp03_hidden', [ 'label' => 'ysmcp03 hidden', 'public' => false, 'publicly_queryable' => false, 'show_ui' => true ] );
YSPostTools::reset_type_cache();

$ct_render_throw = false;
$ct_render_hook  = null; // 渲染檢查時先呼叫（模擬渲染期間別的程序寫入）。
$ct_models       = static function ( $models ) use ( &$ct_render_throw, &$ct_render_hook ) {
	$models                       = is_array( $models ) ? $models : [];
	$models['ysmcp03-json']       = [
		'label'          => 'ysmcp03 JSON 測試模型',
		'post_types'     => [ 'ysmcp03_page', 'ysmcp03_hidden', 'shop_order' ],
		'meta_key'       => '_ysmcp03_blocks',
		'format'         => 'json',
		'keys'           => [ 'id' => 'id', 'type' => 'type', 'data' => 'data', 'style' => 'style' ],
		'schema'         => static fn(): array => [
			'hero'   => [
				'label'  => 'Hero',
				'fields' => [
					'title' => [ 'type' => 'text', 'max' => 50 ],
					'body'  => [ 'type' => 'richtext' ],
					'img'   => 'image_id',
					'link'  => 'url',
					'count' => [ 'type' => 'int', 'min' => 0, 'max' => 10 ],
					'on'    => 'bool',
					'kind'  => [ 'type' => 'select', 'options' => [ 'a', 'b' ] ],
					'tags'  => [ 'type' => 'list', 'max' => 3, 'items' => 'text' ],
					'box'   => [ 'type' => 'object', 'fields' => [ 'x' => 'text', 'y' => 'int' ] ],
				],
			],
			'note'   => [ 'label' => 'Note', 'fields' => [ 'text' => 'text' ] ],
			'legacy' => [ 'label' => 'Legacy', 'insertable' => false, 'fields' => [ 'text' => 'text' ] ],
		],
		'style_schema'   => [
			'color' => [ 'type' => 'text', 'pattern' => '/^#[0-9a-f]{6}$/i' ],
			'cols'  => [ 'type' => 'object', 'fields' => [ 'd' => [ 'type' => 'int', 'min' => 1, 'max' => 6 ] ] ],
			'el'    => [ 'type' => 'map', 'values' => [ 'type' => 'object', 'fields' => [ 'fs' => 'text' ] ] ],
		],
		'defaults'       => static fn( string $type ): array => 'hero' === $type ? [ 'data' => [ 'title' => '預設標題', 'count' => 1 ], 'style' => [ 'color' => '#ffffff' ] ] : [],
		'render_preview' => static function ( int $post_id ) use ( &$ct_render_throw, &$ct_render_hook ): string {
			if ( is_callable( $ct_render_hook ) ) {
				( $ct_render_hook )( $post_id );
			}
			if ( $ct_render_throw ) {
				throw new \RuntimeException( 'ysmcp03 render boom' );
			}
			return '<div>' . $post_id . '</div>';
		},
	];
	$models['ysmcp03-ser']        = [
		'label'      => 'ysmcp03 序列化測試模型',
		'post_types' => [ 'ysmcp03_page' ],
		'meta_key'   => '_ysmcp03_ser',
		'format'     => 'php-serialized',
		'keys'       => [ 'type' => 'kind', 'data' => 'props', 'style' => '' ],
		'schema'     => [ 'card' => [ 'fields' => [ 'title' => 'text', 'path' => 'text', 'n' => 'int' ] ] ],
	];
	$models['ysmcp03-bad-meta']   = [ 'post_types' => [ 'ysmcp03_page' ], 'meta_key' => '_wp_ysmcp03', 'format' => 'json' ];
	$models['ysmcp03-bad-format'] = [ 'post_types' => [ 'ysmcp03_page' ], 'meta_key' => '_ysmcp03_x', 'format' => 'xml' ];
	$models['ysmcp03-attach']     = [ 'post_types' => [ 'attachment' ], 'meta_key' => '_ysmcp03_att', 'format' => 'json' ];
	return $models;
};
add_filter( YSContentModels::FILTER, $ct_models );
YSContentModels::reset();

// ─── 自建資料 ───
$ct_created = [
	'posts' => [],
	'users' => [],
	'agent' => 0,
];
$ct_post = static function ( string $title, string $status = 'draft', string $type = 'ysmcp03_page' ) use ( &$ct_created ): int {
	$id = (int) wp_insert_post( [ 'post_type' => $type, 'post_title' => 'ysmcp03-' . $title, 'post_status' => $status ], true );
	if ( $id > 0 ) {
		$ct_created['posts'][] = $id;
	}
	return $id;
};
$ct_raw  = static fn( int $id, string $key = '_ysmcp03_blocks' ): string => YSContentStore::read_raw( $id, $key )['raw'];
$ct_get  = static fn( int $id, array $extra = [] ) => YSContentTools::get( [ 'post_id' => $id ] + $extra );
$ct_upd  = static function ( int $id, array $ops, array $extra = [] ) {
	$got = YSContentTools::get( [ 'post_id' => $id ] + $extra );
	if ( is_wp_error( $got ) ) {
		return $got;
	}
	return YSContentTools::update( [ 'post_id' => $id, 'expected_hash' => $got['content_hash'], 'ops' => $ops ] + $extra );
};
$ct_bk_count = static function ( int $id ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSContentBackups::table() . ' WHERE post_id = %d', $id ) ); // phpcs:ignore WordPress.DB
};

$ct_att = (int) wp_insert_attachment( [ 'post_title' => 'ysmcp03-att', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ], false, 0, true );
if ( $ct_att > 0 ) {
	$ct_created['posts'][] = $ct_att;
}

try {
	// ═══════════════ 0. 資料表 ═══════════════
	$ct_try(
		'[0] 資料表版本 7 以上（版本號在設定表）、backups 表在、欄位齊（raw_value、had_value、restored_at）',
		static function (): bool {
			global $wpdb;
			$cols = (array) $wpdb->get_col( 'SHOW COLUMNS FROM ' . YSContentBackups::table() ); // phpcs:ignore WordPress.DB
			return (int) YSTableMaker::DB_VERSION >= 7 && YSTableMaker::DB_VERSION === YSTableMaker::stored_version()
				&& [] === array_diff( [ 'id', 'post_id', 'model', 'meta_key', 'had_value', 'raw_value', 'value_hash', 'agent_id', 'user_id', 'ability', 'created_at', 'restored_at' ], $cols );
		}
	);

	$ct_try(
		'[0] 版本 0.3.0-beta.1 以上、常數與標頭一致；CHANGELOG（有的話）的 1.0.0 段有「結構化內容」；guides/content.md、docs/content-model.md 在',
		static function (): bool {
			$head = get_file_data( YS_MCP_PLUGIN_FILE, [ 'v' => 'Version' ] );
			$file = YS_MCP_PLUGIN_DIR . 'CHANGELOG.md';
			$log  = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			return YS_MCP_VERSION === $head['v'] && version_compare( YS_MCP_VERSION, '0.3.0-beta.1', '>=' )
				&& ( '' === $log || ( false !== strpos( $log, '## 1.0.0（2026-12-02）' ) && false !== strpos( $log, '### 結構化內容' ) ) )
				&& is_readable( YS_MCP_PLUGIN_DIR . 'guides/content.md' ) && is_readable( YS_MCP_PLUGIN_DIR . 'docs/content-model.md' )
				&& in_array( 'content', ( new YSContentPack() )->guides(), true );
		}
	);

	// ═══════════════ 1. 契約 ═══════════════
	$ct_try(
		'[1] 模型：ysmcp03-json 只開 ysmcp03_page；不公開類型與 shop_order 列在 blocked_post_types',
		static function (): bool {
			$m = YSContentModels::get( 'ysmcp03-json' );
			return is_array( $m ) && [ 'ysmcp03_page' ] === $m['post_types'] && isset( $m['blocked_post_types']['ysmcp03_hidden'], $m['blocked_post_types']['shop_order'] );
		}
	);
	$ct_try(
		'[1] 保留 meta（_wp_ 開頭）、不認得的格式不收；附件類型被擋',
		static function (): bool {
			$att = YSContentModels::get( 'ysmcp03-attach' );
			return null === YSContentModels::get( 'ysmcp03-bad-meta' ) && null === YSContentModels::get( 'ysmcp03-bad-format' )
				&& is_array( $att ) && [] === $att['post_types'] && isset( $att['blocked_post_types']['attachment'] );
		}
	);
	$ct_try(
		'[1] 自訂鍵名（kind／props）、沒有 style、沒有 id；型別 legacy 不能新增；defaults callable',
		static function (): bool {
			$ser   = YSContentModels::get( 'ysmcp03-ser' );
			$json  = YSContentModels::get( 'ysmcp03-json' );
			$types = YSContentModels::types( $json );
			$def   = YSContentModels::defaults( $json, 'hero' );
			return [ 'id' => '', 'type' => 'kind', 'data' => 'props', 'style' => '' ] === $ser['keys']
				&& false === $types['legacy']['insertable'] && true === $types['hero']['insertable']
				&& '預設標題' === $def['data']['title'] && '#ffffff' === $def['style']['color']
				&& isset( $types['hero']['style']['el'] ) && 'map' === $types['hero']['style']['el']['type'];
		}
	);
	$ct_try( '[1] 工具包依賴成立（有模型）', static fn(): bool => ( new YSContentPack() )->dependency() );
	$ct_try(
		'[1] models-list：列出兩個模型、compact 只列欄位名、不存在的模型回錯',
		static function () use ( $ct_code ): bool {
			$all  = YSContentTools::models_list( [] );
			$one  = YSContentTools::models_list( [ 'model' => 'ysmcp03-json', 'compact' => true ] );
			$type = YSContentTools::models_list( [ 'model' => 'ysmcp03-json', 'type' => 'hero' ] );
			$bad  = YSContentTools::models_list( [ 'model' => 'ysmcp03-nope' ] );
			$slugs = array_column( $all['models'], 'model' );
			return in_array( 'ysmcp03-json', $slugs, true ) && in_array( 'ysmcp03-ser', $slugs, true )
				&& [ 'title', 'body', 'img', 'link', 'count', 'on', 'kind', 'tags', 'box' ] === $one['models'][0]['types']['hero']['fields']
				&& [ 'hero' ] === array_keys( $type['models'][0]['types'] ) && 'int' === $type['models'][0]['types']['hero']['fields']['count']['type']
				&& 'ys_mcp_content_no_model' === $ct_code( $bad );
		}
	);

	// ═══════════════ 2. JSON 來回保持原樣 ═══════════════
	$ct_json_raw = '[{"id":"a1","type":"hero","data":{"title":"標題","body":"<p>內文<\/p>","link":"https:\/\/example.com\/x"},"style":{}},{"id":"a2","type":"note","data":{"text":"hi"},"style":{"el":{}}}]';
	$ct_p1       = $ct_post( 'json-1' );
	update_post_meta( $ct_p1, '_ysmcp03_blocks', wp_slash( $ct_json_raw ) );
	$ct_try( '[2] 測試資料寫進去是原字串', static fn(): bool => $ct_json_raw === $ct_raw( $ct_p1 ) );
	$ct_try(
		'[2] 同類型兩個模型：不給 model 回 model_required；給 model 讀得到',
		static function () use ( $ct_p1, $ct_get, $ct_code ): bool {
			return 'ys_mcp_content_model_required' === $ct_code( $ct_get( $ct_p1 ) ) && ! is_wp_error( $ct_get( $ct_p1, [ 'model' => 'ysmcp03-json' ] ) );
		}
	);
	$ct_try(
		'[2] content-get：hash＝md5(原字串)、持久 uid、空物件輸出成 {}',
		static function () use ( $ct_p1, $ct_get, $ct_json_raw ) {
			$g = $ct_get( $ct_p1, [ 'model' => 'ysmcp03-json' ] );
			if ( is_wp_error( $g ) ) {
				return $g->get_error_message();
			}
			$json = (string) wp_json_encode( $g['items'][0]['style'] );
			return md5( $ct_json_raw ) === $g['content_hash'] && [ 'a1', 'a2' ] === array_column( $g['items'], 'uid' ) && true === $g['persistent_ids'] && '{}' === $json && 2 === $g['count'];
		}
	);
	$ct_try(
		'[2] update 一個欄位：其他位元組不變（\/ 跳脫、中文不跳脫、空物件 {}）',
		static function () use ( $ct_p1, $ct_upd, $ct_raw, $ct_json_raw, $ct_why ) {
			$r = $ct_upd( $ct_p1, [ [ 'op' => 'update', 'uid' => 'a2', 'data' => [ 'text' => 'hello' ] ] ], [ 'model' => 'ysmcp03-json' ] );
			if ( is_wp_error( $r ) ) {
				return $ct_why( $r );
			}
			$want = str_replace( '"text":"hi"', '"text":"hello"', $ct_json_raw );
			$got  = $ct_raw( $ct_p1 );
			return $want === $got && md5( $want ) === $r['content_hash'] && $r['backup_id'] > 0 ? true : $got;
		}
	);
	$ct_p2     = $ct_post( 'json-pretty' );
	$ct_pretty = (string) wp_json_encode( [ [ 'id' => 'p1', 'type' => 'note', 'data' => [ 'text' => '一' ], 'style' => new \stdClass() ] ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	update_post_meta( $ct_p2, '_ysmcp03_blocks', wp_slash( $ct_pretty ) );
	$ct_try(
		'[2] 縮排的 JSON 寫回去還是縮排',
		static function () use ( $ct_p2, $ct_upd, $ct_raw, $ct_why ) {
			$r = $ct_upd( $ct_p2, [ [ 'op' => 'update', 'uid' => 'p1', 'data' => [ 'text' => '二' ] ] ], [ 'model' => 'ysmcp03-json' ] );
			if ( is_wp_error( $r ) ) {
				return $ct_why( $r );
			}
			$want = (string) wp_json_encode( [ [ 'id' => 'p1', 'type' => 'note', 'data' => [ 'text' => '二' ], 'style' => new \stdClass() ] ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			return $want === $ct_raw( $ct_p2 ) ? true : $ct_raw( $ct_p2 );
		}
	);

	// ═══════════════ 3. PHP 序列化來回保持原樣 ═══════════════
	$ct_ser_arr = [
		[ 'kind' => 'card', 'props' => [ 'title' => '甲', 'path' => 'C:\\dir\\file', 'n' => 3 ] ],
		[ 'kind' => 'card', 'props' => [ 'title' => '乙', 'path' => '', 'n' => 4 ] ],
	];
	$ct_p3      = $ct_post( 'ser-1' );
	update_post_meta( $ct_p3, '_ysmcp03_ser', wp_slash( $ct_ser_arr ) );
	$ct_ser_raw0 = $ct_raw( $ct_p3, '_ysmcp03_ser' );
	$ct_try( '[3] 測試資料是 PHP 序列化、反斜線在', static fn(): bool => serialize( $ct_ser_arr ) === $ct_ser_raw0 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	$ct_try(
		'[3] uid 依內容推導（沒有 id 鍵）、update 後整串＝serialize(預期)、反斜線還在、不是 JSON',
		static function () use ( $ct_p3, $ct_get, $ct_upd, $ct_raw, $ct_ser_arr, $ct_why ) {
			$g = $ct_get( $ct_p3, [ 'model' => 'ysmcp03-ser' ] );
			if ( is_wp_error( $g ) ) {
				return $ct_why( $g );
			}
			$uid = $g['items'][1]['uid'];
			$r   = $ct_upd( $ct_p3, [ [ 'op' => 'update', 'uid' => $uid, 'data' => [ 'title' => '丙' ] ] ], [ 'model' => 'ysmcp03-ser' ] );
			if ( is_wp_error( $r ) ) {
				return $ct_why( $r );
			}
			$want                        = $ct_ser_arr;
			$want[1]['props']['title']   = '丙';
			$got                         = $ct_raw( $ct_p3, '_ysmcp03_ser' );
			return false === $g['persistent_ids'] && 0 === strpos( $uid, 'h' ) && serialize( $want ) === $got && false !== strpos( $got, 'C:\\dir\\file' ) && is_serialized( $got ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
				&& $r['uids'][1]['uid'] !== $uid ? true : $got;
		}
	);
	$ct_try(
		'[3] content-restore（最新備份）：逐位元組回到原字串、回報 byte_identical、還原前另存備份',
		static function () use ( $ct_p3, $ct_get, $ct_raw, $ct_ser_raw0, $ct_bk_count, $ct_why ) {
			$g      = $ct_get( $ct_p3, [ 'model' => 'ysmcp03-ser' ] );
			$before = $ct_bk_count( $ct_p3 );
			$in     = [ 'post_id' => $ct_p3, 'model' => 'ysmcp03-ser', 'expected_hash' => $g['content_hash'], 'backup_id' => (int) ( $g['backups'][0]['backup_id'] ?? 0 ) ];
			$v      = YSContentTools::validate_restore( $in );
			$r      = YSContentTools::restore( $in );
			if ( is_wp_error( $r ) ) {
				return $ct_why( $r );
			}
			return true === $v && $ct_ser_raw0 === $ct_raw( $ct_p3, '_ysmcp03_ser' ) && true === $r['byte_identical'] && $ct_bk_count( $ct_p3 ) === $before + 1 ? true : $ct_why( $r );
		}
	);

	// ═══════════════ 4. 錯誤 ═══════════════
	$ct_err = static function ( array $ops, string $want, int $post_id, string $model = 'ysmcp03-json' ) use ( $ct_get, $ct_code ) {
		$g = $ct_get( $post_id, [ 'model' => $model ] );
		if ( is_wp_error( $g ) ) {
			return 'get：' . $g->get_error_message();
		}
		$in  = [ 'post_id' => $post_id, 'model' => $model, 'expected_hash' => $g['content_hash'], 'ops' => $ops ];
		$val = YSContentTools::validate_update( $in );
		$run = YSContentTools::update( $in );
		return $want === $ct_code( $val ) && $want === $ct_code( $run ) ? true : $ct_code( $val ) . ' / ' . $ct_code( $run ) . ( is_wp_error( $run ) ? '：' . $run->get_error_message() : '' );
	};
	$ct_p4 = $ct_post( 'json-err' );
	update_post_meta( $ct_p4, '_ysmcp03_blocks', wp_slash( '[{"id":"e1","type":"hero","data":{"title":"t"},"style":{}},{"id":"e2","type":"legacy","data":{"text":"x"},"style":{}}]' ) );
	$ct_raw4 = $ct_raw( $ct_p4 );
	$ct_try(
		'[4] expected_hash 不對 → content_changed（驗證與執行都擋）',
		static function () use ( $ct_p4, $ct_code ): bool {
			$in = [ 'post_id' => $ct_p4, 'model' => 'ysmcp03-json', 'expected_hash' => str_repeat( '0', 32 ), 'ops' => [ [ 'op' => 'delete', 'uid' => 'e1' ] ] ];
			return 'ys_mcp_content_changed' === $ct_code( YSContentTools::validate_update( $in ) ) && 'ys_mcp_content_changed' === $ct_code( YSContentTools::update( $in ) );
		}
	);
	$ct_cases = [
		'未宣告的欄位'                => [ [ [ 'op' => 'update', 'uid' => 'e1', 'data' => [ 'nope' => 1 ] ] ], 'ys_mcp_content_undeclared_field' ],
		'未宣告的樣式'                => [ [ [ 'op' => 'update', 'uid' => 'e1', 'style' => [ 'overlay_color' => '#000000' ] ] ], 'ys_mcp_content_undeclared_field' ],
		'text 給陣列'                => [ [ [ 'op' => 'update', 'uid' => 'e1', 'data' => [ 'title' => [ 'x' ] ] ] ], 'ys_mcp_content_type_error' ],
		'text 超過上限'               => [ [ [ 'op' => 'update', 'uid' => 'e1', 'data' => [ 'title' => str_repeat( '長', 51 ) ] ] ], 'ys_mcp_content_too_long' ],
		'int 給文字'                 => [ [ [ 'op' => 'update', 'uid' => 'e1', 'data' => [ 'count' => 'abc' ] ] ], 'ys_mcp_content_type_error' ],
		'int 超出範圍'                => [ [ [ 'op' => 'update', 'uid' => 'e1', 'data' => [ 'count' => 11 ] ] ], 'ys_mcp_content_out_of_range' ],
		'bool 給 2'                 => [ [ [ 'op' => 'update', 'uid' => 'e1', 'data' => [ 'on' => 2 ] ] ], 'ys_mcp_content_type_error' ],
		'select 不在選項'             => [ [ [ 'op' => 'update', 'uid' => 'e1', 'data' => [ 'kind' => 'c' ] ] ], 'ys_mcp_content_type_error' ],
		'url 是 javascript:'        => [ [ [ 'op' => 'update', 'uid' => 'e1', 'data' => [ 'link' => 'javascript:alert(1)' ] ] ], 'ys_mcp_content_type_error' ],
		'image_id 不是附件'           => [ [ [ 'op' => 'update', 'uid' => 'e1', 'data' => [ 'img' => $ct_p4 ] ] ], 'ys_mcp_content_bad_image' ],
		'list 超過筆數'               => [ [ [ 'op' => 'update', 'uid' => 'e1', 'data' => [ 'tags' => [ 'a', 'b', 'c', 'd' ] ] ] ], 'ys_mcp_content_too_long' ],
		'list 給物件'                => [ [ [ 'op' => 'update', 'uid' => 'e1', 'data' => [ 'tags' => [ 'k' => 'v' ] ] ] ], 'ys_mcp_content_type_error' ],
		'object 未宣告的子鍵'           => [ [ [ 'op' => 'update', 'uid' => 'e1', 'data' => [ 'box' => [ 'z' => 1 ] ] ] ], 'ys_mcp_content_undeclared_field' ],
		'樣式格式不對（pattern）'         => [ [ [ 'op' => 'update', 'uid' => 'e1', 'style' => [ 'color' => 'red' ] ] ], 'ys_mcp_content_type_error' ],
		'map 鍵格式不對'              => [ [ [ 'op' => 'update', 'uid' => 'e1', 'style' => [ 'el' => [ 'Bad Key' => [ 'fs' => '1px' ] ] ] ] ], 'ys_mcp_content_type_error' ],
		'uid 找不到'                 => [ [ [ 'op' => 'update', 'uid' => 'zz', 'data' => [ 'title' => 'x' ] ] ], 'ys_mcp_content_uid_not_found' ],
		'新增沒有的型別'                => [ [ [ 'op' => 'insert', 'type' => 'nope' ] ], 'ys_mcp_content_undeclared_type' ],
		'新增舊型別'                  => [ [ [ 'op' => 'insert', 'type' => 'legacy' ] ], 'ys_mcp_content_not_insertable' ],
		'move 沒給位置'               => [ [ [ 'op' => 'move', 'uid' => 'e1' ] ], 'ys_mcp_content_no_target' ],
		'位置給兩個'                  => [ [ [ 'op' => 'insert', 'type' => 'note', 'position' => 0, 'after_uid' => 'e1' ] ], 'ys_mcp_content_bad_target' ],
		'position 超出'             => [ [ [ 'op' => 'insert', 'type' => 'note', 'position' => 9 ] ], 'ys_mcp_content_bad_target' ],
		'update 沒給 data／style'     => [ [ [ 'op' => 'update', 'uid' => 'e1' ] ], 'ys_mcp_content_nothing' ],
		'ops 空的'                  => [ [], 'ys_mcp_content_no_ops' ],
		'ops 超過 50'               => [ array_fill( 0, 51, [ 'op' => 'move', 'uid' => 'e1', 'position' => 0 ] ), 'ys_mcp_content_too_many_ops' ],
		'同一次引用已刪掉的區塊'            => [ [ [ 'op' => 'delete', 'uid' => 'e1' ], [ 'op' => 'update', 'uid' => 'e1', 'data' => [ 'title' => 'x' ] ] ], 'ys_mcp_content_uid_not_found' ],
	];
	foreach ( $ct_cases as $ct_label => $ct_case ) {
		$ct_try( '[4] ' . $ct_label . ' → ' . $ct_case[1], static fn() => $ct_err( $ct_case[0], $ct_case[1], $ct_p4 ) );
	}
	$ct_try( '[4] 上面的錯誤都沒有寫入、沒有備份', static fn(): bool => $ct_raw4 === $ct_raw( $ct_p4 ) && 0 === $ct_bk_count( $ct_p4 ) );
	$ct_p5 = $ct_post( 'json-mismatch' );
	update_post_meta( $ct_p5, '_ysmcp03_blocks', [ [ 'id' => 'x', 'type' => 'note', 'data' => [ 'text' => 'x' ] ] ] );
	$ct_try( '[4] 宣告 json、存的是序列化 → format_mismatch', static fn(): bool => 'ys_mcp_content_format_mismatch' === $ct_code( $ct_get( $ct_p5, [ 'model' => 'ysmcp03-json' ] ) ) );
	$ct_p6 = $ct_post( 'json-rows' );
	add_post_meta( $ct_p6, '_ysmcp03_blocks', '[]' );
	add_post_meta( $ct_p6, '_ysmcp03_blocks', '[]' );
	$ct_try( '[4] 同一個 meta 有兩列 → multiple_rows', static fn(): bool => 'ys_mcp_content_multiple_rows' === $ct_code( $ct_get( $ct_p6, [ 'model' => 'ysmcp03-json' ] ) ) );

	// ═══════════════ 5. ops 語意 ═══════════════
	$ct_p7 = $ct_post( 'json-ops' );
	update_post_meta( $ct_p7, '_ysmcp03_blocks', wp_slash( '[{"id":"o1","type":"hero","data":{"title":"一","box":{"x":"a","y":1},"tags":["p","q"]},"style":{"cols":{"d":3}}},{"id":"o2","type":"note","data":{"text":"二"},"style":{}},{"id":"o3","type":"note","data":{"text":"三"},"style":{}}]' ) );
	$ct_try(
		'[5] insert（position 0、帶預設值）、insert after_uid、move before_uid、delete、null 刪欄位、object 合併、list 整份取代',
		static function () use ( $ct_p7, $ct_upd, $ct_get, $ct_why ) {
			$r = $ct_upd(
				$ct_p7,
				[
					[ 'op' => 'insert', 'type' => 'hero', 'position' => 0, 'data' => [ 'title' => '新' ] ],
					[ 'op' => 'insert', 'type' => 'note', 'after_uid' => 'o2', 'data' => [ 'text' => '插' ] ],
					[ 'op' => 'move', 'uid' => 'o3', 'before_uid' => 'o1' ],
					[ 'op' => 'delete', 'uid' => 'o2' ],
					[ 'op' => 'update', 'uid' => 'o1', 'data' => [ 'title' => null, 'box' => [ 'y' => 2 ], 'tags' => [ 'z' ] ], 'style' => [ 'cols' => [ 'd' => null ] ] ],
				],
				[ 'model' => 'ysmcp03-json' ]
			);
			if ( is_wp_error( $r ) ) {
				return $ct_why( $r );
			}
			$g     = $ct_get( $ct_p7, [ 'model' => 'ysmcp03-json' ] );
			$items = $g['items'];
			$types = array_column( $items, 'type' );
			$new   = $items[0];
			$o1    = $items[2];
			$ok    = [ 'hero', 'note', 'hero', 'note' ] === $types
				&& '新' === $new['data']['title'] && 1 === $new['data']['count'] && '#ffffff' === $new['style']['color'] && '' !== $new['uid'] && ! in_array( $new['uid'], [ 'o1', 'o2', 'o3' ], true )
				&& 'o3' === $items[1]['uid'] && 'o1' === $o1['uid'] && '插' === $items[3]['data']['text']
				&& ! array_key_exists( 'title', $o1['data'] ) && [ 'x' => 'a', 'y' => 2 ] === $o1['data']['box'] && [ 'z' ] === $o1['data']['tags']
				&& '{}' === (string) wp_json_encode( $o1['style']['cols'] );
			return $ok ? true : $ct_why( $items );
		}
	);
	$ct_try(
		'[5] 改成一樣的值：驗證回 unchanged（不開單）、執行回 unchanged、不寫入、不存備份',
		static function () use ( $ct_p7, $ct_get, $ct_raw, $ct_bk_count, $ct_code ): bool {
			$g      = $ct_get( $ct_p7, [ 'model' => 'ysmcp03-json' ] );
			$raw    = $ct_raw( $ct_p7 );
			$before = $ct_bk_count( $ct_p7 );
			$in     = [ 'post_id' => $ct_p7, 'model' => 'ysmcp03-json', 'expected_hash' => $g['content_hash'], 'ops' => [ [ 'op' => 'update', 'uid' => $g['items'][1]['uid'], 'data' => [ 'text' => '三' ] ] ] ];
			$r      = YSContentTools::update( $in );
			return 'ys_mcp_content_unchanged' === $ct_code( YSContentTools::validate_update( $in ) ) && is_array( $r ) && true === ( $r['unchanged'] ?? false ) && $raw === $ct_raw( $ct_p7 ) && $before === $ct_bk_count( $ct_p7 );
		}
	);
	$ct_try(
		'[5] 依 schema 清理（模型沒有 sanitize）：text 去標籤並列警示、richtext 留 <p>',
		static function () use ( $ct_p7, $ct_get, $ct_why ) {
			$g = $ct_get( $ct_p7, [ 'model' => 'ysmcp03-json' ] );
			// 0.3.0-beta.9 起不安全的 HTML（<script>）拒收、不靠清理拿掉（下一項），這裡改用 wp_kses_post 不收、但不算不安全的 <marquee> 示範清理。
			$r = YSContentTools::update( [ 'post_id' => $ct_p7, 'model' => 'ysmcp03-json', 'expected_hash' => $g['content_hash'], 'ops' => [ [ 'op' => 'update', 'uid' => 'o1', 'data' => [ 'title' => '<b>粗</b>', 'body' => '<p>段</p><marquee>x</marquee>' ] ] ] ] );
			if ( is_wp_error( $r ) ) {
				return $ct_why( $r );
			}
			$after = $ct_get( $ct_p7, [ 'model' => 'ysmcp03-json', 'uids' => [ 'o1' ] ] );
			$o1    = $after['items'][0]['data'];
			$warn  = implode( ' ', $r['warnings'] ?? [] );
			return '粗' === $o1['title'] && '<p>段</p>x' === $o1['body'] && false !== strpos( $warn, 'data.title' ) && false !== strpos( $warn, 'data.body' ) ? true : $ct_why( [ $o1, $warn ] );
		}
	);
	$ct_try(
		'[5] 不安全的 HTML（richtext 裡的 <script>）拒收 ys_mcp_unsafe_html、資料沒動（0.3.0-beta.9 起拒收，不靠 wp_kses_post 偷偷拿掉）',
		static function () use ( $ct_p7, $ct_get, $ct_why ) {
			$g     = $ct_get( $ct_p7, [ 'model' => 'ysmcp03-json' ] );
			$r     = YSContentTools::update( [ 'post_id' => $ct_p7, 'model' => 'ysmcp03-json', 'expected_hash' => $g['content_hash'], 'ops' => [ [ 'op' => 'update', 'uid' => 'o1', 'data' => [ 'body' => '<p>段</p><script>x</script>' ] ] ] ] );
			$after = $ct_get( $ct_p7, [ 'model' => 'ysmcp03-json' ] );
			return is_wp_error( $r ) && 'ys_mcp_unsafe_html' === $r->get_error_code() && $after['content_hash'] === $g['content_hash'] ? true : $ct_why( [ is_wp_error( $r ) ? $r->get_error_code() : $r, $after['content_hash'] ?? null ] );
		}
	);

	// ═══════════════ 6. 核准 ═══════════════
	$ct_pub  = $ct_post( 'json-pub', 'publish' );
	$ct_pend = $ct_post( 'json-pending', 'pending' );
	$ct_priv = $ct_post( 'json-private', 'private' );
	foreach ( [ $ct_pub, $ct_pend, $ct_priv ] as $ct_id ) {
		update_post_meta( $ct_id, '_ysmcp03_blocks', wp_slash( '[{"id":"k1","type":"note","data":{"text":"x"},"style":{}},{"id":"k2","type":"hero","data":{"title":"y"},"style":{}}]' ) );
	}
	$ct_aw = static fn( int $id, array $ops ): bool => YSContentTools::update_approval_when( [ 'post_id' => $id, 'ops' => $ops ] );
	$ct_up = [ [ 'op' => 'update', 'uid' => 'k1', 'data' => [ 'text' => 'z' ] ] ];
	$ct_try(
		'[6] approval_when：草稿、待審不用；已發佈、私密、有 delete、找不到文章都要；restore 一律要',
		static fn(): bool => false === $ct_aw( $ct_p7, $ct_up ) && false === $ct_aw( $ct_pend, $ct_up ) && true === $ct_aw( $ct_pub, $ct_up ) && true === $ct_aw( $ct_priv, $ct_up )
			&& true === $ct_aw( $ct_p7, [ [ 'op' => 'delete', 'uid' => 'o1' ] ] ) && true === $ct_aw( 999999999, $ct_up ) && true === YSContentTools::restore_approval_when( [] )
	);
	$ct_try(
		'[6] 核准單預覽：摘要、改前改後、長欄位截短、刪除列紅色、已發佈警示',
		static function () use ( $ct_pub, $ct_get, $ct_why ) {
			$g = $ct_get( $ct_pub, [ 'model' => 'ysmcp03-json' ] );
			$p = YSContentTools::preview_update(
				[
					'post_id'       => $ct_pub,
					'model'         => 'ysmcp03-json',
					'expected_hash' => $g['content_hash'],
					'ops'           => [
						[ 'op' => 'update', 'uid' => 'k2', 'data' => [ 'body' => str_repeat( '很長的內容', 100 ) ] ],
						[ 'op' => 'delete', 'uid' => 'k1' ],
					],
				]
			);
			if ( is_wp_error( $p ) ) {
				return $ct_why( $p );
			}
			$text   = (string) wp_json_encode( $p, JSON_UNESCAPED_UNICODE );
			$tones  = array_column( $p['rows'], 'tone' );
			$normal = \YangSheep\MCP\Approvals\YSApprovalPreview::normalize( $p );
			return '' !== $p['summary'] && false !== strpos( $text, 'data.body：（無） → 很長的內容' ) && false !== strpos( $text, '…（共 500 字）' )
				&& in_array( 'danger', $tones, true ) && false !== strpos( implode( ' ', $p['warnings'] ), '已發佈' ) && is_array( $normal ) && '' === $normal['error'] ? true : $text;
		}
	);
	$ct_ab_update  = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'ys-mcp/content-update' ) : null;
	$ct_ab_restore = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'ys-mcp/content-restore' ) : null;
	if ( ! $ct_ab_update instanceof \WP_Ability ) {
		$ct_skipped( '[6] 工具註冊、YSToolCaller 完整流程', '這個程序裡 content 工具包沒有註冊（Abilities 早於測試的 filter 初始化，而且站上沒有其他模型）' );
	} else {
		$ct_try(
			'[6] 工具註冊：risk、meta（validate、preview、approval_when）、不是 always_approval',
			static function () use ( $ct_ab_update, $ct_ab_restore ): bool {
				return 'write' === $ct_ab_update->get_meta_item( 'ys_risk' ) && is_callable( $ct_ab_update->get_meta_item( 'ys_approval_when' ) ) && is_callable( $ct_ab_update->get_meta_item( 'ys_validate' ) )
					&& is_callable( $ct_ab_update->get_meta_item( 'ys_preview' ) ) && false === $ct_ab_update->get_meta_item( 'ys_always_approval' )
					&& $ct_ab_restore instanceof \WP_Ability && 'write' === $ct_ab_restore->get_meta_item( 'ys_risk' )
					&& 'read' === wp_get_ability( 'ys-mcp/content-get' )->get_meta_item( 'ys_risk' ) && 'read' === wp_get_ability( 'ys-mcp/content-models-list' )->get_meta_item( 'ys_risk' );
			}
		);
		$ct_try(
			'[6] YSToolCaller::conditional_approval 跟 approval_when 一致',
			static fn(): bool => true === YSToolCaller::conditional_approval( $ct_ab_update, [ 'post_id' => $ct_pub, 'ops' => $ct_up ] ) && false === YSToolCaller::conditional_approval( $ct_ab_update, [ 'post_id' => $ct_p7, 'ops' => $ct_up ] )
				&& true === YSToolCaller::conditional_approval( $ct_ab_restore, [ 'post_id' => $ct_p7 ] )
		);
		// 完整流程：代理綁目前的管理員，授權設「自動」，靠 approval_when 強制開單。
		$ct_made = YSAgentRepository::create( [ 'name' => 'ysmcp03-agent', 'user_id' => $ct_admin ], $ct_admin );
		if ( is_wp_error( $ct_made ) ) {
			$ct_skipped( '[6] YSToolCaller 完整流程', '建立測試代理失敗：' . $ct_made->get_error_message() );
		} else {
			$ct_created['agent'] = (int) $ct_made[0];
			YSGrantRepository::replace(
				$ct_created['agent'],
				[
					'ys-mcp/content-get'     => 'auto',
					'ys-mcp/content-update'  => 'auto',
					'ys-mcp/content-restore' => 'auto',
					'ys-mcp/post-update'     => 'auto',
				]
			);
			YSRequestContext::set( YSAgentRepository::find( $ct_created['agent'] ), '127.0.0.1' );
			$ct_names = array_column( YSToolCatalog::list_tools(), 'name' );
			if ( ! in_array( 'ys-mcp__content-update', $ct_names, true ) ) {
				$ct_skipped( '[6] YSToolCaller 完整流程', '管理員的權限上限不含 content-update（站上的存取政策）' );
			} else {
				$ct_call = static function ( int $rpc, string $tool, array $args ): array {
					$res  = YSToolCaller::call( $rpc, [ 'name' => 'ys-mcp__' . $tool, 'arguments' => $args ] );
					$text = (string) ( $res['result']['content'][0]['text'] ?? '' );
					preg_match( '/核准單 #(\d+)/u', $text, $m );
					return [
						'error'    => true === ( $res['result']['isError'] ?? null ),
						'text'     => $text,
						'approval' => isset( $m[1] ) ? (int) $m[1] : 0,
						'data'     => $res['result']['structuredContent'] ?? null,
					];
				};
				$ct_try(
					'[6] 草稿、沒有 delete：授權自動 → 直接寫入',
					static function () use ( $ct_call, $ct_p7, $ct_get ) {
						$g = $ct_get( $ct_p7, [ 'model' => 'ysmcp03-json' ] );
						$r = $ct_call( 101, 'content-update', [ 'post_id' => $ct_p7, 'model' => 'ysmcp03-json', 'expected_hash' => $g['content_hash'], 'ops' => [ [ 'op' => 'update', 'uid' => 'o1', 'data' => [ 'title' => '自動' ] ] ] ] );
						return ! $r['error'] && 0 === $r['approval'] ? true : $r['text'];
					}
				);
				$ct_try(
					'[6] 草稿有 delete：開核准單、沒寫入；核准後帶單號重送才刪',
					static function () use ( $ct_call, $ct_p7, $ct_get, $ct_raw, $ct_admin ) {
						$g    = $ct_get( $ct_p7, [ 'model' => 'ysmcp03-json' ] );
						$raw  = $ct_raw( $ct_p7 );
						$uid  = $g['items'][3]['uid'];
						$args = [ 'post_id' => $ct_p7, 'model' => 'ysmcp03-json', 'expected_hash' => $g['content_hash'], 'ops' => [ [ 'op' => 'delete', 'uid' => $uid ] ] ];
						$r1   = $ct_call( 102, 'content-update', $args );
						if ( ! $r1['error'] || $r1['approval'] <= 0 || $raw !== $ct_raw( $ct_p7 ) ) {
							return '沒有開單：' . $r1['text'];
						}
						$row = YSApprovalRepository::find( $r1['approval'] );
						if ( ! is_array( $row ) || '' === (string) $row['human_preview'] || false === strpos( (string) $row['human_preview'], 'danger' ) ) {
							return '核准單沒有預覽或沒有紅色列';
						}
						YSApprovalRepository::approve( $r1['approval'], $ct_admin, 24 );
						$r2 = $ct_call( 103, 'content-update', $args + [ YSToolCatalog::APPROVAL_ARG => $r1['approval'] ] );
						$g2 = $ct_get( $ct_p7, [ 'model' => 'ysmcp03-json' ] );
						return ! $r2['error'] && 3 === $g2['count'] && ! in_array( $uid, array_column( $g2['items'], 'uid' ), true ) ? true : $r2['text'];
					}
				);
				$ct_try(
					'[6] 已發佈的文章：單純 update 也開核准單',
					static function () use ( $ct_call, $ct_pub, $ct_get, $ct_raw ) {
						$g   = $ct_get( $ct_pub, [ 'model' => 'ysmcp03-json' ] );
						$raw = $ct_raw( $ct_pub );
						$r   = $ct_call( 104, 'content-update', [ 'post_id' => $ct_pub, 'model' => 'ysmcp03-json', 'expected_hash' => $g['content_hash'], 'ops' => [ [ 'op' => 'update', 'uid' => 'k1', 'data' => [ 'text' => '發佈後改' ] ] ] ] );
						return $r['error'] && $r['approval'] > 0 && $raw === $ct_raw( $ct_pub ) ? true : $r['text'];
					}
				);
				$ct_try(
					'[6] content-restore 在草稿也開核准單',
					static function () use ( $ct_call, $ct_p7, $ct_get ) {
						$g = $ct_get( $ct_p7, [ 'model' => 'ysmcp03-json' ] );
						$r = $ct_call( 105, 'content-restore', [ 'post_id' => $ct_p7, 'model' => 'ysmcp03-json', 'expected_hash' => $g['content_hash'], 'backup_id' => (int) ( $g['backups'][0]['backup_id'] ?? 0 ) ] );
						return $r['error'] && $r['approval'] > 0 ? true : $r['text'];
					}
				);
				$ct_try(
					'[6] content-restore 沒給 backup_id：輸入檢查就擋下、不開核准單（核准一定綁定確切的備份）',
					static function () use ( $ct_call, $ct_p7, $ct_get ) {
						$g = $ct_get( $ct_p7, [ 'model' => 'ysmcp03-json' ] );
						$r = $ct_call( 108, 'content-restore', [ 'post_id' => $ct_p7, 'model' => 'ysmcp03-json', 'expected_hash' => $g['content_hash'] ] );
						return $r['error'] && 0 === $r['approval'] ? true : $r['text'];
					}
				);
				if ( in_array( 'ys-mcp__post-update', $ct_names, true ) ) {
					$ct_try(
						'[6] post-update 把已發佈的文章改成草稿（授權自動）：開核准單、狀態沒變',
						static function () use ( $ct_call, $ct_post ) {
							$id = $ct_post( 'pu-flow', 'publish', 'post' );
							$r  = $ct_call( 109, 'post-update', [ 'post_id' => $id, 'status' => 'draft' ] );
							return $r['error'] && $r['approval'] > 0 && 'publish' === get_post_status( $id ) ? true : $r['text'] . ' / 狀態 ' . get_post_status( $id );
						}
					);
				} else {
					$ct_skipped( '[6] post-update 改狀態的核准流程', '管理員的權限上限不含 post-update' );
				}
				$ct_try(
					'[6] 驗證不過（未宣告欄位）不開單',
					static function () use ( $ct_call, $ct_pub, $ct_get ) {
						$g = $ct_get( $ct_pub, [ 'model' => 'ysmcp03-json' ] );
						$r = $ct_call( 106, 'content-update', [ 'post_id' => $ct_pub, 'model' => 'ysmcp03-json', 'expected_hash' => $g['content_hash'], 'ops' => [ [ 'op' => 'update', 'uid' => 'k1', 'data' => [ 'nope' => 'x' ] ] ] ] );
						return $r['error'] && 0 === $r['approval'] && false !== strpos( $r['text'], 'nope' ) ? true : $r['text'];
					}
				);
			}
			YSRequestContext::clear();
			wp_set_current_user( $ct_admin );
		}
	}

	// ═══════════════ 7. 讀回與還原 ═══════════════
	$ct_try(
		'[7] 讀回不符（別的外掛在存檔時改值）→ 寫回原字串、丟掉這次的備份、回 readback_mismatch',
		static function () use ( $ct_pend, $ct_get, $ct_raw, $ct_bk_count, $ct_code ) {
			$g      = $ct_get( $ct_pend, [ 'model' => 'ysmcp03-json' ] );
			$raw    = $ct_raw( $ct_pend );
			$before = $ct_bk_count( $ct_pend );
			$hack   = static fn( $v ) => is_string( $v ) ? str_replace( 'ysmcp03-tamper-before', 'ysmcp03-tamper-after', $v ) : $v;
			add_filter( 'sanitize_post_meta__ysmcp03_blocks', $hack );
			$r = YSContentTools::update( [ 'post_id' => $ct_pend, 'model' => 'ysmcp03-json', 'expected_hash' => $g['content_hash'], 'ops' => [ [ 'op' => 'update', 'uid' => 'k1', 'data' => [ 'text' => 'ysmcp03-tamper-before' ] ] ] ] );
			remove_filter( 'sanitize_post_meta__ysmcp03_blocks', $hack );
			return 'ys_mcp_content_readback_mismatch' === $ct_code( $r ) && $raw === $ct_raw( $ct_pend ) && $before === $ct_bk_count( $ct_pend ) && false !== strpos( $r->get_error_message(), '已寫回' ) ? true : $ct_code( $r );
		}
	);
	$ct_try(
		'[7] 渲染檢查拋例外 → 寫回原字串、回 render_failed；正常時回 render_check.ok',
		static function () use ( $ct_pend, $ct_get, $ct_raw, $ct_code, &$ct_render_throw, $ct_why ) {
			$g               = $ct_get( $ct_pend, [ 'model' => 'ysmcp03-json' ] );
			$raw             = $ct_raw( $ct_pend );
			$in              = [ 'post_id' => $ct_pend, 'model' => 'ysmcp03-json', 'expected_hash' => $g['content_hash'], 'ops' => [ [ 'op' => 'update', 'uid' => 'k1', 'data' => [ 'text' => '渲染' ] ] ] ];
			$ct_render_throw = true;
			$bad             = YSContentTools::update( $in );
			$ct_render_throw = false;
			$same            = $raw === $ct_raw( $ct_pend );
			$good            = YSContentTools::update( $in );
			return 'ys_mcp_content_render_failed' === $ct_code( $bad ) && $same && is_array( $good ) && true === ( $good['render_check']['ok'] ?? null ) ? true : $ct_why( $good );
		}
	);
	$ct_try(
		'[7] 指定 backup_id 還原、還原後再還原回來（備份會標 restored_at）',
		static function () use ( $ct_pend, $ct_get, $ct_raw, $ct_why ) {
			$list = YSContentBackups::list_for( $ct_pend, 'ysmcp03-json', 5 );
			if ( [] === $list ) {
				return '這篇沒有備份';
			}
			$g    = $ct_get( $ct_pend, [ 'model' => 'ysmcp03-json' ] );
			$now  = $ct_raw( $ct_pend );
			$bid  = (int) $list[0]['backup_id'];
			$want = (string) YSContentBackups::find( $bid, $ct_pend, 'ysmcp03-json' )['raw_value'];
			$r    = YSContentTools::restore( [ 'post_id' => $ct_pend, 'model' => 'ysmcp03-json', 'expected_hash' => $g['content_hash'], 'backup_id' => $bid ] );
			if ( is_wp_error( $r ) ) {
				return $ct_why( $r );
			}
			$first = $want === $ct_raw( $ct_pend ) && true === $r['byte_identical'] && $want !== $now;
			$back  = YSContentTools::restore( [ 'post_id' => $ct_pend, 'model' => 'ysmcp03-json', 'expected_hash' => $r['content_hash'], 'backup_id' => (int) $r['backup_id'] ] );
			$row   = YSContentBackups::find( $bid, $ct_pend, 'ysmcp03-json' );
			return $first && is_array( $back ) && $now === $ct_raw( $ct_pend ) && null !== $row['restored_at'] ? true : $ct_why( [ $first, $back ] );
		}
	);
	$ct_try(
		'[7] 原本沒有 meta：新增後還原＝刪掉 meta；別篇的備份編號不收',
		static function () use ( $ct_post, $ct_get, $ct_code, $ct_p1, $ct_why ) {
			$id = $ct_post( 'json-empty' );
			$g  = $ct_get( $id, [ 'model' => 'ysmcp03-json' ] );
			$r  = YSContentTools::update( [ 'post_id' => $id, 'model' => 'ysmcp03-json', 'expected_hash' => $g['content_hash'], 'ops' => [ [ 'op' => 'insert', 'type' => 'note', 'data' => [ 'text' => '新內容' ] ] ] ] );
			if ( is_wp_error( $r ) ) {
				return $ct_why( $r );
			}
			$other = YSContentBackups::list_for( $ct_p1, 'ysmcp03-json', 1 );
			$wrong = YSContentTools::validate_restore( [ 'post_id' => $id, 'model' => 'ysmcp03-json', 'expected_hash' => $r['content_hash'], 'backup_id' => (int) ( $other[0]['backup_id'] ?? 999999999 ) ] );
			$back  = YSContentTools::restore( [ 'post_id' => $id, 'model' => 'ysmcp03-json', 'expected_hash' => $r['content_hash'], 'backup_id' => (int) $r['backup_id'] ] );
			return 'ys_mcp_content_no_backup' === $ct_code( $wrong ) && is_array( $back ) && false === YSContentStore::read_raw( $id, '_ysmcp03_blocks' )['exists'] && md5( '' ) === $back['content_hash'] ? true : $ct_why( $back );
		}
	);
	$ct_try(
		'[7] 還原成跟現在一樣的備份 → 驗證回 unchanged（不開單）',
		static function () use ( $ct_p3, $ct_get, $ct_code, $ct_raw ) {
			$g   = $ct_get( $ct_p3, [ 'model' => 'ysmcp03-ser' ] );
			$now = $ct_raw( $ct_p3, '_ysmcp03_ser' );
			$bid = 0;
			foreach ( YSContentBackups::list_for( $ct_p3, 'ysmcp03-ser', 20 ) as $row ) {
				if ( $now === (string) YSContentBackups::find( (int) $row['backup_id'], $ct_p3, 'ysmcp03-ser' )['raw_value'] ) {
					$bid = (int) $row['backup_id'];
				}
			}
			if ( 0 === $bid ) {
				return '找不到跟現在一樣的備份';
			}
			$code = $ct_code( YSContentTools::validate_restore( [ 'post_id' => $ct_p3, 'model' => 'ysmcp03-ser', 'expected_hash' => $g['content_hash'], 'backup_id' => $bid ] ) );
			return 'ys_mcp_content_unchanged' === $code ? true : $code;
		}
	);
	$ct_try(
		'[7] 垃圾桶裡的文章不改',
		static function () use ( $ct_post, $ct_code ): bool {
			$id = $ct_post( 'json-trash' );
			wp_trash_post( $id );
			return 'ys_mcp_post_trashed' === $ct_code( YSContentTools::update( [ 'post_id' => $id, 'model' => 'ysmcp03-json', 'expected_hash' => md5( '' ), 'ops' => [ [ 'op' => 'insert', 'type' => 'note' ] ] ] ) );
		}
	);

	// ═══════════════ 8. 權限與不公開類型 ═══════════════
	$ct_sub = (int) wp_insert_user( [ 'user_login' => 'ysmcp03-sub', 'user_pass' => wp_generate_password( 24 ), 'user_email' => 'ysmcp03-sub@example.invalid', 'role' => 'subscriber' ] );
	if ( $ct_sub > 0 ) {
		$ct_created['users'][] = $ct_sub;
		wp_set_current_user( $ct_sub );
		$ct_try(
			'[8] 訂閱者：草稿、已發佈的都讀不到（content-get 跟 post-get 一樣要 edit_post）、也改不了',
			static fn(): bool => 'ys_mcp_forbidden' === $ct_code( YSContentTools::can_read( [ 'post_id' => $ct_p1, 'model' => 'ysmcp03-json' ] ) )
				&& 'ys_mcp_forbidden' === $ct_code( YSContentTools::can_edit( [ 'post_id' => $ct_p1, 'model' => 'ysmcp03-json' ] ) )
				&& 'ys_mcp_forbidden' === $ct_code( YSContentTools::can_read( [ 'post_id' => $ct_pub, 'model' => 'ysmcp03-json' ] ) )
				&& 'ys_mcp_forbidden' === $ct_code( YSContentTools::can_edit( [ 'post_id' => $ct_pub, 'model' => 'ysmcp03-json' ] ) )
				&& 'ys_mcp_forbidden' === $ct_code( YSContentTools::can_list( [] ) )
		);
		wp_set_current_user( $ct_admin );
	} else {
		$ct_skipped( '[8] 訂閱者權限', '建立測試帳號失敗' );
	}
	$ct_hidden = $ct_post( 'hidden', 'draft', 'ysmcp03_hidden' );
	update_post_meta( $ct_hidden, '_ysmcp03_blocks', wp_slash( '[{"id":"h1","type":"note","data":{"text":"個資"},"style":{}}]' ) );
	$ct_try(
		'[8] 不公開類型：get、update、權限檢查都當找不到（管理員也一樣）',
		static fn(): bool => YSPostTools::is_restricted_type( 'ysmcp03_hidden' ) && 'ys_mcp_content_not_found' === $ct_code( $ct_get( $ct_hidden, [ 'model' => 'ysmcp03-json' ] ) )
			&& 'ys_mcp_content_not_found' === $ct_code( YSContentTools::can_read( [ 'post_id' => $ct_hidden ] ) )
			&& 'ys_mcp_content_not_found' === $ct_code( YSContentTools::update( [ 'post_id' => $ct_hidden, 'model' => 'ysmcp03-json', 'expected_hash' => md5( '' ), 'ops' => [ [ 'op' => 'delete', 'uid' => 'h1' ] ] ] ) )
	);
	$ct_try( '[8] 交易類型（shop_order）一律不開放', static fn(): bool => YSPostTools::is_transaction_type( 'shop_order' ) && [] === YSContentModels::for_post_type( 'shop_order' ) );
	$ct_plain = $ct_post( 'plain', 'draft', 'post' );
	$ct_try( '[8] 沒有模型的類型（post、附件）→ no_model', static fn(): bool => 'ys_mcp_content_no_model' === $ct_code( $ct_get( $ct_plain ) ) && 'ys_mcp_content_no_model' === $ct_code( $ct_get( $ct_att ) ) );

	// ═══════════════ 9. 權限上限預設組合 ═══════════════
	if ( ! $ct_ab_update instanceof \WP_Ability ) {
		$ct_skipped( '[9] 預設組合', '工具沒有註冊' );
	} else {
		$ct_try(
			'[9] 唯讀含 list、get，不含 update、restore；內容編輯、全部含四個；SEO、商店不含寫入',
			static function () use ( $ct_ab_update, $ct_ab_restore ): bool {
				$list = wp_get_ability( 'ys-mcp/content-models-list' );
				$get  = wp_get_ability( 'ys-mcp/content-get' );
				$ok   = YSToolScope::preset_matches( 'read', $list ) && YSToolScope::preset_matches( 'read', $get )
					&& ! YSToolScope::preset_matches( 'read', $ct_ab_update ) && ! YSToolScope::preset_matches( 'read', $ct_ab_restore );
				foreach ( [ 'content', 'all' ] as $preset ) {
					foreach ( [ $list, $get, $ct_ab_update, $ct_ab_restore ] as $ability ) {
						$ok = $ok && YSToolScope::preset_matches( $preset, $ability );
					}
				}
				return $ok && ! YSToolScope::preset_matches( 'seo', $ct_ab_update ) && ! YSToolScope::preset_matches( 'store', $ct_ab_update ) && YSToolScope::FAMILY_CONTENT === YSToolScope::family( $ct_ab_restore );
			}
		);
	}

	// ═══════════════ 10. ys-product-builder 模型（外掛 1.32.0 起用 ys_mcp_register 自己註冊） ═══════════════
	$ct_pb_slug = 'ys-product-builder';
	if ( ! post_type_exists( 'ys_product' ) || ! class_exists( '\YangSheep\ProductBuilder\Admin\BuilderMetabox' ) ) {
		$ct_skipped( '[10] ys-product-builder 模型', 'ys-product-builder 沒有啟用' );
	} elseif ( ! YSModuleRegistrations::is_active( $ct_pb_slug ) ) {
		$ct_skipped( '[10] ys-product-builder 模型', 'ys-product-builder 沒有用 ys_mcp_register 註冊（1.31.0 以前的版本；要 1.32.0 以上）' );
	} else {
		$ct_builder = '\YangSheep\ProductBuilder\Admin\BuilderMetabox';
		$ct_pbm     = YSContentModels::get( $ct_pb_slug );
		$ct_try(
			'[10] 註冊：模組 ys-product-builder 已註冊、模型帶 module、沒有被拒收的項目',
			static function () use ( $ct_pbm, $ct_pb_slug, $ct_why ) {
				$reg = YSModuleRegistrations::module( $ct_pb_slug );
				if ( ! is_array( $reg ) || ! is_array( $ct_pbm ) ) {
					return $ct_why( [ $reg, $ct_pbm ] );
				}
				return 'active' === $reg['status'] && isset( $reg['content_models'][ $ct_pb_slug ] ) && $ct_pb_slug === ( $ct_pbm['module'] ?? '' ) && [] === $reg['rejected'] ? true : $ct_why( $reg['rejected'] );
			}
		);
		$ct_try(
			'[10] 模型：ys_product、_ys_pb_blocks、php-serialized、不存 id；型別跟 block_schema() 一樣多；imgtext 不能新增；imgtext-left 有 buttons',
			static function () use ( $ct_pbm, $ct_builder ): bool {
				if ( ! is_array( $ct_pbm ) ) {
					return false;
				}
				$types = YSContentModels::types( $ct_pbm );
				return [ 'ys_product' ] === $ct_pbm['post_types'] && '_ys_pb_blocks' === $ct_pbm['meta_key'] && 'php-serialized' === $ct_pbm['format'] && '' === $ct_pbm['keys']['id']
					&& array_keys( $ct_builder::block_schema() ) === array_keys( $types ) && false === $types['imgtext']['insertable'] && isset( $types['imgtext-left']['fields']['buttons'] )
					&& 'richtext' === $types['hero-split']['fields']['title']['type'] && 'text' === $types['text']['fields']['title']['type'] && isset( $types['faq']['style']['el'] );
			}
		);
		// 用外掛自己的清理與存法建一篇（等同後台存檔的結果）。
		$ct_pb   = $ct_post( 'pb-1', 'draft', 'ys_product' );
		$ct_seed = $ct_builder::sanitize_blocks(
			[
				[ 'type' => 'hero-split', 'data' => [ 'eyebrow' => '小標', 'title' => '產品<br>名稱', 'subtitle' => '<p>副標</p>', 'image_id' => 0, 'buttons' => [ [ 'label' => '聯絡', 'url' => 'https://example.com/c', 'variant' => 'primary' ] ] ], 'style' => [ 'text_color' => '#FFFFFF' ] ],
				[ 'type' => 'feature', 'data' => [ 'head_title' => '特色', 'items' => [ [ 'title' => 'A', 'desc' => '甲' ], [ 'title' => 'B', 'desc' => '乙' ] ] ], 'style' => [ 'bg_color' => '#4E6278', 'cols' => [ 'd' => 4, 't' => 2, 'm' => 1 ] ] ],
				[ 'type' => 'faq', 'data' => [ 'head_title' => '問答', 'items' => [ [ 'q' => '問', 'a' => '答' ] ] ], 'style' => [] ],
			]
		);
		update_post_meta( $ct_pb, '_ys_pb_blocks', $ct_seed );
		$ct_pb_raw0 = $ct_raw( $ct_pb, '_ys_pb_blocks' );
		$ct_try(
			'[10] content-get：3 塊、型別、文字摘要、唯讀附帶卡片與系列欄位',
			static function () use ( $ct_pb, $ct_get, $ct_why ) {
				$g = $ct_get( $ct_pb );
				if ( is_wp_error( $g ) ) {
					return $ct_why( $g );
				}
				return 3 === $g['count'] && [ 'hero-split', 'feature', 'faq' ] === array_column( $g['items'], 'type' ) && false !== strpos( $g['items'][1]['text_preview'], '特色' )
					&& isset( $g['extras']['values']['card']['card_title'], $g['extras']['values']['series']['is_series'] ) && true === $g['extras']['readonly'] ? true : $ct_why( $g );
			}
		);
		$ct_try(
			'[10] update：不安全的 HTML（hero 標題的 <script>）拒收 ys_mcp_unsafe_html、資料沒動（0.3.0-beta.9 起拒收，不靠外掛的清理偷偷拿掉）',
			static function () use ( $ct_pb, $ct_get, $ct_raw, $ct_why ) {
				$g    = $ct_get( $ct_pb );
				$raw0 = $ct_raw( $ct_pb, '_ys_pb_blocks' );
				$r    = YSContentTools::update( [ 'post_id' => $ct_pb, 'expected_hash' => $g['content_hash'], 'ops' => [ [ 'op' => 'update', 'uid' => $g['items'][0]['uid'], 'data' => [ 'title' => 'ysmcp03 新標題<br><script>x</script>' ] ] ] ] );
				return is_wp_error( $r ) && 'ys_mcp_unsafe_html' === $r->get_error_code() && $raw0 === $ct_raw( $ct_pb, '_ys_pb_blocks' ) ? true : $ct_why( is_wp_error( $r ) ? $r : [ 'not_rejected' => $r ] );
			}
		);
		$ct_try(
			// 0.3.0-beta.9 起 <script> 改成拒收（上一項），清理示範改用外掛不收、但不算不安全的 <marquee>。
			'[10] update：外掛的清理生效（hero 標題保留 <br>、拿掉 <marquee>，列警示）、存成序列化、反斜線保留、等於外掛自己清理的結果、渲染檢查通過、前台渲染有新字',
			static function () use ( $ct_pb, $ct_get, $ct_raw, $ct_builder, $ct_why ) {
				$g   = $ct_get( $ct_pb );
				$uid = $g['items'][0]['uid'];
				$r   = YSContentTools::update(
					[
						'post_id'       => $ct_pb,
						'expected_hash' => $g['content_hash'],
						'ops'           => [ [ 'op' => 'update', 'uid' => $uid, 'data' => [ 'title' => 'ysmcp03 新標題<br><marquee>x</marquee>', 'eyebrow' => 'C:\\path' ] ] ],
					]
				);
				if ( is_wp_error( $r ) ) {
					return $ct_why( $r );
				}
				$raw    = $ct_raw( $ct_pb, '_ys_pb_blocks' );
				$blocks = unserialize( $raw, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
				$html   = \YangSheep\ProductBuilder\Frontend\BlockRenderer::render_all( $ct_pb );
				$ok     = is_serialized( $raw ) && 'ysmcp03 新標題<br>x' === $blocks[0]['data']['title'] && 'C:\\path' === $blocks[0]['data']['eyebrow']
					&& serialize( $ct_builder::sanitize_blocks( $blocks ) ) === $raw // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
					&& false !== strpos( implode( ' ', $r['warnings'] ?? [] ), 'data.title' ) && true === ( $r['render_check']['ok'] ?? null ) && false !== strpos( $html, 'ysmcp03 新標題' );
				return $ok ? true : $ct_why( [ $blocks[0]['data'], $r ] );
			}
		);
		$ct_try(
			'[10] insert cta（預設值照 builder.js）、move、delete；不認得的樣式鍵（overlay_color）拒收',
			static function () use ( $ct_pb, $ct_get, $ct_code, $ct_why ) {
				$g   = $ct_get( $ct_pb );
				$ids = array_column( $g['items'], 'uid' );
				$bad = YSContentTools::validate_update( [ 'post_id' => $ct_pb, 'expected_hash' => $g['content_hash'], 'ops' => [ [ 'op' => 'update', 'uid' => $ids[0], 'style' => [ 'overlay_color' => '#000000' ] ] ] ] );
				$r   = YSContentTools::update(
					[
						'post_id'       => $ct_pb,
						'expected_hash' => $g['content_hash'],
						'ops'           => [
							[ 'op' => 'insert', 'type' => 'cta', 'after_uid' => $ids[2], 'data' => [ 'head_title' => 'ysmcp03 CTA', 'buttons' => [ [ 'label' => '買', 'url' => '/buy', 'variant' => 'accent', 'target' => '_blank' ] ] ] ],
							[ 'op' => 'move', 'uid' => $ids[2], 'position' => 0 ],
							[ 'op' => 'delete', 'uid' => $ids[1] ],
						],
					]
				);
				if ( is_wp_error( $r ) ) {
					return $ct_why( $r );
				}
				$after = $ct_get( $ct_pb );
				$cta   = $after['items'][2];
				return 'ys_mcp_content_undeclared_field' === $ct_code( $bad ) && [ 'faq', 'hero-split', 'cta' ] === array_column( $after['items'], 'type' )
					&& '#F3F0EA' === $cta['style']['bg_color'] && '88px' === $cta['style']['padding_top'] && 'center' === $cta['style']['align'] && 'ysmcp03 CTA' === $cta['data']['head_title']
					&& '_blank' === $cta['data']['buttons'][0]['target'] && '' === $cta['data']['head_eyebrow'] ? true : $ct_why( $after['items'] );
			}
		);
		$ct_try(
			'[10] 沒動的區塊有清理不認得的樣式鍵：寫入時列警示（連帶拿掉）',
			static function () use ( $ct_pb, $ct_get, $ct_why ) {
				$blocks                             = get_post_meta( $ct_pb, '_ys_pb_blocks', true );
				$blocks[0]['style']['overlay_color'] = '#123456';
				update_post_meta( $ct_pb, '_ys_pb_blocks', wp_slash( $blocks ) );
				$g = $ct_get( $ct_pb );
				$p = YSContentTools::preview_update( [ 'post_id' => $ct_pb, 'expected_hash' => $g['content_hash'], 'ops' => [ [ 'op' => 'update', 'uid' => $g['items'][2]['uid'], 'data' => [ 'head_title' => 'ysmcp03 CTA2' ] ] ] ] );
				if ( is_wp_error( $p ) ) {
					return $ct_why( $p );
				}
				$warn = implode( ' ', $p['warnings'] );
				return false !== strpos( $warn, 'style.overlay_color（拿掉）' ) && false !== strpos( $warn, '第 1 塊' ) ? true : $warn;
			}
		);
		$ct_try(
			'[10] 還原到最早的備份：逐位元組回到外掛自己存的字串',
			static function () use ( $ct_pb, $ct_get, $ct_raw, $ct_pb_raw0, $ct_pb_slug, $ct_why ) {
				$list = YSContentBackups::list_for( $ct_pb, $ct_pb_slug, 20 );
				$g    = $ct_get( $ct_pb );
				$r    = YSContentTools::restore( [ 'post_id' => $ct_pb, 'expected_hash' => $g['content_hash'], 'backup_id' => (int) end( $list )['backup_id'] ] );
				if ( is_wp_error( $r ) ) {
					return $ct_why( $r );
				}
				return $ct_pb_raw0 === $ct_raw( $ct_pb, '_ys_pb_blocks' ) && true === $r['byte_identical'] ? true : $ct_why( $r );
			}
		);
		$ct_try(
			'[10] filter 宣告同代稱或同類型＋meta 時，註冊的模型優先（同代稱的不採用；同類型＋meta 的沒有可用類型）',
			static function () use ( $ct_pb_slug ): bool {
				$own = static function ( $models ) use ( $ct_pb_slug ) {
					$models['pb-own']    = [ 'post_types' => [ 'ys_product' ], 'meta_key' => '_ys_pb_blocks', 'format' => 'php-serialized', 'schema' => [ 'text' => [ 'fields' => [ 'title' => 'text' ] ] ] ];
					$models[ $ct_pb_slug ] = [ 'post_types' => [ 'post' ], 'meta_key' => '_ysmcp03_pb_spoof', 'format' => 'json', 'schema' => [ 'text' => [ 'fields' => [ 'title' => 'text' ] ] ] ];
					return $models;
				};
				add_filter( YSContentModels::FILTER, $own, 10 );
				YSContentModels::reset();
				$all = YSContentModels::all();
				remove_filter( YSContentModels::FILTER, $own, 10 );
				YSContentModels::reset();
				// 同類型＋meta：filter 的模型還在清單上，但類型全部讓給註冊的模型（blocked_post_types 列原因）。
				return [] === ( $all['pb-own']['post_types'] ?? null ) && isset( $all['pb-own']['blocked_post_types']['ys_product'] )
					&& isset( $all[ $ct_pb_slug ] ) && '_ys_pb_blocks' === $all[ $ct_pb_slug ]['meta_key'] && [ 'ys_product' ] === $all[ $ct_pb_slug ]['post_types'] && $ct_pb_slug === ( $all[ $ct_pb_slug ]['module'] ?? '' )
					&& isset( YSContentModels::all()[ $ct_pb_slug ] ) && ! isset( YSContentModels::all()['pb-own'] );
			}
		);
	}

	// ═══════════════ 11. 發布前審查修正 ═══════════════
	global $wpdb;
	$ct_c1 = $ct_post( 'concurrent' );
	update_post_meta( $ct_c1, '_ysmcp03_blocks', wp_slash( '[{"id":"c1","type":"note","data":{"text":"原一"},"style":{}},{"id":"c2","type":"note","data":{"text":"原二"},"style":{}}]' ) );
	$ct_text_of = static function ( int $id, string $uid ) use ( $ct_get ): string {
		$g = $ct_get( $id, [ 'model' => 'ysmcp03-json', 'uids' => [ $uid ] ] );
		return is_wp_error( $g ) || [] === $g['items'] ? '' : (string) ( $g['items'][0]['data']['text'] ?? '' );
	};
	$ct_upd_in = static fn( int $id, string $hash, string $uid, string $text ): array => [
		'post_id'       => $id,
		'model'         => 'ysmcp03-json',
		'expected_hash' => $hash,
		'ops'           => [ [ 'op' => 'update', 'uid' => $uid, 'data' => [ 'text' => $text ] ] ],
	];
	$ct_try(
		'[11-1] 並行（同一程序模擬）：甲寫入途中乙用同一個 expected_hash 寫 → 乙回 ys_mcp_content_busy、甲成功，沒有「兩個都成功但乙的修改不見」',
		static function () use ( $ct_c1, $ct_get, $ct_text_of, $ct_upd_in, $ct_code, $ct_why ) {
			$g     = $ct_get( $ct_c1, [ 'model' => 'ysmcp03-json' ] );
			$inner = null;
			$hook  = static function ( $value ) use ( &$inner, &$hook, $ct_c1, $g, $ct_upd_in ) {
				remove_filter( 'sanitize_post_meta__ysmcp03_blocks', $hook );
				$inner = YSContentTools::update( $ct_upd_in( $ct_c1, $g['content_hash'], 'c2', '乙改的' ) );
				return $value;
			};
			add_filter( 'sanitize_post_meta__ysmcp03_blocks', $hook );
			$outer = YSContentTools::update( $ct_upd_in( $ct_c1, $g['content_hash'], 'c1', '甲改的' ) );
			remove_filter( 'sanitize_post_meta__ysmcp03_blocks', $hook );
			$c1   = $ct_text_of( $ct_c1, 'c1' );
			$c2   = $ct_text_of( $ct_c1, 'c2' );
			$lost = is_array( $outer ) && is_array( $inner ) && '乙改的' !== $c2;
			$ok   = ! $lost && is_array( $outer ) && 'ys_mcp_content_busy' === $ct_code( $inner ) && '甲改的' === $c1 && '原二' === $c2;
			return $ok ? true : $ct_why(
				[
					'甲'   => is_wp_error( $outer ) ? $ct_code( $outer ) : '成功',
					'乙'   => null === $inner ? '沒跑' : ( is_wp_error( $inner ) ? $ct_code( $inner ) : '成功' ),
					'c1'  => $c1,
					'c2'  => $c2,
					'遺失更新' => $lost,
				]
			);
		}
	);
	$ct_try(
		'[11-1] 渲染檢查期間別的程序改了內容、甲要還原：保留別人寫的、回錯誤並附備份編號、這次的備份留著',
		static function () use ( $ct_c1, $ct_get, $ct_raw, $ct_bk_count, $ct_upd_in, $ct_code, &$ct_render_throw, &$ct_render_hook, $ct_why ) {
			$g      = $ct_get( $ct_c1, [ 'model' => 'ysmcp03-json' ] );
			$before = $ct_bk_count( $ct_c1 );
			$other  = '[{"id":"c1","type":"note","data":{"text":"別的程序寫的"},"style":{}}]';
			$ct_render_hook  = static function ( int $post_id ) use ( $ct_c1, $other ): void {
				global $wpdb;
				if ( $post_id === $ct_c1 ) {
					$wpdb->update( $wpdb->postmeta, [ 'meta_value' => $other ], [ 'post_id' => $ct_c1, 'meta_key' => '_ysmcp03_blocks' ] ); // phpcs:ignore WordPress.DB
					wp_cache_delete( $ct_c1, 'post_meta' );
				}
			};
			$ct_render_throw = true;
			$r               = YSContentTools::update( $ct_upd_in( $ct_c1, $g['content_hash'], 'c2', '甲的新內容' ) );
			$ct_render_throw = false;
			$ct_render_hook  = null;
			$latest          = YSContentBackups::list_for( $ct_c1, 'ysmcp03-json', 1 );
			$bid             = (int) ( $latest[0]['backup_id'] ?? 0 );
			$ok              = 'ys_mcp_content_render_failed' === $ct_code( $r ) && $other === $ct_raw( $ct_c1 ) && $ct_bk_count( $ct_c1 ) === $before + 1
				&& $bid > 0 && false !== strpos( $r->get_error_message(), '#' . $bid );
			return $ok ? true : $ct_why(
				[
					'code'    => $ct_code( $r ),
					'raw'     => $ct_raw( $ct_c1 ),
					'備份增加'    => $ct_bk_count( $ct_c1 ) - $before,
					'message' => is_wp_error( $r ) ? $r->get_error_message() : '',
				]
			);
		}
	);
	$ct_try(
		'[11-1] 另一條資料庫連線拿著同一把鎖：content-update、content-restore 都等 5 秒後回 ys_mcp_content_busy、沒有寫入；放掉後照常寫入、寫完鎖已釋放',
		static function () use ( $ct_c1, $ct_get, $ct_raw, $ct_upd_in, $ct_code, $ct_why ) {
			if ( ! method_exists( YSContentTools::class, 'lock_name' ) ) {
				return '沒有 YSContentTools::lock_name（還沒有寫入鎖）';
			}
			$name = YSContentTools::lock_name( $ct_c1, 'ysmcp03-json' );
			$db2  = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
			$db2->suppress_errors( true );
			try {
				$held = (string) $db2->get_var( $db2->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
				if ( '1' !== $held ) {
					return '第二條連線拿不到鎖：' . $held;
				}
				$g      = $ct_get( $ct_c1, [ 'model' => 'ysmcp03-json' ] );
				$raw    = $ct_raw( $ct_c1 );
				$start  = microtime( true );
				$u      = YSContentTools::update( $ct_upd_in( $ct_c1, $g['content_hash'], 'c1', '等鎖' ) );
				$waited = microtime( true ) - $start;
				$r      = YSContentTools::restore( [ 'post_id' => $ct_c1, 'model' => 'ysmcp03-json', 'expected_hash' => $g['content_hash'], 'backup_id' => (int) ( $g['backups'][0]['backup_id'] ?? 0 ) ] );
				$same   = $raw === $ct_raw( $ct_c1 );
				$db2->get_var( $db2->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
				$after = YSContentTools::update( $ct_upd_in( $ct_c1, $g['content_hash'], 'c1', '放鎖後' ) );
				$free  = (string) $db2->get_var( $db2->prepare( 'SELECT IS_FREE_LOCK(%s)', $name ) );
				$ok    = 'ys_mcp_content_busy' === $ct_code( $u ) && 'ys_mcp_content_busy' === $ct_code( $r ) && $waited >= 4.5 && $same && strlen( $name ) <= 64
					&& is_array( $after ) && '1' === $free;
				return $ok ? true : $ct_why(
					[
						'update'  => $ct_code( $u ),
						'restore' => $ct_code( $r ),
						'waited'  => round( $waited, 2 ),
						'same'    => $same,
						'after'   => is_wp_error( $after ) ? $ct_code( $after ) : '成功',
						'free'    => $free,
						'name'    => $name,
					]
				);
			} finally {
				$db2->get_var( $db2->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
				$db2->close();
			}
		}
	);
	$ct_try(
		'[11-2] content-restore 一定要給 backup_id：沒給時核准前驗證就回 ys_mcp_content_backup_required（不開單）、執行也擋；工具 schema 的 required 有 backup_id；預覽寫明備份編號',
		static function () use ( $ct_c1, $ct_get, $ct_raw, $ct_code, $ct_why ) {
			$g   = $ct_get( $ct_c1, [ 'model' => 'ysmcp03-json' ] );
			$raw = $ct_raw( $ct_c1 );
			$in  = [ 'post_id' => $ct_c1, 'model' => 'ysmcp03-json', 'expected_hash' => $g['content_hash'] ];
			$v   = YSContentTools::validate_restore( $in );
			$r   = YSContentTools::restore( $in );
			$ab  = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'ys-mcp/content-restore' ) : null;
			$req = $ab instanceof \WP_Ability ? (array) ( $ab->get_input_schema()['required'] ?? [] ) : [ 'backup_id' ];
			$bid = (int) ( $g['backups'][1]['backup_id'] ?? $g['backups'][0]['backup_id'] ?? 0 );
			$p   = YSContentTools::preview_restore( $in + [ 'backup_id' => $bid ] );
			$ok  = 'ys_mcp_content_backup_required' === $ct_code( $v ) && 'ys_mcp_content_backup_required' === $ct_code( $r ) && $raw === $ct_raw( $ct_c1 )
				&& in_array( 'backup_id', $req, true ) && is_array( $p ) && false !== strpos( (string) $p['summary'], '備份 #' . $bid );
			return $ok ? true : $ct_why( [ 'validate' => $ct_code( $v ), 'restore' => $ct_code( $r ), 'required' => $req, 'preview' => is_array( $p ) ? $p['summary'] : $ct_code( $p ) ] );
		}
	);
	$ct_contrib = (int) wp_insert_user( [ 'user_login' => 'ysmcp03-contrib', 'user_pass' => wp_generate_password( 24 ), 'user_email' => 'ysmcp03-contrib@example.invalid', 'role' => 'contributor' ] );
	$ct_pw      = (int) wp_insert_post( [ 'post_type' => 'ysmcp03_page', 'post_title' => 'ysmcp03-password', 'post_status' => 'publish', 'post_password' => 'ysmcp03-pw', 'post_author' => $ct_admin ], true );
	if ( $ct_pw > 0 ) {
		$ct_created['posts'][] = $ct_pw;
		update_post_meta( $ct_pw, '_ysmcp03_blocks', wp_slash( '[{"id":"s1","type":"note","data":{"text":"密碼保護的內容"},"style":{}}]' ) );
	}
	if ( $ct_contrib > 0 && $ct_pw > 0 ) {
		$ct_created['users'][] = $ct_contrib;
		wp_set_current_user( $ct_contrib );
		$ct_try(
			'[11-3] content-get 跟 post-get 一樣要這篇的 edit_post：投稿者（有 edit_posts）讀不到別人已發佈、設了密碼的文章；content-models-list 不列文章',
			static function () use ( $ct_pw, $ct_code, $ct_why ) {
				$read = YSContentTools::can_read( [ 'post_id' => $ct_pw, 'model' => 'ysmcp03-json' ] );
				$core = YSPostTools::can_edit( [ 'post_id' => $ct_pw ] );
				$list = (string) wp_json_encode( YSContentTools::models_list( [] ), JSON_UNESCAPED_UNICODE );
				$ok   = current_user_can( 'edit_posts' ) && 'ys_mcp_forbidden' === $ct_code( $read ) && is_wp_error( $core ) && false === strpos( $list, 'ysmcp03-password' ) && false === strpos( $list, '密碼保護的內容' );
				return $ok ? true : $ct_why( [ 'content-get' => $ct_code( $read ), 'post-get' => $ct_code( $core ) ] );
			}
		);
		wp_set_current_user( $ct_admin );
	} else {
		$ct_skipped( '[11-3] 密碼保護文章的讀取權限', '建立測試帳號或文章失敗' );
	}
	$ct_try(
		'[11-4] 同一次呼叫：刪掉推導 uid 的區塊、新增內容一模一樣的區塊、再 update 同一個 uid → 回「已經刪掉」，不改到新區塊；新區塊的 uid 不重用被刪的',
		static function () use ( $ct_code, $ct_why ) {
			$model = YSContentModels::get( 'ysmcp03-ser' );
			$items = [ [ 'kind' => 'card', 'props' => [ 'title' => '同', 'path' => '', 'n' => 1 ] ], [ 'kind' => 'card', 'props' => [ 'title' => '別', 'path' => '', 'n' => 2 ] ] ];
			$uid   = YSContentOps::uids( $model, $items )[0];
			$ins   = [ 'op' => 'insert', 'type' => 'card', 'data' => [ 'title' => '同', 'path' => '', 'n' => 1 ] ];
			$r1    = YSContentOps::apply( $model, $items, [ [ 'op' => 'delete', 'uid' => $uid ], $ins, [ 'op' => 'update', 'uid' => $uid, 'data' => [ 'title' => '改' ] ] ] );
			$r2    = YSContentOps::apply( $model, $items, [ [ 'op' => 'delete', 'uid' => $uid ], $ins ] );
			$last  = is_array( $r2 ) ? $r2['entries'][ count( $r2['entries'] ) - 1 ] : [];
			$same  = is_array( $r2 ) && YSContentOps::derived( $last['item'] ) === $uid; // 新區塊的內容真的跟被刪的一模一樣。
			$new   = (string) ( $last['uid'] ?? '' );
			$ok    = 'ys_mcp_content_uid_not_found' === $ct_code( $r1 ) && false !== strpos( $r1->get_error_message(), '刪掉' ) && $same && '' !== $new && $new !== $uid;
			return $ok ? true : $ct_why( [ 'update 被刪的 uid' => is_wp_error( $r1 ) ? $r1->get_error_message() : '成功（改到新區塊）', '被刪的' => $uid, '新區塊' => $new, '內容一樣' => $same ] );
		}
	);
	$ct_bk     = $ct_post( 'backups-full' );
	$ct_bk_now = '[{"id":"b1","type":"note","data":{"text":"現在"},"style":{}}]';
	update_post_meta( $ct_bk, '_ysmcp03_blocks', wp_slash( $ct_bk_now ) );
	$ct_bk_ids = [];
	for ( $ct_i = 1; $ct_i <= YSContentBackups::KEEP_PER_POST; $ct_i++ ) {
		$ct_bk_raw = '[{"id":"b1","type":"note","data":{"text":"舊版 ' . $ct_i . '"},"style":{}}]';
		$wpdb->insert( // phpcs:ignore WordPress.DB
			YSContentBackups::table(),
			[
				'post_id'    => $ct_bk,
				'model'      => 'ysmcp03-json',
				'meta_key'   => '_ysmcp03_blocks', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'had_value'  => 1,
				'raw_value'  => $ct_bk_raw,
				'value_hash' => md5( $ct_bk_raw ),
				'agent_id'   => 0,
				'user_id'    => $ct_admin,
				'ability'    => YSContentTools::ABILITY_UPDATE,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			]
		);
		$ct_bk_ids[] = (int) $wpdb->insert_id;
	}
	$ct_bk_oldest = min( $ct_bk_ids );
	$ct_try(
		'[11-6] 已有 20 份備份時寫入失敗（渲染出錯）：還是 20 份、最舊那份還在',
		static function () use ( $ct_bk, $ct_get, $ct_bk_count, $ct_bk_oldest, $ct_upd_in, $ct_code, &$ct_render_throw, $ct_why ) {
			$g               = $ct_get( $ct_bk, [ 'model' => 'ysmcp03-json' ] );
			$ct_render_throw = true;
			$r               = YSContentTools::update( $ct_upd_in( $ct_bk, $g['content_hash'], 'b1', '會失敗' ) );
			$ct_render_throw = false;
			$ok              = 'ys_mcp_content_render_failed' === $ct_code( $r ) && YSContentBackups::KEEP_PER_POST === $ct_bk_count( $ct_bk ) && null !== YSContentBackups::find( $ct_bk_oldest, $ct_bk, 'ysmcp03-json' );
			return $ok ? true : $ct_why( [ 'code' => $ct_code( $r ), '備份數' => $ct_bk_count( $ct_bk ), '最舊那份' => null !== YSContentBackups::find( $ct_bk_oldest, $ct_bk, 'ysmcp03-json' ) ] );
		}
	);
	$ct_try(
		'[11-6] 已有 20 份備份時還原最舊那份：還原成功、那份備份還在並標了還原時間；之後寫入成功才清回 20 份',
		static function () use ( $ct_bk, $ct_get, $ct_raw, $ct_bk_count, $ct_bk_oldest, $ct_upd_in, $ct_why ) {
			$g     = $ct_get( $ct_bk, [ 'model' => 'ysmcp03-json' ] );
			$r     = YSContentTools::restore( [ 'post_id' => $ct_bk, 'model' => 'ysmcp03-json', 'expected_hash' => $g['content_hash'], 'backup_id' => $ct_bk_oldest ] );
			$row   = YSContentBackups::find( $ct_bk_oldest, $ct_bk, 'ysmcp03-json' );
			$n1    = $ct_bk_count( $ct_bk );
			$text  = false !== strpos( $ct_raw( $ct_bk ), '舊版 1"' );
			$g2    = $ct_get( $ct_bk, [ 'model' => 'ysmcp03-json' ] );
			$u     = YSContentTools::update( $ct_upd_in( $ct_bk, $g2['content_hash'], 'b1', '之後' ) );
			$n2    = $ct_bk_count( $ct_bk );
			$ok    = is_array( $r ) && $text && is_array( $row ) && null !== $row['restored_at'] && YSContentBackups::KEEP_PER_POST + 1 === $n1
				&& is_array( $u ) && YSContentBackups::KEEP_PER_POST === $n2 && null === YSContentBackups::find( $ct_bk_oldest, $ct_bk, 'ysmcp03-json' );
			return $ok ? true : $ct_why( [ 'restore' => is_wp_error( $r ) ? $r->get_error_code() : '成功', '內容是舊版 1' => $text, '最舊那份還在' => is_array( $row ), '還原後份數' => $n1, '再寫入後份數' => $n2 ] );
		}
	);
	$ct_mk = $ct_post( 'masked' );
	update_post_meta( $ct_mk, '_ysmcp03_blocks', wp_slash( '[{"id":"m1","type":"hero","data":{"title":"t","tags":["a"],"box":{"x":"1"}},"style":{"el":{}}}]' ) );
	$ct_mk_raw = $ct_raw( $ct_mk );
	$ct_mask   = \YangSheep\MCP\Security\YSSecretMasker::mask_string( 'ysmcp03-secret-value' );
	foreach (
		[
			'data 文字'    => [ [ 'op' => 'update', 'uid' => 'm1', 'data' => [ 'title' => $ct_mask ] ] ],
			'data 清單裡'   => [ [ 'op' => 'update', 'uid' => 'm1', 'data' => [ 'tags' => [ 'ok', $ct_mask ] ] ] ],
			'data 物件裡'   => [ [ 'op' => 'update', 'uid' => 'm1', 'data' => [ 'box' => [ 'x' => 'a' . $ct_mask ] ] ] ],
			'style map 裡' => [ [ 'op' => 'update', 'uid' => 'm1', 'style' => [ 'el' => [ 'title' => [ 'fs' => $ct_mask ] ] ] ] ],
			'insert 的值'  => [ [ 'op' => 'insert', 'type' => 'note', 'data' => [ 'text' => $ct_mask ] ] ],
		] as $ct_label => $ct_case
	) {
		$ct_try( '[11-7] 遮蔽字串不能寫回（' . $ct_label . '）→ ys_mcp_masked_value，核准前驗證就擋', static fn() => $ct_err( $ct_case, 'ys_mcp_masked_value', $ct_mk ) );
	}
	$ct_try( '[11-7] 上面都沒有寫入、沒有備份', static fn(): bool => $ct_mk_raw === $ct_raw( $ct_mk ) && 0 === $ct_bk_count( $ct_mk ) );
	$ct_pu_ab = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'ys-mcp/post-update' ) : null;
	if ( ! $ct_pu_ab instanceof \WP_Ability ) {
		$ct_skipped( '[11-9] post-update 的條件核准', 'post-update 沒有註冊' );
	} else {
		$ct_pu_pub  = $ct_post( 'pu-pub', 'publish', 'post' );
		$ct_pu_priv = $ct_post( 'pu-private', 'private', 'post' );
		$ct_pu_dr   = $ct_post( 'pu-draft', 'draft', 'post' );
		$ct_try(
			'[11-9] post-update：已發佈、私密的文章改狀態一律要核准（條件核准）；沒改狀態、只改其他欄位、草稿改發佈或待審照授權',
			static function () use ( $ct_pu_ab, $ct_pu_pub, $ct_pu_priv, $ct_pu_dr, $ct_why ) {
				$aw  = static fn( array $in ): bool => YSToolCaller::conditional_approval( $ct_pu_ab, $in );
				$got = [
					'已發佈→草稿' => $aw( [ 'post_id' => $ct_pu_pub, 'status' => 'draft' ] ),
					'已發佈→待審' => $aw( [ 'post_id' => $ct_pu_pub, 'status' => 'pending' ] ),
					'已發佈→私密' => $aw( [ 'post_id' => $ct_pu_pub, 'status' => 'private' ] ),
					'私密→草稿'  => $aw( [ 'post_id' => $ct_pu_priv, 'status' => 'draft' ] ),
					'已發佈→已發佈' => $aw( [ 'post_id' => $ct_pu_pub, 'status' => 'publish' ] ),
					'已發佈改標題' => $aw( [ 'post_id' => $ct_pu_pub, 'title' => 'ysmcp03-x' ] ),
					'草稿→發佈'  => $aw( [ 'post_id' => $ct_pu_dr, 'status' => 'publish' ] ),
					'草稿→待審'  => $aw( [ 'post_id' => $ct_pu_dr, 'status' => 'pending' ] ),
				];
				$want = [ true, true, true, true, false, false, false, false ];
				return array_values( $got ) === $want ? true : $ct_why( $got );
			}
		);
	}
} finally {
	// ─── 清理（只刪本輪自建、讀回名稱確認）───
	global $wpdb;
	YSRequestContext::clear();
	wp_set_current_user( $ct_admin );
	$ct_ids = array_values( array_unique( array_map( 'intval', $ct_created['posts'] ) ) );
	foreach ( $ct_ids as $ct_id ) {
		$ct_p = get_post( $ct_id );
		if ( $ct_p instanceof \WP_Post && 0 === strpos( (string) $ct_p->post_title, 'ysmcp03-' ) ) {
			if ( 'attachment' === $ct_p->post_type ) {
				wp_delete_attachment( $ct_id, true );
			} else {
				wp_delete_post( $ct_id, true );
			}
		}
	}
	if ( [] !== $ct_ids ) {
		$wpdb->query( 'DELETE FROM ' . YSContentBackups::table() . ' WHERE post_id IN (' . implode( ',', $ct_ids ) . ')' ); // phpcs:ignore WordPress.DB
	}
	if ( $ct_created['agent'] > 0 ) {
		$ct_agent = YSAgentRepository::find( $ct_created['agent'] );
		if ( is_array( $ct_agent ) && 'ysmcp03-agent' === $ct_agent['name'] ) {
			YSAgentRepository::revoke( $ct_created['agent'] );
			YSAgentRepository::delete( $ct_created['agent'] );
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $ct_created['agent'] ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $ct_created['agent'] ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		}
	}
	if ( [] !== $ct_created['users'] ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( $ct_created['users'] as $ct_uid ) {
			$ct_u = get_userdata( (int) $ct_uid );
			if ( $ct_u instanceof \WP_User && 0 === strpos( $ct_u->user_login, 'ysmcp03-' ) ) {
				wp_delete_user( (int) $ct_uid );
			}
		}
	}
	remove_filter( YSContentModels::FILTER, $ct_models );
	YSContentModels::reset();
	$ct_left_posts = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE 'ysmcp03-%'" ); // phpcs:ignore WordPress.DB
	$ct_left_meta  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key IN ('_ysmcp03_blocks','_ysmcp03_ser')" ); // phpcs:ignore WordPress.DB
	$ct_left_bk    = [] === $ct_ids ? 0 : (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . YSContentBackups::table() . ' WHERE post_id IN (' . implode( ',', $ct_ids ) . ')' ); // phpcs:ignore WordPress.DB
	$ct_left_users = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE 'ysmcp03-%'" ); // phpcs:ignore WordPress.DB
	$ct_check( '清理：ysmcp03 文章、meta、備份、帳號都刪乾淨', 0 === $ct_left_posts && 0 === $ct_left_meta && 0 === $ct_left_bk && 0 === $ct_left_users, "posts={$ct_left_posts} meta={$ct_left_meta} backups={$ct_left_bk} users={$ct_left_users}" );
}

echo "\n合計：{$ct_pass} 通過，{$ct_fail} 失敗，{$ct_skip} 略過\n";
if ( $ct_fail > 0 ) {
	exit( 1 );
}
