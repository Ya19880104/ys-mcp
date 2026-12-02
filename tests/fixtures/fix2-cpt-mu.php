<?php
/**
 * fix2 DEV 端點實測用的暫時 mu-plugin（dev-smoke-fix2.sh 複製到 wp-content/mu-plugins/，teardown 刪掉）
 *
 * 註冊三個後台看得到的測試類型：
 * - ys_ec_e2etest：YS CART 前綴，core 文章工具要一律擋。
 * - ysmcpf2_e2extra：用 filter ys_mcp_core_excluded_post_types 補排除，要擋。
 * - ysmcpf2_e2plain：對照組，要開放。
 *
 * @package YangSheep\MCP\Tests
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'init',
	static function (): void {
		foreach ( [ 'ys_ec_e2etest', 'ysmcpf2_e2extra', 'ysmcpf2_e2plain' ] as $ys_f2mu_type ) {
			register_post_type(
				$ys_f2mu_type,
				[
					'label'    => $ys_f2mu_type,
					'public'   => false,
					'show_ui'  => true,
					'supports' => [ 'title', 'editor' ],
				]
			);
		}
	}
);

add_filter(
	'ys_mcp_core_excluded_post_types',
	static function ( $types ) {
		$types   = (array) $types;
		$types[] = 'ysmcpf2_e2extra';
		return $types;
	}
);
