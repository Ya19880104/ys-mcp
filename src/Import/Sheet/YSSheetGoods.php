<?php
/**
 * 讀試算表：哪一列是商品（純函式；給 YSSheetMask 用）。
 *
 * 商品的分類、規格常常就叫「手機」「信箱」「密碼」（3C、電子鎖），跟個資、密碼的名稱一模一樣。商品那一列的這幾格不能當成名稱，
 * 不然整欄都會被遮掉。只看欄名是「分類」還不夠：商品表下面可能接會員表，所以每一列都要看內容像不像商品。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

use YangSheep\MCP\Import\YSImportCell;

defined( 'ABSPATH' ) || exit;

final class YSSheetGoods {

	/** 欄名：貨號；價格與庫存；分類、品名、規格、品牌（這幾欄的字不當成名稱）。比對前先去掉空白、標點、括號裡的字。 */
	private const CODE  = '/(?:貨號|品號|料號|(?:商品|產品)(?:編號|代碼|代號)|sku)$/u';
	private const PRICE = '/(?:(?:售|原|定|特|單|市|進|會員|優惠|折扣|批發|零售|網路|活動)價|價格|成本|庫存(?:數量?|量)?|price|stock|stockquantity|inventory)$/u';
	private const WORDS = '/規格|屬性|選項|款式|樣式|適用|(?:分類|類別|類型|種類|品名|品項|名稱|品牌|廠牌|標籤|型號|機型|機種|系列|顏色|尺寸|材質|功能|用途|方式)\d*$|^(?:product|item)?(?:name|title)$|(?:category|categories|brands?|tags?)$|^(?:attribute|option|variation)\d*(?:names?|values?)?$/u';

	/** 像貨號的內容：有數字、沒有中文與空白，也不是 1、2、3 這種流水號（帳密清單前面常有）。 */
	private const LIKE_CODE = '/^(?!(?:no|\W)*\d{1,3}\W*$)(?=\D*\d)[^\s\p{Han}]{1,64}$/iu';

	/** @var array<int, true> 貨號在哪幾欄。 */
	private array $codes = [];

	/** @var array<int, true> 價格、庫存在哪幾欄。 */
	private array $prices = [];

	/** @var array<int, true> 分類、品名、規格、品牌在哪幾欄。 */
	private array $words = [];

	/**
	 * @param array<int, string> $head 當欄名的那一列：欄 => 內容。
	 */
	public function __construct( array $head ) {
		foreach ( $head as $col => $name ) {
			$name = mb_strtolower( mb_convert_kana( $name, 'as' ) );
			$name = (string) preg_replace( '/[(\[【〔「].*?[)\]】〕」]|[\s\p{P}\p{S}]+/u', '', $name );
			if ( 1 === preg_match( self::CODE, $name ) ) {
				$this->codes[ $col ] = true;
			} elseif ( 1 === preg_match( self::PRICE, $name ) ) {
				$this->prices[ $col ] = true;
			} elseif ( 1 === preg_match( self::WORDS, $name ) ) {
				$this->words[ $col ] = true;
			}
		}
	}

	/** 這是商品表的欄名：有貨號、價格或庫存。 */
	public function found(): bool {
		return [] !== $this->codes || [] !== $this->prices;
	}

	/**
	 * 這一列哪幾欄的字不當成名稱；不是商品的列回空陣列。
	 *
	 * 是商品：價格或庫存是數字，或貨號像貨號；而且其他格沒有個資、密碼的名稱。
	 *
	 * @param array<int, string> $cells 欄 => 內容。
	 * @param callable           $kind  跟 YSSheetMask 一樣。
	 * @return array<int, true>
	 */
	public function skips( array $cells, callable $kind ): array {
		if ( ! $this->priced( $cells ) && [] === preg_grep( self::LIKE_CODE, array_map( 'trim', array_intersect_key( $cells, $this->codes ) ) ) ) {
			return [];
		}
		foreach ( array_diff_key( $cells, $this->words ) as $text ) {
			if ( in_array( $kind( $text, false ), [ 'secret', 'pii' ], true ) ) {
				return [];
			}
		}
		return $this->words;
	}

	/**
	 * 商品那一列，規格叫「密碼」時，右邊那一格可不可以照原樣給：價格、庫存欄的數字可以；貨號、分類、規格、品牌欄要這一列有價格或庫存。
	 * 其他欄（內容、值、說明、沒有欄名）不行，可能真的是密碼。
	 *
	 * @param array<int, string> $cells 欄 => 內容。
	 * @param int                $col   右邊那一格在哪一欄。
	 */
	public function plain( array $cells, int $col ): bool {
		if ( isset( $this->prices[ $col ] ) ) {
			return null !== YSImportCell::number( $cells[ $col ] );
		}
		return ( isset( $this->codes[ $col ] ) || isset( $this->words[ $col ] ) ) && $this->priced( $cells );
	}

	/**
	 * 這一列有價格或庫存（是數字）。
	 *
	 * @param array<int, string> $cells 欄 => 內容。
	 */
	private function priced( array $cells ): bool {
		return [] !== array_filter( array_intersect_key( $cells, $this->prices ), static fn( string $v ): bool => null !== YSImportCell::number( $v ) );
	}
}
