<?php
/**
 * rankmath 工具包（規格 §4）
 *
 * 讀：post-seo-get、post-schema-get、term-seo-get；寫：post-seo-update、post-schema-update、term-seo-update（改 robots／canonical 一律核准）；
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
		return 'Rank Math：讀寫文章的 SEO 標題、描述、焦點關鍵字、結構化資料、robots 與 canonical。';
	}

	public function dependency(): bool {
		return defined( 'RANK_MATH_VERSION' );
	}

	public function guides(): array {
		return [ 'rankmath' ];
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
			'description' => '分類法（category、post_tag、product_cat…，前台公開的）。',
		];
		$term_id  = [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '分類項目 ID（terms-list）。',
		];

		$tools = [
			'post-seo-get'         => [
				'label'        => '讀取 SEO 設定',
				'description'  => '讀一篇的 Rank Math 標題、描述、焦點關鍵字、canonical、robots，各自標示來源（meta＝這篇自訂、template＝全站模板、default＝預設），附模板原文、展開後的文字與寫入要用的 hash。',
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
				'description'  => '改一篇的 SEO 標題（≤120 字，可含 Rank Math 變數如 %title% %sep% %sitename%）、描述（≤320 字）、焦點關鍵字（最多 5 個，第一個是主關鍵字）。想回到全站模板用 reset，不要把展開後的文字寫回去。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'        => $post_id,
						'title'          => [ 'type' => 'string', 'description' => 'SEO 標題。' ],
						'description'    => [ 'type' => 'string', 'description' => 'meta 描述。' ],
						'focus_keywords' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'maxItems' => 5, 'description' => '焦點關鍵字（第一個是主關鍵字）。' ],
						'reset'          => [
							'type'        => 'array',
							'items'       => [ 'type' => 'string', 'enum' => [ 'title', 'description', 'focus_keywords' ] ],
							'description' => '清掉這些欄位，回到全站模板。',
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
				'description'  => '讀一個分類項目（分類、標籤、商品分類等前台公開的分類法）的 Rank Math 標題、描述、焦點關鍵字、canonical、robots，各自標示來源（meta＝這個項目自訂、template＝分類法模板、default＝全站），附模板原文、展開後的文字與寫入要用的 hash。',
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
				'description'  => '改一個分類項目的 SEO 標題（≤120 字，可含 Rank Math 變數）、描述（≤320 字）、焦點關鍵字（最多 5 個）、robots（index／noindex、follow／nofollow，可加 noarchive、noimageindex、nosnippet）、canonical（只能是本站網址）。reset 清掉欄位回到分類法模板或全站設定。改 robots 或 canonical 一律要網站管理員核准；要帶 rankmath-term-seo-get 的 hash。',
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
						'focus_keywords' => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'maxLength' => 200 ], 'maxItems' => 5, 'description' => '焦點關鍵字（第一個是主關鍵字）。' ],
						'robots'         => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'enum' => [ 'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'noimageindex', 'nosnippet' ] ], 'maxItems' => 7, 'description' => 'robots 值；要回到模板請用 reset。' ],
						'canonical_url'  => [ 'type' => 'string', 'maxLength' => 2000, 'description' => '本站網址；要清掉請用 reset。' ],
						'reset'          => [
							'type'        => 'array',
							'items'       => [ 'type' => 'string', 'enum' => YSRankMathTermTools::WRITABLE ],
							'maxItems'    => 5,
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
		];

		if ( self::module_active( 'rich-snippet' ) ) {
			$tools['post-schema-get']    = [
				'label'        => '讀取結構化資料',
				'description'  => '讀一篇的 Rank Math 結構化資料（schema）：每筆的 meta_id、類型、是否主要、欄位摘要；raw=true 回完整內容。回傳 hash 給 post-schema-update 用。',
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
				'description'  => '改既有一筆（給 meta_id，data 裡的欄位覆蓋原值；metadata 只能改 title、isPrimary；不能改 @type），或新增內建類型（不給 meta_id，給 type：Article、FAQPage、Product、LocalBusiness、Service、Event）。不收自訂 JSON-LD。內容要與頁面上真的內容一致。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'       => $post_id,
						'meta_id'       => [ 'type' => 'integer', 'minimum' => 1, 'description' => '要改的那一筆（post-schema-get 的 meta_id）；新增時不給。' ],
						'type'          => [ 'type' => 'string', 'enum' => [ 'Article', 'FAQPage', 'Product', 'LocalBusiness', 'Service', 'Event' ], 'description' => '新增時的類型。' ],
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
		return $tools;
	}
}
