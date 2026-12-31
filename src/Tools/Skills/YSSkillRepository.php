<?php
/**
 * SKILLS：三層來源、覆蓋、快取（0.3.0-beta.1）
 *
 * 三層（同名時 站台 > 模組 > 共用，被蓋掉的版本標 shadowed、指向蓋過它的來源）：
 * - 站台層：wp-content/ys-mcp-skills/；多站的子站另外讀 wp-content/ys-mcp-skills/sites/<blog_id>/（排在根前面）。
 *   sites/ 是保留資料夾，根掃描不把它當子資料夾讀。
 * - 模組層：每個啟用中的外掛（含整個網路啟用）與主題（子主題、父主題）根目錄的 ys-mcp-skills/。
 *   和模組偵測脫鉤：產品型外掛也讀，只當文件。單檔外掛、mu-plugins、YS MCP 自己不讀。
 * - 共用層：YS MCP 內附的 guides/*.md（只收目前可用、有檔案的指引）；沒有前言時檔名當 name、說明用指引清單的說明或第一段。
 * 同一層同名：排前面的（根資料夾順序、再依路徑）採用，其他標 shadowed 並列 duplicate_name（上層有同名、整層都被蓋掉時也照列）。
 * 每個根資料夾帶 anchor（站台層＝wp-content、模組層＝外掛或主題資料夾、共用層＝YS MCP 資料夾），anchor 到根資料夾之間有符號連結就整個不讀。
 *
 * 快取：索引（不含本文）存快取表 YSCacheStore 的 skills_index_<鍵>（值是 JSON），12 小時；鍵含站台、版本、解析器版本、目前語言、主題、啟用外掛清單與各根資料夾。
 * 檔案指紋（相對路徑:修改時間:大小，最多 2000 列）只在 skills 工具、initialize、module-block-example 用 skill 範例、後台 SKILLS 分頁時比對；
 * 相關 skills 提示（related_skills）只讀快取、不走資料夾。本文一律在 skill-get 時重新讀檔。
 *
 * @package YangSheep\MCP\Tools\Skills
 */

namespace YangSheep\MCP\Tools\Skills;

use YangSheep\MCP\Database\YSCacheStore;
use YangSheep\MCP\Guides\YSGuideRepository;
use YangSheep\MCP\I18n\YSI18n;

defined( 'ABSPATH' ) || exit;

final class YSSkillRepository {

	/** 索引在快取表（YSCacheStore）的鍵前綴。 */
	public const CACHE_PREFIX = 'skills_index_';

	/** 快取時間（秒）。 */
	public const CACHE_TTL = 43200;

	/** 解析規則版本（改了就換快取鍵）。 */
	public const PARSER_VERSION = 2;

	/** 指紋最多幾列。 */
	public const FINGERPRINT_MAX_ROWS = 2000;

	/** 全部 skills 合計上限（byte）。 */
	public const MAX_TOTAL_BYTES = 8388608;

	/** initialize 說明最多幾個字。 */
	public const INSTRUCTIONS_MAX_CHARS = 3000;

	/** initialize 說明最多列幾條。 */
	public const INSTRUCTIONS_MAX_ITEMS = 20;

	/** initialize 每條說明最多幾個字。 */
	public const INSTRUCTIONS_DESC_CHARS = 150;

	/** 相關 skills 最多回幾個。 */
	public const RELATED_MAX = 10;

	/** 站台層的資料夾（相對 wp-content）。 */
	public const SITE_DIR = 'ys-mcp-skills';

	/** 模組層的資料夾名（外掛、主題根目錄下）。 */
	public const MODULE_DIR = 'ys-mcp-skills';

	/** 層的順序。 */
	public const LAYERS = [
		'site'   => 0,
		'module' => 1,
		'shared' => 2,
	];

	/** 層的名稱。 */
	public const LAYER_LABELS = [
		'site'   => '站台',
		'module' => '模組',
		'shared' => '共用',
	];

	/**
	 * 1.8.0：層的顯示文字（目前畫面的語言）。
	 *
	 * @return array<string, string>
	 */
	public static function layer_labels(): array {
		return [
			'site'   => __( '站台', 'ys-mcp' ),
			'module' => __( '模組', 'ys-mcp' ),
			'shared' => __( '共用', 'ys-mcp' ),
		];
	}

	/** @var array<string, mixed>|null 同一請求內的索引。 */
	private static ?array $index = null;

	/** @var bool 同一請求內是否已比對過指紋。 */
	private static bool $verified = false;

	/**
	 * 目前網站的根資料夾（依優先順序）。
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function roots(): array {
		$roots   = [];
		$content = rtrim( str_replace( '\\', '/', WP_CONTENT_DIR ), '/' );
		$site    = $content . '/' . self::SITE_DIR;
		if ( is_multisite() ) {
			$blog    = (int) get_current_blog_id();
			$roots[] = [
				'id'     => 'site:sites/' . $blog,
				'layer'  => 'site',
				'rank'   => 0,
				'dir'    => $site . '/sites/' . $blog,
				'anchor' => $content,
				'label'  => 'wp-content/' . self::SITE_DIR . '/sites/' . $blog,
				'module' => '',
			];
		}
		$roots[] = [
			'id'       => 'site',
			'layer'    => 'site',
			'rank'     => 1,
			'dir'      => $site,
			'anchor'   => $content,
			'label'    => 'wp-content/' . self::SITE_DIR,
			'module'   => '',
			'reserved' => [ 'sites' ],
		];

		$rank   = 2;
		$themes = [];
		foreach ( [ get_stylesheet_directory(), get_template_directory() ] as $theme_dir ) {
			$theme_dir = rtrim( str_replace( '\\', '/', (string) $theme_dir ), '/' );
			if ( '' !== $theme_dir && ! isset( $themes[ $theme_dir ] ) ) {
				$themes[ $theme_dir ] = basename( $theme_dir );
			}
		}
		foreach ( $themes as $theme_dir => $slug ) {
			if ( is_dir( $theme_dir . '/' . self::MODULE_DIR ) ) {
				$roots[] = [
					'id'     => 'theme:' . $slug,
					'layer'  => 'module',
					'rank'   => $rank++,
					'dir'    => $theme_dir . '/' . self::MODULE_DIR,
					'anchor' => $theme_dir,
					'label'  => 'themes/' . $slug . '/' . self::MODULE_DIR,
					'module' => 'theme-' . $slug,
				];
			}
		}
		$plugin_root = rtrim( str_replace( '\\', '/', WP_PLUGIN_DIR ), '/' );
		$own         = basename( rtrim( str_replace( '\\', '/', YS_MCP_PLUGIN_DIR ), '/' ) );
		foreach ( self::active_plugin_dirs() as $slug ) {
			if ( $slug === $own ) {
				continue;
			}
			$dir = $plugin_root . '/' . $slug . '/' . self::MODULE_DIR;
			if ( is_dir( $dir ) ) {
				$roots[] = [
					'id'     => 'plugin:' . $slug,
					'layer'  => 'module',
					'rank'   => $rank++,
					'dir'    => $dir,
					'anchor' => $plugin_root . '/' . $slug,
					'label'  => 'plugins/' . $slug . '/' . self::MODULE_DIR,
					'module' => $slug,
				];
			}
		}

		$guides     = [];
		$guides_dir = \YangSheep\MCP\I18n\YSI18n::guides_dir();
		foreach ( YSGuideRepository::available() as $slug => $meta ) {
			if ( is_file( YS_MCP_PLUGIN_DIR . $guides_dir . '/' . $slug . '.md' ) ) {
				$guides[ (string) $slug ] = (string) ( $meta['description'] ?? '' );
			}
		}
		$roots[] = [
			'id'     => 'shared',
			'layer'  => 'shared',
			'rank'   => 0,
			'dir'    => rtrim( str_replace( '\\', '/', YS_MCP_PLUGIN_DIR ), '/' ) . '/' . $guides_dir,
			'anchor' => rtrim( str_replace( '\\', '/', YS_MCP_PLUGIN_DIR ), '/' ),
			'label'  => 'ys-mcp/' . $guides_dir,
			'module' => '',
			'guides' => $guides,
		];
		return $roots;
	}

	/**
	 * 目前網站的索引（快取表 YSCacheStore）。
	 *
	 * @param bool $verify true＝比對檔案指紋（skills 工具、initialize、後台）；false＝只看快取鍵（相關 skills 提示）。
	 * @return array<string, mixed>
	 */
	public static function index( bool $verify ): array {
		if ( null !== self::$index && ( ! $verify || self::$verified ) ) {
			return self::$index;
		}
		$roots       = self::roots();
		$key         = self::cache_key( $roots );
		$cached      = YSCacheStore::get( $key );
		$fingerprint = null;
		if ( is_array( $cached ) && isset( $cached['index'], $cached['fingerprint'] ) && is_array( $cached['index'] ) ) {
			if ( ! $verify ) {
				self::$index = $cached['index'];
				return self::$index;
			}
			$fingerprint = self::fingerprint( $roots );
			if ( $fingerprint === $cached['fingerprint'] ) {
				self::$index    = $cached['index'];
				self::$verified = true;
				return self::$index;
			}
		}
		// 指紋在建索引之前算：建的過程中檔案又改了，下次比對就會重建。
		$fingerprint = $fingerprint ?? self::fingerprint( $roots );
		$index       = self::build( $roots );
		YSCacheStore::set(
			$key,
			[
				'fingerprint' => $fingerprint,
				'index'       => $index,
			],
			self::CACHE_TTL
		);
		self::$index    = $index;
		self::$verified = true;
		return $index;
	}

	/** 清同一請求內的索引（不刪快取表的值）。 */
	public static function reset(): void {
		self::$index    = null;
		self::$verified = false;
	}

	/**
	 * 建索引（不含本文）。
	 *
	 * @param array<int, array<string, mixed>> $roots 根資料夾（依優先順序）。
	 * @return array{skills: array<int, array<string, mixed>>, examples: array<int, array<string, mixed>>, errors: array<int, array<string, mixed>>, folders: array<int, array<string, mixed>>, built_at: int}
	 */
	public static function build( array $roots ): array {
		$skills   = [];
		$examples = [];
		$errors   = [];
		$folders  = [];
		$total    = 0;
		foreach ( self::sorted_roots( $roots ) as $root ) {
			$layer  = (string) $root['layer'];
			$label  = (string) $root['label'];
			$shared = 'shared' === $layer;
			$scan   = YSSkillScanner::scan( $shared ? $root + [ 'reserved' => [] ] : $root );
			$folder = [
				'id'       => (string) $root['id'],
				'layer'    => $layer,
				'label'    => $label,
				'module'   => (string) ( $root['module'] ?? '' ),
				'exists'   => $scan['exists'],
				'files'    => 0,
				'bytes'    => 0,
				'skills'   => 0,
				'examples' => 0,
				'errors'   => 0,
			];
			$root_errors = $shared ? self::shared_errors( $scan['errors'], $root ) : $scan['errors'];
			foreach ( $scan['files'] as $file ) {
				$source = $label . '/' . $file['rel'];
				if ( $shared ) {
					// 共用層只收目前可用的指引（guides 清單），其他檔不是 skill、也不算錯。
					$slug = 'md' === $file['ext'] && false === strpos( $file['rel'], '/' ) ? substr( $file['rel'], 0, -3 ) : '';
					if ( '' === $slug || ! array_key_exists( $slug, (array) ( $root['guides'] ?? [] ) ) ) {
						continue;
					}
				}
				if ( $total + $file['size'] > self::MAX_TOTAL_BYTES ) {
					$root_errors[] = YSSkillScanner::error( 'total_exceeded', $source, sprintf( /* translators: %s: 說明 */ __( '%s（8 MB），這個檔起不讀。', 'ys-mcp' ), YSSkillParser::error_labels()['total_exceeded'] ) );
					continue;
				}
				$text = YSSkillScanner::read( $file['abs'], (string) $root['dir'], (string) ( $root['anchor'] ?? '' ) );
				if ( null === $text ) {
					$root_errors[] = YSSkillScanner::error( 'unreadable', $source, sprintf( /* translators: %s: 說明 */ __( '%s。', 'ys-mcp' ), YSSkillParser::error_labels()['unreadable'] ) );
					continue;
				}
				$total += $file['size'];
				++$folder['files'];
				$folder['bytes'] += $file['size'];
				if ( 'json' === $file['ext'] ) {
					$parsed = YSSkillParser::parse_examples( $text );
					foreach ( $parsed['examples'] as $example ) {
						$examples[] = $example + [
							'source' => $source,
							'layer'  => $layer,
							'module' => (string) ( $root['module'] ?? '' ),
						];
						++$folder['examples'];
					}
					foreach ( $parsed['errors'] as $error ) {
						$root_errors[] = $error + [ 'source' => $source ];
					}
					continue;
				}
				$parsed = $shared
					? YSSkillParser::parse_guide( $slug, $text, (string) $root['guides'][ $slug ] )
					: YSSkillParser::parse_markdown( $text );
				foreach ( $parsed['errors'] as $error ) {
					$root_errors[] = $error + [ 'source' => $source ];
				}
				if ( null === $parsed['skill'] ) {
					continue;
				}
				$skills[] = $parsed['skill'] + [
					'layer'       => $layer,
					'source'      => $source,
					'module'      => (string) ( $root['module'] ?? '' ),
					'root'        => (string) $root['id'],
					'dir'         => (string) $root['dir'],
					'anchor'      => (string) ( $root['anchor'] ?? '' ),
					'rel'         => $file['rel'],
					'size'        => $file['size'],
					'rank'        => (int) $root['rank'],
					'shadowed'    => false,
					'shadowed_by' => '',
				];
				++$folder['skills'];
			}
			foreach ( $root_errors as $error ) {
				$errors[] = [
					'code'    => (string) $error['code'],
					'message' => (string) $error['message'],
					'source'  => (string) ( $error['source'] ?? $label ),
					'layer'   => $layer,
				];
			}
			$folder['errors'] = count( $root_errors );
			$folders[]        = $folder;
		}

		// 覆蓋：依層、根資料夾順序、路徑，同名的第一個採用。
		$skills = self::resolve( $skills, $errors );
		return [
			'skills'   => $skills,
			'examples' => $examples,
			'errors'   => $errors,
			'folders'  => $folders,
			'built_at' => time(),
		];
	}

	/**
	 * 全部根資料夾的檔案指紋。
	 *
	 * @param array<int, array<string, mixed>> $roots 根資料夾。
	 */
	public static function fingerprint( array $roots ): string {
		clearstatcache();
		$rows = [];
		foreach ( self::sorted_roots( $roots ) as $root ) {
			foreach ( YSSkillScanner::stat_rows( $root, self::FINGERPRINT_MAX_ROWS ) as $row ) {
				$rows[] = $root['id'] . '|' . $row;
				if ( count( $rows ) >= self::FINGERPRINT_MAX_ROWS ) {
					break 2;
				}
			}
		}
		return md5( count( $rows ) . "\n" . implode( "\n", $rows ) );
	}

	/**
	 * 篩選（全部條件 AND；被蓋掉的版本也列）。
	 *
	 * @param array<int, array<string, mixed>> $skills  skills。
	 * @param array<string, string>            $filters block、post_type、pack、layer。
	 * @return array<int, array<string, mixed>>
	 */
	public static function filter( array $skills, array $filters ): array {
		$block     = (string) ( $filters['block'] ?? '' );
		$post_type = (string) ( $filters['post_type'] ?? '' );
		$pack      = (string) ( $filters['pack'] ?? '' );
		$layer     = (string) ( $filters['layer'] ?? '' );
		$out       = [];
		foreach ( $skills as $skill ) {
			$applies = (array) ( $skill['applies_to'] ?? [] );
			if ( '' !== $layer && $layer !== $skill['layer'] ) {
				continue;
			}
			if ( '' !== $block && ! self::block_matches( (array) ( $applies['blocks'] ?? [] ), $block ) ) {
				continue;
			}
			if ( '' !== $post_type && ! in_array( $post_type, (array) ( $applies['post_types'] ?? [] ), true ) ) {
				continue;
			}
			if ( '' !== $pack && ! in_array( $pack, (array) ( $applies['packs'] ?? [] ), true ) ) {
				continue;
			}
			$out[] = $skill;
		}
		return $out;
	}

	/**
	 * 相關 skills（工具回應的 related_skills）：沒被蓋掉、applies_to.packs 含這個工具包，或 applies_to.blocks 對得上任一個區塊。
	 *
	 * @param array<string, mixed> $index  索引。
	 * @param string               $pack   工具包。
	 * @param string[]             $blocks 區塊名。
	 * @return string[]
	 */
	public static function related( array $index, string $pack, array $blocks ): array {
		$out = [];
		foreach ( (array) ( $index['skills'] ?? [] ) as $skill ) {
			if ( ! empty( $skill['shadowed'] ) || isset( $out[ $skill['name'] ] ) ) {
				continue;
			}
			$applies = (array) ( $skill['applies_to'] ?? [] );
			$hit     = '' !== $pack && in_array( $pack, (array) ( $applies['packs'] ?? [] ), true );
			if ( ! $hit && [] !== (array) ( $applies['blocks'] ?? [] ) ) {
				foreach ( $blocks as $block ) {
					if ( self::block_matches( (array) $applies['blocks'], (string) $block ) ) {
						$hit = true;
						break;
					}
				}
			}
			if ( $hit ) {
				$out[ $skill['name'] ] = true;
				if ( count( $out ) >= self::RELATED_MAX ) {
					break;
				}
			}
		}
		return array_keys( $out );
	}

	/**
	 * 整站通用的 skills（initialize 列出）：站台層與模組層、沒被蓋掉、沒寫 applies_to。
	 *
	 * @param array<string, mixed> $index 索引。
	 * @return array<int, array<string, mixed>>
	 */
	public static function general_skills( array $index ): array {
		$out = [];
		foreach ( (array) ( $index['skills'] ?? [] ) as $skill ) {
			if ( 'shared' !== $skill['layer'] && empty( $skill['shadowed'] ) && self::is_general( $skill ) ) {
				$out[] = $skill;
			}
		}
		return $out;
	}

	/**
	 * initialize 的說明段落：最多 20 條、每條說明 150 字內、總長不超過 INSTRUCTIONS_MAX_CHARS；沒有通用 skill 回空字串。
	 *
	 * @param array<int, array<string, mixed>> $general 整站通用的 skills。
	 * @param int                              $scoped  另外有幾條只適用特定區塊或工具包的 skills。
	 */
	public static function format_instructions( array $general, int $scoped ): string {
		if ( [] === $general ) {
			return '';
		}
		$head  = YSI18n::ai( '站方提供的說明，先用 skill-get 讀全文（MCP 工具 ys-mcp__skill-get，參數 name）再動手：' );
		$lines = [];
		$used  = mb_strlen( $head );
		$left  = count( $general );
		$tail  = static function ( int $left, int $scoped ): string {
			if ( $left > 0 && $scoped > 0 ) {
				return sprintf( YSI18n::ai( '（還有 %1$s 條整站通用的說明沒列出；另有 %2$s 條只適用特定區塊或工具包，用 ys-mcp__skills-list 查。）' ), $left, $scoped );
			}
			if ( $left > 0 ) {
				return sprintf( YSI18n::ai( '（還有 %s 條整站通用的說明沒列出，用 ys-mcp__skills-list 查。）' ), $left );
			}
			return $scoped > 0 ? sprintf( YSI18n::ai( '（另有 %s 條只適用特定區塊或工具包，用 ys-mcp__skills-list 查。）' ), $scoped ) : '';
		};
		foreach ( $general as $skill ) {
			if ( count( $lines ) >= self::INSTRUCTIONS_MAX_ITEMS ) {
				break;
			}
			$desc = (string) ( $skill['description'] ?? '' );
			if ( mb_strlen( $desc ) > self::INSTRUCTIONS_DESC_CHARS ) {
				$desc = mb_substr( $desc, 0, self::INSTRUCTIONS_DESC_CHARS - 1 ) . '…';
			}
			$line = sprintf( YSI18n::ai( '- %1$s：%2$s' ), (string) $skill['name'], $desc );
			// 留位置給結尾那一句（最壞情況：全部剩下的都沒列）。
			$reserve = mb_strlen( $tail( $left - 1, $scoped ) ) + 2;
			if ( $used + 1 + mb_strlen( $line ) + $reserve > self::INSTRUCTIONS_MAX_CHARS ) {
				break;
			}
			$lines[] = $line;
			$used   += 1 + mb_strlen( $line );
			--$left;
		}
		if ( [] === $lines ) {
			return '';
		}
		$end = $tail( $left, $scoped );
		return $head . "\n" . implode( "\n", $lines ) . ( '' !== $end ? "\n" . $end : '' );
	}

	/**
	 * initialize 要附的段落（這個代理有 skill-get 的授權才附）。
	 *
	 * @param array<string, string> $grants 這個代理有效的授權（ability => 模式）。
	 */
	public static function initialize_text( array $grants ): string {
		if ( ! isset( $grants[ YSSkillTools::GET_ABILITY ] ) ) {
			return '';
		}
		$index  = self::index( true );
		$scoped = 0;
		foreach ( (array) $index['skills'] as $skill ) {
			if ( 'shared' !== $skill['layer'] && empty( $skill['shadowed'] ) && ! self::is_general( $skill ) ) {
				++$scoped;
			}
		}
		return self::format_instructions( self::general_skills( $index ), $scoped );
	}

	/**
	 * 後台 SKILLS 分頁的資料。
	 *
	 * @return array<string, mixed>
	 */
	public static function admin_data(): array {
		$index = self::index( true );
		return [
			'folders'  => (array) $index['folders'],
			'skills'   => self::admin_rows( (array) $index['skills'] ),
			'examples' => array_map( [ self::class, 'public_example' ], (array) $index['examples'] ),
			'errors'   => (array) $index['errors'],
			'built_at' => (int) ( $index['built_at'] ?? 0 ),
		];
	}

	/**
	 * 後台列表的列。內附指引的檔案自己寫的 description 是給 AI 的語言（中文或英文）；
	 * 畫面不是中文時改用指引清單上的說明，那一份照登入者的語言（1.8.0）。
	 *
	 * @param array<int, array<string, mixed>> $skills 索引裡的 skill。
	 * @return array<int, array<string, mixed>>
	 */
	private static function admin_rows( array $skills ): array {
		$rows = array_map( [ self::class, 'public_row' ], $skills );
		if ( 'zh' === YSI18n::current() ) {
			return $rows;
		}
		$guides = YSGuideRepository::available();
		foreach ( $rows as $i => $row ) {
			if ( 'shared' === $row['layer'] && isset( $guides[ $row['name'] ] ) ) {
				$rows[ $i ]['description'] = $guides[ $row['name'] ]['description'];
			}
		}
		return $rows;
	}

	/**
	 * 對外的 skill 欄位（不含主機路徑）。
	 *
	 * @param array<string, mixed> $skill skill。
	 * @return array<string, mixed>
	 */
	public static function public_row( array $skill ): array {
		$row = [
			'name'        => (string) $skill['name'],
			'description' => (string) $skill['description'],
			'layer'       => (string) $skill['layer'],
			'source'      => (string) $skill['source'],
			'applies_to'  => [] !== (array) ( $skill['applies_to'] ?? [] ) ? (object) $skill['applies_to'] : new \stdClass(),
			'shadowed'    => (bool) $skill['shadowed'],
		];
		if ( null !== ( $skill['order'] ?? null ) ) {
			$row['order'] = (int) $skill['order'];
		}
		if ( '' !== (string) ( $skill['module'] ?? '' ) ) {
			$row['module'] = (string) $skill['module'];
		}
		if ( ! empty( $skill['shadowed'] ) ) {
			$row['shadowed_by'] = (string) $skill['shadowed_by'];
		}
		return $row;
	}

	/**
	 * 對外的範例欄位（不含 markup）。
	 *
	 * @param array<string, mixed> $example 範例。
	 * @return array<string, mixed>
	 */
	public static function public_example( array $example ): array {
		return array_filter(
			[
				'block'       => (string) $example['block'],
				'title'       => (string) $example['title'],
				'description' => (string) $example['description'],
				'kind'        => (string) $example['kind'],
				'layer'       => (string) $example['layer'],
				'source'      => (string) $example['source'],
			],
			static fn( $v ) => '' !== $v
		);
	}

	/**
	 * 區塊名對不對得上 applies_to.blocks（支援 ns/* 整個命名空間）。
	 *
	 * @param string[] $patterns applies_to.blocks。
	 * @param string   $block    區塊名。
	 */
	public static function block_matches( array $patterns, string $block ): bool {
		if ( '' === $block ) {
			return false;
		}
		foreach ( $patterns as $pattern ) {
			$pattern = (string) $pattern;
			if ( $pattern === $block ) {
				return true;
			}
			if ( '/*' === substr( $pattern, -2 ) && 0 === strpos( $block, substr( $pattern, 0, -1 ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 是不是整站通用（沒寫任何 applies_to）。
	 *
	 * @param array<string, mixed> $skill skill。
	 */
	public static function is_general( array $skill ): bool {
		foreach ( (array) ( $skill['applies_to'] ?? [] ) as $values ) {
			if ( [] !== (array) $values ) {
				return false;
			}
		}
		return true;
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 共用層（YS MCP 內附的 guides/）只回報清單上指引的錯誤；資料夾裡其他檔（index.php、沒啟用的工具包的指引）不是 skill。
	 *
	 * @param array<int, array<string, mixed>> $errors 掃描錯誤。
	 * @param array<string, mixed>             $root   共用層根資料夾。
	 * @return array<int, array<string, mixed>>
	 */
	private static function shared_errors( array $errors, array $root ): array {
		$listed = [];
		foreach ( array_keys( (array) ( $root['guides'] ?? [] ) ) as $slug ) {
			$listed[ $root['label'] . '/' . $slug . '.md' ] = true;
		}
		return array_values( array_filter( $errors, static fn( array $e ): bool => isset( $listed[ (string) ( $e['source'] ?? '' ) ] ) ) );
	}

	/**
	 * 快取鍵。
	 *
	 * @param array<int, array<string, mixed>> $roots 根資料夾。
	 */
	private static function cache_key( array $roots ): string {
		$parts = [
			(int) get_current_blog_id(),
			defined( 'YS_MCP_VERSION' ) ? YS_MCP_VERSION : '',
			self::PARSER_VERSION,
			YSI18n::current(), // 1.8.0：錯誤說明照目前語言存進索引，每種語言各存一份。
			get_stylesheet(),
			get_template(),
			self::active_plugin_dirs(),
			array_map(
				static fn( array $r ): array => [ $r['id'], $r['dir'], $r['label'], array_keys( (array) ( $r['guides'] ?? [] ) ), array_values( (array) ( $r['guides'] ?? [] ) ) ],
				$roots
			),
		];
		return self::CACHE_PREFIX . md5( (string) wp_json_encode( $parts ) );
	}

	/**
	 * 啟用中外掛的資料夾名（含整個網路啟用；單檔外掛不算），排序。
	 *
	 * @return string[]
	 */
	private static function active_plugin_dirs(): array {
		$active = (array) get_option( 'active_plugins', [] );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
		}
		$dirs = [];
		foreach ( $active as $file ) {
			$file = str_replace( '\\', '/', (string) $file );
			$dir  = dirname( $file );
			if ( '.' === $dir || '' === $dir || false !== strpos( $dir, '/' ) || 0 !== validate_file( $dir ) || '.' === $dir[0] ) {
				continue;
			}
			$dirs[ $dir ] = true;
		}
		$dirs = array_keys( $dirs );
		sort( $dirs );
		return $dirs;
	}

	/**
	 * 根資料夾依層、順序排好。
	 *
	 * @param array<int, array<string, mixed>> $roots 根資料夾。
	 * @return array<int, array<string, mixed>>
	 */
	private static function sorted_roots( array $roots ): array {
		usort(
			$roots,
			static fn( array $a, array $b ): int => ( self::LAYERS[ $a['layer'] ] ?? 9 ) <=> ( self::LAYERS[ $b['layer'] ] ?? 9 ) ?: (int) $a['rank'] <=> (int) $b['rank']
		);
		return $roots;
	}

	/**
	 * 同名覆蓋：依層、根資料夾順序、路徑，第一個採用；其他標 shadowed。同一層的重複另列 duplicate_name。
	 * 回傳依層、order（沒寫排最後）、name、根資料夾順序排好的清單。
	 *
	 * @param array<int, array<string, mixed>> $skills skills。
	 * @param array<int, array<string, mixed>> $errors 錯誤（累加）。
	 * @return array<int, array<string, mixed>>
	 */
	private static function resolve( array $skills, array &$errors ): array {
		usort(
			$skills,
			static fn( array $a, array $b ): int => self::LAYERS[ $a['layer'] ] <=> self::LAYERS[ $b['layer'] ] ?: $a['rank'] <=> $b['rank'] ?: strcmp( $a['rel'], $b['rel'] )
		);
		$winner    = [];
		$layer_top = []; // 每一層自己排第一的（不管有沒有被上層蓋掉）：同一層的重複一律對它列 duplicate_name。
		foreach ( $skills as $i => $skill ) {
			$name = (string) $skill['name'];
			$slot = $skill['layer'] . '|' . $name;
			if ( ! isset( $winner[ $name ] ) ) {
				$winner[ $name ]    = $i;
				$layer_top[ $slot ] = $i;
				continue;
			}
			$top                         = $skills[ $winner[ $name ] ];
			$skills[ $i ]['shadowed']    = true;
			$skills[ $i ]['shadowed_by'] = (string) $top['source'];
			if ( ! isset( $layer_top[ $slot ] ) ) {
				$layer_top[ $slot ] = $i; // 這一層的第一個，只是被上層蓋掉，不算重複。
				continue;
			}
			$own  = $skills[ $layer_top[ $slot ] ];
			$site = 0 === strpos( (string) $own['root'], 'site:sites/' );
			if ( ! empty( $own['shadowed'] ) ) {
				$message = $site
					? /* translators: 1: skill 名稱 2: 採用的檔案 3: 蓋過它的檔案 */ __( '同一層有同名的 skill「%1$s」，這一層採用 %2$s（子站資料夾優先）（它整體又被 %3$s 蓋過），這個版本不用。', 'ys-mcp' )
					: /* translators: 1: skill 名稱 2: 採用的檔案 3: 蓋過它的檔案 */ __( '同一層有同名的 skill「%1$s」，這一層採用 %2$s（它整體又被 %3$s 蓋過），這個版本不用。', 'ys-mcp' );
			} else {
				$message = $site
					? /* translators: 1: skill 名稱 2: 採用的檔案 */ __( '同一層有同名的 skill「%1$s」，這一層採用 %2$s（子站資料夾優先），這個版本不用。', 'ys-mcp' )
					: /* translators: 1: skill 名稱 2: 採用的檔案 */ __( '同一層有同名的 skill「%1$s」，這一層採用 %2$s，這個版本不用。', 'ys-mcp' );
			}
			$errors[] = [
				'code'    => 'duplicate_name',
				'message' => sprintf( $message, $name, $own['source'], $top['source'] ),
				'source'  => (string) $skill['source'],
				'layer'   => (string) $skill['layer'],
			];
		}
		usort(
			$skills,
			static function ( array $a, array $b ): int {
				$oa = null === $a['order'] ? PHP_INT_MAX : (int) $a['order'];
				$ob = null === $b['order'] ? PHP_INT_MAX : (int) $b['order'];
				return self::LAYERS[ $a['layer'] ] <=> self::LAYERS[ $b['layer'] ] ?: $oa <=> $ob ?: strcmp( (string) $a['name'], (string) $b['name'] ) ?: $a['rank'] <=> $b['rank'] ?: strcmp( $a['rel'], $b['rel'] );
			}
		);
		return $skills;
	}
}
