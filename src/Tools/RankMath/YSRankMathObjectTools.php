<?php
/**
 * rankmath 工具包（1.3.0 物件層）新增的工具定義：作者彙整頁 SEO、刪除一筆結構化資料。
 *
 * 由 YSRankMathPack::abilities() 合併（格式同該處每一項）。
 * - author-seo-get（讀）、author-seo-update（寫；改 robots、advanced_robots、canonical 一律核准）：YSRankMathAuthorTools；
 * - post-schema-delete（破壞性、永遠要核准、刪除前讀回）：YSRankMathTools，只在 Rank Math 的 Schema（rich-snippet）模組開著時註冊。
 *
 * @package YangSheep\MCP\Tools\RankMath
 */

namespace YangSheep\MCP\Tools\RankMath;

use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

final class YSRankMathObjectTools {

	/**
	 * 工具定義（鍵是 action）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$user_id  = [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '使用者（作者）ID（users-list）。',
		];
		$hash     = [
			'type'        => 'string',
			'description' => '讀取工具回傳的 hash（樂觀鎖：讀取後被改過就拒絕寫入）。',
		];
		$advanced = [
			'type'                 => 'object',
			'properties'           => [
				'max-snippet'       => [ 'type' => 'integer', 'minimum' => -1, 'description' => '搜尋結果摘要最多幾個字元；-1＝不限、0＝不顯示。' ],
				'max-video-preview' => [ 'type' => 'integer', 'minimum' => -1, 'description' => '影片預覽最多幾秒；-1＝不限。' ],
				'max-image-preview' => [ 'type' => 'string', 'enum' => [ 'none', 'standard', 'large' ], 'description' => '圖片預覽大小。' ],
			],
			'additionalProperties' => false,
			'minProperties'        => 1,
			'description'          => '進階 robots；只送要設的鍵；要回到作者彙整設定或全站設定請用 reset。',
		];

		$tools = [
			'author-seo-get'    => [
				'label'        => '讀取作者彙整頁的 SEO 設定',
				'description'  => '讀一位作者（user_id）的作者彙整頁 Rank Math 設定：SEO 標題、描述、焦點關鍵字、canonical、robots、advanced_robots、麵包屑標題，各自標示來源（meta＝這位作者自訂、template＝作者彙整設定、default＝全站），附模板原文與寫入要用的 hash。author_archive 說明 Rank Math 作者彙整有沒有開（關著時讀得到但不能寫）；notes 會提醒沒有文章時作者頁是 404。不回 Email 等個資。社群分享（Facebook、X）用 rankmath-social-get 帶 user_id。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'user_id' => $user_id ],
					'required'             => [ 'user_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSRankMathAuthorTools::class, 'get' ],
				'permission'   => [ YSRankMathAuthorTools::class, 'can_read' ],
			],
			'author-seo-update' => [
				'label'         => '修改作者彙整頁的 SEO 設定',
				'description'   => '改一位作者的作者彙整頁 SEO 標題（≤120 字，可含 Rank Math 變數如 %name% %sep% %sitename%）、描述（≤320 字）、焦點關鍵字（最多 ' . YSRankMathTools::max_keywords() . ' 個）、麵包屑標題（≤120 字）、robots（index／noindex、follow／nofollow，可加 noarchive、noimageindex、nosnippet）、advanced_robots、canonical（只能是本站網址）。reset 清掉欄位回到作者彙整設定或全站設定。改 robots、advanced_robots 或 canonical 一律要網站管理員核准；要帶 rankmath-author-seo-get 的 hash。Rank Math 作者彙整關著或作者 SEO 欄位關著時會拒絕（回錯誤說明怎麼打開）。',
				'risk'          => YSAbilityPolicy::RISK_WRITE,
				'capability'    => 'edit_posts',
				'idempotent'    => true,
				'input_schema'  => [
					'type'                 => 'object',
					'properties'           => [
						'user_id'          => $user_id,
						'title'            => [ 'type' => 'string', 'maxLength' => 1000, 'description' => 'SEO 標題。' ],
						'description'      => [ 'type' => 'string', 'maxLength' => 3000, 'description' => 'meta 描述。' ],
						'focus_keywords'   => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'maxLength' => 200 ], 'maxItems' => YSRankMathTools::max_keywords(), 'description' => '焦點關鍵字（第一個是主關鍵字）。' ],
						'breadcrumb_title' => [ 'type' => 'string', 'maxLength' => 1000, 'description' => '麵包屑顯示的名稱（沒設＝顯示名稱）。' ],
						'robots'           => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'enum' => [ 'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'noimageindex', 'nosnippet' ] ], 'maxItems' => 7, 'description' => 'robots 值；要回到作者彙整設定請用 reset。' ],
						'advanced_robots'  => $advanced,
						'canonical_url'    => [ 'type' => 'string', 'maxLength' => 2000, 'description' => '本站網址；要清掉請用 reset。' ],
						'reset'            => [
							'type'        => 'array',
							'items'       => [ 'type' => 'string', 'enum' => YSRankMathAuthorTools::WRITABLE ],
							'maxItems'    => 7,
							'description' => '清掉這些欄位，回到作者彙整設定或全站設定。',
						],
						'expected_hash'    => $hash,
					],
					'required'             => [ 'user_id', 'expected_hash' ],
					'additionalProperties' => false,
				],
				'execute'       => [ YSRankMathAuthorTools::class, 'update' ],
				'permission'    => [ YSRankMathAuthorTools::class, 'can_update' ],
				'validate'      => [ YSRankMathAuthorTools::class, 'validate' ],
				'preview'       => [ YSRankMathAuthorTools::class, 'preview' ],
				'approval_when' => [ YSRankMathAuthorTools::class, 'approval_when' ],
			],
		];

		if ( YSRankMathPack::module_active( 'rich-snippet' ) ) {
			$tools['post-schema-delete'] = [
				'label'           => '刪除一筆結構化資料',
				'description'     => '刪掉一篇的一筆 Rank Math 結構化資料（給 rankmath-post-schema-get 的 meta_id 與 hash；只能刪這篇自己的那一筆，其他筆不動）。照 Rank Math 後台的刪法：同時清掉這筆的 shortcut，並把這篇的 rank_math_rich_snippet 設為 off（刪光後不會回到全站預設類型）。永遠要網站管理員核准，核准單列出要刪的類型、標題與欄位。內容裡的 FAQ／HowTo 區塊不是這裡刪，用區塊工具。',
				'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'      => 'edit_posts',
				'idempotent'      => false,
				'always_approval' => true,
				'input_schema'    => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'       => [ 'type' => 'integer', 'minimum' => 1, 'description' => '文章、頁面或公開自訂類型的 ID。' ],
						'meta_id'       => [ 'type' => 'integer', 'minimum' => 1, 'description' => '要刪的那一筆（post-schema-get 的 meta_id）。' ],
						'expected_hash' => $hash,
					],
					'required'             => [ 'post_id', 'meta_id', 'expected_hash' ],
					'additionalProperties' => false,
				],
				'execute'         => [ YSRankMathTools::class, 'schema_delete' ],
				'permission'      => [ YSRankMathTools::class, 'can_update_schema' ],
				'validate'        => [ YSRankMathTools::class, 'validate_schema_delete' ],
				'preview'         => [ YSRankMathTools::class, 'preview_schema_delete' ],
			];
		}
		return $tools;
	}
}
