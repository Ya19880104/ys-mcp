<?php
/**
 * SKILLS：檔案內容的解析與驗證（0.3.0-beta.1，純函式，不碰檔案系統）
 *
 * - .md：YAML 前言（YSSkillYaml）只認 name（必填，^[a-z0-9-]{1,64}$）、description（必填，一行，300 字內）、
 *   applies_to（blocks、post_types、abilities、packs）、order（整數）；其他鍵忽略。缺必填或格式錯回 errors、skill=null（不採用）。
 * - 共用層指引（guides/*.md，沒有前言）：檔名當 name；description 用指引清單的說明，沒有就取第一段。
 * - .json：區塊範例 {title, description, block, kind?, markup}，單一物件或陣列；壞的逐個列錯、好的照收。
 * 所有文字先去掉 Unicode 私用區字元；description、本文、範例的文字再經 YSSecretMasker::mask_text 遮蔽像金鑰的字串。
 *
 * @package YangSheep\MCP\Tools\Skills
 */

namespace YangSheep\MCP\Tools\Skills;

use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\YSComponents\YSComponentRegistry;

defined( 'ABSPATH' ) || exit;

final class YSSkillParser {

	/** name 的格式。 */
	public const NAME_RE = '/^[a-z0-9-]{1,64}$/';

	/** description 最多幾個字。 */
	public const DESC_MAX = 300;

	/** applies_to 認得的鍵與每個值的格式。 */
	public const APPLIES_KEYS = [
		'blocks'     => '#^[a-z0-9-]+/(?:[a-z0-9-]+|\*)$#',
		'post_types' => '/^[a-z0-9_-]{1,20}$/',
		'abilities'  => '#^[a-z0-9-]+(?:/[a-z0-9-]+)+$#',
		'packs'      => '/^[a-z0-9-]{1,40}$/',
	];

	/** applies_to 每一項最多幾個值。 */
	public const APPLIES_MAX = 50;

	/** 一個 .json 檔最多幾個範例。 */
	public const EXAMPLES_MAX = 50;

	/** 範例 markup 最多幾個 byte。 */
	public const MARKUP_MAX = 65536;

	/** 錯誤代碼的說明（後台與工具回應用）。 */
	public const ERROR_LABELS = [
		'missing_frontmatter'   => '缺檔頭（檔案要以 --- 開頭的 YAML 前言寫 name 與 description）',
		'frontmatter_unclosed'  => '檔頭沒有結尾的 ---',
		'frontmatter_too_long'  => '檔頭太長（最多 100 行、8 KB）',
		'yaml_syntax'           => '檔頭的 YAML 寫錯了',
		'yaml_unsupported'      => '檔頭用了不支援的 YAML 寫法',
		'yaml_duplicate_key'    => '檔頭有重複的鍵',
		'missing_name'          => '缺 name',
		'bad_name'              => 'name 格式不對（小寫英數與連字號，1～64 字）',
		'missing_description'   => '缺 description',
		'bad_description'       => 'description 要是一行、300 字以內',
		'bad_applies_to'        => 'applies_to 格式不對',
		'bad_order'             => 'order 要是整數',
		'json_invalid'          => 'JSON 解析失敗',
		'json_not_example'      => 'JSON 要是範例物件或範例陣列',
		'example_invalid'       => '範例缺欄位或格式不對',
		'too_many_examples'     => '一個檔最多 50 個範例',
		'too_large'             => '檔案超過 200 KB',
		'too_many_files'        => '一個資料夾最多 50 個檔案',
		'folder_total_exceeded' => '一個資料夾合計超過 1 MB',
		'total_exceeded'        => '全部 skills 合計超過上限',
		'symlink'               => '符號連結不跟隨',
		'too_deep'              => '子資料夾最多一層',
		'outside_root'          => '檔案實際位置不在 skills 資料夾裡',
		'unsupported_type'      => '只收 .md 與 .json',
		'sensitive_name'        => '檔名像金鑰、密碼或憑證，不讀',
		'unreadable'            => '讀不到檔案',
		'duplicate_name'        => '同一層有同名的 skill',
	];

	/**
	 * 1.8.0：檔案問題的顯示文字（目前畫面的語言）。
	 *
	 * @return array<string, string>
	 */
	public static function error_labels(): array {
		return [
			'missing_frontmatter'   => __( '缺檔頭（檔案要以 --- 開頭的 YAML 前言寫 name 與 description）', 'ys-mcp' ),
			'frontmatter_unclosed'  => __( '檔頭沒有結尾的 ---', 'ys-mcp' ),
			'frontmatter_too_long'  => __( '檔頭太長（最多 100 行、8 KB）', 'ys-mcp' ),
			'yaml_syntax'           => __( '檔頭的 YAML 寫錯了', 'ys-mcp' ),
			'yaml_unsupported'      => __( '檔頭用了不支援的 YAML 寫法', 'ys-mcp' ),
			'yaml_duplicate_key'    => __( '檔頭有重複的鍵', 'ys-mcp' ),
			'missing_name'          => __( '缺 name', 'ys-mcp' ),
			'bad_name'              => __( 'name 格式不對（小寫英數與連字號，1～64 字）', 'ys-mcp' ),
			'missing_description'   => __( '缺 description', 'ys-mcp' ),
			'bad_description'       => __( 'description 要是一行、300 字以內', 'ys-mcp' ),
			'bad_applies_to'        => __( 'applies_to 格式不對', 'ys-mcp' ),
			'bad_order'             => __( 'order 要是整數', 'ys-mcp' ),
			'json_invalid'          => __( 'JSON 解析失敗', 'ys-mcp' ),
			'json_not_example'      => __( 'JSON 要是範例物件或範例陣列', 'ys-mcp' ),
			'example_invalid'       => __( '範例缺欄位或格式不對', 'ys-mcp' ),
			'too_many_examples'     => __( '一個檔最多 50 個範例', 'ys-mcp' ),
			'too_large'             => __( '檔案超過 200 KB', 'ys-mcp' ),
			'too_many_files'        => __( '一個資料夾最多 50 個檔案', 'ys-mcp' ),
			'folder_total_exceeded' => __( '一個資料夾合計超過 1 MB', 'ys-mcp' ),
			'total_exceeded'        => __( '全部 skills 合計超過上限', 'ys-mcp' ),
			'symlink'               => __( '符號連結不跟隨', 'ys-mcp' ),
			'too_deep'              => __( '子資料夾最多一層', 'ys-mcp' ),
			'outside_root'          => __( '檔案實際位置不在 skills 資料夾裡', 'ys-mcp' ),
			'unsupported_type'      => __( '只收 .md 與 .json', 'ys-mcp' ),
			'sensitive_name'        => __( '檔名像金鑰、密碼或憑證，不讀', 'ys-mcp' ),
			'unreadable'            => __( '讀不到檔案', 'ys-mcp' ),
			'duplicate_name'        => __( '同一層有同名的 skill', 'ys-mcp' ),
		];
	}

	/**
	 * 解析一個 .md。
	 *
	 * @param string $text 檔案內容。
	 * @return array{skill: array<string, mixed>|null, body: string, errors: array<int, array{code: string, message: string}>}
	 */
	public static function parse_markdown( string $text ): array {
		$text  = self::clean_text( $text );
		$split = YSSkillYaml::split( $text );
		if ( ! $split['has'] ) {
			return self::reject( 'missing_frontmatter', sprintf( /* translators: %s: 說明 */ __( '%s。', 'ys-mcp' ), self::error_labels()['missing_frontmatter'] ) );
		}
		if ( '' !== $split['error'] ) {
			return self::reject( $split['error'], self::error_labels()[ $split['error'] ] ?? __( '檔頭格式不對', 'ys-mcp' ) );
		}
		$yaml = YSSkillYaml::parse( $split['yaml'] );
		if ( '' !== $yaml['error'] ) {
			return self::reject( '' !== $yaml['code'] ? $yaml['code'] : 'yaml_syntax', $yaml['error'] );
		}
		$checked = self::validate_meta( $yaml['data'] );
		if ( null === $checked['skill'] ) {
			return [
				'skill'  => null,
				'body'   => '',
				'errors' => $checked['errors'],
			];
		}
		return [
			'skill'  => $checked['skill'],
			'body'   => YSSecretMasker::mask_text( $split['body'] ),
			'errors' => [],
		];
	}

	/**
	 * 共用層的指引（YS MCP 內附 guides/*.md）：有前言照前言；沒有就檔名當 name、description 用清單的說明或第一段。
	 *
	 * @param string $slug    指引代稱（檔名）。
	 * @param string $text    檔案內容。
	 * @param string $curated 指引清單的說明（YSGuideRepository::available()）。
	 * @return array{skill: array<string, mixed>|null, body: string, errors: array<int, array{code: string, message: string}>}
	 */
	public static function parse_guide( string $slug, string $text, string $curated = '' ): array {
		$text  = self::clean_text( $text );
		$split = YSSkillYaml::split( $text );
		if ( $split['has'] ) {
			return self::parse_markdown( $text );
		}
		$description = trim( (string) preg_replace( '/\s+/u', ' ', $curated ) );
		if ( '' === $description ) {
			$description = self::first_paragraph( $text );
		}
		if ( '' === $description ) {
			$description = $slug;
		}
		return [
			'skill'  => [
				'name'        => $slug,
				'description' => YSSecretMasker::mask_text( mb_substr( $description, 0, self::DESC_MAX ) ),
				'applies_to'  => [],
				'order'       => null,
			],
			'body'   => YSSecretMasker::mask_text( $text ),
			'errors' => [],
		];
	}

	/**
	 * 驗證前言的值。
	 *
	 * @param array<string, mixed> $meta 前言。
	 * @return array{skill: array<string, mixed>|null, errors: array<int, array{code: string, message: string}>}
	 */
	public static function validate_meta( array $meta ): array {
		$errors = [];
		$name   = $meta['name'] ?? null;
		if ( null === $name || '' === $name ) {
			$errors[] = self::err( 'missing_name', sprintf( /* translators: %s: 說明 */ __( '%s。', 'ys-mcp' ), self::error_labels()['missing_name'] ) );
		} elseif ( ! is_string( $name ) || ! preg_match( self::NAME_RE, $name ) ) {
			$errors[] = self::err( 'bad_name', sprintf( /* translators: %s: 說明 */ __( '%s。', 'ys-mcp' ), self::error_labels()['bad_name'] ) );
		}
		$description = $meta['description'] ?? null;
		if ( null === $description || ( is_string( $description ) && '' === trim( $description ) ) ) {
			$errors[] = self::err( 'missing_description', sprintf( /* translators: %s: 說明 */ __( '%s。', 'ys-mcp' ), self::error_labels()['missing_description'] ) );
		} elseif ( ! is_string( $description ) || false !== strpbrk( $description, "\r\n" ) || mb_strlen( trim( $description ) ) > self::DESC_MAX ) {
			$errors[] = self::err( 'bad_description', sprintf( /* translators: 1: 說明 2: 字數 */ __( '%1$s（現在 %2$s 字）。', 'ys-mcp' ), self::error_labels()['bad_description'], is_string( $description ) ? mb_strlen( trim( $description ) ) : 0 ) );
		}
		$applies = self::validate_applies( $meta['applies_to'] ?? null );
		if ( is_string( $applies ) ) {
			$errors[] = self::err( 'bad_applies_to', $applies );
		}
		$order = $meta['order'] ?? null;
		if ( null !== $order && '' !== $order ) {
			if ( is_string( $order ) && preg_match( '/^-?\d{1,6}$/', trim( $order ) ) ) {
				$order = (int) trim( $order );
			} else {
				$errors[] = self::err( 'bad_order', sprintf( /* translators: %s: 說明 */ __( '%s（-999999～999999）。', 'ys-mcp' ), self::error_labels()['bad_order'] ) );
			}
		} else {
			$order = null;
		}
		if ( [] !== $errors ) {
			return [
				'skill'  => null,
				'errors' => $errors,
			];
		}
		return [
			'skill'  => [
				'name'        => (string) $name,
				'description' => YSSecretMasker::mask_text( trim( (string) $description ) ),
				'applies_to'  => is_array( $applies ) ? $applies : [],
				'order'       => $order,
			],
			'errors' => [],
		];
	}

	/**
	 * 解析一個 .json 區塊範例檔。
	 *
	 * @param string $text 檔案內容。
	 * @return array{examples: array<int, array<string, mixed>>, errors: array<int, array{code: string, message: string}>}
	 */
	public static function parse_examples( string $text ): array {
		$text = self::clean_text( $text );
		if ( 0 === strncmp( $text, "\xEF\xBB\xBF", 3 ) ) {
			$text = substr( $text, 3 );
		}
		$data = json_decode( $text, true, 16 );
		if ( null === $data && JSON_ERROR_NONE !== json_last_error() ) {
			return [
				'examples' => [],
				'errors'   => [ self::err( 'json_invalid', sprintf( /* translators: 1: 說明 2: PHP 的錯誤訊息 */ __( '%1$s：%2$s。', 'ys-mcp' ), self::error_labels()['json_invalid'], json_last_error_msg() ) ) ],
			];
		}
		if ( ! is_array( $data ) || [] === $data ) {
			return [
				'examples' => [],
				'errors'   => [ self::err( 'json_not_example', sprintf( /* translators: %s: 說明 */ __( '%s。', 'ys-mcp' ), self::error_labels()['json_not_example'] ) ) ],
			];
		}
		$items  = array_is_list( $data ) ? $data : [ $data ];
		$errors = [];
		if ( count( $items ) > self::EXAMPLES_MAX ) {
			$errors[] = self::err( 'too_many_examples', sprintf( /* translators: 1: 說明 2: 個數 */ __( '%1$s，後面 %2$s 個略過。', 'ys-mcp' ), self::error_labels()['too_many_examples'], count( $items ) - self::EXAMPLES_MAX ) );
			$items    = array_slice( $items, 0, self::EXAMPLES_MAX );
		}
		$out = [];
		foreach ( $items as $i => $item ) {
			$why = self::example_problem( $item );
			if ( '' !== $why ) {
				$errors[] = self::err( 'example_invalid', sprintf( /* translators: 1: 第幾個 2: 哪裡不對 */ __( '第 %1$s 個範例：%2$s', 'ys-mcp' ), $i + 1, $why ) );
				continue;
			}
			$kind  = isset( $item['kind'] ) && ( is_string( $item['kind'] ) || is_int( $item['kind'] ) ) ? trim( (string) $item['kind'] ) : '';
			$out[] = [
				'index'       => (int) $i,
				'title'       => YSSecretMasker::mask_text( self::clean_text( trim( (string) $item['title'] ) ) ),
				'description' => YSSecretMasker::mask_text( self::clean_text( trim( (string) ( $item['description'] ?? '' ) ) ) ),
				'block'       => (string) $item['block'],
				'kind'        => $kind,
				'markup'      => YSSecretMasker::mask_text( self::clean_text( (string) $item['markup'] ) ),
			];
		}
		return [
			'examples' => $out,
			'errors'   => $errors,
		];
	}

	/**
	 * Markdown 的第一段文字：略過標題、表格、程式碼區塊、HTML 註解與分隔線，段落內的換行併成空白，300 字內。
	 *
	 * @param string $text Markdown。
	 */
	public static function first_paragraph( string $text ): string {
		$text   = str_replace( [ "\r\n", "\r" ], "\n", $text );
		$blocks = preg_split( '/\n[ \t]*\n/', $text ) ?: [];
		$fence  = false;
		foreach ( $blocks as $block ) {
			$block = trim( $block );
			if ( '' === $block ) {
				continue;
			}
			if ( 0 === strpos( $block, '```' ) ) {
				$fence = substr_count( $block, '```' ) % 2 === 1 ? ! $fence : $fence;
				continue;
			}
			if ( $fence ) {
				$fence = substr_count( $block, '```' ) % 2 === 1 ? ! $fence : $fence;
				continue;
			}
			$first = ltrim( $block );
			if ( '#' === $first[0] || '|' === $first[0] || 0 === strpos( $first, '<!--' ) || preg_match( '/^(?:-{3,}|\*{3,}|_{3,})$/', $first ) ) {
				continue;
			}
			$lines = array_map(
				static fn( string $l ): string => trim( (string) preg_replace( '/^\s*(?:>\s?|[-*+]\s+|\d+\.\s+)/', '', $l ) ),
				explode( "\n", $block )
			);
			$plain = trim( (string) preg_replace( '/\s+/u', ' ', implode( ' ', $lines ) ) );
			$plain = str_replace( [ '**', '__' ], '', $plain );
			if ( '' !== $plain ) {
				return mb_substr( $plain, 0, self::DESC_MAX );
			}
		}
		return '';
	}

	/**
	 * 去掉 Unicode 私用區字元（和 module 工具一致，YSComponentRegistry::strip_pua）。
	 *
	 * @param string $text 文字。
	 */
	public static function clean_text( string $text ): string {
		return YSComponentRegistry::strip_pua( $text );
	}

	/**
	 * 錯誤列。
	 *
	 * @param string $code    代碼。
	 * @param string $message 訊息。
	 * @return array{code: string, message: string}
	 */
	public static function err( string $code, string $message ): array {
		return [
			'code'    => $code,
			'message' => $message,
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 不採用。
	 *
	 * @param string $code    代碼。
	 * @param string $message 訊息。
	 * @return array{skill: null, body: string, errors: array<int, array{code: string, message: string}>}
	 */
	private static function reject( string $code, string $message ): array {
		return [
			'skill'  => null,
			'body'   => '',
			'errors' => [ self::err( $code, $message ) ],
		];
	}

	/**
	 * applies_to：沒寫回 []；格式錯回錯誤訊息字串。單一值的寫法（blocks: ys-x/hero）當成一項。
	 *
	 * @param mixed $raw 前言的值。
	 * @return array<string, string[]>|string
	 */
	private static function validate_applies( $raw ) {
		if ( null === $raw || '' === $raw ) {
			return [];
		}
		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			return __( 'applies_to 要是物件（底下寫 blocks、post_types、abilities、packs 陣列）。', 'ys-mcp' );
		}
		$out = [];
		foreach ( self::APPLIES_KEYS as $key => $pattern ) {
			if ( ! array_key_exists( $key, $raw ) || null === $raw[ $key ] || '' === $raw[ $key ] ) {
				continue;
			}
			$values = $raw[ $key ];
			if ( is_string( $values ) ) {
				$values = [ $values ];
			}
			if ( ! is_array( $values ) || ! array_is_list( $values ) ) {
				return sprintf( /* translators: %s: 鍵 */ __( '%s 要是陣列。', 'ys-mcp' ), 'applies_to.' . $key );
			}
			if ( count( $values ) > self::APPLIES_MAX ) {
				return sprintf( /* translators: 1: 鍵 2: 個數 */ __( '%1$s 最多 %2$s 個。', 'ys-mcp' ), 'applies_to.' . $key, self::APPLIES_MAX );
			}
			$list = [];
			foreach ( $values as $value ) {
				$value = is_string( $value ) ? trim( $value ) : '';
				if ( '' === $value || ! preg_match( $pattern, $value ) ) {
					return sprintf( 'blocks' === $key ? /* translators: 1: 鍵 2: 值 */ __( '%1$s 裡的「%2$s」格式不對（區塊名例 ys-acme/hero，或整個命名空間 ys-acme/*）。', 'ys-mcp' ) : /* translators: 1: 鍵 2: 值 */ __( '%1$s 裡的「%2$s」格式不對。', 'ys-mcp' ), 'applies_to.' . $key, mb_substr( is_string( $value ) ? $value : '', 0, 80 ) );
				}
				$list[ $value ] = true;
			}
			if ( [] !== $list ) {
				$out[ $key ] = array_keys( $list );
			}
		}
		return $out;
	}

	/**
	 * 一個範例哪裡不對（沒問題回空字串）。
	 *
	 * @param mixed $item 範例。
	 */
	private static function example_problem( $item ): string {
		if ( ! is_array( $item ) || array_is_list( $item ) ) {
			return __( '不是物件。', 'ys-mcp' );
		}
		$title = $item['title'] ?? null;
		if ( ! is_string( $title ) || '' === trim( $title ) || mb_strlen( $title ) > 200 ) {
			return __( 'title 要是 1～200 字的字串。', 'ys-mcp' );
		}
		$block = $item['block'] ?? null;
		if ( ! is_string( $block ) || ! preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#', $block ) ) {
			return __( 'block 要是區塊名（例 ys-acme/hero）。', 'ys-mcp' );
		}
		if ( isset( $item['description'] ) && ( ! is_string( $item['description'] ) || mb_strlen( $item['description'] ) > 1000 ) ) {
			return __( 'description 要是 1000 字以內的字串。', 'ys-mcp' );
		}
		if ( isset( $item['kind'] ) && ( ! ( is_string( $item['kind'] ) || is_int( $item['kind'] ) ) || mb_strlen( (string) $item['kind'] ) > 60 ) ) {
			return __( 'kind 要是 60 字以內的字串。', 'ys-mcp' );
		}
		$markup = $item['markup'] ?? null;
		if ( ! is_string( $markup ) || '' === trim( $markup ) || strlen( $markup ) > self::MARKUP_MAX ) {
			return __( 'markup 要是 64 KB 以內的區塊標記。', 'ys-mcp' );
		}
		if ( false === strpos( $markup, 'wp:' . preg_replace( '#^core/#', '', $block ) ) ) {
			return sprintf( /* translators: 1: 區塊名 2: 區塊註解裡的名稱 */ __( 'markup 裡找不到 %1$s 區塊（要有 <!-- wp:%2$s … -->）。', 'ys-mcp' ), $block, preg_replace( '#^core/#', '', $block ) );
		}
		return '';
	}
}
