<?php
/**
 * blocksy 工具包的寫入工具（1.1.0）：用 WordPress 核心的自訂器草稿（customize_changeset）安全地改 Blocksy 主題設定
 *
 * 流程：blocksy-settings-get 讀（拿 revision）→ blocksy-changeset-draft 建草稿（帶 based_on_revision；前台不變，回預覽網址）
 * → 給人看預覽 → blocksy-changeset-publish 發布（一定要核准；發布前把整份 theme_mods_<主題> 與受影響的小工具選項存成快照，
 * 發布後逐鍵讀回）→ 有問題用 blocksy-restore 從快照還原（一定要核准）。
 * - 不直接寫 theme_mods 或 widget option（一般設定工具仍然禁寫，YSOptionGuard）；發布交給核心（每個設定照自己的 save()）。
 * - 能改的範圍見 YSBlocksyWhitelist；白名單通過後再跑 Blocksy 註冊的 validate／sanitize。
 * - 小工具的草稿（core 的 widgets-changeset-draft）也用這裡的查看、發布、丟棄、還原。
 * - 每個鍵第一次進草稿時記下站上的值（雜湊）：發布前站上被改過就拒收（ys_mcp_revision_stale，開核准單之前就擋）。
 * - blocksy-post-options-update：單篇的 Blocksy 版面設定（post meta blocksy_post_meta_options）只改白名單鍵，直接生效。
 *
 * @package YangSheep\MCP\Tools\Blocksy
 */

namespace YangSheep\MCP\Tools\Blocksy;

use YangSheep\MCP\Security\YSCanonicalJson;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\Content\YSContentBackups;
use YangSheep\MCP\Tools\Core\YSWidgetTools;
use YangSheep\MCP\Tools\Customizer\YSAppearanceState;
use YangSheep\MCP\Tools\Customizer\YSChangesetStore;
use YangSheep\MCP\Tools\Customizer\YSCustomizerContext;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSBlocksyWriteTools {

	/** 一份草稿一次最多改幾個設定。 */
	public const MAX_SETTINGS = 20;

	/** 單篇設定的 meta。 */
	public const POST_META = 'blocksy_post_meta_options';

	/** 單篇設定開放的鍵 => 可用值（Blocksy 2.1 的 inc/options/meta/*.php）。content_style 另收分裝置 {desktop, tablet, mobile}。 */
	public const POST_OPTIONS = [
		'page_structure_type'      => [ 'default', 'type-1', 'type-2', 'type-3', 'type-4' ],
		'content_style_source'     => [ 'inherit', 'custom' ],
		'content_style'            => [ 'boxed', 'wide' ],
		'vertical_spacing_source'  => [ 'inherit', 'custom' ],
		'content_area_spacing'     => [ 'both', 'top', 'bottom', 'none' ],
		'has_hero_section'         => [ 'default', 'enabled', 'disabled' ],
		'disable_featured_image'   => [ 'yes', 'no' ],
		'disable_share_box'        => [ 'yes', 'no' ],
		'disable_post_tags'        => [ 'yes', 'no' ],
		'disable_author_box'       => [ 'yes', 'no' ],
		'disable_posts_navigation' => [ 'yes', 'no' ],
		'disable_related_posts'    => [ 'yes', 'no' ],
		'disable_header'           => [ 'yes', 'no' ],
		'disable_footer'           => [ 'yes', 'no' ],
	];

	/**
	 * 工具定義（YSBlocksyPack 併進 abilities()）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$cat      = 'ys-mcp-blocksy-appearance';
		$uuid     = [
			'type'        => 'string',
			'maxLength'   => 40,
			'description' => '草稿的 changeset_uuid（草稿工具或 blocksy-changeset-get 回的）。',
		];
		$cs_rev   = [
			'type'        => 'string',
			'pattern'     => '^[a-f0-9]{64}$',
			'description' => '草稿的 changeset_revision（草稿工具或 blocksy-changeset-get 回的；草稿被改過就對不上）。',
		];
		$rev      = [
			'type'    => 'string',
			'pattern' => '^[a-f0-9]{64}$',
		];
		return [
			'changeset-draft'     => [
				'label'        => '建立或更新 Blocksy 主題設定草稿',
				'description'  => '用 WordPress 自訂器草稿改 Blocksy 主題設定（還沒發布，前台不變）。settings 是「設定 ID → 新的完整值」（照 blocksy-settings-get keys 讀到的原值改，只改要改的地方；'
					. 'null＝從草稿拿掉這個鍵）。能改：header_placements／footer_placements（頁首頁尾的元件設定與擺放、黏住與透明頁首）、colorPalette、rootTypography 與 h1～h6Typography、'
					. 'maxSiteWidth、narrowContainerWidth、wideOffset、各頁型的 *_structure／*_content_style／*_content_area_spacing；其他一律拒收。'
					. 'based_on_revision 帶 blocksy-settings-get 回的 revision（設定被改過就拒收，請重讀）。不合法時整批拒收並寫明哪個鍵哪裡不對。'
					. '回傳預覽網址（preview_url 自訂器、front_preview_url 前台）與逐鍵差異；給人看過後用 blocksy-changeset-publish 發布。更新同一份草稿時帶 changeset_uuid 與 changeset_revision。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'based_on_revision'  => $rev + [ 'description' => 'blocksy-settings-get 回的 revision。' ],
						'settings'           => [
							'type'                 => 'object',
							'minProperties'        => 1,
							'maxProperties'        => self::MAX_SETTINGS,
							'additionalProperties' => true,
							'description'          => '設定 ID → 新的完整值（null＝從草稿拿掉）。',
						],
						'changeset_uuid'     => $uuid,
						'changeset_revision' => $cs_rev,
					],
					'required'             => [ 'based_on_revision', 'settings' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'draft' ],
				'permission'   => [ self::class, 'can_manage' ],
				'validate'     => [ self::class, 'validate_draft' ],
			],
			'changeset-get'       => [
				'label'        => '查看主題設定與小工具草稿',
				'description'  => '不給 changeset_uuid：列出 YS MCP 建的、還沒發布的草稿（主題設定與小工具）、可以還原的快照（backups[]，還原時 based_on_revision 帶 restore_revision）、'
					. '現在的 revision、Blocksy Pro 偵測結果。給 changeset_uuid：這份草稿的狀態、changeset_revision、預覽網址、逐鍵差異，以及站上已經被改過的鍵（stale）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'changeset_uuid' => $uuid,
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ self::class, 'get' ],
				'permission'   => [ self::class, 'can_manage' ],
			],
			'changeset-discard'   => [
				'label'        => '丟棄主題設定或小工具草稿',
				'description'  => '丟棄一份 YS MCP 建的、還沒發布的草稿（移到垃圾桶；站上設定不變）。要帶 changeset_revision。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'changeset_uuid'     => $uuid,
						'changeset_revision' => $cs_rev,
					],
					'required'             => [ 'changeset_uuid', 'changeset_revision' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'discard' ],
				'permission'   => [ self::class, 'can_manage' ],
				'validate'     => [ self::class, 'validate_discard' ],
			],
			'changeset-publish'   => [
				'label'        => '發布主題設定或小工具草稿（改全站外觀）',
				'description'  => '發布一份草稿（主題設定或小工具），全站立即生效；一定要核准。發布前把整份主題設定（theme_mods）與受影響的小工具選項存成快照，'
					. '發布後逐鍵讀回比對。草稿建立之後站上被改過的鍵會拒收（請丟棄重建）。要復原用 blocksy-restore（backup_id 在回傳裡）。',
				'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'      => 'edit_theme_options',
				'category'        => $cat,
				'always_approval' => true,
				'input_schema'    => [
					'type'                 => 'object',
					'properties'           => [
						'changeset_uuid'     => $uuid,
						'changeset_revision' => $cs_rev,
					],
					'required'             => [ 'changeset_uuid', 'changeset_revision' ],
					'additionalProperties' => false,
				],
				'execute'         => [ self::class, 'publish' ],
				'permission'      => [ self::class, 'can_manage' ],
				'validate'        => [ self::class, 'validate_publish' ],
				'preview'         => [ self::class, 'preview_publish' ],
			],
			'restore'             => [
				'label'        => '從快照還原主題設定與小工具（改全站外觀）',
				'description'  => '把主題設定（theme_mods）與小工具選項整份換回某一份快照（發布前存的）；一定要核准。backup_id 與 based_on_revision（restore_revision）'
					. '從 blocksy-changeset-get 的 backups[] 拿；站上被改過就拒收。還原前會再存一份目前的快照。',
				'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'      => 'edit_theme_options',
				'category'        => $cat,
				'always_approval' => true,
				'input_schema'    => [
					'type'                 => 'object',
					'properties'           => [
						'backup_id'         => [
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => '快照 ID（blocksy-changeset-get 的 backups[].backup_id，或發布回的 backup_id）。',
						],
						'based_on_revision' => $rev + [ 'description' => 'blocksy-changeset-get 的 backups[].restore_revision。' ],
					],
					'required'             => [ 'backup_id', 'based_on_revision' ],
					'additionalProperties' => false,
				],
				'execute'         => [ self::class, 'restore' ],
				'permission'      => [ self::class, 'can_manage' ],
				'validate'        => [ self::class, 'validate_restore' ],
				'preview'         => [ self::class, 'preview_restore' ],
			],
			'post-options-update' => [
				'label'        => '改單篇的 Blocksy 版面設定',
				'description'  => '改一篇的 Blocksy 版面設定（post meta blocksy_post_meta_options），只收白名單鍵：' . implode( '、', array_keys( self::POST_OPTIONS ) )
					. '（值見各鍵的選項；content_style 可以是 {"desktop":…,"tablet":…,"mobile":…}；null＝拿掉，照全站設定）。'
					. 'based_on_revision 帶 blocksy-post-options-get 回的 revision。直接生效（不經草稿），回傳 previous（改之前的值），要改回去照它再送一次。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_theme_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'           => [ 'type' => 'integer', 'minimum' => 1, 'description' => '文章、頁面或公開自訂類型的 ID。' ],
						'based_on_revision' => $rev + [ 'description' => 'blocksy-post-options-get 回的 revision。' ],
						'options'           => [
							'type'                 => 'object',
							'minProperties'        => 1,
							'maxProperties'        => 20,
							'additionalProperties' => true,
							'description'          => '鍵 → 新值（null＝拿掉）。',
						],
					],
					'required'             => [ 'post_id', 'based_on_revision', 'options' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'post_options_update' ],
				'permission'   => [ self::class, 'can_edit_post' ],
				'validate'     => [ self::class, 'validate_post_options' ],
			],
		];
	}

	/* ───────────── 權限 ───────────── */

	/**
	 * 主題設定與小工具：edit_theme_options。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_manage( $input = null ) {
		unset( $input );
		return YSPermission::cap( 'edit_theme_options', '改 Blocksy 主題設定與小工具' );
	}

	/**
	 * 單篇設定：edit_theme_options（一般）加上這篇的 edit_post。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_edit_post( $input = null ) {
		$cap = YSPermission::cap( 'edit_theme_options', '改 Blocksy 版面設定' );
		if ( true !== $cap ) {
			return $cap;
		}
		$post = YSBlocksyTools::resolve_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		return YSPermission::object_cap( 'edit_post', (int) $post->ID, '改這篇的 Blocksy 版面設定' );
	}

	/* ───────────── blocksy-changeset-draft ───────────── */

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
	 * blocksy-changeset-draft。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function draft( $input = null ) {
		$plan = self::plan_draft( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$saved = YSChangesetStore::save( $plan['manager'], $plan['existing'], $plan['data'], $plan['meta'] );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$urls = YSChangesetStore::preview_urls( $saved->post_name );
		return [
			'changeset_uuid'     => $saved->post_name,
			'changeset_revision' => YSChangesetStore::revision( $saved ),
			'status'             => 'draft',
			'preview_url'        => $urls['preview_url'],
			'front_preview_url'  => $urls['front_preview_url'],
			'settings'           => self::describe_theme( $plan['data'] ),
			'warnings'           => array_values( array_unique( $plan['warnings'] ) ),
			'next'               => '前台還沒變。請人打開 preview_url（後台自訂器，要登入）確認外觀；front_preview_url（前台，不用登入）看得到文字、顏色與擺放，但 Blocksy 有些元件的樣式（例如社群圖示大小）只在自訂器裡補上，不能拿來確認外觀。確認後用 blocksy-changeset-publish 發布（一定要核准，發布前存快照）；'
				. '要再改用同一個 changeset_uuid 與這裡的 changeset_revision；不要了用 blocksy-changeset-discard。',
		];
	}

	/**
	 * 算草稿（不寫入）：revision、白名單、Blocksy 的 validate／sanitize。
	 *
	 * @param mixed $input 輸入。
	 * @return array{manager: \WP_Customize_Manager, existing: ?\WP_Post, data: array<string, mixed>, meta: array<string, mixed>, warnings: string[]}|\WP_Error
	 */
	private static function plan_draft( $input ) {
		$input    = is_array( $input ) ? $input : [];
		$revision = isset( $input['based_on_revision'] ) && is_string( $input['based_on_revision'] ) ? $input['based_on_revision'] : '';
		if ( ! hash_equals( YSAppearanceState::theme_revision(), $revision ) ) {
			return new \WP_Error( 'ys_mcp_revision_stale', '主題設定在你讀取之後被改過（based_on_revision 對不上），沒有建立草稿。請先用 blocksy-settings-get 重讀，照新的值再改。' );
		}
		$settings = isset( $input['settings'] ) && is_array( $input['settings'] ) ? $input['settings'] : [];
		if ( [] === $settings || count( $settings ) > self::MAX_SETTINGS ) {
			return new \WP_Error( 'ys_mcp_blocksy_invalid_value', 'settings 要有 1～' . self::MAX_SETTINGS . ' 個設定。' );
		}
		$manager = YSCustomizerContext::manager();
		if ( is_wp_error( $manager ) ) {
			return $manager;
		}
		$existing = null;
		$data     = [];
		$meta     = [
			'kind' => YSChangesetStore::KIND_THEME,
			'base' => [],
		];
		$uuid     = isset( $input['changeset_uuid'] ) && is_string( $input['changeset_uuid'] ) ? $input['changeset_uuid'] : '';
		if ( '' !== $uuid ) {
			$found = YSChangesetStore::find( $uuid );
			if ( is_wp_error( $found ) ) {
				return $found;
			}
			if ( YSChangesetStore::KIND_THEME !== ( $found['meta']['kind'] ?? '' ) ) {
				return new \WP_Error( 'ys_mcp_blocksy_invalid_value', '草稿 ' . $uuid . ' 是小工具的草稿，主題設定請另建一份（不給 changeset_uuid）。' );
			}
			$ok = YSChangesetStore::check_editable( $found, isset( $input['changeset_revision'] ) && is_string( $input['changeset_revision'] ) ? $input['changeset_revision'] : '' );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			if ( get_stylesheet() !== ( $found['meta']['stylesheet'] ?? '' ) ) {
				return new \WP_Error( 'ys_mcp_changeset_theme', '草稿 ' . $uuid . ' 是在主題 ' . (string) ( $found['meta']['stylesheet'] ?? '' ) . ' 建的，現在的主題是 ' . get_stylesheet() . '，不能再更新（請丟棄）。' );
			}
			$existing     = $found['post'];
			$data         = $found['data'];
			$meta         = $found['meta'];
			$meta['base'] = is_array( $meta['base'] ?? null ) ? $meta['base'] : [];
			$stale        = self::theme_stale_keys( $data, $meta['base'] );
			if ( [] !== $stale ) {
				return new \WP_Error( 'ys_mcp_revision_stale', '草稿建立之後，站上的主題設定已經被改過（' . implode( '、', array_slice( $stale, 0, 6 ) ) . '），這份草稿不能再更新。請用 blocksy-changeset-discard 丟棄、用 blocksy-settings-get 重讀後重建。' );
			}
		} elseif ( isset( $input['changeset_revision'] ) ) {
			return new \WP_Error( 'ys_mcp_blocksy_invalid_value', '只有更新草稿（給 changeset_uuid）時才帶 changeset_revision。' );
		}
		$mods       = self::current_mods();
		$registered = YSBlocksyWhitelist::registered_items();
		$errors     = [];
		$warnings   = [];
		foreach ( $settings as $id => $value ) {
			$id  = (string) $id;
			$key = YSChangesetStore::theme_key( $id );
			if ( null === $value ) {
				if ( ! array_key_exists( $key, $data ) ) {
					$errors[] = self::error( $id, YSBlocksyWhitelist::INVALID, '草稿裡沒有這個設定，不能用 null 拿掉' );
					continue;
				}
				unset( $data[ $key ], $meta['base'][ $id ] );
				continue;
			}
			$result = self::check_setting( $manager, $id, $value, $mods, $registered );
			if ( [] !== $result['errors'] ) {
				$errors = array_merge( $errors, $result['errors'] );
				continue;
			}
			$warnings     = array_merge( $warnings, $result['warnings'] );
			$data[ $key ] = YSChangesetStore::entry( $value, 'theme_mod' );
			if ( ! isset( $meta['base'][ $id ] ) ) {
				$meta['base'][ $id ] = YSAppearanceState::value_hash( array_key_exists( $id, $mods ), $mods[ $id ] ?? null );
			}
		}
		if ( [] !== $errors ) {
			return YSBlocksyWhitelist::to_error( $errors, '沒有建立草稿：' );
		}
		if ( [] === $data ) {
			return new \WP_Error( 'ys_mcp_blocksy_invalid_value', '草稿裡沒有任何設定了（要整份不要請用 blocksy-changeset-discard）。' );
		}
		$meta['base'] = array_intersect_key( $meta['base'], array_flip( array_map( [ self::class, 'setting_of_key' ], array_keys( $data ) ) ) );
		return [
			'manager'  => $manager,
			'existing' => $existing,
			'data'     => $data,
			'meta'     => $meta,
			'warnings' => $warnings,
		];
	}

	/**
	 * 檢查一個設定的新值：白名單、Blocksy 有註冊而且是 theme_mod、Blocksy 的 validate 與 sanitize。
	 *
	 * @param \WP_Customize_Manager        $manager    manager。
	 * @param string                       $id         設定 ID。
	 * @param mixed                        $value      新值。
	 * @param array<string, mixed>         $mods       現在的 theme_mods。
	 * @param array<string, string[]>|null $registered 註冊的建構器元件。
	 * @return array{errors: array<int, array<string, string>>, warnings: string[]}
	 */
	private static function check_setting( \WP_Customize_Manager $manager, string $id, $value, array $mods, ?array $registered ): array {
		if ( '' === YSBlocksyWhitelist::classify( $id ) ) {
			return [
				'errors'   => [ self::error( $id, YSBlocksyWhitelist::NOT_ALLOWED, '不在可以改的範圍（白名單：頁首頁尾建構器、調色盤、字型、容器寬度、各頁型的內容樣式與側欄）' ) ],
				'warnings' => [],
			];
		}
		$setting = $manager->get_setting( $id );
		if ( ! $setting instanceof \WP_Customize_Setting || 'theme_mod' !== $setting->type ) {
			return [
				'errors'   => [ self::error( $id, YSBlocksyWhitelist::NOT_ALLOWED, '這個站的 Blocksy 沒有註冊這個主題設定' ) ],
				'warnings' => [],
			];
		}
		$old    = array_key_exists( $id, $mods ) ? $mods[ $id ] : $setting->default;
		$result = YSBlocksyWhitelist::check( $id, $value, $old, $registered );
		if ( [] !== $result['errors'] ) {
			return $result;
		}
		$valid = $manager->validate_setting_values(
			[ $id => $value ],
			[
				'validate_existence'  => true,
				'validate_capability' => true,
			]
		);
		if ( isset( $valid[ $id ] ) && is_wp_error( $valid[ $id ] ) ) {
			$result['errors'][] = self::error( $id, YSBlocksyWhitelist::INVALID, 'Blocksy 的檢查不收：' . mb_substr( (string) $valid[ $id ]->get_error_message(), 0, 200 ) );
			return $result;
		}
		$clean = $setting->sanitize( $value );
		if ( null === $clean || is_wp_error( $clean ) ) {
			$result['errors'][] = self::error( $id, YSBlocksyWhitelist::INVALID, 'Blocksy 的清理把這個值整個擋掉了（格式不對）' );
			return $result;
		}
		if ( ! YSBlocksyWhitelist::same( $clean, $value ) ) {
			$result['warnings'][] = $id . '：Blocksy 存檔時會清理這個值（例如過濾 HTML），發布後以清理後的值為準。';
		}
		return $result;
	}

	/* ───────────── blocksy-changeset-get ───────────── */

	/**
	 * blocksy-changeset-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$uuid = is_array( $input ) && isset( $input['changeset_uuid'] ) && is_string( $input['changeset_uuid'] ) ? $input['changeset_uuid'] : '';
		if ( '' === $uuid ) {
			$drafts = [];
			foreach ( YSChangesetStore::drafts( 20 ) as $post ) {
				$meta = get_post_meta( $post->ID, YSChangesetStore::META, true );
				$data = json_decode( (string) $post->post_content, true );
				$urls = YSChangesetStore::preview_urls( $post->post_name );
				$drafts[] = [
					'changeset_uuid'     => $post->post_name,
					'kind'               => is_array( $meta ) ? (string) ( $meta['kind'] ?? '' ) : '',
					'changeset_revision' => YSChangesetStore::revision( $post ),
					'settings'           => array_map( [ self::class, 'setting_of_key' ], array_keys( is_array( $data ) ? $data : [] ) ),
					'updated_at'         => is_array( $meta ) ? (string) ( $meta['updated_at'] ?? '' ) : '',
					'preview_url'        => $urls['preview_url'],
					'front_preview_url'  => $urls['front_preview_url'],
				];
			}
			return YSBlocksyTools::cap_output(
				[
					'drafts'    => $drafts,
					'backups'   => YSAppearanceState::list_backups( 10 ),
					'revisions' => [
						'theme'   => YSAppearanceState::theme_revision(),
						'widgets' => YSAppearanceState::widgets_revision(),
					],
					'pro'       => YSBlocksyPro::info(),
					'note'      => '草稿只列 YS MCP 建的、還沒發布的。還原：blocksy-restore 帶 backups[].backup_id 與它的 restore_revision（一定要核准）。'
						. '有草稿時，管理員打開「外觀 → 自訂」也會載入最新的一份草稿。',
				]
			);
		}
		$found = YSChangesetStore::find( $uuid );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$kind  = (string) ( $found['meta']['kind'] ?? '' );
		$base  = is_array( $found['meta']['base'] ?? null ) ? $found['meta']['base'] : [];
		$stale = YSChangesetStore::KIND_THEME === $kind ? self::theme_stale_keys( $found['data'], $base ) : YSWidgetTools::stale_keys( $found['data'], $base );
		$urls  = YSChangesetStore::preview_urls( $uuid );
		return YSBlocksyTools::cap_output(
			[
				'changeset_uuid'     => $uuid,
				'kind'               => $kind,
				'status'             => $found['post']->post_status,
				'changeset_revision' => YSChangesetStore::revision( $found['post'] ),
				'stylesheet'         => (string) ( $found['meta']['stylesheet'] ?? '' ),
				'updated_at'         => (string) ( $found['meta']['updated_at'] ?? '' ),
				'preview_url'        => $urls['preview_url'],
				'front_preview_url'  => $urls['front_preview_url'],
				'settings'           => YSChangesetStore::KIND_THEME === $kind ? self::describe_theme( $found['data'] ) : YSWidgetTools::describe_entries( $found['data'] ),
				'stale'              => 'draft' === $found['post']->post_status ? $stale : [],
				'note'               => 'draft' !== $found['post']->post_status
					? '這份草稿已經不是 draft（已發布或丟棄），不能再改或發布。'
					: ( [] !== $stale ? 'stale 裡的鍵在草稿建立之後被改過，這份草稿不能發布：請丟棄後重讀、重建。' : 'old 是站上現在的值、new 是草稿的值。' ),
			]
		);
	}

	/* ───────────── blocksy-changeset-discard ───────────── */

	/**
	 * 核准前驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_discard( $input = null ) {
		$found = self::editable( $input );
		return is_wp_error( $found ) ? $found : true;
	}

	/**
	 * blocksy-changeset-discard。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function discard( $input = null ) {
		$found = self::editable( $input );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$manager = YSCustomizerContext::manager();
		if ( is_wp_error( $manager ) ) {
			return $manager;
		}
		$result = $manager->trash_changeset_post( (int) $found['post']->ID );
		clean_post_cache( (int) $found['post']->ID );
		$post = get_post( (int) $found['post']->ID );
		if ( false === $result || ( $post instanceof \WP_Post && 'draft' === $post->post_status ) ) {
			return new \WP_Error( 'ys_mcp_changeset_discard_failed', '草稿沒有丟棄成功（可能被其他外掛擋下），請到「外觀 → 自訂」處理。' );
		}
		return [
			'discarded'      => true,
			'changeset_uuid' => $found['post']->post_name,
			'status'         => $post instanceof \WP_Post ? $post->post_status : 'deleted',
		];
	}

	/* ───────────── blocksy-changeset-publish ───────────── */

	/**
	 * 核准前驗證（開單前就擋過期與不合規）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_publish( $input = null ) {
		$ctx = self::publish_context( $input );
		return is_wp_error( $ctx ) ? $ctx : true;
	}

	/**
	 * 核准單的預覽：每個設定改了什麼。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_publish( $input = null ) {
		$uuid  = is_array( $input ) && isset( $input['changeset_uuid'] ) && is_string( $input['changeset_uuid'] ) ? $input['changeset_uuid'] : '';
		$found = YSChangesetStore::find( $uuid );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$kind = (string) ( $found['meta']['kind'] ?? '' );
		$rows = [];
		if ( YSChangesetStore::KIND_THEME === $kind ) {
			foreach ( self::describe_theme( $found['data'] ) as $entry ) {
				$lines = [];
				foreach ( array_slice( (array) $entry['changes'], 0, 12 ) as $change ) {
					$lines[] = ( '' === $change['path'] ? '（整個值）' : $change['path'] ) . '：' . self::show( $change['old'] ) . ' → ' . self::show( $change['new'] );
				}
				if ( count( (array) $entry['changes'] ) > 12 ) {
					$lines[] = '…共 ' . count( (array) $entry['changes'] ) . ' 處';
				}
				$rows[] = [
					'label' => (string) $entry['setting'],
					'value' => implode( "\n", $lines ),
					'tone'  => 'warning',
				];
			}
		} else {
			foreach ( YSWidgetTools::describe_entries( $found['data'] ) as $entry ) {
				$rows[] = [
					'label' => (string) $entry['setting'],
					'value' => self::show( $entry['old'] ) . "\n→ " . self::show( $entry['new'] ),
					'tone'  => 'warning',
				];
			}
		}
		$urls = YSChangesetStore::preview_urls( $uuid );
		$rows[] = [
			'label' => '預覽網址',
			'value' => $urls['front_preview_url'],
			'tone'  => 'normal',
		];
		return [
			'summary'  => '發布自訂器草稿：' . ( YSChangesetStore::KIND_THEME === $kind ? '主題設定 ' : '小工具 ' ) . count( $found['data'] ) . ' 項（全站立即生效）',
			'rows'     => $rows,
			'warnings' => [ '發布後全站立即生效。發布前會把整份主題設定' . ( YSChangesetStore::KIND_THEME === $kind ? '' : '與小工具' ) . '存成快照，可以用 blocksy-restore 還原。' ],
		];
	}

	/**
	 * blocksy-changeset-publish。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function publish( $input = null ) {
		$ctx = self::publish_context( $input );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		$post  = $ctx['found']['post'];
		$data  = $ctx['found']['data'];
		$kind  = $ctx['kind'];
		$names = [ YSAppearanceState::theme_option() ];
		if ( YSChangesetStore::KIND_WIDGETS === $kind ) {
			$names = array_merge( $names, YSWidgetTools::option_names( $data ) );
		}
		$backup = YSAppearanceState::snapshot( $names, 'ys-mcp/blocksy-changeset-publish', '發布草稿 ' . $post->post_name );
		if ( is_wp_error( $backup ) ) {
			return $backup;
		}
		$done = YSCustomizerContext::publish( (int) $post->ID, array_keys( $data ) );
		if ( is_wp_error( $done ) ) {
			return new \WP_Error( $done->get_error_code(), $done->get_error_message() . '（發布前的快照 #' . $backup . '）' );
		}
		clean_post_cache( (int) $post->ID );
		$after = get_post( (int) $post->ID );
		if ( ! $after instanceof \WP_Post || 'draft' === $after->post_status ) {
			return new \WP_Error( 'ys_mcp_publish_failed', '發布沒有完成（草稿還是 draft）。如果站上已經部分改動，可以用 blocksy-restore 還原快照 #' . $backup . '。' );
		}
		wp_cache_delete( 'alloptions', 'options' );
		foreach ( $names as $name ) {
			wp_cache_delete( $name, 'options' );
		}
		// 核心發布時已經呼叫 customize_save_after，但主題可能用了這個程序裡的舊值重產樣式；清掉主題的快取再重產一次。
		YSCustomizerContext::after_save( false );
		$bad = YSChangesetStore::KIND_THEME === $kind ? self::theme_readback( $ctx['manager'], $data ) : YSWidgetTools::readback( $ctx['manager'], $data );
		if ( [] !== $bad ) {
			return new \WP_Error(
				'ys_mcp_publish_readback',
				'已經發布，但讀回時這些設定跟草稿對不上：' . implode( '、', array_slice( $bad, 0, 8 ) ) . '。可以用 blocksy-restore 還原快照 #' . $backup . '（based_on_revision 用 blocksy-changeset-get 的 backups[].restore_revision）。',
				[ 'backup_id' => (int) $backup ]
			);
		}
		YSContentBackups::prune( 0, YSAppearanceState::MODEL, (int) $backup );
		return [
			'published'      => true,
			'changeset_uuid' => $post->post_name,
			'kind'           => $kind,
			'status'         => $after->post_status,
			'backup_id'      => (int) $backup,
			'readback'       => 'ok',
			'settings'       => array_map( [ self::class, 'setting_of_key' ], array_keys( $data ) ),
			'restore'        => '要復原：blocksy-changeset-get 的 backups[] 找 backup_id ' . (int) $backup . ' 的 restore_revision，再用 blocksy-restore（一定要核准）。',
		];
	}

	/**
	 * 發布前的檢查：草稿可以發布、主題沒換、每個鍵站上沒被改過、內容照樣合規。
	 *
	 * @param mixed $input 輸入。
	 * @return array{found: array<string, mixed>, kind: string, manager: \WP_Customize_Manager}|\WP_Error
	 */
	private static function publish_context( $input ) {
		$found = self::editable( $input );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		if ( get_stylesheet() !== ( $found['meta']['stylesheet'] ?? '' ) ) {
			return new \WP_Error( 'ys_mcp_changeset_theme', '草稿是在主題 ' . (string) ( $found['meta']['stylesheet'] ?? '' ) . ' 建的，現在的主題是 ' . get_stylesheet() . '，不能發布（請丟棄）。' );
		}
		$manager = YSCustomizerContext::manager();
		if ( is_wp_error( $manager ) ) {
			return $manager;
		}
		$kind = (string) ( $found['meta']['kind'] ?? '' );
		$base = is_array( $found['meta']['base'] ?? null ) ? $found['meta']['base'] : [];
		if ( YSChangesetStore::KIND_WIDGETS === $kind ) {
			$ok = YSWidgetTools::recheck( $found['data'], $found['meta'] );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
		} else {
			$stale = self::theme_stale_keys( $found['data'], $base );
			if ( [] !== $stale ) {
				return new \WP_Error( 'ys_mcp_revision_stale', '草稿建立之後，站上的主題設定已經被改過（' . implode( '、', array_slice( $stale, 0, 6 ) ) . '），沒有發布。請用 blocksy-settings-get 重讀、用 blocksy-changeset-discard 丟棄這份草稿後重建。' );
			}
			$mods       = self::current_mods();
			$registered = YSBlocksyWhitelist::registered_items();
			$errors     = [];
			foreach ( $found['data'] as $key => $entry ) {
				$id = self::setting_of_key( (string) $key );
				if ( ! is_array( $entry ) || 'theme_mod' !== ( $entry['type'] ?? '' ) || $key !== YSChangesetStore::theme_key( $id ) ) {
					$errors[] = self::error( (string) $key, YSBlocksyWhitelist::NOT_ALLOWED, '草稿裡有不是這個主題 theme_mod 的設定' );
					continue;
				}
				$errors = array_merge( $errors, self::check_setting( $manager, $id, $entry['value'] ?? null, $mods, $registered )['errors'] );
			}
			if ( [] !== $errors ) {
				return YSBlocksyWhitelist::to_error( $errors, '草稿裡的設定現在不能發布：' );
			}
		}
		return [
			'found'   => $found,
			'kind'    => $kind,
			'manager' => $manager,
		];
	}

	/**
	 * 發布後讀回主題設定：站上的值等於草稿值經過 Blocksy 清理後的值。
	 *
	 * @param \WP_Customize_Manager $manager manager。
	 * @param array<string, mixed>  $data    草稿內容。
	 * @return string[] 對不上的設定 ID。
	 */
	private static function theme_readback( \WP_Customize_Manager $manager, array $data ): array {
		$mods = self::current_mods();
		$bad  = [];
		foreach ( $data as $key => $entry ) {
			$id       = self::setting_of_key( (string) $key );
			$setting  = $manager->get_setting( $id );
			$expected = $setting instanceof \WP_Customize_Setting ? $setting->sanitize( is_array( $entry ) ? ( $entry['value'] ?? null ) : null ) : null;
			if ( null === $expected || ! array_key_exists( $id, $mods ) || ! YSBlocksyWhitelist::same( $mods[ $id ], $expected ) ) {
				$bad[] = $id;
			}
		}
		return $bad;
	}

	/* ───────────── blocksy-restore ───────────── */

	/**
	 * 核准前驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_restore( $input = null ) {
		$ctx = self::restore_context( $input );
		return is_wp_error( $ctx ) ? $ctx : true;
	}

	/**
	 * 核准單的預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_restore( $input = null ) {
		$id     = YSPermission::int_arg( $input, 'backup_id' );
		$loaded = YSAppearanceState::load( $id );
		if ( is_wp_error( $loaded ) ) {
			return $loaded;
		}
		return [
			'summary'  => '從快照 #' . $id . ' 還原主題設定' . ( count( $loaded['options'] ) > 1 ? '與小工具' : '' ) . '（全站立即生效）',
			'rows'     => [
				[
					'label' => '快照',
					'value' => '#' . $id . '（' . (string) ( $loaded['row']['created_at'] ?? '' ) . ' UTC，' . $loaded['label'] . '）',
					'tone'  => 'normal',
				],
				[
					'label' => '會整份換回的選項',
					'value' => implode( '、', array_keys( $loaded['options'] ) ),
					'tone'  => 'warning',
				],
			],
			'warnings' => [ '這些選項會整份換回快照的內容，快照之後的其他改動也會被蓋掉；還原前會再存一份目前的快照。' ],
		];
	}

	/**
	 * blocksy-restore。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function restore( $input = null ) {
		$ctx = self::restore_context( $input );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		$pre = YSAppearanceState::snapshot( $ctx['names'], 'ys-mcp/blocksy-restore', '還原快照 #' . $ctx['id'] . ' 之前' );
		if ( is_wp_error( $pre ) ) {
			return $pre;
		}
		YSAppearanceState::write_back( $ctx['loaded']['options'] );
		YSCustomizerContext::after_save();
		$bad = YSAppearanceState::mismatched( $ctx['loaded']['options'] );
		if ( [] !== $bad ) {
			return new \WP_Error( 'ys_mcp_restore_readback', '還原後讀回，這些選項跟快照對不上：' . implode( '、', $bad ) . '。還原前的狀態存在快照 #' . $pre . '。', [ 'backup_id' => (int) $pre ] );
		}
		YSContentBackups::mark_restored( $ctx['id'] );
		YSContentBackups::prune( 0, YSAppearanceState::MODEL, $ctx['id'] );
		return [
			'restored'              => true,
			'backup_id'             => $ctx['id'],
			'pre_restore_backup_id' => (int) $pre,
			'readback'              => 'ok',
			'options'               => $ctx['names'],
		];
	}

	/**
	 * 還原前的檢查：快照存在、主題沒換、based_on_revision 對得上。
	 *
	 * @param mixed $input 輸入。
	 * @return array{id: int, loaded: array<string, mixed>, names: string[]}|\WP_Error
	 */
	private static function restore_context( $input ) {
		$id     = YSPermission::int_arg( $input, 'backup_id' );
		$loaded = YSAppearanceState::load( $id );
		if ( is_wp_error( $loaded ) ) {
			return $loaded;
		}
		if ( get_stylesheet() !== $loaded['stylesheet'] ) {
			return new \WP_Error( 'ys_mcp_changeset_theme', '快照 #' . $id . ' 是主題 ' . $loaded['stylesheet'] . ' 的，現在的主題是 ' . get_stylesheet() . '，不能還原。' );
		}
		$names    = array_keys( $loaded['options'] );
		$revision = is_array( $input ) && isset( $input['based_on_revision'] ) && is_string( $input['based_on_revision'] ) ? $input['based_on_revision'] : '';
		if ( ! hash_equals( YSAppearanceState::revision_of( $names ), $revision ) ) {
			return new \WP_Error( 'ys_mcp_revision_stale', '主題設定或小工具在你讀取之後被改過（based_on_revision 對不上），沒有還原。請用 blocksy-changeset-get 重讀 backups，帶最新的 restore_revision。' );
		}
		return [
			'id'     => $id,
			'loaded' => $loaded,
			'names'  => $names,
		];
	}

	/* ───────────── blocksy-post-options-update ───────────── */

	/**
	 * 核准前驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_post_options( $input = null ) {
		$plan = self::plan_post_options( $input );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * blocksy-post-options-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function post_options_update( $input = null ) {
		$plan = self::plan_post_options( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$id = (int) $plan['post']->ID;
		if ( [] === $plan['new'] ) {
			delete_post_meta( $id, self::POST_META );
		} else {
			update_post_meta( $id, self::POST_META, wp_slash( $plan['new'] ) );
		}
		wp_cache_delete( $id, 'post_meta' );
		$raw = get_post_meta( $id, self::POST_META, true );
		$now = is_array( $raw ) ? $raw : [];
		if ( ! YSBlocksyWhitelist::same( $now, $plan['new'] ) ) {
			return new \WP_Error( 'ys_mcp_blocksy_readback', '寫入後讀回對不上（可能被其他外掛改掉），請用 blocksy-post-options-get 確認。改之前的值：' . (string) wp_json_encode( $plan['previous'], JSON_UNESCAPED_UNICODE ) );
		}
		return [
			'post_id'  => $id,
			'revision' => YSCanonicalJson::hash( $now ),
			'previous' => (object) $plan['previous'],
			'options'  => (object) $plan['changed'],
			'note'     => '單篇設定直接生效（不經草稿、沒有快照）；要改回去照 previous 的值再送一次（null＝拿掉）。',
		];
	}

	/**
	 * 算單篇設定（不寫入）。
	 *
	 * @param mixed $input 輸入。
	 * @return array{post: \WP_Post, previous: array<string, mixed>, changed: array<string, mixed>, new: array<string, mixed>}|\WP_Error
	 */
	private static function plan_post_options( $input ) {
		$post = YSBlocksyTools::resolve_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$raw      = get_post_meta( (int) $post->ID, self::POST_META, true );
		$current  = is_array( $raw ) ? $raw : [];
		$revision = is_array( $input ) && isset( $input['based_on_revision'] ) && is_string( $input['based_on_revision'] ) ? $input['based_on_revision'] : '';
		if ( ! hash_equals( YSCanonicalJson::hash( $current ), $revision ) ) {
			return new \WP_Error( 'ys_mcp_revision_stale', '這篇的 Blocksy 設定在你讀取之後被改過（based_on_revision 對不上），沒有寫入。請先用 blocksy-post-options-get 重讀。' );
		}
		$options = is_array( $input ) && isset( $input['options'] ) && is_array( $input['options'] ) ? $input['options'] : [];
		if ( [] === $options ) {
			return new \WP_Error( 'ys_mcp_blocksy_invalid_value', 'options 至少要有一個鍵。' );
		}
		$errors   = [];
		$new      = $current;
		$previous = [];
		$changed  = [];
		foreach ( $options as $key => $value ) {
			$key = (string) $key;
			if ( ! isset( self::POST_OPTIONS[ $key ] ) ) {
				$errors[] = self::error( $key, YSBlocksyWhitelist::NOT_ALLOWED, '不在可以改的範圍（可以改：' . implode( '、', array_keys( self::POST_OPTIONS ) ) . '）' );
				continue;
			}
			$choices = self::POST_OPTIONS[ $key ];
			if ( null !== $value ) {
				$ok = is_string( $value ) && in_array( $value, $choices, true );
				if ( 'content_style' === $key && is_array( $value ) && [] !== $value ) {
					$ok = [] === array_diff( array_map( 'strval', array_keys( $value ) ), [ 'desktop', 'tablet', 'mobile' ] )
						&& [] === array_filter( $value, static fn( $v ): bool => ! is_string( $v ) || ! in_array( $v, $choices, true ) );
				}
				if ( ! $ok ) {
					$errors[] = self::error( $key, YSBlocksyWhitelist::INVALID, '只能是 ' . implode( '／', $choices ) . ( 'content_style' === $key ? '（或 {"desktop":…,"tablet":…,"mobile":…}）' : '' ) . '，或 null（拿掉）' );
					continue;
				}
			}
			if ( YSSecretMasker::holds_mask( $value ) ) {
				$errors[] = self::error( $key, YSBlocksyWhitelist::INVALID, '有遮蔽字串' );
				continue;
			}
			$previous[ $key ] = array_key_exists( $key, $current ) ? $current[ $key ] : null;
			$changed[ $key ]  = $value;
			if ( null === $value ) {
				unset( $new[ $key ] );
			} else {
				$new[ $key ] = $value;
			}
		}
		if ( [] !== $errors ) {
			return YSBlocksyWhitelist::to_error( $errors, '沒有寫入：' );
		}
		return [
			'post'     => $post,
			'previous' => $previous,
			'changed'  => $changed,
			'new'      => $new,
		];
	}

	/* ───────────── 共用 ───────────── */

	/**
	 * 找可以改、發布、丟棄的草稿（YS MCP 建的、draft、changeset_revision 對得上、沒人在自訂器編輯）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function editable( $input ) {
		$uuid  = is_array( $input ) && isset( $input['changeset_uuid'] ) && is_string( $input['changeset_uuid'] ) ? $input['changeset_uuid'] : '';
		$found = YSChangesetStore::find( $uuid );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$ok = YSChangesetStore::check_editable( $found, is_array( $input ) && isset( $input['changeset_revision'] ) && is_string( $input['changeset_revision'] ) ? $input['changeset_revision'] : '' );
		return is_wp_error( $ok ) ? $ok : $found;
	}

	/**
	 * 主題設定草稿每個鍵的差異。
	 *
	 * @param array<string, mixed> $data 草稿內容。
	 * @return array<int, array<string, mixed>>
	 */
	public static function describe_theme( array $data ): array {
		$mods = self::current_mods();
		$out  = [];
		foreach ( $data as $key => $entry ) {
			$id      = self::setting_of_key( (string) $key );
			$value   = is_array( $entry ) ? ( $entry['value'] ?? null ) : null;
			$exists  = array_key_exists( $id, $mods );
			$changes = [];
			YSBlocksyWhitelist::diff( $value, $exists ? $mods[ $id ] : null, '', $changes );
			$out[] = [
				'setting'    => $id,
				'type'       => 'theme_mod',
				'old_source' => $exists ? 'theme_mod' : 'default',
				'changed'    => count( $changes ),
				'changes'    => $changes,
			];
		}
		return $out;
	}

	/**
	 * 主題設定草稿裡站上已經被改過的鍵。
	 *
	 * @param array<string, mixed>  $data 草稿內容。
	 * @param array<string, string> $base 記下的雜湊（設定 ID => 雜湊）。
	 * @return string[]
	 */
	private static function theme_stale_keys( array $data, array $base ): array {
		$mods  = self::current_mods();
		$stale = [];
		foreach ( array_keys( $data ) as $key ) {
			$id = self::setting_of_key( (string) $key );
			if ( ! isset( $base[ $id ] ) || ! hash_equals( (string) $base[ $id ], YSAppearanceState::value_hash( array_key_exists( $id, $mods ), $mods[ $id ] ?? null ) ) ) {
				$stale[] = $id;
			}
		}
		return $stale;
	}

	/**
	 * 現在的 theme_mods（直接讀資料庫，跟 revision 同一個來源）。
	 *
	 * @return array<string, mixed>
	 */
	public static function current_mods(): array {
		$raw  = YSAppearanceState::raw( YSAppearanceState::theme_option() );
		$mods = null === $raw ? [] : maybe_unserialize( $raw );
		return is_array( $mods ) ? $mods : [];
	}

	/**
	 * 草稿的鍵（「主題::設定 ID」）→ 設定 ID。
	 *
	 * @param string $key 鍵。
	 */
	public static function setting_of_key( string $key ): string {
		$pos = strpos( $key, '::' );
		return false === $pos ? $key : substr( $key, $pos + 2 );
	}

	/**
	 * 核准單裡顯示的值。
	 *
	 * @param mixed $value 值。
	 */
	private static function show( $value ): string {
		if ( null === $value ) {
			return '（沒有）';
		}
		if ( is_string( $value ) ) {
			return '"' . ( mb_strlen( $value ) > 200 ? mb_substr( $value, 0, 200 ) . '…' : $value ) . '"';
		}
		$json = (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return mb_strlen( $json ) > 300 ? mb_substr( $json, 0, 300 ) . '…' : $json;
	}

	/**
	 * 一個錯誤。
	 *
	 * @param string $path    路徑。
	 * @param string $kind    種類。
	 * @param string $message 說明。
	 * @return array{path: string, kind: string, message: string}
	 */
	private static function error( string $path, string $kind, string $message ): array {
		return [
			'path'    => $path,
			'kind'    => $kind,
			'message' => $message,
		];
	}
}
