<?php
/**
 * YS CART 檔案匯入：要寫進網站的貨號有沒有跟別的商品、別的規格重複。
 *
 * - 新的商品、新的規格：貨號已經有人用（商品或規格都算），或同一個檔案前面已經用過 → 不合格。
 *   YS CART 存檔不擋重複的貨號，建下去就會變成兩件同貨號；常見的是把規格的貨號當成商品的貨號，多建一件商品。
 * - 改貨號改成別件已經在用的：有些店會讓兩件商品同貨號，只提醒，不擋。
 * - 全形的貨號（ＴＥＡ－１）轉成半形後網站上有：是同一個貨號打成全形，不合格。
 * 自己這件商品的貨號，它的規格可以用一樣的。
 *
 * 一批一批查：load() 先把這一批要用的貨號一次查好，check() 逐件看。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartImportSkus {

	/** @var array<string, array<int, array{sku: string, product: int, variant: int, name: string}>> 貨號（小寫、半形）=> 網站上用這個貨號的。 */
	private array $owners = [];

	/** @var array<string, array{0: string, 1: int, 2: bool}> 這個檔案前面已經用掉的貨號（小寫、半形）=> [ 哪一件, 行號, 是不是規格的 ]。 */
	private array $claimed = [];

	/**
	 * 查好這一批要用的貨號。
	 *
	 * @param array<int, array<string, mixed>> $list 每一件的 row 與 sku（見 wanted()）。
	 */
	public function load( array $list ): void {
		$skus = [];
		foreach ( $list as $one ) {
			foreach ( self::wanted( $one['row'], $one['sku'] ) as $want ) {
				$skus[] = $want['sku'];
				$skus[] = self::half( $want['sku'] );
			}
		}
		$this->owners = [];
		foreach ( [] === $skus ? [] : YSCartImportSite::sku_owners( $skus ) as $owner ) {
			$this->owners[ self::key( $owner['sku'] ) ][] = $owner;
		}
	}

	/**
	 * 看一件：不合格的原因加進 errors，提醒加進 notes（跟別件同貨號的另外記 same_sku）。
	 *
	 * @param array<string, mixed> $got    比對的結果（YSCartImportDiff::RESULT）。
	 * @param string               $sku    新增的商品要用的貨號；更新的是空字串。
	 * @param int                  $id     網站上的商品 ID；0＝新增。
	 * @param int                  $line   行號。
	 * @param bool                 $custom 自己的表格（說明的寫法不同）。
	 * @return array<string, mixed>
	 */
	public function check( array $got, string $sku, int $id, int $line, bool $custom ): array {
		foreach ( self::wanted( $got['row'], $sku ) as $want ) {
			$site = $this->owners[ self::key( $want['sku'] ) ] ?? [];
			$full = self::half( $want['sku'] ) !== $want['sku'];
			$same = array_values( array_filter( $site, static fn( array $o ): bool => mb_strtolower( $o['sku'] ) === mb_strtolower( $want['sku'] ) && ! self::own( $o, $want, $id ) ) );
			$text = $want['text'];
			if ( [] !== $same ) {
				$who = implode( __( '、', 'ys-mcp' ), array_slice( array_column( $same, 'name' ), 0, 3 ) );
				if ( ! $want['new'] ) {
					$got['notes'][]           = sprintf( /* translators: 1: 哪個貨號 2: 網站上用同一個貨號的 */ __( '%1$s跟%2$s的貨號一樣；之後用貨號匯入會對到好幾件。', 'ys-mcp' ), $text, $who );
					$got['marks']['same_sku'] = true;
				} elseif ( '' !== $want['variant'] || 0 === $same[0]['variant'] ) {
					$got['errors'][] = sprintf(
						'' !== $want['variant']
							/* translators: 1: 哪個貨號 2: 網站上用同一個貨號的 */
							? __( '%1$s已經是%2$s的貨號，請換一個。', 'ys-mcp' )
							/* translators: 1: 哪個貨號 2: 網站上用同一個貨號的 */
							: __( '%1$s已經是%2$s的貨號。要改那件商品請填它的 ID（或用 match_by: sku）；要新增請換一個貨號。', 'ys-mcp' ),
						$text,
						$who
					);
				} else {
					$got['errors'][] = $custom
						/* translators: 1: 哪個貨號 2: 網站上用同一個貨號的 3: 商品 ID；parent、variant_sku 是欄位代號 */
						? sprintf( __( '%1$s是%2$s的貨號，不是新商品。要改那個規格，請加一欄「父商品」對到 parent，這一列填 id:%3$s（貨號那一欄就會當成規格的貨號；也可以把它對到 variant_sku）。要新增商品請換一個貨號。', 'ys-mcp' ), $text, $who, $same[0]['product'] )
						/* translators: 1: 哪個貨號 2: 網站上用同一個貨號的 3: 商品 ID 4: 規格 ID */
						: sprintf( __( '%1$s是%2$s的貨號，不是新商品。要改那個規格，請在「ID」填 %3$s、「規格ID」填 %4$s。要新增商品請換一個貨號。', 'ys-mcp' ), $text, $who, $same[0]['product'], $same[0]['variant'] );
				}
			} elseif ( $full && [] !== $site ) {
				$got['errors'][] = sprintf( /* translators: 1: 哪個貨號 2: 網站上的貨號 3: 哪一件 */ __( '%1$s是全形字，網站上的寫法是「%2$s」（%3$s）。請改成網站上的寫法再填一次。', 'ys-mcp' ), $text, $site[0]['sku'], $site[0]['name'] );
			}
			$got = $this->claim( $got, $want, $id > 0 ? "#{$id}" : "l{$line}", $line );
		}
		return $got;
	}

	/**
	 * 寫入之前再看一次：要新增的商品、規格的貨號，核准之後有沒有被別件用掉。
	 *
	 * @param array<string, mixed> $item 一件（YSCartImportFilePlan 的 items）。
	 * @return string 空字串＝沒有；其他＝說明。
	 */
	public static function taken( array $item ): string {
		$id   = (int) $item['id'];
		$sku  = 'create' === $item['action'] ? (string) $item['sku'] : '';
		$self = new self();
		$self->load(
			[
				[
					'row' => $item['row'],
					'sku' => $sku,
				],
			]
		);
		foreach ( self::wanted( $item['row'], $sku ) as $want ) {
			foreach ( $want['new'] ? ( $self->owners[ self::key( $want['sku'] ) ] ?? [] ) : [] as $owner ) {
				if ( ! self::own( $owner, $want, $id ) ) {
					return sprintf( /* translators: 1: 哪個貨號 2: 被誰用掉 */ __( '核准之後，%1$s被%2$s用掉了，沒有寫入。如果那就是同一件商品（例如同一份檔案已經匯入過），不用再匯入；不是的話請換一個貨號，再把這一件重新匯入。', 'ys-mcp' ), $want['text'], $owner['name'] );
				}
			}
		}
		return '';
	}

	/**
	 * 同一個檔案裡用過的貨號：新的再用一次＝不合格，改貨號的只提醒。同一件商品的貨號跟它的規格一樣沒關係。
	 *
	 * @param array<string, mixed> $got  比對的結果。
	 * @param array<string, mixed> $want 要用的貨號。
	 * @param string               $item 哪一件。
	 * @param int                  $line 行號。
	 * @return array<string, mixed>
	 */
	private function claim( array $got, array $want, string $item, int $line ): array {
		$key  = self::key( $want['sku'] );
		$used = $this->claimed[ $key ] ?? null;
		if ( null === $used ) {
			$this->claimed[ $key ] = [ $item, $line, '' !== $want['variant'] ];
			return $got;
		}
		if ( $used[0] === $item && ! ( $used[2] && '' !== $want['variant'] ) ) {
			$this->claimed[ $key ][2] = $used[2] || '' !== $want['variant'];
			return $got;
		}
		if ( $want['new'] ) {
			$got['errors'][] = $used[0] === $item
				/* translators: %s: 哪個貨號 */
				? sprintf( __( '%s同一件商品有兩個規格用一樣的貨號，請改成不同的。', 'ys-mcp' ), $want['text'] )
				/* translators: 1: 哪個貨號 2: 行號 */
				: sprintf( __( '%1$s跟第 %2$s 行用一樣的貨號，請改成不同的。', 'ys-mcp' ), $want['text'], $used[1] );
		} else {
			$got['notes'][] = $used[0] === $item
				/* translators: %s: 哪個貨號 */
				? sprintf( __( '%s同一件商品有兩個規格用一樣的貨號；之後用貨號匯入會對到好幾件。', 'ys-mcp' ), $want['text'] )
				/* translators: 1: 哪個貨號 2: 行號 */
				: sprintf( __( '%1$s跟第 %2$s 行用一樣的貨號；之後用貨號匯入會對到好幾件。', 'ys-mcp' ), $want['text'], $used[1] );

			$got['marks']['same_sku'] = true;
		}
		return $got;
	}

	/**
	 * 這一件會寫進網站的貨號。
	 *
	 * @param array<string, mixed> $row yscart-products-import 的列。
	 * @param string               $sku 新增的商品要用的貨號（不合格的 row 是空的，還是要看它的貨號是誰的）；更新的是空字串。
	 * @return array<int, array{sku: string, text: string, new: bool, variant: string}> text：說明用的稱呼（目前畫面的語言）；variant：空字串＝商品自己的；其他＝哪一個規格（新的是 new）。
	 */
	private static function wanted( array $row, string $sku ): array {
		$out = [];
		$add = static function ( $value, string $text, bool $new, string $variant ) use ( &$out ): void {
			if ( '' !== (string) $value ) {
				$out[] = [
					'sku'     => (string) $value,
					'text'    => $text,
					'new'     => $new,
					'variant' => $variant,
				];
			}
		};
		$own = (string) ( '' !== $sku ? $sku : ( $row['sku'] ?? '' ) );
		$add( $own, sprintf( /* translators: %s: 貨號 */ '' !== $sku ? __( '貨號「%s」', 'ys-mcp' ) : __( '貨號改成「%s」', 'ys-mcp' ), $own ), '' !== $sku, '' );
		foreach ( array_merge( (array) ( $row['variants'] ?? [] ), (array) ( $row['variant_changes']['add'] ?? [] ) ) as $v ) {
			$add( $v['sku'] ?? '', sprintf( /* translators: 1: 規格名稱 2: 貨號 */ __( '規格「%1$s」的貨號「%2$s」', 'ys-mcp' ), implode( ' / ', $v['attributes'] ), (string) ( $v['sku'] ?? '' ) ), true, 'new' );
		}
		foreach ( (array) ( $row['variant_changes']['update'] ?? [] ) as $v ) {
			$add( $v['sku'] ?? '', sprintf( /* translators: 1: 規格 ID 2: 新的貨號 */ __( '規格 #%1$s 的貨號改成「%2$s」', 'ys-mcp' ), $v['variant_id'], (string) ( $v['sku'] ?? '' ) ), false, (string) $v['variant_id'] );
		}
		return $out;
	}

	/**
	 * 是不是自己：商品的貨號跟自己的規格一樣、規格的貨號跟自己的商品一樣都沒關係；同一件商品的兩個規格不行。
	 *
	 * @param array<string, mixed> $owner 網站上用這個貨號的。
	 * @param array<string, mixed> $want  要用的。
	 * @param int                  $id    自己的商品 ID。
	 */
	private static function own( array $owner, array $want, int $id ): bool {
		return $owner['product'] === $id && ( '' === $want['variant'] || 0 === $owner['variant'] || (string) $owner['variant'] === $want['variant'] );
	}

	/**
	 * 比貨號用：不分大小寫、全形半形。
	 *
	 * @param string $sku 貨號。
	 */
	private static function key( string $sku ): string {
		return mb_strtolower( self::half( $sku ) );
	}

	/**
	 * 全形英數字與符號、空白 → 半形。
	 *
	 * @param string $sku 貨號。
	 */
	private static function half( string $sku ): string {
		return function_exists( 'mb_convert_kana' ) ? mb_convert_kana( $sku, 'as', 'UTF-8' ) : $sku;
	}
}
