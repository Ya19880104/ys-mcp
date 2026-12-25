<?php
/**
 * 讀試算表：樣式檔——儲存格的樣式編號對到哪個數字格式。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetStyles {

	/** 最多幾種樣式（Excel 的上限是 6 萬多）、幾種數字格式（Excel 是兩百多種）。 */
	private const MAX       = 100000;
	private const MAX_CODES = 20000;

	/** 解析好的格式最多留幾種；超過就重來，不讓它一直長。 */
	private const KEEP = 500;

	/** @var int[] 第幾個樣式 => 格式編號。 */
	private array $ids = [];

	/** @var array<int, string> 格式編號 => 格式碼（寫在檔案裡的）。 */
	private array $codes = [];

	/** @var array<int, YSSheetFormat> 格式編號 => 解析好的格式（用到才做）。 */
	private array $made = [];

	/** @var YSSheetFormat 一般格式。 */
	private YSSheetFormat $general;

	/**
	 * @param YSSheetPackage $package 檔案。
	 * @param string         $part    樣式檔（空字串＝沒有）。
	 */
	public function __construct( YSSheetPackage $package, string $part ) {
		$this->general = YSSheetFormat::builtin( 0 );
		if ( '' === $part || ! $package->has( $part ) ) {
			return;
		}
		$package->xml(
			$part,
			function ( YSSheetReader $reader ): void {
				$in = '';
				while ( $reader->read() ) {
					if ( \XMLReader::ELEMENT !== $reader->nodeType ) {
						continue;
					}
					if ( 1 === $reader->depth ) {
						$in = $reader->localName; // numFmts、cellStyleXfs、cellXfs、dxfs…
					} elseif ( 'numFmts' === $in && 'numFmt' === $reader->localName ) {
						$this->codes[ (int) $reader->getAttribute( 'numFmtId' ) ] = mb_substr( (string) $reader->getAttribute( 'formatCode' ), 0, YSSheetFormat::MAX_CODE );
					} elseif ( 'cellXfs' === $in && 'xf' === $reader->localName ) {
						$this->ids[] = (int) $reader->getAttribute( 'numFmtId' );
					}
					if ( count( $this->ids ) > self::MAX || count( $this->codes ) > self::MAX_CODES ) {
						throw YSSheetException::too_big( '儲存格的格式太多種' );
					}
				}
			}
		);
	}

	/**
	 * 第幾個樣式的格式（沒寫、超出範圍＝一般格式）。
	 *
	 * @param string|null $index 樣式編號。
	 */
	public function format( ?string $index ): YSSheetFormat {
		$id = null === $index ? null : ( $this->ids[ (int) $index ] ?? null );
		if ( null === $id ) {
			return $this->general;
		}
		if ( ! isset( $this->made[ $id ] ) ) {
			$this->made        = count( $this->made ) < self::KEEP ? $this->made : [];
			$this->made[ $id ] = isset( $this->codes[ $id ] ) ? new YSSheetFormat( $this->codes[ $id ] ) : YSSheetFormat::builtin( $id );
		}
		return $this->made[ $id ];
	}
}
