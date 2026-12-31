<?php
/**
 * Elementor 官方 ability（elementor/ 命名空間，Elementor 4.4 起開 MCP 時註冊）的 YS MCP 規則（1.2.0）
 *
 * 這些 ability 不是本外掛的，經 Abilities API 直接執行；YS MCP 只在執行前加規則：
 * - 整數 ID 欄位只收正整數（或純數字字串）：WordPress 的 schema 驗證把 "12.0"、" 12"、"+12"、"1.2e1"、12.0 都當整數放行，
 *   Elementor 執行時再用 (int)／absint() 轉成 12（-12 用 absint() 也變 12），YS MCP 的判斷就對不上它實際改的那篇（id_format_error）。
 * - 依輸入升級成破壞性（YSAbilityPolicy::known_risk_when）：manage-elements 有 delete、build-composition 用 replace_children、
 *   帶文章 ID 的寫入目標是全站區塊（範本庫的頁首頁尾、單篇／彙整範本、彈出視窗、Kit，元件、浮動按鈕、全域類別、預設樣式；
 *   修訂版先對回原文）。
 * - 帶文章 ID 的寫入先查 edit_post：Elementor 的 permission_callback 只看 edit_posts，逐篇的檢查在執行裡面，
 *   不先查的話要核准的工具會開一張注定失敗的核准單。
 * - publish-document 拒發比正式版舊的自動儲存（stale_autosave）：Elementor 不比時間，直接用綁定帳號的自動儲存蓋掉正式版。
 *
 * @package YangSheep\MCP\Tools\Elementor
 */

namespace YangSheep\MCP\Tools\Elementor;

use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

final class YSElementorOfficial {

	/** Elementor 官方 ability 的命名空間。 */
	public const NS = 'elementor/';

	/**
	 * 全站區塊的文章類型（Elementor 4.4.2 實際註冊的）→ 顯示名稱。改這些會影響很多頁面（頁首頁尾、範本、元件的每個實例）。
	 * elementor_library 的範本類型存在 _elementor_template_type（header、footer、single、archive、popup、loop-item、kit…）。
	 */
	public const SITE_PART_POST_TYPES = [
		'elementor_library'   => 'Elementor 範本庫',
		'elementor_component' => 'Elementor 元件',
		'e-floating-buttons'  => 'Elementor 浮動按鈕',
		'e_global_class'      => 'Elementor 全域類別',
		'e_default_style'     => 'Elementor 預設樣式',
	];

	/**
	 * 輸入最上層指到文章、寫入前要先查 edit_post 的參數（manage-component 的 source_post_id 也算）。
	 * manage-site-parts 的 operations[].post_id 一樣（post_refs()）。也都會看是不是全站區塊。
	 */
	public const POST_ID_KEYS = [ 'post_id', 'source_post_id' ];

	/**
	 * 只看是不是全站區塊、不另外查 edit_post 的參數：manage-revisions 的 revision_id（修訂版先對回原文）、
	 * manage-component 的 component_id／component_ids（元件文章本身就是全站區塊）。逐篇權限由 Elementor 自己查。
	 */
	public const SITE_PART_ONLY_KEYS = [ 'revision_id', 'component_id', 'component_ids' ];

	/**
	 * 是不是 Elementor 官方的 ability。
	 *
	 * @param string $name ability 名稱。
	 */
	public static function is_official( string $name ): bool {
		return 0 === strpos( $name, self::NS );
	}

	/**
	 * 全站區塊類型給人看的名稱（1.8.0；SITE_PART_POST_TYPES 的每一項）。
	 *
	 * @param string $type  文章類型。
	 * @param string $label 名稱（不是內建的類型時用這個）。
	 */
	private static function part_label( string $type, string $label ): string {
		return match ( $type ) {
			'elementor_library'   => __( 'Elementor 範本庫', 'ys-mcp' ),
			'elementor_component' => __( 'Elementor 元件', 'ys-mcp' ),
			'e-floating-buttons'  => __( 'Elementor 浮動按鈕', 'ys-mcp' ),
			'e_global_class'      => __( 'Elementor 全域類別', 'ys-mcp' ),
			'e_default_style'     => __( 'Elementor 預設樣式', 'ys-mcp' ),
			default               => $label,
		};
	}

	/**
	 * 這篇是不是全站區塊：是的話回說明（例「Elementor 範本庫（header）」），不是回空字串。
	 * 修訂版（含自動儲存）先對回原文再判斷（wp_is_post_revision）。
	 * filter ys_mcp_elementor_site_part_post_types 只能加文章類型（例：Elementor Pro 或其他外掛的全站區塊）。
	 *
	 * @param int $post_id 文章 ID。
	 */
	public static function site_part( int $post_id ): string {
		$main = self::main_post_id( $post_id );
		$post = $main > 0 ? get_post( $main ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return '';
		}
		$types = self::SITE_PART_POST_TYPES;
		/**
		 * 額外算成全站區塊的文章類型（類型 => 顯示名稱）。只能加，內建的拿不掉。
		 *
		 * @param array<string, string> $extra 類型 => 名稱。
		 */
		$extra = (array) apply_filters( 'ys_mcp_elementor_site_part_post_types', [] );
		foreach ( $extra as $type => $label ) {
			if ( is_string( $type ) && '' !== $type && ! isset( $types[ $type ] ) ) {
				$types[ $type ] = is_string( $label ) && '' !== $label ? $label : $type;
			}
		}
		if ( ! isset( $types[ $post->post_type ] ) ) {
			return '';
		}
		$template = (string) get_post_meta( $post->ID, '_elementor_template_type', true );
		$label    = self::part_label( $post->post_type, $types[ $post->post_type ] );
		return '' !== $template ? sprintf( __( '%1$s（%2$s）', 'ys-mcp' ), $label, sanitize_key( $template ) ) : $label;
	}

	/**
	 * 修訂版（含自動儲存）→ 原文的 ID；不是修訂版回原值（0 以下回 0）。
	 *
	 * @param int $post_id 文章 ID。
	 */
	public static function main_post_id( int $post_id ): int {
		if ( $post_id <= 0 ) {
			return 0;
		}
		$parent = function_exists( 'wp_is_post_revision' ) ? wp_is_post_revision( $post_id ) : false;
		return $parent ? (int) $parent : $post_id;
	}

	/**
	 * 這次輸入為什麼算破壞性（YSAbilityPolicy::known_risk_when 的判斷）；不算回空字串。只看 elementor/。
	 *
	 * @param string               $name  ability 名稱。
	 * @param array<string, mixed> $input 已驗證的輸入。
	 */
	public static function destructive_reason( string $name, array $input ): string {
		if ( ! self::is_official( $name ) ) {
			return '';
		}
		if ( 'elementor/manage-elements' === $name ) {
			foreach ( array_values( is_array( $input['operations'] ?? null ) ? $input['operations'] : [] ) as $i => $op ) {
				$action = is_array( $op ) && is_string( $op['action'] ?? null ) ? strtolower( trim( $op['action'] ) ) : '';
				if ( 'delete' === $action ) {
					return sprintf( /* translators: %s: 第幾項 */ __( 'operations 第 %s 項是 delete（刪除元素）', 'ys-mcp' ), $i + 1 );
				}
			}
		}
		if ( 'elementor/build-composition' === $name ) {
			$mode = is_string( $input['mode'] ?? null ) ? strtolower( trim( $input['mode'] ) ) : '';
			if ( 'replace_children' === $mode ) {
				return __( 'mode 是 replace_children（先刪掉 parent_id 底下原有的元素）', 'ys-mcp' );
			}
		}
		foreach ( self::post_refs( $input ) as $ref ) {
			$id = self::canonical_id( $ref['raw'] );
			if ( $id <= 0 ) {
				// 執行時 id_format_error() 已經先擋；這裡只是純判斷時不放過（只會更嚴）。
				return sprintf( /* translators: %s: 參數 */ __( '%s 不是正整數，判斷不了目標是哪一篇', 'ys-mcp' ), $ref['path'] );
			}
			$part = self::site_part( $id );
			if ( '' !== $part ) {
				$main = self::main_post_id( $id );
				return $main !== $id ? sprintf( /* translators: 1: 參數 2: 修訂版 ID 3: 原文 ID 4: 區塊種類 */ __( '%1$s 的目標 #%2$s（修訂版，原文 #%3$s）是全站區塊（%4$s）', 'ys-mcp' ), $ref['path'], $id, $main, $part ) : sprintf( /* translators: 1: 參數 2: ID 3: 區塊種類 */ __( '%1$s 的目標 #%2$s 是全站區塊（%3$s）', 'ys-mcp' ), $ref['path'], $id, $part );
			}
		}
		return '';
	}

	/**
	 * 帶文章 ID 的寫入：目前使用者對那篇要有 edit_post，沒有（或文章不存在）就拒絕，不開核准單、不執行。
	 * 只看 Elementor 官方的非唯讀 ability；唯讀的照 Elementor 自己的檢查（不會開核准單）。
	 * 看最上層的 post_id、source_post_id 與 operations[].post_id。ID 不是正整數也拒絕（執行時 id_format_error() 已經先擋）。
	 *
	 * @param string $name  ability 名稱。
	 * @param string $risk  這次的風險。
	 * @param mixed  $input 已驗證的輸入。
	 * @return true|\WP_Error
	 */
	public static function post_permission( string $name, string $risk, $input ) {
		if ( ! self::is_official( $name ) || YSAbilityPolicy::RISK_READ === $risk || ! is_array( $input ) ) {
			return true;
		}
		foreach ( self::post_refs( $input ) as $ref ) {
			if ( ! $ref['edit'] ) {
				continue;
			}
			$id = self::canonical_id( $ref['raw'] );
			if ( $id <= 0 ) {
				return new \WP_Error( 'forbidden', "{$ref['path']} 不是正整數，判斷不了要改哪一篇，所以沒有執行、也沒有建立核准單。請用整數的文章 ID（例：12）。" );
			}
			if ( ! current_user_can( 'edit_post', $id ) ) {
				return new \WP_Error(
					'forbidden',
					"綁定的 WordPress 帳號不能編輯文章 #{$id}（{$ref['path']}；或這篇不存在），Elementor 會拒絕這次操作，所以沒有執行、也沒有建立核准單。請確認文章 ID，或請使用者換有權限的帳號。"
				);
			}
		}
		return true;
	}

	/**
	 * B1：Elementor 官方非唯讀工具的整數 ID 欄位（schema 型別是 integer、或 integer 的陣列，參數名是 id、…_id、…_ids；
	 * 含 operations[] 這類巢狀的）只收正整數或純數字字串（例：12、"12"）。
	 * WordPress 的 schema 驗證（rest_is_integer）放行 "12.0"、12.0、" 12"、"12 "、"+12"、"1.2e1"，Elementor 再用 (int)／absint()
	 * 轉成 12；-12 用 absint() 也是 12。這種值 YS MCP 判斷不了目標（全站區塊、edit_post），一律拒絕，不開核准單。
	 * page、per_page、index 這類不是 ID 的整數照舊（Elementor 轉型不影響目標）。null 當沒帶。
	 *
	 * @param string $name   ability 名稱。
	 * @param string $risk   這次的風險（唯讀的不檢查）。
	 * @param mixed  $input  已驗證的輸入。
	 * @param mixed  $schema ability 的 input_schema。
	 */
	public static function id_format_error( string $name, string $risk, $input, $schema ): ?\WP_Error {
		if ( ! self::is_official( $name ) || YSAbilityPolicy::RISK_READ === $risk || ! is_array( $input ) || ! is_array( $schema ) ) {
			return null;
		}
		$bad = self::bad_ids( $schema, $input, '', 0 );
		if ( [] === $bad ) {
			return null;
		}
		return new \WP_Error(
			'invalid_input',
			'這些 ID 參數要用正整數（例：12 或 "12"）：' . implode( '、', array_slice( $bad, 0, 5 ) ) . ( count( $bad ) > 5 ? '…（共 ' . count( $bad ) . ' 個）' : '' )
			. '。小數（12.0）、前後空白、正負號、科學記號（1.2e1）、0 與負數都不收：Elementor 會把它們轉成別的數字，YS MCP 就判斷不了要改的是哪一篇。沒有執行，也沒有建立核准單。'
		);
	}

	/**
	 * 這個 input_schema 有沒有指到文章的參數（最上層的 POST_ID_KEYS、SITE_PART_ONLY_KEYS，或 operations[].post_id）。
	 * 有的話，這支工具的寫入套全站區塊判斷（YSAbilityPolicy::risk_when）。
	 *
	 * @param mixed $schema input_schema。
	 */
	public static function targets_posts( $schema ): bool {
		if ( ! is_array( $schema ) ) {
			return false;
		}
		$props = self::merged_properties( $schema );
		foreach ( array_merge( self::POST_ID_KEYS, self::SITE_PART_ONLY_KEYS ) as $key ) {
			if ( isset( $props[ $key ] ) ) {
				return true;
			}
		}
		$ops = $props['operations'] ?? null;
		if ( is_array( $ops ) && is_array( $ops['items'] ?? null ) ) {
			return isset( self::merged_properties( $ops['items'] )['post_id'] );
		}
		return false;
	}

	/**
	 * S3：publish-document 會把綁定帳號的自動儲存（wp_get_post_autosave）整份搬回正式版，不比時間。
	 * 自動儲存比正式版舊（正式版之後又被改過）時照做就會蓋掉較新的改動，所以拒絕（開單前、核准後重送時都會跑到這裡）。
	 * 沒有自動儲存、自動儲存比較新（或同一秒）、文章不存在或是修訂版（Elementor 自己會拒絕）時放行。
	 *
	 * @param string $name  ability 名稱。
	 * @param mixed  $input 已驗證的輸入。
	 * @return true|\WP_Error
	 */
	public static function stale_autosave( string $name, $input ) {
		if ( 'elementor/publish-document' !== $name || ! is_array( $input ) ) {
			return true;
		}
		$id = self::canonical_id( $input['post_id'] ?? null );
		if ( $id <= 0 || wp_is_post_revision( $id ) ) {
			return true;
		}
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			return true;
		}
		$auto = wp_get_post_autosave( $id, get_current_user_id() );
		if ( ! $auto instanceof \WP_Post ) {
			return true;
		}
		$auto_ts = strtotime( $auto->post_modified_gmt . ' UTC' );
		$live_ts = strtotime( $post->post_modified_gmt . ' UTC' );
		if ( false === $auto_ts || false === $live_ts || $auto_ts >= $live_ts ) {
			return true;
		}
		return new \WP_Error(
			'elementor_stale_autosave',
			"文章 #{$id} 有綁定帳號的待發布內容（自動儲存修訂版 #{$auto->ID}，{$auto->post_modified_gmt} UTC），但正式版之後又被改過（{$post->post_modified_gmt} UTC）。"
			. 'publish-document 會用這份比較舊的內容整份蓋掉正式版，之後的改動就不見了，所以沒有執行、也沒有建立核准單（核准後重送也會再檢查）。'
			. '請使用者到 Elementor 編輯器打開這頁，確認要留哪個版本後自己發布，或捨棄這份待發布內容；不要再用 publish-document 發布這一頁。'
		);
	}

	/**
	 * 正整數或純數字字串 → 整數；其他（含 0、負數、小數、前後空白、正負號、科學記號）回 0。
	 *
	 * @param mixed $raw 原始值。
	 */
	public static function canonical_id( $raw ): int {
		if ( is_int( $raw ) ) {
			return $raw > 0 ? $raw : 0;
		}
		if ( is_string( $raw ) && '' !== $raw && ctype_digit( $raw ) ) {
			$id = (int) $raw;
			return $id > 0 ? $id : 0;
		}
		return 0;
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 輸入裡指到文章的參數：path（顯示用）、raw（原值）、edit（要不要先查 edit_post）。null 當沒帶。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array<int, array{path: string, raw: mixed, edit: bool}>
	 */
	private static function post_refs( array $input ): array {
		$refs = [];
		foreach ( self::POST_ID_KEYS as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$refs[] = [ 'path' => $key, 'raw' => $input[ $key ], 'edit' => true ];
			}
		}
		if ( is_array( $input['operations'] ?? null ) ) {
			foreach ( array_values( $input['operations'] ) as $i => $op ) {
				if ( is_array( $op ) && isset( $op['post_id'] ) ) {
					$refs[] = [ 'path' => 'operations[' . $i . '].post_id', 'raw' => $op['post_id'], 'edit' => true ];
				}
			}
		}
		foreach ( self::SITE_PART_ONLY_KEYS as $key ) {
			if ( ! isset( $input[ $key ] ) ) {
				continue;
			}
			if ( is_array( $input[ $key ] ) ) {
				foreach ( array_values( $input[ $key ] ) as $i => $raw ) {
					$refs[] = [ 'path' => $key . '[' . $i . ']', 'raw' => $raw, 'edit' => false ];
				}
			} else {
				$refs[] = [ 'path' => $key, 'raw' => $input[ $key ], 'edit' => false ];
			}
		}
		return $refs;
	}

	/**
	 * 照 schema 找輸入裡格式不對的整數 ID（見 id_format_error()）。回「路徑=值」清單。
	 *
	 * @param array<string, mixed> $schema schema（或其中一段）。
	 * @param mixed                $value  對應的輸入值。
	 * @param string               $path   目前路徑。
	 * @param int                  $depth  深度（超過 12 層不再往下）。
	 * @return string[]
	 */
	private static function bad_ids( array $schema, $value, string $path, int $depth ): array {
		if ( $depth > 12 || ! is_array( $value ) ) {
			return [];
		}
		$out   = [];
		$props = self::merged_properties( $schema );
		foreach ( $props as $key => $prop ) {
			if ( ! is_string( $key ) || ! is_array( $prop ) || ! isset( $value[ $key ] ) ) {
				continue;
			}
			$child = $value[ $key ];
			$where = '' === $path ? $key : $path . '.' . $key;
			if ( self::is_id_key( $key ) && self::has_type( $prop, 'integer' ) ) {
				if ( ! is_array( $child ) && 0 === self::canonical_id( $child ) ) {
					$out[] = $where . '=' . self::show( $child );
				}
				continue;
			}
			if ( self::is_id_key( $key ) && is_array( $prop['items'] ?? null ) && self::has_type( $prop['items'], 'integer' ) ) {
				if ( is_array( $child ) ) {
					foreach ( $child as $i => $item ) {
						if ( null !== $item && 0 === self::canonical_id( $item ) ) {
							$out[] = $where . '[' . $i . ']=' . self::show( $item );
						}
					}
				}
				continue;
			}
			$out = array_merge( $out, self::bad_ids( $prop, $child, $where, $depth + 1 ) );
		}
		$items = self::merged_items( $schema );
		if ( null !== $items ) {
			foreach ( $value as $i => $item ) {
				if ( is_int( $i ) ) {
					$out = array_merge( $out, self::bad_ids( $items, $item, $path . '[' . $i . ']', $depth + 1 ) );
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * schema 的 properties，連同 oneOf／anyOf／allOf 各分支的（同名的取第一個）。
	 *
	 * @param array<string, mixed> $schema schema。
	 * @return array<string, mixed>
	 */
	private static function merged_properties( array $schema ): array {
		$props = is_array( $schema['properties'] ?? null ) ? $schema['properties'] : [];
		foreach ( [ 'oneOf', 'anyOf', 'allOf' ] as $kw ) {
			foreach ( is_array( $schema[ $kw ] ?? null ) ? $schema[ $kw ] : [] as $branch ) {
				if ( is_array( $branch ) && is_array( $branch['properties'] ?? null ) ) {
					$props += $branch['properties'];
				}
			}
		}
		return $props;
	}

	/**
	 * schema 的 items（陣列的元素 schema），連同 oneOf／anyOf／allOf 分支的；沒有回 null。
	 *
	 * @param array<string, mixed> $schema schema。
	 * @return array<string, mixed>|null
	 */
	private static function merged_items( array $schema ): ?array {
		if ( is_array( $schema['items'] ?? null ) ) {
			return $schema['items'];
		}
		foreach ( [ 'oneOf', 'anyOf', 'allOf' ] as $kw ) {
			foreach ( is_array( $schema[ $kw ] ?? null ) ? $schema[ $kw ] : [] as $branch ) {
				if ( is_array( $branch ) && is_array( $branch['items'] ?? null ) ) {
					return $branch['items'];
				}
			}
		}
		return null;
	}

	/**
	 * 參數名是不是 ID（id、…_id、…_ids）。
	 *
	 * @param string $key 參數名。
	 */
	private static function is_id_key( string $key ): bool {
		return 1 === preg_match( '/(?:^|_)ids?$/', $key );
	}

	/**
	 * schema 的 type 有沒有這個型別（字串或型別陣列）。
	 *
	 * @param array<string, mixed> $schema schema。
	 * @param string               $type   型別。
	 */
	private static function has_type( array $schema, string $type ): bool {
		$t = $schema['type'] ?? null;
		return is_string( $t ) ? $type === $t : ( is_array( $t ) && in_array( $type, $t, true ) );
	}

	/**
	 * 錯誤訊息裡顯示原值（字串加引號、小數保留小數點）。
	 *
	 * @param mixed $value 值。
	 */
	private static function show( $value ): string {
		if ( is_string( $value ) ) {
			return '"' . mb_substr( $value, 0, 40 ) . '"';
		}
		if ( is_float( $value ) ) {
			return is_finite( $value ) && floor( $value ) === $value ? number_format( $value, 1, '.', '' ) : (string) $value;
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		return is_int( $value ) ? (string) $value : gettype( $value );
	}
}
