<?php
/**
 * core：留言（列、讀、審核、回覆、永久刪除；v0.2）
 *
 * 只處理一般留言、評論、pingback／trackback；訂單備註（order_note）等交易類的「留言」與交易類型文章上的留言一律不碰。
 * 留言者 email 與 IP 預設遮蔽（show_pii=true 才顯示）。回覆是公開內容＝customer_facing：輸入有遮蔽值就拒收。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSCommentTools {

	/** 開放的留言類型。 */
	public const TYPES = [ 'comment', 'review', 'pingback', 'trackback' ];

	/** 審核動作 => [ 目標狀態, 說明 ]。 */
	private const ACTIONS = [
		'approve'   => '核准',
		'unapprove' => '改回待審',
		'spam'      => '標成垃圾',
		'unspam'    => '移出垃圾',
		'trash'     => '移到垃圾桶',
		'untrash'   => '從垃圾桶還原',
	];

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$comment_id = [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '留言 ID。',
		];
		$show_pii   = [ 'type' => 'boolean', 'default' => false, 'description' => 'true＝顯示留言者 email 與 IP（個資，非必要不要開）。' ];
		$cat        = 'ys-mcp-core-comments';
		return [
			'comments-list'  => [
				'label'        => '列出留言',
				'description'  => '依狀態（all、hold 待審、approve、spam、trash）、文章、關鍵字列出留言。留言者 email 與 IP 預設遮蔽。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'moderate_comments',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'status'   => [ 'type' => 'string', 'enum' => [ 'all', 'hold', 'approve', 'spam', 'trash' ], 'default' => 'all' ],
						'post_id'  => [ 'type' => 'integer', 'minimum' => 1 ],
						'search'   => [ 'type' => 'string' ],
						'show_pii' => $show_pii,
						'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20 ],
						'page'     => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ self::class, 'list_comments' ],
				'permission'   => static fn() => YSPermission::cap( 'moderate_comments', '管理留言' ),
			],
			'comment-get'    => [
				'label'        => '讀取留言',
				'description'  => '讀一則留言（完整內容、所屬文章、上層、回覆數）。email 與 IP 預設遮蔽。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'moderate_comments',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'comment_id' => $comment_id,
						'show_pii'   => $show_pii,
					],
					'required'             => [ 'comment_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'get_comment' ],
				'permission'   => [ self::class, 'can_edit' ],
			],
			'comment-moderate' => [
				'label'        => '審核留言',
				'description'  => '審核一則留言：approve（核准）、unapprove（改回待審）、spam、unspam、trash、untrash。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'moderate_comments',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'comment_id' => $comment_id,
						'action'     => [ 'type' => 'string', 'enum' => array_keys( self::ACTIONS ) ],
					],
					'required'             => [ 'comment_id', 'action' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'moderate' ],
				'permission'   => [ self::class, 'can_edit' ],
			],
			'comment-reply'  => [
				'label'        => '回覆留言',
				'description'  => '以綁定帳號的身分公開回覆一則留言（會直接顯示在網站上；原留言還在待審時會一起核准）。內容不能含遮蔽字串。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'moderate_comments',
				'category'     => $cat,
				'idempotent'      => false,
				'customer_facing' => true,
				'input_schema'    => [
					'type'                 => 'object',
					'properties'           => [
						'comment_id' => $comment_id,
						'content'    => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 20000 ],
					],
					'required'             => [ 'comment_id', 'content' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'reply' ],
				'permission'   => [ self::class, 'can_reply' ],
			],
			'comment-delete' => [
				'label'        => '永久刪除留言',
				'description'  => '永久刪除一則已在垃圾留言或垃圾桶裡的留言（無法復原）。其他狀態請先用 comment-moderate 的 spam 或 trash。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'moderate_comments',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'comment_id' => $comment_id ],
					'required'             => [ 'comment_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'delete' ],
				'permission'   => [ self::class, 'can_edit' ],
				'validate'     => [ self::class, 'validate_delete' ],
				'preview'      => [ self::class, 'preview_delete' ],
			],
		];
	}

	/**
	 * 取留言（排除交易類型與非開放的留言類型）。
	 *
	 * @param mixed $input 輸入。
	 * @return \WP_Comment|\WP_Error
	 */
	private static function resolve( $input ) {
		$id      = YSPermission::int_arg( $input, 'comment_id' );
		$comment = $id > 0 ? get_comment( $id ) : null;
		$type    = $comment instanceof \WP_Comment ? ( '' === $comment->comment_type ? 'comment' : $comment->comment_type ) : '';
		$ptype   = $comment instanceof \WP_Comment ? (string) get_post_type( (int) $comment->comment_post_ID ) : '';
		if ( ! $comment instanceof \WP_Comment || ! in_array( $type, self::TYPES, true ) || YSPostTools::is_restricted_type( $ptype ) ) {
			return new \WP_Error( 'ys_mcp_comment_not_found', '找不到留言 #' . $id . '（或它不是一般留言）。' );
		}
		return $comment;
	}

	/**
	 * 權限：這則留言的 edit_comment。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_edit( $input = null ) {
		$comment = self::resolve( $input );
		if ( is_wp_error( $comment ) ) {
			return $comment;
		}
		return YSPermission::object_cap( 'edit_comment', (int) $comment->comment_ID, '管理這則留言' );
	}

	/**
	 * 回覆：moderate_comments＋edit_comment（後台回覆同樣要求），文章要能被讀。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_reply( $input = null ) {
		$check = self::can_edit( $input );
		if ( true !== $check ) {
			return $check;
		}
		$comment = self::resolve( $input );
		return YSPermission::object_cap( 'read_post', (int) $comment->comment_post_ID, '在這篇內容回覆留言' );
	}

	/**
	 * comments-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function list_comments( $input = null ): array {
		$per_page = max( 1, min( 50, YSPermission::int_arg( $input, 'per_page' ) ?: 20 ) );
		$page     = max( 1, YSPermission::int_arg( $input, 'page' ) ?: 1 );
		$status   = YSPostTools::str_arg( $input, 'status', 'all' );
		// type__in 的 comment 也涵蓋舊資料 comment_type 是空字串的一般留言（WP_Comment_Query 內建）。
		$args = [
			'status'        => in_array( $status, [ 'hold', 'approve', 'spam', 'trash' ], true ) ? $status : 'all',
			'type__in'      => self::TYPES,
			'number'        => $per_page,
			'offset'        => ( $page - 1 ) * $per_page,
			'orderby'       => 'comment_date_gmt',
			'order'         => 'DESC',
			'no_found_rows' => false,
		];
		$post_id = YSPermission::int_arg( $input, 'post_id' );
		if ( $post_id > 0 ) {
			$args['post_id'] = $post_id;
		}
		$search = YSPostTools::str_arg( $input, 'search' );
		if ( '' !== $search ) {
			$args['search'] = mb_substr( $search, 0, 200 );
		}
		// WP_Comment_Query 沒有 post_type__not_in（0.2.0-beta.3 修正：之前的排除沒有作用），改成只列允許的類型（post_type IN，
		// 會 JOIN posts）：交易類型與不公開的自訂類型（YSPostTools::is_restricted_type）的留言不列；沒註冊的類型、文章已不存在的留言也不列。
		$args['post_type'] = array_values( array_filter( array_map( 'strval', get_post_types() ), static fn( string $t ): bool => ! YSPostTools::is_restricted_type( $t ) ) );
		$query    = new \WP_Comment_Query();
		$comments = $query->query( $args );
		$show     = self::show_pii( $input );
		$items    = [];
		foreach ( (array) $comments as $comment ) {
			if ( $comment instanceof \WP_Comment && current_user_can( 'edit_comment', (int) $comment->comment_ID ) ) {
				$items[] = self::data( $comment, $show, 300 );
			}
		}
		return [
			'status'   => $args['status'],
			'page'     => $page,
			'per_page' => $per_page,
			'total'    => (int) $query->found_comments,
			'pii'      => $show ? 'shown' : 'masked',
			'items'    => $items,
		];
	}

	/**
	 * comment-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_comment( $input = null ) {
		$comment = self::resolve( $input );
		if ( is_wp_error( $comment ) ) {
			return $comment;
		}
		$data            = self::data( $comment, self::show_pii( $input ), 0 );
		$data['replies'] = (int) get_comments(
			[
				'parent' => (int) $comment->comment_ID,
				'count'  => true,
				'status' => 'all',
			]
		);
		return $data;
	}

	/**
	 * comment-moderate。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function moderate( $input = null ) {
		$comment = self::resolve( $input );
		if ( is_wp_error( $comment ) ) {
			return $comment;
		}
		$action = YSPostTools::str_arg( $input, 'action' );
		$id     = (int) $comment->comment_ID;
		switch ( $action ) {
			case 'approve':
				$ok = wp_set_comment_status( $id, 'approve', true );
				break;
			case 'unapprove':
				$ok = wp_set_comment_status( $id, 'hold', true );
				break;
			case 'spam':
				$ok = wp_spam_comment( $id );
				break;
			case 'unspam':
				$ok = wp_unspam_comment( $id );
				break;
			case 'trash':
				$ok = wp_trash_comment( $id );
				break;
			case 'untrash':
				$ok = wp_untrash_comment( $id );
				break;
			default:
				return new \WP_Error( 'ys_mcp_bad_action', '不認得的動作：' . mb_substr( $action, 0, 20 ) . '。' );
		}
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$fresh  = get_comment( $id );
		$status = $fresh instanceof \WP_Comment ? wp_get_comment_status( $fresh ) : '';
		if ( ! $ok ) {
			return new \WP_Error( 'ys_mcp_moderate_failed', '留言 #' . $id . ' 沒有變更（可能已經是這個狀態：' . $status . '）。' );
		}
		return [
			'message'    => '已' . self::ACTIONS[ $action ] . '留言 #' . $id . '。',
			'comment_id' => $id,
			'status'     => $status,
		];
	}

	/**
	 * comment-reply。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function reply( $input = null ) {
		$parent = self::resolve( $input );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
		if ( in_array( wp_get_comment_status( $parent ), [ 'spam', 'trash' ], true ) ) {
			return new \WP_Error( 'ys_mcp_comment_status', '不能回覆垃圾留言或垃圾桶裡的留言。' );
		}
		// 0.3.0-beta.9：回覆內容的不安全 HTML 一律拒收（YSHtmlGuard；有 unfiltered_html 的帳號留言不經過濾，前台原樣輸出）。
		$unsafe = \YangSheep\MCP\Security\YSHtmlGuard::check_document( YSPostTools::str_arg( $input, 'content' ), '', 'content' );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		$user = wp_get_current_user();
		if ( ! $user instanceof \WP_User || ! $user->exists() ) {
			return new \WP_Error( 'ys_mcp_no_user', '沒有綁定帳號，不能回覆。' );
		}
		if ( 'approved' !== wp_get_comment_status( $parent ) ) {
			wp_set_comment_status( (int) $parent->comment_ID, 'approve' );
		}
		$data = [
			'comment_post_ID'      => (int) $parent->comment_post_ID,
			'comment_parent'       => (int) $parent->comment_ID,
			'comment_content'      => YSPostTools::str_arg( $input, 'content' ),
			'comment_type'         => 'comment',
			'user_id'              => (int) $user->ID,
			'comment_author'       => $user->display_name,
			'comment_author_email' => $user->user_email,
			'comment_author_url'   => $user->user_url,
			'comment_author_IP'    => '',
			'comment_agent'        => 'YS MCP',
		];
		$id   = wp_new_comment( wp_slash( $data ), true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$reply = get_comment( (int) $id );
		return [
			'message'    => '已回覆留言 #' . (int) $parent->comment_ID . '（新留言 #' . (int) $id . '，狀態：' . ( $reply instanceof \WP_Comment ? wp_get_comment_status( $reply ) : '?' ) . '）。',
			'comment_id' => (int) $id,
			'link'       => (string) get_comment_link( (int) $id ),
		];
	}

	/**
	 * comment-delete 的核准前驗證：只收垃圾留言或垃圾桶裡的。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_delete( $input = null ) {
		$comment = self::resolve( $input );
		if ( is_wp_error( $comment ) ) {
			return $comment;
		}
		$status = wp_get_comment_status( $comment );
		if ( ! in_array( $status, [ 'spam', 'trash' ], true ) ) {
			return new \WP_Error( 'ys_mcp_comment_status', '永久刪除只收垃圾留言或垃圾桶裡的留言（#' . (int) $comment->comment_ID . ' 目前：' . $status . '）。請先用 comment-moderate 的 spam 或 trash。' );
		}
		return true;
	}

	/**
	 * comment-delete 的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_delete( $input = null ) {
		$checked = self::validate_delete( $input );
		if ( true !== $checked ) {
			return $checked;
		}
		$comment = self::resolve( $input );
		$replies = (int) get_comments(
			[
				'parent' => (int) $comment->comment_ID,
				'count'  => true,
				'status' => 'all',
			]
		);
		return [
			'summary'  => sprintf( /* translators: 1: 編號 2: 狀態 */ __( '永久刪除留言 #%1$s（%2$s）', 'ys-mcp' ), (int) $comment->comment_ID, wp_get_comment_status( $comment ) ),
			'rows'     => [
				[ 'label' => __( '留言', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 編號 2: 留言者 3: 時間 */ __( '#%1$s，%2$s，%3$s', 'ys-mcp' ), (int) $comment->comment_ID, $comment->comment_author, $comment->comment_date ), 'tone' => 'danger' ],
				[ 'label' => __( '所屬內容', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 編號 2: 標題 */ __( '#%1$s「%2$s」', 'ys-mcp' ), (int) $comment->comment_post_ID, get_the_title( (int) $comment->comment_post_ID ) ) ],
				[ 'label' => __( '內容', 'ys-mcp' ), 'value' => YSContentWriter::text_preview( (string) $comment->comment_content, 300 ) ],
				[ 'label' => __( '回覆', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 數量 */ __( '%s 則（會改掛到上一層）', 'ys-mcp' ), $replies ), 'tone' => $replies > 0 ? 'warning' : 'normal' ],
			],
			'warnings' => [ __( '永久刪除無法復原。', 'ys-mcp' ) ],
		];
	}

	/**
	 * comment-delete。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete( $input = null ) {
		$checked = self::validate_delete( $input );
		if ( true !== $checked ) {
			return $checked;
		}
		$comment = self::resolve( $input );
		if ( ! wp_delete_comment( (int) $comment->comment_ID, true ) ) {
			return new \WP_Error( 'ys_mcp_comment_delete_failed', '無法刪除留言 #' . (int) $comment->comment_ID . '。' );
		}
		return [
			'message'    => '已永久刪除留言 #' . (int) $comment->comment_ID . '。',
			'comment_id' => (int) $comment->comment_ID,
			'deleted'    => true,
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 是否顯示個資。
	 *
	 * @param mixed $input 輸入。
	 */
	private static function show_pii( $input ): bool {
		return is_array( $input ) && true === ( $input['show_pii'] ?? false );
	}

	/**
	 * 留言資料。
	 *
	 * @param \WP_Comment $comment  留言。
	 * @param bool        $show_pii 是否顯示 email 與 IP。
	 * @param int         $max      內容最多幾個字（0＝全部）。
	 * @return array<string, mixed>
	 */
	private static function data( \WP_Comment $comment, bool $show_pii, int $max ): array {
		$content = (string) $comment->comment_content;
		if ( $max > 0 && mb_strlen( $content ) > $max ) {
			$content = mb_substr( $content, 0, $max ) . '…';
		}
		return [
			'id'         => (int) $comment->comment_ID,
			'post_id'    => (int) $comment->comment_post_ID,
			'post_title' => get_the_title( (int) $comment->comment_post_ID ),
			'parent'     => (int) $comment->comment_parent,
			'type'       => '' === $comment->comment_type ? 'comment' : $comment->comment_type,
			'status'     => wp_get_comment_status( $comment ),
			'date'       => $comment->comment_date,
			'author'     => $comment->comment_author,
			'author_url' => $comment->comment_author_url,
			'email'      => $show_pii ? $comment->comment_author_email : YSUserTools::mask_email( (string) $comment->comment_author_email ),
			'ip'         => $show_pii ? $comment->comment_author_IP : ( '' !== (string) $comment->comment_author_IP ? '[遮蔽]' : '' ),
			'user_id'    => (int) $comment->user_id,
			'content'    => $content,
		];
	}
}
