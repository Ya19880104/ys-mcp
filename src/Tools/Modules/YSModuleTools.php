<?php
/**
 * 自建模組：探索工具（module-list、module-profile、module-block-get、module-block-example、module-files），全部唯讀
 *
 * 使用處用 $wpdb 直查（多語外掛的 pre_get_posts 會依語言排除文章）；預設只看已發佈，其他狀態要綁定帳號對該篇有 edit_post。
 * option、資料表、後台頁要綁定帳號有 manage_options 才列。輸出前去掉 Unicode 私用區字元。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

use YangSheep\MCP\Tools\GreenShift\YSGsJson;
use YangSheep\MCP\Tools\Skills\YSSkillExamples;
use YangSheep\MCP\Tools\YSComponents\YSComponentRegistry;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSModuleTools {

	/** 側寫的段落。 */
	public const SECTIONS = [ 'blocks', 'patterns', 'shortcodes', 'post_types', 'taxonomies', 'rest_routes', 'abilities', 'options', 'tables', 'admin_pages', 'docs', 'extra' ];

	/** 視為「版型切換」的字串屬性名。 */
	private const KIND_LIKE = [ 'kind', 'variant', 'layout', 'type', 'style', 'mode', 'theme', 'tone', 'size', 'align' ];

	/** 範例標記上限。 */
	private const MARKUP_MAX = 6144;

	/* ───────────── 權限 ───────────── */

	/**
	 * edit_posts。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_read( $input = null ) {
		unset( $input );
		return YSPermission::cap( 'edit_posts', '查看這個站的自建模組' );
	}

	/**
	 * manage_options（模組檔案、設定、資料表）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_manage( $input = null ) {
		unset( $input );
		return YSPermission::cap( 'manage_options', '查看自建模組的檔案、設定或資料表' );
	}

	/* ───────────── module-list ───────────── */

	/**
	 * module-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function list_modules( $input = null ): array {
		$input = is_array( $input ) ? $input : [];
		if ( ! empty( $input['refresh'] ) ) {
			YSModuleRegistry::refresh();
		}
		$state   = YSModuleRegistry::cache_state();
		$manage  = current_user_can( 'manage_options' );
		$modules = [];
		foreach ( YSModuleRegistry::profiles() as $slug => $profile ) {
			$counts = [
				'blocks'      => count( $profile['blocks'] ),
				'patterns'    => count( $profile['patterns'] ),
				'shortcodes'  => count( $profile['shortcodes'] ),
				'post_types'  => count( $profile['post_types'] ),
				'taxonomies'  => count( $profile['taxonomies'] ),
				'rest_routes' => count( $profile['rest_routes'] ),
				'abilities'   => count( $profile['abilities'] ),
			];
			if ( $manage ) {
				$counts['options']     = count( YSModuleRegistry::options_of( (string) $slug ) );
				$counts['tables']      = count( YSModuleRegistry::tables_of( (string) $slug ) );
				$counts['admin_pages'] = count( YSModuleRegistry::admin_pages_of( (string) $slug )['pages'] );
			}
			$extra     = YSModuleRegistry::extra( (string) $slug );
			$modules[] = array_filter(
				[
					'slug'       => (string) $slug,
					'name'       => $profile['name'],
					'kind'       => $profile['kind'],
					'version'    => $profile['version'],
					'reasons'    => self::reason_labels( (array) $profile['reasons'] ),
					'namespaces' => $profile['namespaces'],
					'counts'     => $counts,
					'has_docs'   => [] !== $profile['docs'],
					'summary'    => $extra['summary'] ?? null,
					// 0.3.0-beta.1：用 ys_mcp_register 註冊的模組（option、資料表、ability 只看宣告）。
					'registered' => YSModuleRegistrations::is_active( (string) $slug ) ? true : null,
					// 1.7.0：註冊沒有生效的原因（資料表不開放）。
					'registration_lost' => $manage ? ( YSModuleMemory::lost( (string) $slug ) ?: null ) : null,
				],
				static fn( $v ) => null !== $v
			);
		}
		$excluded = [];
		foreach ( YSModuleDetector::candidates() as $slug => $info ) {
			if ( is_array( $info ) && '' !== (string) ( $info['excluded'] ?? '' ) && [] !== (array) ( $info['reasons'] ?? [] ) ) {
				$excluded[] = [
					'slug'   => (string) $slug,
					'name'   => '' !== YSModuleDetector::display_name( $info ) ? YSModuleDetector::display_name( $info ) : (string) $slug,
					'reason' => YSModuleDetector::EXCLUDED_LABELS[ (string) $info['excluded'] ] ?? (string) $info['excluded'],
				];
			}
		}
		return [
			'modules'  => $modules,
			'excluded' => $excluded,
			'cache'    => $state,
			'note'     => [] === $modules
				? '這個站沒有偵測到自建模組（ys- 開頭、作者 YANGSHEEP、自家網域的外掛，或子主題）。管理員可以在 YS MCP 設定的「自建模組」補白名單。'
				: '組頁：module-profile（看區塊）→ module-block-example（站上真實寫法，含外層容器）→ 照範例組區塊 → 用 block-insert／post-create 存草稿。改設定：module-options-get → module-option-patch（永遠要核准）。資料：module-table-query 只讀；要改資料用模組自己的 Abilities 或 REST 路由（module-profile 的 abilities、rest_routes）。'
					. ( $manage ? '' : '（綁定帳號沒有 manage_options：設定、資料表、後台頁不列。）' ),
		];
	}

	/* ───────────── module-profile ───────────── */

	/**
	 * module-profile。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function profile( $input = null ) {
		$input   = is_array( $input ) ? $input : [];
		$slug    = strtolower( (string) ( $input['module'] ?? '' ) );
		$profile = YSModuleRegistry::profile( $slug );
		if ( null === $profile ) {
			return self::not_found( $slug );
		}
		$sections = array_values( array_intersect( self::SECTIONS, array_map( 'strval', (array) ( $input['sections'] ?? self::SECTIONS ) ) ) );
		$sections = [] === $sections ? self::SECTIONS : $sections;
		$manage   = current_user_can( 'manage_options' );
		$out      = [
			'slug'        => $profile['slug'],
			'name'        => $profile['name'],
			'kind'        => $profile['kind'],
			'version'     => $profile['version'],
			'text_domain' => $profile['text_domain'],
			'reasons'     => self::reason_labels( (array) $profile['reasons'] ),
			'prefixes'    => $profile['prefixes'],
			'namespaces'  => $profile['namespaces'],
		];
		$notes    = [];
		// 0.3.0-beta.1：註冊點的宣告摘要（管理員才列被拒收的項目與原因）。
		$registration = YSModuleRegistrations::is_active( $slug ) ? YSModuleRegistrations::module( $slug ) : null;
		if ( null !== $registration ) {
			// 0.3.0-beta.6：類別前綴（有宣告時才列：採用的，或有拒收的）。拒收的前綴與原因（可能寫到別的外掛的檔名）跟 rejected 一樣只給管理員。
			$cp_adopted  = array_values( array_map( 'strval', array_keys( (array) ( $registration['class_prefixes'] ?? [] ) ) ) );
			$cp_rejected = [];
			foreach ( (array) $registration['rejected'] as $row ) {
				if ( is_array( $row ) && 'class_prefixes' === ( $row['section'] ?? '' ) ) {
					$cp_rejected[] = [
						'prefix' => (string) ( $row['item'] ?? '' ),
						'reason' => (string) ( $row['reason'] ?? '' ),
					];
				}
			}
			$class_prefixes = null;
			if ( [] !== $cp_adopted || [] !== $cp_rejected ) {
				$class_prefixes = [ 'adopted' => $cp_adopted ] + ( $manage ? [ 'rejected' => $cp_rejected ] : [] );
			}
			$out['registration'] = array_filter(
				[
					'contract'       => (int) $registration['contract'],
					'source'         => (string) $registration['source'],
					'description'    => '' !== (string) $registration['description'] ? (string) $registration['description'] : null,
					'prefixes'       => array_map( static fn( $p ) => $p . '_', (array) $registration['prefixes'] ),
					'post_types'     => (array) $registration['post_types'],
					'content_models' => array_keys( (array) $registration['content_models'] ),
					'abilities'      => (object) (array) $registration['abilities'],
					// 0.3.0-beta.4：模組宣告的樣式類別名（說明、parent、modifiers 用 greenshift-classes-list 的 source=module 看）。
					'style_classes'  => array_values( array_map( 'strval', array_keys( (array) ( $registration['style_classes'] ?? [] ) ) ) ),
					'class_prefixes' => $class_prefixes,
					'options'        => $manage ? array_keys( (array) $registration['options'] ) : null,
					'tables'         => $manage ? array_keys( (array) $registration['tables'] ) : null,
					'rejected'       => $manage ? array_values( (array) $registration['rejected'] ) : null,
				],
				static fn( $v ) => null !== $v
			);
			$notes[] = '這個模組用 ys_mcp_register 註冊：option、資料表、ability 只看它宣告而且通過核對的；宣告不等於授權，代理一樣要逐項授權。';
		}
		$lost = $manage ? YSModuleMemory::lost( $slug ) : '';
		if ( '' !== $lost ) { // 1.7.0
			$out['registration_lost'] = $lost;
			$notes[]                  = '這個模組的註冊沒有生效（' . $lost . '）：模組工具先不能讀寫它的設定、查它的資料表，請網站管理員到「MCP 系統設定 → 模組註冊」處理。';
		}
		foreach ( $sections as $section ) {
			switch ( $section ) {
				case 'blocks':
					$counts = YSModuleRegistry::block_usage_counts( $slug );
					$blocks = [];
					foreach ( $profile['blocks'] as $name => $block ) {
						$blocks[ $name ] = $block + [ 'site_uses' => (int) ( $counts[ $name ] ?? 0 ) ];
					}
					$out['blocks'] = (object) $blocks;
					break;
				case 'options':
				case 'tables':
				case 'admin_pages':
					if ( ! $manage ) {
						$notes[] = '綁定帳號沒有 manage_options，不列 ' . $section . '。';
						break;
					}
					if ( 'options' === $section ) {
						$out['options'] = (object) YSModuleRegistry::options_of( $slug );
					} elseif ( 'tables' === $section ) {
						$out['tables'] = YSModuleRegistry::tables_of( $slug );
					} else {
						$out['admin_pages'] = YSModuleRegistry::admin_pages_of( $slug );
					}
					break;
				case 'extra':
					$out['extra'] = (object) YSModuleRegistry::extra( $slug );
					break;
				default:
					$out[ $section ] = is_array( $profile[ $section ] ) && [] !== $profile[ $section ] && ! isset( $profile[ $section ][0] ) ? (object) $profile[ $section ] : $profile[ $section ];
			}
		}
		$out['notes'] = array_merge(
			$notes,
			[
				'區塊：用 module-block-example 看站上真實寫法（含外層容器與子區塊），照著組；模組區塊沒宣告、站上也沒用過的屬性會被拒收。',
				'資料：沒有資料表寫入工具。要改資料請用 abilities 列出的模組工具（授權頁歸在這個模組名下），或 rest_routes 裡已授權的路由（rest-request）。',
			]
		);
		return $out;
	}

	/* ───────────── module-block-get ───────────── */

	/**
	 * module-block-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function block_get( $input = null ) {
		$name = is_array( $input ) ? (string) ( $input['name'] ?? '' ) : '';
		$slug = YSModuleRegistry::module_of_block( $name );
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
		if ( '' === $slug || ! $type instanceof \WP_Block_Type ) {
			return new \WP_Error( 'ys_mcp_module_block_not_found', '這個站的自建模組沒有區塊 ' . mb_substr( $name, 0, 80 ) . '；先用 module-profile 查。' );
		}
		$info    = (array) YSModuleRegistry::info( $slug );
		$profile = (array) YSModuleRegistry::profile( $slug );
		$rel     = (string) ( $profile['blocks'][ $name ]['block_json'] ?? '' );
		$json    = null;
		if ( '' !== $rel && '' !== (string) ( $info['dir'] ?? '' ) ) {
			$path = YSComponentRegistry::safe_doc_path( (string) $info['dir'], $rel );
			if ( ! is_wp_error( $path ) ) {
				$json = self::decode_json_keep_objects( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 讀本機模組檔。
			}
		}
		$def   = null !== $json ? $json : [
			'name'        => $name,
			'title'       => $type->title,
			'description' => $type->description,
			'category'    => $type->category,
			'attributes'  => $type->attributes,
			'supports'    => $type->supports,
			'example'     => $type->example,
			'parent'      => $type->parent,
			'ancestor'    => $type->ancestor,
		];
		$extra = YSModuleRegistry::extra( $slug );
		$docs  = (string) ( $extra['block_docs'][ $name ] ?? '' );
		$from  = '' !== $docs ? 'filter' : 'readme';
		if ( '' === $docs && '' !== (string) ( $info['dir'] ?? '' ) ) {
			$docs = YSComponentRegistry::readme_excerpt( $info, $name );
		}
		if ( '' === $docs ) {
			$from = 'none';
		}
		$kind_like = [];
		$kinds     = self::kind_like_attributes( (array) $type->attributes );
		if ( [] !== $kinds ) {
			$usage = YSModuleRegistry::scan_usage( $name, 'publish' );
			foreach ( $kinds as $attr ) {
				$kind_like[ $attr ] = self::value_counts( $usage['blocks'], $attr );
			}
		}
		return [
			'name'            => $name,
			'module'          => $slug,
			'source'          => null !== $json ? 'block.json' : 'registry',
			'dynamic'         => $type->is_dynamic(),
			'definition'      => self::strip( $def ),
			'markup_skeleton' => self::skeleton( $type ),
			'used_attributes' => YSModuleRegistry::used_attr_keys( $name ),
			'docs'            => YSComponentRegistry::strip_pua( $docs ),
			'docs_source'     => $from,
			'kind_like'       => (object) $kind_like,
			'note'            => ( $type->is_dynamic() ? '動態區塊：HTML 由模組產生，寫自閉合區塊註解加屬性即可。' : '靜態區塊：存檔內容含內部 HTML，請照 module-block-example 的真實寫法。' )
				. '沒宣告、站上也沒用過的屬性會被拒收。',
		];
	}

	/* ───────────── module-block-example ───────────── */

	/**
	 * module-block-example：站上既有頁面的真實用法。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function block_example( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$name  = (string) ( $input['name'] ?? '' );
		$type  = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
		if ( '' === YSModuleRegistry::module_of_block( $name ) || ! $type instanceof \WP_Block_Type ) {
			// 不是自建模組的區塊（例如產品型外掛）：有 SKILLS 的 .json 範例就只回那些（0.3.0-beta.1）。
			$skill_only = YSSkillExamples::non_module( $name, $input );
			if ( null !== $skill_only ) {
				return $skill_only;
			}
			return new \WP_Error( 'ys_mcp_module_block_not_found', '這個站的自建模組沒有區塊 ' . mb_substr( $name, 0, 80 ) . '；先用 module-profile 查。' );
		}
		$status = in_array( (string) ( $input['post_status'] ?? 'publish' ), [ 'publish', 'any' ], true ) ? (string) ( $input['post_status'] ?? 'publish' ) : 'publish';
		$limit  = max( 1, min( 5, (int) ( $input['limit'] ?? 3 ) ) );
		$depth  = max( 0, min( 4, (int) ( $input['wrap_depth'] ?? 2 ) ) );
		// 版型（0.2.0-beta.3）：kind_attribute 沒給就用區塊的版型類屬性（kind、variant、layout…）；給了 kind 只看這個版型的實例。
		$kind_attr = isset( $input['kind_attribute'] ) && is_string( $input['kind_attribute'] ) ? trim( $input['kind_attribute'] ) : '';
		if ( '' !== $kind_attr && ! isset( ( (array) $type->attributes )[ $kind_attr ] ) ) {
			return new \WP_Error( 'ys_mcp_module_kind_attribute', 'kind_attribute「' . mb_substr( $kind_attr, 0, 64 ) . '」不是這個區塊宣告的屬性（用 module-block-get 看 definition.attributes）。' );
		}
		if ( '' === $kind_attr ) {
			$kind_attr = self::default_kind_attribute( (array) $type->attributes );
		}
		$kind = isset( $input['kind'] ) && is_scalar( $input['kind'] ) ? trim( (string) $input['kind'] ) : '';
		if ( '' !== $kind && '' === $kind_attr ) {
			return new \WP_Error( 'ys_mcp_module_kind_attribute', '這個區塊沒有版型類屬性（kind、variant、layout…），請用 kind_attribute 指定要比對的屬性。' );
		}
		$usage      = YSModuleRegistry::scan_usage( $name, $status );
		$site_kinds = '' !== $kind_attr ? self::kind_counts( $usage['blocks'], $kind_attr, $type ) : [];
		$front      = (int) get_option( 'page_on_front' );
		$hits       = $usage['blocks'];
		if ( '' !== $kind ) {
			$hits = array_values( array_filter( $hits, static fn( array $hit ): bool => self::kind_of( (array) $hit['block'], $kind_attr, $type ) === $kind ) );
		}
		// 首頁優先，其次頁面（scan_usage 已把頁面排前面），同一篇只取第一個用例，再補其他用例。
		usort(
			$hits,
			static function ( $a, $b ) use ( $front ) {
				$fa = $front > 0 && $a['post_id'] === $front ? 0 : 1;
				$fb = $front > 0 && $b['post_id'] === $front ? 0 : 1;
				return $fa <=> $fb ?: ( 'page' === $b['post_type'] ) <=> ( 'page' === $a['post_type'] ) ?: $a['post_id'] <=> $b['post_id'];
			}
		);
		$picked = [];
		$seen   = [];
		foreach ( [ true, false ] as $distinct ) {
			foreach ( $hits as $i => $hit ) {
				if ( count( $picked ) >= $limit ) {
					break 2;
				}
				if ( isset( $picked[ $i ] ) || ( $distinct && isset( $seen[ $hit['post_id'] ] ) ) ) {
					continue;
				}
				$picked[ $i ]              = $hit;
				$seen[ $hit['post_id'] ] = true;
			}
		}
		$examples = [];
		foreach ( $picked as $hit ) {
			$markup  = YSComponentRegistry::strip_pua( serialize_block( $hit['block'] ) );
			$wrapped = YSComponentRegistry::strip_pua( self::wrap( $hit['block'], $hit['ancestors'], $depth ) );
			$parent  = [] !== $hit['ancestors'] ? (string) ( end( $hit['ancestors'] )['blockName'] ?? '' ) : '';
			$examples[] = array_filter(
				[
					'post_id'          => $hit['post_id'],
					'title'            => YSComponentRegistry::strip_pua( $hit['title'] ),
					'post_type'        => $hit['post_type'],
					'status'           => $hit['status'],
					'is_front_page'    => $front > 0 && $hit['post_id'] === $front,
					'parent'           => '' !== $parent ? $parent : '（最外層）',
					'ancestors'        => array_values( array_filter( array_map( static fn( $b ) => (string) ( $b['blockName'] ?? '' ), $hit['ancestors'] ) ) ),
					'inner_structure'  => self::outline( (array) ( $hit['block']['innerBlocks'] ?? [] ), 0 ),
					'markup'           => mb_strcut( $markup, 0, self::MARKUP_MAX ),
					'markup_truncated' => strlen( $markup ) > self::MARKUP_MAX ? true : null,
					'wrapped_markup'   => $depth > 0 && [] !== $hit['ancestors'] ? mb_strcut( $wrapped, 0, self::MARKUP_MAX + 2048 ) : null,
				],
				static fn( $v ) => null !== $v && [] !== $v
			);
		}
		$attr_usage = [];
		foreach ( $usage['blocks'] as $hit ) {
			foreach ( array_keys( (array) $hit['block']['attrs'] ) as $key ) {
				$attr_usage[ (string) $key ] = ( $attr_usage[ (string) $key ] ?? 0 ) + 1;
			}
		}
		arsort( $attr_usage );
		// 站上沒有這個區塊（＋版型）的實例，或模組 profile 有站上沒用過的版型：從 ys_mcp_module_profile 的 extra.examples 找（0.2.0-beta.3）。
		$profile = self::profile_examples( YSModuleRegistry::module_of_block( $name ), $name, $kind_attr, $kind, $type, [] === $examples ? null : array_keys( $site_kinds ), $limit );
		// SKILLS 的 .json 範例（0.3.0-beta.1，source=skill）排在 profile 範例前面，規則相同。
		$skill     = YSSkillExamples::for_block( $name, $kind_attr, $kind, $type, [] === $examples ? null : array_map( 'strval', array_keys( $site_kinds ) ), $limit );
		$templates = [];
		$fallback  = null;
		$skeleton  = null;
		if ( [] === $examples ) {
			$templates = self::module_templates( YSModuleRegistry::module_of_block( $name ), $name, $limit, $depth );
			if ( is_array( $type->example ) ) {
				$fallback = self::example_markup( $type );
			}
			if ( [] === $templates && null === $fallback && [] === $profile && [] === $skill ) {
				$skeleton = self::skeleton( $type );
			}
		}
		$parents = [];
		foreach ( $usage['blocks'] as $hit ) {
			$p             = [] !== $hit['ancestors'] ? (string) ( end( $hit['ancestors'] )['blockName'] ?? '' ) : '（最外層）';
			$parents[ $p ] = ( $parents[ $p ] ?? 0 ) + 1;
		}
		arsort( $parents );
		return array_filter(
			[
				'name'             => $name,
				'post_status'      => $status,
				'kind_attribute'   => '' !== $kind_attr ? $kind_attr : null,
				'kind'             => '' !== $kind ? $kind : null,
				'site_kinds'       => '' !== $kind_attr ? (object) $site_kinds : null,
				'total_uses'       => count( $usage['blocks'] ),
				'matched_uses'     => '' !== $kind ? count( $hits ) : null,
				'total_posts'      => $usage['posts'],
				'truncated'        => $usage['truncated'],
				'attribute_usage'  => (object) $attr_usage,
				'placed_in'        => (object) $parents,
				'examples'         => $examples,
				'skill_examples'   => [] !== $skill ? $skill : null,
				'profile_examples' => [] !== $profile ? $profile : null,
				'module_templates' => [] !== $templates ? $templates : null,
				'block_json_example' => $fallback,
				'markup_skeleton'  => $skeleton,
				'note'             => ( [] === $examples
					? ( '' !== $kind ? '站上沒有「' . $kind_attr . '=' . $kind . '」這個版型的實例。' : '站上還沒有用過這個區塊。' )
						. ( [] !== $skill ? 'skill_examples（source=skill）是站方或外掛在 ys-mcp-skills/ 放的 .json 範例，最優先；' : '' )
						. ( [] !== $profile ? 'profile_examples（source=profile）是模組在 ys_mcp_module_profile 的 extra.examples 提供的範例，以它為準；' : '' )
						. 'module_templates 是模組自己的範本檔（區塊範本陣列 [名稱, 屬性, 子區塊]）裡的用法，最接近作者的本意；其次是 block.json 的 example；都沒有時只有 markup_skeleton（陣列屬性的欄位要看 module-files 的文件）。'
					: '照 wrapped_markup 的外層容器與 markup 的結構組，換掉文字與圖片；attribute_usage 是站上各屬性出現的次數。'
						. ( [] !== $skill ? 'skill_examples（source=skill）是站上沒用過的版型，取自 ys-mcp-skills/ 的 .json 範例。' : '' )
						. ( [] !== $profile ? 'profile_examples（source=profile）是站上沒用過的版型，取自模組 ys_mcp_module_profile 的 extra.examples。' : '' ) )
					. '要看完整範例，請查 module-profile 的 extra.examples。',
			],
			static fn( $v ) => null !== $v
		);
	}

	/* ───────────── module-files ───────────── */

	/**
	 * module-files：模組裡的文件清單或單一文件。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function files( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$slug  = strtolower( (string) ( $input['module'] ?? '' ) );
		$info  = YSModuleRegistry::info( $slug );
		if ( null === $info ) {
			return self::not_found( $slug );
		}
		$path = (string) ( $input['path'] ?? '' );
		if ( '' === $path ) {
			$tree = YSComponentRegistry::doc_tree( $info );
			return [
				'module'      => $slug,
				'files'       => $tree['files'],
				'other_files' => $tree['other_files'],
				'note'        => '只能讀 .md、.txt、.json（不含像金鑰的檔名），單檔 200 KB 以內。不要修改模組檔案。',
			];
		}
		if ( '' === (string) $info['dir'] ) {
			return new \WP_Error( 'ys_mcp_module_bad_path', '這是單檔模組，沒有說明文件可讀。' );
		}
		$abs = YSComponentRegistry::safe_doc_path( (string) $info['dir'], $path );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		return [
			'module'  => $slug,
			'path'    => YSComponentRegistry::relative( $abs, $info ),
			'content' => YSComponentRegistry::read_doc( $abs ), // 內容裡的秘密遮蔽
		];
	}

	/* ───────────── 共用 ───────────── */

	/**
	 * 找不到模組。
	 *
	 * @param string $slug 代稱。
	 */
	public static function not_found( string $slug ): \WP_Error {
		return new \WP_Error( 'ys_mcp_module_not_found', '這個站沒有偵測到自建模組「' . mb_substr( $slug, 0, 60 ) . '」（用 module-list 查代稱）。' );
	}

	/**
	 * 偵測原因加說明。
	 *
	 * @param string[] $reasons 原因代碼。
	 * @return array<int, array{code: string, label: string}>
	 */
	public static function reason_labels( array $reasons ): array {
		$out = [];
		foreach ( $reasons as $reason ) {
			$out[] = [
				'code'  => (string) $reason,
				'label' => YSModuleDetector::REASON_LABELS[ (string) $reason ] ?? (string) $reason,
			];
		}
		return $out;
	}

	/**
	 * 區塊包進最近的幾層祖先容器（每層只留這一條子區塊，保留容器自己的開頭與結尾 HTML）。
	 *
	 * @param array<string, mixed>             $block     區塊。
	 * @param array<int, array<string, mixed>> $ancestors 祖先（最外層在前）。
	 * @param int                              $depth     包幾層。
	 */
	private static function wrap( array $block, array $ancestors, int $depth ): string {
		$node = $block;
		foreach ( array_reverse( array_slice( $ancestors, -$depth ) ) as $parent ) {
			$content = array_values( (array) ( $parent['innerContent'] ?? [] ) );
			$first   = '';
			$last    = '';
			$nulls   = array_keys( array_filter( $content, static fn( $c ) => null === $c ) );
			if ( [] === $nulls ) {
				break;
			}
			foreach ( $content as $i => $chunk ) {
				if ( is_string( $chunk ) && $i < $nulls[0] ) {
					$first .= $chunk;
				} elseif ( is_string( $chunk ) && $i > end( $nulls ) ) {
					$last .= $chunk;
				}
			}
			$parent['innerBlocks']  = [ $node ];
			$parent['innerContent'] = [ $first, null, $last ];
			$parent['innerHTML']    = $first . $last;
			$node                   = $parent;
		}
		return serialize_block( $node );
	}

	/**
	 * 模組自己的範本檔裡的用法：模組資料夾的 .json（不含 block.json）裡，WordPress 區塊範本陣列 [名稱, 屬性, 子區塊]
	 * （InnerBlocks template、區塊變化、版型預設常用這個格式）出現這個區塊的地方。
	 *
	 * @param string $slug  模組代稱。
	 * @param string $name  區塊名。
	 * @param int    $limit 最多幾個。
	 * @param int    $depth 包幾層外層容器。
	 * @return array<int, array<string, mixed>>
	 */
	private static function module_templates( string $slug, string $name, int $limit, int $depth ): array {
		$info = YSModuleRegistry::info( $slug );
		if ( null === $info || '' === (string) $info['dir'] ) {
			return [];
		}
		$out = [];
		foreach ( YSComponentRegistry::doc_tree( $info )['files'] as $file ) {
			$rel = (string) $file['path'];
			if ( '.json' !== substr( $rel, -5 ) || 'block.json' === basename( $rel ) ) {
				continue;
			}
			$abs = YSComponentRegistry::safe_doc_path( (string) $info['dir'], $rel );
			if ( is_wp_error( $abs ) ) {
				continue;
			}
			$json = self::decode_json_keep_objects( (string) file_get_contents( $abs ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 讀本機模組檔。
			if ( null === $json ) {
				continue;
			}
			$found = [];
			self::walk_templates( $json, $name, [], '', $found, 0 );
			foreach ( $found as $hit ) {
				$tuple   = $hit['tuple'];
				$markup  = self::tuple_markup( $tuple );
				$wrapped = $tuple;
				foreach ( array_reverse( array_slice( $hit['ancestors'], -$depth ) ) as $parent ) {
					$wrapped = [ $parent[0], $parent[1] ?? [], [ $wrapped ] ];
				}
				$out[] = array_filter(
					[
						'file'           => $rel,
						'context'        => YSComponentRegistry::strip_pua( mb_substr( $hit['context'], 0, 120 ) ),
						'parent'         => [] !== $hit['ancestors'] ? (string) end( $hit['ancestors'] )[0] : '（最外層）',
						'markup'         => YSComponentRegistry::strip_pua( mb_strcut( $markup, 0, self::MARKUP_MAX ) ),
						'wrapped_markup' => $depth > 0 && [] !== $hit['ancestors'] ? YSComponentRegistry::strip_pua( mb_strcut( self::tuple_markup( $wrapped ), 0, self::MARKUP_MAX + 2048 ) ) : null,
					],
					static fn( $v ) => null !== $v && '' !== $v
				);
				if ( count( $out ) >= $limit ) {
					return $out;
				}
			}
		}
		return $out;
	}

	/**
	 * 模組範本 .json 裡這個區塊的屬性（0.3.0-beta.7，YSModuleBlockRules 拿陣列屬性的子欄位定義）。找法同 module_templates()。
	 *
	 * @param string $slug  模組代稱。
	 * @param string $name  區塊名。
	 * @param int    $limit 最多幾個。
	 * @return array<int, array<string, mixed>>
	 */
	public static function template_attrs( string $slug, string $name, int $limit ): array {
		$info = '' !== $slug ? YSModuleRegistry::info( $slug ) : null;
		if ( null === $info || '' === (string) $info['dir'] ) {
			return [];
		}
		$out = [];
		foreach ( YSComponentRegistry::doc_tree( $info )['files'] as $file ) {
			$rel = (string) $file['path'];
			if ( '.json' !== substr( $rel, -5 ) || 'block.json' === basename( $rel ) ) {
				continue;
			}
			$abs = YSComponentRegistry::safe_doc_path( (string) $info['dir'], $rel );
			if ( is_wp_error( $abs ) ) {
				continue;
			}
			$raw = (string) file_get_contents( $abs ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 讀本機模組檔。
			if ( false === strpos( $raw, $name ) && false === strpos( $raw, str_replace( '/', '\\/', $name ) ) ) {
				continue; // 沒提到這個區塊的檔不解析（JSON 裡的 / 可能寫成 \/）。
			}
			$json  = json_decode( $raw, true );
			$found = [];
			// 0.3.0-beta.8：找到幾個就收幾個（最多 $limit；原本跟 module_templates() 一樣找到 20 個就停，元件庫後面的版型拿不到定義）。
			self::walk_templates( is_array( $json ) ? $json : null, $name, [], '', $found, 0, $limit - count( $out ) );
			foreach ( $found as $hit ) {
				$out[] = is_array( $hit['tuple'][1] ?? null ) ? $hit['tuple'][1] : [];
				if ( count( $out ) >= $limit ) {
					return $out;
				}
			}
		}
		return $out;
	}

	/**
	 * 在 JSON 結構裡找區塊範本陣列（[名稱, 屬性?, 子區塊?]）。
	 *
	 * @param mixed                            $node      節點。
	 * @param string                           $name      區塊名。
	 * @param array<int, array<int, mixed>>    $ancestors 外層範本陣列。
	 * @param string                           $context   最近的 title／name（標示是哪個範本）。
	 * @param array<int, array<string, mixed>> $found     結果。
	 * @param int                              $level     深度。
	 * @param int                              $max       最多找幾個（預設 20，module_templates() 用；template_attrs() 傳自己的上限）。
	 */
	private static function walk_templates( $node, string $name, array $ancestors, string $context, array &$found, int $level, int $max = 20 ): void {
		if ( ! is_array( $node ) || $level > 40 || count( $found ) >= $max ) {
			return;
		}
		$is_tuple = isset( $node[0] ) && is_string( $node[0] ) && preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#', $node[0] ) && ( ! isset( $node[1] ) || is_array( $node[1] ) || $node[1] instanceof \stdClass ) && ( ! isset( $node[2] ) || is_array( $node[2] ) ) && count( $node ) <= 3;
		if ( $is_tuple ) {
			if ( $node[0] === $name ) {
				$found[] = [
					'tuple'     => $node,
					'ancestors' => $ancestors,
					'context'   => $context,
				];
			}
			$chain   = $ancestors;
			$chain[] = $node;
			foreach ( (array) ( $node[2] ?? [] ) as $child ) {
				self::walk_templates( $child, $name, $chain, $context, $found, $level + 1, $max );
			}
			return;
		}
		if ( isset( $node['title'] ) && is_string( $node['title'] ) ) {
			$context = $node['title'];
		} elseif ( isset( $node['name'] ) && is_string( $node['name'] ) ) {
			$context = $node['name'];
		}
		foreach ( $node as $child ) {
			self::walk_templates( $child, $name, $ancestors, $context, $found, $level + 1, $max );
		}
	}

	/**
	 * 讀模組的 JSON 檔：一般地方用陣列（方便取值），但原本是物件的空物件 {}（與鍵剛好是 0、1、2… 的物件）還原成物件，
	 * 回給 AI 的範例、block.json 才不會把 {} 寫成 []（做法同 GreenShift 的 YSGsJson）。解不開或不是物件／陣列回 null。
	 *
	 * @param string $raw JSON 原文。
	 * @return array<mixed>|null
	 */
	public static function decode_json_keep_objects( string $raw ): ?array {
		$assoc = json_decode( $raw, true );
		if ( ! is_array( $assoc ) ) {
			return null;
		}
		$template = json_decode( $raw, false );
		$restored = YSGsJson::restore( $assoc, $template, 0 );
		if ( is_array( $restored ) ) {
			return $restored;
		}
		// 最外層本身是空物件 {} 或鍵是 0、1、2… 的物件：外層轉回陣列（呼叫端只拿來找東西），裡面已還原的物件不動。
		return is_object( $restored ) ? get_object_vars( $restored ) : null;
	}

	/**
	 * 範本陣列 → 區塊標記（屬性照原樣、子區塊遞迴；沒有子區塊的寫自閉合註解）。
	 * 屬性裡的空物件已由 decode_json_keep_objects 還原成物件，序列化時保持 {}。
	 *
	 * @param array<int, mixed> $tuple [名稱, 屬性, 子區塊]。
	 */
	public static function tuple_markup( array $tuple ): string {
		$name  = (string) $tuple[0];
		$attrs = is_array( $tuple[1] ?? null ) ? $tuple[1] : [];
		$json  = [] === $attrs ? '' : ' ' . serialize_block_attributes( $attrs );
		$inner = '';
		foreach ( (array) ( $tuple[2] ?? [] ) as $child ) {
			if ( is_array( $child ) && isset( $child[0] ) && is_string( $child[0] ) ) {
				$inner .= self::tuple_markup( $child ) . "\n";
			}
		}
		if ( '' === $inner ) {
			return '<!-- wp:' . $name . $json . ' /-->';
		}
		return '<!-- wp:' . $name . $json . ' -->' . "\n" . $inner . '<!-- /wp:' . $name . ' -->';
	}

	/**
	 * 子區塊結構（縮排文字，連續同名合併成 ×N；深度 ≤ 4，最多 60 行）。
	 *
	 * @param array<int, array<string, mixed>> $blocks 子區塊。
	 * @param int                              $level  層級。
	 * @return string[]
	 */
	private static function outline( array $blocks, int $level ): array {
		$out   = [];
		$count = count( $blocks );
		for ( $i = 0; $i < $count; $i++ ) {
			$name = (string) ( $blocks[ $i ]['blockName'] ?? '' );
			if ( '' === $name ) {
				continue;
			}
			$same = 1;
			while ( $i + $same < $count && ( $blocks[ $i + $same ]['blockName'] ?? '' ) === $name ) {
				++$same;
			}
			$out[] = str_repeat( '  ', $level ) . $name . ( $same > 1 ? ' ×' . $same : '' );
			if ( $level < 3 && ! empty( $blocks[ $i ]['innerBlocks'] ) ) {
				foreach ( self::outline( (array) $blocks[ $i ]['innerBlocks'], $level + 1 ) as $line ) {
					$out[] = $line;
				}
			}
			$i += $same - 1;
			if ( count( $out ) >= 60 ) {
				break;
			}
		}
		return array_slice( $out, 0, 60 );
	}

	/**
	 * block.json example 轉成區塊標記（含 innerBlocks）。
	 *
	 * @param \WP_Block_Type $type 區塊。
	 */
	private static function example_markup( \WP_Block_Type $type ): string {
		$build = static function ( string $name, array $attrs, array $inner ) use ( &$build ): string {
			$json  = [] === $attrs ? '' : ' ' . serialize_block_attributes( $attrs );
			$inner_markup = '';
			foreach ( $inner as $child ) {
				if ( is_array( $child ) && isset( $child['name'] ) ) {
					$inner_markup .= $build( (string) $child['name'], (array) ( $child['attributes'] ?? [] ), (array) ( $child['innerBlocks'] ?? [] ) ) . "\n";
				}
			}
			if ( '' === $inner_markup ) {
				return '<!-- wp:' . $name . $json . ' /-->';
			}
			return '<!-- wp:' . $name . $json . ' -->' . "\n" . $inner_markup . '<!-- /wp:' . $name . ' -->';
		};
		$example = (array) $type->example;
		return mb_strcut( YSComponentRegistry::strip_pua( $build( $type->name, (array) ( $example['attributes'] ?? [] ), (array) ( $example['innerBlocks'] ?? [] ) ) ), 0, self::MARKUP_MAX );
	}

	/**
	 * 區塊註解骨架：example 的屬性，沒有就用有預設值的屬性。
	 *
	 * @param \WP_Block_Type $type 區塊。
	 */
	private static function skeleton( \WP_Block_Type $type ): string {
		$attrs = [];
		if ( is_array( $type->example ) && isset( $type->example['attributes'] ) && is_array( $type->example['attributes'] ) ) {
			$attrs = $type->example['attributes'];
		} else {
			foreach ( (array) $type->attributes as $key => $def ) {
				// 空字串、false、null 的預設值等於沒設，不放（也順便略掉別的外掛灌進所有區塊的空屬性）；陣列／物件留著當結構提示。
				if ( is_array( $def ) && array_key_exists( 'default', $def ) && 'lock' !== $key && ! isset( $def['source'] ) && ! in_array( $def['default'], [ '', false, null ], true ) ) {
					$attrs[ $key ] = $def['default'];
				}
			}
		}
		foreach ( $attrs as $key => $value ) {
			$def = $type->attributes[ $key ] ?? null;
			if ( is_array( $def ) && 'object' === ( $def['type'] ?? null ) && is_array( $value ) && ( [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 ) ) ) {
				$attrs[ $key ] = (object) $value;
			}
		}
		$json = [] === $attrs ? '' : ' ' . serialize_block_attributes( $attrs );
		if ( $type->is_dynamic() ) {
			return '<!-- wp:' . $type->name . $json . ' /-->';
		}
		return '<!-- wp:' . $type->name . $json . ' -->' . "\n" . '（內部 HTML，照 module-block-example 的寫法）' . "\n" . '<!-- /wp:' . $type->name . ' -->';
	}

	/**
	 * 版型切換類的字串屬性（有 enum 的字串屬性也算）。
	 *
	 * @param array<string, mixed> $attributes 屬性定義。
	 * @return string[]
	 */
	private static function kind_like_attributes( array $attributes ): array {
		$out = [];
		foreach ( $attributes as $key => $def ) {
			if ( ! is_array( $def ) || 'string' !== ( $def['type'] ?? '' ) ) {
				continue;
			}
			if ( in_array( (string) $key, self::KIND_LIKE, true ) || isset( $def['enum'] ) ) {
				$out[] = (string) $key;
			}
			if ( count( $out ) >= 6 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * 某屬性的值與次數。
	 *
	 * @param array<int, array<string, mixed>> $hits 使用處。
	 * @param string                           $attr 屬性。
	 * @return array<string, int>
	 */
	private static function value_counts( array $hits, string $attr ): array {
		$out = [];
		foreach ( $hits as $hit ) {
			$value       = $hit['block']['attrs'][ $attr ] ?? null;
			$key         = null === $value ? '(預設)' : ( is_scalar( $value ) ? mb_substr( (string) $value, 0, 60 ) : '(複合值)' );
			$out[ $key ] = ( $out[ $key ] ?? 0 ) + 1;
		}
		arsort( $out );
		return array_slice( $out, 0, 30, true );
	}

	/**
	 * 預設的版型屬性：照 KIND_LIKE 的順序找宣告成字串的屬性（align 是 supports 自動加的，不算），
	 * 沒有就用第一個有 enum 的字串屬性；都沒有回空字串。
	 *
	 * @param array<string, mixed> $attributes 屬性定義。
	 */
	public static function default_kind_attribute( array $attributes ): string {
		foreach ( self::KIND_LIKE as $key ) {
			if ( 'align' !== $key && is_array( $attributes[ $key ] ?? null ) && 'string' === ( $attributes[ $key ]['type'] ?? '' ) ) {
				return $key;
			}
		}
		foreach ( $attributes as $key => $def ) {
			if ( is_array( $def ) && 'string' === ( $def['type'] ?? '' ) && isset( $def['enum'] ) && 'align' !== $key ) {
				return (string) $key;
			}
		}
		return '';
	}

	/**
	 * 一個區塊實例的版型值：有寫屬性用屬性，沒寫用 block.json 的預設；複合值回空字串。
	 *
	 * @param array<string, mixed> $block 解析後的區塊（parse_blocks 格式）。
	 * @param string               $attr  版型屬性。
	 * @param \WP_Block_Type       $type  區塊定義。
	 */
	public static function kind_of( array $block, string $attr, \WP_Block_Type $type ): string {
		$value = $block['attrs'][ $attr ] ?? ( ( (array) $type->attributes )[ $attr ]['default'] ?? '' );
		return is_scalar( $value ) ? mb_substr( (string) $value, 0, 60 ) : '';
	}

	/**
	 * 站上各版型的使用次數（沒有值記成「(未設)」）。
	 *
	 * @param array<int, array<string, mixed>> $hits 使用處。
	 * @param string                           $attr 版型屬性。
	 * @param \WP_Block_Type                   $type 區塊定義。
	 * @return array<string, int>
	 */
	private static function kind_counts( array $hits, string $attr, \WP_Block_Type $type ): array {
		$out = [];
		foreach ( $hits as $hit ) {
			$key         = self::kind_of( (array) $hit['block'], $attr, $type );
			$key         = '' === $key ? '(未設)' : $key;
			$out[ $key ] = ( $out[ $key ] ?? 0 ) + 1;
		}
		arsort( $out );
		return array_slice( $out, 0, 30, true );
	}

	/**
	 * 模組 profile（ys_mcp_module_profile 的 extra.examples）裡用到這個區塊的範例，標示 source=profile。
	 * 範例的 markup 用 parse_blocks 解析，找出這個區塊的實例與它的版型值；
	 * $kind 有給時只回有這個版型的範例；$site_kinds 不是 null（站上已有實例）時只回站上沒用過的版型。
	 *
	 * @param string        $slug       模組代稱。
	 * @param string        $name       區塊名。
	 * @param string        $kind_attr  版型屬性（可空）。
	 * @param string        $kind       要找的版型值（可空）。
	 * @param \WP_Block_Type $type      區塊定義。
	 * @param string[]|null $site_kinds 站上已有的版型值；null＝站上沒有符合的實例。
	 * @param int           $limit      最多幾個。
	 * @return array<int, array<string, mixed>>
	 */
	public static function profile_examples( string $slug, string $name, string $kind_attr, string $kind, \WP_Block_Type $type, ?array $site_kinds, int $limit ): array {
		if ( '' === $slug || ( null !== $site_kinds && '' !== $kind ) ) {
			return []; // 站上已有這個版型的實例，用站上的。
		}
		$examples = (array) ( YSModuleRegistry::extra( $slug )['examples'] ?? [] );
		$out      = [];
		foreach ( $examples as $index => $example ) {
			$markup = (string) ( $example['markup'] ?? '' );
			if ( '' === $markup || false === strpos( $markup, 'wp:' . preg_replace( '#^core/#', '', $name ) ) ) {
				continue;
			}
			$kinds = [];
			$found = false;
			$walk  = static function ( array $blocks, int $level ) use ( &$walk, &$kinds, &$found, $name, $kind_attr, $type ): void {
				foreach ( $blocks as $block ) {
					if ( ! is_array( $block ) || $level > 30 ) {
						continue;
					}
					if ( ( $block['blockName'] ?? '' ) === $name ) {
						$found = true;
						if ( '' !== $kind_attr ) {
							$value           = self::kind_of( $block, $kind_attr, $type );
							$kinds[ '' === $value ? '(未設)' : $value ] = true;
						}
					}
					$walk( (array) ( $block['innerBlocks'] ?? [] ), $level + 1 );
				}
			};
			$walk( parse_blocks( $markup ), 0 );
			if ( ! $found ) {
				continue;
			}
			$kinds = array_keys( $kinds );
			if ( '' !== $kind && ! in_array( $kind, $kinds, true ) ) {
				continue;
			}
			if ( '' === $kind && null !== $site_kinds ) {
				// 站上已有實例：只補站上沒用過的版型（沒有版型屬性就不補，站上的實例已經夠用）。
				if ( '' === $kind_attr || [] === array_diff( $kinds, $site_kinds ) ) {
					continue;
				}
			}
			$out[] = array_filter(
				[
					'source'          => 'profile',
					'index'           => (int) $index,
					'title'           => (string) ( $example['title'] ?? '' ),
					'description'     => (string) ( $example['description'] ?? '' ),
					'kinds'           => '' !== $kind_attr ? $kinds : null,
					'missing_on_site' => '' !== $kind_attr && null !== $site_kinds ? array_values( array_diff( $kinds, $site_kinds ) ) : null,
					'markup'          => mb_strcut( $markup, 0, self::MARKUP_MAX + 2048 ),
					'markup_truncated' => strlen( $markup ) > self::MARKUP_MAX + 2048 ? true : null,
				],
				static fn( $v ) => null !== $v && '' !== $v
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * 去掉私用區字元（遞迴）。
	 *
	 * @param mixed $value 值。
	 * @return mixed
	 */
	private static function strip( $value ) {
		if ( is_string( $value ) ) {
			return YSComponentRegistry::strip_pua( $value );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = self::strip( $v );
			}
		}
		return $value;
	}
}
