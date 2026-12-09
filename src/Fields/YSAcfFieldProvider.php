<?php
/**
 * 欄位層：Advanced Custom Fields 的欄位（id＝acf，1.4.0）。
 *
 * - 物件：文章（ACF post_id＝文章 ID）、分類項目（term_<ID>）、使用者（user_<ID>）、ACF PRO 的選項頁（object_type option，subtype＝選項頁的 post_id，例 options）。
 * - 只列欄位群組的位置規則（location）對得上這個物件的欄位（文章看類型與文章本身、分類項目看分類法、使用者看「新增／編輯」表單與角色、選項頁看頁面）。
 *   選項頁只列綁定帳號有該頁 capability 的。
 * - 寫入照 ACF 的 field key（acf_update_value），值先照欄位類型驗證並轉成 ACF 的格式：
 *   日期 YYYY-MM-DD ↔ Ymd；是非 true/false ↔ 1/0；選項只收 choices 裡的值（允許自訂的例外）；圖片、檔案、相簿、文章、分類、使用者收 ID 並檢查存在、類型、分類法、角色；
 *   group 是 { 子欄位名稱: 值 }（只寫有送的子欄位）；repeater 是列的陣列（整組換掉）；flexible 每列帶 acf_fc_layout。
 * - clone、icon_picker 只讀；message、tab、accordion 這類沒有值的不列。password 類型是秘密（一律遮蔽）。
 * - taxonomy 欄位開了 save_terms 時，ACF 會同時改文章的分類（還原只還原欄位值，不還原分類）。
 * - 還原：寫入前拍下欄位名稱（含 _名稱 參照與 名稱_ 開頭的子欄位）的原始 meta 或 option，失敗時整組放回。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Fields;

use YangSheep\MCP\Security\YSErrorSanitizer;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Modules\YSModulePii;

defined( 'ABSPATH' ) || exit;

final class YSAcfFieldProvider implements YSFieldProvider, YSFieldRestorable {

	/** 沒有值的欄位類型（不列）。 */
	private const NO_VALUE = [ 'message', 'tab', 'accordion', 'separator', 'output' ];

	/** 只讀的欄位類型。 */
	private const READ_ONLY = [ 'clone', 'icon_picker' ];

	/** repeater、flexible 的列數上限、巢狀深度上限。 */
	private const MAX_ROWS  = 200;
	private const MAX_DEPTH = 6;

	/** ACF 有沒有載入。 */
	public static function available(): bool {
		return function_exists( 'acf_get_field_groups' ) && function_exists( 'acf_get_fields' ) && function_exists( 'acf_update_value' ) && function_exists( 'acf_get_value' );
	}

	/** {@inheritDoc} */
	public function id(): string {
		return 'acf';
	}

	/** {@inheritDoc} */
	public function supports( string $object_type, string $subtype ): bool {
		if ( 'option' === $object_type ) {
			return isset( self::option_pages()[ $subtype ] );
		}
		return in_array( $object_type, [ 'post', 'term', 'user' ], true ) && YSFieldAccess::subtype_open( $object_type, $subtype );
	}

	/**
	 * ACF PRO 選項頁（綁定帳號有權限的）：post_id => { title, capability, pages }。沒有 PRO 回空陣列。
	 *
	 * @return array<string, array{title: string, capability: string, pages: string[]}>
	 */
	public static function option_pages(): array {
		if ( ! function_exists( 'acf_get_options_pages' ) ) {
			return [];
		}
		$out = [];
		foreach ( (array) acf_get_options_pages() as $page ) {
			if ( ! is_array( $page ) ) {
				continue;
			}
			$pid = (string) ( $page['post_id'] ?? 'options' );
			$cap = (string) ( $page['capability'] ?? 'edit_posts' );
			if ( '' === $pid || ! current_user_can( '' !== $cap ? $cap : 'edit_posts' ) ) {
				continue;
			}
			$out[ $pid ]            = $out[ $pid ] ?? [
				'title'      => wp_strip_all_tags( (string) ( $page['page_title'] ?? $page['menu_title'] ?? $pid ) ),
				'capability' => '' !== $cap ? $cap : 'edit_posts',
				'pages'      => [],
			];
			$out[ $pid ]['pages'][] = (string) ( $page['menu_slug'] ?? '' );
		}
		return $out;
	}

	/**
	 * 選項頁要的能力（YSFieldRegistry::option_cap() 用）。
	 */
	public function option_capability( string $subtype ): string {
		return (string) ( self::option_pages()[ $subtype ]['capability'] ?? '' );
	}

	/** {@inheritDoc} */
	public function fields( string $object_type, string $subtype, $object_id = 0 ): array {
		if ( ! $this->supports( $object_type, $subtype ) ) {
			return [];
		}
		$out    = [];
		$target = self::target( $object_type, $subtype, $object_id );
		foreach ( $this->visible( $object_type, $subtype, $object_id ) as $name => $field ) {
			$desc     = $this->describe( $field, 0 );
			$pii      = YSModulePii::is_pii_name( (string) $name ) || YSModulePii::is_pii_name( (string) ( $field['label'] ?? '' ) );
			$storage  = [
				'kind' => 'acf',
				'key'  => (string) $field['key'],
			];
			// 存放位置照 acf_decode_post_id：選項頁的 post_id 是 options 這類字串才是 option，是數字、user_1、term_2 時存在那個物件的 meta。
			if ( null !== $target && 'option' === $target['kind'] ) {
				$storage['option'] = $target['id'] . '_' . $name;
			} elseif ( null !== $target && 'option' === $object_type ) {
				$storage['meta_key']  = (string) $name;
				$storage['meta_type'] = $target['type'];
				$storage['object_id'] = $target['id'];
			} elseif ( 'option' !== $object_type ) {
				$storage['meta_key'] = (string) $name;
			}
			if ( 'option' === $object_type && null === $target ) {
				$desc['writable'] = false;
				$desc['reason']   = self::unsupported_target( $subtype );
			}
			$note  = trim( wp_strip_all_tags( (string) ( $field['instructions'] ?? '' ) ) );
			$out[] = [
				'name'            => (string) $name,
				'provider'        => 'acf',
				'label'           => '' !== (string) ( $field['label'] ?? '' ) ? wp_strip_all_tags( (string) $field['label'] ) : (string) $name,
				'type'            => $desc['type'],
				'required'        => ! empty( $field['required'] ),
				'options'         => $desc['options'],
				'schema'          => $desc['schema'],
				'writable'        => $desc['writable'],
				'readonly_reason' => $desc['reason'],
				'pii'             => $pii,
				'secret'          => 'password' === $field['type'] || YSSecretMasker::is_secret_name( (string) $name ),
				'storage'         => $storage,
				'description'     => mb_substr( 'ACF 欄位群組「' . (string) ( $field['_ys_group'] ?? '' ) . '」' . ( '' !== $note ? '：' . $note : '' ) . ( 'taxonomy' === $field['type'] && ! empty( $field['save_terms'] ) ? '（save_terms 開著：也會改文章的分類）' : '' ), 0, 500 ),
			];
		}
		return $out;
	}

	/** {@inheritDoc} */
	public function read( string $object_type, string $subtype, $object_id, array $names, array $opts ): array {
		$pid = self::acf_post_id( $object_type, $subtype, $object_id );
		if ( null === $pid ) {
			return [];
		}
		$fields = $this->visible( $object_type, $subtype, $object_id );
		$out    = [];
		foreach ( $names as $name ) {
			$name = (string) $name;
			if ( ! isset( $fields[ $name ] ) ) {
				continue;
			}
			$raw          = acf_get_value( $pid, $fields[ $name ] );
			$out[ $name ] = $this->to_ai( $fields[ $name ], $raw, ! empty( $opts['include_pii'] ), 0, ! empty( $opts['raw_secrets'] ) );
		}
		return $out;
	}

	/** {@inheritDoc} */
	public function prepare( string $object_type, string $subtype, $object_id, array $values, array $ctx ): array {
		$fields   = $this->visible( $object_type, $subtype, $object_id );
		$prepared = [];
		$errors   = [];
		// 選項頁的 post_id 存在 ACF 的 block、woo_order 這類位置：沒辦法快照還原，不寫。
		$blocked = 'option' === $object_type && null === self::target( $object_type, $subtype, $object_id ) ? self::unsupported_target( $subtype ) : '';
		foreach ( $values as $name => $value ) {
			$name = (string) $name;
			if ( '' !== $blocked && isset( $fields[ $name ] ) ) {
				$errors[] = self::error( $name, 'ys_mcp_fields_readonly', '欄位 ' . $name . ' 只能讀：' . $blocked );
				continue;
			}
			if ( ! isset( $fields[ $name ] ) ) {
				$errors[] = self::error( $name, 'ys_mcp_fields_unknown', 'ACF 欄位 ' . $name . ' 的欄位群組對這個物件不適用（位置規則對不上）。' );
				continue;
			}
			$field = $fields[ $name ];
			$desc  = $this->describe( $field, 0 );
			if ( ! $desc['writable'] ) {
				$errors[] = self::error( $name, 'ys_mcp_fields_readonly', '欄位 ' . $name . ' 只能讀：' . $desc['reason'] );
				continue;
			}
			if ( self::is_empty( $value ) && ! empty( $field['required'] ) ) {
				$errors[] = self::error( $name, 'ys_mcp_fields_required', '欄位 ' . $name . ' 是必填，不能清空。' );
				continue;
			}
			$conv = null;
			if ( null !== $value ) {
				$conv = $this->to_acf( $field, $value, $name, 0 );
				if ( is_wp_error( $conv ) ) {
					$errors[] = self::error( $name, $conv->get_error_code(), $conv->get_error_message() );
					continue;
				}
			}
			// ACF 自己的驗證（必填規則、欄位類型的檢查、站上加的 acf/validate_value filter），跟後台存檔一樣；清空時用空值驗。
			$why = self::acf_validate( $field, null === $conv ? self::empty_value( $field ) : $conv );
			if ( '' !== $why ) {
				$errors[] = self::error( $name, 'ys_mcp_fields_invalid', '欄位 ' . $name . '：' . $why );
				continue;
			}
			$prepared[ $name ] = [
				'key'   => (string) $field['key'],
				'value' => $conv,
			];
		}
		return [
			'prepared' => $prepared,
			'errors'   => $errors,
			'warnings' => [],
		];
	}

	/**
	 * 跑 ACF 的驗證（acf_validate_value：必填、欄位類型的 validate_value、acf/validate_value filter；group、repeater 會往下驗子欄位）。
	 * ACF 的驗證錯誤清單是全域的：驗完把這次加的拿掉，還原成原本的。
	 *
	 * @param array<string, mixed> $field ACF 欄位。
	 * @param mixed                $value ACF 格式的值（同後台表單送出的格式）。
	 * @return string 錯誤訊息（空字串＝通過）。
	 */
	private static function acf_validate( array $field, $value ): string {
		if ( ! function_exists( 'acf_validate_value' ) || ! function_exists( 'acf_get_validation_errors' ) || ! function_exists( 'acf_reset_validation_errors' ) || ! function_exists( 'acf_add_validation_error' ) ) {
			return '';
		}
		$field += [
			'_name'    => (string) ( $field['name'] ?? '' ),
			'label'    => (string) ( $field['name'] ?? '' ),
			'required' => 0,
		];
		// acf_get_validation_errors() 沒有錯誤時回 false。
		$list = static function (): array {
			$errors = acf_get_validation_errors();
			return is_array( $errors ) ? array_values( $errors ) : [];
		};
		$before = $list();
		$ok     = false;
		$thrown = '';
		try {
			$ok = acf_validate_value( $value, $field, 'acf[' . $field['key'] . ']' );
		} catch ( \Throwable $e ) {
			// 例外原文只寫進伺服器的 error_log，回給 AI 的是固定文字。
			$thrown = YSErrorSanitizer::from_exception( 'ys_mcp_fields_invalid', 'ACF 驗證時出錯（細節記在伺服器的錯誤紀錄）。', 'ACF 欄位 ' . (string) ( $field['name'] ?? '' ) . ' 驗證', $e )->get_error_message();
		}
		$after = $list();
		$added = array_slice( $after, count( $before ) );
		if ( [] !== $added || count( $after ) !== count( $before ) ) {
			acf_reset_validation_errors();
			foreach ( $before as $error ) {
				acf_add_validation_error( (string) ( $error['input'] ?? '' ), (string) ( $error['message'] ?? '' ) );
			}
		}
		if ( '' !== $thrown ) {
			return $thrown;
		}
		if ( $ok && [] === $added ) {
			return '';
		}
		$messages = [];
		foreach ( $added as $error ) {
			$messages[] = mb_substr( trim( wp_strip_all_tags( (string) ( is_array( $error ) ? ( $error['message'] ?? '' ) : $error ) ) ), 0, 300 );
		}
		$messages = array_values( array_unique( array_filter( $messages ) ) );
		return [] !== $messages ? implode( ' ', $messages ) : 'ACF 驗證不通過。';
	}

	/**
	 * 清空時給 ACF 驗證的空值（同後台表單清空後送出的值）。
	 *
	 * @param array<string, mixed> $field ACF 欄位。
	 * @return string|array<int, mixed>
	 */
	private static function empty_value( array $field ) {
		$type = (string) ( $field['type'] ?? '' );
		return in_array( $type, [ 'checkbox', 'gallery', 'relationship', 'repeater', 'flexible_content' ], true ) || ( ! empty( $field['multiple'] ) && in_array( $type, [ 'select', 'post_object', 'page_link', 'user' ], true ) ) ? [] : '';
	}

	/**
	 * 欄位（含 group、repeater、flexible 的子欄位）裡開了 save_terms 的 taxonomy 欄位的分類法。
	 *
	 * @param array<string, mixed> $field ACF 欄位。
	 * @return string[]
	 */
	private static function term_taxonomies( array $field, int $depth = 0 ): array {
		if ( $depth > self::MAX_DEPTH ) {
			return [];
		}
		$out = [];
		if ( 'taxonomy' === (string) ( $field['type'] ?? '' ) && ! empty( $field['save_terms'] ) && '' !== (string) ( $field['taxonomy'] ?? '' ) ) {
			$out[] = (string) $field['taxonomy'];
		}
		$subs = (array) ( $field['sub_fields'] ?? [] );
		foreach ( (array) ( $field['layouts'] ?? [] ) as $layout ) {
			$subs = array_merge( $subs, is_array( $layout ) ? (array) ( $layout['sub_fields'] ?? [] ) : [] );
		}
		foreach ( $subs as $sub ) {
			if ( is_array( $sub ) ) {
				$out = array_merge( $out, self::term_taxonomies( $sub, $depth + 1 ) );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** {@inheritDoc} */
	public function write( string $object_type, string $subtype, $object_id, array $prepared ) {
		$pid = self::acf_post_id( $object_type, $subtype, $object_id );
		if ( null === $pid ) {
			return new \WP_Error( 'ys_mcp_fields_object_id', '寫入 ACF 欄位要有物件 ID（新物件請先建立再寫）。' );
		}
		if ( null === self::target( $object_type, $subtype, $object_id ) ) {
			return new \WP_Error( 'ys_mcp_fields_readonly', self::unsupported_target( $pid ) );
		}
		$fields = $this->visible( $object_type, $subtype, $object_id );
		foreach ( $prepared as $name => $item ) {
			$name  = (string) $name;
			$field = $fields[ $name ] ?? null;
			if ( null === $field || ! is_array( $item ) || (string) $field['key'] !== (string) ( $item['key'] ?? '' ) ) {
				self::flush();
				return new \WP_Error( 'ys_mcp_fields_changed', 'ACF 欄位 ' . $name . ' 在驗證之後變了（欄位群組或位置規則被改過），沒有寫入。' );
			}
			if ( null === $item['value'] ) {
				acf_delete_value( $pid, $field );
			} else {
				acf_update_value( $item['value'], $pid, $field );
			}
		}
		self::flush();
		return true;
	}

	/** {@inheritDoc} */
	public function snapshot( string $object_type, string $subtype, $object_id, array $prepared ): array {
		$names  = array_map( 'strval', array_keys( $prepared ) );
		$target = self::target( $object_type, $subtype, $object_id );
		if ( null === $target ) {
			return [
				'names'  => $names,
				'target' => null,
			];
		}
		// 只拍這次會寫到的鍵：欄位名稱與 _名稱，group 的子欄位，repeater／flexible 新舊兩邊的每一列（不拿前綴去比，免得拍到 rank_math_* 這類別人的鍵）。
		$fields = $this->visible( $object_type, $subtype, $object_id );
		$old    = static fn( string $base ) => self::stored( $target, $base );
		$bases  = [];
		foreach ( $prepared as $name => $item ) {
			$field = $fields[ (string) $name ] ?? null;
			if ( is_array( $field ) ) {
				$bases = array_merge( $bases, $this->bases( $field, (string) $field['name'], is_array( $item ) ? ( $item['value'] ?? null ) : null, $old, 0 ) );
			}
		}
		$keys = self::store_keys( $target, $bases );
		return [
			'names'  => $names,
			'target' => $target,
			'keys'   => $keys,
			'rows'   => self::raw_rows( $target, $keys ),
			'terms'  => $this->object_terms( $object_type, $subtype, $object_id, $names, $target ),
		];
	}

	/**
	 * ACF 的 post_id 實際存在哪裡（照 acf_decode_post_id）：post、term、user、comment 的 meta，或 option（id 是名稱前綴）。
	 * 選項頁的 post_id 可以是數字（存在那篇文章的 meta）、user_1、term_2 這類；block、woo_order 這類不支援（回 null）。
	 *
	 * @param int|string $object_id 物件 ID。
	 * @return array{kind: string, type: string, id: int|string}|null
	 */
	public static function target( string $object_type, string $subtype, $object_id ): ?array {
		$pid = self::acf_post_id( $object_type, $subtype, $object_id );
		if ( null === $pid ) {
			return null;
		}
		if ( function_exists( 'acf_decode_post_id' ) ) {
			$decoded = (array) acf_decode_post_id( $pid );
		} elseif ( is_numeric( $pid ) ) {
			$decoded = [
				'type' => 'post',
				'id'   => (int) $pid,
			];
		} elseif ( preg_match( '/^(term|user|comment)_(\d+)$/', (string) $pid, $m ) ) {
			$decoded = [
				'type' => $m[1],
				'id'   => (int) $m[2],
			];
		} else {
			$decoded = [
				'type' => 'option',
				'id'   => (string) $pid,
			];
		}
		$type = (string) ( $decoded['type'] ?? '' );
		$id   = $decoded['id'] ?? 0;
		if ( in_array( $type, [ 'post', 'term', 'user', 'comment' ], true ) && is_numeric( $id ) && (int) $id > 0 ) {
			return [
				'kind' => 'meta',
				'type' => $type,
				'id'   => (int) $id,
			];
		}
		if ( 'option' === $type && is_scalar( $id ) && '' !== (string) $id ) {
			return [
				'kind' => 'option',
				'type' => 'option',
				'id'   => (string) $id,
			];
		}
		return null;
	}

	/**
	 * 欄位寫入時會動到的值鍵（不含 _參照鍵；存放位置換算見 store_keys）：自己、group 的子欄位、repeater／flexible 新舊列數取大的每一列。
	 *
	 * @param array<string, mixed> $field ACF 欄位。
	 * @param string               $base  這個欄位的鍵（最外層是名稱，子欄位是 名稱_子名稱、名稱_列_子名稱）。
	 * @param mixed                $new   要寫的 ACF 格式值（null＝刪除）。
	 * @param callable             $old   fn( string $base ): mixed 目前存的值。
	 * @return string[]
	 */
	private function bases( array $field, string $base, $new, callable $old, int $depth ): array {
		$out = [ $base ];
		if ( $depth > self::MAX_DEPTH ) {
			return $out;
		}
		$subs = static function ( $list ): array {
			$keep = [];
			foreach ( is_array( $list ) ? $list : [] as $sub ) {
				if ( is_array( $sub ) && '' !== (string) ( $sub['name'] ?? '' ) && ! in_array( (string) ( $sub['type'] ?? '' ), self::NO_VALUE, true ) ) {
					$keep[ (string) $sub['name'] ] = $sub;
				}
			}
			return $keep;
		};
		$type = (string) ( $field['type'] ?? '' );
		if ( 'group' === $type ) {
			foreach ( $subs( $field['sub_fields'] ?? [] ) as $name => $sub ) {
				$out = array_merge( $out, $this->bases( $sub, $base . '_' . $name, is_array( $new ) ? ( $new[ $sub['key'] ] ?? null ) : null, $old, $depth + 1 ) );
			}
			return $out;
		}
		if ( 'repeater' !== $type && 'flexible_content' !== $type ) {
			return $out;
		}
		$rows = is_array( $new ) ? array_values( $new ) : [];
		$was  = $old( $base );
		if ( 'repeater' === $type ) {
			$count   = max( count( $rows ), is_numeric( $was ) ? (int) $was : 0 );
			$layouts = [];
		} else {
			$was     = is_array( $was ) ? array_values( $was ) : [];
			$count   = max( count( $rows ), count( $was ) );
			$layouts = [];
			foreach ( (array) ( $field['layouts'] ?? [] ) as $layout ) {
				if ( is_array( $layout ) && '' !== (string) ( $layout['name'] ?? '' ) ) {
					$layouts[ (string) $layout['name'] ] = $subs( $layout['sub_fields'] ?? [] );
				}
			}
		}
		$count = min( $count, 2000 );
		for ( $i = 0; $i < $count; $i++ ) {
			$row = is_array( $rows[ $i ] ?? null ) ? $rows[ $i ] : [];
			if ( 'repeater' === $type ) {
				$row_subs = $subs( $field['sub_fields'] ?? [] );
			} else {
				// 新舊兩邊這一列的版型可能不同：兩個版型的子欄位都算。
				$row_subs = [];
				foreach ( array_unique( [ (string) ( $row['acf_fc_layout'] ?? '' ), is_scalar( $was[ $i ] ?? null ) ? (string) $was[ $i ] : '' ] ) as $layout ) {
					$row_subs += $layouts[ $layout ] ?? [];
				}
			}
			foreach ( $row_subs as $name => $sub ) {
				$out = array_merge( $out, $this->bases( $sub, $base . '_' . $i . '_' . $name, $row[ $sub['key'] ] ?? null, $old, $depth + 1 ) );
			}
		}
		return $out;
	}

	/**
	 * 值鍵換成實際的 meta 鍵或 option 名（各加上 ACF 的 _參照鍵）。
	 *
	 * @param array{kind: string, type: string, id: int|string} $target target()。
	 * @param string[]                                          $bases  值鍵。
	 * @return string[]
	 */
	private static function store_keys( array $target, array $bases ): array {
		$out = [];
		foreach ( array_unique( $bases ) as $base ) {
			$name  = 'option' === $target['kind'] ? $target['id'] . '_' . $base : $base;
			$out[] = $name;
			$out[] = '_' . $name;
		}
		$out = array_values( array_unique( $out ) );
		sort( $out );
		return $out;
	}

	/**
	 * 目前存的值（值鍵；給 bases() 看舊的列數與版型）。
	 *
	 * @param array{kind: string, type: string, id: int|string} $target target()。
	 * @return mixed
	 */
	private static function stored( array $target, string $base ) {
		if ( 'option' === $target['kind'] ) {
			return get_option( $target['id'] . '_' . $base, null );
		}
		return get_metadata( $target['type'], (int) $target['id'], $base, true );
	}

	/**
	 * 開了 save_terms 的 taxonomy 欄位（含子欄位）寫入時，ACF 也會改物件的分類（wp_set_object_terms）。
	 * 快照記下這些分類法目前的分類項目 ID，還原時一併放回去。
	 *
	 * @param int|string                                        $object_id 物件 ID。
	 * @param string[]                                          $names     欄位名稱。
	 * @param array{kind: string, type: string, id: int|string} $target    target()（ACF 用解出來的 ID 設分類）。
	 * @return array<string, int[]> 分類法 => 排序後的分類項目 ID。
	 */
	private function object_terms( string $object_type, string $subtype, $object_id, array $names, array $target ): array {
		$id = 'meta' === $target['kind'] ? (int) $target['id'] : 0;
		if ( $id <= 0 ) {
			return [];
		}
		$fields = $this->visible( $object_type, $subtype, $object_id );
		$taxes  = [];
		foreach ( $names as $name ) {
			if ( isset( $fields[ $name ] ) ) {
				$taxes = array_merge( $taxes, self::term_taxonomies( $fields[ $name ] ) );
			}
		}
		$out = [];
		foreach ( array_unique( $taxes ) as $tax ) {
			if ( ! taxonomy_exists( $tax ) ) {
				continue;
			}
			$ids = wp_get_object_terms( $id, $tax, [ 'fields' => 'ids', 'update_term_meta_cache' => false ] );
			if ( is_wp_error( $ids ) ) {
				continue;
			}
			$ids = array_map( 'intval', $ids );
			sort( $ids );
			$out[ $tax ] = $ids;
		}
		return $out;
	}

	/** {@inheritDoc} */
	public function restore( string $object_type, string $subtype, $object_id, array $snapshot ) {
		$names  = array_map( 'strval', (array) ( $snapshot['names'] ?? [] ) );
		$target = is_array( $snapshot['target'] ?? null ) ? $snapshot['target'] : null;
		if ( null === $target ) {
			// 快照時就沒有存放位置（沒有物件或不支援的 post_id）：write() 對這種物件一律不寫，沒有東西要還原。
			return true;
		}
		$keys = array_map( 'strval', (array) ( $snapshot['keys'] ?? [] ) );
		$rows = (array) ( $snapshot['rows'] ?? [] );
		$now  = self::raw_rows( $target, $keys );
		$id   = 'meta' === $target['kind'] ? (int) $target['id'] : 0;
		if ( 'option' === $target['kind'] ) {
			$autoload = function_exists( 'acf_get_setting' ) ? (bool) acf_get_setting( 'autoload' ) : null;
			foreach ( array_keys( $now ) as $option ) {
				delete_option( (string) $option );
			}
			foreach ( $rows as $option => $value ) {
				update_option( (string) $option, $value, $autoload );
			}
		} else {
			foreach ( array_keys( $now ) as $key ) {
				delete_metadata( $target['type'], $id, (string) $key );
			}
			foreach ( $rows as $key => $values ) {
				foreach ( (array) $values as $value ) {
					add_metadata( $target['type'], $id, (string) $key, wp_slash( $value ) );
				}
			}
		}
		self::flush();
		$after = self::raw_rows( $target, $keys );
		$ok    = self::rows_same( $after, $rows );
		// save_terms 改過的分類放回原本的（快照沒有 terms＝不用還原）。
		$bad_taxes = [];
		foreach ( (array) ( $snapshot['terms'] ?? [] ) as $tax => $ids ) {
			$tax = (string) $tax;
			$ids = array_map( 'intval', (array) $ids );
			$set = wp_set_object_terms( $id, $ids, $tax, false );
			$now = is_wp_error( $set ) ? $set : wp_get_object_terms( $id, $tax, [ 'fields' => 'ids', 'update_term_meta_cache' => false ] );
			$now = is_wp_error( $now ) ? null : array_map( 'intval', $now );
			if ( null !== $now ) {
				sort( $now );
				sort( $ids );
			}
			if ( $now !== $ids ) {
				$bad_taxes[] = $tax;
			}
		}
		if ( $ok && [] === $bad_taxes ) {
			return true;
		}
		return new \WP_Error( 'ys_mcp_fields_restore_failed', 'ACF 欄位沒能完整還原：' . implode( '、', $names ) . ( [] !== $bad_taxes ? '（分類：' . implode( '、', $bad_taxes ) . '）' : '' ) . '。' );
	}

	/**
	 * ACF 的 post_id（新物件或沒有物件回 null）。
	 *
	 * @param int|string $object_id 物件 ID。
	 */
	public static function acf_post_id( string $object_type, string $subtype, $object_id ) {
		$id = is_numeric( $object_id ) ? (int) $object_id : 0;
		switch ( $object_type ) {
			case 'post':
				return $id > 0 ? $id : null;
			case 'term':
				return $id > 0 ? 'term_' . $id : null;
			case 'user':
				return $id > 0 ? 'user_' . $id : null;
			case 'option':
				return '' !== $subtype ? $subtype : null;
		}
		return null;
	}

	/**
	 * 這個物件看得到的欄位（名稱 => ACF 欄位陣列，加上 _ys_group 群組標題）。同名只留第一個。
	 *
	 * @param int|string $object_id 物件 ID。
	 * @return array<string, array<string, mixed>>
	 */
	private function visible( string $object_type, string $subtype, $object_id ): array {
		$out = [];
		foreach ( $this->screens( $object_type, $subtype, $object_id ) as $screen ) {
			foreach ( (array) acf_get_field_groups( $screen ) as $group ) {
				if ( ! is_array( $group ) ) {
					continue;
				}
				foreach ( (array) acf_get_fields( $group ) as $field ) {
					$name = is_array( $field ) ? (string) ( $field['name'] ?? '' ) : '';
					if ( '' === $name || in_array( (string) ( $field['type'] ?? '' ), self::NO_VALUE, true ) || isset( $out[ $name ] ) ) {
						continue;
					}
					$field['_ys_group'] = wp_strip_all_tags( (string) ( $group['title'] ?? '' ) );
					$out[ $name ]       = $field;
				}
			}
		}
		return $out;
	}

	/**
	 * 位置規則用的畫面參數（同 ACF 後台編輯畫面）。
	 *
	 * @param int|string $object_id 物件 ID。
	 * @return array<int, array<string, mixed>>
	 */
	private function screens( string $object_type, string $subtype, $object_id ): array {
		$id = is_numeric( $object_id ) ? (int) $object_id : 0;
		switch ( $object_type ) {
			case 'post':
				return [ [ 'post_type' => $subtype ] + ( $id > 0 ? [ 'post_id' => $id ] : [] ) ];
			case 'term':
				return [ [ 'taxonomy' => $subtype ] ];
			case 'user':
				return [
					[
						'user_id'   => $id > 0 ? $id : 'new',
						'user_form' => 'edit',
					],
				];
			case 'option':
				$out = [];
				foreach ( self::option_pages()[ $subtype ]['pages'] ?? [] as $slug ) {
					$out[] = [ 'options_page' => $slug ];
				}
				return $out;
		}
		return [];
	}

	/**
	 * 欄位給 AI 看的型別、schema、選項、能不能寫。
	 *
	 * @param array<string, mixed> $field ACF 欄位。
	 * @return array{type: string, schema: array<string, mixed>, options: array<string, string>, writable: bool, reason: string}
	 */
	private function describe( array $field, int $depth ): array {
		$type     = (string) ( $field['type'] ?? '' );
		$options  = [];
		foreach ( is_array( $field['choices'] ?? null ) ? $field['choices'] : [] as $value => $label ) {
			$options[ (string) $value ] = wp_strip_all_tags( is_scalar( $label ) ? (string) $label : (string) $value );
		}
		$enum     = array_map( 'strval', array_keys( $options ) );
		$str      = [ 'type' => 'string' ];
		$int      = [
			'type'    => 'integer',
			'minimum' => 1,
		];
		$ints     = [
			'type'  => 'array',
			'items' => $int,
		];
		$multiple = ! empty( $field['multiple'] );
		$out      = [
			'type'     => 'text',
			'schema'   => $str,
			'options'  => $options,
			'writable' => true,
			'reason'   => '',
		];
		switch ( $type ) {
			case 'text':
			case 'password':
				if ( ! empty( $field['maxlength'] ) ) {
					$out['schema']['maxLength'] = (int) $field['maxlength'];
				}
				return $out;
			case 'textarea':
			case 'wysiwyg':
				$out['type'] = $type;
				return $out;
			case 'email':
				$out['type']   = 'email';
				return $out;
			case 'url':
			case 'oembed':
				$out['type'] = 'url';
				return $out;
			case 'color_picker':
				$out['type'] = 'color';
				return $out;
			case 'number':
			case 'range':
				$out['type']   = 'number';
				$out['schema'] = [ 'type' => 'number' ] + ( is_numeric( $field['min'] ?? '' ) ? [ 'minimum' => (float) $field['min'] ] : [] ) + ( is_numeric( $field['max'] ?? '' ) ? [ 'maximum' => (float) $field['max'] ] : [] );
				return $out;
			case 'true_false':
				$out['type']   = 'boolean';
				$out['schema'] = [ 'type' => 'boolean' ];
				return $out;
			case 'select':
				$item          = [ 'type' => 'string' ] + ( empty( $field['allow_custom'] ) && empty( $field['create_options'] ) ? [ 'enum' => $enum ] : [] );
				$out['type']   = $multiple ? 'multiselect' : 'select';
				$out['schema'] = $multiple ? [
					'type'  => 'array',
					'items' => $item,
				] : $item;
				return $out;
			case 'checkbox':
				$out['type']   = 'checkbox';
				$out['schema'] = [
					'type'  => 'array',
					'items' => [ 'type' => 'string' ] + ( empty( $field['allow_custom'] ) ? [ 'enum' => $enum ] : [] ),
				];
				return $out;
			case 'radio':
			case 'button_group':
				$out['type']   = 'radio';
				$out['schema'] = [ 'type' => 'string' ] + ( empty( $field['other_choice'] ) ? [ 'enum' => $enum ] : [] );
				return $out;
			case 'date_picker':
				$out['type']   = 'date';
				$out['schema'] = [
					'type'        => 'string',
					'pattern'     => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$',
					'description' => 'YYYY-MM-DD',
				];
				return $out;
			case 'date_time_picker':
				$out['type']   = 'datetime';
				$out['schema'] = [
					'type'        => 'string',
					'pattern'     => '^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}(:[0-9]{2})?$',
					'description' => 'YYYY-MM-DD HH:MM:SS（網站時區）',
				];
				return $out;
			case 'time_picker':
				$out['type']   = 'time';
				$out['schema'] = [
					'type'    => 'string',
					'pattern' => '^[0-9]{2}:[0-9]{2}(:[0-9]{2})?$',
				];
				return $out;
			case 'image':
			case 'file':
				$out['type']   = $type;
				$out['schema'] = $int + [ 'description' => '媒體庫附件 ID' ];
				return $out;
			case 'gallery':
				$out['type']   = 'gallery';
				$out['schema'] = $ints + [ 'description' => '圖片附件 ID 的陣列（整組換掉）' ];
				return $out;
			case 'post_object':
			case 'page_link':
				$out['type']   = $multiple ? 'posts' : 'post';
				$out['schema'] = $multiple ? $ints : $int;
				return $out;
			case 'relationship':
				$out['type']   = 'posts';
				$out['schema'] = $ints;
				return $out;
			case 'taxonomy':
				$many          = in_array( (string) ( $field['field_type'] ?? 'checkbox' ), [ 'checkbox', 'multi_select' ], true );
				$out['type']   = $many ? 'terms' : 'term';
				$out['schema'] = $many ? $ints : $int;
				return $out;
			case 'user':
				$out['type']   = $multiple ? 'users' : 'user';
				$out['schema'] = $multiple ? $ints : $int;
				return $out;
			case 'link':
				$out['type']   = 'json';
				$out['schema'] = [
					'type'                 => 'object',
					'properties'           => [
						'url'    => [ 'type' => 'string' ],
						'title'  => [ 'type' => 'string' ],
						'target' => [
							'type' => 'string',
							'enum' => [ '', '_blank' ],
						],
					],
					'required'             => [ 'url' ],
					'additionalProperties' => false,
				];
				return $out;
			case 'google_map':
				$out['type']   = 'json';
				$out['schema'] = [
					'type'       => 'object',
					'properties' => [
						'address' => [ 'type' => 'string' ],
						'lat'     => [ 'type' => 'number' ],
						'lng'     => [ 'type' => 'number' ],
						'zoom'    => [ 'type' => 'integer' ],
					],
					'required'   => [ 'lat', 'lng' ],
				];
				return $out;
			case 'group':
				$out['type']   = 'group';
				$out['schema'] = [
					'type'                 => 'object',
					'properties'           => $this->sub_schemas( (array) ( $field['sub_fields'] ?? [] ), $depth ),
					'additionalProperties' => false,
					'description'          => '只寫有送的子欄位',
				];
				$out['writable'] = $depth < self::MAX_DEPTH;
				$out['reason']   = $out['writable'] ? '' : '巢狀太深';
				return $out;
			case 'repeater':
				$out['type']   = 'repeater';
				$out['schema'] = [
					'type'        => 'array',
					'items'       => [
						'type'                 => 'object',
						'properties'           => $this->sub_schemas( (array) ( $field['sub_fields'] ?? [] ), $depth ),
						'additionalProperties' => false,
					],
					'maxItems'    => self::MAX_ROWS,
					'description' => '列的陣列，整組換掉（送比原本少的列＝刪掉多的列）',
				];
				$out['writable'] = $depth < self::MAX_DEPTH;
				$out['reason']   = $out['writable'] ? '' : '巢狀太深';
				return $out;
			case 'flexible_content':
				$layouts = [];
				foreach ( (array) ( $field['layouts'] ?? [] ) as $layout ) {
					if ( is_array( $layout ) && '' !== (string) ( $layout['name'] ?? '' ) ) {
						$layouts[ (string) $layout['name'] ] = [
							'type'                 => 'object',
							'properties'           => [ 'acf_fc_layout' => [ 'const' => (string) $layout['name'] ] ] + $this->sub_schemas( (array) ( $layout['sub_fields'] ?? [] ), $depth ),
							'required'             => [ 'acf_fc_layout' ],
							'additionalProperties' => false,
						];
					}
				}
				$out['type']     = 'flexible';
				$out['options']  = array_combine( array_keys( $layouts ), array_keys( $layouts ) ) ?: [];
				$out['schema']   = [
					'type'        => 'array',
					'items'       => [
						'type'  => 'object',
						'oneOf' => array_values( $layouts ),
					],
					'maxItems'    => self::MAX_ROWS,
					'description' => '列的陣列，每列的 acf_fc_layout 是版型名稱（整組換掉）',
				];
				$out['writable'] = $depth < self::MAX_DEPTH;
				$out['reason']   = $out['writable'] ? '' : '巢狀太深';
				return $out;
		}
		$out['type']     = 'json';
		$out['schema']   = [ 'type' => [ 'object', 'array', 'string', 'number', 'boolean', 'null' ] ];
		$out['writable'] = false;
		$out['reason']   = in_array( $type, self::READ_ONLY, true ) ? 'ACF 的 ' . $type . ' 欄位只能讀（請改它指向的欄位）。' : 'ACF 的 ' . $type . ' 欄位類型還不支援寫入。';
		return $out;
	}

	/**
	 * 子欄位的 schema（名稱 => schema）。
	 *
	 * @param array<int, mixed> $subs 子欄位。
	 * @return array<string, array<string, mixed>>
	 */
	private function sub_schemas( array $subs, int $depth ): array {
		$out = [];
		foreach ( $subs as $sub ) {
			if ( ! is_array( $sub ) || '' === (string) ( $sub['name'] ?? '' ) || in_array( (string) ( $sub['type'] ?? '' ), self::NO_VALUE, true ) ) {
				continue;
			}
			$desc                         = $this->describe( $sub, $depth + 1 );
			$out[ (string) $sub['name'] ] = $desc['schema'];
		}
		return $out;
	}

	/**
	 * ACF 存的值轉成給 AI 看的值。
	 *
	 * @param array<string, mixed> $field ACF 欄位。
	 * @param mixed                $raw         acf_get_value() 的值。
	 * @param bool                 $raw_secrets true＝秘密不遮（只給 YSFieldRegistry::hash() 算 HMAC，不回給 AI）。
	 * @return mixed
	 */
	private function to_ai( array $field, $raw, bool $include_pii, int $depth, bool $raw_secrets = false ) {
		$type = (string) ( $field['type'] ?? '' );
		$name = (string) ( $field['name'] ?? '' );
		if ( ! $raw_secrets && ( 'password' === $type || ( $depth > 0 && YSSecretMasker::is_secret_name( $name ) ) ) ) {
			return YSFieldAccess::masked( is_scalar( $raw ) ? (string) $raw : $raw );
		}
		if ( $depth > 0 && ! $include_pii && YSModulePii::is_pii_name( $name ) && ! in_array( $type, [ 'group', 'repeater', 'flexible_content' ], true ) ) {
			return YSFieldAccess::masked( $raw );
		}
		if ( null === $raw || false === $raw ) {
			return in_array( $type, [ 'true_false' ], true ) ? false : null;
		}
		switch ( $type ) {
			case 'number':
			case 'range':
				return is_numeric( $raw ) ? $raw + 0 : null;
			case 'true_false':
				return (bool) (int) $raw;
			case 'checkbox':
				return '' === $raw ? [] : array_values( array_map( 'strval', (array) $raw ) );
			case 'select':
				if ( ! empty( $field['multiple'] ) ) {
					return '' === $raw ? [] : array_values( array_map( 'strval', (array) $raw ) );
				}
				return is_array( $raw ) ? (string) reset( $raw ) : (string) $raw;
			case 'date_picker':
				$raw = (string) $raw;
				return preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $raw, $m ) ? $m[1] . '-' . $m[2] . '-' . $m[3] : ( '' === $raw ? null : $raw );
			case 'image':
			case 'file':
				return is_numeric( $raw ) && (int) $raw > 0 ? (int) $raw : null;
			case 'gallery':
			case 'relationship':
				return self::ints( $raw );
			case 'post_object':
			case 'page_link':
			case 'user':
				if ( ! empty( $field['multiple'] ) ) {
					return self::ints( $raw );
				}
				$one = is_array( $raw ) ? reset( $raw ) : $raw;
				return is_numeric( $one ) && (int) $one > 0 ? (int) $one : ( '' === $one ? null : $one );
			case 'taxonomy':
				$many = in_array( (string) ( $field['field_type'] ?? 'checkbox' ), [ 'checkbox', 'multi_select' ], true );
				if ( $many ) {
					return self::ints( $raw );
				}
				$one = is_array( $raw ) ? reset( $raw ) : $raw;
				return is_numeric( $one ) && (int) $one > 0 ? (int) $one : null;
			case 'group':
				$out = [];
				foreach ( (array) ( $field['sub_fields'] ?? [] ) as $sub ) {
					if ( is_array( $sub ) && '' !== (string) ( $sub['name'] ?? '' ) && ! in_array( (string) ( $sub['type'] ?? '' ), self::NO_VALUE, true ) ) {
						$out[ (string) $sub['name'] ] = $this->to_ai( $sub, is_array( $raw ) ? ( $raw[ $sub['key'] ] ?? $raw[ $sub['name'] ] ?? null ) : null, $include_pii, $depth + 1, $raw_secrets );
					}
				}
				return $out;
			case 'repeater':
				$rows = [];
				foreach ( is_array( $raw ) ? $raw : [] as $row ) {
					$item = [];
					foreach ( (array) ( $field['sub_fields'] ?? [] ) as $sub ) {
						if ( is_array( $sub ) && '' !== (string) ( $sub['name'] ?? '' ) && ! in_array( (string) ( $sub['type'] ?? '' ), self::NO_VALUE, true ) ) {
							$item[ (string) $sub['name'] ] = $this->to_ai( $sub, is_array( $row ) ? ( $row[ $sub['key'] ] ?? $row[ $sub['name'] ] ?? null ) : null, $include_pii, $depth + 1, $raw_secrets );
						}
					}
					$rows[] = $item;
				}
				return $rows;
			case 'flexible_content':
				$rows    = [];
				$layouts = [];
				foreach ( (array) ( $field['layouts'] ?? [] ) as $layout ) {
					if ( is_array( $layout ) ) {
						$layouts[ (string) ( $layout['name'] ?? '' ) ] = (array) ( $layout['sub_fields'] ?? [] );
					}
				}
				foreach ( is_array( $raw ) ? $raw : [] as $row ) {
					$layout = is_array( $row ) ? (string) ( $row['acf_fc_layout'] ?? '' ) : '';
					$item   = [ 'acf_fc_layout' => $layout ];
					foreach ( $layouts[ $layout ] ?? [] as $sub ) {
						if ( is_array( $sub ) && '' !== (string) ( $sub['name'] ?? '' ) && ! in_array( (string) ( $sub['type'] ?? '' ), self::NO_VALUE, true ) ) {
							$item[ (string) $sub['name'] ] = $this->to_ai( $sub, $row[ $sub['key'] ] ?? $row[ $sub['name'] ] ?? null, $include_pii, $depth + 1, $raw_secrets );
						}
					}
					$rows[] = $item;
				}
				return $rows;
		}
		return is_scalar( $raw ) ? (string) $raw : $raw;
	}

	/**
	 * 給 AI 的值轉成 ACF 寫入格式（驗證不過回 WP_Error）。
	 *
	 * @param array<string, mixed> $field ACF 欄位。
	 * @param mixed                $value AI 給的值（不是 null）。
	 * @param string               $path  訊息用的路徑（名稱、名稱.子欄位、名稱[2].子欄位）。
	 * @return mixed|\WP_Error
	 */
	private function to_acf( array $field, $value, string $path, int $depth ) {
		$type = (string) ( $field['type'] ?? '' );
		$bad  = static fn( string $why ): \WP_Error => new \WP_Error( 'ys_mcp_fields_invalid', '欄位 ' . $path . '：' . $why );
		if ( $depth > self::MAX_DEPTH ) {
			return $bad( '巢狀太深。' );
		}
		if ( YSSecretMasker::holds_mask( $value ) ) {
			return new \WP_Error( 'ys_mcp_masked_value', '欄位 ' . $path . ' 的值含遮蔽字串，不能寫回。' );
		}
		$choices = array_map( 'strval', array_keys( is_array( $field['choices'] ?? null ) ? $field['choices'] : [] ) );
		switch ( $type ) {
			case 'text':
			case 'password':
			case 'textarea':
			case 'wysiwyg':
			case 'oembed':
			case 'color_picker':
			case 'email':
			case 'url':
				if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
					return $bad( '要是文字。' );
				}
				$value = (string) $value;
				if ( ! empty( $field['maxlength'] ) && mb_strlen( $value ) > (int) $field['maxlength'] ) {
					return $bad( '最多 ' . (int) $field['maxlength'] . ' 字。' );
				}
				if ( 'email' === $type && '' !== $value && ! is_email( $value ) ) {
					return $bad( 'Email 格式不對。' );
				}
				if ( in_array( $type, [ 'url', 'oembed' ], true ) && '' !== $value && ! preg_match( '#^(https?://[^\s]+|/[^\s]*|mailto:[^\s]+|tel:[^\s]+)$#i', $value ) ) {
					return $bad( '網址要是 http(s)://、/ 開頭的站內路徑、mailto: 或 tel:。' );
				}
				if ( 'color_picker' === $type && '' !== $value && ! preg_match( '/^(#[0-9a-fA-F]{3,8}|rgba?\([0-9.,\s%]+\))$/', $value ) ) {
					return $bad( '顏色要是 #RRGGBB 或 rgba(…)。' );
				}
				return $value;
			case 'number':
			case 'range':
				if ( '' === $value ) {
					return '';
				}
				if ( ! is_int( $value ) && ! is_float( $value ) && ! ( is_string( $value ) && is_numeric( $value ) ) ) {
					return $bad( '要是數字。' );
				}
				if ( is_numeric( $field['min'] ?? '' ) && (float) $value < (float) $field['min'] ) {
					return $bad( '不能小於 ' . $field['min'] . '。' );
				}
				if ( is_numeric( $field['max'] ?? '' ) && (float) $value > (float) $field['max'] ) {
					return $bad( '不能大於 ' . $field['max'] . '。' );
				}
				return $value + 0;
			case 'true_false':
				if ( ! is_bool( $value ) && ! in_array( $value, [ 0, 1, '0', '1' ], true ) ) {
					return $bad( '要是 true 或 false。' );
				}
				return (int) (bool) $value;
			case 'select':
				$custom = ! empty( $field['allow_custom'] ) || ! empty( $field['create_options'] );
				if ( ! empty( $field['multiple'] ) ) {
					return self::pick_many( $value, $choices, $custom, $bad );
				}
				if ( '' === $value && ! empty( $field['allow_null'] ) ) {
					return '';
				}
				return self::pick_one( $value, $choices, $custom, $bad );
			case 'checkbox':
				return self::pick_many( $value, $choices, ! empty( $field['allow_custom'] ), $bad );
			case 'radio':
			case 'button_group':
				if ( '' === $value && ! empty( $field['allow_null'] ) ) {
					return '';
				}
				return self::pick_one( $value, $choices, ! empty( $field['other_choice'] ), $bad );
			case 'date_picker':
				if ( '' === $value ) {
					return '';
				}
				if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
					return $bad( '日期要是 YYYY-MM-DD。' );
				}
				return $m[1] . $m[2] . $m[3];
			case 'date_time_picker':
				if ( '' === $value ) {
					return '';
				}
				if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})(?::(\d{2}))?$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) ( $m[6] ?? 0 ) > 59 ) {
					return $bad( '日期時間要是 YYYY-MM-DD HH:MM:SS。' );
				}
				return sprintf( '%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6] ?? '00' );
			case 'time_picker':
				if ( '' === $value ) {
					return '';
				}
				if ( ! is_string( $value ) || ! preg_match( '/^(\d{2}):(\d{2})(?::(\d{2}))?$/', $value, $m ) || (int) $m[1] > 23 || (int) $m[2] > 59 || (int) ( $m[3] ?? 0 ) > 59 ) {
					return $bad( '時間要是 HH:MM:SS。' );
				}
				return sprintf( '%s:%s:%s', $m[1], $m[2], $m[3] ?? '00' );
			case 'image':
			case 'file':
				return self::attachment( $value, 'image' === $type, $bad );
			case 'gallery':
				if ( ! is_array( $value ) || ! self::is_list( $value ) ) {
					return $bad( '要是圖片附件 ID 的陣列。' );
				}
				$ids = [];
				foreach ( $value as $item ) {
					$one = self::attachment( $item, true, $bad );
					if ( is_wp_error( $one ) ) {
						return $one;
					}
					$ids[] = $one;
				}
				return self::count_ok( $ids, $field, $bad );
			case 'post_object':
			case 'page_link':
			case 'relationship':
				$many = 'relationship' === $type || ! empty( $field['multiple'] );
				return self::ids( $value, $many, $bad, fn( int $id ) => $this->post_problem( $id, $field ), $field );
			case 'taxonomy':
				$many = in_array( (string) ( $field['field_type'] ?? 'checkbox' ), [ 'checkbox', 'multi_select' ], true );
				$tax  = (string) ( $field['taxonomy'] ?? '' );
				return self::ids(
					$value,
					$many,
					$bad,
					static function ( int $id ) use ( $tax ): string {
						$term = get_term( $id );
						return $term instanceof \WP_Term && ( '' === $tax || $term->taxonomy === $tax ) ? '' : '找不到分類項目 #' . $id . ( '' !== $tax ? '（要是 ' . $tax . '）' : '' );
					},
					$field
				);
			case 'user':
				$roles = array_filter( array_map( 'strval', (array) ( $field['role'] ?? [] ) ) );
				return self::ids(
					$value,
					! empty( $field['multiple'] ),
					$bad,
					static function ( int $id ) use ( $roles ): string {
						$user = get_userdata( $id );
						if ( ! $user instanceof \WP_User ) {
							return '找不到使用者 #' . $id;
						}
						return [] === $roles || [] !== array_intersect( $roles, (array) $user->roles ) ? '' : '使用者 #' . $id . ' 的角色不是 ' . implode( '、', $roles );
					},
					$field
				);
			case 'link':
				if ( ! is_array( $value ) || ! is_string( $value['url'] ?? null ) || '' === $value['url'] || [] !== array_diff( array_keys( $value ), [ 'url', 'title', 'target' ] ) ) {
					return $bad( '要是 { url, title?, target? }。' );
				}
				if ( ! preg_match( '#^(https?://[^\s]+|/[^\s]*|\#[^\s]*|mailto:[^\s]+|tel:[^\s]+)$#i', $value['url'] ) ) {
					return $bad( 'url 要是 http(s)://、/ 開頭的站內路徑、#、mailto: 或 tel:。' );
				}
				$target = (string) ( $value['target'] ?? '' );
				if ( ! in_array( $target, [ '', '_blank' ], true ) ) {
					return $bad( 'target 只能是空字串或 _blank。' );
				}
				return [
					'title'  => is_scalar( $value['title'] ?? '' ) ? (string) ( $value['title'] ?? '' ) : '',
					'url'    => $value['url'],
					'target' => $target,
				];
			case 'google_map':
				if ( ! is_array( $value ) || ! is_numeric( $value['lat'] ?? null ) || ! is_numeric( $value['lng'] ?? null ) ) {
					return $bad( '要是 { address?, lat, lng, zoom? }。' );
				}
				$out = [];
				foreach ( [ 'address', 'lat', 'lng', 'zoom', 'place_id', 'name', 'street_number', 'street_name', 'city', 'state', 'post_code', 'country', 'country_short' ] as $key ) {
					if ( isset( $value[ $key ] ) && is_scalar( $value[ $key ] ) ) {
						$out[ $key ] = $value[ $key ];
					}
				}
				return $out;
			case 'group':
				if ( ! is_array( $value ) || ( [] !== $value && self::is_list( $value ) ) ) {
					return $bad( '要是 { 子欄位名稱: 值 }。' );
				}
				return $this->sub_values( (array) ( $field['sub_fields'] ?? [] ), $value, $path, $depth, false );
			case 'repeater':
				if ( ! is_array( $value ) || ! self::is_list( $value ) ) {
					return $bad( '要是列的陣列（每列 { 子欄位名稱: 值 }）。' );
				}
				$rows = [];
				foreach ( $value as $i => $row ) {
					if ( ! is_array( $row ) || ( [] !== $row && self::is_list( $row ) ) ) {
						return $bad( '第 ' . ( $i + 1 ) . ' 列要是 { 子欄位名稱: 值 }。' );
					}
					$one = $this->sub_values( (array) ( $field['sub_fields'] ?? [] ), $row, $path . '[' . $i . ']', $depth, true );
					if ( is_wp_error( $one ) ) {
						return $one;
					}
					$rows[] = $one;
				}
				return self::count_ok( $rows, $field, $bad, 'min', 'max' );
			case 'flexible_content':
				if ( ! is_array( $value ) || ! self::is_list( $value ) ) {
					return $bad( '要是列的陣列（每列帶 acf_fc_layout）。' );
				}
				$layouts = [];
				foreach ( (array) ( $field['layouts'] ?? [] ) as $layout ) {
					if ( is_array( $layout ) && '' !== (string) ( $layout['name'] ?? '' ) ) {
						$layouts[ (string) $layout['name'] ] = (array) ( $layout['sub_fields'] ?? [] );
					}
				}
				$rows = [];
				foreach ( $value as $i => $row ) {
					$name = is_array( $row ) ? (string) ( $row['acf_fc_layout'] ?? '' ) : '';
					if ( ! isset( $layouts[ $name ] ) ) {
						return $bad( '第 ' . ( $i + 1 ) . ' 列的 acf_fc_layout 要是 ' . implode( '、', array_keys( $layouts ) ) . ' 之一。' );
					}
					unset( $row['acf_fc_layout'] );
					$one = $this->sub_values( $layouts[ $name ], $row, $path . '[' . $i . ']', $depth, true );
					if ( is_wp_error( $one ) ) {
						return $one;
					}
					$rows[] = [ 'acf_fc_layout' => $name ] + $one;
				}
				return self::count_ok( $rows, $field, $bad, 'min', 'max' );
		}
		return $bad( 'ACF 的 ' . $type . ' 欄位不支援寫入。' );
	}

	/**
	 * group、repeater 列、flexible 列的子欄位值：名稱 => 值 轉成 field key => ACF 值。
	 *
	 * @param array<int, mixed>    $subs   子欄位。
	 * @param array<string, mixed> $value  AI 給的 { 名稱: 值 }。
	 * @param bool                 $full   整列（repeater、flexible：沒送的子欄位寫空值）。
	 * @return array<string, mixed>|\WP_Error
	 */
	private function sub_values( array $subs, array $value, string $path, int $depth, bool $full ) {
		$by  = [];
		foreach ( $subs as $sub ) {
			if ( is_array( $sub ) && '' !== (string) ( $sub['name'] ?? '' ) && ! in_array( (string) ( $sub['type'] ?? '' ), self::NO_VALUE, true ) ) {
				$by[ (string) $sub['name'] ] = $sub;
			}
		}
		$out = [];
		foreach ( $value as $name => $item ) {
			$name = (string) $name;
			if ( ! isset( $by[ $name ] ) ) {
				return new \WP_Error( 'ys_mcp_fields_invalid', '欄位 ' . $path . ' 沒有子欄位 ' . mb_substr( $name, 0, 60 ) . '（有：' . implode( '、', array_keys( $by ) ) . '）。' );
			}
			$sub  = $by[ $name ];
			$desc = $this->describe( $sub, $depth + 1 );
			if ( ! $desc['writable'] ) {
				return new \WP_Error( 'ys_mcp_fields_readonly', '欄位 ' . $path . '.' . $name . ' 只能讀：' . $desc['reason'] );
			}
			if ( self::is_empty( $item ) && ! empty( $sub['required'] ) ) {
				return new \WP_Error( 'ys_mcp_fields_required', '欄位 ' . $path . '.' . $name . ' 是必填，不能清空。' );
			}
			if ( null === $item ) {
				$out[ (string) $sub['key'] ] = in_array( (string) $sub['type'], [ 'repeater', 'flexible_content', 'gallery', 'relationship', 'checkbox' ], true ) ? [] : '';
				continue;
			}
			$conv = $this->to_acf( $sub, $item, $path . '.' . $name, $depth + 1 );
			if ( is_wp_error( $conv ) ) {
				return $conv;
			}
			$out[ (string) $sub['key'] ] = $conv;
		}
		if ( $full ) {
			foreach ( $by as $name => $sub ) {
				if ( ! array_key_exists( (string) $sub['key'], $out ) ) {
					if ( ! empty( $sub['required'] ) ) {
						return new \WP_Error( 'ys_mcp_fields_required', '欄位 ' . $path . '.' . $name . ' 是必填。' );
					}
					$out[ (string) $sub['key'] ] = in_array( (string) $sub['type'], [ 'repeater', 'flexible_content', 'gallery', 'relationship', 'checkbox' ], true ) ? [] : '';
				}
			}
		}
		return $out;
	}

	/**
	 * 文章類欄位的檢查：存在、不在垃圾桶、不是交易類型、符合欄位限定的文章類型。
	 *
	 * @param array<string, mixed> $field ACF 欄位。
	 */
	private function post_problem( int $id, array $field ): string {
		$post = get_post( $id );
		// 要讀得到（read_post：別人的私密、草稿不行）；找不到與沒權限同一句話，免得被拿來探測。
		if ( ! $post instanceof \WP_Post || in_array( $post->post_status, [ 'trash', 'auto-draft' ], true ) || ! current_user_can( 'read_post', $id ) ) {
			return '文章 #' . $id . ' 不存在或你沒有權限讀';
		}
		if ( YSPostTools::is_transaction_type( $post->post_type ) ) {
			return '#' . $id . ' 是交易資料，不能連';
		}
		$types = array_filter( array_map( 'strval', (array) ( $field['post_type'] ?? [] ) ) );
		if ( [] !== $types && ! in_array( $post->post_type, $types, true ) ) {
			return '#' . $id . ' 的類型是 ' . $post->post_type . '，這個欄位只收 ' . implode( '、', $types );
		}
		return '';
	}

	/**
	 * 單一或多個 ID。
	 *
	 * @param mixed                $value   值。
	 * @param callable             $bad     錯誤產生器。
	 * @param callable             $problem fn( int $id ): string（空字串＝沒問題）。
	 * @param array<string, mixed> $field   ACF 欄位（min、max）。
	 * @return int|int[]|string|\WP_Error
	 */
	private static function ids( $value, bool $many, callable $bad, callable $problem, array $field ) {
		if ( ! $many ) {
			if ( '' === $value ) {
				return '';
			}
			if ( ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) {
				return $bad( '要是一個 ID（整數）。' );
			}
			$why = $problem( (int) $value );
			return '' === $why ? (int) $value : $bad( $why . '。' );
		}
		if ( ! is_array( $value ) || ! self::is_list( $value ) ) {
			return $bad( '要是 ID 的陣列。' );
		}
		$out = [];
		foreach ( $value as $item ) {
			if ( ! is_int( $item ) && ! ( is_string( $item ) && ctype_digit( $item ) ) ) {
				return $bad( '陣列裡要是 ID（整數）。' );
			}
			$why = $problem( (int) $item );
			if ( '' !== $why ) {
				return $bad( $why . '。' );
			}
			$out[] = (int) $item;
		}
		return self::count_ok( array_values( array_unique( $out ) ), $field, $bad );
	}

	/**
	 * 附件 ID。
	 *
	 * @param mixed    $value 值。
	 * @param callable $bad   錯誤產生器。
	 * @return int|string|\WP_Error
	 */
	private static function attachment( $value, bool $image, callable $bad ) {
		if ( '' === $value ) {
			return '';
		}
		if ( ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) {
			return $bad( '要是媒體庫附件 ID（整數）。' );
		}
		$post = get_post( (int) $value );
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type || 'trash' === $post->post_status || ! current_user_can( 'read_post', $post->ID ) ) {
			return $bad( '媒體庫附件 #' . (int) $value . ' 不存在或你沒有權限讀（先用媒體工具上傳）。' );
		}
		if ( $image && ! wp_attachment_is_image( $post->ID ) ) {
			return $bad( '附件 #' . $post->ID . ' 不是圖片。' );
		}
		return $post->ID;
	}

	/**
	 * 數量上下限（ACF 的 min／max）。
	 *
	 * @param array<int, mixed>    $list  值。
	 * @param array<string, mixed> $field ACF 欄位。
	 * @param callable             $bad   錯誤產生器。
	 * @return array<int, mixed>|\WP_Error
	 */
	private static function count_ok( array $list, array $field, callable $bad, string $min = 'min', string $max = 'max' ) {
		$n = count( $list );
		if ( $n > self::MAX_ROWS ) {
			return $bad( '最多 ' . self::MAX_ROWS . ' 項。' );
		}
		if ( is_numeric( $field[ $min ] ?? '' ) && (int) $field[ $min ] > 0 && $n < (int) $field[ $min ] && $n > 0 ) {
			return $bad( '至少 ' . (int) $field[ $min ] . ' 項。' );
		}
		if ( is_numeric( $field[ $max ] ?? '' ) && (int) $field[ $max ] > 0 && $n > (int) $field[ $max ] ) {
			return $bad( '最多 ' . (int) $field[ $max ] . ' 項。' );
		}
		return $list;
	}

	/**
	 * 選一個。
	 *
	 * @param mixed    $value   值。
	 * @param string[] $choices 選項。
	 * @param callable $bad     錯誤產生器。
	 * @return string|\WP_Error
	 */
	private static function pick_one( $value, array $choices, bool $custom, callable $bad ) {
		if ( ! is_scalar( $value ) || is_bool( $value ) ) {
			return $bad( '要是一個選項值。' );
		}
		$value = (string) $value;
		if ( ! $custom && ! in_array( $value, $choices, true ) ) {
			return $bad( '「' . mb_substr( $value, 0, 40 ) . '」不是選項（可選：' . implode( '、', array_slice( $choices, 0, 30 ) ) . '）。' );
		}
		return $value;
	}

	/**
	 * 選多個。
	 *
	 * @param mixed    $value   值。
	 * @param string[] $choices 選項。
	 * @param callable $bad     錯誤產生器。
	 * @return string[]|\WP_Error
	 */
	private static function pick_many( $value, array $choices, bool $custom, callable $bad ) {
		if ( ! is_array( $value ) || ! self::is_list( $value ) ) {
			return $bad( '要是選項值的陣列。' );
		}
		$out = [];
		foreach ( $value as $item ) {
			$one = self::pick_one( $item, $choices, $custom, $bad );
			if ( is_wp_error( $one ) ) {
				return $one;
			}
			$out[ $one ] = $one;
		}
		return array_values( $out );
	}

	/**
	 * 指定鍵的原始值（只讀 store_keys() 算出來的鍵，不拿前綴去掃）。
	 *
	 * @param array{kind: string, type: string, id: int|string} $target target()。
	 * @param string[]                                          $keys   meta 鍵或 option 名。
	 * @return array<string, mixed> meta 鍵 => 值的陣列（有的才列）；option 名 => 值（有的才列）。
	 */
	private static function raw_rows( array $target, array $keys ): array {
		$out = [];
		foreach ( $keys as $key ) {
			$key = (string) $key;
			if ( 'option' === $target['kind'] ) {
				$missing = new \stdClass();
				$value   = get_option( $key, $missing );
				if ( $value !== $missing ) {
					$out[ $key ] = $value;
				}
				continue;
			}
			$values = get_metadata( $target['type'], (int) $target['id'], $key, false );
			if ( is_array( $values ) && [] !== $values ) {
				$out[ $key ] = array_values( $values );
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * 不支援寫入的 post_id 說明。
	 *
	 * @param int|string $pid ACF 的 post_id。
	 */
	private static function unsupported_target( $pid ): string {
		return 'ACF 的 post_id「' . mb_substr( (string) $pid, 0, 60 ) . '」存在 ACF 的區塊、訂單或其他不支援快照還原的位置，不開放寫入。';
	}

	/**
	 * 兩組原始列一樣。
	 *
	 * @param array<string, mixed> $a 列。
	 * @param array<string, mixed> $b 列。
	 */
	private static function rows_same( array $a, array $b ): bool {
		ksort( $a );
		ksort( $b );
		return maybe_serialize( $a ) === maybe_serialize( $b );
	}

	/** 清 ACF 的值快取（直接動過 meta 或 option 之後）。 */
	private static function flush(): void {
		if ( function_exists( 'acf_get_store' ) ) {
			$store = acf_get_store( 'values' );
			if ( is_object( $store ) && method_exists( $store, 'reset' ) ) {
				$store->reset();
			}
		}
	}

	/**
	 * 整數陣列。
	 *
	 * @param mixed $raw 值。
	 * @return int[]
	 */
	private static function ints( $raw ): array {
		$out = [];
		foreach ( is_array( $raw ) ? $raw : ( '' === $raw || null === $raw ? [] : [ $raw ] ) as $item ) {
			if ( is_numeric( $item ) && (int) $item > 0 ) {
				$out[] = (int) $item;
			}
		}
		return $out;
	}

	/**
	 * 是不是 list（0..n-1 的鍵）。
	 *
	 * @param array<mixed> $value 值。
	 */
	private static function is_list( array $value ): bool {
		return [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	/**
	 * 清空的值（null、空字串、空陣列）。
	 *
	 * @param mixed $value 值。
	 */
	private static function is_empty( $value ): bool {
		return null === $value || '' === $value || [] === $value;
	}

	/**
	 * 錯誤列。
	 *
	 * @return array{name: string, code: string, message: string}
	 */
	private static function error( string $name, string $code, string $message ): array {
		return [
			'name'    => $name,
			'code'    => $code,
			'message' => $message,
		];
	}
}
