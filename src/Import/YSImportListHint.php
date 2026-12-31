<?php
/**
 * 自己的表格（format=custom）：一格放了好幾項，但分隔的字跟 list_separator 不一樣時的提醒。
 *
 * 不替使用者猜：照 list_separator 拆不開的整格就是一項（例如多出一個叫「上衣、外套」的分類），只說是哪一欄、像是用什麼字分開。
 *
 * @package YangSheep\MCP\Import
 */

namespace YangSheep\MCP\Import;

defined( 'ABSPATH' ) || exit;

final class YSImportListHint {

	/** 表格常用來分開好幾項的字。斜線常常是名稱的一部分（T恤/上衣），只有屬性選項（S/M/L）才看。 */
	private const MARKS = [ '、', ',', '，', ';', '；', '|', '｜', "\n" ];

	/** @var string 現在的分隔字。 */
	private string $sep;

	/** @var array<string, array{count: int, example: string, marks: array<string, int>}> 欄名 => 幾格、第一個例子、像是用什麼分開。 */
	private array $seen = [];

	/** @param string $sep list_separator。 */
	public function __construct( string $sep ) {
		$this->sep = $sep;
	}

	/**
	 * 看一格。
	 *
	 * @param string $column 欄名。
	 * @param string $cell   那一格的文字。
	 * @param bool   $slash  斜線也算（屬性選項）。
	 */
	public function look( string $column, string $cell, bool $slash = false ): void {
		if ( '' === $cell || '' === $this->sep || str_contains( $cell, $this->sep ) ) {
			return;
		}
		$url = 1 === preg_match( '~^\s*https?://~i', $cell );
		foreach ( $slash && ! $url ? array_merge( self::MARKS, [ '/', '／' ] ) : self::MARKS as $mark ) {
			$parts = array_filter( array_map( 'trim', explode( $mark, $cell ) ), static fn( string $p ): bool => '' !== $p && ( ! $url || 1 === preg_match( '~^https?://~i', $p ) ) );
			if ( count( $parts ) < 2 ) {
				continue;
			}
			$this->seen[ $column ]          = $this->seen[ $column ] ?? [
				'count'   => 0,
				'example' => mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', $cell ) ), 0, 40 ),
				'marks'   => [],
			];
			$this->seen[ $column ]['count']++;
			$this->seen[ $column ]['marks'][ $mark ] = ( $this->seen[ $column ]['marks'][ $mark ] ?? 0 ) + 1;
			return;
		}
	}

	/**
	 * 每一欄一句。
	 *
	 * @return string[]
	 */
	public function notes(): array {
		$out = [];
		foreach ( $this->seen as $column => $s ) {
			arsort( $s['marks'] );
			$mark  = (string) array_key_first( $s['marks'] );
			$out[] = sprintf(
				"\n" === $mark
					/* translators: 1: 欄名 2: 數量 3: 例子 4: 分隔字 */
					? __( '「%1$s」有 %2$s 格看起來放了好幾項（例如「%3$s」），但不是用「%4$s」分開，整格會當成一項。是好幾項的話，把 list_separator 設成換行；本來就是一項不用改。', 'ys-mcp' )
					/* translators: 1: 欄名 2: 數量 3: 例子 4: 分隔字 5: 看起來用的分隔字 */
					: __( '「%1$s」有 %2$s 格看起來放了好幾項（例如「%3$s」），但不是用「%4$s」分開，整格會當成一項。是好幾項的話，把 list_separator 設成「%5$s」；本來就是一項不用改。', 'ys-mcp' ),
				$column,
				$s['count'],
				$s['example'],
				$this->sep,
				$mark
			);
		}
		return array_slice( $out, 0, 10 );
	}
}
