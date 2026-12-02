<?php
/**
 * module-table-query 的 SQL 組裝（純函式，方便測試）
 *
 * - 欄位名一律對 DESCRIBE 拿到的白名單（大小寫完全相同），而且只收 [A-Za-z0-9_]；輸出加反引號。
 * - 值一律是佔位符（整數欄位 %d、其他 %s），由呼叫端 $wpdb->prepare；運算子、方向、LIMIT、OFFSET 由程式產生。
 * - 運算子：eq、ne、gt、gte、lt、lte、between、in（≤ 100 個）、is_null、not_null、starts_with、contains（字串欄位）。
 * - 個資欄位（kind=pii）用來篩選或排序要 show_pii（不然可以用篩選反推內容）；秘密欄位（kind=secret）一律不准。
 * - 鍵值型資料表（有鍵類與值類欄位，YSModulePii::kv_value_columns）的值欄位只准 is_null／not_null、不能排序（fix3）。
 * - 個資表與鍵值表的判斷看整張表（sec030）：呼叫端用 $whole 傳整張表算出的結果（欄位白名單把鍵欄位或個資欄位藏起來時，
 *   照樣不准用值欄位或文字欄位反推被遮蔽的內容）；跟可見欄位算出的結果取聯集，只會更嚴。
 * - 遮蔽要看整列（sec030）：$whole['fetch'] 列的欄位（白名單外、沒選的）也一起 SELECT（只取前 65 字）給呼叫端判斷秘密，
 *   回傳的 select 只有要輸出的欄位，呼叫端輸出前要把其他欄位拿掉。只抓前 65 字的欄位列在 cut（last030：開頭有空白時
 *   名稱可能被截掉，mask_row() 保守遮）；ORDER BY 一律寫「表.欄」，不會解析到這些截短欄位的同名別名（last030）。
 * - LIMIT 1～100（預設 20），OFFSET 0～100000；排序最多 3 欄；條件最多 10 個（AND）。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

defined( 'ABSPATH' ) || exit;

final class YSModuleTableQuery {

	public const MAX_LIMIT      = 100;
	public const DEFAULT_LIMIT  = 20;
	public const MAX_OFFSET     = 100000;
	public const MAX_CONDITIONS = 10;
	public const MAX_IN         = 100;
	public const MAX_ORDER      = 3;

	/**
	 * 遮蔽判斷用的欄位（沒選、白名單外）只抓前幾個字（秘密名稱最長 64 字，多抓一字讓超長的值照樣判為「不是名稱」）。
	 * 抓到的值開頭有空白、名稱可能被截掉時，YSModulePii::mask_row() 的 $cut 保守當成秘密名稱（last030）。
	 */
	public const JUDGE_CHARS = 65;

	/** 支援的運算子 => SQL。 */
	private const OPS = [
		'eq'          => '=',
		'ne'          => '<>',
		'gt'          => '>',
		'gte'         => '>=',
		'lt'          => '<',
		'lte'         => '<=',
		'between'     => 'BETWEEN',
		'in'          => 'IN',
		'is_null'     => 'IS NULL',
		'not_null'    => 'IS NOT NULL',
		'starts_with' => 'LIKE',
		'contains'    => 'LIKE',
	];

	/**
	 * 組出查詢。
	 *
	 * @param string                                          $table    完整表名（已確認屬於模組）。
	 * @param array<string, array{type: string, kind: string}> $columns  欄名 => 型別與類別（pii／secret／空字串）。
	 * @param array<string, mixed>                            $input    columns、where、order_by、limit、offset。
	 * @param bool                                            $show_pii 是否允許用個資欄位。
	 * @param array<string, mixed>                            $whole    整張表的判斷（sec030）：pii_table（bool）、kv_values（值欄位名）、
	 *                                                                  fetch（另外要 SELECT 給遮蔽判斷用、不輸出的欄位）。
	 * @return array{sql: string, args: array<int, mixed>, count_sql: string, count_args: array<int, mixed>, select: string[], fetch: string[], cut: string[], limit: int, offset: int}|\WP_Error
	 *         select＝要輸出的欄位；fetch＝SQL 實際抓的欄位（select 加上判斷用的欄位）；cut＝只抓前 JUDGE_CHARS 字的判斷用欄位。
	 */
	public static function build( string $table, array $columns, array $input, bool $show_pii, array $whole = [] ) {
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,64}$/', $table ) ) {
			return new \WP_Error( 'ys_mcp_table_bad_name', '資料表名稱不合法。' );
		}
		foreach ( array_keys( $columns ) as $column ) {
			if ( ! self::safe_identifier( (string) $column ) ) {
				return new \WP_Error( 'ys_mcp_table_odd_column', '這張表有名稱特殊的欄位，不能用查詢工具。' );
			}
		}
		$extra_fetch = [];
		foreach ( (array) ( $whole['fetch'] ?? [] ) as $column ) {
			if ( ! is_string( $column ) || ! self::safe_identifier( $column ) ) {
				return new \WP_Error( 'ys_mcp_table_odd_column', '這張表有名稱特殊的欄位，不能用查詢工具。' );
			}
			$extra_fetch[ $column ] = $column;
		}

		// 選哪些欄位。
		$select = array_map( 'strval', array_keys( $columns ) );
		if ( isset( $input['columns'] ) && is_array( $input['columns'] ) && [] !== $input['columns'] ) {
			$select = [];
			foreach ( $input['columns'] as $column ) {
				$name = self::column( $columns, $column );
				if ( null === $name ) {
					return self::unknown( $column );
				}
				$select[] = $name;
			}
			$select = array_values( array_unique( $select ) );
		}

		// 個資表（有任何個資欄位，含欄位註解判出來的）：文字欄位要 show_pii 才能篩選或排序（個資表的 JSON／序列化格子整格遮蔽，不能拿條件去猜內容）。
		// 整張表的判斷（$whole）一起算：白名單把個資欄位藏起來時照樣是個資表（sec030）。
		$pii_table = ! empty( $whole['pii_table'] )
			|| YSModulePii::table_has_pii( array_map( 'strval', array_keys( $columns ) ) )
			|| in_array( 'pii', array_map( static fn( $c ) => (string) ( $c['kind'] ?? '' ), $columns ), true );
		// 鍵值表（fix3）：值欄位可能是被遮蔽的秘密，只准 is_null／not_null、不能排序。白名單把鍵欄位藏起來時照整張表算（sec030）。
		$kv_values = array_values(
			array_unique(
				array_merge(
					YSModulePii::kv_value_columns( array_map( 'strval', array_keys( $columns ) ) ),
					array_map( 'strval', (array) ( $whole['kv_values'] ?? [] ) )
				)
			)
		);

		// 條件。
		$where = [];
		$args  = [];
		$conds = isset( $input['where'] ) && is_array( $input['where'] ) ? array_values( $input['where'] ) : [];
		if ( count( $conds ) > self::MAX_CONDITIONS ) {
			return new \WP_Error( 'ys_mcp_table_too_many_conditions', '條件最多 ' . self::MAX_CONDITIONS . ' 個。' );
		}
		foreach ( $conds as $cond ) {
			if ( ! is_array( $cond ) ) {
				return new \WP_Error( 'ys_mcp_table_bad_condition', 'where 的每一項要是 {column, op, value／values}。' );
			}
			$name = self::column( $columns, $cond['column'] ?? null );
			if ( null === $name ) {
				return self::unknown( $cond['column'] ?? '' );
			}
			$usable = self::usable( $name, $columns[ $name ]['kind'], $show_pii, '篩選' );
			if ( is_wp_error( $usable ) ) {
				return $usable;
			}
			$op = (string) ( $cond['op'] ?? 'eq' );
			if ( ! isset( self::OPS[ $op ] ) ) {
				return new \WP_Error( 'ys_mcp_table_bad_op', '不支援的運算子「' . mb_substr( $op, 0, 20 ) . '」；可用：' . implode( '、', array_keys( self::OPS ) ) . '。' );
			}
			$inference = self::inference_guard( $name, (string) $columns[ $name ]['type'], $pii_table, $show_pii, $op );
			if ( is_wp_error( $inference ) ) {
				return $inference;
			}
			if ( in_array( $name, $kv_values, true ) && ! in_array( $op, [ 'is_null', 'not_null' ], true ) ) {
				return self::kv_value_error( $name, '篩選' );
			}
			$int   = self::is_integer_type( $columns[ $name ]['type'] );
			$quote = '`' . $name . '`';
			if ( 'is_null' === $op || 'not_null' === $op ) {
				$where[] = $quote . ' ' . self::OPS[ $op ];
				continue;
			}
			if ( 'between' === $op || 'in' === $op ) {
				$values = isset( $cond['values'] ) && is_array( $cond['values'] ) ? array_values( $cond['values'] ) : null;
				if ( null === $values || [] === $values ) {
					return new \WP_Error( 'ys_mcp_table_bad_condition', $name . ' 的 ' . $op . ' 要給 values 陣列。' );
				}
				if ( 'between' === $op && 2 !== count( $values ) ) {
					return new \WP_Error( 'ys_mcp_table_bad_condition', 'between 的 values 要剛好兩個（下限、上限）。' );
				}
				if ( 'in' === $op && count( $values ) > self::MAX_IN ) {
					return new \WP_Error( 'ys_mcp_table_bad_condition', 'in 最多 ' . self::MAX_IN . ' 個值。' );
				}
				$holders = [];
				foreach ( $values as $value ) {
					$clean = self::value( $value, $int, $name );
					if ( is_wp_error( $clean ) ) {
						return $clean;
					}
					$holders[] = $int ? '%d' : '%s';
					$args[]    = $clean;
				}
				$where[] = 'between' === $op ? $quote . ' BETWEEN ' . $holders[0] . ' AND ' . $holders[1] : $quote . ' IN (' . implode( ',', $holders ) . ')';
				continue;
			}
			if ( ! array_key_exists( 'value', $cond ) ) {
				return new \WP_Error( 'ys_mcp_table_bad_condition', $name . ' 的 ' . $op . ' 要給 value。' );
			}
			if ( 'starts_with' === $op || 'contains' === $op ) {
				if ( ! is_scalar( $cond['value'] ) || is_bool( $cond['value'] ) ) {
					return new \WP_Error( 'ys_mcp_table_bad_value', $name . ' 的 ' . $op . ' 要給文字。' );
				}
				$text    = (string) $cond['value'];
				$escaped = addcslashes( $text, '_%\\' );
				$where[] = $quote . ' LIKE %s';
				$args[]  = ( 'contains' === $op ? '%' : '' ) . $escaped . '%';
				continue;
			}
			$clean = self::value( $cond['value'], $int, $name );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
			$where[] = $quote . ' ' . self::OPS[ $op ] . ' ' . ( $int ? '%d' : '%s' );
			$args[]  = $clean;
		}

		// 排序。
		$order = [];
		$specs = isset( $input['order_by'] ) && is_array( $input['order_by'] ) ? array_values( $input['order_by'] ) : [];
		if ( count( $specs ) > self::MAX_ORDER ) {
			return new \WP_Error( 'ys_mcp_table_too_many_orders', '排序最多 ' . self::MAX_ORDER . ' 欄。' );
		}
		foreach ( $specs as $spec ) {
			$name = self::column( $columns, is_array( $spec ) ? ( $spec['column'] ?? null ) : $spec );
			if ( null === $name ) {
				return self::unknown( is_array( $spec ) ? ( $spec['column'] ?? '' ) : $spec );
			}
			$usable = self::usable( $name, $columns[ $name ]['kind'], $show_pii, '排序' );
			if ( is_wp_error( $usable ) ) {
				return $usable;
			}
			$inference = self::inference_guard( $name, (string) $columns[ $name ]['type'], $pii_table, $show_pii, '' );
			if ( is_wp_error( $inference ) ) {
				return $inference;
			}
			if ( in_array( $name, $kv_values, true ) ) {
				return self::kv_value_error( $name, '排序' );
			}
			$dir = is_array( $spec ) && 'desc' === strtolower( (string) ( $spec['direction'] ?? 'asc' ) ) ? 'DESC' : 'ASC';
			// 用「表.欄」（last030）：沒選的欄位會以 LEFT(…) AS 同名別名抓給遮蔽判斷，不限定名稱的話 ORDER BY 會解析到那個截短的別名
			// （enum 變成照文字排、長字串只比前 65 字）；限定名稱一律指資料表的欄位。
			$order[] = '`' . $table . '`.`' . $name . '` ' . $dir;
		}

		$limit  = isset( $input['limit'] ) ? (int) $input['limit'] : self::DEFAULT_LIMIT;
		$limit  = max( 1, min( self::MAX_LIMIT, $limit ) );
		$offset = isset( $input['offset'] ) ? (int) $input['offset'] : 0;
		$offset = max( 0, min( self::MAX_OFFSET, $offset ) );

		$from  = ' FROM `' . $table . '`' . ( [] !== $where ? ' WHERE ' . implode( ' AND ', $where ) : '' );
		// SQL 抓的欄位＝輸出的欄位＋遮蔽判斷用的欄位（輸出前由呼叫端拿掉）。判斷用的只抓前 JUDGE_CHARS（65）字：
		// 秘密名稱的判斷只看 64 字以內的值（YSModulePii::looks_like_secret_name），多抓一字讓超長的值照樣判為「不是名稱」。
		// 開頭有空白時名稱可能被截掉：回傳的 cut 列出這些欄位，呼叫端交給 mask_row() 保守判斷（last030）。
		$extra = array_values( array_diff( array_values( $extra_fetch ), $select ) );
		$fetch = array_merge( $select, $extra );
		$cols  = implode(
			', ',
			array_merge(
				array_map( static fn( $c ) => '`' . $c . '`', $select ),
				array_map( static fn( $c ) => 'LEFT(`' . $c . '`, ' . self::JUDGE_CHARS . ') AS `' . $c . '`', $extra )
			)
		);
		$sql   = 'SELECT ' . $cols . $from . ( [] !== $order ? ' ORDER BY ' . implode( ', ', $order ) : '' ) . ' LIMIT ' . $limit . ' OFFSET ' . $offset;
		$count = 'SELECT COUNT(*)' . $from;
		return [
			'sql'        => $sql,
			'args'       => $args,
			'count_sql'  => $count,
			'count_args' => $args,
			'select'     => $select,
			'fetch'      => $fetch,
			'cut'        => $extra,
			'limit'      => $limit,
			'offset'     => $offset,
		];
	}

	/**
	 * 欄位型別是整數類。
	 *
	 * @param string $type DESCRIBE 的型別。
	 */
	public static function is_integer_type( string $type ): bool {
		return 1 === preg_match( '/^(tiny|small|medium|big)?int\b|^(int|integer|bit|bool|boolean)\b/i', trim( $type ) );
	}

	/**
	 * 欄位型別是長文字、JSON 或二進位（內容可能是整包個資或秘密，輸出常被整格遮蔽）。
	 *
	 * @param string $type DESCRIBE 的型別。
	 */
	public static function is_bulk_text_type( string $type ): bool {
		return 1 === preg_match( '/^(tiny|medium|long)?(text|blob)\b|^json\b/i', trim( $type ) );
	}

	/**
	 * 欄位型別是文字類（字元、文字、JSON、二進位；enum／set 是固定選項，不算）。
	 *
	 * @param string $type DESCRIBE 的型別。
	 */
	public static function is_string_type( string $type ): bool {
		return 1 === preg_match( '/^(var)?char\b|^(var)?binary\b|^(tiny|medium|long)?(text|blob)\b|^json\b/i', trim( $type ) );
	}

	/**
	 * 防推論（篩選與排序共用）：
	 * - 長文字／JSON／二進位欄位：只准 is_null、not_null；不能比對內容（LIKE、等於、IN）、不能範圍、不能排序。
	 * - 個資表的文字欄位：沒有 show_pii 不能篩選、不能排序（格子可能是被整格遮蔽的 JSON，條件會洩漏內容）。
	 *
	 * @param string $name      欄名。
	 * @param string $type      型別。
	 * @param bool   $pii_table 是不是個資表。
	 * @param bool   $show_pii  是否允許個資。
	 * @param string $op        運算子（空字串＝排序）。
	 * @return true|\WP_Error
	 */
	private static function inference_guard( string $name, string $type, bool $pii_table, bool $show_pii, string $op ) {
		$null_check = in_array( $op, [ 'is_null', 'not_null' ], true );
		if ( self::is_bulk_text_type( $type ) && ! $null_check ) {
			return new \WP_Error( 'ys_mcp_table_bulk_column', $name . ' 是長文字／JSON／二進位欄位（' . mb_substr( $type, 0, 30 ) . '），只能用 is_null、not_null 篩選，不能比對內容、比大小或排序。' );
		}
		if ( $pii_table && ! $show_pii && self::is_string_type( $type ) ) {
			return new \WP_Error( 'ys_mcp_table_pii_table_text', '這張表有個資欄位；文字欄位 ' . $name . ' 用來' . ( '' === $op ? '排序' : '篩選' ) . '要帶 show_pii=true（綁定帳號要有 manage_options；會寫進稽核）。' );
		}
		return true;
	}

	/**
	 * 安全的識別字。
	 *
	 * @param string $name 名稱。
	 */
	public static function safe_identifier( string $name ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_]{1,64}$/', $name );
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 白名單裡的欄名（完全相同才算）。
	 *
	 * @param array<string, mixed> $columns 欄位。
	 * @param mixed                $name    送來的欄名。
	 */
	private static function column( array $columns, $name ): ?string {
		if ( ! is_string( $name ) || ! self::safe_identifier( $name ) || ! array_key_exists( $name, $columns ) ) {
			return null;
		}
		return $name;
	}

	/**
	 * 個資、秘密欄位能不能用來篩選或排序。
	 *
	 * @param string $name     欄名。
	 * @param string $kind     類別。
	 * @param bool   $show_pii 是否允許個資。
	 * @param string $what     篩選或排序。
	 * @return true|\WP_Error
	 */
	private static function usable( string $name, string $kind, bool $show_pii, string $what ) {
		if ( 'secret' === $kind ) {
			return new \WP_Error( 'ys_mcp_table_secret_column', $name . ' 是秘密欄位（密碼、權杖、金鑰類），不能用來' . $what . '。' );
		}
		if ( 'pii' === $kind && ! $show_pii ) {
			return new \WP_Error( 'ys_mcp_table_pii_column', $name . ' 是個資欄位，用它' . $what . '要帶 show_pii=true（綁定帳號要有 manage_options；會寫進稽核）。' );
		}
		return true;
	}

	/**
	 * 條件的值：純量；整數欄位要是整數（或整數字串）。
	 *
	 * @param mixed  $value 值。
	 * @param bool   $int   是否整數欄位。
	 * @param string $name  欄名。
	 * @return int|string|\WP_Error
	 */
	private static function value( $value, bool $int, string $name ) {
		if ( is_bool( $value ) ) {
			$value = $value ? 1 : 0;
		}
		if ( ! is_scalar( $value ) ) {
			return new \WP_Error( 'ys_mcp_table_bad_value', $name . ' 的值要是文字或數字。' );
		}
		if ( $int ) {
			if ( is_int( $value ) || ( is_string( $value ) && preg_match( '/^-?\d{1,19}$/', $value ) ) || ( is_float( $value ) && floor( $value ) === $value ) ) {
				return (int) $value;
			}
			return new \WP_Error( 'ys_mcp_table_bad_value', $name . ' 是整數欄位，值要是整數。' );
		}
		$text = (string) $value;
		if ( strlen( $text ) > 1000 ) {
			return new \WP_Error( 'ys_mcp_table_bad_value', $name . ' 的值太長（上限 1000 字元）。' );
		}
		return $text;
	}

	/**
	 * 鍵值表的值欄位不能比對內容或排序。
	 *
	 * @param string $name 欄名。
	 * @param string $what 篩選或排序。
	 */
	private static function kv_value_error( string $name, string $what ): \WP_Error {
		return new \WP_Error( 'ys_mcp_table_kv_value', '這是鍵值型資料表，' . $name . ' 是值欄位（可能存金鑰、權杖這類被遮蔽的秘密），只能用 is_null、not_null ' . ( '排序' === $what ? '篩選，不能排序' : '篩選，不能比對內容或比大小' ) . '；請用鍵欄位（例 …_key、name）篩選。' );
	}

	/**
	 * 不認得的欄位。
	 *
	 * @param mixed $name 欄名。
	 */
	private static function unknown( $name ): \WP_Error {
		return new \WP_Error( 'ys_mcp_table_unknown_column', '沒有這個欄位：' . mb_substr( is_scalar( $name ) ? (string) $name : '(非文字)', 0, 60 ) . '（先用 module-table-describe 看欄位）。' );
	}
}
