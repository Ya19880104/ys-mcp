<?php
/**
 * rankmath 工具包（規格 §4）
 *
 * 讀：post-seo-get、post-schema-get、term-seo-get、social-get；寫：post-seo-update、post-schema-update、term-seo-update（改 robots／canonical 一律核准）、social-update（1.2.5）；
 * 破壞性：post-indexing-update。
 * 兩個 schema 工具只在 Rank Math 的「Schema（rich-snippet）」模組開著時註冊。
 *
 * @package YangSheep\MCP\Tools\RankMath
 */

namespace YangSheep\MCP\Tools\RankMath;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSAbstractPack;

defined( 'ABSPATH' ) || exit;

final class YSRankMathPack extends YSAbstractPack {

	public function slug(): string {
		return 'rankmath';
	}

	public function label(): string {
		return 'Rank Math SEO';
	}

	public function description(): string {
		return 'Rank Math：讀寫文章與分類項目的 SEO 標題、描述、焦點關鍵字、結構化資料、社群分享（Facebook、X）、麵包屑標題、主要分類、robots 與 canonical。';
	}

	public function dependency(): bool {
		return defined( 'RANK_MATH_VERSION' );
	}

	public function guides(): array {
		return [ 'rankmath', 'rankmath-settings', 'rankmath-redirects' ];
	}

	public function guide_meta(): array {
		return [
			'rankmath'           => [ 'Rank Math SEO', '文章、分類項目、作者頁的 SEO 標題與描述、焦點關鍵字、社群分享、主要分類、robots、canonical、結構化資料。' ],
			'rankmath-settings'  => [ 'Rank Math 全站設定', '首頁與各類型模板、知識圖譜與在地商家、麵包屑、圖片 SEO、網站驗證、robots.txt、llms.txt、網站地圖、模組開關（一律核准）。' ],
			'rankmath-redirects' => [ 'Rank Math 轉址與 404', '轉址的新增、修改、刪除，404 紀錄，從 404 建轉址，IndexNow 送出。' ],
		];
	}

	/**
	 * Rank Math 模組有沒有開。直接讀 option：Helper::is_module_active() 要等 Rank Math 的模組管理器建好才準。
	 *
	 * @param string $module 模組代稱（rich-snippet、sitemap…）。
	 */
	public static function module_active( string $module ): bool {
		$modules = get_option( 'rank_math_modules' );
		return is_array( $modules ) && in_array( $module, $modules, true );
	}

	public function abilities(): array {
		$post_id = [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '文章、頁面或公開自訂類型的 ID。',
		];
		$hash    = [
			'type'        => 'string',
			'description' => '讀取工具回傳的 hash（樂觀鎖：讀取後被改過就拒絕寫入）。',
		];
		$taxonomy = [
			'type'        => 'string',
			'maxLength'   => 32,
			'description' => '分類法（category、post_tag、product_cat…，以及 Rank Math 會顯示 SEO 欄位的自訂分類法）。',
		];
		$term_id  = [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '分類項目 ID（terms-list）。',
		];

		$tools = [
			'post-seo-get'         => [
				'label'        => '讀取 SEO 設定',
				'description'  => '讀一篇的 Rank Math 標題、描述、焦點關鍵字、canonical、robots、麵包屑標題、基石內容（pillar_content）、主要分類（primary_terms：Rank Math 編輯畫面可選的每個分類法的主要項目與這篇掛的項目；used_by_rank_math＝Rank Math 麵包屑與網址用的那個），各自標示來源（meta＝這篇自訂、template＝全站模板、default＝預設），附模板原文、展開後的文字與寫入要用的 hash。seo_score 是 Rank Math 編輯畫面算的 SEO 分數（0–100，唯讀；沒算過＝null；用 MCP 改了內容不會重算）。社群分享欄位用 rankmath-social-get。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'post_id' => $post_id ],
					'required'             => [ 'post_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSRankMathTools::class, 'seo_get' ],
				'permission'   => [ YSRankMathTools::class, 'can_read' ],
			],
			'post-seo-update'      => [
				'label'        => '修改 SEO 標題與描述',
				'description'  => '改一篇的 SEO 標題（≤120 字，可含 Rank Math 變數如 %title% %sep% %sitename%）、描述（≤320 字）、焦點關鍵字（最多 ' . YSRankMathTools::max_keywords() . ' 個，第一個是主關鍵字）、麵包屑標題（≤120 字）、基石內容（true／false）、主要分類（primary_terms {分類法: 項目 ID}，項目要已掛在這篇，0＝清除）。想回到全站模板用 reset，不要把展開後的文字寫回去。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'        => $post_id,
						'title'          => [ 'type' => 'string', 'description' => 'SEO 標題。' ],
						'description'    => [ 'type' => 'string', 'description' => 'meta 描述。' ],
						'focus_keywords' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'maxItems' => YSRankMathTools::max_keywords(), 'description' => '焦點關鍵字（第一個是主關鍵字）。' ],
						'breadcrumb_title' => [ 'type' => 'string', 'maxLength' => 1000, 'description' => '麵包屑顯示的名稱（沒設＝文章標題）。' ],
						'pillar_content' => [ 'type' => 'boolean', 'description' => '是否標為基石內容（Rank Math 內部連結建議會優先推薦）。' ],
						'primary_terms'  => [
							'type'                 => 'object',
							'additionalProperties' => [ 'type' => 'integer', 'minimum' => 0 ],
							'description'          => '主要分類 {分類法: 項目 ID}，例 {"category": 12}、{"product_cat": 30}；分類法要是 post-seo-get 的 primary_terms 列出的；項目要已經掛在這篇；0＝清除。影響麵包屑（與網址含分類時的網址）。',
						],
						'reset'          => [
							'type'        => 'array',
							'items'       => [ 'type' => 'string', 'enum' => YSRankMathTools::SEO_RESETTABLE ],
							'description' => '清掉這些欄位，回到全站模板或預設。',
						],
						'expected_hash'  => $hash,
					],
					'required'             => [ 'post_id', 'expected_hash' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSRankMathTools::class, 'seo_update' ],
				'permission'   => [ YSRankMathTools::class, 'can_update_seo' ],
			],
			'post-indexing-update' => [
				'label'        => '修改索引設定（robots、canonical）',
				'description'  => '改一篇的 robots（index／noindex、follow／nofollow，可加 noarchive、noimageindex、nosnippet；[] 回到全站設定）、canonical（只能是本站網址；空字串清除）、advanced_robots。noindex 會讓頁面從搜尋引擎消失，首頁不能設 noindex。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'         => $post_id,
						'robots'          => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'maxItems' => 7 ],
						'canonical_url'   => [ 'type' => 'string', 'description' => '本站網址；空字串＝清除。' ],
						'advanced_robots' => [
							'type'                 => 'object',
							'properties'           => [
								'max-snippet'       => [ 'type' => 'integer', 'minimum' => -1 ],
								'max-video-preview' => [ 'type' => 'integer', 'minimum' => -1 ],
								'max-image-preview' => [ 'type' => 'string', 'enum' => [ 'none', 'standard', 'large' ] ],
							],
							'additionalProperties' => false,
						],
						'expected_hash'   => $hash,
					],
					'required'             => [ 'post_id', 'expected_hash' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSRankMathTools::class, 'indexing_update' ],
				'permission'   => [ YSRankMathTools::class, 'can_update_indexing' ],
				'validate'     => [ YSRankMathTools::class, 'validate_indexing' ],
			],
			// 分類項目（term）的 SEO（0.2.0-beta.3）。
			'term-seo-get'         => [
				'label'        => '讀取分類項目的 SEO 設定',
				'description'  => '讀一個分類項目（分類、標籤、商品分類，以及 Rank Math 會顯示 SEO 欄位的自訂分類法）的 Rank Math 標題、描述、焦點關鍵字、canonical、robots、advanced_robots、麵包屑標題，各自標示來源（meta＝這個項目自訂、template＝分類法模板、default＝全站），附模板原文、展開後的文字與寫入要用的 hash。rank_math_metabox=false 表示 Rank Math 後台沒顯示這個分類法的 SEO 欄位（值前台照樣會用）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'taxonomy' => $taxonomy,
						'term_id'  => $term_id,
					],
					'required'             => [ 'taxonomy', 'term_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSRankMathTermTools::class, 'get' ],
				'permission'   => [ YSRankMathTermTools::class, 'can_read' ],
			],
			'term-seo-update'      => [
				'label'        => '修改分類項目的 SEO 設定',
				'description'  => '改一個分類項目的 SEO 標題（≤120 字，可含 Rank Math 變數）、描述（≤320 字）、焦點關鍵字（最多 ' . YSRankMathTools::max_keywords() . ' 個）、麵包屑標題（≤120 字）、robots（index／noindex、follow／nofollow，可加 noarchive、noimageindex、nosnippet）、advanced_robots（max-snippet、max-video-preview、max-image-preview）、canonical（只能是本站網址）。reset 清掉欄位回到分類法模板或全站設定。改 robots、advanced_robots 或 canonical 一律要網站管理員核准；要帶 rankmath-term-seo-get 的 hash。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'taxonomy'       => $taxonomy,
						'term_id'        => $term_id,
						'title'          => [ 'type' => 'string', 'maxLength' => 1000, 'description' => 'SEO 標題。' ],
						'description'    => [ 'type' => 'string', 'maxLength' => 3000, 'description' => 'meta 描述。' ],
						'focus_keywords' => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'maxLength' => 200 ], 'maxItems' => YSRankMathTools::max_keywords(), 'description' => '焦點關鍵字（第一個是主關鍵字）。' ],
						'robots'         => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'enum' => [ 'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'noimageindex', 'nosnippet' ] ], 'maxItems' => 7, 'description' => 'robots 值；要回到模板請用 reset。' ],
						'canonical_url'  => [ 'type' => 'string', 'maxLength' => 2000, 'description' => '本站網址；要清掉請用 reset。' ],
						'breadcrumb_title' => [ 'type' => 'string', 'maxLength' => 1000, 'description' => '麵包屑顯示的名稱（沒設＝項目名稱）。' ],
						'advanced_robots' => [
							'type'                 => 'object',
							'properties'           => [
								'max-snippet'       => [ 'type' => 'integer', 'minimum' => -1, 'description' => '搜尋結果摘要最多幾個字元；-1＝不限、0＝不顯示。' ],
								'max-video-preview' => [ 'type' => 'integer', 'minimum' => -1, 'description' => '影片預覽最多幾秒；-1＝不限。' ],
								'max-image-preview' => [ 'type' => 'string', 'enum' => [ 'none', 'standard', 'large' ], 'description' => '圖片預覽大小。' ],
							],
							'additionalProperties' => false,
							'minProperties'        => 1,
							'description'          => '進階 robots；只送要設的鍵；要回到分類法模板或全站設定請用 reset。',
						],
						'reset'          => [
							'type'        => 'array',
							'items'       => [ 'type' => 'string', 'enum' => YSRankMathTermTools::WRITABLE ],
							'maxItems'    => 7,
							'description' => '清掉這些欄位，回到分類法模板或全站設定。',
						],
						'expected_hash'  => $hash,
					],
					'required'             => [ 'taxonomy', 'term_id', 'expected_hash' ],
					'additionalProperties' => false,
				],
				'execute'       => [ YSRankMathTermTools::class, 'update' ],
				'permission'    => [ YSRankMathTermTools::class, 'can_update' ],
				'validate'      => [ YSRankMathTermTools::class, 'validate' ],
				'preview'       => [ YSRankMathTermTools::class, 'preview' ],
				'approval_when' => [ YSRankMathTermTools::class, 'approval_when' ],
			],
			// 社群分享（1.2.5）：文章或分類項目擇一。
			'social-get'           => [
				'label'        => '讀取社群分享設定',
				'description'  => '讀一篇文章（post_id）、一個分類項目（taxonomy＋term_id）或一位作者的作者彙整頁（user_id）的 Rank Math 社群分享設定：Facebook 的標題、描述、圖片，X（Twitter）是否沿用 Facebook、自己的標題、描述、圖片與卡片類型（只有文章）。沒設的欄位標 source=default 並說明前台改用什麼。回傳 hash 給 social-update 用。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'  => $post_id,
						'taxonomy' => $taxonomy,
						'term_id'  => $term_id,
						'user_id'  => [ 'type' => 'integer', 'minimum' => 1, 'description' => '作者（使用者）ID：讀這位作者的作者彙整頁。' ],
					],
					'additionalProperties' => false,
				],
				'execute'      => [ YSRankMathSocialTools::class, 'get' ],
				'permission'   => [ YSRankMathSocialTools::class, 'can_read' ],
			],
			'social-update'        => [
				'label'        => '修改社群分享設定',
				'description'  => '改一篇文章（post_id）、一個分類項目（taxonomy＋term_id）或一位作者的作者彙整頁（user_id）的 Facebook 標題（≤200 字）、描述（≤500 字）、圖片（媒體 ID），X 是否沿用 Facebook（twitter_use_facebook，沒設＝沿用）、X 標題、描述、圖片，文章另可改 X 卡片類型（summary、summary_large_image）。純文字，可含 Rank Math 變數。reset 清掉欄位回到預設。要帶 rankmath-social-get 的 hash。作者頁在 Rank Math 作者彙整關著時不能改。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'              => $post_id,
						'taxonomy'             => $taxonomy,
						'term_id'              => $term_id,
						'user_id'              => [ 'type' => 'integer', 'minimum' => 1, 'description' => '作者（使用者）ID：改這位作者的作者彙整頁。' ],
						'facebook_title'       => [ 'type' => 'string', 'maxLength' => 1000 ],
						'facebook_description' => [ 'type' => 'string', 'maxLength' => 3000 ],
						'facebook_image_id'    => [ 'type' => 'integer', 'minimum' => 1, 'description' => '媒體庫圖片 ID（建議 1200×630）。' ],
						'twitter_use_facebook' => [ 'type' => 'boolean', 'description' => 'X 沿用 Facebook 的標題、描述、圖片；要 X 用自己的值請設 false。' ],
						'twitter_title'        => [ 'type' => 'string', 'maxLength' => 1000 ],
						'twitter_description'  => [ 'type' => 'string', 'maxLength' => 3000 ],
						'twitter_image_id'     => [ 'type' => 'integer', 'minimum' => 1 ],
						'twitter_card_type'    => [ 'type' => 'string', 'enum' => YSRankMathSocialTools::CARD_TYPES, 'description' => '只有文章。' ],
						'reset'                => [
							'type'        => 'array',
							'items'       => [ 'type' => 'string', 'enum' => YSRankMathSocialTools::RESETTABLE ],
							'maxItems'    => 8,
							'description' => '清掉這些欄位，回到預設。',
						],
						'expected_hash'        => $hash,
					],
					'required'             => [ 'expected_hash' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSRankMathSocialTools::class, 'update' ],
				'permission'   => [ YSRankMathSocialTools::class, 'can_update' ],
			],
		];
		$tools = array_merge( $tools, YSRankMathSettingsTools::definitions() );

		if ( self::module_active( 'rich-snippet' ) ) {
			$tools['post-schema-get']    = [
				'label'        => '讀取結構化資料',
				'description'  => '讀一篇的 Rank Math 結構化資料（schema）：每筆的 meta_id、類型、是否主要、欄位摘要；raw=true 回完整內容。blocks 列出內容裡會產生結構化資料的 Rank Math 區塊（FAQ、HowTo；唯讀，改內容用區塊工具）。回傳 hash 給 post-schema-update、post-schema-delete 用。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id' => $post_id,
						'raw'     => [ 'type' => 'boolean', 'description' => '是否回完整內容（預設 false）。' ],
					],
					'required'             => [ 'post_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSRankMathTools::class, 'schema_get' ],
				'permission'   => [ YSRankMathTools::class, 'can_read' ],
			];
			$tools['post-schema-update'] = [
				'label'        => '修改結構化資料',
				'description'  => '改既有一筆（給 meta_id，data 裡的欄位覆蓋原值；metadata 只能改 title、isPrimary；不能改 @type），或新增 Rank Math 內建類型（不給 meta_id，給 type：Article／BlogPosting／NewsArticle、Book、Course、Event 與各種活動子類型、JobPosting、MusicGroup／MusicAlbum、Person、Product、Recipe、Restaurant、Service、SoftwareApplication、VideoObject、FAQPage、LocalBusiness）。少了 Rank Math 模板的必填欄位會回 missing_fields 警告。HowTo（與 FAQ）在 Rank Math 免費版是區塊，請用 block-insert 插 rank-math/howto-block、rank-math/faq-block。不收自訂 JSON-LD。內容要與頁面上真的內容一致。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'       => $post_id,
						'meta_id'       => [ 'type' => 'integer', 'minimum' => 1, 'description' => '要改的那一筆（post-schema-get 的 meta_id）；新增時不給。' ],
						'type'          => [ 'type' => 'string', 'enum' => YSRankMathTools::NEW_SCHEMA_TYPES, 'description' => '新增時的類型（HowTo 是區塊，見上）。' ],
						'data'          => [ 'type' => 'object', 'description' => 'schema 欄位（例 FAQPage 的 mainEntity）。' ],
						'expected_hash' => $hash,
					],
					'required'             => [ 'post_id', 'data', 'expected_hash' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSRankMathTools::class, 'schema_update' ],
				'permission'   => [ YSRankMathTools::class, 'can_update_schema' ],
			];
		}
		$tools = array_merge( $tools, YSRankMathObjectTools::definitions() );
		$tools += YSRankMathRedirectTools::definitions();
		return $tools;
	}
}
