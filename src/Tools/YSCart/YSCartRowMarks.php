<?php
/**
 * 核准單上寫的那一列，跟執行時改到的，是不是同一列（1.5.0）
 *
 * 限制規則、自取地點、聊天按鈕這種清單，後台用「第幾筆」當編號（rules[1][enabled]），捐贈碼的代號也是第幾筆；
 * 折扣活動的階梯規則、加價購活動的商品一樣（YSCartRecordTools）。購物金階梯的門檻、上限、上限類型是三個清單，第幾筆配第幾筆，整組當一列。
 * 核准之後、執行之前，前面的列被刪掉或換了順序，同一個編號就指到別筆；只比要改的那一格，值剛好一樣（都是開著的）時看不出來。
 * 所以開核准單時，把要改、要刪的那一列當時的內容記在核准單上（YSApprovalPreview::STATE_KEY，不顯示），送出前跟當下的後台表單比，不同就不送。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Server\YSToolCaller;

defined( 'ABSPATH' ) || exit;

final class YSCartRowMarks {

	/** 編號是數字的一列：[1] 是那一列的前綴。 */
	public const ROW = '/^(.+?\[\d+\])\[/';

	/** 整筆用「第幾筆」當代號的（捐贈碼），用這個鍵記。 */
	private const WHOLE = '';

	/**
	 * 表單上每一列的內容（純函式）：前綴 => 送出時會送的欄位的 md5。金鑰、帳號不算進去。
	 *
	 * @param YSCartForm           $form 表單（還沒改之前）。
	 * @param array<string, mixed> $sec  區塊。
	 * @return array<string, string>
	 */
	public static function of( YSCartForm $form, array $sec ): array {
		$whole = self::by_position( $sec );
		$sets  = self::sets( $sec );
		$out   = $whole ? [ self::WHOLE => [] ] : [];
		foreach ( $form->names() as $name ) {
			if ( isset( $sets[ $name ] ) ) {
				$out[ $sets[ $name ] ] = [];
			}
			if ( 1 === preg_match( self::ROW, (string) $name, $hit ) ) {
				$out[ $hit[1] ] = []; // 整列都沒勾、沒有東西會送出的也要記。
			}
		}
		foreach ( $form->pairs() as $pair ) {
			if ( YSCartFormOps::is_system( [ 'name' => $pair[0], 'type' => '' ] ) || YSCartFormOps::is_secret( $pair[0], '' ) || YSCartSettingsMap::is_credential( $sec['key'], $pair[0] ) ) {
				continue;
			}
			if ( $whole ) {
				$out[ self::WHOLE ][] = $pair;
			}
			if ( isset( $sets[ $pair[0] ] ) ) {
				$out[ $sets[ $pair[0] ] ][] = $pair;
			}
			if ( 1 === preg_match( self::ROW, $pair[0], $hit ) ) {
				$out[ $hit[1] ][] = $pair;
			}
		}
		return array_map( static fn( array $pairs ): string => md5( (string) wp_json_encode( $pairs ) ), $out );
	}

	/**
	 * 核准單要記的：這次要改、要刪的那幾列，AI 讀的時候（YSCartFormMemo）是什麼內容。
	 *
	 * @param array<string, mixed> $plan YSCartSettingsTools::plan()、YSCartRecordTools::plan_update() 的結果。
	 * @return array<string, string>
	 */
	public static function wanted( array $plan ): array {
		return array_intersect_key( (array) ( $plan['memo']['marks'] ?? [] ), array_flip( self::touched( $plan['section'], $plan, $plan['memo']['fields'] ) ) );
	}

	/**
	 * 執行時要比的：核准單記的那一份。沒有經核准執行（WP-CLI、測試直接呼叫）用 AI 上次讀到的。
	 *
	 * @param array<string, mixed> $plan 同 wanted()。
	 * @return array<string, string>
	 */
	public static function approved( array $plan ): array {
		$state = self::state();
		return null === $state ? self::wanted( $plan ) : array_filter( (array) ( $state['rows'] ?? [] ), 'is_string' );
	}

	/**
	 * 正在執行的核准單，開單時記的那一份（YSApprovalPreview::STATE_KEY）；沒有記是空的。不是經核准執行的回 null。
	 *
	 * @return array<mixed>|null
	 */
	public static function state(): ?array {
		$id = YSToolCaller::executing_approval();
		if ( $id <= 0 ) {
			return null;
		}
		$ticket = YSApprovalRepository::find( $id );
		return ( is_array( $ticket ) ? YSApprovalPreview::tool_state( (string) ( $ticket['human_preview'] ?? '' ) ) : null ) ?? [];
	}

	/**
	 * 要改、要刪的那幾列，跟核准時還是一樣的嗎（純函式）；一樣回 null。
	 *
	 * @param YSCartForm           $form 當下的表單（還沒改之前）。
	 * @param array<string, mixed> $sec  區塊。
	 * @param array<string, mixed> $plan { changes, remove, marks }；marks 是 approved() 的結果。
	 * @param array<string, mixed> $now  YSCartSettingsForm::parts() 的結果。
	 */
	public static function error( YSCartForm $form, array $sec, array $plan, array $now ): ?\WP_Error {
		$marks = (array) ( $plan['marks'] ?? [] );
		$rows  = array_unique( array_merge( self::touched( $sec, $plan, $now['meta'] ), array_map( 'strval', array_keys( $marks ) ) ) ); // 記過的列現在不在表單上，也是不一樣。
		$live  = [] === $rows ? [] : self::of( $form, $sec );
		foreach ( $rows as $row ) {
			if ( ! isset( $marks[ $row ] ) ) {
				return new \WP_Error( 'ys_mcp_yscart_content_changed', '這張核准單沒有記下要改的那一列當時的內容，沒有送出。請重讀一次，再重新送核准。' );
			}
			if ( $marks[ $row ] !== ( $live[ $row ] ?? '' ) ) {
				$set  = array_keys( self::sets( $sec ), $row, true );
				$text = mb_substr( self::WHOLE === $row ? YSCartSettingsFields::title( $now['meta'] ) : ( [] !== $set ? self::set_text( $set, $now['meta'] ) : (string) ( $now['rows'][ $row ] ?? '' ) ), 0, 120 );
				$name = self::WHOLE === $row ? '這個號碼' : ( [] !== $set ? '這一組' : "「{$row}」" );
				return new \WP_Error( 'ys_mcp_yscart_content_changed', '要改的那一筆，內容跟送核准的時候不一樣了（後台可能改過、刪過或換過順序，號碼會跟著變），沒有送出。' . ( '' !== $text ? "{$name}現在是「{$text}」。" : '' ) . '請重讀一次，再照現在的內容重新送核准。' );
			}
		}
		return null;
	}

	/**
	 * 這次改到、刪到哪幾列（純函式）：新增的列不算。
	 *
	 * @param array<string, mixed>                $sec    區塊。
	 * @param array<string, mixed>                $plan   { changes, remove }。
	 * @param array<string, array<string, mixed>> $fields 表單上有的欄位。
	 * @return string[]
	 */
	private static function touched( array $sec, array $plan, array $fields ): array {
		$out  = self::by_position( $sec ) ? [ self::WHOLE => true ] : [];
		$sets = self::sets( $sec );
		foreach ( array_keys( $plan['changes'] ) as $name ) {
			if ( isset( $fields[ $name ], $sets[ $name ] ) ) {
				$out[ $sets[ $name ] ] = true;
			}
			if ( isset( $fields[ $name ] ) && 1 === preg_match( self::ROW, (string) $name, $hit ) ) {
				$out[ $hit[1] ] = true;
			}
		}
		foreach ( array_column( $plan['remove'], 'row' ) as $row ) {
			if ( 1 === preg_match( self::ROW, $row . '[' ) ) {
				$out[ $row ] = true;
			}
		}
		return array_map( 'strval', array_keys( $out ) );
	}

	/**
	 * 第幾筆配第幾筆的清單（總表的 lists）：欄位名 => 那一組的代號（第一個清單的名字）。最後一筆勾的「無限制」（last）也算同一組。
	 *
	 * @param array<string, mixed> $sec 區塊。
	 * @return array<string, string>
	 */
	private static function sets( array $sec ): array {
		$rule = (array) YSCartSettingsMap::rule( $sec['key'] );
		$out  = [];
		foreach ( (array) ( $rule['lists'] ?? [] ) as $set ) {
			$last = array_values( array_intersect_key( (array) ( $rule['last'] ?? [] ), array_flip( $set ) ) );
			$out += array_fill_keys( array_merge( $set, $last ), $set[0] );
		}
		return $out;
	}

	/**
	 * 那一組現在的內容，給 AI 看的一句話（純函式）。
	 *
	 * @param string[]                            $names 那一組的欄位名。
	 * @param array<string, array<string, mixed>> $meta  現在的欄位說明。
	 */
	private static function set_text( array $names, array $meta ): string {
		$out = [];
		foreach ( $names as $name ) {
			if ( isset( $meta[ $name ]['value'] ) ) {
				$out[] = $meta[ $name ]['label'] . ' ' . ( is_bool( $meta[ $name ]['value'] ) ? ( $meta[ $name ]['value'] ? '開' : '關' ) : implode( '、', array_map( static fn( $one ): string => (string) ( $meta[ $name ]['names'][ (string) $one ] ?? $one ), (array) $meta[ $name ]['value'] ) ) );
			}
		}
		return implode( '；', $out );
	}

	/**
	 * 這一筆的代號是不是「第幾筆」。
	 *
	 * @param array<string, mixed> $sec 區塊。
	 */
	private static function by_position( array $sec ): bool {
		return 'new' !== $sec['item'] && ! empty( ( (array) YSCartSettingsMap::rule( $sec['key'] ) )['item']['moves'] );
	}
}
