<?php
/**
 * YS CART 檔案匯入：把一格換成 yscart-products-import 列格式要的值，看不懂就說要怎麼填（純函式）。
 *
 * 比對要用到的網站資料（分類、圖片、金額位數）由 YSCartImportSite::context() 先讀好放在 $site 帶進來。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Import\YSImportCell;

defined( 'ABSPATH' ) || exit;

final class YSCartImportValue {

	/** 圖庫最多幾張（和 yscart-products-import 相同）。 */
	private const MAX_IMAGES = 20;

	/** @var array{decimals: int, separator: string, categories: array<int, array{name: string, parent: int}>, images: array<string, array{id: int, url: string}>} 網站資料。 */
	private array $site;

	/** @var bool 店家自己的表格（format=custom）。 */
	private bool $custom;

	/**
	 * 建構。
	 *
	 * @param array<string, mixed> $site   YSCartImportSite::context()。
	 * @param bool                 $custom 店家自己的表格（format=custom）。
	 */
	public function __construct( array $site, bool $custom = false ) {
		$this->custom = $custom;
		$this->site   = $site + [
			'decimals'   => 0,
			'separator'  => '|',
			'categories' => [],
			'images'     => [],
		];
	}

	/**
	 * 店家自己的表格常把沒有特價的商品也填「特價＝售價」；YS CART 只要特價大於 0 就當成特價中，照存會讓整批商品都變成特價中。
	 * 這種（和特價 0）當成沒有特價：網站上原本有特價的清掉，特價期間也一起清掉，不留下只有期間、沒有特價的。後台匯出檔照檔案。
	 *
	 * @param array<string, mixed> $one   商品或規格：cells（內容）、more（同一件商品其他列填得不一樣的）。
	 * @param string               $price 檔案沒有填售價時拿來比的。
	 * @return array<string, mixed> 整理過的 $one；多一個 same_sale：是不是特價填跟售價一樣的。
	 */
	public function sale( array $one, string $price ): array {
		$one['same_sale'] = false;
		$sale             = YSImportCell::number( $one['cells']['sale_price'] ?? '' );
		if ( ! $this->custom || null === $sale ) {
			return $one;
		}
		foreach ( $one['more']['sale_price'] ?? [] as [ , $other ] ) {
			if ( ! YSCartImportCell::same( 'number', $other, $sale ) ) {
				return $one; // 兩行填得不一樣：後面會標不合格，寫出兩行的內容。
			}
		}
		$price = YSImportCell::number( '' !== ( $one['cells']['price'] ?? '' ) ? $one['cells']['price'] : $price );
		$zero  = 0.0 === (float) $sale;
		if ( $zero || ( null !== $price && (float) $sale === (float) $price ) ) {
			$none             = [
				'sale_price'      => '0',
				'sale_price_from' => '',
				'sale_price_to'   => '',
			];
			$one['cells']     = $none + $one['cells'];
			$one['more']      = array_diff_key( $one['more'] ?? [], $none );
			$one['same_sale'] = ! $zero;
		}
		return $one;
	}

	/**
	 * 這一格跟網站上的是不是同一個內容。
	 *
	 * @param string $kind 種類（YSCartImportColumns）。
	 * @param string $cell 檔案裡的。
	 * @param string $now  網站上的（YSCartImportSite 整理過）。
	 */
	public function same( string $kind, string $cell, string $now ): bool {
		if ( $cell === $now ) {
			return true; // 跟網站上一字不差：YS CART 自己的特殊狀態、類型（這裡不認得的）也不算修改。
		}
		switch ( $kind ) {
			case 'type':
			case 'status':
				$code = 'type' === $kind ? YSCartImportCell::type( $cell ) : YSCartImportCell::status( $cell );
				return null !== $code && $code === ( 'type' === $kind ? YSCartImportCell::type( $now ) : YSCartImportCell::status( $now ) );
			case 'price':
			case 'number':
				return YSCartImportCell::same( 'number', $cell, $now );
			case 'words':
				return YSCartImportCell::same( 'list', $cell, $now );
			case 'categories':
				try {
					return YSCartImportCell::same( 'list', implode( ',', $this->category_ids( $cell ) ), $now );
				} catch ( YSCartImportProblem $e ) {
					return false;
				}
			case 'short':
				return YSCartImportCell::same( 'text', $cell, $now ) || ( '' !== $cell && YSCartShortDescription::same( $cell, $now ) );
			case 'image':
			case 'images':
				$urls = [];
				foreach ( 'image' === $kind ? [ $cell ] : YSCartImportCell::split( $cell, $this->site['separator'] ) as $ref ) {
					$urls[] = self::bare( $this->site['images'][ $ref ]['url'] ?? $ref );
				}
				return $urls === array_map( [ self::class, 'bare' ], '' === $now ? [] : explode( "\n", $now ) );
		}
		return YSCartImportCell::same( $kind, $cell, $now );
	}

	/**
	 * 一格 → 要送的值；空白＝清掉（呼叫端先確認這一欄可以清）。
	 *
	 * @param string $field 欄位。
	 * @param string $kind  種類。
	 * @param string $cell  內容。
	 * @param string $label 欄位名稱（訊息用）。
	 * @param int    $max   最多幾個字；0＝不限。
	 * @return mixed
	 * @throws YSCartImportProblem 看不懂、不能用；說哪一欄、收到什麼、要怎麼填。
	 */
	public function make( string $field, string $kind, string $cell, string $label, int $max = 0 ) {
		try {
			return $max > 0 && mb_strlen( $cell ) > $max ? self::bad( sprintf( /* translators: 1: 上限 2: 現在幾個字 */ __( '最多 %1$s 個字，現在是 %2$s 個字。', 'ys-mcp' ), $max, mb_strlen( $cell ) ) ) : $this->parse( $field, $kind, $cell );
		} catch ( YSCartImportProblem $e ) {
			throw new YSCartImportProblem( sprintf( /* translators: 1: 欄位名稱 2: 那一格的內容 3: 要怎麼填 */ __( '「%1$s」是「%2$s」：%3$s', 'ys-mcp' ), $label, mb_strlen( $cell ) > 60 ? mb_substr( $cell, 0, 60 ) . '…' : $cell, $e->text ) );
		}
	}

	/**
	 * make() 的內容。
	 *
	 * @param string $field 欄位。
	 * @param string $kind  種類。
	 * @param string $cell  內容。
	 * @return mixed
	 * @throws YSCartImportProblem 要怎麼填。
	 */
	private function parse( string $field, string $kind, string $cell ) {
		if ( '' === $cell ) {
			return in_array( $kind, [ 'categories', 'images', 'words' ], true ) ? [] : ( in_array( $kind, [ 'price', 'date', 'image' ], true ) ? null : '' );
		}
		switch ( $kind ) {
			case 'type':
				return YSCartImportCell::type( $cell ) ?? self::bad( __( '看不懂的商品類型。', 'ys-mcp' ) );
			case 'status':
				return YSCartImportCell::status( $cell ) ?? self::bad( __( '看不懂的狀態，請填「已發佈」或「草稿」。', 'ys-mcp' ) );
			case 'price':
				$n = YSImportCell::number( $cell );
				$n = null === $n ? self::bad( __( '請填數字，例如 1200。', 'ys-mcp' ) ) : $n;
				$e = YSCartProductTools::money_input_error( $n, __( '金額', 'ys-mcp' ), $this->site['decimals'] );
				if ( null !== $e ) {
					self::bad( $e->get_error_message() );
				}
				// YS CART 把特價 0 當成沒有特價。
				return 'sale_price' === $field && 0.0 === (float) $n ? null : self::plain( $n );
			case 'number':
				$n = YSImportCell::number( $cell );
				return null === $n || (float) $n < 0 || (float) $n >= 1000000 ? self::bad( __( '請填 0 以上的數字。', 'ys-mcp' ) ) : self::plain( $n );
			case 'int':
				return YSImportCell::int( $cell ) ?? self::bad( __( '請填整數。', 'ys-mcp' ) );
			case 'flag':
				return YSImportCell::flag( $cell ) ?? self::bad( __( '請填「是」或「否」（1、0 也可以）。', 'ys-mcp' ) );
			case 'date':
				$date = YSImportCell::date( $cell ) ?? self::bad( __( '請填日期，例如 2026-12-31。', 'ys-mcp' ) );
				if ( ! in_array( YSImportCell::time( $cell ), 'sale_price_to' === $field ? [ '', '23:59' ] : [ '', '00:00' ], true ) ) {
					self::bad( __( '特價期間只能填日期（開始日從 00:00 起、結束日到 23:59 止），不能指定幾點。', 'ys-mcp' ) );
				}
				return $date;
			case 'categories':
				return $this->category_ids( $cell );
			case 'words':
				return YSCartImportCell::split( $cell, ',' );
			case 'image':
				return $this->image( $cell );
			case 'images':
				$list = YSCartImportCell::split( $cell, $this->site['separator'] );
				return count( $list ) > self::MAX_IMAGES ? self::bad( sprintf( /* translators: %s: 張數 */ __( '圖庫最多 %s 張。', 'ys-mcp' ), self::MAX_IMAGES ) ) : array_map( [ $this, 'image' ], $list );
		}
		return $cell;
	}

	/**
	 * 顯示用：要送的值給人看的樣子。
	 *
	 * @param string $kind  種類。
	 * @param mixed  $value make() 的結果，或網站上的值。
	 */
	public function show( string $kind, $value ): string {
		if ( null === $value || '' === $value || [] === $value ) {
			return __( '（空白）', 'ys-mcp' );
		}
		if ( is_bool( $value ) || 'flag' === $kind ) {
			return true === $value || '1' === $value ? __( '是', 'ys-mcp' ) : __( '否', 'ys-mcp' );
		}
		if ( 'categories' === $kind ) {
			$ids = is_array( $value ) ? $value : explode( ',', (string) $value );
			return implode( __( '、', 'ys-mcp' ), array_map( fn( $id ): string => $this->site['categories'][ (int) $id ]['name'] ?? '#' . (int) $id, $ids ) );
		}
		if ( 'image' === $kind || 'images' === $kind ) {
			$list = is_array( $value ) ? $value : explode( "\n", (string) $value );
			$text = implode( __( '、', 'ys-mcp' ), array_map( static fn( $v ): string => is_int( $v ) ? sprintf( /* translators: %s: 圖片 ID */ __( '媒體庫 #%s', 'ys-mcp' ), $v ) : (string) $v, array_slice( $list, 0, 3 ) ) );
			return count( $list ) > 3 ? sprintf( /* translators: 1: 前三張 2: 張數 */ __( '%1$s…（共 %2$s 張）', 'ys-mcp' ), $text, count( $list ) ) : $text;
		}
		if ( 'price' === $kind || 'number' === $kind ) {
			return self::plain( (string) $value );
		}
		if ( 'date' === $kind ) {
			return substr( (string) $value, 0, 10 );
		}
		if ( 'type' === $kind || 'status' === $kind ) {
			return YSCartImportCell::label( (string) $value );
		}
		$text = (string) preg_replace( '/\s+/u', ' ', is_array( $value ) ? implode( ',', $value ) : (string) $value );
		return mb_strlen( $text ) > 80 ? mb_substr( $text, 0, 80 ) . '…' : $text;
	}

	/**
	 * 分類：ID、分類名稱，或「上層 > 下層」；網站上沒有的不會自動新增。
	 *
	 * @param string $cell 內容。
	 * @return int[]
	 * @throws YSCartImportProblem 找不到或有好幾個。
	 */
	private function category_ids( string $cell ): array {
		$out = [];
		foreach ( YSCartImportCell::split( $cell, $this->site['separator'] ) as $one ) {
			$found = isset( $this->site['categories'][ $one ] ) ? [ (int) $one ] : $this->category_named( $one );
			if ( [] === $found ) {
				self::bad( sprintf( /* translators: %s: 分類名稱 */ __( '網站上沒有「%s」這個分類。請先建立分類，或改填網站上有的分類名稱或 ID。', 'ys-mcp' ), $one ) );
			}
			if ( count( $found ) > 1 ) {
				self::bad( sprintf( /* translators: 1: 幾個 2: 分類名稱 3: ID 清單 */ __( '網站上有 %1$s 個「%2$s」分類（ID %3$s），請填 ID，或寫成「上層 > 下層」。', 'ys-mcp' ), count( $found ), $one, implode( __( '、', 'ys-mcp' ), $found ) ) );
			}
			$out[ $found[0] ] = $found[0];
		}
		return array_values( $out );
	}

	/**
	 * 名稱對到的分類 ID。
	 *
	 * @param string $name 名稱或「上層 > 下層」。
	 * @return int[]
	 */
	private function category_named( string $name ): array {
		$path = array_reverse( YSCartImportCell::split( $name, '>' ) );
		$out  = [];
		foreach ( $this->site['categories'] as $id => $cat ) {
			$at = $cat;
			foreach ( $path as $i => $part ) {
				if ( null === $at || $at['name'] !== $part ) {
					continue 2;
				}
				$at = $this->site['categories'][ $at['parent'] ] ?? null;
			}
			$out[] = (int) $id;
		}
		return $out;
	}

	/**
	 * 一張圖：媒體庫 ID 或網址；下載過的網址直接用媒體庫那一張，不再下載。
	 *
	 * @param string $ref 內容。
	 * @return int|string
	 * @throws YSCartImportProblem 不是圖片。
	 */
	private function image( string $ref ) {
		if ( isset( $this->site['images'][ $ref ] ) ) {
			return $this->site['images'][ $ref ]['id'];
		}
		if ( ctype_digit( $ref ) ) {
			self::bad( sprintf( /* translators: %s: 圖片 ID */ __( '媒體庫沒有 #%s 這張圖片。', 'ys-mcp' ), $ref ) );
		}
		return 1 === preg_match( '#^https?://[^\s]+$#i', $ref ) ? $ref : self::bad( __( '圖片要填 http:// 或 https:// 開頭的完整網址，或媒體庫的 ID。', 'ys-mcp' ) );
	}

	/**
	 * 網址去掉協定（http、https 當同一個）。
	 *
	 * @param string $url 網址。
	 */
	private static function bare( string $url ): string {
		return (string) preg_replace( '#^https?://#i', '', trim( $url ) );
	}

	/**
	 * 數字去掉多餘的 0（100.00 → 100、12.50 → 12.5）。
	 *
	 * @param string $n 數字。
	 */
	private static function plain( string $n ): string {
		return false === strpos( $n, '.' ) ? $n : rtrim( rtrim( $n, '0' ), '.' );
	}

	/**
	 * 不能用。
	 *
	 * @param string $hint 要怎麼填。
	 * @return never
	 * @throws YSCartImportProblem 一定丟。
	 */
	private static function bad( string $hint ) {
		throw new YSCartImportProblem( $hint );
	}
}
