<?php
/**
 * rankmath：分類項目（term）的 SEO（0.2.0-beta.3）
 *
 * 欄位與 Rank Math 1.0.282 原始碼核對：term meta 與文章 meta 同名——
 * - rank_math_title／rank_math_description：字串（可含 Rank Math 變數）；
 * - rank_math_focus_keyword：逗號分隔字串；
 * - rank_math_canonical_url：esc_url_raw；
 * - rank_math_robots：字串清單（空＝用分類法模板或全站設定）；
 * - rank_math_advanced_robots：關聯陣列（max-snippet、max-video-preview、max-image-preview；1.3.0 起可寫，格式同文章）。
 * 分類法模板在 option rank-math-options-titles：tax_{分類法}_title、_description、_custom_robots、_robots；全站 robots_global。
 *
 * 權限：讀要 edit_term（逐項）；改標題、描述、焦點關鍵字另要 rank_math_onpage_general；改 robots、advanced_robots、canonical 另要 rank_math_onpage_advanced。
 * 分類法（1.3.0）：開放給 YS MCP 的（YSTermTools::allowed_taxonomies()，前台公開）照舊，再加上 Rank Math 自己會顯示 SEO 欄位的
 * （RankMath\Helpers\Taxonomy::get_allowed_taxonomies：public、Rank Math 認得、沒被 rank_math/excluded_taxonomies 排除、
 * titles.tax_{分類法}_add_meta_box 沒關）——自訂文章類型上的自訂分類法常只在後者。後者也過站方的 ys_mcp_core_taxonomies；
 * YS CART 前綴、只掛在交易類型上的一律不收。
 * 寫入：expected_hash 樂觀鎖、讀回不一致就還原、robots 白名單（YSRankMathTools::normalize_robots）、canonical 只准本站；
 * 改 robots、advanced_robots 或 canonical 一律要核准（approval_when），核准單有「前 → 後」預覽。
 *
 * meta 是 term meta（不是訂單），不涉及 HPOS。
 *
 * @package YangSheep\MCP\Tools\RankMath
 */

namespace YangSheep\MCP\Tools\RankMath;

use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Core\YSTermTools;
use YangSheep\MCP\Tools\YSCachePurger;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSRankMathTermTools {

	/** 讀寫的 term meta。 */
	private const META = [
		'title'           => 'rank_math_title',
		'description'     => 'rank_math_description',
		'focus_keywords'  => 'rank_math_focus_keyword',
		'canonical_url'   => 'rank_math_canonical_url',
		'robots'          => 'rank_math_robots',
		'advanced_robots' => 'rank_math_advanced_robots',
		'breadcrumb_title' => 'rank_math_breadcrumb_title',
	];

	/** 可以寫的欄位（1.3.0 加 advanced_robots）。 */
	public const WRITABLE = [ 'title', 'description', 'focus_keywords', 'canonical_url', 'robots', 'breadcrumb_title', 'advanced_robots' ];

	/** 改了一定要核准的欄位。 */
	public const APPROVAL_FIELDS = [ 'robots', 'canonical_url', 'advanced_robots' ];

	/** 值是陣列的欄位（reset＝空陣列）。 */
	private const ARRAY_FIELDS = [ 'robots', 'advanced_robots' ];

	/** YS CART 的分類法前綴：一律不收。 */
	private const BLOCKED_PREFIXES = [ 'ys_ec_', 'ys-ec-', 'ys_cart', 'ys-cart', 'yscart' ];

	/* ───────────── 分類法與項目 ───────────── */

	/**
	 * 可以讀寫 SEO 的分類法：開放給 YS MCP、前台公開、不是 YS CART 的；1.3.0 再加上 Rank Math 自己會顯示 SEO 欄位的。
	 *
	 * @return string[]
	 */
	public static function allowed_taxonomies(): array {
		$out = [];
		foreach ( YSTermTools::allowed_taxonomies() as $name ) {
			if ( self::blocked_name( $name ) || ! is_taxonomy_viewable( $name ) ) {
				continue;
			}
			$out[] = $name;
		}
		$rank_math = self::rank_math_taxonomies();
		/** 站方用 ys_mcp_core_taxonomies 拿掉的分類法，這裡也不加回來（說明見 YSTermTools::allowed_taxonomies()）。 */
		foreach ( (array) apply_filters( 'ys_mcp_core_taxonomies', $rank_math ) as $name ) {
			if ( ! is_string( $name ) || in_array( $name, $out, true ) || ! in_array( $name, $rank_math, true ) || self::blocked_name( $name ) || self::transaction_only( $name ) ) {
				continue;
			}
			$out[] = $name;
		}
		return $out;
	}

	/**
	 * Rank Math 會在編輯畫面顯示 SEO 欄位的分類法（同 RankMath\Helpers\Taxonomy::get_allowed_taxonomies，不用它的靜態快取）：
	 * public、Rank Math 認得（YSRankMathTools::rank_math_viewable）、過 rank_math/excluded_taxonomies、titles.tax_{分類法}_add_meta_box 沒關
	 * （沒有這個鍵、off、false 都算關；Rank Math 安裝時只有 category 預設開）。
	 *
	 * @return string[]
	 */
	public static function rank_math_taxonomies(): array {
		$taxes = [];
		foreach ( get_taxonomies( [ 'public' => true ], 'objects' ) as $tax ) {
			if ( $tax instanceof \WP_Taxonomy && YSRankMathTools::rank_math_viewable( $tax ) ) {
				$taxes[ $tax->name ] = $tax;
			}
		}
		/** Rank Math 自己的 filter（includes/helpers/class-taxonomy.php filter_exclude_taxonomies）。 */
		$taxes = apply_filters( 'rank_math/excluded_taxonomies', $taxes );
		$out   = [];
		foreach ( is_array( $taxes ) ? array_keys( $taxes ) : [] as $name ) {
			if ( taxonomy_exists( (string) $name ) && false !== YSRankMathTools::setting( 'tax_' . $name . '_add_meta_box' ) ) {
				$out[] = (string) $name;
			}
		}
		return $out;
	}

	/**
	 * 只掛在交易類型（訂單、退款、優惠券、訂閱…）上的分類法。
	 *
	 * @param string $name 分類法。
	 */
	private static function transaction_only( string $name ): bool {
		$tax = get_taxonomy( $name );
		if ( ! $tax instanceof \WP_Taxonomy ) {
			return true;
		}
		$types = array_map( 'strval', (array) $tax->object_type );
		return [] !== $types && [] === array_filter( $types, static fn( string $type ): bool => ! YSPostTools::is_transaction_type( $type ) );
	}

	/**
	 * 名稱是不是 YS CART 前綴。
	 *
	 * @param string $name 分類法。
	 */
	private static function blocked_name( string $name ): bool {
		$lower = strtolower( $name );
		foreach ( self::BLOCKED_PREFIXES as $prefix ) {
			if ( 0 === strpos( $lower, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 取項目：分類法要在允許清單、項目要存在且屬於這個分類法。
	 *
	 * @param mixed $input 輸入。
	 * @return \WP_Term|\WP_Error
	 */
	public static function resolve_term( $input ) {
		$name = is_array( $input ) && is_string( $input['taxonomy'] ?? null ) ? $input['taxonomy'] : '';
		if ( ! in_array( $name, self::allowed_taxonomies(), true ) ) {
			return new \WP_Error( 'ys_mcp_rm_taxonomy_not_allowed', '分類法「' . mb_substr( $name, 0, 40 ) . '」不存在、前台不公開或不開放給 YS MCP。可用的：' . implode( '、', self::allowed_taxonomies() ) . '。' );
		}
		$id   = YSPermission::int_arg( $input, 'term_id' );
		$term = $id > 0 ? get_term( $id, $name ) : null;
		if ( ! $term instanceof \WP_Term ) {
			return new \WP_Error( 'ys_mcp_rm_term_not_found', $name . ' 沒有 #' . $id . ' 這個項目（先用 terms-list 找 ID）。' );
		}
		return $term;
	}

	/* ───────────── 權限 ───────────── */

	/**
	 * 讀：edit_term（逐項）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_read( $input = null ) {
		$term = self::resolve_term( $input );
		if ( is_wp_error( $term ) ) {
			return $term;
		}
		return YSPermission::object_cap( 'edit_term', (int) $term->term_id, '讀取這個分類項目的 SEO 設定' );
	}

	/**
	 * 改：edit_term＋rank_math_onpage_general；有 robots、advanced_robots 或 canonical_url 另要 rank_math_onpage_advanced。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_update( $input = null ) {
		$term = self::resolve_term( $input );
		if ( is_wp_error( $term ) ) {
			return $term;
		}
		$ok = YSPermission::object_cap( 'edit_term', (int) $term->term_id, '修改這個分類項目的 SEO 設定' );
		if ( true !== $ok ) {
			return $ok;
		}
		$ok = YSPermission::cap( 'rank_math_onpage_general', '修改分類項目的 SEO 標題與描述' );
		if ( true !== $ok ) {
			return $ok;
		}
		if ( self::approval_when( $input ) ) {
			return YSPermission::cap( 'rank_math_onpage_advanced', '修改分類項目的索引設定（robots、advanced_robots、canonical）' );
		}
		return true;
	}

	/**
	 * 這一次是不是一定要核准：有改 robots、advanced_robots 或 canonical_url（含 reset 這幾個）。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function approval_when( $input = null ): bool {
		if ( ! is_array( $input ) ) {
			return false;
		}
		foreach ( self::APPROVAL_FIELDS as $field ) {
			if ( array_key_exists( $field, $input ) || in_array( $field, (array) ( $input['reset'] ?? [] ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/* ───────────── 工具 ───────────── */

	/**
	 * rankmath-term-seo-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$term = self::resolve_term( $input );
		if ( is_wp_error( $term ) ) {
			return $term;
		}
		$meta    = self::read_meta( (int) $term->term_id );
		$tpl     = self::templates( $term->taxonomy );
		$link    = get_term_link( $term );
		$metabox = in_array( $term->taxonomy, self::rank_math_taxonomies(), true );
		$out     = [
			'term'            => [
				'id'       => (int) $term->term_id,
				'taxonomy' => $term->taxonomy,
				'name'     => $term->name,
				'slug'     => $term->slug,
				'count'    => (int) $term->count,
				'link'     => is_string( $link ) ? $link : '',
			],
			'title'           => [
				'value'  => $meta['title'],
				'source' => '' !== $meta['title'] ? 'meta' : 'template',
			],
			'description'     => [
				'value'  => $meta['description'],
				'source' => '' !== $meta['description'] ? 'meta' : 'template',
			],
			'focus_keywords'  => self::keywords( $meta['focus_keywords'] ),
			'canonical_url'   => [
				'value'  => $meta['canonical_url'],
				'source' => '' !== $meta['canonical_url'] ? 'meta' : 'default',
			],
			'robots'          => self::robots_info( $meta['robots'], $term->taxonomy ),
			'advanced_robots' => [
				'value'  => $meta['advanced_robots'],
				'source' => [] !== $meta['advanced_robots'] ? 'meta' : 'default',
			],
			'breadcrumb_title' => '' !== $meta['breadcrumb_title'] ? [ 'value' => $meta['breadcrumb_title'], 'source' => 'meta' ] : [ 'value' => '', 'source' => 'default', 'note' => '沒設：麵包屑用項目名稱。' ],
			'template'        => $tpl,
			// 1.3.0：Rank Math 在這個分類法的編輯畫面有沒有顯示 SEO 欄位（不算進 hash）。
			'rank_math_metabox' => $metabox,
			'notes'           => $metabox ? [] : [ 'Rank Math 沒有在這個分類法的編輯畫面顯示 SEO 欄位（Rank Math → Titles & Meta → 這個分類法的 Add SEO Controls 關著，或分類法被排除）；這裡寫的值前台照樣會用，只是後台編輯畫面看不到。' ],
			'hash'            => self::hash( $meta ),
		];
		$rendered = self::rendered( $meta, $tpl, $term );
		if ( null !== $rendered ) {
			$out['rendered'] = $rendered;
		}
		return $out;
	}

	/**
	 * rankmath-term-seo-update 的核准前驗證（與執行共用 plan）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * rankmath-term-seo-update 的核准單預覽：每個欄位「前 → 後」。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function preview( $input = null ): array {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return [
				'summary'  => __( '分類項目 SEO 設定（輸入有誤，執行時會被拒絕）', 'ys-mcp' ),
				'rows'     => [],
				'warnings' => [ $plan->get_error_message() ],
			];
		}
		$term = $plan['term'];
		$rows = [
			[ 'label' => __( '分類項目', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 分類法與 ID 2: 名稱 */ __( '%1$s（%2$s）', 'ys-mcp' ), $term->taxonomy . ' #' . $term->term_id, $term->name ) ],
		];
		foreach ( $plan['changes'] as $field => $value ) {
			$before = $plan['meta'][ $field ];
			$rows[] = [
				'label' => $field,
				'value' => self::show( $before ) . ' → ' . self::show( $value ),
				'tone'  => in_array( $field, self::APPROVAL_FIELDS, true ) ? 'warning' : null,
			];
		}
		return [
			'summary'  => sprintf( /* translators: %s: 分類項目 */ __( '修改 %s 的 Rank Math SEO 設定', 'ys-mcp' ), $term->name ),
			'rows'     => array_map( static fn( array $row ): array => array_filter( $row, static fn( $v ) => null !== $v ), $rows ),
			'warnings' => $plan['warn'],
		];
	}

	/**
	 * rankmath-term-seo-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$term    = $plan['term'];
		$id      = (int) $term->term_id;
		$meta    = $plan['meta'];
		$changes = $plan['changes'];
		foreach ( $changes as $field => $value ) {
			if ( '' === $value || [] === $value ) {
				delete_term_meta( $id, self::META[ $field ] );
			} else {
				update_term_meta( $id, self::META[ $field ], is_string( $value ) ? wp_slash( $value ) : $value );
			}
		}
		$after = self::read_meta( $id );
		foreach ( $changes as $field => $value ) {
			if ( $after[ $field ] !== $value ) {
				self::restore( $id, $meta, array_keys( $changes ) );
				return new \WP_Error( 'ys_mcp_rm_readback_failed', $field . ' 寫入後讀回不一致（可能被其他外掛改寫），已還原。' );
			}
		}
		YSCachePurger::on_site_wide( __( '分類項目 SEO', 'ys-mcp' ) );
		$sitemap = array_intersect( array_keys( $changes ), self::APPROVAL_FIELDS ) ? self::invalidate_sitemap( $term->taxonomy ) : false;
		$before  = [];
		$now     = [];
		foreach ( array_keys( $changes ) as $field ) {
			$before[ $field ] = $meta[ $field ];
			$now[ $field ]    = $after[ $field ];
		}
		$out      = [
			'message'         => '已更新 ' . $term->taxonomy . ' #' . $id . '（' . $term->name . '）的 SEO 設定。',
			'before'          => $before,
			'after'           => $now,
			'sitemap_cleared' => $sitemap,
			'hash'            => self::hash( $after ),
			'warnings'        => $plan['warn'],
		];
		$rendered = self::rendered( $after, self::templates( $term->taxonomy ), $term );
		if ( null !== $rendered ) {
			$out['rendered'] = $rendered;
		}
		return $out;
	}

	/**
	 * 檢查輸入並算出要寫的欄位（驗證、預覽、執行共用；只讀）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array{term: \WP_Term, meta: array<string, mixed>, changes: array<string, mixed>, warn: string[]}|\WP_Error
	 */
	public static function plan( array $input ) {
		$term = self::resolve_term( $input );
		if ( is_wp_error( $term ) ) {
			return $term;
		}
		$meta = self::read_meta( (int) $term->term_id );
		if ( (string) ( $input['expected_hash'] ?? '' ) !== self::hash( $meta ) ) {
			return new \WP_Error( 'ys_mcp_rm_content_changed', 'content_changed：讀取之後被改過（或 expected_hash 不對）。請重新呼叫 rankmath-term-seo-get 拿新的 hash。' );
		}
		$reset = [];
		foreach ( (array) ( $input['reset'] ?? [] ) as $field ) {
			if ( ! is_string( $field ) || ! in_array( $field, self::WRITABLE, true ) ) {
				return new \WP_Error( 'ys_mcp_rm_bad_reset', 'reset 只能是 ' . implode( '、', self::WRITABLE ) . '。' );
			}
			if ( array_key_exists( $field, $input ) ) {
				return new \WP_Error( 'ys_mcp_rm_bad_reset', $field . ' 不能同時給值又 reset。' );
			}
			$reset[ $field ] = true;
		}
		$changes = [];
		$warn    = [];
		foreach ( array_keys( $reset ) as $field ) {
			$changes[ $field ] = in_array( $field, self::ARRAY_FIELDS, true ) ? [] : '';
		}
		foreach ( [ 'title' => 120, 'description' => 320 ] as $field => $max ) {
			if ( ! array_key_exists( $field, $input ) ) {
				continue;
			}
			if ( ! is_string( $input[ $field ] ) ) {
				return new \WP_Error( 'ys_mcp_rm_bad_value', $field . ' 要是字串。' );
			}
			$value = self::plain( $input[ $field ] );
			if ( '' === $value ) {
				return new \WP_Error( 'ys_mcp_rm_empty', $field . ' 是空的；要回到分類法模板請用 reset: ["' . $field . '"]。' );
			}
			if ( mb_strlen( $value ) > $max ) {
				return new \WP_Error( 'ys_mcp_rm_too_long', $field . ' 超過 ' . $max . ' 字。' );
			}
			$soft = 'title' === $field ? 60 : 160;
			if ( mb_strlen( $value ) > $soft ) {
				$warn[] = sprintf( /* translators: 1: 欄位 2: 現在幾字 3: 建議幾字 */ __( 'too_long：%1$s 有 %2$s 字，超過建議的 %3$s 字（中文約一半），搜尋結果可能被截斷。', 'ys-mcp' ), $field, mb_strlen( $value ), $soft );
			}
			$changes[ $field ] = $value;
		}
		if ( array_key_exists( 'focus_keywords', $input ) ) {
			if ( ! is_array( $input['focus_keywords'] ) ) {
				return new \WP_Error( 'ys_mcp_rm_bad_value', 'focus_keywords 要是字串陣列。' );
			}
			$list = [];
			foreach ( $input['focus_keywords'] as $kw ) {
				$kw = self::plain( str_replace( ',', ' ', is_scalar( $kw ) ? (string) $kw : '' ) );
				if ( '' !== $kw && ! in_array( $kw, $list, true ) ) {
					$list[] = mb_substr( $kw, 0, 100 );
				}
			}
			if ( count( $list ) > YSRankMathTools::max_keywords() ) {
				return new \WP_Error( 'ys_mcp_rm_too_many_keywords', YSRankMathTools::keywords_text( count( $list ) ) );
			}
			if ( [] === $list ) {
				return new \WP_Error( 'ys_mcp_rm_empty', 'focus_keywords 是空的；要清掉請用 reset: ["focus_keywords"]。' );
			}
			$changes['focus_keywords'] = implode( ',', $list );
		}
		if ( array_key_exists( 'robots', $input ) ) {
			if ( ! is_array( $input['robots'] ) ) {
				return new \WP_Error( 'ys_mcp_rm_robots_invalid', 'robots 要是陣列（例 ["noindex","follow"]）；要回到模板請用 reset: ["robots"]。' );
			}
			$robots = YSRankMathTools::normalize_robots( $input['robots'] );
			if ( is_wp_error( $robots ) ) {
				return $robots;
			}
			if ( [] === $robots ) {
				return new \WP_Error( 'ys_mcp_rm_empty', 'robots 是空的；要回到分類法模板或全站設定請用 reset: ["robots"]。' );
			}
			if ( in_array( 'noindex', $robots, true ) ) {
				$warn[] = __( 'noindex：這個分類的彙整頁會從搜尋引擎消失，要恢復得等重新收錄。', 'ys-mcp' );
			}
			$changes['robots'] = $robots;
		}
		if ( array_key_exists( 'canonical_url', $input ) ) {
			if ( ! is_string( $input['canonical_url'] ) ) {
				return new \WP_Error( 'ys_mcp_rm_canonical_invalid', 'canonical_url 要是字串。' );
			}
			$canonical = YSRankMathTools::validate_canonical( $input['canonical_url'] );
			if ( is_wp_error( $canonical ) ) {
				return $canonical;
			}
			if ( '' === $canonical ) {
				return new \WP_Error( 'ys_mcp_rm_empty', 'canonical_url 是空的；要清掉請用 reset: ["canonical_url"]。' );
			}
			$link = get_term_link( $term );
			if ( is_string( $link ) && untrailingslashit( $canonical ) !== untrailingslashit( $link ) ) {
				$warn[] = sprintf( /* translators: %s: 網址 */ __( 'canonical 指向別頁：這個分類彙整頁的排名會轉給 %s。', 'ys-mcp' ), $canonical );
			}
			$changes['canonical_url'] = $canonical;
		}
		if ( array_key_exists( 'breadcrumb_title', $input ) ) {
			$value = self::plain( is_string( $input['breadcrumb_title'] ) ? $input['breadcrumb_title'] : '' );
			if ( '' === $value ) {
				return new \WP_Error( 'ys_mcp_rm_empty', 'breadcrumb_title 是空的；要回到項目名稱請用 reset: ["breadcrumb_title"]。' );
			}
			if ( mb_strlen( $value ) > 120 ) {
				return new \WP_Error( 'ys_mcp_rm_too_long', 'breadcrumb_title 超過 120 字。' );
			}
			$changes['breadcrumb_title'] = $value;
		}
		if ( array_key_exists( 'advanced_robots', $input ) ) {
			$adv = YSRankMathTools::normalize_advanced( $input['advanced_robots'] );
			if ( is_wp_error( $adv ) ) {
				return $adv;
			}
			if ( [] === $adv ) {
				return new \WP_Error( 'ys_mcp_rm_empty', 'advanced_robots 是空的；要回到分類法模板或全站設定請用 reset: ["advanced_robots"]。' );
			}
			$changes['advanced_robots'] = $adv;
		}
		if ( [] === $changes ) {
			return new \WP_Error( 'ys_mcp_rm_nothing', '沒有要改的欄位（title、description、focus_keywords、robots、advanced_robots、canonical_url、breadcrumb_title 或 reset）。' );
		}
		// 1.4.0 第五次審查 F1：文字欄位也不收會讀資料的短代碼（跟目前存的值比，舊的照收並警告）。
		$tid = (int) $term->term_id;
		$sc  = \YangSheep\MCP\Security\YSShortcodeGuard::check_fields( $changes, static fn( string $f ) => isset( self::META[ $f ] ) && metadata_exists( 'term', $tid, self::META[ $f ] ) ? get_term_meta( $tid, self::META[ $f ], true ) : null, 'rank_math' );
		if ( is_wp_error( $sc ) ) {
			return $sc;
		}
		$warn = array_merge( $warn, $sc );
		if ( [] !== ( $changes['advanced_robots'] ?? [] ) ) {
			// Rank Math 只在 index 而且沒有 nosnippet 時輸出進階 robots（frontend/paper/class-paper.php advanced_robots）。
			$robots = self::robots_info( $changes['robots'] ?? $meta['robots'], $term->taxonomy )['value'];
			if ( in_array( 'noindex', $robots, true ) || in_array( 'nosnippet', $robots, true ) ) {
				$warn[] = __( 'advanced_robots：這個項目的 robots 有 noindex 或 nosnippet，Rank Math 不會輸出 max-snippet 這類進階設定。', 'ys-mcp' );
			}
		}
		return [
			'term'    => $term,
			'meta'    => $meta,
			'changes' => $changes,
			'warn'    => $warn,
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 讀 term meta（不經快取）。
	 *
	 * @param int $term_id 項目 ID。
	 * @return array{title: string, description: string, focus_keywords: string, canonical_url: string, robots: string[], advanced_robots: array<string, mixed>}
	 */
	private static function read_meta( int $term_id ): array {
		wp_cache_delete( $term_id, 'term_meta' );
		$str    = static function ( string $key ) use ( $term_id ): string {
			$v = get_term_meta( $term_id, $key, true );
			return is_scalar( $v ) ? (string) $v : '';
		};
		$robots = get_term_meta( $term_id, 'rank_math_robots', true );
		$adv    = get_term_meta( $term_id, 'rank_math_advanced_robots', true );
		return [
			'title'           => $str( 'rank_math_title' ),
			'description'     => $str( 'rank_math_description' ),
			'focus_keywords'  => $str( 'rank_math_focus_keyword' ),
			'canonical_url'   => $str( 'rank_math_canonical_url' ),
			'robots'          => is_array( $robots ) ? array_values( array_map( 'strval', $robots ) ) : [],
			'advanced_robots' => is_array( $adv ) ? $adv : [],
			'breadcrumb_title' => $str( 'rank_math_breadcrumb_title' ),
		];
	}

	/**
	 * 還原。
	 *
	 * @param int                  $term_id 項目 ID。
	 * @param array<string, mixed> $before  原值。
	 * @param string[]             $fields  欄位。
	 */
	private static function restore( int $term_id, array $before, array $fields ): void {
		foreach ( $fields as $field ) {
			$value = $before[ $field ];
			if ( '' === $value || [] === $value ) {
				delete_term_meta( $term_id, self::META[ $field ] );
			} else {
				update_term_meta( $term_id, self::META[ $field ], is_string( $value ) ? wp_slash( $value ) : $value );
			}
		}
	}

	/**
	 * hash（讀到的全部欄位）。
	 *
	 * @param array<string, mixed> $meta meta。
	 */
	public static function hash( array $meta ): string {
		return md5( (string) wp_json_encode( $meta ) );
	}

	/**
	 * 分類法模板。
	 *
	 * @param string $taxonomy 分類法。
	 * @return array{title: string, description: string}
	 */
	private static function templates( string $taxonomy ): array {
		$titles = get_option( 'rank-math-options-titles' );
		$titles = is_array( $titles ) ? $titles : [];
		return [
			'title'       => is_string( $titles[ 'tax_' . $taxonomy . '_title' ] ?? null ) ? $titles[ 'tax_' . $taxonomy . '_title' ] : '',
			'description' => is_string( $titles[ 'tax_' . $taxonomy . '_description' ] ?? null ) ? $titles[ 'tax_' . $taxonomy . '_description' ] : '',
		];
	}

	/**
	 * robots 的值與來源（meta → 分類法模板 → 全站）。
	 *
	 * @param string[] $robots   meta 值。
	 * @param string   $taxonomy 分類法。
	 * @return array<string, mixed>
	 */
	private static function robots_info( array $robots, string $taxonomy ): array {
		if ( [] !== $robots ) {
			return [
				'value'  => $robots,
				'source' => 'meta',
			];
		}
		$titles = get_option( 'rank-math-options-titles' );
		$titles = is_array( $titles ) ? $titles : [];
		if ( 'on' === ( $titles[ 'tax_' . $taxonomy . '_custom_robots' ] ?? 'off' ) && is_array( $titles[ 'tax_' . $taxonomy . '_robots' ] ?? null ) ) {
			return [
				'value'  => array_values( $titles[ 'tax_' . $taxonomy . '_robots' ] ),
				'source' => 'template',
			];
		}
		return [
			'value'  => is_array( $titles['robots_global'] ?? null ) ? array_values( $titles['robots_global'] ) : [ 'index', 'follow' ],
			'source' => 'default',
		];
	}

	/**
	 * 展開後的標題與描述（Rank Math 變數引擎能用才給）。
	 *
	 * @param array<string, mixed>                       $meta meta。
	 * @param array{title: string, description: string} $tpl  模板。
	 * @param \WP_Term                                   $term 項目。
	 * @return array{title: string, description: string}|null
	 */
	private static function rendered( array $meta, array $tpl, \WP_Term $term ): ?array {
		// 沒先 setup 變數引擎時，REST／WP-CLI 情境下 %term%、%sitename% 都會展開成空字串（0.2.0-beta.4 修）。
		if ( ! YSRankMathTools::can_render() ) {
			return null;
		}
		$render = static function ( string $value ) use ( $term ): string {
			if ( '' === $value ) {
				return '';
			}
			try {
				return (string) \RankMath\Helper::replace_vars( $value, $term );
			} catch ( \Throwable $e ) {
				return $value;
			}
		};
		return [
			'title'       => $render( '' !== $meta['title'] ? (string) $meta['title'] : $tpl['title'] ),
			'description' => $render( '' !== $meta['description'] ? (string) $meta['description'] : $tpl['description'] ),
		];
	}

	/**
	 * 清 Rank Math sitemap 快取（sitemap 模組開著才清）。
	 *
	 * @param string $taxonomy 分類法。
	 */
	private static function invalidate_sitemap( string $taxonomy ): bool {
		if ( ! YSRankMathPack::module_active( 'sitemap' ) || ! method_exists( '\RankMath\Sitemap\Cache', 'invalidate_storage' ) ) {
			return false;
		}
		\RankMath\Sitemap\Cache::invalidate_storage( $taxonomy );
		return true;
	}

	/**
	 * 焦點關鍵字清單。
	 *
	 * @param string $raw 逗號分隔。
	 * @return string[]
	 */
	private static function keywords( string $raw ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ), 'strlen' ) );
	}

	/**
	 * 純文字（同 YSRankMathTools::plain：不用 sanitize_text_field，以免吃掉 %date% 這類變數）。
	 *
	 * @param string $value 值。
	 */
	private static function plain( string $value ): string {
		$value = wp_strip_all_tags( $value, true );
		$value = (string) preg_replace( '/\s+/u', ' ', $value );
		return trim( $value );
	}

	/**
	 * 預覽用的值。
	 *
	 * @param mixed $value 值。
	 */
	private static function show( $value ): string {
		if ( is_array( $value ) ) {
			if ( [] === $value ) {
				return __( '（模板／全站）', 'ys-mcp' );
			}
			$parts = [];
			foreach ( $value as $key => $item ) {
				// robots 是清單；advanced_robots 是 鍵: 值。
				$parts[] = is_int( $key ) ? (string) $item : $key . ': ' . (string) $item;
			}
			return implode( ', ', $parts );
		}
		$value = (string) $value;
		return '' === $value ? __( '（模板）', 'ys-mcp' ) : mb_substr( $value, 0, 200 );
	}
}
