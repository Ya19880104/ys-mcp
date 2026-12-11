<?php
/**
 * blocksy 工具包（0.2.0-beta.3 唯讀；1.1.0 加上用自訂器草稿改主題設定）
 *
 * 只在 Blocksy 主題（或它的子主題）啟用時註冊。
 * 讀取：
 * - blocksy-settings-get：Blocksy 的 theme_mods（頁首建構器的選單與下拉、調色盤、容器寬度、內容樣式、上下間距），可用 section 或 keys 篩選；附 revision；
 * - blocksy-post-options-get：單篇的 Blocksy 版面設定（post meta blocksy_post_meta_options）；附 revision。
 * 1.1.0 寫入（授權分組「改全站外觀」，預設不授權）：只走 WordPress 核心的自訂器草稿（customize_changeset），見 YSBlocksyWriteTools：
 * - blocksy-changeset-draft（寫入）、blocksy-changeset-get（唯讀）、blocksy-changeset-discard（寫入）；
 * - blocksy-changeset-publish（1.4.0 起是寫入，依授權設定，新授權預設自動；發布前存快照、發布後逐鍵讀回）；
 * - blocksy-restore（破壞性，永遠要核准）；
 * - blocksy-post-options-update（寫入，單篇設定的白名單鍵）。
 * 小工具的草稿工具在 core（widgets-list、widgets-changeset-draft），發布、查看、丟棄、還原共用這裡的工具。
 * Blocksy Pro：只偵測（blocksy-changeset-get 的 pro、guide 的動態段落）；沒有 Pro 專屬工具。
 * 輸出一律經 YSSecretMasker。
 *
 * @package YangSheep\MCP\Tools\Blocksy
 */

namespace YangSheep\MCP\Tools\Blocksy;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSAbstractPack;

defined( 'ABSPATH' ) || exit;

final class YSBlocksyPack extends YSAbstractPack {

	public function slug(): string {
		return 'blocksy';
	}

	public function label(): string {
		return 'Blocksy 主題';
	}

	public function description(): string {
		return 'Blocksy 主題：讀頁首選單與下拉設定、調色盤、容器寬度、內容樣式與單篇的 Blocksy 版面設定；用自訂器草稿改頁首、頁尾、調色盤、字型、容器寬度與各頁型版面（先讀再改、給人預覽、確認後發布、可從快照還原）。';
	}

	/** Blocksy 或它的子主題啟用中。 */
	public function dependency(): bool {
		return 'blocksy' === get_template();
	}

	public function guides(): array {
		return [ 'blocksy' ];
	}

	public function guide_meta(): array {
		return [
			'blocksy' => [ 'Blocksy 主題設定與小工具怎麼讀、怎麼安全地改', '先讀、看懂頁首頁尾建構器的結構、小步修改、給人預覽、確認後發布、從快照還原；頁首、頁尾、調色盤、小工具的範例。' ],
		];
	}

	/**
	 * 子類別：會改全站外觀的工具另外分組（授權頁標示清楚）。
	 *
	 * @return array<string, string>
	 */
	public function categories(): array {
		return [
			'ys-mcp-blocksy-appearance' => 'Blocksy／頁首頁尾、調色盤與草稿發布（改全站外觀）',
		];
	}

	/**
	 * guide blocksy 的動態段落：有 Blocksy Pro 時列出支援範圍（沒有 Pro 不寫）。
	 *
	 * @param string $slug 指引代稱。
	 */
	public function dynamic_guide( string $slug ): ?string {
		if ( 'blocksy' !== $slug ) {
			return null;
		}
		$pro = YSBlocksyPro::info();
		if ( empty( $pro['active'] ) ) {
			return null;
		}
		return "\n## 這個站有 Blocksy Pro（方案：" . (string) $pro['plan'] . "）\n\n"
			. "- 支援：" . implode( '；', (array) $pro['supported'] ) . "。同一套白名單與擺放規則套用在每一個版本。\n"
			. "- 不支援：" . implode( '；', (array) $pro['not_supported'] ) . "。這些請到「外觀 → 自訂」由人操作。\n";
	}

	public function abilities(): array {
		return array_merge(
			[
				'settings-get'     => [
					'label'        => '讀取 Blocksy 主題設定',
					'description'  => '讀 Blocksy 的主題設定（theme_mods，唯讀）。section：header（頁首各列的元件、選單綁哪個選單、選單層數、下拉寬度與互動方式）、footer（頁尾元件配置）、colors（調色盤）、layout（容器最大寬度、窄版寬度、寬版外擴、上下間距）、content（各頁型的內容樣式 boxed／wide、側欄結構、上下間距）。不給 section 回全部摘要；keys 直接讀指定的 theme_mod 原值（遮蔽秘密；能用草稿改的設定回完整原值，沒存過時附 Blocksy 預設）。回傳 revision：建草稿（blocksy-changeset-draft）時當 based_on_revision 帶回來。判斷下拉選單對齊或翻轉時，看 dropdown 寬度與選單層數。',
					'risk'         => YSAbilityPolicy::RISK_READ,
					'capability'   => 'edit_theme_options',
					'idempotent'   => true,
					'input_schema' => [
						'type'                 => 'object',
						'properties'           => [
							'section' => [
								'type'        => 'string',
								'enum'        => YSBlocksyTools::SECTIONS,
								'description' => '只讀這一段（預設全部摘要）。',
							],
							'keys'    => [
								'type'        => 'array',
								'items'       => [ 'type' => 'string', 'maxLength' => 80 ],
								'maxItems'    => YSBlocksyTools::MAX_KEYS,
								'description' => '直接讀這些 theme_mod 的原值（例 ["header_placements"]）。',
							],
						],
						'additionalProperties' => false,
						'default'              => [],
					],
					'execute'      => [ YSBlocksyTools::class, 'settings_get' ],
					'permission'   => [ YSBlocksyTools::class, 'can_read_settings' ],
				],
				'post-options-get' => [
					'label'        => '讀取單篇的 Blocksy 版面設定',
					'description'  => '讀一篇的 Blocksy 版面設定（post meta blocksy_post_meta_options，唯讀）：這篇有沒有關頁首頁尾、側欄結構、內容樣式、頁面標題區等。沒有設定的欄位照主題的全站設定（blocksy-settings-get section=content）。keys 只取部分。回傳 revision：用 blocksy-post-options-update 改時當 based_on_revision 帶回來。',
					'risk'         => YSAbilityPolicy::RISK_READ,
					'capability'   => 'edit_posts',
					'idempotent'   => true,
					'input_schema' => [
						'type'                 => 'object',
						'properties'           => [
							'post_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => '文章、頁面或公開自訂類型的 ID。' ],
							'keys'    => [
								'type'     => 'array',
								'items'    => [ 'type' => 'string', 'maxLength' => 80 ],
								'maxItems' => YSBlocksyTools::MAX_KEYS,
							],
						],
						'required'             => [ 'post_id' ],
						'additionalProperties' => false,
					],
					'execute'      => [ YSBlocksyTools::class, 'post_options_get' ],
					'permission'   => [ YSBlocksyTools::class, 'can_read_post' ],
				],
			],
			YSBlocksyWriteTools::definitions()
		);
	}
}
