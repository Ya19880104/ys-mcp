<?php
/**
 * 欄位層：看一種內容實際上有哪些自訂欄位（1.6.0；後台「自訂欄位」用）。
 *
 * 只看最近 OBJECTS 件：先查出 ID，再用 ID 一批一批查 meta。不對整張 meta 表分組，商品多的網站會拖垮資料庫。
 * 每個值只拿前 VALUE_CHARS 字，夠猜型別、認金鑰，不會把整頁的版型資料搬進記憶體。
 * ACF 在每個值旁邊另外存一筆「_鍵 = field_…」：不當成欄位列出來，記在那個鍵的 acf。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Fields;

defined( 'ABSPATH' ) || exit;

final class YSFieldScanner {

	/** 看最近幾件。 */
	public const OBJECTS = 300;

	/** 一次查幾件的 meta（一件可能有上千筆，太多會吃光記憶體）。 */
	private const CHUNK = 10;

	/** 每個值拿前幾個字；每個鍵最多記幾種值、每種記幾個字。 */
	private const VALUE_CHARS = 1000;
	private const VALUES_MAX = 40;
	private const VALUES_LEN = 300;

	/** ACF 的欄位代號。 */
	private const ACF_KEY = '/^field_[a-z0-9_\-]+$/iD';

	/**
	 * 掃描。
	 *
	 * @param bool     $internal 連 _ 開頭的也列（外掛內部用的）。
	 * @param string[] $keys     只看這些鍵（空＝全部）。
	 * @return array{objects: int, keys: array<int|string, array{count: int, values: array<int|string, int>, structure: bool, multiple: bool, secret: bool, code: bool, acf: string}>}
	 *         objects＝看了幾件；count＝幾件有；values＝不同的值 => 次數；structure＝有陣列或整包資料；multiple＝同一件有好幾筆；secret＝有金鑰；code＝有程式碼；acf＝ACF 的欄位代號。
	 */
	public static function scan( string $object_type, string $subtype, bool $internal, array $keys = [] ): array {
		$ids = in_array( $object_type, YSOpenFieldList::OBJECT_TYPES, true ) && YSFieldAccess::subtype_open( $object_type, $subtype ) ? self::ids( $object_type, $subtype ) : [];
		$out = [];
		$acf = [];
		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			$seen = []; // 這一批裡「物件|鍵」看過幾次。
			foreach ( self::rows( $object_type, $chunk, $internal, $keys ) as $row ) {
				$key = (string) $row['meta_key'];
				if ( '_' === $key[0] && 1 === preg_match( self::ACF_KEY, (string) $row['value'] ) ) {
					$acf[ substr( $key, 1 ) ] = $row['value'];
					continue;
				}
				if ( [] !== $keys && ! in_array( $key, $keys, true ) ) {
					continue; // 資料庫比對不分大小寫，這裡要完全一樣。
				}
				$out[ $key ] = $out[ $key ] ?? [
					'count'     => 0,
					'values'    => [],
					'structure' => false,
					'multiple'  => false,
					'secret'    => false,
					'code'      => false,
					'acf'       => '',
				];
				$one = $row['object_id'] . '|' . $key;
				if ( isset( $seen[ $one ] ) ) {
					$out[ $key ]['multiple'] = true;
				} else {
					$seen[ $one ] = true;
					++$out[ $key ]['count'];
				}
				self::add( $out[ $key ], $key, (string) $row['value'], (int) $row['size'] > self::VALUE_CHARS );
			}
		}
		foreach ( array_intersect_key( $acf, $out ) as $key => $code ) {
			$out[ $key ]['acf'] = $code;
		}
		return [
			'objects' => count( $ids ),
			'keys'    => $out,
		];
	}

	/**
	 * 記一個值。
	 *
	 * @param array<string, mixed> $stat  這個鍵的統計（直接改）。
	 * @param bool                 $cut   值太長，只拿到開頭。
	 */
	private static function add( array &$stat, string $key, string $value, bool $cut ): void {
		if ( YSOpenFieldValue::is_structure( $value, $cut ) ) {
			$stat['structure'] = true;
			return;
		}
		$stat['secret'] = $stat['secret'] || YSOpenFieldRules::is_secret( $key, $value );
		$stat['code']   = $stat['code'] || YSOpenFieldCode::is_value( $value );
		$short          = mb_substr( $value, 0, self::VALUES_LEN );
		if ( isset( $stat['values'][ $short ] ) || count( $stat['values'] ) < self::VALUES_MAX ) {
			$stat['values'][ $short ] = ( $stat['values'][ $short ] ?? 0 ) + 1;
		}
	}

	/**
	 * 最近的物件 ID（新的在前；不含垃圾桶與自動草稿）。
	 *
	 * @return int[]
	 */
	private static function ids( string $object_type, string $subtype ): array {
		global $wpdb;
		if ( 'user' === $object_type ) {
			$ids = get_users(
				[
					'fields'      => 'ID',
					'number'      => self::OBJECTS,
					'orderby'     => 'ID',
					'order'       => 'DESC',
					'count_total' => false,
				]
			);
		} elseif ( 'term' === $object_type ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s ORDER BY term_id DESC LIMIT %d", $subtype, self::OBJECTS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('trash', 'auto-draft') ORDER BY ID DESC LIMIT %d", $subtype, self::OBJECTS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * 一批物件的 meta。
	 *
	 * @param int[]    $ids  物件 ID。
	 * @param string[] $keys 只看這些鍵（空＝全部）。
	 * @return array<int, array<string, string>>
	 */
	private static function rows( string $object_type, array $ids, bool $internal, array $keys ): array {
		global $wpdb;
		$table  = _get_meta_table( $object_type );
		$column = $object_type . '_id';
		$in     = implode( ', ', array_map( 'intval', $ids ) );
		$where  = $internal ? '' : " AND (SUBSTR(meta_key, 1, 1) <> '_' OR SUBSTR(meta_value, 1, 6) = 'field_')";
		if ( [] !== $keys ) {
			$keys   = array_merge( $keys, array_map( static fn( string $key ): string => '_' . $key, $keys ) );
			$where .= $wpdb->prepare( ' AND meta_key IN (' . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ')', $keys ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- 只組 %s
		}
		$sql = "SELECT {$column} AS object_id, meta_key, SUBSTR(meta_value, 1, " . self::VALUE_CHARS . ") AS value, CHAR_LENGTH(meta_value) AS size FROM {$table} WHERE {$column} IN ({$in}) AND meta_key <> ''{$where} ORDER BY {$column} DESC";
		return (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 表名與欄名是核心的，ID 是整數，鍵已 prepare
	}
}
