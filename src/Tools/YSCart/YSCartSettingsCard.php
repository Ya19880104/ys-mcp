<?php
/**
 * 改設定的核准單（1.5.0）：哪幾項、原來是什麼、改成什麼、會怎樣
 *
 * 用後台畫面上的名稱與選項名稱寫（「執行環境：測試環境 → 正式環境」），不寫欄位代號。
 * 名稱與選項從 YSCartFormMemo 拿（AI 讀設定時記下來的）；會怎樣看 YSCartSettingsImpact。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\I18n\YSI18n;

defined( 'ABSPATH' ) || exit;

final class YSCartSettingsCard {

	/** 前後加起來超過這麼多字，就只顯示不一樣的那一段。 */
	private const LONG = 400;

	/** 不一樣的那一段，前後各多留幾個字。 */
	private const AROUND = 30;

	/** 不一樣的那一段，原來的與改成的各最多顯示幾個字。 */
	private const MAX_PART = 1800;

	/** 換順序時，搬動的在這個數量以內就只寫搬動的；超過寫整份新的順序。 */
	private const MAX_MOVED = 8;

	/** 附上 YS CART 欄位說明的上限：改的欄位在這個數量以內才附。 */
	private const MAX_HINTS = 3;

	/** 供應商設定頁上，信用卡自己的開關 => 付款方式代號（關掉後，用它扣款的訂閱會停；見 YSCartProviderTools::method_warnings()）。 */
	private const CARD_SWITCHES = [
		'payuni_credit_enabled'   => 'ys_ec_payuni_credit',
		'shopline_credit_enabled' => 'ys_ec_shopline_credit',
	];

	/**
	 * 核准單的內容（純函式，除了供應商的使用情形與信件變數）。
	 *
	 * @param array<string, mixed> $plan YSCartSettingsTools::plan() 的結果。
	 * @return array{summary: string, rows: array<int, array<string, string>>, warnings: string[], notes: string[]}
	 */
	public static function build( array $plan ): array {
		$sec    = $plan['section'];
		$memo   = $plan['memo'];
		$rule   = (array) YSCartSettingsMap::rule( $sec['key'] );
		$blank  = 'new' === $sec['item'];
		$rows   = [];
		$added  = [];
		$hints  = [];
		$labels = [];
		foreach ( $plan['changes'] as $name => $value ) {
			$name = (string) $name;
			$m    = $memo['fields'][ $name ] ?? null;
			if ( null === $m ) {
				preg_match( YSCartSettingsForm::NEW_ROW, $name, $hit );
				$added[ $hit[0] ][ substr( $name, strlen( $hit[0] ) ) ] = $value;
				continue;
			}
			$m = YSCartSettingsTexts::field( $sec['key'], $name, $m );
			if ( in_array( $name, (array) ( $rule['images'] ?? [] ), true ) ) {
				$m = self::with_images( $m, [ $plan['expected'][ $name ] ?? null, $value ] );
			}
			$m['names'] = YSCartAppForms::names( $sec['key'], $name, [ $plan['expected'][ $name ] ?? null, $value ], $plan ) + (array) ( $m['names'] ?? [] );
			$rows[]   = [
				'label' => $m['label'],
				'value' => $blank ? self::shown( YSCartSettingsFields::text( $m, $value ) ) : self::change( $m, $plan['expected'][ $name ] ?? null, $value ),
				'tone'  => 'warning',
			];
			$labels[] = $m['label'];
			if ( isset( $m['hint'] ) ) {
				$hints[] = $m['label'] . YSI18n::colon() . $m['hint'];
			}
		}
		$kinds = YSCartSettingsMap::row_names( $sec['key'] );
		foreach ( $added as $prefix => $cells ) {
			$base     = (string) preg_replace( '/\[[^\[\]]+\]$/', '', $prefix );
			$label    = sprintf( /* translators: %s: 哪一種列（自取地點…） */ __( '新增%s', 'ys-mcp' ), isset( $kinds[ $base ] ) ? YSCartSettingsTexts::of( $kinds[ $base ] ) : __( '一列', 'ys-mcp' ) );
			$rows[]   = [
				'label' => $label,
				'value' => self::new_row( $sec['key'], $base, $cells, $memo['new'], static fn( string $cell, $value ): array => YSCartAppForms::names( $sec['key'], $prefix . $cell, [ $value ], $plan ) ),
				'tone'  => 'warning',
			];
			$labels[] = $label;
		}
		foreach ( $plan['remove'] as $one ) {
			$base     = (string) preg_replace( '/\[[^\[\]]+\]$/', '', $one['row'] );
			$label    = sprintf( /* translators: %s: 哪一種列（自取地點…） */ __( '刪掉%s', 'ys-mcp' ), isset( $kinds[ $base ] ) ? YSCartSettingsTexts::of( $kinds[ $base ] ) : __( '一列', 'ys-mcp' ) );
			$rows[]   = [
				'label' => $label,
				'value' => $one['content'],
				'tone'  => 'danger',
			];
			$labels[] = $label;
		}
		$rest = $blank ? self::defaults( $sec['key'], $memo['fields'], $plan['changes'] ) : '';
		if ( '' !== $rest ) {
			$rows[] = [
				'label' => __( '其他欄位（預先填好的）', 'ys-mcp' ),
				'value' => $rest,
				'tone'  => 'normal',
			];
		}
		$labels = array_values( array_unique( $labels ) );
		$page   = YSCartSettingsTexts::section( $sec['label'] );
		$list   = implode( __( '、', 'ys-mcp' ), array_slice( $labels, 0, 6 ) );
		$list   = count( $labels ) > 6 ? sprintf( /* translators: 1: 前幾項 2: 總共幾項 */ __( '%1$s 等 %2$d 項', 'ys-mcp' ), $list, count( $labels ) ) : $list;
		if ( $blank ) {
			$summary = sprintf( /* translators: 1: 設定區塊 2: 改了哪幾項 */ __( '新增一筆「%1$s」：%2$s', 'ys-mcp' ), $page, $list );
		} elseif ( '' === $sec['item'] ) {
			$summary = sprintf( /* translators: 1: 設定區塊 2: 改了哪幾項 */ __( '修改「%1$s」：%2$s', 'ys-mcp' ), $page, $list );
		} else {
			$summary = sprintf( /* translators: 1: 設定區塊 2: 哪一筆 3: 改了哪幾項 */ __( '修改「%1$s」（%2$s）：%3$s', 'ys-mcp' ), $page, '' !== $memo['title'] ? $memo['title'] : $sec['item'], $list );
		}
		return [
			'summary'  => $summary,
			'rows'     => $rows,
			'warnings' => self::warnings( $plan ),
			'notes'    => array_merge( YSCartAppForms::notes( $plan ), count( $labels ) <= self::MAX_HINTS ? array_values( array_unique( $hints ) ) : [] ),
		];
	}

	/**
	 * 會怎樣。
	 *
	 * @param array<string, mixed> $plan 計畫。
	 * @return string[]
	 */
	private static function warnings( array $plan ): array {
		$sec  = $plan['section'];
		$rule = (array) YSCartSettingsMap::rule( $sec['key'] );
		$out  = [];
		if ( isset( $rule['enable'] ) && array_key_exists( $rule['enable'], $plan['changes'] ) ) {
			$out = YSCartProviderTools::page_warnings( $sec['page'], true === YSCartFieldLimits::on_off( $plan['changes'][ $rule['enable'] ] ) );
		} elseif ( isset( $rule['closes'] ) && false === ( $plan['memo']['fields'][ $rule['enable'] ]['value'] ?? null ) ) {
			$out = array_merge( [ sprintf( /* translators: %s: 開關的名稱 */ __( '「%s」現在是關的，所以儲存後，這一家會整個關掉，設定頁也會收起來。', 'ys-mcp' ), $plan['memo']['fields'][ $rule['enable'] ]['label'] ) ], YSCartProviderTools::page_warnings( $sec['page'], false ) );
		}
		$out = array_merge( $out, YSCartSettingsImpact::lines( $sec['key'], $plan['changes'], $plan['expected'], $plan['memo']['fields'], 'new' === $sec['item'] ), YSCartProviderTools::method_warnings( self::closed( $plan ) ) );
		if ( 'email_template' === $sec['key'] ) {
			$out = array_merge( $out, YSCartEmailTools::content_warnings( $plan['changes'], $plan['expected'], YSCartEmailTools::variables( $sec['item'] ) ) );
		}
		if ( isset( $rule['unreviewed'] ) ) {
			$out[] = __( '這一頁是附加外掛或新版 YS CART 加的，YS MCP 不知道改了會怎樣，請先看過後台的說明再核准。', 'ys-mcp' );
		}
		return $out;
	}

	/**
	 * 這次關掉了哪些付款方式（純函式）：付款方式代號 => 名稱。
	 *
	 * @param array<string, mixed> $plan 計畫。
	 * @return array<string, string>
	 */
	private static function closed( array $plan ): array {
		$out  = [];
		$list = 'payment_setup' === $plan['section']['key'] ? ( $plan['changes']['gateway_enabled[]'] ?? null ) : null;
		foreach ( is_array( $list ) ? array_diff( (array) ( $plan['expected']['gateway_enabled[]'] ?? [] ), $list ) : [] as $id ) {
			$out[ (string) $id ] = (string) ( $plan['memo']['fields']['gateway_enabled[]']['names'][ $id ] ?? $id );
		}
		foreach ( array_intersect_key( self::CARD_SWITCHES, $plan['changes'] ) as $name => $id ) {
			if ( false === YSCartFieldLimits::on_off( $plan['changes'][ $name ] ) ) {
				$out[ $id ] = (string) ( $plan['memo']['fields'][ $name ]['label'] ?? $id );
			}
		}
		return $out;
	}

	/**
	 * 圖片欄位存的是媒體庫編號：核准單上寫檔名。
	 *
	 * @param array<string, mixed> $m   欄位說明。
	 * @param array<int, mixed>    $ids 舊值與新值。
	 * @return array<string, mixed>
	 */
	private static function with_images( array $m, array $ids ): array {
		foreach ( $ids as $id ) {
			$m['names'][ YSCartForm::scalar( $id ) ] = (int) $id > 0 ? sprintf( /* translators: 1: 圖片編號 2: 檔名 */ __( '圖片 #%1$d（%2$s）', 'ys-mcp' ), (int) $id, wp_basename( (string) get_attached_file( (int) $id ) ) ) : __( '沒有圖片', 'ys-mcp' );
		}
		return $m;
	}

	/**
	 * 一個欄位的前後（純函式）。
	 *
	 * @param array<string, mixed> $m   欄位說明。
	 * @param mixed                $old 舊值。
	 * @param mixed                $new 新值。
	 */
	public static function change( array $m, $old, $new ): string {
		if ( in_array( $m['kind'], [ 'checkbox_group', 'select_multiple' ], true ) ) {
			$old  = array_map( [ YSCartForm::class, 'scalar' ], (array) $old );
			$new  = array_map( [ YSCartForm::class, 'scalar' ], (array) $new );
			$more = array_values( array_diff( $new, $old ) );
			$less = array_values( array_diff( $old, $new ) );
			$out  = [];
			if ( [] !== $more ) {
				$out[] = sprintf( /* translators: %s: 多勾了哪幾個 */ __( '多出：%s', 'ys-mcp' ), YSCartSettingsFields::text( $m, $more ) );
			}
			if ( [] !== $less ) {
				$out[] = sprintf( /* translators: %s: 少勾了哪幾個 */ __( '少掉：%s', 'ys-mcp' ), YSCartSettingsFields::text( $m, $less ) );
			}
			return implode( "\n", $out ) . ( [] === $new ? "\n" . __( '改完一個都沒有。', 'ys-mcp' ) : '' );
		}
		if ( 'order' === $m['kind'] ) {
			$moved = self::moved( array_map( 'strval', (array) $old ), array_map( 'strval', (array) $new ) );
			if ( [] !== $moved && count( $moved ) <= self::MAX_MOVED ) {
				return implode( "\n", array_map( static fn( string $id ): string => sprintf( /* translators: 1: 名稱 2: 原來第幾個 3: 現在第幾個 */ __( '%1$s：第 %2$d 個 → 第 %3$d 個', 'ys-mcp' ), $m['names'][ $id ] ?? $id, $moved[ $id ][0] + 1, $moved[ $id ][1] + 1 ), array_map( 'strval', array_keys( $moved ) ) ) );
			}
			return sprintf( /* translators: %s: 名稱，照新的順序 */ __( '新的順序：%s', 'ys-mcp' ), YSCartSettingsFields::text( $m, $new ) );
		}
		$old = YSCartSettingsFields::text( $m, $old );
		$new = YSCartSettingsFields::text( $m, $new );
		if ( mb_strlen( $old ) + mb_strlen( $new ) <= self::LONG ) {
			return self::shown( $old ) . ' → ' . self::shown( $new );
		}
		[ $old, $new ] = self::different( $old, $new );
		return sprintf( /* translators: %s: 原來的內容 */ __( '原來：%s', 'ys-mcp' ), self::shown( $old ) ) . "\n" . sprintf( /* translators: %s: 新的內容 */ __( '改成：%s', 'ys-mcp' ), self::shown( $new ) );
	}

	/**
	 * 換順序時，真的有搬動的是哪幾個（純函式）：其他的只是被擠動，前後順序沒有變（兩份清單的最長共同順序不算）。
	 *
	 * @param string[] $old 舊的順序。
	 * @param string[] $new 新的順序（跟舊的是同一批）。
	 * @return array<string, array{0: int, 1: int}> 代號 => [ 原來第幾個, 現在第幾個 ]（從 0 起）。
	 */
	private static function moved( array $old, array $new ): array {
		$at   = array_flip( $old );
		$best = [];
		foreach ( $new as $id ) {
			$row = [ $id ];
			foreach ( $best as $one ) {
				if ( ( $at[ end( $one ) ] ?? -1 ) < ( $at[ $id ] ?? -1 ) && count( $one ) >= count( $row ) ) {
					$row = array_merge( $one, [ $id ] );
				}
			}
			$best[] = $row;
		}
		$keep = [];
		foreach ( $best as $one ) {
			$keep = count( $one ) > count( $keep ) ? $one : $keep;
		}
		$out = [];
		foreach ( array_diff( $new, $keep ) as $i => $id ) {
			$out[ $id ] = [ (int) ( $at[ $id ] ?? 0 ), (int) $i ];
		}
		return $out;
	}

	/**
	 * 長文字只留不一樣的那一段（純函式）。
	 *
	 * @param string $old 舊的。
	 * @param string $new 新的。
	 * @return array{0: string, 1: string}
	 */
	private static function different( string $old, string $new ): array {
		$a    = mb_str_split( str_replace( "\r\n", "\n", $old ) );
		$b    = mb_str_split( str_replace( "\r\n", "\n", $new ) );
		$most = min( count( $a ), count( $b ) );
		$head = 0;
		while ( $head < $most && $a[ $head ] === $b[ $head ] ) {
			++$head;
		}
		$tail = 0;
		while ( $tail < $most - $head && $a[ count( $a ) - 1 - $tail ] === $b[ count( $b ) - 1 - $tail ] ) {
			++$tail;
		}
		$from = max( 0, $head - self::AROUND );
		$keep = max( 0, $tail - self::AROUND );
		$cut  = static function ( array $chars ) use ( $from, $keep ): string {
			$part = array_slice( $chars, $from, count( $chars ) - $keep - $from );
			return ( $from > 0 ? '…' : '' ) . implode( '', array_slice( $part, 0, self::MAX_PART ) ) . ( count( $part ) > self::MAX_PART ? sprintf( /* translators: %d: 字數 */ __( '…（這一段共 %d 個字）', 'ys-mcp' ), count( $part ) ) : ( $keep > 0 ? '…' : '' ) );
		};
		return [ $cut( $a ), $cut( $b ) ];
	}

	/**
	 * 新的一列長怎樣（純函式）：後台樣板上的每個欄位，沒有給值的用預先填好的值。
	 *
	 * @param string                              $key   區塊代碼。
	 * @param string                              $base  這種列的前綴（不含編號）。
	 * @param array<string, mixed>                $cells 給的值（編號後面那一段 => 值）。
	 * @param array<string, array<string, mixed>> $new   新增一列時的欄位（YSCartFormMemo 的 new）。
	 */
	private static function new_row( string $key, string $base, array $cells, array $new, callable $names ): string {
		$out  = [];
		$rest = [];
		foreach ( $new as $m ) {
			if ( 1 !== preg_match( '/^' . preg_quote( $base, '/' ) . '\[__[^\[\]]+__\]((?:\[[^\[\]]*\])+)$/', (string) $m['name'], $hit ) || 1 === preg_match( '/\[__[^\[\]]+__\]/', $hit[1] ) ) {
				continue; // 別種列，或這一列裡面還有一層列。
			}
			$given      = array_key_exists( $hit[1], $cells );
			$value      = $given ? $cells[ $hit[1] ] : ( $m['value'] ?? null );
			$m          = YSCartSettingsTexts::field( $key, (string) $m['name'], $m );
			$m['names'] = $names( $hit[1], $value ) + (array) ( $m['names'] ?? [] );
			$text       = YSCartSettingsFields::text( $m, $value );
			unset( $cells[ $hit[1] ] );
			if ( $given ) {
				$out[] = $m['label'] . YSI18n::colon() . ( '' !== $text ? $text : __( '（空白）', 'ys-mcp' ) );
			} elseif ( '' !== $text && ( '' !== $value || 1 !== preg_match( '/^(請選|不帶|未選|沒有|無$|[-—－]+$)/u', $text ) ) ) { // 還沒選的下拉不用寫。
				$rest[] = $m['label'] . ' ' . $text;
			}
		}
		foreach ( $cells as $cell => $value ) {
			$m     = YSCartSettingsFields::find( $new, $base . '[new1]' . $cell );
			$m     = null !== $m ? YSCartSettingsTexts::field( $key, $base . '[new1]' . $cell, $m ) : [ 'label' => $cell ];
			$out[] = $m['label'] . YSI18n::colon() . YSCartSettingsFields::text( $m, $value );
		}
		if ( [] !== $rest ) {
			$out[] = sprintf( /* translators: %s: 其他欄位與預設值 */ __( '其他照預設：%s', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $rest ) );
		}
		return implode( "\n", $out );
	}

	/**
	 * 新增一筆時，沒有給值的欄位會存成什麼（純函式）。
	 *
	 * @param string                              $key     區塊代碼。
	 * @param array<string, array<string, mixed>> $fields  欄位說明（空白表單）。
	 * @param array<string, mixed>                $changes 給的值。
	 */
	private static function defaults( string $key, array $fields, array $changes ): string {
		$out = [];
		foreach ( array_diff_key( $fields, $changes ) as $name => $m ) {
			$m    = YSCartSettingsTexts::field( $key, (string) $name, $m );
			$text = isset( $m['value'] ) && 'order' !== $m['kind'] ? YSCartSettingsFields::text( $m, $m['value'] ) : '';
			if ( '' !== $text ) {
				$out[] = $m['label'] . YSI18n::colon() . $text;
			}
		}
		return implode( "\n", $out );
	}

	/**
	 * 空的寫「（空白）」。
	 *
	 * @param string $text 文字。
	 */
	private static function shown( string $text ): string {
		return '' === trim( $text ) ? __( '（空白）', 'ys-mcp' ) : $text;
	}
}
