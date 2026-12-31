<?php
/**
 * rankmath：全站設定與模組（1.3.0）
 *
 * - settings-get：分組讀 Rank Math 設定（白名單鍵、中文說明、型別、目前值、可選值、hash）；
 * - settings-update：只收白名單鍵、逐鍵驗證、一律核准（核准單列每鍵「前 → 後」）、寫後讀回、失敗還原；
 *   需要時照 Rank Math 自己的做法排程重建網址規則（Option_Center::check_updated_fields 的欄位 → Helper::schedule_flush_rewrite()）；
 * - modules-list／module-toggle：見 YSRankMathModuleTools。
 *
 * 寫入照 Rank Math 自己的 Abilities（includes/abilities/settings/class-abstract-ability.php save_and_reset）：
 * Helper::update_all_settings() 寫整個 option，再 rank_math()->settings->reset()。每個值先經 Rank Math 設定頁存檔用的
 * Sanitize_Settings::sanitize_field() 清理（變數文字照它的規則存）。不觸發 rank_math/settings/before_save、after_save
 * （Rank Math 自己的 Abilities 也不觸發；在地商家 KML 的更新標記另外照 class-kml-file.php 補寫）。
 *
 * 權限照 Rank Math：titles 分組 rank_math_titles、general 分組 rank_math_general、sitemap 分組 rank_math_sitemap；
 * robots.txt 另要 is_super_admin()（Rank Math 只給超級管理員看這一頁），多站台不提供。
 *
 * 這些是 option（不是訂單），不涉及 HPOS。
 *
 * @package YangSheep\MCP\Tools\RankMath
 */

namespace YangSheep\MCP\Tools\RankMath;

use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\I18n\YSI18n;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCachePurger;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSRankMathSettingsTools {

	/** 一次最多改幾個鍵。 */
	public const MAX_KEYS = 40;

	/** robots.txt 認得的欄位（小寫）。 */
	private const ROBOTS_TXT_FIELDS = [ 'user-agent', 'disallow', 'allow', 'sitemap', 'crawl-delay', 'host', 'clean-param', 'request-rate', 'visit-time', 'content-signal' ];

	/** 各欄位種類的輸入寫法（settings-get 回傳，讓 AI 不看指引也知道怎麼給值）。 */
	public const TYPE_HELP = [
		'bool'         => 'true 或 false',
		'enum'         => '字串，choices 裡的一個鍵',
		'text'         => '字串（純文字；HTML 標籤會被拿掉、換行變空白；vars=true 的可以用 Rank Math 變數如 %title% %sep% %sitename%）',
		'lines'        => '一行一個的字串，或字串陣列',
		'html'         => '字串（可含基本 HTML，照 WordPress 文章內容的規則清理）',
		'robots'       => '字串陣列：index 或 noindex、nofollow、noarchive、noimageindex、nosnippet（follow 是預設，不用寫）',
		'list'         => '字串陣列，每個都是 choices 裡的鍵；[]＝都不選',
		'adv_robots'   => '物件，只給要改的鍵：{"max-snippet": 整數（-1＝不限）或 false＝不輸出, "max-video-preview": 整數（-1＝不限）或 false, "max-image-preview": "none"／"standard"／"large" 或 false}',
		'image'        => '媒體庫圖片 ID（整數）；0 或 null＝清掉',
		'url'          => '完整的 http(s) 網址；空字串＝清掉',
		'url_lines'    => '網址陣列，或一行一個的字串；[]＝清掉',
		'domain_lines' => '網域陣列（例 example.com），或一行一個的字串；[]＝清掉',
		'int'          => '整數（範圍見 min、max）',
		'page'         => '已發布頁面的 ID（整數）；0＝不設',
		'id_list'      => '正整數 ID 陣列，或逗號分隔字串；[]＝清掉',
		'separator'    => '字串：-、&ndash;、&mdash;、&raquo;、|、&bull;，或自訂 1～3 個字',
		'verify'       => '驗證碼（只給 content 的值；貼整段 <meta …> 也可以）；空字串＝清掉',
		'meta_tags'    => '一行一個 <meta name="…" content="…">；空字串＝清掉',
		'robots_txt'   => 'robots.txt 全文（一行一個指令）；空字串＝交給 WordPress 預設',
		'email'        => 'Email；空字串＝清掉',
		'phone'        => '電話（數字、+、-、空白、括號）；空字串＝清掉',
		'geo'          => '"緯度, 經度"（例 "25.0330, 121.5654"）；空字串＝清掉',
		'username'     => 'X 帳號（英數與底線，可加 @）；空字串＝清掉',
		'digits'       => '數字字串；空字串＝清掉',
		'slug'         => '網址片段（英數、-、_）',
		'address'      => '物件 {"streetAddress","addressLocality","addressRegion","postalCode","addressCountry"}（整個取代，沒給的欄位變空）',
		'hours'        => '陣列 [{"day":"Monday","time":"09:00-17:00"}]（整個取代；[]＝清掉）',
		'phones'       => '陣列 [{"type":"customer support","number":"+886 2 1234 5678"}]（整個取代；[]＝清掉）',
		'org_info'     => '陣列 [{"type":"legalName","value":"…"}]（整個取代；[]＝清掉）',
	];

	/* ───────────── 工具定義 ───────────── */

	/**
	 * 這條線的工具定義（YSRankMathPack::abilities() 合併進去）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$groups = array_keys( YSRankMathSettingsSchema::groups() );
		$hash   = [
			'type'        => 'string',
			'maxLength'   => 64,
			'description' => '讀取工具回傳的 hash（樂觀鎖：讀取後被改過就拒絕寫入）。',
		];
		return [
			'settings-get'   => [
				'label'        => '讀取 Rank Math 全站設定',
				'description'  => '分組讀 Rank Math 的全站 SEO 設定。不給 group 回分組清單（每組的說明、需要的權限、要開的模組、能不能讀寫）；給 group 回這組每個鍵的中文說明（label）、型別（type，寫法見 types）、目前值（value）、有沒有存過（set）、預設（default）、可選值（choices）與寫入要用的 hash。分組：general_meta（全站 robots、分隔符號、預設分享圖）、homepage、archives（作者／日期／搜尋／404）、post_types（文章類型模板，可給 post_type 只看一個）、taxonomies（分類法模板，可給 taxonomy）、knowledge_graph、local_seo、social、breadcrumbs、links、images、webmaster、robots_txt、llms_txt、sitemap、woocommerce、others。只回白名單內的鍵；API 金鑰、密碼、外部帳號連線資料一律不回。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'group'     => [
							'type'        => 'string',
							'enum'        => $groups,
							'description' => '分組；不給＝回分組清單。',
						],
						'post_type' => [
							'type'        => 'string',
							'maxLength'   => 40,
							'description' => 'group=post_types 時只看這個文章類型（例 post、page、product）。',
						],
						'taxonomy'  => [
							'type'        => 'string',
							'maxLength'   => 40,
							'description' => 'group=taxonomies 時只看這個分類法（例 category、post_tag、product_cat）。',
						],
						'keys'      => [
							'type'        => 'array',
							'items'       => [
								'type'      => 'string',
								'maxLength' => 100,
							],
							'maxItems'    => 60,
							'description' => '只回這些鍵（hash 一樣是整組的）。',
						],
					],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'get' ],
				'permission'   => [ self::class, 'can_read' ],
			],
			'settings-update' => [
				'label'           => '修改 Rank Math 全站設定',
				'description'     => '改一個分組裡的 Rank Math 全站設定。先用 rankmath-settings-get 讀同一組，拿 hash 與每個鍵的 type、choices；settings 給 {鍵: 新值}（一次最多 40 個鍵，只能是這組白名單內的鍵）。各型別寫法：bool＝true／false；enum＝choices 的鍵；robots＝["index"] 或 ["noindex","nofollow"]；adv_robots＝只給要改的子鍵；image＝媒體 ID（0＝清掉）；url＝完整網址（breadcrumbs_home_link、attachment_redirect_default 只能本站）；id_list＝ID 陣列。標題、描述模板照 Rank Math 規則存（保留 %title% %sep% %sitename% 這類變數）。一律要網站管理員核准（核准單列每個鍵「前 → 後」）。改網址結構的鍵（例 strip_category_base、url_author_base、wc_remove_product_base）會照 Rank Math 的做法排程重建網址規則。模組沒開的分組（local_seo、images、llms_txt、sitemap、woocommerce）要先開模組。',
				'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'      => 'edit_posts',
				'always_approval' => true,
				'input_schema'    => [
					'type'                 => 'object',
					'properties'           => [
						'group'         => [
							'type'        => 'string',
							'enum'        => $groups,
							'description' => '分組（同 rankmath-settings-get）。',
						],
						'settings'      => [
							'type'          => 'object',
							'minProperties' => 1,
							'maxProperties' => self::MAX_KEYS,
							'description'   => '{鍵: 新值}；鍵與型別照 rankmath-settings-get 回傳的。',
						],
						'expected_hash' => $hash,
					],
					'required'             => [ 'group', 'settings', 'expected_hash' ],
					'additionalProperties' => false,
				],
				'execute'         => [ self::class, 'update' ],
				'permission'      => [ self::class, 'can_update' ],
				'validate'        => [ self::class, 'validate' ],
				'preview'         => [ self::class, 'preview' ],
			],
			'modules-list'   => [
				'label'        => '列出 Rank Math 模組',
				'description'  => '列出 Rank Math 的模組：代稱（slug）、名稱、說明、是否開著（enabled）、能不能用（available，例：要 Pro 版或要先裝 WooCommerce）、相依的模組、對應的設定分組，以及 YS MCP 能不能開關（mcp_toggleable；不能的附原因：會動權限、要外部帳號、內部模組）。回傳 hash 給 rankmath-module-toggle 用。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [],
					'additionalProperties' => false,
				],
				'execute'      => [ YSRankMathModuleTools::class, 'list_modules' ],
				'permission'   => [ YSRankMathModuleTools::class, 'can_manage' ],
			],
			'module-toggle'  => [
				'label'           => '開關 Rank Math 模組',
				'description'     => '開或關一個 Rank Math 模組（例 sitemap、redirections、404-monitor、local-seo、image-seo、llms-txt、rich-snippet、link-counter）。用 Rank Math 自己的模組管理流程（會照它的規則建資料表、清網址規則）。一律要網站管理員核准。role-manager、analytics、content-ai、ai-visibility、seo-analysis、database-tools 與內部模組不能由 YS MCP 開關。要帶 rankmath-modules-list 的 hash。',
				'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'      => 'manage_options',
				'always_approval' => true,
				'input_schema'    => [
					'type'                 => 'object',
					'properties'           => [
						'module'        => [
							'type'        => 'string',
							'pattern'     => '^[a-z0-9-]{1,40}$',
							'description' => '模組代稱（rankmath-modules-list 的 slug）。',
						],
						'enabled'       => [
							'type'        => 'boolean',
							'description' => 'true＝開、false＝關。',
						],
						'expected_hash' => $hash,
					],
					'required'             => [ 'module', 'enabled', 'expected_hash' ],
					'additionalProperties' => false,
				],
				'execute'         => [ YSRankMathModuleTools::class, 'toggle' ],
				'permission'      => [ YSRankMathModuleTools::class, 'can_manage' ],
				'validate'        => [ YSRankMathModuleTools::class, 'validate' ],
				'preview'         => [ YSRankMathModuleTools::class, 'preview' ],
			],
		];
	}

	/* ───────────── 權限 ───────────── */

	/**
	 * 讀：給 group 要那組的 Rank Math 權限（robots_txt 另要超級管理員）；不給要三個權限之一。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_read( $input = null ) {
		$group = is_array( $input ) && isset( $input['group'] ) ? $input['group'] : null;
		if ( null === $group ) {
			foreach ( YSRankMathSettingsSchema::CAPS as $cap ) {
				if ( current_user_can( $cap ) ) {
					return true;
				}
			}
			return YSPermission::deny( implode( '／', YSRankMathSettingsSchema::CAPS ), '讀取 Rank Math 設定' );
		}
		return self::group_cap( $group, '讀取' );
	}

	/**
	 * 改：那組的 Rank Math 權限（robots_txt 另要超級管理員、不是多站台）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_update( $input = null ) {
		$group = is_array( $input ) ? ( $input['group'] ?? '' ) : '';
		return self::group_cap( $group, '修改' );
	}

	/**
	 * 分組的權限。
	 *
	 * @param mixed  $group 分組。
	 * @param string $verb  讀取／修改。
	 * @return true|\WP_Error
	 */
	private static function group_cap( $group, string $verb ) {
		$spec = is_string( $group ) ? YSRankMathSettingsSchema::group( $group ) : null;
		if ( null === $spec ) {
			return self::unknown_group( $group );
		}
		$cap = YSRankMathSettingsSchema::CAPS[ $spec['option'] ];
		$ok  = YSPermission::cap( $cap, $verb . ' Rank Math 的「' . $group . '」設定' );
		if ( true !== $ok ) {
			return $ok;
		}
		if ( 'robots_txt' === $group && ! is_super_admin() ) {
			return YSPermission::deny( 'super admin', $verb . ' robots.txt（Rank Math 只給超級管理員）' );
		}
		return true;
	}

	/**
	 * 不認得的分組。
	 *
	 * @param mixed $group 分組。
	 */
	private static function unknown_group( $group ): \WP_Error {
		return new \WP_Error( 'ys_mcp_rm_set_unknown_group', '沒有「' . mb_substr( is_scalar( $group ) ? (string) $group : '', 0, 40 ) . '」這個分組。可用的：' . implode( '、', array_keys( YSRankMathSettingsSchema::groups() ) ) . '。' );
	}

	/* ───────────── settings-get ───────────── */

	/**
	 * rankmath-settings-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		if ( ! isset( $input['group'] ) ) {
			return self::index();
		}
		$group = $input['group'];
		$spec  = is_string( $group ) ? YSRankMathSettingsSchema::group( $group ) : null;
		if ( null === $spec ) {
			return self::unknown_group( $group );
		}
		$all  = YSRankMathSettingsSchema::keys( $group );
		$keys = $all;
		if ( 'post_types' === $group && is_string( $input['post_type'] ?? null ) && '' !== $input['post_type'] ) {
			if ( ! isset( YSRankMathSettingsSchema::post_types()[ $input['post_type'] ] ) ) {
				return new \WP_Error( 'ys_mcp_rm_set_unknown_type', 'Rank Math 不認得文章類型「' . mb_substr( $input['post_type'], 0, 40 ) . '」。可用的：' . implode( '、', array_keys( YSRankMathSettingsSchema::post_types() ) ) . '。' );
			}
			$keys = YSRankMathSettingsSchema::post_type_keys( $input['post_type'] );
		}
		if ( 'taxonomies' === $group && is_string( $input['taxonomy'] ?? null ) && '' !== $input['taxonomy'] ) {
			if ( ! isset( YSRankMathSettingsSchema::taxonomies()[ $input['taxonomy'] ] ) ) {
				return new \WP_Error( 'ys_mcp_rm_set_unknown_type', 'Rank Math 不認得分類法「' . mb_substr( $input['taxonomy'], 0, 40 ) . '」。可用的：' . implode( '、', array_keys( YSRankMathSettingsSchema::taxonomies() ) ) . '。' );
			}
			$keys = YSRankMathSettingsSchema::taxonomy_keys( $input['taxonomy'] );
		}
		if ( isset( $input['keys'] ) && is_array( $input['keys'] ) && [] !== $input['keys'] ) {
			$want = array_flip( array_map( 'strval', array_filter( $input['keys'], 'is_scalar' ) ) );
			$keys = array_intersect_key( $keys, $want );
		}
		$raw   = YSRankMathSettingsSchema::raw( $spec['option'] );
		$out   = [];
		$kinds = [];
		foreach ( $keys as $key => $def ) {
			$out[ $key ]             = self::describe( $key, $def, $raw );
			$kinds[ $def['kind'] ] = self::TYPE_HELP[ $def['kind'] ] ?? '';
		}
		$block    = self::write_block( $group );
		$warnings = self::group_notes( $group );
		return [
			'group'       => $group,
			'label'       => $spec['label'],
			'option'      => YSRankMathSettingsSchema::OPTIONS[ $spec['option'] ],
			'capability'  => YSRankMathSettingsSchema::CAPS[ $spec['option'] ],
			'module'      => '' !== $spec['module'] ? [
				'slug'   => $spec['module'],
				'active' => YSRankMathPack::module_active( $spec['module'] ),
			] : null,
			'writable'    => '' === $block,
			'not_writable_reason' => '' === $block ? null : $block,
			'note'        => '' !== $spec['note'] ? $spec['note'] : null,
			'settings'    => $out,
			'types'       => $kinds,
			'hash'        => YSRankMathSettingsSchema::hash( $all, $raw ),
			'warnings'    => $warnings,
		];
	}

	/**
	 * 不給 group：分組清單。
	 *
	 * @return array<string, mixed>
	 */
	private static function index(): array {
		$groups = [];
		foreach ( YSRankMathSettingsSchema::groups() as $slug => $spec ) {
			$cap      = YSRankMathSettingsSchema::CAPS[ $spec['option'] ];
			$readable = current_user_can( $cap ) && ( 'robots_txt' !== $slug || is_super_admin() );
			$block    = self::write_block( $slug );
			$groups[ $slug ] = [
				'label'      => $spec['label'],
				'option'     => YSRankMathSettingsSchema::OPTIONS[ $spec['option'] ],
				'capability' => $cap,
				'module'     => '' !== $spec['module'] ? [
					'slug'   => $spec['module'],
					'active' => YSRankMathPack::module_active( $spec['module'] ),
				] : null,
				'readable'   => $readable,
				'writable'   => $readable && '' === $block,
				'not_writable_reason' => '' === $block ? null : $block,
			];
		}
		return [
			'groups'   => $groups,
			'excluded' => '金鑰與密碼（Facebook App Secret、Google Maps API 金鑰、IndexNow 金鑰）、Google 與 Rank Math 帳號連線資料、Content AI、遙測、.htaccess、Rank Math 外掛偏好、轉址與 404 監控模組的設定不在白名單，這個工具不讀不寫。',
			'next'     => '給 group 讀一組（例 {"group":"homepage"}），再用 rankmath-settings-update 帶 hash 修改。',
		];
	}

	/**
	 * 一個鍵給 AI 看的說明。
	 *
	 * @param string               $key 鍵。
	 * @param array<string, mixed> $def 規格。
	 * @param array<string, mixed> $raw option 原值。
	 * @return array<string, mixed>
	 */
	private static function describe( string $key, array $def, array $raw ): array {
		$out = [
			'label' => $def['label'],
			'type'  => $def['kind'],
			'value' => YSRankMathSettingsSchema::display( $key, $def, $raw ),
			'set'   => array_key_exists( $key, $raw ),
		];
		if ( array_key_exists( 'default', $def ) ) {
			$out['default'] = $def['default'];
		}
		if ( 'robots' === $def['kind'] ) {
			$out['choices'] = YSRankMathSettingsSchema::ROBOTS;
		} elseif ( isset( $def['choices'] ) ) {
			$out['choices'] = $def['choices'];
		}
		foreach ( [ 'max', 'soft', 'min', 'max_int', 'vars', 'own_site', 'required', 'note' ] as $extra ) {
			if ( isset( $def[ $extra ] ) && 0 !== $def[ $extra ] ) {
				$out[ $extra ] = $def[ $extra ];
			}
		}
		if ( 'robots_txt' === $def['kind'] ) {
			$out['max_bytes'] = YSRankMathSettingsSchema::ROBOTS_TXT_MAX;
			unset( $out['max'] );
		}
		return $out;
	}

	/**
	 * 這組現在不能寫的原因（空字串＝可以寫）。
	 *
	 * @param string $group 分組。
	 */
	public static function write_block( string $group ): string {
		$spec = YSRankMathSettingsSchema::group( $group );
		if ( null === $spec ) {
			return '沒有這個分組。';
		}
		if ( '' !== $spec['module'] && ! YSRankMathPack::module_active( $spec['module'] ) ) {
			return 'Rank Math 的「' . $spec['module'] . '」模組沒開，這組設定不會生效；要改請先用 rankmath-module-toggle 開模組。';
		}
		if ( 'woocommerce' === $group && ! class_exists( 'WooCommerce' ) ) {
			return '這個網站沒有啟用 WooCommerce，Rank Math 的 WooCommerce 設定不會生效。';
		}
		if ( 'robots_txt' === $group ) {
			if ( is_multisite() ) {
				return '多站台網路 Rank Math 不提供 robots.txt 編輯。';
			}
			if ( class_exists( '\RankMath\Helper' ) && method_exists( '\RankMath\Helper', 'is_edit_allowed' ) && ! \RankMath\Helper::is_edit_allowed() ) {
				return '網站禁止編輯檔案（DISALLOW_FILE_EDIT 或 rank_math/can_edit_file），Rank Math 不給改 robots.txt。';
			}
			if ( file_exists( ABSPATH . 'robots.txt' ) ) {
				return '網站根目錄有實體 robots.txt 檔，Rank Math 的設定不會生效（Rank Math 設定頁也是唯讀）；要改請直接改那個檔。';
			}
			if ( '0' === (string) get_option( 'blog_public' ) ) {
				return '網站設成「不讓搜尋引擎索引」（設定 → 閱讀），WordPress 會直接輸出 Disallow: /，Rank Math 的 robots.txt 不會生效（Rank Math 設定頁也是唯讀）。';
			}
		}
		return '';
	}

	/**
	 * 分組的提醒（讀取時回）。
	 *
	 * @param string $group 分組。
	 * @return string[]
	 */
	private static function group_notes( string $group ): array {
		$out = [];
		if ( 'homepage' === $group && 'page' === get_option( 'show_on_front' ) ) {
			$out[] = 'static_front_page：首頁是靜態頁面（#' . (int) get_option( 'page_on_front' ) . '），前台首頁的標題、描述用那一頁自己的 SEO 設定（rankmath-post-seo-update），這組設定不會出現在首頁。';
		}
		$spec = YSRankMathSettingsSchema::group( $group );
		if ( null !== $spec && '' !== $spec['module'] && ! YSRankMathPack::module_active( $spec['module'] ) ) {
			$out[] = 'module_off：Rank Math 的「' . $spec['module'] . '」模組沒開，這組設定目前不會生效。';
		}
		return $out;
	}

	/* ───────────── settings-update ───────────── */

	/**
	 * rankmath-settings-update 的核准前驗證（與執行共用 plan）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * rankmath-settings-update 的核准單預覽：每個鍵「前 → 後」。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function preview( $input = null ): array {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return [
				'summary'  => __( 'Rank Math 全站設定（輸入有誤，執行時會被拒絕）', 'ys-mcp' ),
				'rows'     => [],
				'warnings' => [ mb_substr( $plan->get_error_message(), 0, YSApprovalPreview::room( YSApprovalPreview::MAX_WARNING ) ) ],
			];
		}
		// 分組說明中文截在 60 字；英文、日文比較長，整句列出（1.8.0）。
		$label = 'zh' === YSI18n::current() ? mb_substr( $plan['label'], 0, 60 ) : $plan['label'];
		$rows  = [
			[
				'label' => __( '分組', 'ys-mcp' ),
				'value' => sprintf( /* translators: 1: 分組代稱 2: 分組說明 */ __( '%1$s（%2$s）', 'ys-mcp' ), $plan['group'], $label ),
			],
		];
		foreach ( $plan['changes'] as $key => $change ) {
			if ( count( $rows ) >= 59 ) {
				break;
			}
			$row = [
				'label' => mb_substr( $key, 0, 80 ),
				'value' => mb_substr( self::show( $change['before'] ) . ' → ' . self::show( $change['after'] ), 0, 4000 ),
			];
			if ( '' !== $change['tone'] ) {
				$row['tone'] = $change['tone'];
			}
			$rows[] = $row;
		}
		return [
			'summary'  => mb_substr( sprintf( /* translators: 1: 分組代稱 2: 幾個鍵 3: 鍵的清單 */ __( '修改 Rank Math 全站設定「%1$s」：%2$s 個鍵（%3$s）', 'ys-mcp' ), $plan['group'], count( $plan['changes'] ), implode( __( '、', 'ys-mcp' ), array_slice( array_keys( $plan['changes'] ), 0, 6 ) ) . ( count( $plan['changes'] ) > 6 ? '…' : '' ) ), 0, YSApprovalPreview::room( YSApprovalPreview::MAX_SUMMARY ) ),
			'rows'     => $rows,
			'warnings' => array_map( static fn( string $w ): string => mb_substr( $w, 0, YSApprovalPreview::room( YSApprovalPreview::MAX_WARNING ) ), array_slice( $plan['warn'], 0, 20 ) ),
		];
	}

	/**
	 * rankmath-settings-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$type   = $plan['option'];
		$name   = YSRankMathSettingsSchema::OPTIONS[ $type ];
		$orig   = YSRankMathSettingsSchema::raw( $type );
		$next   = $orig;
		$writes = [];
		foreach ( $plan['changes'] as $change ) {
			foreach ( $change['raw'] as $rk => $value ) {
				$next[ $rk ]   = $value;
				$writes[ $rk ] = $value;
			}
		}
		self::save( $type, $next );
		$after = self::fresh( $type );
		foreach ( $writes as $rk => $value ) {
			if ( ! array_key_exists( $rk, $after ) || $after[ $rk ] !== $value ) {
				self::save( $type, $orig );
				return new \WP_Error( 'ys_mcp_rm_set_readback_failed', $rk . ' 寫入後讀回不一致（可能被其他外掛改寫），已還原整個 ' . $name . '。' );
			}
		}
		$changed = array_keys( $plan['changes'] );
		$flush   = [] !== array_intersect( $changed, self::flush_fields() );
		if ( $flush ) {
			self::schedule_flush();
		}
		$kml = false;
		if ( 'titles' === $type && YSRankMathPack::module_active( 'local-seo' ) && [] !== array_intersect( $changed, YSRankMathSettingsSchema::LOCAL_KML_FIELDS ) ) {
			// 照 modules/local-seo/class-kml-file.php：在地商家欄位改了，記下時間讓 locations.kml 換新。
			update_option( 'rank_math_local_seo_update', gmdate( 'c' ) );
			$kml = true;
		}
		$sitemap = false;
		if ( in_array( $plan['group'], [ 'sitemap', 'post_types', 'taxonomies', 'general_meta', 'archives' ], true ) && YSRankMathPack::module_active( 'sitemap' ) && method_exists( '\RankMath\Sitemap\Cache', 'invalidate_storage' ) ) {
			\RankMath\Sitemap\Cache::invalidate_storage();
			$sitemap = true;
		}
		YSCachePurger::on_site_wide( __( 'Rank Math 設定', 'ys-mcp' ) );
		$before = [];
		$now    = [];
		$all    = YSRankMathSettingsSchema::keys( $plan['group'] );
		foreach ( $changed as $key ) {
			$before[ $key ] = $plan['changes'][ $key ]['before'];
			$now[ $key ]    = YSRankMathSettingsSchema::display( $key, $all[ $key ], $after );
		}
		return [
			'message'          => '已更新 Rank Math「' . $plan['group'] . '」的 ' . count( $changed ) . ' 個設定。',
			'group'            => $plan['group'],
			'before'           => $before,
			'after'            => $now,
			'flush_scheduled'  => $flush,
			'flush_note'       => $flush ? '網址結構有變：Rank Math 會在下一次後台載入時重建網址規則（照 Rank Math 設定頁的做法）。' : null,
			'kml_updated'      => $kml,
			'sitemap_cleared'  => $sitemap,
			'hash'             => YSRankMathSettingsSchema::hash( $all, $after ),
			'warnings'         => $plan['warn'],
		];
	}

	/**
	 * 檢查輸入並算出要寫的值（驗證、預覽、執行共用；只讀）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array{group: string, label: string, option: string, changes: array<string, array{before: mixed, after: mixed, raw: array<string, mixed>, tone: string}>, warn: string[]}|\WP_Error
	 */
	public static function plan( array $input ) {
		$group = $input['group'] ?? null;
		$spec  = is_string( $group ) ? YSRankMathSettingsSchema::group( $group ) : null;
		if ( null === $spec ) {
			return self::unknown_group( $group );
		}
		$block = self::write_block( $group );
		if ( '' !== $block ) {
			return new \WP_Error( 'ys_mcp_rm_set_not_writable', $block );
		}
		$settings = $input['settings'] ?? null;
		if ( is_object( $settings ) ) {
			$settings = get_object_vars( $settings );
		}
		if ( ! is_array( $settings ) || [] === $settings ) {
			return new \WP_Error( 'ys_mcp_rm_set_nothing', 'settings 要是 {鍵: 新值} 物件，至少一個鍵。' );
		}
		if ( count( $settings ) > self::MAX_KEYS ) {
			return new \WP_Error( 'ys_mcp_rm_set_too_many', '一次最多改 ' . self::MAX_KEYS . ' 個鍵。' );
		}
		$keys = YSRankMathSettingsSchema::keys( $group );
		$raw  = YSRankMathSettingsSchema::raw( $spec['option'] );
		if ( (string) ( $input['expected_hash'] ?? '' ) !== YSRankMathSettingsSchema::hash( $keys, $raw ) ) {
			return new \WP_Error( 'ys_mcp_rm_content_changed', 'content_changed：讀取之後被改過（或 expected_hash 不對）。請重新呼叫 rankmath-settings-get（group=' . $group . '）拿新的 hash。' );
		}
		$changes = [];
		$warn    = [];
		$next    = $raw;
		foreach ( $settings as $key => $value ) {
			$key = (string) $key;
			if ( ! isset( $keys[ $key ] ) ) {
				return self::bad_key( $key, $group );
			}
			$def  = $keys[ $key ];
			$norm = self::normalize( $key, $def, $value, $raw, $warn );
			if ( is_wp_error( $norm ) ) {
				return $norm;
			}
			// 存過、而且意思一樣（例 'on' 與 true、"200" 與 200）就不寫；沒存過的一律寫（不拿自己記的預設值去猜 Rank Math 的預設）。
			$same = true;
			$try  = $raw;
			foreach ( $norm as $rk => $v ) {
				if ( ! array_key_exists( $rk, $raw ) ) {
					$same = false;
				}
				$try[ $rk ] = $v;
			}
			if ( $same && wp_json_encode( YSRankMathSettingsSchema::display( $key, $def, $raw ) ) === wp_json_encode( YSRankMathSettingsSchema::display( $key, $def, $try ) ) ) {
				continue;
			}
			foreach ( $norm as $rk => $v ) {
				$next[ $rk ] = $v;
			}
			$changes[ $key ] = [
				'before' => YSRankMathSettingsSchema::display( $key, $def, $raw ),
				'after'  => null,
				'raw'    => $norm,
				'tone'   => '',
			];
		}
		if ( [] === $changes ) {
			return new \WP_Error( 'ys_mcp_rm_set_nothing', '給的值跟目前一樣，沒有要改的鍵。' );
		}
		// 1.4.0 第五次審查 F1：範本、名稱、地址、麵包屑、llms、RSS 這些文字也不收會讀資料的短代碼（跟目前存的值比，舊的照收並警告）。
		$sc_new = [];
		foreach ( $changes as $change ) {
			foreach ( (array) $change['raw'] as $rk => $v ) {
				$sc_new[ (string) $rk ] = $v;
			}
		}
		$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_fields( $sc_new, static fn( string $rk ) => array_key_exists( $rk, $raw ) ? $raw[ $rk ] : null, 'settings' );
		if ( is_wp_error( $sc ) ) {
			return $sc;
		}
		$warn = array_merge( $warn, $sc );
		foreach ( $changes as $key => &$change ) {
			$change['after'] = YSRankMathSettingsSchema::display( $key, $keys[ $key ], $next );
			$change['tone']  = self::tone( $key, $keys[ $key ], $change['after'], $warn );
		}
		unset( $change );
		self::plan_notes( $group, $changes, $warn );
		return [
			'group'   => $group,
			'label'   => $spec['label'],
			'option'  => $spec['option'],
			'changes' => $changes,
			'warn'    => array_values( array_unique( $warn ) ),
		];
	}

	/**
	 * 不在這組白名單的鍵：說清楚是排除的、在別組，還是不認得。
	 *
	 * @param string $key   鍵。
	 * @param string $group 分組。
	 */
	private static function bad_key( string $key, string $group ): \WP_Error {
		$why = YSRankMathSettingsSchema::excluded_reason( $key );
		if ( '' !== $why ) {
			return new \WP_Error( 'ys_mcp_rm_set_excluded_key', mb_substr( $key, 0, 80 ) . ' 不開放給 YS MCP（' . $why . '）。' );
		}
		$other = YSRankMathSettingsSchema::group_of( $key );
		if ( '' !== $other ) {
			return new \WP_Error( 'ys_mcp_rm_set_wrong_group', mb_substr( $key, 0, 80 ) . ' 在「' . $other . '」分組，不在「' . $group . '」；請用 group=' . $other . '（hash 也要用那一組的）。' );
		}
		return new \WP_Error( 'ys_mcp_rm_set_unknown_key', '「' . $group . '」沒有 ' . mb_substr( $key, 0, 80 ) . ' 這個鍵（或這個站沒有對應的文章類型、分類法）。先用 rankmath-settings-get 看可用的鍵。' );
	}

	/**
	 * 一個鍵的新值 → 要存進 option 的原值（鍵 => 值；圖片會有兩個鍵）。
	 *
	 * @param string               $key   鍵。
	 * @param array<string, mixed> $def   規格。
	 * @param mixed                $value 新值。
	 * @param array<string, mixed> $raw   option 原值。
	 * @param string[]             $warn  提醒（會加）。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function normalize( string $key, array $def, $value, array $raw, array &$warn ) {
		$kind = (string) $def['kind'];
		$bad  = static fn( string $msg ): \WP_Error => new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：' . $msg );
		switch ( $kind ) {
			case 'bool':
				if ( ! is_bool( $value ) ) {
					return $bad( '要是 true 或 false。' );
				}
				return [ $key => YSRankMathSettingsSchema::rm_sanitize( $key, $def, $value ) ];

			case 'enum':
				if ( ! is_string( $value ) && ! is_int( $value ) ) {
					return $bad( '要是字串（choices 的鍵）。' );
				}
				$value   = (string) $value;
				$choices = array_map( 'strval', array_keys( (array) ( $def['choices'] ?? [] ) ) );
				if ( ! in_array( $value, $choices, true ) ) {
					return $bad( '只能是 ' . self::list_text( $choices ) . '。' );
				}
				return [ $key => YSRankMathSettingsSchema::rm_sanitize( $key, $def, $value ) ];

			case 'text':
			case 'html':
				if ( ! is_string( $value ) ) {
					return $bad( '要是字串。' );
				}
				if ( preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value ) ) {
					return $bad( '有控制字元。' );
				}
				$clean = YSRankMathSettingsSchema::rm_sanitize( $key, $def, $value );
				$clean = is_string( $clean ) ? $clean : '';
				$max   = (int) ( $def['max'] ?? 1000 );
				if ( mb_strlen( $clean ) > $max ) {
					return $bad( '超過 ' . $max . ' 字（現在 ' . mb_strlen( $clean ) . ' 字）。' );
				}
				if ( ! empty( $def['required'] ) && '' === trim( $clean ) ) {
					return $bad( '不能是空的。' );
				}
				if ( trim( $clean ) !== trim( $value ) && 'text' === $kind ) {
					$warn[] = sprintf( /* translators: 1: 鍵 2: 整理後的值 */ __( 'cleaned：%1$s 照 Rank Math 的規則整理過（HTML 標籤拿掉、換行與多個空白變一個空白、%%xx 編碼拿掉），存的是：%2$s', 'ys-mcp' ), $key, mb_substr( $clean, 0, 200 ) );
				}
				$soft = (int) ( $def['soft'] ?? 0 );
				if ( $soft > 0 && mb_strlen( $clean ) > $soft ) {
					$warn[] = sprintf( /* translators: 1: 鍵 2: 現在幾字 3: 建議幾字 */ __( 'too_long：%1$s 有 %2$s 字，超過建議的 %3$s 字（中文約一半），搜尋結果可能被截斷。', 'ys-mcp' ), $key, mb_strlen( $clean ), $soft );
				}
				return [ $key => $clean ];

			case 'lines':
				$lines = self::lines( $value );
				if ( is_wp_error( $lines ) ) {
					return $bad( $lines->get_error_message() );
				}
				foreach ( $lines as $line ) {
					if ( false !== strpos( $line, '<' ) || false !== strpos( $line, '>' ) ) {
						return $bad( '不能有 < 或 >。' );
					}
				}
				$joined = implode( "\n", $lines );
				$max    = (int) ( $def['max'] ?? 2000 );
				if ( mb_strlen( $joined ) > $max ) {
					return $bad( '超過 ' . $max . ' 字。' );
				}
				return [ $key => YSRankMathSettingsSchema::rm_sanitize( $key, $def, $joined ) ];

			case 'robots':
				return self::norm_robots( $key, $def, $value, $warn );

			case 'list':
				if ( ! is_array( $value ) || ! self::is_list( $value ) ) {
					return $bad( '要是字串陣列。' );
				}
				$choices = array_map( 'strval', array_keys( (array) ( $def['choices'] ?? [] ) ) );
				$out     = [];
				foreach ( $value as $item ) {
					if ( ! is_string( $item ) || ! in_array( $item, $choices, true ) ) {
						return $bad( '每個值都要是 ' . self::list_text( $choices ) . ' 之一。' );
					}
					if ( ! in_array( $item, $out, true ) ) {
						$out[] = $item;
					}
				}
				return [ $key => array_values( (array) YSRankMathSettingsSchema::rm_sanitize( $key, $def, $out ) ) ];

			case 'adv_robots':
				return self::norm_adv_robots( $key, $def, $value, $raw );

			case 'image':
				return self::norm_image( $key, $value );

			case 'url':
				if ( ! is_string( $value ) ) {
					return $bad( '要是字串（完整網址；空字串＝清掉）。' );
				}
				$value = trim( $value );
				if ( '' === $value ) {
					return [ $key => '' ];
				}
				$url = self::check_url( $value, ! empty( $def['own_site'] ) );
				if ( is_wp_error( $url ) ) {
					return new \WP_Error( $url->get_error_code(), $key . '：' . $url->get_error_message() );
				}
				$clean = YSRankMathSettingsSchema::rm_sanitize( $key, $def, $value );
				if ( $clean !== $value ) {
					return $bad( '網址有 Rank Math 存檔會拿掉的字元（例如 %20 這類編碼或空白），請改用沒有編碼的網址（中文可以直接寫）。' );
				}
				if ( empty( $def['own_site'] ) && ! self::is_own_host( $value ) && 'url' === $key ) {
					$warn[] = sprintf( /* translators: %s: 主機 */ __( 'offsite：url 指向別的網站（%s）；知識圖譜的網址通常是本站首頁。', 'ys-mcp' ), (string) wp_parse_url( $value, PHP_URL_HOST ) );
				}
				return [ $key => $clean ];

			case 'url_lines':
				$lines = self::lines( $value );
				if ( is_wp_error( $lines ) ) {
					return $bad( $lines->get_error_message() );
				}
				if ( count( $lines ) > 30 ) {
					return $bad( '最多 30 個網址。' );
				}
				foreach ( $lines as $line ) {
					$url = self::check_url( $line, false );
					if ( is_wp_error( $url ) ) {
						return new \WP_Error( $url->get_error_code(), $key . '：' . mb_substr( $line, 0, 80 ) . '：' . $url->get_error_message() );
					}
				}
				return [ $key => YSRankMathSettingsSchema::rm_sanitize( $key, $def, implode( PHP_EOL, $lines ) ) ];

			case 'domain_lines':
				$lines = self::lines( $value );
				if ( is_wp_error( $lines ) ) {
					return $bad( $lines->get_error_message() );
				}
				if ( count( $lines ) > 100 ) {
					return $bad( '最多 100 個網域。' );
				}
				foreach ( $lines as $line ) {
					$host = preg_match( '#^https?://#i', $line ) ? (string) wp_parse_url( $line, PHP_URL_HOST ) : rtrim( $line, '/' );
					if ( ! preg_match( '/^(?=.{1,253}$)(?:[\p{L}\p{N}](?:[\p{L}\p{N}-]{0,61}[\p{L}\p{N}])?\.)+[\p{L}]{2,63}$/u', $host ) ) {
						return $bad( '「' . mb_substr( $line, 0, 80 ) . '」不是網域（例 example.com）。' );
					}
				}
				return [ $key => YSRankMathSettingsSchema::rm_sanitize( $key, $def, implode( "\n", $lines ) ) ];

			case 'int':
				if ( ! is_int( $value ) ) {
					return $bad( '要是整數。' );
				}
				$min = (int) ( $def['min'] ?? PHP_INT_MIN );
				$max = (int) ( $def['max_int'] ?? PHP_INT_MAX );
				if ( $value < $min || $value > $max ) {
					return $bad( '要在 ' . $min . '～' . $max . ' 之間。' );
				}
				if ( 'items_per_page' === $key && $value > 1000 ) {
					$warn[] = sprintf( /* translators: %s: 幾筆 */ __( 'large_sitemap：每個網站地圖檔 %s 筆，太多可能讓網站地圖產生變慢或逾時（Rank Math 預設 200）。', 'ys-mcp' ), $value );
				}
				return [ $key => (string) YSRankMathSettingsSchema::rm_sanitize( $key, $def, (string) $value ) ];

			case 'page':
				if ( ! is_int( $value ) || $value < 0 ) {
					return $bad( '要是頁面 ID（整數；0＝不設）。' );
				}
				if ( 0 === $value ) {
					return [ $key => '' ];
				}
				$page = get_post( $value );
				if ( ! $page instanceof \WP_Post || 'page' !== $page->post_type || 'publish' !== $page->post_status ) {
					return $bad( '#' . $value . ' 不是已發布的頁面。' );
				}
				return [ $key => (string) YSRankMathSettingsSchema::rm_sanitize( $key, $def, (string) $value ) ];

			case 'id_list':
				return self::norm_ids( $key, $def, $value );

			case 'separator':
				if ( ! is_string( $value ) ) {
					return $bad( '要是字串。' );
				}
				$value = trim( $value );
				$known = [ '-', '&ndash;', '&mdash;', '&raquo;', '|', '&bull;', '–', '—', '»', '•' ];
				if ( ! in_array( $value, $known, true ) && ( '' === $value || mb_strlen( $value ) > 3 || preg_match( '/[%<>"\\\\]/', $value ) ) ) {
					return $bad( '只能是 -、&ndash;、&mdash;、&raquo;、|、&bull;，或 1～3 個字的自訂符號（不能有 % < > " \\）。' );
				}
				return [ $key => YSRankMathSettingsSchema::rm_sanitize( $key, $def, $value ) ];

			case 'verify':
				if ( ! is_string( $value ) ) {
					return $bad( '要是字串。' );
				}
				$value = trim( $value );
				if ( mb_strlen( $value ) > 500 ) {
					return $bad( '太長（最多 500 字）。' );
				}
				if ( 0 === stripos( $value, '<meta' ) ) {
					if ( ! preg_match( '/content="([^"]+)"/i', $value ) ) {
						return $bad( '貼的 <meta> 沒有 content="…"；只給驗證碼本身也可以。' );
					}
					// Rank Math 只認小寫 <meta 開頭（Str::starts_with），大寫的 <META 會整段被清成空字串。
					$value = '<meta' . substr( $value, 5 );
				}
				$clean = (string) YSRankMathSettingsSchema::rm_sanitize( $key, $def, $value );
				if ( '' !== $clean && ! preg_match( '/^[A-Za-z0-9_\-.:=+\/]{1,200}$/', $clean ) ) {
					return $bad( '驗證碼只能有英數與 - _ . : = + /。' );
				}
				return [ $key => $clean ];

			case 'meta_tags':
				return self::norm_meta_tags( $key, $def, $value );

			case 'robots_txt':
				if ( ! is_string( $value ) ) {
					return $bad( '要是字串（robots.txt 全文）。' );
				}
				$check = self::validate_robots_txt( $value );
				if ( [] !== $check['errors'] ) {
					return $bad( implode( '；', array_slice( $check['errors'], 0, 5 ) ) );
				}
				foreach ( $check['warnings'] as $w ) {
					$warn[] = $w;
				}
				return [ $key => (string) YSRankMathSettingsSchema::rm_sanitize( $key, $def, str_replace( "\r\n", "\n", $value ) ) ];

			case 'email':
				if ( ! is_string( $value ) ) {
					return $bad( '要是字串。' );
				}
				$value = trim( $value );
				if ( '' !== $value && ( ! is_email( $value ) || strlen( $value ) > 100 ) ) {
					return $bad( '不是 Email。' );
				}
				return [ $key => YSRankMathSettingsSchema::rm_sanitize( $key, $def, $value ) ];

			case 'phone':
				if ( ! is_string( $value ) ) {
					return $bad( '要是字串。' );
				}
				$value = trim( $value );
				if ( '' !== $value && ! self::is_phone( $value ) ) {
					return $bad( '電話只能有數字、+、-、空白、括號、.、#，3～30 字。' );
				}
				return [ $key => YSRankMathSettingsSchema::rm_sanitize( $key, $def, $value ) ];

			case 'geo':
				if ( ! is_string( $value ) ) {
					return $bad( '要是字串「緯度, 經度」。' );
				}
				$value = trim( $value );
				if ( '' === $value ) {
					return [ $key => '' ];
				}
				if ( ! preg_match( '/^(-?\d{1,2}(?:\.\d{1,10})?)\s*,\s*(-?\d{1,3}(?:\.\d{1,10})?)$/', $value, $m ) || abs( (float) $m[1] ) > 90 || abs( (float) $m[2] ) > 180 ) {
					return $bad( '要是「緯度, 經度」（例 25.0330, 121.5654；緯度 -90～90、經度 -180～180）。' );
				}
				return [ $key => $m[1] . ', ' . $m[2] ];

			case 'username':
				if ( ! is_string( $value ) ) {
					return $bad( '要是字串。' );
				}
				$value = trim( $value );
				if ( '' !== $value && ! preg_match( '/^@?[A-Za-z0-9_]{1,50}$/', $value ) ) {
					return $bad( 'X 帳號只能有英數與底線（可加 @），不要給網址。' );
				}
				return [ $key => YSRankMathSettingsSchema::rm_sanitize( $key, $def, $value ) ];

			case 'digits':
				if ( ! is_string( $value ) && ! is_int( $value ) ) {
					return $bad( '要是數字字串。' );
				}
				$value   = trim( (string) $value );
				$pattern = 'facebook_admin_id' === $key ? '/^\d{1,30}(?:\s*,\s*\d{1,30}){0,19}$/' : '/^\d{1,30}$/';
				if ( '' !== $value && ! preg_match( $pattern, $value ) ) {
					return $bad( 'facebook_admin_id' === $key ? '只能是數字，多個用逗號分隔。' : '只能是數字。' );
				}
				return [ $key => YSRankMathSettingsSchema::rm_sanitize( $key, $def, $value ) ];

			case 'slug':
				if ( ! is_string( $value ) ) {
					return $bad( '要是字串。' );
				}
				$value = trim( $value, " \t/" );
				if ( ! preg_match( '/^[A-Za-z0-9_-]{1,50}$/', $value ) ) {
					return $bad( '只能有英數、- 與 _，1～50 字，不能是空的。' );
				}
				return [ $key => YSRankMathSettingsSchema::rm_sanitize( $key, $def, $value ) ];

			case 'address':
				return self::norm_address( $key, $def, $value );

			case 'hours':
			case 'phones':
			case 'org_info':
				return self::norm_rows( $key, $def, $value );
		}
		return $bad( '這個鍵不能用 YS MCP 改。' );
	}

	/**
	 * robots。
	 *
	 * @param string               $key   鍵。
	 * @param array<string, mixed> $def   規格。
	 * @param mixed                $value 新值。
	 * @param string[]             $warn  提醒。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function norm_robots( string $key, array $def, $value, array &$warn ) {
		if ( ! is_array( $value ) || ! self::is_list( $value ) ) {
			return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：要是字串陣列，例 ["index"] 或 ["noindex","nofollow"]。' );
		}
		$out = [];
		foreach ( $value as $item ) {
			$item = is_string( $item ) ? strtolower( trim( $item ) ) : '';
			if ( 'follow' === $item ) {
				$warn[] = sprintf( /* translators: %s: 鍵 */ __( 'follow：%s 的 follow 是預設，Rank Math 不存這個值，已略過。', 'ys-mcp' ), $key );
				continue;
			}
			if ( ! in_array( $item, YSRankMathSettingsSchema::ROBOTS, true ) ) {
				return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：只能是 ' . implode( '、', YSRankMathSettingsSchema::ROBOTS ) . '（follow 不用寫）。' );
			}
			if ( ! in_array( $item, $out, true ) ) {
				$out[] = $item;
			}
		}
		if ( in_array( 'index', $out, true ) && in_array( 'noindex', $out, true ) ) {
			return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：index 與 noindex 不能同時有。' );
		}
		return [ $key => array_values( (array) YSRankMathSettingsSchema::rm_sanitize( $key, $def, $out ) ) ];
	}

	/**
	 * 進階 robots：只給要改的子鍵，其他保留目前的值。
	 *
	 * @param string               $key   鍵。
	 * @param array<string, mixed> $def   規格。
	 * @param mixed                $value 新值。
	 * @param array<string, mixed> $raw   option 原值。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function norm_adv_robots( string $key, array $def, $value, array $raw ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) || [] === $value || self::is_list( $value ) ) {
			return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：要是物件，例 {"max-snippet": -1, "max-image-preview": "large"}。' );
		}
		$current = is_array( $raw[ $key ] ?? null ) ? YSRankMathSettingsSchema::adv_display( $raw[ $key ] ) : YSRankMathSettingsSchema::ADV_DEFAULT;
		foreach ( $value as $sub => $v ) {
			if ( ! array_key_exists( (string) $sub, YSRankMathSettingsSchema::ADV_DEFAULT ) ) {
				return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：只能有 max-snippet、max-video-preview、max-image-preview。' );
			}
			if ( false === $v ) {
				$current[ $sub ] = false;
				continue;
			}
			if ( 'max-image-preview' === $sub ) {
				if ( ! in_array( $v, [ 'none', 'standard', 'large' ], true ) ) {
					return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：max-image-preview 只能是 none、standard、large 或 false。' );
				}
			} elseif ( ! is_int( $v ) || $v < -1 || $v > 100000 ) {
				return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：' . $sub . ' 要是 -1（不限）以上的整數，或 false（不輸出）。' );
			}
			$current[ $sub ] = $v;
		}
		return [ $key => YSRankMathSettingsSchema::rm_sanitize( $key, $def, $current ) ];
	}

	/**
	 * 圖片：媒體庫圖片 ID → 網址＋{鍵}_id（同 Rank Math 設定頁的存法）；0／null 清掉。
	 *
	 * @param string $key   鍵。
	 * @param mixed  $value 新值。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function norm_image( string $key, $value ) {
		if ( null === $value || 0 === $value ) {
			return [
				$key         => '',
				$key . '_id' => '',
			];
		}
		if ( ! is_int( $value ) || $value < 1 ) {
			return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：要是媒體庫圖片 ID（整數）；0 或 null＝清掉。' );
		}
		$post = get_post( $value );
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type || ! wp_attachment_is_image( $value ) ) {
			return new \WP_Error( 'ys_mcp_rm_set_bad_media', $key . '：#' . $value . ' 不是媒體庫裡的圖片。' );
		}
		$url = wp_get_attachment_url( $value );
		if ( ! is_string( $url ) || '' === $url ) {
			return new \WP_Error( 'ys_mcp_rm_set_bad_media', $key . '：#' . $value . ' 拿不到圖片網址。' );
		}
		return [
			$key         => esc_url_raw( $url ),
			$key . '_id' => (string) $value,
		];
	}

	/**
	 * ID 清單 → 逗號分隔字串（Rank Math 用 wp_parse_id_list 讀）。
	 *
	 * @param string               $key   鍵。
	 * @param array<string, mixed> $def   規格。
	 * @param mixed                $value 新值。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function norm_ids( string $key, array $def, $value ) {
		if ( is_string( $value ) ) {
			$value = '' === trim( $value ) ? [] : preg_split( '/\s*,\s*/', trim( $value ) );
		}
		if ( ! is_array( $value ) || ! self::is_list( $value ) ) {
			return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：要是 ID 陣列（例 [12, 34]）或逗號分隔字串。' );
		}
		if ( count( $value ) > 200 ) {
			return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：最多 200 個 ID。' );
		}
		$ids = [];
		foreach ( $value as $id ) {
			if ( is_string( $id ) && preg_match( '/^\d{1,20}$/', $id ) ) {
				$id = (int) $id;
			}
			if ( ! is_int( $id ) || $id < 1 ) {
				return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：ID 要是正整數。' );
			}
			$exists = 'exclude_terms' === $key ? get_term( $id ) instanceof \WP_Term : ( 'exclude_users' === $key ? false !== get_userdata( $id ) : get_post( $id ) instanceof \WP_Post );
			if ( ! $exists ) {
				return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：#' . $id . ' 不存在。' );
			}
			if ( ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		return [ $key => (string) YSRankMathSettingsSchema::rm_sanitize( $key, $def, implode( ',', $ids ) ) ];
	}

	/**
	 * 自訂驗證 meta：一行一個 <meta name content>。
	 *
	 * @param string               $key   鍵。
	 * @param array<string, mixed> $def   規格。
	 * @param mixed                $value 新值。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function norm_meta_tags( string $key, array $def, $value ) {
		if ( ! is_string( $value ) ) {
			return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：要是字串（一行一個 <meta>）。' );
		}
		$value = trim( str_replace( "\r\n", "\n", $value ) );
		if ( mb_strlen( $value ) > (int) ( $def['max'] ?? 5000 ) ) {
			return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：超過 ' . (int) ( $def['max'] ?? 5000 ) . ' 字。' );
		}
		$lines = '' === $value ? [] : array_values( array_filter( array_map( 'trim', explode( "\n", $value ) ), 'strlen' ) );
		if ( count( $lines ) > 30 ) {
			return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：最多 30 個 <meta>。' );
		}
		$attr = '(?:name="[^"<>]{1,100}"\s+content="[^"<>]{0,500}"|content="[^"<>]{0,500}"\s+name="[^"<>]{1,100}")';
		foreach ( $lines as $line ) {
			if ( ! preg_match( '#^<meta\s+' . $attr . '\s*/?>$#i', $line ) ) {
				return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：「' . mb_substr( $line, 0, 80 ) . '」不是 <meta name="…" content="…">（只收這種，一行一個）。' );
			}
		}
		return [ $key => (string) YSRankMathSettingsSchema::rm_sanitize( $key, $def, implode( "\n", $lines ) ) ];
	}

	/**
	 * 地址（整個取代）。
	 *
	 * @param string               $key   鍵。
	 * @param array<string, mixed> $def   規格。
	 * @param mixed                $value 新值。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function norm_address( string $key, array $def, $value ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) || ( [] !== $value && self::is_list( $value ) ) ) {
			return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：要是物件 {streetAddress, addressLocality, addressRegion, postalCode, addressCountry}。' );
		}
		$out = [];
		foreach ( YSRankMathSettingsSchema::ADDRESS_FIELDS as $field ) {
			$out[ $field ] = '';
		}
		foreach ( $value as $field => $v ) {
			if ( ! in_array( (string) $field, YSRankMathSettingsSchema::ADDRESS_FIELDS, true ) ) {
				return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：只能有 ' . implode( '、', YSRankMathSettingsSchema::ADDRESS_FIELDS ) . '。' );
			}
			if ( ! is_string( $v ) || mb_strlen( $v ) > 200 || preg_match( '/[<>]/', $v ) ) {
				return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：' . $field . ' 要是 200 字以內的純文字。' );
			}
			$out[ $field ] = trim( $v );
		}
		return [ $key => (array) YSRankMathSettingsSchema::rm_sanitize( $key, $def, $out ) ];
	}

	/**
	 * 營業時間、電話清單、其他組織資訊（整個取代）。
	 *
	 * @param string               $key   鍵。
	 * @param array<string, mixed> $def   規格。
	 * @param mixed                $value 新值。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function norm_rows( string $key, array $def, $value ) {
		$kind   = (string) $def['kind'];
		$fields = 'hours' === $kind ? [ 'day', 'time' ] : ( 'phones' === $kind ? [ 'type', 'number' ] : [ 'type', 'value' ] );
		$shape  = '[{"' . $fields[0] . '": …, "' . $fields[1] . '": …}]';
		if ( ! is_array( $value ) || ! self::is_list( $value ) ) {
			return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：要是陣列 ' . $shape . '；[]＝清掉。' );
		}
		if ( count( $value ) > 50 ) {
			return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：最多 50 筆。' );
		}
		$out = [];
		foreach ( $value as $i => $row ) {
			if ( is_object( $row ) ) {
				$row = get_object_vars( $row );
			}
			$n = $i + 1;
			if ( ! is_array( $row ) || array_diff( array_keys( $row ), $fields ) || ! isset( $row[ $fields[0] ], $row[ $fields[1] ] ) || ! is_string( $row[ $fields[0] ] ) || ! is_string( $row[ $fields[1] ] ) ) {
				return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：第 ' . $n . ' 筆要是 {"' . $fields[0] . '": 字串, "' . $fields[1] . '": 字串}。' );
			}
			$a = trim( $row[ $fields[0] ] );
			$b = trim( $row[ $fields[1] ] );
			if ( 'hours' === $kind ) {
				if ( ! in_array( $a, YSRankMathSettingsSchema::DAYS, true ) ) {
					return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：第 ' . $n . ' 筆的 day 只能是 ' . implode( '、', YSRankMathSettingsSchema::DAYS ) . '。' );
				}
				if ( ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)-([01]\d|2[0-4]):([0-5]\d)$/', $b ) ) {
					return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：第 ' . $n . ' 筆的 time 要是 HH:MM-HH:MM（例 09:00-17:00）。' );
				}
			} elseif ( 'phones' === $kind ) {
				if ( ! isset( YSRankMathSettingsSchema::phone_type_choices()[ $a ] ) ) {
					return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：第 ' . $n . ' 筆的 type 只能是 ' . implode( '、', array_keys( YSRankMathSettingsSchema::phone_type_choices() ) ) . '。' );
				}
				if ( ! self::is_phone( $b ) ) {
					return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：第 ' . $n . ' 筆的 number 不是電話號碼。' );
				}
			} else {
				if ( ! isset( YSRankMathSettingsSchema::org_info_types()[ $a ] ) ) {
					return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：第 ' . $n . ' 筆的 type 只能是 ' . implode( '、', array_keys( YSRankMathSettingsSchema::org_info_types() ) ) . '。' );
				}
				if ( '' === $b || mb_strlen( $b ) > 200 || preg_match( '/[<>]/', $b ) ) {
					return new \WP_Error( 'ys_mcp_rm_set_bad_value', $key . '：第 ' . $n . ' 筆的 value 要是 1～200 字的純文字。' );
				}
			}
			$out[] = [
				$fields[0] => $a,
				$fields[1] => $b,
			];
		}
		return [ $key => [] === $out ? [] : (array) YSRankMathSettingsSchema::rm_sanitize( $key, $def, $out ) ];
	}

	/**
	 * robots.txt 的基本檢查（長度、控制字元、HTML、每行「欄位: 值」、Sitemap 要完整網址、Crawl-delay 要數字）。
	 *
	 * @param string $text robots.txt 全文。
	 * @return array{errors: string[], warnings: string[]}
	 */
	public static function validate_robots_txt( string $text ): array {
		$errors = [];
		$warn   = [];
		if ( strlen( $text ) > YSRankMathSettingsSchema::ROBOTS_TXT_MAX ) {
			return [
				'errors'   => [ 'robots.txt 超過 ' . YSRankMathSettingsSchema::ROBOTS_TXT_MAX . ' 位元組。' ],
				'warnings' => [],
			];
		}
		if ( '' !== $text && '' === wp_check_invalid_utf8( $text ) ) {
			$errors[] = '不是合法的 UTF-8 文字。';
		}
		if ( preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text ) ) {
			$errors[] = '有控制字元。';
		}
		if ( preg_match( '/<[a-z!\/?]/i', $text ) ) {
			$errors[] = '不能有 HTML 標籤（Rank Math 存檔會拿掉）。';
		}
		$agent       = '';
		$seen_agent  = false;
		$block_all   = false;
		$lines       = preg_split( '/\r\n|\r|\n/', $text );
		foreach ( (array) $lines as $i => $line ) {
			$n    = $i + 1;
			$line = trim( (string) preg_replace( '/#.*$/', '', (string) $line ) );
			if ( '' === $line ) {
				continue;
			}
			if ( ! preg_match( '/^([A-Za-z][A-Za-z-]*)\s*:\s*(.*)$/', $line, $m ) ) {
				$errors[] = '第 ' . $n . ' 行格式不對（要是「欄位: 值」，例 Disallow: /wp-admin/）。';
				continue;
			}
			$field = strtolower( $m[1] );
			$val   = trim( $m[2] );
			if ( ! in_array( $field, self::ROBOTS_TXT_FIELDS, true ) ) {
				$warn[] = sprintf( /* translators: 1: 第幾行 2: 欄位 */ __( 'robots_unknown_field：第 %1$s 行的「%2$s」不是常見的 robots.txt 欄位，搜尋引擎可能會忽略。', 'ys-mcp' ), $n, mb_substr( $m[1], 0, 40 ) );
			}
			switch ( $field ) {
				case 'user-agent':
					$agent      = $val;
					$seen_agent = true;
					break;
				case 'allow':
				case 'disallow':
					if ( ! $seen_agent ) {
						$warn[] = sprintf( /* translators: 1: 第幾行 2: 指令 */ __( 'robots_no_agent：第 %1$s 行的 %2$s 前面沒有 User-agent，搜尋引擎會忽略。', 'ys-mcp' ), $n, $m[1] );
					}
					if ( '' !== $val && '/' !== $val[0] && '*' !== $val[0] ) {
						$warn[] = sprintf( /* translators: %s: 第幾行 */ __( 'robots_path：第 %s 行的路徑通常要以 / 開頭。', 'ys-mcp' ), $n );
					}
					if ( 'disallow' === $field && '*' === $agent && self::blocks_everything( $val ) ) {
						$block_all = true;
					}
					break;
				case 'sitemap':
					$parts = wp_parse_url( $val );
					if ( ! is_array( $parts ) || ! isset( $parts['host'] ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true ) ) {
						$errors[] = '第 ' . $n . ' 行的 Sitemap 要是完整網址（http:// 或 https:// 開頭）。';
					}
					break;
				case 'crawl-delay':
					if ( ! preg_match( '/^\d+(?:\.\d+)?$/', $val ) ) {
						$errors[] = '第 ' . $n . ' 行的 Crawl-delay 要是數字（秒）。';
					}
					break;
			}
		}
		if ( $block_all ) {
			$warn[] = __( 'block_all：User-agent: * 加上 Disallow: /（或 /*、*）會擋掉所有搜尋引擎爬整個網站，網站會從搜尋結果消失。', 'ys-mcp' );
		}
		return [
			'errors'   => $errors,
			'warnings' => array_values( array_unique( $warn ) ),
		];
	}

	/**
	 * Disallow 的值是不是等於擋整站（/、/*、*，可帶行尾註解）。
	 *
	 * @param string $val Disallow 的值。
	 */
	private static function blocks_everything( string $val ): bool {
		$val = trim( (string) preg_replace( '/#.*$/', '', $val ) );
		return in_array( $val, [ '/', '/*', '*' ], true );
	}


	/* ───────────── 提醒與預覽 ───────────── */

	/**
	 * 一個鍵的預覽色調（noindex 等是 danger、改網址的是 warning），順便加提醒。
	 *
	 * @param string               $key   鍵。
	 * @param array<string, mixed> $def   規格。
	 * @param mixed                $after 改後顯示值。
	 * @param string[]             $warn  提醒。
	 */
	private static function tone( string $key, array $def, $after, array &$warn ): string {
		if ( 'robots' === $def['kind'] && is_array( $after ) && in_array( 'noindex', $after, true ) ) {
			$warn[] = sprintf( /* translators: %s: 鍵 */ __( 'noindex：%s 設成 noindex，套用的頁面會從搜尋引擎消失，要恢復得等重新收錄。', 'ys-mcp' ), $key );
			return 'danger';
		}
		if ( 'robots_txt' === $def['kind'] && is_string( $after ) && preg_match( '/^\s*disallow\s*:\s*(?:\/\*?|\*)\s*(?:#.*)?$/mi', $after ) ) {
			// 任何 User-agent 底下擋整站（/、/*、*）都標紅；User-agent: * 的另有 block_all 提醒。
			return 'danger';
		}
		if ( in_array( $key, self::flush_fields(), true ) ) {
			$warn[] = sprintf( /* translators: %s: 鍵 */ __( 'url_change：%s 會改變網址或連結屬性，Rank Math 會重建網址規則；舊網址的收錄與外部連結可能受影響。', 'ys-mcp' ), $key );
			return 'warning';
		}
		if ( in_array( $key, [ 'disable_author_archives', 'disable_date_archives' ], true ) && true === $after ) {
			$warn[] = sprintf( /* translators: %s: 鍵 */ __( 'archive_off：%s 開啟後這類彙整頁會轉到首頁。', 'ys-mcp' ), $key );
			return 'warning';
		}
		if ( preg_match( '/^(pt|tax)_.+_sitemap$/', $key ) && false === $after ) {
			$warn[] = sprintf( /* translators: %s: 鍵 */ __( 'sitemap_off：%s 關掉後這類內容不會出現在網站地圖。', 'ys-mcp' ), $key );
			return 'warning';
		}
		if ( in_array( $key, [ 'exclude_posts', 'exclude_terms', 'exclude_roles', 'exclude_users' ], true ) ) {
			return 'warning';
		}
		if ( in_array( $key, [ 'headless_support', 'title_separator', 'homepage_title', 'robots_global', 'advanced_robots_global' ], true ) ) {
			return 'warning';
		}
		return '';
	}

	/**
	 * 整組的提醒。
	 *
	 * @param string                              $group   分組。
	 * @param array<string, array<string, mixed>> $changes 變更。
	 * @param string[]                            $warn    提醒。
	 */
	private static function plan_notes( string $group, array $changes, array &$warn ): void {
		if ( 'homepage' === $group && 'page' === get_option( 'show_on_front' ) ) {
			$warn[] = __( 'static_front_page：首頁是靜態頁面，這組設定不會出現在前台首頁（改那一頁自己的 SEO：rankmath-post-seo-update）。', 'ys-mcp' );
		}
		if ( isset( $changes['breadcrumbs'] ) && true === $changes['breadcrumbs']['after'] ) {
			$warn[] = __( 'breadcrumbs_theme：佈景主題要放 rank_math_the_breadcrumbs() 或 [rank_math_breadcrumb] 短碼，麵包屑才會顯示。', 'ys-mcp' );
		}
		if ( isset( $changes['headless_support'] ) ) {
			$warn[] = __( 'headless：無頭模式會開放 Rank Math 的 getHead REST 端點給前端取 head。', 'ys-mcp' );
		}
	}

	/**
	 * 預覽用的值。
	 *
	 * @param mixed $value 值。
	 */
	private static function show( $value ): string {
		if ( null === $value ) {
			return __( '（沒設，用 Rank Math 預設）', 'ys-mcp' );
		}
		if ( true === $value ) {
			return __( '開', 'ys-mcp' );
		}
		if ( false === $value ) {
			return __( '關', 'ys-mcp' );
		}
		if ( is_array( $value ) ) {
			return [] === $value ? __( '（空）', 'ys-mcp' ) : (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		$value = (string) $value;
		return '' === $value ? __( '（空）', 'ys-mcp' ) : mb_substr( $value, 0, 1500 );
	}

	/* ───────────── 寫入 ───────────── */

	/**
	 * 寫整個 option（照 Rank Math Abilities 的 save_and_reset）。
	 *
	 * @param string               $type  titles／general／sitemap。
	 * @param array<string, mixed> $value 新的整個 option。
	 */
	private static function save( string $type, array $value ): void {
		$args = [
			'general' => null,
			'titles'  => null,
			'sitemap' => null,
		];
		$args[ $type ] = $value;
		if ( class_exists( '\RankMath\Helper' ) && method_exists( '\RankMath\Helper', 'update_all_settings' ) ) {
			\RankMath\Helper::update_all_settings( $args['general'], $args['titles'], $args['sitemap'] );
		} else {
			update_option( YSRankMathSettingsSchema::OPTIONS[ $type ], $value );
		}
		if ( function_exists( 'rank_math' ) && isset( rank_math()->settings ) && method_exists( rank_math()->settings, 'reset' ) ) {
			rank_math()->settings->reset();
		}
	}

	/**
	 * 讀回（先清 option 快取，拿資料庫裡的值）。
	 *
	 * @param string $type titles／general／sitemap。
	 * @return array<string, mixed>
	 */
	private static function fresh( string $type ): array {
		wp_cache_delete( YSRankMathSettingsSchema::OPTIONS[ $type ], 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return YSRankMathSettingsSchema::raw( $type );
	}

	/**
	 * 改了要重建網址規則的鍵（套 Rank Math 的 filter rank_math/flush_fields）。
	 *
	 * @return string[]
	 */
	public static function flush_fields(): array {
		$fields = apply_filters( 'rank_math/flush_fields', YSRankMathSettingsSchema::FLUSH_FIELDS );
		return is_array( $fields ) ? array_values( array_unique( array_merge( YSRankMathSettingsSchema::FLUSH_FIELDS, array_map( 'strval', $fields ) ) ) ) : YSRankMathSettingsSchema::FLUSH_FIELDS;
	}

	/** 照 Rank Math：Helper::schedule_flush_rewrite()（下一次後台 init 時 flush_rewrite_rules）。 */
	private static function schedule_flush(): void {
		if ( class_exists( '\RankMath\Helper' ) && method_exists( '\RankMath\Helper', 'schedule_flush_rewrite' ) ) {
			\RankMath\Helper::schedule_flush_rewrite();
			return;
		}
		update_option( 'rank_math_flush_rewrite', 1 );
	}

	/* ───────────── 小工具 ───────────── */

	/**
	 * 一行一個的字串或字串陣列 → 去空白、去空行的清單。
	 *
	 * @param mixed $value 值。
	 * @return string[]|\WP_Error
	 */
	private static function lines( $value ) {
		if ( is_string( $value ) ) {
			$value = preg_split( '/\r\n|\r|\n/', $value );
		}
		if ( ! is_array( $value ) || ! self::is_list( $value ) ) {
			return new \WP_Error( 'ys_mcp_rm_set_bad_value', '要是字串陣列，或一行一個的字串。' );
		}
		$out = [];
		foreach ( $value as $line ) {
			if ( ! is_string( $line ) ) {
				return new \WP_Error( 'ys_mcp_rm_set_bad_value', '每一行都要是字串。' );
			}
			if ( preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $line ) ) {
				return new \WP_Error( 'ys_mcp_rm_set_bad_value', '有控制字元。' );
			}
			$line = trim( $line );
			if ( '' !== $line && ! in_array( $line, $out, true ) ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	/**
	 * 完整的 http(s) 網址（own_site＝只能本站）。
	 *
	 * @param string $url      網址。
	 * @param bool   $own_site 只能本站。
	 * @return true|\WP_Error
	 */
	private static function check_url( string $url, bool $own_site ) {
		if ( strlen( $url ) > 2000 || preg_match( '/[\x00-\x20\x7f\\\\<>"]/', $url ) ) {
			return new \WP_Error( 'ys_mcp_rm_set_bad_url', '網址太長或有空白、控制字元、< > " \\。' );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) || '' === $parts['host'] || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true ) ) {
			return new \WP_Error( 'ys_mcp_rm_set_bad_url', '要是完整的網址（http:// 或 https:// 開頭）。' );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return new \WP_Error( 'ys_mcp_rm_set_bad_url', '網址不能有帳號密碼。' );
		}
		if ( $own_site && ! self::is_own_host( $url ) ) {
			return new \WP_Error( 'ys_mcp_rm_set_offsite', '只能是本站（' . (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) . '）的網址（Rank Math 用 wp_safe_redirect／站內連結，外站網址不會生效）。' );
		}
		return true;
	}

	/**
	 * 網址的主機是不是本站。
	 *
	 * @param string $url 網址。
	 */
	private static function is_own_host( string $url ): bool {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		return '' !== $host && 0 === strcasecmp( $host, $home );
	}

	/**
	 * 電話號碼。
	 *
	 * @param string $value 值。
	 */
	private static function is_phone( string $value ): bool {
		return (bool) preg_match( '/^\+?[0-9][0-9 \-().#]{2,29}$/', $value );
	}

	/**
	 * 是不是從 0 開始的連續陣列（JSON 陣列）。
	 *
	 * @param array<mixed> $value 值。
	 */
	private static function is_list( array $value ): bool {
		return [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	/**
	 * 選項清單（太長就截斷）。
	 *
	 * @param string[] $choices 選項。
	 */
	private static function list_text( array $choices ): string {
		$text = implode( '、', array_slice( $choices, 0, 30 ) );
		return count( $choices ) > 30 ? $text . '…（共 ' . count( $choices ) . ' 個，見 rankmath-settings-get 的 choices）' : $text;
	}
}
