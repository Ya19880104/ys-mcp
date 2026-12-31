<?php
/**
 * JetEngine 工具包：關聯（Relations）工具——列關聯、讀某物件的子／父、加刪連結。
 *
 * 照 JetEngine 3.x 的關聯（jet_engine()->relations）：
 * - 關聯設定存在 {prefix}jet_post_types（status＝relation），有效的關聯在 get_active_relations()。
 * - 連結存在關聯自己的資料表（預設 {prefix}jet_rel_default，或關聯設成獨立資料表），
 *   一列＝rel_id、parent_object_id、child_object_id；關聯 meta 在另一張表，刪連結時一起刪（delete_rows 的 clear_meta）。
 * - 物件類型寫成「類型::名稱」：posts::post、terms::category、mix::users、cct::代稱。
 * - 加連結走 Relation::update()（同後台從父物件頁加子物件：update context＝child）：
 *   一對一時父物件原本的子會被換掉；一對一、一對多時子物件原本的父會被拿掉。這種取代要 allow_replace:true。
 * - 刪連結走 Relation::delete_rows( parent, child )。
 * - 權限：兩邊物件都要 JetEngine 的 current_user_can( 'edit', … )（文章 edit_post、分類詞 edit_term、使用者 edit_users、
 *   CCT 照內容類型的能力），使用者另外要 edit_user。
 *
 * @package YangSheep\MCP\Tools\JetEngine
 */

namespace YangSheep\MCP\Tools\JetEngine;

use YangSheep\MCP\Tools\YSCachePurger;

defined( 'ABSPATH' ) || exit;

/**
 * 關聯工具。
 */
final class YSJetRelationTools {

	/** 一次最多讀幾筆連結（讀回、快照用）。 */
	private const MAX_ROWS = 5000;

	/* ───────────── 環境 ───────────── */

	/**
	 * 關聯元件。
	 *
	 * @return object|\WP_Error
	 */
	private static function component() {
		if ( ! YSJetEnv::jet_loaded() ) {
			return new \WP_Error( 'ys_mcp_jet_inactive', 'JetEngine 沒有啟用，關聯工具不能用。' );
		}
		$relations = jet_engine()->relations ?? null;
		if ( ! is_object( $relations ) || ! method_exists( $relations, 'get_active_relations' ) || ! is_object( $relations->types_helper ?? null ) ) {
			return new \WP_Error( 'ys_mcp_jet_relations_inactive', 'JetEngine 的關聯元件沒有載入，關聯工具不能用。' );
		}
		return $relations;
	}

	/**
	 * 有效的關聯：ID => Relation。
	 *
	 * @return array<int, object>
	 */
	private static function relations(): array {
		$component = self::component();
		if ( is_wp_error( $component ) ) {
			return [];
		}
		$out = [];
		foreach ( (array) $component->get_active_relations() as $id => $relation ) {
			if ( is_object( $relation ) && method_exists( $relation, 'get_args' ) && is_object( $relation->db ?? null ) ) {
				$out[ (int) $id ] = $relation;
			}
		}
		return $out;
	}

	/**
	 * 找一個關聯。
	 *
	 * @param mixed $id 關聯 ID。
	 * @return object|\WP_Error
	 */
	private static function relation( $id ) {
		$component = self::component();
		if ( is_wp_error( $component ) ) {
			return $component;
		}
		$id        = is_numeric( $id ) ? (int) $id : 0;
		$relations = self::relations();
		if ( $id <= 0 || ! isset( $relations[ $id ] ) ) {
			return new \WP_Error( 'ys_mcp_jet_relation_not_found', sprintf( '找不到關聯 #%d。先用 ys-mcp/jetengine-relations-list 查關聯 ID。', $id ) );
		}
		return $relations[ $id ];
	}

	/**
	 * 關聯的名稱。
	 *
	 * @param object $relation 關聯。
	 */
	private static function relation_name( $relation ): string {
		$name = method_exists( $relation, 'get_relation_name' ) ? (string) $relation->get_relation_name() : '';
		return '' !== $name ? YSJetFields::cut( wp_strip_all_tags( $name ), 200 ) : '#' . (int) $relation->get_id();
	}

	/**
	 * 「類型::名稱」拆開。
	 *
	 * @param string $type 物件類型。
	 * @return array{0: string, 1: string}
	 */
	private static function parts( string $type ): array {
		$parts = explode( '::', $type, 2 );
		return [ (string) ( $parts[0] ?? '' ), (string) ( $parts[1] ?? '' ) ];
	}

	/* ───────────── 權限 ───────────── */

	/**
	 * relations-list 的權限。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function list_permission( $input = null ) {
		unset( $input );
		$component = self::component();
		if ( is_wp_error( $component ) ) {
			return $component;
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new \WP_Error( 'ys_mcp_jet_forbidden', '綁定的 WordPress 帳號沒有編輯文章的權限（edit_posts），不能讀關聯。' );
		}
		return true;
	}

	/**
	 * relation-get 的權限：對 object_id 有編輯權限（同 JetEngine 後台的關聯控制項）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function get_permission( $input = null ) {
		$base = self::list_permission();
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$input    = is_array( $input ) ? $input : [];
		$relation = self::relation( $input['relation'] ?? 0 );
		if ( is_wp_error( $relation ) ) {
			return $relation;
		}
		$side = 'parents' === ( $input['side'] ?? '' ) ? 'child_object' : 'parent_object';
		return self::object_check( $relation, $side, (int) ( $input['object_id'] ?? 0 ) );
	}

	/**
	 * relation-update 的權限：每一組連結兩邊都要能編輯（細節在 plan_update，這裡先看關聯存在、帳號能編輯文章）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function update_permission( $input = null ) {
		$base = self::list_permission();
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$input    = is_array( $input ) ? $input : [];
		$relation = self::relation( $input['relation'] ?? 0 );
		if ( is_wp_error( $relation ) ) {
			return $relation;
		}
		foreach ( [ 'add', 'remove' ] as $key ) {
			foreach ( (array) ( $input[ $key ] ?? [] ) as $pair ) {
				if ( ! is_array( $pair ) ) {
					continue;
				}
				foreach ( [ 'parent_object' => 'parent_id', 'child_object' => 'child_id' ] as $side => $field ) {
					$ok = self::object_check( $relation, $side, (int) ( $pair[ $field ] ?? 0 ) );
					if ( is_wp_error( $ok ) ) {
						return $ok;
					}
				}
			}
		}
		return true;
	}

	/**
	 * 物件存在、類型對、而且帳號能編輯。找不到、類型不對、沒權限都回同一種錯誤（不給探測）。
	 *
	 * @param object $relation 關聯。
	 * @param string $side     parent_object 或 child_object。
	 * @param int    $id       物件 ID。
	 * @return true|\WP_Error
	 */
	private static function object_check( $relation, string $side, int $id ) {
		$type = (string) $relation->get_args( $side );
		[ $kind, $name ] = self::parts( $type );
		$label = 'parent_object' === $side ? '父' : '子';
		$fail  = new \WP_Error(
			'ys_mcp_jet_relation_object_unusable',
			sprintf( '%s物件 #%d 不能用：要是關聯「%s」的 %s，而且綁定的帳號要能編輯它。', $label, $id, self::relation_name( $relation ), $type )
		);
		if ( $id <= 0 || ! self::exists( $kind, $name, $id ) ) {
			return $fail;
		}
		$helper = jet_engine()->relations->types_helper;
		if ( ! (bool) $helper->current_user_can( 'edit', $type, $id, $name ) ) {
			return $fail;
		}
		if ( 'mix' === $kind && 'users' === $name && ! current_user_can( 'edit_user', $id ) ) {
			return $fail;
		}
		return true;
	}

	/**
	 * 物件存在而且是這個類型。
	 *
	 * @param string $kind 類型（posts、terms、mix、cct）。
	 * @param string $name 名稱（文章類型、分類法、users、CCT 代稱）。
	 * @param int    $id   ID。
	 */
	private static function exists( string $kind, string $name, int $id ): bool {
		switch ( $kind ) {
			case 'posts':
				$post = get_post( $id );
				return $post && $name === $post->post_type && ! in_array( $post->post_status, [ 'trash', 'auto-draft' ], true );
			case 'terms':
				$term = get_term( $id, $name );
				return $term instanceof \WP_Term;
			case 'mix':
				return 'users' === $name && false !== get_userdata( $id );
			case 'cct':
				$factory = YSJetEnv::cct( $name );
				return ! is_wp_error( $factory ) && null !== YSJetEnv::cct_item( $factory, $id );
		}
		return false;
	}

	/* ───────────── 讀 ───────────── */

	/**
	 * 列出關聯。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_relations( $input = null ) {
		unset( $input );
		$component = self::component();
		if ( is_wp_error( $component ) ) {
			return $component;
		}
		$out = [];
		foreach ( self::relations() as $id => $relation ) {
			$meta = method_exists( $relation, 'get_meta_fields' ) ? (array) $relation->get_meta_fields() : [];
			$out[] = [
				'id'              => $id,
				'name'            => self::relation_name( $relation ),
				'parent_object'   => (string) $relation->get_args( 'parent_object' ),
				'child_object'    => (string) $relation->get_args( 'child_object' ),
				'type'            => (string) $relation->get_args( 'type' ),
				'single_parent'   => (bool) $relation->is_single_parent(),
				'single_child'    => (bool) $relation->is_single_child(),
				'legacy'          => (bool) $relation->get_args( 'is_legacy' ),
				'own_table'       => (bool) $relation->get_args( 'db_table' ),
				'has_meta_fields' => [] !== $meta,
				'links'           => self::count_links( $relation ),
			];
		}
		return [
			'relations' => $out,
			'note'      => '物件類型寫成「類型::名稱」：posts::文章類型、terms::分類法、mix::users、cct::內容類型代稱。關聯 meta 欄位這組工具不讀也不寫。',
		];
	}

	/**
	 * 一個關聯有幾條連結。
	 *
	 * @param object $relation 關聯。
	 */
	private static function count_links( $relation ): ?int {
		if ( ! method_exists( $relation->db, 'is_table_exists' ) || ! $relation->db->is_table_exists() ) {
			return 0;
		}
		global $wpdb;
		$table = (string) $relation->db->table();
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE rel_id = %s", (string) $relation->get_id() ) );
	}

	/**
	 * 讀某物件的子或父。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_related( $input = null ) {
		$input    = is_array( $input ) ? $input : [];
		$relation = self::relation( $input['relation'] ?? 0 );
		if ( is_wp_error( $relation ) ) {
			return $relation;
		}
		$object_id = (int) ( $input['object_id'] ?? 0 );
		$side      = 'parents' === ( $input['side'] ?? '' ) ? 'parents' : 'children';
		$ok        = self::object_check( $relation, 'parents' === $side ? 'child_object' : 'parent_object', $object_id );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$page     = max( 1, (int) ( $input['page'] ?? 1 ) );
		$per_page = min( 200, max( 1, (int) ( $input['per_page'] ?? 50 ) ) );
		$ids      = self::related_ids( $relation, $object_id, $side );
		$type     = (string) $relation->get_args( 'parents' === $side ? 'parent_object' : 'child_object' );
		$items    = [];
		foreach ( array_slice( $ids, ( $page - 1 ) * $per_page, $per_page ) as $id ) {
			$items[] = self::item( $type, $id );
		}
		return [
			'relation'   => (int) $relation->get_id(),
			'name'       => self::relation_name( $relation ),
			'object_id'  => $object_id,
			'side'       => $side,
			'item_type'  => $type,
			'total'      => count( $ids ),
			'page'       => $page,
			'per_page'   => $per_page,
			'has_more'   => $page * $per_page < count( $ids ),
			'items'      => $items,
			'hash'       => self::hash( $relation, $object_id, $side, $ids ),
		];
	}

	/**
	 * 某物件的子或父 ID（直接讀資料表，不用 JetEngine 的物件快取；照 ID 排序）。
	 *
	 * @param object $relation  關聯。
	 * @param int    $object_id 物件 ID。
	 * @param string $side      children 或 parents。
	 * @return array<int, int>
	 */
	private static function related_ids( $relation, int $object_id, string $side ): array {
		$from = 'parents' === $side ? 'child_object_id' : 'parent_object_id';
		$to   = 'parents' === $side ? 'parent_object_id' : 'child_object_id';
		$ids  = [];
		foreach ( self::rows( $relation, [ $from => [ $object_id ] ] ) as $row ) {
			$ids[] = (int) $row[ $to ];
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	/**
	 * 讀連結列（直接查資料表）。
	 *
	 * @param object                          $relation 關聯。
	 * @param array<string, array<int, int>> $where    parent_object_id／child_object_id => ID 清單（兩個都給＝OR）。
	 * @return array<int, array{parent_object_id: int, child_object_id: int}>
	 */
	private static function rows( $relation, array $where ): array {
		if ( ! method_exists( $relation->db, 'is_table_exists' ) || ! $relation->db->is_table_exists() ) {
			return [];
		}
		global $wpdb;
		$table = (string) $relation->db->table();
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
			return [];
		}
		$or     = [];
		$params = [ (string) $relation->get_id() ];
		foreach ( [ 'parent_object_id', 'child_object_id' ] as $column ) {
			$ids = array_values( array_unique( array_map( 'intval', (array) ( $where[ $column ] ?? [] ) ) ) );
			if ( [] === $ids ) {
				continue;
			}
			$or[]   = $column . ' IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$params = array_merge( $params, $ids );
		}
		if ( [] === $or ) {
			return [];
		}
		$params[] = self::MAX_ROWS;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$raw = (array) $wpdb->get_results( $wpdb->prepare( "SELECT parent_object_id, child_object_id FROM `{$table}` WHERE rel_id = %s AND (" . implode( ' OR ', $or ) . ') ORDER BY parent_object_id, child_object_id LIMIT %d', $params ), ARRAY_A );
		$out = [];
		foreach ( $raw as $row ) {
			$out[] = [
				'parent_object_id' => (int) $row['parent_object_id'],
				'child_object_id'  => (int) $row['child_object_id'],
			];
		}
		return $out;
	}

	/**
	 * 樂觀鎖：關聯、物件、方向與目前的相關 ID。
	 *
	 * @param object          $relation  關聯。
	 * @param int             $object_id 物件 ID。
	 * @param string          $side      children 或 parents。
	 * @param array<int, int> $ids       相關 ID。
	 */
	private static function hash( $relation, int $object_id, string $side, array $ids ): string {
		return md5( wp_hash( 'ys-mcp-jet-rel|' . (int) $relation->get_id() . '|' . $object_id . '|' . $side . '|' . implode( ',', $ids ), 'nonce' ) );
	}

	/**
	 * 一個相關物件給 AI 看的樣子（使用者只給 ID，不給姓名）。
	 *
	 * @param string $type 物件類型。
	 * @param int    $id   ID。
	 * @return array<string, mixed>
	 */
	private static function item( string $type, int $id ): array {
		[ $kind, $name ] = self::parts( $type );
		$out = [
			'id'   => $id,
			'type' => $type,
		];
		if ( 'posts' === $kind ) {
			$post = get_post( $id );
			if ( $post ) {
				$out['title']  = YSJetFields::cut( wp_strip_all_tags( get_the_title( $post ) ), 200 );
				$out['status'] = (string) $post->post_status;
			} else {
				$out['missing'] = true;
			}
		} elseif ( 'terms' === $kind ) {
			$term = get_term( $id, $name );
			if ( $term instanceof \WP_Term ) {
				$out['title'] = YSJetFields::cut( wp_strip_all_tags( $term->name ), 200 );
			} else {
				$out['missing'] = true;
			}
		} elseif ( 'mix' === $kind && 'users' === $name ) {
			if ( false === get_userdata( $id ) ) {
				$out['missing'] = true;
			}
		}
		return $out;
	}

	/* ───────────── 寫 ───────────── */

	/**
	 * 寫入計畫：驗證、樂觀鎖、算出會加、會刪、會被取代的連結。ys_validate、ys_preview、ys_risk_when、執行共用，只讀。
	 *
	 * @param mixed $input      輸入。
	 * @param bool  $check_lock 要不要檢查樂觀鎖。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function plan_update( $input, bool $check_lock = true ) {
		$input    = is_array( $input ) ? $input : [];
		$relation = self::relation( $input['relation'] ?? 0 );
		if ( is_wp_error( $relation ) ) {
			return $relation;
		}
		$add    = self::pairs( $input['add'] ?? [] );
		$remove = self::pairs( $input['remove'] ?? [] );
		if ( is_wp_error( $add ) ) {
			return $add;
		}
		if ( is_wp_error( $remove ) ) {
			return $remove;
		}
		if ( [] === $add && [] === $remove ) {
			return new \WP_Error( 'ys_mcp_jet_relation_nothing', 'add 或 remove 至少要給一組 {parent_id, child_id}。' );
		}
		$both = array_intersect( array_keys( $add ), array_keys( $remove ) );
		if ( [] !== $both ) {
			return new \WP_Error( 'ys_mcp_jet_relation_conflict', sprintf( '同一組連結（%s）不能同時加又刪。', implode( '、', array_map( [ self::class, 'pair_label' ], array_slice( $both, 0, 5 ) ) ) ) );
		}
		$errors = [];
		foreach ( [ $add, $remove ] as $list ) {
			foreach ( $list as $pair ) {
				foreach ( [ 'parent_object' => 0, 'child_object' => 1 ] as $side => $index ) {
					$ok = self::object_check( $relation, $side, $pair[ $index ] );
					if ( is_wp_error( $ok ) ) {
						$errors[] = $ok->get_error_message();
					}
				}
			}
		}
		if ( [] !== $errors ) {
			return new \WP_Error( 'ys_mcp_jet_relation_object_unusable', implode( ' ', array_slice( array_values( array_unique( $errors ) ), 0, 10 ) ) );
		}
		if ( $check_lock && isset( $input['expected_hash'] ) ) {
			$for = is_array( $input['hash_for'] ?? null ) ? $input['hash_for'] : null;
			if ( null === $for ) {
				return new \WP_Error( 'ys_mcp_jet_relation_hash_for', '帶 expected_hash 時要一起帶 hash_for（那次 jetengine-relation-get 的 object_id 與 side）。' );
			}
			$side = 'parents' === ( $for['side'] ?? '' ) ? 'parents' : 'children';
			$oid  = (int) ( $for['object_id'] ?? 0 );
			$now  = self::hash( $relation, $oid, $side, self::related_ids( $relation, $oid, $side ) );
			if ( ! hash_equals( $now, strtolower( (string) $input['expected_hash'] ) ) ) {
				return new \WP_Error( 'ys_mcp_jet_stale', sprintf( '關聯「%s」裡 #%d 的%s在你讀取之後被改過（hash 不同），沒有寫入。請用 jetengine-relation-get 重讀後再送。', self::relation_name( $relation ), $oid, 'parents' === $side ? '父物件' : '子物件' ) );
			}
		}
		$parents = [];
		$children = [];
		foreach ( array_merge( array_values( $add ), array_values( $remove ) ) as $pair ) {
			$parents[]  = $pair[0];
			$children[] = $pair[1];
		}
		$before  = self::rows( $relation, [ 'parent_object_id' => $parents, 'child_object_id' => $children ] );
		$working = [];
		foreach ( $before as $row ) {
			$working[ self::key( $row['parent_object_id'], $row['child_object_id'] ) ] = [ $row['parent_object_id'], $row['child_object_id'] ];
		}
		$to_remove = [];
		$missing   = [];
		foreach ( $remove as $key => $pair ) {
			if ( isset( $working[ $key ] ) ) {
				$to_remove[ $key ] = $pair;
				unset( $working[ $key ] );
			} else {
				$missing[ $key ] = $pair;
			}
		}
		$to_add   = [];
		$existing = [];
		$replaced = [];
		$single_c = (bool) $relation->is_single_child();
		$single_p = (bool) $relation->is_single_parent();
		foreach ( $add as $key => $pair ) {
			if ( isset( $working[ $key ] ) ) {
				$existing[ $key ] = $pair;
				continue;
			}
			// 照 Relation::update()（context＝child）：一對一時父物件的其他子被換掉；子物件只能有一個父時，其他父被拿掉。
			foreach ( $working as $wkey => $row ) {
				if ( ( $single_c && $row[0] === $pair[0] && $row[1] !== $pair[1] ) || ( $single_p && $row[1] === $pair[1] && $row[0] !== $pair[0] ) ) {
					$replaced[ $wkey ] = $row;
					unset( $working[ $wkey ] );
				}
			}
			$to_add[ $key ]  = $pair;
			$working[ $key ] = $pair;
		}
		if ( [] !== $replaced && empty( $input['allow_replace'] ) ) {
			return new \WP_Error(
				'ys_mcp_jet_relation_replace',
				sprintf(
					'關聯「%s」是 %s，加這些連結會拿掉既有的連結：%s。確定要取代就帶 allow_replace:true 再送（會連同那些連結的關聯 meta 一起刪）。',
					self::relation_name( $relation ),
					(string) $relation->get_args( 'type' ),
					implode( '、', array_map( [ self::class, 'pair_label' ], array_slice( array_keys( $replaced ), 0, 10 ) ) )
				)
			);
		}
		return [
			'relation' => $relation,
			'name'     => self::relation_name( $relation ),
			'parents'  => array_values( array_unique( $parents ) ),
			'children' => array_values( array_unique( $children ) ),
			'before'   => $before,
			'after'    => array_values( $working ),
			'add'      => $to_add,
			'existing' => $existing,
			'remove'   => $to_remove,
			'missing'  => $missing,
			'replaced' => $replaced,
		];
	}

	/**
	 * 整理輸入的連結清單：key（p:c）=> [parent_id, child_id]。
	 *
	 * @param mixed $list 輸入。
	 * @return array<string, array{0: int, 1: int}>|\WP_Error
	 */
	private static function pairs( $list ) {
		if ( ! is_array( $list ) ) {
			return new \WP_Error( 'ys_mcp_jet_relation_invalid', 'add／remove 要是 {parent_id, child_id} 的陣列。' );
		}
		$out = [];
		foreach ( $list as $pair ) {
			$parent = is_array( $pair ) && is_int( $pair['parent_id'] ?? null ) ? $pair['parent_id'] : 0;
			$child  = is_array( $pair ) && is_int( $pair['child_id'] ?? null ) ? $pair['child_id'] : 0;
			if ( $parent <= 0 || $child <= 0 ) {
				return new \WP_Error( 'ys_mcp_jet_relation_invalid', 'add／remove 的每一組都要有正整數的 parent_id 與 child_id。' );
			}
			$out[ self::key( $parent, $child ) ] = [ $parent, $child ];
		}
		return $out;
	}

	/**
	 * 連結的鍵。
	 *
	 * @param int $parent 父 ID。
	 * @param int $child  子 ID。
	 */
	private static function key( int $parent, int $child ): string {
		return $parent . ':' . $child;
	}

	/**
	 * 訊息裡的連結（父 #p → 子 #c）。
	 *
	 * @param string $key 連結的鍵。
	 */
	public static function pair_label( string $key ): string {
		$parts = explode( ':', $key );
		return sprintf( '父 #%d → 子 #%d', (int) ( $parts[0] ?? 0 ), (int) ( $parts[1] ?? 0 ) );
	}

	/**
	 * ys_validate。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_update( $input ) {
		$plan = self::plan_update( $input );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * ys_risk_when：有移除或被取代的連結 → 破壞性。輸入不合格回 null（交給驗證擋）。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function risk_when_update( $input ): ?string {
		$plan = self::plan_update( $input, false );
		if ( is_wp_error( $plan ) ) {
			return null;
		}
		return [] !== $plan['remove'] || [] !== $plan['replaced'] ? 'destructive' : null;
	}

	/**
	 * ys_preview：每組連結一列。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_update( $input ) {
		$plan = self::plan_update( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$relation = $plan['relation'];
		$ptype    = (string) $relation->get_args( 'parent_object' );
		$ctype    = (string) $relation->get_args( 'child_object' );
		$rows     = [];
		$warnings = [];
		$line     = static function ( array $pair ) use ( $ptype, $ctype ): string {
			return self::object_label( $ptype, $pair[0] ) . ' → ' . self::object_label( $ctype, $pair[1] );
		};
		foreach ( $plan['add'] as $pair ) {
			$rows[] = YSJetPreview::row( __( '加入連結', 'ys-mcp' ), $line( $pair ) );
		}
		foreach ( $plan['remove'] as $pair ) {
			$rows[] = YSJetPreview::row( __( '移除連結', 'ys-mcp' ), $line( $pair ), 'danger' );
		}
		foreach ( $plan['replaced'] as $pair ) {
			$rows[] = YSJetPreview::row( __( '被取代（移除）', 'ys-mcp' ), $line( $pair ), 'danger' );
		}
		foreach ( $plan['existing'] as $pair ) {
			$rows[] = YSJetPreview::row( __( '已經有（不變）', 'ys-mcp' ), $line( $pair ) );
		}
		foreach ( $plan['missing'] as $pair ) {
			$rows[] = YSJetPreview::row( __( '本來就沒有（不變）', 'ys-mcp' ), $line( $pair ) );
		}
		if ( [] !== $plan['remove'] || [] !== $plan['replaced'] ) {
			$warnings[] = __( '移除或被取代的連結，它們的關聯 meta 也會一起刪掉，不能復原。', 'ys-mcp' );
		}
		return YSJetPreview::build(
			sprintf( /* translators: 1: 關聯名稱 2: 關聯 ID 3: 關聯種類 4: 加幾條 5: 移除幾條 6: 取代幾條 */ __( '關聯「%1$s」（#%2$d，%3$s）：加 %4$d 條、移除 %5$d 條、取代 %6$d 條', 'ys-mcp' ), $plan['name'], (int) $relation->get_id(), (string) $relation->get_args( 'type' ), count( $plan['add'] ), count( $plan['remove'] ), count( $plan['replaced'] ) ),
			$rows,
			$warnings
		);
	}

	/**
	 * 預覽裡的物件（文章、分類詞附標題；使用者只給 ID）。
	 *
	 * @param string $type 物件類型。
	 * @param int    $id   ID。
	 */
	private static function object_label( string $type, int $id ): string {
		$item = self::item( $type, $id );
		return isset( $item['title'] ) ? sprintf( /* translators: 1: 物件類型 2: ID 3: 標題 */ __( '%1$s #%2$d「%3$s」', 'ys-mcp' ), $type, $id, YSJetFields::cut( (string) $item['title'], 60 ) ) : sprintf( '%s #%d', $type, $id );
	}

	/**
	 * 執行：先刪再加，讀回比對；不一致時把這次的改動還原。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$plan = self::plan_update( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$relation = $plan['relation'];
		$meta     = [];
		foreach ( array_merge( $plan['remove'], $plan['replaced'] ) as $key => $pair ) {
			$meta[ $key ] = method_exists( $relation, 'get_all_meta' ) ? (array) $relation->get_all_meta( $pair[0], $pair[1] ) : [];
		}
		$failed = '';
		foreach ( $plan['remove'] as $pair ) {
			$relation->delete_rows( $pair[0], $pair[1], true );
		}
		foreach ( $plan['add'] as $key => $pair ) {
			$relation->set_update_context( 'child' );
			$result = $relation->update( $pair[0], $pair[1] );
			if ( false === $result || is_wp_error( $result ) ) {
				$failed = sprintf( 'JetEngine 沒有加入連結 %s（可能有外掛用 jet-engine/relation/update/allow_update 擋掉）', self::pair_label( $key ) );
				break;
			}
		}
		$relation->reset_db_cache();
		self::mark_pages( $relation, $plan ); // 1.4.8：從這裡起連結已經動過，還原失敗回錯誤時也要清。
		$now      = self::rows( $relation, [ 'parent_object_id' => $plan['parents'], 'child_object_id' => $plan['children'] ] );
		$expected = self::pair_keys( $plan['after'] );
		$actual   = self::pair_keys( $now );
		if ( '' === $failed && $expected !== $actual ) {
			$failed = sprintf( '寫完讀回的連結跟預期不一樣（預期 %d 條、實際 %d 條），可能有別的外掛在儲存時改了資料', count( $expected ), count( $actual ) );
		}
		if ( '' !== $failed ) {
			$undo = self::undo( $plan, $meta );
			return new \WP_Error( 'ys_mcp_jet_relation_failed', $failed . '。' . $undo );
		}
		return [
			'relation' => (int) $relation->get_id(),
			'name'     => $plan['name'],
			'added'    => array_map( [ self::class, 'pair_out' ], array_values( $plan['add'] ) ),
			'removed'  => array_map( [ self::class, 'pair_out' ], array_values( $plan['remove'] ) ),
			'replaced' => array_map( [ self::class, 'pair_out' ], array_values( $plan['replaced'] ) ),
			'existing' => array_map( [ self::class, 'pair_out' ], array_values( $plan['existing'] ) ),
			'missing'  => array_map( [ self::class, 'pair_out' ], array_values( $plan['missing'] ) ),
			'links'    => array_map( [ self::class, 'pair_out' ], array_map( static fn( array $r ): array => [ $r['parent_object_id'], $r['child_object_id'] ], $now ) ),
			'note'     => 'links 是這次涉及的父、子物件寫完讀回的全部連結。',
		];
	}

	/**
	 * 1.4.7：關聯存在 JetEngine 自己的資料表，清快取的 hook 看不到，自己標記；兩邊的頁面會列出彼此：
	 * 文章清它的頁面，分類詞與使用者清彙整頁，內容類型清它的單篇文章（有設定單篇頁面時）；
	 * 兩邊都沒有自己的頁面時看不出印在哪裡，清整站。
	 *
	 * @param object               $relation JetEngine 的關聯。
	 * @param array<string, mixed> $plan     計畫（parents、children 是物件 ID）。
	 */
	private static function mark_pages( object $relation, array $plan ): void {
		$found = false;
		foreach ( [ 'parent_object' => 'parents', 'child_object' => 'children' ] as $side => $key ) {
			[ $kind, $name ] = self::parts( (string) $relation->get_args( $side ) );
			foreach ( array_map( 'intval', (array) $plan[ $key ] ) as $id ) {
				$post = 'cct' === $kind ? self::cct_single( $name, $id ) : ( 'posts' === $kind ? $id : 0 );
				if ( $post > 0 ) {
					YSCachePurger::on_post( $post );
					$found = true;
					continue;
				}
				$url = 'terms' === $kind ? get_term_link( $id, $name ) : ( 'mix' === $kind && 'users' === $name ? get_author_posts_url( $id ) : '' );
				if ( is_string( $url ) && '' !== $url ) {
					YSCachePurger::on_url( $url );
					$found = true;
				}
			}
		}
		if ( ! $found ) {
			YSCachePurger::on_site_wide( __( 'JetEngine 關聯', 'ys-mcp' ) );
		}
	}

	/**
	 * 內容類型一筆資料的單篇文章（沒有設定單篇頁面是 0）。
	 *
	 * @param string $slug 內容類型代稱。
	 * @param int    $id   _ID。
	 */
	private static function cct_single( string $slug, int $id ): int {
		$factory = YSJetEnv::cct( $slug );
		$item    = is_wp_error( $factory ) ? null : YSJetEnv::cct_item( $factory, $id );
		return (int) ( $item['cct_single_post_id'] ?? 0 );
	}

	/**
	 * 連結列的鍵（排序過）。
	 *
	 * @param array<int, mixed> $rows 列（[p, c] 或 {parent_object_id, child_object_id}）。
	 * @return array<int, string>
	 */
	private static function pair_keys( array $rows ): array {
		$keys = [];
		foreach ( $rows as $row ) {
			$keys[] = isset( $row['parent_object_id'] ) ? self::key( (int) $row['parent_object_id'], (int) $row['child_object_id'] ) : self::key( (int) $row[0], (int) $row[1] );
		}
		$keys = array_values( array_unique( $keys ) );
		sort( $keys );
		return $keys;
	}

	/**
	 * 回傳裡的一組連結。
	 *
	 * @param array{0: int, 1: int} $pair 連結。
	 * @return array<string, int>
	 */
	public static function pair_out( array $pair ): array {
		return [
			'parent_id' => (int) $pair[0],
			'child_id'  => (int) $pair[1],
		];
	}

	/**
	 * 還原：刪掉這次多出來的連結、補回這次少掉的連結（關聯 meta 盡量寫回）。
	 *
	 * @param array<string, mixed>                $plan 計畫。
	 * @param array<string, array<string, mixed>> $meta 被刪連結原本的關聯 meta。
	 */
	private static function undo( array $plan, array $meta ): string {
		$relation = $plan['relation'];
		$relation->reset_db_cache();
		$before = self::pair_keys( $plan['before'] );
		$now    = self::pair_keys( self::rows( $relation, [ 'parent_object_id' => $plan['parents'], 'child_object_id' => $plan['children'] ] ) );
		foreach ( array_diff( $now, $before ) as $key ) {
			$parts = explode( ':', $key );
			$relation->delete_rows( (int) $parts[0], (int) $parts[1], true );
		}
		foreach ( array_diff( $before, $now ) as $key ) {
			$parts = explode( ':', $key );
			$relation->db->insert(
				[
					'rel_id'           => $relation->get_id(),
					'parent_rel'       => $relation->get_args( 'parent_rel' ),
					'parent_object_id' => (int) $parts[0],
					'child_object_id'  => (int) $parts[1],
				]
			);
			if ( ! empty( $meta[ $key ] ) && method_exists( $relation, 'update_all_meta' ) ) {
				$relation->update_all_meta( $meta[ $key ], (int) $parts[0], (int) $parts[1] );
			}
		}
		$relation->reset_db_cache();
		$after = self::pair_keys( self::rows( $relation, [ 'parent_object_id' => $plan['parents'], 'child_object_id' => $plan['children'] ] ) );
		return $after === $before ? '已把這次的改動還原成原本的連結。' : '還原沒有完全成功，請用 jetengine-relation-get 檢查並到 JetEngine 後台確認。';
	}
}
