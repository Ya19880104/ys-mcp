<?php
/**
 * content 工具包：結構化內容（0.3.0-beta.1）
 *
 * 只在有外掛（或 YS MCP 內附的轉接器）用 filter ys_mcp_content_models 宣告內容模型時註冊。
 * 給「把頁面內容存成 post meta 裡一串區塊」的建構器用（例：ys-product-builder 的 _ys_pb_blocks）：
 * - content-models-list：有哪些模型、哪些區塊型別、每個型別有哪些欄位（唯讀）
 * - content-get：讀一篇的區塊（uid、型別、data、style、文字摘要）與 content_hash（唯讀，跟 post-get 一樣要這篇的 edit_post）
 * - content-update：用 ops 改區塊（update／insert／move／delete），要 expected_hash；已發佈的文章任何改動、或有 delete，一律要核准
 * - content-restore：用寫前備份還原（一定要指定 backup_id），一律要核准
 * 契約與流程見 docs/content-model.md；工具細節見 YSContentTools。
 *
 * @package YangSheep\MCP\Tools\Content
 */

namespace YangSheep\MCP\Tools\Content;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSAbstractPack;

defined( 'ABSPATH' ) || exit;

final class YSContentPack extends YSAbstractPack {

	public function slug(): string {
		return 'content';
	}

	public function label(): string {
		return '結構化內容';
	}

	public function description(): string {
		return '結構化內容（區塊存在 post meta 的建構器，例如 ys-product-builder）：讀模型與欄位、讀一篇的區塊、用操作清單改區塊、從備份還原。';
	}

	/** 有可以用的內容模型（外掛或內附轉接器宣告的）。 */
	public function dependency(): bool {
		return YSContentModels::any();
	}

	public function guides(): array {
		return [ 'content' ];
	}

	public function guide_meta(): array {
		return [
			'content' => [ '結構化內容怎麼改', '區塊存在 post meta 的建構器（例：ys-product-builder）：先讀模型與 schema、用 uid 指區塊、ops 的寫法、核准與還原。' ],
		];
	}

	/**
	 * 這個站有哪些模型（接在 guides/content.md 後面）。
	 *
	 * @param string $slug 指引代稱。
	 */
	public function dynamic_guide( string $slug ): ?string {
		if ( 'content' !== $slug ) {
			return null;
		}
		$lines = [ '## 這個站的內容模型', '' ];
		foreach ( YSContentModels::all() as $model ) {
			if ( [] === $model['post_types'] ) {
				continue;
			}
			$types   = YSContentModels::types( $model );
			$lines[] = '- **' . $model['slug'] . '**（' . $model['label'] . '）：文章類型 ' . implode( '、', $model['post_types'] ) . '，meta `' . $model['meta_key'] . '`（' . $model['format'] . '），'
				. count( $types ) . ' 種區塊：' . implode( '、', array_keys( $types ) ) . '。'
				. ( '' === (string) $model['keys']['id'] ? '不存區塊 ID（uid 依內容推導，改過就會變）。' : '' );
		}
		if ( 2 === count( $lines ) ) {
			$lines[] = '（目前沒有可用的模型。）';
		}
		return implode( "\n", $lines ) . "\n";
	}

	public function abilities(): array {
		$target = [
			'post_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => '文章 ID（類型要有宣告內容模型）。' ],
			'model'   => [ 'type' => 'string', 'maxLength' => 40, 'description' => '模型代稱；這個類型只有一個模型時可以不給。' ],
		];
		$hash   = [ 'type' => 'string', 'pattern' => '^[a-f0-9]{32}$', 'description' => 'content-get 回傳的 content_hash（樂觀鎖）。' ];
		return [
			'models-list' => [
				'label'        => '列出結構化內容模型',
				'description'  => '列出這個站宣告的結構化內容模型：哪些文章類型、存在哪個 meta、有哪些區塊型別，以及每個型別可以改的欄位與型別（text、richtext、url、image_id、int、bool、select、list、object、map）。改區塊前先看這裡；只收 schema 宣告過的欄位。compact=true 只列欄位名稱。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'model'   => [ 'type' => 'string', 'maxLength' => 40, 'description' => '只看這個模型。' ],
						'type'    => [ 'type' => 'string', 'maxLength' => 64, 'description' => '只看這個區塊型別的完整欄位。' ],
						'compact' => [ 'type' => 'boolean', 'default' => false, 'description' => 'true＝只列欄位名稱（看全貌用）。' ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSContentTools::class, 'models_list' ],
				'permission'   => [ YSContentTools::class, 'can_list' ],
			],
			'get'         => [
				'label'        => '讀取一篇的結構化內容',
				'description'  => '讀一篇的區塊：每塊的 index、uid（之後 content-update 用來指這塊）、型別、data、style、文字摘要，以及 content_hash（改的時候當 expected_hash）。summary=true 只回摘要（區塊很多時先看全貌）；uids 只回指定的區塊。也會附上唯讀的附帶欄位（例：商品卡片）與最近的備份。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => $target + [
						'uids'    => [
							'type'        => 'array',
							'items'       => [ 'type' => 'string', 'maxLength' => 80 ],
							'maxItems'    => YSContentTools::MAX_UIDS,
							'description' => '只回這些 uid 的區塊。',
						],
						'summary' => [ 'type' => 'boolean', 'default' => false, 'description' => 'true＝不回 data／style，只回型別與文字摘要。' ],
					],
					'required'             => [ 'post_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSContentTools::class, 'get' ],
				'permission'   => [ YSContentTools::class, 'can_read' ],
			],
			'update'      => [
				'label'         => '修改一篇的結構化內容',
				'description'   => '用操作清單改區塊，依序套用：update（uid＋data／style，只改給的欄位；值給 null＝刪掉這個欄位；清單要整份給）、insert（type＋data／style，沒給的欄位用預設值；位置用 position、after_uid 或 before_uid，不給＝最後）、move（uid＋位置）、delete（uid）。uid 一律指 content-get 讀到的區塊。未宣告的欄位、型別不符一律拒收。寫入前存備份（content-restore 可還原），寫入後讀回比對並清這頁的快取。已發佈的文章任何改動、或有 delete，一律要核准。',
				'risk'          => YSAbilityPolicy::RISK_WRITE,
				'capability'    => 'edit_posts',
				'input_schema'  => [
					'type'                 => 'object',
					'properties'           => $target + [
						'expected_hash' => $hash,
						'ops'           => [
							'type'     => 'array',
							'minItems' => 1,
							'maxItems' => YSContentOps::MAX_OPS,
							'items'    => [
								'type'                 => 'object',
								'properties'           => [
									'op'         => [ 'type' => 'string', 'enum' => YSContentOps::KINDS ],
									'uid'        => [ 'type' => 'string', 'maxLength' => 80, 'description' => 'update、move、delete：要改的區塊。' ],
									'type'       => [ 'type' => 'string', 'maxLength' => 64, 'description' => 'insert：區塊型別。' ],
									'data'       => [ 'type' => 'object', 'description' => 'update、insert：內容欄位。' ],
									'style'      => [ 'type' => 'object', 'description' => 'update、insert：樣式欄位。' ],
									'position'   => [ 'type' => 'integer', 'minimum' => 0, 'description' => 'insert、move：放在第幾個位置（0＝最前面）。' ],
									'after_uid'  => [ 'type' => 'string', 'maxLength' => 80, 'description' => 'insert、move：放在這塊後面。' ],
									'before_uid' => [ 'type' => 'string', 'maxLength' => 80, 'description' => 'insert、move：放在這塊前面。' ],
								],
								'required'             => [ 'op' ],
								'additionalProperties' => false,
							],
						],
					],
					'required'             => [ 'post_id', 'expected_hash', 'ops' ],
					'additionalProperties' => false,
				],
				'execute'       => [ YSContentTools::class, 'update' ],
				'permission'    => [ YSContentTools::class, 'can_edit' ],
				'validate'      => [ YSContentTools::class, 'validate_update' ],
				'preview'       => [ YSContentTools::class, 'preview_update' ],
				'approval_when' => [ YSContentTools::class, 'update_approval_when' ],
			],
			'restore'     => [
				'label'         => '從備份還原結構化內容',
				'description'   => '把一篇的區塊還原成 content-update／content-restore 寫入前存的備份。backup_id 一定要給（content-get 的 backups 列出可用的，第一筆是最新的；核准單綁定確切的那份備份）。還原前會先把目前的內容再存一份備份。一律要核准。',
				'risk'          => YSAbilityPolicy::RISK_WRITE,
				'capability'    => 'edit_posts',
				'input_schema'  => [
					'type'                 => 'object',
					'properties'           => $target + [
						'expected_hash' => $hash,
						'backup_id'     => [ 'type' => 'integer', 'minimum' => 1, 'description' => '要還原的備份編號（必填；content-get 的 backups[].backup_id）。' ],
					],
					'required'             => [ 'post_id', 'expected_hash', 'backup_id' ],
					'additionalProperties' => false,
				],
				'execute'       => [ YSContentTools::class, 'restore' ],
				'permission'    => [ YSContentTools::class, 'can_edit' ],
				'validate'      => [ YSContentTools::class, 'validate_restore' ],
				'preview'       => [ YSContentTools::class, 'preview_restore' ],
				'approval_when' => [ YSContentTools::class, 'restore_approval_when' ],
			],
		];
	}
}
