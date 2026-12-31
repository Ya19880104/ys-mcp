<?php
/**
 * 系統設定 → 自訂欄位：管理員把別的外掛寫的自訂欄位開放給 AI（1.6.0）。
 *
 * data()：選一種內容，列出最近 YSFieldScanner::OBJECTS 件實際有的欄位（已開放的排前面，不能開的在最後並寫原因）。
 * save()：存這一頁的列（YSAdminAjax::fields_save() 驗過 nonce 與 manage_options 才呼叫）。送來的每一筆都重新掃描、重新檢查，
 *   有一筆不對就整批不存；沒送的欄位照舊。變更寫進稽核紀錄（EVENT）。
 * 寫入一律走 AJAX；頁面只讀，輸出由樣板跳脫。
 *
 * @package YangSheep\MCP\Admin
 */

namespace YangSheep\MCP\Admin;

use YangSheep\MCP\Audit\YSAgentAudit;
use YangSheep\MCP\Audit\YSAuditRepository;
use YangSheep\MCP\Auth\YSIpMatcher;
use YangSheep\MCP\Fields\YSAcfFieldProvider;
use YangSheep\MCP\Fields\YSFieldAccess;
use YangSheep\MCP\Fields\YSFieldRegistry;
use YangSheep\MCP\Fields\YSFieldScanner;
use YangSheep\MCP\Fields\YSOpenFieldCode;
use YangSheep\MCP\Fields\YSOpenFieldGuess;
use YangSheep\MCP\Fields\YSOpenFieldList;
use YangSheep\MCP\Fields\YSOpenFieldRules;
use YangSheep\MCP\Fields\YSOpenFieldValue;
use YangSheep\MCP\Tools\Modules\YSModulePii;

defined( 'ABSPATH' ) || exit;

final class YSFieldsPage {

	/** 稽核紀錄的事件代碼。 */
	public const EVENT = 'open_fields_changed';

	/** 每頁幾列。 */
	public const PER_PAGE = 30;

	/** 一次最多存幾列。 */
	private const SAVE_MAX = 200;

	/** 範例最多幾個字。 */
	private const SAMPLE_CHARS = 40;

	/** 稽核說明裡，每一類列幾個欄位就打住。 */
	private const LIST_MAX = 5;

	/** 鍵名像圖片的（現有值又都是媒體庫圖片的 ID，才猜圖片）。 */
	private const IMAGE_KEY = '/image|img|photo|picture|thumb|logo|banner|icon|cover|圖|照片/iu';

	/**
	 * 分頁的資料。
	 *
	 * @param array<string, mixed> $query 網址參數（已 wp_unslash）：object（例 post:product）、s、internal、paged。
	 * @return array<string, mixed>
	 */
	public static function data( array $query ): array {
		$text     = static fn( string $key ): string => is_string( $query[ $key ] ?? null ) ? sanitize_text_field( $query[ $key ] ) : '';
		$groups   = self::objects();
		$object   = $text( 'object' );
		$object   = [] !== array_filter( $groups, static fn( array $list ): bool => isset( $list[ $object ] ) ) ? $object : (string) array_key_first( reset( $groups ) ?: [] );
		$parts    = explode( ':', $object, 2 );
		$search   = $text( 's' );
		$internal = '1' === $text( 'internal' );
		$rows     = self::rows( $parts[0], $parts[1] ?? '', $internal, $objects );
		if ( '' !== $search ) {
			$rows = array_filter( $rows, static fn( array $row ): bool => false !== mb_stripos( $row['key'] . "\n" . $row['label'], $search ) );
		}
		$total = count( $rows );
		$page  = max( 1, min( (int) ceil( $total / self::PER_PAGE ), absint( $text( 'paged' ) ) ) );
		return [
			'groups'      => $groups,
			'object'      => $object,
			'object_type' => $parts[0],
			'subtype'     => $parts[1] ?? '',
			'search'      => $search,
			'internal'    => $internal,
			'objects'     => $objects,
			'rows'        => array_slice( array_values( $rows ), ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE ),
			'total'       => $total,
			'page'        => $page,
		];
	}

	/**
	 * 存這一頁的列。
	 *
	 * @param array<int|string, mixed> $input 每列 key、access（off、read、write）、label、type、boolean（是／否的存法）、date（日期格式）、options（一行一個）。
	 * @return string|\WP_Error 給管理員看的結果。
	 */
	public static function save( string $object_type, string $subtype, array $input ) {
		if ( ! in_array( $object_type, YSOpenFieldList::OBJECT_TYPES, true ) || ! YSFieldAccess::subtype_open( $object_type, $subtype ) ) {
			return new \WP_Error( 'ys_mcp_open_fields_object', __( '這種內容不能開放欄位（訂單等交易資料、不公開或不存在的類型），沒有儲存。', 'ys-mcp' ) );
		}
		if ( count( $input ) > self::SAVE_MAX ) {
			return new \WP_Error( 'ys_mcp_open_fields_many', sprintf( /* translators: %s: 數量 */ __( '一次最多存 %s 個欄位，沒有儲存；請重新整理頁面，一頁一頁存。', 'ys-mcp' ), number_format_i18n( self::SAVE_MAX ) ) );
		}
		$now     = YSOpenFieldList::rows( $object_type, $subtype );
		$changes = [];
		$wanted  = [];
		foreach ( $input as $row ) {
			$key = is_array( $row ) && is_string( $row['key'] ?? null ) ? $row['key'] : '';
			if ( '' === $key ) {
				continue;
			}
			if ( 'off' !== ( $row['access'] ?? '' ) ) {
				$wanted[ $key ] = array_map( static fn( $value ): string => is_string( $value ) ? $value : '', $row );
			} elseif ( isset( $now[ $key ] ) ) {
				$changes[ $key ] = null;
			}
		}
		$found   = [] === $wanted ? [] : YSFieldScanner::scan( $object_type, $subtype, true, array_map( 'strval', array_keys( $wanted ) ) )['keys'];
		$sources = [] === $wanted ? [] : self::sources( $object_type, $subtype );
		foreach ( $wanted as $key => $row ) {
			$key   = (string) $key;
			$type  = $row['type'] ?? '';
			$check = YSOpenFieldRules::check(
				[
					'key'     => $key,
					'format'  => (string) ( 'boolean' === $type ? ( $row['boolean'] ?? '' ) : ( $row['date'] ?? '' ) ),
					'options' => YSOpenFieldRules::parse_options( $row['options'] ?? '' ),
				] + $row,
				$found[ $key ] ?? null,
				self::source( $key, $found[ $key ] ?? null, $sources ),
				$now[ $key ] ?? null,
				$subtype
			);
			if ( is_wp_error( $check ) ) {
				return new \WP_Error( $check->get_error_code(), YSAdminUi::sentences( [ $check->get_error_message(), __( '這次都沒有儲存，改好再按一次。', 'ys-mcp' ) ] ) );
			}
			if ( ! isset( $now[ $key ] ) || array_intersect_key( $now[ $key ], $check ) != $check ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- 鍵的順序不同也算一樣
				$changes[ $key ] = $check;
			}
		}
		if ( [] === $changes ) {
			return __( '沒有變更。', 'ys-mcp' );
		}
		$saved = YSOpenFieldList::save( $object_type, $subtype, $changes );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		self::audit( self::object_label( $object_type, $subtype ), $now, $changes );
		return __( '已儲存。', 'ys-mcp' );
	}

	/**
	 * 可以選的內容類型：群組 => [ '種類:子類型' => 名稱 ]。
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function objects(): array {
		$count = array_count_values( array_map( static fn( array $row ): string => $row['object_type'] . ':' . $row['subtype'], YSOpenFieldList::all() ) );
		$out   = [];
		$kinds = [
			YSAdminUi::pick( __( '內容|類型', 'ys-mcp' ) ) => [ 'post', YSFieldAccess::post_types() ],
			__( '分類', 'ys-mcp' ) => [ 'term', YSFieldAccess::taxonomies() ],
			__( '會員', 'ys-mcp' ) => [ 'user', [ '' ] ],
		];
		foreach ( $kinds as $group => [ $type, $names ] ) {
			foreach ( $names as $name ) {
				$id    = $type . ':' . $name;
				$label = self::object_label( $type, (string) $name );

				/* translators: 1: 內容類型名稱 2: 已開放的欄位數量 */
				$out[ $group ][ $id ] = isset( $count[ $id ] ) ? sprintf( __( '%1$s・已開放 %2$s', 'ys-mcp' ), $label, number_format_i18n( $count[ $id ] ) ) : $label;
			}
		}
		return $out;
	}

	/** 內容類型的名稱（同名的類型看得出差別：後面加代稱）。 */
	private static function object_label( string $object_type, string $subtype ): string {
		if ( 'user' === $object_type ) {
			return YSAdminUi::pick( __( '使用者|類型', 'ys-mcp' ) );
		}
		$object = 'term' === $object_type ? get_taxonomy( $subtype ) : get_post_type_object( $subtype );
		$label  = $object ? (string) $object->label : '';
		/* translators: 1: 內容類型名稱 2: 代稱 */
		return sprintf( __( '%1$s（%2$s）', 'ys-mcp' ), '' !== $label ? $label : $subtype, $subtype );
	}

	/**
	 * 一種內容的全部欄位（排好順序）。
	 *
	 * @param int|null $objects 看了幾件（回傳用）。
	 * @return array<int, array<string, mixed>>
	 */
	private static function rows( string $object_type, string $subtype, bool $internal, ?int &$objects ): array {
		$open    = YSOpenFieldList::rows( $object_type, $subtype );
		$scan    = YSFieldScanner::scan( $object_type, $subtype, $internal );
		$objects = $scan['objects'];
		$found   = $scan['keys'];
		$hidden  = $internal ? [] : array_values( array_filter( array_map( 'strval', array_keys( $open ) ), static fn( string $key ): bool => '_' === $key[0] ) );
		if ( [] !== $hidden ) {
			$found += YSFieldScanner::scan( $object_type, $subtype, true, $hidden )['keys']; // 已經開放的，_ 開頭也要看得到。
		}
		$sources = self::sources( $object_type, $subtype );
		$rows    = [];
		foreach ( array_keys( $found + $open ) as $key ) {
			$key    = (string) $key;
			$rows[] = self::row( $key, $subtype, $found[ $key ] ?? null, $open[ $key ] ?? null, self::source( $key, $found[ $key ] ?? null, $sources ) );
		}
		$order = [
			'open'    => 0,
			'free'    => 1,
			'source'  => 2,
			'blocked' => 3,
		];
		usort( $rows, static fn( array $a, array $b ): int => [ $order[ $a['state'] ], -$a['count'], $a['key'] ] <=> [ $order[ $b['state'] ], -$b['count'], $b['key'] ] );
		return $rows;
	}

	/**
	 * 一列。
	 *
	 * @param array<string, mixed>|null $found 掃描看到的。
	 * @param array<string, mixed>|null $open  現在的設定。
	 * @return array<string, mixed> state：open＝已開放、free＝可以開、source＝別的來源已開放、blocked＝不能開。
	 */
	private static function row( string $key, string $subtype, ?array $found, ?array $open, string $source ): array {
		$why   = YSOpenFieldRules::blocked( $key, $subtype );
		$why   = '' === $why && ! empty( $found['secret'] ) ? __( '裡面存的是金鑰。', 'ys-mcp' ) : $why;
		$state = '' !== $why ? 'blocked' : ( '' !== $source ? 'source' : ( null !== $open ? 'open' : 'free' ) );
		$pii   = YSModulePii::is_pii_name( $key );
		$guess = self::guess( $key, (array) ( $found['values'] ?? [] ) );
		if ( $pii && 'select' === $guess['type'] ) {
			$guess = YSOpenFieldGuess::guess( [] ); // 選項就是電話、Email 這些值，不能列出來。
		}
		$structure = ! empty( $found['structure'] ) || ! empty( $found['multiple'] ) || YSOpenFieldValue::STRUCTURE === ( $open['type'] ?? '' );
		$code      = ! $structure && ( YSOpenFieldCode::is_name( $key ) || ! empty( $found['code'] ) );
		return [
			'key'       => $key,
			'state'     => $state,
			'why'       => $why,
			'source'    => $source,
			'pii'       => $pii,
			'count'     => (int) ( $found['count'] ?? 0 ),
			'sample'    => 'blocked' === $state || $pii ? '' : self::sample( $found ),
			'structure' => $structure,
			'code'      => $code,
			'access'    => 'open' !== $state ? 'off' : ( $structure || $code ? 'read' : $open['access'] ),
			'label'     => null !== $open && $open['label'] !== $key ? $open['label'] : '',
			'type'      => $open['type'] ?? $guess['type'],
			'format'    => $open['format'] ?? $guess['format'],
			'options'   => YSOpenFieldRules::options_text( $open['options'] ?? $guess['options'] ),
		];
	}

	/**
	 * 猜型別；現有值都是媒體庫圖片的 ID、鍵名也像圖片時猜圖片（數字剛好等於某張圖的 ID 很常見，兩個都要）。
	 *
	 * @param array<int|string, int> $values 現有值 => 次數。
	 * @return array{type: string, format: string, options: array<int|string, string>}
	 */
	private static function guess( string $key, array $values ): array {
		$guess = YSOpenFieldGuess::guess( $values );
		$ids   = array_slice( array_filter( array_map( 'strval', array_keys( $values ) ), 'strlen' ), 0, 5 );
		if ( in_array( $guess['type'], [ 'number', 'select' ], true ) && 1 === preg_match( self::IMAGE_KEY, $key ) && [] === array_filter( $ids, static fn( string $id ): bool => ! ctype_digit( $id ) || ! wp_attachment_is_image( (int) $id ) ) ) {
			return [
				'type'    => 'image',
				'format'  => '',
				'options' => [],
			];
		}
		return $guess;
	}

	/**
	 * 範例值（一行、最多 SAMPLE_CHARS 字）。
	 *
	 * @param array<string, mixed>|null $found 掃描看到的。
	 */
	private static function sample( ?array $found ): string {
		if ( ! empty( $found['structure'] ) ) {
			return __( '陣列或整包資料', 'ys-mcp' );
		}
		$values = array_filter( array_map( 'strval', array_keys( (array) ( $found['values'] ?? [] ) ) ), 'strlen' );
		if ( [] === $values ) {
			return null === $found ? '' : __( '空白', 'ys-mcp' );
		}
		$text = trim( (string) preg_replace( '/\s+/u', ' ', (string) reset( $values ) ) );
		return mb_strlen( $text ) > self::SAMPLE_CHARS ? mb_substr( $text, 0, self::SAMPLE_CHARS ) . '…' : $text;
	}

	/**
	 * 這個鍵由哪個來源開放；空字串＝沒有。
	 * ACF 的 repeater 子欄位、只套某個分類的欄位群組，不看單一物件列不出來，用它存在旁邊的欄位代號認。
	 *
	 * @param array<string, mixed>|null $found   掃描看到的。
	 * @param array<string, string>     $sources sources() 回的。
	 */
	private static function source( string $key, ?array $found, array $sources ): string {
		$source = $sources[ strtolower( $key ) ] ?? '';
		return '' === $source && YSAcfFieldProvider::has_field( (string) ( $found['acf'] ?? '' ) ) ? 'ACF' : $source;
	}

	/**
	 * 別的來源已經開放的 meta 鍵（小寫；資料庫比對鍵名不分大小寫）=> 來源名稱。
	 *
	 * @return array<string, string>
	 */
	private static function sources( string $object_type, string $subtype ): array {
		$out = [];
		foreach ( YSFieldRegistry::meta_owners( $object_type, $subtype ) as $key => $provider ) {
			$names = [
				'meta'      => __( '外掛已註冊', 'ys-mcp' ),
				'acf'       => 'ACF',
				'jetengine' => 'JetEngine',
			];
			$out[ strtolower( (string) $key ) ] = $names[ $provider ] ?? ( 0 === strpos( $provider, 'module:' ) ? sprintf( /* translators: %s: 模組代稱 */ __( '模組 %s', 'ys-mcp' ), substr( $provider, 7 ) ) : $provider );
		}
		return $out;
	}

	/**
	 * 變更寫進稽核紀錄（格式同 YSAgentAudit）。
	 *
	 * @param string                                       $where   內容類型。
	 * @param array<int|string, array<string, mixed>>      $before  改之前。
	 * @param array<int|string, array<string, mixed>|null> $changes 變更；null＝關掉。
	 */
	private static function audit( string $where, array $before, array $changes ): void {
		$access = YSOpenFieldRules::access_labels();
		$list   = [];
		foreach ( $changes as $key => $row ) {
			$what = null === $row ? 'off' : ( isset( $before[ $key ] ) ? 'edit' : 'open' );

			/* translators: 1: 欄位的鍵 2: AI 可以做什麼（只讀、可讀可改） */
			$list[ $what ][] = null === $row ? (string) $key : sprintf( __( '%1$s（%2$s）', 'ys-mcp' ), $key, $access[ $row['access'] ] );
		}
		$formats = [
			/* translators: %s: 欄位清單 */
			'off'  => __( '關閉 %s', 'ys-mcp' ),
			/* translators: %s: 欄位清單 */
			'edit' => __( '修改 %s', 'ys-mcp' ),
			/* translators: %s: 欄位清單 */
			'open' => __( '開放 %s', 'ys-mcp' ),
		];
		$parts   = [];
		foreach ( $list as $what => $keys ) {
			$names = implode( __( '、', 'ys-mcp' ), array_slice( $keys, 0, self::LIST_MAX ) );
			if ( count( $keys ) > self::LIST_MAX ) {
				/* translators: 1: 前幾個項目 2: 總共幾個 */
				$names = sprintf( __( '%1$s 等 %2$s 個', 'ys-mcp' ), $names, number_format_i18n( count( $keys ) ) );
			}
			$parts[] = sprintf( $formats[ $what ], $names );
		}
		$actor = get_current_user_id();
		YSAuditRepository::record(
			[
				'agent_id'   => 0,
				'user_id'    => $actor,
				'ability'    => '',
				'result'     => YSAuditRepository::RESULT_SUCCESS,
				'error_code' => self::EVENT,
				'message'    => sprintf(
					/* translators: 1: 操作者 2: 內容類型 3: 改了哪些欄位 */
					__( '%1$s改了給 AI 用的自訂欄位，%2$s：%3$s。', 'ys-mcp' ),
					YSAgentAudit::actor_label( $actor, YSAgentAudit::VIA_ADMIN ),
					$where,
					implode( __( '；', 'ys-mcp' ), $parts )
				),
				'ip'         => YSIpMatcher::client_ip(),
			]
		);
	}
}
