<?php
/**
 * 欄位層：合併各提供者的欄位、讀、驗證、寫入與還原（1.4.0）。
 *
 * 提供者順序：meta → 模組宣告（module:<代稱>）→ acf → 其他（filter ys_mcp_field_providers，例 JetEngine 包加的 jetengine）
 * → site（管理員在後台開放的，1.6.0；有開放欄位時才有）。
 *
 * schema()：同一個 meta 鍵（或 option 名）被多個提供者認領時只留一個：模組宣告 > ACF／JetEngine／其他 > meta > site，同級取順序在前的；
 * 被蓋掉的不列。名稱撞名（儲存位置不同）時，順序在前的保留原名，後面的加前綴：acf:、jet:、<模組代稱>:、其他用 <提供者 id>:。
 *
 * prepare() 回傳（呼叫端不要依賴沒列出的鍵）：
 * - prepared：提供者 id => 該提供者 prepare() 的 prepared（commit() 照這個寫）。
 * - props：模組 compute 回傳的物件屬性（例 regular_price），由呼叫端套到物件上（WooCommerce 商品）。
 * - errors：[{ name, code, message }]（name 是 schema 的名稱；物件層的錯誤 name 是空字串）。有任何一筆就不能 commit。
 * - warnings：字串陣列。
 * - before：名稱 => 寫入前的值（給預覽；個資欄位照 ctx.include_pii 遮蔽）。
 * - after：名稱 => 寫入後的值（AI 給的值，加上 compute 算出來的欄位；null＝清空）。
 * - names：提供者 id => 該提供者自己的欄位名稱（commit 拍快照用）。
 *
 * commit()：照順序寫；某個提供者失敗時，把已經寫過的（含失敗那個）用寫入前拍的快照還原，回 WP_Error（data 列出 restored、not_restored）。
 * 快照：提供者有實作 YSFieldRestorable 就用它的；沒有的照欄位定義的 storage 拍 meta 或 option 的原始值。
 *
 * 權限：呼叫端（工具）先檢查物件權限；prepare()、commit() 也再檢查一次（YSFieldAccess::can_edit）。提供者逐欄檢查。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Fields;

use YangSheep\MCP\Security\YSCanonicalJson;
use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\YSCachePurger;

defined( 'ABSPATH' ) || exit;

final class YSFieldRegistry {

	/** 欄位定義的鍵與預設值。 */
	private const DEF_DEFAULTS = [
		'name'            => '',
		'provider'        => '',
		'label'           => '',
		'type'            => 'text',
		'required'        => false,
		'options'         => [],
		'schema'          => [],
		'writable'        => false,
		'readonly_reason' => '',
		'pii'             => false,
		'secret'          => false,
		'storage'         => [],
		'description'     => '',
	];

	/** 欄位型別（§2）。 */
	public const TYPES = [ 'text', 'textarea', 'wysiwyg', 'number', 'boolean', 'select', 'multiselect', 'checkbox', 'radio', 'date', 'datetime', 'time', 'color', 'url', 'email', 'image', 'gallery', 'file', 'post', 'posts', 'term', 'terms', 'user', 'users', 'repeater', 'group', 'flexible', 'json' ];

	/**
	 * 提供者（id => 物件），依序 meta → 模組宣告 → acf → filter 加的 → site（管理員在後台開放的）。
	 *
	 * @return array<string, YSFieldProvider>
	 */
	public static function providers(): array {
		$list = array_merge( [ new YSMetaFieldProvider() ], YSModuleFieldProvider::all() );
		if ( YSAcfFieldProvider::available() ) {
			$list[] = new YSAcfFieldProvider();
		}
		/**
		 * 欄位層的提供者（1.4.0）。加在陣列後面；id 重複的只留第一個。
		 *
		 * @param YSFieldProvider[] $list 提供者。
		 */
		$list = apply_filters( 'ys_mcp_field_providers', $list );
		$out  = [];
		foreach ( is_array( $list ) ? $list : [] as $provider ) {
			if ( ! $provider instanceof YSFieldProvider ) {
				continue;
			}
			$id = (string) $provider->id();
			if ( '' === $id || YSAdminFieldProvider::ID === $id || isset( $out[ $id ] ) || ! preg_match( '/^[a-z0-9_:\-]{1,80}$/', $id ) ) {
				continue;
			}
			$out[ $id ] = $provider;
		}
		// 管理員在後台開放的排最後：撞名時別的來源保留原名。
		if ( [] !== YSOpenFieldList::all() ) {
			$out[ YSAdminFieldProvider::ID ] = new YSAdminFieldProvider();
		}
		return $out;
	}

	/**
	 * 合併後的欄位定義。
	 *
	 * @param int|string $object_id 物件 ID（ACF 的 location 規則、權限依物件判斷；0＝不看物件）。
	 * @return array<int, array<string, mixed>>
	 */
	public static function schema( string $object_type, string $subtype, $object_id = 0 ): array {
		$obj = YSFieldAccess::resolve( $object_type, $subtype, $object_id );
		if ( is_wp_error( $obj ) ) {
			return [];
		}
		return array_values( array_map( static fn( array $row ): array => $row['def'], self::map( $obj['object_type'], $obj['subtype'], $obj['object_id'] )['defs'] ) );
	}

	/**
	 * 管理員以外的來源已經開放的 meta 鍵 => 提供者 id（1.6.0；後台「自訂欄位」標出來、不讓重複開）。
	 *
	 * @return array<int|string, string>
	 */
	public static function meta_owners( string $object_type, string $subtype ): array {
		$out = [];
		foreach ( self::map( $object_type, $subtype, 0 )['defs'] as $row ) {
			$claim = self::claim( $row['def'] );
			if ( YSAdminFieldProvider::ID !== $row['provider'] && 0 === strpos( $claim, 'meta:' ) ) {
				$out[ substr( $claim, 5 ) ] = $row['provider'];
			}
		}
		return $out;
	}

	/**
	 * 讀欄位值（名稱 => 給 AI 看的值；秘密一律遮蔽，個資照 opts.include_pii）。不認得的名稱略過。
	 *
	 * @param int|string           $object_id 物件 ID。
	 * @param string[]             $names     只讀這些（空＝全部）。
	 * @param array<string, mixed> $opts      include_pii（bool）。
	 * @return array<string, mixed>
	 */
	public static function get( string $object_type, string $subtype, $object_id, array $names = [], array $opts = [] ): array {
		$obj = YSFieldAccess::resolve( $object_type, $subtype, $object_id );
		if ( is_wp_error( $obj ) ) {
			return [];
		}
		$map = self::map( $obj['object_type'], $obj['subtype'], $obj['object_id'] );
		return self::read_map( $map, $obj['object_type'], $obj['subtype'], $obj['object_id'], $names, $opts );
	}

	/**
	 * 物件目前所有欄位的雜湊（樂觀鎖：fields-get 回給 AI，fields-update 帶 expected_hash 比對）。
	 * 不管讀了哪些名稱，算的都是整個物件，個資與秘密都用真值（秘密改成同樣長度的值也會變）。
	 * 用 HMAC-SHA256（金鑰 wp_salt( 'auth' )）：拿到 hash 的人沒有金鑰，不能拿已知的其他欄位去猜秘密或個資。
	 * 讀值時給提供者 opts.raw_secrets＝true（只在這裡用、值不離開這個方法）；不認得這個選項的提供者照樣回遮蔽後的值。
	 * WooCommerce 商品與變體另外算進商品屬性（YSModuleFieldDecl::PROPS：模組 compute 會改的價格、尺寸）。
	 *
	 * @param int|string $object_id 物件 ID。
	 */
	public static function hash( string $object_type, string $subtype, $object_id ): string {
		$obj = YSFieldAccess::resolve( $object_type, $subtype, $object_id );
		if ( is_wp_error( $obj ) ) {
			return '';
		}
		$map    = self::map( $obj['object_type'], $obj['subtype'], $obj['object_id'] );
		$values = self::read_map( $map, $obj['object_type'], $obj['subtype'], $obj['object_id'], [], [ 'include_pii' => true, 'raw_secrets' => true ] );
		$state  = [
			'object' => [ $obj['object_type'], $obj['subtype'], (string) $obj['object_id'] ],
			'values' => $values,
		];
		// WooCommerce 商品與變體：模組 compute 會改的商品屬性（價格、特價日期、重量、尺寸）也算進去，
		// 讀取之後有人改了價格，fields-update 才不會拿舊的判斷蓋過去。
		$props = self::product_props( $obj['object_type'], $obj['subtype'], $obj['object_id'] );
		if ( [] !== $props ) {
			$state['props'] = $props;
		}
		$text = YSCanonicalJson::encode( $state );
		unset( $values, $state );
		return hash_hmac( 'sha256', $text, wp_salt( 'auth' ) . '|ys_mcp_fields_hash' );
	}

	/**
	 * 商品與變體目前的屬性（YSModuleFieldDecl::PROPS；日期 YYYY-MM-DD，沒有值是空字串）。不是商品回空陣列。
	 *
	 * @param int|string $object_id 物件 ID。
	 * @return array<string, string>
	 */
	private static function product_props( string $object_type, string $subtype, $object_id ): array {
		$id = is_numeric( $object_id ) ? (int) $object_id : 0;
		if ( 'post' !== $object_type || $id <= 0 || ! in_array( $subtype, [ 'product', 'product_variation' ], true ) || ! function_exists( 'wc_get_product' ) ) {
			return [];
		}
		$product = wc_get_product( $id );
		if ( ! $product instanceof \WC_Product ) {
			return [];
		}
		$out = [];
		foreach ( YSModuleFieldDecl::PROPS as $prop ) {
			$getter = 'get_' . $prop;
			$value  = method_exists( $product, $getter ) ? $product->{$getter}( 'edit' ) : '';
			$out[ $prop ] = $value instanceof \DateTimeInterface ? $value->format( 'Y-m-d' ) : ( null === $value ? '' : (string) $value );
		}
		return $out;
	}

	/**
	 * 驗證並轉成各提供者的儲存格式（不寫）。回傳格式見檔頭。
	 *
	 * @param int|string           $object_id 物件 ID（0＝還沒建立的新物件；commit 時再給真正的 ID）。
	 * @param array<string, mixed> $values    名稱 => 新值（null＝清空）。
	 * @param array<string, mixed> $ctx       include_pii（before 要不要顯示個資）；其他鍵原樣交給提供者。
	 * @return array<string, mixed>
	 */
	public static function prepare( string $object_type, string $subtype, $object_id, array $values, array $ctx = [] ): array {
		$out = [
			'prepared' => [],
			'props'    => [],
			'errors'   => [],
			'warnings' => [],
			'before'   => [],
			'after'    => [],
			'names'    => [],
		];
		$obj = YSFieldAccess::resolve( $object_type, $subtype, $object_id );
		if ( is_wp_error( $obj ) ) {
			$out['errors'][] = self::err( '', $obj->get_error_code(), $obj->get_error_message() );
			return $out;
		}
		[ $object_type, $subtype, $object_id ] = [ $obj['object_type'], $obj['subtype'], $obj['object_id'] ];
		$providers = self::providers();
		$can       = YSFieldAccess::can_edit( $object_type, $subtype, $object_id, self::option_cap( $providers, $object_type, $subtype ) );
		if ( true !== $can ) {
			$out['errors'][] = self::err( '', $can->get_error_code(), $can->get_error_message() );
			return $out;
		}
		if ( [] === $values ) {
			$out['errors'][] = self::err( '', 'ys_mcp_fields_empty', 'values 是空的：請給 { "欄位名稱": 新值 }（名稱用 fields-schema 查）。' );
			return $out;
		}
		$map = self::map( $object_type, $subtype, $object_id );
		if ( [] === $map['defs'] ) {
			$out['errors'][] = self::err( '', 'ys_mcp_fields_none', '這個物件沒有任何可用的欄位。' );
			return $out;
		}
		$groups = [];
		foreach ( $values as $name => $value ) {
			$name = (string) $name;
			if ( ! isset( $map['defs'][ $name ] ) ) {
				$out['errors'][] = self::err( $name, 'ys_mcp_fields_unknown', '沒有欄位 ' . mb_substr( $name, 0, 80 ) . '。這個物件的欄位：' . self::names_hint( $map ) . '。' );
				continue;
			}
			$row = $map['defs'][ $name ];
			if ( empty( $row['def']['writable'] ) ) {
				$reason          = (string) $row['def']['readonly_reason'];
				$out['errors'][] = self::err( $name, 'ys_mcp_fields_readonly', '欄位 ' . $name . ' 只能讀' . ( '' !== $reason ? '：' . $reason : '。' ) );
				continue;
			}
			if ( null !== $value && YSSecretMasker::holds_mask( $value ) ) {
				$out['errors'][] = self::err( $name, 'ys_mcp_masked_value', '欄位 ' . $name . ' 的值含遮蔽字串（' . YSSecretMasker::MARK . '…），不能寫回；請給真正的新值。' );
				continue;
			}
			$groups[ $row['provider'] ][ $row['field'] ] = $value;
		}
		$pctx = $ctx;
		unset( $pctx['include_pii'] );
		$pctx['object_id'] = $object_id;
		$after             = [];
		foreach ( $groups as $pid => $group ) {
			if ( ! isset( $providers[ $pid ] ) ) {
				continue;
			}
			$res = $providers[ $pid ]->prepare( $object_type, $subtype, $object_id, $group, $pctx );
			$res = is_array( $res ) ? $res : [];
			foreach ( (array) ( $res['errors'] ?? [] ) as $error ) {
				$out['errors'][] = self::provider_error( $map, $pid, $error );
			}
			foreach ( (array) ( $res['warnings'] ?? [] ) as $warning ) {
				$out['warnings'][] = is_array( $warning ) ? (string) ( $warning['message'] ?? '' ) : (string) $warning;
			}
			$out['prepared'][ $pid ] = is_array( $res['prepared'] ?? null ) ? $res['prepared'] : [];
			$out['names'][ $pid ]    = array_values( array_unique( array_merge( array_map( 'strval', array_keys( $group ) ), array_map( 'strval', array_keys( $out['prepared'][ $pid ] ) ) ) ) );
			foreach ( $group as $field => $value ) {
				$canon = $map['by_provider'][ $pid ][ (string) $field ] ?? '';
				if ( '' !== $canon && 'input' !== ( $map['defs'][ $canon ]['def']['storage']['kind'] ?? '' ) ) {
					$after[ $canon ] = $value;
				}
			}
			foreach ( (array) ( $res['after'] ?? [] ) as $field => $value ) {
				$canon = $map['by_provider'][ $pid ][ (string) $field ] ?? '';
				if ( '' !== $canon ) {
					$after[ $canon ] = $value;
				}
			}
			foreach ( (array) ( $res['props'] ?? [] ) as $prop => $value ) {
				if ( isset( $out['props'][ $prop ] ) && $out['props'][ $prop ] !== $value ) {
					$out['errors'][] = self::err( '', 'ys_mcp_fields_props_conflict', '兩個欄位群組算出不同的 ' . $prop . '，請分開送。' );
					continue;
				}
				$out['props'][ (string) $prop ] = $value;
			}
		}
		$out['warnings'] = array_values( array_unique( array_filter( $out['warnings'], static fn( $w ): bool => '' !== $w ) ) );
		// 寫入前的值（原始值給 HTML 檢查比對；給 AI 看的照 include_pii 遮蔽）。
		$raw_before    = self::read_map( $map, $object_type, $subtype, $object_id, array_keys( $after ), [ 'include_pii' => true ] );
		$out['before'] = empty( $ctx['include_pii'] ) ? self::read_map( $map, $object_type, $subtype, $object_id, array_keys( $after ), [] ) : $raw_before;
		$out['after']  = self::mask_for_ai( $map, $after, ! empty( $ctx['include_pii'] ) );
		// 不安全 HTML：跟原值比，新的拒收、原本就有的只警告（佈景、外掛可能原樣輸出自訂欄位）。已經驗證不過的欄位不再重複報。
		$errored = array_flip( array_filter( array_map( static fn( array $e ): string => (string) $e['name'], $out['errors'] ), 'strlen' ) );
		$writes  = array_filter( array_diff_key( $after, $errored ), static fn( $v ): bool => null !== $v );
		if ( [] !== $writes ) {
			$olds = array_intersect_key( $raw_before, $writes );
			$html = YSHtmlGuard::check_value( $writes, $olds, 'fields', false, 1 );
			if ( is_wp_error( $html ) ) {
				$out['errors'][] = self::err( '', $html->get_error_code(), $html->get_error_message() );
			} elseif ( is_array( $html ) ) {
				$out['warnings'] = array_values( array_unique( array_merge( $out['warnings'], array_map( 'strval', $html ) ) ) );
			}
		}
		return $out;
	}

	/**
	 * 寫入 prepare() 的結果（可以給整個回傳值，或只給 prepared）。失敗時還原已寫的提供者。
	 *
	 * @param int|string           $object_id 物件 ID（新物件建立後的 ID）。
	 * @param array<string, mixed> $prepared  prepare() 的回傳值或其中的 prepared。
	 * @return true|\WP_Error
	 */
	public static function commit( string $object_type, string $subtype, $object_id, array $prepared ) {
		$plan = isset( $prepared['prepared'] ) && is_array( $prepared['prepared'] ) ? $prepared : [ 'prepared' => $prepared ];
		if ( ! empty( $plan['errors'] ) ) {
			return new \WP_Error( 'ys_mcp_fields_has_errors', '驗證有錯誤，沒有寫入：' . self::errors_text( (array) $plan['errors'] ) );
		}
		$obj = YSFieldAccess::resolve( $object_type, $subtype, $object_id );
		if ( is_wp_error( $obj ) ) {
			return $obj;
		}
		[ $object_type, $subtype, $object_id ] = [ $obj['object_type'], $obj['subtype'], $obj['object_id'] ];
		if ( 'option' !== $object_type && (int) $object_id <= 0 ) {
			return new \WP_Error( 'ys_mcp_fields_object_id', '寫入欄位要有物件 ID（新物件請先建立，再用新的 ID commit）。' );
		}
		$providers = self::providers();
		$can       = YSFieldAccess::can_edit( $object_type, $subtype, $object_id, self::option_cap( $providers, $object_type, $subtype ) );
		if ( true !== $can ) {
			return $can;
		}
		foreach ( array_keys( (array) $plan['prepared'] ) as $pid ) {
			if ( ! isset( $providers[ (string) $pid ] ) ) {
				return new \WP_Error( 'ys_mcp_fields_provider', '提供者 ' . $pid . ' 不在了（外掛停用？），沒有寫入。' );
			}
		}
		$map  = self::map( $object_type, $subtype, $object_id );
		$done = [];
		foreach ( (array) $plan['prepared'] as $pid => $data ) {
			$pid = (string) $pid;
			if ( ! is_array( $data ) || [] === $data ) {
				continue;
			}
			$names = isset( $plan['names'][ $pid ] ) && is_array( $plan['names'][ $pid ] ) ? array_map( 'strval', $plan['names'][ $pid ] ) : array_map( 'strval', array_keys( $data ) );
			$snap  = self::snapshot_one( $providers[ $pid ], $map, $object_type, $subtype, $object_id, $data, $names );
			try {
				$res = $providers[ $pid ]->write( $object_type, $subtype, $object_id, $data );
			} catch ( \Throwable $e ) {
				$res = new \WP_Error( 'ys_mcp_fields_write_failed', '提供者 ' . $pid . ' 寫入時出錯。' );
				unset( $e );
			}
			$done[] = [ $pid, $snap ];
			if ( true !== $res ) {
				$message = is_wp_error( $res ) ? $res->get_error_message() : '提供者 ' . $pid . ' 寫入失敗。';
				$back    = self::restore_list( $providers, $object_type, $subtype, $object_id, $done );
				$text    = '寫入失敗（' . $pid . '）：' . $message;
				$text   .= [] === $back['not_restored'] ? '已經寫的部分都還原了。' : '已還原：' . ( [] === $back['restored'] ? '（無）' : implode( '、', $back['restored'] ) ) . '；沒能還原：' . implode( '、', $back['not_restored'] ) . '，請重新讀取確認。';
				return new \WP_Error(
					'ys_mcp_fields_write_failed',
					$text,
					[
						'provider'     => $pid,
						'restored'     => $back['restored'],
						'not_restored' => $back['not_restored'],
					]
				);
			}
		}
		if ( [] !== $done ) {
			// 1.4.6：寫入後清快取。文章欄位另外由 YSCachePurger 的 meta hook 記到；分類、使用者與設定頁（1.4.7）的欄位會印在
			// 彙整頁、作者欄、頁首頁尾等多處，清整站。
			$wide = [ 'term' => __( '分類欄位', 'ys-mcp' ), 'user' => __( '使用者欄位', 'ys-mcp' ), 'option' => __( '設定頁欄位', 'ys-mcp' ) ];
			if ( 'post' === $object_type ) {
				YSCachePurger::on_post( (int) $object_id );
			} elseif ( isset( $wide[ $object_type ] ) ) {
				YSCachePurger::on_site_wide( $wide[ $object_type ] );
			}
		}
		return true;
	}

	/**
	 * 寫入前的快照（呼叫端在 commit 之後還要做別的事、失敗要整個退回時用；例：套 props 失敗）。
	 *
	 * @param int|string           $object_id 物件 ID。
	 * @param array<string, mixed> $prepared  prepare() 的回傳值或其中的 prepared。
	 * @return array<string, mixed> 原樣交給 restore()。
	 */
	public static function snapshot( string $object_type, string $subtype, $object_id, array $prepared ): array {
		$plan      = isset( $prepared['prepared'] ) && is_array( $prepared['prepared'] ) ? $prepared : [ 'prepared' => $prepared ];
		$providers = self::providers();
		$map       = self::map( $object_type, $subtype, $object_id );
		$items     = [];
		foreach ( (array) $plan['prepared'] as $pid => $data ) {
			$pid = (string) $pid;
			if ( ! isset( $providers[ $pid ] ) || ! is_array( $data ) || [] === $data ) {
				continue;
			}
			$names   = isset( $plan['names'][ $pid ] ) && is_array( $plan['names'][ $pid ] ) ? array_map( 'strval', $plan['names'][ $pid ] ) : array_map( 'strval', array_keys( $data ) );
			$items[] = [ $pid, self::snapshot_one( $providers[ $pid ], $map, $object_type, $subtype, $object_id, $data, $names ) ];
		}
		return [ 'items' => $items ];
	}

	/**
	 * 用 snapshot() 的結果還原。
	 *
	 * @param int|string           $object_id 物件 ID。
	 * @param array<string, mixed> $snapshot  snapshot() 的結果。
	 * @return true|\WP_Error 有沒能還原的回 WP_Error（data.not_restored）。
	 */
	public static function restore( string $object_type, string $subtype, $object_id, array $snapshot ) {
		$back = self::restore_list( self::providers(), $object_type, $subtype, $object_id, (array) ( $snapshot['items'] ?? [] ) );
		if ( [] === $back['not_restored'] ) {
			return true;
		}
		return new \WP_Error( 'ys_mcp_fields_restore_failed', '沒能還原：' . implode( '、', $back['not_restored'] ) . '。', $back );
	}

	/**
	 * 錯誤列轉成一段文字（給 AI）。
	 *
	 * @param array<int, mixed> $errors prepare() 的 errors。
	 */
	public static function errors_text( array $errors ): string {
		$lines = [];
		foreach ( array_slice( $errors, 0, 20 ) as $error ) {
			$lines[] = is_array( $error ) ? (string) ( $error['message'] ?? '' ) : (string) $error;
		}
		return implode( ' ', array_filter( $lines ) ) . ( count( $errors ) > 20 ? '（還有 ' . ( count( $errors ) - 20 ) . ' 筆）' : '' );
	}

	/**
	 * option 物件要的能力（支援它的提供者宣告的 option_capability()；沒有＝manage_options）。
	 *
	 * @param array<string, YSFieldProvider> $providers 提供者。
	 */
	public static function option_cap( array $providers, string $object_type, string $subtype ): string {
		if ( 'option' !== $object_type ) {
			return '';
		}
		foreach ( $providers as $provider ) {
			if ( $provider->supports( 'option', $subtype ) && method_exists( $provider, 'option_capability' ) ) {
				$cap = (string) $provider->option_capability( $subtype );
				if ( '' !== $cap ) {
					return $cap;
				}
			}
		}
		return 'manage_options';
	}

	/**
	 * 合併：名稱 => { def, provider, field }，與提供者 id => { 提供者自己的名稱 => 合併後的名稱 }。
	 *
	 * @param int|string $object_id 物件 ID。
	 * @return array{defs: array<string, array{def: array<string, mixed>, provider: string, field: string}>, by_provider: array<string, array<string, string>>}
	 */
	private static function map( string $object_type, string $subtype, $object_id ): array {
		$entries = [];
		foreach ( self::providers() as $pid => $provider ) {
			if ( ! $provider->supports( $object_type, $subtype ) ) {
				continue;
			}
			try {
				$fields = $provider->fields( $object_type, $subtype, $object_id );
			} catch ( \Throwable $e ) {
				unset( $e );
				continue;
			}
			foreach ( is_array( $fields ) ? $fields : [] as $def ) {
				if ( ! is_array( $def ) || ! is_string( $def['name'] ?? null ) || '' === $def['name'] ) {
					continue;
				}
				$def             = array_merge( self::DEF_DEFAULTS, array_intersect_key( $def, self::DEF_DEFAULTS ) ); // 鍵的順序固定（同 DEF_DEFAULTS）。
				$def['provider'] = $pid;
				$def['writable'] = ! empty( $def['writable'] );
				$def['required'] = ! empty( $def['required'] );
				$def['pii']      = ! empty( $def['pii'] );
				$def['secret']   = ! empty( $def['secret'] );
				$def['type']     = in_array( $def['type'], self::TYPES, true ) ? $def['type'] : 'json';
				$entries[]       = [
					'def'      => $def,
					'provider' => $pid,
					'field'    => $def['name'],
					'claim'    => self::claim( $def ),
					'rank'     => self::rank( $pid ),
				];
			}
		}
		// 同一個儲存位置只留一個（級數高的；同級取順序在前的）。
		$best = [];
		foreach ( $entries as $i => $entry ) {
			if ( '' === $entry['claim'] ) {
				continue;
			}
			if ( ! isset( $best[ $entry['claim'] ] ) || $entry['rank'] > $entries[ $best[ $entry['claim'] ] ]['rank'] ) {
				$best[ $entry['claim'] ] = $i;
			}
		}
		$defs = [];
		$by   = [];
		foreach ( $entries as $i => $entry ) {
			if ( '' !== $entry['claim'] && $best[ $entry['claim'] ] !== $i ) {
				continue;
			}
			$name = $entry['field'];
			if ( isset( $defs[ $name ] ) ) {
				$name = self::prefix( $entry['provider'] ) . $entry['field'];
			}
			if ( isset( $defs[ $name ] ) || isset( $by[ $entry['provider'] ][ $entry['field'] ] ) ) {
				continue; // 加了前綴還撞（同一個提供者的兩個同名欄位）：只留第一個。
			}
			$entry['def']['name']                       = $name;
			$defs[ $name ]                              = [
				'def'      => $entry['def'],
				'provider' => $entry['provider'],
				'field'    => $entry['field'],
			];
			$by[ $entry['provider'] ][ $entry['field'] ] = $name;
		}
		return [
			'defs'        => $defs,
			'by_provider' => $by,
		];
	}

	/**
	 * 讀值（合併後的名稱）。
	 *
	 * @param array<string, mixed> $map       map()。
	 * @param int|string           $object_id 物件 ID。
	 * @param string[]             $names     名稱（空＝全部）。
	 * @param array<string, mixed> $opts      include_pii。
	 * @return array<string, mixed>
	 */
	private static function read_map( array $map, string $object_type, string $subtype, $object_id, array $names, array $opts ): array {
		$want   = [] === $names ? array_keys( $map['defs'] ) : array_values( array_intersect( array_keys( $map['defs'] ), array_map( 'strval', $names ) ) );
		$groups = [];
		foreach ( $want as $name ) {
			$row = $map['defs'][ $name ];
			if ( 'input' === ( $row['def']['storage']['kind'] ?? '' ) ) {
				continue; // 只給 compute 用的輸入欄位，不存，沒有值。
			}
			$groups[ $row['provider'] ][] = $row['field'];
		}
		$providers = self::providers();
		$raw       = [];
		foreach ( $groups as $pid => $fields ) {
			if ( ! isset( $providers[ $pid ] ) ) {
				continue;
			}
			try {
				$vals = $providers[ $pid ]->read( $object_type, $subtype, $object_id, $fields, [ 'include_pii' => ! empty( $opts['include_pii'] ) ] + ( empty( $opts['raw_secrets'] ) ? [] : [ 'raw_secrets' => true ] ) );
			} catch ( \Throwable $e ) {
				unset( $e );
				continue;
			}
			foreach ( is_array( $vals ) ? $vals : [] as $field => $value ) {
				$canon = $map['by_provider'][ $pid ][ (string) $field ] ?? '';
				if ( '' !== $canon ) {
					$raw[ $canon ] = $value;
				}
			}
		}
		$out = [];
		foreach ( $want as $name ) {
			if ( array_key_exists( $name, $raw ) ) {
				$out[ $name ] = $raw[ $name ];
			}
		}
		// raw_secrets：只有 hash() 用（值不會回給 AI），不遮。
		return empty( $opts['raw_secrets'] ) ? self::mask_for_ai( $map, $out, ! empty( $opts['include_pii'] ) ) : $out;
	}

	/**
	 * 防線：秘密欄位一律遮蔽、個資欄位沒有 include_pii 時遮蔽（提供者漏遮也不會外流）；已經遮過的不再遮。
	 *
	 * @param array<string, mixed> $map    map()。
	 * @param array<string, mixed> $values 名稱 => 值。
	 */
	private static function mask_for_ai( array $map, array $values, bool $include_pii ): array {
		foreach ( $values as $name => $value ) {
			$def = $map['defs'][ $name ]['def'] ?? null;
			if ( null === $def || null === $value || YSSecretMasker::holds_mask( $value ) ) {
				continue;
			}
			if ( ! empty( $def['secret'] ) || ( ! $include_pii && ! empty( $def['pii'] ) ) ) {
				$values[ $name ] = YSFieldAccess::masked( $value );
			}
		}
		return $values;
	}

	/**
	 * 一個提供者寫入前的快照。
	 *
	 * @param array<string, mixed> $map       map()。
	 * @param int|string           $object_id 物件 ID。
	 * @param array<string, mixed> $data      這個提供者的 prepared。
	 * @param string[]             $names     這個提供者自己的欄位名稱。
	 * @return array<string, mixed>
	 */
	private static function snapshot_one( YSFieldProvider $provider, array $map, string $object_type, string $subtype, $object_id, array $data, array $names ): array {
		if ( $provider instanceof YSFieldRestorable ) {
			return [
				'own'  => $provider->snapshot( $object_type, $subtype, $object_id, $data ),
				'meta' => [],
				'opts' => [],
				'lost' => [],
			];
		}
		$pid  = $provider->id();
		$meta = [];
		$opts = [];
		$lost = [];
		$id   = is_numeric( $object_id ) ? (int) $object_id : 0;
		foreach ( $names as $field ) {
			$canon   = $map['by_provider'][ $pid ][ $field ] ?? '';
			$storage = '' !== $canon ? (array) ( $map['defs'][ $canon ]['def']['storage'] ?? [] ) : [];
			$kind    = (string) ( $storage['kind'] ?? '' );
			if ( 'input' === $kind ) {
				continue;
			}
			$meta_key = (string) ( $storage['meta_key'] ?? ( in_array( $kind, [ 'meta', 'jet' ], true ) ? ( $storage['key'] ?? '' ) : '' ) );
			$option   = (string) ( $storage['option'] ?? ( 'option' === $kind ? ( $storage['key'] ?? '' ) : '' ) );
			if ( '' !== $meta_key && $id > 0 && in_array( $object_type, [ 'post', 'term', 'user' ], true ) ) {
				$meta[ $meta_key ] = [
					'exists' => metadata_exists( $object_type, $id, $meta_key ),
					'values' => get_metadata( $object_type, $id, $meta_key, false ),
				];
				continue;
			}
			if ( '' !== $option ) {
				$sentinel       = new \stdClass();
				$current        = get_option( $option, $sentinel );
				$opts[ $option ] = [
					'exists' => $current !== $sentinel,
					'value'  => $current === $sentinel ? null : $current,
				];
				continue;
			}
			$lost[] = '' !== $canon ? $canon : $field;
		}
		return [
			'own'  => null,
			'meta' => $meta,
			'opts' => $opts,
			'lost' => $lost,
		];
	}

	/**
	 * 倒著還原一串快照。
	 *
	 * @param array<string, YSFieldProvider> $providers 提供者。
	 * @param int|string                     $object_id 物件 ID。
	 * @param array<int, array{0: string, 1: array<string, mixed>}> $done [ 提供者 id, 快照 ]。
	 * @return array{restored: string[], not_restored: string[]}
	 */
	private static function restore_list( array $providers, string $object_type, string $subtype, $object_id, array $done ): array {
		$restored     = [];
		$not_restored = [];
		$id           = is_numeric( $object_id ) ? (int) $object_id : 0;
		foreach ( array_reverse( $done ) as $item ) {
			[ $pid, $snap ] = [ (string) ( $item[0] ?? '' ), (array) ( $item[1] ?? [] ) ];
			if ( is_array( $snap['own'] ?? null ) ) {
				$provider = $providers[ $pid ] ?? null;
				$res      = $provider instanceof YSFieldRestorable ? $provider->restore( $object_type, $subtype, $object_id, $snap['own'] ) : new \WP_Error( 'ys_mcp_fields_restore_failed', '' );
				if ( true === $res ) {
					$restored[] = $pid;
				} else {
					$not_restored[] = $pid;
				}
				continue;
			}
			$ok = true;
			foreach ( (array) ( $snap['meta'] ?? [] ) as $key => $row ) {
				delete_metadata( $object_type, $id, (string) $key );
				foreach ( $row['exists'] ? (array) $row['values'] : [] as $value ) {
					$ok = false !== add_metadata( $object_type, $id, (string) $key, wp_slash( $value ) ) && $ok;
				}
			}
			foreach ( (array) ( $snap['opts'] ?? [] ) as $option => $row ) {
				if ( $row['exists'] ) {
					update_option( (string) $option, $row['value'] );
				} else {
					delete_option( (string) $option );
				}
			}
			foreach ( (array) ( $snap['lost'] ?? [] ) as $name ) {
				$not_restored[] = $pid . ':' . $name;
			}
			if ( $ok ) {
				$restored[] = $pid;
			} else {
				$not_restored[] = $pid;
			}
		}
		return [
			'restored'     => array_values( array_unique( $restored ) ),
			'not_restored' => array_values( array_unique( $not_restored ) ),
		];
	}

	/**
	 * 儲存位置（去重用）：meta 鍵或 option 名；看不出來回空字串（不參與去重）。
	 *
	 * @param array<string, mixed> $def 欄位定義。
	 */
	private static function claim( array $def ): string {
		$storage = is_array( $def['storage'] ?? null ) ? $def['storage'] : [];
		$kind    = (string) ( $storage['kind'] ?? '' );
		if ( isset( $storage['meta_key'] ) && '' !== (string) $storage['meta_key'] ) {
			return 'meta:' . $storage['meta_key'];
		}
		if ( isset( $storage['option'] ) && '' !== (string) $storage['option'] ) {
			return 'option:' . $storage['option'];
		}
		$key = (string) ( $storage['key'] ?? '' );
		if ( '' === $key ) {
			return '';
		}
		if ( in_array( $kind, [ 'meta', 'jet' ], true ) ) {
			return 'meta:' . $key;
		}
		return 'option' === $kind ? 'option:' . $key : '';
	}

	/** 去重的級數：模組宣告 3、其他（ACF、JetEngine…）2、meta 1、管理員在後台開放的 0。 */
	private static function rank( string $pid ): int {
		if ( 0 === strpos( $pid, 'module:' ) ) {
			return 3;
		}
		if ( YSAdminFieldProvider::ID === $pid ) {
			return 0;
		}
		return 'meta' === $pid ? 1 : 2;
	}

	/** 撞名時的前綴：acf:、jet:、<模組代稱>:、其他 <提供者 id>:。 */
	private static function prefix( string $pid ): string {
		if ( 'acf' === $pid ) {
			return 'acf:';
		}
		if ( 'jetengine' === $pid || 'jet' === $pid ) {
			return 'jet:';
		}
		if ( 0 === strpos( $pid, 'module:' ) ) {
			return substr( $pid, 7 ) . ':';
		}
		return $pid . ':';
	}

	/**
	 * 提供者的錯誤轉成合併後的名稱。
	 *
	 * @param array<string, mixed> $map   map()。
	 * @param mixed                $error 錯誤（陣列或字串）。
	 * @return array{name: string, code: string, message: string}
	 */
	private static function provider_error( array $map, string $pid, $error ): array {
		if ( ! is_array( $error ) ) {
			return self::err( '', 'ys_mcp_fields_invalid', (string) $error );
		}
		$field = (string) ( $error['name'] ?? '' );
		$canon = '' !== $field ? ( $map['by_provider'][ $pid ][ $field ] ?? $field ) : '';
		return self::err( $canon, (string) ( $error['code'] ?? 'ys_mcp_fields_invalid' ), (string) ( $error['message'] ?? '欄位 ' . $canon . ' 的值不對。' ) );
	}

	/**
	 * 欄位名稱提示（最多 30 個）。
	 *
	 * @param array<string, mixed> $map map()。
	 */
	private static function names_hint( array $map ): string {
		$names = array_keys( $map['defs'] );
		return implode( '、', array_slice( $names, 0, 30 ) ) . ( count( $names ) > 30 ? '…（共 ' . count( $names ) . ' 個，用 fields-schema 看全部）' : '' );
	}

	/**
	 * 錯誤列。
	 *
	 * @return array{name: string, code: string, message: string}
	 */
	private static function err( string $name, string $code, string $message ): array {
		return [
			'name'    => $name,
			'code'    => $code,
			'message' => $message,
		];
	}
}
