<?php
/**
 * 給 AI 的指引（guides/*.md）
 *
 * 以三種方式提供：MCP prompts、MCP resources（ys-mcp://guides/<slug>）、工具 ys-mcp/guide-get。
 * 只列出依賴存在的工具包的指引。slug 只能是清單裡的名字（不接受路徑）。
 * site-overview 會在靜態內容後面接上動態的站台概況與這個代理可用的工具。
 *
 * @package YangSheep\MCP\Guides
 */

namespace YangSheep\MCP\Guides;

use YangSheep\MCP\I18n\YSI18n;
use YangSheep\MCP\Tools\YSPackRegistry;
use YangSheep\MCP\Tools\Core\YSSiteTools;

defined( 'ABSPATH' ) || exit;

final class YSGuideRepository {

	/** resources 的 URI 前綴。 */
	public const URI_PREFIX = 'ys-mcp://guides/';

	/** 內建指引：slug => [標題, 說明]。 */
	private const BUILTIN = [
		'site-overview'    => [ '網站概況與使用方式', '先讀這份：這個網站的基本資料、這個連線能用的工具、操作原則。' ],
		'core'             => [ '核心工具包', '文章、頁面、區塊、媒體、分類、選單、留言、使用者、網站設定、外掛主題、維護工具的用法與注意事項。' ],
		'rest'             => [ '受控 REST 通道', '用 rest-request 呼叫其他外掛的 REST 路由：先看授權、參數、回應上限與永遠封鎖的路由。' ],
		// 0.4.0-beta.1：給 AI 的 WordPress 入門與區塊知識（後兩份節錄自 WordPress/agent-skills，GPL-2.0-or-later）。
		'wordpress-basics' => [ 'WordPress 入門', '不熟 WordPress 先讀：文章與頁面、狀態、修訂、區塊、分類、媒體、選單、範本、固定網址、自訂文章類型與常見陷阱，各附對應工具。' ],
		'wp-block-markup'  => [ '區塊標記參考', '區塊註解的寫法與常用核心區塊（group、columns、heading、image、cover、buttons、query…）的標記範例。' ],
		'wp-block-style'   => [ '區塊樣式：用主題的設計變數', '顏色、字級、間距用主題的 preset，不寫死顏色、不寫 inline style；常見錯誤與無障礙。' ],
	];

	/** 0.4.0-beta.1：initialize 一開始提示 AI 先讀的入門 skill。 */
	public const STARTER_WP  = 'wordpress-basics';
	public const STARTER_WOO = 'woocommerce-basics';

	/**
	 * 目前可用的指引。
	 *
	 * @return array<string, array{title: string, description: string}>
	 */
	public static function available(): array {
		$out = [];
		foreach ( self::BUILTIN as $slug => $meta ) {
			$out[ $slug ] = [
				'title'       => YSI18n::label( $meta[0] ),
				'description' => YSI18n::describe( $meta[1] ),
			];
		}
		foreach ( YSPackRegistry::active_packs() as $pack ) {
			$meta = $pack->guide_meta();
			foreach ( $pack->guides() as $slug ) {
				if ( isset( $out[ $slug ] ) || ! preg_match( '/^[a-z0-9-]+$/', (string) $slug ) ) {
					continue;
				}
				$out[ $slug ] = [
					'title'       => isset( $meta[ $slug ][0] ) ? YSI18n::label( (string) $meta[ $slug ][0] ) : YSI18n::label( $pack->label() ),
					'description' => isset( $meta[ $slug ][1] ) ? YSI18n::describe( (string) $meta[ $slug ][1] ) : 'YS MCP' . YSI18n::colon() . YSI18n::label( $pack->label() ),
				];
			}
		}
		return $out;
	}

	/**
	 * 讀一份指引；不在清單上回 null。
	 *
	 * @param string $slug 指引代稱。
	 */
	public static function get( string $slug ): ?string {
		$available = self::available();
		if ( ! isset( $available[ $slug ] ) ) {
			return null;
		}
		$file = YSI18n::guide_file( $slug );
		$text = '' !== $file ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 本外掛自己的檔案
		$text = self::strip_front_matter( $text );
		if ( 'site-overview' === $slug ) {
			$text .= "\n\n" . self::dynamic_overview();
		}
		// 工具包的動態指引（例：site-modules 這個站的模組手冊，不必有檔案）。
		foreach ( YSPackRegistry::active_packs() as $pack ) {
			if ( ! in_array( $slug, $pack->guides(), true ) ) {
				continue;
			}
			$dynamic = $pack->dynamic_guide( $slug );
			if ( null !== $dynamic ) {
				$text = ( '' !== trim( $text ) ? $text . "\n\n" : '' ) . $dynamic;
			}
		}
		return $text;
	}

	/**
	 * 0.4.0-beta.1：拿掉開頭的 YAML 前言（--- … ---；給 SKILLS 索引看的 name、description、applies_to），prompts、resources、guide-get 只給本文。
	 * 沒有前言或前言沒關好就原樣回傳。
	 *
	 * @param string $text 檔案內容。
	 */
	public static function strip_front_matter( string $text ): string {
		$clean = 0 === strpos( $text, "\xEF\xBB\xBF" ) ? substr( $text, 3 ) : $text;
		if ( 1 !== preg_match( '/\A---[ \t]*\r?\n.*?\r?\n---[ \t]*(?:\r?\n|\z)/s', $clean, $m ) ) {
			return $text;
		}
		return ltrim( substr( $clean, strlen( $m[0] ) ), "\r\n" );
	}

	/**
	 * 0.4.0-beta.1：initialize 的入門提示（純函式）。
	 * wordpress-basics 一律提示；woocommerce-basics 只在有 WooCommerce 工具包、沒有 YS CART 工具包時提示（YS CART 不是 WooCommerce）；
	 * 有 YS CART 時改提示 yscart 指引、不要套 WooCommerce 的觀念。有 skill-get 授權建議用 skill-get（拿到站方可能改寫過的版本）。
	 *
	 * @param bool $woo       WooCommerce 工具包啟用。
	 * @param bool $yscart    YS CART 工具包啟用。
	 * @param bool $skill_get 這個代理有 skill-get 授權。
	 */
	public static function starter_text( bool $woo, bool $yscart, bool $skill_get ): string {
		$text = [ sprintf( YSI18n::ai( '不熟 WordPress 的操作觀念（文章與頁面、狀態、區塊、分類、媒體、選單、範本、常見陷阱）時，先讀 %s。' ), self::STARTER_WP ) ];
		if ( $yscart ) {
			$text[] = YSI18n::ai( '這個網站的商店是 YS CART（不是 WooCommerce）：動商品、訂單、優惠之前先讀 yscart 指引，不要套用 WooCommerce 的觀念、工具與資料表。' );
		} elseif ( $woo ) {
			$text[] = sprintf( YSI18n::ai( '這個網站有 WooCommerce：動商品、訂單、優惠券之前先讀 %s。' ), self::STARTER_WOO );
		}
		$text[] = $skill_get
			? YSI18n::ai( '用 ys-mcp__skill-get（參數 name）讀，拿到的是站方可能改寫過的版本。' )
			: YSI18n::ai( '用 prompts、resources 或工具 ys-mcp__guide-get（參數 name）讀。' );
		return YSI18n::ai_sentences( $text );
	}

	/**
	 * 0.4.0-beta.1：目前網站與代理的入門提示（YSMcpServer::initialize 用；出錯回空字串，不影響連線）。
	 *
	 * @param array<string, string> $grants 這個代理有效的授權（ability => 模式）。
	 */
	public static function starter_instructions( array $grants ): string {
		try {
			$active = YSPackRegistry::active_packs();
			return self::starter_text( isset( $active['woocommerce'] ), isset( $active['yscart'] ), isset( $grants['ys-mcp/skill-get'] ) );
		} catch ( \Throwable $e ) {
			unset( $e );
			return '';
		}
	}

	/**
	 * 從 resources URI 取出 slug。
	 *
	 * @param string $uri ys-mcp://guides/<slug>。
	 */
	public static function slug_from_uri( string $uri ): string {
		if ( 0 !== strpos( $uri, self::URI_PREFIX ) ) {
			return '';
		}
		$slug = substr( $uri, strlen( self::URI_PREFIX ) );
		return preg_match( '/^[a-z0-9-]+$/', $slug ) ? $slug : '';
	}

	/** 動態段落：站台概況與這個代理可用的工具（markdown）。 */
	private static function dynamic_overview(): string {
		$data  = YSSiteTools::overview_data();
		$lines = [ YSI18n::ai( '## 目前這個網站（即時資料）' ), '' ];
		$lines[] = sprintf( YSI18n::ai( '- 網站名稱：%s' ), $data['site']['name'] );
		$lines[] = sprintf( YSI18n::ai( '- 網址：%s' ), $data['site']['url'] );
		$lines[] = sprintf( YSI18n::ai( '- WordPress：%1$s，語系 %2$s，時區 %3$s' ), $data['site']['wordpress'], $data['site']['locale'], $data['site']['timezone'] );
		$lines[] = '' !== $data['theme']['parent']
			? sprintf( YSI18n::ai( '- 主題：%1$s（子主題，父主題 %2$s）' ), $data['theme']['name'], $data['theme']['parent'] )
			: sprintf( YSI18n::ai( '- 主題：%s' ), $data['theme']['name'] );
		$lines[] = sprintf( YSI18n::ai( '- 可用的工具包：%s' ), implode( YSI18n::ai( '、' ), array_column( $data['packs'], 'label' ) ) );
		$lines[] = sprintf( YSI18n::ai( '- 這個連線的代理：%1$s（以 WordPress 帳號 %2$s 的權限操作）' ), $data['agent']['name'], $data['agent']['user'] );
		$lines[] = '';
		$lines[] = YSI18n::ai( '### 這個連線可以用的工具' );
		$lines[] = '';
		if ( [] === $data['tools'] ) {
			$lines[] = YSI18n::ai( '（目前沒有任何授權的工具。請使用者請網站管理員在後台替這個代理勾選工具。）' );
		}
		$plain    = YSI18n::ai( '- `%1$s`：%2$s（%3$s）' );
		$approval = YSI18n::ai( '- `%1$s`：%2$s（%3$s，需要核准）' );
		foreach ( $data['tools'] as $tool ) {
			$lines[] = sprintf( 'approval' === $tool['mode'] ? $approval : $plain, $tool['name'], $tool['title'], $tool['risk_label'] );
		}
		return implode( "\n", $lines );
	}
}
