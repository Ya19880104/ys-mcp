<?php
/**
 * multilingual 工具包（TranslatePress＋ys-translatepress-addons／ys-AITranslate-via-Translatepress）
 *
 * 依賴分兩層：
 * - 包：TranslatePress 本體；沒有就整包不註冊。
 * - 單一工具：content_rules 模組 → visibility-get／visibility-set／type-rules-set；seo 模組＋slug 翻譯 → slug-get；
 *   AI 供應商可用 → ai-translate-estimate／ai-translate-post。模組沒開的工具不註冊（不是註冊了再回錯）。
 *
 * 不提供 slug-set（ys-tp 的 slug 唯一性檢查與寫入是 private 且只讀 $_POST）。
 * ai-translate-post 永遠要核准；AI 譯文寫 status 1。
 *
 * @package YangSheep\MCP\Tools\Multilingual
 */

namespace YangSheep\MCP\Tools\Multilingual;

use YangSheep\MCP\I18n\YSI18n;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSAbstractPack;

defined( 'ABSPATH' ) || exit;

final class YSMultilingualPack extends YSAbstractPack {

	/** 1.8.0：目標語言參數的說明（1: 可用的語言 2: 預設語言），語言代碼每個網站不同，先查譯文再代入。 */
	public const TARGET_TEXT = '目標語言代碼（大小寫要完全一致）：%1$s。預設語言 %2$s 不能當目標。';

	/** 1.8.0：還沒設定目標語言時的說明。 */
	public const NO_TARGET_TEXT = '目標語言代碼（大小寫要完全一致）。預設語言 %s 不能當目標。';

	public function slug(): string {
		return 'multilingual';
	}

	public function label(): string {
		return '多語（TranslatePress）';
	}

	public function description(): string {
		return 'TranslatePress 多語：語言清單、逐頁逐語言譯文讀寫、偵測頁面字串、逐篇與類型的語言隱藏、slug 讀取、AI 翻譯單頁（需核准）。';
	}

	public function dependency(): bool {
		return YSMultilingualEnv::tp_available();
	}

	public function guides(): array {
		return [ 'multilingual' ];
	}

	public function abilities(): array {
		$tp_cap   = YSMultilingualEnv::translating_cap();
		$targets  = YSMultilingualEnv::target_languages();
		$all      = YSMultilingualEnv::published_languages();
		$post_id  = [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '文章或頁面 ID。',
		];
		$language = [
			'type'        => 'string',
			'description' => [] !== $targets
				? sprintf( YSI18n::ai( self::TARGET_TEXT ), implode( 'zh' === YSI18n::ai_language() ? '、' : ', ', $targets ), YSMultilingualEnv::default_language() )
				: sprintf( YSI18n::ai( self::NO_TARGET_TEXT ), YSMultilingualEnv::default_language() ),
		];
		if ( [] !== $targets ) {
			$language['enum'] = $targets;
		}
		$status_list = [
			'type'        => 'array',
			'items'       => [
				'type' => 'integer',
				'enum' => [ 0, 1, 2, 3 ],
			],
			'uniqueItems' => true,
		];
		$ai_input = [
			'post_id'        => $post_id,
			'language'       => $language,
			'only_status'    => [
				'type'        => 'array',
				'items'       => [
					'type' => 'integer',
					'enum' => YSMultilingualAi::ALLOWED_STATUS,
				],
				'uniqueItems' => true,
				'description' => '要翻哪些狀態，預設 [0]（只翻未翻譯）。可用 0、1、3；人工審過（2）永遠不送 AI。',
			],
			'max_strings'    => [
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => 1000,
				'description' => '最多翻幾筆，預設 200。',
			],
			'include_shared' => [
				'type'        => 'boolean',
				'description' => '是否包含也用在其他頁面的字串，預設 true。',
			],
		];

		$tools = [
			'languages-list'      => [
				'label'        => '列出網站語言',
				'description'  => '回傳預設語言、各語言（代碼、名稱、網址前綴、是否發佈、翻譯資料表是否存在、已翻譯比例）、ys-translatepress-addons 各模組開關、AI 供應商（不含金鑰）、內容類型的語言規則。多語操作前先呼叫一次。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => $tp_cap,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ self::class, 'languages_list' ],
				'permission'   => [ YSMultilingualStrings::class, 'can_translate' ],
			],
			'post-strings-get'    => [
				'label'        => '讀取一頁的原文與譯文',
				'description'  => '讀某頁在某語言的所有可翻譯字串（TranslatePress 從頁面抽出的片段）：original_id、原文、目前譯文、狀態（0 未翻譯、1 機器翻譯、2 人工審過、3 相似譯文）、shared_by_posts（同一段文字用在幾篇）。discovered=false 表示這頁還沒被偵測，請先用 multilingual-post-discover。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => $tp_cap,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'  => $post_id,
						'language' => $language,
						'status'   => $status_list + [ 'description' => '只看這些狀態，例 [0] 只看未翻譯；不帶＝全部。' ],
						'page'     => [ 'type' => 'integer', 'minimum' => 1, 'description' => '頁碼，預設 1。' ],
						'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => '每頁筆數，預設 50、上限 200。' ],
					],
					'required'             => [ 'post_id', 'language' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSMultilingualStrings::class, 'post_strings' ],
				'permission'   => [ YSMultilingualStrings::class, 'can_translate_post' ],
			],
			'strings-search'      => [
				'label'        => '搜尋原文或譯文',
				'description'  => '在某語言的翻譯資料裡搜尋原文或譯文（至少 2 個字），回傳 original_id、原文、譯文、狀態與用到它的文章 ID。適合找「某句話在哪裡、翻成什麼」。外掛與主題的介面文字不在範圍。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => $tp_cap,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'language' => $language,
						'query'    => [ 'type' => 'string', 'minLength' => 2, 'maxLength' => 200, 'description' => '搜尋字。' ],
						'in'       => [ 'type' => 'string', 'enum' => [ 'original', 'translated', 'both' ], 'description' => '搜尋原文、譯文或兩者，預設 both。' ],
						'page'     => [ 'type' => 'integer', 'minimum' => 1, 'description' => '頁碼，預設 1。' ],
						'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => '每頁筆數，預設 50、上限 200。' ],
					],
					'required'             => [ 'language', 'query' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSMultilingualStrings::class, 'search' ],
				'permission'   => [ YSMultilingualStrings::class, 'can_translate' ],
			],
			'translations-update' => [
				'label'        => '寫入譯文',
				'description'  => '寫入某語言的譯文（1～200 筆）。每筆帶 original_id、translated、expected_translated（目前譯文，未翻譯填空字串；不符就跳過，防止蓋掉別人剛改的）。reviewed=true 寫成「人工審過」，否則寫成「機器翻譯」；translated 空字串＝清掉譯文。同一段文字用在多頁時會一起改（回覆會提醒）。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => $tp_cap,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'language' => $language,
						'items'    => [
							'type'     => 'array',
							'minItems' => 1,
							'maxItems' => 200,
							'items'    => [
								'type'                 => 'object',
								'properties'           => [
									'original_id'         => [ 'type' => 'integer', 'minimum' => 1 ],
									'translated'          => [ 'type' => 'string', 'maxLength' => 20000 ],
									'expected_translated' => [ 'type' => 'string', 'description' => '目前譯文（從 post-strings-get 讀到的 translated）。' ],
									'reviewed'            => [ 'type' => 'boolean', 'description' => '確定是人審過的才帶 true。' ],
								],
								'required'             => [ 'original_id', 'translated', 'expected_translated' ],
								'additionalProperties' => false,
							],
						],
					],
					'required'             => [ 'language', 'items' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSMultilingualStrings::class, 'update' ],
				'permission'   => [ YSMultilingualStrings::class, 'can_translate' ],
			],
			'post-discover'       => [
				'label'        => '偵測一頁的可翻譯字串',
				'description'  => 'TranslatePress 只有在有人用某語言瀏覽頁面時才會抓出字串。這個工具由伺服器用各語言網址請求一次這頁，讓字串出現在 post-strings-get。只支援已發佈的頁面；TranslatePress 自動翻譯開著時拒絕（瀏覽會觸發計費的機器翻譯）。改過原文後也可以再跑一次。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => $tp_cap,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'   => $post_id,
						'languages' => [
							'type'        => 'array',
							'items'       => $language,
							'uniqueItems' => true,
							'description' => '要偵測的語言，不帶＝全部非預設語言。',
						],
					],
					'required'             => [ 'post_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSMultilingualStrings::class, 'discover' ],
				'permission'   => [ YSMultilingualStrings::class, 'can_translate_post' ],
			],
		];

		if ( YSMultilingualEnv::content_rules_available() ) {
			$lang_list = [
				'type'        => 'array',
				'items'       => [ 'type' => 'string' ] + ( [] !== $all ? [ 'enum' => $all ] : [] ),
				'uniqueItems' => true,
			];
			$tools['post-visibility-get'] = [
				'label'        => '讀取一頁的語言可見度',
				'description'  => '讀某頁的逐篇語言規則（mode：inherit 跟隨類型、all 所有語言、exclude 在列出的語言隱藏、include 只在列出的語言顯示）、各語言最終是否隱藏、類型層級是否隱藏、被隱藏時的重導設定。回傳的 expected 可直接給 post-visibility-set 用。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => $tp_cap,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'post_id' => $post_id ],
					'required'             => [ 'post_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSMultilingualVisibility::class, 'get' ],
				'permission'   => [ YSMultilingualStrings::class, 'can_translate_post' ],
			];
			$tools['post-visibility-set'] = [
				'label'        => '設定一頁在哪些語言隱藏',
				'description'  => '設定某頁的逐篇語言規則。被隱藏的語言版本在列表不出現，直接開網址會被重導（預設 302）。可隨時改回。要帶 expected_mode、expected_list（先用 post-visibility-get 讀）。有人正在編輯器編輯這篇時會拒絕。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => $tp_cap,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'       => $post_id,
						'mode'          => [ 'type' => 'string', 'enum' => YSMultilingualVisibility::MODES, 'description' => 'inherit 跟隨類型、all 所有語言顯示、exclude 在 list 的語言隱藏、include 只在 list 的語言顯示。' ],
						'list'          => $lang_list + [ 'description' => '語言代碼（大小寫完全一致）；inherit／all 不用帶。' ],
						'expected_mode' => [ 'type' => 'string', 'enum' => YSMultilingualVisibility::MODES, 'description' => '目前的 mode。' ],
						'expected_list' => $lang_list + [ 'description' => '目前的 list。' ],
					],
					'required'             => [ 'post_id', 'mode', 'expected_mode', 'expected_list' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSMultilingualVisibility::class, 'set' ],
				'permission'   => [ YSMultilingualStrings::class, 'can_translate_post' ],
			];
			$tools['type-rules-set']      = [
				'label'        => '設定整個內容類型的語言規則',
				'description'  => '設定整個內容類型（例如文章、頁面）是否套用語言規則、在哪些語言整批隱藏、被隱藏時導去哪裡。影響很大：例如整批文章在英文版消失，對 SEO 有影響。要帶 expected（目前值，從 multilingual-languages-list 的 content_types 取得）。全站的重導方式（301／302／404）不能用這個改。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'manage_options',
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_type'   => [ 'type' => 'string', 'enum' => YSMultilingualVisibility::candidate_types(), 'description' => '內容類型。' ],
						'apply_rules' => [ 'type' => 'boolean', 'description' => '這個類型是否套用語言規則。' ],
						'hide'        => [
							'type'                 => 'object',
							'additionalProperties' => [ 'type' => 'boolean' ],
							'description'          => '{ 語言代碼: true 隱藏／false 顯示 }。',
						],
						'fallback'    => [ 'type' => 'string', 'description' => '被隱藏時導去哪：inherit（用全站預設）、home、post_archive、cpt_archive、page:{頁面 ID}。' ],
						'expected'    => [
							'type'        => 'object',
							'description' => '要改的每一項的目前值：{ apply_rules, hide: { 語言: bool }, fallback }。',
						],
					],
					'required'             => [ 'post_type', 'expected' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSMultilingualVisibility::class, 'set_type_rules' ],
				'permission'   => [ YSMultilingualVisibility::class, 'can_manage' ],
				'validate'     => [ YSMultilingualVisibility::class, 'validate_type_rules' ],
			];
		}

		if ( YSMultilingualEnv::slugs_available() ) {
			$tools['slug-get'] = [
				'label'        => '讀取各語言的網址 slug',
				'description'  => '讀某頁或某分類項目在各語言的網址 slug 與完整網址（ys-translatepress-addons 的 slug 翻譯）。post_id 與 term_id 二選一。v0.1 沒有改 slug 的工具。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => $tp_cap,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id' => $post_id,
						'term_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => '分類項目 ID。' ],
					],
					'additionalProperties' => false,
				],
				'execute'      => [ YSMultilingualVisibility::class, 'slugs' ],
				'permission'   => [ YSMultilingualVisibility::class, 'can_read_slug' ],
			];
		}

		if ( null !== YSMultilingualAi::provider_info() ) {
			$tools['ai-translate-estimate'] = [
				'label'        => 'AI 翻譯估價（不花錢）',
				'description'  => '估算用 AI 翻某一頁某一個語言要送幾筆字串、多少字元、用哪個供應商與模型。不呼叫 AI、不花錢。執行前一定先估價並告訴使用者。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => $ai_input,
					'required'             => [ 'post_id', 'language' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSMultilingualAi::class, 'estimate' ],
				'permission'   => [ YSMultilingualAi::class, 'can_use' ],
			];
			$tools['ai-translate-post']     = [
				'label'        => 'AI 翻譯一頁（花 API 費用）',
				'description'  => '用 AI 翻某一頁某一個語言（只翻這一頁的字串，不會翻全站）。會花 API 費用，一律要網站管理員核准。參數要和估價時相同，並帶 expected_strings（估價回傳的 strings）；執行時字串數超過核准時的 110% 會停下。譯文寫成「機器翻譯」狀態，人工審過的字串不會被覆寫。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'manage_options',
				'idempotent'   => false,
				'always_approval' => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => $ai_input + [
						'expected_strings' => [
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => 1000,
							'description' => 'multilingual-ai-translate-estimate 回傳的 strings。',
						],
					],
					'required'             => [ 'post_id', 'language', 'expected_strings' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSMultilingualAi::class, 'translate' ],
				'permission'   => [ YSMultilingualAi::class, 'can_use' ],
				'validate'     => [ YSMultilingualAi::class, 'validate_translate' ],
			];
		}

		return $tools;
	}

	/**
	 * #1 languages-list。
	 *
	 * @param mixed $input 輸入（不使用）。
	 * @return array<string, mixed>
	 */
	public static function languages_list( $input = null ): array {
		unset( $input );
		global $wpdb;
		$default   = YSMultilingualEnv::default_language();
		$published = YSMultilingualEnv::published_languages();
		$targets   = YSMultilingualEnv::target_languages();
		$codes     = array_values( array_unique( array_merge( [ $default ], $published, $targets ) ) );
		$names     = YSMultilingualEnv::language_names( $codes );
		$slugs     = YSMultilingualEnv::url_slugs();
		$languages = [];
		foreach ( $codes as $code ) {
			$entry = [
				'code'       => $code,
				'name'       => $names[ $code ] ?? $code,
				'url_slug'   => $slugs[ $code ] ?? '',
				'is_default' => $code === $default,
				'published'  => in_array( $code, $published, true ),
				'home_url'   => YSMultilingualEnv::url_for_language( $code, home_url( '/' ) ),
			];
			if ( $code !== $default ) {
				$exists                     = YSMultilingualEnv::dictionary_exists( $code );
				$entry['dictionary_exists'] = $exists;
				if ( $exists ) {
					$table = YSMultilingualEnv::dictionary_table( $code );
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- 表名來自 TP
					$row                       = $wpdb->get_row( "SELECT COUNT(*) AS total, SUM( CASE WHEN status <> 0 AND translated IS NOT NULL AND translated <> '' THEN 1 ELSE 0 END ) AS done FROM {$table} WHERE original <> ''", ARRAY_A );
					$total                     = (int) ( $row['total'] ?? 0 );
					$done                      = (int) ( $row['done'] ?? 0 );
					$entry['strings_total']    = $total;
					$entry['strings_done']     = $done;
					$entry['translated_ratio'] = $total > 0 ? round( $done / $total, 3 ) : 0;
				}
			}
			$languages[] = $entry;
		}

		$warnings = [];
		if ( YSMultilingualEnv::tp_machine_translation_on() ) {
			$warnings[] = 'TranslatePress 自動翻譯開著：有人用其他語言瀏覽頁面就會觸發計費的機器翻譯；multilingual-post-discover 會拒絕執行。';
		}
		if ( YSMultilingualEnv::ystp_auto_ai_on() ) {
			$warnings[] = 'ys-translatepress-addons 的「存檔後自動 AI 翻譯」開著：任何工具存已發佈文章都會排程翻「全站」待翻字串（費用沒有上限）。改文章前要先告訴使用者。';
		}

		$out = [
			'translatepress'   => YSMultilingualEnv::tp_version(),
			'default'          => $default,
			'languages'        => $languages,
			'ys_tp_addons'     => defined( 'YS_TP_VERSION' ) ? (string) YS_TP_VERSION : null,
			'modules'          => YSMultilingualEnv::ystp_modules(),
			'slug_translation' => YSMultilingualEnv::slugs_available(),
			'ai_provider'      => YSMultilingualAi::provider_info() ?? [ 'source' => 'none' ],
			'warnings'         => $warnings,
		];
		if ( YSMultilingualEnv::content_rules_available() ) {
			$out['content_types']     = array_map( [ YSMultilingualVisibility::class, 'type_rule' ], YSMultilingualVisibility::candidate_types() );
			$out['redirect_settings'] = YSMultilingualVisibility::redirect_settings();
		}
		return $out;
	}
}
