<?php
/**
 * rankmath：文章 SEO（標題、描述、焦點關鍵字）、結構化資料、索引設定（robots、canonical）
 *
 * 欄位格式已照 Rank Math 1.0.282 原始碼核對：
 * - rank_math_title／rank_math_description：字串，Rank Math 自己用 wp_filter_nohtml_kses；
 * - rank_math_canonical_url：esc_url_raw；
 * - rank_math_robots：字串清單（例 ['noindex','nofollow']），空＝用全站設定；
 * - rank_math_advanced_robots：關聯陣列（max-snippet、max-video-preview、max-image-preview）；
 * - rank_math_schema_{Type}：陣列（@type、metadata{title,type,shortcode,isPrimary…}），同一篇可多筆，以 meta_id 區分；
 *   新增時另寫 rank_math_shortcode_schema_{shortcode}＝meta_id（同 Rank Math includes/rest/class-shared.php update_schemas）。
 * - 1.3.0：新增類型照 Rank Math 1.0.283 免費版的結構化資料模板（includes/modules/schema/assets/js/schema-template.js）；
 *   FAQ、HowTo 在免費版是區塊（rank-math/faq-block、rank-math/howto-block，JSON-LD 由區塊屬性產生），HowTo 不收成 meta。
 *   刪除一筆照 Rank Math 自己的刪法（class-shared.php maybe_delete_schema）：刪那一筆、刪 shortcut、rank_math_rich_snippet 設 off。
 * - 1.3.0：rank_math_seo_score（Rank Math 編輯畫面算的 SEO 分數）唯讀回傳，沒有就 null。
 * - 權限：schema 要 rank_math_onpage_snippet；robots／canonical 要 rank_math_onpage_advanced（比 Rank Math 自己的 REST 更嚴）。
 *
 * meta 是文章 meta（不是訂單），不涉及 HPOS。
 *
 * @package YangSheep\MCP\Tools\RankMath
 */

namespace YangSheep\MCP\Tools\RankMath;

use YangSheep\MCP\Tools\YSCachePurger;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSRankMathTools {

	/** 可寫的狀態（miniOrange class-rankmath-support.php:63）。 */
	private const WRITABLE_STATUSES = [ 'publish', 'draft', 'private', 'pending', 'future' ];

	/** 這個工具包讀寫的 SEO meta。 */
	private const SEO_META = [
		'title'           => 'rank_math_title',
		'description'     => 'rank_math_description',
		'focus_keywords'  => 'rank_math_focus_keyword',
		'canonical_url'   => 'rank_math_canonical_url',
		'robots'          => 'rank_math_robots',
		'advanced_robots' => 'rank_math_advanced_robots',
		'breadcrumb_title' => 'rank_math_breadcrumb_title',
		'pillar_content'  => 'rank_math_pillar_content',
	];

	/** 焦點關鍵字的上限：Rank Math 編輯畫面的預設，與這裡最多收幾個（同 Rank Math PRO 放寬後的數字）。 */
	public const DEFAULT_KEYWORDS = 5;
	public const MAX_KEYWORDS     = 100;

	/** post-seo-update 可以 reset 的欄位。 */
	public const SEO_RESETTABLE = [ 'title', 'description', 'focus_keywords', 'breadcrumb_title', 'pillar_content' ];

	/** 主要分類的 meta 前綴（後面接分類法名稱）。 */
	private const PRIMARY_PREFIX = 'rank_math_primary_';

	/** robots 可用值。 */
	private const ROBOTS = [ 'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'noimageindex', 'nosnippet' ];

	/** Event 模板可選的子類型（Rank Math schema-template.js 的 Event @type 選項）。 */
	private const EVENT_TYPES = [ 'Event', 'BusinessEvent', 'ChildrensEvent', 'ComedyEvent', 'DanceEvent', 'DeliveryEvent', 'EducationEvent', 'ExhibitionEvent', 'Festival', 'FoodEvent', 'LiteraryEvent', 'MusicEvent', 'PublicationEvent', 'SaleEvent', 'ScreeningEvent', 'SocialEvent', 'SportsEvent', 'TheaterEvent', 'VisualArtsEvent' ];

	/**
	 * 可新增的 schema 類型 => [metadata.title, Rank Math 模板標成必填的頂層欄位]。
	 * 1.3.0 照 Rank Math 1.0.283 免費版模板擴充（title 用模板的英文名稱：Job Posting、Music、Software、Video；子類型沿用模板名稱）。
	 * 舊的 6 個（Article、FAQPage、Product、LocalBusiness、Service、Event）title 照舊＝類型名稱；FAQPage、LocalBusiness 不是免費版模板，留著相容。
	 * WooCommerceProduct、EDDProduct 不收（Rank Math 從商品資料自動產生）；HowTo 不收（免費版是區塊）。
	 */
	private const SCHEMA_TEMPLATES = [
		'Article'             => [ 'Article', [ 'headline', 'keywords', 'datePublished', 'articleSection' ] ],
		'BlogPosting'         => [ 'Article', [ 'headline', 'keywords', 'datePublished', 'articleSection' ] ],
		'NewsArticle'         => [ 'Article', [ 'headline', 'keywords', 'datePublished', 'articleSection' ] ],
		'Book'                => [ 'Book', [ 'name', 'url' ] ],
		'Course'              => [ 'Course', [ 'name' ] ],
		'JobPosting'          => [ 'Job Posting', [ 'title' ] ],
		'MusicGroup'          => [ 'Music', [ 'name' ] ],
		'MusicAlbum'          => [ 'Music', [ 'name' ] ],
		'Person'              => [ 'Person', [ 'name' ] ],
		'Product'             => [ 'Product', [ 'name' ] ],
		'Recipe'              => [ 'Recipe', [ 'name', 'datePublished' ] ],
		'Restaurant'          => [ 'Restaurant', [ 'name' ] ],
		'Service'             => [ 'Service', [ 'name' ] ],
		'SoftwareApplication' => [ 'Software', [ 'name' ] ],
		'VideoObject'         => [ 'Video', [ 'name' ] ],
		'FAQPage'             => [ 'FAQPage', [ 'mainEntity' ] ],
		'LocalBusiness'       => [ 'LocalBusiness', [ 'name' ] ],
	];

	/** 可新增的 schema 類型（舊的 6 個＋Rank Math 免費版模板的全部類型與 Event 子類型）。 */
	public const NEW_SCHEMA_TYPES = [
		'Article', 'FAQPage', 'Product', 'LocalBusiness', 'Service', 'Event',
		'BlogPosting', 'NewsArticle', 'Book', 'Course', 'JobPosting', 'MusicGroup', 'MusicAlbum', 'Person', 'Recipe', 'Restaurant', 'SoftwareApplication', 'VideoObject',
		'BusinessEvent', 'ChildrensEvent', 'ComedyEvent', 'DanceEvent', 'DeliveryEvent', 'EducationEvent', 'ExhibitionEvent', 'Festival', 'FoodEvent', 'LiteraryEvent', 'MusicEvent', 'PublicationEvent', 'SaleEvent', 'ScreeningEvent', 'SocialEvent', 'SportsEvent', 'TheaterEvent', 'VisualArtsEvent',
	];

	/** Rank Math 免費版用區塊產生的結構化資料：區塊名稱 => 類型。 */
	public const SCHEMA_BLOCKS = [
		'rank-math/faq-block'   => 'FAQPage',
		'rank-math/howto-block' => 'HowTo',
	];

	/* ───────────── 權限 ───────────── */

	/**
	 * 讀：edit_post。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_read( $input = null ) {
		return YSPermission::object_cap( 'edit_post', YSPermission::int_arg( $input, 'post_id' ), '讀取這篇的 SEO 設定' );
	}

	/**
	 * 改標題、描述、關鍵字：edit_post＋rank_math_onpage_general。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_update_seo( $input = null ) {
		return self::post_and_cap( $input, 'rank_math_onpage_general', '修改這篇的 SEO 標題與描述' );
	}

	/**
	 * 改結構化資料：edit_post＋rank_math_onpage_snippet。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_update_schema( $input = null ) {
		return self::post_and_cap( $input, 'rank_math_onpage_snippet', '修改這篇的結構化資料' );
	}

	/**
	 * 改 robots、canonical：edit_post＋rank_math_onpage_advanced。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_update_indexing( $input = null ) {
		return self::post_and_cap( $input, 'rank_math_onpage_advanced', '修改這篇的索引設定（robots、canonical）' );
	}

	/* ───────────── 驗證（公開給自我測試） ───────────── */

	/**
	 * 焦點關鍵字最多幾個：照 Rank Math 編輯畫面用的 filter（免費版 5 個，Rank Math PRO 放寬到 100 個）。
	 */
	public static function max_keywords(): int {
		return max( 1, min( self::MAX_KEYWORDS, (int) apply_filters( 'rank_math/focus_keyword/maxtags', self::DEFAULT_KEYWORDS ) ) );
	}

	/**
	 * 焦點關鍵字太多時的說明。
	 *
	 * @param int $count 送來幾個。
	 */
	public static function keywords_text( int $count ): string {
		return sprintf( /* translators: 1: 上限 2: 送來幾個 */ __( '焦點關鍵字最多 %1$s 個（第一個是主關鍵字），送來 %2$s 個。', 'ys-mcp' ), self::max_keywords(), $count );
	}

	/**
	 * robots 清單正規化：只准已知值、不准互相矛盾；回排序後的清單。
	 *
	 * @param array<int, mixed> $robots 輸入。
	 * @return string[]|\WP_Error
	 */
	public static function normalize_robots( array $robots ) {
		$out = [];
		foreach ( $robots as $value ) {
			$value = strtolower( trim( is_scalar( $value ) ? (string) $value : '' ) );
			if ( ! in_array( $value, self::ROBOTS, true ) ) {
				return new \WP_Error( 'ys_mcp_rm_robots_invalid', sprintf( /* translators: 1: 可用的值 2: 收到的值 */ __( 'robots 只能用 %1$s：%2$s', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), self::ROBOTS ), mb_substr( $value, 0, 30 ) ) );
			}
			$out[ $value ] = true;
		}
		if ( isset( $out['index'], $out['noindex'] ) || isset( $out['follow'], $out['nofollow'] ) ) {
			return new \WP_Error( 'ys_mcp_rm_robots_conflict', __( 'robots 不能同時有 index 與 noindex（或 follow 與 nofollow）。', 'ys-mcp' ) );
		}
		$list = array_keys( $out );
		usort( $list, static fn( $a, $b ) => array_search( $a, self::ROBOTS, true ) <=> array_search( $b, self::ROBOTS, true ) );
		return $list;
	}

	/**
	 * canonical 網址：空字串＝清除；否則必須是本站的 http(s) 網址。
	 *
	 * @param string $url 網址。
	 * @return string|\WP_Error
	 */
	public static function validate_canonical( string $url ) {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $parts ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true ) || ! wp_http_validate_url( $url ) ) {
			return new \WP_Error( 'ys_mcp_rm_canonical_invalid', __( 'canonical 要是完整的 http(s) 網址。', 'ys-mcp' ) );
		}
		if ( strtolower( (string) ( $parts['host'] ?? '' ) ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
			return new \WP_Error( 'ys_mcp_rm_canonical_offsite', sprintf( /* translators: %s: 本站主機 */ __( 'canonical 只能指向本站（%s）；指向別站會把排名轉給別人。', 'ys-mcp' ), (string) ( $home['host'] ?? '' ) ) );
		}
		// 1.4.0 第六次審查 B1：清理後的網址也過 check_url（wp_http_validate_url 已經不收帳號密碼段、主機只能是本站，這裡是同一套檢查）。
		$clean = esc_url_raw( $url );
		$sc    = \YangSheep\MCP\Security\YSShortcodeGuard::check_url( $clean, '', 'canonical_url' );
		return is_wp_error( $sc ) ? $sc : $clean;
	}

	/* ───────────── 工具 ───────────── */

	/**
	 * rankmath-post-seo-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function seo_get( $input = null ) {
		$post = self::resolve_post( $input, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$meta     = self::read_meta( $post->ID );
		$tpl      = self::templates( $post );
		$can      = self::can_render();
		$out      = [
			'post'           => [
				'id'     => $post->ID,
				'type'   => $post->post_type,
				'status' => $post->post_status,
				'title'  => get_the_title( $post ),
				'link'   => (string) get_permalink( $post ),
			],
			'title'          => [
				'value'  => $meta['title'],
				'source' => '' !== $meta['title'] ? 'meta' : 'template',
			],
			'description'    => [
				'value'  => $meta['description'],
				'source' => '' !== $meta['description'] ? 'meta' : 'template',
			],
			'focus_keywords' => self::keywords( $meta['focus_keywords'] ),
			'canonical_url'  => [
				'value'  => $meta['canonical_url'],
				'source' => '' !== $meta['canonical_url'] ? 'meta' : 'default',
			],
			'robots'         => self::robots_info( $meta['robots'], $post ),
			'advanced_robots' => [
				'value'  => $meta['advanced_robots'],
				'source' => [] !== $meta['advanced_robots'] ? 'meta' : 'default',
			],
			'template'       => $tpl,
			'frozen'         => [
				'title'       => self::is_frozen( $meta['title'], $tpl['title'], $post ),
				'description' => self::is_frozen( $meta['description'], $tpl['description'], $post ),
			],
			'breadcrumb_title' => '' !== $meta['breadcrumb_title'] ? [
				'value'  => $meta['breadcrumb_title'],
				'source' => 'meta',
			] : [
				'value'  => '',
				'source' => 'default',
				'note'   => '沒設：麵包屑用文章標題。',
			],
			'pillar_content' => 'on' === $meta['pillar_content'],
			'primary_terms'  => self::primary_info( $post, $meta['primary_terms'] ),
			'is_front_page'  => self::is_front_page( $post->ID ),
			// 1.3.0：Rank Math 編輯畫面算的 SEO 分數（唯讀、不算進 hash）；沒算過＝null。
			'seo_score'      => self::seo_score( $post->ID ),
			'hash'           => self::seo_hash( $meta ),
		];
		if ( $can ) {
			$out['rendered'] = [
				'title'       => self::render( '' !== $meta['title'] ? $meta['title'] : $tpl['title'], $post ),
				'description' => self::render( '' !== $meta['description'] ? $meta['description'] : $tpl['description'], $post ),
			];
		}
		return $out;
	}

	/**
	 * rankmath-post-schema-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function schema_get( $input = null ) {
		$post = self::resolve_post( $input, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$raw   = is_array( $input ) && ! empty( $input['raw'] );
		$rows  = self::schema_rows( $post->ID );
		$items = [];
		foreach ( $rows as $mid => $row ) {
			$value = $row['value'];
			$item  = [
				'meta_id'    => $mid,
				'meta_key'   => $row['key'],
				'type'       => is_array( $value['@type'] ?? null ) ? implode( ',', $value['@type'] ) : (string) ( $value['@type'] ?? '' ),
				'is_primary' => ! empty( $value['metadata']['isPrimary'] ),
				'title'      => (string) ( $value['metadata']['title'] ?? '' ),
				'fields'     => self::summarize( $value ),
			];
			if ( $raw ) {
				$item['raw'] = $value;
			}
			$items[] = $item;
		}
		$note = '';
		if ( [] === $items ) {
			$note = 'off' === get_post_meta( $post->ID, 'rank_math_rich_snippet', true )
				? '這篇沒有自訂結構化資料，而且 rank_math_rich_snippet=off（在 Rank Math 後台或用 post-schema-delete 刪光過）：前台不會輸出預設類型；新增一筆就會輸出。'
				: '這篇沒有自訂結構化資料；前台用的是 Rank Math 全站設定的預設類型。';
		}
		return [
			'post_id' => $post->ID,
			'count'   => count( $items ),
			'items'   => $items,
			// 1.3.0：內容裡 Rank Math 的 FAQ／HowTo 區塊（唯讀；不算進 hash，改區塊用 blocks-get／block-update）。
			'blocks'  => self::schema_blocks( $post ),
			'hash'    => self::schema_hash( $rows ),
			'note'    => $note,
		];
	}

	/**
	 * rankmath-post-schema-delete：刪一篇的一筆結構化資料（破壞性、永遠要核准）。
	 * 照 Rank Math 後台的刪法：刪那一筆 → 刪 shortcut → rank_math_rich_snippet 設 off（不再回到全站預設類型）。
	 * 先刪那一筆：刪不掉（被其他外掛擋下）就什麼都沒動，直接回錯誤。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function schema_delete( $input = null ) {
		$plan = self::plan_schema_delete( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$post      = $plan['post'];
		$mid       = $plan['meta_id'];
		$row       = $plan['row'];
		$shortcode = (string) ( $row['value']['metadata']['shortcode'] ?? '' );
		$deleted   = delete_metadata_by_mid( 'post', $mid );
		if ( ! $deleted || false !== get_metadata_by_mid( 'post', $mid ) ) {
			return new \WP_Error( 'ys_mcp_rm_delete_failed', '刪除 meta_id ' . $mid . ' 失敗（可能被其他外掛擋下）；這篇的結構化資料沒有變動。' );
		}
		if ( '' !== $shortcode ) {
			delete_post_meta( $post->ID, 'rank_math_shortcode_schema_' . $shortcode );
		}
		update_post_meta( $post->ID, 'rank_math_rich_snippet', 'off' );
		wp_cache_delete( $post->ID, 'post_meta' );
		YSCachePurger::on_post( $post->ID );
		$rows = self::schema_rows( $post->ID );
		return [
			'message'   => '已刪除 #' . $post->ID . ' 的結構化資料（' . $plan['summary']['type'] . '，meta_id ' . $mid . '）。',
			'deleted'   => $plan['summary'],
			'remaining' => count( $rows ),
			'hash'      => self::schema_hash( $rows ),
			'warnings'  => $plan['warn'],
		];
	}

	/**
	 * post-schema-delete 的核准前驗證（與執行共用 plan_schema_delete）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_schema_delete( $input = null ) {
		$plan = self::plan_schema_delete( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * post-schema-delete 的核准單預覽：要刪的那一筆（刪除前讀回）與刪除後剩幾筆。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function preview_schema_delete( $input = null ): array {
		$plan = self::plan_schema_delete( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return [
				'summary'  => __( '刪除結構化資料（輸入有誤，執行時會被拒絕）', 'ys-mcp' ),
				'rows'     => [],
				'warnings' => [ $plan->get_error_message() ],
			];
		}
		$post = $plan['post'];
		$sum  = $plan['summary'];
		$keys = array_keys( self::summarize( $plan['row']['value'] ) );
		return [
			'summary'  => sprintf( /* translators: 1: 文章 ID 2: 結構化資料類型 3: meta_id */ __( '刪除 #%1$s 的結構化資料 %2$s（meta_id %3$s）', 'ys-mcp' ), $post->ID, $sum['type'], $plan['meta_id'] ),
			'rows'     => [
				[ 'label' => __( '文章', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 文章 ID 2: 標題 */ __( '%1$s（%2$s）', 'ys-mcp' ), '#' . $post->ID, get_the_title( $post ) ) ],
				[ 'label' => __( '要刪的', 'ys-mcp' ), 'value' => sprintf( $sum['is_primary'] ? /* translators: 1: 類型 2: 標題 3: meta_id */ __( '%1$s「%2$s」，meta_id %3$s，主要', 'ys-mcp' ) : /* translators: 1: 類型 2: 標題 3: meta_id */ __( '%1$s「%2$s」，meta_id %3$s', 'ys-mcp' ), $sum['type'], $sum['title'], $plan['meta_id'] ), 'tone' => 'danger' ],
				[ 'label' => __( '欄位', 'ys-mcp' ), 'value' => [] !== $keys ? implode( __( '、', 'ys-mcp' ), array_slice( $keys, 0, 20 ) ) : __( '（沒有欄位）', 'ys-mcp' ) ],
				[ 'label' => __( '刪除後', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 幾筆 */ __( '剩 %s 筆；rank_math_rich_snippet 設為 off（同 Rank Math 後台刪除）', 'ys-mcp' ), count( $plan['rows'] ) - 1 ) ],
			],
			'warnings' => $plan['warn'],
		];
	}

	/**
	 * post-schema-delete 的檢查（驗證、預覽、執行共用；只讀）：文章可寫、樂觀鎖、meta_id 是這篇的結構化資料。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array{post: \WP_Post, rows: array<int, array<string, mixed>>, meta_id: int, row: array<string, mixed>, summary: array<string, mixed>, warn: string[]}|\WP_Error
	 */
	private static function plan_schema_delete( array $input ) {
		$post = self::resolve_post( $input, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$rows = self::schema_rows( $post->ID );
		if ( (string) ( $input['expected_hash'] ?? '' ) !== self::schema_hash( $rows ) ) {
			return self::changed( 'rankmath-post-schema-get' );
		}
		$mid = YSPermission::int_arg( $input, 'meta_id' );
		if ( $mid <= 0 || ! isset( $rows[ $mid ] ) ) {
			return new \WP_Error( 'ys_mcp_rm_schema_not_found', '這篇沒有 meta_id ' . $mid . ' 的結構化資料；先用 rankmath-post-schema-get 確認（只能刪這篇自己的）。' );
		}
		$value   = $rows[ $mid ]['value'];
		$primary = ! empty( $value['metadata']['isPrimary'] );
		$summary = [
			'meta_id'    => $mid,
			'meta_key'   => $rows[ $mid ]['key'],
			'type'       => is_array( $value['@type'] ?? null ) ? implode( ',', $value['@type'] ) : (string) ( $value['@type'] ?? '' ),
			'title'      => (string) ( $value['metadata']['title'] ?? '' ),
			'is_primary' => $primary,
		];
		$warn = [];
		$left = count( $rows ) - 1;
		if ( 0 === $left ) {
			$warn[] = __( 'no_schema：這是這篇最後一筆結構化資料；刪掉後這篇不會輸出結構化資料，也不會回到 Rank Math 全站預設類型（同 Rank Math 後台刪除的行為）。', 'ys-mcp' );
		} elseif ( $primary ) {
			$warn[] = __( 'isPrimary：刪掉的是主要結構化資料，剩下的都不是主要；需要的話用 rankmath-post-schema-update 把其中一筆的 metadata.isPrimary 改成 true。', 'ys-mcp' );
		}
		return [
			'post'    => $post,
			'rows'    => $rows,
			'meta_id' => $mid,
			'row'     => $rows[ $mid ],
			'summary' => $summary,
			'warn'    => $warn,
		];
	}

	/**
	 * rankmath-post-seo-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function seo_update( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$post  = self::resolve_post( $input, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$meta = self::read_meta( $post->ID );
		if ( (string) ( $input['expected_hash'] ?? '' ) !== self::seo_hash( $meta ) ) {
			return self::changed();
		}
		$reset = array_values( array_intersect( (array) ( $input['reset'] ?? [] ), self::SEO_RESETTABLE ) );
		$tpl   = self::templates( $post );
		$set   = [];
		$warn  = [];
		foreach ( [ 'title' => 120, 'description' => 320 ] as $field => $max ) {
			if ( ! array_key_exists( $field, $input ) || in_array( $field, $reset, true ) ) {
				continue;
			}
			$value = self::plain( (string) $input[ $field ] );
			if ( '' === $value ) {
				return new \WP_Error( 'ys_mcp_rm_empty', $field . ' 是空的；要回到全站模板請用 reset: ["' . $field . '"]。' );
			}
			if ( mb_strlen( $value ) > $max ) {
				return new \WP_Error( 'ys_mcp_rm_too_long', $field . ' 超過 ' . $max . ' 字。' );
			}
			if ( self::is_frozen( $value, $tpl[ $field ], $post ) ) {
				$warn[] = 'frozen_template：' . $field . ' 送來的值等於全站模板展開後的文字；寫成固定文字後，之後改網站名稱或模板這篇不會跟著變。想跟著模板請改用 reset。';
			}
			$soft = 'title' === $field ? 60 : 160;
			if ( mb_strlen( $value ) > $soft ) {
				$warn[] = 'too_long：' . $field . ' 有 ' . mb_strlen( $value ) . ' 字，超過建議的 ' . $soft . ' 字（中文約一半），搜尋結果可能被截斷。';
			}
			$set[ $field ] = $value;
		}
		if ( array_key_exists( 'focus_keywords', $input ) && ! in_array( 'focus_keywords', $reset, true ) ) {
			$list = [];
			foreach ( (array) $input['focus_keywords'] as $kw ) {
				$kw = self::plain( str_replace( ',', ' ', is_scalar( $kw ) ? (string) $kw : '' ) );
				if ( '' !== $kw && ! in_array( $kw, $list, true ) ) {
					$list[] = mb_substr( $kw, 0, 100 );
				}
			}
			if ( count( $list ) > self::max_keywords() ) {
				return new \WP_Error( 'ys_mcp_rm_too_many_keywords', self::keywords_text( count( $list ) ) );
			}
			if ( [] === $list ) {
				return new \WP_Error( 'ys_mcp_rm_empty', 'focus_keywords 是空的；要清掉請用 reset: ["focus_keywords"]。' );
			}
			$set['focus_keywords'] = implode( ',', $list );
		}
		if ( array_key_exists( 'breadcrumb_title', $input ) && ! in_array( 'breadcrumb_title', $reset, true ) ) {
			$value = self::plain( is_scalar( $input['breadcrumb_title'] ) ? (string) $input['breadcrumb_title'] : '' );
			if ( '' === $value ) {
				return new \WP_Error( 'ys_mcp_rm_empty', 'breadcrumb_title 是空的；要回到文章標題請用 reset: ["breadcrumb_title"]。' );
			}
			if ( mb_strlen( $value ) > 120 ) {
				return new \WP_Error( 'ys_mcp_rm_too_long', 'breadcrumb_title 超過 120 字。' );
			}
			$set['breadcrumb_title'] = $value;
		}
		if ( array_key_exists( 'pillar_content', $input ) && ! in_array( 'pillar_content', $reset, true ) ) {
			if ( $input['pillar_content'] ) {
				$set['pillar_content'] = 'on';
			} else {
				$reset[] = 'pillar_content';
			}
		}
		$primary = null;
		if ( array_key_exists( 'primary_terms', $input ) ) {
			$primary = self::plan_primary( $post, $input['primary_terms'], $meta['primary_terms'] );
			if ( is_wp_error( $primary ) ) {
				return $primary;
			}
		}
		if ( [] === $set && [] === $reset && null === $primary ) {
			return new \WP_Error( 'ys_mcp_rm_nothing', '沒有要改的欄位（title、description、focus_keywords、breadcrumb_title、pillar_content、primary_terms 或 reset）。' );
		}
		// 1.4.0 第五次審查 F1：標題、描述、關鍵字、麵包屑標題也不收會讀資料的短代碼（跟目前存的值比）。
		$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_fields( $set, static fn( string $f ) => metadata_exists( 'post', $post->ID, self::SEO_META[ $f ] ) ? get_post_meta( $post->ID, self::SEO_META[ $f ], true ) : null, 'rank_math' );
		if ( is_wp_error( $sc ) ) {
			return $sc;
		}
		$warn = array_merge( $warn, $sc );

		foreach ( $reset as $field ) {
			delete_post_meta( $post->ID, self::SEO_META[ $field ] );
		}
		foreach ( $set as $field => $value ) {
			update_post_meta( $post->ID, self::SEO_META[ $field ], wp_slash( $value ) );
		}
		$link_before = null !== $primary ? (string) get_permalink( $post ) : '';
		if ( null !== $primary ) {
			foreach ( $primary as $tax => $tid ) {
				if ( $tid > 0 ) {
					update_post_meta( $post->ID, self::PRIMARY_PREFIX . $tax, (string) $tid );
				} else {
					delete_post_meta( $post->ID, self::PRIMARY_PREFIX . $tax );
				}
			}
			$set['primary_terms'] = array_replace( $meta['primary_terms'], $primary );
		}
		$after = self::read_meta( $post->ID );
		foreach ( $set as $field => $value ) {
			if ( $after[ $field ] !== $value ) {
				self::restore( $post->ID, $meta, array_merge( array_keys( $set ), $reset ) );
				return new \WP_Error( 'ys_mcp_rm_readback_failed', $field . ' 寫入後讀回不一致（可能被其他外掛改寫），已還原。' );
			}
		}
		YSCachePurger::on_post( $post->ID );
		if ( null !== $primary ) {
			clean_post_cache( $post->ID );
			self::forget_rank_math_cache( $post->ID );
			$link_after = (string) get_permalink( $post->ID );
			if ( '' !== $link_before && $link_after !== $link_before ) {
				$warn[] = 'permalink_changed：主要分類換了，這篇的網址從 ' . rawurldecode( $link_before ) . ' 變成 ' . rawurldecode( $link_after ) . '；舊網址的連結與收錄要靠轉址處理。';
			}
		}
		$tpl_after = self::templates( $post );
		$out       = [
			'message' => '已更新 #' . $post->ID . ' 的 SEO 設定' . ( [] !== $reset ? '（' . implode( '、', $reset ) . ' 已清除，回到模板或預設）' : '' ) . '。',
			'hash'    => self::seo_hash( $after ),
			'warnings' => $warn,
		];
		if ( self::can_render() ) {
			$out['rendered'] = [
				'title'       => self::render( '' !== $after['title'] ? $after['title'] : $tpl_after['title'], $post ),
				'description' => self::render( '' !== $after['description'] ? $after['description'] : $tpl_after['description'], $post ),
			];
		}
		return $out;
	}

	/**
	 * rankmath-post-schema-update：改既有一筆，或新增內建類型。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function schema_update( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$post  = self::resolve_post( $input, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$rows = self::schema_rows( $post->ID );
		if ( (string) ( $input['expected_hash'] ?? '' ) !== self::schema_hash( $rows ) ) {
			return self::changed( 'rankmath-post-schema-get' );
		}
		$data = $input['data'] ?? null;
		if ( ! is_array( $data ) || ( [] !== $data && self::is_list( $data ) ) ) {
			return new \WP_Error( 'ys_mcp_rm_schema_data', 'data 要是物件（欄位名 => 值）。' );
		}
		$json = wp_json_encode( $data );
		if ( false === $json || strlen( $json ) > 65536 ) {
			return new \WP_Error( 'ys_mcp_rm_schema_data', 'data 太大（上限 64 KB）或無法轉成 JSON。' );
		}
		if ( preg_match( '/<\s*script|javascript\s*:/i', $json ) || self::depth( $data ) > 8 ) {
			return new \WP_Error( 'ys_mcp_rm_schema_data', 'data 不能含 ‹script›、javascript: 網址，巢狀不超過 8 層。' );
		}
		// 0.3.0-beta.9：結構化資料會輸出在頁面的 ld+json 裡；字串值再照 HTML 規格掃一次（YSHtmlGuard：實體編碼的網址、‹/script› 之後接的標籤…）。
		// 0.3.0-beta.12：每個欄位的值（第 1 層）不管鍵名都看危險網址（url_depth 1）。上面的正則已經整份擋 javascript:，
		// 這裡多擋的是實體編碼、vbscript:、data:text/html；name、headline 這類文字欄位不會因此多擋（「JavaScript: 入門書」本來就被正則擋）。
		$unsafe = \YangSheep\MCP\Security\YSHtmlGuard::check_value( $data, null, 'data', false, 1 );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		$mid   = isset( $input['meta_id'] ) ? (int) $input['meta_id'] : 0;
		$is_new = 0 === $mid;
		$warn  = [];

		if ( $is_new ) {
			$type = (string) ( $input['type'] ?? '' );
			if ( in_array( $type, self::SCHEMA_BLOCKS, true ) && ! in_array( $type, self::NEW_SCHEMA_TYPES, true ) ) {
				return new \WP_Error( 'ys_mcp_rm_schema_block_type', $type . ' 在 Rank Math 免費版是區塊（rank-math/howto-block），不是結構化資料條目：請用 block-insert 把 HowTo 區塊插進內容（區塊屬性 steps 會產生 JSON-LD，寫法見 rankmath 指引）。' );
			}
			$template = self::schema_template( $type );
			if ( null === $template ) {
				return new \WP_Error( 'ys_mcp_rm_schema_type', '新增只支援 ' . implode( '、', self::NEW_SCHEMA_TYPES ) . '；要改既有的請給 meta_id。' );
			}
			unset( $data['@type'], $data['metadata'], $data['@context'] );
			$missing = array_values( array_filter( $template[1], static fn( string $key ): bool => ! isset( $data[ $key ] ) || '' === $data[ $key ] || [] === $data[ $key ] ) );
			if ( [] !== $missing ) {
				$warn[] = 'missing_fields：Rank Math 的 ' . $template[0] . ' 模板把 ' . implode( '、', $missing ) . ' 標成必填，這次沒給；搜尋引擎可能不認這筆結構化資料（可用 Rank Math 變數，例 %seo_title%、%date(Y-m-d)%）。';
			}
			$primary = [] === array_filter( $rows, static fn( $r ) => ! empty( $r['value']['metadata']['isPrimary'] ) );
			$schema  = [
				'@type'    => $type,
				'metadata' => [
					'title'       => $template[0],
					'type'        => 'template',
					'shortcode'   => uniqid( 's-' ),
					'isPrimary'   => $primary,
					'name'        => '%seo_title%',
					'description' => '%seo_description%',
				],
			] + $data;
			if ( ! $primary ) {
				$warn[] = '這篇已經有主要結構化資料，新增的這筆設為非主要（isPrimary=false）。';
			}
		} else {
			if ( ! isset( $rows[ $mid ] ) ) {
				return new \WP_Error( 'ys_mcp_rm_schema_not_found', '這篇沒有 meta_id ' . $mid . ' 的結構化資料；先用 rankmath-post-schema-get 確認。' );
			}
			$schema = $rows[ $mid ]['value'];
			$type   = is_array( $schema['@type'] ?? null ) ? (string) $schema['@type'][0] : (string) ( $schema['@type'] ?? '' );
			if ( isset( $data['@type'] ) && $data['@type'] !== $schema['@type'] ) {
				return new \WP_Error( 'ys_mcp_rm_schema_type', '不能改既有條目的 @type；要換類型請新增一筆。' );
			}
			$meta_in = isset( $data['metadata'] ) && is_array( $data['metadata'] ) ? $data['metadata'] : [];
			unset( $data['@type'], $data['metadata'], $data['@context'] );
			foreach ( $data as $key => $value ) {
				$schema[ $key ] = $value;
			}
			if ( array_key_exists( 'title', $meta_in ) ) {
				$schema['metadata']['title'] = self::plain( (string) $meta_in['title'] );
			}
			if ( array_key_exists( 'isPrimary', $meta_in ) ) {
				$want = (bool) $meta_in['isPrimary'];
				if ( $want ) {
					foreach ( $rows as $other_id => $other ) {
						if ( $other_id !== $mid && ! empty( $other['value']['metadata']['isPrimary'] ) ) {
							return new \WP_Error( 'ys_mcp_rm_primary_conflict', '同一篇只能有一個主要結構化資料：meta_id ' . $other_id . ' 已是主要，請先把它的 metadata.isPrimary 改成 false。' );
						}
					}
				}
				$schema['metadata']['isPrimary'] = $want;
			}
		}
		if ( 'FAQPage' === $type && isset( $schema['mainEntity'] ) && ! self::is_list( (array) $schema['mainEntity'] ) ) {
			return new \WP_Error( 'ys_mcp_rm_schema_data', 'FAQPage 的 mainEntity 要是陣列（每筆 {@type: Question, name, acceptedAnswer: {@type: Answer, text}}）。' );
		}

		// 照 Rank Math 自己存檔的順序清洗（includes/rest/class-shared.php update_schemas）。
		if ( class_exists( '\RankMath\Rest\Sanitize' ) ) {
			$schema = \RankMath\Rest\Sanitize::get()->sanitize( 'rank_math_schema', $schema );
		}
		$schema['@type'] = preg_replace( '/[^a-zA-Z0-9]/', '', is_array( $schema['@type'] ) ? (string) $schema['@type'][0] : (string) $schema['@type'] );
		$schema          = wp_kses_post_deep( $schema );
		$meta_key        = 'rank_math_schema_' . $schema['@type'];

		if ( $is_new ) {
			$new_id = add_post_meta( $post->ID, $meta_key, wp_slash( $schema ) );
			if ( ! $new_id ) {
				return new \WP_Error( 'ys_mcp_rm_write_failed', '新增結構化資料失敗。' );
			}
			$mid = (int) $new_id;
			if ( isset( $schema['metadata']['shortcode'] ) ) {
				add_post_meta( $post->ID, 'rank_math_shortcode_schema_' . $schema['metadata']['shortcode'], $mid );
			}
		} else {
			update_metadata_by_mid( 'post', $mid, $schema, $meta_key );
		}
		$stored = get_metadata_by_mid( 'post', $mid );
		if ( ! $stored || maybe_unserialize( $stored->meta_value ) != $schema ) { // phpcs:ignore Universal.Operators.StrictComparisonOperators -- 反序列化後型別可能不同（"1"／1），比對內容。
			if ( $is_new ) {
				delete_metadata_by_mid( 'post', $mid );
				if ( isset( $schema['metadata']['shortcode'] ) ) {
					delete_post_meta( $post->ID, 'rank_math_shortcode_schema_' . $schema['metadata']['shortcode'] );
				}
			} else {
				update_metadata_by_mid( 'post', $mid, $rows[ $mid ]['value'], $rows[ $mid ]['key'] );
			}
			return new \WP_Error( 'ys_mcp_rm_readback_failed', '結構化資料寫入後讀回不一致，已還原。' );
		}
		wp_cache_delete( $post->ID, 'post_meta' );
		YSCachePurger::on_post( $post->ID );
		return [
			'message'  => ( $is_new ? '已新增' : '已更新' ) . ' #' . $post->ID . ' 的結構化資料（' . $schema['@type'] . '，meta_id ' . $mid . '）。',
			'meta_id'  => $mid,
			'hash'     => self::schema_hash( self::schema_rows( $post->ID ) ),
			'warnings' => $warn,
		];
	}

	/**
	 * rankmath-post-indexing-update：robots、advanced_robots、canonical。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function indexing_update( $input = null ) {
		$plan = self::plan_indexing( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$post    = $plan['post'];
		$meta    = $plan['meta'];
		$changes = $plan['changes'];
		$warn    = $plan['warn'];
		foreach ( $changes as $field => $value ) {
			$key = self::SEO_META[ $field ];
			if ( [] === $value || '' === $value ) {
				delete_post_meta( $post->ID, $key );
			} else {
				update_post_meta( $post->ID, $key, is_string( $value ) ? wp_slash( $value ) : $value );
			}
		}
		$after = self::read_meta( $post->ID );
		foreach ( $changes as $field => $value ) {
			if ( $after[ $field ] !== $value ) {
				self::restore( $post->ID, $meta, array_keys( $changes ) );
				return new \WP_Error( 'ys_mcp_rm_readback_failed', $field . ' 寫入後讀回不一致（可能被其他外掛改寫），已還原。' );
			}
		}
		YSCachePurger::on_post( $post->ID );
		$sitemap = self::invalidate_sitemap( $post->post_type );
		return [
			'message'          => '已更新 #' . $post->ID . ' 的索引設定。',
			'before'           => [
				'robots'          => $meta['robots'],
				'canonical_url'   => $meta['canonical_url'],
				'advanced_robots' => $meta['advanced_robots'],
			],
			'after'            => [
				'robots'          => $after['robots'],
				'canonical_url'   => $after['canonical_url'],
				'advanced_robots' => $after['advanced_robots'],
			],
			'sitemap_cleared'  => $sitemap,
			'hash'             => self::seo_hash( $after ),
			'warnings'         => $warn,
		];
	}

	/**
	 * post-indexing-update 的核准前驗證：文章、樂觀鎖、robots／canonical／進階 robots 格式、首頁不准 noindex（執行時會再檢查一次）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_indexing( $input = null ) {
		$plan = self::plan_indexing( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * post-indexing-update 的檢查與要寫的欄位（驗證與執行共用；只讀）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array{post: \WP_Post, meta: array<string, mixed>, changes: array<string, mixed>, warn: string[]}|\WP_Error
	 */
	private static function plan_indexing( array $input ) {
		$post  = self::resolve_post( $input, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$meta = self::read_meta( $post->ID );
		if ( (string) ( $input['expected_hash'] ?? '' ) !== self::seo_hash( $meta ) ) {
			return self::changed();
		}
		$changes = [];
		$warn    = [];
		if ( array_key_exists( 'robots', $input ) ) {
			$robots = self::normalize_robots( (array) $input['robots'] );
			if ( is_wp_error( $robots ) ) {
				return $robots;
			}
			if ( in_array( 'noindex', $robots, true ) && self::is_front_page( $post->ID ) ) {
				return new \WP_Error( 'ys_mcp_rm_front_noindex', '首頁不能設 noindex（整站會從搜尋結果消失的風險太高），請到 Rank Math 後台手動處理。' );
			}
			if ( in_array( 'noindex', $robots, true ) ) {
				$warn[] = 'noindex：這頁會從搜尋引擎消失，要恢復得等重新收錄。';
			}
			$changes['robots'] = $robots;
		}
		if ( array_key_exists( 'canonical_url', $input ) ) {
			$canonical = self::validate_canonical( (string) $input['canonical_url'] );
			if ( is_wp_error( $canonical ) ) {
				return $canonical;
			}
			if ( '' !== $canonical && untrailingslashit( $canonical ) !== untrailingslashit( (string) get_permalink( $post ) ) ) {
				$warn[] = 'canonical 指向別頁：這頁的排名會轉給 ' . $canonical . '。';
			}
			$changes['canonical_url'] = $canonical;
		}
		if ( array_key_exists( 'advanced_robots', $input ) ) {
			$adv = self::normalize_advanced( $input['advanced_robots'] );
			if ( is_wp_error( $adv ) ) {
				return $adv;
			}
			$changes['advanced_robots'] = $adv;
		}
		if ( [] === $changes ) {
			return new \WP_Error( 'ys_mcp_rm_nothing', '沒有要改的欄位（robots、canonical_url、advanced_robots）。' );
		}
		return [
			'post'    => $post,
			'meta'    => $meta,
			'changes' => $changes,
			'warn'    => $warn,
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * edit_post＋一個 Rank Math 能力。
	 *
	 * @param mixed  $input 輸入。
	 * @param string $cap   能力。
	 * @param string $what  說明。
	 * @return true|\WP_Error
	 */
	private static function post_and_cap( $input, string $cap, string $what ) {
		$ok = YSPermission::object_cap( 'edit_post', YSPermission::int_arg( $input, 'post_id' ), $what );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		return YSPermission::cap( $cap, $what );
	}

	/**
	 * 文章：存在、公開可見的類型；寫入時狀態要在可寫清單。
	 *
	 * @param mixed $input 輸入。
	 * @param bool  $write 寫入。
	 * @return \WP_Post|\WP_Error
	 */
	public static function resolve_post( $input, bool $write ) {
		$id   = YSPermission::int_arg( $input, 'post_id' );
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || in_array( $post->post_type, [ 'revision', 'attachment', 'nav_menu_item' ], true ) || \YangSheep\MCP\Tools\Core\YSPostTools::is_restricted_type( $post->post_type ) ) {
			return new \WP_Error( 'ys_mcp_rm_not_a_post', 'not_a_post：找不到 #' . $id . '（Rank Math 工具只處理 WordPress 文章、頁面與公開的自訂類型）。' );
		}
		if ( ! is_post_type_viewable( $post->post_type ) ) {
			return new \WP_Error( 'ys_mcp_rm_not_public', '這個類型（' . $post->post_type . '）前台不公開，沒有 SEO 設定可改。' );
		}
		if ( $write && ! in_array( $post->post_status, self::WRITABLE_STATUSES, true ) ) {
			return new \WP_Error( 'ys_mcp_rm_not_writable_status', 'not_writable_status：狀態是 ' . $post->post_status . ' 的內容不能改 SEO 設定（只限 publish、draft、private、pending、future）。' );
		}
		return $post;
	}

	/**
	 * 讀 SEO meta（不經快取）。
	 *
	 * @param int $post_id 文章 ID。
	 * @return array{title: string, description: string, focus_keywords: string, canonical_url: string, robots: string[], advanced_robots: array<string, mixed>}
	 */
	private static function read_meta( int $post_id ): array {
		wp_cache_delete( $post_id, 'post_meta' );
		$str = static function ( string $key ) use ( $post_id ): string {
			$v = get_post_meta( $post_id, $key, true );
			return is_scalar( $v ) ? (string) $v : '';
		};
		$robots  = get_post_meta( $post_id, 'rank_math_robots', true );
		$adv     = get_post_meta( $post_id, 'rank_math_advanced_robots', true );
		$primary = [];
		foreach ( self::primary_taxonomies( (string) get_post_type( $post_id ) ) as $tax ) {
			$primary[ $tax ] = (int) $str( self::PRIMARY_PREFIX . $tax );
		}
		return [
			'title'            => $str( 'rank_math_title' ),
			'description'      => $str( 'rank_math_description' ),
			'focus_keywords'   => $str( 'rank_math_focus_keyword' ),
			'canonical_url'    => $str( 'rank_math_canonical_url' ),
			'robots'           => is_array( $robots ) ? array_values( array_map( 'strval', $robots ) ) : [],
			'advanced_robots'  => is_array( $adv ) ? $adv : [],
			'breadcrumb_title' => $str( 'rank_math_breadcrumb_title' ),
			'pillar_content'   => $str( 'rank_math_pillar_content' ),
			'primary_terms'    => $primary,
		];
	}

	/**
	 * 主要分類的說明：每個可設的分類法、目前的主要項目、這篇掛的項目、Rank Math 用不用它。
	 *
	 * @param \WP_Post        $post    文章。
	 * @param array<string,int> $primary 目前的主要項目。
	 * @return array<int, array<string, mixed>>
	 */
	private static function primary_info( \WP_Post $post, array $primary ): array {
		$titles = get_option( 'rank-math-options-titles' );
		$used   = is_array( $titles ) && is_string( $titles[ 'pt_' . $post->post_type . '_primary_taxonomy' ] ?? null ) ? $titles[ 'pt_' . $post->post_type . '_primary_taxonomy' ] : '';
		$out    = [];
		foreach ( $primary as $tax => $tid ) {
			$terms    = wp_get_object_terms( $post->ID, $tax, [ 'fields' => 'id=>name' ] );
			$assigned = [];
			foreach ( is_array( $terms ) ? array_slice( $terms, 0, 50, true ) : [] as $id => $name ) {
				$assigned[] = [ 'term_id' => (int) $id, 'name' => (string) $name ];
			}
			$item = [
				'taxonomy'        => $tax,
				'term_id'         => $tid,
				'name'            => $tid > 0 && is_array( $terms ) && isset( $terms[ $tid ] ) ? (string) $terms[ $tid ] : '',
				'source'          => $tid > 0 ? 'meta' : 'default',
				'assigned'        => $assigned,
				'used_by_rank_math' => $used === $tax,
			];
			if ( $tid > 0 && ! isset( $terms[ $tid ] ) ) {
				$item['note'] = '主要項目 #' . $tid . ' 已不在這篇的' . $tax . '裡。';
			} elseif ( 0 === $tid ) {
				$item['note'] = '沒設：麵包屑用這篇掛的其中一個項目（Rank Math 自己挑）。';
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * 清掉 Rank Math 對這篇的 meta 暫存（RankMath\Metadata::$objects 在同一個請求內不會重讀，寫完主要分類後算網址會拿到舊值）。
	 * 用 Reflection 讀 Rank Math 內部屬性；Rank Math 改了結構就略過（只影響這次回應的網址警告）。
	 *
	 * @param int $post_id 文章 ID。
	 */
	private static function forget_rank_math_cache( int $post_id ): void {
		if ( ! class_exists( '\RankMath\Metadata' ) || ! property_exists( '\RankMath\Metadata', 'objects' ) ) {
			return;
		}
		try {
			$prop = new \ReflectionProperty( '\RankMath\Metadata', 'objects' );
			if ( PHP_VERSION_ID < 80100 ) {
				$prop->setAccessible( true ); // 8.1 起不需要，8.5 起標為棄用。
			}
			$objects = $prop->getValue();
			if ( is_array( $objects ) && isset( $objects[ $post_id ] ) ) {
				unset( $objects[ $post_id ] );
				$prop->setValue( null, $objects );
			}
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * primary_terms 輸入檢查：{分類法: 項目 ID}，0＝清除；分類法要是這個類型的階層式分類法，項目要已經掛在這篇上。
	 *
	 * @param \WP_Post          $post    文章。
	 * @param mixed             $input   輸入。
	 * @param array<string,int> $current 目前值。
	 * @return array<string,int>|\WP_Error 要寫的（只含有變的分類法）。
	 */
	private static function plan_primary( \WP_Post $post, $input, array $current ) {
		if ( ! is_array( $input ) || [] === $input || self::is_list( $input ) ) {
			return new \WP_Error( 'ys_mcp_rm_primary_invalid', 'primary_terms 要是物件 {分類法: 項目 ID}，例 {"category": 12}；0＝清除。' );
		}
		$out = [];
		foreach ( $input as $tax => $tid ) {
			$tax = (string) $tax;
			if ( ! array_key_exists( $tax, $current ) ) {
				return new \WP_Error( 'ys_mcp_rm_primary_taxonomy', $post->post_type . ' 不能對「' . mb_substr( $tax, 0, 40 ) . '」設主要項目；可用的：' . ( [] !== $current ? implode( '、', array_keys( $current ) ) : '（沒有階層式分類法）' ) . '。' );
			}
			if ( ! is_numeric( $tid ) || (int) $tid < 0 ) {
				return new \WP_Error( 'ys_mcp_rm_primary_invalid', 'primary_terms.' . $tax . ' 要是項目 ID（0＝清除）。' );
			}
			$tid = (int) $tid;
			if ( $tid > 0 && ! has_term( $tid, $tax, $post ) ) {
				return new \WP_Error( 'ys_mcp_rm_primary_not_assigned', '#' . $post->ID . ' 沒有掛 ' . $tax . ' #' . $tid . '；主要項目要從這篇已經掛的項目裡選（先用 terms-assign 掛上）。' );
			}
			$out[ $tax ] = $tid;
		}
		return $out;
	}

	/**
	 * 可以設主要分類的分類法（1.3.0 照 Rank Math 編輯畫面的清單，聯集）：
	 * - 傳統編輯畫面（admin/metabox/class-metabox.php render_primary_term_fields）：Rank Math 認得的分類法（Helper::get_object_taxonomies：
	 *   publicly_queryable，或內建且 public；過 rank_math/excluded_taxonomies）裡的階層式——含 public=false 但 publicly_queryable 的；
	 * - 區塊編輯器（class-post-screen.php get_primary_taxonomy）：設定 pt_{類型}_primary_taxonomy 指定的那一個（可以不是階層式）；
	 * - 1.2.5 的舊規則（階層式且 public）照收，已經在用的不會突然不能設。
	 *
	 * @param string $post_type 類型。
	 * @return string[]
	 */
	private static function primary_taxonomies( string $post_type ): array {
		if ( '' === $post_type ) {
			return [];
		}
		$out = [];
		foreach ( get_object_taxonomies( $post_type, 'objects' ) as $tax ) {
			if ( $tax->hierarchical && $tax->public ) {
				$out[] = $tax->name;
			}
		}
		$rank_math = self::rank_math_object_taxonomies( $post_type );
		foreach ( $rank_math as $name => $tax ) {
			if ( $tax instanceof \WP_Taxonomy && $tax->hierarchical ) {
				$out[] = (string) $name;
			}
		}
		$main = self::setting( 'pt_' . $post_type . '_primary_taxonomy' );
		if ( is_string( $main ) && '' !== $main && isset( $rank_math[ $main ] ) ) {
			$out[] = $main;
		}
		$out = array_values( array_unique( $out ) );
		sort( $out );
		return $out;
	}

	/**
	 * Rank Math 認得的分類法可見性（同 RankMath\Helpers\Taxonomy::is_taxonomy_viewable）：publicly_queryable，或內建且 public；不含 wp_pattern_category。
	 *
	 * @param \WP_Taxonomy $tax 分類法。
	 */
	public static function rank_math_viewable( \WP_Taxonomy $tax ): bool {
		return 'wp_pattern_category' !== $tax->name && ( $tax->publicly_queryable || ( $tax->_builtin && $tax->public ) );
	}

	/**
	 * 掛在某類型上、Rank Math 認得的分類法（同 Helper::get_object_taxonomies( $type, 'objects' )）：名稱 => 物件。
	 *
	 * @param string $post_type 類型。
	 * @return array<string, \WP_Taxonomy>
	 */
	public static function rank_math_object_taxonomies( string $post_type ): array {
		$taxes = [];
		foreach ( get_object_taxonomies( $post_type, 'objects' ) as $tax ) {
			if ( $tax instanceof \WP_Taxonomy && self::rank_math_viewable( $tax ) ) {
				$taxes[ $tax->name ] = $tax;
			}
		}
		/** Rank Math 自己的 filter（includes/helpers/class-taxonomy.php filter_exclude_taxonomies）。 */
		$taxes = apply_filters( 'rank_math/excluded_taxonomies', $taxes );
		return is_array( $taxes ) ? array_filter( $taxes, static fn( $t ) => $t instanceof \WP_Taxonomy ) : [];
	}

	/**
	 * Rank Math「Titles & Meta」設定（option rank-math-options-titles）。
	 *
	 * @return array<string, mixed>
	 */
	public static function titles(): array {
		$titles = get_option( 'rank-math-options-titles' );
		return is_array( $titles ) ? $titles : [];
	}

	/**
	 * 讀一個 Titles & Meta 設定，照 Rank Math 的正規化（RankMath\Helpers\Options::normalize_data）：
	 * 'on'／'true' → true、'off'／'false' → false、'0'／'1' → 整數；沒有這個鍵回 $missing（Rank Math Helper::get_settings 的預設是 false）。
	 *
	 * @param string $key     鍵（不含 titles.）。
	 * @param mixed  $missing 沒有這個鍵時的值。
	 * @return mixed
	 */
	public static function setting( string $key, $missing = false ) {
		$titles = self::titles();
		if ( ! array_key_exists( $key, $titles ) ) {
			return $missing;
		}
		$value = $titles[ $key ];
		if ( 'true' === $value || 'on' === $value ) {
			return true;
		}
		if ( 'false' === $value || 'off' === $value ) {
			return false;
		}
		if ( '0' === $value || '1' === $value ) {
			return (int) $value;
		}
		return $value;
	}

	/**
	 * Rank Math 的 SEO 分數（rank_math_seo_score；同 Rank Math 自己的 ability：空字串或沒有＝null，其他取非負整數）。
	 *
	 * @param int $post_id 文章 ID。
	 */
	private static function seo_score( int $post_id ): ?int {
		$raw = get_post_meta( $post_id, 'rank_math_seo_score', true );
		if ( '' === $raw || false === $raw || null === $raw || ! is_scalar( $raw ) ) {
			return null;
		}
		return absint( $raw );
	}

	/**
	 * 新增類型對應的 Rank Math 模板：[metadata.title, 必填欄位]；不收的類型回 null。
	 *
	 * @param string $type 類型。
	 * @return array{0: string, 1: string[]}|null
	 */
	private static function schema_template( string $type ): ?array {
		if ( ! in_array( $type, self::NEW_SCHEMA_TYPES, true ) ) {
			return null;
		}
		if ( in_array( $type, self::EVENT_TYPES, true ) ) {
			return [ 'Event', [ 'name', 'startDate' ] ];
		}
		return self::SCHEMA_TEMPLATES[ $type ] ?? [ $type, [] ];
	}

	/**
	 * 內容裡 Rank Math 會拿來產生結構化資料的區塊（FAQ、HowTo）。
	 * 掃法同 Rank Math（includes/modules/schema/blocks/class-block-parser.php）：最上層，加上 core/group、core/columns、core/column
	 * （filter rank_math/schema/nested_blocks）裡面的；其他容器裡的 Rank Math 不會輸出。
	 *
	 * @param \WP_Post $post 文章。
	 * @return array<int, array{block: string, schema: string, items: int}>
	 */
	private static function schema_blocks( \WP_Post $post ): array {
		if ( ! function_exists( 'parse_blocks' ) || false === strpos( (string) $post->post_content, '<!-- wp:rank-math/' ) ) {
			return [];
		}
		/** Rank Math 自己的 filter：會往裡面找區塊的容器。 */
		$nested = (array) apply_filters( 'rank_math/schema/nested_blocks', [ 'core/group', 'core/columns', 'core/column' ] );
		$out    = [];
		self::walk_schema_blocks( parse_blocks( (string) $post->post_content ), $nested, $out );
		return $out;
	}

	/**
	 * 走訪區塊樹（schema_blocks 用）。
	 *
	 * @param array<int, array<string, mixed>>                          $blocks 區塊。
	 * @param string[]                                                  $nested 會往裡面找的容器。
	 * @param array<int, array{block: string, schema: string, items: int}> $out   結果。
	 */
	private static function walk_schema_blocks( array $blocks, array $nested, array &$out ): void {
		foreach ( $blocks as $block ) {
			$name = is_string( $block['blockName'] ?? null ) ? $block['blockName'] : '';
			if ( '' === $name ) {
				continue;
			}
			if ( in_array( $name, $nested, true ) ) {
				self::walk_schema_blocks( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : [], $nested, $out );
				continue;
			}
			if ( ! isset( self::SCHEMA_BLOCKS[ $name ] ) ) {
				continue;
			}
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : [];
			$list  = 'rank-math/faq-block' === $name ? ( $attrs['questions'] ?? [] ) : ( $attrs['steps'] ?? [] );
			$count = 0;
			foreach ( is_array( $list ) ? $list : [] as $item ) {
				if ( ! is_array( $item ) || empty( $item['visible'] ) ) {
					continue;
				}
				// FAQ：Rank Math 只輸出有問題、有回答的；HowTo：只看 visible。
				if ( 'rank-math/faq-block' === $name && ( empty( $item['title'] ) || empty( $item['content'] ) ) ) {
					continue;
				}
				++$count;
			}
			$out[] = [
				'block'  => $name,
				'schema' => self::SCHEMA_BLOCKS[ $name ],
				'items'  => $count,
			];
		}
	}

	/**
	 * 還原 meta。
	 *
	 * @param int                  $post_id 文章 ID。
	 * @param array<string, mixed> $before  原值。
	 * @param string[]             $fields  要還原的欄位。
	 */
	private static function restore( int $post_id, array $before, array $fields ): void {
		foreach ( $fields as $field ) {
			$value = $before[ $field ];
			if ( 'primary_terms' === $field ) {
				foreach ( (array) $value as $tax => $tid ) {
					if ( (int) $tid > 0 ) {
						update_post_meta( $post_id, self::PRIMARY_PREFIX . $tax, (string) (int) $tid );
					} else {
						delete_post_meta( $post_id, self::PRIMARY_PREFIX . $tax );
					}
				}
				continue;
			}
			if ( '' === $value || [] === $value ) {
				delete_post_meta( $post_id, self::SEO_META[ $field ] );
			} else {
				update_post_meta( $post_id, self::SEO_META[ $field ], is_string( $value ) ? wp_slash( $value ) : $value );
			}
		}
	}

	/**
	 * SEO meta 的 hash（seo-update 與 indexing-update 共用）。
	 *
	 * @param array<string, mixed> $meta meta。
	 */
	private static function seo_hash( array $meta ): string {
		return md5( (string) wp_json_encode( $meta ) );
	}

	/**
	 * 這篇的 schema 列：meta_id => {key, value}。
	 *
	 * @param int $post_id 文章 ID。
	 * @return array<int, array{key: string, value: array<string, mixed>}>
	 */
	private static function schema_rows( int $post_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s ORDER BY meta_id", $post_id, $wpdb->esc_like( 'rank_math_schema_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$out  = [];
		foreach ( (array) $rows as $row ) {
			$value = maybe_unserialize( $row->meta_value );
			if ( is_array( $value ) ) {
				$out[ (int) $row->meta_id ] = [
					'key'   => (string) $row->meta_key,
					'value' => $value,
				];
			}
		}
		return $out;
	}

	/**
	 * schema hash。
	 *
	 * @param array<int, array<string, mixed>> $rows 列。
	 */
	private static function schema_hash( array $rows ): string {
		return md5( serialize( $rows ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- 只用來算 hash。
	}

	/**
	 * schema 欄位摘要（頂層欄位，長字串截斷）。
	 *
	 * @param array<string, mixed> $value schema。
	 * @return array<string, mixed>
	 */
	private static function summarize( array $value ): array {
		$out = [];
		foreach ( $value as $key => $field ) {
			if ( in_array( $key, [ '@type', 'metadata' ], true ) ) {
				continue;
			}
			if ( is_scalar( $field ) ) {
				$out[ $key ] = mb_substr( (string) $field, 0, 120 );
			} elseif ( is_array( $field ) ) {
				$out[ $key ] = self::is_list( $field ) ? '[' . count( $field ) . ' 筆]' : '{' . implode( ',', array_slice( array_keys( $field ), 0, 8 ) ) . '}';
			}
		}
		return $out;
	}

	/**
	 * 全站模板。
	 *
	 * @param \WP_Post $post 文章。
	 * @return array{title: string, description: string}
	 */
	private static function templates( \WP_Post $post ): array {
		$titles = get_option( 'rank-math-options-titles' );
		$titles = is_array( $titles ) ? $titles : [];
		return [
			'title'       => is_string( $titles[ 'pt_' . $post->post_type . '_title' ] ?? null ) ? $titles[ 'pt_' . $post->post_type . '_title' ] : '',
			'description' => is_string( $titles[ 'pt_' . $post->post_type . '_description' ] ?? null ) ? $titles[ 'pt_' . $post->post_type . '_description' ] : '',
		];
	}

	/**
	 * robots 的值與來源。
	 *
	 * @param string[] $robots meta 值。
	 * @param \WP_Post $post   文章。
	 * @return array<string, mixed>
	 */
	private static function robots_info( array $robots, \WP_Post $post ): array {
		if ( [] !== $robots ) {
			return [
				'value'  => $robots,
				'source' => 'meta',
			];
		}
		$titles = get_option( 'rank-math-options-titles' );
		$titles = is_array( $titles ) ? $titles : [];
		if ( 'on' === ( $titles[ 'pt_' . $post->post_type . '_custom_robots' ] ?? 'off' ) && is_array( $titles[ 'pt_' . $post->post_type . '_robots' ] ?? null ) ) {
			return [
				'value'  => array_values( $titles[ 'pt_' . $post->post_type . '_robots' ] ),
				'source' => 'template',
			];
		}
		return [
			'value'  => is_array( $titles['robots_global'] ?? null ) ? array_values( $titles['robots_global'] ) : [ 'index', 'follow' ],
			'source' => 'default',
		];
	}

	/**
	 * advanced_robots 正規化（1.3.0 起分類項目、作者工具共用）。
	 *
	 * @param mixed $value 輸入。
	 * @return array<string, string>|\WP_Error
	 */
	public static function normalize_advanced( $value ) {
		if ( ! is_array( $value ) ) {
			return new \WP_Error( 'ys_mcp_rm_advanced_invalid', __( 'advanced_robots 要是物件（max-snippet、max-video-preview、max-image-preview）；{} 表示回到預設。', 'ys-mcp' ) );
		}
		$out = [];
		foreach ( $value as $key => $v ) {
			if ( in_array( $key, [ 'max-snippet', 'max-video-preview' ], true ) ) {
				if ( ! is_numeric( $v ) || (int) $v < -1 ) {
					return new \WP_Error( 'ys_mcp_rm_advanced_invalid', sprintf( /* translators: %s: 欄位 */ __( '%s 要是 -1（不限）以上的整數。', 'ys-mcp' ), $key ) );
				}
				$out[ $key ] = (string) (int) $v;
			} elseif ( 'max-image-preview' === $key ) {
				if ( ! in_array( $v, [ 'none', 'standard', 'large' ], true ) ) {
					return new \WP_Error( 'ys_mcp_rm_advanced_invalid', __( 'max-image-preview 只能是 none、standard、large。', 'ys-mcp' ) );
				}
				$out[ $key ] = (string) $v;
			} else {
				return new \WP_Error( 'ys_mcp_rm_advanced_invalid', sprintf( /* translators: %s: 鍵 */ __( 'advanced_robots 不認得 %s。', 'ys-mcp' ), mb_substr( (string) $key, 0, 30 ) ) );
			}
		}
		return $out;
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
	 * 純文字（拿掉標籤、換行收成空白）。不用 sanitize_text_field：它會吃掉 %da 這類看起來像百分比編碼的字，弄壞 Rank Math 變數（%date%）。
	 *
	 * @param string $value 值。
	 */
	private static function plain( string $value ): string {
		$value = wp_strip_all_tags( $value, true );
		$value = (string) preg_replace( '/\s+/u', ' ', $value );
		return trim( $value );
	}

	/**
	 * 是否為 0..n-1 連續鍵的清單（外掛最低支援 PHP 8.0，不能用 array_is_list）。
	 *
	 * @param array<mixed> $value 陣列。
	 */
	private static function is_list( array $value ): bool {
		return array_keys( $value ) === range( 0, count( $value ) - 1 ) || [] === $value;
	}

	/**
	 * 這個值是不是模板展開後的結果（凍結風險）。
	 *
	 * @param string   $value    值。
	 * @param string   $template 模板。
	 * @param \WP_Post $post     文章。
	 */
	private static function is_frozen( string $value, string $template, \WP_Post $post ): bool {
		if ( '' === $value || '' === $template || $value === $template || false !== strpos( $value, '%' ) || ! self::can_render() ) {
			return false;
		}
		return trim( self::render( $template, $post ) ) === trim( $value );
	}

	/**
	 * Rank Math 變數引擎能不能用（miniOrange class-rankmath-support.php can_render() 的探測法）。
	 * Rank Math 只在前台的 wp（或後台 admin_enqueue_scripts）才 setup 變數，REST 與 WP-CLI 不會；這裡沒 setup 就補一次（setup 本身會擋重複）。
	 * 分類 SEO 工具（YSRankMathTermTools）共用。
	 */
	public static function can_render(): bool {
		static $ok = null;
		if ( null !== $ok ) {
			return $ok;
		}
		$ok = false;
		if ( ! class_exists( '\RankMath\Helper' ) || ! method_exists( '\RankMath\Helper', 'replace_vars' ) || ! function_exists( 'rank_math' ) ) {
			return $ok;
		}
		$container = rank_math();
		if ( ! is_object( $container ) || ! isset( $container->variables ) || ! is_object( $container->variables ) || ! method_exists( $container->variables, 'get_replacements' ) ) {
			return $ok;
		}
		if ( empty( $container->variables->get_replacements() ) && method_exists( $container->variables, 'setup' ) ) {
			$container->variables->setup();
		}
		$ok = ! empty( $container->variables->get_replacements() );
		return $ok;
	}

	/**
	 * 展開變數。
	 *
	 * @param string   $value 值。
	 * @param \WP_Post $post  文章。
	 */
	private static function render( string $value, \WP_Post $post ): string {
		if ( '' === $value || ! self::can_render() ) {
			return $value;
		}
		try {
			return (string) \RankMath\Helper::replace_vars( $value, $post );
		} catch ( \Throwable $e ) {
			return $value;
		}
	}

	/**
	 * 是不是首頁。
	 *
	 * @param int $post_id 文章 ID。
	 */
	private static function is_front_page( int $post_id ): bool {
		return 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $post_id;
	}

	/**
	 * 清 Rank Math sitemap 快取（sitemap 模組開著才清）。
	 *
	 * @param string $post_type 類型。
	 */
	private static function invalidate_sitemap( string $post_type ): bool {
		if ( ! YSRankMathPack::module_active( 'sitemap' ) || ! method_exists( '\RankMath\Sitemap\Cache', 'invalidate_storage' ) ) {
			return false;
		}
		\RankMath\Sitemap\Cache::invalidate_storage( $post_type );
		return true;
	}

	/**
	 * 陣列深度。
	 *
	 * @param mixed $value 值。
	 */
	private static function depth( $value ): int {
		if ( ! is_array( $value ) ) {
			return 0;
		}
		$max = 0;
		foreach ( $value as $v ) {
			$max = max( $max, self::depth( $v ) );
		}
		return $max + 1;
	}

	/**
	 * 內容已被改過。
	 *
	 * @param string $tool 重讀用的工具。
	 */
	private static function changed( string $tool = 'rankmath-post-seo-get' ): \WP_Error {
		return new \WP_Error( 'ys_mcp_rm_content_changed', 'content_changed：讀取之後被改過（或 expected_hash 不對）。請重新呼叫 ' . $tool . ' 拿新的 hash。' );
	}
}
