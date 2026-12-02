<?php
/**
 * MCP／JSON-RPC 常數與回應組裝
 *
 * @package YangSheep\MCP\Server
 */

namespace YangSheep\MCP\Server;

defined( 'ABSPATH' ) || exit;

final class YSProtocol {

	/** 支援的 MCP 協定版本（新的在前）。 */
	public const VERSIONS = [ '2025-11-25', '2025-06-18' ];

	/** 輸入上限（bytes）。 */
	public const MAX_INPUT_BYTES = 1048576;

	public const PARSE_ERROR      = -32700;
	public const INVALID_REQUEST  = -32600;
	public const METHOD_NOT_FOUND = -32601;
	public const INVALID_PARAMS   = -32602;
	public const INTERNAL_ERROR   = -32603;

	/** 伺服器自訂：未授權、來源不允許、協定版本不支援、太大。 */
	public const UNAUTHORIZED     = -32001;
	public const FORBIDDEN_ORIGIN = -32002;
	public const BAD_PROTOCOL     = -32003;
	public const TOO_LARGE        = -32004;

	/**
	 * initialize 的版本協商：客戶端要的有支援就用它，否則回我們最新的。
	 *
	 * @param mixed $requested 客戶端要求的版本。
	 */
	public static function negotiate( $requested ): string {
		return is_string( $requested ) && in_array( $requested, self::VERSIONS, true ) ? $requested : self::VERSIONS[0];
	}

	/**
	 * 成功回應。
	 *
	 * @param mixed $id     JSON-RPC id。
	 * @param mixed $result 結果。
	 * @return array<string, mixed>
	 */
	public static function result( $id, $result ): array {
		return [
			'jsonrpc' => '2.0',
			'id'      => $id,
			'result'  => $result,
		];
	}

	/**
	 * 錯誤回應。
	 *
	 * @param mixed  $id      JSON-RPC id。
	 * @param int    $code    錯誤碼。
	 * @param string $message 訊息。
	 * @return array<string, mixed>
	 */
	public static function error( $id, int $code, string $message ): array {
		return [
			'jsonrpc' => '2.0',
			'id'      => $id,
			'error'   => [
				'code'    => $code,
				'message' => $message,
			],
		];
	}

	/**
	 * 工具結果（tools/call）。
	 *
	 * @param string     $text       給模型看的文字。
	 * @param bool       $is_error   是不是錯誤（拒絕、待核准、失敗都算，讓 AI 讀訊息轉告使用者）。
	 * @param mixed|null $structured 結構化結果（關聯陣列時才帶）。
	 * @return array<string, mixed>
	 */
	public static function tool_result( string $text, bool $is_error, $structured = null ): array {
		$out = [
			'content' => [
				[
					'type' => 'text',
					'text' => $text,
				],
			],
			'isError' => $is_error,
		];
		if ( is_array( $structured ) && [] !== $structured && ! \YangSheep\MCP\Security\YSCanonicalJson::is_list( $structured ) ) {
			$out['structuredContent'] = $structured;
		}
		return $out;
	}

	/**
	 * 0.3.0-beta.10：工具錯誤（tools/call 的拒絕、待核准、失敗；YSToolCaller 每個錯誤出口都走這裡）。
	 *
	 * 格式（README「錯誤回應」一節）：
	 * - isError: true
	 * - content[0]：給模型看的訊息（跟以前一樣）
	 * - content[1]：精簡 JSON {"code":…,"details":[…],"approval_id":…}（不重複訊息；MCP 規格建議有 structuredContent 時
	 *   也在文字裡放序列化 JSON，給只讀文字的客戶端）
	 * - structuredContent：{"code":…,"message":…,"details":[…],"approval_id":…}（details、approval_id 沒有就不帶）
	 *
	 * 本外掛的 tools/list 沒有宣告 outputSchema（MCP 2025-11-25：有 outputSchema 時 structuredContent 必須符合它，
	 * TS SDK 也只在有 outputSchema 時驗證）。以後要宣告 outputSchema，錯誤的結構化資料要改放 _meta，不然會不符合。
	 *
	 * @param string                           $text    訊息（呼叫端已經清理過）。
	 * @param string                           $code    錯誤代碼。
	 * @param array<int, array<string, mixed>> $details 細節（呼叫端已經清理過；最多 20 項）。
	 * @param array<string, mixed>             $extra   其他欄位（approval_id）。
	 * @return array<string, mixed>
	 */
	public static function tool_error( string $text, string $code, array $details = [], array $extra = [] ): array {
		// 0.3.0-beta.11：code 只收 ^[a-z0-9_]{1,64}$（WP_Error 的 code 可能來自其他外掛、REST 回應，原樣放進 structuredContent
		// 會把任意字串交給 AI 當成機器可讀的代碼）；不符的（含空字串）一律換成 ys_mcp_error。
		$meta = [ 'code' => 1 === preg_match( '/^[a-z0-9_]{1,64}$/D', $code ) ? $code : 'ys_mcp_error' ];
		if ( [] !== $details ) {
			$meta['details'] = array_values( $details );
		}
		foreach ( $extra as $k => $v ) {
			if ( null !== $v && '' !== $v && 0 !== $v ) {
				$meta[ (string) $k ] = $v;
			}
		}
		$out                      = self::tool_result( $text, true );
		$out['content'][]         = [
			'type' => 'text',
			'text' => (string) wp_json_encode( $meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ),
		];
		$out['structuredContent'] = [ 'code' => $meta['code'], 'message' => $text ] + $meta;
		return $out;
	}
}
