<?php
/**
 * yscache 工具包（1.6.0）：YS CACHE 的設定，讀全部、改可以改的
 *
 * 清除快取不在這裡（核心工具包的 cache-purge、cache-flush）。
 *
 * @package YangSheep\MCP\Tools\YSCache
 */

namespace YangSheep\MCP\Tools\YSCache;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSAbstractPack;

defined( 'ABSPATH' ) || exit;

final class YSCachePack extends YSAbstractPack {

	public function slug(): string {
		return 'yscache';
	}

	public function label(): string {
		return 'YS CACHE';
	}

	public function description(): string {
		return 'YS CACHE（頁面快取）的設定：看全部設定與現在由誰負責頁面快取，改快取時效、排除、預載、壓縮、CDN 清除方式等（每次都要管理員核准）。';
	}

	public function dependency(): bool {
		return YSCacheEnv::available();
	}

	public function guides(): array {
		return [ 'yscache' ];
	}

	public function guide_meta(): array {
		return [ 'yscache' => [ 'YS CACHE 設定', '怎麼讀、怎麼改 YS CACHE 的設定，哪些要請使用者到後台做。' ] ];
	}

	public function abilities(): array {
		return [
			'settings-get'    => [
				'label'        => '讀取 YS CACHE 設定',
				'description'  => '照後台分頁列出 YS CACHE 的每一格設定：後台的名稱、現值、選項、上下限、這一格是什麼、能不能改；也回頁面快取現在由誰負責、有沒有被別的快取擋住。金鑰只回填了沒有，編號、帳號與網址只看得到後 4 碼。YS MCP 不認得的格子列在 other，文字只回填了沒有。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'tab' => [
							'type'        => 'string',
							'enum'        => array_merge( array_keys( YSCacheCatalog::TABS ), [ YSCacheCatalog::OTHER_TAB ] ),
							'description' => '只看一個後台分頁：html＝HTML 快取、exclusions＝排除、opcache＝OPcache 與 Redis、css、javascript、detection＝自動偵測、cdn＝CDN 層、ys-cloud＝YS CLOUD 整合、nginx、litespeed、other＝不認得的。不給＝全部。',
						],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSCacheSettingsTools::class, 'get' ],
				'permission'   => [ YSCacheSettingsTools::class, 'can' ],
			],
			'settings-update' => [
				'label'           => '修改 YS CACHE 設定',
				'description'     => '改 YS CACHE 的設定。先用 yscache-settings-get 讀，changes 只放要改的格子，expected 放讀到的現值；讀取之後被改過就不會寫。用 YS CACHE 自己的存檔方式送出，存好後重讀，存成別的值會說。金鑰、編號、控制面板網址、人工確認的勾選、由伺服器接管頁面快取、新增或移除 CDN 層都不能改，請使用者到後台做。永遠要管理員核准，核准單會寫每一格從什麼改成什麼、快取會不會清掉。',
				'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'      => 'manage_options',
				'always_approval' => true,
				'reversible'      => true,
				'input_schema'    => [
					'type'                 => 'object',
					'properties'           => [
						'changes'  => [
							'type'        => 'object',
							'description' => '要改的格子：{ 名稱: 新的值 }。名稱照 yscache-settings-get 的 name；開關用 true／false，選項給 value，多行的用換行隔開（要給改完後的全部內容，不是只給多的那一行）；路徑以 / 或 * 開頭，不要帶網域。',
						],
						'expected' => [
							'type'        => 'object',
							'description' => '每個要改的格子讀到的現值（yscache-settings-get 的 value 原樣抄過來）。',
						],
					],
					'required'             => [ 'changes', 'expected' ],
					'additionalProperties' => false,
				],
				'execute'         => [ YSCacheSettingsTools::class, 'update' ],
				'permission'      => [ YSCacheSettingsTools::class, 'can' ],
				'validate'        => [ YSCacheSettingsTools::class, 'validate_update' ],
				'preview'         => [ YSCacheSettingsTools::class, 'preview_update' ],
			],
		];
	}
}
