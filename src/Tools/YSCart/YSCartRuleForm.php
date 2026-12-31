<?php
/**
 * 限制規則（1.5.0；YS CART 的「限制規則」頁）：什麼情況下，結帳不能用或只能用哪些付款、運送方式
 *
 * 頁面把全部規則放在 #ys-ec-rules-root 的 data-ys-ec-restriction-rules（JSON），由 JS 畫清單與編輯視窗，儲存時把「整份」規則送到
 * POST /admin/shipping/restriction-rules。這裡把每條規則畫成一列（rules[0][name]…），新增、刪除、修改都用同一套；
 * 存檔時沒有動到的規則原樣送回，只換改到的那幾格。
 *
 * 條件的值依條件的種類填：金額、重量、尺寸填「比較方式」與「數字」；商品、分類、國家、溫層填「條件值」（逗號分開）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartRuleForm {

	/** 用數字比較的條件（YSRestrictionEngine::NUMERIC_CONDITION_TYPES）。 */
	private const NUMERIC = [ 'order_amount', 'cart_weight', 'cart_dimension' ];

	/** 比較方式（核准單上怎麼說，看 when()）。 */
	private const OPERATORS = [ '>=', '<=', '>', '<', '==' ];

	/** 規則種類 => 對象是付款還是運送（核准單上怎麼說，看 effect()）。 */
	private const TYPES = [
		'block_shipping'   => '運送方式',
		'require_shipping' => '運送方式',
		'block_payment'    => '付款方式',
		'require_payment'  => '付款方式',
	];

	/* ───────────── 讀 ───────────── */

	/**
	 * 表單。
	 *
	 * @param array{html: string, url: string} $page 頁面。
	 * @param array<string, mixed>             $sec  區塊。
	 */
	public static function form( array $page, array $sec ): ?YSCartForm {
		$data = self::data( $page['html'] );
		if ( null === $data ) {
			return null;
		}
		$targets = self::targets( $page['html'] );
		$html    = '';
		foreach ( array_values( (array) ( $data['rules'] ?? [] ) ) as $i => $rule ) {
			$html .= YSCartAppForms::section( '第 ' . ( $i + 1 ) . ' 條', self::row( (string) $i, (array) $rule, $data, $targets ) );
		}
		return YSCartAppForms::made( $html . '<template>' . self::row( '__i__', [ 'enabled' => 1 ], $data, $targets ) . '</template>', $page['url'] );
	}

	/**
	 * 一條規則的欄位。
	 *
	 * @param string                                          $i       第幾條（樣板是 __i__）。
	 * @param array<string, mixed>                            $rule    規則。
	 * @param array<string, mixed>                            $data    頁面上的資料。
	 * @param array<string, array{label: string, of: string}> $targets 付款與運送方式。
	 */
	private static function row( string $i, array $rule, array $data, array $targets ): string {
		$at     = static fn( string $field ): string => "rules[{$i}][{$field}]";
		$text   = static fn( string $field ): string => YSCartForm::scalar( $rule[ $field ] ?? '' );
		$have   = array_map( [ YSCartForm::class, 'scalar' ], (array) ( $rule['target_ids'] ?? [] ) );
		$layers = [];
		foreach ( (array) ( $data['temperatureOptions'] ?? [] ) as $key => $label ) {
			$layers[] = $key . '＝' . $label;
		}
		$boxes = '';
		foreach ( $targets + array_fill_keys( array_diff( $have, [ '' ] ), [ 'label' => '', 'of' => '' ] ) as $id => $one ) {
			$note   = 'ys-mcp-rule-' . $i . '-' . md5( (string) $id );
			$boxes .= '<label><input type="checkbox" name="' . YSCartAppForms::e( $at( 'target_ids' ) ) . '[]" value="' . YSCartAppForms::e( (string) $id ) . '"' . ( in_array( (string) $id, $have, true ) ? ' checked' : '' ) . ' aria-describedby="' . $note . '">' . YSCartAppForms::e( '' !== $one['label'] ? $one['label'] : $id . '（現在沒有這個方式）' ) . '</label><i id="' . $note . '">' . $one['of'] . '</i>';
		}
		return YSCartAppForms::toggle( $at( 'enabled' ), '啟用', ! empty( $rule['enabled'] ) )
			. YSCartAppForms::text( $at( 'name' ), '規則名稱', $text( 'name' ), [ 'required' => true ] )
			. YSCartAppForms::pick( $at( 'rule_type' ), '規則類型', (array) ( $data['ruleTypeLabels'] ?? [] ), '' !== $text( 'rule_type' ) ? $text( 'rule_type' ) : 'block_shipping' )
			. '<div class="ysca-field" role="group" aria-label="目標物流或金流">' . $boxes . '</div>'
			. YSCartAppForms::pick( $at( 'condition_type' ), '條件', (array) ( $data['condTypeLabels'] ?? [] ), '' !== $text( 'condition_type' ) ? $text( 'condition_type' ) : 'product' )
			. YSCartAppForms::pick( $at( 'condition_operator' ), '比較方式', [ '' => '（不用比較）' ] + array_combine( self::OPERATORS, self::OPERATORS ), $text( 'condition_operator' ), '條件是訂單金額、重量、尺寸時才用。' )
			. YSCartAppForms::text( $at( 'condition_value' ), '比較的數字', $text( 'condition_value' ), [ 'type' => 'number', 'min' => '0', 'step' => 'any' ], '條件是訂單金額、重量（公斤）、尺寸（公分）時才用。' )
			. YSCartAppForms::text( $at( 'condition_values' ), '條件值', implode( ', ', array_map( [ YSCartForm::class, 'scalar' ], (array) ( $rule['condition_values'] ?? [] ) ) ), [ 'data-ys-mcp-list' => true ], '好幾個用逗號分開。指定商品：商品 ID（yscart-products-list 查）；指定分類：分類 ID（yscart-categories-list 查）；指定國家：兩碼國碼，例如 TW、JP；指定溫層：' . implode( '、', $layers ) . '。條件是訂單金額、重量、尺寸時留空。' );
	}

	/**
	 * 頁面上的規則資料（純函式）。
	 *
	 * @param string $html 頁面。
	 * @return array<string, mixed>|null
	 */
	private static function data( string $html ): ?array {
		$dom  = YSCartForm::dom( $html );
		$root = null === $dom ? null : $dom->getElementById( 'ys-ec-rules-root' );
		$data = null === $root ? null : json_decode( $root->getAttribute( 'data-ys-ec-restriction-rules' ), true );
		return is_array( $data ) && is_array( $data['rules'] ?? null ) ? $data : null;
	}

	/**
	 * 可以選的付款與運送方式（純函式）：編輯視窗上的勾選清單，照標題分成運送與付款。
	 *
	 * @param string $html 頁面。
	 * @return array<string, array{label: string, of: string}> 代號 => 名稱、是付款還是運送。
	 */
	private static function targets( string $html ): array {
		$dom = YSCartForm::dom( $html );
		$box = null === $dom ? null : $dom->getElementById( 'ys-ec-rule-targets' );
		$out = [];
		$of  = '運送方式';
		foreach ( null === $box ? [] : ( ( new \DOMXPath( $dom ) )->query( './/span[contains(@class, "fw-semibold")]|.//input[@type="checkbox"]', $box ) ?: [] ) as $el ) {
			if ( 'span' === strtolower( $el->nodeName ) ) {
				$of = 1 === preg_match( '/payment|金流|付款/iu', (string) $el->textContent ) ? '付款方式' : '運送方式';
			} elseif ( $el instanceof \DOMElement && '' !== $el->getAttribute( 'value' ) ) {
				$out[ $el->getAttribute( 'value' ) ] = [
					'label' => trim( (string) $el->parentNode->textContent ),
					'of'    => $of,
				];
			}
		}
		return $out;
	}

	/* ───────────── 存 ───────────── */

	/**
	 * 存：整份規則一起送；沒有動到的規則原樣送回。
	 *
	 * @param YSCartAdminSession   $s       工作階段。
	 * @param array<string, mixed> $sec     區塊。
	 * @param array<string, mixed> $page    { form, html, url }。
	 * @param array<string, mixed> $after   每個欄位現在的值。
	 * @param array<string, mixed> $changed 改到的。
	 * @return array<int, array{tone: string, text: string}>|\WP_Error
	 */
	public static function save( YSCartAdminSession $s, array $sec, array $page, array $after, array $changed ) {
		$data = self::data( $page['html'] );
		if ( null === $data ) {
			return new \WP_Error( 'ys_mcp_yscart_form_missing', '限制規則那一頁讀不到現在的規則，沒有送出。' );
		}
		return YSCartAppForms::said( YSCartRest::call( 'POST', '/admin/shipping/restriction-rules', [ 'rules' => self::rules( array_values( $data['rules'] ), $after, $changed ) ] ), $page['form'] );
	}

	/**
	 * 要送出的整份規則（純函式）。
	 *
	 * @param array<int, mixed>    $old     現在的規則。
	 * @param array<string, mixed> $after   每個欄位現在的值（刪掉的列不在裡面）。
	 * @param array<string, mixed> $changed 改到的。
	 * @return array<int, array<string, mixed>>
	 */
	public static function rules( array $old, array $after, array $changed ): array {
		$out     = [];
		$touched = YSCartAppForms::by_row( $changed, 'rules' );
		foreach ( YSCartAppForms::by_row( $after, 'rules' ) as $i => $row ) {
			if ( ! isset( $touched[ $i ] ) && isset( $old[ $i ] ) ) {
				$out[] = (array) $old[ $i ];
				continue;
			}
			$number = in_array( $row['condition_type'] ?? '', self::NUMERIC, true );
			$out[]  = array_merge(
				(array) ( $old[ $i ] ?? [] ),
				[
					'name'               => (string) ( $row['name'] ?? '' ),
					'rule_type'          => (string) ( $row['rule_type'] ?? '' ),
					'target_ids'         => array_values( (array) ( $row['target_ids'] ?? [] ) ),
					'condition_type'     => (string) ( $row['condition_type'] ?? '' ),
					'condition_operator' => $number ? (string) ( $row['condition_operator'] ?? '' ) : '',
					'condition_value'    => $number ? (string) ( $row['condition_value'] ?? '' ) : '',
					'condition_values'   => $number ? [] : self::split( $row['condition_values'] ?? '' ),
					'enabled'            => ! empty( $row['enabled'] ) ? 1 : 0,
				]
			);
		}
		return $out;
	}

	/* ───────────── 檢查 ───────────── */

	/**
	 * 改到的每一條規則，改完之後合不合理（純函式，除了查商品與分類在不在）。
	 *
	 * @param array<string, mixed> $changes 要改的欄位。
	 * @param array<string, mixed> $memo    { fields, new }。
	 */
	public static function error( array $changes, array $memo ): ?string {
		foreach ( YSCartAppForms::by_row( $changes, 'rules' ) as $i => $cells ) {
			$rule = self::state( (string) $i, $changes, $memo );
			$look = isset( $cells['condition_type'] ) || isset( $cells['condition_values'] );
			$why  = [ 'enabled' ] === array_keys( $cells ) && ! $rule['enabled'] ? null : self::rule_error( $rule, $look ); // 只是停用：不用看內容。
			if ( null !== $why ) {
				return '規則「' . ( '' !== $rule['name'] ? $rule['name'] : $i ) . '」' . $why;
			}
		}
		return null;
	}

	/**
	 * 一條規則哪裡不對；沒有回 null。
	 *
	 * @param array<string, mixed> $rule state() 的結果。
	 * @param bool                 $look 要不要查商品與分類在不在（這次有改到條件才查）。
	 */
	private static function rule_error( array $rule, bool $look ): ?string {
		if ( '' === trim( $rule['name'] ) ) {
			return '要有名稱。';
		}
		if ( [] === $rule['target_ids'] ) {
			return '至少要選一個付款或運送方式（target_ids）。';
		}
		$want  = self::TYPES[ $rule['rule_type'] ] ?? '';
		$wrong = array_filter( $rule['target_ids'], static fn( string $id ): bool => '' !== $want && ( $rule['of'][ $id ] ?? $want ) !== $want );
		if ( [] !== $wrong ) {
			return "的類型是限制{$want}，這幾個不是{$want}：" . implode( '、', array_map( static fn( string $id ): string => (string) ( $rule['targets'][ $id ] ?? $id ), $wrong ) ) . '。';
		}
		$values = self::split( $rule['condition_values'] );
		if ( in_array( $rule['condition_type'], self::NUMERIC, true ) ) {
			if ( [] !== $values ) {
				return '用數字比較，條件值（condition_values）要清空。';
			}
			return ! in_array( $rule['condition_operator'], self::OPERATORS, true ) || ! is_numeric( $rule['condition_value'] ) ? '要有比較方式（condition_operator）和比較的數字（condition_value）。' : null;
		}
		if ( [] === $values ) {
			return '要有條件值（condition_values），例如商品 ID、分類 ID、國碼或溫層代號。';
		}
		switch ( $rule['condition_type'] ) {
			case 'product':
			case 'category':
				$known = $look ? YSCartIdNames::of( $rule['condition_type'], $values ) : null;
				$gone  = null === $known ? [] : array_values( array_diff( $values, array_map( 'strval', array_keys( $known ) ) ) );
				return [] === $gone ? null : '的' . ( 'product' === $rule['condition_type'] ? '商品' : '分類' ) . ' ID 找不到：' . implode( '、', $gone ) . '。';
			case 'country':
				$bad = array_filter( $values, static fn( string $one ): bool => 1 !== preg_match( '/^[A-Z]{2}$/D', $one ) );
				return [] === $bad ? null : '的國碼要是兩個大寫英文字母（例如 TW、JP），這幾個不對：' . implode( '、', $bad ) . '。';
		}
		return null;
	}

	/**
	 * 一條規則改完之後的樣子（純函式）。
	 *
	 * @param string               $i       第幾條。
	 * @param array<string, mixed> $changes 要改的欄位。
	 * @param array<string, mixed> $memo    { fields, new }。
	 * @return array{name: string, rule_type: string, target_ids: string[], condition_type: string, condition_operator: string, condition_value: string, condition_values: string, enabled: bool, targets: array<string, string>, of: array<string, string>, types: array<string, string>}
	 */
	private static function state( string $i, array $changes, array $memo ): array {
		$meta = static fn( string $field ): array => (array) ( $memo['fields'][ "rules[{$i}][{$field}]" ] ?? YSCartSettingsFields::find( (array) ( $memo['new'] ?? [] ), "rules[{$i}][{$field}]" ) );
		$now  = static fn( string $field ) => $changes[ "rules[{$i}][{$field}]" ] ?? ( $meta( $field )['value'] ?? '' );
		return [
			'name'               => YSCartForm::scalar( $now( 'name' ) ),
			'rule_type'          => YSCartForm::scalar( $now( 'rule_type' ) ),
			'target_ids'         => array_values( array_map( [ YSCartForm::class, 'scalar' ], array_filter( (array) ( $changes[ "rules[{$i}][target_ids][]" ] ?? ( $meta( 'target_ids][' )['value'] ?? [] ) ), 'is_scalar' ) ) ),
			'condition_type'     => YSCartForm::scalar( $now( 'condition_type' ) ),
			'condition_operator' => YSCartForm::scalar( $now( 'condition_operator' ) ),
			'condition_value'    => YSCartForm::scalar( $now( 'condition_value' ) ),
			'condition_values'   => is_array( $now( 'condition_values' ) ) ? implode( ', ', $now( 'condition_values' ) ) : YSCartForm::scalar( $now( 'condition_values' ) ),
			'enabled'            => true === YSCartFieldLimits::on_off( $now( 'enabled' ) ),
			'targets'            => (array) ( $meta( 'target_ids][' )['names'] ?? [] ),
			'of'                 => (array) ( $meta( 'target_ids][' )['info'] ?? [] ),
			'types'              => (array) ( $meta( 'condition_type' )['names'] ?? [] ),
		];
	}

	/* ───────────── 核准單 ───────────── */

	/**
	 * 條件值是商品、分類的 ID：核准單上寫名稱。
	 *
	 * @param string               $name   欄位名。
	 * @param string[]             $values 舊值與新值。
	 * @param array<string, mixed> $plan   計畫。
	 * @return array<string, string>
	 */
	public static function names( string $name, array $values, array $plan ): array {
		if ( 1 !== preg_match( '/^rules\[([^\[\]]+)\]\[condition_values\]$/D', $name, $hit ) ) {
			return [];
		}
		$type = self::state( $hit[1], $plan['changes'], $plan['memo'] )['condition_type'];
		$out  = [];
		foreach ( $values as $value ) {
			$out[ $value ] = self::shown( $type, self::split( $value ) );
		}
		return $out;
	}

	/**
	 * 改完之後，每一條改到的規則是什麼意思。
	 *
	 * @param array<string, mixed> $plan 計畫。
	 * @return string[]
	 */
	public static function notes( array $plan ): array {
		$out = [];
		foreach ( array_keys( YSCartAppForms::by_row( $plan['changes'], 'rules' ) ) as $i ) {
			$rule = self::state( (string) $i, $plan['changes'], $plan['memo'] );
			$list = implode( __( '」「', 'ys-mcp' ), array_map( static fn( string $id ): string => (string) ( $rule['targets'][ $id ] ?? $id ), $rule['target_ids'] ) );
			$text = $rule['enabled'] ? /* translators: 1: 規則名稱 2: 什麼情況 3: 會怎樣 */ __( '「%1$s」：%2$s，%3$s。', 'ys-mcp' ) : /* translators: 1: 規則名稱 2: 什麼情況 3: 會怎樣 */ __( '「%1$s」（改完是停用的，啟用後才有作用）：%2$s，%3$s。', 'ys-mcp' );
			$out[] = sprintf( $text, $rule['name'], self::when( $rule ), self::effect( $rule['rule_type'], $list ) );
		}
		return $out;
	}

	/**
	 * 規則會怎樣，寫成一句話（1.8.0；每一種 TYPES 一句）。
	 *
	 * @param string $type 規則種類。
	 * @param string $list 付款或運送方式的名稱，用「」「」隔開。
	 */
	private static function effect( string $type, string $list ): string {
		$text = [
			'block_shipping'   => /* translators: %s: 運送方式 */ __( '運送方式不能用「%s」', 'ys-mcp' ),
			'require_shipping' => /* translators: %s: 運送方式 */ __( '運送方式只能用「%s」', 'ys-mcp' ),
			'block_payment'    => /* translators: %s: 付款方式 */ __( '付款方式不能用「%s」', 'ys-mcp' ),
			'require_payment'  => /* translators: %s: 付款方式 */ __( '付款方式只能用「%s」', 'ys-mcp' ),
		];
		return sprintf( $text[ $type ] ?? /* translators: %s: 付款或運送方式 */ __( '方式限制「%s」', 'ys-mcp' ), $list );
	}

	/**
	 * 規則的條件，寫成一句話（YSRestrictionEngine::evaluate_json_condition()：有任何一件符合就算）。
	 *
	 * @param array<string, mixed> $rule state() 的結果。
	 */
	private static function when( array $rule ): string {
		$list = self::shown( $rule['condition_type'], self::split( $rule['condition_values'] ) );
		switch ( $rule['condition_type'] ) {
			case 'product':
				return sprintf( /* translators: %s: 商品 */ __( '購物車裡有%s時', 'ys-mcp' ), $list );
			case 'category':
				return sprintf( /* translators: %s: 分類 */ __( '購物車裡有「%s」分類的商品時', 'ys-mcp' ), $list );
			case 'temperature_layer':
				return sprintf( /* translators: %s: 溫層 */ __( '購物車裡有溫層 %s 的商品時', 'ys-mcp' ), $list );
			case 'country':
				return sprintf( /* translators: %s: 國碼 */ __( '國家是 %s 時', 'ys-mcp' ), $list );
		}
		$text = [ // 每一種 OPERATORS 一句。
			'>=' => /* translators: 1: 條件（訂單金額…） 2: 數字 */ __( '%1$s大於或等於 %2$s 時', 'ys-mcp' ),
			'<=' => /* translators: 1: 條件（訂單金額…） 2: 數字 */ __( '%1$s小於或等於 %2$s 時', 'ys-mcp' ),
			'>'  => /* translators: 1: 條件（訂單金額…） 2: 數字 */ __( '%1$s大於 %2$s 時', 'ys-mcp' ),
			'<'  => /* translators: 1: 條件（訂單金額…） 2: 數字 */ __( '%1$s小於 %2$s 時', 'ys-mcp' ),
			'==' => /* translators: 1: 條件（訂單金額…） 2: 數字 */ __( '%1$s等於 %2$s 時', 'ys-mcp' ),
		];
		return sprintf( $text[ $rule['condition_operator'] ] ?? /* translators: 1: 條件（訂單金額…） 2: 數字 */ __( '%1$s %2$s 時', 'ys-mcp' ), $rule['types'][ $rule['condition_type'] ] ?? $rule['condition_type'], $rule['condition_value'] );
	}

	/**
	 * 條件值怎麼寫給人看。
	 *
	 * @param string   $type 條件的種類。
	 * @param string[] $ids  值。
	 */
	private static function shown( string $type, array $ids ): string {
		$names = in_array( $type, [ 'product', 'category' ], true ) ? (array) YSCartIdNames::of( $type, $ids ) : [];
		return implode( __( '、', 'ys-mcp' ), array_map( static fn( string $id ): string => isset( $names[ $id ] ) ? sprintf( /* translators: 1: 名稱 2: 編號 */ __( '%1$s（%2$s）', 'ys-mcp' ), $names[ $id ], '#' . $id ) : $id, $ids ) );
	}

	/**
	 * 逗號分開的值（純函式；全形逗號、頓號、空白也算）。
	 *
	 * @param mixed $value 文字或陣列。
	 * @return string[]
	 */
	private static function split( $value ): array {
		$parts = is_array( $value ) ? array_map( [ YSCartForm::class, 'scalar' ], $value ) : (array) preg_split( '/[,，、\s]+/u', YSCartForm::scalar( $value ) );
		return array_values( array_unique( array_filter( $parts, static fn( string $one ): bool => '' !== $one ) ) );
	}
}
