<?php
/**
 * 這個代理看得到、叫得到的工具
 *
 * granted()：授權清單 ∩ 已註冊的 ability ∩ 工具包依賴還在。tools/call 從這裡找工具。
 * exposed()：granted() 再過一般性的能力檢查（綁定使用者有沒有 meta.ys_capability）。tools/list 只列這些。
 *
 * @package YangSheep\MCP\Server
 */

namespace YangSheep\MCP\Server;

use YangSheep\MCP\Approvals\YSPreBackup;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\I18n\YSI18n;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPackRegistry;

defined( 'ABSPATH' ) || exit;

final class YSToolCatalog {

	/** 需要核准時，AI 重送用的參數名。 */
	public const APPROVAL_ARG = '_ys_approval_id';

	/**
	 * 授權且可用的工具。
	 *
	 * @return array<string, array{ability: \WP_Ability, mode: string, risk: string}>
	 */
	public static function granted(): array {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			return [];
		}
		$out = [];
		foreach ( YSRequestContext::grants() as $name => $grant_mode ) {
			$ability = wp_get_ability( (string) $name );
			if ( ! $ability instanceof \WP_Ability || ! YSPackRegistry::dependency_ok( (string) $name ) ) {
				continue;
			}
			$risk         = YSAbilityPolicy::risk( $ability );
			$out[ $name ] = [
				'ability' => $ability,
				'risk'    => $risk,
				'mode'    => YSAbilityPolicy::effective_mode( $risk, (string) $grant_mode, YSAbilityPolicy::is_always_approval( $ability ) ),
			];
		}
		return $out;
	}

	/**
	 * tools/list 要列的工具（再過一般能力檢查）。
	 *
	 * @return array<string, array{ability: \WP_Ability, mode: string, risk: string}>
	 */
	public static function exposed(): array {
		return array_filter(
			self::granted(),
			static fn( array $t ): bool => YSAbilityPolicy::user_can_list( $t['ability'] )
		);
	}

	/**
	 * tools/list 的結果。
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function list_tools(): array {
		$tools = [];
		foreach ( self::exposed() as $entry ) {
			$tools[] = self::to_tool( $entry['ability'], $entry['mode'], $entry['risk'] );
		}
		return $tools;
	}

	/**
	 * 用 MCP 工具名在授權清單裡找。
	 *
	 * @param string $tool_name MCP 工具名（ys-mcp__posts-list）。
	 * @return array{ability: \WP_Ability, mode: string, risk: string}|null
	 */
	public static function find_granted( string $tool_name ): ?array {
		foreach ( self::granted() as $name => $entry ) {
			if ( YSAbilityPolicy::tool_name( (string) $name ) === $tool_name ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * 一個 ability 的 MCP 工具描述。
	 *
	 * @param \WP_Ability $ability ability。
	 * @param string      $mode    生效模式。
	 * @param string      $risk    風險。
	 * @return array<string, mixed>
	 */
	public static function to_tool( \WP_Ability $ability, string $mode, string $risk ): array {
		$description = (string) $ability->get_description();
		$steps       = sprintf( YSI18n::ai( '需要時第一次呼叫會建立核准單並回傳單號；核准後用完全相同的參數再呼叫一次並加上 %s。' ), self::APPROVAL_ARG );
		$destructive = YSAbilityPolicy::RISK_DESTRUCTIVE === $risk ? YSI18n::ai( '破壞性操作，執行前請先向使用者確認。' ) : '';
		// 授權存「自動」的破壞性工具：先請 AI 向使用者確認（要核准的工具由核准把關，不另外提醒）。
		$confirm = YSAbilityPolicy::MODE_APPROVAL !== $mode ? $destructive : '';
		// 1.4.0：綁定帳號的核准規則是「不用核准（直接執行）」：永遠要核准以外的工具照實寫（直接執行；依輸入算破壞性時照樣要網站管理員核准）。
		$rule_none = ! YSAbilityPolicy::is_always_approval( $ability ) && YSApprovalRules::skips_approval( YSRequestContext::user_id() );
		if ( $rule_none ) {
			$note = [ $destructive, YSI18n::ai( '依網站的核准規則，這個帳號的呼叫不用核准、直接執行（不會建立核准單）。' ) ];
			if ( null !== YSAbilityPolicy::risk_when( $ability ) ) {
				$known  = YSAbilityPolicy::known_risk_applies( $ability ) ? YSAbilityPolicy::known_risk_note( $ability->get_name() ) : '';
				$note[] = sprintf( YSI18n::ai( '例外：%s' ), '' !== $known ? $known : YSI18n::ai( '依這次呼叫的內容算破壞性操作時，一定要網站管理員核准。' ) );
				$note[] = $steps;
			} elseif ( YSPreBackup::plan( $ability, $risk )['required'] ) {
				$note[] = sprintf( YSI18n::ai( '執行前網站會先用 UpdraftPlus 備份資料庫：備份還在跑時回 approval_backup_running 與核准單號（系統已代為核准），稍等用完全相同的參數加上 %s 重送。' ), self::APPROVAL_ARG );
			}
			$description .= self::note( $note );
		} elseif ( YSAbilityPolicy::is_dynamic( $ability ) ) {
			$description .= self::note( [ YSI18n::ai( '每一次呼叫是否需要核准由網站管理員對該路由的授權決定：' ), $steps ] );
		} elseif ( YSAbilityPolicy::is_always_approval( $ability ) ) {
			// 0.4.0-beta.1：先判「永遠要核准」。它的生效模式一律是 approval（effective_mode），排在 MODE_APPROVAL 後面這句永遠到不了。
			$description .= self::note( [ sprintf( YSI18n::ai( '這個工具一律需要網站管理員核准：第一次呼叫會建立核准單並回傳單號；管理員核准後，用完全相同的參數再呼叫一次並加上 %s。' ), self::APPROVAL_ARG ) ] );
		} elseif ( YSAbilityPolicy::MODE_APPROVAL === $mode ) {
			$description .= self::note( [ sprintf( YSI18n::ai( '這個工具需要網站管理員核准：第一次呼叫會建立核准單並回傳單號；管理員核准後，用完全相同的參數再呼叫一次並加上 %s。' ), self::APPROVAL_ARG ) ] );
		} elseif ( null !== YSAbilityPolicy::approval_when( $ability ) ) {
			// 條件核准：哪些情況要核准寫在工具自己的說明裡（已發佈的文章、商品上架、改 robots…），這裡只講流程。
			// 0.4.0-beta.1：已知的官方 ability（說明不是我們寫的）把條件寫出來。
			$known        = YSAbilityPolicy::known_approval_note( $ability->get_name() );
			$description .= self::note( [ $confirm, '' !== $known ? $known : YSI18n::ai( '這個工具依這次呼叫的內容，有些情況一定要網站管理員核准（見上面的說明）：' ), $steps ] );
		} elseif ( null !== YSAbilityPolicy::risk_when( $ability ) ) {
			// 1.2.0：依輸入升級風險（Elementor 刪元素、替換子元素、改全站區塊…）：條件寫出來（說明不是我們寫的）。
			$known        = YSAbilityPolicy::known_risk_applies( $ability ) ? YSAbilityPolicy::known_risk_note( $ability->get_name() ) : '';
			$description .= self::note( [ $confirm, '' !== $known ? $known : YSI18n::ai( '這個工具依這次呼叫的內容，有些情況算破壞性操作、一定要網站管理員核准：' ), $steps ] );
		} elseif ( YSAbilityPolicy::RISK_DESTRUCTIVE === $risk ) {
			// 授權存「自動」，但綁定帳號依核准規則不能自己核准時，執行時照樣要核准（YSToolCaller::approval_locked）。
			$description .= self::note( [ $confirm, YSI18n::ai( '依網站的核准規則，也可能需要網站管理員核准：' ), $steps ] );
		}
		// 1.2.0 審查 S1：annotations 跟說明對不上、YS MCP 照說明調嚴的工具（RISK_OVERRIDES），原因寫出來。
		$description .= self::note( [ YSAbilityPolicy::risk_override_note( $ability->get_name() ) ] );
		// 1.2.0 審查 S2：授權設要核准的工具也可能依輸入只限網站管理員核准（例：update-page-settings 改頁首）。永遠要核准的本來就只限管理員。
		if ( ! $rule_none && YSAbilityPolicy::MODE_APPROVAL === $mode && ! YSAbilityPolicy::is_dynamic( $ability ) && ! YSAbilityPolicy::is_always_approval( $ability ) && YSAbilityPolicy::known_risk_applies( $ability ) ) {
			$description .= self::note( [ YSAbilityPolicy::known_risk_note( $ability->get_name() ) ] );
		}
		if ( self::has_combinators( $ability->get_input_schema() ) ) {
			// 0.4.0-beta.1：最上層的 oneOf／anyOf／allOf 攤平了（input_schema()），提醒 AI 不是每個組合都收。
			$description .= self::note( [ YSI18n::ai( '參數依類型有不同組合，inputSchema 列的是全部可能的參數；伺服器照原本的規則檢查，不合的組合會回錯誤。' ) ] );
		}
		return [
			'name'        => YSAbilityPolicy::tool_name( $ability->get_name() ),
			'title'       => (string) $ability->get_label(),
			'description' => $description,
			'inputSchema' => self::input_schema( $ability, $mode ),
			'annotations' => YSAbilityPolicy::mcp_annotations( $ability ),
		];
	}

	/**
	 * 接在工具說明後面的附註：空一行、整段放在括號裡（1.8.0；全部是空的就不加）。
	 *
	 * @param string[] $sentences 句子（給 AI 的語言）。
	 */
	private static function note( array $sentences ): string {
		$text = YSI18n::ai_sentences( $sentences );
		return '' === $text ? '' : "\n\n" . sprintf( YSI18n::ai( '（%s）' ), $text );
	}

	/**
	 * 這個工具的呼叫可不可能要核准（inputSchema 要不要列 _ys_approval_id）。授權存「自動」的工具也可能要核准：
	 * 動態政策（逐次決定）、條件核准（meta.ys_approval_when）、依輸入升級風險（1.2.0，meta.ys_risk_when）、永遠要核准，以及破壞性工具
	 * （綁定帳號依核准規則不能自己核准、授權又不是管理員設的時候，執行時的核准鎖照樣要核准，YSToolCaller::approval_locked）。
	 * 參數沒列出來的話，inputSchema 的 additionalProperties=false 會讓嚴格驗參數的客戶端在重送時擋掉或丟掉核准單號（0.3.0-beta.2）。
	 *
	 * @param \WP_Ability $ability ability。
	 * @param string      $mode    生效模式。
	 */
	public static function may_need_approval( \WP_Ability $ability, string $mode ): bool {
		return YSAbilityPolicy::MODE_APPROVAL === $mode
			|| YSAbilityPolicy::is_dynamic( $ability )
			|| null !== YSAbilityPolicy::approval_when( $ability )
			|| null !== YSAbilityPolicy::risk_when( $ability )
			|| YSAbilityPolicy::is_always_approval( $ability )
			|| YSAbilityPolicy::RISK_DESTRUCTIVE === YSAbilityPolicy::risk( $ability );
	}

	/**
	 * MCP 的 inputSchema：ability 是物件 schema 就直接用；不收輸入的給空物件；其他型別包成 { input: … }。
	 * 呼叫可能要核准時（may_need_approval）加上 _ys_approval_id。
	 * 0.4.0-beta.1：最上層的 oneOf／anyOf／allOf 攤平（flatten_combinators），有的 MCP 客戶端（例：Claude）不收最上層的組合關鍵字，
	 * 整個連線的工具清單會被拒。只改給 AI 看的 schema，執行時照 ability 原本的 schema 驗證。
	 *
	 * @param \WP_Ability $ability ability。
	 * @param string      $mode    生效模式。
	 * @return array<string, mixed>
	 */
	public static function input_schema( \WP_Ability $ability, string $mode ): array {
		$schema = $ability->get_input_schema();
		if ( self::takes_nothing( $schema ) ) {
			$out = [
				'type'       => 'object',
				'properties' => [],
			];
		} elseif ( 'object' === ( $schema['type'] ?? '' ) ) {
			$out = self::flatten_combinators( $schema );
			if ( ! isset( $out['properties'] ) || ! is_array( $out['properties'] ) ) {
				$out['properties'] = [];
			}
		} else {
			$out = [
				'type'       => 'object',
				'properties' => [ 'input' => $schema ],
				'required'   => [ 'input' ],
			];
		}
		unset( $out['default'] );
		if ( isset( $out['required'] ) && ( ! is_array( $out['required'] ) || [] === $out['required'] ) ) {
			unset( $out['required'] );
		}
		if ( self::may_need_approval( $ability, $mode ) ) {
			$out['properties'][ self::APPROVAL_ARG ] = [
				'type'        => 'integer',
				'description' => YSI18n::ai( '管理員核准後重送時帶上核准單號；第一次呼叫不要帶。' ),
			];
		}
		return self::normalize_maps( $out );
	}

	/**
	 * 把 MCP arguments 轉成 ability 的輸入（拿掉 _ys_approval_id）。
	 *
	 * @param \WP_Ability          $ability   ability。
	 * @param array<string, mixed> $arguments MCP arguments。
	 * @return mixed
	 */
	public static function build_input( \WP_Ability $ability, array $arguments ) {
		unset( $arguments[ self::APPROVAL_ARG ] );
		$schema = $ability->get_input_schema();
		if ( self::takes_nothing( $schema ) ) {
			return null;
		}
		if ( 'object' === ( $schema['type'] ?? '' ) ) {
			return $arguments;
		}
		return array_key_exists( 'input', $arguments ) ? $arguments['input'] : null;
	}

	/**
	 * 不收任何輸入：沒有寫 schema，或寫 type: null（ACF 的「列出自訂文章類型」是這種）。AI 不用帶東西，帶了也不理。
	 *
	 * @param mixed $schema ability 的 input_schema。
	 */
	private static function takes_nothing( $schema ): bool {
		return empty( $schema ) || 'null' === ( $schema['type'] ?? '' );
	}

	/** 0.4.0-beta.1：攤平的最上層組合關鍵字。 */
	private const COMBINATORS = [ 'oneOf', 'anyOf', 'allOf' ];

	/**
	 * 0.4.0-beta.1：schema 最上層有沒有 oneOf／anyOf／allOf。
	 *
	 * @param mixed $schema schema。
	 */
	public static function has_combinators( $schema ): bool {
		if ( ! is_array( $schema ) ) {
			return false;
		}
		foreach ( self::COMBINATORS as $key ) {
			if ( isset( $schema[ $key ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 0.4.0-beta.1：把物件 schema 最上層的 oneOf／anyOf／allOf 攤平成一個物件（只給 AI 看，執行時照原 schema 驗證）：
	 * properties 取聯集（同名的 enum 合併、type 不同時列成陣列）；required＝最上層的＋allOf 每個分支的＋oneOf／anyOf 分支共同的；
	 * 最上層沒寫 additionalProperties 時，每個分支都是 false 才給 false。
	 *
	 * @param array<string, mixed> $schema 物件 schema。
	 * @return array<string, mixed>
	 */
	private static function flatten_combinators( array $schema ): array {
		if ( ! self::has_combinators( $schema ) ) {
			return $schema;
		}
		$props    = is_array( $schema['properties'] ?? null ) ? $schema['properties'] : [];
		$required = array_values( array_filter( (array) ( $schema['required'] ?? [] ), 'is_string' ) );
		$closed   = true;
		$branches = 0;
		foreach ( self::COMBINATORS as $key ) {
			if ( ! isset( $schema[ $key ] ) ) {
				continue;
			}
			$sets = [];
			foreach ( is_array( $schema[ $key ] ) ? $schema[ $key ] : [] as $branch ) {
				if ( ! is_array( $branch ) ) {
					$closed = false;
					$sets[] = [];
					continue;
				}
				++$branches;
				foreach ( is_array( $branch['properties'] ?? null ) ? $branch['properties'] : [] as $prop => $def ) {
					$props[ $prop ] = isset( $props[ $prop ] ) ? self::merge_property( $props[ $prop ], $def ) : $def;
				}
				if ( false !== ( $branch['additionalProperties'] ?? null ) ) {
					$closed = false;
				}
				$sets[] = array_values( array_filter( (array) ( $branch['required'] ?? [] ), 'is_string' ) );
			}
			if ( 'allOf' === $key ) {
				foreach ( $sets as $set ) {
					$required = array_merge( $required, $set );
				}
			} elseif ( [] !== $sets ) {
				$common = array_shift( $sets );
				foreach ( $sets as $set ) {
					$common = array_values( array_intersect( $common, $set ) );
				}
				$required = array_merge( $required, $common );
			}
			unset( $schema[ $key ] );
		}
		$schema['properties'] = $props;
		$required             = array_values( array_unique( $required ) );
		if ( [] !== $required ) {
			$schema['required'] = $required;
		} else {
			unset( $schema['required'] );
		}
		if ( ! array_key_exists( 'additionalProperties', $schema ) && $branches > 0 && $closed ) {
			$schema['additionalProperties'] = false;
		}
		return $schema;
	}

	/**
	 * 0.4.0-beta.1：攤平時合併同名參數：先出現的為主；兩邊都有 enum 就合併；type 不同時列成陣列。
	 *
	 * @param mixed $a 先出現的定義。
	 * @param mixed $b 後出現的定義。
	 * @return mixed
	 */
	private static function merge_property( $a, $b ) {
		if ( ! is_array( $a ) || ! is_array( $b ) ) {
			return $a;
		}
		if ( isset( $a['enum'], $b['enum'] ) && is_array( $a['enum'] ) && is_array( $b['enum'] ) ) {
			$a['enum'] = array_values( array_unique( array_merge( $a['enum'], $b['enum'] ), SORT_REGULAR ) );
		} elseif ( isset( $a['enum'] ) && ! isset( $b['enum'] ) ) {
			unset( $a['enum'] ); // 有一邊不限值：合起來也不限。
		}
		if ( isset( $a['type'], $b['type'] ) && $a['type'] !== $b['type'] ) {
			$a['type'] = array_values( array_unique( array_merge( (array) $a['type'], (array) $b['type'] ) ) );
		}
		return $a;
	}

	/**
	 * JSON Schema 裡該是物件的空陣列換成 stdClass（PHP 分不出空物件與空清單，嚴格的 MCP 客戶端會拒收 "properties": []）。
	 *
	 * @param mixed $schema schema 節點。
	 * @return mixed
	 */
	private static function normalize_maps( $schema ) {
		if ( ! is_array( $schema ) ) {
			return $schema;
		}
		foreach ( $schema as $key => $value ) {
			if ( in_array( $key, [ 'properties', 'patternProperties', 'definitions', '$defs' ], true ) && is_array( $value ) ) {
				if ( [] === $value ) {
					$schema[ $key ] = new \stdClass();
					continue;
				}
				foreach ( $value as $sub => $sub_schema ) {
					$value[ $sub ] = self::normalize_maps( $sub_schema );
				}
				$schema[ $key ] = $value;
				continue;
			}
			$schema[ $key ] = self::normalize_maps( $value );
		}
		return $schema;
	}
}
