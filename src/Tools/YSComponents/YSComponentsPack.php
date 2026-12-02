<?php
/**
 * ys-components 工具包（規格 §8）：站上自家元件探索，全部唯讀
 *
 * 永遠註冊（只要 YS MCP 開著）；站上沒有自家元件時各工具回空清單。本包不寫入；
 * 組頁用核心包的文章工具或 greenshift-page-write（它的區塊白名單包含已註冊的 ys-* 區塊）。
 *
 * @package YangSheep\MCP\Tools\YSComponents
 */

namespace YangSheep\MCP\Tools\YSComponents;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSAbstractPack;

defined( 'ABSPATH' ) || exit;

final class YSComponentsPack extends YSAbstractPack {

	public function slug(): string {
		return 'ys-components';
	}

	public function label(): string {
		return 'YS 自家元件';
	}

	public function description(): string {
		return '（舊版，已由「自建模組」工具包取代，保留給 0.1 的授權相容）找出這站 YANGSHEEP 自家外掛的區塊、短代碼、內容類型、分類、版型，與它們在站上的真實寫法（唯讀）。';
	}

	public function dependency(): bool {
		return true;
	}

	public function guides(): array {
		return [ 'ys-components' ];
	}

	public function abilities(): array {
		$plugin = [
			'type'        => 'string',
			'description' => '只看這個外掛（ys-components-list 的 slug）。',
		];
		$read   = static function ( string $label, string $description, array $properties, array $required, $execute, $permission = null ): array {
			$schema = [
				'type'                 => 'object',
				'properties'           => [] === $properties ? new \stdClass() : $properties,
				'additionalProperties' => false,
			];
			if ( [] !== $required ) {
				$schema['required'] = $required;
			} else {
				$schema['default'] = [];
			}
			return [
				'label'        => $label,
				'description'  => $description,
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => null === $permission ? 'edit_posts' : 'manage_options',
				'input_schema' => $schema,
				'execute'      => $execute,
				'permission'   => $permission ?? [ YSComponentTools::class, 'can_read' ],
			];
		};

		return [
			'list'              => $read(
				'列出自家元件外掛',
				'先呼叫：這站啟用中的 YANGSHEEP 自家外掛，各有多少區塊、短代碼、內容類型、分類、版型。每個站不一樣。',
				[],
				[],
				[ YSComponentTools::class, 'list_plugins' ]
			),
			'blocks-list'       => $read(
				'列出自家區塊',
				'列出自家區塊：名稱、標題、說明、是否動態、能放在哪些區塊裡、屬性名。',
				[
					'plugin'   => $plugin,
					'search'   => [ 'type' => 'string', 'description' => '比對名稱、標題、說明。' ],
					'page'     => [ 'type' => 'integer', 'minimum' => 1 ],
					'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ],
				],
				[],
				[ YSComponentTools::class, 'blocks_list' ]
			),
			'block-get'         => $read(
				'讀取自家區塊定義',
				'一個區塊的完整定義（block.json）、區塊註解骨架、外掛提供的說明、以及 kind／variant／layout 這類版型屬性在站上實際用過的值與次數。',
				[ 'name' => [ 'type' => 'string', 'description' => '區塊名（例 ys-acme/sec）。' ] ],
				[ 'name' ],
				[ YSComponentTools::class, 'block_get' ]
			),
			'block-usages'      => $read(
				'區塊在站上的真實寫法',
				'這個區塊在站上哪些頁面用過，依屬性分組，每組附真實的區塊註解範例。組頁時照抄結構、換內容。',
				[
					'name'              => [ 'type' => 'string', 'description' => '區塊名。' ],
					'group_by'          => [ 'type' => 'string', 'description' => '分組用的屬性名（預設自動選 kind 之類）。' ],
					'samples_per_group' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 5 ],
					'post_status'       => [ 'type' => 'string', 'enum' => [ 'publish', 'any' ], 'description' => 'publish（預設）或 any（只算你能編輯的）。' ],
				],
				[ 'name' ],
				[ YSComponentTools::class, 'block_usages' ]
			),
			'shortcodes-list'   => $read(
				'列出自家短代碼',
				'自家外掛註冊的短代碼、callback、從原始碼找出的屬性、站上已發佈內容用過幾篇。',
				[ 'plugin' => $plugin ],
				[],
				[ YSComponentTools::class, 'shortcodes_list' ]
			),
			'post-types-list'   => $read(
				'列出自家內容類型與分類',
				'自家外掛註冊的內容類型（公開與否、是否走 REST、支援欄位、篇數）與分類（項目數）。',
				[ 'plugin' => $plugin ],
				[],
				[ YSComponentTools::class, 'post_types_list' ]
			),
			'patterns-list'     => $read(
				'列出自家版型',
				'自家外掛註冊的區塊版型（patterns）；給 name 時回完整內容（上限 30 KB）。',
				[
					'plugin' => $plugin,
					'name'   => [ 'type' => 'string', 'description' => '只回這個版型並附完整內容。' ],
				],
				[],
				[ YSComponentTools::class, 'patterns_list' ]
			),
			'plugin-files'      => $read(
				'讀取外掛說明文件',
				'列出或讀取自家外掛裡的說明文件（只限 .md、.txt、.json，200 KB 內）。不提供修改。',
				[
					'plugin' => [ 'type' => 'string', 'description' => '外掛 slug。' ],
					'path'   => [ 'type' => 'string', 'description' => '相對路徑（例 README.md）；不給就回檔案清單。' ],
				],
				[ 'plugin' ],
				[ YSComponentTools::class, 'plugin_files' ],
				[ YSComponentTools::class, 'can_read_files' ]
			),
		];
	}
}
