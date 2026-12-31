<?php
/**
 * 快速建立：最高權限 MCP、指定權限 MCP、專用帳號精靈（設計稿 §6「快速建立」）
 *
 * 三個流程都只給 manage_options 的管理員用，而且「MCP 系統設定 → OAuth 與進階設定」的「快速建立與精靈」開著才能用。
 * 金鑰明文只在回傳值裡出現一次（呼叫端送出後就丟掉）。
 *
 * - 最高權限：綁目前管理員、授權全部已註冊工具（模式用預設：破壞性要核准、永遠要核准的照舊）；
 *   管理員的上限不是「全部」時，自動加一筆個人設定 all。
 * - 指定權限：綁目前管理員或選一個使用者（can_bind）；只授權綁定帳號一般能力夠的工具；
 *   開關開著時，帳號不在存取政策裡、或上限比這次的範圍小（YSToolScope::within），才把範圍加進他的個人設定（和原本的取聯集）。
 * - 專用帳號精靈：建立 AI 助理帳號（YSAssistantAccount）→ 建立代理綁它 → 授權範圍內它用得到的工具 → 加入存取政策。
 *   代理建立失敗時把剛建的帳號刪掉。
 *
 * @package YangSheep\MCP\Agents
 */

namespace YangSheep\MCP\Agents;

use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Policy\YSToolScope;
use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

final class YSQuickCreate {

	/** 快速建立與精靈有沒有開。 */
	public static function enabled(): bool {
		return 1 === (int) YSSettings::get( 'quick_create_enabled' );
	}

	/**
	 * 共同檢查：功能開著、操作者是管理員。
	 *
	 * @param int $actor 操作者。
	 * @return true|\WP_Error
	 */
	private static function guard( int $actor ) {
		if ( ! self::enabled() ) {
			return new \WP_Error( 'ys_mcp_quick_disabled', __( '快速建立與精靈已關閉（MCP 系統設定 → OAuth 與進階設定）。', 'ys-mcp' ) );
		}
		if ( $actor <= 0 || ! user_can( $actor, 'manage_options' ) ) {
			return new \WP_Error( 'ys_mcp_quick_denied', __( '只有管理員能用快速建立。', 'ys-mcp' ) );
		}
		return true;
	}

	/**
	 * 一組工具的預設模式授權（破壞性要核准、永遠要核准的照舊）。
	 *
	 * @param string[] $names ability 名稱。
	 * @return array<string, string>
	 */
	public static function default_grants( array $names ): array {
		$out = [];
		foreach ( $names as $name ) {
			if ( YSAbilityPolicy::is_blocked( (string) $name ) ) {
				continue; // 0.4.0-beta.1：mcp-adapter/ 這類封鎖的不給。
			}
			$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( (string) $name ) : null;
			if ( ! $ability instanceof \WP_Ability ) {
				continue;
			}
			$out[ $ability->get_name() ] = YSAbilityPolicy::sanitize_mode( $ability->get_name(), YSAbilityPolicy::default_mode_for( $ability ) );
		}
		return $out;
	}

	/**
	 * 最高權限 MCP。
	 *
	 * @param int    $actor 操作者（代理綁他）。
	 * @param string $name  代理名稱。
	 * @return array{agent_id:int,key:string,granted:int,policy_added:bool}|\WP_Error
	 */
	public static function full( int $actor, string $name ) {
		$ok = self::guard( $actor );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return new \WP_Error( 'ys_mcp_no_abilities', __( '這個網站沒有 Abilities API，無法授權工具。', 'ys-mcp' ) );
		}
		$names   = array_map( static fn( \WP_Ability $a ): string => $a->get_name(), array_values( wp_get_abilities() ) );
		$created = YSAgentRepository::create(
			[
				'name'    => '' !== trim( $name ) ? $name : __( 'AI 助理（最高權限）', 'ys-mcp' ),
				'user_id' => $actor,
			],
			$actor
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		[ $agent_id, $key ] = $created;
		YSGrantRepository::replace( $agent_id, self::default_grants( $names ), YSGrantRepository::SET_BY_ADMIN );
		$added   = false;
		$ceiling = YSAccessPolicy::ceiling( $actor );
		if ( null === $ceiling || ! in_array( 'all', $ceiling['presets'], true ) ) {
			YSAccessPolicy::add_user_scope(
				$actor,
				[
					'presets' => [ 'all' ],
					'tools'   => [],
				]
			);
			$added = true;
		}
		return [
			'agent_id'     => (int) $agent_id,
			'key'          => (string) $key,
			'granted'      => YSGrantRepository::count_for_agent( (int) $agent_id ),
			'policy_added' => $added,
		];
	}

	/**
	 * 指定權限 MCP。
	 *
	 * @param int                  $actor      操作者。
	 * @param int                  $target     綁定的帳號。
	 * @param string               $name       代理名稱。
	 * @param array<string, mixed> $scope      範圍。
	 * @param bool                 $add_policy 帳號不在存取政策裡、或上限沒涵蓋這次的範圍時，把範圍加進他的個人設定（和原本的取聯集）。
	 * @return array{agent_id:int,key:string,granted:int,policy_added:bool,policy_covered:bool,skipped:int}|\WP_Error
	 */
	public static function scoped( int $actor, int $target, string $name, array $scope, bool $add_policy ) {
		$ok = self::guard( $actor );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$can = YSAgentRepository::can_bind( $actor, $target );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$scope = YSToolScope::normalize_scope( $scope );
		if ( YSToolScope::is_empty( $scope ) ) {
			return new \WP_Error( 'ys_mcp_quick_scope', __( '請至少選一個預設組合或一個工具。', 'ys-mcp' ) );
		}
		$usable  = [];
		$skipped = 0;
		foreach ( YSToolScope::expand( $scope ) as $tool ) {
			$ability = wp_get_ability( $tool );
			if ( $ability instanceof \WP_Ability && YSAccessPolicy::user_can_use( $target, $ability ) ) {
				$usable[] = $tool;
			} else {
				++$skipped;
			}
		}
		if ( [] === $usable ) {
			return new \WP_Error( 'ys_mcp_quick_none', __( '綁定的帳號在這個範圍內沒有權限用任何工具，沒有建立。', 'ys-mcp' ) );
		}
		$created = YSAgentRepository::create(
			[
				'name'    => '' !== trim( $name ) ? $name : sprintf( /* translators: %s: 範圍 */ __( 'AI 助理（%s）', 'ys-mcp' ), YSToolScope::summary( $scope ) ),
				'user_id' => $target,
			],
			$actor
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		[ $agent_id, $key ] = $created;
		YSGrantRepository::replace( $agent_id, self::default_grants( $usable ), YSGrantRepository::SET_BY_ADMIN );
		// 開關的說明：「綁定帳號不在存取政策裡、或上限比這個範圍小時」才加個人設定；上限已涵蓋就不多加一筆。
		$needs = $add_policy && self::policy_needs( $target, $scope );
		$added = $needs && YSAccessPolicy::add_user_scope( $target, $scope );
		return [
			'agent_id'       => (int) $agent_id,
			'key'            => (string) $key,
			'granted'        => YSGrantRepository::count_for_agent( (int) $agent_id ),
			'policy_added'   => $added,
			'policy_covered' => $add_policy && ! $needs,
			'skipped'        => $skipped,
		];
	}

	/**
	 * 這個帳號要不要為這個範圍加個人設定：不在存取政策裡，或目前的上限沒有涵蓋整個範圍（YSToolScope::within）。
	 *
	 * @param int                  $user_id 帳號。
	 * @param array<string, mixed> $scope   範圍。
	 */
	public static function policy_needs( int $user_id, array $scope ): bool {
		$ceiling = YSAccessPolicy::ceiling( $user_id );
		return null === $ceiling || ! YSToolScope::within( $scope, $ceiling );
	}

	/**
	 * 精靈第三步的預覽：要給的能力、用得到與用不到的工具。
	 *
	 * @param array<string, mixed> $scope 範圍。
	 * @return array{caps: string[], unusable: array<string, string>, usable: string[], third_party: string[]}
	 */
	public static function wizard_preview( array $scope ): array {
		return YSToolScope::caps_for( YSToolScope::expand( YSToolScope::normalize_scope( $scope ) ) );
	}

	/**
	 * 專用帳號精靈。
	 *
	 * @param int                  $actor   操作者（要有 create_users）。
	 * @param array<string, mixed> $account login、display_name、agent_name。
	 * @param array<string, mixed> $scope   範圍。
	 * @return array{user_id:int,agent_id:int,key:string,granted:int,caps:string[],unusable:array<string,string>}|\WP_Error
	 */
	public static function wizard( int $actor, array $account, array $scope ) {
		$ok = self::guard( $actor );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( ! user_can( $actor, 'create_users' ) ) {
			return new \WP_Error( 'ys_mcp_wizard_denied', __( '你沒有建立帳號的權限（create_users）。', 'ys-mcp' ) );
		}
		$scope = YSToolScope::normalize_scope( $scope );
		if ( YSToolScope::is_empty( $scope ) ) {
			return new \WP_Error( 'ys_mcp_quick_scope', __( '請至少選一個預設組合或一個工具。', 'ys-mcp' ) );
		}
		$preview = self::wizard_preview( $scope );
		if ( [] === $preview['usable'] ) {
			return new \WP_Error( 'ys_mcp_wizard_none', __( '這個範圍裡的工具都需要專用帳號不給的權限（例如 manage_options），沒有可以用的工具。要用這些工具請改用「指定權限 MCP」綁管理員帳號。', 'ys-mcp' ) );
		}
		// 操作者自己沒有的能力不能交給專用帳號（低權限的人不能靠精靈造出比自己大的帳號）。
		$missing = array_values( array_filter( $preview['caps'], static fn( string $cap ): bool => ! user_can( $actor, $cap ) ) );
		if ( [] !== $missing ) {
			$shown = implode( __( '、', 'ys-mcp' ), array_slice( $missing, 0, 8 ) );
			$shown = count( $missing ) > 8 ? sprintf( /* translators: 1: 前幾項 2: 總共幾項 */ __( '%1$s 等 %2$s 項', 'ys-mcp' ), $shown, count( $missing ) ) : $shown;
			return new \WP_Error( 'ys_mcp_wizard_caps', sprintf( /* translators: %s: 能力清單 */ __( '這個範圍要給專用帳號的能力裡，有你自己沒有的（%s），不能建立。請縮小範圍，或請權限更高的管理員建立。', 'ys-mcp' ), $shown ) );
		}
		$login   = (string) ( $account['login'] ?? '' );
		$user_id = YSAssistantAccount::create( $login, (string) ( $account['display_name'] ?? '' ), $preview['caps'] );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		$agent_name = trim( (string) ( $account['agent_name'] ?? '' ) );
		$created    = YSAgentRepository::create(
			[
				'name'    => '' !== $agent_name ? $agent_name : $login,
				'user_id' => $user_id,
			],
			$actor
		);
		if ( is_wp_error( $created ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $user_id, $actor );
			return $created;
		}
		[ $agent_id, $key ] = $created;
		YSGrantRepository::replace( $agent_id, self::default_grants( $preview['usable'] ), YSGrantRepository::SET_BY_ADMIN );
		YSAccessPolicy::add_user_scope( $user_id, $scope );
		return [
			'user_id'  => $user_id,
			'agent_id' => (int) $agent_id,
			'key'      => (string) $key,
			'granted'  => YSGrantRepository::count_for_agent( (int) $agent_id ),
			'caps'     => $preview['caps'],
			'unusable' => $preview['unusable'],
		];
	}
}
