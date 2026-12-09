<?php
/**
 * 工具：woocommerce-products-bulk-status（破壞性，要核准）：最多 200 個商品一次改狀態（上架、草稿、待審、私人、移到垃圾桶）。
 *
 * 權限逐個商品查：edit_product；改成上架或私人要 publish_products；移到垃圾桶要 delete_product。
 * 只收商品本身（變體的啟用與停用在 woocommerce-products-import 的 variations.enabled）。
 * 已經是目標狀態的略過；垃圾桶裡的商品改成其他狀態＝先還原再改。核准單列出每個商品的前 → 後。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;
use YangSheep\MCP\Tools\WooCommerce\YSWooPermission;

defined( 'ABSPATH' ) || exit;

final class YSWooBulkStatusTools {

	public const MAX_IDS = 200;

	public const STATUSES = [ 'publish', 'draft', 'pending', 'private', 'trash' ];

	/** 狀態的中文。 */
	private const LABELS = [
		'publish' => '上架',
		'draft'   => '草稿',
		'pending' => '待審',
		'private' => '私人',
		'trash'   => '垃圾桶',
		'future'  => '排程',
	];

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		return [
			'products-bulk-status' => [
				'label'        => '批次改商品狀態',
				'description'  => '一次把最多 ' . self::MAX_IDS . ' 個商品改成 publish（上架）、draft（草稿）、pending（待審）、private（私人）或 trash（移到垃圾桶，可以在後台還原）。已經是這個狀態的略過；垃圾桶裡的商品改成其他狀態會先還原。只收商品本身，不收變體。要網站管理員核准，核准單列出每個商品改之前 → 之後。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'edit_products',
				'idempotent'   => true,
				'input_schema' => YSWooImportSchema::object(
					[
						'product_ids' => [
							'type'        => 'array',
							'minItems'    => 1,
							'maxItems'    => self::MAX_IDS,
							'uniqueItems' => true,
							'items'       => [ 'type' => 'integer', 'minimum' => 1 ],
							'description' => '商品 ID（最多 ' . self::MAX_IDS . ' 個）。',
						],
						'status'      => [ 'type' => 'string', 'enum' => self::STATUSES ],
					],
					[ 'product_ids', 'status' ]
				),
				'execute'      => [ self::class, 'execute' ],
				'permission'   => [ self::class, 'permission' ],
				'validate'     => [ self::class, 'validate' ],
				'preview'      => [ self::class, 'preview' ],
			],
		];
	}

	/**
	 * 權限：每個商品逐一檢查。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function permission( $input = null ) {
		$cap = YSPermission::cap( YSWooPermission::type_cap( 'edit_posts', 'product' ), '改商品狀態' );
		if ( true !== $cap ) {
			return $cap;
		}
		$plan = self::plan( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$status = $plan['status'];
		$denied = [];
		foreach ( $plan['items'] as $it ) {
			$id = $it['id'];
			$ok = current_user_can( 'edit_product', $id );
			if ( $ok && in_array( $status, [ 'publish', 'private' ], true ) && ! in_array( $it['before'], [ 'publish', 'private' ], true ) ) {
				$ok = current_user_can( YSWooPermission::type_cap( 'publish_posts', 'product' ) );
			}
			if ( $ok && ( 'trash' === $status || 'trash' === $it['before'] ) ) {
				$ok = current_user_can( 'delete_product', $id );
			}
			if ( ! $ok ) {
				$denied[] = '#' . $id;
			}
		}
		if ( [] !== $denied ) {
			return new \WP_Error( 'ys_mcp_forbidden', '綁定的 WordPress 帳號沒有權限把這些商品改成「' . self::LABELS[ $status ] . '」：' . implode( '、', array_slice( $denied, 0, 30 ) ) . '。', [ 'status' => 403 ] );
		}
		return true;
	}

	/**
	 * 驗證：商品都要存在、是商品本身；至少一個要改。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate( $input = null ) {
		$plan = self::plan( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( 0 === count( array_filter( $plan['items'], static fn( array $it ): bool => $it['change'] ) ) ) {
			return new \WP_Error( 'ys_mcp_bulk_status_nothing', '這些商品都已經是「' . self::LABELS[ $plan['status'] ] . '」，不用改。' );
		}
		return true;
	}

	/**
	 * 核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview( $input = null ) {
		$plan = self::plan( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$status  = $plan['status'];
		$changes = array_values( array_filter( $plan['items'], static fn( array $it ): bool => $it['change'] ) );
		$rows    = [];
		foreach ( array_slice( $changes, 0, 55 ) as $it ) {
			$rows[] = [
				'label' => mb_substr( '#' . $it['id'] . '「' . $it['name'] . '」' . ( '' !== $it['sku'] ? ' ' . $it['sku'] : '' ), 0, 80 ),
				'value' => ( self::LABELS[ $it['before'] ] ?? $it['before'] ) . ' → ' . self::LABELS[ $status ],
				'tone'  => in_array( $status, [ 'publish', 'trash' ], true ) || 'publish' === $it['before'] ? 'warning' : 'normal',
			];
		}
		if ( count( $changes ) > 55 ) {
			$rows[] = [ 'label' => '其他', 'value' => '還有 ' . ( count( $changes ) - 55 ) . ' 個商品沒有列出。' ];
		}
		$warnings = [];
		$same     = count( $plan['items'] ) - count( $changes );
		if ( $same > 0 ) {
			$warnings[] = "{$same} 個商品已經是「" . self::LABELS[ $status ] . '」，略過。';
		}
		if ( 'trash' === $status ) {
			$warnings[] = '移到垃圾桶的商品前台看不到、不能購買；可以在後台還原。';
		}
		$down = count( array_filter( $changes, static fn( array $it ): bool => 'publish' === $it['before'] ) );
		if ( $down > 0 && 'publish' !== $status ) {
			$warnings[] = "{$down} 個上架中的商品會下架。";
		}
		return [
			'summary'  => count( $changes ) . ' 個商品改成「' . self::LABELS[ $status ] . '」。',
			'rows'     => $rows,
			'warnings' => $warnings,
		];
	}

	/**
	 * 執行。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function execute( $input = null ) {
		$plan = self::plan( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$status = $plan['status'];
		$out    = [];
		$counts = [
			'changed' => 0,
			'skipped' => 0,
			'failed'  => 0,
		];
		foreach ( $plan['items'] as $it ) {
			$id = $it['id'];
			if ( ! $it['change'] ) {
				++$counts['skipped'];
				$out[] = [
					'product_id' => $id,
					'result'     => 'skipped',
					'status'     => $it['before'],
				];
				continue;
			}
			$error = self::apply( $id, $it['before'], $status );
			$now   = (string) get_post_status( $id );
			if ( '' === $error && $now !== $status ) {
				$error = '改完讀回是「' . ( self::LABELS[ $now ] ?? $now ) . '」（可能被其他外掛改回）。';
			}
			++$counts[ '' === $error ? 'changed' : 'failed' ];
			$row = [
				'product_id' => $id,
				'result'     => '' === $error ? 'changed' : 'failed',
				'before'     => $it['before'],
				'status'     => $now,
			];
			if ( '' !== $error ) {
				$row['error'] = $error;
			}
			$out[] = $row;
		}
		return [
			'summary'  => $counts,
			'products' => $out,
			'message'  => "改成「" . self::LABELS[ $status ] . "」：{$counts['changed']} 個；已經是這個狀態略過 {$counts['skipped']} 個；失敗 {$counts['failed']} 個。",
		];
	}

	/**
	 * 改一個商品。
	 *
	 * @param int    $id     商品。
	 * @param string $before 原狀態。
	 * @param string $status 目標。
	 * @return string 錯誤；成功回空字串。
	 */
	private static function apply( int $id, string $before, string $status ): string {
		try {
			if ( 'trash' === $status ) {
				$product = wc_get_product( $id );
				if ( ! $product instanceof \WC_Product ) {
					return '讀不到商品。';
				}
				$product->delete( false );
				return '';
			}
			if ( 'trash' === $before && ! wp_untrash_post( $id ) ) {
				return '沒能從垃圾桶還原。';
			}
			$product = wc_get_product( $id );
			if ( ! $product instanceof \WC_Product ) {
				return '讀不到商品。';
			}
			$product->set_status( $status );
			$product->save();
			return '';
		} catch ( \Throwable $e ) {
			return '改狀態時出錯：' . ( $e instanceof \WC_Data_Exception ? wp_strip_all_tags( $e->getMessage() ) : get_class( $e ) );
		}
	}

	/**
	 * 規劃（唯讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return array{status: string, items: array<int, array{id: int, name: string, sku: string, before: string, change: bool}>}|\WP_Error
	 */
	private static function plan( $input ) {
		$input  = is_array( $input ) ? $input : [];
		$status = (string) ( $input['status'] ?? '' );
		$ids    = is_array( $input['product_ids'] ?? null ) ? array_values( array_unique( array_map( 'intval', $input['product_ids'] ) ) ) : [];
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'status 只能是 ' . implode( '、', self::STATUSES ) . '。' );
		}
		if ( [] === $ids || count( $ids ) > self::MAX_IDS ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'product_ids 要有 1～' . self::MAX_IDS . ' 個商品 ID。' );
		}
		$items = [];
		$bad   = [];
		$vars  = [];
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, [ 'product', 'product_variation' ], true ) || 'auto-draft' === $post->post_status ) {
				$bad[] = '#' . $id;
				continue;
			}
			if ( 'product_variation' === $post->post_type ) {
				$vars[] = '#' . $id;
				continue;
			}
			$product = wc_get_product( $id );
			$items[] = [
				'id'     => $id,
				'name'   => mb_substr( (string) $post->post_title, 0, 60 ),
				'sku'    => $product instanceof \WC_Product ? (string) $product->get_sku( 'edit' ) : '',
				'before' => (string) $post->post_status,
				'change' => $post->post_status !== $status,
			];
		}
		if ( [] !== $bad ) {
			return new \WP_Error( 'ys_mcp_not_found', '找不到這些商品：' . implode( '、', array_slice( $bad, 0, 30 ) ) . '。', [ 'status' => 404 ] );
		}
		if ( [] !== $vars ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '這些是變體，不是商品：' . implode( '、', array_slice( $vars, 0, 30 ) ) . '（變體的啟用與停用用 woocommerce-products-import 的 variations.enabled）。' );
		}
		return [
			'status' => $status,
			'items'  => $items,
		];
	}
}
