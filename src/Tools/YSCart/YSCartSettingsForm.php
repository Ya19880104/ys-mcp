<?php
/**
 * 設定頁的表單（1.5.0）：開頁、照計畫填、送出、重開讀回
 *
 * 等於店家打開那一頁、只改那幾格再按儲存：沒有動到的欄位（包含隱藏欄位、環境、總開關）原值照送。
 * - 送出前用當下的表單再核一次：expected 跟現在的值、要改的那一列是不是核准時的那一列、欄位能不能改、選項與範圍，有一項不對就不送。
 * - 新的一列（自取地點、休假日…）照後台「新增」按鈕的樣板加；存好後編號會換，用內容找回那一列。
 * - 刪掉的一列、新增的一筆（規則、捐贈碼）在表單上沒有對應的欄位可以讀回，改用數量與清單比對。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartSettingsForm {

	/** 新的一列用的編號：new1、new2…（n1 也收）。 */
	public const NEW_ROW = '/^(.+?)\[((?:new|n)\d*)\]/';

	/**
	 * 開設定頁、找到表單，整理出欄位、可以新增的列、可以刪掉的列。
	 *
	 * @param YSCartAdminSession   $s   工作階段。
	 * @param array<string, mixed> $sec YSCartSettingsLocator::find() 的結果。
	 * @return array{form: YSCartForm, html: string, url: string, meta: array<string, array<string, mixed>>, new: array<string, array<string, mixed>>, rows: array<string, string>}|\WP_Error
	 */
	public static function load( YSCartAdminSession $s, array $sec ) {
		$gone = YSCartSettingsLocator::gone( $sec );
		if ( null !== $gone ) {
			return $gone;
		}
		$page = YSCartAppForms::has( $sec['key'] ) ? YSCartAppForms::load( $s, $sec ) : YSCartAdmin::load_form( $s, $sec['path'], $sec['match'] );
		return is_wp_error( $page ) ? $page : $page + self::parts( $page['form'], $sec['key'] );
	}

	/**
	 * 表單上的欄位、新增一列時的欄位（樣板 regex => 說明，name 是樣板的欄位名）、可以刪掉的列（純函式）。
	 *
	 * @param YSCartForm $form 表單。
	 * @param string     $key  區塊代碼。
	 * @return array{meta: array<string, array<string, mixed>>, new: array<string, array<string, mixed>>, rows: array<string, string>}
	 */
	public static function parts( YSCartForm $form, string $key ): array {
		$meta = YSCartSettingsFields::meta( $form, $key );
		$new  = [];
		foreach ( YSCartSettingsFields::meta( $form->sample(), $key ) as $name => $m ) {
			$new[ YSCartForm::template_regex( (string) $name ) ] = [ 'name' => (string) $name ] + $m;
		}
		return [
			'meta' => $meta,
			'new'  => $new,
			'rows' => YSCartSettingsFields::removable( $meta, $new, $key ),
		];
	}

	/* ───────────── 填 ───────────── */

	/**
	 * 照計畫填表單（純函式，除了讀 REST 網址）：先核對現值，再刪列、填值。任何一步不對就回錯誤、不送出。
	 *
	 * @param YSCartForm           $form 當下的表單。
	 * @param string               $html 那一頁。
	 * @param array<string, mixed> $sec  區塊。
	 * @param array<string, mixed> $plan { changes, expected, remove, marks }。
	 * @return true|\WP_Error
	 */
	public static function fill( YSCartForm $form, string $html, array $sec, array $plan ) {
		$now = self::parts( $form, $sec['key'] );
		$bad = self::moved( $now['meta'], $plan['expected'] ) ?? YSCartRowMarks::error( $form, $sec, $plan, $now );
		if ( null !== $bad ) {
			return $bad;
		}
		foreach ( $plan['remove'] as $one ) {
			if ( ( $now['rows'][ $one['row'] ] ?? null ) !== $one['content'] ) {
				return new \WP_Error( 'ys_mcp_yscart_content_changed', "要刪的「{$one['row']}」現在的內容是「" . ( $now['rows'][ $one['row'] ] ?? '（沒有這一列）' ) . '」，跟 remove_rows 寫的不同，沒有送出。請重讀後再決定。' );
			}
			$form->remove( $one['row'] . '[', true );
		}
		foreach ( $plan['changes'] as $name => $value ) {
			$ok = self::put( $form, $now, (string) $name, $value );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
		}
		$bad = YSCartOnlyWhen::error( $sec['key'], $plan['changes'], $now['meta'] ) ?? YSCartGoesTogether::error( $sec['key'], $plan['changes'], $now['meta'], array_keys( $plan['expected'] ) ) ?? YSCartAppForms::error(
			$sec['key'],
			$plan['changes'],
			[
				'fields' => $now['meta'],
				'new'    => $now['new'],
			]
		);
		if ( null !== $bad ) {
			return $bad;
		}
		if ( 'advanced_ui' === $sec['key'] ) {
			$why = YSCartSettingsGuard::toggle_scope_error( (string) $form->value( 'admin_shell_wp_chrome_toggle_scope' ) );
			if ( null !== $why ) {
				return new \WP_Error( 'ys_mcp_yscart_field_not_allowed', $why );
			}
		}
		return self::address( $form, $html, $sec );
	}

	/**
	 * 現在的值跟讀的時候不同嗎（純函式）。
	 *
	 * @param array<string, array<string, mixed>> $meta     當下的欄位。
	 * @param array<string, mixed>                $expected 欄位名 => 讀的時候的值。
	 */
	private static function moved( array $meta, array $expected ): ?\WP_Error {
		$diff = [];
		foreach ( $expected as $name => $want ) {
			$m = $meta[ $name ] ?? null;
			if ( null === $m ) {
				$diff[] = "「{$name}」不在現在的表單上";
			} elseif ( ! $m['secret'] && ! $m['credential'] && ! YSCartSettingsFields::same( $m, $m['value'], $want ) ) {
				$diff[] = "「{$m['label']}」（{$name}）現在是 " . self::shown( $m, $m['value'] ) . '，expected 寫 ' . self::shown( $m, $want );
			}
		}
		return [] === $diff ? null : new \WP_Error( 'ys_mcp_yscart_content_changed', '後台現在的值跟 expected 不同，沒有送出：' . implode( '；', array_slice( $diff, 0, 8 ) ) . '。請重讀後再決定。' );
	}

	/**
	 * 填一個欄位：能不能改、合不合限制都用當下的表單再核一次。
	 *
	 * @param YSCartForm           $form  表單。
	 * @param array<string, mixed> $now   parts() 的結果。
	 * @param string               $name  欄位名。
	 * @param mixed                $value 新值。
	 * @return true|\WP_Error
	 */
	private static function put( YSCartForm $form, array $now, string $name, $value ) {
		$own = $now['meta'][ $name ] ?? null;
		$m   = $own ?? YSCartSettingsFields::find( $now['new'], $name );
		if ( null === $m ) {
			return new \WP_Error( 'ys_mcp_yscart_field_missing', "後台表單上現在沒有「{$name}」這個欄位，沒有送出。請重讀一次。" );
		}
		$bad = YSCartSettingsPlan::field_error( $m, $value, $own['value'] ?? null );
		if ( null !== $bad ) {
			return $bad;
		}
		if ( 'order' === $m['kind'] ) {
			$value = wp_json_encode( array_values( (array) $value ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		} elseif ( null === $own ) {
			$form->add_row( $name );
		} elseif ( in_array( $m['kind'], YSCartSettingsFields::ORDERED, true ) ) {
			$form->resize( $name, count( (array) $value ) );
		}
		return $form->set( $name, $value );
	}

	/**
	 * 由 JS 送出的表單（多溫層的 Webhook）：表單本身沒有送出的網址與驗證碼，改成後台 JS 用的那一組。
	 *
	 * @param YSCartForm           $form 表單。
	 * @param string               $html 那一頁。
	 * @param array<string, mixed> $sec  區塊。
	 * @return true|\WP_Error
	 */
	private static function address( YSCartForm $form, string $html, array $sec ) {
		$post = ( (array) YSCartSettingsMap::rule( $sec['key'] ) )['post'] ?? null;
		if ( null === $post ) {
			return true;
		}
		[ $route, $from ] = YSCartSettingsLocator::fill( $post, $sec['item'] );
		$other            = YSCartForm::from_html( $html, $form->page_url, [ 'id' => $from ] );
		$nonce            = $other instanceof YSCartForm ? (string) $other->value( '_wpnonce' ) : '';
		if ( '' === $nonce ) {
			return new \WP_Error( 'ys_mcp_yscart_form_missing', '後台頁面上找不到送出這張表單要用的驗證碼，沒有送出。' );
		}
		$form->method = 'post';
		$form->action = rest_url( YSCartRest::ADMIN_NS . '/admin/' . $route );
		$form->add( '_wpnonce', $nonce );
		return true;
	}

	/**
	 * 錯誤訊息裡的一個值。
	 *
	 * @param array<string, mixed> $m     欄位。
	 * @param mixed                $value 值。
	 */
	private static function shown( array $m, $value ): string {
		$text = YSCartSettingsFields::text( $m, $value );
		return '' === $text ? '（空）' : '「' . ( mb_strlen( $text ) > 80 ? mb_substr( $text, 0, 80 ) . '…' : $text ) . '」';
	}

	/* ───────────── 存 ───────────── */

	/**
	 * 送出並讀回。
	 *
	 * @param YSCartAdminSession   $s    工作階段。
	 * @param array<string, mixed> $sec  區塊。
	 * @param array<string, mixed> $plan { changes, expected, remove, marks }。
	 * @return array<string, mixed>|\WP_Error YSCartFormOps::submit_form() 的結果，加上 readback、changes、expected（給 settled() 比對：多了刪掉的列）、created（新增的那一筆）。
	 */
	public static function save( YSCartAdminSession $s, array $sec, array $plan ) {
		$rule   = (array) YSCartSettingsMap::rule( $sec['key'] );
		$new    = 'new' === $sec['item'];
		$items  = $new ? YSCartSettingsLocator::items( $s, $sec ) : [];
		$before = [];
		$items  = YSCartSettingsLocator::gone( $sec ) ?? $items;
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		$mutate = static function ( YSCartForm $form, string $html ) use ( $sec, $plan, &$before ) {
			$before = self::parts( $form, $sec['key'] );
			return self::fill( $form, $html, $sec, $plan );
		};
		$res    = YSCartAppForms::has( $sec['key'] ) ? YSCartAppForms::submit( $s, $sec, $mutate ) : YSCartFormOps::submit_form( $s, $sec['path'], $sec['match'], $mutate, $rule['button'] ?? null );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( $new ) {
			$after = YSCartSettingsLocator::items( $s, $sec );
			$added = is_wp_error( $after ) ? [] : array_values( array_diff( array_column( $after, 'item' ), array_column( $items, 'item' ) ) );
			if ( 1 !== count( $added ) ) {
				return $res + self::unread( $plan, is_wp_error( $after ) ? $after->get_error_message() : '' );
			}
			$res['created'] = $added[0];
			$sec            = YSCartSettingsLocator::find( [ 'section' => $sec['key'], 'tab' => $sec['tab'], 'item' => $added[0] ] );
			if ( is_wp_error( $sec ) ) {
				return $res + self::unread( $plan, $sec->get_error_message() );
			}
		}
		$page = self::load( $s, $sec );
		if ( is_wp_error( $page ) ) {
			return $res + ( self::closed( $sec['page'], (string) ( $rule['enable'] ?? '' ), $plan, $before ) ?? self::unread( $plan, $page->get_error_message() ) );
		}
		YSCartFormMemo::remember( $sec, $page ); // 接著再改同一個區塊時，照存檔後的樣子檢查。
		return $res + self::compared( $sec['key'], $plan, $new ? [ 'meta' => [], 'rows' => [] ] : $before, $page );
	}

	/**
	 * 這一家自己的「啟用」存成關的，YS CART 就不再產生它的設定頁，重開讀不到：改看供應商的正式開關。不是這種情形回 null。
	 *
	 * @param string               $page   後台頁 slug。
	 * @param string               $enable 這一家自己的總開關欄位。
	 * @param array<string, mixed> $plan   計畫。
	 * @param array<string, mixed> $before 送出前的 parts()：這次沒改開關時，看它原本是不是關的。
	 * @return array{readback: array<string, mixed>, changes: array<string, mixed>, expected: array<string, mixed>, closed: string}|null
	 */
	private static function closed( string $page, string $enable, array $plan, array $before ): ?array {
		$set      = array_key_exists( $enable, $plan['changes'] );
		$provider = false === YSCartFieldLimits::on_off( $set ? $plan['changes'][ $enable ] : ( $before['meta'][ $enable ]['value'] ?? null ) ) ? YSCartEnv::provider_for_page( $page ) : null;
		return null === $provider || $provider['enabled'] ? null : [
			'readback' => array_filter(
				[
					'verified' => $set && 1 === count( $plan['changes'] ),
					'stored'   => $set ? [ $enable => false ] : [],
					'differs'  => [],
					'unread'   => array_values( array_diff( array_map( 'strval', array_keys( $plan['changes'] ) ), [ $enable ] ) ),
				],
				static fn( $part, string $name ): bool => [] !== $part || 'unread' !== $name,
				ARRAY_FILTER_USE_BOTH
			),
			'changes'  => $plan['changes'],
			'expected' => $plan['expected'],
			'closed'   => $provider['id'],
		];
	}

	/**
	 * 讀不回來時的結果。
	 *
	 * @param array<string, mixed> $plan  計畫。
	 * @param string               $error 讀回失敗的原因；空字串＝讀得到清單，但找不到是哪一筆。
	 * @return array{readback: array<string, mixed>, changes: array<string, mixed>, expected: array<string, mixed>}
	 */
	private static function unread( array $plan, string $error ): array {
		$read = [
			'verified' => false,
			'stored'   => [],
			'differs'  => [],
		];
		return [
			'readback' => $read + ( '' !== $error ? [ 'read_error' => $error ] : [ 'unread' => array_map( 'strval', array_keys( $plan['changes'] ) ) ] ),
			'changes'  => $plan['changes'],
			'expected' => $plan['expected'],
		];
	}

	/**
	 * 重開的表單跟要改的比（純函式）：每個欄位存成什麼；新的一列、存好後換了位置的一列用內容找；刪掉的一列數還剩幾列同樣內容的。
	 *
	 * @param string               $key    區塊代碼。
	 * @param array<string, mixed> $plan   計畫。
	 * @param array<string, mixed> $before 送出前的 parts()。
	 * @param array<string, mixed> $page   重開後的 parts()。
	 * @return array{readback: array<string, mixed>, changes: array<string, mixed>, expected: array<string, mixed>}
	 */
	public static function compared( string $key, array $plan, array $before, array $page ): array {
		$changes  = $plan['changes'];
		$expected = $plan['expected'];
		$stored   = [];
		$lists    = [];
		$blind    = [];
		$found    = self::new_rows( $key, $changes, $before['meta'], $page['meta'] );
		$moved    = self::moved_rows( $key, $plan, $before['meta'], $page['meta'] );
		foreach ( $changes as $name => $want ) {
			$name = (string) $name;
			$real = $name;
			if ( 1 === preg_match( self::NEW_ROW, $name, $hit ) && ! isset( $before['meta'][ $name ] ) ) {
				$real = isset( $found[ $hit[0] ] ) ? $found[ $hit[0] ] . substr( $name, strlen( $hit[0] ) ) : '';
			} elseif ( 1 === preg_match( YSCartRowMarks::ROW, $name, $hit ) && isset( $moved[ $hit[1] ] ) ) {
				$real = $moved[ $hit[1] ] . substr( $name, strlen( $hit[1] ) );
			}
			$m    = $page['meta'][ $real ] ?? null;
			if ( null === $m || YSCartSettingsMap::is_blind( $key, $real, $want ) ) {
				$blind = array_merge( $blind, null === $m ? [] : [ $name ] );
				continue;
			}
			$stored[ $name ]  = $m['secret'] || $m['credential'] ? null : $m['value'];
			$changes[ $name ] = YSCartGoesTogether::fit( $key, $name, $want, $stored[ $name ] );
			if ( in_array( $m['kind'], YSCartSettingsFields::ORDERED, true ) ) {
				$lists[] = $name;
			}
		}
		$unread = array_values( array_diff( array_map( 'strval', array_keys( $changes ) ), array_map( 'strval', array_keys( $stored ) ) ) );
		foreach ( array_count_values( array_column( $plan['remove'], 'content' ) ) as $text => $times ) {
			$name              = '刪掉的那一列（' . mb_substr( (string) $text, 0, 60 ) . '）';
			$had               = count( array_keys( $before['rows'], (string) $text, true ) );
			$changes[ $name ]  = $had - $times;
			$expected[ $name ] = $had;
			$stored[ $name ]   = count( array_keys( $page['rows'], (string) $text, true ) );
		}
		$differs = [];
		foreach ( $stored as $name => $value ) {
			if ( ! ( in_array( (string) $name, $lists, true ) ? YSCartForm::same_list( $value, $changes[ $name ] ) : YSCartForm::same_value( $value, $changes[ $name ] ) ) ) {
				$differs[] = (string) $name;
			}
		}
		return [
			'readback' => array_filter(
				[
					'verified' => [] === $differs,
					'stored'   => $stored,
					'differs'  => $differs,
					'unread'   => $unread,
					'blind'    => $blind,
					'lists'    => $lists,
				],
				static fn( $part, string $name ): bool => [] !== $part || in_array( $name, [ 'stored', 'differs' ], true ),
				ARRAY_FILTER_USE_BOTH
			),
			'changes'  => $changes,
			'expected' => $expected,
		];
	}

	/**
	 * 新增的每一列存好後在哪裡（純函式）：重開的表單上，每個欄位都跟送出的一樣、而且比送出前多一列，才算找到（取最後面那一列）。
	 * YS CART 會整理內容的（LINE ID 改成網址），內容對不上：只剩一列沒找到、頁面上也剛好只多出一列時，就是那一列。
	 *
	 * @param string                              $key     區塊代碼。
	 * @param array<string, mixed>                $changes 要改的欄位。
	 * @param array<string, array<string, mixed>> $was     送出前的欄位。
	 * @param array<string, array<string, mixed>> $now     重開後的欄位。
	 * @return array<string, string> 新的一列的前綴 => 存好後的前綴。
	 */
	private static function new_rows( string $key, array $changes, array $was, array $now ): array {
		$want = [];
		foreach ( $changes as $name => $value ) {
			if ( ! isset( $was[ $name ] ) && 1 === preg_match( self::NEW_ROW, (string) $name, $hit ) && ! YSCartSettingsMap::is_blind( $key, (string) $name ) ) {
				$want[ $hit[0] ]['base']                                             = $hit[1];
				$want[ $hit[0] ]['cells'][ substr( (string) $name, strlen( $hit[0] ) ) ] = $value;
			}
		}
		$out  = [];
		$used = [];
		foreach ( $want as $row => $one ) {
			$after = array_values( array_diff( self::rows_with( $now, $one['base'], $one['cells'] ), $used ) );
			if ( count( $after ) > count( self::rows_with( $was, $one['base'], $one['cells'] ) ) ) {
				$out[ $row ] = (string) end( $after );
				$used[]      = $out[ $row ];
			}
		}
		$left = array_values( array_diff( array_keys( $want ), array_keys( $out ) ) );
		if ( 1 === count( $left ) ) {
			$more = array_values( array_diff( self::rows_of( $now, $want[ $left[0] ]['base'] ), $used, self::rows_of( $was, $want[ $left[0] ]['base'] ) ) );
			if ( 1 === count( $more ) ) {
				$out[ $left[0] ] = $more[0];
			}
		}
		return $out;
	}

	/**
	 * 改到的列存好後換到哪裡了（純函式）：同一次刪掉前面的列、或 YS CART 照排序重排，號碼就會變。
	 * 重開的表單上，整列內容跟要的一模一樣、而且這樣的列比送出前多，才算找到；其他的照原來的號碼比，不在回傳裡。
	 *
	 * @param string                              $key  區塊代碼。
	 * @param array<string, mixed>                $plan { changes, remove }。
	 * @param array<string, array<string, mixed>> $was  送出前的欄位。
	 * @param array<string, array<string, mixed>> $now  重開後的欄位。
	 * @return array<string, string> 送出前的前綴 => 存好後的前綴。
	 */
	private static function moved_rows( string $key, array $plan, array $was, array $now ): array {
		$want = [];
		foreach ( array_keys( $plan['changes'] ) as $name ) {
			if ( isset( $was[ $name ] ) && 1 === preg_match( YSCartRowMarks::ROW, (string) $name, $hit ) ) {
				$want[ $hit[1] ] = [];
			}
		}
		foreach ( $was as $cell => $m ) {
			if ( 1 === preg_match( YSCartRowMarks::ROW, (string) $cell, $hit ) && isset( $want[ $hit[1] ] ) && ! $m['secret'] && ! $m['credential'] && ! YSCartSettingsMap::is_blind( $key, (string) $cell ) ) {
				$want[ $hit[1] ][ substr( (string) $cell, strlen( $hit[1] ) ) ] = array_key_exists( $cell, $plan['changes'] ) ? $plan['changes'][ $cell ] : $m['value'];
			}
		}
		$base = static fn( string $row ): string => (string) preg_replace( '/\[\d+\]$/', '', $row );
		$stay = array_filter( array_keys( $want ), static fn( string $row ): bool => in_array( $row, self::rows_with( $now, $base( $row ), $want[ $row ] ), true ) );
		$gone = array_merge( array_keys( $want ), array_column( $plan['remove'], 'row' ) );
		$out  = [];
		foreach ( array_diff( array_keys( $want ), $stay ) as $row ) {
			$after = array_values( array_diff( self::rows_with( $now, $base( $row ), $want[ $row ] ), $stay, $out ) );
			if ( count( $after ) > count( array_diff( self::rows_with( $was, $base( $row ), $want[ $row ] ), $gone ) ) ) {
				$out[ $row ] = $after[0];
			}
		}
		return $out;
	}

	/**
	 * 內容是這樣的有哪幾列（純函式）。
	 *
	 * @param array<string, array<string, mixed>> $meta  欄位。
	 * @param string                              $base  列的前綴（不含編號）。
	 * @param array<string, mixed>                $cells 那一列裡的欄位 => 值。
	 * @return string[]
	 */
	private static function rows_with( array $meta, string $base, array $cells ): array {
		return array_values(
			array_filter(
				self::rows_of( $meta, $base ),
				static fn( string $row ): bool => [] === array_filter( $cells, static fn( $value, string $cell ): bool => ! isset( $meta[ $row . $cell ] ) || ! YSCartSettingsFields::same( $meta[ $row . $cell ], $meta[ $row . $cell ]['value'], $value ), ARRAY_FILTER_USE_BOTH )
			)
		);
	}

	/**
	 * 表單上有哪幾列（純函式）。
	 *
	 * @param array<string, array<string, mixed>> $meta 欄位。
	 * @param string                              $base 列的前綴（不含編號）。
	 * @return string[]
	 */
	private static function rows_of( array $meta, string $base ): array {
		$out = [];
		foreach ( array_keys( $meta ) as $name ) {
			if ( 1 === preg_match( '/^' . preg_quote( $base, '/' ) . '\[[^\[\]]+\](?=\[)/', (string) $name, $hit ) ) {
				$out[ $hit[0] ] = true;
			}
		}
		return array_map( 'strval', array_keys( $out ) );
	}
}
