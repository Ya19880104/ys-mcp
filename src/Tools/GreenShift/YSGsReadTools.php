<?php
/**
 * GreenShift：唯讀工具（site-info、classes-list、class-get、palette-get、page-read、markup-validate、local-css-audit）
 *
 * 0.3.0-beta.4：模組用 ys_mcp_register 宣告的樣式類別（YSGsEnvironment::module_classes()）在 classes-list 列成 source=module、
 * site-info 計數、page-read 標 kind=module、markup-validate 與 local-css-audit 算已定義。
 * 0.3.0-beta.6：模組的保留前綴（YSGsEnvironment::reserved_prefixes()）在 site-info 與 classes-list 列成 reserved_prefixes；
 * markup-validate 的 local_css 與 global_css 用保留前綴開頭的名稱拒收（local_name_is_module_prefix、class_is_module_prefix）。
 * 0.3.0-beta.7：舊式全域類別（YSGsEnvironment::legacy_classes()：class-upsert 不管的條目）在 classes-list 列成 source=global_legacy、
 * 撞到模組類別或保留前綴標 conflicts_with_module；site-info 計數並提醒（legacy_note）。只列不改、不刪。
 *
 * 掃使用處一律用 $wpdb 直查，不用 WP_Query（多語外掛的 pre_get_posts 會依語言排除文章，規格 §1.5 第 9 點）。
 *
 * @package YangSheep\MCP\Tools\GreenShift
 */

namespace YangSheep\MCP\Tools\GreenShift;

use YangSheep\MCP\Tools\Modules\YSModuleBlockRules;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSGsReadTools {

	/** page-read 的 raw 上限。 */
	private const RAW_LIMIT = 204800;

	/** classes-list 沒給 per_page 時每頁幾筆（0.3.0-beta.5：工具說明也引用這個值，跟程式一致）。 */
	public const CLASSES_PER_PAGE = 20;

	/** classes-list 的 per_page 上限。 */
	public const CLASSES_PER_PAGE_MAX = 100;

	/* ───────────── 權限 ───────────── */

	/**
	 * 一般：edit_posts。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_read( $input = null ) {
		unset( $input );
		return YSPermission::cap( 'edit_posts', '讀取 GreenShift 設定' );
	}

	/**
	 * 這篇的 edit_post。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_edit_post( $input = null ) {
		$post = YSGsEnvironment::resolve_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		return YSPermission::object_cap( 'edit_post', $post->ID, '編輯這篇內容' );
	}

	/**
	 * markup-validate：edit_posts；有給 post_id 時要能編輯那篇。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_validate( $input = null ) {
		$check = YSPermission::cap( 'edit_posts', '檢查區塊內容' );
		if ( true !== $check ) {
			return $check;
		}
		if ( is_array( $input ) && isset( $input['post_id'] ) ) {
			return self::can_edit_post( $input );
		}
		return true;
	}

	/* ───────────── 工具 ───────────── */

	/**
	 * greenshift-site-info。
	 *
	 * @param mixed $input 輸入（不使用）。
	 * @return array<string, mixed>
	 */
	public static function site_info( $input = null ): array {
		unset( $input );
		$raw      = YSGsEnvironment::raw_option();
		$settings = YSGsEnvironment::settings( $raw );
		$classes  = YSGsEnvironment::global_classes( $settings );
		$prefixes = [];
		foreach ( $classes as $entry ) {
			$prefix              = preg_match( '/^([a-z0-9]+[-_+])/i', (string) $entry['value'], $m ) ? strtolower( $m[1] ) : '(其他)';
			$prefixes[ $prefix ] = ( $prefixes[ $prefix ] ?? 0 ) + 1;
		}
		arsort( $prefixes );
		// 0.3.0-beta.4：模組用 ys_mcp_register 宣告的樣式類別（依來源模組計數）。
		$modules        = [];
		$module_classes = YSGsEnvironment::module_classes();
		foreach ( $module_classes as $decl ) {
			$slug = (string) $decl['module'];
			if ( ! isset( $modules[ $slug ] ) ) {
				$modules[ $slug ] = [
					'module'         => $slug,
					'name'           => (string) $decl['module_name'],
					'class_count'    => 0,
					'modifier_count' => 0,
				];
			}
			++$modules[ $slug ]['class_count'];
			$modules[ $slug ]['modifier_count'] += count( (array) $decl['modifiers'] );
		}
		$reserved = YSGsEnvironment::reserved_prefixes();
		$bp       = YSGsEnvironment::breakpoints();
		$edition  = YSGsEnvironment::edition();
		// 0.3.0-beta.7：class-upsert 管的（source=global）與舊式的（source=global_legacy）分開計數。
		$managed   = YSGsEnvironment::managed_classes( $settings );
		$legacy    = YSGsEnvironment::legacy_classes( $settings );
		$conflicts = array_values( array_filter( $legacy, static fn( array $row ): bool => [] !== $row['conflicts'] ) );
		// 0.3.0-beta.8：class-upsert 管的全域類別也核撞名（名稱或 CSS 裡的類別是模組宣告的類別或保留前綴）。
		$global_conflicts = array_values( array_filter( YSGsEnvironment::managed_rows( $settings ), static fn( array $row ): bool => [] !== $row['conflicts'] ) );
		return [
			'version'            => YSGsEnvironment::version(),
			'edition'            => $edition,
			'local_css_handle'   => 'gl-page-builder' === $edition ? 'gspb-post-css' : 'greenshift-post-css',
			'enable_head_inline' => ! empty( $settings['enable_head_inline'] ),
			'output_mode'        => ! empty( $settings['enable_head_inline'] ) ? '全域類別改由 render_block 逐區塊輸出（Merged Inline）' : '每頁輸出全部全域類別（greenshift-global-css）',
			'option_exists'      => null !== $raw,
			'breakpoints'        => [
				'tablet_max_width'           => ( $bp['desktop_down'] ?? 991.98 ) . 'px',
				'landscape_mobile_max_width' => ( $bp['tablet_down'] ?? 767.98 ) . 'px',
				'mobile_max_width'           => ( $bp['mobile_down'] ?? 575.98 ) . 'px',
				'raw'                        => $bp,
				'note'                       => 'styleAttributes 陣列是 [桌機, 平板, 橫式手機, 手機]；寫 991.98／767.98／575.98 也會被 GreenShift 換成站台值。',
			],
			'global_class_count' => count( $managed ),
			'global_conflict_count' => count( $global_conflicts ),
			'global_conflicts'      => array_slice( array_map( static fn( array $row ): array => self::legacy_brief( $row ), $global_conflicts ), 0, 20 ),
			'global_conflict_note'  => self::global_conflict_note( count( $global_conflicts ) ),
			'class_prefixes'     => $prefixes,
			'legacy_class_count'    => count( $legacy ),
			'legacy_conflict_count' => count( $conflicts ),
			'legacy_conflicts'      => array_slice( array_map( static fn( array $row ): array => self::legacy_brief( $row ), $conflicts ), 0, 20 ),
			'legacy_note'           => self::legacy_note( $legacy, ! empty( $settings['enable_head_inline'] ) ),
			'module_class_count' => count( $module_classes ),
			'module_classes'     => array_values( $modules ),
			'module_class_note'  => [] === $module_classes ? '' : '模組類別（greenshift-classes-list 的 source=module）的樣式在模組自己的 CSS、全站載入：在 className 直接引用，照 parent／modifiers 組合；不能用 class-upsert 改，也不要用 local CSS 重做。',
			// 0.3.0-beta.6：宣告了 class_prefixes 或 style_classes 的模組，這些開頭的類別由模組自己輸出。
			'reserved_prefixes'  => $reserved,
			'reserved_note'      => self::reserved_note( $reserved ),
			'upsert_prefixes'    => YSGsClassNames::required_prefixes(), // 1.7.2：空陣列＝名稱自己決定。
			'class_naming'       => YSGsClassNames::rules(),
			'theme'              => [
				'template'   => get_template(),
				'stylesheet' => get_stylesheet(),
			],
			'palette_source'     => [] !== YSGsEnvironment::palette() ? 'blocksy' : 'none',
			'validator_mode'     => YSGsEnvironment::validator_mode(),
		];
	}

	/**
	 * greenshift-classes-list：GreenShift 全域類別（source=global）與模組用 ys_mcp_register 宣告的樣式類別（source=module，0.3.0-beta.4）。
	 *
	 * 篩選：source（all 預設／global／global_legacy／module）、module（只列這個模組的類別，不列全域類別）、prefix（預設不篩；給了就套在
	 * 全域類別、舊式全域類別的 names 與模組類別）、search（全域比對名稱與 CSS；舊式比對 names、label、CSS；模組比對名稱、說明、群組、
	 * parent、modifiers）、tag（只看全域與舊式類別的標籤，給了就不列模組類別）。排序：全域類別依名稱，接著舊式全域類別（0.3.0-beta.7），
	 * 再接模組類別（模組依註冊順序、同一模組依名稱）；分頁照 page／per_page。
	 * 模組類別不附 CSS（樣式在模組自己的 CSS 檔），include_css 只對全域類別有用。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function classes_list( $input = null ): array {
		$input       = is_array( $input ) ? $input : [];
		$source      = in_array( $input['source'] ?? 'all', [ 'all', 'global', 'global_legacy', 'module' ], true ) ? (string) ( $input['source'] ?? 'all' ) : 'all';
		$module      = isset( $input['module'] ) ? strtolower( trim( (string) $input['module'] ) ) : '';
		$prefix_set  = array_key_exists( 'prefix', $input );
		$prefix      = $prefix_set ? (string) $input['prefix'] : '';
		$search      = isset( $input['search'] ) ? mb_strtolower( trim( (string) $input['search'] ) ) : '';
		$tag         = isset( $input['tag'] ) ? strtolower( trim( (string) $input['tag'] ) ) : '';
		$include_css = ! empty( $input['include_css'] );
		$per_page    = max( 1, min( self::CLASSES_PER_PAGE_MAX, (int) ( $input['per_page'] ?? self::CLASSES_PER_PAGE ) ) );
		$page        = max( 1, (int) ( $input['page'] ?? 1 ) );

		$settings = YSGsEnvironment::settings();
		$classes  = YSGsEnvironment::managed_classes( $settings );
		usort( $classes, static fn( $a, $b ) => strcmp( (string) $a['value'], (string) $b['value'] ) );
		$matched = in_array( $source, [ 'module', 'global_legacy' ], true ) || '' !== $module ? [] : array_values(
			array_filter(
				$classes,
				static function ( array $entry ) use ( $prefix, $search, $tag ): bool {
					$value = (string) $entry['value'];
					if ( '' !== $prefix && 0 !== strpos( $value, $prefix ) ) {
						return false;
					}
					if ( '' !== $tag && strtolower( (string) ( $entry['tag'] ?? '' ) ) !== $tag ) {
						return false;
					}
					if ( '' !== $search && false === mb_strpos( mb_strtolower( $value . ' ' . (string) ( $entry['css'] ?? '' ) ), $search ) ) {
						return false;
					}
					return true;
				}
			)
		);
		// 0.3.0-beta.7：舊式全域類別（class-upsert 不管的條目）。prefix、search、tag 照套。
		$legacy_all = YSGsEnvironment::legacy_classes( $settings );
		$legacy     = in_array( $source, [ 'all', 'global_legacy' ], true ) && '' === $module ? array_values(
			array_filter(
				$legacy_all,
				static function ( array $row ) use ( $prefix_set, $prefix, $search, $tag ): bool {
					if ( $prefix_set && '' !== $prefix && [] === array_filter( $row['names'], static fn( $n ) => 0 === strpos( (string) $n, $prefix ) ) ) {
						return false;
					}
					if ( '' !== $tag && strtolower( (string) ( $row['entry']['tag'] ?? '' ) ) !== $tag ) {
						return false;
					}
					if ( '' !== $search && false === mb_strpos( mb_strtolower( implode( ' ', $row['names'] ) . ' ' . (string) ( $row['entry']['label'] ?? '' ) . ' ' . $row['css'] ), $search ) ) {
						return false;
					}
					return true;
				}
			)
		) : [];
		usort( $legacy, static fn( $a, $b ) => strcmp( (string) ( $a['value'] ?? '' ) . "\x7f" . implode( ',', $a['names'] ), (string) ( $b['value'] ?? '' ) . "\x7f" . implode( ',', $b['names'] ) ) );
		$module_classes = YSGsEnvironment::module_classes();
		$modules        = [];
		if ( ! in_array( $source, [ 'global', 'global_legacy' ], true ) && '' === $tag ) {
			foreach ( $module_classes as $name => $decl ) {
				$name = (string) $name;
				if ( '' !== $module && (string) $decl['module'] !== $module ) {
					continue;
				}
				if ( $prefix_set && '' !== $prefix && 0 !== strpos( $name, $prefix ) ) {
					continue;
				}
				if ( '' !== $search && false === mb_strpos( mb_strtolower( implode( ' ', array_merge( [ $name, (string) $decl['description'], (string) $decl['group'], (string) $decl['parent'] ], (array) $decl['modifiers'] ) ) ), $search ) ) {
					continue;
				}
				$modules[] = [ $name, $decl ];
			}
		}
		$rows = [];
		foreach ( $matched as $entry ) {
			$rows[] = [ 'global', $entry ];
		}
		foreach ( $legacy as $row ) {
			$rows[] = [ 'legacy', $row ];
		}
		foreach ( $modules as $row ) {
			$rows[] = [ 'module', $row ];
		}

		$items = [];
		$ctx   = null;
		foreach ( array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ) as [ $kind, $entry ] ) {
			if ( 'module' === $kind ) {
				$items[] = self::module_item( (string) $entry[0], (array) $entry[1] );
				continue;
			}
			if ( 'legacy' === $kind ) {
				$items[] = self::legacy_item( (array) $entry, $include_css );
				continue;
			}
			$css  = (string) ( $entry['css'] ?? '' );
			$item = [
				'value'                => (string) $entry['value'],
				'source'               => 'global',
				'tag'                  => (string) ( $entry['tag'] ?? '' ),
				'css_length'           => strlen( $css ),
				'has_style_attributes' => ! empty( $entry['attributes']['styleAttributes'] ),
				'selectors'            => array_values( array_map( static fn( $s ) => is_array( $s ) ? (string) ( $s['value'] ?? '' ) : '', (array) ( $entry['selectors'] ?? [] ) ) ),
				'summary'              => YSGsCssParser::summary( (string) $entry['value'], $css ),
			];
			// 0.3.0-beta.8：跟 global_legacy 一樣標出撞到模組的（名稱或 CSS 裡的類別）。
			$conflicts                     = YSGsEnvironment::name_conflicts( YSGsEnvironment::entry_names( $entry )['names'], $ctx );
			$item['conflicts_with_module'] = [] !== $conflicts;
			$item['conflicts']             = $conflicts;
			if ( [] !== $conflicts ) {
				$own             = [] !== array_filter( $conflicts, static fn( array $c ): bool => (string) $c['class'] === (string) $entry['value'] );
				$item['warning'] = '這個全域類別撞到模組：' . self::conflict_parts( $conflicts ) . '。GreenShift 會把它的 CSS 輸出在前台，跟模組自己的 CSS 互相覆蓋；'
					. ( $own
						? '名稱本身撞到，class-upsert 不能改它（class_is_module、class_is_module_prefix），請站長到 GreenShift 的全域類別設定確認後移除。'
						: '是 CSS 裡的規則撞到：可以用 class-upsert 把那些規則拿掉，或請站長到 GreenShift 的全域類別設定確認後移除。' );
			}
			if ( ! preg_match( '/^[a-z0-9_-]+$/', (string) $entry['value'] ) ) {
				$item['suspicious'] = true;
			}
			if ( $include_css ) {
				$item['css'] = $css . implode( '', array_map( static fn( $s ) => is_array( $s ) ? (string) ( $s['css'] ?? '' ) : '', (array) ( $entry['selectors'] ?? [] ) ) );
			}
			$items[] = $item;
		}
		$notes    = [];
		$reserved = YSGsEnvironment::reserved_prefixes();
		if ( [] === $classes && [] === $legacy_all && 'module' !== $source ) {
			$notes[] = '這站還沒有任何 GreenShift 全域類別。';
		}
		if ( [] !== $legacy_all && 'module' !== $source ) {
			$notes[] = self::legacy_note( $legacy_all, ! empty( $settings['enable_head_inline'] ) );
		}
		if ( [] !== $module_classes && 'global' !== $source ) {
			$notes[] = '模組類別（source=module）是模組用 ys_mcp_register 宣告的，樣式在模組自己的 CSS、全站載入：在 className 直接引用，照 parent（外層要搭配的類別）與 modifiers（修飾類別，和本體一起加）組合；不能用 greenshift-class-upsert 改，也不要用 local CSS 重做。';
			if ( '' !== $tag ) {
				$notes[] = '有給 tag 時只列全域類別（模組類別沒有標籤資料）。';
			}
		}
		if ( [] !== $reserved ) {
			$notes[] = self::reserved_note( $reserved );
		}
		return [
			'hash'              => YSGsEnvironment::classes_hash( $settings ),
			'total'             => count( $rows ),
			'global_total'      => count( $matched ),
			'legacy_total'      => count( $legacy ),
			'module_total'      => count( $modules ),
			'page'              => $page,
			'per_page'          => $per_page,
			'has_more'          => $page * $per_page < count( $rows ),
			'items'             => $items,
			// 0.3.0-beta.6：各模組的保留前綴（不分頁、不受篩選影響）。
			'reserved_prefixes' => $reserved,
			'note'              => implode( ' ', $notes ),
		];
	}

	/**
	 * 保留前綴的說明（0.3.0-beta.6；site-info 與 classes-list 共用）。沒有保留前綴回空字串。
	 *
	 * @param array<int, array<string, mixed>> $reserved YSGsEnvironment::reserved_prefixes()。
	 */
	private static function reserved_note( array $reserved ): string {
		if ( [] === $reserved ) {
			return '';
		}
		return '保留前綴（reserved_prefixes）是模組宣告的類別開頭，這些開頭的類別由模組自己輸出：只用 classes-list 列出的 source=module 類別，'
			. '不要手寫沒列出的、也不要用 local CSS 或 class-upsert 建這些開頭的類別（工具會拒收：local_name_is_module_prefix、class_is_module_prefix）；'
			. '本頁樣式另取本頁前綴（例 pg-）。寫入時（GreenShift 區塊與其他區塊一樣）className、dynamicGClasses 用了這些開頭、又不是 source=module 的類別一律拒收'
			. '（ys_mcp_block_attrs_invalid，rule=module_reserved_prefix；舊內容原本就有、這次沒改的只警告），站上舊的 GreenShift 全域類別（source=global_legacy 或 global）有同名的也一樣拒收。'
			. 'active: false 的模組不在模組清單裡，但它的 CSS 照樣在前台，前綴一樣保留（它的類別一律拒收）。';
	}

	/**
	 * 舊式全域類別的說明（0.3.0-beta.7；site-info 與 classes-list 共用）。沒有舊式類別回空字串。
	 *
	 * @param array<int, array<string, mixed>> $legacy      YSGsEnvironment::legacy_classes()。
	 * @param bool                             $head_inline 有沒有開 enable_head_inline。
	 */
	private static function legacy_note( array $legacy, bool $head_inline ): string {
		if ( [] === $legacy ) {
			return '';
		}
		$conflicts = count( array_filter( $legacy, static fn( array $row ): bool => [] !== $row['conflicts'] ) );
		return '有舊式全域類別，會在含 GreenShift 區塊的頁面輸出'
			. ( $head_inline
				? '（這站開了 enable_head_inline：區塊 className 用到的類別才輸出，沒有 value 的條目不會輸出）'
				: '（GreenShift 預設把 global_classes 每個條目的 CSS 都放進 greenshift-global-css、不看 value，前台頁面都會載入；有些模組或主題只在沒有 GreenShift 區塊的頁面移除它）' )
			. '。共 ' . count( $legacy ) . ' 個（classes-list 的 source=global_legacy）：站上原本就有、不是 AI 建的（或沒有 value），工具不會改也不會刪；有 value、沒撞到模組的可以在 className 引用，要不同的樣子就另取新名稱。'
			. ( $conflicts > 0 ? '其中 ' . $conflicts . ' 個撞到模組類別或保留前綴（conflicts_with_module），會跟模組自己的 CSS 互相覆蓋，請站長到 GreenShift 的全域類別設定確認後移除；'
				. '用了保留前綴、又不是模組宣告的類別，寫進新內容的 className 會被拒收（module_reserved_prefix），舊內容沒改的只警告。' : '' );
	}

	/**
	 * classes-list 的一列舊式全域類別（0.3.0-beta.7；唯讀）。
	 *
	 * @param array<string, mixed> $row         YSGsEnvironment::legacy_classes() 的一列。
	 * @param bool                 $include_css 附 CSS。
	 * @return array<string, mixed>
	 */
	private static function legacy_item( array $row, bool $include_css ): array {
		$entry = (array) $row['entry'];
		$item  = [
			'value'                 => $row['value'],
			'source'                => 'global_legacy',
			'names'                 => array_values( (array) $row['names'] ),
			'has_value'             => null !== $row['value'],
			'label'                 => is_string( $entry['label'] ?? null ) ? mb_substr( $entry['label'], 0, 120 ) : '',
			'tag'                   => is_string( $entry['tag'] ?? null ) ? $entry['tag'] : '',
			'css_length'            => strlen( (string) $row['css'] ),
			'selectors'             => array_values( array_map( static fn( $s ) => is_array( $s ) ? (string) ( $s['value'] ?? '' ) : '', (array) ( $entry['selectors'] ?? [] ) ) ),
			'readonly'              => true,
			'conflicts_with_module' => [] !== $row['conflicts'],
			'conflicts'             => array_values( (array) $row['conflicts'] ),
		];
		if ( [] !== $row['conflicts'] ) {
			$item['warning'] = '這個舊式全域類別撞到模組：' . self::conflict_parts( (array) $row['conflicts'] ) . '。GreenShift 會把它的 CSS 輸出在前台，跟模組自己的 CSS 互相覆蓋；工具不會改或刪它，請站長到 GreenShift 的全域類別設定確認後移除。';
		}
		if ( null !== $row['value'] && ! preg_match( '/^[a-z0-9_-]+$/', (string) $row['value'] ) ) {
			$item['suspicious'] = true;
		}
		if ( $include_css ) {
			$item['css'] = (string) $row['css'];
		}
		return $item;
	}

	/**
	 * 撞名的說明（舊式與 upsert 管的全域類別共用）：「X 是模組 Y 宣告的類別；Z 用了模組 Y 的保留前綴 p-」，最多 5 個。
	 *
	 * @param array<int, array<string, string>> $conflicts YSGsEnvironment::name_conflicts()。
	 */
	private static function conflict_parts( array $conflicts ): string {
		$parts = [];
		foreach ( $conflicts as $c ) {
			$who     = YSGsEnvironment::module_label( $c );
			$parts[] = 'module_class' === $c['reason']
				? $c['class'] . ' 是模組 ' . $who . ' 宣告的類別'
				: $c['class'] . ' 用了模組 ' . $who . ' 的保留前綴 ' . (string) ( $c['prefix'] ?? '' );
		}
		return implode( '；', array_slice( $parts, 0, 5 ) );
	}

	/**
	 * site-info 的 global_conflict_note（0.3.0-beta.8）：沒有撞名回空字串。
	 *
	 * @param int $count 撞名的 upsert 管的全域類別數。
	 */
	private static function global_conflict_note( int $count ): string {
		if ( 0 === $count ) {
			return '';
		}
		return '有 ' . $count . ' 個 class-upsert 管的全域類別（source=global）撞到模組類別或保留前綴（classes-list 的 conflicts_with_module）：'
			. 'GreenShift 會把它們的 CSS 輸出在前台，跟模組自己的 CSS 互相覆蓋。名稱本身撞到的 class-upsert 不能改，請站長到 GreenShift 的全域類別設定確認後移除；'
			. '只有 CSS 裡的規則撞到的，可以用 class-upsert 把那些規則拿掉。新樣式不要引用它們。';
	}

	/**
	 * site-info 列撞名的舊式全域類別用的簡表（0.3.0-beta.7）。
	 *
	 * @param array<string, mixed> $row YSGsEnvironment::legacy_classes() 的一列。
	 * @return array<string, mixed>
	 */
	private static function legacy_brief( array $row ): array {
		return [
			'value'     => $row['value'],
			'names'     => array_values( (array) $row['names'] ),
			'conflicts' => array_values( (array) $row['conflicts'] ),
		];
	}

	/**
	 * classes-list 的一列模組類別（0.3.0-beta.4；不附 CSS 值）。
	 *
	 * @param string               $name 類別名。
	 * @param array<string, mixed> $decl YSGsEnvironment::module_classes() 的宣告。
	 * @return array<string, mixed>
	 */
	private static function module_item( string $name, array $decl ): array {
		$item = [
			'value'       => $name,
			'source'      => 'module',
			'module'      => (string) $decl['module'],
			'module_name' => (string) $decl['module_name'],
			'readonly'    => true,
			'description' => (string) $decl['description'],
		];
		foreach ( [ 'group', 'parent', 'example' ] as $key ) {
			if ( '' !== (string) ( $decl[ $key ] ?? '' ) ) {
				$item[ $key ] = (string) $decl[ $key ];
			}
		}
		$item['modifiers'] = array_values( array_map( 'strval', (array) ( $decl['modifiers'] ?? [] ) ) );
		if ( ! empty( $decl['css_missing'] ) ) {
			$item['css_missing'] = true;
		}
		return $item;
	}

	/**
	 * greenshift-class-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function class_get( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$value = (string) ( $input['value'] ?? '' );
		$map   = YSGsEnvironment::global_map();
		if ( ! isset( $map[ $value ] ) ) {
			return new \WP_Error( 'ys_mcp_class_not_found', '找不到全域類別 ' . mb_substr( $value, 0, 60 ) . '。先用 greenshift-classes-list 查。' );
		}
		$entry = $map[ $value ];
		$out   = [
			'entry' => [
				'value'           => $entry['value'],
				'tag'             => $entry['tag'] ?? '',
				'css'             => $entry['css'] ?? '',
				'selectors'       => $entry['selectors'] ?? [],
				'styleAttributes' => $entry['attributes']['styleAttributes'] ?? null,
				'originalID'      => $entry['originalID'] ?? '',
			],
			'hash'  => YSGsEnvironment::entry_hash( $entry ),
		];
		if ( ! array_key_exists( 'with_usage', $input ) || ! empty( $input['with_usage'] ) ) {
			$usage                = self::usage( $value, max( 1, min( 200, (int) ( $input['usage_limit'] ?? 50 ) ) ) );
			$out['usage']         = $usage['items'];
			$out['usage_total']   = $usage['total'];
			$out['external_refs'] = self::external_refs( $value );
		}
		return $out;
	}

	/**
	 * greenshift-palette-get。
	 *
	 * @param mixed $input 輸入（不使用）。
	 * @return array<string, mixed>
	 */
	public static function palette_get( $input = null ): array {
		unset( $input );
		$palette  = YSGsEnvironment::palette();
		$settings = YSGsEnvironment::settings();
		$all_css  = '';
		foreach ( YSGsEnvironment::global_classes( $settings ) as $entry ) {
			$all_css .= "\n" . (string) ( $entry['css'] ?? '' );
		}
		$colors = [];
		foreach ( $palette as $index => $hex ) {
			$used = 0;
			foreach ( YSGsEnvironment::global_classes( $settings ) as $entry ) {
				if ( preg_match( '/(?:palette-color-|paletteColor)' . $index . '(?!\d)/', (string) ( $entry['css'] ?? '' ) ) ) {
					++$used;
				}
			}
			$colors[] = [
				'index'           => $index,
				'hex'             => strtoupper( $hex ),
				'var'             => 'var(--wp--preset--color--palette-color-' . $index . ', var(--theme-palette-color-' . $index . ', ' . strtoupper( $hex ) . '))',
				'used_by_classes' => $used,
			];
		}
		$gs_colours = [];
		if ( isset( $settings['colours'] ) && is_array( $settings['colours'] ) ) {
			foreach ( $settings['colours'] as $key => $colour ) {
				if ( is_scalar( $colour ) ) {
					$gs_colours[ (string) $key ] = mb_substr( (string) $colour, 0, 60 );
				}
			}
		}
		return [
			'palette_source'     => [] === $palette ? 'none' : 'blocksy',
			'note'               => [] === $palette ? '這站不是 Blocksy 主題或沒有調色盤設定；顏色檢查只會提醒、不會給建議值。' : '這是主題設定值（theme_mod colorPalette）；剛改色時前台可能有快取。',
			'colors'             => $colors,
			'greenshift_colours' => $gs_colours,
		];
	}

	/**
	 * greenshift-page-read。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function page_read( $input = null ) {
		$post = YSGsEnvironment::resolve_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$input    = (array) $input;
		$format   = in_array( $input['format'] ?? 'tree', [ 'tree', 'raw', 'both' ], true ) ? (string) ( $input['format'] ?? 'tree' ) : 'tree';
		$max_text = max( 20, min( 2000, (int) ( $input['max_text'] ?? 120 ) ) );
		$sub_path = isset( $input['block_path'] ) ? trim( (string) $input['block_path'] ) : '';
		$content  = (string) $post->post_content;
		$css      = (string) get_post_meta( $post->ID, YSGsEnvironment::POST_CSS_META, true );

		$tree = YSGsBlockText::tokenize( $content );
		$out  = [
			'post'         => [
				'id'           => $post->ID,
				'type'         => $post->post_type,
				'status'       => $post->post_status,
				'title'        => $post->post_title,
				'modified_gmt' => $post->post_modified_gmt,
				'template'     => (string) get_page_template_slug( $post ),
				'link'         => (string) get_permalink( $post ),
			],
			'content_hash' => md5( $content ),
			'css_hash'     => md5( $css ),
			'locked_by'    => YSGsEnvironment::locked_by( $post->ID ),
			'warnings'     => [],
		];
		if ( is_wp_error( $tree ) ) {
			$out['warnings'][] = '區塊結構解析失敗（' . $tree->get_error_message() . '），只回原文。';
			$out['raw']        = strlen( $content ) > self::RAW_LIMIT ? mb_strcut( $content, 0, self::RAW_LIMIT ) : $content;
			return $out;
		}

		$globals = YSGsEnvironment::global_map();
		$locals  = YSGsEnvironment::local_definitions( $tree );
		$modules = YSGsEnvironment::module_class_names();
		$nodes   = $tree;
		if ( '' !== $sub_path ) {
			$node = YSGsBlockText::find( $tree, '', $sub_path );
			if ( null === $node ) {
				return new \WP_Error( 'ys_mcp_block_not_found', '找不到路徑 ' . mb_substr( $sub_path, 0, 40 ) . ' 的區塊。' );
			}
			$nodes = [ $node ];
		}

		if ( 'raw' !== $format ) {
			$rows = [];
			foreach ( YSGsBlockText::flatten( $nodes ) as $node ) {
				$rows[] = self::tree_row( $content, $node, $globals, $locals, $max_text, $modules );
			}
			$out['tree'] = $rows;
		}
		if ( 'tree' !== $format ) {
			$raw = '' !== $sub_path ? substr( $content, (int) $nodes[0]['start'], (int) $nodes[0]['end'] - (int) $nodes[0]['start'] ) : $content;
			if ( strlen( $raw ) > self::RAW_LIMIT ) {
				$out['warnings'][] = '原文超過 200 KB，沒有回傳；請用 block_path 分段讀。';
			} else {
				$out['raw'] = $raw;
			}
		}
		$out['local_css']     = $css;
		$out['local_classes'] = array_keys( $locals );

		foreach ( YSGsBlockText::flatten( $tree ) as $node ) {
			foreach ( [ 'styleAttributes', 'inlineCssStyles' ] as $key ) {
				if ( isset( $node['attrs'][ $key ] ) && 0 === strpos( (string) $node['name'], 'greenshift-blocks/' ) ) {
					$out['warnings'][] = '區塊 ' . $node['path'] . ' 用了逐區塊樣式（' . $key . '）；改寫這個區塊時要改成類別。';
					break;
				}
			}
			foreach ( YSGsEnvironment::class_tokens( $node['attrs'] ) as $token ) {
				if ( isset( $globals[ $token ] ) && empty( $globals[ $token ]['attributes']['styleAttributes'] ) ) {
					$out['warnings'][] = '全域類別 ' . $token . ' 沒有 styleAttributes（編輯器裡是 Classic、不能改）。';
				}
			}
		}
		$out['warnings'] = array_values( array_unique( $out['warnings'] ) );
		return $out;
	}

	/**
	 * greenshift-markup-validate。
	 *
	 * 0.4.0-beta.4：markup 另外跑寫入工具的類別規則（YSModuleBlockRules::markup_findings()）：保留前綴開頭、又不是模組宣告的
	 * style_classes 的類別是錯誤（code＝rule＝module_reserved_prefix，GreenShift 區塊的 dynamicGClasses 也看、GreenShift 全域類別
	 * 有同名的也一樣）；非 GreenShift 區塊用了模組前台 CSS 的類別是警告（module_front_class）。這裡沒有舊內容，全部當新的
	 * （寫入時舊內容原本就有、沒改的只警告）。有任何錯誤時不給 normalized_markup。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function markup_validate( $input = null ) {
		$input   = is_array( $input ) ? $input : [];
		$globals = YSGsEnvironment::global_map();
		$locals  = [];
		$errors  = [];
		$warns   = [];

		if ( isset( $input['post_id'] ) ) {
			$post = YSGsEnvironment::resolve_post( $input );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$tree = YSGsBlockText::tokenize( (string) $post->post_content );
			if ( is_array( $tree ) ) {
				$locals = YSGsEnvironment::local_definitions( $tree );
			}
		}

		$css_ctx = [
			'global_names'      => array_keys( $globals ),
			'module_names'      => YSGsEnvironment::module_class_names(),
			'reserved_prefixes' => YSGsEnvironment::reserved_prefix_map(),
			'front_classes'     => [] === (array) ( $input['local_css'] ?? [] ) ? [] : YSGsEnvironment::module_front_classes(),
			'palette'           => YSGsEnvironment::palette(),
		];
		foreach ( (array) ( $input['local_css'] ?? [] ) as $i => $item ) {
			$name = is_array( $item ) ? (string) ( $item['name'] ?? '' ) : '';
			$res  = YSGsWriteTools::check_local_class( $item, $css_ctx, 'local_css[' . $i . ']' );
			$errors = array_merge( $errors, $res['errors'] );
			$warns  = array_merge( $warns, $res['warnings'] );
			if ( '' !== $name && [] === $res['errors'] ) {
				$locals[ $name ] = YSGsEnvironment::local_entry( $name, (string) ( $item['css'] ?? '' ), (string) ( $item['extra_css'] ?? '' ), '', 'div' );
			}
		}
		if ( isset( $input['global_css'] ) && is_array( $input['global_css'] ) ) {
			$value  = (string) ( $input['global_css']['value'] ?? '' );
			$owner  = YSGsWriteTools::module_owner( $value );
			if ( '' !== $owner ) {
				$errors[] = [
					'code'    => 'class_is_module',
					'path'    => 'global_css',
					'message' => $value . ' 是模組「' . $owner . '」宣告的樣式類別（樣式在模組自己的 CSS），greenshift-class-upsert 會拒收同名的全域類別；請另取' . YSGsClassNames::hint() . '的新名稱。',
				];
			} else {
				// 0.3.0-beta.6：保留前綴開頭的，class-upsert 一樣會拒收（同一段說明）。
				$hit   = YSGsWriteTools::reserved_owner( $value );
				$front = null === $hit ? YSGsWriteTools::front_css_owner( $value ) : null;
				if ( null !== $hit ) {
					$errors[] = [
						'code'    => 'class_is_module_prefix',
						'path'    => 'global_css',
						'message' => YSGsWriteTools::reserved_upsert_message( $value, $hit ),
					];
				} elseif ( null !== $front ) {
					// 0.4.0-beta.1：模組前台 .css 裡的類別，class-upsert 一樣會拒收（同一段說明）。
					$errors[] = [
						'code'    => 'class_in_module_css',
						'path'    => 'global_css',
						'message' => YSGsWriteTools::front_css_upsert_message( $value, $front ),
					];
				} elseif ( '' !== $value && '' !== YSGsWriteTools::name_problem( $value ) ) {
					// 1.7.2：名稱不合時 class-upsert 會拒收，先說。
					$errors[] = [
						'code'    => 'class_name',
						'path'    => 'global_css',
						'message' => YSGsWriteTools::name_problem( $value ),
					];
				} elseif ( YSGsWriteTools::is_site_class( $value, YSGsEnvironment::settings() ) ) {
					$errors[] = [
						'code'    => 'class_readonly',
						'path'    => 'global_css',
						'message' => YSGsWriteTools::readonly_message( $value ),
					];
				}
			}
			$res    = YSGsCssValidator::validate( (string) ( $input['global_css']['css'] ?? '' ), $value, 'global', $css_ctx + [ 'path' => 'global_css' ] );
			$errors = array_merge( $errors, $res['errors'] );
			$warns  = array_merge( $warns, $res['warnings'] );
		}

		$normalized = '';
		if ( isset( $input['markup'] ) && '' !== (string) $input['markup'] ) {
			$res    = YSGsMarkupValidator::validate( (string) $input['markup'], YSGsWriteTools::markup_ctx( array_keys( $globals ), array_keys( $locals ) ) );
			$errors = array_merge( $errors, $res['errors'] );
			$warns  = array_merge( $warns, $res['warnings'] );
			// 0.4.0-beta.4：寫入工具的類別規則（YSModuleBlockRules，任何區塊含 greenshift-blocks/*）：保留前綴開頭、又不是模組宣告的
			// style_classes 的類別是錯誤（寫入時會拒收 ys_mcp_block_attrs_invalid，rule=module_reserved_prefix；這裡沒有舊內容可比，全部當新的）；
			// 非 GreenShift 區塊用了模組前台 CSS 的類別是警告。原本的 unknown_class 警告照舊。
			$rule   = YSModuleBlockRules::markup_findings( (string) $input['markup'] );
			$errors = array_merge( $errors, $rule['errors'] );
			$warns  = array_merge( $warns, $rule['warnings'] );
			if ( [] === $res['errors'] && [] === $rule['errors'] ) {
				$norm       = YSGsWriteTools::normalize_markup( (string) $input['markup'], $globals, $locals );
				$normalized = $norm['content'];
				$warns      = array_merge( $warns, $norm['warnings'] );
			}
		}
		return [
			'ok'                => [] === $errors,
			'errors'            => $errors,
			'warnings'          => $warns,
			'normalized_markup' => $normalized,
		];
	}

	/**
	 * greenshift-local-css-audit。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function local_css_audit( $input = null ) {
		$post = YSGsEnvironment::resolve_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$tree = YSGsBlockText::tokenize( (string) $post->post_content );
		if ( is_wp_error( $tree ) ) {
			return $tree;
		}
		$css     = (string) get_post_meta( $post->ID, YSGsEnvironment::POST_CSS_META, true );
		$globals = YSGsEnvironment::global_map();
		$modules = YSGsEnvironment::module_class_names();
		$in_meta = YSGsCssParser::classes_in_css( $css );

		$defs      = [];
		$tokens    = [];
		$conflicts = [];
		foreach ( YSGsBlockText::flatten( $tree ) as $node ) {
			foreach ( YSGsEnvironment::class_tokens( $node['attrs'] ) as $token ) {
				$tokens[ $token ] = true;
			}
			foreach ( (array) ( $node['attrs']['dynamicGClasses'] ?? [] ) as $entry ) {
				if ( ! is_array( $entry ) || 'local' !== ( $entry['type'] ?? '' ) || ! isset( $entry['value'] ) ) {
					continue;
				}
				$value = (string) $entry['value'];
				$ecss  = (string) ( $entry['css'] ?? '' );
				if ( isset( $defs[ $value ] ) && $defs[ $value ]['css'] !== $ecss ) {
					$conflicts[ $value ][] = $node['path'];
				}
				if ( ! isset( $defs[ $value ] ) ) {
					$defs[ $value ] = [
						'css'  => $ecss,
						'path' => $node['path'],
					];
				}
			}
		}

		$missing_in_blocks = [];
		foreach ( array_keys( $in_meta ) as $class ) {
			if ( 0 === strpos( $class, 'gsbp-' ) || isset( $globals[ $class ] ) || isset( $defs[ $class ] ) ) {
				continue;
			}
			$missing_in_blocks[] = $class;
		}
		$missing_in_meta = [];
		foreach ( $defs as $class => $def ) {
			if ( '' !== trim( $def['css'] ) && ! isset( $in_meta[ $class ] ) ) {
				$missing_in_meta[] = $class;
			}
		}
		$classic   = [];
		$undefined = [];
		foreach ( array_keys( $tokens ) as $token ) {
			if ( isset( $globals[ $token ] ) ) {
				if ( empty( $globals[ $token ]['attributes']['styleAttributes'] ) ) {
					$classic[] = $token;
				}
				continue;
			}
			if ( ! isset( $defs[ $token ] ) && ! isset( $in_meta[ $token ] ) && ! isset( $modules[ $token ] ) && ! YSGsMarkupValidator::free_class( $token ) ) {
				$undefined[] = $token;
			}
		}
		$conflict_rows = [];
		foreach ( $conflicts as $class => $paths ) {
			$conflict_rows[] = [
				'class' => $class,
				'first' => $defs[ $class ]['path'],
				'other' => array_values( array_unique( $paths ) ),
			];
		}
		return [
			'post_id'           => $post->ID,
			'missing_in_blocks' => $missing_in_blocks,
			'missing_in_meta'   => $missing_in_meta,
			'conflicts'         => $conflict_rows,
			'classic_globals'   => $classic,
			'undefined_tokens'  => $undefined,
			'note'              => 'missing_in_blocks：meta 有規則、但沒有區塊帶這個 local 類別定義，使用者在編輯器存檔後會消失；可用 greenshift-local-css-set 補上。',
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 區塊樹的一列。
	 *
	 * @param string                              $content  原文。
	 * @param array<string, mixed>                $node     節點。
	 * @param array<string, array<string, mixed>> $globals  全域類別。
	 * @param array<string, array<string, mixed>> $locals   local 類別。
	 * @param int                                 $max_text 文字長度上限。
	 * @param array<string, string>               $modules  模組宣告的樣式類別名 => 代稱（0.3.0-beta.4，kind=module）。
	 * @return array<string, mixed>
	 */
	private static function tree_row( string $content, array $node, array $globals, array $locals, int $max_text, array $modules = [] ): array {
		$attrs   = (array) $node['attrs'];
		$classes = [];
		foreach ( YSGsEnvironment::class_tokens( $attrs ) as $token ) {
			if ( isset( $globals[ $token ] ) ) {
				$kind = 'global';
			} elseif ( isset( $locals[ $token ] ) ) {
				$kind = 'local';
			} elseif ( isset( $modules[ $token ] ) ) {
				$kind = 'module';
			} elseif ( 0 === strpos( $token, 'gsbp-' ) ) {
				$kind = 'hash';
			} elseif ( YSGsMarkupValidator::free_class( $token ) ) {
				$kind = 'utility';
			} else {
				$kind = 'unknown';
			}
			$classes[] = [
				'name' => $token,
				'kind' => $kind,
			];
		}
		$text = isset( $attrs['textContent'] ) && is_string( $attrs['textContent'] ) ? $attrs['textContent'] : YSGsBlockText::own_html( $content, $node );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );
		$text = (string) preg_replace( '/[\x{E000}-\x{F8FF}]/u', '', $text );
		$row  = [
			'path'     => $node['path'],
			'block'    => $node['name'],
			'children' => count( $node['children'] ),
		];
		foreach ( [ 'id', 'tag', 'type' ] as $key ) {
			if ( isset( $attrs[ $key ] ) && is_scalar( $attrs[ $key ] ) ) {
				$row[ $key ] = (string) $attrs[ $key ];
			}
		}
		if ( isset( $attrs['metadata']['name'] ) && is_string( $attrs['metadata']['name'] ) ) {
			$row['name'] = $attrs['metadata']['name'];
		}
		if ( [] !== $classes ) {
			$row['classes'] = $classes;
		}
		if ( '' !== $text ) {
			$row['text'] = mb_strlen( $text ) > $max_text ? mb_substr( $text, 0, $max_text ) . '…' : $text;
		}
		if ( 0 !== strpos( (string) $node['name'], 'greenshift-blocks/' ) && [] !== $attrs ) {
			$row['attrs'] = array_keys( $attrs );
		}
		return $row;
	}

	/**
	 * 使用這個全域類別的文章（$wpdb 直查＋逐筆以區塊 className 確認）。
	 *
	 * @param string $class 類別名。
	 * @param int    $limit 列出上限。
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public static function usage( string $class, int $limit ): array {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( $class ) . '%';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, post_status, post_title, post_content FROM {$wpdb->posts} WHERE post_content LIKE %s AND post_type NOT IN ('revision','customize_changeset') AND post_status NOT IN ('trash','auto-draft','inherit') ORDER BY ID LIMIT 2000", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$items = [];
		$total = 0;
		foreach ( (array) $rows as $row ) {
			// 交易類型與不公開的類型（可能是表單個資）不列（0.2.0-beta.3）。
			if ( \YangSheep\MCP\Tools\Core\YSPostTools::is_restricted_type( (string) $row->post_type ) ) {
				continue;
			}
			$tree = YSGsBlockText::tokenize( (string) $row->post_content );
			if ( ! is_array( $tree ) ) {
				continue;
			}
			$count = 0;
			foreach ( YSGsBlockText::flatten( $tree ) as $node ) {
				if ( in_array( $class, YSGsEnvironment::class_tokens( $node['attrs'] ), true ) ) {
					++$count;
				}
			}
			if ( $count > 0 ) {
				++$total;
				if ( count( $items ) < $limit ) {
					$items[] = [
						'id'     => (int) $row->ID,
						'type'   => (string) $row->post_type,
						'title'  => (string) $row->post_title,
						'status' => (string) $row->post_status,
						'count'  => $count,
					];
				}
			}
		}
		return [
			'items' => $items,
			'total' => $total,
		];
	}

	/**
	 * 站台級 CSS 有沒有引用這個類別名（改名或刪除前要知道）。
	 *
	 * @param string $class 類別名。
	 * @return string[]
	 */
	public static function external_refs( string $class ): array {
		$refs    = [];
		$pattern = '/\.' . preg_quote( $class, '/' ) . '(?![A-Za-z0-9_-])/';
		if ( function_exists( 'wp_get_custom_css' ) && preg_match( $pattern, (string) wp_get_custom_css() ) ) {
			$refs[] = __( '外觀 › 自訂 › 附加的 CSS', 'ys-mcp' );
		}
		$settings = YSGsEnvironment::settings();
		if ( isset( $settings['custom_css'] ) && is_string( $settings['custom_css'] ) && preg_match( $pattern, $settings['custom_css'] ) ) {
			$refs[] = __( 'GreenShift 全域設定的自訂 CSS', 'ys-mcp' );
		}
		return $refs;
	}
}
