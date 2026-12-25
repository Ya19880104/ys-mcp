<?php
/**
 * 讀試算表：看懂一個數字格式（#,##0、yyyy/m/d、00000…），只看會影響「使用者會打什麼字」的部分（純函式）。
 *
 * 一個格式最多四段（正數；負數；零；文字），只看第一段。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetFormat {

	/** 格式碼最多幾個字（Excel 的上限）。 */
	public const MAX_CODE = 255;

	/** 內建格式（不會寫在檔案裡，只有編號）；27～58 是中日韓版的日期與時間。 */
	private const BUILTIN = [
		1  => '0',
		2  => '0.00',
		3  => '#,##0',
		4  => '#,##0.00',
		5  => '$#,##0',
		6  => '$#,##0',
		7  => '$#,##0.00',
		8  => '$#,##0.00',
		9  => '0%',
		10 => '0.00%',
		11 => '0.00E+00',
		12 => '# ?/?',
		13 => '# ??/??',
		14 => 'yyyy/m/d',
		15 => 'd-mmm-yy',
		16 => 'd-mmm',
		17 => 'mmm-yy',
		18 => 'h:mm AM/PM',
		19 => 'h:mm:ss AM/PM',
		20 => 'h:mm',
		21 => 'h:mm:ss',
		22 => 'yyyy/m/d h:mm',
		27 => 'e/m/d',
		28 => 'e/m/d',
		29 => 'e/m/d',
		30 => 'm/d/yy',
		31 => 'yyyy/m/d',
		32 => 'h:mm',
		33 => 'h:mm:ss',
		34 => 'h:mm',
		35 => 'h:mm:ss',
		36 => 'e/m/d',
		37 => '#,##0',
		38 => '#,##0',
		39 => '#,##0.00',
		40 => '#,##0.00',
		41 => '#,##0',
		42 => '$#,##0',
		43 => '#,##0.00',
		44 => '$#,##0.00',
		45 => 'mm:ss',
		46 => '[h]:mm:ss',
		47 => 'mm:ss.0',
		48 => '##0.0E+0',
		49 => '@',
		50 => 'e/m/d',
		51 => 'e/m/d',
		52 => 'yyyy/m/d',
		53 => 'yyyy/m/d',
		54 => 'e/m/d',
		55 => 'h:mm',
		56 => 'h:mm:ss',
		57 => 'e/m/d',
		58 => 'e/m/d',
	];

	/** @var bool 一般格式（G/通用格式）。 */
	public bool $general = false;

	/** @var bool 顯示年月日。 */
	public bool $date = false;

	/** @var bool 顯示時分秒。 */
	public bool $time = false;

	/** @var bool 累計時數（[h]:mm）。 */
	public bool $elapsed = false;

	/** @var bool 固定小數位的數字（不是一般、科學記號、分數、文字）。 */
	public bool $fixed = false;

	/** @var bool 有 % 。 */
	public bool $percent = false;

	/** @var int 顯示幾位小數。 */
	public int $decimals = 0;

	/** @var int 除以幾次 1,000 才顯示（結尾的逗號）。 */
	public int $thousands = 0;

	/** @var int 前面補 0 補到幾位（0＝不補）。 */
	public int $pad = 0;

	/** @var bool 照數值大小換格式（[<=9999999]…），畫面上的樣子不推算。 */
	public bool $conditional = false;

	/** @var array<int, string|true> 第一段拆開：true＝數字的位置，文字＝照印的字。 */
	private array $pieces = [];

	/**
	 * @param string $code 格式碼。
	 */
	public function __construct( string $code ) {
		$this->parse( mb_substr( $code, 0, self::MAX_CODE ) );
	}

	/**
	 * 內建編號的格式（不認得的當一般格式）。
	 *
	 * @param int $id 編號。
	 */
	public static function builtin( int $id ): self {
		return new self( self::BUILTIN[ $id ] ?? 'General' );
	}

	/**
	 * 補 0 的格式在畫面上的樣子（"SKU-"00000 的 12 → SKU-00012）。
	 *
	 * @param string $digits 已經補好 0 的數字。
	 */
	public function mask( string $digits ): string {
		$out  = '';
		$left = strlen( $digits );
		$need = count( array_keys( $this->pieces, true, true ) );
		foreach ( $this->pieces as $piece ) {
			if ( true !== $piece ) {
				$out .= $piece;
				continue;
			}
			$take = max( 0, $left - $need + 1 ); // 位數比格式多時，多的都放在第一個位置。
			$out .= substr( $digits, strlen( $digits ) - $left, $take );
			$left -= $take;
			--$need;
		}
		return $out;
	}

	/**
	 * 拆開第一段。
	 *
	 * @param string $code 格式碼。
	 */
	private function parse( string $code ): void {
		// 依序：引號裡的字、跳脫的字、留白與填滿、方括號、一般格式、上下午、科學記號、日期字母、其他單一字。
		preg_match_all( '/"([^"]*)"|\\\\(.)|[_*].|\[([^\]]*)\]|(General|G\/通用格式|G\/標準)|(AM\/PM|A\/P|上午\/下午)|(E[+-])|(y+|m+|d+|h+|s+|e+|g+|b+|a+)|(.)/iusS', $code, $all, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL );
		$last    = ''; // 上一個日期字母。
		$minutes = false;
		$months  = false;
		$digits  = false; // 出現過數字的位置。
		$dot     = false;
		$comma   = false;
		$commas  = 0;
		$special = false; // 科學記號、分數、文字。
		$number  = self::has_hash( $all ); // 有 # 的一定是數字：US$#,##0 的 S 是照印的字，不是秒。
		foreach ( $all as $m ) {
			if ( ';' === ( $m[8] ?? null ) ) {
				break;
			}
			if ( isset( $m[1] ) || isset( $m[2] ) ) {
				$this->pieces[] = $m[1] ?? $m[2];
			} elseif ( isset( $m[3] ) ) {
				if ( ! $number && preg_match( '/^(h+|m+|s+)$/i', $m[3] ) ) {
					$this->time    = true;
					$this->elapsed = true;
					$last          = strtolower( $m[3][0] );
				} elseif ( '$' === substr( $m[3], 0, 1 ) ) {
					$this->pieces[] = explode( '-', substr( $m[3], 1 ) )[0]; // [$NT$-404] 的 NT$。
				} elseif ( preg_match( '/^[<>=]/', $m[3] ) ) {
					$this->conditional = true;
				}
			} elseif ( isset( $m[4] ) ) {
				$this->general = true;
			} elseif ( $number && ( isset( $m[5] ) || isset( $m[7] ) ) ) {
				$this->pieces[] = $m[5] ?? $m[7];
			} elseif ( isset( $m[5] ) ) {
				$this->time = true;
			} elseif ( isset( $m[6] ) ) {
				$special = true;
			} elseif ( isset( $m[7] ) ) {
				$letter = strtolower( $m[7][0] );
				if ( 'm' === $letter && strlen( $m[7] ) < 3 && 'h' === $last ) {
					$this->time = true;
					$minutes    = false;
				} elseif ( 'm' === $letter ) {
					$minutes = strlen( $m[7] ) < 3; // 後面接秒就是分。
					$months  = true;
				} elseif ( 'h' === $letter || 's' === $letter ) {
					$this->time = true;
					if ( 's' === $letter && 'm' === $last && $minutes ) {
						$months = false;
					}
				} else {
					$this->date = true;
				}
				$last = $letter;
			} elseif ( isset( $m[8] ) ) {
				$char = $m[8];
				if ( '0' === $char || '#' === $char || '?' === $char ) {
					$digits         = true;
					$commas         = 0;
					$this->pieces[] = true;
					if ( $dot ) {
						++$this->decimals;
					} elseif ( '0' === $char || $this->pad > 0 ) {
						++$this->pad;
					}
				} elseif ( '.' === $char ) {
					$dot = true;
				} elseif ( ',' === $char ) {
					$comma = true;
					++$commas;
				} elseif ( '%' === $char ) {
					$this->percent = true;
				} elseif ( '/' === $char || '@' === $char ) {
					$special = true;
				} else {
					$this->pieces[] = $char;
				}
			}
		}
		$this->date = $this->date || $months;
		if ( $this->date || $this->time ) {
			return;
		}
		$this->fixed     = $digits && ! $special && ! $this->general;
		$this->thousands = $commas;
		if ( ! $this->fixed || $dot || $comma || $this->percent || $this->pad < 2 ) {
			$this->pad = 0;
		}
	}

	/**
	 * 第一段裡有沒有 #（引號裡、跳脫、方括號裡的不算）。
	 *
	 * @param array<int, array<int, string|null>> $all 拆開的格式碼。
	 */
	private static function has_hash( array $all ): bool {
		foreach ( $all as $m ) {
			if ( in_array( $m[8] ?? null, [ ';', '#' ], true ) ) {
				return '#' === $m[8];
			}
		}
		return false;
	}
}
