<?php
/**
 * core：網站設定（有型別的設定工具；v0.2）
 *
 * 每個工具只收自己那幾個 option，值先照 WordPress 後台的規則檢查（時區要在清單裡、首頁要是已發佈的頁面…），
 * 寫入走 update_option（會套 sanitize_option），寫完讀回。比 option-update 安全：不用核准也不會改到別的設定。
 * 搜尋引擎可見度會讓整站掉出搜尋，算 destructive（預設要核准）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSSettingsTools {

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$cat  = 'ys-mcp-core-site';
		$perm = static fn() => YSPermission::cap( 'manage_options', '修改網站設定' );
		return [
			'site-settings-get'             => [
				'label'        => '讀取網站基本設定',
				'description'  => '一次讀網站標題、標語、時區、日期與時間格式、一週起始、首頁與文章頁、每頁篇數、RSS、搜尋引擎可見度、固定網址結構。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'category'     => $cat,
				'input_schema' => self::empty_schema(),
				'execute'      => [ self::class, 'get_settings' ],
				'permission'   => static fn() => YSPermission::cap( 'manage_options', '讀取網站設定' ),
			],
			'site-identity-update'          => [
				'label'        => '修改網站標題與標語',
				'description'  => '修改網站標題（blogname）和／或標語（blogdescription）。只送要改的欄位。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'changes_options' => true,
				'capability'   => 'manage_options',
				'category'     => $cat,
				'idempotent'   => true,
				'customer_facing' => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'title'   => [ 'type' => 'string', 'maxLength' => 200 ],
						'tagline' => [ 'type' => 'string', 'maxLength' => 300 ],
					],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'update_identity' ],
				'permission'   => $perm,
			],
			'site-timezone-update'          => [
				'label'        => '修改網站時區',
				'description'  => '時區用地區名稱（例：Asia/Taipei，要在 PHP 時區清單裡）或 UTC 位移（UTC+8、UTC-5.5）。建議用地區名稱（會自動處理夏令時間）。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'changes_options' => true,
				'capability'   => 'manage_options',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'timezone' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 64 ] ],
					'required'             => [ 'timezone' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'update_timezone' ],
				'permission'   => $perm,
			],
			'site-date-format-update'       => [
				'label'        => '修改日期與時間格式',
				'description'  => '日期格式（例：Y-m-d、Y 年 n 月 j 日）、時間格式（例：H:i）、一週從星期幾開始（0＝星期日…6＝星期六）。只送要改的。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'changes_options' => true,
				'capability'   => 'manage_options',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'date_format'   => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 60 ],
						'time_format'   => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 60 ],
						'start_of_week' => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 6 ],
					],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'update_date_format' ],
				'permission'   => $perm,
			],
			'site-front-page-update'        => [
				'label'        => '設定首頁顯示',
				'description'  => 'show_on_front=posts（首頁顯示最新文章）或 page（首頁用靜態頁面，要給 front_page_id，可選 posts_page_id 當文章列表頁）。兩頁都要是已發佈的頁面、不能是同一頁。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'changes_options' => true,
				'capability'   => 'manage_options',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'show_on_front' => [ 'type' => 'string', 'enum' => [ 'posts', 'page' ] ],
						'front_page_id' => [ 'type' => 'integer', 'minimum' => 0 ],
						'posts_page_id' => [ 'type' => 'integer', 'minimum' => 0, 'description' => '0＝不設文章頁。' ],
					],
					'required'             => [ 'show_on_front' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'update_front_page' ],
				'permission'   => $perm,
			],
			'site-reading-update'           => [
				'label'        => '修改閱讀設定',
				'description'  => '文章列表每頁篇數（1～100）、RSS 篇數（1～100）、RSS 只輸出摘要。只送要改的。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'changes_options' => true,
				'capability'   => 'manage_options',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'posts_per_page'  => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ],
						'posts_per_rss'   => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ],
						'rss_use_excerpt' => [ 'type' => 'boolean' ],
					],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'update_reading' ],
				'permission'   => $perm,
			],
			'site-search-visibility-update' => [
				'label'        => '修改搜尋引擎可見度',
				'description'  => 'visible=false 會叫搜尋引擎不要索引整個網站（網站會慢慢掉出搜尋結果），預設要核准。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'changes_options' => true,
				'capability'   => 'manage_options',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'visible' => [ 'type' => 'boolean' ] ],
					'required'             => [ 'visible' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'update_search_visibility' ],
				'permission'   => $perm,
				'validate'     => [ self::class, 'validate_search_visibility' ],
				'preview'      => [ self::class, 'preview_search_visibility' ],
			],
			'permalinks-flush'              => [
				'label'        => '重設固定網址規則',
				'description'  => '重新產生固定網址的改寫規則（不改網址結構）。新增文章類型或分類法後網址 404 時用。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'manage_options',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => self::empty_schema(),
				'execute'      => [ self::class, 'flush_permalinks' ],
				'permission'   => $perm,
			],
		];
	}

	/**
	 * 空輸入。
	 *
	 * @return array<string, mixed>
	 */
	private static function empty_schema(): array {
		return [
			'type'                 => 'object',
			'properties'           => [],
			'additionalProperties' => false,
			'default'              => [],
		];
	}

	/**
	 * 頁面摘要（首頁、文章頁）。
	 *
	 * @param int $id 頁面 ID。
	 * @return array<string, mixed>|null
	 */
	private static function page_ref( int $id ): ?array {
		$page = $id > 0 ? get_post( $id ) : null;
		if ( ! $page instanceof \WP_Post ) {
			return null;
		}
		return [
			'id'     => (int) $page->ID,
			'title'  => wp_specialchars_decode( get_the_title( $page ), ENT_QUOTES ),
			'status' => $page->post_status,
		];
	}

	/**
	 * site-settings-get。
	 *
	 * @param mixed $input 輸入（不使用）。
	 * @return array<string, mixed>
	 */
	public static function get_settings( $input = null ): array {
		unset( $input );
		$front = (int) get_option( 'page_on_front' );
		$posts = (int) get_option( 'page_for_posts' );
		return [
			'title'              => wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ),
			'tagline'            => wp_specialchars_decode( (string) get_option( 'blogdescription' ), ENT_QUOTES ),
			'site_url'           => (string) get_option( 'siteurl' ),
			'home_url'           => (string) get_option( 'home' ),
			'language'           => (string) get_locale(),
			'timezone'           => (string) wp_timezone_string(),
			'timezone_string'    => (string) get_option( 'timezone_string' ),
			'gmt_offset'         => (float) get_option( 'gmt_offset' ),
			'date_format'        => (string) get_option( 'date_format' ),
			'time_format'        => (string) get_option( 'time_format' ),
			'start_of_week'      => (int) get_option( 'start_of_week' ),
			'show_on_front'      => (string) get_option( 'show_on_front' ),
			'front_page'         => self::page_ref( $front ),
			'posts_page'         => self::page_ref( $posts ),
			'posts_per_page'     => (int) get_option( 'posts_per_page' ),
			'posts_per_rss'      => (int) get_option( 'posts_per_rss' ),
			'rss_use_excerpt'    => (bool) get_option( 'rss_use_excerpt' ),
			'search_visible'     => '0' !== (string) get_option( 'blog_public' ),
			'permalink_structure' => (string) get_option( 'permalink_structure' ),
			'category_base'      => (string) get_option( 'category_base' ),
			'tag_base'           => (string) get_option( 'tag_base' ),
		];
	}

	/**
	 * site-identity-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_identity( $input = null ) {
		$map     = [
			'title'   => 'blogname',
			'tagline' => 'blogdescription',
		];
		$changes = [];
		foreach ( $map as $key => $option ) {
			if ( ! is_array( $input ) || ! array_key_exists( $key, $input ) ) {
				continue;
			}
			if ( ! is_string( $input[ $key ] ) ) {
				return new \WP_Error( 'ys_mcp_bad_value', $key . ' 要是字串。' );
			}
			if ( YSSecretMasker::holds_mask( $input[ $key ] ) ) {
				return new \WP_Error( 'ys_mcp_masked_value', $key . ' 裡有遮蔽字串，不能寫進網站。' );
			}
			// 0.3.0-beta.9：不安全 HTML 看送來的原文（sanitize_text_field 會把標籤拿掉；這裡拒收、不偷偷拿掉），跟原值比。
			$unsafe = \YangSheep\MCP\Security\YSHtmlGuard::check_value( $input[ $key ], (string) get_option( $option ), $key );
			if ( is_wp_error( $unsafe ) ) {
				return $unsafe;
			}
			$value = sanitize_text_field( $input[ $key ] );
			if ( 'title' === $key && '' === trim( $value ) ) {
				return new \WP_Error( 'ys_mcp_bad_value', '網站標題不能是空的。' );
			}
			$changes[ $option ] = $value;
		}
		if ( [] === $changes ) {
			return new \WP_Error( 'ys_mcp_nothing_to_update', '沒有要改的欄位（title、tagline）。' );
		}
		return self::write( $changes, '已更新網站標題與標語。' );
	}

	/**
	 * 時區字串是不是可以用：PHP 時區清單或 UTC±n（WordPress 後台的規則）。
	 *
	 * @param string $timezone 時區。
	 * @return array{timezone_string: string, gmt_offset: float}|\WP_Error
	 */
	public static function parse_timezone( string $timezone ) {
		$timezone = trim( $timezone );
		if ( in_array( $timezone, timezone_identifiers_list( \DateTimeZone::ALL_WITH_BC ), true ) ) {
			return [
				'timezone_string' => $timezone,
				'gmt_offset'      => 0.0,
			];
		}
		if ( preg_match( '/^UTC([+-])(\d{1,2})(?:\.(5|75|0))?$/', $timezone, $m ) ) {
			$hours = (int) $m[2] + ( isset( $m[3] ) ? (float) ( '0.' . $m[3] ) : 0.0 );
			if ( $hours > 14 ) {
				return new \WP_Error( 'ys_mcp_bad_timezone', 'UTC 位移最多 ±14。' );
			}
			return [
				'timezone_string' => '',
				'gmt_offset'      => '-' === $m[1] ? -$hours : $hours,
			];
		}
		return new \WP_Error( 'ys_mcp_bad_timezone', '時區要用地區名稱（例：Asia/Taipei）或 UTC±n（例：UTC+8）：' . mb_substr( $timezone, 0, 64 ) . '。' );
	}

	/**
	 * site-timezone-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_timezone( $input = null ) {
		$parsed = self::parse_timezone( YSPostTools::str_arg( $input, 'timezone' ) );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		$changes = [ 'timezone_string' => $parsed['timezone_string'] ];
		if ( '' === $parsed['timezone_string'] ) {
			$changes['gmt_offset'] = $parsed['gmt_offset'];
		}
		return self::write( $changes, '已更新時區：' . ( '' !== $parsed['timezone_string'] ? $parsed['timezone_string'] : YSPostTools::str_arg( $input, 'timezone' ) ) . '。' );
	}

	/**
	 * site-date-format-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_date_format( $input = null ) {
		$changes = [];
		foreach ( [ 'date_format', 'time_format' ] as $key ) {
			if ( is_array( $input ) && array_key_exists( $key, $input ) ) {
				$value = is_string( $input[ $key ] ) ? trim( wp_strip_all_tags( $input[ $key ] ) ) : '';
				if ( '' === $value ) {
					return new \WP_Error( 'ys_mcp_bad_value', $key . ' 不能是空的。' );
				}
				$changes[ $key ] = $value;
			}
		}
		if ( is_array( $input ) && array_key_exists( 'start_of_week', $input ) ) {
			$day = $input['start_of_week'];
			if ( ! is_int( $day ) || $day < 0 || $day > 6 ) {
				return new \WP_Error( 'ys_mcp_bad_value', 'start_of_week 要是 0～6。' );
			}
			$changes['start_of_week'] = $day;
		}
		if ( [] === $changes ) {
			return new \WP_Error( 'ys_mcp_nothing_to_update', '沒有要改的欄位（date_format、time_format、start_of_week）。' );
		}
		$result = self::write( $changes, '已更新日期與時間格式。' );
		if ( is_array( $result ) ) {
			$result['sample'] = [
				'date' => wp_date( (string) get_option( 'date_format' ) ),
				'time' => wp_date( (string) get_option( 'time_format' ) ),
			];
		}
		return $result;
	}

	/**
	 * 首頁、文章頁的頁面要是已發佈的 page。
	 *
	 * @param int    $id   頁面 ID。
	 * @param string $what 欄位名稱。
	 * @return true|\WP_Error
	 */
	private static function check_page( int $id, string $what ) {
		$page = get_post( $id );
		if ( ! $page instanceof \WP_Post || 'page' !== $page->post_type ) {
			return new \WP_Error( 'ys_mcp_bad_page', $what . ' #' . $id . ' 不是頁面。' );
		}
		if ( 'publish' !== $page->post_status ) {
			return new \WP_Error( 'ys_mcp_bad_page', $what . ' #' . $id . ' 還沒發佈（狀態 ' . $page->post_status . '），先發佈再設定。' );
		}
		return true;
	}

	/**
	 * site-front-page-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_front_page( $input = null ) {
		$show = YSPostTools::str_arg( $input, 'show_on_front' );
		if ( 'posts' === $show ) {
			return self::write( [ 'show_on_front' => 'posts' ], '首頁改成顯示最新文章。' );
		}
		if ( 'page' !== $show ) {
			return new \WP_Error( 'ys_mcp_bad_value', 'show_on_front 要是 posts 或 page。' );
		}
		$front = YSPermission::int_arg( $input, 'front_page_id' );
		if ( $front <= 0 ) {
			return new \WP_Error( 'ys_mcp_bad_value', 'show_on_front=page 時要給 front_page_id。' );
		}
		$ok = self::check_page( $front, '首頁' );
		if ( true !== $ok ) {
			return $ok;
		}
		$changes = [
			'show_on_front' => 'page',
			'page_on_front' => $front,
		];
		if ( is_array( $input ) && array_key_exists( 'posts_page_id', $input ) ) {
			$posts = YSPermission::int_arg( $input, 'posts_page_id' );
			if ( $posts > 0 ) {
				if ( $posts === $front ) {
					return new \WP_Error( 'ys_mcp_bad_value', '首頁和文章頁不能是同一頁。' );
				}
				$ok = self::check_page( $posts, '文章頁' );
				if ( true !== $ok ) {
					return $ok;
				}
			}
			$changes['page_for_posts'] = $posts;
		} elseif ( (int) get_option( 'page_for_posts' ) === $front ) {
			return new \WP_Error( 'ys_mcp_bad_value', '頁面 #' . $front . ' 目前是文章頁；要當首頁請同時給 posts_page_id（0＝不設文章頁）。' );
		}
		return self::write( $changes, '首頁改成靜態頁面 #' . $front . '。' );
	}

	/**
	 * site-reading-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_reading( $input = null ) {
		$changes = [];
		foreach ( [ 'posts_per_page', 'posts_per_rss' ] as $key ) {
			if ( is_array( $input ) && array_key_exists( $key, $input ) ) {
				$value = $input[ $key ];
				if ( ! is_int( $value ) || $value < 1 || $value > 100 ) {
					return new \WP_Error( 'ys_mcp_bad_value', $key . ' 要是 1～100。' );
				}
				$changes[ $key ] = $value;
			}
		}
		if ( is_array( $input ) && array_key_exists( 'rss_use_excerpt', $input ) ) {
			$changes['rss_use_excerpt'] = true === $input['rss_use_excerpt'] ? 1 : 0;
		}
		if ( [] === $changes ) {
			return new \WP_Error( 'ys_mcp_nothing_to_update', '沒有要改的欄位（posts_per_page、posts_per_rss、rss_use_excerpt）。' );
		}
		return self::write( $changes, '已更新閱讀設定。' );
	}

	/**
	 * site-search-visibility-update 的驗證：值要跟現在不同。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_search_visibility( $input = null ) {
		if ( ! is_array( $input ) || ! is_bool( $input['visible'] ?? null ) ) {
			return new \WP_Error( 'ys_mcp_bad_value', 'visible 要是 true 或 false。' );
		}
		$now = '0' !== (string) get_option( 'blog_public' );
		if ( $now === $input['visible'] ) {
			return new \WP_Error( 'ys_mcp_nothing_to_update', '搜尋引擎可見度已經是' . ( $now ? '「可見」' : '「不要索引」' ) . '，不用改。' );
		}
		return true;
	}

	/**
	 * site-search-visibility-update 的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function preview_search_visibility( $input = null ): array {
		$visible = is_array( $input ) && true === ( $input['visible'] ?? null );
		return [
			'summary'  => $visible ? __( '讓搜尋引擎重新索引網站', 'ys-mcp' ) : __( '叫搜尋引擎不要索引整個網站', 'ys-mcp' ),
			'rows'     => [
				[ 'label' => __( '網站', 'ys-mcp' ), 'value' => home_url( '/' ) ],
				[ 'label' => __( '搜尋引擎可見度', 'ys-mcp' ), 'value' => ( $visible ? __( '不要索引 → 可見', 'ys-mcp' ) : __( '可見 → 不要索引', 'ys-mcp' ) ), 'tone' => $visible ? 'warning' : 'danger' ],
			],
			'warnings' => $visible ? [] : [ __( '核准後網站會慢慢從 Google 等搜尋結果消失，正式站請確認不是誤操作。', 'ys-mcp' ) ],
		];
	}

	/**
	 * site-search-visibility-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_search_visibility( $input = null ) {
		$checked = self::validate_search_visibility( $input );
		if ( true !== $checked ) {
			return $checked;
		}
		$visible = true === $input['visible'];
		return self::write( [ 'blog_public' => $visible ? 1 : 0 ], $visible ? '搜尋引擎可見度改成「可見」。' : '已叫搜尋引擎不要索引網站。' );
	}

	/**
	 * permalinks-flush。
	 *
	 * @param mixed $input 輸入（不使用）。
	 * @return array<string, mixed>
	 */
	public static function flush_permalinks( $input = null ): array {
		unset( $input );
		flush_rewrite_rules( false );
		$rules = get_option( 'rewrite_rules' );
		return [
			'message'             => '已重新產生固定網址規則（沒有改結構，也沒有改 .htaccess）。',
			'permalink_structure' => (string) get_option( 'permalink_structure' ),
			'rules'               => is_array( $rules ) ? count( $rules ) : 0,
		];
	}

	/**
	 * 寫 option、讀回比對。
	 *
	 * @param array<string, mixed> $changes option => 值。
	 * @param string               $message 成功訊息。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function write( array $changes, string $message ) {
		$before = [];
		foreach ( $changes as $option => $value ) {
			$before[ $option ] = get_option( $option );
		}
		// 0.3.0-beta.9：不安全 HTML（YSHtmlGuard；網站標題、標語會出現在前台），跟原值比，原本就有的照收。
		// 0.3.0-beta.11：每個 option 的值（第 1 層）不管鍵名都看危險網址。
		// 0.3.0-beta.12：網站標題、標語（blogname、blogdescription）是純文字，不看危險網址（「JavaScript: 入門書」這種標題照收；
		// beta.11 起被擋）：WordPress 7.1 的 bloginfo 濾鏡有 esc_html（default-filters.php），core/site-title 再 esc_html、
		// 連結是 home_url()；沒有區塊綁定來源讀 option。HTML、事件屬性照查。
		$unsafe = \YangSheep\MCP\Security\YSHtmlGuard::check_value( $changes, $before, 'settings', false, 1, [ [ 'blogname' ], [ 'blogdescription' ] ] );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		foreach ( $changes as $option => $value ) {
			update_option( $option, $value );
		}
		$after = [];
		foreach ( $changes as $option => $value ) {
			$stored = get_option( $option );
			if ( (string) sanitize_option( $option, $value ) !== (string) $stored ) {
				return new \WP_Error( 'ys_mcp_write_mismatch', '設定 ' . $option . ' 寫入後讀回的值不同（可能被其他外掛改掉）：' . mb_substr( (string) $stored, 0, 80 ) . '。' );
			}
			$after[ $option ] = $stored;
		}
		return [
			'message' => $message,
			'before'  => $before,
			'after'   => $after,
		];
	}
}
