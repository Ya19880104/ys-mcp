<?php
/**
 * ysmenu 工具包（規格 §5；YS MENU／YS ADMIN MENU 1.11.0，API_VERSION 1）
 *
 * 只讀：status、config-get、access-check。
 * 排序、改名、隱藏三個寫入工具要等 YS MENU 提供 API v2（apply_safe_adjustments），本版不註冊。
 * 誰看得到、角色限制、僅限本人、使用者覆寫、登入頁、外掛使用權限、白標、主題設定一律不碰。
 *
 * @package YangSheep\MCP\Tools\YSMenu
 */

namespace YangSheep\MCP\Tools\YSMenu;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSAbstractPack;

defined( 'ABSPATH' ) || exit;

final class YSMenuPack extends YSAbstractPack {

	public function slug(): string {
		return 'ysmenu';
	}

	public function label(): string {
		return 'YS MENU';
	}

	public function description(): string {
		return 'YS MENU（後台選單管理）：看選單排序、改名、隱藏設定，試算某帳號看不看得到某選單。只讀。';
	}

	public function dependency(): bool {
		return YSMenuTools::available();
	}

	public function guides(): array {
		return [ 'ysmenu' ];
	}

	public function abilities(): array {
		return [
			'status'       => [
				'label'        => 'YS MENU 狀態',
				'description'  => '回傳 YS MENU 版本、介面版本、是否負責後台選單路由、自訂登入頁有沒有開（只回是或否）、各分段列數，以及寫入工具是否可用（v0.1 一律不可用）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSMenuTools::class, 'status' ],
				'permission'   => [ YSMenuTools::class, 'can_use' ],
			],
			'config-get'   => [
				'label'        => '讀取 YS MENU 選單設定',
				'description'  => '讀後台選單的排序、改名、隱藏、圖示設定（WordPress 原生選單、YS CART 選單、複製到主選單、自訂連結）。權限只回旗標（has_access_rule、roles_limited、self_only），不回角色名單或帳號。hide=true 代表直接開網址也進不去。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'section' => [
							'type'        => 'string',
							'enum'        => [ 'all', 'wp_native', 'ys_cart', 'top_copies', 'custom_items' ],
							'default'     => 'all',
							'description' => '要讀的分段；all＝全部。',
						],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSMenuTools::class, 'config_get' ],
				'permission'   => [ YSMenuTools::class, 'can_use' ],
			],
			'access-check' => [
				'label'        => '試算選單權限',
				'description'  => '照目前的 YS MENU 設定試算：某個帳號直接開某頁網址進不進得去（page），以及側欄看不看得到某個選單（slug，子選單再給 parent）。至少給 page 或 slug 其中一個。只是試算，不改任何設定。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'user_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => '要試算的 WordPress 帳號 ID。' ],
						'page'    => [ 'type' => 'string', 'maxLength' => 500, 'description' => '頁面寫法：外掛頁代稱、admin.php?page=X、edit.php?post_type=X 或完整後台網址。' ],
						'slug'    => [ 'type' => 'string', 'maxLength' => 200, 'description' => '側欄選單的 slug。' ],
						'parent'  => [ 'type' => 'string', 'maxLength' => 200, 'description' => '子選單的上層 slug；頂層選單不給。' ],
					],
					'required'             => [ 'user_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSMenuTools::class, 'access_check' ],
				'permission'   => [ YSMenuTools::class, 'can_use' ],
			],
		];
	}
}
