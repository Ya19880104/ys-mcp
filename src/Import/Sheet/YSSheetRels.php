<?php
/**
 * 讀試算表：.xlsx 裡「哪個編號指到哪個檔案」的清單（*.rels）。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetRels {

	/**
	 * 某個檔案的關聯清單；沒有清單回空陣列。連到外面的（網址）不收。
	 *
	 * @param YSSheetPackage $package 檔案。
	 * @param string         $part    哪個檔案的（空字串＝最外層）。
	 * @return array<string, array{type: string, target: string}> 編號 => 種類（最後一段，例 worksheet）與檔案。
	 */
	public static function read( YSSheetPackage $package, string $part ): array {
		$cut  = strrpos( $part, '/' );
		$dir  = false === $cut ? '' : substr( $part, 0, $cut + 1 );
		$name = $dir . '_rels/' . ( false === $cut ? $part : substr( $part, $cut + 1 ) ) . '.rels';
		if ( ! $package->has( $name ) ) {
			return [];
		}
		return (array) $package->xml(
			$name,
			static function ( \XMLReader $reader ) use ( $dir, $name ): array {
				$out = [];
				while ( $reader->read() ) {
					if ( \XMLReader::ELEMENT !== $reader->nodeType || 'Relationship' !== $reader->localName || 'External' === $reader->getAttribute( 'TargetMode' ) ) {
						continue;
					}
					$type = (string) $reader->getAttribute( 'Type' );

					$out[ (string) $reader->getAttribute( 'Id' ) ] = [
						'type'   => substr( $type, (int) strrpos( $type, '/' ) + 1 ),
						'target' => self::resolve( $dir, (string) $reader->getAttribute( 'Target' ) ),
					];
					if ( count( $out ) > YSSheetPackage::MAX_ENTRIES ) {
						throw YSSheetException::too_big( "{$name} 裡的項目太多" );
					}
				}
				return $out;
			}
		);
	}

	/**
	 * 相對位置 → 從最外層算的位置。
	 *
	 * @param string $dir    所在資料夾（結尾有 /，最外層是空字串）。
	 * @param string $target 寫的位置（/ 開頭＝從最外層算）。
	 * @throws YSSheetException 指到壓縮檔外面。
	 */
	private static function resolve( string $dir, string $target ): string {
		$target = str_replace( '\\', '/', $target );
		$out    = [];
		foreach ( explode( '/', '/' === substr( $target, 0, 1 ) ? $target : $dir . $target ) as $step ) {
			if ( '..' === $step ) {
				if ( [] === $out ) {
					throw YSSheetException::unsafe( '裡面有指到檔案外面的路徑' );
				}
				array_pop( $out );
			} elseif ( '' !== $step && '.' !== $step ) {
				$out[] = $step;
			}
		}
		return implode( '/', $out );
	}
}
