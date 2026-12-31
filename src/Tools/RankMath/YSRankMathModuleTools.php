<?php
/**
 * rankmath：模組清單與開關（1.3.0）
 *
 * 模組清單來自 Rank Math 的模組管理器（rank_math()->manager->modules，includes/module/class-manager.php），
 * 開關照 Rank Math 設定頁的 REST 路由（includes/rest/class-admin.php save_module）：
 *   Helper::update_modules( [ 模組 => on|off ] )（開的時候會跑 Installer::create_tables 建模組的資料表）
 *   → sitemap、llms-txt 刪掉 rewrite_rules（下一次載入重建網址規則）
 *   → do_action( 'rank_math/module_changed', 模組, 狀態 )。
 * 權限照 Rank Math：manage_options。
 *
 * 不能由 YS MCP 開關：會動 WordPress 權限的（role-manager）、要連外部帳號或服務的（analytics、content-ai、ai-visibility、seo-analysis）、
 * 整批資料操作（database-tools）、Rank Math 的內部模組（only=internal，一直載入）與它自己跳過的（only=skip）。這些照樣列出，標不可改。
 *
 * @package YangSheep\MCP\Tools\RankMath
 */

namespace YangSheep\MCP\Tools\RankMath;

use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Tools\YSCachePurger;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSRankMathModuleTools {

	/** 不能由 YS MCP 開關的模組：代稱 => 原因。 */
	public const BLOCKED = [
		'role-manager'   => '會改 WordPress 角色權限，不經 MCP。',
		'analytics'      => '要連 Google 帳號（Search Console、Analytics），不經 MCP。',
		'content-ai'     => '要連 Rank Math 帳號與外部 AI 服務，不經 MCP。',
		'ai-visibility'  => '要連 Rank Math 帳號與外部服務，不經 MCP。',
		'seo-analysis'   => '會連 Rank Math 的外部分析服務，不經 MCP。',
		'database-tools' => '整批資料操作（內部模組），不經 MCP。',
	];

	/** 模組會建的資料表（Installer::create_tables）。 */
	private const TABLES = [
		'404-monitor'  => [ 'rank_math_404_logs' ],
		'redirections' => [ 'rank_math_redirections', 'rank_math_redirections_cache' ],
		'link-counter' => [ 'rank_math_internal_links', 'rank_math_internal_meta' ],
	];

	/** 開關要重建網址規則的模組（REST save_module 的 maybe_delete_rewrite_rules）。 */
	private const REWRITE_MODULES = [ 'sitemap', 'llms-txt' ];

	/**
	 * manage_options（Rank Math 模組頁的權限）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_manage( $input = null ) {
		unset( $input );
		return YSPermission::cap( 'manage_options', '管理 Rank Math 模組' );
	}

	/**
	 * Rank Math 註冊的模組：代稱 => Module 物件。
	 *
	 * @return array<string, object>|null 模組管理器還沒建好回 null。
	 */
	private static function registered(): ?array {
		if ( ! function_exists( 'rank_math' ) || ! isset( rank_math()->manager ) ) {
			return null;
		}
		$modules = rank_math()->manager->modules ?? null;
		if ( ! is_array( $modules ) || [] === $modules ) {
			return null;
		}
		$out = [];
		foreach ( $modules as $id => $module ) {
			if ( is_object( $module ) && method_exists( $module, 'get' ) ) {
				$out[ (string) $id ] = $module;
			}
		}
		return $out;
	}

	/**
	 * 目前存的開著的模組（option rank_math_modules）。
	 *
	 * @param bool $fresh 先清快取再讀。
	 * @return string[]
	 */
	private static function stored( bool $fresh = false ): array {
		if ( $fresh ) {
			wp_cache_delete( 'rank_math_modules', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		$value = get_option( 'rank_math_modules', [] );
		return is_array( $value ) ? array_values( array_map( 'strval', $value ) ) : [];
	}

	/**
	 * hash（存的模組清單原值）。
	 *
	 * @param string[] $stored 模組清單。
	 */
	private static function hash( array $stored ): string {
		return md5( (string) wp_json_encode( array_values( $stored ) ) );
	}

	/**
	 * 這個模組能不能由 YS MCP 開關；不能回原因，可以回空字串。
	 *
	 * @param string $slug   代稱。
	 * @param object $module 模組。
	 */
	private static function block_reason( string $slug, $module ): string {
		if ( isset( self::BLOCKED[ $slug ] ) ) {
			return self::BLOCKED[ $slug ];
		}
		$only = (string) $module->get( 'only' );
		if ( 'internal' === $only ) {
			return 'Rank Math 的內部模組，一直載入，沒有開關。';
		}
		if ( 'skip' === $only ) {
			return 'Rank Math 自己依外掛自動處理的模組，沒有開關。';
		}
		return '';
	}

	/**
	 * 純文字（模組名稱與說明有 HTML 連結）。
	 *
	 * @param mixed $value 值。
	 * @param int   $max   上限。
	 */
	private static function text( $value, int $max ): string {
		$value = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( is_scalar( $value ) ? (string) $value : '' ) ) );
		return mb_substr( html_entity_decode( $value, ENT_QUOTES, 'UTF-8' ), 0, $max );
	}

	/* ───────────── modules-list ───────────── */

	/**
	 * rankmath-modules-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_modules( $input = null ) {
		unset( $input );
		$registered = self::registered();
		if ( null === $registered ) {
			return new \WP_Error( 'ys_mcp_rm_modules_unavailable', 'Rank Math 的模組管理器還沒載入，讀不到模組清單。' );
		}
		$stored = self::stored();
		$out    = [];
		foreach ( $registered as $slug => $module ) {
			$disabled = method_exists( $module, 'is_disabled' ) && $module->is_disabled();
			$block    = self::block_reason( $slug, $module );
			$only     = (string) $module->get( 'only' );
			$deps     = method_exists( $module, 'get_dependencies' ) ? array_values( array_map( 'strval', (array) $module->get_dependencies() ) ) : [];
			$row      = [
				'slug'             => $slug,
				'title'            => self::text( $module->get( 'title' ), 80 ),
				'description'      => self::text( $module->get( 'desc' ), 300 ),
				'enabled'          => 'internal' === $only ? true : ( ! $disabled && in_array( $slug, $stored, true ) ),
				'stored_on'        => in_array( $slug, $stored, true ),
				'kind'             => '' !== $only ? $only : 'module',
				'available'        => ! $disabled,
				'pro_only'         => (bool) $module->get( 'probadge' ) && ! defined( 'RANK_MATH_PRO_FILE' ),
				'requires_modules' => $deps,
				'mcp_toggleable'   => '' === $block,
				'settings_group'   => YSRankMathSettingsSchema::MODULE_GROUPS[ $slug ] ?? null,
			];
			if ( $disabled ) {
				$reason                    = self::text( $module->get( 'disabled_text' ), 200 );
				$row['unavailable_reason'] = '' !== $reason ? $reason : '這個網站沒有符合這個模組的條件（例如沒裝對應的外掛）。';
			}
			if ( '' !== $block ) {
				$row['mcp_note'] = $block;
			}
			$out[] = $row;
		}
		return [
			'modules' => $out,
			'hash'    => self::hash( $stored ),
			'note'    => 'enabled＝模組開著而且這個網站能用；stored_on＝Rank Math 記錄是開的（模組不能用時記錄開著也不會載入）。要開關用 rankmath-module-toggle（一律核准）。',
		];
	}

	/* ───────────── module-toggle ───────────── */

	/**
	 * rankmath-module-toggle 的核准前驗證（與執行共用 plan）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * rankmath-module-toggle 的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function preview( $input = null ): array {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return [
				'summary'  => __( 'Rank Math 模組開關（輸入有誤，執行時會被拒絕）', 'ys-mcp' ),
				'rows'     => [],
				'warnings' => [ mb_substr( $plan->get_error_message(), 0, YSApprovalPreview::room( YSApprovalPreview::MAX_WARNING ) ) ],
			];
		}
		$rows = [
			[
				'label' => __( '模組', 'ys-mcp' ),
				'value' => sprintf( /* translators: 1: 模組代稱 2: 模組名稱 */ __( '%1$s（%2$s）', 'ys-mcp' ), $plan['module'], $plan['title'] ),
			],
			[
				'label' => __( '狀態', 'ys-mcp' ),
				'value' => ( $plan['enable'] ? __( '關 → 開', 'ys-mcp' ) : __( '開 → 關', 'ys-mcp' ) ),
				'tone'  => $plan['tone'],
			],
		];
		if ( [] !== $plan['tables'] ) {
			$rows[] = [
				'label' => __( '資料表', 'ys-mcp' ),
				'value' => sprintf( /* translators: %s: 資料表清單 */ __( '開啟時 Rank Math 會建立（已存在就不動）：%s', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $plan['tables'] ) ),
			];
		}
		if ( $plan['rewrite'] ) {
			$rows[] = [
				'label' => __( '網址規則', 'ys-mcp' ),
				'value' => __( '照 Rank Math 的做法清掉網址規則，下一次載入重建。', 'ys-mcp' ),
			];
		}
		return [
			'summary'  => mb_substr( sprintf( $plan['enable'] ? /* translators: 1: 模組名稱 2: 模組代稱 */ __( '開啟 Rank Math 模組「%1$s」（%2$s）', 'ys-mcp' ) : /* translators: 1: 模組名稱 2: 模組代稱 */ __( '關閉 Rank Math 模組「%1$s」（%2$s）', 'ys-mcp' ), $plan['title'], $plan['module'] ), 0, YSApprovalPreview::room( YSApprovalPreview::MAX_SUMMARY ) ),
			'rows'     => $rows,
			'warnings' => array_map( static fn( string $w ): string => mb_substr( $w, 0, YSApprovalPreview::room( YSApprovalPreview::MAX_WARNING ) ), $plan['warn'] ),
		];
	}

	/**
	 * rankmath-module-toggle。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function toggle( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$module = $plan['module'];
		$state  = $plan['enable'] ? 'on' : 'off';
		$before = self::stored( true );
		if ( class_exists( '\RankMath\Helper' ) && method_exists( '\RankMath\Helper', 'update_modules' ) ) {
			\RankMath\Helper::update_modules( [ $module => $state ] );
		} else {
			return new \WP_Error( 'ys_mcp_rm_modules_unavailable', 'Rank Math 的模組管理函式不在，無法開關模組。' );
		}
		$after = self::stored( true );
		if ( in_array( $module, $after, true ) !== $plan['enable'] ) {
			update_option( 'rank_math_modules', $before );
			return new \WP_Error( 'ys_mcp_rm_module_readback_failed', $module . ' 開關後讀回不一致（可能被其他外掛改寫），已還原模組清單。' );
		}
		if ( $plan['rewrite'] ) {
			delete_option( 'rewrite_rules' );
		}
		do_action( 'rank_math/module_changed', $module, $state );
		YSCachePurger::on_site_wide( __( 'Rank Math 模組', 'ys-mcp' ) );
		$tables = [];
		if ( $plan['enable'] && [] !== $plan['tables'] && class_exists( '\RankMath\Helpers\DB' ) && method_exists( '\RankMath\Helpers\DB', 'check_table_exists' ) ) {
			foreach ( $plan['tables'] as $table ) {
				$tables[ $table ] = (bool) \RankMath\Helpers\DB::check_table_exists( $table );
			}
		}
		return [
			'message'         => '已' . ( $plan['enable'] ? '開啟' : '關閉' ) . ' Rank Math 模組「' . $plan['title'] . '」（' . $module . '）。',
			'module'          => $module,
			'enabled'         => $plan['enable'],
			'tables'          => $tables,
			'rewrite_rebuilt' => $plan['rewrite'],
			'settings_group'  => YSRankMathSettingsSchema::MODULE_GROUPS[ $module ] ?? null,
			'hash'            => self::hash( $after ),
			'warnings'        => $plan['warn'],
		];
	}

	/**
	 * 檢查輸入（驗證、預覽、執行共用；只讀）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array{module: string, title: string, enable: bool, tables: string[], rewrite: bool, tone: string, warn: string[]}|\WP_Error
	 */
	public static function plan( array $input ) {
		$registered = self::registered();
		if ( null === $registered ) {
			return new \WP_Error( 'ys_mcp_rm_modules_unavailable', 'Rank Math 的模組管理器還沒載入，讀不到模組清單。' );
		}
		$slug = is_string( $input['module'] ?? null ) ? $input['module'] : '';
		if ( ! isset( $registered[ $slug ] ) ) {
			return new \WP_Error( 'ys_mcp_rm_module_unknown', 'Rank Math 沒有「' . mb_substr( $slug, 0, 40 ) . '」這個模組。先用 rankmath-modules-list 看代稱。' );
		}
		if ( ! is_bool( $input['enabled'] ?? null ) ) {
			return new \WP_Error( 'ys_mcp_rm_module_bad_state', 'enabled 要是 true（開）或 false（關）。' );
		}
		$module = $registered[ $slug ];
		$block  = self::block_reason( $slug, $module );
		if ( '' !== $block ) {
			return new \WP_Error( 'ys_mcp_rm_module_blocked', $slug . ' 不能由 YS MCP 開關：' . $block . '請到 Rank Math 後台自己操作。' );
		}
		$stored = self::stored();
		if ( (string) ( $input['expected_hash'] ?? '' ) !== self::hash( $stored ) ) {
			return new \WP_Error( 'ys_mcp_rm_content_changed', 'content_changed：讀取之後模組清單被改過（或 expected_hash 不對）。請重新呼叫 rankmath-modules-list 拿新的 hash。' );
		}
		$enable = (bool) $input['enabled'];
		$is_on  = in_array( $slug, $stored, true );
		if ( $enable === $is_on ) {
			return new \WP_Error( 'ys_mcp_rm_module_same', $slug . ' 已經是' . ( $enable ? '開' : '關' ) . '的。' );
		}
		$title = self::text( $module->get( 'title' ), 80 );
		$warn  = [];
		$tone  = 'warning';
		if ( $enable ) {
			if ( method_exists( $module, 'is_disabled' ) && $module->is_disabled() ) {
				$reason = self::text( $module->get( 'disabled_text' ), 200 );
				return new \WP_Error( 'ys_mcp_rm_module_unavailable', $slug . ' 在這個網站不能開：' . ( '' !== $reason ? $reason : '沒有符合這個模組的條件（例如沒裝對應的外掛）。' ) );
			}
			$deps = method_exists( $module, 'get_dependencies' ) ? (array) $module->get_dependencies() : [];
			foreach ( $deps as $dep ) {
				if ( ! in_array( (string) $dep, $stored, true ) ) {
					return new \WP_Error( 'ys_mcp_rm_module_dependency', $slug . ' 要先開「' . (string) $dep . '」模組。' );
				}
			}
			if ( 'instant-indexing' === $slug ) {
				$warn[] = __( 'external_ping：Instant Indexing 開啟後，Rank Math 會在文章發布、更新、刪除時自動通知外部搜尋引擎（IndexNow：Bing、Yandex 等），並產生一把 IndexNow 金鑰。', 'ys-mcp' );
				$tone   = 'danger';
			}
			if ( 'llms-txt' === $slug ) {
				$warn[] = __( 'llms_txt：開啟後網站會多一個公開的 /llms.txt，列出文章與分類給 AI 看（內容在 rankmath-settings-get group=llms_txt 設定）。', 'ys-mcp' );
			}
		} else {
			$off = [
				'sitemap'      => __( 'sitemap_off：網站地圖（/sitemap_index.xml）會消失，搜尋引擎抓不到網站地圖。', 'ys-mcp' ),
				'redirections' => __( 'redirections_off：Rank Math 的轉址全部停止生效（資料保留，重新開啟就恢復）。', 'ys-mcp' ),
				'404-monitor'  => __( '404_off：停止記錄 404（既有紀錄保留）。', 'ys-mcp' ),
				'rich-snippet' => __( 'schema_off：結構化資料（Schema）停止輸出，可能失去搜尋結果的複合式摘要。', 'ys-mcp' ),
				'local-seo'    => __( 'local_off：在地商家與組織的結構化資料停止輸出。', 'ys-mcp' ),
				'link-counter' => __( 'link_counter_off：停止計算內部與外部連結數。', 'ys-mcp' ),
				'image-seo'    => __( 'image_seo_off：停止自動補圖片 alt、title。', 'ys-mcp' ),
				'llms-txt'     => __( 'llms_off：/llms.txt 會消失。', 'ys-mcp' ),
				'woocommerce'  => __( 'woocommerce_off：Rank Math 的 WooCommerce SEO 設定（網址、結構化資料）停止生效，商品網址可能改變。', 'ys-mcp' ),
			];
			if ( isset( $off[ $slug ] ) ) {
				$warn[] = $off[ $slug ];
			}
			if ( in_array( $slug, [ 'sitemap', 'redirections', 'rich-snippet', 'woocommerce' ], true ) ) {
				$tone = 'danger';
			}
		}
		return [
			'module'  => $slug,
			'title'   => '' !== $title ? $title : $slug,
			'enable'  => $enable,
			'tables'  => $enable ? ( self::TABLES[ $slug ] ?? [] ) : [],
			'rewrite' => in_array( $slug, self::REWRITE_MODULES, true ),
			'tone'    => $tone,
			'warn'    => $warn,
		];
	}
}
