<?php
/**
 * yscart 會員工具（v0.2 W2）：會員列表、改生日、指派等級、購物金明細（唯讀）
 *
 * - 列表：YS CART 後台 REST GET /admin/members（src/Api/Admin/YSMemberAdminController.php:128），個資遮蔽。
 * - 改生日：會員詳情頁的生日表單（src/Admin/YSMemberAdmin.php:660 → YSBirthdayWriter::set_by_admin），YS CART 要求修改原因。
 * - 指派等級：REST POST /admin/customers/{id}/change-tier（src/Api/Admin/YSOrdersAdminController.php:439 →
 *   YSMemberTierEngine::assign_manually），永遠核准（會連動全站折扣、生日購物金等權益）。
 * - 購物金明細：YSCreditHandler::get_transaction_history（唯讀）。發放、扣回、調整一律不提供（動錢）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Database\YSQueryErrors;

defined( 'ABSPATH' ) || exit;

final class YSCartCustomerTools {

	/* ───────────── 權限 ───────────── */

	/**
	 * 會員頁權限。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can( $input = null ) {
		unset( $input );
		return YSCartEnv::can( YSCartEnv::PAGE_MEMBERS, '管理會員' );
	}

	/* ───────────── 讀 ───────────── */

	/**
	 * 會員列表（YS CART 後台 REST；個資遮蔽）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list( $input = null ) {
		$input  = is_array( $input ) ? $input : [];
		[ $page, $per ] = YSCartEnv::paging( $input, 100 );
		$params = [
			'page'     => $page,
			'per_page' => $per,
		];
		if ( '' !== trim( (string) ( $input['search'] ?? '' ) ) ) {
			$params['search'] = trim( (string) $input['search'] );
		}
		if ( ! empty( $input['tier_id'] ) ) {
			$params['tier_id'] = (int) $input['tier_id'];
		}
		$res = YSCartRest::call( 'GET', '/admin/members', $params );
		if ( ! $res['ok'] ) {
			return YSCartRest::error( $res, '讀取會員列表' );
		}
		$data  = $res['data'];
		$items = is_array( $data ) && isset( $data['items'] ) ? (array) $data['items'] : ( is_array( $data ) ? $data : [] );
		$out   = [];
		foreach ( $items as $row ) {
			$row   = (array) $row;
			$out[] = [
				'id'         => (int) ( $row['id'] ?? 0 ),
				'member_no'  => (string) ( $row['member_no'] ?? '' ),
				'name'       => YSCartEnv::mask_name( $row['display_name'] ?? $row['name'] ?? '' ),
				'email'      => YSCartEnv::mask_email( $row['email'] ?? '' ),
				'phone'      => YSCartEnv::mask_phone( $row['phone'] ?? '' ),
				'tier_id'    => isset( $row['tier_id'] ) ? (int) $row['tier_id'] : null,
				'tier_name'  => (string) ( $row['tier_name'] ?? '' ),
				'created_at' => (string) ( $row['created_at'] ?? '' ),
			];
		}
		return [
			'items' => $out,
			'page'  => $page,
			'note'  => '姓名、Email、電話已遮蔽；要完整資料用 yscart-customer-get（include_pii=true）。',
		];
	}

	/**
	 * 購物金明細（唯讀；新到舊）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function credit_ledger( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$cid   = (int) ( $input['customer_id'] ?? 0 );
		$h     = '\YangSheep\Ecommerce\Handlers\YSCreditHandler';
		if ( $cid <= 0 || ! class_exists( $h ) || ! method_exists( $h, 'get_transaction_history' ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '要給 customer_id；或這個版本的 YS CART 沒有購物金明細。' );
		}
		[ $page, $per ]    = YSCartEnv::paging( $input, 100 );
		[ $read, $broken ] = YSQueryErrors::watch(
			static function () use ( $cid, $h, $page, $per ): array {
				if ( class_exists( '\YangSheep\Ecommerce\Models\YSCustomer' ) && ! is_object( \YangSheep\Ecommerce\Models\YSCustomer::find( $cid ) ) ) {
					return [];
				}
				return [
					'hist'    => ( new $h() )->get_transaction_history( $cid, $page, $per ),
					'balance' => method_exists( $h, 'get_available_balance_static' ) ? $h::get_available_balance_static( $cid ) : null,
				];
			}
		);
		// 資料庫讀不到時，YS CART 的明細回空的、餘額回 0：那不是沒有購物金，要說讀不到。
		if ( $broken ) {
			return new \WP_Error( 'ys_mcp_yscart_uncertain', '讀這位會員的購物金時資料庫沒有正常回覆，這次沒有讀到（不是沒有購物金）。請再讀一次；一直出現請網站管理員檢查資料庫。' );
		}
		if ( [] === $read ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這個會員。' );
		}
		[ 'hist' => $hist, 'balance' => $balance ] = $read;

		$labels = method_exists( $h, 'get_type_labels' ) ? (array) $h::get_type_labels() : [];
		$items  = [];
		foreach ( (array) ( $hist['items'] ?? [] ) as $row ) {
			$row     = (array) $row;
			$type    = (string) ( $row['type'] ?? '' );
			$items[] = [
				'id'          => (int) ( $row['id'] ?? 0 ),
				'type'        => $type,
				'type_label'  => (string) ( $labels[ $type ] ?? $type ),
				'amount'      => YSCartEnv::money( $row['amount'] ?? 0 ),
				'order_id'    => isset( $row['order_id'] ) ? (int) $row['order_id'] : null,
				'description' => mb_substr( (string) ( $row['description'] ?? '' ), 0, 200 ),
				'expires_at'  => $row['expires_at'] ?? null,
				'created_at'  => (string) ( $row['created_at'] ?? '' ),
			];
		}
		return [
			'customer_id' => $cid,
			'balance'     => null === $balance ? null : YSCartEnv::money( $balance ),
			'items'       => $items,
			'total'       => (int) ( $hist['total'] ?? 0 ),
			'pages'       => (int) ( $hist['pages'] ?? 0 ),
			'note'        => '唯讀。發放、扣回、調整購物金不提供（動錢），請店家在後台處理。',
		];
	}

	/* ───────────── 改生日 ───────────── */

	/**
	 * 改生日（YS CART 要求修改原因；空字串＝清除生日）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_birthday( $input = null ) {
		$plan = self::plan_birthday( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		[ $cid, $birthday, $reason ] = [ $plan['customer_id'], $plan['birthday'], $plan['reason'] ];
		$res = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $cid, $birthday, $reason ) {
				return YSCartFormOps::submit_form(
					$s,
					'admin.php?page=' . YSCartEnv::PAGE_MEMBERS . '&action=detail&id=' . $cid,
					[ 'has_field' => 'birthday_reason' ],
					static function ( YSCartForm $f ) use ( $cid, $birthday, $reason ) {
						if ( (string) $cid !== (string) $f->value( 'customer_id' ) ) {
							return new \WP_Error( 'ys_mcp_yscart_form_missing', '後台詳情頁開的不是這個會員。' );
						}
						$ok = $f->set( 'birthday', $birthday );
						return is_wp_error( $ok ) ? $ok : $f->set( 'birthday_reason', $reason );
					},
					null
				);
			}
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		// YS CART 存好、被拒都導回詳情頁；導到的頁面上有錯誤時看生日讀回，是要的才不當成被拒（見 YSCartFormOps::redirected()）。
		$fail = YSCartFormOps::failure( $res['notices'], '修改生日' );
		if ( null !== $fail && ! YSCartFormOps::redirected( $res ) ) {
			return $fail;
		}
		$now = self::current_birthday( $cid );
		if ( false === $now ) {
			// 讀回本身失敗（讀不到這位會員的資料）：不是被拒的證據，也沒有證明寫進去了，回 uncertain。
			return YSCartFormOps::unread_error( '修改會員 #' . $cid . ' 的生日', $res['notices'], '讀不到會員 #' . $cid . ' 的資料。', '請先用 yscart-customer-get（customer_id=' . $cid . '）讀一次生日：已經是要的就不用再送；不是的話再送一次。' );
		}
		$after = (string) $now;
		if ( substr( $after, 0, 10 ) !== $birthday ) {
			return YSCartFormOps::refused( $res['notices'], '修改生日', 'YS CART 沒有更新生日。' );
		}
		YSCartFormOps::log( "YS MCP 修改會員 #{$cid} 生日", [ 'customer_id' => $cid ] );
		$out = [
			'customer_id' => $cid,
			'birthday'    => $birthday,
			'notices'     => $res['notices'],
		];
		if ( null !== $fail ) {
			$out['warnings'] = [ YSCartFormOps::landed_note( $res['notices'] ) ];
		}
		return $out;
	}

	/**
	 * 改生日的驗證（只讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_birthday( $input = null ) {
		$plan = self::plan_birthday( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * 改生日的預覽（現值直接讀表，列給核准的人看）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_birthday( $input = null ) {
		$plan = self::plan_birthday( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$now = $plan['current'];
		return [
			'summary'  => sprintf( /* translators: %s: 會員 ID */ __( '改會員 #%s 的生日', 'ys-mcp' ), $plan['customer_id'] ),
			'rows'     => [
				[ 'label' => __( '生日', 'ys-mcp' ), 'value' => ( null === $now || '' === $now ? __( '（未設定）', 'ys-mcp' ) : substr( (string) $now, 0, 10 ) ) . ' → ' . ( '' === $plan['birthday'] ? __( '（清除）', 'ys-mcp' ) : $plan['birthday'] ), 'tone' => 'warning' ],
				[ 'label' => __( '原因', 'ys-mcp' ), 'value' => $plan['reason'] ],
			],
			'warnings' => [ __( '生日會連動生日購物金與生日禮；YS CART 依自己的規則決定這次改動會不會發放（MCP 不另外發放或扣回）。', 'ys-mcp' ) ],
		];
	}

	/**
	 * 改生日計畫（只讀）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array{customer_id:int, birthday:string, reason:string, current:?string}|\WP_Error
	 */
	private static function plan_birthday( array $input ) {
		$cid      = (int) ( $input['customer_id'] ?? 0 );
		$birthday = (string) ( $input['birthday'] ?? '' );
		$reason   = trim( (string) ( $input['reason'] ?? '' ) );
		foreach ( [ 'birthday', 'expected_birthday' ] as $name ) {
			if ( YSCartMaskedInput::is_customer_mask( $input[ $name ] ?? '' ) ) {
				return YSCartMaskedInput::customer_error( $name, 'kind=member、id=' . $cid ); // 1.7.0
			}
		}
		if ( $cid <= 0 || ( '' !== $birthday && ! YSCartEnv::valid_date( $birthday ) ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '要給 customer_id 與 birthday（YYYY-MM-DD；空字串＝清除）。' );
		}
		if ( '' === $reason || mb_strlen( $reason ) > 500 ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'YS CART 要求填修改原因（reason，1～500 字）。' );
		}
		// 1.4.0 第五次審查 F1：修改原因也不收會讀資料的短代碼（會進會員紀錄）。
		$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_value( $reason, null, 'reason' );
		if ( is_wp_error( $sc ) ) {
			return $sc;
		}
		$current = self::current_birthday( $cid );
		if ( false === $current ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這個會員。' );
		}
		if ( array_key_exists( 'expected_birthday', $input ) ) {
			$want = null === $input['expected_birthday'] ? '' : (string) $input['expected_birthday'];
			if ( substr( (string) $current, 0, 10 ) !== $want ) {
				return new \WP_Error( 'ys_mcp_yscart_content_changed', '會員現在的生日和 expected_birthday 不同。請重讀。' );
			}
		}
		return [
			'customer_id' => $cid,
			'birthday'    => $birthday,
			'reason'      => $reason,
			'current'     => $current,
		];
	}

	/**
	 * 會員現在的生日（直接查表：YSCustomer::find 有請求內快取，寫入在 loopback 請求裡）。
	 *
	 * @param int $cid 會員 ID。
	 * @return string|null|false 生日；NULL＝未設定；false＝沒有這個會員。
	 */
	private static function current_birthday( int $cid ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, birthday FROM {$wpdb->prefix}ys_ec_customers WHERE id = %d", $cid ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( ! is_array( $row ) ) {
			return false;
		}
		return null === $row['birthday'] ? null : (string) $row['birthday'];
	}

	/* ───────────── 指派等級（永遠核准） ───────────── */

	/**
	 * 指派等級的驗證（只讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_tier( $input = null ) {
		$plan = self::plan_tier( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * 指派等級的預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_tier( $input = null ) {
		$plan = self::plan_tier( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$from = null !== $plan['current'] ? sprintf( __( '「%s」', 'ys-mcp' ), (string) ( $plan['current']['name'] ?? '' ) ) : __( '（沒有等級）', 'ys-mcp' );
		return [
			'summary'  => sprintf( /* translators: 1: 會員 ID 2: 原本的等級 3: 新的等級 */ __( '會員 #%1$s 的等級：%2$s → 「%3$s」', 'ys-mcp' ), $plan['customer_id'], $from, (string) $plan['tier']['name'] ),
			'rows'     => [
				[ 'label' => __( '會員', 'ys-mcp' ), 'value' => '#' . $plan['customer_id'] . ' ' . YSCartEnv::mask_name( $plan['customer']->display_name ?? $plan['customer']->name ?? '' ) ],
				[ 'label' => __( '等級', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 原本的等級 2: 新的等級 3: 折扣百分比 4: 生日購物金 */ __( '%1$s → 「%2$s」（全站折扣 %3$s%%、生日購物金 %4$s）', 'ys-mcp' ), $from, (string) $plan['tier']['name'], (string) ( $plan['tier']['default_discount_percent'] ?? '0' ), (string) ( $plan['tier']['birthday_credit'] ?? '0' ) ), 'tone' => 'warning' ],
				[ 'label' => __( '期限', 'ys-mcp' ), 'value' => (string) ( $plan['params']['expiry_mode'] ?? 'tier_default' ) . ( isset( $plan['params']['expires_at'] ) ? ' ' . $plan['params']['expires_at'] : '' ) ],
				[ 'label' => __( '原因', 'ys-mcp' ), 'value' => (string) ( $plan['params']['reason'] ?? __( '（YS CART 預設原因）', 'ys-mcp' ) ) ],
			],
			'warnings' => [ __( '等級會連動會員的折扣與購物金權益；YS CART 可能寄等級變更通知。', 'ys-mcp' ) ],
		];
	}

	/**
	 * 指派等級（YS CART REST change-tier）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function assign_tier( $input = null ) {
		$plan = self::plan_tier( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$res = YSCartRest::call( 'POST', '/admin/customers/' . $plan['customer_id'] . '/change-tier', $plan['params'] );
		if ( ! $res['ok'] ) {
			return YSCartRest::error( $res, '指派會員等級' );
		}
		YSCartFormOps::log( 'YS MCP 指派會員 #' . $plan['customer_id'] . ' 等級', [ 'customer_id' => $plan['customer_id'], 'tier_id' => (int) $plan['tier']['id'] ] );
		$data = is_array( $res['data'] ) ? $res['data'] : [];
		return [
			'customer_id'     => $plan['customer_id'],
			'old_tier_id'     => $data['old_tier_id'] ?? null,
			'new_tier_id'     => $data['new_tier_id'] ?? (int) $plan['tier']['id'],
			'tier_expires_at' => $data['tier_expires_at'] ?? null,
			'changed'         => $data['changed'] ?? null,
			'message'         => $res['message'],
		];
	}

	/**
	 * 指派等級計畫（只讀）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function plan_tier( array $input ) {
		$cid = (int) ( $input['customer_id'] ?? 0 );
		$c   = $cid > 0 && class_exists( '\YangSheep\Ecommerce\Models\YSCustomer' ) ? \YangSheep\Ecommerce\Models\YSCustomer::find( $cid ) : null;
		if ( ! is_object( $c ) ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這個會員。' );
		}
		$tier = YSCartRecordTools::row( 'member_tier', (int) ( $input['tier_id'] ?? 0 ) );
		if ( null === $tier ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這個會員等級（用 yscart-promotions-list kind=member_tier 查）。' );
		}
		$cur_id = isset( $c->tier_id ) ? (int) $c->tier_id : 0;
		if ( array_key_exists( 'expected_tier_id', $input ) && (int) $input['expected_tier_id'] !== $cur_id ) {
			return new \WP_Error( 'ys_mcp_yscart_content_changed', "會員現在的等級是 #{$cur_id}，和 expected_tier_id 不同。請重讀。" );
		}
		$params = [ 'tier_id' => (int) $tier['id'] ];
		$mode   = (string) ( $input['expiry_mode'] ?? '' );
		if ( '' !== $mode ) {
			if ( ! in_array( $mode, [ 'tier_default', 'permanent', 'custom' ], true ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', 'expiry_mode 只能是 tier_default、permanent、custom。' );
			}
			$params['expiry_mode'] = $mode;
			if ( 'custom' === $mode ) {
				if ( ! YSCartEnv::valid_date( (string) ( $input['expires_at'] ?? '' ) ) ) {
					return new \WP_Error( 'ys_mcp_invalid_input', 'expiry_mode=custom 要給 expires_at（YYYY-MM-DD）。' );
				}
				$params['expires_at'] = (string) $input['expires_at'];
			}
		}
		$reason = trim( (string) ( $input['reason'] ?? '' ) );
		$sc     = \YangSheep\MCP\Security\YSShortcodeGuard::check_value( $reason, null, 'reason' );
		if ( is_wp_error( $sc ) ) {
			return $sc; // 1.4.0 第五次審查 F1：原因也不收會讀資料的短代碼。
		}
		if ( '' !== $reason ) {
			$params['reason'] = mb_substr( $reason, 0, 500 );
		} elseif ( '' !== $mode ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '有給 expiry_mode 時 YS CART 要求填 reason。' );
		}
		return [
			'customer_id' => $cid,
			'customer'    => $c,
			'tier'        => $tier,
			'current'     => $cur_id > 0 ? YSCartRecordTools::row( 'member_tier', $cur_id ) : null,
			'params'      => $params,
		];
	}
}
