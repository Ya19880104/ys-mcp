<?php
/**
 * 自建模組：資料表唯讀工具（module-table-describe、module-table-query）
 *
 * - 只准查模組擁有的表（YSModuleRegistry::tables_of，前綴推斷，排除核心表與 ys_mcp_*）。
 * - 欄位白名單來自 SHOW FULL COLUMNS；全程 $wpdb->prepare；LIMIT ≤ 100。
 * - 個資欄位預設遮蔽，show_pii=true 才顯示（工具本身要 manage_options）；秘密欄位永遠遮蔽、不能篩選排序。
 * - 沒有任何寫入：資料改動只走模組自己註冊的 Abilities 或 REST 路由。
 * - 用 ys_mcp_register 註冊的模組（0.3.0-beta.1）：只准查宣告的表；宣告了 columns 就只看得到、只能篩選排序那些欄位；
 *   宣告的 pii 欄位跟自動判斷的個資一起遮蔽（只加不減）。
 * - 註冊沒有生效的模組資料表不開放、宣告永不開放的表任何模組都查不到（1.7.0，YSModuleMemory）；錯誤訊息寫原因與去哪裡處理。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSModuleTableTools {

	/** 單一格子回傳的字元上限。 */
	private const CELL_MAX = 2000;

	/**
	 * module-table-describe。
	 *
	 * @param mixed $input 輸入（module、table）。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function describe( $input = null ) {
		$target = self::target( $input );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		global $wpdb;
		$table   = $target['table'];
		$columns = self::columns( $table );
		if ( [] === $columns ) {
			return new \WP_Error( 'ys_mcp_table_unreadable', '讀不到資料表 ' . $table . ' 的欄位。' );
		}
		$info    = YSModulePii::classify( array_map( static fn( $c ) => $c['type'], $columns ), array_map( static fn( $c ) => $c['comment'], $columns ), $target['pii'] );
		// 鍵值表判斷看整張表（sec030，跟 query 一致）；只列白名單裡的值欄位。
		$kv_all  = YSModulePii::kv_value_columns( array_map( 'strval', array_keys( $columns ) ) );
		$columns = self::visible( $columns, $target['columns'] );
		$cols    = [];
		foreach ( $columns as $name => $column ) {
			$cols[] = array_filter(
				[
					'name'     => $name,
					'type'     => $column['type'],
					'null'     => $column['null'],
					'key'      => '' !== $column['key'] ? $column['key'] : null,
					'default'  => $column['default'],
					'extra'    => '' !== $column['extra'] ? $column['extra'] : null,
					'comment'  => '' !== $column['comment'] ? mb_substr( $column['comment'], 0, 200 ) : null,
					'kind'     => '' !== $info['kinds'][ $name ] ? $info['kinds'][ $name ] : null,
				],
				static fn( $v ) => null !== $v
			);
		}
		$indexes = [];
		foreach ( (array) $wpdb->get_results( 'SHOW INDEX FROM `' . $table . '`', ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 表名已在白名單並驗過格式。
			$key                          = (string) $row['Key_name'];
			$indexes[ $key ]['unique']    = 0 === (int) $row['Non_unique'];
			$indexes[ $key ]['columns'][] = (string) $row['Column_name'];
		}
		$count = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $table . '`' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 同上。
		$extra = YSModuleRegistry::extra( $target['module'] );
		$kv    = array_values( array_intersect( $kv_all, array_map( 'strval', array_keys( $columns ) ) ) );
		if ( null !== $target['columns'] ) {
			// 欄位白名單外的索引不列（索引名與欄名也可能透露內容）。
			$indexes = array_filter( $indexes, static fn( $index ) => [] === array_diff( (array) $index['columns'], array_keys( $columns ) ) );
		}
		return array_filter(
			[
				'module'      => $target['module'],
				'table'       => $table,
				'description' => '' !== $target['description'] ? $target['description'] : null,
				'rows'        => $count,
				'columns'     => $cols,
				'indexes'     => (object) $indexes,
				'pii_table'   => $info['pii_table'],
				'table_docs'  => $extra['table_docs'] ?? null,
				'note'        => ( null !== $target['columns'] ? '模組註冊時只開放這些欄位（白名單外的欄位不能查、不能篩選排序）。' : '' )
					. '用 module-table-query 查（只讀）。kind=pii 的欄位預設遮蔽，show_pii=true 才顯示；kind=secret 永遠遮蔽。'
					. ( $info['pii_table'] ? '這張表有個資欄位：JSON／序列化的格子整格遮蔽。' : '' )
					. ( [] !== $kv ? '這是鍵值表：值欄位（' . implode( '、', $kv ) . '）只能用 is_null、not_null 篩選、不能排序。' : '' )
					. '同一列有格子的值像秘密名稱（key、secret、token、hash、password、iv、salt…）時，同列其他文字欄位一律遮蔽。'
					. '沒有資料表寫入工具；要改資料請用模組的 Abilities 或 REST 路由。',
			],
			static fn( $v ) => null !== $v
		);
	}

	/**
	 * module-table-query。
	 *
	 * @param mixed $input 輸入（module、table、columns、where、order_by、limit、offset、show_pii）。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function query( $input = null ) {
		$target = self::target( $input );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$input    = (array) $input;
		$show_pii = ! empty( $input['show_pii'] );
		if ( $show_pii ) {
			$cap = YSPermission::cap( 'manage_options', '查看資料表裡的個資' );
			if ( true !== $cap ) {
				return $cap;
			}
		}
		global $wpdb;
		$table   = $target['table'];
		$columns = self::columns( $table );
		if ( [] === $columns ) {
			return new \WP_Error( 'ys_mcp_table_unreadable', '讀不到資料表 ' . $table . ' 的欄位。' );
		}
		$types    = array_map( static fn( $c ) => $c['type'], $columns );
		$comments = array_map( static fn( $c ) => $c['comment'], $columns );
		// 個資判斷看整張表（白名單外的個資欄位也讓整表算個資表，只會更嚴）；查詢只給白名單裡的欄位。
		$info     = YSModulePii::classify( $types, $comments, $target['pii'] );
		$columns  = self::visible( $columns, $target['columns'] );
		$meta  = [];
		foreach ( $columns as $name => $column ) {
			$meta[ $name ] = [
				'type' => $column['type'],
				'kind' => $info['kinds'][ $name ],
			];
		}
		// sec030：個資表、鍵值表的判斷與秘密遮蔽看整張表、整列。白名單外與沒選的文字欄位也抓（只抓前 65 字）給 mask_row 判斷
		// （鍵欄位的值像秘密名稱時同列值欄位要遮），輸出前拿掉。
		$judge = [];
		foreach ( $types as $name => $type ) {
			if ( YSModuleTableQuery::is_string_type( (string) $type ) || 1 === preg_match( '/^(enum|set)\b/i', trim( (string) $type ) ) ) {
				$judge[] = (string) $name;
			}
		}
		$built = YSModuleTableQuery::build(
			$table,
			$meta,
			$input,
			$show_pii,
			[
				'pii_table' => $info['pii_table'],
				'kv_values' => YSModulePii::kv_value_columns( array_map( 'strval', array_keys( $types ) ) ),
				'fetch'     => $judge,
			]
		);
		if ( is_wp_error( $built ) ) {
			return $built;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- SQL 由 YSModuleTableQuery 組（識別字白名單、值全是佔位符）。
		$rows  = [] === $built['args'] ? $wpdb->get_results( $built['sql'], ARRAY_A ) : $wpdb->get_results( $wpdb->prepare( $built['sql'], $built['args'] ), ARRAY_A );
		$total = [] === $built['count_args'] ? $wpdb->get_var( $built['count_sql'] ) : $wpdb->get_var( $wpdb->prepare( $built['count_sql'], $built['count_args'] ) );
		// phpcs:enable
		if ( '' !== $wpdb->last_error ) {
			return new \WP_Error( 'ys_mcp_table_query_failed', '查詢失敗（請檢查條件的型別與欄位）。' );
		}
		$out    = [];
		$masked = [];
		$keep   = array_fill_keys( $built['select'], true );
		$cut    = array_fill_keys( (array) ( $built['cut'] ?? [] ), true ); // 只抓前 65 字的判斷用欄位（last030：開頭有空白時保守判斷）。
		foreach ( (array) $rows as $row ) {
			$result        = YSModulePii::mask_row( (array) $row, $types, $show_pii, $comments, $target['pii'], $cut );
			$result['row'] = array_intersect_key( $result['row'], $keep );
			foreach ( $result['masked'] as $column ) {
				if ( isset( $keep[ $column ] ) ) {
					$masked[ $column ] = true;
				}
			}
			foreach ( $result['row'] as $column => $value ) {
				if ( is_string( $value ) && mb_strlen( $value ) > self::CELL_MAX ) {
					$result['row'][ $column ] = mb_substr( $value, 0, self::CELL_MAX ) . '…（截斷，原長 ' . mb_strlen( $value ) . ' 字）';
				}
			}
			$out[] = $result['row'];
		}
		return [
			'module'         => $target['module'],
			'table'          => $table,
			'columns'        => $built['select'],
			'total'          => (int) $total,
			'limit'          => $built['limit'],
			'offset'         => $built['offset'],
			'rows'           => $out,
			'masked_columns' => array_keys( $masked ),
			'show_pii'       => $show_pii,
			'note'           => $show_pii
				? '已顯示個資欄位（秘密欄位仍遮蔽）。不要把個資貼到對話以外的地方。'
				: ( [] !== $masked ? '個資與秘密欄位已遮蔽；需要看個資時帶 show_pii=true（要 manage_options）。' : '' ),
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 解析 module、table，確認表屬於模組。table 可以寫全名或去掉 $wpdb->prefix 的名稱。
	 *
	 * @param mixed $input 輸入。
	 * @return array{module: string, table: string, columns: string[]|null, pii: string[], description: string}|\WP_Error
	 *         columns：註冊的欄位白名單（null＝全部）；pii：註冊宣告的個資欄位（0.3.0-beta.1）。
	 */
	private static function target( $input ) {
		global $wpdb;
		$input = is_array( $input ) ? $input : [];
		$slug  = strtolower( (string) ( $input['module'] ?? '' ) );
		$table = (string) ( $input['table'] ?? '' );
		if ( null === YSModuleRegistry::info( $slug ) ) {
			return YSModuleTools::not_found( $slug );
		}
		// 模組白名單放進來的產品型外掛（fix3）：跟設定（YSModuleOptionGuard）、REST 寫入（YSRestRoutes）一致，資料表不開放查詢。
		if ( YSModuleOptionGuard::is_product_module( $slug ) ) {
			return new \WP_Error( 'ys_mcp_module_product', '「' . $slug . '」是產品型外掛（YS CART 與其 add-on、YS MENU、內嵌 Hub Client 或從 Hub 更新的外掛）：模組白名單只讓它出現在模組清單，資料表查詢、設定修改、REST 寫入一律不開放；請用該產品的專用工具包或後台。' );
		}
		$owned = YSModuleRegistry::tables_of( $slug );
		$found = self::owned_table( $table, $owned, (string) $wpdb->prefix );
		if ( '' !== $found ) {
			$decl = YSModuleRegistrations::is_active( $slug ) ? YSModuleRegistrations::table( $slug, $found ) : null;
			return [
				'module'      => $slug,
				'table'       => $found,
				'columns'     => is_array( $decl['columns'] ?? null ) ? $decl['columns'] : null,
				'pii'         => is_array( $decl['pii'] ?? null ) ? $decl['pii'] : [],
				'description' => (string) ( $decl['description'] ?? '' ),
			];
		}
		// 1.7.0：不開放的原因說清楚，不要讓人以為沒有這張表。
		$lost = YSModuleMemory::lost_error( $slug );
		if ( null !== $lost ) {
			return $lost;
		}
		$bare  = YSModuleMemory::bare( $table );
		$names = array_unique( [ strtolower( $table ), $bare ] );
		$who   = array_values( array_intersect_key( YSModuleMemory::closed(), array_fill_keys( $names, 1 ) ) );
		if ( [] !== $who ) {
			return new \WP_Error( 'ys_mcp_table_closed', '「' . mb_substr( $table, 0, 80 ) . '」是「' . $who[0] . '」宣告永不開放的表，不能查。需要裡面的資料時，請使用者到那個模組的後台看。' );
		}
		$held = YSModuleRegistrations::is_active( $slug ) ? '' : YSModuleMemory::held_by( $bare, YSModuleRegistry::owns_length( $slug, $bare ) );
		if ( '' !== $held ) {
			return new \WP_Error( 'ys_mcp_table_held', '「' . mb_substr( $table, 0, 80 ) . '」看名稱是模組「' . $held . '」的表，那個模組的註冊現在沒有生效，所以不開放，也不會算到別的模組。請網站管理員到「MCP 系統設定 → 模組註冊」處理。' );
		}
		return new \WP_Error( 'ys_mcp_table_not_owned', '「' . mb_substr( $table, 0, 80 ) . '」不是模組 ' . $slug . ' 的資料表（' . ( [] === $owned ? '這個模組沒有自有資料表' : '可查：' . implode( '、', array_slice( $owned, 0, 20 ) ) ) . '）。' );
	}

	/**
	 * 輸入的表名對到模組擁有的哪一張（回清單裡的名稱；空字串＝不是它的表）。表名可以寫全名或去掉資料表前綴的名稱。
	 * 先找完全相同的，再不分大小寫比（YSTableMaker::same_table_name，tail030）：lower_case_table_names=1 時
	 * 前綴推斷的清單是 SHOW TABLES 回的小寫名，前綴有大寫（WP_）的站用短名或大寫全名都對不上。回的一律是清單裡的名稱，
	 * 大小寫敏感的主機上同時有 wp_x 與 WP_x 也不會查到別張。
	 *
	 * @param string   $table  輸入的表名。
	 * @param string[] $owned  模組擁有的表（全名）。
	 * @param string   $prefix 資料表前綴（$wpdb->prefix）。
	 */
	public static function owned_table( string $table, array $owned, string $prefix ): string {
		$owned = array_values( array_filter( array_map( 'strval', $owned ), [ YSModuleTableQuery::class, 'safe_identifier' ] ) );
		$cands = [ $table, $prefix . $table ];
		foreach ( $cands as $candidate ) {
			if ( in_array( $candidate, $owned, true ) ) {
				return $candidate;
			}
		}
		foreach ( $cands as $candidate ) {
			foreach ( $owned as $name ) {
				if ( YSTableMaker::same_table_name( $name, $candidate ) ) {
					return $name;
				}
			}
		}
		return '';
	}

	/**
	 * 只留註冊的欄位白名單（null＝全部）。
	 *
	 * @param array<string, array<string, mixed>> $columns 欄位。
	 * @param string[]|null                       $allowed 白名單。
	 * @return array<string, array<string, mixed>>
	 */
	private static function visible( array $columns, ?array $allowed ): array {
		if ( null === $allowed ) {
			return $columns;
		}
		return array_intersect_key( $columns, array_flip( $allowed ) );
	}

	/**
	 * 欄位（SHOW FULL COLUMNS）。
	 *
	 * @param string $table 表名（已驗證）。
	 * @return array<string, array{type: string, null: bool, key: string, default: mixed, extra: string, comment: string}>
	 */
	private static function columns( string $table ): array {
		global $wpdb;
		$out = [];
		foreach ( (array) $wpdb->get_results( 'SHOW FULL COLUMNS FROM `' . $table . '`', ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 表名已在白名單並驗過格式。
			$out[ (string) $row['Field'] ] = [
				'type'    => (string) $row['Type'],
				'null'    => 'YES' === (string) $row['Null'],
				'key'     => (string) $row['Key'],
				'default' => $row['Default'],
				'extra'   => (string) $row['Extra'],
				'comment' => (string) ( $row['Comment'] ?? '' ),
			];
		}
		return $out;
	}
}
