<?php
/**
 * AI 設置（1.5.0；YS CART 的「AI 設置」頁）：用哪一家的 AI 寫商品文案、做圖，每月花多少為上限
 *
 * 頁面上只有空的容器，內容由 JS 讀 GET /admin/ai/settings、/admin/ai/capabilities 畫出來，儲存走 POST /admin/ai/settings，
 * 那支 API 只存送來的欄位，沒有送的不動。這裡用同樣的資料畫成表單。
 * API Key 只看得到填了沒有，不能經 MCP 填；測試連線、更新模型清單是動作，不在這裡做；Prompt 模板頁只有清單，沒有編輯表單。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartAiForm {

	/** 「全域偏好」的五種用途 => [ 名稱, 看哪一種能力 ]（ys-ec-ai-settings.js 的 capRows）。 */
	private const USES = [
		'text'              => [ '文案', 'text' ],
		'seo'               => [ 'SEO 描述', 'text' ],
		'structured_output' => [ '結構化資料', 'structured_output' ],
		'image_generation'  => [ '圖片生成', 'image_generation' ],
		'image_edit'        => [ '圖片編輯', 'image_edit' ],
	];

	/**
	 * 表單。
	 *
	 * @param array{html: string, url: string} $page 頁面。
	 * @param array<string, mixed>             $sec  區塊。
	 * @return YSCartForm|\WP_Error|null
	 */
	public static function form( array $page, array $sec ) {
		$settings = self::read( '/admin/ai/settings' );
		$able     = is_wp_error( $settings ) ? $settings : self::read( '/admin/ai/capabilities' );
		return is_wp_error( $able ) ? $able : YSCartAppForms::made( self::html( $settings, $able ), $page['url'] );
	}

	/**
	 * 讀 AI 的後台 REST：回應是 { success, code, message, data }。
	 *
	 * @param string $route 路徑。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function read( string $route ) {
		$res  = YSCartRest::call( 'GET', $route );
		$data = is_array( $res['data'] ) ? ( $res['data']['data'] ?? null ) : null;
		if ( $res['ok'] && is_array( $data ) ) {
			return $data;
		}
		$why = is_array( $res['data'] ) && is_scalar( $res['data']['message'] ?? null ) ? (string) $res['data']['message'] : $res['message'];
		return new \WP_Error( 'ys_mcp_yscart_form_missing', '讀不到 YS CART 的 AI 設定' . ( '' !== $why ? '：' . rtrim( $why, '。' ) : '' ) . '。' );
	}

	/**
	 * 畫成表單（純函式）。
	 *
	 * @param array<string, mixed> $settings GET /admin/ai/settings 的 data。
	 * @param array<string, mixed> $able     GET /admin/ai/capabilities 的 data：能力 => 服務商 => { provider_label, supports, usable, reason, models }。
	 */
	public static function html( array $settings, array $able ): string {
		$names = [];
		foreach ( $able as $rows ) {
			foreach ( (array) $rows as $id => $row ) {
				$names[ $id ] = $names[ $id ] ?? (string) ( $row['provider_label'] ?? $id );
			}
		}
		$out = '';
		foreach ( $names as $id => $label ) {
			$now  = (array) ( $settings[ $id ] ?? [] );
			$html = YSCartAppForms::toggle( "{$id}[enabled]", '啟用 ' . $label, ! empty( $now['enabled'] ) );
			if ( false !== ( $now['accepts_api_key_input'] ?? true ) ) {
				$html .= YSCartAppForms::text( "{$id}[api_key]", 'API Key', empty( $now['api_key_set'] ) ? '' : '********', [ 'type' => 'password' ] );
			}
			$html .= YSCartAppForms::pick( "{$id}[text_model]", '文案模型', self::models( $able['text'][ $id ] ?? [] ), (string) ( $now['text_model'] ?? '' ) );
			if ( ! empty( $able['image_generation'][ $id ]['supports'] ) ) {
				$html .= YSCartAppForms::pick( "{$id}[image_model]", '圖片模型', self::models( $able['image_generation'][ $id ] ), (string) ( $now['image_model'] ?? '' ) );
				$html .= YSCartAppForms::pick(
					"{$id}[image_quality]",
					'圖片品質',
					[
						'low'    => 'low（最便宜）',
						'medium' => 'medium（推薦）',
						'high'   => 'high（最好）',
					],
					(string) ( $now['image_quality'] ?? '' )
				);
			}
			$out .= YSCartAppForms::section( $label, $html );
		}
		return $out . self::defaults( (array) ( $settings['defaults'] ?? [] ), $able );
	}

	/**
	 * 「全域偏好」那一頁籤（純函式）。
	 *
	 * @param array<string, mixed> $now  現在的偏好。
	 * @param array<string, mixed> $able 各家的能力。
	 */
	private static function defaults( array $now, array $able ): string {
		$html = '';
		foreach ( self::USES as $use => [ $label, $kind ] ) {
			$who = [ '' => '自動' ];
			$all = [ '' => '預設' ];
			foreach ( (array) ( $able[ $kind ] ?? [] ) as $id => $row ) {
				$name       = (string) ( $row['provider_label'] ?? $id );
				$who[ $id ] = [
					'label' => $name,
					'off'   => empty( $row['usable'] ),
				] + ( empty( $row['usable'] ) ? [ 'info' => '現在不能用：先啟用這一家、在後台填 API Key 並測試連線' ] : [] );
				foreach ( self::models( (array) $row ) as $model => $text ) {
					$all[ $model ] = [
						'label' => $text,
						'info'  => isset( $all[ $model ] ) ? $all[ $model ]['info'] . '、' . $name : $name,
					];
				}
			}
			$html .= YSCartAppForms::pick( "defaults[{$use}_provider]", $label . '預設服務商', $who, (string) ( $now[ $use . '_provider' ] ?? '' ) );
			$html .= YSCartAppForms::pick( "defaults[{$use}_model]", $label . '預設模型', $all, (string) ( $now[ $use . '_model' ] ?? '' ), '選項的 info 是哪一家的模型；要跟上面選的服務商同一家。' );
		}
		return YSCartAppForms::section( '各功能預設服務商與模型', $html ) . YSCartAppForms::section(
			'預算控管',
			YSCartAppForms::text(
				'defaults[monthly_budget_usd]',
				'月度成本上限（USD）',
				YSCartForm::scalar( $now['monthly_budget_usd'] ?? 0 ),
				[
					'type' => 'number',
					'min'  => '0',
					'step' => '0.01',
				],
				'0＝不限。'
			) . YSCartAppForms::toggle( 'defaults[budget_strict]', '超出上限時拒絕請求', ! empty( $now['budget_strict'] ) )
		);
	}

	/**
	 * 一家的模型（純函式）。
	 *
	 * @param array<string, mixed> $row 那一家在某種能力的資料。
	 * @return array<string, string> 代號 => 名稱。
	 */
	private static function models( array $row ): array {
		$out = [];
		foreach ( (array) ( $row['models'] ?? [] ) as $one ) {
			if ( is_array( $one ) && '' !== (string) ( $one['id'] ?? '' ) ) {
				$out[ (string) $one['id'] ] = (string) ( $one['label'] ?? $one['id'] );
			}
		}
		return $out;
	}

	/**
	 * 換了預設服務商，模型也要是那一家的（後台頁面換服務商時會自動清掉不是那一家的模型）。
	 *
	 * @param array<string, mixed> $changes 要改的欄位。
	 * @param array<string, mixed> $memo    { fields }。
	 */
	public static function error( array $changes, array $memo ): ?string {
		foreach ( self::USES as $use => [ $label ] ) {
			[ $who, $which ] = [ "defaults[{$use}_provider]", "defaults[{$use}_model]" ];
			if ( ! isset( $changes[ $who ] ) && ! isset( $changes[ $which ] ) ) {
				continue;
			}
			$id    = YSCartForm::scalar( $changes[ $who ] ?? ( $memo['fields'][ $who ]['value'] ?? '' ) );
			$model = YSCartForm::scalar( $changes[ $which ] ?? ( $memo['fields'][ $which ]['value'] ?? '' ) );
			$name  = (string) ( $memo['fields'][ $who ]['names'][ $id ] ?? $id );
			if ( '' === $model || ( '' !== $id && in_array( $name, explode( '、', (string) ( $memo['fields'][ $which ]['notes'][ $model ] ?? '' ) ), true ) ) ) {
				continue;
			}
			return '' === $id
				? "「{$label}預設服務商」是自動時，「{$label}預設模型」（{$which}）要一起改成空白（＝預設）。"
				: "「{$label}預設模型」現在是「" . ( $memo['fields'][ $which ]['names'][ $model ] ?? $model ) . "」，不是 {$name} 的模型。請一起改 {$which}：選 {$name} 的模型，或空白（＝預設）。";
		}
		return null;
	}

	/**
	 * 存：只送改到的，照服務商與 defaults 分組。
	 *
	 * @param YSCartAdminSession   $s       工作階段。
	 * @param array<string, mixed> $sec     區塊。
	 * @param array<string, mixed> $page    { form, html, url }。
	 * @param array<string, mixed> $after   每個欄位現在的值。
	 * @param array<string, mixed> $changed 改到的。
	 * @return array<int, array{tone: string, text: string}>
	 */
	public static function save( YSCartAdminSession $s, array $sec, array $page, array $after, array $changed ): array {
		$changed = array_filter( $changed, static fn( string $name ): bool => 1 !== preg_match( '/\[api_key\]$/D', $name ), ARRAY_FILTER_USE_KEY );
		if ( isset( $changed['defaults[monthly_budget_usd]'] ) ) {
			$changed['defaults[monthly_budget_usd]'] = (float) $changed['defaults[monthly_budget_usd]'];
		}
		$res = YSCartRest::call( 'POST', '/admin/ai/settings', YSCartAppForms::nested( $changed ) );
		$own = is_array( $res['data'] ) ? $res['data'] : [];
		if ( $res['ok'] && array_key_exists( 'success', $own ) ) {
			$res['ok']      = true === $own['success'];
			$res['message'] = is_scalar( $own['message'] ?? null ) ? (string) $own['message'] : '';
		}
		return YSCartAppForms::said( $res, $page['form'] );
	}
}
