<?php
/**
 * 設定核准單上的區塊、欄位、選項名稱，換成目前畫面的語言（1.8.0）
 *
 * 只翻 YS MCP 自己取的名稱（YSCartSettingsMap 的常數、YSCartRuleForm 等自己畫的表單）；從 YS CART 後台頁面讀來的照原樣。
 * 記下來的欄位說明（YSCartFormMemo）一律是中文原文，畫核准單時才換。那邊加一句或改一句，這裡也要跟著改；漏掉的會照中文原文顯示。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Admin\YSAdminUi;

defined( 'ABSPATH' ) || exit;

final class YSCartSettingsTexts {

	/** 欄位名稱與說明是 YS MCP 自己寫的區塊 => 哪些欄位（regex）。 */
	private const OURS = [
		'restriction_rules' => '/./',
		'ai_settings'       => '/./',
		'chat_widgets'      => '/^apps\[/',
	];

	/** @var array<string, array<string, string>> 語系 => 對照表。 */
	private static array $all = [];

	/**
	 * 一個名稱換成目前畫面的語言；不在清單上的照原樣。
	 *
	 * @param string $text 原文。
	 */
	public static function of( string $text ): string {
		return self::all()[ $text ] ?? $text;
	}

	/**
	 * 區塊的名稱。
	 *
	 * @param string $label YSCartSettingsLocator 給的名稱；商店設定的分頁名稱是 YS CART 的，照原樣。
	 */
	public static function section( string $label ): string {
		$head = '商店設定：';
		return 0 === strpos( $label, $head ) ? sprintf( /* translators: %s: 分頁名稱 */ __( '商店設定：%s', 'ys-mcp' ), self::of( substr( $label, strlen( $head ) ) ) ) : self::of( $label );
	}

	/**
	 * 一個欄位：名稱、選項、說明換成目前畫面的語言。
	 *
	 * @param string               $key  區塊代碼。
	 * @param string               $name 欄位名。
	 * @param array<string, mixed> $m    YSCartFormMemo 的一筆。
	 * @return array<string, mixed>
	 */
	public static function field( string $key, string $name, array $m ): array {
		$ours       = isset( self::OURS[ $key ] ) && 1 === preg_match( self::OURS[ $key ], $name );
		$rule       = (array) YSCartSettingsMap::rule( $key );
		$m['label'] = self::label( (string) $m['label'], $ours || isset( $rule['titles'][ $name ] ) );
		if ( $ours ) {
			$m['names'] = array_map( static fn( $text ): string => self::option( (string) $text ), (array) ( $m['names'] ?? [] ) );
			if ( isset( $m['hint'] ) ) {
				$m['hint'] = self::hint( (string) $m['hint'] );
			}
		}
		return $m;
	}

	/**
	 * 欄位名稱。同名的欄位，YSCartSettingsFields::label_all() 會在後面加（方式、那一列的名稱、第幾筆），要拆開來換。
	 *
	 * @param string $label 名稱。
	 * @param bool   $ours  是不是 YS MCP 取的名稱。
	 */
	private static function label( string $label, bool $ours ): string {
		if ( $ours && isset( self::all()[ $label ] ) ) {
			return self::all()[ $label ];
		}
		if ( $ours && 1 === preg_match( '/^啟用 ([^（）]+)$/u', $label, $hit ) ) {
			return sprintf( /* translators: %s: AI 服務商 */ __( '啟用 %s', 'ys-mcp' ), $hit[1] );
		}
		if ( 1 !== preg_match( '/^(.+)（((?:[^（）]|（[^（）]*）)*)）$/u', $label, $hit ) ) {
			return $label;
		}
		$head = self::label( $hit[1], $ours );
		$tail = $ours ? self::of( $hit[2] ) : $hit[2];
		if ( 1 === preg_match( '/^第 (\d+) (筆|條)$/u', $hit[2], $no ) ) {
			$tail = sprintf( '筆' === $no[2] ? /* translators: %d: 第幾筆 */ __( '第 %d 筆', 'ys-mcp' ) : /* translators: %d: 第幾條規則 */ __( '第 %d 條', 'ys-mcp' ), (int) $no[1] );
		}
		return $head === $hit[1] && $tail === $hit[2] ? $label : sprintf( /* translators: 1: 名稱 2: 補充 */ __( '%1$s（%2$s）', 'ys-mcp' ), $head, $tail );
	}

	/**
	 * 選項的名稱。
	 *
	 * @param string $text 名稱。
	 */
	private static function option( string $text ): string {
		if ( 1 !== preg_match( '/^(.+)（(清單上沒有|現在沒有這個方式)）$/u', $text, $hit ) ) {
			return self::of( $text );
		}
		return sprintf( '清單上沒有' === $hit[2] ? /* translators: %s: 選項代號 */ __( '%s（清單上沒有）', 'ys-mcp' ) : /* translators: %s: 付款或運送方式代號 */ __( '%s（現在沒有這個方式）', 'ys-mcp' ), $hit[1] );
	}

	/**
	 * 欄位旁邊的說明。限制規則「條件值」的說明中間有這個網站的溫層清單。
	 *
	 * @param string $text 說明。
	 */
	private static function hint( string $text ): string {
		if ( 1 !== preg_match( '/；指定溫層：(.*)。條件是訂單金額、重量、尺寸時留空。$/u', $text, $hit ) ) {
			return self::of( $text );
		}
		return sprintf( /* translators: %s: 溫層清單 */ __( '好幾個用逗號分開。指定商品：商品 ID（yscart-products-list 查）；指定分類：分類 ID（yscart-categories-list 查）；指定國家：兩碼國碼，例如 TW、JP；指定溫層：%s。條件是訂單金額、重量、尺寸時留空。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), explode( '、', $hit[1] ) ) );
	}

	/**
	 * 原文 => 譯文（每個語系只排一次）。
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		return self::$all[ determine_locale() ] ??= [
			/* 區塊（YSCartSettingsMap::SECTIONS） */
			'折扣設定' => __( '折扣設定', 'ys-mcp' ),
			'購物金設定' => __( '購物金設定', 'ys-mcp' ),
			'購物金規則（消費回饋多少、結帳能折抵多少）' => __( '購物金規則（消費回饋多少、結帳能折抵多少）', 'ys-mcp' ),
			'會員等級：總開關與到期提醒' => __( '會員等級：總開關與到期提醒', 'ys-mcp' ),
			'組合購：總開關' => __( '組合購：總開關', 'ys-mcp' ),
			'頁面對應（商店、購物車、結帳、會員中心各用哪一頁）' => __( '頁面對應（商店、購物車、結帳、會員中心各用哪一頁）', 'ys-mcp' ),
			'限制規則：什麼情況下，不能用或只能用哪些付款、運送方式' => __( '限制規則：什麼情況下，不能用或只能用哪些付款、運送方式', 'ys-mcp' ),
			'列印設定' => __( '列印設定', 'ys-mcp' ),
			'通知信內容' => __( '通知信內容', 'ys-mcp' ),
			'社群登入：總開關' => __( '社群登入：總開關', 'ys-mcp' ),
			'社群登入：各家設定' => __( '社群登入：各家設定', 'ys-mcp' ),
			'Webhook（訂單事件送到外部系統）' => __( 'Webhook（訂單事件送到外部系統）', 'ys-mcp' ),
			'AI 設置：用哪一家的 AI、模型、每月上限' => __( 'AI 設置：用哪一家的 AI、模型、每月上限', 'ys-mcp' ),
			'前台配色（背景、文字、價格、優惠券）' => __( '前台配色（背景、文字、價格、優惠券）', 'ys-mcp' ),
			'後台選單的顏色與字級' => __( '後台選單的顏色與字級', 'ys-mcp' ),
			'白牌設置（後台 Logo、頁尾文字）' => __( '白牌設置（後台 Logo、頁尾文字）', 'ys-mcp' ),
			'進階介面（後台選單模式、控制台小工具）' => __( '進階介面（後台選單模式、控制台小工具）', 'ys-mcp' ),
			'金流設置：結帳頁有哪些付款方式、順序' => __( '金流設置：結帳頁有哪些付款方式、順序', 'ys-mcp' ),
			'物流設置：運送方式、順序、名稱、運費、免運門檻' => __( '物流設置：運送方式、順序、名稱、運費、免運門檻', 'ys-mcp' ),
			'物流設置：哪些運送方式可以貨到付款' => __( '物流設置：哪些運送方式可以貨到付款', 'ys-mcp' ),
			'物流設置：門市自取' => __( '物流設置：門市自取', 'ys-mcp' ),
			'PayUni 統一金流' => __( 'PayUni 統一金流', 'ys-mcp' ),
			'綠界 ECPay 金流、物流' => __( '綠界 ECPay 金流、物流', 'ys-mcp' ),
			'藍新 NewebPay 金流、物流' => __( '藍新 NewebPay 金流、物流', 'ys-mcp' ),
			'街口支付' => __( '街口支付', 'ys-mcp' ),
			'LINE Pay 直連' => __( 'LINE Pay 直連', 'ys-mcp' ),
			'TapPay：測試或正式環境' => __( 'TapPay：測試或正式環境', 'ys-mcp' ),
			'TapPay：付款選項與防盜刷' => __( 'TapPay：付款選項與防盜刷', 'ys-mcp' ),
			'TapPay：測試環境的金鑰（只看填了沒有）' => __( 'TapPay：測試環境的金鑰（只看填了沒有）', 'ys-mcp' ),
			'TapPay：正式環境的金鑰（只看填了沒有）' => __( 'TapPay：正式環境的金鑰（只看填了沒有）', 'ys-mcp' ),
			'台灣Pay（第一銀行）' => __( '台灣Pay（第一銀行）', 'ys-mcp' ),
			'PayNow 物流' => __( 'PayNow 物流', 'ys-mcp' ),
			'新竹物流' => __( '新竹物流', 'ys-mcp' ),
			'黑貓宅急便直串' => __( '黑貓宅急便直串', 'ys-mcp' ),
			'QuickBuy 倉儲拋單' => __( 'QuickBuy 倉儲拋單', 'ys-mcp' ),
			'QuickBuy：每種運送方式用倉庫的哪一種物流' => __( 'QuickBuy：每種運送方式用倉庫的哪一種物流', 'ys-mcp' ),
			'電子發票設定（由哪一家開、手動或自動、什麼時候開）' => __( '電子發票設定（由哪一家開、手動或自動、什麼時候開）', 'ys-mcp' ),
			'光賀電子發票（Amego）' => __( '光賀電子發票（Amego）', 'ys-mcp' ),
			'電子發票：捐贈碼' => __( '電子發票：捐贈碼', 'ys-mcp' ),
			'速買配電子發票（SmilePay）' => __( '速買配電子發票（SmilePay）', 'ys-mcp' ),
			'Giveme 電子發票' => __( 'Giveme 電子發票', 'ys-mcp' ),
			'出貨日設定' => __( '出貨日設定', 'ys-mcp' ),
			'預購文字' => __( '預購文字', 'ys-mcp' ),
			'分潤設定' => __( '分潤設定', 'ys-mcp' ),
			'分潤主等級' => __( '分潤主等級', 'ys-mcp' ),
			'進階搜尋' => __( '進階搜尋', 'ys-mcp' ),
			'聊天按鈕：聯絡方式、外觀、顯示在哪些頁面' => __( '聊天按鈕：聯絡方式、外觀、顯示在哪些頁面', 'ys-mcp' ),
			'內容權限：閱讀追蹤' => __( '內容權限：閱讀追蹤', 'ys-mcp' ),
			'多溫層：啟用溫層規則' => __( '多溫層：啟用溫層規則', 'ys-mcp' ),
			'多溫層：前台卡片標籤' => __( '多溫層：前台卡片標籤', 'ys-mcp' ),
			'多溫層：每個溫層的 Webhook' => __( '多溫層：每個溫層的 Webhook', 'ys-mcp' ),
			'多溫層：每個溫層的名稱、付款與運送方式' => __( '多溫層：每個溫層的名稱、付款與運送方式', 'ys-mcp' ),
			'自選口味：規格與口味清單' => __( '自選口味：規格與口味清單', 'ys-mcp' ),
			'自選口味：顧客選口味的方式' => __( '自選口味：顧客選口味的方式', 'ys-mcp' ),
			'自選口味：每個商品用哪些口味' => __( '自選口味：每個商品用哪些口味', 'ys-mcp' ),
			'每日訂單總表：欄位名稱、順序、克數' => __( '每日訂單總表：欄位名稱、順序、克數', 'ys-mcp' ),
			'電子書浮水印：文字' => __( '電子書浮水印：文字', 'ys-mcp' ),
			'有聲書：每個系列的播放器樣式' => __( '有聲書：每個系列的播放器樣式', 'ys-mcp' ),
			'註冊系統設定' => __( '註冊系統設定', 'ys-mcp' ),
			'美安' => __( '美安', 'ys-mcp' ),
			/* 後台沒有寫標題的欄位（YSCartSettingsMap 的 titles） */
			'無條件折抵的上限類型' => __( '無條件折抵的上限類型', 'ys-mcp' ),
			'階梯折抵：訂單達到多少' => __( '階梯折抵：訂單達到多少', 'ys-mcp' ),
			'階梯折抵：最多折抵多少' => __( '階梯折抵：最多折抵多少', 'ys-mcp' ),
			'階梯折抵：上限類型' => __( '階梯折抵：上限類型', 'ys-mcp' ),
			'要送出的事件' => __( '要送出的事件', 'ys-mcp' ),
			'結帳頁的付款方式' => __( '結帳頁的付款方式', 'ys-mcp' ),
			'付款方式的順序' => __( '付款方式的順序', 'ys-mcp' ),
			'結帳頁的運送方式' => __( '結帳頁的運送方式', 'ys-mcp' ),
			'運送方式的順序' => __( '運送方式的順序', 'ys-mcp' ),
			'可以貨到付款的運送方式' => __( '可以貨到付款的運送方式', 'ys-mcp' ),
			'金流：商店代號' => __( '金流：商店代號', 'ys-mcp' ),
			'金流：Hash Key' => __( '金流：Hash Key', 'ys-mcp' ),
			'金流：Hash IV' => __( '金流：Hash IV', 'ys-mcp' ),
			'B2C 超商／宅配：商店代號' => __( 'B2C 超商／宅配：商店代號', 'ys-mcp' ),
			'B2C 超商／宅配：Hash Key' => __( 'B2C 超商／宅配：Hash Key', 'ys-mcp' ),
			'B2C 超商／宅配：Hash IV' => __( 'B2C 超商／宅配：Hash IV', 'ys-mcp' ),
			'B2C 超商／宅配：清除此組憑證' => __( 'B2C 超商／宅配：清除此組憑證', 'ys-mcp' ),
			'C2C 店到店：商店代號' => __( 'C2C 店到店：商店代號', 'ys-mcp' ),
			'C2C 店到店：Hash Key' => __( 'C2C 店到店：Hash Key', 'ys-mcp' ),
			'C2C 店到店：Hash IV' => __( 'C2C 店到店：Hash IV', 'ys-mcp' ),
			'C2C 店到店：清除此組憑證' => __( 'C2C 店到店：清除此組憑證', 'ys-mcp' ),
			'商品：搜尋比對欄位' => __( '商品：搜尋比對欄位', 'ys-mcp' ),
			'商品結果：顯示縮圖' => __( '商品結果：顯示縮圖', 'ys-mcp' ),
			'商品結果：顯示價格' => __( '商品結果：顯示價格', 'ys-mcp' ),
			'商品結果：顯示 SKU' => __( '商品結果：顯示 SKU', 'ys-mcp' ),
			'分類：筆數' => __( '分類：筆數', 'ys-mcp' ),
			'文章／頁面：筆數' => __( '文章／頁面：筆數', 'ys-mcp' ),
			'文章／頁面：顯示縮圖' => __( '文章／頁面：顯示縮圖', 'ys-mcp' ),
			'納入的文章類型' => __( '納入的文章類型', 'ys-mcp' ),
			'指定顯示的頁面' => __( '指定顯示的頁面', 'ys-mcp' ),
			'指定隱藏的頁面' => __( '指定隱藏的頁面', 'ys-mcp' ),
			'可以寄送的國家' => __( '可以寄送的國家', 'ys-mcp' ),
			'生日券範本' => __( '生日券範本', 'ys-mcp' ),
			'生日券發放後可用天數' => __( '生日券發放後可用天數', 'ys-mcp' ),
			'商品圖片的自訂比例（寬／高）' => __( '商品圖片的自訂比例（寬／高）', 'ys-mcp' ),
			'單一商品頁主圖的自訂比例（寬／高）' => __( '單一商品頁主圖的自訂比例（寬／高）', 'ys-mcp' ),
			'商品介紹頁的「加入購物車」按鈕' => __( '商品介紹頁的「加入購物車」按鈕', 'ys-mcp' ),
			'商品介紹頁的「直接購買」按鈕' => __( '商品介紹頁的「直接購買」按鈕', 'ys-mcp' ),
			'商品列表的「加入購物車」按鈕' => __( '商品列表的「加入購物車」按鈕', 'ys-mcp' ),
			'商品列表的「直接購買」按鈕' => __( '商品列表的「直接購買」按鈕', 'ys-mcp' ),
			/* 可以新增、刪除的列（YSCartSettingsMap 的 rows、add） */
			'限制規則' => __( '限制規則', 'ys-mcp' ),
			'自取地點' => __( '自取地點', 'ys-mcp' ),
			'特殊日上限' => __( '特殊日上限', 'ys-mcp' ),
			'自取時段' => __( '自取時段', 'ys-mcp' ),
			'不開放自取的日期' => __( '不開放自取的日期', 'ys-mcp' ),
			'不出貨的日期' => __( '不出貨的日期', 'ys-mcp' ),
			'聯絡方式' => __( '聯絡方式', 'ys-mcp' ),
			'尺寸' => __( '尺寸', 'ys-mcp' ),
			'口味' => __( '口味', 'ys-mcp' ),
			'尺寸組' => __( '尺寸組', 'ys-mcp' ),
			'固定內容' => __( '固定內容', 'ys-mcp' ),
			/* 限制規則（YSCartRuleForm） */
			'啟用' => YSAdminUi::pick( __( '啟用|狀態', 'ys-mcp' ) ),
			'規則名稱' => __( '規則名稱', 'ys-mcp' ),
			'規則類型' => __( '規則類型', 'ys-mcp' ),
			'目標物流或金流' => __( '目標物流或金流', 'ys-mcp' ),
			'條件' => __( '條件', 'ys-mcp' ),
			'比較方式' => __( '比較方式', 'ys-mcp' ),
			'（不用比較）' => __( '（不用比較）', 'ys-mcp' ),
			'比較的數字' => __( '比較的數字', 'ys-mcp' ),
			'條件值' => __( '條件值', 'ys-mcp' ),
			'條件是訂單金額、重量、尺寸時才用。' => __( '條件是訂單金額、重量、尺寸時才用。', 'ys-mcp' ),
			'條件是訂單金額、重量（公斤）、尺寸（公分）時才用。' => __( '條件是訂單金額、重量（公斤）、尺寸（公分）時才用。', 'ys-mcp' ),
			/* AI 設置（YSCartAiForm） */
			'文案模型' => __( '文案模型', 'ys-mcp' ),
			'圖片模型' => __( '圖片模型', 'ys-mcp' ),
			'圖片品質' => __( '圖片品質', 'ys-mcp' ),
			'low（最便宜）' => __( 'low（最便宜）', 'ys-mcp' ),
			'medium（推薦）' => __( 'medium（推薦）', 'ys-mcp' ),
			'high（最好）' => __( 'high（最好）', 'ys-mcp' ),
			'各功能預設服務商與模型' => __( '各功能預設服務商與模型', 'ys-mcp' ),
			'預算控管' => __( '預算控管', 'ys-mcp' ),
			'自動' => __( '自動', 'ys-mcp' ),
			'預設' => __( '預設', 'ys-mcp' ),
			'文案預設服務商' => __( '文案預設服務商', 'ys-mcp' ),
			'文案預設模型' => __( '文案預設模型', 'ys-mcp' ),
			'SEO 描述預設服務商' => __( 'SEO 描述預設服務商', 'ys-mcp' ),
			'SEO 描述預設模型' => __( 'SEO 描述預設模型', 'ys-mcp' ),
			'結構化資料預設服務商' => __( '結構化資料預設服務商', 'ys-mcp' ),
			'結構化資料預設模型' => __( '結構化資料預設模型', 'ys-mcp' ),
			'圖片生成預設服務商' => __( '圖片生成預設服務商', 'ys-mcp' ),
			'圖片生成預設模型' => __( '圖片生成預設模型', 'ys-mcp' ),
			'圖片編輯預設服務商' => __( '圖片編輯預設服務商', 'ys-mcp' ),
			'圖片編輯預設模型' => __( '圖片編輯預設模型', 'ys-mcp' ),
			'選項的 info 是哪一家的模型；要跟上面選的服務商同一家。' => __( '選項的 info 是哪一家的模型；要跟上面選的服務商同一家。', 'ys-mcp' ),
			'月度成本上限（USD）' => __( '月度成本上限（USD）', 'ys-mcp' ),
			'0＝不限。' => __( '0＝不限。', 'ys-mcp' ),
			'超出上限時拒絕請求' => __( '超出上限時拒絕請求', 'ys-mcp' ),
			/* 聊天按鈕（YSCartChatForm） */
			'哪一種' => __( '哪一種', 'ys-mcp' ),
			'ID、號碼或網址' => __( 'ID、號碼或網址', 'ys-mcp' ),
			'每一種怎麼填看選項的 info；存檔後會整理成標準寫法。' => __( '每一種怎麼填看選項的 info；存檔後會整理成標準寫法。', 'ys-mcp' ),
			'自訂名稱' => __( '自訂名稱', 'ys-mcp' ),
			'空白＝用原來的名稱。' => __( '空白＝用原來的名稱。', 'ys-mcp' ),
			'自訂圖示網址' => __( '自訂圖示網址', 'ys-mcp' ),
			'空白＝用內建圖示。' => __( '空白＝用內建圖示。', 'ys-mcp' ),
			/* 下拉選單（YSCartAppForms::pick()） */
			'（沒有選）' => __( '（沒有選）', 'ys-mcp' ),
		];
	}
}
