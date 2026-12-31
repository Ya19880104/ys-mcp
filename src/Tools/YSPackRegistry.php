<?php
/**
 * 工具包註冊：把各包的工具註冊成 WP Abilities
 *
 * 只有依賴外掛存在的包才註冊（類別與 ability 都不出現）。本外掛的 ability 一律
 * show_in_rest=false、public=false：只能經 MCP 端點（有授權、核准、稽核）呼叫，不從 wp-abilities/v1 REST 開放。
 *
 * @package YangSheep\MCP\Tools
 */

namespace YangSheep\MCP\Tools;

use YangSheep\MCP\Tools\Core\YSCorePack;
use YangSheep\MCP\Tools\GreenShift\YSGreenShiftPack;
use YangSheep\MCP\Tools\RankMath\YSRankMathPack;
use YangSheep\MCP\Tools\YSComponents\YSComponentsPack;
use YangSheep\MCP\Tools\Elementor\YSElementorPack;
use YangSheep\MCP\Tools\WooCommerce\YSWooCommercePack;
use YangSheep\MCP\Tools\YSCart\YSCartPack;
use YangSheep\MCP\Tools\YSMenu\YSMenuPack;

use YangSheep\MCP\I18n\YSI18n;

defined( 'ABSPATH' ) || exit;

final class YSPackRegistry {

	/** 內建的工具包（P3 在這裡加）。 */
	public const DEFAULT_PACKS = [
		YSCorePack::class,
		YSGreenShiftPack::class,
		YSRankMathPack::class,
		YSComponentsPack::class,
		\YangSheep\MCP\Tools\Multilingual\YSMultilingualPack::class,
		YSWooCommercePack::class,
		YSElementorPack::class,
		YSCartPack::class,
		YSMenuPack::class,
		\YangSheep\MCP\Tools\Modules\YSModulesPack::class,
		\YangSheep\MCP\Tools\Blocksy\YSBlocksyPack::class, // 0.2.0-beta.3：Blocksy 主題（唯讀）。
		\YangSheep\MCP\Tools\Content\YSContentPack::class, // 0.3.0-beta.1：結構化內容（有宣告內容模型時才註冊）。
		\YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftPack::class, // 1.1.0：UpdraftPlus 備份（啟用時才註冊）。
		\YangSheep\MCP\Tools\JetEngine\YSJetEnginePack::class, // 1.4.0：JetEngine（啟用時才註冊）。
		\YangSheep\MCP\Tools\YSCache\YSCachePack::class, // 1.6.0：YS CACHE 的設定（啟用時才註冊）。
	];

	/** 授權頁裡自建模組的第三方 ability 群組前綴（ys-module:<模組代稱>）。 */
	public const MODULE_GROUP_PREFIX = 'ys-module:';

	/** 0.4.0-beta.1：官方 ability 的群組前綴（ys-official:<來源>）。 */
	public const OFFICIAL_GROUP_PREFIX = 'ys-official:';

	/** 0.4.0-beta.1：官方 ability 的命名空間 => [群組鍵, 群組標題]。WooCommerce 擴充用自己的命名空間，不算在這裡。 */
	public const OFFICIAL_GROUPS = [
		'core/'        => [ 'ys-official:wordpress', 'WordPress 官方能力' ],
		'woocommerce/' => [ 'ys-official:woocommerce', 'WooCommerce 官方能力' ],
		// 1.2.0：Elementor 4.4 起開 MCP 時註冊的 elementor/ ability（跟本外掛的「YS MCP：Elementor」工具包分開）。
		'elementor/'   => [ 'ys-official:elementor', 'Elementor 官方能力' ],
	];

	/** @var array<string, YSAbstractPack>|null slug => 工具包。 */
	private static ?array $packs = null;

	/** @var array<string, string> ability 名稱 => 工具包 slug。 */
	private static array $ability_pack = [];

	/**
	 * 全部工具包（含依賴不在的）。
	 *
	 * @return array<string, YSAbstractPack>
	 */
	public static function packs(): array {
		if ( null !== self::$packs ) {
			return self::$packs;
		}
		/**
		 * 工具包類別清單。類別必須繼承 YSAbstractPack。
		 *
		 * @param string[] $classes 類別名稱。
		 */
		$classes = (array) apply_filters( 'ys_mcp_packs', self::DEFAULT_PACKS );
		$packs   = [];
		foreach ( $classes as $class ) {
			if ( is_string( $class ) && class_exists( $class ) && is_subclass_of( $class, YSAbstractPack::class ) ) {
				$pack = new $class();
				$slug = $pack->slug();
				if ( preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug ) && ! isset( $packs[ $slug ] ) ) {
					$packs[ $slug ] = $pack;
				}
			}
		}
		self::$packs = $packs;
		return $packs;
	}

	/**
	 * 依賴存在的工具包。
	 *
	 * @return array<string, YSAbstractPack>
	 */
	public static function active_packs(): array {
		return array_filter( self::packs(), static fn( YSAbstractPack $p ): bool => $p->dependency() );
	}

	/** wp_abilities_api_categories_init：註冊各包的類別。 */
	public static function register_categories(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		foreach ( self::active_packs() as $pack ) {
			wp_register_ability_category(
				$pack->category(),
				[
					'label'       => 'YS MCP' . YSI18n::colon() . YSI18n::label( $pack->label() ),
					'description' => '' !== $pack->description() ? YSI18n::describe( $pack->description() ) : 'YS MCP' . YSI18n::colon() . YSI18n::label( $pack->label() ),
				]
			);
			foreach ( self::sub_categories( $pack ) as $slug => $label ) {
				wp_register_ability_category(
					$slug,
					[
						'label'       => 'YS MCP' . YSI18n::colon() . YSI18n::label( $label ),
						'description' => 'YS MCP' . YSI18n::colon() . YSI18n::label( $pack->label() ) . ' / ' . YSI18n::label( $label ),
					]
				);
			}
		}
	}

	/**
	 * 工具包宣告的子類別（只收以包的類別加「-」開頭、格式正確的）。
	 *
	 * @param YSAbstractPack $pack 工具包。
	 * @return array<string, string>
	 */
	public static function sub_categories( YSAbstractPack $pack ): array {
		$out  = [];
		$base = $pack->category() . '-';
		foreach ( $pack->categories() as $slug => $label ) {
			$slug = (string) $slug;
			if ( 0 === strpos( $slug, $base ) && preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug ) ) {
				$out[ $slug ] = (string) $label;
			}
		}
		return $out;
	}

	/** wp_abilities_api_init：註冊各包的工具。 */
	public static function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		foreach ( self::active_packs() as $slug => $pack ) {
			$subs = self::sub_categories( $pack );
			foreach ( $pack->abilities() as $action => $def ) {
				$name = $pack->ability_name( (string) $action );
				$risk = (string) ( $def['risk'] ?? YSAbilityPolicy::RISK_DESTRUCTIVE );
				if ( ! isset( YSAbilityPolicy::RISK_LABELS[ $risk ] ) ) {
					$risk = YSAbilityPolicy::RISK_DESTRUCTIVE;
				}
				$args = [
					'label'               => YSI18n::label( (string) $def['label'] ),
					'description'         => YSI18n::describe( (string) $def['description'] ),
					'category'            => isset( $def['category'] ) && isset( $subs[ (string) $def['category'] ] ) ? (string) $def['category'] : $pack->category(),
					'execute_callback'    => $def['execute'],
					'permission_callback' => $def['permission'],
					'meta'                => [
						'annotations'        => [
							'readonly'    => YSAbilityPolicy::RISK_READ === $risk,
							'destructive' => YSAbilityPolicy::RISK_DESTRUCTIVE === $risk,
							'idempotent'  => (bool) ( $def['idempotent'] ?? ( YSAbilityPolicy::RISK_READ === $risk ) ),
						],
						'show_in_rest'       => false,
						'public'             => false,
						'ys_risk'            => $risk,
						'ys_capability'      => (string) ( $def['capability'] ?? 'manage_options' ),
						'ys_pack'            => $slug,
						'ys_always_approval' => ! empty( $def['always_approval'] ),
						'ys_customer_facing' => ! empty( $def['customer_facing'] ),
						// 1.1.0：剛授權時預設要核准（不是永遠；管理員可以改成自動）。
						'ys_default_approval' => ! empty( $def['default_approval'] ),
						// 1.4.7：直接改網站設定的工具，改到任何 option 都清整站的頁面快取。
						'ys_changes_options' => ! empty( $def['changes_options'] ),
						// 1.5.0：改前的值都在核准單上、改得回去的工具，核准單不用建議先備份。
						'ys_reversible'      => ! empty( $def['reversible'] ),
					],
				];
				if ( ! empty( $def['input_schema'] ) ) {
					$args['input_schema'] = is_array( $def['input_schema'] ) ? YSI18n::schema( $def['input_schema'] ) : $def['input_schema'];
				}
				$args['meta'] += self::optional_meta( $def );
				$ability       = wp_register_ability( $name, $args );
				if ( $ability ) {
					self::$ability_pack[ $name ] = $slug;
				}
			}
		}
	}

	/**
	 * 工具定義裡選填的回呼轉成 ability meta（純函式，方便測試）：
	 * - validate → ys_validate：核准前驗證；preview → ys_preview：核准單預覽（核心經 YSAbilityPolicy::validator()／previewer() 取用）。
	 * - policy → ys_dynamic_policy：依輸入算出這次的風險與模式（例：REST 通道依路由授權）。
	 * - approval_when → ys_approval_when：依輸入判斷這一次是不是一定要核准（例：商品上架、已付款訂單改收件資料）；
	 *   回 true 時就算授權設自動也要開核准單，只會更嚴（YSToolCaller::conditional_approval）。
	 * - risk_when → ys_risk_when（1.4.0）：依輸入把風險升級，只會更嚴（例：fields-update 清空欄位、repeater 變少；
	 *   批次上架裡改既有商品的價格或規格 → destructive，只限網站管理員核准；YSToolCaller::input_escalation）。
	 * - preview_when → ys_preview_when（1.6.0）：這次呼叫是不是只預覽、什麼都不寫（例：檔案匯入的 dry_run）；回 true 時授權設
	 *   「每次核准」也不開單，在唯讀防護下執行（YSToolCaller::preview_only）。
	 * - risk_reason → ys_risk_reason（1.6.0，文字）：升級的時候核准單上寫的原因，給店家看的一句話（例「會改到已上架的商品」）。
	 *
	 * @param array<string, mixed> $def 工具定義。
	 * @return array<string, callable|string>
	 */
	public static function optional_meta( array $def ): array {
		$out = [];
		if ( isset( $def['risk_reason'] ) && is_string( $def['risk_reason'] ) && '' !== trim( $def['risk_reason'] ) ) {
			$out['ys_risk_reason'] = YSI18n::label( trim( $def['risk_reason'] ) );
		}
		foreach ( [ 'validate' => 'ys_validate', 'preview' => 'ys_preview', 'policy' => 'ys_dynamic_policy', 'approval_when' => 'ys_approval_when', 'risk_when' => 'ys_risk_when', 'preview_when' => 'ys_preview_when' ] as $key => $meta ) {
			if ( isset( $def[ $key ] ) && is_callable( $def[ $key ] ) ) {
				$out[ $meta ] = $def[ $key ];
			}
		}
		return $out;
	}

	/**
	 * filter ys_mcp_approval_preview（priority 5）：還沒有人提供預覽、而 ability 宣告了 meta.ys_preview 時呼叫它。
	 * 第三方外掛可以在預設 priority 10 用同一個 filter 補自己 ability 的預覽，或改寫這裡的結果。
	 *
	 * @param mixed       $preview      目前的預覽。
	 * @param string      $ability_name ability 名稱。
	 * @param mixed       $input        輸入。
	 * @param \WP_Ability $ability      ability。
	 * @return mixed
	 */
	public static function approval_preview( $preview, $ability_name = '', $input = null, $ability = null ) {
		unset( $ability_name );
		if ( null !== $preview || ! $ability instanceof \WP_Ability ) {
			return $preview;
		}
		$callback = YSAbilityPolicy::previewer( $ability );
		return null === $callback ? null : $callback( $input );
	}

	/**
	 * CLI --pack 的選擇器 → ability 名稱（0.2.0-beta.3）。
	 * 收工具包代稱（core、rankmath）、包的類別（ys-mcp-core），以及子類別（core-blocks 或 wp ys-mcp tools 顯示的 ys-mcp-core-blocks）。
	 * 找不到時回 WP_Error，訊息列出可用的工具包與子類別。
	 *
	 * @param string $selector 選擇器。
	 * @return array{label: string, names: string[]}|\WP_Error
	 */
	public static function resolve_pack_selector( string $selector ) {
		$selector = strtolower( trim( $selector ) );
		$short    = 0 === strpos( $selector, 'ys-mcp-' ) ? substr( $selector, strlen( 'ys-mcp-' ) ) : $selector;
		$category = 'ys-mcp-' . $short;
		$active   = self::active_packs();
		if ( isset( $active[ $short ] ) ) {
			$pack  = $active[ $short ];
			$names = [];
			foreach ( array_keys( $pack->abilities() ) as $action ) {
				$names[] = $pack->ability_name( (string) $action );
			}
			return [
				'label' => '工具包 ' . $short,
				'names' => $names,
			];
		}
		foreach ( $active as $pack ) {
			$subs = self::sub_categories( $pack );
			if ( ! isset( $subs[ $category ] ) ) {
				continue;
			}
			$names = [];
			foreach ( $pack->abilities() as $action => $def ) {
				$cat = isset( $def['category'] ) && isset( $subs[ (string) $def['category'] ] ) ? (string) $def['category'] : $pack->category();
				if ( $cat === $category ) {
					$names[] = $pack->ability_name( (string) $action );
				}
			}
			return [
				'label' => '類別 ' . $category,
				'names' => $names,
			];
		}
		$available = [];
		foreach ( $active as $slug => $pack ) {
			$available[] = $slug;
			foreach ( array_keys( self::sub_categories( $pack ) ) as $sub ) {
				$available[] = substr( (string) $sub, strlen( 'ys-mcp-' ) );
			}
		}
		$inactive = array_diff( array_keys( self::packs() ), array_keys( $active ) );
		$message  = '找不到工具包或類別「' . mb_substr( $selector, 0, 60 ) . '」。可用的（前面可加 ys-mcp-）：' . implode( '、', $available ) . '。';
		if ( in_array( $short, $inactive, true ) ) {
			$message = '工具包「' . $short . '」的依賴（外掛或主題）沒有啟用。可用的：' . implode( '、', $available ) . '。';
		}
		return new \WP_Error( 'ys_mcp_pack_not_found', $message );
	}

	/**
	 * 本外掛的 ability 屬於哪個包（第三方回 null）。
	 *
	 * @param string $ability_name ability 名稱。
	 */
	public static function pack_for( string $ability_name ): ?YSAbstractPack {
		if ( ! YSAbilityPolicy::is_own( $ability_name ) ) {
			return null;
		}
		if ( function_exists( 'wp_get_ability' ) ) {
			$ability = wp_get_ability( $ability_name ); // 確保 Abilities API 已初始化（會觸發註冊）
			if ( $ability instanceof \WP_Ability ) {
				$slug = (string) $ability->get_meta_item( 'ys_pack', self::$ability_pack[ $ability_name ] ?? '' );
				return self::packs()[ $slug ] ?? null;
			}
		}
		return null;
	}

	/**
	 * 呼叫當下工具包依賴還在不在（第三方 ability 只要還註冊著就算在；封鎖的一律當成不在，0.4.0-beta.1）。
	 *
	 * @param string $ability_name ability 名稱。
	 */
	public static function dependency_ok( string $ability_name ): bool {
		if ( YSAbilityPolicy::is_blocked( $ability_name ) ) {
			return false;
		}
		if ( ! YSAbilityPolicy::is_own( $ability_name ) ) {
			return function_exists( 'wp_get_ability' ) && wp_get_ability( $ability_name ) instanceof \WP_Ability;
		}
		$pack = self::pack_for( $ability_name );
		return null !== $pack && $pack->dependency();
	}

	/**
	 * 所有已註冊的 ability（授權頁用），依類別分組。封鎖的不列（0.4.0-beta.1）。
	 *
	 * @return array<string, \WP_Ability[]>
	 */
	public static function abilities_by_category(): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return [];
		}
		$out = [];
		foreach ( wp_get_abilities() as $ability ) {
			if ( YSAbilityPolicy::is_blocked( $ability->get_name() ) ) {
				continue;
			}
			// 自建模組註冊的 ability 歸在模組名下（ys-module:<代稱>）。
			$module = '';
			try {
				$module = \YangSheep\MCP\Tools\Modules\YSModuleRegistry::module_of_ability( $ability->get_name() );
			} catch ( \Throwable $e ) {
				$module = '';
			}
			$group = '' !== $module ? self::MODULE_GROUP_PREFIX . $module : self::official_group( $ability->get_name() );
			$out[ '' !== $group ? $group : $ability->get_category() ][] = $ability;
		}
		ksort( $out );
		// 本外掛的類別排前面，其次自建模組、官方（WordPress 核心、WooCommerce、Elementor），再來其他第三方。
		uksort(
			$out,
			static function ( $a, $b ) {
				$rank = static fn( string $c ): int => 0 === strpos( $c, 'ys-mcp-' ) ? 0 : ( 0 === strpos( $c, self::MODULE_GROUP_PREFIX ) ? 1 : ( 0 === strpos( $c, self::OFFICIAL_GROUP_PREFIX ) ? 2 : 3 ) );
				return $rank( (string) $a ) <=> $rank( (string) $b ) ?: strcmp( (string) $a, (string) $b );
			}
		);
		return $out;
	}

	/**
	 * 0.4.0-beta.1：官方 ability 的群組鍵（OFFICIAL_GROUPS；不是官方的回空字串）。
	 *
	 * @param string $ability_name ability 名稱。
	 */
	public static function official_group( string $ability_name ): string {
		foreach ( self::OFFICIAL_GROUPS as $ns => $group ) {
			if ( 0 === strpos( $ability_name, $ns ) ) {
				return $group[0];
			}
		}
		return '';
	}

	/**
	 * 授權頁群組的標題：自建模組群組是「自建模組：<模組名>」，官方群組是「WordPress 官方能力」「WooCommerce 官方能力」「Elementor 官方能力」，
	 * 其他用 ability 類別的 label。
	 *
	 * @param string $category 群組鍵（類別代稱、ys-module:<代稱> 或 ys-official:<來源>）。
	 */
	public static function category_label( string $category ): string {
		foreach ( self::OFFICIAL_GROUPS as $group ) {
			if ( $group[0] === $category ) {
				return sprintf( __( '%s 官方能力', 'ys-mcp' ), str_replace( ' 官方能力', '', $group[1] ) );
			}
		}
		if ( 0 === strpos( $category, self::MODULE_GROUP_PREFIX ) ) {
			$slug = substr( $category, strlen( self::MODULE_GROUP_PREFIX ) );
			$info = null;
			try {
				$info = \YangSheep\MCP\Tools\Modules\YSModuleRegistry::info( $slug );
			} catch ( \Throwable $e ) {
				$info = null;
			}
			$name = is_array( $info ) ? \YangSheep\MCP\Tools\Modules\YSModuleDetector::display_name( $info ) : '';
			/* translators: %s: 模組名稱 */
			return sprintf( __( '自建模組：%s', 'ys-mcp' ), '' !== $name ? sprintf( __( '%1$s（%2$s）', 'ys-mcp' ), $name, $slug ) : $slug );
		}
		$object = function_exists( 'wp_get_ability_category' ) ? wp_get_ability_category( $category ) : null;
		return $object ? (string) $object->get_label() : $category;
	}
}
