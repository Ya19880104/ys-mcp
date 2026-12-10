<?php
/**
 * elementor 工具包：綁到頁面上的欄位「誰的資料、誰能看」（1.4.0）
 *
 * 動態標籤（YSElementorDynamicFields）與 JetEngine 資料元件（YSElementorDataSources）共用同一套：
 * - JetEngine 選項頁欄位（「選項頁::欄位」）：綁定帳號要有那個選項頁的能力（JetEngine 設定的 capability，沒設是 manage_options），
 *   跟 jetengine-options-get 一樣；綁到頁面上等於把選項值公開，沒權限讀的人不能靠綁標籤讀出來。
 * - ACF 選項頁欄位（「options:欄位」、JetEngine 元件的「options::欄位」）：有這個欄位的每個 ACF 選項頁，綁定帳號都要有它的能力。
 * - ACF 一般欄位：欄位所在群組的位置規則有使用者（user_form、user_role）的不開放（存在使用者 meta，作者頁會讀到使用者的值），
 *   跟 JetEngine 使用者 meta box 不開放同一個理由；名稱像秘密或個資的不開放（YSElementorDynamicFields::secret_or_pii）。
 * 錯誤一律回 dynamic_field_denied／dynamic_field_not_found（訊息不帶開頭，呼叫端自己加；資料元件換成 datasource_ 開頭的代碼）。
 *
 * @package YangSheep\MCP\Tools\Elementor
 */

namespace YangSheep\MCP\Tools\Elementor;

defined( 'ABSPATH' ) || exit;

final class YSElementorFieldAccess {

	/** ACF 位置規則裡表示「存在使用者身上」的參數。 */
	private const ACF_USER_PARAMS = [ 'user_form', 'user_role' ];

	/** ACF 選項頁沒設能力時的預設（同 ACF）。 */
	private const ACF_DEFAULT_CAP = 'edit_posts';

	/** JetEngine 選項頁沒設能力時的預設（同 JetEngine 與 jetengine-options-get）。 */
	private const JET_DEFAULT_CAP = 'manage_options';

	/* ───────────── JetEngine 選項頁 ───────────── */

	/**
	 * JetEngine 選項頁（代稱 => 選項頁物件）。
	 *
	 * @return array<string, object>
	 */
	private static function jet_pages(): array {
		if ( ! function_exists( 'jet_engine' ) ) {
			return [];
		}
		$manager = jet_engine()->options_pages ?? null;
		if ( ! is_object( $manager ) || ! is_array( $manager->registered_pages ?? null ) ) {
			return [];
		}
		return array_filter( $manager->registered_pages, 'is_object' );
	}

	/**
	 * JetEngine 選項頁要的能力。
	 *
	 * @param object $page 選項頁。
	 */
	private static function jet_cap( $page ): string {
		$cap = is_array( $page->page ?? null ) ? ( $page->page['capability'] ?? '' ) : '';
		return is_string( $cap ) && '' !== $cap ? $cap : self::JET_DEFAULT_CAP;
	}

	/**
	 * JetEngine 選項頁欄位（「選項頁::欄位」）能不能綁：選項頁要存在、綁定帳號要有它的能力。
	 *
	 * @param string $value 值。
	 * @return true|\WP_Error
	 */
	public static function jet_option( string $value ) {
		if ( 1 !== preg_match( '/^([^:]+)::(.+)$/', $value, $m ) ) {
			return new \WP_Error( 'dynamic_field_not_found', '「' . $value . '」不是 JetEngine 選項頁欄位的格式（「選項頁代稱::欄位名稱」）。' );
		}
		return self::jet_page( $m[1] );
	}

	/**
	 * JetEngine 選項頁能不能讀：要存在、綁定帳號要有它的能力。
	 *
	 * @param string $slug 選項頁代稱。
	 * @return true|\WP_Error
	 */
	public static function jet_page( string $slug ) {
		$page = self::jet_pages()[ $slug ] ?? null;
		if ( null === $page ) {
			return new \WP_Error( 'dynamic_field_not_found', '站上沒有 JetEngine 選項頁「' . $slug . '」。' );
		}
		$cap = self::jet_cap( $page );
		if ( ! current_user_can( $cap ) ) {
			$name = is_array( $page->page ?? null ) && is_string( $page->page['labels']['name'] ?? null ) ? wp_strip_all_tags( $page->page['labels']['name'] ) : $slug;
			return new \WP_Error( 'dynamic_field_denied', '綁定的帳號沒有 JetEngine 選項頁「' . $name . '」的權限（要能力 ' . $cap . '，跟 jetengine-options-get 一樣），不能把它的欄位綁到頁面上。' );
		}
		return true;
	}

	/* ───────────── ACF ───────────── */

	/**
	 * ACF 欄位值（「field_key:名稱」「field_key::名稱」「options:名稱」「options::名稱」）能不能綁。
	 * 欄位存不存在、類型對不對由呼叫端檢查；這裡只管使用者群組、秘密個資、選項頁權限。
	 *
	 * @param string $value 值。
	 * @return true|\WP_Error
	 */
	public static function acf( string $value ) {
		if ( 1 !== preg_match( '/^(field_[A-Za-z0-9_]+|options)(?:::|:)(.+)$/', $value, $m ) ) {
			return new \WP_Error( 'dynamic_field_not_found', '「' . $value . '」不是 ACF 欄位的格式（「field_key:欄位名稱」或「options:欄位名稱」）。' );
		}
		if ( YSElementorDynamicFields::secret_or_pii( $m[2] ) ) {
			return new \WP_Error( 'dynamic_field_denied', '「' . $m[2] . '」看起來是秘密或個資，不開放顯示在頁面上。' );
		}
		if ( 'options' === $m[1] ) {
			return self::acf_options( $m[2] );
		}
		if ( ! function_exists( 'acf_get_field' ) ) {
			return new \WP_Error( 'dynamic_field_not_found', 'ACF 沒有啟用。' );
		}
		$field = acf_get_field( $m[1] );
		if ( ! is_array( $field ) ) {
			return new \WP_Error( 'dynamic_field_not_found', 'ACF 沒有欄位 ' . $m[1] . '。' );
		}
		$group = self::acf_group_of( $field );
		if ( null === $group ) {
			return new \WP_Error( 'dynamic_field_not_found', '找不到 ACF 欄位 ' . $m[1] . ' 所屬的欄位群組，不能確認它存在哪裡。' );
		}
		if ( self::acf_user_group( $group ) ) {
			return new \WP_Error( 'dynamic_field_denied', 'ACF 欄位「' . $m[2] . '」所在的欄位群組「' . wp_strip_all_tags( (string) ( $group['title'] ?? '' ) ) . '」位置規則有使用者（使用者表單或角色），值存在使用者資料裡，是個資，不開放（跟 JetEngine 使用者 meta box 一樣）。' );
		}
		return true;
	}

	/**
	 * ACF 欄位所屬的欄位群組（子欄位往上找；找不到回 null）。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @return array<string, mixed>|null
	 */
	public static function acf_group_of( array $field ): ?array {
		if ( ! function_exists( 'acf_get_field_group' ) || ! function_exists( 'acf_get_field' ) ) {
			return null;
		}
		$parent = $field['parent'] ?? 0;
		for ( $i = 0; $i < 12 && ! empty( $parent ); $i++ ) {
			$group = acf_get_field_group( $parent );
			if ( is_array( $group ) ) {
				return $group;
			}
			$up = acf_get_field( $parent );
			if ( ! is_array( $up ) ) {
				return null;
			}
			$parent = $up['parent'] ?? 0;
		}
		return null;
	}

	/**
	 * 欄位群組的位置規則有沒有使用者（user_form、user_role；任何一組 OR 條件有就算）。
	 *
	 * @param array<string, mixed> $group 欄位群組。
	 */
	public static function acf_user_group( array $group ): bool {
		foreach ( is_array( $group['location'] ?? null ) ? $group['location'] : [] as $and ) {
			foreach ( is_array( $and ) ? $and : [] as $rule ) {
				if ( is_array( $rule ) && in_array( (string) ( $rule['param'] ?? '' ), self::ACF_USER_PARAMS, true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * 1.4.0 審查 E6：欄位群組的位置規則裡的 ACF 選項頁，綁定帳號都有它的能力（沒有選項頁規則的群組回 true）。
	 *
	 * @param array<string, mixed> $group 欄位群組。
	 */
	public static function acf_options_group_ok( array $group ): bool {
		if ( ! function_exists( 'acf_options_page' ) ) {
			return true;
		}
		foreach ( is_array( $group['location'] ?? null ) ? $group['location'] : [] as $and ) {
			foreach ( is_array( $and ) ? $and : [] as $rule ) {
				if ( ! is_array( $rule ) || 'options_page' !== (string) ( $rule['param'] ?? '' ) ) {
					continue;
				}
				$page = acf_options_page()->get_page( (string) ( $rule['value'] ?? '' ) );
				$cap  = is_array( $page ) && is_string( $page['capability'] ?? null ) && '' !== $page['capability'] ? $page['capability'] : self::ACF_DEFAULT_CAP;
				if ( ! current_user_can( $cap ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * ACF 選項頁欄位：有這個欄位的每個選項頁，綁定帳號都要有它的能力。
	 *
	 * @param string $name 欄位名稱。
	 * @return true|\WP_Error
	 */
	public static function acf_options( string $name ) {
		if ( ! function_exists( 'acf_options_page' ) || ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return new \WP_Error( 'dynamic_field_not_found', '這個網站的 ACF 沒有選項頁（要 ACF PRO），沒有選項頁欄位「' . $name . '」。' );
		}
		$found = false;
		foreach ( (array) acf_options_page()->get_pages() as $slug => $page ) {
			foreach ( (array) acf_get_field_groups( [ 'options_page' => (string) $slug ] ) as $group ) {
				foreach ( (array) acf_get_fields( $group ) as $field ) {
					if ( ! is_array( $field ) || $name !== (string) ( $field['name'] ?? '' ) ) {
						continue;
					}
					$found = true;
					$cap   = is_array( $page ) && is_string( $page['capability'] ?? null ) && '' !== $page['capability'] ? $page['capability'] : self::ACF_DEFAULT_CAP;
					if ( ! current_user_can( $cap ) ) {
						$title = is_array( $page ) ? wp_strip_all_tags( (string) ( $page['page_title'] ?? $slug ) ) : (string) $slug;
						return new \WP_Error( 'dynamic_field_denied', '綁定的帳號沒有 ACF 選項頁「' . $title . '」的權限（要能力 ' . $cap . '），不能把它的欄位「' . $name . '」綁到頁面上。' );
					}
				}
			}
		}
		return $found ? true : new \WP_Error( 'dynamic_field_not_found', 'ACF 選項頁沒有欄位「' . $name . '」。' );
	}

	/**
	 * 列可選欄位用：這個 ACF 欄位能不能列出來（不是使用者群組、名稱不像秘密或個資）。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @param array<string, mixed> $group 欄位群組。
	 */
	public static function acf_listable( array $field, array $group ): bool {
		return ! self::acf_user_group( $group ) && ! YSElementorDynamicFields::secret_or_pii( (string) ( $field['name'] ?? '' ) );
	}

	/**
	 * 列可選欄位用：這個選項頁欄位值（JetEngine「選項頁::欄位」、ACF「options:欄位」）能不能列出來。
	 *
	 * @param string $value 值。
	 */
	public static function option_listable( string $value ): bool {
		$name = (string) preg_replace( '/^.*(?:::|:)/', '', $value );
		if ( '' === $name || YSElementorDynamicFields::secret_or_pii( $name ) ) {
			return false;
		}
		if ( 1 === preg_match( '/^options::?/', $value ) ) {
			return true === self::acf_options( $name );
		}
		return true === self::jet_option( $value );
	}
}
