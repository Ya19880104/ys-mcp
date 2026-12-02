<?php
/**
 * 存取政策遷移（0.1／0.2.0-beta.1 → 0.2.0-beta.2，設計稿 §9）
 *
 * 升級前任何管理員都能替任何代理勾任何工具，沒有「哪些人可以用 MCP」的概念。升級後閘門會用政策過濾授權，
 * 所以第一次載入時要把既有代理的綁定帳號放進政策，讓既有代理照常可用：
 *
 * 1. policy_version ≥ VERSION 就跳過（停用再啟用時不會把管理員收緊過的政策又加回去）。
 * 2. 從目前存的政策開始（沒存過＝預設：管理員、全部）。
 * 3. 每個沒撤銷的代理，綁定帳號還在時：
 *    - 帳號是 administrator：administrator 角色照預設（已是「全部」就不動；政策裡沒有 administrator 時只在政策從沒存過時才補）；
 *    - 其他帳號：一律加「個人設定」，上限＝他名下代理目前的工具授權聯集。不再把整個角色加進政策
 *      （同角色沒有代理的人不會因為升級就能用 MCP）。
 * 4. 只補不擴大：已經在政策裡的使用者不動他的上限（重跑時不會把管理員收緊過的個人設定又放寬）。
 * 5. 核准規則沒存過就寫預設（管理員可以核准自己的）。
 * 6. 順序：先寫 policy_version＝VERSION（讀回確認），寫不進去就整個不做、回 false（政策沒動，下次載入再試）；
 *    版本寫進去之後才存政策與核准規則，任一個失敗就把版本改回 0 再回 false（下次重跑仍是只補不擴大；
 *    版本改不回去時遷移不再重跑，沒補到的人用不了 MCP，由管理員在存取政策分頁加，不會多給權限）。
 *
 * 只用資料表與 WordPress 帳號資料，不呼叫 Abilities API（在 plugins_loaded 跑，那時工具還沒註冊）。
 *
 * @package YangSheep\MCP\Policy
 */

namespace YangSheep\MCP\Policy;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Database\YSSettings;

defined( 'ABSPATH' ) || exit;

final class YSPolicyMigration {

	/** 政策資料版本。 */
	public const VERSION = 1;

	/**
	 * 跑遷移。已經是最新版回 true；寫入失敗回 false（呼叫端不寫資料表版本，下次再試）。
	 */
	public static function migrate(): bool {
		YSSettings::flush_cache();
		YSAccessPolicy::flush();
		if ( (int) YSSettings::get( 'policy_version' ) >= self::VERSION ) {
			return true;
		}
		$saved_before = YSSettings::has_stored( 'access_policy' );
		$policy       = YSAccessPolicy::policy();
		$admin_role   = 'administrator';
		$added        = [];
		foreach ( YSAgentRepository::all() as $agent ) {
			if ( YSAgentRepository::STATUS_REVOKED === (string) $agent['status'] ) {
				continue;
			}
			$user_id = (int) $agent['user_id'];
			$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
			if ( ! $user ) {
				continue;
			}
			if ( in_array( $admin_role, (array) $user->roles, true ) ) {
				if ( ! isset( $policy['roles'][ $admin_role ] ) && ! $saved_before ) {
					$policy['roles'][ $admin_role ] = YSAccessPolicy::DEFAULT_POLICY['roles'][ $admin_role ];
				}
				continue;
			}
			$scope = [
				'presets' => [],
				'tools'   => array_keys( YSGrantRepository::for_agent( (int) $agent['id'] ) ),
			];
			if ( isset( $added[ $user_id ] ) ) {
				// 這一輪才加進來的（同一個人有好幾個代理）：聯集。
				$policy['users'][ $user_id ] = YSToolScope::merge( $policy['users'][ $user_id ], $scope );
				continue;
			}
			if ( isset( $policy['users'][ $user_id ] ) ) {
				continue; // 只補不擴大：已在政策裡的人不動。
			}
			$policy['users'][ $user_id ] = YSToolScope::normalize_scope( $scope );
			$added[ $user_id ]           = true;
		}
		// 先寫版本：寫不進去就整個不做（不留「政策改了、版本沒寫」的半套狀態，避免每次載入都重跑）。
		if ( ! YSSettings::set( 'policy_version', self::VERSION ) ) {
			return false;
		}
		YSSettings::flush_cache();
		if ( (int) YSSettings::get( 'policy_version' ) < self::VERSION ) {
			return false;
		}
		if ( ! YSAccessPolicy::save( $policy ) || ! YSApprovalRules::save( YSApprovalRules::rules() ) ) {
			YSSettings::set( 'policy_version', 0 );
			return false;
		}
		YSAccessPolicy::flush();
		return true;
	}
}
