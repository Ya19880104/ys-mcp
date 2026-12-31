<?php
/**
 * 介面與工具說明的語言（1.8.0）：繁體中文、英文、日文
 *
 * 程式裡的原文是繁體中文。翻譯分三份，都由 bin/i18n.py 從 languages/src/ 產生：
 * - 介面：languages/ys-mcp-{en_US|ja}.l10n.php，走 WordPress 的 __()／esc_html__()，text domain 是 ys-mcp。
 * - 後台腳本：languages/js-{en|ja}.php，交給 ys-mcp-admin.js 的 __()。
 * - 工具與給 AI 的文字：languages/tools-{en|ja}.php（原文 => 譯文）。
 *
 * 語言怎麼決定：中文語系（zh 開頭）用原文，日文用日文，其他語系一律英文。
 * 後台看登入者自己的語言（個人資料的「語言」），AI 連線看網站語言。
 * 給 AI 讀的長文（工具說明、參數說明、指引）只有中文與英文兩份，日文網站給英文。
 *
 * @package YangSheep\MCP\I18n
 */

namespace YangSheep\MCP\I18n;

defined( 'ABSPATH' ) || exit;

final class YSI18n {

	public const DOMAIN = 'ys-mcp';

	/** @var array<string, array<string, string>> 已讀進來的對照表（檔名 => 原文 => 譯文）。 */
	private static array $tables = [];

	/** 掛上載入翻譯的時機（主檔呼叫）。 */
	public static function boot(): void {
		self::keep_source();
		add_action( 'after_setup_theme', [ self::class, 'load' ], 0 );
		// 寄信、switch_to_locale() 換語言時 WordPress 會卸掉所有翻譯，照新的語言重讀。
		add_action( 'change_locale', [ self::class, 'load' ], 0 );
	}

	/**
	 * 先用原文：放一個空的翻譯物件，WordPress 就不會替每一句 __() 再去找一次翻譯檔
	 * （中文沒有翻譯檔，每句都會找不到、下一句又重找；太早呼叫還會記「翻譯載入太早」）。
	 */
	private static function keep_source(): void {
		global $l10n;
		if ( ! isset( $l10n[ self::DOMAIN ] ) ) {
			$l10n[ self::DOMAIN ] = new \NOOP_Translations(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 只放自己的 text domain
		}
	}

	/** 載入目前語言的介面翻譯；中文用原文，不用載入。 */
	public static function load(): void {
		self::keep_source();
		$locale = determine_locale();
		$file   = [
			'en' => 'en_US',
			'ja' => 'ja',
		][ self::language( $locale ) ] ?? '';
		if ( '' !== $file ) {
			// 傳 .mo 的路徑，WordPress 會先找同名的 .l10n.php；語言不是英、日（例如德文）也載入英文那份。
			load_textdomain( self::DOMAIN, YS_MCP_PLUGIN_DIR . 'languages/ys-mcp-' . $file . '.mo', $locale );
			// 內附的 Hub Client（YS 工具箱選單、外掛市集）自己沒有翻譯檔，由我們帶。
			load_textdomain( 'ys-plugin-hub-client', YS_MCP_PLUGIN_DIR . 'languages/ys-plugin-hub-client-' . $file . '.mo', $locale );
		}
	}

	/**
	 * 語系 → zh、ja、en。
	 *
	 * @param string $locale WordPress 語系。
	 */
	public static function language( string $locale ): string {
		$short = strtolower( substr( $locale, 0, 2 ) );
		return in_array( $short, [ 'zh', 'ja' ], true ) ? $short : 'en';
	}

	/** 目前畫面的語言（後台＝登入者的語言，其他＝網站語言）。 */
	public static function current(): string {
		return self::language( determine_locale() );
	}

	/** 名稱和內容之間的冒號：中文、日文全形，英文半形加空白。 */
	public static function colon(): string {
		return 'en' === self::current() ? ': ' : '：';
	}

	/** 給 AI 的語言：中文網站 zh，其他一律 en。 */
	public static function ai_language(): string {
		return 'zh' === self::language( get_locale() ) ? 'zh' : 'en';
	}

	/**
	 * 給人看的工具文字（名稱、類別）：照目前畫面的語言。
	 *
	 * @param string $text 原文。
	 */
	public static function label( string $text ): string {
		return self::lookup( 'tools', self::current(), $text );
	}

	/**
	 * 給 AI 的文字（說明、參數說明、連線時的說明）：中文或英文。
	 *
	 * @param string $text 原文（可以是 sprintf 的格式字串）。
	 */
	public static function ai( string $text ): string {
		return self::lookup( 'tools', self::ai_language(), $text );
	}

	/**
	 * 給 AI 的好幾句接成一段（空的略過）：中文直接相連，英文中間空一格。
	 *
	 * @param string[] $sentences ai() 之後的句子。
	 */
	public static function ai_sentences( array $sentences ): string {
		return implode( 'zh' === self::ai_language() ? '' : ' ', array_filter( $sentences, static fn( string $s ): bool => '' !== $s ) );
	}

	/**
	 * 人和 AI 都會看到的說明：後台照登入者的語言，其他給 AI 的語言。
	 *
	 * @param string $text 原文。
	 */
	public static function describe( string $text ): string {
		return is_admin() ? self::label( $text ) : self::ai( $text );
	}

	/**
	 * 工具的輸入規格：每一層的 title、description 換成給 AI 的語言，其他原樣。
	 *
	 * @param array<mixed> $schema 輸入規格。
	 * @return array<mixed>
	 */
	public static function schema( array $schema ): array {
		if ( 'zh' === self::ai_language() ) {
			return $schema;
		}
		foreach ( $schema as $key => $value ) {
			if ( is_array( $value ) ) {
				$schema[ $key ] = self::schema( $value );
			} elseif ( is_string( $value ) && ( 'description' === $key || 'title' === $key ) ) {
				$schema[ $key ] = self::ai( $value );
			}
		}
		return $schema;
	}

	/** 內附指引的資料夾：中文網站 guides，其他 guides-en。 */
	public static function guides_dir(): string {
		return 'zh' === self::ai_language() ? 'guides' : 'guides-en';
	}

	/**
	 * 一份內附指引的檔案；英文版沒有這份時用中文版，兩份都沒有回空字串。
	 *
	 * @param string $slug 指引代稱（呼叫前已確認在清單上）。
	 */
	public static function guide_file( string $slug ): string {
		foreach ( array_unique( [ self::guides_dir(), 'guides' ] ) as $dir ) {
			$file = YS_MCP_PLUGIN_DIR . $dir . '/' . $slug . '.md';
			if ( is_readable( $file ) ) {
				return $file;
			}
		}
		return '';
	}

	/**
	 * 後台腳本用的對照表（中文回空陣列，腳本就用原文）。
	 *
	 * @return array<string, string>
	 */
	public static function script_strings(): array {
		return self::table( 'js', self::current() );
	}

	/**
	 * 查對照表；沒有譯文回原文。
	 *
	 * @param string $set  tools 或 js。
	 * @param string $lang 語言。
	 * @param string $text 原文。
	 */
	private static function lookup( string $set, string $lang, string $text ): string {
		return self::table( $set, $lang )[ $text ] ?? $text;
	}

	/**
	 * 讀一份對照表。
	 *
	 * @param string $set  tools 或 js。
	 * @param string $lang 語言。
	 * @return array<string, string>
	 */
	private static function table( string $set, string $lang ): array {
		if ( 'en' !== $lang && 'ja' !== $lang ) {
			return [];
		}
		$name = $set . '-' . $lang;
		if ( ! isset( self::$tables[ $name ] ) ) {
			$file  = YS_MCP_PLUGIN_DIR . 'languages/' . $name . '.php';
			$table = is_readable( $file ) ? include $file : [];

			self::$tables[ $name ] = is_array( $table ) ? $table : [];
		}
		return self::$tables[ $name ];
	}
}
