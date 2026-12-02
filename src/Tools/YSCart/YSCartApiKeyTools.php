<?php
/**
 * yscart：ERP／POS API 金鑰（YS CART 3.0.2.1）只讀列出中繼資料
 *
 * 只有一支工具 api-keys-list：經 YS CART 後台 REST GET /admin/api-keys（YSApiKeyAdminController::list_keys，
 * 權限照 YSAdminRestAuth::permission_admin；資料表還沒就緒回 503、金鑰表讀不到回 503，都照實回報）。
 * YS CART 的列表本身就不含 secret、salt、指紋、master 值（YSApiKeyService::public_row()）；這裡再收一層白名單：
 * - 來源規則（IP、網段）只回筆數與有沒有測試白名單，不回內容；最後使用的來源 IP 不回。
 * - 站台鎖只回狀態、環境與時間，master 只回可不可用與檢查結果。
 *
 * 不提供（秘密類，YS MCP 一律不做）：建立、輪替（兩者都會回 secret）、暫停、恢復、撤銷、改權限範圍、改名、改來源、
 * 站台重新鎖定與確認複製站。REST 通道也把 /admin/api-keys、/admin/site-lock 列入封鎖（YSRestRoutes::BLOCKED_PREFIXES）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartApiKeyTools {

	/** YS CART 的金鑰管理頁（商店設定 → 整合 → ERP／POS API 金鑰）。 */
	public const PAGE = 'ys-ec-api-keys';

	/** 金鑰列可以回的欄位（其他一律不回）。 */
	private const KEY_FIELDS = [
		'key_id',
		'name',
		'scopes',
		'status',
		'effective_status',
		'suspended_reason',
		'wrong_source_streak',
		'has_test_allowlist',
		'rate_limit_per_min',
		'expires_at',
		'grace_until',
		'replaced_by',
		'last_rotated_at',
		'created_by',
		'created_at',
		'revoked_by',
		'revoked_at',
		'suspended_at',
		'last_used_at',
	];

	/** 這個站的 YS CART 有沒有 ERP／POS API 金鑰（類別在才註冊工具；3.0.2 已內含，資料表就緒前列表回 503）。 */
	public static function available(): bool {
		return class_exists( '\YangSheep\Ecommerce\Security\Api\YSApiKeyService' ) && class_exists( '\YangSheep\Ecommerce\Api\Admin\YSApiKeyAdminController' );
	}

	/**
	 * 權限：manage_options＋金鑰管理頁看得到。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can( $input = null ) {
		unset( $input );
		return YSCartEnv::can( self::PAGE, '讀取 ERP／POS API 金鑰清單' );
	}

	/**
	 * 列出金鑰（只有中繼資料）。
	 *
	 * @param mixed $input 輸入（status：只列某個實際狀態）。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$res   = YSCartRest::call( 'GET', '/admin/api-keys' );
		if ( ! $res['ok'] ) {
			if ( 503 === $res['status'] ) {
				return new \WP_Error( 'ys_mcp_yscart_not_ready', 'YS CART 回報 ERP／POS API 的資料表還沒就緒或暫時讀不到（' . ( '' !== $res['message'] ? $res['message'] : $res['code'] ) . '）。這不是 YS MCP 的權限問題；請網站管理員到「商店設定 → 系統 → 升級就緒」或金鑰管理頁查看。' );
			}
			return YSCartRest::error( $res, '讀取 API 金鑰清單' );
		}
		$data   = is_array( $res['data'] ) ? $res['data'] : [];
		$filter = sanitize_key( (string) ( $input['status'] ?? '' ) );
		$keys   = [];
		foreach ( (array) ( $data['keys'] ?? [] ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$one = self::public_key( $row );
			if ( '' !== $filter && $filter !== (string) ( $one['effective_status'] ?? $one['status'] ?? '' ) ) {
				continue;
			}
			$keys[] = $one;
		}
		return [
			'keys'      => $keys,
			'count'     => count( $keys ),
			'site_lock' => self::pick( (array) ( $data['site_lock'] ?? [] ), [ 'state', 'environment', 'locked_at', 'detected_at' ] ),
			'master'    => self::pick( (array) ( $data['master'] ?? [] ), [ 'available', 'check', 'private_dir_public' ] ),
			'scopes'    => self::scope_names( $data['scopes'] ?? [] ),
			'note'      => '只有中繼資料：secret 只在 YS CART 後台建立或輪替時顯示一次，YS MCP 讀不到也不會產生；來源規則只回筆數。建立、輪替、暫停、恢復、撤銷、改範圍或來源，請網站管理員到「商店設定 → 整合 → ERP／POS API 金鑰」操作。',
		];
	}

	/**
	 * 一列金鑰 → 可以回的中繼資料（純函式）。
	 *
	 * @param array<string, mixed> $row YSApiKeyService::public_row()。
	 * @return array<string, mixed>
	 */
	public static function public_key( array $row ): array {
		$out = [];
		foreach ( self::KEY_FIELDS as $field ) {
			if ( array_key_exists( $field, $row ) ) {
				$value         = $row[ $field ];
				$out[ $field ] = is_scalar( $value ) || null === $value ? $value : ( 'scopes' === $field ? array_values( array_filter( (array) $value, 'is_scalar' ) ) : null );
			}
		}
		$out['source_rule_count'] = is_array( $row['source_rules'] ?? null ) ? count( $row['source_rules'] ) : 0;
		return $out;
	}

	/**
	 * 只取這幾個純量欄位。
	 *
	 * @param array<string, mixed> $row    資料。
	 * @param string[]             $fields 欄位。
	 * @return array<string, mixed>
	 */
	private static function pick( array $row, array $fields ): array {
		$out = [];
		foreach ( $fields as $field ) {
			if ( array_key_exists( $field, $row ) && ( is_scalar( $row[ $field ] ) || null === $row[ $field ] ) ) {
				$out[ $field ] = $row[ $field ];
			}
		}
		return $out;
	}

	/**
	 * 權限範圍的代碼與名稱（YSApiScopeRegistry::all() 的形狀不固定時只回代碼）。
	 *
	 * @param mixed $scopes 範圍。
	 * @return array<int, array{scope: string, label: string}>
	 */
	private static function scope_names( $scopes ): array {
		$out = [];
		foreach ( (array) $scopes as $key => $value ) {
			$code  = is_string( $key ) ? $key : ( is_array( $value ) && is_scalar( $value['scope'] ?? null ) ? (string) $value['scope'] : ( is_scalar( $value ) ? (string) $value : '' ) );
			$label = is_array( $value ) && is_scalar( $value['label'] ?? null ) ? (string) $value['label'] : ( is_string( $value ) && is_string( $key ) ? $value : '' );
			if ( '' !== $code ) {
				$out[] = [
					'scope' => mb_substr( $code, 0, 80 ),
					'label' => mb_substr( $label, 0, 120 ),
				];
			}
			if ( count( $out ) >= 60 ) {
				break;
			}
		}
		return $out;
	}
}
