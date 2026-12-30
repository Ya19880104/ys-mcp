<?php
/**
 * GreenShift 全域類別的命名（1.7.2）
 *
 * 名稱由 AI 照這個站決定，外掛不規定開頭；這裡只擋會跟 WordPress、佈景、CSS 框架、GreenShift 打架的名稱，並提供命名法則的說明。
 * 站上用 filter ys_mcp_greenshift_class_prefixes 指定前綴時，照指定的前綴。
 *
 * class-upsert 能改的類別：ys- 開頭（1.7.2 以前 AI 建的都是這個開頭；有 filter 時改成 filter 的前綴），加上經 class-upsert 新增、
 * 名稱記在設定 gs_class_names 的。站上原本就有的其他類別照舊唯讀（source=global_legacy）。
 *
 * @package YangSheep\MCP\Tools\GreenShift
 */

namespace YangSheep\MCP\Tools\GreenShift;

use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;

defined( 'ABSPATH' ) || exit;

final class YSGsClassNames {

	/** 設定鍵：class-upsert 新增過的類別名。 */
	public const SETTING = 'gs_class_names';

	/** 1.7.2 以前 class-upsert 唯一收的開頭。 */
	public const OLD_PREFIX = 'ys-';

	/** 類別名最長幾個字。 */
	public const MAX_LENGTH = 60;

	/** 其他常見外掛與佈景自己的開頭（STYLE_RESERVED、CLASS_PREFIX_UTILITY 沒列到的）。 */
	private const VENDOR_TOKENS = [
		'wc', 'woocommerce', 'elementor', 'blocksy', 'greenshift', 'swiper', 'js', 'no', 'logged', 'wpcf7', 'product', 'cart', 'checkout',
		// WordPress 自己加在 body 與文章外框上的。
		'single', 'archive', 'category', 'tag', 'tax', 'term', 'author', 'attachment', 'postid', 'pageid', 'parent', 'paged',
	];

	/** 最多記幾個名稱。 */
	private const MAX_NAMES = 2000;

	/** 給 AI 看的命名法則（site-info、錯誤訊息共用；詳細版在 guide greenshift）。 */
	public const RULES = '格式是「站台前綴-元件-部位」，例 lumo-card、lumo-card-title；變化用兩個連字號，例 lumo-card--dark。'
		. '只用小寫英數與連字號、至少兩段、最多 60 字。站上已經有一套類別就沿用它的前綴；沒有就從網站或品牌名稱取 2～8 個字母，整站固定用同一個。'
		. '名稱寫用途（card、hero、price），不寫長相（blue、big、left20）。';

	/**
	 * 站上用 filter 指定的前綴；沒有掛 filter 回空陣列（＝不限制）。
	 *
	 * @return string[]
	 */
	public static function required_prefixes(): array {
		if ( ! has_filter( 'ys_mcp_greenshift_class_prefixes' ) ) {
			return [];
		}
		/**
		 * greenshift-class-upsert 只收這些開頭的全域類別名（1.7.2 起沒有掛這個 filter 就不限制）。
		 *
		 * @param string[] $prefixes 前綴。
		 */
		$prefixes = (array) apply_filters( 'ys_mcp_greenshift_class_prefixes', [ self::OLD_PREFIX ] );
		$prefixes = array_values( array_filter( $prefixes, static fn( $p ): bool => is_string( $p ) && 1 === preg_match( '/^[a-z][a-z0-9-]*$/D', $p ) ) );
		return [] === $prefixes ? [ self::OLD_PREFIX ] : $prefixes;
	}

	/**
	 * 這個全域類別是不是 class-upsert 管的（可以改）。
	 *
	 * @param string $value 類別名。
	 */
	public static function is_managed( string $value ): bool {
		$prefixes = self::required_prefixes();
		foreach ( [] === $prefixes ? [ self::OLD_PREFIX ] : $prefixes as $prefix ) {
			if ( 0 === strpos( $value, $prefix ) ) {
				return true;
			}
		}
		return in_array( $value, (array) YSSettings::get( self::SETTING ), true );
	}

	/**
	 * 這個名稱能不能當全域類別名（空字串＝可以）。不看站上有沒有同名、也不看模組（呼叫端另外查）。
	 *
	 * @param string $value 類別名。
	 */
	public static function problem( string $value ): string {
		if ( 1 !== preg_match( '/^[a-z0-9-]+$/D', $value ) || strlen( $value ) > self::MAX_LENGTH ) {
			return '只能用小寫英數與連字號，最多 ' . self::MAX_LENGTH . ' 字';
		}
		$prefixes = self::required_prefixes();
		if ( [] !== $prefixes ) {
			foreach ( $prefixes as $prefix ) {
				if ( 0 === strpos( $value, $prefix ) && strlen( $value ) > strlen( $prefix ) ) {
					return '';
				}
			}
			return '這個站指定全域類別名要以 ' . implode( '、', $prefixes ) . ' 開頭';
		}
		if ( 0 === strpos( $value, self::OLD_PREFIX ) && strlen( $value ) > strlen( self::OLD_PREFIX ) ) {
			return ''; // 以前就收的名稱，規則不變。
		}
		if ( self::is_managed( $value ) ) {
			return '';
		}
		if ( 1 !== preg_match( '/^[a-z][a-z0-9]+(?:-{1,2}[a-z0-9]+)+$/D', $value ) ) {
			return '至少要有兩段、用連字號隔開，第一段是 2 個字以上、字母開頭的站台前綴';
		}
		foreach ( YSModuleRegistrations::STYLE_RESERVED as $reserved ) {
			if ( 0 === strpos( $value, $reserved ) ) {
				return '「' . $reserved . '」開頭是 GreenShift、WordPress 或佈景自己的類別';
			}
		}
		$token = (string) strtok( $value, '-' );
		if ( in_array( $token, self::VENDOR_TOKENS, true ) ) {
			return '「' . $token . '-」開頭是 WordPress 或其他外掛自己的類別';
		}
		foreach ( YSModuleRegistrations::CLASS_PREFIX_UTILITY as $label => $tokens ) {
			if ( in_array( $token, $tokens, true ) ) {
				return '「' . $token . '-」開頭太通用（' . $label . '），會跟佈景或外掛的樣式互相影響；前面加上站台前綴，例 lumo-' . $value;
			}
		}
		return '';
	}

	/** 其他拒收訊息裡「另取什麼名稱」的說法。 */
	public static function hint(): string {
		$prefixes = self::required_prefixes();
		return [] === $prefixes ? '站台前綴開頭（例 lumo-card；命名法則見 site-info 的 class_naming）' : implode( '、', $prefixes ) . ' 開頭';
	}

	/** 完整的命名說明（site-info 的 class_naming、名稱不合時的訊息）。 */
	public static function rules(): string {
		$prefixes = self::required_prefixes();
		return ( [] === $prefixes ? '' : '這個站指定全域類別名要以 ' . implode( '、', $prefixes ) . ' 開頭。' ) . self::RULES;
	}

	/**
	 * 記下 class-upsert 新增的類別（之後才改得動）。本來就認得的不記。
	 *
	 * @param string $value 類別名。
	 * @return bool 之後能不能改。
	 */
	public static function remember( string $value ): bool {
		YSSettings::flush_cache(); // 讀最新的，不蓋掉別的請求剛記下的。
		if ( self::is_managed( $value ) ) {
			return true;
		}
		$names   = (array) YSSettings::get( self::SETTING );
		$names[] = $value;
		return YSSettings::set( self::SETTING, $names ) && self::is_managed( $value );
	}

	/**
	 * 設定值清理：只留合格的名稱、去重、最多 MAX_NAMES 個（超過時留最新的）。
	 *
	 * @param mixed $value 原始值。
	 * @return string[]
	 */
	public static function normalize( $value ): array {
		$out = [];
		foreach ( is_array( $value ) ? $value : [] as $name ) {
			if ( is_string( $name ) && strlen( $name ) <= self::MAX_LENGTH && 1 === preg_match( '/^[a-z][a-z0-9-]*$/D', $name ) ) {
				$out[ $name ] = true;
			}
		}
		return array_slice( array_map( 'strval', array_keys( $out ) ), -self::MAX_NAMES );
	}
}
