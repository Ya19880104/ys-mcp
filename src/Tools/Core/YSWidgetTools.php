<?php
/**
 * core：小工具（1.1.0）
 *
 * 跟 Blocksy 主題設定走同一條路：只建 WordPress 核心的自訂器草稿（customize_changeset），不直接寫 widget_* 或 sidebars_widgets
 * （這兩類選項一般設定工具仍然禁寫，YSOptionGuard）。
 * - widgets-list（唯讀）：每個小工具區（含停用區 wp_inactive_widgets）裡的小工具；區塊小工具附區塊內容；附 revision。
 * - widgets-changeset-draft：新增（只限區塊小工具）、改內容（區塊小工具）、移動、刪除（移到停用區，可以拿回來）。
 *   要帶 based_on_revision（widgets-list 的 revision），小工具被改過就拒收。
 *   草稿的設定 ID 照核心自訂器：sidebars_widgets[小工具區]（清單）、widget_block[編號]（區塊小工具的內容）。
 * - 發布、查看、丟棄、還原共用 Blocksy 工具包的 blocksy-changeset-publish／-get／-discard、blocksy-restore（有 Blocksy 的站）；
 *   沒有 Blocksy 的站沒有這幾支工具，草稿請人打開預覽網址（外觀 → 自訂）確認後按發布。
 * 區塊內容的檢查：跟 block-update 同一套（YSBlockTools::check_content：不安全 HTML、屬性型別、模組區塊沒宣告的屬性、
 * 模組保留前綴的 className、GreenShift 規則；沒變的舊區塊只警告），另外小工具比文章內容嚴（小工具全站每一頁都會顯示）：
 * 內容一定要是區塊標記、區塊外不能有文字；新增或改動的區塊不能用沒註冊的區塊、沒宣告的屬性（核心區塊也一樣）、
 * 行內樣式（HTML 的 style 屬性、<style>、區塊的 style 設定）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Security\YSCanonicalJson;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\Blocksy\YSBlocksyTools;
use YangSheep\MCP\Tools\Customizer\YSAppearanceState;
use YangSheep\MCP\Tools\Customizer\YSChangesetStore;
use YangSheep\MCP\Tools\Customizer\YSCustomizerContext;
use YangSheep\MCP\Tools\GreenShift\YSGsBlockText;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSWidgetTools {

	/** 停用區。 */
	public const INACTIVE = 'wp_inactive_widgets';

	/** 一次最多幾個動作。 */
	public const MAX_OPS = 20;

	/** 區塊小工具內容的上限（字元）。 */
	public const MAX_CONTENT = 100000;

	/** widgets-list 每個區塊小工具內容最多回幾個字。 */
	private const LIST_CONTENT_MAX = 20000;

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$cat = 'ys-mcp-core-appearance';
		return [
			'widgets-list'            => [
				'label'        => '列出小工具',
				'description'  => '列出每個小工具區（sidebar，含停用區 wp_inactive_widgets）裡的小工具，依顯示順序。區塊小工具（id 是 block-編號）附完整的區塊內容（content）；'
					. '舊式小工具附標題與設定鍵。回傳 revision：建小工具草稿（widgets-changeset-draft）時當 based_on_revision 帶回來。sidebar 只看一個小工具區；widget_ids 只讀指定的小工具（讀單一）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'sidebar'    => [
							'type'        => 'string',
							'maxLength'   => 100,
							'description' => '只列這個小工具區（例 sidebar-1）。',
						],
						'widget_ids' => [
							'type'        => 'array',
							'items'       => [ 'type' => 'string', 'maxLength' => 100 ],
							'maxItems'    => 50,
							'description' => '只回這些小工具（例 ["block-3"]）。',
						],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ self::class, 'list_widgets' ],
				'permission'   => [ self::class, 'can_manage' ],
			],
			'widgets-changeset-draft' => [
				'label'        => '建立或更新小工具草稿',
				'description'  => '用 WordPress 自訂器草稿改小工具（還沒發布，前台不變）：ops 依序執行 add（在 sidebar 的 position 新增一個區塊小工具，content 是區塊標記）、'
					. 'update（改區塊小工具 widget_id 的 content）、move（把 widget_id 移到 sidebar 的 position）、delete（從小工具區拿掉，移到停用區）。'
					. '先用 widgets-list 讀，based_on_revision 帶它回的 revision（小工具被改過就拒收，請重讀）。區塊內容跑跟 block-update 一樣的檢查，'
					. '而且更嚴：只收區塊標記、不能用沒註冊的區塊、沒宣告的屬性、行內樣式。回傳預覽網址（preview_url 是自訂器、front_preview_url 是前台）與逐鍵差異；'
					. '給人看過後用 blocksy-changeset-publish 發布（依授權設定，預設自動；發布前存快照，可用 blocksy-restore 還原）。更新同一份草稿時帶 changeset_uuid 與 changeset_revision。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'based_on_revision'  => [
							'type'        => 'string',
							'pattern'     => '^[a-f0-9]{64}$',
							'description' => 'widgets-list 回的 revision。',
						],
						'ops'                => [
							'type'     => 'array',
							'minItems' => 1,
							'maxItems' => self::MAX_OPS,
							'items'    => [
								'type'                 => 'object',
								'properties'           => [
									'op'        => [
										'type' => 'string',
										'enum' => [ 'add', 'update', 'move', 'delete' ],
									],
									'sidebar'   => [
										'type'        => 'string',
										'maxLength'   => 100,
										'description' => '小工具區 ID（add、move 用）。',
									],
									'widget_id' => [
										'type'        => 'string',
										'maxLength'   => 100,
										'description' => '小工具 ID（update、move、delete 用，例 block-3）。',
									],
									'content'   => [
										'type'        => 'string',
										'maxLength'   => self::MAX_CONTENT,
										'description' => '區塊標記（add、update 用），例 <!-- wp:paragraph --><p>文字</p><!-- /wp:paragraph -->。',
									],
									'position'  => [
										'type'        => 'integer',
										'minimum'     => 0,
										'maximum'     => 500,
										'description' => '放在第幾個（0＝最前面；不給＝最後面）。',
									],
								],
								'required'             => [ 'op' ],
								'additionalProperties' => false,
							],
						],
						'changeset_uuid'     => [
							'type'        => 'string',
							'maxLength'   => 40,
							'description' => '要更新的草稿（不給＝建新草稿）。',
						],
						'changeset_revision' => [
							'type'        => 'string',
							'pattern'     => '^[a-f0-9]{64}$',
							'description' => '更新草稿時必填：上一次草稿工具或 blocksy-changeset-get 回的 changeset_revision。',
						],
					],
					'required'             => [ 'based_on_revision', 'ops' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'draft' ],
				'permission'   => [ self::class, 'can_manage' ],
				'validate'     => [ self::class, 'validate_draft' ],
			],
		];
	}

	/**
	 * 權限：edit_theme_options（後台「外觀 → 小工具」同一個能力）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_manage( $input = null ) {
		unset( $input );
		return YSPermission::cap( 'edit_theme_options', '管理小工具' );
	}

	/* ───────────── widgets-list ───────────── */

	/**
	 * widgets-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_widgets( $input = null ) {
		global $wp_registered_sidebars;
		$input   = is_array( $input ) ? $input : [];
		$only    = isset( $input['sidebar'] ) && is_string( $input['sidebar'] ) ? $input['sidebar'] : '';
		$ids     = isset( $input['widget_ids'] ) && is_array( $input['widget_ids'] ) ? array_map( 'strval', $input['widget_ids'] ) : [];
		$lists   = self::current_lists();
		$sidebars = [];
		$names    = is_array( $wp_registered_sidebars ) ? $wp_registered_sidebars : [];
		if ( '' !== $only && ! isset( $names[ $only ] ) && self::INACTIVE !== $only ) {
			return new \WP_Error( 'ys_mcp_widgets_invalid', '沒有小工具區「' . mb_substr( $only, 0, 60 ) . '」。可用的：' . implode( '、', array_keys( $names ) ) . '。' );
		}
		$found = [];
		foreach ( array_merge( array_keys( $names ), [ self::INACTIVE ] ) as $sid ) {
			$sid = (string) $sid;
			if ( '' !== $only && $only !== $sid ) {
				continue;
			}
			$widgets = [];
			foreach ( (array) ( $lists[ $sid ] ?? [] ) as $widget_id ) {
				$widget_id = (string) $widget_id;
				if ( [] !== $ids && ! in_array( $widget_id, $ids, true ) ) {
					continue;
				}
				$found[ $widget_id ] = true;
				$widgets[]           = self::describe_widget( $widget_id );
			}
			$sidebars[] = [
				'id'          => $sid,
				'name'        => self::INACTIVE === $sid ? '停用的小工具' : (string) ( $names[ $sid ]['name'] ?? $sid ),
				'description' => self::INACTIVE === $sid ? '從小工具區拿掉的小工具（還留著設定，可以移回去）。' : wp_strip_all_tags( (string) ( $names[ $sid ]['description'] ?? '' ) ),
				'widgets'     => $widgets,
			];
		}
		$out = [
			'sidebars'     => $sidebars,
			'revision'     => YSAppearanceState::widgets_revision(),
			'block_editor' => function_exists( 'wp_use_widgets_block_editor' ) ? (bool) wp_use_widgets_block_editor() : false,
			'note'         => '改小工具：widgets-changeset-draft 建草稿（based_on_revision 帶這裡的 revision）→ 給人看預覽網址 → blocksy-changeset-publish 發布（依授權設定，預設自動；發布前存快照，可用 blocksy-restore 還原）。'
				. 'REST 通道（rest-request）不能寫 /wp/v2/widgets、/wp/v2/sidebars。',
		];
		if ( [] !== $ids ) {
			$out['missing'] = array_values( array_diff( $ids, array_keys( $found ) ) );
		}
		return YSBlocksyTools::cap_output( $out );
	}

	/**
	 * 一個小工具的摘要。
	 *
	 * @param string $widget_id 小工具 ID。
	 * @return array<string, mixed>
	 */
	private static function describe_widget( string $widget_id ): array {
		$parsed = self::parse_id( $widget_id );
		$out    = [ 'id' => $widget_id ];
		if ( null === $parsed ) {
			return $out + [ 'kind' => 'unknown' ];
		}
		[ $base, $number ] = $parsed;
		$instance          = self::instance( $base, $number );
		$out['id_base']    = $base;
		$out['number']     = $number;
		if ( 'block' === $base ) {
			$content        = is_array( $instance ) ? (string) ( $instance['content'] ?? '' ) : '';
			$out['kind']    = 'block';
			$out['content'] = mb_strlen( $content ) > self::LIST_CONTENT_MAX ? mb_substr( $content, 0, self::LIST_CONTENT_MAX ) . '…' : $content;
			if ( mb_strlen( $content ) > self::LIST_CONTENT_MAX ) {
				$out['content_truncated'] = true;
			}
			return $out;
		}
		$out['kind']  = 'legacy';
		$out['title'] = is_array( $instance ) && isset( $instance['title'] ) && is_string( $instance['title'] ) ? $instance['title'] : '';
		$out['keys']  = is_array( $instance ) ? array_slice( array_map( 'strval', array_keys( $instance ) ), 0, 40 ) : [];
		$out['settings'] = is_array( $instance ) ? YSBlocksyTools::trim_value( YSSecretMasker::mask_value( $instance ), 0 ) : null;
		$out['note']  = '舊式小工具：這版只能用 widgets-changeset-draft 移動或刪除，不能改設定。';
		return $out;
	}

	/* ───────────── widgets-changeset-draft ───────────── */

	/**
	 * 核准前驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_draft( $input = null ) {
		$plan = self::plan_draft( $input );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * widgets-changeset-draft。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function draft( $input = null ) {
		$plan = self::plan_draft( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		// 更新是條件式寫入：草稿內容還是讀到的那份（changeset_revision）才寫，檢查之後被改過就拒收。
		$expected = is_array( $input ) && isset( $input['changeset_revision'] ) && is_string( $input['changeset_revision'] ) ? $input['changeset_revision'] : '';
		$saved    = YSChangesetStore::save( $plan['manager'], $plan['existing'], $plan['data'], $plan['meta'], $expected );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$urls  = YSChangesetStore::preview_urls( $saved->post_name );
		$has_publish = function_exists( 'wp_get_ability' ) && wp_get_ability( 'ys-mcp/blocksy-changeset-publish' ) instanceof \WP_Ability;
		return [
			'changeset_uuid'     => $saved->post_name,
			'changeset_revision' => YSChangesetStore::revision( $saved ),
			'status'             => 'draft',
			'preview_url'        => $urls['preview_url'],
			'front_preview_url'  => $urls['front_preview_url'],
			'added'              => $plan['added'],
			'settings'           => self::describe_entries( $plan['data'] ),
			'warnings'           => array_values( array_unique( $plan['warnings'] ) ),
			'next'               => $has_publish
				? '前台還沒變。把 preview_url（自訂器，要登入）或 front_preview_url（前台，不用登入；看得到小工具內容，整體外觀以自訂器為準）給人看；確認後用 blocksy-changeset-publish 發布（依授權設定，預設自動；發布前存快照，可用 blocksy-restore 還原）；不要了用 blocksy-changeset-discard。'
				: '前台還沒變。這個站沒有發布工具（要有 Blocksy 主題）：請人打開 preview_url（外觀 → 自訂）確認後按「發布」。',
		];
	}

	/**
	 * 算草稿：檢查 revision、逐個動作套在「現在的小工具＋既有草稿」上、檢查區塊內容、跑自訂器設定的驗證。不寫入。
	 *
	 * @param mixed $input 輸入。
	 * @return array{manager: \WP_Customize_Manager, existing: ?\WP_Post, data: array<string, mixed>, meta: array<string, mixed>, added: string[], warnings: string[]}|\WP_Error
	 */
	private static function plan_draft( $input ) {
		global $wp_registered_sidebars;
		$input    = is_array( $input ) ? $input : [];
		$revision = isset( $input['based_on_revision'] ) && is_string( $input['based_on_revision'] ) ? $input['based_on_revision'] : '';
		if ( ! hash_equals( YSAppearanceState::widgets_revision(), $revision ) ) {
			return new \WP_Error( 'ys_mcp_revision_stale', '小工具在你讀取之後被改過（based_on_revision 對不上），沒有建立草稿。請先用 widgets-list 重讀，照新的內容再改。' );
		}
		$ops = isset( $input['ops'] ) && is_array( $input['ops'] ) ? array_values( $input['ops'] ) : [];
		if ( [] === $ops || count( $ops ) > self::MAX_OPS ) {
			return self::invalid( 'ops 要有 1～' . self::MAX_OPS . ' 個動作。' );
		}
		$manager = YSCustomizerContext::manager();
		if ( is_wp_error( $manager ) ) {
			return $manager;
		}
		if ( ! isset( $manager->widgets ) || ! $manager->widgets instanceof \WP_Customize_Widgets ) {
			return new \WP_Error( 'ys_mcp_widgets_unavailable', '這個站的自訂器沒有載入小工具元件（主題或外掛關掉了），不能用草稿改小工具。' );
		}
		$existing = null;
		$data     = [];
		$meta     = [
			'kind' => YSChangesetStore::KIND_WIDGETS,
			'base' => [],
		];
		$uuid     = isset( $input['changeset_uuid'] ) && is_string( $input['changeset_uuid'] ) ? $input['changeset_uuid'] : '';
		if ( '' !== $uuid ) {
			$found = YSChangesetStore::find( $uuid );
			if ( is_wp_error( $found ) ) {
				return $found;
			}
			if ( YSChangesetStore::KIND_WIDGETS !== ( $found['meta']['kind'] ?? '' ) ) {
				return self::invalid( '草稿 ' . $uuid . ' 是主題設定的草稿，小工具請另建一份（不給 changeset_uuid）。' );
			}
			$ok = YSChangesetStore::check_editable( $found, isset( $input['changeset_revision'] ) && is_string( $input['changeset_revision'] ) ? $input['changeset_revision'] : '' );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			$existing     = $found['post'];
			$data         = $found['data'];
			$meta         = $found['meta'];
			$meta['base'] = is_array( $meta['base'] ?? null ) ? $meta['base'] : [];
			$stale        = self::stale_keys( $data, $meta['base'] );
			if ( [] !== $stale ) {
				return new \WP_Error( 'ys_mcp_revision_stale', '草稿建立之後，站上的小工具已經被改過（' . implode( '、', array_slice( $stale, 0, 6 ) ) . '），這份草稿不能再更新。請用 blocksy-changeset-discard 丟棄、用 widgets-list 重讀後重建。' );
			}
		} elseif ( isset( $input['changeset_revision'] ) ) {
			return self::invalid( '只有更新草稿（給 changeset_uuid）時才帶 changeset_revision。' );
		}

		// 工作中的狀態：現在的小工具，疊上草稿裡的值。
		$current = self::current_lists();
		$lists   = $current;
		$draft_instances = [];
		foreach ( $data as $setting_id => $entry ) {
			$setting_id = (string) $setting_id;
			$value      = is_array( $entry ) ? ( $entry['value'] ?? null ) : null;
			if ( preg_match( '/^sidebars_widgets\[(.+)\]$/', $setting_id, $m ) ) {
				$lists[ $m[1] ] = array_values( array_map( 'strval', (array) $value ) );
			} elseif ( preg_match( '/^widget_([a-z0-9_\-]+)\[(\d+)\]$/', $setting_id, $m ) ) {
				$draft_instances[ $m[1] . '-' . $m[2] ] = self::instance_from_js( $value );
			}
		}
		$sidebars = is_array( $wp_registered_sidebars ) ? array_keys( $wp_registered_sidebars ) : [];
		$next     = self::next_number( 'block', $lists, $data );
		$added    = [];
		$warnings = [];
		foreach ( $ops as $i => $op ) {
			$at   = 'ops[' . $i . ']';
			$kind = is_array( $op ) ? (string) ( $op['op'] ?? '' ) : '';
			$wid  = is_array( $op ) && isset( $op['widget_id'] ) && is_string( $op['widget_id'] ) ? $op['widget_id'] : '';
			$sid  = is_array( $op ) && isset( $op['sidebar'] ) && is_string( $op['sidebar'] ) ? $op['sidebar'] : '';
			$pos  = is_array( $op ) && isset( $op['position'] ) && is_int( $op['position'] ) ? $op['position'] : null;
			if ( in_array( $kind, [ 'add', 'move' ], true ) && ! in_array( $sid, $sidebars, true ) ) {
				return self::invalid( $at . '：沒有小工具區「' . mb_substr( $sid, 0, 60 ) . '」（用 widgets-list 看有哪些；可用的：' . implode( '、', $sidebars ) . '）。' );
			}
			if ( in_array( $kind, [ 'update', 'move', 'delete' ], true ) ) {
				if ( null === self::where( $lists, $wid ) ) {
					return self::invalid( $at . '：找不到小工具「' . mb_substr( $wid, 0, 60 ) . '」（用 widgets-list 看現有的小工具）。' );
				}
			}
			if ( in_array( $kind, [ 'add', 'update' ], true ) ) {
				$content = is_array( $op ) && isset( $op['content'] ) && is_string( $op['content'] ) ? $op['content'] : '';
				// 跟站上現在的內容比（沒變的舊區塊只警告）；草稿裡才有的小工具沒有舊內容，整段都當新的。
				$old_for_check = '';
				if ( 'update' === $kind ) {
					$parsed = self::parse_id( $wid );
					if ( null === $parsed || 'block' !== $parsed[0] ) {
						return self::invalid( $at . '：「' . $wid . '」是舊式小工具，這版只能移動或刪除，不能改設定（只有區塊小工具 block-編號 能改內容）。' );
					}
					$base_instance = self::instance( 'block', $parsed[1] );
					$old_for_check = is_array( $base_instance ) ? (string) ( $base_instance['content'] ?? '' ) : '';
				}
				$check = self::check_widget_content( $content, $old_for_check, $at . '.content' );
				if ( is_wp_error( $check ) ) {
					return $check;
				}
				$warnings = array_merge( $warnings, $check );
				if ( 'add' === $kind ) {
					$wid = 'block-' . $next;
					++$next;
					$added[] = $wid;
					self::insert( $lists, $sid, $wid, $pos );
				}
				$draft_instances[ $wid ] = [ 'content' => $content ];
				continue;
			}
			if ( 'move' === $kind ) {
				self::remove( $lists, $wid );
				self::insert( $lists, $sid, $wid, $pos );
				continue;
			}
			if ( 'delete' === $kind ) {
				self::remove( $lists, $wid );
				self::insert( $lists, self::INACTIVE, $wid, null );
				continue;
			}
			return self::invalid( $at . '：op 只能是 add、update、move、delete。' );
		}

		// 草稿內容：跟現在不一樣的小工具區清單、這次新增或改內容的區塊小工具（加上既有草稿裡的）。
		$entries = [];
		foreach ( $lists as $sid => $list ) {
			$sid  = (string) $sid;
			$list = array_values( array_map( 'strval', (array) $list ) );
			if ( $list !== array_values( array_map( 'strval', (array) ( $current[ $sid ] ?? [] ) ) ) ) {
				$entries[ 'sidebars_widgets[' . $sid . ']' ] = $list;
			}
		}
		foreach ( $draft_instances as $wid => $instance ) {
			$parsed = self::parse_id( (string) $wid );
			if ( null === $parsed || ! is_array( $instance ) ) {
				continue;
			}
			$entries[ 'widget_' . $parsed[0] . '[' . $parsed[1] . ']' ] = $manager->widgets->sanitize_widget_js_instance( $instance, $parsed[0] );
		}
		if ( [] === $entries ) {
			return self::invalid( '這些動作做完跟現在一樣，沒有要存的變更。' );
		}
		// 跑自訂器設定自己的驗證（設定存在、能力、validate）。
		$entries = json_decode( (string) wp_json_encode( $entries ), true );
		$manager->add_dynamic_settings( array_keys( $entries ) );
		$valid = $manager->validate_setting_values(
			$entries,
			[
				'validate_existence'  => true,
				'validate_capability' => true,
			]
		);
		foreach ( $valid as $setting_id => $result ) {
			if ( is_wp_error( $result ) ) {
				return self::invalid( '自訂器不收 ' . $setting_id . '：' . $result->get_error_message() );
			}
		}
		foreach ( $entries as $setting_id => $value ) {
			$setting = $manager->get_setting( $setting_id );
			$clean   = $setting instanceof \WP_Customize_Setting ? $setting->sanitize( $value ) : null;
			if ( null === $clean || is_wp_error( $clean ) ) {
				return self::invalid( '自訂器的清理把 ' . $setting_id . ' 整個擋掉了（格式不對），沒有建立草稿。' );
			}
		}
		// 每個鍵第一次進草稿時記下站上的值（雜湊）；之後更新草稿不改，發布時比對（站上被改過就拒收）。
		$new_data = [];
		foreach ( $entries as $setting_id => $value ) {
			$new_data[ $setting_id ] = YSChangesetStore::entry( $value, 'option' );
			if ( ! isset( $meta['base'][ $setting_id ] ) ) {
				$meta['base'][ $setting_id ] = self::current_hash( $setting_id );
			}
		}
		$meta['base'] = array_intersect_key( $meta['base'], $new_data );
		return [
			'manager'  => $manager,
			'existing' => $existing,
			'data'     => $new_data,
			'meta'     => $meta,
			'added'    => $added,
			'warnings' => $warnings,
		];
	}

	/**
	 * 區塊小工具內容的檢查：block-update 那一套（YSBlockTools::check_content）加上小工具的規則。
	 *
	 * @param string $content 內容。
	 * @param string $old     現在的內容（新增時空字串）。
	 * @param string $field   訊息裡的欄位名。
	 * @return string[]|\WP_Error 警告。
	 */
	public static function check_widget_content( string $content, string $old, string $field ) {
		if ( '' === trim( $content ) ) {
			return self::invalid( $field . ' 是空的（要給區塊標記，例 <!-- wp:paragraph --><p>文字</p><!-- /wp:paragraph -->）。' );
		}
		if ( mb_strlen( $content ) > self::MAX_CONTENT ) {
			return self::invalid( $field . ' 太長（最多 ' . number_format( self::MAX_CONTENT ) . ' 字）。' );
		}
		if ( YSSecretMasker::holds_mask( $content ) ) {
			return self::invalid( $field . ' 裡有遮蔽字串（[ys-mcp-masked…]），不能存。' );
		}
		$check = YSBlockTools::check_content(
			$content,
			[
				'field'  => $field,
				'update' => '' !== $old,
				'old'    => $old,
			]
		);
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$tree = YSGsBlockText::tokenize( $content );
		if ( is_wp_error( $tree ) || [] === $tree ) {
			return new \WP_Error( 'ys_mcp_widget_block_rules', $field . ' 要是區塊標記（<!-- wp:名稱 --> … <!-- /wp:名稱 -->），小工具只收區塊小工具，沒有建立草稿。' );
		}
		$findings = self::strict_findings( $content, $tree, $old );
		if ( [] !== $findings ) {
			return new \WP_Error(
				'ys_mcp_widget_block_rules',
				$field . ' 有區塊不符合小工具的規則，沒有建立草稿（小工具全站每一頁都會顯示，比文章內容嚴；只看新增或改動的區塊）：' . implode( '；', array_slice( $findings, 0, 6 ) ) . ( count( $findings ) > 6 ? '…共 ' . count( $findings ) . ' 項' : '' ) . '。',
				[
					'details' => array_map(
						static fn( string $f ): array => [
							'kind'    => 'widget_rule',
							'field'   => $field,
							'message' => mb_substr( $f, 0, 200 ),
						],
						array_slice( $findings, 0, 20 )
					),
				]
			);
		}
		return (array) ( $check['warnings'] ?? [] );
	}

	/**
	 * 小工具比文章內容多的規則（只看新增或改動的區塊；跟舊內容逐塊比對，沒變的不算）。
	 *
	 * @param string                           $content 內容。
	 * @param array<int, array<string, mixed>> $tree    區塊樹。
	 * @param string                           $old     舊內容。
	 * @return string[]
	 */
	private static function strict_findings( string $content, array $tree, string $old ): array {
		$out     = [];
		$outside = self::outside_text( $content, $tree );
		$old_out = '';
		$pool    = [];
		if ( '' !== trim( $old ) ) {
			$old_tree = YSGsBlockText::tokenize( $old );
			if ( is_array( $old_tree ) ) {
				$old_out = self::outside_text( $old, $old_tree );
				foreach ( YSGsBlockText::flatten( $old_tree ) as $node ) {
					$sig          = self::signature( $old, $node );
					$pool[ $sig ] = ( $pool[ $sig ] ?? 0 ) + 1;
				}
			}
		}
		if ( '' !== trim( $outside ) && trim( $outside ) !== trim( $old_out ) ) {
			$out[] = '區塊註解之外不能有內容（所有 HTML 都要包在區塊裡）';
		}
		$registry = \WP_Block_Type_Registry::get_instance();
		foreach ( YSGsBlockText::flatten( $tree ) as $node ) {
			$sig = self::signature( $content, $node );
			if ( ( $pool[ $sig ] ?? 0 ) > 0 ) {
				--$pool[ $sig ];
				continue;
			}
			$name  = (string) $node['name'];
			$path  = (string) $node['path'];
			$attrs = ! empty( $node['json_ok'] ) ? (array) $node['attrs'] : [];
			$type  = $registry->get_registered( $name );
			if ( ! $type instanceof \WP_Block_Type ) {
				$out[] = $path . ' wp:' . $name . ' 沒有在這個網站註冊（不存在的區塊）';
				continue;
			}
			$declared = is_array( $type->attributes ) ? $type->attributes : [];
			$undeclared = array_values( array_diff( array_map( 'strval', array_keys( $attrs ) ), array_map( 'strval', array_keys( $declared ) ) ) );
			if ( [] !== $undeclared ) {
				$out[] = $path . ' wp:' . $name . ' 沒有宣告屬性 ' . implode( '、', array_slice( $undeclared, 0, 5 ) );
			}
			if ( array_key_exists( 'style', $attrs ) ) {
				$out[] = $path . ' wp:' . $name . ' 用了區塊的 style 設定（行內樣式；顏色請用調色盤 textColor、backgroundColor）';
			}
			$own = YSGsBlockText::own_html( $content, $node );
			if ( preg_match( '/<[a-z][^>]*\sstyle\s*=/i', $own ) ) {
				$out[] = $path . ' wp:' . $name . ' 的 HTML 有 style 屬性（行內樣式）';
			}
			if ( false !== stripos( $own, '<style' ) ) {
				$out[] = $path . ' wp:' . $name . ' 有 <style> 標籤';
			}
		}
		return $out;
	}

	/**
	 * 區塊的簽章（名稱、屬性、自己的 HTML），判斷「沒變的舊區塊」。
	 *
	 * @param string               $content 原文。
	 * @param array<string, mixed> $node    節點。
	 */
	private static function signature( string $content, array $node ): string {
		$attrs = ! empty( $node['json_ok'] ) ? YSCanonicalJson::encode( (array) $node['attrs'] ) : 'raw:' . (string) ( $node['attrs_raw'] ?? '' );
		return md5( (string) $node['name'] . "\0" . $attrs . "\0" . YSGsBlockText::own_html( $content, $node ) );
	}

	/**
	 * 最外層區塊之外的文字。
	 *
	 * @param string                           $content 內容。
	 * @param array<int, array<string, mixed>> $tree    區塊樹。
	 */
	private static function outside_text( string $content, array $tree ): string {
		$out    = '';
		$cursor = 0;
		foreach ( $tree as $node ) {
			$out   .= substr( $content, $cursor, (int) $node['start'] - $cursor );
			$cursor = (int) $node['end'];
		}
		return $out . substr( $content, $cursor );
	}

	/* ───────────── 發布（blocksy-changeset-publish 共用） ───────────── */

	/**
	 * 發布前再檢查一次小工具草稿：每個鍵從建立草稿到現在沒被改過、小工具區還在、區塊內容照樣通過。
	 *
	 * @param array<string, mixed> $data 草稿內容。
	 * @param array<string, mixed> $meta 本外掛的標記。
	 * @return true|\WP_Error
	 */
	public static function recheck( array $data, array $meta ) {
		global $wp_registered_sidebars;
		$stale = self::stale_keys( $data, is_array( $meta['base'] ?? null ) ? $meta['base'] : [] );
		if ( [] !== $stale ) {
			return new \WP_Error( 'ys_mcp_revision_stale', '草稿建立之後，站上的小工具已經被改過（' . implode( '、', array_slice( $stale, 0, 6 ) ) . '），沒有發布。請用 widgets-list 重讀、丟棄這份草稿後重建。' );
		}
		$sidebars = is_array( $wp_registered_sidebars ) ? array_keys( $wp_registered_sidebars ) : [];
		foreach ( $data as $setting_id => $entry ) {
			$setting_id = (string) $setting_id;
			$value      = is_array( $entry ) ? ( $entry['value'] ?? null ) : null;
			if ( preg_match( '/^sidebars_widgets\[(.+)\]$/', $setting_id, $m ) ) {
				if ( self::INACTIVE !== $m[1] && ! in_array( $m[1], $sidebars, true ) ) {
					return self::invalid( '小工具區「' . $m[1] . '」已經不存在（可能換了主題），沒有發布。' );
				}
				continue;
			}
			if ( preg_match( '/^widget_block\[(\d+)\]$/', $setting_id, $m ) ) {
				$instance = self::instance_from_js( $value );
				$now      = self::instance( 'block', (int) $m[1] );
				$check    = self::check_widget_content( is_array( $instance ) ? (string) ( $instance['content'] ?? '' ) : '', is_array( $now ) ? (string) ( $now['content'] ?? '' ) : '', $setting_id );
				if ( is_wp_error( $check ) ) {
					return $check;
				}
				continue;
			}
			return self::invalid( '草稿裡有不是小工具的設定（' . $setting_id . '），沒有發布。' );
		}
		return true;
	}

	/**
	 * 草稿裡站上已經被改過的鍵（跟第一次進草稿時記下的雜湊比）。
	 *
	 * @param array<string, mixed>  $data 草稿內容。
	 * @param array<string, string> $base 記下的雜湊。
	 * @return string[]
	 */
	public static function stale_keys( array $data, array $base ): array {
		$stale = [];
		foreach ( array_keys( $data ) as $setting_id ) {
			$setting_id = (string) $setting_id;
			if ( ! isset( $base[ $setting_id ] ) || ! hash_equals( (string) $base[ $setting_id ], self::current_hash( $setting_id ) ) ) {
				$stale[] = $setting_id;
			}
		}
		return $stale;
	}

	/**
	 * 發布會動到的選項（快照用）：sidebars_widgets 與用到的 widget_*。
	 *
	 * @param array<string, mixed> $data 草稿內容。
	 * @return string[]
	 */
	public static function option_names( array $data ): array {
		$names = [ 'sidebars_widgets' ];
		foreach ( array_keys( $data ) as $setting_id ) {
			if ( preg_match( '/^(widget_[a-z0-9_\-]+)\[\d+\]$/', (string) $setting_id, $m ) ) {
				$names[] = $m[1];
			}
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * 發布後讀回：站上的值跟草稿（經過清理）一樣。
	 *
	 * @param \WP_Customize_Manager $manager manager。
	 * @param array<string, mixed>  $data    草稿內容。
	 * @return string[] 對不上的設定 ID。
	 */
	public static function readback( \WP_Customize_Manager $manager, array $data ): array {
		$bad = [];
		$manager->add_dynamic_settings( array_keys( $data ) );
		foreach ( $data as $setting_id => $entry ) {
			$setting_id = (string) $setting_id;
			$value      = is_array( $entry ) ? ( $entry['value'] ?? null ) : null;
			$setting    = $manager->get_setting( $setting_id );
			$expected   = $setting instanceof \WP_Customize_Setting ? $setting->sanitize( $value ) : null;
			if ( preg_match( '/^sidebars_widgets\[(.+)\]$/', $setting_id, $m ) ) {
				$now = self::current_lists()[ $m[1] ] ?? null;
			} elseif ( preg_match( '/^widget_([a-z0-9_\-]+)\[(\d+)\]$/', $setting_id, $m ) ) {
				$now = self::instance( $m[1], (int) $m[2] );
			} else {
				$now = null;
			}
			if ( null === $expected || YSCanonicalJson::encode( $now ) !== YSCanonicalJson::encode( $expected ) ) {
				$bad[] = $setting_id;
			}
		}
		return $bad;
	}

	/**
	 * 草稿每個鍵的差異（給 AI 與核准單看）。
	 *
	 * @param array<string, mixed> $data 草稿內容。
	 * @return array<int, array<string, mixed>>
	 */
	public static function describe_entries( array $data ): array {
		$out = [];
		foreach ( $data as $setting_id => $entry ) {
			$setting_id = (string) $setting_id;
			$value      = is_array( $entry ) ? ( $entry['value'] ?? null ) : null;
			if ( preg_match( '/^sidebars_widgets\[(.+)\]$/', $setting_id, $m ) ) {
				$out[] = [
					'setting' => $setting_id,
					'kind'    => 'sidebar',
					'sidebar' => $m[1],
					'old'     => array_values( (array) ( self::current_lists()[ $m[1] ] ?? [] ) ),
					'new'     => array_values( array_map( 'strval', (array) $value ) ),
				];
			} elseif ( preg_match( '/^widget_([a-z0-9_\-]+)\[(\d+)\]$/', $setting_id, $m ) ) {
				$now      = self::instance( $m[1], (int) $m[2] );
				$instance = self::instance_from_js( $value );
				$out[]    = [
					'setting'   => $setting_id,
					'kind'      => 'widget',
					'widget_id' => $m[1] . '-' . $m[2],
					'old'       => is_array( $now ) ? ( $now['content'] ?? null ) : null,
					'new'       => is_array( $instance ) ? ( $instance['content'] ?? null ) : null,
				];
			}
		}
		return $out;
	}

	/* ───────────── 共用 ───────────── */

	/**
	 * 現在每個小工具區的清單（資料庫，不經快取）。
	 *
	 * @return array<string, string[]>
	 */
	public static function current_lists(): array {
		$raw   = YSAppearanceState::raw( 'sidebars_widgets' );
		$lists = null === $raw ? [] : maybe_unserialize( $raw );
		$out   = [];
		foreach ( is_array( $lists ) ? $lists : [] as $sid => $list ) {
			if ( 'array_version' === $sid || ! is_array( $list ) ) {
				continue;
			}
			$out[ (string) $sid ] = array_values( array_map( 'strval', $list ) );
		}
		return $out;
	}

	/**
	 * 一個小工具的設定（資料庫，不經快取；沒有回 null）。
	 *
	 * @param string $base   id_base。
	 * @param int    $number 編號。
	 * @return array<string, mixed>|null
	 */
	public static function instance( string $base, int $number ): ?array {
		$raw  = YSAppearanceState::raw( 'widget_' . $base );
		$all  = null === $raw ? [] : maybe_unserialize( $raw );
		$item = is_array( $all ) ? ( $all[ $number ] ?? null ) : null;
		return is_array( $item ) ? $item : null;
	}

	/**
	 * 草稿裡的小工具值（sanitize_widget_js_instance 的格式）→ 設定。
	 *
	 * @param mixed $value 值。
	 * @return array<string, mixed>|null
	 */
	private static function instance_from_js( $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}
		if ( isset( $value['raw_instance'] ) && is_array( $value['raw_instance'] ) ) {
			return $value['raw_instance'];
		}
		if ( isset( $value['encoded_serialized_instance'] ) && is_string( $value['encoded_serialized_instance'] ) ) {
			$decoded = base64_decode( $value['encoded_serialized_instance'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- 核心自訂器的格式
			$data    = is_string( $decoded ) ? @unserialize( $decoded, [ 'allowed_classes' => false ] ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged
			return is_array( $data ) ? $data : null;
		}
		return null;
	}

	/**
	 * 「id_base-編號」→ [id_base, 編號]。
	 *
	 * @param string $widget_id 小工具 ID。
	 * @return array{0: string, 1: int}|null
	 */
	public static function parse_id( string $widget_id ): ?array {
		if ( ! preg_match( '/^([a-z0-9_\-]+)-(\d+)$/', $widget_id, $m ) ) {
			return null;
		}
		return [ $m[1], (int) $m[2] ];
	}

	/**
	 * 一個設定現在的值的雜湊（草稿記下，發布時比對有沒有被改過）。
	 *
	 * @param string $setting_id 設定 ID。
	 */
	public static function current_hash( string $setting_id ): string {
		if ( preg_match( '/^sidebars_widgets\[(.+)\]$/', $setting_id, $m ) ) {
			$lists = self::current_lists();
			return YSAppearanceState::value_hash( isset( $lists[ $m[1] ] ), $lists[ $m[1] ] ?? null );
		}
		if ( preg_match( '/^widget_([a-z0-9_\-]+)\[(\d+)\]$/', $setting_id, $m ) ) {
			$instance = self::instance( $m[1], (int) $m[2] );
			return YSAppearanceState::value_hash( null !== $instance, $instance );
		}
		return 'unknown';
	}

	/**
	 * 小工具在哪個區（找不到回 null）。
	 *
	 * @param array<string, string[]> $lists     清單。
	 * @param string                  $widget_id 小工具 ID。
	 */
	private static function where( array $lists, string $widget_id ): ?string {
		if ( '' === $widget_id ) {
			return null;
		}
		foreach ( $lists as $sid => $list ) {
			if ( in_array( $widget_id, (array) $list, true ) ) {
				return (string) $sid;
			}
		}
		return null;
	}

	/**
	 * 從所有區拿掉。
	 *
	 * @param array<string, string[]> $lists     清單。
	 * @param string                  $widget_id 小工具 ID。
	 */
	private static function remove( array &$lists, string $widget_id ): void {
		foreach ( $lists as $sid => $list ) {
			$lists[ $sid ] = array_values( array_filter( (array) $list, static fn( $id ): bool => $widget_id !== (string) $id ) );
		}
	}

	/**
	 * 放到某一區的某個位置（null＝最後）。
	 *
	 * @param array<string, string[]> $lists     清單。
	 * @param string                  $sidebar   小工具區。
	 * @param string                  $widget_id 小工具 ID。
	 * @param int|null                $position  位置。
	 */
	private static function insert( array &$lists, string $sidebar, string $widget_id, ?int $position ): void {
		$list = array_values( (array) ( $lists[ $sidebar ] ?? [] ) );
		$at   = null === $position ? count( $list ) : max( 0, min( count( $list ), $position ) );
		array_splice( $list, $at, 0, [ $widget_id ] );
		$lists[ $sidebar ] = $list;
	}

	/**
	 * 新的小工具編號：比現有的（資料庫、各區清單、草稿）都大。
	 *
	 * @param string                  $base  id_base。
	 * @param array<string, string[]> $lists 清單。
	 * @param array<string, mixed>    $data  草稿內容。
	 */
	private static function next_number( string $base, array $lists, array $data ): int {
		$max = 1;
		$raw = YSAppearanceState::raw( 'widget_' . $base );
		$all = null === $raw ? [] : maybe_unserialize( $raw );
		foreach ( array_keys( is_array( $all ) ? $all : [] ) as $key ) {
			if ( is_int( $key ) || ctype_digit( (string) $key ) ) {
				$max = max( $max, (int) $key );
			}
		}
		foreach ( $lists as $list ) {
			foreach ( (array) $list as $id ) {
				$parsed = self::parse_id( (string) $id );
				if ( null !== $parsed && $base === $parsed[0] ) {
					$max = max( $max, $parsed[1] );
				}
			}
		}
		foreach ( array_keys( $data ) as $setting_id ) {
			if ( preg_match( '/^widget_' . preg_quote( $base, '/' ) . '\[(\d+)\]$/', (string) $setting_id, $m ) ) {
				$max = max( $max, (int) $m[1] );
			}
		}
		return $max + 1;
	}

	/**
	 * 小工具草稿不合法。
	 *
	 * @param string $message 說明。
	 */
	private static function invalid( string $message ): \WP_Error {
		return new \WP_Error( 'ys_mcp_widgets_invalid', $message );
	}
}
