<?php
/**
 * 一格的新值：整理成 YS CACHE 收得下的型別，不合的說哪裡不對（純函式）
 *
 * YS CACHE 收到不合的值不會報錯：開關收到字串 "false" 會當成開，數字超出範圍會改成上下限，看不懂的選項會換成預設。
 * 所以在開核准單之前就先擋下來。
 *
 * @package YangSheep\MCP\Tools\YSCache
 */

namespace YangSheep\MCP\Tools\YSCache;

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\YSCart\YSCartFieldLimits;
use YangSheep\MCP\Tools\YSCart\YSCartForm;

defined( 'ABSPATH' ) || exit;

final class YSCacheInput {

	/** 多行文字最多幾個位元組（YS CACHE 的上限）。 */
	private const MAX_BYTES = 12000;

	/** 遮過的值長這樣（編號只顯示後 4 碼、YS CACHE 畫面上的金鑰、YS MCP 的遮蔽字樣）。 */
	private const MASKED = '/••|\*{4,}/u';

	/**
	 * 整理一格的新值。
	 *
	 * @param array<string, mixed> $m     這一格（YSCacheFields::all() 的一筆）。
	 * @param mixed                $value 新值。
	 * @return array{0: mixed, 1: string} [ 整理好的值, 錯在哪裡（空字串＝可以） ]
	 */
	public static function clean( array $m, $value ): array {
		switch ( $m['kind'] ) {
			case 'checkbox':
				$on = YSCartFieldLimits::on_off( $value );
				return [ $on, null === $on ? '是開關，只能給 true 或 false。' : '' ];
			case 'number':
				return self::number( $m, $value );
			case 'select':
				$one = is_string( $value ) ? trim( $value ) : '';
				return [ $one, isset( $m['names'][ $one ] ) ? '' : '沒有這個選項。可以選：' . self::choices( $m['names'] ) . '。' ];
			default:
				if ( ! is_string( $value ) ) {
					return [ '', '要給文字（多行的一行一筆，用換行隔開）。' ];
				}
				$text = self::text( $value );
				return [ $text, strlen( $text ) > self::MAX_BYTES ? '太長，最多 12,000 位元組（中文約 4,000 字）。' : self::odd_line( $text ) ];
		}
	}

	/**
	 * 數字：要是數字、在範圍裡、合刻度。
	 *
	 * @param array<string, mixed> $m     這一格。
	 * @param mixed                $value 新值。
	 * @return array{0: mixed, 1: string}
	 */
	private static function number( array $m, $value ): array {
		$whole = 1 == $m['step']; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 1 與 1.0 都算整數。
		$text  = is_int( $value ) || is_float( $value ) || is_string( $value ) ? trim( YSCartForm::scalar( $value ) ) : '';
		$range = $m['min'] . '～' . $m['max'] . '（' . $m['unit'] . '）';
		if ( 1 !== preg_match( $whole ? '/^-?\d+$/D' : '/^-?\d+(\.\d+)?$/D', $text ) ) {
			return [ null, '要給' . ( $whole ? '整數' : '數字' ) . '，範圍 ' . $range . '。' ];
		}
		$number = $whole ? (int) $text : (float) $text;
		if ( $number < $m['min'] || $number > $m['max'] ) {
			return [ $number, '超出範圍，只能 ' . $range . '。' ];
		}
		$steps = $number / $m['step'];
		return [ $number, abs( $steps - round( $steps ) ) > 0.000001 ? '最小刻度是 ' . $m['step'] . '。' : '' ];
	}

	/**
	 * 文字：換行統一、頭尾空白拿掉。
	 *
	 * @param string $value 文字。
	 */
	public static function text( string $value ): string {
		return trim( str_replace( [ "\r\n", "\r" ], "\n", $value ) );
	}

	/**
	 * 有「<」或看不見的字元的行；沒有回空字串。
	 *
	 * YS CACHE 會把 < 到 > 之間當成 HTML 標籤刪掉；沒有 > 的話，後面每一行都一起不見。
	 *
	 * @param string $text 文字。
	 */
	private static function odd_line( string $text ): string {
		foreach ( self::numbered( $text ) as $at => $line ) {
			if ( false !== strpos( $line, '<' ) ) {
				return "第 {$at} 行（{$line}）有「<」，YS CACHE 會把它跟後面的內容一起刪掉。請拿掉。";
			}
			if ( 0 !== preg_match( '/[\p{Cc}\p{Cf}]/u', $line ) ) {
				return "第 {$at} 行有看不見的字元（Tab、控制字元），請拿掉。";
			}
		}
		return '';
	}

	/**
	 * 多行文字拆成一行一筆（空行不算，但佔行號）。
	 *
	 * @param string $value 文字。
	 * @return array<int, string> 第幾行 => 內容。
	 */
	public static function numbered( string $value ): array {
		$out = [];
		foreach ( explode( "\n", self::text( $value ) ) as $i => $line ) {
			$out[ $i + 1 ] = trim( $line );
		}
		return array_filter( $out, static fn( string $line ): bool => '' !== $line );
	}

	/**
	 * 多行文字拆成一行一筆（空行不算）。
	 *
	 * @param string $value 文字。
	 * @return string[]
	 */
	public static function lines( string $value ): array {
		return array_values( self::numbered( $value ) );
	}

	/**
	 * 幾行列成一句，每一行加「」，看得出是一行還是兩行。
	 *
	 * @param string[] $lines 幾行。
	 * @param int      $max   最多列幾行。
	 */
	public static function quoted( array $lines, int $max = 5 ): string {
		$first = YSAdminUi::sentences( array_map( static fn( string $line ): string => sprintf( /* translators: %s: 一行內容 */ __( '「%s」', 'ys-mcp' ), $line ), array_slice( $lines, 0, $max ) ) );
		return count( $lines ) > $max ? sprintf( /* translators: 1: 前幾行 2: 一共幾行 */ __( '%1$s等 %2$d 行', 'ys-mcp' ), $first, count( $lines ) ) : $first;
	}

	/**
	 * 兩個值一樣嗎。
	 *
	 * @param array<string, mixed> $m 這一格。
	 * @param mixed                $a 值。
	 * @param mixed                $b 值。
	 */
	public static function same( array $m, $a, $b ): bool {
		if ( 'checkbox' === $m['kind'] ) {
			$a = YSCartFieldLimits::on_off( $a );
			return null !== $a && $a === YSCartFieldLimits::on_off( $b );
		}
		if ( 'textarea' === $m['kind'] && is_string( $a ) && is_string( $b ) ) {
			return self::lines( $a ) === self::lines( $b );
		}
		return is_scalar( $a ) && is_scalar( $b ) && YSCartForm::same_value( $a, $b );
	}

	/**
	 * 值裡有沒有遮過的字樣。
	 *
	 * @param mixed $value 值。
	 */
	public static function is_masked( $value ): bool {
		return YSSecretMasker::holds_mask( $value ) || ( is_string( $value ) && 1 === preg_match( self::MASKED, $value ) );
	}

	/**
	 * 選項列成一句。
	 *
	 * @param array<string, string> $names 選項 => 名稱。
	 */
	private static function choices( array $names ): string {
		$out = [];
		foreach ( $names as $value => $name ) {
			$out[] = $value . '（' . $name . '）';
		}
		return implode( '、', $out );
	}
}
