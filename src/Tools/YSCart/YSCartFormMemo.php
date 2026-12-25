<?php
/**
 * 設定頁的欄位說明先記下來（1.5.0）：核准前的檢查與核准單用
 *
 * 核准前的檢查與核准單在唯讀防護下產生，不能開後台工作階段，看不到後台表單。所以 AI 用 yscart-settings-get 讀設定時，
 * 把那張表單每個欄位的名稱、選項、限制記在 YS MCP 自己的快取表（YSCacheStore），之後：
 * - 送核准前就能擋下不存在的欄位、選項與超出範圍的值；
 * - 核准單寫得出「執行環境：測試環境 → 正式環境」，不是欄位代號。
 * 1.6.0：優惠的編輯表單（YSCartRecordTools）也是，AI 用 yscart-admin-form-get 讀的時候記。
 * 欄位的值不記（新增一列、新增一筆時，後台預先填好的值除外：核准單要寫得出整筆長怎樣；優惠的欄位、決定別的欄位用不用得到的那幾欄也記），一列一列的只記內容的 md5（YSCartRowMarks）。沒有讀過、超過 30 天、YS CART 換了版本，都要重讀一次。執行時一律以當下的後台表單為準。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Database\YSCacheStore;

defined( 'ABSPATH' ) || exit;

final class YSCartFormMemo {

	/** 快取鍵的開頭；格式有變就換號碼。 */
	private const PREFIX = 'yscart_form2:';

	/** 記多久（秒）：30 天。 */
	private const TTL = 2592000;

	/** 一個欄位最多記幾個選項；超過的不記選項（執行時照後台表單擋）。YS CART 的商品選單列 500 個，加上已經選了、沒列到的。 */
	private const MAX_CHOICES = 700;

	/**
	 * 記下剛讀到的表單。
	 *
	 * @param array<string, mixed> $sec  YSCartSettingsLocator::find() 的結果。
	 * @param array<string, mixed> $page YSCartSettingsForm::load() 的結果。
	 * @param bool                 $rows 要不要記每一列的內容（1.6.0：優惠剛存完重記的不記，要改列之前得再讀一次）。
	 * @return bool 有沒有存起來（太大、資料庫寫不進去時沒有）。
	 */
	public static function remember( array $sec, array $page, bool $rows = true ): bool {
		$lists  = [];
		$fields = self::pack( $page['meta'], $lists, YSCartAppForms::has( $sec['key'] ) ? [ 'value', 'info', 'notes' ] : ( 'new' === $sec['item'] ? [ 'value' ] : [] ) );
		$rule   = (array) YSCartSettingsMap::rule( $sec['key'] );
		$names  = array_map( 'strval', array_keys( $page['meta'] ) );
		foreach ( array_merge( [ (string) ( $rule['enable'] ?? '' ) ], isset( $rule['keep'] ) ? preg_grep( $rule['keep'], $names ) : [], YSCartOnlyWhen::switches( $sec['key'], $names ), YSCartGoesTogether::needed( $sec['key'], $names ), array_keys( (array) ( $rule['last'] ?? [] ) ), array_values( (array) ( $rule['last'] ?? [] ) ) ) as $switch ) {
			if ( isset( $fields[ $switch ] ) ) {
				$fields[ $switch ]['value'] = $page['meta'][ $switch ]['value']; // 這一家自己的開關、決定用哪幾列或哪一筆的欄位：核准前的檢查與核准單要看現在的值。
			}
		}
		return YSCacheStore::set(
			self::key( $sec ),
			[
				'title'  => self::title( $sec, $page ),
				'fields' => $fields,
				'new'    => self::pack( $page['new'], $lists, [ 'value', 'info' ] ),
				'rows'   => array_map( 'md5', $page['rows'] ),
				'marks'  => $rows ? YSCartRowMarks::of( $page['form'], $sec ) : null,
				'lists'  => $lists,
			],
			self::TTL
		);
	}

	/**
	 * 這一筆叫什麼（有很多筆的區塊）：Email 範本照 YS CART 的範本清單；欄位裡沒有名稱的（商品、系列、哪一家），
	 * 用那一頁的標題（總表的 heading），再沒有就用同一頁清單上的名稱。
	 *
	 * @param array<string, mixed> $sec  YSCartSettingsLocator::find() 的結果。
	 * @param array<string, mixed> $page YSCartSettingsForm::load() 的結果。
	 */
	public static function title( array $sec, array $page ): string {
		if ( 'email_template' === $sec['key'] ) {
			return (string) ( YSCartEmailTools::all()[ $sec['item'] ]['name'] ?? '' );
		}
		$rule = (array) ( ( (array) YSCartSettingsMap::rule( $sec['key'] ) )['item'] ?? [] );
		if ( isset( $rule['heading'] ) ) {
			return mb_substr( implode( '，', array_filter( array_map( [ $page['form'], 'page_text' ], (array) $rule['heading'] ) ) ), 0, 80 );
		}
		$title = YSCartSettingsFields::title( $page['meta'] );
		if ( '' === $title && 0 === strpos( (string) ( $rule['list'] ?? '' ), '/' ) ) {
			$title = (string) ( array_column( YSCartSettingsLocator::items_in( $page['html'], $rule['list'], $rule['pattern'] ), 'label', 'item' )[ $sec['item'] ] ?? '' );
		}
		return mb_substr( $title, 0, 80 );
	}

	/**
	 * 拿出來；沒有讀過或太久以前讀的回 null。
	 *
	 * @param array<string, mixed> $sec YSCartSettingsLocator::find() 的結果。
	 * @return array{title: string, fields: array<string, array<string, mixed>>, new: array<string, array<string, mixed>>, rows: array<string, string>, marks: array<string, string>}|null rows：可以刪掉的列 => 內容的 md5；marks：YSCartRowMarks::of()。
	 */
	public static function recall( array $sec ): ?array {
		$memo = YSCacheStore::get( self::key( $sec ) );
		if ( ! is_array( $memo ) || ! is_array( $memo['fields'] ?? null ) ) {
			return null;
		}
		foreach ( [ 'fields', 'new' ] as $part ) {
			foreach ( $memo[ $part ] as $name => $m ) {
				$memo[ $part ][ $name ]['names'] = (array) ( $memo['lists'][ $m['names'] ?? '' ] ?? [] );
			}
		}
		unset( $memo['lists'] );
		return $memo;
	}

	/**
	 * 分類、品牌的編輯表單（YSCartRecordTools）只記一列一列的內容（優惠用 remember()）。
	 *
	 * @param array<string, mixed> $sec  YSCartRecordTools::section() 的結果。
	 * @param YSCartForm           $form 剛讀到的表單。
	 * @return bool 有沒有存起來。
	 */
	public static function remember_rows( array $sec, YSCartForm $form ): bool {
		return YSCacheStore::set( self::key( $sec ), [ 'marks' => YSCartRowMarks::of( $form, $sec ) ], self::TTL );
	}

	/**
	 * 改過之後就不算讀過：列的內容與順序都可能變了。
	 *
	 * @param array<string, mixed> $sec YSCartRecordTools::section() 的結果。
	 */
	public static function forget_rows( array $sec ): void {
		YSCacheStore::delete( self::key( $sec ) );
	}

	/**
	 * 讀到的每一列的內容；沒有讀過、改過之後還沒重讀回 null（讀過但一列都沒有是空陣列）。
	 *
	 * @param array<string, mixed> $sec YSCartRecordTools::section() 的結果。
	 * @return array<string, string>|null
	 */
	public static function rows( array $sec ): ?array {
		$memo = YSCacheStore::get( self::key( $sec ) );
		return is_array( $memo ) && is_array( $memo['marks'] ?? null ) ? $memo['marks'] : null;
	}

	/**
	 * 只留要用的項目；選項清單相同的只存一份（頁面對應那幾個下拉都是全站的頁面）。
	 *
	 * @param array<string, array<string, mixed>>  $fields YSCartSettingsFields::meta() 的資料。
	 * @param array<string, array<string, string>> $lists  選項清單。
	 * @param string[]                             $more   另外要記的項目：value（後台預先填好的值；要幾個欄位一起檢查的區塊也記現值）、info、notes（選項的說明）。
	 * @return array<string, array<string, mixed>>
	 */
	private static function pack( array $fields, array &$lists, array $more ): array {
		$out = [];
		foreach ( $fields as $name => $m ) {
			$one = array_intersect_key( $m, array_flip( array_merge( YSCartSettingsFields::MEMO_KEYS, $m['secret'] || $m['credential'] ? [] : $more ) ) );
			unset( $one['names'] );
			if ( [] !== $m['names'] && count( $m['names'] ) <= self::MAX_CHOICES ) {
				$one['names']           = md5( (string) wp_json_encode( $m['names'] ) );
				$lists[ $one['names'] ] = $m['names'];
			}
			$out[ $name ] = $one;
		}
		return $out;
	}

	/**
	 * 快取鍵：YS CART 版本、區塊、分頁、哪一筆。
	 *
	 * @param array<string, mixed> $sec YSCartSettingsLocator::find() 的結果。
	 */
	private static function key( array $sec ): string {
		return self::PREFIX . md5( implode( '|', [ defined( 'YS_ECOMMERCE_VERSION' ) ? (string) YS_ECOMMERCE_VERSION : '', $sec['key'], $sec['tab'], $sec['item'] ] ) );
	}
}
