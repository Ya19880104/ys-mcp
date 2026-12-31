<?php
/**
 * JSON-RPC 2.0 分派：initialize、ping、tools/*、prompts/*、resources/*
 *
 * 通知（沒有 id）與客戶端送來的回應不回應任何東西（HTTP 202）。
 * 處理過程拋出的例外一律變成 -32603，不回傳例外內容（路徑、SQL 只寫進 PHP error_log）。
 *
 * @package YangSheep\MCP\Server
 */

namespace YangSheep\MCP\Server;

use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Guides\YSGuideRepository;
use YangSheep\MCP\I18n\YSI18n;
use YangSheep\MCP\Tools\Modules\YSModuleMemory;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\Skills\YSSkillRepository;

defined( 'ABSPATH' ) || exit;

final class YSMcpServer {

	/**
	 * 分派一則訊息。
	 *
	 * @param mixed $message 解碼後的 JSON。
	 * @return array<string, mixed>|null 回應；通知與客戶端回應時為 null。
	 */
	public static function dispatch( $message ): ?array {
		if ( ! is_array( $message ) || '2.0' !== ( $message['jsonrpc'] ?? null ) ) {
			return YSProtocol::error( null, YSProtocol::INVALID_REQUEST, 'Invalid Request：需要 JSON-RPC 2.0 物件。' );
		}

		$has_id = array_key_exists( 'id', $message );
		$id     = $has_id ? $message['id'] : null;
		if ( $has_id && ! ( is_string( $id ) || is_int( $id ) ) ) {
			return YSProtocol::error( null, YSProtocol::INVALID_REQUEST, 'Invalid Request：id 必須是字串或整數。' );
		}

		// 客戶端回給伺服器的 result／error：我們不發請求給客戶端，直接收下。
		if ( ! isset( $message['method'] ) ) {
			if ( $has_id && ( array_key_exists( 'result', $message ) || array_key_exists( 'error', $message ) ) ) {
				return null;
			}
			return YSProtocol::error( $id, YSProtocol::INVALID_REQUEST, 'Invalid Request：缺少 method。' );
		}
		if ( ! is_string( $message['method'] ) ) {
			return YSProtocol::error( $id, YSProtocol::INVALID_REQUEST, 'Invalid Request：method 必須是字串。' );
		}

		// 通知不回應。
		if ( ! $has_id ) {
			return null;
		}

		$method = $message['method'];
		$params = isset( $message['params'] ) && is_array( $message['params'] ) ? $message['params'] : [];

		// 1.7.0：記下哪些模組在 AI 連線時沒有收到註冊，後台「模組註冊」才看得到。記不成不影響這次的回應。
		try {
			YSModuleMemory::note_connection();
		} catch ( \Throwable $e ) {
			error_log( '[YS MCP] 模組註冊的連線狀態沒有記下來：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}

		try {
			switch ( $method ) {
				case 'initialize':
					return YSProtocol::result( $id, self::initialize( $params ) );
				case 'ping':
					return YSProtocol::result( $id, new \stdClass() );
				case 'tools/list':
					return YSProtocol::result( $id, [ 'tools' => YSToolCatalog::list_tools() ] );
				case 'tools/call':
					return YSToolCaller::call( $id, $params );
				case 'prompts/list':
					return YSProtocol::result( $id, [ 'prompts' => self::prompts_list() ] );
				case 'prompts/get':
					return self::prompts_get( $id, $params );
				case 'resources/list':
					return YSProtocol::result( $id, [ 'resources' => self::resources_list() ] );
				case 'resources/templates/list':
					return YSProtocol::result( $id, [ 'resourceTemplates' => [] ] );
				case 'resources/read':
					return self::resources_read( $id, $params );
			}
			return YSProtocol::error( $id, YSProtocol::METHOD_NOT_FOUND, 'Method not found：' . mb_substr( $method, 0, 100 ) );
		} catch ( \Throwable $e ) {
			error_log( 'YS MCP：' . mb_substr( $method, 0, 100 ) . ' 處理失敗 ' . get_class( $e ) . '：' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return YSProtocol::error( $id, YSProtocol::INTERNAL_ERROR, 'Internal error：伺服器處理失敗，詳細內容已記錄在網站的錯誤紀錄。' );
		}
	}

	/**
	 * initialize：協商版本、宣告能力。
	 *
	 * @param array<string, mixed> $params params。
	 * @return array<string, mixed>
	 */
	private static function initialize( array $params ): array {
		return [
			'protocolVersion' => YSProtocol::negotiate( $params['protocolVersion'] ?? null ),
			'capabilities'    => [
				'tools'     => [ 'listChanged' => false ],
				'prompts'   => [ 'listChanged' => false ],
				'resources' => [
					'subscribe'   => false,
					'listChanged' => false,
				],
			],
			'serverInfo'      => [
				'name'    => 'ys-mcp',
				'title'   => sprintf( YSI18n::ai( 'YS MCP（%s）' ), wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ),
				'version' => YS_MCP_VERSION,
			],
			'instructions'    => YSI18n::ai_sentences(
				[
					sprintf( YSI18n::ai( '這是 WordPress 網站「%1$s」的 YS MCP 伺服器，目前連線的代理是「%2$s」。' ), wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ), YSRequestContext::agent_name() ),
					YSI18n::ai( '開始前先讀 site-overview 指引（prompts、resources 或工具 ys-mcp__guide-get 都可以）。' ),
					YSGuideRepository::starter_instructions( YSRequestContext::grants() ),
					YSI18n::ai( '只能使用 tools/list 列出的工具；需要核准的工具第一次呼叫會回傳核准單號，等管理員核准後用相同參數加上 _ys_approval_id 重送。' ),
					YSI18n::ai( '破壞性操作執行前先向使用者確認。' ),
					self::backup_instructions(),
					// 1.8.0：工具執行時的訊息只有中文，非中文網站請 AI 用使用者的語言轉述。
					'zh' === YSI18n::ai_language() ? '' : YSI18n::ai( '工具執行時的訊息可能是繁體中文，請一律用使用者的語言回覆。' ),
				]
			)
				. self::modules_instructions()
				. self::skills_instructions(),
		];
	}

	/**
	 * initialize 附的備份提示（1.1.0）：UpdraftPlus 啟用時提醒 AI 大量或破壞性修改前可以先備份資料庫；出錯不影響連線。
	 */
	private static function backup_instructions(): string {
		try {
			if ( ! \YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftEnv::active() ) {
				return '';
			}
			return sprintf(
				YSI18n::ai( '做大量或破壞性修改前，可以先叫 %1$s 用 UpdraftPlus 備份資料庫（要有授權，預設要核准），用 %2$s 查到完成再開始改。' ),
				\YangSheep\MCP\Tools\YSAbilityPolicy::tool_name( 'ys-mcp/updraftplus-backup-db' ),
				\YangSheep\MCP\Tools\YSAbilityPolicy::tool_name( 'ys-mcp/updraftplus-job-status' )
			);
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * initialize 附的自建模組清單（0.4.0-beta.1）：這個連線有模組工具（ys-mcp/module-*）的授權才附，最多 10 個
	 * （YSModuleRegistry::module_hint）；出錯不影響連線。讓 AI 一開始就知道網站有自己的區塊，寫內容時先用。
	 * 沒有模組工具時（0.4.0-beta.2）只附 missing_grant_hint：有幾個模組、請管理員補勾哪一組，不列名稱。
	 */
	private static function modules_instructions(): string {
		try {
			$has = false;
			// 用 tools/list 實際會列出的工具判斷（已過授權、權限上限與綁定帳號的 WP 權限），不只看授權。
			foreach ( YSToolCatalog::exposed() as $entry ) {
				$name = $entry['ability'] instanceof \WP_Ability ? $entry['ability']->get_name() : '';
				if ( 0 === strpos( $name, 'ys-mcp/module-' ) ) {
					$has = true;
					break;
				}
			}
			$mods = YSModuleRegistry::summaries();
			// 沒授權模組工具：只提示有幾個模組與怎麼補授權（0.4.0-beta.2），不列名稱。
			$text = $has ? YSModuleRegistry::module_hint( $mods ) : YSModuleRegistry::missing_grant_hint( count( $mods ) );
		} catch ( \Throwable $e ) {
			unset( $e );
			$text = '';
		}
		return '' !== $text ? "\n\n" . $text : '';
	}

	/**
	 * initialize 附的站方說明（SKILLS，0.3.0-beta.1）：整站通用的 name＋description，有 skill-get 授權才附；出錯不影響連線。
	 */
	private static function skills_instructions(): string {
		try {
			$text = YSSkillRepository::initialize_text( YSRequestContext::grants() );
		} catch ( \Throwable $e ) {
			unset( $e );
			$text = '';
		}
		return '' !== $text ? "\n\n" . $text : '';
	}

	/** @return array<int, array<string, mixed>> */
	private static function prompts_list(): array {
		$out = [];
		foreach ( YSGuideRepository::available() as $slug => $meta ) {
			$out[] = [
				'name'        => 'guide-' . $slug,
				'title'       => $meta['title'],
				'description' => $meta['description'],
				'arguments'   => [],
			];
		}
		return $out;
	}

	/**
	 * prompts/get。
	 *
	 * @param mixed                $id     JSON-RPC id。
	 * @param array<string, mixed> $params params。
	 * @return array<string, mixed>
	 */
	private static function prompts_get( $id, array $params ): array {
		$name = isset( $params['name'] ) && is_string( $params['name'] ) ? $params['name'] : '';
		$slug = 0 === strpos( $name, 'guide-' ) ? substr( $name, 6 ) : '';
		$text = '' !== $slug ? YSGuideRepository::get( $slug ) : null;
		if ( null === $text ) {
			return YSProtocol::error( $id, YSProtocol::INVALID_PARAMS, '找不到這個 prompt：' . mb_substr( $name, 0, 100 ) );
		}
		$meta = YSGuideRepository::available()[ $slug ];
		return YSProtocol::result(
			$id,
			[
				'description' => $meta['description'],
				'messages'    => [
					[
						'role'    => 'user',
						'content' => [
							'type' => 'text',
							'text' => $text,
						],
					],
				],
			]
		);
	}

	/** @return array<int, array<string, mixed>> */
	private static function resources_list(): array {
		$out = [];
		foreach ( YSGuideRepository::available() as $slug => $meta ) {
			$out[] = [
				'uri'         => YSGuideRepository::URI_PREFIX . $slug,
				'name'        => $slug,
				'title'       => $meta['title'],
				'description' => $meta['description'],
				'mimeType'    => 'text/markdown',
			];
		}
		return $out;
	}

	/**
	 * resources/read。
	 *
	 * @param mixed                $id     JSON-RPC id。
	 * @param array<string, mixed> $params params。
	 * @return array<string, mixed>
	 */
	private static function resources_read( $id, array $params ): array {
		$uri  = isset( $params['uri'] ) && is_string( $params['uri'] ) ? $params['uri'] : '';
		$slug = YSGuideRepository::slug_from_uri( $uri );
		$text = '' !== $slug ? YSGuideRepository::get( $slug ) : null;
		if ( null === $text ) {
			// MCP 規格：找不到資源用 -32002；我們的 -32002 是來源不允許，這裡照規格回 invalid params。
			return YSProtocol::error( $id, YSProtocol::INVALID_PARAMS, '找不到這個資源：' . mb_substr( $uri, 0, 200 ) );
		}
		return YSProtocol::result(
			$id,
			[
				'contents' => [
					[
						'uri'      => $uri,
						'mimeType' => 'text/markdown',
						'text'     => $text,
					],
				],
			]
		);
	}
}
