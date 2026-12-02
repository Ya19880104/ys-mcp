<?php
/**
 * GreenShift：站台環境（全域類別 option、斷點、調色盤、版本）與共用小工具
 *
 * 全域類別存在 option gspb_global_settings['global_classes']（每頁即時從 option 組成 greenshift-global-css，不必重產）。
 * 讀取一律從資料庫原值（class-upsert 要拿原值做「比對再寫」），不回傳整個 option（裡面可能有授權碼類欄位）。
 *
 * @package YangSheep\MCP\Tools\GreenShift
 */

namespace YangSheep\MCP\Tools\GreenShift;

use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;

defined( 'ABSPATH' ) || exit;

final class YSGsEnvironment {

	/** 全域類別所在的 option。 */
	public const OPTION = 'gspb_global_settings';

	/** 本頁 local CSS 的 post meta。 */
	public const POST_CSS_META = '_gspb_post_css';

	/** GreenShift 是否可用。 */
	public static function available(): bool {
		return defined( 'GREENSHIFT_DIR_PATH' ) && function_exists( 'gspb_global_assets' );
	}

	/**
	 * 直接從資料庫讀 option 原值（不經快取）。null＝option 不存在。
	 */
	public static function raw_option(): ?string {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null === $value ? null : (string) $value;
	}

	/**
	 * option（陣列；不存在或不是陣列回空陣列）。
	 *
	 * @param string|null $raw 原值（null＝自己讀）。
	 * @return array<string, mixed>
	 */
	public static function settings( ?string $raw = null ): array {
		$raw   = $raw ?? self::raw_option();
		$value = null === $raw ? [] : maybe_unserialize( $raw );
		return is_array( $value ) ? $value : [];
	}

	/**
	 * 全域類別清單（只收有 value 的條目）。
	 *
	 * @param array<string, mixed>|null $settings option（null＝自己讀）。
	 * @return array<int, array<string, mixed>>
	 */
	public static function global_classes( ?array $settings = null ): array {
		$settings = $settings ?? self::settings();
		$classes  = isset( $settings['global_classes'] ) && is_array( $settings['global_classes'] ) ? $settings['global_classes'] : [];
		return array_values( array_filter( $classes, static fn( $c ): bool => is_array( $c ) && isset( $c['value'] ) && is_string( $c['value'] ) && '' !== $c['value'] ) );
	}

	/**
	 * 全域類別名 => 條目。
	 *
	 * @param array<int, array<string, mixed>>|null $classes 清單（null＝自己讀）。
	 * @return array<string, array<string, mixed>>
	 */
	public static function global_map( ?array $classes = null ): array {
		$map = [];
		foreach ( $classes ?? self::global_classes() as $entry ) {
			if ( ! isset( $map[ $entry['value'] ] ) ) {
				$map[ $entry['value'] ] = $entry;
			}
		}
		return $map;
	}

	/**
	 * 整個 global_classes 的雜湊（classes-list 回傳、class-upsert 比對）。
	 *
	 * @param array<string, mixed>|null $settings option。
	 */
	public static function classes_hash( ?array $settings = null ): string {
		$settings = $settings ?? self::settings();
		$classes  = isset( $settings['global_classes'] ) && is_array( $settings['global_classes'] ) ? $settings['global_classes'] : [];
		return md5( serialize( $classes ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- 只用來算雜湊
	}

	/**
	 * 單一條目的雜湊。
	 *
	 * @param array<string, mixed> $entry 條目。
	 */
	public static function entry_hash( array $entry ): string {
		return md5( serialize( $entry ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- 只用來算雜湊
	}

	/**
	 * 站台斷點（GreenShift 計算結果）。
	 *
	 * @return array<string, float|int>
	 */
	public static function breakpoints(): array {
		if ( function_exists( 'gspb_get_breakpoints' ) ) {
			$bp = gspb_get_breakpoints();
			if ( is_array( $bp ) ) {
				return $bp;
			}
		}
		return [
			'mobile'       => 576,
			'mobile_down'  => 575.98,
			'tablet'       => 768,
			'tablet_down'  => 767.98,
			'desktop'      => 992,
			'desktop_down' => 991.98,
		];
	}

	/**
	 * max-width 值 => styleAttributes 陣列位置（1＝平板以下、2＝橫式手機以下、3＝手機）。
	 * GreenShift 預設值與站台值都收（輸出時 gspb_get_final_css() 會把預設值換成站台值）。
	 *
	 * @return array<string, int>
	 */
	public static function slot_map(): array {
		$map = YSGsCssParser::DEFAULT_SLOTS;
		$bp  = self::breakpoints();
		$fmt = static fn( $v ): string => rtrim( rtrim( number_format( (float) $v, 2, '.', '' ), '0' ), '.' ) . 'px';
		$map[ $fmt( $bp['desktop_down'] ?? 991.98 ) ] = 1;
		if ( ( $bp['tablet_down'] ?? 0 ) !== ( $bp['mobile_down'] ?? 1 ) ) {
			$map[ $fmt( $bp['tablet_down'] ?? 767.98 ) ] = 2;
		}
		$map[ $fmt( $bp['mobile_down'] ?? 575.98 ) ] = 3;
		return $map;
	}

	/**
	 * Blocksy 調色盤 [N => #hex]（theme_mod 設定值；不是 Blocksy 回空陣列）。
	 *
	 * @return array<int, string>
	 */
	public static function palette(): array {
		if ( 'blocksy' !== get_template() ) {
			return [];
		}
		$mod = get_theme_mod( 'colorPalette' );
		$out = [];
		if ( is_array( $mod ) ) {
			foreach ( $mod as $key => $item ) {
				if ( preg_match( '/^color(\d+)$/', (string) $key, $m ) && is_array( $item ) && isset( $item['color'] ) && is_string( $item['color'] ) && preg_match( '/^#[0-9a-fA-F]{3,8}$/', $item['color'] ) ) {
					$out[ (int) $m[1] ] = $item['color'];
				}
			}
		}
		ksort( $out );
		return $out;
	}

	/** 付費改名版（gl-page-builder／greenlight）。 */
	public static function edition(): string {
		foreach ( (array) get_option( 'active_plugins', [] ) as $plugin ) {
			$dir = strtolower( (string) strtok( (string) $plugin, '/' ) );
			if ( 0 === strpos( $dir, 'gl-page-builder' ) || 0 === strpos( $dir, 'greenlight' ) ) {
				return 'gl-page-builder';
			}
		}
		return 'free';
	}

	/** GreenShift 版本。 */
	public static function version(): string {
		if ( defined( 'GREENSHIFT_VERSION' ) ) {
			return (string) GREENSHIFT_VERSION;
		}
		if ( defined( 'GREENSHIFT_DIR_PATH' ) && function_exists( 'get_file_data' ) ) {
			$data = get_file_data( GREENSHIFT_DIR_PATH . 'plugin.php', [ 'Version' => 'Version' ] );
			return (string) ( $data['Version'] ?? '' );
		}
		return '';
	}

	/**
	 * 違規寫法的處理模式：strict（拒收，預設）或 warn（只警告）。
	 */
	public static function validator_mode(): string {
		/**
		 * GreenShift 寫入工具遇到 inline style 類寫法時：strict＝拒收、warn＝只警告。
		 * <script>、customJs、事件屬性等一律拒收，不受這個設定影響。
		 *
		 * @param string $mode strict 或 warn。
		 */
		$mode = (string) apply_filters( 'ys_mcp_greenshift_validator_mode', 'strict' );
		return 'warn' === $mode ? 'warn' : 'strict';
	}

	/**
	 * 模組用註冊點 ys_mcp_register 宣告的樣式類別（0.3.0-beta.4，YSModuleRegistrations::style_classes()）：類別名 => 宣告。
	 * 樣式在模組自己的 CSS（不在 GreenShift 全域設定裡）：可以在 className 引用，不能用 class-upsert 建立或修改同名的全域類別。
	 * 模組資訊讀不到時（例外）當作沒有，不影響其他 GreenShift 工具。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function module_classes(): array {
		try {
			return YSModuleRegistrations::style_classes();
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/**
	 * 模組宣告的類別名與修飾類別名 => 模組代稱（0.3.0-beta.4）。
	 *
	 * @param bool $all true＝連不在模組清單的註冊也算（class-upsert 撞名保護用）。
	 * @return array<string, string>
	 */
	public static function module_class_names( bool $all = false ): array {
		try {
			return YSModuleRegistrations::style_class_names( $all );
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/**
	 * 偵測到的模組前台 .css 用到的類別選擇器 => 模組名稱（0.3.0-beta.9，YSModuleRegistrations::front_css_classes()；
	 * local 類別撞名警告用，有快取）。讀不到時（例外）當作沒有。
	 *
	 * @return array<string, string>
	 */
	public static function module_front_classes(): array {
		try {
			return YSModuleRegistrations::front_css_classes();
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/**
	 * 模組前台 .css 用到的類別選擇器 => 模組（代稱、名稱）與檔案（0.4.0-beta.1，YSModuleRegistrations::front_css_class_sources()；
	 * class-upsert 撞名拒收用，有快取）。讀不到時（例外）當作沒有。
	 *
	 * @return array<string, array{slug: string, module: string, file: string}>
	 */
	public static function module_front_class_sources(): array {
		try {
			return YSModuleRegistrations::front_css_class_sources();
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/**
	 * 模組的保留前綴（0.3.0-beta.6，YSModuleRegistrations::reserved_prefixes()）：宣告了 class_prefixes 或 style_classes 的模組，
	 * 它的類別前綴與樣式前綴開頭的類別由模組自己輸出。site-info、classes-list 列出（reserved_prefixes）。
	 * 被黑名單或 ys_mcp_modules 排除的模組也列（active: false；它的 CSS 照樣在前台）。模組資訊讀不到時（例外）當作沒有。
	 *
	 * @return array<int, array{module: string, module_name: string, prefixes: string[], active: bool}>
	 */
	public static function reserved_prefixes(): array {
		try {
			return array_values( YSModuleRegistrations::reserved_prefixes() );
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/**
	 * 保留前綴 => 哪個模組（0.3.0-beta.6；寫入工具與驗證的 ctx reserved_prefixes 用）。同一個前綴先註冊的模組優先。
	 *
	 * @return array<string, array{module: string, module_name: string}>
	 */
	public static function reserved_prefix_map(): array {
		$out = [];
		foreach ( self::reserved_prefixes() as $row ) {
			foreach ( (array) $row['prefixes'] as $prefix ) {
				$out += [
					(string) $prefix => [
						'module'      => (string) $row['module'],
						'module_name' => (string) $row['module_name'],
					],
				];
			}
		}
		return $out;
	}

	/**
	 * 類別名用了哪個模組的保留前綴（0.3.0-beta.6）：名稱以保留前綴開頭就算，取最長（最具體）的相符者。
	 *
	 * @param string                                                  $name 類別名。
	 * @param array<string, array{module: string, module_name: string}>|null $map  reserved_prefix_map()；不給＝現算。
	 * @return array{prefix: string, module: string, module_name: string}|null 沒有回 null。
	 */
	public static function reserved_prefix_for( string $name, ?array $map = null ): ?array {
		$map  = $map ?? self::reserved_prefix_map();
		$best = null;
		foreach ( $map as $prefix => $owner ) {
			$prefix = (string) $prefix;
			if ( '' === $prefix || 0 !== strpos( $name, $prefix ) || ( null !== $best && strlen( $prefix ) <= strlen( $best['prefix'] ) ) ) {
				continue;
			}
			$best = [
				'prefix'      => $prefix,
				'module'      => (string) ( $owner['module'] ?? '' ),
				'module_name' => (string) ( $owner['module_name'] ?? '' ),
			];
		}
		return $best;
	}

	/**
	 * 訊息裡怎麼稱呼一個模組（0.3.0-beta.6）：名稱（代稱）；沒有名稱或名稱就是代稱時只寫代稱。
	 *
	 * @param array{module?: string, module_name?: string} $owner reserved_prefix_for() 的結果。
	 */
	public static function module_label( array $owner ): string {
		$slug = (string) ( $owner['module'] ?? '' );
		$name = (string) ( $owner['module_name'] ?? '' );
		return '' === $name || $name === $slug ? $slug : $name . '（' . $slug . '）';
	}

	/**
	 * 這個全域類別名是不是 class-upsert 管的（0.3.0-beta.7）：以 upsert 前綴（class_prefixes()，預設 ys-）開頭。
	 *
	 * @param string        $value    類別名。
	 * @param string[]|null $prefixes class_prefixes()；不給＝現算。
	 */
	public static function is_managed_value( string $value, ?array $prefixes = null ): bool {
		foreach ( $prefixes ?? self::class_prefixes() as $prefix ) {
			if ( '' !== (string) $prefix && 0 === strpos( $value, (string) $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * class-upsert 管的全域類別（0.3.0-beta.7；classes-list 的 source=global）：有 value、以 upsert 前綴開頭。
	 *
	 * @param array<string, mixed>|null $settings option（null＝自己讀）。
	 * @return array<int, array<string, mixed>>
	 */
	public static function managed_classes( ?array $settings = null ): array {
		$prefixes = self::class_prefixes();
		return array_values( array_filter( self::global_classes( $settings ), static fn( array $c ): bool => self::is_managed_value( (string) $c['value'], $prefixes ) ) );
	}

	/**
	 * 舊式全域類別（0.3.0-beta.7；classes-list 的 source=global_legacy）：gspb_global_settings['global_classes'] 裡 class-upsert 不管的條目——
	 * 名稱不是 upsert 前綴開頭（例 GreenShift 介面或早期建置建的 acme-scope），或沒有 value、只有 CSS。
	 * GreenShift 13.2.4 前台（init.php gspb_global_assets，沒開 enable_head_inline 時）把每個條目的 css 與 selectors[].css 全部串進
	 * greenshift-global-css，不看 value；開了 enable_head_inline 時（helper.php）只輸出區塊 className 用到的（照 value 比對）。
	 * names：value 加上 CSS 裡每條規則的主類別（YSGsCssParser::classes_in_css）。conflicts：名稱是模組宣告的類別（module_class）
	 * 或以模組的保留前綴開頭（reserved_prefix）；被黑名單或 ys_mcp_modules 排除的模組也算（它的 CSS 照樣在前台）。
	 *
	 * @param array<string, mixed>|null $settings option（null＝自己讀）。
	 * @return array<int, array{entry: array<string, mixed>, value: ?string, names: string[], css: string, conflicts: array<int, array<string, string>>}>
	 */
	public static function legacy_classes( ?array $settings = null ): array {
		$settings = $settings ?? self::settings();
		$classes  = isset( $settings['global_classes'] ) && is_array( $settings['global_classes'] ) ? $settings['global_classes'] : [];
		$prefixes = self::class_prefixes();
		$rows     = [];
		$ctx      = null;
		foreach ( $classes as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$row = self::entry_names( $entry );
			if ( null !== $row['value'] && self::is_managed_value( $row['value'], $prefixes ) ) {
				continue;
			}
			if ( null === $row['value'] && '' === trim( $row['css'] ) ) {
				continue; // 沒有名稱也沒有 CSS：GreenShift 不會輸出任何東西。
			}
			$rows[] = [ 'entry' => $entry ] + $row + [ 'conflicts' => self::name_conflicts( $row['names'], $ctx ) ];
		}
		return $rows;
	}

	/**
	 * class-upsert 管的全域類別（source=global）跟模組撞名的情形（0.3.0-beta.8）：同 legacy_classes() 的 names 與 conflicts。
	 * 例：ys- 開頭的全域類別，名稱或 CSS 裡的類別剛好是模組宣告的類別或模組的保留前綴（模組後來才裝、或改了宣告）。
	 *
	 * @param array<string, mixed>|null $settings option（null＝自己讀）。
	 * @return array<int, array{entry: array<string, mixed>, value: ?string, names: string[], css: string, conflicts: array<int, array<string, string>>}>
	 */
	public static function managed_rows( ?array $settings = null ): array {
		$rows = [];
		$ctx  = null;
		foreach ( self::managed_classes( $settings ) as $entry ) {
			$row    = self::entry_names( $entry );
			$rows[] = [ 'entry' => $entry ] + $row + [ 'conflicts' => self::name_conflicts( $row['names'], $ctx ) ];
		}
		return $rows;
	}

	/**
	 * 一個全域類別條目輸出的名稱：value 加上 CSS（含 selectors[].css）裡每條規則的主類別（YSGsCssParser::classes_in_css）。
	 *
	 * @param array<string, mixed> $entry 條目。
	 * @return array{value: ?string, names: string[], css: string}
	 */
	public static function entry_names( array $entry ): array {
		$value = isset( $entry['value'] ) && is_string( $entry['value'] ) && '' !== $entry['value'] ? $entry['value'] : null;
		$css   = is_string( $entry['css'] ?? null ) ? $entry['css'] : '';
		foreach ( (array) ( $entry['selectors'] ?? [] ) as $selector ) {
			$css .= is_array( $selector ) && is_string( $selector['css'] ?? null ) ? $selector['css'] : '';
		}
		$names = null !== $value ? [ $value ] : [];
		foreach ( array_keys( YSGsCssParser::classes_in_css( $css ) ) as $name ) {
			$names[] = (string) $name;
		}
		return [
			'value' => $value,
			'names' => array_values( array_unique( $names ) ),
			'css'   => $css,
		];
	}

	/**
	 * 名稱跟模組撞的地方：模組宣告的類別（module_class）或以模組的保留前綴開頭（reserved_prefix）；
	 * 被黑名單或 ys_mcp_modules 排除的模組也算（它的 CSS 照樣在前台）。
	 *
	 * @param string[]                  $names 名稱。
	 * @param array<string, mixed>|null $ctx   同一輪共用的模組資料（第一次呼叫時填）。
	 * @return array<int, array<string, string>>
	 */
	public static function name_conflicts( array $names, ?array &$ctx = null ): array {
		if ( null === $ctx ) {
			$labels = [];
			foreach ( self::reserved_prefixes() as $row ) {
				$labels[ (string) $row['module'] ] = (string) $row['module_name'];
			}
			$ctx = [
				'owners' => self::module_class_names( true ),
				'map'    => self::reserved_prefix_map(),
				'labels' => $labels,
			];
		}
		$conflicts = [];
		foreach ( $names as $name ) {
			$name = (string) $name;
			if ( isset( $ctx['owners'][ $name ] ) ) {
				$slug        = (string) $ctx['owners'][ $name ];
				$conflicts[] = [
					'class'       => $name,
					'reason'      => 'module_class',
					'module'      => $slug,
					'module_name' => (string) ( $ctx['labels'][ $slug ] ?? $slug ),
				];
				continue;
			}
			$owner = self::reserved_prefix_for( $name, $ctx['map'] );
			if ( null !== $owner ) {
				$conflicts[] = [
					'class'       => $name,
					'reason'      => 'reserved_prefix',
					'module'      => $owner['module'],
					'module_name' => $owner['module_name'],
					'prefix'      => $owner['prefix'],
				];
			}
		}
		return $conflicts;
	}

	/**
	 * class-upsert 允許的全域類別名前綴。
	 *
	 * @return string[]
	 */
	public static function class_prefixes(): array {
		/**
		 * greenshift-class-upsert 允許的全域類別名前綴（預設只有 ys-）。
		 *
		 * @param string[] $prefixes 前綴。
		 */
		$prefixes = (array) apply_filters( 'ys_mcp_greenshift_class_prefixes', [ 'ys-' ] );
		return array_values( array_filter( $prefixes, static fn( $p ): bool => is_string( $p ) && 1 === preg_match( '/^[a-z][a-z0-9-]*$/', $p ) ) );
	}

	/**
	 * 本頁 local 類別定義（從區塊的 dynamicGClasses 收集；同名取第一個）。
	 *
	 * @param array<int, array<string, mixed>> $tree 區塊樹。
	 * @return array<string, array<string, mixed>> 類別名 => dGC 條目。
	 */
	public static function local_definitions( array $tree ): array {
		$out = [];
		foreach ( YSGsBlockText::flatten( $tree ) as $node ) {
			$dgc = $node['attrs']['dynamicGClasses'] ?? null;
			if ( ! is_array( $dgc ) ) {
				continue;
			}
			foreach ( $dgc as $entry ) {
				if ( is_array( $entry ) && 'local' === ( $entry['type'] ?? '' ) && isset( $entry['value'] ) && is_string( $entry['value'] ) && ! isset( $out[ $entry['value'] ] ) ) {
					$out[ $entry['value'] ] = $entry;
				}
			}
		}
		return $out;
	}

	/**
	 * className 的類別清單。
	 *
	 * @param array<string, mixed> $attrs 區塊屬性。
	 * @return string[]
	 */
	public static function class_tokens( array $attrs ): array {
		if ( ! isset( $attrs['className'] ) || ! is_string( $attrs['className'] ) ) {
			return [];
		}
		return array_values( array_filter( preg_split( '/\s+/', trim( $attrs['className'] ) ) ?: [], 'strlen' ) );
	}

	/**
	 * 產生 local 類別的 dGC 條目。
	 *
	 * @param string $name        類別名。
	 * @param string $css         CSS（.name 開頭）。
	 * @param string $extra       extra_css（{CURRENT}）。
	 * @param string $original_id 第一個使用它的區塊 id。
	 * @param string $tag         標籤。
	 * @return array<string, mixed>
	 */
	public static function local_entry( string $name, string $css, string $extra, string $original_id, string $tag ): array {
		$built = YSGsCssParser::rebuild_entry( $name, $css, self::slot_map() );
		$sa    = $built['style_attributes'];
		if ( '' !== trim( $extra ) ) {
			$sa['customCSS_Extra'] = ( $sa['customCSS_Extra'] ?? '' ) . $extra;
		}
		return [
			'value'         => $name,
			'type'          => 'local',
			'label'         => $name,
			'localed'       => false,
			'css'           => YSGsCssParser::main_css( $name, $css ) . YSGsCssParser::render_extra( $extra, $name ),
			'attributes'    => [ 'styleAttributes' => (object) $sa ],
			'originalID'    => $original_id,
			'originalBlock' => 'greenshift-blocks/element',
			'tag'           => '' !== $tag ? $tag : 'div',
			'selectors'     => $built['selectors'],
		];
	}

	/**
	 * 區塊的 dGC 正規化：全域類別複製 option 條目；local 類別用給的定義；其他（含 AI 自己帶的）一律拿掉。
	 * 回傳新屬性與警告。
	 *
	 * @param array<string, mixed>                $attrs   區塊屬性。
	 * @param array<string, array<string, mixed>> $globals 全域類別 map。
	 * @param array<string, array<string, mixed>> $locals  local 類別 map。
	 * @param string                              $path    區塊路徑（警告用）。
	 * @return array{attrs: array<string, mixed>, warnings: array<int, array<string, string>>}
	 */
	public static function normalize_dgc( array $attrs, array $globals, array $locals, string $path ): array {
		$warnings = [];
		$entries  = [];
		$given    = [];
		if ( isset( $attrs['dynamicGClasses'] ) && is_array( $attrs['dynamicGClasses'] ) ) {
			foreach ( $attrs['dynamicGClasses'] as $entry ) {
				if ( is_array( $entry ) && isset( $entry['value'] ) ) {
					$given[ (string) $entry['value'] ] = $entry;
				}
			}
		}
		foreach ( self::class_tokens( $attrs ) as $token ) {
			if ( isset( $globals[ $token ] ) ) {
				if ( isset( $given[ $token ] ) && ( $given[ $token ]['css'] ?? null ) !== ( $globals[ $token ]['css'] ?? null ) ) {
					$warnings[] = [
						'code'    => 'dgc_replaced',
						'path'    => $path,
						'message' => '區塊 ' . $path . '：' . $token . ' 的 dynamicGClasses 與站上全域類別不同，已改用站上的定義。',
					];
				}
				$entries[] = $globals[ $token ];
			} elseif ( isset( $locals[ $token ] ) ) {
				$entries[] = $locals[ $token ];
			}
		}
		foreach ( array_keys( $given ) as $value ) {
			if ( ! isset( $globals[ $value ] ) && ! isset( $locals[ $value ] ) ) {
				$warnings[] = [
					'code'    => 'dgc_dropped',
					'path'    => $path,
					'message' => '區塊 ' . $path . '：dynamicGClasses 裡的 ' . $value . ' 不是全域類別也沒有 local 定義，已拿掉；local 樣式請用 local_css 送。',
				];
			}
		}
		if ( [] !== $entries ) {
			$attrs['dynamicGClasses'] = $entries;
		} else {
			unset( $attrs['dynamicGClasses'] );
		}
		return [
			'attrs'    => $attrs,
			'warnings' => $warnings,
		];
	}

	/**
	 * 解析輸入的 post_id（存在、不是修訂版或自動草稿、有編輯畫面的類型）。
	 *
	 * @param mixed $input 輸入。
	 * @return \WP_Post|\WP_Error
	 */
	public static function resolve_post( $input ) {
		$id   = is_array( $input ) && isset( $input['post_id'] ) && is_numeric( $input['post_id'] ) ? (int) $input['post_id'] : 0;
		$post = $id > 0 ? get_post( $id ) : null;
		$type = $post instanceof \WP_Post ? get_post_type_object( $post->post_type ) : null;
		if ( ! $post instanceof \WP_Post || ! $type instanceof \WP_Post_Type || ! $type->show_ui || in_array( $post->post_type, [ 'revision', 'attachment', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request' ], true ) || 'auto-draft' === $post->post_status || \YangSheep\MCP\Tools\Core\YSPostTools::is_restricted_type( $post->post_type ) ) {
			return new \WP_Error( 'ys_mcp_post_not_found', '找不到這篇內容（#' . $id . '）或它不能用 GreenShift 工具編輯。' );
		}
		return $post;
	}

	/**
	 * 誰正在編輯器開著這篇（自己以外）；沒有回空字串。
	 *
	 * @param int $post_id 文章 ID。
	 */
	public static function locked_by( int $post_id ): string {
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$user_id = wp_check_post_lock( $post_id );
		if ( ! $user_id ) {
			return '';
		}
		$user = get_userdata( (int) $user_id );
		return $user instanceof \WP_User ? (string) $user->display_name : '#' . (int) $user_id;
	}
}
