<?php
/**
 * 欄位層：欄位提供者介面（1.4.0）。
 *
 * 一個提供者負責一種欄位來源：已註冊的 meta、模組在 ys_mcp_register 宣告的 fields、ACF、JetEngine meta box……
 * YSFieldRegistry 依序問每個提供者，合併成一份給 AI 看的欄位清單，讀寫時再把值分給認領的提供者。
 *
 * 物件種類（$object_type）與子類型（$subtype）：
 * - post：子類型＝文章類型（product、post、page、自訂文章類型）；$object_id＝文章 ID（新建時為 0）。
 * - term：子類型＝分類法；$object_id＝term ID。
 * - user：子類型＝''；$object_id＝使用者 ID。
 * - option：子類型＝選項頁代稱（ACF options page 的 post_id、JetEngine 選項頁 slug）；$object_id＝0。
 *
 * 欄位定義（fields() 回傳的每一筆）鍵：
 * name（同一物件內唯一；跨提供者撞名時由登錄加前綴）、provider、label、type、required、options、schema（值的 JSON schema）、
 * writable、readonly_reason、pii、secret、storage（{ kind, key }，給人看）、description。
 * type 用：text、textarea、wysiwyg、number、boolean、select、multiselect、checkbox、radio、date、datetime、time、color、url、email、
 * image、gallery、file、post、posts、term、terms、user、users、repeater、group、flexible、json。
 *
 * 權限：呼叫端先檢查物件權限（edit_post／edit_term／edit_user／選項頁能力），提供者只判斷欄位本身能不能讀寫
 * （例：ACF 欄位群組的位置規則要對得上這個物件）。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Fields;

defined( 'ABSPATH' ) || exit;

interface YSFieldProvider {

	/** 提供者代稱：meta、module:<代稱>、acf、jetengine、site（管理員在後台開放的）。 */
	public function id(): string;

	/** 這個提供者有沒有這種物件的欄位（外掛沒裝、沒有群組就回 false）。 */
	public function supports( string $object_type, string $subtype ): bool;

	/**
	 * 欄位定義清單。
	 *
	 * @param int|string $object_id 物件 ID；0＝新建或不指定（位置規則只看子類型）。
	 * @return array<int, array<string, mixed>>
	 */
	public function fields( string $object_type, string $subtype, $object_id = 0 ): array;

	/**
	 * 讀值（給 AI 看的格式；秘密一律遮蔽，個資照 $opts['include_pii']）。
	 * 例外：$opts['raw_secrets']＝true 時秘密不遮（只有 YSFieldRegistry::hash() 這樣讀，拿去算 HMAC，值不回給 AI）；
	 * 不認得這個選項照常遮蔽也可以，只是改秘密的值時 hash 不一定會變。
	 *
	 * @param int|string           $object_id
	 * @param array<int, string>   $names 要讀的欄位名稱；空陣列＝全部。
	 * @param array<string, mixed> $opts
	 * @return array<string, mixed> 名稱 => 值
	 */
	public function read( string $object_type, string $subtype, $object_id, array $names, array $opts ): array;

	/**
	 * 驗證並轉成儲存格式，不寫入。
	 *
	 * @param int|string           $object_id 0＝新建（還沒有 ID）。
	 * @param array<string, mixed> $values 名稱 => AI 給的值（只含這個提供者認領的名稱）。
	 * @param array<string, mixed> $ctx 呼叫端資訊（例：existing 目前的值、dry_run）。
	 * @return array{prepared: array<string, mixed>, errors: array<int, array<string, mixed>>, warnings: array<int, string>}
	 */
	public function prepare( string $object_type, string $subtype, $object_id, array $values, array $ctx ): array;

	/**
	 * 寫入 prepare() 的結果。
	 *
	 * @param int|string           $object_id
	 * @param array<string, mixed> $prepared
	 * @return true|\WP_Error
	 */
	public function write( string $object_type, string $subtype, $object_id, array $prepared );
}
