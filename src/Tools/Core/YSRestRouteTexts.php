<?php
/**
 * REST 路由封鎖原因與提醒的譯文（1.8.0）
 *
 * 原文在 YSRestRoutes 的常數（用原文當鍵）；常數改字時這裡要一起改，tests/selftest-180-i18n.php 會檢查有沒有漏。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\I18n\YSI18n;

defined( 'ABSPATH' ) || exit;

final class YSRestRouteTexts {

	/** @var array<string, array<string, string>> 語言 => 對照表（後台的路由表一次要查上千格）。 */
	private static array $cache = [];

	/**
	 * 照目前的語言；不在表上的原樣回。
	 *
	 * @param string $text YSRestRoutes 常數裡的原文。
	 */
	public static function of( string $text ): string {
		$lang = YSI18n::current();
		if ( ! isset( self::$cache[ $lang ] ) ) {
			self::$cache[ $lang ] = self::all();
		}
		return self::$cache[ $lang ][ $text ] ?? $text;
	}

	/**
	 * 原文 => 目前語言的字。
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		return [
			'YS MCP 自己的端點（代理、授權、核准）。' => __( 'YS MCP 自己的端點（代理、授權、核准）。', 'ys-mcp' ),
			'WordPress Abilities API：會繞過代理的工具授權。' => __( 'WordPress Abilities API：會繞過代理的工具授權。', 'ys-mcp' ),
			'其他 MCP 伺服器的端點。' => __( '其他 MCP 伺服器的端點。', 'ys-mcp' ),
			'批次請求：一次做很多事、稽核只記一筆。' => __( '批次請求：一次做很多事、稽核只記一筆。', 'ys-mcp' ),
			'嵌入內容代理，沒有代理用途。' => __( '嵌入內容代理，沒有代理用途。', 'ys-mcp' ),
			'全站設定（含管理員信箱、註冊、預設角色），請用 site-* 工具。' => __( '全站設定（含管理員信箱、註冊、預設角色），請用 site-* 工具。', 'ys-mcp' ),
			'登入權杖。' => __( '登入權杖。', 'ys-mcp' ),
			'編輯器的網址預覽：會讓伺服器去抓任意網址（等於代抓跳板），連 GET 都不開。' => __( '編輯器的網址預覽：會讓伺服器去抓任意網址（等於代抓跳板），連 GET 都不開。', 'ys-mcp' ),
			'YS CART 3.0.2.1 的 API 金鑰管理（建立、輪替會回 secret）：連讀都不經 REST 通道，請用 yscart-api-keys-list（只回中繼資料）。' => __( 'YS CART 3.0.2.1 的 API 金鑰管理（建立、輪替會回 secret）：連讀都不經 REST 通道，請用 yscart-api-keys-list（只回中繼資料）。', 'ys-mcp' ),
			'YS CART 3.0.2.1 的站台鎖（重新鎖定、確認複製站）：只能由網站管理員在後台操作。' => __( 'YS CART 3.0.2.1 的站台鎖（重新鎖定、確認複製站）：只能由網站管理員在後台操作。', 'ys-mcp' ),
			'YS CART 後台再驗證身分（送管理員密碼、換 5 分鐘敏感操作窗）：只能由管理員本人在後台操作。' => __( 'YS CART 後台再驗證身分（送管理員密碼、換 5 分鐘敏感操作窗）：只能由管理員本人在後台操作。', 'ys-mcp' ),
			'YS CART 匯出入（整批匯出顧客、訂單個資與下載檔）：請到後台操作。' => __( 'YS CART 匯出入（整批匯出顧客、訂單個資與下載檔）：請到後台操作。', 'ys-mcp' ),
			'YS CART 背景匯出工作（下載檔含顧客個資）：請到後台操作。' => __( 'YS CART 背景匯出工作（下載檔含顧客個資）：請到後台操作。', 'ys-mcp' ),
			'YS CART 會員匯出（整批會員個資）：請到後台操作。' => __( 'YS CART 會員匯出（整批會員個資）：請到後台操作。', 'ys-mcp' ),
			'YS CART 訂單匯出（整批訂單與收件人個資）：請到後台操作。' => __( 'YS CART 訂單匯出（整批訂單與收件人個資）：請到後台操作。', 'ys-mcp' ),
			'YS CART 訂閱匯出（整批訂閱與顧客個資）：請到後台操作。' => __( 'YS CART 訂閱匯出（整批訂閱與顧客個資）：請到後台操作。', 'ys-mcp' ),
			'YS CART 多溫層精靈的支援匯出（站台設定與環境資料）：請到後台操作。' => __( 'YS CART 多溫層精靈的支援匯出（站台設定與環境資料）：請到後台操作。', 'ys-mcp' ),
			'YS CART 主機資訊（PHP、資料庫、路徑等環境細節）：不經 REST 通道給 AI。' => __( 'YS CART 主機資訊（PHP、資料庫、路徑等環境細節）：不經 REST 通道給 AI。', 'ys-mcp' ),
			'YS CART Webhook 外送紀錄（含送出的訂單內容）與重送：請到後台操作。' => __( 'YS CART Webhook 外送紀錄（含送出的訂單內容）與重送：請到後台操作。', 'ys-mcp' ),
			'YS CART 後台選單權限設定與列舉：只能由網站管理員在後台操作。' => __( 'YS CART 後台選單權限設定與列舉：只能由網站管理員在後台操作。', 'ys-mcp' ),
			'YS CART 報表 CSV 匯出（整批下載檔）：不經 REST 通道給 AI；報表資料請用 yscart-reports-get（顧客個資預設遮蔽），匯出檔請到後台下載。' => __( 'YS CART 報表 CSV 匯出（整批下載檔）：不經 REST 通道給 AI；報表資料請用 yscart-reports-get（顧客個資預設遮蔽），匯出檔請到後台下載。', 'ys-mcp' ),
			'YS CART 顧客的已存卡片（綁卡資料）：不經 REST 通道給 AI，請到後台操作。' => __( 'YS CART 顧客的已存卡片（綁卡資料）：不經 REST 通道給 AI，請到後台操作。', 'ys-mcp' ),
			'YS CART 訂閱的扣款卡片（換卡、讀卡片資料）：不經 REST 通道給 AI，請到後台操作。' => __( 'YS CART 訂閱的扣款卡片（換卡、讀卡片資料）：不經 REST 通道給 AI，請到後台操作。', 'ys-mcp' ),
			'其他 MCP 伺服器的端點或 MCP 代理（路徑有一段是 mcp 或 mcp- 開頭）：一條路由就能執行任一能力，經 REST 通道呼叫會繞過逐工具的授權與核准。' => __( '其他 MCP 伺服器的端點或 MCP 代理（路徑有一段是 mcp 或 mcp- 開頭）：一條路由就能執行任一能力，經 REST 通道呼叫會繞過逐工具的授權與核准。', 'ys-mcp' ),
			'YS CART（含 headless、ERP、POS 與掛在核心 namespace 下的 add-on）' => __( 'YS CART（含 headless、ERP、POS 與掛在核心 namespace 下的 add-on）', 'ys-mcp' ),
			'YS CART SHOPLINE 金流' => __( 'YS CART SHOPLINE 金流', 'ys-mcp' ),
			'YS CART 有聲書 add-on' => __( 'YS CART 有聲書 add-on', 'ys-mcp' ),
			'應用程式密碼。' => __( '應用程式密碼。', 'ys-mcp' ),
			'自動儲存（編輯器內部用）。' => __( '自動儲存（編輯器內部用）。', 'ys-mcp' ),
			'設定值端點（例 /wc-admin/options 能讀寫任意 wp_options），請用 option-* 或各工具包的設定工具（有保護清單與核准）。' => __( '設定值端點（例 /wc-admin/options 能讀寫任意 wp_options），請用 option-* 或各工具包的設定工具（有保護清單與核准）。', 'ys-mcp' ),
			'設定端點（全站或外掛設定），請用 option-*、module-option-patch 或各工具包的設定工具（有保護清單與核准）。' => __( '設定端點（全站或外掛設定），請用 option-*、module-option-patch 或各工具包的設定工具（有保護清單與核准）。', 'ys-mcp' ),
			'安裝、啟用外掛等於執行任意程式，請用 plugin-* 工具（要核准）。' => __( '安裝、啟用外掛等於執行任意程式，請用 plugin-* 工具（要核准）。', 'ys-mcp' ),
			'安裝、切換主題等於執行任意程式，請用 theme-* 工具（要核准）。' => __( '安裝、切換主題等於執行任意程式，請用 theme-* 工具（要核准）。', 'ys-mcp' ),
			'建立帳號、改角色、改資料、刪帳號都不能走 REST，請用 user-* 工具（要核准）。' => __( '建立帳號、改角色、改資料、刪帳號都不能走 REST，請用 user-* 工具（要核准）。', 'ys-mcp' ),
			'字型集合只讀。' => __( '字型集合只讀。', 'ys-mcp' ),
			'小工具的新增、修改、移動、刪除不經 REST 通道：讀用 widgets-list，改用 widgets-changeset-draft 建草稿（區塊內容跑完整的區塊檢查），再用 blocksy-changeset-publish 發布（依授權設定，預設自動；發布前存快照，可用 blocksy-restore 還原；沒有 Blocksy 的站請人打開草稿的預覽網址按發布）。' => __( '小工具的新增、修改、移動、刪除不經 REST 通道：讀用 widgets-list，改用 widgets-changeset-draft 建草稿（區塊內容跑完整的區塊檢查），再用 blocksy-changeset-publish 發布（依授權設定，預設自動；發布前存快照，可用 blocksy-restore 還原；沒有 Blocksy 的站請人打開草稿的預覽網址按發布）。', 'ys-mcp' ),
			'小工具區的寫入（擺放、順序）不經 REST 通道：讀用 widgets-list，改用 widgets-changeset-draft 建草稿（move、delete），再用 blocksy-changeset-publish 發布（依授權設定，預設自動；發布前存快照，可用 blocksy-restore 還原；沒有 Blocksy 的站請人打開草稿的預覽網址按發布）。' => __( '小工具區的寫入（擺放、順序）不經 REST 通道：讀用 widgets-list，改用 widgets-changeset-draft 建草稿（move、delete），再用 blocksy-changeset-publish 發布（依授權設定，預設自動；發布前存快照，可用 blocksy-restore 還原；沒有 Blocksy 的站請人打開草稿的預覽網址按發布）。', 'ys-mcp' ),
			'WooCommerce Admin 的寫入端點（options、onboarding、外掛安裝、行銷、通知）會改設定或裝外掛，只准讀；訂單、商品請用 woocommerce 工具包。' => __( 'WooCommerce Admin 的寫入端點（options、onboarding、外掛安裝、行銷、通知）會改設定或裝外掛，只准讀；訂單、商品請用 woocommerce 工具包。', 'ys-mcp' ),
			'安裝軟體' => __( '安裝軟體', 'ys-mcp' ),
			'移除軟體' => __( '移除軟體', 'ys-mcp' ),
			'啟用軟體' => __( '啟用軟體', 'ys-mcp' ),
			'停用軟體' => __( '停用軟體', 'ys-mcp' ),
			'套用網站藍圖（會安裝外掛、主題）' => __( '套用網站藍圖（會安裝外掛、主題）', 'ys-mcp' ),
			'金流退款' => __( '金流退款', 'ys-mcp' ),
			'金流請款' => __( '金流請款', 'ys-mcp' ),
			'金流扣款' => __( '金流扣款', 'ys-mcp' ),
			'金流撥款' => __( '金流撥款', 'ys-mcp' ),
			'作廢（發票、交易）' => __( '作廢（發票、交易）', 'ys-mcp' ),
			'電子發票' => YSAdminUi::pick( __( '電子發票|路由', 'ys-mcp' ) ),
			'購物金、信用卡' => YSAdminUi::pick( __( '購物金、信用卡|路由', 'ys-mcp' ) ),
			'訂閱與續訂' => __( '訂閱與續訂', 'ys-mcp' ),
			'物流託運單' => __( '物流託運單', 'ys-mcp' ),
			'分潤佣金' => __( '分潤佣金', 'ys-mcp' ),
			'點數' => YSAdminUi::pick( __( '點數|路由', 'ys-mcp' ) ),
			'金流設定或付款' => __( '金流設定或付款', 'ys-mcp' ),
			'結帳（會建立訂單、扣款）' => __( '結帳（會建立訂單、扣款）', 'ys-mcp' ),
			'密碼' => YSAdminUi::pick( __( '密碼|路由', 'ys-mcp' ) ),
			'權杖' => YSAdminUi::pick( __( '權杖|路由', 'ys-mcp' ) ),
			'秘密' => YSAdminUi::pick( __( '秘密|路由', 'ys-mcp' ) ),
			'API 金鑰' => YSAdminUi::pick( __( 'API 金鑰|路由', 'ys-mcp' ) ),
			'憑證' => YSAdminUi::pick( __( '憑證|路由', 'ys-mcp' ) ),
			'設定值（option）' => __( '設定值（option）', 'ys-mcp' ),
			'會讀到所有使用者的資料（含 email）。' => __( '會讀到所有使用者的資料（含 email）。', 'ys-mcp' ),
			'會讀到已安裝的外掛清單。' => __( '會讀到已安裝的外掛清單。', 'ys-mcp' ),
			'會讀到已安裝的主題清單。' => __( '會讀到已安裝的主題清單。', 'ys-mcp' ),
			'WooCommerce 訂單、顧客資料。' => __( 'WooCommerce 訂單、顧客資料。', 'ys-mcp' ),
			'YS CART 訂單、顧客、會員資料。' => __( 'YS CART 訂單、顧客、會員資料。', 'ys-mcp' ),
			'YS CART 前台 API（購物車、會員、訂單）。' => __( 'YS CART 前台 API（購物車、會員、訂單）。', 'ys-mcp' ),
			'YS CART ERP 對接（訂單、庫存）。' => __( 'YS CART ERP 對接（訂單、庫存）。', 'ys-mcp' ),
			'YS CART POS（門市銷售、會員）。' => __( 'YS CART POS（門市銷售、會員）。', 'ys-mcp' ),
			'WooCommerce 匯入（顧客、訂單）。' => __( 'WooCommerce 匯入（顧客、訂單）。', 'ys-mcp' ),
		];
	}
}
