<?php
/**
 * elementor 工具包：repeater 欄位與子欄位（1.4.0）
 *
 * JetEngine 的 Repeater Field Data 標籤（jet-repeater-field-data）與 Dynamic Field 的「目前 repeater 項目」來源，
 * 都是填 repeater 欄位（可以是巢狀路徑「外層.內層」）與子欄位名稱。規則跟 meta 欄位一樣：
 * - repeater 欄位：要是 JetEngine 文章類型或分類 meta box 的 repeater（使用者 meta box 的是個資，不開放），巢狀路徑每一層都要是 repeater。
 * - 子欄位：格式對、名稱不像秘密或個資（YSElementorDynamicFields::secret_or_pii）、真的存在：
 *   指定了 repeater 的，要是那個 repeater 的子欄位；「目前 repeater 項目」（listing 列的是哪個 repeater 看範本）的，要是站上某個開放的 repeater 的子欄位
 *  （JetEngine 文章／分類 repeater、綁定帳號能讀的 JetEngine 選項頁 repeater、不在使用者群組的 ACF repeater），或 JetEngine 的 _index、_item_ID。
 * 錯誤回 dynamic_field_denied／dynamic_field_not_found（訊息不帶開頭；資料元件換成 datasource_ 開頭的代碼）。
 *
 * @package YangSheep\MCP\Tools\Elementor
 */

namespace YangSheep\MCP\Tools\Elementor;

defined( 'ABSPATH' ) || exit;

final class YSElementorRepeaterFields {

	/** JetEngine 查詢出來的 repeater 項目自帶的子欄位（項目序號、項目 ID）。 */
	public const SPECIAL = [ '_index', '_item_ID' ];

	/** 子欄位名稱格式（同 meta 鍵：英數字、底線、連字號，不能底線開頭）。 */
	private const NAME = '/^[A-Za-z0-9][A-Za-z0-9_\-]{0,190}$/';

	/** 巢狀最多幾層。 */
	private const MAX_DEPTH = 8;

	/**
	 * JetEngine 文章類型與分類 meta box 的 repeater 欄位（名稱 => 定義）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function jet_roots(): array {
		if ( ! function_exists( 'jet_engine' ) ) {
			return [];
		}
		$boxes = jet_engine()->meta_boxes ?? null;
		if ( ! is_object( $boxes ) || ! method_exists( $boxes, 'get_registered_fields' ) ) {
			return [];
		}
		$out = [];
		foreach ( (array) $boxes->get_registered_fields() as $object => $fields ) {
			$object = (string) $object;
			if ( ! post_type_exists( $object ) && ! taxonomy_exists( $object ) ) {
				continue; // 使用者 meta box 不開放。
			}
			foreach ( (array) $fields as $field ) {
				if ( self::is_repeater( $field ) && ( empty( $field['object_type'] ) || 'field' === $field['object_type'] ) ) {
					$out[ (string) $field['name'] ] = $field;
				}
			}
		}
		return $out;
	}

	/**
	 * repeater 路徑（「外層」或「外層.內層…」）指到的 repeater 定義。
	 *
	 * @param string $path 路徑。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function resolve( string $path ) {
		$segments = explode( '.', trim( $path ) );
		if ( count( $segments ) > self::MAX_DEPTH ) {
			return new \WP_Error( 'dynamic_field_not_found', 'repeater 路徑「' . $path . '」太深（最多 ' . self::MAX_DEPTH . ' 層）。' );
		}
		foreach ( $segments as $segment ) {
			if ( 1 !== preg_match( self::NAME, $segment ) ) {
				return new \WP_Error( 'dynamic_field_not_found', 'repeater 路徑「' . $path . '」格式不對（每一層是欄位名稱，用 . 分隔）。' );
			}
		}
		$root  = array_shift( $segments );
		$field = self::jet_roots()[ $root ] ?? null;
		if ( null === $field ) {
			return new \WP_Error( 'dynamic_field_not_found', '「' . $root . '」不是 JetEngine 文章類型或分類 meta box 的 repeater 欄位（使用者 meta box 的是個資，不開放）。' );
		}
		foreach ( $segments as $segment ) {
			$next = null;
			foreach ( self::children( $field ) as $child ) {
				if ( $segment === (string) ( $child['name'] ?? '' ) && self::is_repeater( $child ) ) {
					$next = $child;
					break;
				}
			}
			if ( null === $next ) {
				return new \WP_Error( 'dynamic_field_not_found', 'repeater「' . (string) $field['name'] . '」裡沒有 repeater 子欄位「' . $segment . '」。' );
			}
			$field = $next;
		}
		return $field;
	}

	/**
	 * 子欄位能不能用：格式、不像秘密或個資、存在（$repeater 給了看那個 repeater，null＝目前 repeater 項目，看站上所有開放的 repeater）。
	 *
	 * @param string                    $sub      子欄位名稱。
	 * @param array<string, mixed>|null $repeater repeater 定義（resolve 的結果）。
	 * @return true|\WP_Error
	 */
	public static function sub( string $sub, ?array $repeater ) {
		$special = null === $repeater && in_array( $sub, self::SPECIAL, true );
		if ( ! $special && 1 !== preg_match( self::NAME, $sub ) ) {
			return new \WP_Error( 'dynamic_field_not_found', '子欄位名稱「' . $sub . '」格式不對（只收英數字、底線、連字號，不能底線開頭）。' );
		}
		if ( YSElementorDynamicFields::secret_or_pii( $sub ) ) {
			return new \WP_Error( 'dynamic_field_denied', '「' . $sub . '」看起來是秘密或個資，不開放顯示在頁面上。' );
		}
		if ( $special ) {
			return true;
		}
		if ( null !== $repeater ) {
			$names = array_map( static fn( array $c ): string => (string) ( $c['name'] ?? '' ), self::children( $repeater ) );
			return in_array( $sub, $names, true ) ? true : new \WP_Error( 'dynamic_field_not_found', 'repeater「' . (string) ( $repeater['name'] ?? '' ) . '」沒有子欄位「' . $sub . '」；可用：' . implode( '、', array_filter( $names ) ) . '。' );
		}
		if ( ! isset( self::known_subs()[ $sub ] ) ) {
			return new \WP_Error( 'dynamic_field_not_found', '站上開放的 repeater（JetEngine 文章／分類、選項頁、ACF）都沒有子欄位「' . $sub . '」。' );
		}
		// 1.4.0 審查 E6：「目前 repeater 項目」看不出是哪個 repeater；同名子欄位也在使用者的 repeater（JetEngine 使用者 meta box、
		// ACF 使用者群組）或綁定帳號不能讀的選項頁 repeater 裡時，列的可能是那個 repeater，不開放。
		if ( isset( self::closed_subs()[ $sub ] ) ) {
			return new \WP_Error( 'dynamic_field_denied', '子欄位「' . $sub . '」也是使用者資料（JetEngine 使用者 meta box、ACF 使用者群組）或不開放的選項頁裡 repeater 的子欄位：「目前 repeater 項目」看不出列的是哪個 repeater，可能讀到那邊的值，不開放。請把子欄位改成不同名稱，或用指定 repeater 欄位的設定。' );
		}
		return true;
	}

	/**
	 * 不開放的 repeater 的子欄位名稱（JetEngine 使用者等非文章／分類的 meta box、綁定帳號不能讀的 JetEngine 選項頁、
	 * ACF 使用者群組、綁定帳號沒有能力的 ACF 選項頁；任何深度；名稱 => true）。
	 *
	 * @return array<string, bool>
	 */
	public static function closed_subs(): array {
		$out = [];
		if ( function_exists( 'jet_engine' ) ) {
			$boxes = jet_engine()->meta_boxes ?? null;
			if ( is_object( $boxes ) && method_exists( $boxes, 'get_registered_fields' ) ) {
				foreach ( (array) $boxes->get_registered_fields() as $object => $fields ) {
					if ( post_type_exists( (string) $object ) || taxonomy_exists( (string) $object ) ) {
						continue;
					}
					foreach ( (array) $fields as $field ) {
						if ( self::is_repeater( $field ) ) {
							self::jet_collect( $field, $out, 0 );
						}
					}
				}
			}
			$manager = jet_engine()->options_pages ?? null;
			foreach ( is_object( $manager ) && is_array( $manager->registered_pages ?? null ) ? $manager->registered_pages : [] as $slug => $page ) {
				if ( ! is_object( $page ) || true === YSElementorFieldAccess::jet_page( (string) $slug ) ) {
					continue;
				}
				foreach ( is_array( $page->meta_box ?? null ) ? $page->meta_box : [] as $field ) {
					if ( self::is_repeater( $field ) ) {
						self::jet_collect( $field, $out, 0 );
					}
				}
			}
		}
		if ( function_exists( 'acf_get_field_groups' ) && function_exists( 'acf_get_fields' ) ) {
			foreach ( (array) acf_get_field_groups() as $group ) {
				if ( is_array( $group ) && ( YSElementorFieldAccess::acf_user_group( $group ) || ! YSElementorFieldAccess::acf_options_group_ok( $group ) ) ) {
					self::acf_collect( (array) acf_get_fields( $group ), $out, false, 0 );
				}
			}
		}
		return $out;
	}

	/**
	 * 站上所有開放的 repeater 的子欄位名稱（任何深度；名稱 => true）。
	 *
	 * @return array<string, bool>
	 */
	public static function known_subs(): array {
		$out = [];
		foreach ( self::jet_roots() as $field ) {
			self::jet_collect( $field, $out, 0 );
		}
		foreach ( self::jet_option_repeaters() as $field ) {
			self::jet_collect( $field, $out, 0 );
		}
		if ( function_exists( 'acf_get_field_groups' ) && function_exists( 'acf_get_fields' ) ) {
			foreach ( (array) acf_get_field_groups() as $group ) {
				if ( is_array( $group ) && ! YSElementorFieldAccess::acf_user_group( $group ) ) {
					self::acf_collect( (array) acf_get_fields( $group ), $out, false, 0 );
				}
			}
		}
		return $out;
	}

	/**
	 * 綁定帳號能讀的 JetEngine 選項頁裡的 repeater 欄位定義。
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function jet_option_repeaters(): array {
		if ( ! function_exists( 'jet_engine' ) ) {
			return [];
		}
		$manager = jet_engine()->options_pages ?? null;
		$out     = [];
		foreach ( is_object( $manager ) && is_array( $manager->registered_pages ?? null ) ? $manager->registered_pages : [] as $slug => $page ) {
			if ( ! is_object( $page ) || true !== YSElementorFieldAccess::jet_page( (string) $slug ) ) {
				continue;
			}
			foreach ( is_array( $page->meta_box ?? null ) ? $page->meta_box : [] as $field ) {
				if ( self::is_repeater( $field ) ) {
					$out[] = $field;
				}
			}
		}
		return $out;
	}

	/**
	 * 收 JetEngine repeater 的子欄位名稱（巢狀的也收）。
	 *
	 * @param array<string, mixed> $field repeater 定義。
	 * @param array<string, bool>  $out   收集到的名稱。
	 * @param int                  $depth 深度。
	 */
	private static function jet_collect( array $field, array &$out, int $depth ): void {
		if ( $depth > self::MAX_DEPTH ) {
			return;
		}
		foreach ( self::children( $field ) as $child ) {
			$name = (string) ( $child['name'] ?? '' );
			if ( '' !== $name ) {
				$out[ $name ] = true;
			}
			if ( self::is_repeater( $child ) ) {
				self::jet_collect( $child, $out, $depth + 1 );
			}
		}
	}

	/**
	 * 收 ACF repeater 的子欄位名稱（巢狀的也收；group 欄位往下看）。
	 *
	 * @param array<int, mixed>   $fields 欄位。
	 * @param array<string, bool> $out    收集到的名稱。
	 * @param bool                $inside 在 repeater 裡。
	 * @param int                 $depth  深度。
	 */
	private static function acf_collect( array $fields, array &$out, bool $inside, int $depth ): void {
		if ( $depth > self::MAX_DEPTH ) {
			return;
		}
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			if ( $inside && '' !== (string) ( $field['name'] ?? '' ) ) {
				$out[ (string) $field['name'] ] = true;
			}
			$type = (string) ( $field['type'] ?? '' );
			if ( 'repeater' === $type || 'group' === $type ) {
				self::acf_collect( is_array( $field['sub_fields'] ?? null ) ? $field['sub_fields'] : [], $out, $inside || 'repeater' === $type, $depth + 1 );
			}
		}
	}

	/**
	 * 是 repeater 欄位定義。
	 *
	 * @param mixed $field 欄位定義。
	 */
	private static function is_repeater( $field ): bool {
		return is_array( $field ) && 'repeater' === ( $field['type'] ?? '' ) && '' !== (string) ( $field['name'] ?? '' );
	}

	/**
	 * JetEngine repeater 的子欄位定義。
	 *
	 * @param array<string, mixed> $field repeater 定義。
	 * @return array<int, array<string, mixed>>
	 */
	private static function children( array $field ): array {
		return array_values( array_filter( is_array( $field['repeater-fields'] ?? null ) ? $field['repeater-fields'] : [], 'is_array' ) );
	}
}
