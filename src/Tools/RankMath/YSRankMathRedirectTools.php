<?php
/**
 * rankmath：轉址（Rank Math 的 Redirections 模組，1.3.0）
 *
 * 工具：rankmath-redirects-list／-get（讀）；-create／-update（寫；regex、範圍很廣的來源、會動到首頁、目標是首頁或外站的一律核准）；
 * -delete（破壞性，一律核准）。只在 Rank Math 的 Redirections 模組開著時註冊（YSRankMathPack::module_active）。
 * definitions() 也一併帶入 404 監控（YSRankMath404Tools）與即時索引（YSRankMathIndexNowTools），各自看自己的模組開關。
 *
 * 一律經 Rank Math 自己的類別寫入（與 Rank Math 1.0.283 原始碼核對）：
 * - 新增、修改：\RankMath\Redirections\Redirection::from()->save()。來源清理、物件快取（rank_math_redirections_cache）、
 *   新增時「同一組來源就改舊的那筆」的重複檢查、修改時清該筆快取，都照 Rank Math 自己的流程；存完觸發
 *   rank_math/redirection/saved（同 Rank Math 後台的 REST）。
 * - 刪除：移到垃圾桶用 DB::change_status( 'trashed' )（Rank Math 30 天後自動清），永久刪除用 DB::delete()（會清快取、觸發 rank_math/redirection/deleted）。
 * - 讀：DB::get_redirections()、get_redirection_by_id()、get_counts()、compare_sources()、match_redirections()。
 * 資料表 rank_math_redirections 不存在（模組不是從 Rank Math 後台開的）時回錯誤說明，不自己建表。
 *
 * 來源（sources）的存法：
 * - exact：收本站網址或路徑，存成 Rank Math 前台比對用的格式（去掉網域、網站子目錄、開頭與結尾斜線，網址解碼）。
 *   傳給 Rank Math 時一律帶開頭斜線，Rank Math 只去掉斜線、不再解碼一次（避免 + 被解成空白兩次）。
 * - regex：Rank Math 前台比對用 '@' . stripslashes( 存的值 ) . '@'，所以存 addslashes( 寫的 regex )，
 *   前台實際比對的就是寫的那個 regex（例 \d 不會被吃掉）；讀出時回 stripslashes 後的值（同 Rank Math 後台列表的顯示）。
 * 驗證（validate、preview、execute 共用 plan）：regex 語法與效能、不能含 @；目標等於來源（轉址迴圈，含經過另一筆的兩段迴圈）拒絕；
 * 同一個來源已經有轉址拒絕（改用 update）；410／451 不收目標；目標只收 http(s) 完整網址或 / 開頭的本站路徑。
 * 寫入：update 要 expected_hash；寫後讀回不一致就還原（新增的刪掉、修改的寫回原值）；成功後清整站快取。
 * 權限：Rank Math 的 rank_math_redirections（from_404_id 另要 rank_math_404_monitor）。
 *
 * 資料在 Rank Math 自己的資料表（不是文章或訂單），不涉及 HPOS。
 *
 * @package YangSheep\MCP\Tools\RankMath
 */

namespace YangSheep\MCP\Tools\RankMath;

use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCachePurger;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSRankMathRedirectTools {

	/** 比對方式。 */
	public const COMPARISONS = [ 'exact', 'contains', 'start', 'end', 'regex' ];

	/** 轉址類型（HTTP 狀態碼）。 */
	public const CODES = [ 301, 302, 307, 410, 451 ];

	/** 不轉址、只回狀態碼的類型（不收目標）。 */
	public const NO_TARGET = [ 410, 451 ];

	/** 寫入時可以設的狀態（垃圾桶用 delete）。 */
	public const STATUSES = [ 'active', 'inactive' ];

	/** 一筆轉址最多幾個來源。 */
	public const MAX_SOURCES = 50;

	/** 來源長度上限。 */
	public const MAX_PATTERN = 1000;

	/** 目標網址長度上限。 */
	public const MAX_URL = 2000;

	/** contains／start／end 來源少於這麼多字（去掉前後斜線）就算範圍很廣，要核准。 */
	public const MIN_BROAD_PATTERN = 4;

	/** 一次最多刪幾筆。 */
	public const MAX_DELETE = 100;

	/** Rank Math 的轉址資料表（不含前綴）。 */
	private const TABLE = 'rank_math_redirections';

	/** Rank Math 的轉址權限。 */
	private const CAP = 'rank_math_redirections';

	/** 列表可以排序的欄位（Rank Math DB::get_redirections 收的）。 */
	private const ORDERBY = [ 'id', 'hits', 'created', 'last_accessed', 'url_to', 'header_code' ];

	/** @var array<string, bool> 已確認存在的資料表（不存在的不記，下一次再查）。 */
	private static array $tables = [];

	/* ───────────── 定義 ───────────── */

	/**
	 * W3 的工具定義：轉址（Redirections 模組開著才有）＋404 監控＋即時索引（各看各的模組）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$tools = YSRankMathPack::module_active( 'redirections' ) ? self::redirect_definitions() : [];
		return $tools + YSRankMath404Tools::definitions() + YSRankMathIndexNowTools::definitions();
	}

	/**
	 * 轉址五支工具。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function redirect_definitions(): array {
		$id      = [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '轉址 ID（rankmath-redirects-list 的 id）。',
		];
		$source  = [
			'type'                 => 'object',
			'properties'           => [
				'pattern'     => [
					'type'        => 'string',
					'minLength'   => 1,
					'maxLength'   => self::MAX_PATTERN,
					'description' => 'exact／start：本站路徑或網址（例 /old-page、https://本站/old-page，會自動去掉網域、子目錄與斜線）；contains／end：網址裡的一段文字；regex：正規表示式（不含分隔符號，例 ^blog/(\d+)$，不能含 @）。',
				],
				'comparison'  => [
					'type'        => 'string',
					'enum'        => self::COMPARISONS,
					'description' => '比對方式，預設 exact（整個網址相同）。contains＝包含、start＝開頭是、end＝結尾是、regex＝正規表示式（一律要核准）。',
				],
				'ignore_case' => [
					'type'        => 'boolean',
					'description' => '只對 exact：不分大小寫。',
				],
			],
			'required'             => [ 'pattern' ],
			'additionalProperties' => false,
		];
		$sources = [
			'type'        => 'array',
			'items'       => $source,
			'minItems'    => 1,
			'maxItems'    => self::MAX_SOURCES,
			'description' => '來源（可以多個，符合任何一個就轉）。',
		];
		$url_to  = [
			'type'        => 'string',
			'maxLength'   => self::MAX_URL,
			'description' => '目標：/ 開頭的本站路徑（例 /new-page/）或 https:// 開頭的完整網址（外部網站會在回應標 external）。regex 來源可用 $1 帶入括號抓到的字。410、451 不給。',
		];
		$code    = [
			'type'        => 'integer',
			'enum'        => self::CODES,
			'description' => '301＝永久搬家（預設，SEO 權重轉過去）、302／307＝暫時、410＝已刪除不再回來、451＝因法律原因不提供（410、451 不轉址、不收目標）。',
		];
		$status  = [
			'type'        => 'string',
			'enum'        => self::STATUSES,
			'description' => 'active＝生效（預設）、inactive＝先停用。',
		];

		return [
			'redirects-list'   => [
				'label'        => '列出轉址',
				'description'  => '列出 Rank Math 的轉址：每筆的 id、來源（pattern、comparison）、目標 url_to（target_type：internal／external／none）、類型 header_code、狀態、被用了幾次 hits、hash（rankmath-redirects-update 要用）。可分頁、搜尋（比對來源與目標）、依狀態篩選（any＝不含垃圾桶）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => self::CAP,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'page'     => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
						'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20 ],
						'search'   => [ 'type' => 'string', 'maxLength' => 200, 'description' => '比對來源或目標裡的文字。' ],
						'status'   => [ 'type' => 'string', 'enum' => [ 'any', 'active', 'inactive', 'trashed' ], 'default' => 'any', 'description' => 'any＝生效＋停用（不含垃圾桶）。' ],
						'orderby'  => [ 'type' => 'string', 'enum' => self::ORDERBY, 'default' => 'id' ],
						'order'    => [ 'type' => 'string', 'enum' => [ 'asc', 'desc' ], 'default' => 'desc' ],
					],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'list_items' ],
				'permission'   => [ self::class, 'can_read' ],
			],
			'redirects-get'    => [
				'label'        => '讀取一筆轉址',
				'description'  => '讀一筆 Rank Math 轉址的完整內容與 hash（rankmath-redirects-update 要用）。exact 來源附前台網址 url，可以直接拿去測。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => self::CAP,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'id' => $id ],
					'required'             => [ 'id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'get' ],
				'permission'   => [ self::class, 'can_read' ],
			],
			'redirects-create' => [
				'label'         => '新增轉址',
				'description'   => '新增一筆 Rank Math 轉址。給 sources（一個或多個來源）或 from_404_id（照那筆 404 紀錄的網址建 exact 來源；Rank Math 不會刪那筆紀錄），二擇一；301／302／307 要給 url_to，410／451 不給。會拒絕：目標等於來源（轉址迴圈）、同一個來源已經有轉址（改用 rankmath-redirects-update）、regex 語法錯或太慢、首頁當 exact 來源。regex 來源、來源會比對到首頁（含首頁帶查詢字串）、contains／start／end 來源不到 4 個字（範圍很廣）、目標是首頁或外部網站的，一律要網站管理員核准。',
				'risk'          => YSAbilityPolicy::RISK_WRITE,
				'capability'    => self::CAP,
				'input_schema'  => [
					'type'                 => 'object',
					'properties'           => [
						'sources'     => $sources,
						'from_404_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'rankmath-404-list 的 id：用那筆 404 的網址當來源（exact）。' ],
						'url_to'      => $url_to,
						'header_code' => $code + [ 'default' => 301 ],
						'status'      => $status + [ 'default' => 'active' ],
					],
					'additionalProperties' => false,
				],
				'execute'       => [ self::class, 'create' ],
				'permission'    => [ self::class, 'can_write' ],
				'validate'      => [ self::class, 'validate_create' ],
				'preview'       => [ self::class, 'preview_create' ],
				'approval_when' => [ self::class, 'approval_when_create' ],
			],
			'redirects-update' => [
				'label'         => '修改轉址',
				'description'   => '改一筆 Rank Math 轉址：只送要改的欄位。sources 是整組換掉（不是追加）；header_code 改成 410／451 會清掉目標；status 改 active 也能把垃圾桶裡的救回來。要帶 rankmath-redirects-get／list 的 hash（expected_hash）。改完的結果有regex 來源、來源會比對到首頁（含首頁帶查詢字串）、contains／start／end 來源不到 4 個字（範圍很廣）、目標是首頁或外部網站的，一律要網站管理員核准（只改 status 也一樣）。',
				'risk'          => YSAbilityPolicy::RISK_WRITE,
				'capability'    => self::CAP,
				'input_schema'  => [
					'type'                 => 'object',
					'properties'           => [
						'id'            => $id,
						'sources'       => $sources,
						'url_to'        => $url_to,
						'header_code'   => $code,
						'status'        => $status,
						'expected_hash' => [ 'type' => 'string', 'description' => '讀取工具回傳的 hash（樂觀鎖：讀取後被改過就拒絕寫入）。' ],
					],
					'required'             => [ 'id', 'expected_hash' ],
					'additionalProperties' => false,
				],
				'execute'       => [ self::class, 'update' ],
				'permission'    => [ self::class, 'can_write' ],
				'validate'      => [ self::class, 'validate_update' ],
				'preview'       => [ self::class, 'preview_update' ],
				'approval_when' => [ self::class, 'approval_when_update' ],
			],
			'redirects-delete' => [
				'label'           => '刪除轉址',
				'description'     => '刪除 Rank Math 轉址（ids 一次最多 ' . self::MAX_DELETE . ' 筆）。預設移到 Rank Math 的垃圾桶（停止轉址，30 天後 Rank Math 自動清掉；救回來用 rankmath-redirects-update 把 status 改 active）；permanent: true 直接永久刪除。一律要網站管理員核准，核准單列出每筆的來源與目標。',
				'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'      => self::CAP,
				'always_approval' => true,
				'input_schema'    => [
					'type'                 => 'object',
					'properties'           => [
						'ids'       => [
							'type'     => 'array',
							'items'    => [ 'type' => 'integer', 'minimum' => 1 ],
							'minItems' => 1,
							'maxItems' => self::MAX_DELETE,
						],
						'permanent' => [ 'type' => 'boolean', 'default' => false, 'description' => 'true＝永久刪除（不進垃圾桶，無法復原）。' ],
					],
					'required'             => [ 'ids' ],
					'additionalProperties' => false,
				],
				'execute'         => [ self::class, 'delete' ],
				'permission'      => [ self::class, 'can_write' ],
				'validate'        => [ self::class, 'validate_delete' ],
				'preview'         => [ self::class, 'preview_delete' ],
			],
		];
	}

	/* ───────────── 權限 ───────────── */

	/**
	 * 讀：rank_math_redirections。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_read( $input = null ) {
		unset( $input );
		return YSPermission::cap( self::CAP, '讀取 Rank Math 轉址' );
	}

	/**
	 * 寫、刪：rank_math_redirections；用 from_404_id 另要 rank_math_404_monitor。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_write( $input = null ) {
		$ok = YSPermission::cap( self::CAP, '新增、修改或刪除 Rank Math 轉址' );
		if ( true !== $ok ) {
			return $ok;
		}
		if ( is_array( $input ) && array_key_exists( 'from_404_id', $input ) ) {
			return YSPermission::cap( 'rank_math_404_monitor', '讀取 Rank Math 的 404 紀錄' );
		}
		return true;
	}

	/* ───────────── 讀 ───────────── */

	/**
	 * rankmath-redirects-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_items( $input = null ) {
		$ready = self::ready();
		if ( true !== $ready ) {
			return $ready;
		}
		$in       = is_array( $input ) ? $input : [];
		$page     = max( 1, YSPermission::int_arg( $in, 'page' ) );
		$per_page = YSPermission::int_arg( $in, 'per_page' );
		$per_page = $per_page > 0 ? min( 100, $per_page ) : 20;
		$search   = is_string( $in['search'] ?? null ) ? mb_substr( trim( wp_strip_all_tags( $in['search'] ) ), 0, 200 ) : '';
		$status   = is_string( $in['status'] ?? null ) && in_array( $in['status'], [ 'active', 'inactive', 'trashed' ], true ) ? $in['status'] : 'any';
		$orderby  = is_string( $in['orderby'] ?? null ) && in_array( $in['orderby'], self::ORDERBY, true ) ? $in['orderby'] : 'id';
		$order    = 'asc' === ( $in['order'] ?? 'desc' ) ? 'ASC' : 'DESC';
		$result   = \RankMath\Redirections\DB::get_redirections(
			[
				'orderby' => $orderby,
				'order'   => $order,
				'limit'   => $per_page,
				'paged'   => $page,
				'search'  => $search,
				'status'  => $status,
			]
		);
		$items    = [];
		foreach ( (array) ( $result['redirections'] ?? [] ) as $row ) {
			if ( is_array( $row ) ) {
				$items[] = self::present( $row );
			}
		}
		$total  = (int) ( $result['count'] ?? 0 );
		$counts = (array) \RankMath\Redirections\DB::get_counts();
		return [
			'items'       => $items,
			'total'       => $total,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => (int) ceil( $total / $per_page ),
			'counts'      => [
				'active'   => (int) ( $counts['active'] ?? 0 ),
				'inactive' => (int) ( $counts['inactive'] ?? 0 ),
				'trashed'  => (int) ( $counts['trashed'] ?? 0 ),
			],
			'note'        => 'status=any 不含垃圾桶（trashed）；Rank Math 比對時只看 active 的，越晚更新的越優先。',
		];
	}

	/**
	 * rankmath-redirects-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$ready = self::ready();
		if ( true !== $ready ) {
			return $ready;
		}
		$row = self::find( YSPermission::int_arg( $input, 'id' ) );
		return null === $row ? self::not_found( YSPermission::int_arg( $input, 'id' ) ) : $row;
	}

	/* ───────────── 新增 ───────────── */

	/**
	 * rankmath-redirects-create 的核准前驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_create( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [], null );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * rankmath-redirects-create 要不要核准：regex 來源、比對到首頁、範圍很廣的來源、目標是首頁或外站。輸入有誤（不該走到這裡）一律要。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function approval_when_create( $input = null ): bool {
		$plan = self::plan( is_array( $input ) ? $input : [], null );
		return is_wp_error( $plan ) || [] !== $plan['approval'];
	}

	/**
	 * rankmath-redirects-create 的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function preview_create( $input = null ): array {
		return self::preview_plan( self::plan( is_array( $input ) ? $input : [], null ), __( '新增轉址', 'ys-mcp' ) );
	}

	/**
	 * rankmath-redirects-create。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [], null );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		/** @var \RankMath\Redirections\Redirection $redirection */
		$redirection = $plan['redirection'];
		// Rank Math 的 update_iff 遇到「整組來源一模一樣的生效轉址」會改那一筆而不是新增；先擋，免得改到別筆。
		$same = \RankMath\Redirections\DB::match_redirections_source( maybe_serialize( $redirection->sources ) );
		if ( ! empty( $same ) && isset( $same[0]['id'] ) ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_duplicate', '同一組來源已經在轉址 #' . (int) $same[0]['id'] . ' 裡了；要改請用 rankmath-redirects-update。' );
		}
		$id = (int) $redirection->save();
		if ( $id <= 0 ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_save_failed', 'Rank Math 沒有存進這筆轉址（來源可能都被判定無效，或資料庫寫入失敗）。' );
		}
		/** 同 Rank Math 後台存轉址後的 action（Pro 等擴充會接）。 */
		do_action( 'rank_math/redirection/saved', $redirection, $plan['settings'] ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Rank Math 自己的 hook
		$row = self::find( $id );
		if ( null === $row || ! self::same( $row, $plan['expect'] ) ) {
			\RankMath\Redirections\DB::delete( [ $id ] );
			return new \WP_Error( 'ys_mcp_rm_readback_failed', '轉址存進去後讀回不一致（可能被其他外掛改寫），已刪掉剛建的這筆（#' . $id . '）。' );
		}
		YSCachePurger::on_site_wide( __( '轉址規則', 'ys-mcp' ) );
		$out = [
			'message'     => '已新增轉址 #' . $id . '。',
			'redirection' => $row,
			'hash'        => $row['hash'],
			'warnings'    => $plan['warn'],
		];
		if ( null !== $plan['from_404'] ) {
			$out['from_404'] = $plan['from_404'] + [ 'kept' => true, 'note' => 'Rank Math 不會因為建了轉址就刪掉 404 紀錄（rankmath-404-list 會在這筆標出 redirection）；要清掉用 rankmath-404-delete。' ];
		}
		return $out;
	}

	/* ───────────── 修改 ───────────── */

	/**
	 * rankmath-redirects-update 的核准前驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_update( $input = null ) {
		$plan = self::plan_update( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * rankmath-redirects-update 要不要核准（看改完的結果）。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function approval_when_update( $input = null ): bool {
		$plan = self::plan_update( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) || [] !== $plan['approval'];
	}

	/**
	 * rankmath-redirects-update 的核准單預覽（每個欄位前 → 後）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function preview_update( $input = null ): array {
		$plan = self::plan_update( is_array( $input ) ? $input : [] );
		return self::preview_plan( $plan, is_wp_error( $plan ) ? __( '修改轉址', 'ys-mcp' ) : sprintf( /* translators: %s: 轉址編號 */ __( '修改轉址 #%s', 'ys-mcp' ), $plan['current']['id'] ) );
	}

	/**
	 * rankmath-redirects-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$plan = self::plan_update( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$current = $plan['current'];
		$id      = (int) $current['id'];
		/** @var \RankMath\Redirections\Redirection $redirection */
		$redirection = $plan['redirection'];
		$saved       = (int) $redirection->save();
		do_action( 'rank_math/redirection/saved', $redirection, $plan['settings'] ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Rank Math 自己的 hook
		$row = self::find( $id );
		if ( $saved !== $id || null === $row || ! self::same( $row, $plan['expect'] ) ) {
			self::restore( $plan['raw'] );
			return new \WP_Error( 'ys_mcp_rm_readback_failed', '轉址 #' . $id . ' 存進去後讀回不一致（可能被其他外掛改寫），已寫回原本的內容。' );
		}
		YSCachePurger::on_site_wide( __( '轉址規則', 'ys-mcp' ) );
		$before = [];
		$after  = [];
		foreach ( [ 'sources', 'url_to', 'header_code', 'status' ] as $field ) {
			if ( $current[ $field ] !== $row[ $field ] ) {
				$before[ $field ] = $current[ $field ];
				$after[ $field ]  = $row[ $field ];
			}
		}
		return [
			'message'     => '已更新轉址 #' . $id . '。',
			'before'      => $before,
			'after'       => $after,
			'redirection' => $row,
			'hash'        => $row['hash'],
			'warnings'    => $plan['warn'],
		];
	}

	/* ───────────── 刪除 ───────────── */

	/**
	 * rankmath-redirects-delete 的核准前驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_delete( $input = null ) {
		$plan = self::plan_delete( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * rankmath-redirects-delete 的核准單預覽：每筆的來源、目標、類型、狀態、被用次數。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function preview_delete( $input = null ): array {
		$plan = self::plan_delete( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return [
				'summary'  => __( '刪除轉址（輸入有誤，執行時會被拒絕）', 'ys-mcp' ),
				'rows'     => [],
				'warnings' => [ $plan->get_error_message() ],
			];
		}
		$rows = [];
		foreach ( $plan['rows'] as $row ) {
			$rows[] = [
				'label' => sprintf( /* translators: 1: 轉址編號 2: 狀態 3: 次數 */ __( '#%1$s（%2$s，用過 %3$s 次）', 'ys-mcp' ), $row['id'], $row['status'], $row['hits'] ),
				'value' => self::describe( $row ),
				'tone'  => $plan['permanent'] ? 'danger' : 'warning',
			];
		}
		$warnings = [ $plan['permanent'] ? __( '永久刪除：無法復原。', 'ys-mcp' ) : __( '移到 Rank Math 垃圾桶：立刻停止轉址，30 天後 Rank Math 自動清掉；30 天內可以用 rankmath-redirects-update 把 status 改 active 救回來。', 'ys-mcp' ) ];
		foreach ( $plan['rows'] as $row ) {
			if ( 301 === $row['header_code'] && 'active' === $row['status'] ) {
				$warnings[] = __( '刪掉生效中的 301：舊網址會變回 404，已經收錄或被外部連結的舊網址會失去轉過去的權重。', 'ys-mcp' );
				break;
			}
		}
		return [
			'summary'  => sprintf( $plan['permanent'] ? /* translators: %s: 幾筆 */ __( '永久刪除 %s 筆 Rank Math 轉址', 'ys-mcp' ) : /* translators: %s: 幾筆 */ __( '把 %s 筆 Rank Math 轉址移到垃圾桶', 'ys-mcp' ), count( $plan['rows'] ) ),
			'rows'     => $rows,
			'warnings' => $warnings,
		];
	}

	/**
	 * rankmath-redirects-delete。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete( $input = null ) {
		$plan = self::plan_delete( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$ids = array_map( 'intval', array_keys( $plan['rows'] ) );
		if ( $plan['permanent'] ) {
			\RankMath\Redirections\DB::delete( $ids );
		} else {
			\RankMath\Redirections\DB::change_status( $ids, 'trashed' );
		}
		$left = [];
		foreach ( $ids as $id ) {
			$row = self::find( $id );
			if ( $plan['permanent'] ? null !== $row : ( null === $row || 'trashed' !== $row['status'] ) ) {
				$left[] = $id;
			}
		}
		if ( [] !== $left ) {
			if ( ! $plan['permanent'] ) {
				foreach ( $plan['rows'] as $id => $row ) {
					\RankMath\Redirections\DB::change_status( [ (int) $id ], $row['status'] );
				}
			}
			return new \WP_Error( 'ys_mcp_rm_readback_failed', '刪除後讀回不一致（#' . implode( '、#', $left ) . ' 還在）' . ( $plan['permanent'] ? '。' : '，已把狀態寫回原本的。' ) );
		}
		YSCachePurger::on_site_wide( __( '轉址規則', 'ys-mcp' ) );
		return [
			'message'   => ( $plan['permanent'] ? '已永久刪除 ' : '已把 ' ) . count( $ids ) . ' 筆轉址' . ( $plan['permanent'] ? '。' : '移到 Rank Math 垃圾桶。' ),
			'permanent' => $plan['permanent'],
			'deleted'   => array_values( $plan['rows'] ),
			'note'      => $plan['permanent'] ? '要恢復只能用 deleted 裡的內容重新 rankmath-redirects-create。' : '30 天內可以用 rankmath-redirects-update 把 status 改 active 救回來（要帶 rankmath-redirects-get 的新 hash）。',
		];
	}

	/* ───────────── 規劃（驗證、預覽、執行共用；只讀） ───────────── */

	/**
	 * 新增或修改的完整檢查，算出 Rank Math 的 Redirection 物件（還沒存）。
	 *
	 * @param array<string, mixed>      $input   輸入。
	 * @param array<string, mixed>|null $current 修改時：目前這筆（present() 格式，另帶 raw）；新增時 null。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function plan( array $input, ?array $current ) {
		$ready = self::ready();
		if ( true !== $ready ) {
			return $ready;
		}
		$warn     = [];
		$approval = [];
		$self_id  = null === $current ? 0 : (int) $current['id'];

		// 類型與狀態。
		$code = array_key_exists( 'header_code', $input ) ? $input['header_code'] : ( null === $current ? 301 : $current['header_code'] );
		if ( ! is_int( $code ) && ! ( is_string( $code ) && ctype_digit( $code ) ) ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_code', 'header_code 只能是 ' . implode( '、', self::CODES ) . '。' );
		}
		$code = (int) $code;
		if ( ! in_array( $code, self::CODES, true ) ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_code', 'header_code 只能是 ' . implode( '、', self::CODES ) . '（308 等其他狀態碼 Rank Math 不支援）。' );
		}
		if ( array_key_exists( 'status', $input ) ) {
			if ( ! is_string( $input['status'] ) || ! in_array( $input['status'], self::STATUSES, true ) ) {
				return new \WP_Error( 'ys_mcp_rm_redirect_status', 'status 只能是 active 或 inactive；要移到垃圾桶用 rankmath-redirects-delete。' );
			}
			$status = $input['status'];
		} else {
			$status = null === $current ? 'active' : (string) $current['status'];
		}

		// 來源。
		$from_404 = null;
		if ( null === $current ) {
			$has_sources = array_key_exists( 'sources', $input );
			$has_log     = array_key_exists( 'from_404_id', $input );
			if ( $has_sources === $has_log ) {
				return new \WP_Error( 'ys_mcp_rm_redirect_source_required', 'sources 與 from_404_id 要給、而且只能給其中一個。' );
			}
			if ( $has_log ) {
				$log = YSRankMath404Tools::find_log( YSPermission::int_arg( $input, 'from_404_id' ) );
				if ( is_wp_error( $log ) ) {
					return $log;
				}
				$from_404 = $log;
				// 用紀錄的原樣（還沒解碼）：normalize_source 會解碼一次，跟前台比對時一樣（避免解碼兩次）。
				$raw = [
					[
						'pattern'    => '/' . ltrim( $log['uri_raw'], '/' ),
						'comparison' => 'exact',
					],
				];
			} else {
				$raw = $input['sources'];
			}
		} else {
			$raw = array_key_exists( 'sources', $input ) ? $input['sources'] : null;
		}
		if ( null === $raw ) {
			$rm_sources = self::current_sources( $current['raw']['sources'] );
		} else {
			if ( ! is_array( $raw ) || [] === $raw ) {
				return new \WP_Error( 'ys_mcp_rm_redirect_source_required', 'sources 要是至少一個來源的陣列。' );
			}
			if ( count( $raw ) > self::MAX_SOURCES ) {
				return new \WP_Error( 'ys_mcp_rm_redirect_too_many', '一筆轉址最多 ' . self::MAX_SOURCES . ' 個來源。' );
			}
			$rm_sources = [];
			$seen       = [];
			foreach ( array_values( $raw ) as $i => $item ) {
				$one = self::normalize_source( $item, $i + 1 );
				if ( is_wp_error( $one ) ) {
					return $one;
				}
				$key = $one['comparison'] . "\n" . ( 'exact' === $one['comparison'] && $one['ignore'] ? strtolower( $one['pattern'] ) : $one['pattern'] );
				if ( ! isset( $seen[ $key ] ) ) {
					$seen[ $key ] = true;
					$rm_sources[] = $one;
				}
			}
		}
		$has_regex = false;
		foreach ( $rm_sources as $one ) {
			$has_regex = $has_regex || 'regex' === $one['comparison'];
		}

		// 目標。
		if ( in_array( $code, self::NO_TARGET, true ) ) {
			if ( array_key_exists( 'url_to', $input ) && '' !== trim( is_scalar( $input['url_to'] ) ? (string) $input['url_to'] : 'x' ) ) {
				return new \WP_Error( 'ys_mcp_rm_redirect_no_target', $code . ' 不轉址（直接回 ' . $code . ' 狀態碼），不要給 url_to。' );
			}
			$target = [
				'url'  => '',
				'type' => 'none',
				'uris' => [],
			];
		} else {
			$raw_target = array_key_exists( 'url_to', $input ) ? $input['url_to'] : ( null === $current ? null : $current['url_to'] );
			if ( ! is_string( $raw_target ) || '' === trim( $raw_target ) ) {
				return new \WP_Error( 'ys_mcp_rm_redirect_target_required', $code . ' 要給 url_to（/ 開頭的本站路徑或 https:// 開頭的完整網址）。' );
			}
			$target = self::normalize_target( $raw_target );
			if ( is_wp_error( $target ) ) {
				return $target;
			}
			if ( ! $has_regex && preg_match( '/\$\d/', $target['url'] ) ) {
				$warn[] = __( 'no_regex：目標裡有 $1 這類寫法，但沒有 regex 來源，會照字面轉到含 $1 的網址。', 'ys-mcp' );
			}
		}

		// 交給 Rank Math 清理（同 Rank Math 後台：Redirection::from）。
		$rm_input    = array_map(
			static fn( array $s ): array => [
				'pattern'    => $s['pattern'],
				'comparison' => $s['comparison'],
				'ignore'     => $s['ignore'] ? 'case' : '',
			],
			$rm_sources
		);
		$settings    = [
			'id'          => $self_id > 0 ? $self_id : '',
			'sources'     => $rm_input,
			'url_to'      => $target['url'],
			'header_code' => $code,
			'status'      => $status,
		];
		$redirection = \RankMath\Redirections\Redirection::from(
			[
				'id'          => $self_id,
				'sources'     => $rm_input,
				'url_to'      => $target['url'],
				'header_code' => $code,
				'status'      => $status,
			]
		);
		$stored      = $redirection->has_sources() ? array_values( (array) $redirection->sources ) : [];
		if ( count( $stored ) !== count( $rm_sources ) ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_source_invalid', '有來源被 Rank Math 判定無效（例如只剩網域或首頁）。請改用本站的路徑，例 /old-page。' );
		}
		// Rank Math 清理後存的要跟預期的一樣（否則前台比對的不是寫的那個）。
		foreach ( $stored as $i => $src ) {
			if ( (string) ( $src['pattern'] ?? '' ) !== $rm_sources[ $i ]['stored'] || ( $src['comparison'] ?? '' ) !== $rm_sources[ $i ]['comparison'] ) {
				return new \WP_Error(
					'ys_mcp_rm_redirect_source_invalid',
					'第 ' . ( $i + 1 ) . ' 個來源 Rank Math 會存成「' . mb_substr( self::show_pattern( $src ), 0, 120 ) . '」，跟寫的不一樣（Rank Math 會去掉 HTML 標籤、連續空白與特殊字元）'
					. ( null === $raw ? '；這筆原本的來源重存時會被改掉，請一併給 sources。' : '；請改寫這個來源。' )
				);
			}
		}

		// 轉址迴圈：目標本身符合這筆的來源（Rank Math 的 is_infinite_loop 只看 exact，這裡用它的比對函式看全部）。
		if ( 'internal' === $target['type'] ) {
			foreach ( $target['uris'] as $uri ) {
				if ( \RankMath\Redirections\DB::compare_sources( $stored, $uri ) ) {
					return new \WP_Error( 'ys_mcp_rm_redirect_loop', '目標 ' . $target['url'] . ' 本身就符合這筆的來源，會無限轉址（轉址迴圈）。請換目標或改來源。' );
				}
			}
			if ( $redirection->is_infinite_loop() ) {
				return new \WP_Error( 'ys_mcp_rm_redirect_loop', '目標等於來源，會無限轉址（Rank Math 的迴圈檢查）。' );
			}
			$other = '' !== $target['uris'][0] ? \RankMath\Redirections\DB::match_redirections( $target['uris'][0] ) : false;
			if ( is_array( $other ) && (int) ( $other['id'] ?? 0 ) !== $self_id ) {
				$next = self::normalize_target( (string) ( $other['url_to'] ?? '' ) );
				if ( ! is_wp_error( $next ) && 'internal' === $next['type'] ) {
					foreach ( $next['uris'] as $uri ) {
						if ( \RankMath\Redirections\DB::compare_sources( $stored, $uri ) ) {
							return new \WP_Error( 'ys_mcp_rm_redirect_loop', '目標又被轉址 #' . (int) $other['id'] . ' 轉回這筆的來源（' . $next['url'] . '），會無限轉址。' );
						}
					}
				}
				$warn[] = sprintf(
					/* translators: 1: 目標網址 2: 轉址編號 3: 那筆轉到的網址或狀態碼 */
					__( 'redirect_chain：目標 %1$s 本身又被轉址 #%2$s 轉到 %3$s，訪客會被轉兩次；建議直接指到最後的網址。', 'ys-mcp' ),
					$target['url'],
					(int) $other['id'],
					'' !== (string) ( $other['url_to'] ?? '' ) ? (string) $other['url_to'] : sprintf( /* translators: %s: 狀態碼 */ __( '（%s）', 'ys-mcp' ), (int) ( $other['header_code'] ?? 0 ) )
				);
			}
		}

		// 同一個來源已經有轉址（Rank Math 新增時只在整組來源一模一樣才改舊的；這裡逐個來源擋，避免兩筆搶同一個網址）。
		foreach ( $stored as $src ) {
			$dups = self::duplicates( $src, $self_id );
			if ( [] !== $dups ) {
				return new \WP_Error( 'ys_mcp_rm_redirect_duplicate', '來源「' . self::show_pattern( $src ) . '」（' . $src['comparison'] . '）已經在轉址 #' . implode( '、#', $dups ) . ' 裡了；要改請用 rankmath-redirects-update 改那一筆（或先刪掉它）。' );
			}
		}

		// 首頁（含首頁帶查詢字串：?fbclid=、?utm_*、?s=、?p= 這類，每種比對方式都拿樣本實際比一次）。
		$home_hit = false;
		foreach ( self::home_uris() as $home ) {
			foreach ( [ $home, $home . '?x=1', $home . '?s=a', $home . '?utm_source=a', $home . '?p=1' ] as $uri ) {
				if ( \RankMath\Redirections\DB::compare_sources( $stored, $uri ) ) {
					$home_hit = true;
					break 2;
				}
			}
		}
		foreach ( $stored as $src ) {
			// exact 的「?查詢字串」＝首頁帶這組參數。
			if ( 'exact' === $src['comparison'] && 0 === strpos( (string) $src['pattern'], '?' ) ) {
				$home_hit = true;
			}
		}
		if ( $home_hit ) {
			$approval[] = 'home_source';
			$warn[]     = __( 'home_source：有來源會比對到首頁（或首頁的別名網址），首頁可能被轉走。', 'ys-mcp' );
		}
		// 範圍很廣的來源（contains／start／end 的字很短）：會比對到大量網址，等於把整站轉走。
		foreach ( $stored as $src ) {
			if ( in_array( $src['comparison'], [ 'contains', 'start', 'end' ], true ) && mb_strlen( trim( (string) $src['pattern'], '/' ) ) < self::MIN_BROAD_PATTERN ) {
				$approval[] = 'broad_source';
				$warn[]     = sprintf( /* translators: 1: 來源 2: 比對方式 3: 幾個字 */ __( 'broad_source：來源「%1$s」（%2$s）不到 %3$s 個字，會比對到大量網址。', 'ys-mcp' ), self::show_pattern( $src ), $src['comparison'], self::MIN_BROAD_PATTERN );
				break;
			}
		}
		if ( 'internal' === $target['type'] && in_array( $target['uris'][0], self::home_uris(), true ) && '' === ltrim( (string) substr( $target['uris'][1], strlen( $target['uris'][0] ) ), '?' ) ) {
			$approval[] = 'home_target';
			$warn[]     = __( 'soft_404：目標是首頁。Google 會把大量轉到首頁的網址當成「軟 404」；比較好的做法是轉到內容最接近的頁面，真的沒有替代頁就用 410。', 'ys-mcp' );
		}
		if ( $has_regex ) {
			$approval[] = 'regex';
			$warn[]     = __( 'regex：Rank Math 每個前台請求都會拿 regex 來源比對一次，範圍寫太寬會把不該轉的網址也轉走。', 'ys-mcp' );
		}
		if ( 'external' === $target['type'] ) {
			$approval[] = 'external_target';
			$warn[]     = sprintf( /* translators: %s: 主機 */ __( 'external_target：目標是外部網站 %s，訪客會離開本站。', 'ys-mcp' ), $target['host'] );
		}
		foreach ( $stored as $src ) {
			if ( 'exact' !== $src['comparison'] ) {
				continue;
			}
			$post_id = url_to_postid( home_url( '/' . ltrim( (string) $src['pattern'], '/' ) ) );
			if ( $post_id > 0 && 'publish' === get_post_status( $post_id ) && 'active' === $status ) {
				$warn[] = sprintf( /* translators: 1: 來源 2: 標題 3: ID */ __( 'source_is_live：來源 %1$s 目前是已發布的「%2$s」（#%3$s），轉址生效後訪客看不到這頁。', 'ys-mcp' ), $src['pattern'], wp_strip_all_tags( get_the_title( $post_id ) ), $post_id );
			}
		}
		if ( 'inactive' === $status ) {
			$warn[] = __( 'inactive：這筆是停用狀態，前台不會轉。', 'ys-mcp' );
		}

		$expect = [
			'sources'     => self::present_sources( $stored ),
			'url_to'      => in_array( $code, self::NO_TARGET, true ) ? '' : $target['url'],
			'header_code' => $code,
			'status'      => $status,
		];
		return [
			'redirection' => $redirection,
			'settings'    => $settings,
			'expect'      => $expect,
			'target'      => $target,
			'current'     => $current,
			'raw'         => null === $current ? null : $current['raw'],
			'from_404'    => $from_404,
			'approval'    => array_values( array_unique( $approval ) ),
			'warn'        => $warn,
		];
	}

	/**
	 * 修改：找到這筆、比 hash、至少改一個欄位，再走 plan()。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function plan_update( array $input ) {
		$ready = self::ready();
		if ( true !== $ready ) {
			return $ready;
		}
		$id      = YSPermission::int_arg( $input, 'id' );
		$current = self::find( $id, true );
		if ( null === $current ) {
			return self::not_found( $id );
		}
		if ( (string) ( $input['expected_hash'] ?? '' ) !== $current['hash'] ) {
			return new \WP_Error( 'ys_mcp_rm_content_changed', 'content_changed：讀取之後被改過（或 expected_hash 不對）。請重新呼叫 rankmath-redirects-get 拿新的 hash。' );
		}
		if ( [] === array_intersect( [ 'sources', 'url_to', 'header_code', 'status' ], array_keys( $input ) ) ) {
			return new \WP_Error( 'ys_mcp_rm_nothing', '沒有要改的欄位（sources、url_to、header_code、status）。' );
		}
		return self::plan( $input, $current );
	}

	/**
	 * 刪除：每個 id 都要存在。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array{rows: array<int, array<string, mixed>>, permanent: bool}|\WP_Error
	 */
	private static function plan_delete( array $input ) {
		$ready = self::ready();
		if ( true !== $ready ) {
			return $ready;
		}
		$ids = [];
		foreach ( (array) ( $input['ids'] ?? [] ) as $raw ) {
			if ( ( is_int( $raw ) || ( is_string( $raw ) && ctype_digit( $raw ) ) ) && (int) $raw > 0 ) {
				$ids[ (int) $raw ] = true;
			}
		}
		if ( [] === $ids ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_ids', 'ids 要是轉址 ID 的陣列（rankmath-redirects-list 找）。' );
		}
		if ( count( $ids ) > self::MAX_DELETE ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_ids', '一次最多刪 ' . self::MAX_DELETE . ' 筆。' );
		}
		$permanent = true === ( $input['permanent'] ?? false );
		$rows      = [];
		$missing   = [];
		$trashed   = [];
		foreach ( array_keys( $ids ) as $id ) {
			$row = self::find( $id );
			if ( null === $row ) {
				$missing[] = $id;
				continue;
			}
			if ( ! $permanent && 'trashed' === $row['status'] ) {
				$trashed[] = $id;
			}
			$rows[ $id ] = $row;
		}
		if ( [] !== $missing ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_not_found', '找不到轉址 #' . implode( '、#', $missing ) . '（先用 rankmath-redirects-list 確認 ID）。' );
		}
		if ( [] !== $trashed ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_trashed', '#' . implode( '、#', $trashed ) . ' 已經在垃圾桶；要永久刪除請帶 permanent: true。' );
		}
		return [
			'rows'      => $rows,
			'permanent' => $permanent,
		];
	}

	/* ───────────── 來源與目標 ───────────── */

	/**
	 * 一個輸入的來源 → 交給 Rank Math 的格式（pattern、comparison、ignore）。
	 *
	 * @param mixed $item 輸入的來源。
	 * @param int   $no   第幾個（訊息用）。
	 * @return array{pattern: string, comparison: string, ignore: bool}|\WP_Error
	 */
	private static function normalize_source( $item, int $no ) {
		$label = '第 ' . $no . ' 個來源';
		if ( ! is_array( $item ) || ! is_string( $item['pattern'] ?? null ) ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_source_invalid', $label . '要是 {"pattern": "...", "comparison": "exact"} 這種格式。' );
		}
		$cmp = $item['comparison'] ?? 'exact';
		if ( ! is_string( $cmp ) || ! in_array( $cmp, self::COMPARISONS, true ) ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_source_invalid', $label . '的 comparison 只能是 ' . implode( '、', self::COMPARISONS ) . '。' );
		}
		$ignore = true === ( $item['ignore_case'] ?? false );
		if ( $ignore && 'exact' !== $cmp ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_source_invalid', $label . '：ignore_case 只對 exact 有用；regex 要不分大小寫請在開頭加 (?i)。' );
		}
		$pattern = trim( $item['pattern'] );
		if ( '' === $pattern ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_source_invalid', $label . '是空的。' );
		}
		if ( mb_strlen( $pattern ) > self::MAX_PATTERN ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_source_invalid', $label . '超過 ' . self::MAX_PATTERN . ' 字。' );
		}
		if ( 'regex' === $cmp ) {
			$why = self::regex_problem( $pattern );
			if ( '' === $why && ! self::rm_keeps( addslashes( $pattern ), 'regex' ) ) {
				$why = 'Rank Math 存 regex 時會去掉 < > 包住的部分（當成 HTML 標籤）、連續空白與不可見字元；要比對 < 或 > 請寫 \x3c、\x3e，具名群組 (?<name>…) 請改成一般括號。';
			}
			if ( '' !== $why ) {
				return new \WP_Error( 'ys_mcp_rm_regex_invalid', $label . '：' . $why );
			}
			return [
				'pattern'    => addslashes( $pattern ),
				'comparison' => 'regex',
				'ignore'     => false,
				'stored'     => addslashes( $pattern ),
			];
		}
		if ( preg_match( '/[\x00-\x1f\x7f]/', $pattern ) ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_source_invalid', $label . '不能有換行、Tab 或控制字元。' );
		}
		if ( 0 === strpos( $pattern, '//' ) ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_source_invalid', $label . '：要寫本站路徑（例 /old-page）或完整網址（https:// 開頭）。' );
		}
		if ( preg_match( '#^https?://#i', $pattern ) ) {
			$relative = self::site_relative( $pattern );
			if ( null === $relative ) {
				return new \WP_Error( 'ys_mcp_rm_redirect_source_foreign', $label . '「' . mb_substr( $pattern, 0, 120 ) . '」不是本站的網址；來源只能是本站的網址或路徑。' );
			}
			$pattern = $relative;
		} else {
			$pattern = urldecode( $pattern );
		}
		if ( preg_match( '/[\x00-\x1f\x7f]/', $pattern ) ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_source_invalid', $label . '解碼後有換行、Tab 或控制字元（例如 %0A）。' );
		}
		if ( in_array( $cmp, [ 'exact', 'start' ], true ) ) {
			$pattern = ltrim( $pattern, '/' );
		}
		if ( 0 === strpos( $pattern, '#' ) ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_source_invalid', $label . '：# 後面是錨點，瀏覽器不會送到伺服器，不能當來源。' );
		}
		if ( 'exact' === $cmp ) {
			$path    = explode( '?', $pattern, 2 );
			$pattern = rtrim( $path[0], '/' ) . ( isset( $path[1] ) ? '?' . $path[1] : '' );
			if ( '' === $pattern || ( '' === $path[0] && ! isset( $path[1] ) ) ) {
				return new \WP_Error( 'ys_mcp_rm_redirect_home_source', $label . '是首頁：Rank Math 不能把首頁本身設成 exact 來源（它會略過）。首頁要換成別頁請改 WordPress「設定 → 閱讀」。' );
			}
			if ( ! self::rm_keeps( '/' . $pattern, 'exact' ) ) {
				return new \WP_Error( 'ys_mcp_rm_redirect_source_invalid', $label . '有 < > 包住的文字或連續空白，Rank Math 存的時候會去掉，前台比對不到。' );
			}
			// 帶開頭斜線交給 Rank Math：它只去掉斜線、不再解碼一次（見 Redirection::sanitize_source_url）。
			return [
				'pattern'    => '/' . $pattern,
				'comparison' => 'exact',
				'ignore'     => $ignore,
				'stored'     => $pattern,
			];
		}
		if ( preg_match( '/[&<>"\'`]/', $pattern ) ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_source_invalid', $label . '：' . $cmp . ' 的來源不能有 & < > " \' `（Rank Math 會把它們存成 HTML 實體或去掉，前台比對不到）；需要的話改用 regex。' );
		}
		if ( '' === trim( $pattern, '/' ) ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_source_invalid', $label . '只有斜線，會比對到全站。' );
		}
		if ( ! self::rm_keeps( $pattern, $cmp ) ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_source_invalid', $label . '有連續空白或不可見字元，Rank Math 存的時候會改掉，前台比對不到。' );
		}
		return [
			'pattern'    => $pattern,
			'comparison' => $cmp,
			'ignore'     => false,
			'stored'     => $pattern,
		];
	}

	/**
	 * Rank Math 的 add_source 會不會改動這個來源（模擬 Redirection::add_source 與 sanitize_source；不改動才收）。
	 * exact 的開頭斜線由 Rank Math 去掉，這裡只看其餘部分。
	 *
	 * @param string $pass 要交給 Rank Math 的 pattern。
	 * @param string $cmp  比對方式。
	 */
	private static function rm_keeps( string $pass, string $cmp ): bool {
		if ( trim( wp_strip_all_tags( $pass, true ) ) !== $pass ) {
			return false;
		}
		if ( 'regex' === $cmp ) {
			return preg_replace( '/[^\PC\s]/u', '', $pass ) === $pass && ! preg_match( "/[\r\n\t]/", $pass );
		}
		if ( 'exact' === $cmp ) {
			return true;
		}
		return filter_var( $pass, FILTER_SANITIZE_SPECIAL_CHARS, FILTER_FLAG_STRIP_LOW | FILTER_FLAG_STRIP_BACKTICK ) === $pass;
	}

	/**
	 * 目前存的來源（資料表原樣，沒解碼）→ 交給 Rank Math 的格式，重存後要跟原樣一樣。
	 * exact 帶開頭斜線（Rank Math 只去斜線、不再解碼）；regex 原樣；contains／start／end 先解 HTML 實體（Rank Math 存時會再編碼一次，同它後台的編輯）。
	 *
	 * @param mixed $sources 資料表原樣的來源。
	 * @return array<int, array{pattern: string, comparison: string, ignore: bool, stored: string}>
	 */
	private static function current_sources( $sources ): array {
		$out = [];
		foreach ( (array) $sources as $src ) {
			if ( ! is_array( $src ) || ! isset( $src['pattern'] ) ) {
				continue;
			}
			$cmp    = in_array( $src['comparison'] ?? 'exact', self::COMPARISONS, true ) ? (string) $src['comparison'] : 'exact';
			$stored = (string) $src['pattern'];
			$pass   = $stored;
			if ( 'exact' === $cmp && '' !== $stored && '#' !== $stored[0] ) {
				$pass = '/' . $stored;
			} elseif ( in_array( $cmp, [ 'contains', 'start', 'end' ], true ) ) {
				$pass = wp_specialchars_decode( $stored, ENT_QUOTES );
			}
			$out[] = [
				'pattern'    => $pass,
				'comparison' => $cmp,
				'ignore'     => 'case' === ( $src['ignore'] ?? '' ),
				'stored'     => $stored,
			];
		}
		return $out;
	}

	/**
	 * 目標網址。
	 *
	 * @param string $raw 輸入。
	 * @return array{url: string, type: string, host: string, uris: string[]}|\WP_Error
	 */
	private static function normalize_target( string $raw ) {
		$url = trim( $raw );
		if ( '' === $url ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_target_required', '要給 url_to。' );
		}
		if ( strlen( $url ) > self::MAX_URL ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_target_invalid', 'url_to 太長（上限 ' . self::MAX_URL . ' 字元）。' );
		}
		if ( preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_target_invalid', 'url_to 不能有空白、反斜線或控制字元（空白請寫 %20）。' );
		}
		if ( 0 === strpos( $url, '//' ) ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_target_invalid', 'url_to 要寫完整網址（https:// 開頭）或 / 開頭的本站路徑，不收 // 開頭的寫法。' );
		}
		if ( '/' === $url[0] ) {
			$url = home_url( $url );
		} elseif ( ! preg_match( '#^https?://#i', $url ) ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_target_invalid', 'url_to 要是 https:// 開頭的完整網址，或 / 開頭的本站路徑（例 /new-page/）。' );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || '' === (string) ( $parts['host'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_target_invalid', 'url_to 的網址格式不對（要有網域，不能帶帳號密碼）。' );
		}
		$clean = esc_url_raw( $url, [ 'http', 'https' ] );
		if ( '' === $clean ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_target_invalid', 'url_to 的網址格式不對。' );
		}
		$host     = strtolower( (string) $parts['host'] );
		$internal = self::same_site( $parts );
		$out      = [
			'url'  => $clean,
			'type' => $internal ? 'internal' : 'external',
			'host' => $host,
			'uris' => [],
		];
		if ( $internal ) {
			$path        = self::strip_home_path( urldecode( (string) ( $parts['path'] ?? '/' ) ) );
			$uri         = trim( (string) $path, '/' );
			$out['uris'] = [ $uri, isset( $parts['query'] ) ? $uri . '?' . urldecode( (string) $parts['query'] ) : $uri ];
		}
		return $out;
	}

	/**
	 * 本站網址 → Rank Math 比對用的相對網址（解碼、去掉網站子目錄與開頭斜線，帶查詢字串）；不是本站的回 null。
	 *
	 * @param string $url 網址。
	 */
	public static function site_relative( string $url ): ?string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) || ! self::same_site( $parts ) ) {
			return null;
		}
		$path = self::strip_home_path( urldecode( (string) ( $parts['path'] ?? '/' ) ) );
		if ( null === $path ) {
			return null;
		}
		$path = ltrim( $path, '/' );
		return isset( $parts['query'] ) ? $path . '?' . urldecode( (string) $parts['query'] ) : $path;
	}

	/**
	 * 主機是不是本站（www. 有沒有都算；有寫連接埠就要一樣）。
	 *
	 * @param array<string, mixed> $parts wp_parse_url 的結果。
	 */
	private static function same_site( array $parts ): bool {
		$home = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $home ) ) {
			return false;
		}
		$a = strtolower( (string) ( $parts['host'] ?? '' ) );
		$b = strtolower( (string) ( $home['host'] ?? '' ) );
		if ( '' === $a || ( $a !== $b && 'www.' . $a !== $b && $a !== 'www.' . $b ) ) {
			return false;
		}
		if ( isset( $parts['port'] ) ) {
			$default = 'https' === strtolower( (string) ( $parts['scheme'] ?? 'https' ) ) ? 443 : 80;
			$mine    = (int) ( $home['port'] ?? ( 'https' === strtolower( (string) ( $home['scheme'] ?? 'https' ) ) ? 443 : 80 ) );
			return (int) $parts['port'] === $mine || ( ! isset( $home['port'] ) && (int) $parts['port'] === $default );
		}
		return true;
	}

	/**
	 * 去掉網站子目錄（WordPress 裝在子目錄時）；不在網站路徑底下回 null。
	 *
	 * @param string $path 解碼過的路徑。
	 */
	private static function strip_home_path( string $path ): ?string {
		$base = rtrim( urldecode( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ), '/' );
		if ( '' === $base ) {
			return $path;
		}
		if ( $path === $base ) {
			return '';
		}
		return 0 === strpos( $path, $base . '/' ) ? substr( $path, strlen( $base ) ) : null;
	}

	/**
	 * 首頁（與首頁的別名網址）在 Rank Math 比對時的樣子。
	 *
	 * @return string[]
	 */
	private static function home_uris(): array {
		$out = [ '', 'index.php' ];
		if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) > 0 ) {
			$uri = get_page_uri( (int) get_option( 'page_on_front' ) );
			if ( is_string( $uri ) && '' !== $uri ) {
				$out[] = urldecode( trim( $uri, '/' ) );
			}
		}
		return $out;
	}

	/**
	 * regex 有沒有問題（空字串＝沒問題）：控制字元、@、語法（寫的與 Rank Math 存的兩種都要能編譯）、對長網址會不會超過回溯上限。
	 *
	 * @param string $regex 寫的 regex（不含分隔符號）。
	 */
	private static function regex_problem( string $regex ): string {
		if ( preg_match( '/[\x00-\x1f\x7f]/', $regex ) ) {
			return 'regex 不能有換行、Tab 或控制字元。';
		}
		if ( false !== strpos( $regex, '@' ) ) {
			return 'regex 不能含 @（Rank Math 用 @ 當分隔符號）；要比對 @ 請寫 \x40。';
		}
		foreach ( [ $regex, addslashes( $regex ) ] as $candidate ) {
			$run = self::quiet_match( '@' . $candidate . '@', '' );
			if ( false === $run['result'] ) {
				return 'regex 語法錯誤' . ( '' !== $run['message'] ? '（' . $run['message'] . '）' : '' ) . '。只寫規則本身，不要加 / 或 # 這類分隔符號。';
			}
		}
		foreach ( [ str_repeat( 'a', 3000 ) . '!', str_repeat( 'ab/', 1000 ) . '!', str_repeat( '-a', 1500 ) . '?', str_repeat( '1', 3000 ) . 'x', str_repeat( '1-', 1500 ) . 'x', str_repeat( 'a.', 1500 ) . '!', str_repeat( 'a_', 1500 ) . '!', str_repeat( '%20', 1000 ) . '!', str_repeat( 'a/', 1500 ) . '?' ] as $probe ) {
			$run = self::quiet_match( '@' . $regex . '@', $probe );
			if ( false === $run['result'] ) {
				return 'regex 太容易拖慢網站（對長網址比對時超過 PCRE 的回溯上限）；請改寫，避免 (a+)+ 這種巢狀重複。';
			}
		}
		return '';
	}

	/**
	 * 跑 preg_match 但不讓警告印出來（語法錯的 regex 會發 E_WARNING）。
	 *
	 * @param string $pattern 含分隔符號的 regex。
	 * @param string $subject 字串。
	 * @return array{result: int|false, message: string}
	 */
	private static function quiet_match( string $pattern, string $subject ): array {
		$message = '';
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- 只為了不讓錯的 regex 印警告，馬上還原
			static function ( int $no, string $str ) use ( &$message ): bool {
				unset( $no );
				$message = (string) preg_replace( '/^preg_match\(\):\s*/', '', $str );
				return true;
			}
		);
		try {
			$result = preg_match( $pattern, $subject );
		} finally {
			restore_error_handler();
		}
		return [
			'result'  => $result,
			'message' => $message,
		];
	}

	/**
	 * 其他轉址（不含垃圾桶與自己）有沒有用到同一個來源。
	 *
	 * @param array<string, mixed> $src     Rank Math 清理後的來源。
	 * @param int                  $self_id 自己（修改時）。
	 * @return int[]
	 */
	private static function duplicates( array $src, int $self_id ): array {
		$pattern = (string) ( $src['pattern'] ?? '' );
		if ( '' === $pattern ) {
			return [];
		}
		$found = \RankMath\Redirections\DB::get_redirections(
			[
				'search'  => $pattern,
				'status'  => 'any',
				'limit'   => 200,
				'paged'   => 1,
				'orderby' => 'id',
				'order'   => 'ASC',
			]
		);
		$ids   = [];
		$fold  = 'exact' === $src['comparison'] && 'case' === ( $src['ignore'] ?? '' );
		foreach ( (array) ( $found['redirections'] ?? [] ) as $row ) {
			if ( ! is_array( $row ) || (int) $row['id'] === $self_id ) {
				continue;
			}
			foreach ( (array) maybe_unserialize( $row['sources'] ) as $other ) {
				if ( ! is_array( $other ) || ( $other['comparison'] ?? '' ) !== $src['comparison'] ) {
					continue;
				}
				$a = (string) ( $other['pattern'] ?? '' );
				$b = $pattern;
				if ( 'exact' === $src['comparison'] ) {
					$a = trim( $a, '/' );
					$b = trim( $b, '/' );
					if ( $fold || 'case' === ( $other['ignore'] ?? '' ) ) {
						$a = strtolower( $a );
						$b = strtolower( $b );
					}
				}
				if ( $a === $b ) {
					$ids[] = (int) $row['id'];
					break;
				}
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/* ───────────── 讀取與輸出 ───────────── */

	/**
	 * Rank Math 的模組、程式與資料表都在。
	 *
	 * @return true|\WP_Error
	 */
	public static function ready() {
		if ( ! class_exists( '\RankMath\Redirections\DB' ) || ! class_exists( '\RankMath\Redirections\Redirection' ) ) {
			return new \WP_Error( 'ys_mcp_rm_redirect_unavailable', '這個版本的 Rank Math 沒有轉址模組的程式。' );
		}
		if ( ! YSRankMathPack::module_active( 'redirections' ) ) {
			return new \WP_Error( 'ys_mcp_rm_module_off', 'Rank Math 的 Redirections（轉址）模組沒有開。' );
		}
		if ( ! self::table_exists( self::TABLE ) ) {
			return new \WP_Error( 'ys_mcp_rm_table_missing', 'Rank Math 的轉址資料表不存在（模組可能不是從 Rank Math 後台開的）。請到 Rank Math → 儀表板 → 模組，把 Redirections 關掉再打開（Rank Math 會建資料表），再重試。' );
		}
		return true;
	}

	/**
	 * Rank Math 的資料表在不在（存在的記住；不存在的下一次再查，管理員可能剛重開模組）。
	 *
	 * @param string $table 不含前綴的表名。
	 */
	public static function table_exists( string $table ): bool {
		if ( isset( self::$tables[ $table ] ) ) {
			return true;
		}
		if ( class_exists( '\RankMath\Helpers\DB' ) && method_exists( '\RankMath\Helpers\DB', 'check_table_exists' ) ) {
			$exists = (bool) \RankMath\Helpers\DB::check_table_exists( $table );
		} else {
			global $wpdb;
			$name   = $wpdb->prefix . $table;
			$exists = $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		if ( $exists ) {
			self::$tables[ $table ] = true;
		}
		return $exists;
	}

	/**
	 * 讀一筆（含垃圾桶）；$with_raw 另附 DB 原樣（還原與沿用來源用）。
	 *
	 * @param int  $id       ID。
	 * @param bool $with_raw 附原樣。
	 * @return array<string, mixed>|null
	 */
	private static function find( int $id, bool $with_raw = false ): ?array {
		if ( $id <= 0 ) {
			return null;
		}
		$row = \RankMath\Redirections\DB::get_redirection_by_id( $id );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$out = self::present( $row );
		if ( $with_raw ) {
			$raw = self::raw_row( $id );
			if ( null === $raw ) {
				return null;
			}
			$out['raw'] = $raw;
		}
		return $out;
	}

	/**
	 * 資料表原樣（來源沒解 HTML 實體、含 updated），沿用來源與失敗還原用。
	 * Rank Math 的 get_redirection_by_id 會解碼來源，沒有讀原樣的 API，所以這裡直接讀它自己的資料表（只讀一列）。
	 *
	 * @param int $id ID。
	 * @return array{id: int, sources: array<int, mixed>, url_to: string, header_code: int, status: string, updated: string}|null
	 */
	private static function raw_row( int $id ): ?array {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE;
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT id, sources, url_to, header_code, status, updated FROM ' . $table . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Rank Math 自己的資料表，表名是固定字串
		if ( ! is_array( $row ) ) {
			return null;
		}
		$sources = maybe_unserialize( (string) $row['sources'] );
		return [
			'id'          => (int) $row['id'],
			'sources'     => is_array( $sources ) ? $sources : [],
			'url_to'      => (string) $row['url_to'],
			'header_code' => (int) $row['header_code'],
			'status'      => (string) $row['status'],
			'updated'     => (string) $row['updated'],
		];
	}

	/**
	 * DB 的一列 → 輸出格式（附 hash）。
	 *
	 * @param array<string, mixed> $row DB 的一列（sources 可以是序列化字串或陣列）。
	 * @return array<string, mixed>
	 */
	private static function present( array $row ): array {
		$sources = $row['sources'] ?? [];
		if ( is_string( $sources ) ) {
			$sources = maybe_unserialize( $sources );
		}
		$url_to = (string) ( $row['url_to'] ?? '' );
		$out    = [
			'id'            => (int) ( $row['id'] ?? 0 ),
			'sources'       => self::present_sources( is_array( $sources ) ? $sources : [] ),
			'url_to'        => $url_to,
			'target_type'   => '' === $url_to ? 'none' : ( self::is_external( $url_to ) ? 'external' : 'internal' ),
			'header_code'   => (int) ( $row['header_code'] ?? 0 ),
			'status'        => (string) ( $row['status'] ?? '' ),
			'hits'          => (int) ( $row['hits'] ?? 0 ),
			'created'       => self::date( $row['created'] ?? '' ),
			'updated'       => self::date( $row['updated'] ?? '' ),
			'last_accessed' => self::date( $row['last_accessed'] ?? '' ),
		];
		$out['hash'] = self::hash( $out );
		return $out;
	}

	/**
	 * 來源 → 輸出格式（regex 回前台實際比對的樣子；exact 附前台網址）。
	 *
	 * @param array<int, mixed> $sources Rank Math 的來源。
	 * @return array<int, array<string, mixed>>
	 */
	private static function present_sources( array $sources ): array {
		$out = [];
		foreach ( $sources as $src ) {
			if ( ! is_array( $src ) ) {
				continue;
			}
			$cmp     = (string) ( $src['comparison'] ?? 'exact' );
			$pattern = wp_specialchars_decode( (string) ( $src['pattern'] ?? '' ) );
			$item    = [
				'pattern'     => 'regex' === $cmp ? stripslashes( $pattern ) : $pattern,
				'comparison'  => $cmp,
				'ignore_case' => 'case' === ( $src['ignore'] ?? '' ),
			];
			if ( 'exact' === $cmp && '' !== $pattern && '#' !== $pattern[0] ) {
				$item['url'] = home_url( '/' . ltrim( $pattern, '/' ) );
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * 讀回的跟要寫的一樣嗎。
	 *
	 * @param array<string, mixed> $row    讀回（present 格式）。
	 * @param array<string, mixed> $expect 要寫的。
	 */
	private static function same( array $row, array $expect ): bool {
		foreach ( $expect as $field => $value ) {
			if ( $row[ $field ] !== $value ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * 修改失敗時寫回原值（經 Rank Math 的 DB::update，會清該筆快取；updated 也寫回，hash 跟改之前一樣）。
	 *
	 * @param array<string, mixed>|null $raw raw_row() 的結果。
	 */
	private static function restore( ?array $raw ): void {
		if ( null === $raw ) {
			return;
		}
		\RankMath\Redirections\DB::update( $raw );
	}

	/**
	 * hash（不含 hits、last_accessed：前台每次轉址都會變）。
	 *
	 * @param array<string, mixed> $out present 格式。
	 */
	private static function hash( array $out ): string {
		return md5( (string) wp_json_encode( [ $out['sources'], $out['url_to'], $out['header_code'], $out['status'], $out['updated'] ] ) );
	}

	/**
	 * 是不是外部網址。
	 *
	 * @param string $url 網址。
	 */
	private static function is_external( string $url ): bool {
		$parts = wp_parse_url( $url );
		return is_array( $parts ) && isset( $parts['host'] ) && ! self::same_site( $parts );
	}

	/**
	 * 日期（Rank Math 沒值時存 0000-00-00 00:00:00 → 空字串）。
	 *
	 * @param mixed $value 值。
	 */
	private static function date( $value ): string {
		$value = is_scalar( $value ) ? (string) $value : '';
		return 0 === strpos( $value, '0000-00-00' ) ? '' : $value;
	}

	/**
	 * 找不到。
	 *
	 * @param int $id ID。
	 */
	private static function not_found( int $id ): \WP_Error {
		return new \WP_Error( 'ys_mcp_rm_redirect_not_found', '找不到轉址 #' . $id . '（先用 rankmath-redirects-list 找 ID）。' );
	}

	/* ───────────── 預覽 ───────────── */

	/**
	 * 新增、修改的核准單預覽。
	 *
	 * @param array<string, mixed>|\WP_Error $plan  plan() 的結果。
	 * @param string                         $title 動作。
	 * @return array<string, mixed>
	 */
	private static function preview_plan( $plan, string $title ): array {
		if ( is_wp_error( $plan ) ) {
			return [
				'summary'  => sprintf( /* translators: %s: 動作 */ __( '%s（輸入有誤，執行時會被拒絕）', 'ys-mcp' ), $title ),
				'rows'     => [],
				'warnings' => [ $plan->get_error_message() ],
			];
		}
		$current = $plan['current'];
		$expect  = $plan['expect'];
		$rows    = [];
		$show    = [
			'sources'     => static fn( $v ): string => implode( "\n", array_map( [ self::class, 'show_source' ], (array) $v ) ),
			'url_to'      => static fn( $v ): string => '' === (string) $v ? __( '（不轉址）', 'ys-mcp' ) : (string) $v,
			'header_code' => static fn( $v ): string => (string) $v,
			'status'      => static fn( $v ): string => (string) $v,
		];
		$labels  = [
			'sources'     => __( '來源', 'ys-mcp' ),
			'url_to'      => __( '目標', 'ys-mcp' ),
			'header_code' => __( '類型', 'ys-mcp' ),
			'status'      => __( '狀態', 'ys-mcp' ),
		];
		foreach ( $labels as $field => $label ) {
			$after = $show[ $field ]( $expect[ $field ] );
			if ( null === $current ) {
				$rows[] = [
					'label' => $label,
					'value' => $after,
					'tone'  => self::row_tone( $field, $plan ),
				];
				continue;
			}
			$before = $show[ $field ]( $current[ $field ] );
			if ( $before !== $after ) {
				$rows[] = [
					'label' => $label,
					'value' => $before . ' → ' . $after,
					'tone'  => self::row_tone( $field, $plan ),
				];
			}
		}
		if ( 'external' === $plan['target']['type'] ) {
			$rows[] = [
				'label' => __( '目標網站', 'ys-mcp' ),
				'value' => sprintf( /* translators: %s: 主機 */ __( '外部：%s', 'ys-mcp' ), $plan['target']['host'] ),
				'tone'  => 'warning',
			];
		}
		if ( null !== $plan['from_404'] ) {
			$rows[] = [
				'label' => __( '來自 404 紀錄', 'ys-mcp' ),
				'value' => sprintf( /* translators: 1: 紀錄編號 2: 網址 3: 次數 */ __( '#%1$s：%2$s（%3$s 次）', 'ys-mcp' ), $plan['from_404']['id'], $plan['from_404']['uri'], $plan['from_404']['hits'] ),
			];
		}
		$reasons = [
			'regex'       => __( 'regex 來源', 'ys-mcp' ),
			'home_source' => __( '來源會比對到首頁', 'ys-mcp' ),
			'home_target' => __( '目標是首頁', 'ys-mcp' ),
			'broad_source'    => __( '來源範圍很廣', 'ys-mcp' ),
			'external_target' => __( '目標是外部網站', 'ys-mcp' ),
		];
		$why     = array_map( static fn( string $k ): string => $reasons[ $k ] ?? $k, $plan['approval'] );
		$summary = sprintf( /* translators: 1: 動作 2: 來源 */ __( '%1$s：%2$s', 'ys-mcp' ), $title, implode( __( '、', 'ys-mcp' ), array_map( [ self::class, 'show_source' ], $expect['sources'] ) ) );
		$summary = mb_substr( $summary, 0, YSApprovalPreview::room( 150 ) ) . ' → ' . ( '' === $expect['url_to'] ? (string) $expect['header_code'] : $expect['url_to'] );
		return [
			'summary'  => $summary,
			'rows'     => array_map( static fn( array $row ): array => array_filter( $row, static fn( $v ) => null !== $v ), $rows ),
			'warnings' => array_merge( [] !== $why ? [ sprintf( /* translators: %s: 原因清單 */ __( '要核准的原因：%s。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $why ) ) ] : [], $plan['warn'] ),
		];
	}

	/**
	 * 預覽列的顏色。
	 *
	 * @param string               $field 欄位。
	 * @param array<string, mixed> $plan  plan。
	 */
	private static function row_tone( string $field, array $plan ): ?string {
		if ( 'sources' === $field && ( in_array( 'regex', $plan['approval'], true ) || in_array( 'home_source', $plan['approval'], true ) || in_array( 'broad_source', $plan['approval'], true ) ) ) {
			return 'danger';
		}
		if ( 'url_to' === $field && ( in_array( 'home_target', $plan['approval'], true ) || 'external' === $plan['target']['type'] ) ) {
			return 'warning';
		}
		return null;
	}

	/**
	 * 一個來源的文字（輸出格式）。
	 *
	 * @param mixed $src 來源。
	 */
	public static function show_source( $src ): string {
		if ( ! is_array( $src ) ) {
			return '';
		}
		return sprintf( ! empty( $src['ignore_case'] ) ? /* translators: 1: 比對方式 2: 來源 */ __( '%1$s：%2$s（不分大小寫）', 'ys-mcp' ) : /* translators: 1: 比對方式 2: 來源 */ __( '%1$s：%2$s', 'ys-mcp' ), (string) ( $src['comparison'] ?? 'exact' ), (string) ( $src['pattern'] ?? '' ) );
	}

	/**
	 * Rank Math 存的來源 → 給人看的 pattern（regex 去掉 Rank Math 存時多的斜線）。
	 *
	 * @param array<string, mixed> $src 來源。
	 */
	private static function show_pattern( array $src ): string {
		$pattern = (string) ( $src['pattern'] ?? '' );
		return 'regex' === ( $src['comparison'] ?? '' ) ? stripslashes( $pattern ) : $pattern;
	}

	/**
	 * 一筆轉址的一行說明。
	 *
	 * @param array<string, mixed> $row present 格式。
	 */
	private static function describe( array $row ): string {
		$from = implode( __( '、', 'ys-mcp' ), array_map( [ self::class, 'show_source' ], (array) $row['sources'] ) );
		return $from . ' → ' . ( '' === $row['url_to'] ? sprintf( /* translators: %s: 狀態碼 */ __( '（%s）', 'ys-mcp' ), $row['header_code'] ) : sprintf( /* translators: 1: 目標網址 2: 狀態碼 */ __( '%1$s（%2$s）', 'ys-mcp' ), $row['url_to'], $row['header_code'] ) );
	}
}
