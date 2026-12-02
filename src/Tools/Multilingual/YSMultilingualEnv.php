<?php
/**
 * multilingual：依賴偵測與 TranslatePress 橋接
 *
 * 兩層偵測（規格 §0.6、§7.1）：
 * - 包：TranslatePress 本體（TRP_Translate_Press 且 TRP_PLUGIN_VERSION）。
 * - 單一工具：ys-translatepress-addons 的 content_rules、seo＋slug 翻譯、ai_translate 模組；ys-AITranslate-via-Translatepress。
 *
 * 坑（記憶 project_ys_translatepress_addons）：
 * - 語言代碼一律「完全相符」比對，不用 sanitize_key（會把 zh_TW 轉成 zh_tw）。
 * - 查文章不要用 WP_Query／get_posts（ys-tp content_rules 在 pre_get_posts 會排除隱藏文章），本包只用 get_post 與 $wpdb。
 * - 表名一律經 TP 的 get_table_name*() 取得，不自己拼。
 *
 * @package YangSheep\MCP\Tools\Multilingual
 */

namespace YangSheep\MCP\Tools\Multilingual;

defined( 'ABSPATH' ) || exit;

final class YSMultilingualEnv {

	/** TP 原文與文章關聯的 meta_key（class-query.php get_meta_key_for_post_parent_id()）。 */
	public const META_POST_PARENT = 'post_parent_id';

	/** TP 字串狀態（class-query.php 常數）。 */
	public const STATUS_NOT_TRANSLATED = 0;
	public const STATUS_MACHINE        = 1;
	public const STATUS_REVIEWED       = 2;
	public const STATUS_SIMILAR        = 3;

	/** 狀態顯示文字。 */
	public const STATUS_LABELS = [
		0 => '未翻譯',
		1 => '機器翻譯',
		2 => '人工審過',
		3 => '相似譯文',
	];

	/** 區塊類型：0 一般字串、1 可翻譯區塊、2 已棄用區塊。 */
	public const BLOCK_DEPRECATED = 2;

	private const YSTP_MODULES   = '\YangSheep\TPAddons\Support\YSTPAddonsModules';
	private const YSTP_SETTINGS  = '\YangSheep\TPAddons\Database\YSTPAddonsSettingsRepo';
	private const YSTP_RULES     = '\YangSheep\TPAddons\Modules\ContentRules\YSTPAddonsContentRules';
	private const YSTP_SLUGS     = '\YangSheep\TPAddons\Modules\Seo\YSTPAddonsSlugTranslator';
	private const YSTP_PROVIDERS = '\YangSheep\TPAddons\Modules\AiTranslate\Providers\YSTPAddonsProviderFactory';

	/* ───────────── 依賴偵測 ───────────── */

	/** TranslatePress 本體是否可用（整包的依賴）。 */
	public static function tp_available(): bool {
		return class_exists( 'TRP_Translate_Press' ) && defined( 'TRP_PLUGIN_VERSION' );
	}

	/** TranslatePress 版本。 */
	public static function tp_version(): string {
		return defined( 'TRP_PLUGIN_VERSION' ) ? (string) TRP_PLUGIN_VERSION : '';
	}

	/** ys-translatepress-addons 是否可用。 */
	public static function ystp_available(): bool {
		return defined( 'YS_TP_VERSION' ) && class_exists( self::YSTP_MODULES ) && class_exists( self::YSTP_SETTINGS );
	}

	/**
	 * ys-tp 某個模組是否開著。
	 *
	 * @param string $module 模組代稱。
	 */
	public static function ystp_module( string $module ): bool {
		if ( ! self::ystp_available() ) {
			return false;
		}
		$class = self::YSTP_MODULES;
		return (bool) $class::is_enabled( $module );
	}

	/**
	 * ys-tp 各模組開關（沒裝回 null）。
	 *
	 * @return array<string, bool>|null
	 */
	public static function ystp_modules(): ?array {
		if ( ! self::ystp_available() ) {
			return null;
		}
		$class  = self::YSTP_MODULES;
		$status = $class::status();
		return is_array( $status ) ? array_map( 'boolval', $status ) : null;
	}

	/**
	 * ys-tp 設定值（經它自己的 SettingsRepo）。
	 *
	 * @param string $key     鍵。
	 * @param mixed  $default 預設值。
	 * @return mixed
	 */
	public static function ystp_setting( string $key, $default = null ) {
		if ( ! self::ystp_available() ) {
			return $default;
		}
		$class = self::YSTP_SETTINGS;
		return $class::get( $key, $default );
	}

	/** 內容語言規則（content_rules）可用：#4、#8、#9。 */
	public static function content_rules_available(): bool {
		return self::ystp_module( 'content_rules' ) && class_exists( self::YSTP_RULES );
	}

	/** slug 翻譯可用（seo 模組＋seo_slug_enabled）：#5。 */
	public static function slugs_available(): bool {
		return self::ystp_module( 'seo' ) && class_exists( self::YSTP_SLUGS ) && 1 === (int) self::ystp_setting( 'seo_slug_enabled', 0 );
	}

	/** ys-tp 的 slug meta 前綴（_ys_tp_slug_）。 */
	public static function slug_meta_prefix(): string {
		$class = self::YSTP_SLUGS;
		return class_exists( $class ) && defined( $class . '::META_PREFIX' ) ? (string) constant( $class . '::META_PREFIX' ) : '_ys_tp_slug_';
	}

	/** ys-tp 的 ContentRules 類別名（給 Visibility 用）。 */
	public static function rules_class(): string {
		return self::YSTP_RULES;
	}

	/** ys-tp 的 SettingsRepo 類別名。 */
	public static function settings_class(): string {
		return self::YSTP_SETTINGS;
	}

	/** ys-tp 的 ProviderFactory 類別名。 */
	public static function providers_class(): string {
		return self::YSTP_PROVIDERS;
	}

	/* ───────────── TranslatePress 設定 ───────────── */

	/**
	 * trp_settings。
	 *
	 * @return array<string, mixed>
	 */
	public static function tp_settings(): array {
		$settings = get_option( 'trp_settings', [] );
		return is_array( $settings ) ? $settings : [];
	}

	/** 預設語言。 */
	public static function default_language(): string {
		$settings = self::tp_settings();
		return isset( $settings['default-language'] ) && is_string( $settings['default-language'] ) ? $settings['default-language'] : (string) get_locale();
	}

	/**
	 * TP 設定裡的語言代碼清單。
	 *
	 * @param string $key translation-languages 或 publish-languages。
	 * @return string[]
	 */
	private static function codes( string $key ): array {
		$settings = self::tp_settings();
		$codes    = isset( $settings[ $key ] ) && is_array( $settings[ $key ] ) ? $settings[ $key ] : [];
		return array_values( array_filter( array_map( 'strval', $codes ), static fn( string $c ): bool => '' !== $c ) );
	}

	/**
	 * 已發佈語言（含預設語言）。
	 *
	 * @return string[]
	 */
	public static function published_languages(): array {
		return self::codes( 'publish-languages' );
	}

	/**
	 * 可翻譯的目標語言：translation-languages 去掉預設語言（同 TP 編輯器的判斷）。
	 *
	 * @return string[]
	 */
	public static function target_languages(): array {
		$default = self::default_language();
		return array_values( array_filter( self::codes( 'translation-languages' ), static fn( string $c ): bool => $c !== $default ) );
	}

	/**
	 * 各語言的網址前綴。
	 *
	 * @return array<string, string>
	 */
	public static function url_slugs(): array {
		$settings = self::tp_settings();
		$slugs    = isset( $settings['url-slugs'] ) && is_array( $settings['url-slugs'] ) ? $settings['url-slugs'] : [];
		return array_map( 'strval', $slugs );
	}

	/**
	 * 語言名稱（用 TP 的 languages 元件；拿不到就用代碼）。
	 *
	 * @param string[] $codes 代碼。
	 * @return array<string, string>
	 */
	public static function language_names( array $codes ): array {
		$names     = [];
		$component = self::component( 'languages' );
		if ( $component && method_exists( $component, 'get_language_names' ) ) {
			$type  = 'native_name' === ( self::tp_settings()['native_or_english_name'] ?? '' ) ? 'native_name' : 'english_name';
			$found = $component->get_language_names( $codes, $type );
			if ( is_array( $found ) ) {
				$names = array_map( 'strval', $found );
			}
		}
		$out = [];
		foreach ( $codes as $code ) {
			$out[ $code ] = $names[ $code ] ?? $code;
		}
		return $out;
	}

	/** TP 的翻譯權限（filter trp_translating_capability，預設 manage_options）。 */
	public static function translating_cap(): string {
		$cap = apply_filters( 'trp_translating_capability', 'manage_options' );
		return is_string( $cap ) && '' !== $cap ? $cap : 'manage_options';
	}

	/** TP 自動翻譯（機器翻譯）是否開著（瀏覽頁面會花 TP 的翻譯費用）。 */
	public static function tp_machine_translation_on(): bool {
		$mt = get_option( 'trp_machine_translation_settings', [] );
		return is_array( $mt ) && isset( $mt['machine-translation'] ) && 'yes' === $mt['machine-translation'];
	}

	/** ys-tp 的「存檔後自動 AI 翻譯」是否開著（它翻的是全站，費用沒有上限）。 */
	public static function ystp_auto_ai_on(): bool {
		return self::ystp_module( 'ai_translate' ) && 1 === (int) self::ystp_setting( 'ai_auto_enabled', 0 );
	}

	/* ───────────── TP 元件與資料表 ───────────── */

	/**
	 * TP 元件。
	 *
	 * @param string $name 元件名（query、languages、url_converter…）。
	 */
	public static function component( string $name ): ?object {
		if ( ! class_exists( 'TRP_Translate_Press' ) ) {
			return null;
		}
		$trp = \TRP_Translate_Press::get_trp_instance();
		if ( ! is_object( $trp ) || ! method_exists( $trp, 'get_component' ) ) {
			return null;
		}
		$component = $trp->get_component( $name );
		return is_object( $component ) ? $component : null;
	}

	/** TP 的 query 元件。 */
	public static function query(): ?object {
		return self::component( 'query' );
	}

	/**
	 * 某語言的字典表名（經 TP 取得）；語言無效回空字串。
	 *
	 * @param string $language 語言代碼。
	 */
	public static function dictionary_table( string $language ): string {
		$query = self::query();
		if ( ! $query || ! method_exists( $query, 'get_table_name' ) ) {
			return '';
		}
		$table = (string) $query->get_table_name( $language );
		return 'trp_language_code_is_invalid_error' === $table ? '' : $table;
	}

	/**
	 * 字典表是否存在（用 WP-CLI 加的語言不會建表）。
	 *
	 * @param string $language 語言代碼。
	 */
	public static function dictionary_exists( string $language ): bool {
		$table = self::dictionary_table( $language );
		$query = self::query();
		return '' !== $table && $query && method_exists( $query, 'table_exists' ) && $query->table_exists( $table );
	}

	/** 原文表名。 */
	public static function original_table(): string {
		$query = self::query();
		return $query && method_exists( $query, 'get_table_name_for_original_strings' ) ? (string) $query->get_table_name_for_original_strings() : '';
	}

	/** 原文 meta 表名。 */
	public static function original_meta_table(): string {
		$query = self::query();
		return $query && method_exists( $query, 'get_table_name_for_original_meta' ) ? (string) $query->get_table_name_for_original_meta() : '';
	}

	/**
	 * 某網址的語言版本（TP url_converter；ys-tp slug 翻譯開著時會換成翻譯 slug）。
	 *
	 * @param string $language 語言代碼。
	 * @param string $url      原始網址。
	 */
	public static function url_for_language( string $language, string $url ): string {
		$converter = self::component( 'url_converter' );
		if ( $converter && method_exists( $converter, 'get_url_for_language' ) ) {
			$result = $converter->get_url_for_language( $language, $url, '' );
			if ( is_string( $result ) && '' !== $result ) {
				return str_replace( '#TRPLINKPROCESSED', '', $result );
			}
		}
		return $url;
	}

	/* ───────────── 驗證 ───────────── */

	/**
	 * 語言代碼必須「完全相符」地在清單裡（區分大小寫）。
	 *
	 * @param string   $code    送來的代碼。
	 * @param string[] $allowed 允許的代碼。
	 * @return true|\WP_Error
	 */
	public static function match_language( string $code, array $allowed ) {
		if ( '' !== $code && in_array( $code, $allowed, true ) ) {
			return true;
		}
		$hint = '';
		foreach ( $allowed as $candidate ) {
			if ( '' !== $code && strtolower( $candidate ) === strtolower( $code ) ) {
				$hint = '（語言代碼大小寫要完全一致，應為 ' . $candidate . '）';
				break;
			}
		}
		return new \WP_Error(
			'language_not_published',
			'語言「' . mb_substr( $code, 0, 20 ) . '」不在可用的語言清單裡' . $hint . '。可用：' . ( [] !== $allowed ? implode( '、', $allowed ) : '（沒有）' ) . '。'
		);
	}

	/**
	 * 目標語言（可翻譯、非預設）且字典表存在。
	 *
	 * @param string $language 語言代碼。
	 * @return true|\WP_Error
	 */
	public static function check_target_language( string $language ) {
		$ok = self::match_language( $language, self::target_languages() );
		if ( true !== $ok ) {
			return $ok;
		}
		if ( ! self::dictionary_exists( $language ) ) {
			return new \WP_Error( 'dictionary_table_missing', '語言 ' . $language . ' 的翻譯資料表還沒建立。請使用者到 WordPress 後台「設定 → TranslatePress」按一次儲存，TranslatePress 會建表。' );
		}
		return true;
	}

	/**
	 * 取文章（不經 WP_Query）；不存在、自動草稿、修訂版本都當成找不到。
	 *
	 * @param int $post_id 文章 ID。
	 * @return \WP_Post|\WP_Error
	 */
	public static function resolve_post( int $post_id ) {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post || in_array( $post->post_status, [ 'auto-draft', 'inherit' ], true ) || in_array( $post->post_type, [ 'revision', 'nav_menu_item' ], true ) || \YangSheep\MCP\Tools\Core\YSPostTools::is_restricted_type( $post->post_type ) ) {
			return new \WP_Error( 'post_not_found', '找不到這篇文章或頁面（#' . $post_id . '）。' );
		}
		return $post;
	}

	/**
	 * 文章摘要（工具輸出共用）。
	 *
	 * @param \WP_Post $post 文章。
	 * @return array<string, mixed>
	 */
	public static function post_summary( \WP_Post $post ): array {
		return [
			'id'     => (int) $post->ID,
			'title'  => wp_specialchars_decode( (string) get_the_title( $post ), ENT_QUOTES ),
			'type'   => (string) $post->post_type,
			'status' => (string) $post->post_status,
			'url'    => (string) get_permalink( $post ),
		];
	}

	/**
	 * 取字串參數。
	 *
	 * @param mixed  $input   輸入。
	 * @param string $key     鍵。
	 * @param string $default 預設值。
	 */
	public static function str_arg( $input, string $key, string $default = '' ): string {
		return is_array( $input ) && isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? (string) $input[ $key ] : $default;
	}

	/**
	 * 取整數參數（帶上下限）。
	 *
	 * @param mixed  $input   輸入。
	 * @param string $key     鍵。
	 * @param int    $default 預設值。
	 * @param int    $min     下限。
	 * @param int    $max     上限。
	 */
	public static function int_arg( $input, string $key, int $default, int $min, int $max ): int {
		$value = is_array( $input ) && isset( $input[ $key ] ) && is_numeric( $input[ $key ] ) ? (int) $input[ $key ] : $default;
		return max( $min, min( $max, $value ) );
	}

	/**
	 * 取狀態清單參數（只收 0～3 的整數）。
	 *
	 * @param mixed  $input   輸入。
	 * @param string $key     鍵。
	 * @param int[]  $default 預設值。
	 * @return int[]
	 */
	public static function status_arg( $input, string $key, array $default ): array {
		if ( ! is_array( $input ) || ! isset( $input[ $key ] ) || ! is_array( $input[ $key ] ) ) {
			return $default;
		}
		$out = [];
		foreach ( $input[ $key ] as $value ) {
			if ( is_numeric( $value ) && isset( self::STATUS_LABELS[ (int) $value ] ) ) {
				$out[ (int) $value ] = (int) $value;
			}
		}
		return [] !== $out ? array_values( $out ) : $default;
	}
}
