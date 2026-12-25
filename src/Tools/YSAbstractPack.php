<?php
/**
 * 工具包基底：一個工具包＝dependency()＋abilities()
 *
 * P3 加新包（Elementor、GreenShift、WooCommerce、Rank Math、YS MENU、YS CART、YS 元件）時：
 * 1. 在 src/Tools/{Pack}/ 建一個繼承這個類別的類別；
 * 2. 在 YSPackRegistry::DEFAULT_PACKS 加上類別名（或用 filter ys_mcp_packs）；
 * 3. guides/ 放該包的指引 md，並在 guides() 列出。
 *
 * ability 名稱自動組成 ys-mcp/<slug>-<action>（core 包不加前綴：ys-mcp/posts-list），類別 ys-mcp-<slug>。
 *
 * @package YangSheep\MCP\Tools
 */

namespace YangSheep\MCP\Tools;

defined( 'ABSPATH' ) || exit;

abstract class YSAbstractPack {

	/** 工具包代稱（小寫英數與 -），例：core、greenshift。 */
	abstract public function slug(): string;

	/** 後台顯示名稱。 */
	abstract public function label(): string;

	/** 依賴的外掛是否已啟用（core 永遠 true）。 */
	abstract public function dependency(): bool;

	/**
	 * 這個包的工具。鍵是 action（小寫英數與 -），值：
	 * - label、description：必填
	 * - risk：read／write／destructive（必填）
	 * - capability：列在 tools/list 前的一般能力（例：edit_posts）
	 * - input_schema：JSON Schema（type=object）
	 * - execute：callable( array $input )：回傳陣列或 WP_Error
	 * - permission：callable( array $input )：逐物件的能力檢查，回 true 或 WP_Error
	 * - validate：callable( array $input )：核准前驗證（選填），回 true 或 WP_Error。核心在開核准單之前與每次執行前
	 *   呼叫（唯讀防護下），不通過就回工具錯誤、不開單。execute 自己仍要再驗一次（核准到執行之間資料可能變了）。
	 * - preview：callable( array $input )：核准單的人看得懂的預覽（選填），回 YSApprovalPreview 的格式、WP_Error 或 null。
	 *   只准用唯讀查詢；失敗也照樣開單。
	 * - idempotent：bool（選填）
	 * - always_approval：bool（選填，true＝永遠要核准）
	 * - default_approval：bool（選填，1.1.0；true＝剛授權時預設要核准，管理員可以改成自動）
	 * - customer_facing：bool（選填，true＝輸入會寄給顧客或讓顧客看到；輸入裡有遮蔽值就拒絕、不開單）
	 * - changes_options：bool（選填，1.4.7；true＝這個工具直接改網站設定，執行期間改到任何 option 都清整站的頁面快取；
	 *   沒寫＝只有每一頁都會用到的設定才算，別的外掛順帶寫的 option 不算。YSAbilityPolicy::option_scope()）
	 * - reversible：bool（選填，1.5.0；true＝改前的值都寫在核准單上、再改回去就好的工具，例如改設定。沒有 UpdraftPlus 時，
	 *   核准單不寫「建議核准前先備份資料庫。」；有 UpdraftPlus 的照樣先備份）
	 * - approval_when：callable( array $input ): bool（選填，這一次是不是一定要核准）
	 * - risk_when：callable( array $input ): string|null（選填，依輸入把風險升級）；risk_reason：升級時核准單上寫的原因（1.6.0，
	 *   一句給網站管理員看的白話，不寫程式裡的名稱）
	 * - preview_when：callable( array $input ): bool（選填，1.6.0；這次呼叫是不是只預覽、什麼都不寫，例 dry_run：不用核准）
	 * - category：string（選填，這個包 categories() 裡的子類別；沒寫＝包的預設類別）
	 * - policy：callable( array $input )（選填，動態政策）：回 ['risk' => read|write|destructive, 'mode' => auto|approval]
	 *   或 WP_Error（拒絕）。核心在權限與驗證之後、核准之前呼叫，用算出來的風險與模式取代授權存的模式（例：REST 通道依路由授權）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	abstract public function abilities(): array;

	/** 說明（選填）。 */
	public function description(): string {
		return '';
	}

	/**
	 * 這個包提供的指引（guides/ 下的檔名，不含 .md）。
	 *
	 * @return string[]
	 */
	public function guides(): array {
		return [];
	}

	/**
	 * 指引的標題與說明（選填）：slug => [標題, 說明]。沒寫的用包名。
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function guide_meta(): array {
		return [];
	}

	/**
	 * 動態指引（選填）：回 Markdown，接在 guides/<slug>.md 後面（沒有檔案也可以）；不是動態的回 null。
	 *
	 * @param string $slug 指引代稱。
	 */
	public function dynamic_guide( string $slug ): ?string {
		unset( $slug );
		return null;
	}

	/**
	 * 額外的子類別（後台授權頁分組用）：slug => 名稱。slug 必須以 category() 加「-」開頭。
	 *
	 * @return array<string, string>
	 */
	public function categories(): array {
		return [];
	}

	/** ability 類別代稱。 */
	public function category(): string {
		return 'ys-mcp-' . $this->slug();
	}

	/**
	 * 完整的 ability 名稱。
	 *
	 * @param string $action action。
	 */
	public function ability_name( string $action ): string {
		$prefix = 'core' === $this->slug() ? '' : $this->slug() . '-';
		return YSAbilityPolicy::OWN_NAMESPACE . $prefix . $action;
	}
}
