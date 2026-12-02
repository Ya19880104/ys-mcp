<?php
/**
 * blocksy 工具包（0.2.0-beta.3，唯讀）
 *
 * 只在 Blocksy 主題（或它的子主題）啟用時註冊。兩個工具都只讀：
 * - blocksy-settings-get：Blocksy 的 theme_mods（頁首建構器的選單與下拉、調色盤、容器寬度、內容樣式、上下間距），可用 section 或 keys 篩選；
 * - blocksy-post-options-get：單篇的 Blocksy 版面設定（post meta blocksy_post_meta_options）。
 * 輸出一律經 YSSecretMasker；這一版沒有寫入工具。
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
		return 'Blocksy 主題（唯讀）：讀頁首選單與下拉設定、調色盤、容器寬度、內容樣式，以及單篇的 Blocksy 版面設定。';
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
			'blocksy' => [ 'Blocksy 主題設定怎麼讀', '頁首選單、下拉寬度與層數、調色盤、容器寬度、內容樣式（boxed／wide）在 Blocksy 存在哪裡、怎麼用唯讀工具查。' ],
		];
	}

	public function abilities(): array {
		return [
			'settings-get'     => [
				'label'        => '讀取 Blocksy 主題設定',
				'description'  => '讀 Blocksy 的主題設定（theme_mods，唯讀）。section：header（頁首各列的元件、選單綁哪個選單、選單層數、下拉寬度與互動方式）、footer（頁尾元件配置）、colors（調色盤）、layout（容器最大寬度、窄版寬度、寬版外擴、上下間距）、content（各頁型的內容樣式 boxed／wide、側欄結構、上下間距）。不給 section 回全部摘要；keys 直接讀指定的 theme_mod 原值（遮蔽秘密、單值過大會截斷）。判斷下拉選單對齊或翻轉時，看 dropdown 寬度與選單層數。',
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
				'description'  => '讀一篇的 Blocksy 版面設定（post meta blocksy_post_meta_options，唯讀）：這篇有沒有關頁首頁尾、側欄結構、內容樣式、頁面標題區等。沒有設定的欄位照主題的全站設定（blocksy-settings-get section=content）。keys 只取部分。',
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
		];
	}
}
