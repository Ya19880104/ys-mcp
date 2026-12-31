<?php
/**
 * 後台表單的共用操作：列欄位給 AI、算 hash、比對 expected、套用變更、送出並判讀結果、讀回驗證
 *
 * 「改之前」的值怎麼來（v0.2 W2 設計稿 §4）：核准前的驗證與預覽在唯讀防護下跑，不能開後台工作階段；所以 AI 先用
 * admin-form-get／settings-get 讀，把要改的欄位現值放在 expected。預覽照 expected → 新值列；執行時重開表單比對，
 * 任何一個不符就拒絕，核准的人看到的「改之前」一定是當下的真值。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Security\YSSecretMasker;

defined( 'ABSPATH' ) || exit;

final class YSCartFormOps {

	/** 每次頁面重開都會變、不能當內容比對的欄位。 */
	private const VOLATILE = '/(^_wpnonce$|nonce|^_wp_http_referer$|form_complete|form_end|tabs_baseline|^_ys_ec_redirect$|^ys_ec_brand_save$)/';

	/** 秘密欄位（讀不回值、永遠不能寫）；YSSecretMasker 認得的也算，見 is_secret()。 */
	private const SECRET = '/(secret|password|passwd|hash_key|hash_iv|api_?key|sign_key|client_key|check_code|token|credential|private_key|api_?code|verify_key|verification_code|access_key|partner_key|(^|_)app_key)/i';

	/** 金流物流憑證、商店代號、清除憑證、銀行帳號（遮蔽、不能寫）。1.5.0 加 LINE Pay、台灣Pay、TapPay、PayNow、速買配、QuickBuy、美安、社群登入的帳號，與要跟密鑰成對更換的 Turnstile site key。 */
	private const CREDENTIAL = '/(merchant_id|store_id|(^|_)company|customer_code|uncode|(^|_)idno|client_id|_source$|_clear$|clear_secret|account_no|bank_code|account_name|apple_verify|channel_id|platform_id|user_account|(^|_)grvc$|(^|[_\[])ap[ip]_id\]?$|site_key|\[bank_name\]|(^|_)(offer|advertiser)_id$)/i';

	/** 名字像商店代號、其實是一般設定（完全相同才算，1.5.0）：綠界物流用哪一組設定、7-ELEVEN 退貨門市、黑貓叫車的公司名稱。 */
	private const NOT_CREDENTIAL = [ 'ys_ec_ecpay_logistics_b2c_home_source', 'ys_ec_ecpay_logistics_c2c_source', 'ys_ec_ecpay_ship_unimart_c2c_return_store_id', 'contact_company' ];

	/** 一次最多改幾個欄位。 */
	public const MAX_CHANGES = 80;

	/** 0.3.0-beta.12：紀錄與 add-on 寫入的純文字欄位（不看危險網址；依據見 text_paths()）。 */
	public const TEXT_FIELDS = [ 'name', 'title', 'description', 'short_description', 'campaign_name', 'rule_name', 'label', 'seo_title', 'seo_description', 'og_title', 'og_description' ];

	/**
	 * 是不是秘密欄位。
	 *
	 * 每個工具的回傳最後都會經過 YSSecretMasker，它會遮的欄位這裡也算秘密：不然 AI 看到的是遮蔽字樣、卻以為可以改。
	 *
	 * @param string $name  欄位名。
	 * @param string $type  類型。
	 * @param mixed  $value 現在的值（一看格式就是金鑰的，欄位名看不出來也算）。
	 */
	public static function is_secret( string $name, string $type = '', $value = null ): bool {
		if ( 'password' === $type || ( is_string( $value ) && YSSecretMasker::is_secret_value( $value ) ) ) {
			return true;
		}
		if ( in_array( $name, YSSecretMasker::PLAIN_NAMES, true ) ) {
			return false;
		}
		return 1 === preg_match( self::SECRET, $name ) || ( YSSecretMasker::is_secret_name( $name ) && ! self::is_credential( $name ) );
	}

	/**
	 * 是不是憑證類欄位。
	 *
	 * @param string $name 欄位名。
	 */
	public static function is_credential( string $name ): bool {
		return 1 === preg_match( self::CREDENTIAL, $name ) && ! in_array( $name, self::NOT_CREDENTIAL, true );
	}

	/**
	 * 系統欄位（不給 AI 改）。
	 *
	 * @param array<string, mixed> $field YSCartForm::field() 的結果。
	 */
	public static function is_system( array $field ): bool {
		return in_array( $field['type'], [ 'hidden', 'submit', 'button', 'image', 'reset', 'file' ], true ) || 1 === preg_match( self::VOLATILE, $field['name'] );
	}

	/**
	 * 遮蔽到剩後 4 碼。
	 *
	 * @param mixed $value 值。
	 */
	public static function mask_tail( $value ): string {
		$v = is_array( $value ) ? implode( ',', array_map( [ YSCartForm::class, 'scalar' ], $value ) ) : YSCartForm::scalar( $value );
		if ( '' === $v ) {
			return '';
		}
		return mb_strlen( $v ) <= 4 ? str_repeat( '•', mb_strlen( $v ) ) : str_repeat( '•', 4 ) . mb_substr( $v, -4 );
	}

	/**
	 * 表單欄位清單（給 AI；秘密、憑證遮蔽）。
	 *
	 * @param YSCartForm    $form     表單。
	 * @param callable|null $writable function( array $field ): bool；null＝非系統、非秘密、非憑證、非 disabled 都算可寫。
	 * @param int           $max_choices 每個欄位最多列幾個選項。
	 * @return array<int, array<string, mixed>>
	 */
	public static function fields( YSCartForm $form, ?callable $writable = null, int $max_choices = 60 ): array {
		$out = [];
		foreach ( $form->names() as $name ) {
			$f = $form->field( $name );
			if ( null === $f || in_array( $f['type'], [ 'submit', 'button', 'image', 'reset', 'file' ], true ) || 1 === preg_match( self::VOLATILE, $name ) ) {
				continue;
			}
			$secret     = self::is_secret( $name, $f['type'], $f['value'] );
			$credential = self::is_credential( $name );
			$row        = [
				'name'  => $name,
				'kind'  => $f['kind'],
				'label' => $f['label'],
			];
			if ( $secret ) {
				$row['value']  = null;
				$row['secret'] = true;
				$row['note']   = '秘密欄位：不回傳、不能經 MCP 修改。';
			} elseif ( $credential ) {
				$row['value']  = self::mask_tail( $f['value'] );
				$row['masked'] = true;
			} else {
				$row['value'] = $f['value'];
			}
			if ( [] !== $f['choices'] ) {
				$row['choices'] = array_slice( $f['choices'], 0, $max_choices );
				if ( count( $f['choices'] ) > $max_choices ) {
					$row['choices_truncated'] = count( $f['choices'] );
				}
			}
			$can             = ! $secret && ! $credential && ! $f['disabled'] && ! self::is_system( $f );
			$row['writable'] = $can && ( null === $writable || (bool) $writable( $f ) );
			if ( $f['disabled'] ) {
				$row['disabled'] = true;
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * 表單內容的 hash（不含 nonce 等每次都變的欄位、按鈕、秘密欄位）。
	 *
	 * @param YSCartForm $form 表單。
	 */
	public static function hash( YSCartForm $form ): string {
		$data = [];
		foreach ( $form->names() as $name ) {
			$f = $form->field( $name );
			if ( null === $f || in_array( $f['type'], [ 'submit', 'button', 'image', 'reset', 'file', 'password' ], true ) || 1 === preg_match( self::VOLATILE, $name ) ) {
				continue;
			}
			$v             = $f['value'];
			$data[ $name ] = is_array( $v ) ? array_values( array_map( [ YSCartForm::class, 'scalar' ], $v ) ) : ( is_bool( $v ) ? ( $v ? '1' : '0' ) : YSCartForm::scalar( $v ) );
			if ( is_array( $data[ $name ] ) && in_array( $f['kind'], [ 'checkbox_group', 'select_multiple' ], true ) ) {
				sort( $data[ $name ] );
			}
		}
		ksort( $data );
		return md5( (string) wp_json_encode( $data ) );
	}

	/**
	 * 比對 expected（每個要改的欄位現值）；表單上的現值不同就拒絕。
	 *
	 * @param YSCartForm           $form     表單。
	 * @param array<string, mixed> $expected 欄位名 → 讀到的值。
	 * @param string[]             $new_rows 新列欄位（表單上本來沒有，不用比）。
	 * @return true|\WP_Error
	 */
	public static function check_expected( YSCartForm $form, array $expected, array $new_rows = [] ) {
		$diff = [];
		foreach ( $expected as $name => $want ) {
			$name = (string) $name;
			if ( in_array( $name, $new_rows, true ) ) {
				continue;
			}
			$f   = $form->field( $name );
			$now = null === $f ? null : $f['value'];
			if ( null === $f && null === $want ) {
				continue;
			}
			if ( null === $f || ! YSCartForm::same_field( $f, $want ) ) {
				$diff[] = $name . '：現在是 ' . self::show( $now ) . '（expected ' . self::show( $want ) . '）';
			}
		}
		if ( [] !== $diff ) {
			return new \WP_Error( 'ys_mcp_yscart_content_changed', '後台的現值和 expected 不同，沒有送出：' . implode( '；', array_slice( $diff, 0, 8 ) ) . '。請重讀後再決定。' );
		}
		return true;
	}

	/**
	 * 套用變更（每個欄位都要可寫）。
	 *
	 * @param YSCartForm           $form     表單。
	 * @param array<string, mixed> $changes  欄位名 → 新值。
	 * @param callable|null        $writable  額外的可寫判斷。
	 * @param string[]             $hidden_ok 可以填值的 hidden 欄位（regex；例如商品圖片網址）。
	 * @return true|\WP_Error
	 */
	public static function apply( YSCartForm $form, array $changes, ?callable $writable = null, array $hidden_ok = [] ) {
		foreach ( $changes as $name => $value ) {
			$name = (string) $name;
			$err  = self::writable_error( $form, $name, $writable, $hidden_ok );
			if ( null !== $err ) {
				return $err;
			}
			$set = $form->set( $name, $value );
			if ( is_wp_error( $set ) ) {
				return $set;
			}
		}
		return true;
	}

	/**
	 * 這個欄位為什麼不能寫（可以寫回 null）。
	 *
	 * @param YSCartForm    $form     表單。
	 * @param string        $name     欄位名。
	 * @param callable|null $writable  額外判斷。
	 * @param string[]      $hidden_ok 可以填值的 hidden 欄位（regex）。
	 */
	public static function writable_error( YSCartForm $form, string $name, ?callable $writable = null, array $hidden_ok = [] ): ?\WP_Error {
		$f = $form->field( $name );
		if ( null === $f ) {
			$proto = $form->template_for( $name );
			if ( null === $proto ) {
				return new \WP_Error( 'ys_mcp_yscart_field_missing', "後台表單上沒有「{$name}」這個欄位。先用讀取工具看有哪些欄位。" );
			}
			$f = [
				'name'     => $name,
				'kind'     => $proto['type'],
				'type'     => 'hidden' === $proto['type'] ? 'text' : $proto['type'], // 樣板列的 hidden（例如規格的 attributes）是資料欄，可以填。
				'label'    => $proto['label'],
				'value'    => null,
				'choices'  => [],
				'disabled' => false,
			];
		}
		if ( self::is_secret( $name, $f['type'], $f['value'] ) ) {
			return new \WP_Error( 'ys_mcp_yscart_secret_field', "「{$name}」是秘密欄位（金鑰、密碼、權杖），不能經 MCP 讀取或修改；請網站管理員到後台自己改。" );
		}
		if ( self::is_credential( $name ) ) {
			return new \WP_Error( 'ys_mcp_yscart_credential_field', "「{$name}」是金流物流的憑證或商店代號，不能經 MCP 修改；請網站管理員到後台自己改。" );
		}
		if ( $f['disabled'] ) {
			return new \WP_Error( 'ys_mcp_yscart_field_disabled', "「{$name}」在後台是停用狀態（disabled），YS CART 不會收這個欄位。" );
		}
		$hidden_allowed = 'hidden' === $f['type'] && 1 !== preg_match( self::VOLATILE, $name ) && [] !== array_filter( $hidden_ok, static fn( $re ) => 1 === preg_match( $re, $name ) );
		if ( self::is_system( $f ) && null !== $form->field( $name ) && ! $hidden_allowed ) {
			return new \WP_Error( 'ys_mcp_yscart_field_readonly', "「{$name}」是系統欄位，不能直接改。" );
		}
		if ( null !== $writable && ! $writable( $f ) ) {
			return new \WP_Error( 'ys_mcp_yscart_field_not_allowed', "「{$name}」不能用這個工具改（請看工具說明用哪個工具）。" );
		}
		return null;
	}

	/**
	 * 開表單、改、送出、讀提示。
	 *
	 * @param YSCartAdminSession            $session   工作階段。
	 * @param string                        $path      表單頁。
	 * @param array<string, mixed>          $match     表單條件。
	 * @param callable                      $mutate    function( YSCartForm $form, string $html ): true|\WP_Error。
	 * @param array{0:string,1:string}|null $submitter 按鈕。
	 * @return array{code:int, final_url:string, query:array<string,string>, notices:array<int, array{tone:string,text:string}>, before:array<int, array{tone:string,text:string}>, html:string}|\WP_Error
	 */
	public static function submit_form( YSCartAdminSession $session, string $path, array $match, callable $mutate, ?array $submitter = null ) {
		$page = YSCartAdmin::load_form( $session, $path, $match );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		$before = YSCartAdmin::notices( $page['html'] );
		$ok     = $mutate( $page['form'], $page['html'] );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$res = YSCartAdmin::submit( $session, $page['form'], $submitter );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return [
			'code'      => $res['code'],
			'final_url' => $res['final_url'],
			'query'     => YSCartAdmin::query_args( $res['final_url'] ),
			'notices'   => self::new_notices( $before, $res['notices'] ),
			'before'    => $before,
			'html'      => $res['html'],
		];
	}

	/**
	 * 送出後才出現的提示（扣掉頁面上本來就有的常駐提示與說明文字），最多 YSCartAdmin::MAX_NOTICES 則。
	 *
	 * @param array<int, array{tone:string,text:string}> $before 送出前。
	 * @param array<int, array{tone:string,text:string}> $after  送出後。
	 * @return array<int, array{tone:string,text:string}>
	 */
	public static function new_notices( array $before, array $after ): array {
		$seen = array_map( static fn( $n ) => $n['text'], $before );
		return YSCartAdmin::limit( array_filter( $after, static fn( $n ) => ! in_array( $n['text'], $seen, true ) ) );
	}

	/**
	 * YS CART 後台說「可能已經寫入」、要另外核對的用語（1.4.0 複審 D2 L5-7；比對 YS CART 印出來的原文）。明說沒有存的（確認不了而且說未儲存、或「沒有變更」）不算。
	 * 「儲存結果尚未確認」：品牌存完讀回對不上時同一頁重畫的那一句（YSBrandAdmin，新增時資料可能已經寫進去）。
	 * 1.4.1：YS CART 3.0.5 起，這些情況一律改寫成「…時資料庫沒有正常回覆」（購物金活動、加價購活動、購物金事件規則、
	 * 會員等級、折扣活動、分類、商品，以及優惠券與折扣活動的刪除停在半路），要先讀回核對，不能當成被拒。
	 * 1.4.8：最後兩個是訂單收件資料、設定與列表批次操作的寫法（「儲存時沒有收到資料庫的完成回覆…」「沒有收到這次儲存的結果…」）。
	 */
	public const UNCERTAIN_MARKERS = [ '還不確定', '結果待確認', '可能已寫入', '可能已經寫入', '未能確認儲存', '儲存結果尚未確認', '資料庫沒有正常回覆', '沒有收到資料庫的完成回覆', '沒有收到這次儲存的結果' ];

	/**
	 * 1.4.1：同一句裡明說這次什麼都沒做的（例：「取得訂閱處理權時資料庫沒有正常回覆，這次沒有變更」），不算可能已經寫入。
	 * 1.4.8 加「這次沒有儲存」（「上一筆分類變更沒有收到資料庫的完成回覆，這次沒有儲存。」）。
	 */
	public const NOT_WRITTEN_MARKERS = [ '這次沒有變更', '這次沒有建立', '這次沒有送出', '這次沒有儲存' ];

	/**
	 * 這句提示是不是在說「可能已經寫入、要另外核對」（純函式）。
	 *
	 * @param string $text 提示文字。
	 */
	public static function is_uncertain_text( string $text ): bool {
		foreach ( self::NOT_WRITTEN_MARKERS as $marker ) {
			if ( false !== strpos( $text, $marker ) ) {
				return false;
			}
		}
		foreach ( self::UNCERTAIN_MARKERS as $marker ) {
			if ( false !== strpos( $text, $marker ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 依提示判斷失敗（有 danger 就失敗；只有 warning 不算）。
	 * 1.4.0 複審 D2 L5-7：danger 提示說可能已經寫入（例：「未能確認儲存，可能已寫入」）時回 ys_mcp_yscart_uncertain，
	 * 不當成拒絕（AI 看到拒絕會直接重送）。
	 *
	 * @param array<int, array{tone:string,text:string}> $notices 提示。
	 * @param string                                     $what    做什麼。
	 * @param string                                     $detail  讀回看到的事實（完整句子，1.4.8）：接在 YS CART 說的話後面。
	 */
	public static function failure( array $notices, string $what, string $detail = '' ): ?\WP_Error {
		$text = YSCartAdmin::red_text( $notices );
		if ( '' === $text ) {
			return null;
		}
		foreach ( $notices as $n ) {
			if ( 'danger' === $n['tone'] && self::is_uncertain_text( (string) $n['text'] ) ) {
				return new \WP_Error( 'ys_mcp_yscart_uncertain', "YS CART 回報這次{$what}停在半路，可能已經寫入：" . self::with_detail( (string) $n['text'], $detail ) . ' 請先用讀取工具重讀核對，不要直接再送一次。' );
			}
		}
		return new \WP_Error( 'ys_mcp_yscart_write_refused', "YS CART 拒絕了這次{$what}：" . self::with_detail( $text, $detail ) );
	}

	/**
	 * YS CART 的一句話後面接上讀回看到的事實；那句沒有標點結尾就補句號（純函式，1.4.8）。
	 *
	 * @param string $text   YS CART 說的話。
	 * @param string $detail 讀回看到的事實（可以是空字串）。
	 */
	private static function with_detail( string $text, string $detail ): string {
		if ( '' === $detail ) {
			return $text;
		}
		return $text . ( 1 === preg_match( '/[。！？.!?）」]$/u', $text ) ? '' : '。' ) . $detail;
	}

	/**
	 * 說「可能已經寫入、要另外核對」的那一則（純函式，1.4.8）；沒有回空字串。
	 * YS CART 3.0.5 起，紅字以外的提示都印成同一種灰字（tone＝info），所以除了「已儲存」的都看，不只看 warning；紅字的通常由 failure() 處理。
	 *
	 * @param array<int, array{tone:string,text:string}> $notices 送出後才出現的提示。
	 * @param bool                                       $red     紅字也看（settled() 不經過 failure()）。
	 */
	public static function unsure_text( array $notices, bool $red = false ): string {
		$skip = $red ? [ 'success' ] : [ 'success', 'danger' ];
		foreach ( $notices as $n ) {
			$text = (string) ( $n['text'] ?? '' );
			if ( ! in_array( $n['tone'] ?? '', $skip, true ) && self::is_uncertain_text( $text ) ) {
				return $text;
			}
		}
		return '';
	}

	/**
	 * YS CART 說的原因（接在錯誤訊息後面；純函式，1.4.8）；頁面上沒有新的提示、或只有單純的「已儲存」回空字串。
	 *
	 * @param array<int, array{tone:string,text:string}> $notices 送出後才出現的提示。
	 */
	public static function said( array $notices ): string {
		$text = YSCartAdmin::reason( $notices );
		return '' !== $text ? '（YS CART：' . $text . '）' : '';
	}

	/**
	 * 讀回確認這次沒有照要的寫進去時回的錯誤（純函式，1.4.8）。頁面上有紅字：YS CART 說的話後面接 $detail；沒有紅字：$fact 與 $detail，
	 * 後面接 YS CART 說的原因（3.0.5 起多數被拒的原因是灰字）。那句說可能已經寫入（unsure_text()）就回 ys_mcp_yscart_uncertain，不當成拒絕。
	 *
	 * @param array<int, array{tone:string,text:string}> $notices 送出後才出現的提示。
	 * @param string                                     $what    做什麼（例：改訂單狀態）。
	 * @param string                                     $fact    沒有做到什麼（完整句子）；有紅字時「YS CART 拒絕了…」已經說了，不重複。
	 * @param string                                     $detail  讀回看到的事實（完整句子：哪幾筆改好了、現在的值…），兩種都會寫出來。
	 */
	public static function refused( array $notices, string $what, string $fact, string $detail = '' ): \WP_Error {
		$fail = self::failure( $notices, $what, $detail );
		if ( null !== $fail ) {
			return $fail;
		}
		$fact  .= $detail;
		$unsure = self::unsure_text( $notices );
		if ( '' !== $unsure ) {
			return new \WP_Error( 'ys_mcp_yscart_uncertain', "{$fact}（YS CART：{$unsure}）請先用讀取工具重讀核對，不要直接再送一次。" );
		}
		return new \WP_Error( 'ys_mcp_yscart_write_refused', $fact . self::said( $notices ) );
	}

	/**
	 * 讀回之後，每個要改的欄位是哪一種情況（純函式，1.4.8）：
	 * - changed：跟原來的值不同了；other 是其中跟送出的值也不同的（多半是 YS CART 整理過，也可能是它改存別的值）。
	 * - kept：讀回還是原來的值，跟送出的不同。
	 * - unread：沒辦法比對：讀回沒有這個欄位（新增的一列存檔後欄位編號會換），或沒有原來的值可以比、讀回又不是送出的值。
	 * 送出的值跟原來一樣、讀回也沒有變的，四種都不算。
	 *
	 * @param array<string, mixed> $stored   讀回的值。
	 * @param array<string, mixed> $changes  要改成的值。
	 * @param array<string, mixed> $expected 原來的值。
	 * @param string[]             $lists    1.5.0：連順序一起比的欄位（readback() 的 lists）。
	 * @return array{changed: string[], other: string[], kept: string[], unread: string[]}
	 */
	public static function compare( array $stored, array $changes, array $expected, array $lists = [] ): array {
		$out = [
			'changed' => [],
			'other'   => [],
			'kept'    => [],
			'unread'  => [],
		];
		foreach ( $changes as $name => $want ) {
			$field = (string) $name;
			if ( ! array_key_exists( $name, $stored ) ) {
				$out['unread'][] = $field;
				continue;
			}
			$same = [ YSCartForm::class, in_array( $field, $lists, true ) ? 'same_list' : 'same_value' ];
			$hit  = $same( $stored[ $name ], $want );
			if ( ! array_key_exists( $name, $expected ) ) {
				$out[ $hit ? 'changed' : 'unread' ][] = $field;
			} elseif ( ! $same( $stored[ $name ], $expected[ $name ] ) ) {
				$out['changed'][] = $field;
				if ( ! $hit ) {
					$out['other'][] = $field;
				}
			} elseif ( ! $hit ) {
				$out['kept'][] = $field;
			}
		}
		return $out;
	}

	/**
	 * 欄位名稱列成一句（純函式，1.4.8）；最多列 10 個。
	 *
	 * @param string[] $fields 欄位名。
	 */
	private static function names( array $fields ): string {
		return implode( '、', array_slice( $fields, 0, 10 ) ) . ( count( $fields ) > 10 ? ' 等 ' . count( $fields ) . ' 個' : '' );
	}

	/**
	 * 重開後台表單讀回之後，這次的修改存好了沒有（純函式，1.4.8；優惠活動、分類、品牌與設定共用）。
	 * 以讀回為準，YS CART 說的話只當原因：設定頁可以只擋下其中一欄、其他照存，紅字和「設定已儲存」會同時出現。
	 * - YS CART 說可能已經寫入、讀回又不是每一欄都是要的：結果待確認。
	 * - 有改到的：存好了；沒改到、存成別的值、沒辦法比對的欄位與 YS CART 說的原因放進 warnings。
	 * - 要改的欄位都還是原來的值：被拒。
	 * - 只有沒辦法比對的欄位（例如只新增規則列）：YS CART 有說存好（「已儲存」或導頁）、又沒有紅字才算存好；沒有就是被拒或結果待確認。
	 *
	 * @param array<string, mixed> $result   submit_form() 的結果，加上 readback()；讀回失敗的呼叫端先處理（read_error()）。
	 * @param array<string, mixed> $changes  要改成的值。
	 * @param array<string, mixed> $expected 原來的值。
	 * @param string               $what     做了什麼（例：修改品牌 #5 的內容）。
	 * @param string               $next     結果待確認時的下一步。
	 * @return array{kept: string[], verified: bool, warnings: string[]}|\WP_Error 存好了：沒有改到的欄位、是不是每一欄讀回都是要的、要寫進回傳 warnings 的話。
	 */
	public static function settled( array $result, array $changes, array $expected, string $what, string $next ) {
		$notices   = (array) ( $result['notices'] ?? [] );
		$is        = self::compare( (array) ( $result['readback']['stored'] ?? [] ), $changes, $expected, (array) ( $result['readback']['lists'] ?? [] ) );
		$red       = '' !== YSCartAdmin::first_text( $notices, [ 'danger' ] );
		$moved     = self::redirected( $result );
		$success   = YSCartAdmin::has_tone( $notices, 'success' );
		$uncertain = static fn( string $why ): \WP_Error => new \WP_Error( 'ys_mcp_yscart_uncertain', "這次{$what}已經送出，{$why}{$next}" );

		$seen  = [] !== $is['changed'] ? '讀回已經改到的：' . self::names( $is['changed'] ) . '。' : '';
		$seen .= [] !== $is['kept'] ? '還是原來的值：' . self::names( $is['kept'] ) . '。' : '';
		$seen .= [] !== $is['unread'] ? '讀回沒辦法比對：' . self::names( $is['unread'] ) . '。' : '';
		$sure  = [] === $is['kept'] && [] === $is['other'] && [] === $is['unread'];
		$text  = $sure ? '' : self::unsure_text( $notices, true );
		if ( '' !== $text ) {
			return $uncertain( "YS CART 回報儲存結果還沒確認（YS CART：{$text}）。{$seen}" );
		}
		if ( [] === $is['changed'] && [] !== $is['kept'] ) {
			if ( [] !== $is['unread'] && ( $moved || $success ) ) {
				return $uncertain( '但沒辦法確認有沒有全部存好' . self::said( $notices ) . "。{$seen}" );
			}
			// 有的設定頁值不合規則時照樣說「設定已儲存」，只是那一項不收。
			return self::refused( $notices, $what, $success ? 'YS CART 回報已儲存，但沒有收下這次的值。' : 'YS CART 沒有儲存這次修改。', '重開後台讀回，要改的欄位都還是原來的值：' . self::names( $is['kept'] ) . '。' );
		}
		if ( [] === $is['changed'] && [] !== $is['unread'] && ( $red || ! ( $moved || $success ) ) ) {
			if ( ! $moved && ! $success && '' !== YSCartAdmin::reason( $notices ) ) {
				return self::refused( $notices, $what, 'YS CART 沒有儲存這次修改：沒有導到別的頁面，也沒有出現已儲存的提示。' );
			}
			return $uncertain( '但沒辦法確認有沒有存好' . self::said( $notices ) . "。{$seen}" );
		}
		if ( [] === $is['changed'] && [] === $is['unread'] && $red && ! $moved && ! $success ) {
			return self::refused( $notices, $what, 'YS CART 沒有儲存這次修改。' ); // 送出的值本來就是現在的值：讀回一致不代表收下了。
		}

		$warnings = [];
		if ( [] !== $is['kept'] ) {
			$warnings[] = self::kept_note( $is['kept'], $notices );
		}
		if ( [] !== $is['other'] ) {
			// 有紅字時多半是不合規則、改存別的值（例：Logo 不是圖片存成 0），不說是整理過。
			$warnings[] = '這些欄位存的值和送出的不同（' . ( $red ? '' : 'YS CART 可能整理過，' ) . '現在的值看 readback.stored）：' . self::names( $is['other'] ) . '。' . ( [] === $is['kept'] ? self::said( $notices ) : '' );
		}
		$blind = array_values( array_intersect( $is['unread'], (array) ( $result['readback']['blind'] ?? [] ) ) );
		$other = array_values( array_diff( $is['unread'], $blind ) );
		if ( [] !== $blind ) {
			$warnings[] = 'YS CART 存好後不會照樣印出這幾個欄位，沒辦法讀回比對：' . self::names( $blind ) . '。YS CART 回報這次已經存好，不用再送。';
		}
		if ( [] !== $other ) {
			$warnings[] = '這些欄位讀回沒辦法比對（新增的一列存檔後編號會換；也可能是別的設定改了，頁面不再顯示這一格），請用讀取工具看一次，不要直接再送：' . self::names( $other ) . '。' . ( [] === $is['kept'] && [] === $is['other'] ? self::said( $notices ) : '' );
		}
		if ( [] === $warnings && $red ) {
			$warnings[] = self::landed_note( $notices, $moved );
		}
		return [
			'kept'     => $is['kept'],
			'verified' => $sure,
			'warnings' => $warnings,
		];
	}

	/**
	 * 只有一部分欄位沒有改到時，給呼叫端的一句說明（放進 warnings；純函式，1.4.8）。
	 *
	 * @param string[]                                   $fields  還是原來的值的欄位（compare() 的 kept）。
	 * @param array<int, array{tone:string,text:string}> $notices 送出後才出現的提示。
	 */
	public static function kept_note( array $fields, array $notices ): string {
		return '這些欄位沒有改到，讀回還是原來的值：' . self::names( $fields ) . '。' . self::said( $notices );
	}

	/**
	 * 送出後 YS CART 有沒有導頁（code 3xx，含腳本轉址；純函式）。
	 * YS CART 存好會導到編輯頁或列表，導到的那一頁上的錯誤可能是那一頁自己讀不到資料（例如購物金活動列表讀不到事件規則），
	 * 不一定是這次被拒。但有的頁被拒時也導頁（例如會員生日），所以導頁本身不算成功：呼叫端要再看事實（讀回、找得到新的那一筆），
	 * 事實證明寫進去了才不當成被拒；沒有證明照舊用 failure()。
	 *
	 * @param array<string, mixed> $res submit_form() 的結果。
	 */
	public static function redirected( array $res ): bool {
		$code = (int) ( $res['code'] ?? 0 );
		return $code >= 300 && $code < 400;
	}

	/**
	 * 頁面上有錯誤、但事實證明這次已經寫進去時，給呼叫端的一句說明（放進 warnings；純函式）。
	 *
	 * @param array<int, array{tone:string,text:string}> $notices 送出後才出現的提示。
	 * @param bool                                       $moved   那一頁是不是存好後導到的（redirected()；1.4.8）；false＝同一頁重畫，或不知道有沒有導頁。
	 * @param string                                     $seen    讀回確認了什麼、接下來怎麼做（完整句子，1.4.8）；空字串＝要改的欄位都讀回確認了。
	 */
	public static function landed_note( array $notices, bool $moved = true, string $seen = '' ): string {
		if ( '' === $seen ) {
			$seen = $moved
				? '這次的寫入已經讀回確認；這則訊息是導到的那一頁顯示的，請另外照它說的確認。'
				: '這次要改的已經讀回確認；這則訊息說的可能是別的欄位，請另外照它說的確認。';
		}
		return ( $moved ? 'YS CART 存好後導到的頁面上有錯誤訊息：' : 'YS CART 存好後，頁面上有錯誤訊息：' ) . self::with_detail( YSCartAdmin::first_text( $notices, [ 'danger' ] ), $seen );
	}

	/**
	 * 讀回本身失敗的原因（readback() 重開表單讀不到；純函式）。讀到了回空字串。
	 *
	 * @param mixed $readback readback() 的結果。
	 */
	public static function read_error( $readback ): string {
		return is_array( $readback ) ? (string) ( $readback['read_error'] ?? '' ) : '';
	}

	/**
	 * 送出了、但讀回本身失敗（重開表單讀不到、讀資料表失敗）時回的錯誤（純函式）。
	 * 讀回失敗不是被拒的證據，也沒有證明寫進去了：回 ys_mcp_yscart_uncertain。送出後的頁面上有紅字就一起給（可能是導到的那一頁自己讀不到資料）。
	 *
	 * @param string                                     $what    這次做了什麼（例：修改品牌 #5 的內容）。
	 * @param array<int, array{tone:string,text:string}> $notices 送出後才出現的提示。
	 * @param string                                     $error   讀回失敗的原因。
	 * @param string                                     $next    下一步。
	 */
	public static function unread_error( string $what, array $notices, string $error, string $next ): \WP_Error {
		$text = YSCartAdmin::first_text( $notices, [ 'danger' ] );
		return new \WP_Error(
			'ys_mcp_yscart_uncertain',
			"這次{$what}已經送出" . ( '' !== $text ? "，送出後的頁面上有錯誤訊息（YS CART：{$text}）" : '' ) . "，但送出後讀回失敗：{$error} {$next}"
		);
	}

	/**
	 * 讀回驗證：重開表單，比對每個改過的欄位（YS CART 可能會正規化，例如取整數）。
	 * 重開表單讀不到時另外帶 read_error（原因）：讀回本身失敗，呼叫端回 ys_mcp_yscart_uncertain，不當成被拒（見 unread_error()）。
	 * verified 只看比對得到的欄位；重開的表單上沒有的（新增的一列存檔後編號會換）另外列在 unread（1.4.8）。
	 * lists（1.5.0）：每一筆有固定位置的清單，給 compare() 連順序一起比；回給 AI 之前用 result() 拿掉。
	 *
	 * @param YSCartAdminSession   $session 工作階段。
	 * @param string               $path    表單頁。
	 * @param array<string, mixed> $match   表單條件。
	 * @param array<string, mixed> $changes 改了什麼。
	 * @param callable|null        $seen    1.6.0：讀到的那一頁順便交給它（YSCartAdmin::load_form() 的結果）。
	 * @return array{verified:bool, stored:array<string, mixed>, differs:string[], unread?:string[], lists?:string[], read_error?:string}
	 */
	public static function readback( YSCartAdminSession $session, string $path, array $match, array $changes, ?callable $seen = null ): array {
		$page = YSCartAdmin::load_form( $session, $path, $match );
		if ( is_wp_error( $page ) ) {
			return [
				'verified'   => false,
				'stored'     => [],
				'differs'    => [ '讀回失敗：' . $page->get_error_message() ],
				'read_error' => $page->get_error_message(),
			];
		}
		if ( null !== $seen ) {
			$seen( $page );
		}
		$stored  = [];
		$differs = [];
		$unread  = [];
		$lists   = [];
		foreach ( $changes as $name => $want ) {
			$f = $page['form']->field( (string) $name );
			if ( null === $f ) {
				if ( [] === $want ) {
					$stored[ $name ] = []; // 一個都沒有（例如清空圖庫）時，後台不印這個欄位。
				} else {
					$unread[] = (string) $name;
				}
				continue;
			}
			$stored[ $name ] = self::is_secret( (string) $name, $f['type'] ) ? null : $f['value'];
			if ( ! YSCartForm::same_field( $f, $want ) ) {
				$differs[] = (string) $name;
			}
			if ( YSCartForm::is_list( $f ) ) {
				$lists[] = (string) $name;
			}
		}
		$out = [
			'verified' => [] === $differs,
			'stored'   => $stored,
			'differs'  => $differs,
		];
		if ( [] !== $unread ) {
			$out['unread'] = $unread;
		}
		if ( [] !== $lists ) {
			$out['lists'] = $lists;
		}
		return $out;
	}

	/**
	 * 1.5.0：回給 AI 的讀回結果（拿掉只給比對用的 lists，verified 用 settled() 判斷的）。
	 *
	 * @param array<string, mixed> $readback readback() 的結果。
	 * @param bool                 $verified settled() 的 verified。
	 * @return array<string, mixed>
	 */
	public static function result( array $readback, bool $verified ): array {
		unset( $readback['lists'] );
		return array_merge( $readback, [ 'verified' => $verified ] );
	}

	/**
	 * 預覽用：前後值列。
	 *
	 * @param array<string, mixed> $changes  新值。
	 * @param array<string, mixed> $expected 舊值。
	 * @param array<string, string> $labels  欄位說明。
	 * @return array{rows: array<int, array<string, string>>, parts: string[]}
	 */
	public static function diff_rows( array $changes, array $expected, array $labels = [] ): array {
		$rows  = [];
		$parts = [];
		foreach ( $changes as $name => $value ) {
			$old    = array_key_exists( $name, $expected ) ? $expected[ $name ] : null;
			$label  = ( $labels[ $name ] ?? '' ) !== '' ? sprintf( /* translators: 1: 欄位名稱 2: 欄位代號 */ __( '%1$s（%2$s）', 'ys-mcp' ), $labels[ $name ], $name ) : (string) $name;
			$same   = array_key_exists( $name, $expected ) && YSCartForm::same_value( $old, $value );
			$rows[] = [
				'label' => $label,
				'value' => ( array_key_exists( $name, $expected ) ? self::show( $old ) : __( '（新增）', 'ys-mcp' ) ) . ' → ' . self::show( $value ),
				'tone'  => $same ? 'normal' : 'warning',
			];
			if ( ! $same ) {
				$parts[] = $label;
			}
		}
		return [
			'rows'  => $rows,
			'parts' => $parts,
		];
	}

	/**
	 * 值的顯示文字。
	 *
	 * @param mixed $v 值。
	 */
	public static function show( $v ): string {
		if ( null === $v || '' === $v ) {
			return __( '（空）', 'ys-mcp' );
		}
		if ( is_bool( $v ) ) {
			return $v ? YSAdminUi::pick( __( '勾選|狀態', 'ys-mcp' ) ) : __( '不勾', 'ys-mcp' );
		}
		if ( is_array( $v ) ) {
			$list = implode( ', ', array_map( [ YSCartForm::class, 'scalar' ], array_slice( $v, 0, 30 ) ) );
			$list = count( $v ) > 30 ? sprintf( /* translators: 1: 前 30 個 2: 總共幾個 */ __( '%1$s, …共 %2$d 個', 'ys-mcp' ), $list, count( $v ) ) : $list;
			return [] === $v ? __( '（無）', 'ys-mcp' ) : '[' . $list . ']';
		}
		$s = YSCartForm::scalar( $v );
		return mb_strlen( $s ) > 200 ? sprintf( /* translators: 1: 前 200 字 2: 總共幾個字 */ __( '%1$s…（共 %2$d 字）', 'ys-mcp' ), mb_substr( $s, 0, 200 ), mb_strlen( $s ) ) : $s;
	}

	/**
	 * 寫一筆 YS CART 系統日誌（channel mcp；寫不進去不影響結果）。
	 *
	 * @param string               $message 訊息。
	 * @param array<string, mixed> $context 內容（不要放個資、秘密）。
	 */
	public static function log( string $message, array $context = [] ): void {
		$logger = '\YangSheep\Ecommerce\Utils\YSLogger';
		if ( ! class_exists( $logger ) || ! method_exists( $logger, 'info' ) ) {
			return;
		}
		try {
			$context['agent_id'] = \YangSheep\MCP\Auth\YSRequestContext::agent_id();
			$context['agent']    = \YangSheep\MCP\Auth\YSRequestContext::agent_name();
			$logger::info( 'mcp', $message . '（代理 #' . (int) $context['agent_id'] . '）', $context );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * 輸入的 changes／expected 基本檢查（純函式；0.3.0-beta.9 起含不安全 HTML 檢查）。
	 *
	 * @param mixed $changes  changes。
	 * @param mixed $expected expected。
	 * @param bool  $text     0.3.0-beta.12：TEXT_FIELDS 列的欄位不看危險網址（紀錄寫入給 true；設定頁不給，一律看）。
	 * @return true|\WP_Error
	 */
	public static function check_input( $changes, $expected, bool $text = false ) {
		if ( ! is_array( $changes ) || [] === $changes ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'changes 要是「欄位名 → 新值」的物件，至少一個欄位。' );
		}
		if ( count( $changes ) > self::MAX_CHANGES ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '一次最多改 ' . self::MAX_CHANGES . ' 個欄位。' );
		}
		foreach ( array_keys( $changes ) as $name ) {
			if ( ! is_string( $name ) || '' === $name || strlen( $name ) > 200 ) {
				return new \WP_Error( 'ys_mcp_invalid_input', 'changes 的欄位名不正確。' );
			}
		}
		if ( null !== $expected && ! is_array( $expected ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'expected 要是「欄位名 → 讀到的現值」的物件。' );
		}
		// 0.3.0-beta.9：要寫的值跑不安全 HTML 檢查（YSHtmlGuard，一律嚴格：expected 是 AI 給的，不拿來當舊值）。
		// 紀錄（優惠、分類、品牌…）的名稱、說明，與設定頁的文字會輸出到前台或寄給顧客的信。
		// 0.3.0-beta.12：每個欄位（第 1 層）不管鍵名都看危險網址（url_depth 1）；$text 時 TEXT_FIELDS 不看。
		$unsafe = \YangSheep\MCP\Security\YSHtmlGuard::check_value( $changes, null, 'changes', false, 1, $text ? self::text_paths() : [] );
		return is_wp_error( $unsafe ) ? $unsafe : true;
	}

	/**
	 * 0.3.0-beta.12：YS CART 紀錄與 add-on 寫入的純文字欄位（第 1 層的鍵完全相同才算；YSHtmlGuard::check_value 的純文字路徑）。
	 * 依據（測試站，YS CART 3.0.2.1）：商品、分類、品牌、活動的名稱、標題、說明在前台模板用 esc_html()／esc_attr()／
	 * wp_kses_post() 輸出（templates/products/_product-card.php、product-detail.php、YSAddToCartShortcode、YSProductDetailShortcode），
	 * SEO、OG 欄位進 meta content（YSShopSeo::output_og_tags 的 esc_attr）與 ld+json（wp_json_encode）；前台腳本用 escHtml／escAttr；
	 * 全外掛與四個 add-on 沒有把這些欄位放進 href、src、location 的地方。
	 * YS CART 的分類、品牌存在自己的資料表，沒有區塊綁定來源。
	 *
	 * @return array<int, string[]>
	 */
	public static function text_paths(): array {
		return array_map( static fn( string $k ): array => [ $k ], self::TEXT_FIELDS );
	}

	/**
	 * 每個要改的既有欄位都要有 expected（新列欄位除外）。
	 *
	 * @param array<string, mixed> $changes  changes。
	 * @param array<string, mixed> $expected expected。
	 * @param callable             $is_new   function( string $name ): bool，新列欄位。
	 * @return true|\WP_Error
	 */
	public static function require_expected( array $changes, array $expected, callable $is_new ) {
		$missing = [];
		foreach ( array_keys( $changes ) as $name ) {
			if ( ! array_key_exists( $name, $expected ) && ! $is_new( (string) $name ) ) {
				$missing[] = (string) $name;
			}
		}
		return [] === $missing ? true : new \WP_Error( 'ys_mcp_invalid_input', 'expected 少了這些欄位的現值（從讀取工具回傳的 value 抄過來）：' . implode( '、', array_slice( $missing, 0, 10 ) ) . '。' );
	}
}
