<?php
/**
 * SKILLS 工具：skills-list、skill-get（0.3.0-beta.1，core 包、唯讀）
 *
 * 和其他 core 工具一樣走授權、存取政策、稽核（YSToolCaller）；能力只要 read。
 * 列表讀索引（比對檔案指紋，有改就重建）；全文在 skill-get 時重新讀檔、去私用區字元、遮蔽像金鑰的字串。
 *
 * @package YangSheep\MCP\Tools\Skills
 */

namespace YangSheep\MCP\Tools\Skills;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSSkillTools {

	/** skill-get 的 ability 名稱（initialize 與 related_skills 看這個授權）。 */
	public const GET_ABILITY = 'ys-mcp/skill-get';

	/** skills-list 的 ability 名稱。 */
	public const LIST_ABILITY = 'ys-mcp/skills-list';

	/** skills-list 最多回幾個 skill、幾個範例、幾個錯誤。 */
	public const LIST_MAX = 200;

	/**
	 * 工具定義（併進 core 包）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$layer = [
			'type'        => 'string',
			'enum'        => array_keys( YSSkillRepository::LAYERS ),
			'description' => 'site（站台：wp-content/ys-mcp-skills/）、module（外掛或主題的 ys-mcp-skills/）、shared（YS MCP 內附指引）。',
		];
		return [
			'skills-list' => [
				'label'        => '列出站方提供的說明（SKILLS）',
				'description'  => '列出這個網站寫給 AI 的說明檔（SKILLS）：站台層 wp-content/ys-mcp-skills/、各外掛與主題的 ys-mcp-skills/、YS MCP 內附的指引。同名時站台＞模組＞共用，被蓋掉的版本標 shadowed。可用 block、post_type、pack、layer 篩選（同時給＝都要符合）。回傳 name、description、layer、source、applies_to、shadowed，另附區塊範例清單（examples，不含標記，用 module-block-example 取）與檔案錯誤（errors）。全文用 skill-get 讀。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'read',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'block'     => [ 'type' => 'string', 'maxLength' => 191, 'description' => '只列 applies_to.blocks 對得上這個區塊的（例 ys-acme/hero；core 區塊寫 core/paragraph）。' ],
						'post_type' => [ 'type' => 'string', 'maxLength' => 20, 'description' => '只列 applies_to.post_types 含這個類型的（例 page）。' ],
						'pack'      => [ 'type' => 'string', 'maxLength' => 40, 'description' => '只列 applies_to.packs 含這個 YS MCP 工具包的（例 greenshift、blocksy、module）。' ],
						'layer'     => $layer,
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ self::class, 'list_skills' ],
				'permission'   => [ self::class, 'can_read' ],
			],
			'skill-get'   => [
				'label'        => '讀取一份站方說明（SKILL）全文',
				'description'  => '依 name 讀一份 SKILL 的全文（Markdown）。預設讀採用中的版本；給 layer 讀那一層的版本（可讀被別層蓋掉的）。回傳 name、layer、source、size、content（私用區字元已去掉、像金鑰的字串已遮蔽）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'read',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'name'  => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'skill 名稱（skills-list 的 name）。' ],
						'layer' => $layer,
					],
					'required'             => [ 'name' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'get_skill' ],
				'permission'   => [ self::class, 'can_read' ],
			],
		];
	}

	/**
	 * 權限：只要 read。
	 *
	 * @param mixed $input 輸入（不使用）。
	 * @return true|\WP_Error
	 */
	public static function can_read( $input = null ) {
		unset( $input );
		return YSPermission::cap( 'read', '讀取站方提供的說明' );
	}

	/**
	 * skills-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_skills( $input = null ) {
		return self::list_from( YSSkillRepository::index( true ), is_array( $input ) ? $input : [] );
	}

	/**
	 * skill-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_skill( $input = null ) {
		return self::get_from( YSSkillRepository::index( true ), is_array( $input ) ? $input : [] );
	}

	/**
	 * skills-list 的輸出（給定索引；自我測試直接呼叫）。
	 *
	 * @param array<string, mixed> $index 索引。
	 * @param array<string, mixed> $input 篩選。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_from( array $index, array $input ) {
		$filters = [];
		foreach ( [ 'block' => '#^[a-z0-9-]+/[a-z0-9-]+$#', 'post_type' => '/^[a-z0-9_-]{1,20}$/', 'pack' => '/^[a-z0-9-]{1,40}$/', 'layer' => '/^(site|module|shared)$/' ] as $key => $pattern ) {
			$value = isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? trim( $input[ $key ] ) : '';
			if ( '' === $value ) {
				continue;
			}
			if ( ! preg_match( $pattern, $value ) ) {
				return new \WP_Error( 'ys_mcp_skill_bad_filter', $key . ' 的格式不對（' . mb_substr( $value, 0, 80 ) . '）。' );
			}
			$filters[ $key ] = $value;
		}
		$skills   = YSSkillRepository::filter( (array) ( $index['skills'] ?? [] ), $filters );
		$examples = [];
		foreach ( (array) ( $index['examples'] ?? [] ) as $example ) {
			if ( ( isset( $filters['layer'] ) && $filters['layer'] !== $example['layer'] ) || ( isset( $filters['block'] ) && $filters['block'] !== $example['block'] ) ) {
				continue;
			}
			$examples[] = YSSkillRepository::public_example( $example );
		}
		$errors = [];
		foreach ( (array) ( $index['errors'] ?? [] ) as $error ) {
			if ( isset( $filters['layer'] ) && $filters['layer'] !== $error['layer'] ) {
				continue;
			}
			$errors[] = $error;
		}
		$total = count( $skills );
		return [
			'filters'  => (object) $filters,
			'total'    => $total,
			'skills'   => array_map( [ YSSkillRepository::class, 'public_row' ], array_slice( $skills, 0, self::LIST_MAX ) ),
			'examples' => array_slice( $examples, 0, self::LIST_MAX ),
			'errors'   => array_slice( $errors, 0, self::LIST_MAX ),
			'note'     => '同名時站台＞模組＞共用；shadowed=true 的版本被 shadowed_by 蓋掉，要讀它給 skill-get 加 layer。'
				. 'examples 是 .json 區塊範例（站上沒有實例時 module-block-example 會先給它們，標 source=skill）。'
				. ( $total > self::LIST_MAX ? '只列前 ' . self::LIST_MAX . ' 個，請加篩選。' : '' ),
		];
	}

	/**
	 * skill-get 的輸出（給定索引；自我測試直接呼叫）。
	 *
	 * @param array<string, mixed> $index 索引。
	 * @param array<string, mixed> $input name、layer。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_from( array $index, array $input ) {
		$name  = isset( $input['name'] ) && is_string( $input['name'] ) ? trim( $input['name'] ) : '';
		$layer = isset( $input['layer'] ) && is_string( $input['layer'] ) ? trim( $input['layer'] ) : '';
		if ( ! preg_match( YSSkillParser::NAME_RE, $name ) ) {
			return new \WP_Error( 'ys_mcp_skill_bad_name', 'name 要是小寫英數與連字號（1～64 字），用 skills-list 查名稱。' );
		}
		if ( '' !== $layer && ! isset( YSSkillRepository::LAYERS[ $layer ] ) ) {
			return new \WP_Error( 'ys_mcp_skill_bad_layer', 'layer 只能是 site、module、shared。' );
		}
		// 沒給 layer：採用中的版本。給了 layer：那一層採用中的版本；那一層全被上層蓋掉時，給那一層自己優先的
		// （根資料夾順序、再依路徑，跟覆蓋規則一樣），不看列表順序（列表依 order 排）。
		$found    = null;
		$fallback = null;
		$names    = [];
		foreach ( (array) ( $index['skills'] ?? [] ) as $skill ) {
			$names[ $skill['name'] ] = true;
			if ( $name !== $skill['name'] || ( '' !== $layer && $layer !== $skill['layer'] ) ) {
				continue;
			}
			if ( empty( $skill['shadowed'] ) ) {
				$found = $found ?? $skill;
			} elseif ( '' !== $layer && ( null === $fallback || ( (int) $skill['rank'] <=> (int) $fallback['rank'] ?: strcmp( (string) $skill['rel'], (string) $fallback['rel'] ) ) < 0 ) ) {
				$fallback = $skill;
			}
		}
		$found = $found ?? $fallback;
		if ( null === $found ) {
			if ( isset( $names[ $name ] ) ) {
				return new \WP_Error( 'ys_mcp_skill_not_found', '「' . $name . '」沒有 ' . $layer . ' 層的版本；用 skills-list 看各層的來源。' );
			}
			$list = array_slice( array_keys( $names ), 0, 30 );
			return new \WP_Error( 'ys_mcp_skill_not_found', '找不到 skill「' . $name . '」。' . ( [] !== $list ? '目前有：' . implode( '、', $list ) . ( count( $names ) > 30 ? '…' : '' ) . '。' : '這個網站目前沒有任何 skill。' ) );
		}
		$anchor = (string) ( $found['anchor'] ?? '' );
		$path   = YSSkillScanner::safe_path( (string) $found['dir'], (string) $found['rel'], $anchor );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$text = YSSkillScanner::read( $path, (string) $found['dir'], $anchor );
		if ( null === $text ) {
			return new \WP_Error( 'ys_mcp_skill_unreadable', '讀不到這個 skill 檔案（可能剛被刪掉或超過 200 KB）。' );
		}
		$parsed = 'shared' === $found['layer']
			? YSSkillParser::parse_guide( (string) $found['name'], $text )
			: YSSkillParser::parse_markdown( $text );
		if ( null === $parsed['skill'] || $parsed['skill']['name'] !== $found['name'] ) {
			return new \WP_Error( 'ys_mcp_skill_changed', '這個 skill 檔案剛改過、現在不合規格或換了名稱；用 skills-list 重新查。' );
		}
		$content = (string) $parsed['body'];
		$out     = YSSkillRepository::public_row( $found );
		unset( $out['order'] );
		return $out + [
			'size'    => strlen( $content ),
			'content' => $content,
		];
	}
}
