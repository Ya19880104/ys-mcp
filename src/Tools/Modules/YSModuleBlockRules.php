<?php
/**
 * 自建模組區塊的加嚴驗證（設計稿 §3.1），給 W1 的 YSBlockTools::validate_attrs() 呼叫
 *
 * - 沒宣告的屬性：W1 是警告；模組區塊改成拒收——除非站上既有內容的同一個區塊已經用過這個屬性鍵
 *   （例如編輯器 JS 外掛加的屬性），那就維持警告。
 * - 陣列屬性裡的物件欄位（0.3.0-beta.7 改寫：陣列項目自創的欄位原本只有警告）：
 *   拿得到子欄位定義時，沒宣告的子欄位一律拒收；定義的來源（聯集）：
 *     block.json 的 items.properties（附型別）、default、example；模組的範本 .json（[名稱, 屬性, 子區塊] 範本）；
 *     註冊點或 ys_mcp_module_profile 的 examples；SKILLS 的 .json 範例；block_docs 裡「屬性[欄位/欄位]」的寫法。
 *   區塊有版型屬性（kind、variant…）時照版型分開：寫的版型有自己的宣告就用那個版型的（加上不分版型的），沒有就用全部版型的聯集。
 *   子欄位型別：items.properties 有寫型別的照型別核；其他照範例的形狀核（文字或數字／清單／物件，null 一律照收）。
 *   只能從站上用法推（上面都沒有）時保留警告，寫明「這個欄位區塊不認得，不會生效」並列出認得的欄位；站上也沒用過就不管。
 *   有定義時，站上用過也照樣拒收（之前寫壞的內容不能變成依據）。
 * - 物件屬性的子鍵（0.3.0-beta.8，例 ys-acme/sec 的 x）：同一套來源與版型規則，block.json 改看屬性自己的 properties
 *   （additionalProperties 是 true 或 schema 時不擋沒宣告的子鍵）、default、example；block_docs 看「屬性.子鍵」的寫法（x.count）。
 *   有定義就拒收沒宣告的子鍵、核子鍵型別與形狀；值是非空清單拒收（應該是物件）；只能看站上用法時給警告；只看第一層子鍵。
 * - 0.4.0-beta.3（巢狀子區塊陣列欄位自創的欄位原本只有警告，例 hero-slide 的 buttons 自創 color）：
 *   - block.json 有 items.properties（物件屬性是 properties）時以 schema 為準：認得的欄位只看 schema，範例裡多寫的不算。
 *   - 沒有 schema 時，巢狀子區塊也收得到定義：SKILLS 的 .json 範例只要標記裡有這個區塊就算（不只 block 欄位是它的），
 *     範例的 kind 只套在 block 欄位就是它的範例；新增 SKILLS .md 的 code fence 裡的區塊標記（資訊字串標反例的不算，FENCE_NEGATIVE）；
 *     同模組各區塊 block.json 的 example.innerBlocks 裡的這個區塊（遞迴）。站上的內容照舊不當定義。
 *   - className 用了模組保留前綴的類別（reserved_class_hits()、class_check()，任何區塊）：
 *     模組有宣告 style_classes 時只收宣告的（含修飾類別），沒宣告的一律拒收；模組前台 CSS 有這個類別不是放行的理由，只改訊息。
 * - 0.4.0-beta.4：
 *   - greenshift-blocks/* 也套同一條保留前綴規則（原本交給 GreenShift 驗證器只警告）；GreenShift 區塊會輸出成 class 的屬性是
 *     className 與 dynamicGClasses 每項的 value（type=data 的是 data 屬性名，不算；block_class_tokens()）。
 *     GreenShift 全域類別或本頁 local 類別裡有這個名稱不是放行的理由（0.3.0-beta.6 起 class-upsert、local CSS 已經不能建保留前綴開頭的
 *     類別，站上剩下的是更早建的舊全域類別或手寫的），訊息寫明是 GreenShift 全域類別。
 *   - 非 GreenShift 區塊的 className 用了模組前台 CSS 裡的類別、但不在任何保留前綴底下、也不是那個模組宣告的 style_classes：
 *     警告（front_hits()，不拒收；原本手寫模組前台的類別沒有任何提示）。WordPress、主題、GreenShift 自己的類別不看。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

use YangSheep\MCP\Tools\GreenShift\YSGsBlockText;
use YangSheep\MCP\Tools\GreenShift\YSGsEnvironment;
use YangSheep\MCP\Tools\Skills\YSSkillParser;
use YangSheep\MCP\Tools\Skills\YSSkillRepository;
use YangSheep\MCP\Tools\Skills\YSSkillScanner;

defined( 'ABSPATH' ) || exit;

final class YSModuleBlockRules {

	/** 拒收與警告共用的一句話（0.3.0-beta.7；文件與測試照這句找。1.8.0 起訊息整句翻譯，改這句要一起改下面的訊息）。 */
	public const ITEM_PHRASE = '這個欄位區塊不認得，不會生效';

	/** 0.4.0-beta.3：className 用了模組保留前綴的錯誤，在錯誤 data.details 的 rule。 */
	public const CLASS_RULE = 'module_reserved_prefix';

	/** 0.4.0-beta.4：模組前台 CSS 的類別手寫在 className 的警告裡一定有的一句（文件與測試照這句找。1.8.0 起訊息整句翻譯，改這句要一起改 front_message()）。 */
	public const FRONT_PHRASE = '這是模組 render 輸出的類別';

	/** 0.4.0-beta.4：模組前台 CSS 類別警告在 markup-validate 的代碼。 */
	public const FRONT_CODE = 'module_front_class';

	/** 0.4.0-beta.4：會輸出成 class 的屬性（一般區塊只有 className；greenshift-blocks/* 另有 dynamicGClasses）。 */
	public const CLASS_KEYS = [ 'className', 'dynamicGClasses' ];

	/** 0.4.0-beta.4：前台 CSS 警告不看的類別開頭（WordPress、主題 Blocksy、GreenShift 自己產生或通用的）。 */
	private const FRONT_SKIP_PREFIXES = [ 'wp-', 'is-', 'has-', 'ct-', 'gs_', 'gsbp-' ];

	/** 0.4.0-beta.4：前台 CSS 警告不看的類別（WordPress 的對齊）。 */
	private const FRONT_SKIP_CLASSES = [ 'alignleft', 'alignright', 'aligncenter', 'alignwide', 'alignfull' ];

	/** 0.4.0-beta.3：SKILLS .md 的 code fence 當定義來源時，訊息「依據」裡的名稱。 */
	public const MD_SOURCE = 'SKILLS 的 .md 標記';

	/**
	 * 0.4.0-beta.3：code fence 的資訊字串（``` 後面那段）含這些字時是反例，不當定義來源。
	 * 英文字要是獨立的字（badge 不算 bad）；中文照字串找。
	 */
	public const FENCE_NEGATIVE = [ 'wrong', 'bad', 'invalid', 'dont', "don't", 'avoid', '錯', '不要', '禁止', '反例' ];

	/** 0.4.0-beta.3：最多讀幾個 SKILLS .md 找區塊標記。 */
	private const MD_FILES_MAX = 60;

	/** 0.4.0-beta.3：最多收幾段有區塊標記的 code fence。 */
	private const MD_FENCES_MAX = 300;

	/** 0.4.0-beta.3：block.json 的 example.innerBlocks 最多走幾層。 */
	private const NESTED_LEVEL_MAX = 10;

	/** 不分版型的定義放在這個鍵（版型值不會有 NUL）。 */
	private const ANY = "\0";

	/** 訊息裡最多列幾個欄位。 */
	private const LIST_MAX = 30;

	/** 每個區塊最多看幾個範例（examples、SKILLS 範例各自計）。 */
	private const SAMPLE_MAX = 60;

	/**
	 * 模組範本 .json 裡最多看幾個這個區塊的實例（0.3.0-beta.8）：元件庫常把每個版型放在整頁範本裡（例一份 library.json 裡同一個區塊約 64 個），
	 * 原本的 60（而且範本走訪找到 20 個就停）拿不到後面版型的定義，合法的內容被拒收。範本是模組自己的檔，多看幾個不貴。
	 */
	private const TEMPLATE_MAX = 400;

	/**
	 * 同一請求內：區塊名 => 屬性 => 子欄位定義（spec()）。
	 *
	 * @var array<string, array<string, array<string, mixed>>>
	 */
	private static array $specs = [];

	/**
	 * 同一請求內：區塊名 => 模組範本裡這個區塊的屬性（templates()）。
	 *
	 * @var array<string, array<int, array<string, mixed>>>
	 */
	private static array $templates = [];

	/**
	 * 0.4.0-beta.3：同一請求內：SKILLS .md 裡有區塊標記的 code fence（md_fences()；null＝還沒讀）。
	 *
	 * @var string[]|null
	 */
	private static ?array $md_fences = null;

	/**
	 * 0.4.0-beta.3：同一請求內：區塊名 => SKILLS .md 的 fence 裡這個區塊的每個實例的屬性（md_attrs()）。
	 *
	 * @var array<string, array<int, array<string, mixed>>>
	 */
	private static array $md_attrs = [];

	/** 清同一請求內的快取（YSModuleRegistry::reset() 一起清）。 */
	public static function reset(): void {
		self::$specs     = [];
		self::$templates = [];
		self::$md_fences = null;
		self::$md_attrs  = [];
	}

	/**
	 * 0.4.0-beta.3：className 裡用了模組保留前綴（YSGsEnvironment::reserved_prefix_map()，取最長相符）、又不是那個模組
	 * 宣告的 style_classes（含修飾類別；只算在模組清單裡的模組，同 GreenShift 驗證器的 module_names）的類別。
	 * 任何區塊都看（沒註冊的也看）；0.4.0-beta.4 起 greenshift-blocks/* 也看（這裡只看給的 className，dynamicGClasses 用 reserved_hits()）。
	 * 同一個 className 裡重複的類別只算一次。讀不到模組資訊時（例外）當作沒有。
	 *
	 * @param string $name  區塊名。
	 * @param mixed  $value className 的值。
	 * @return array<int, array<string, mixed>> 同 reserved_hits()。
	 */
	public static function reserved_class_hits( string $name, $value ): array {
		unset( $name );
		try {
			return self::hits_for( array_fill_keys( self::class_tokens( $value ), 'className' ) );
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/**
	 * 0.4.0-beta.4：區塊會輸出成 class 的類別（block_class_tokens()）裡，用了模組保留前綴、又不是那個模組宣告的 style_classes 的。
	 * 規則同 reserved_class_hits()；GreenShift 區塊連 dynamicGClasses 一起看。讀不到模組資訊時（例外）當作沒有。
	 *
	 * @param string        $name  區塊名。
	 * @param mixed         $attrs 屬性。
	 * @param string[]|null $keys  只看這些屬性（null＝className 與 dynamicGClasses 都看）。
	 * @return array<int, array{token: string, attr: string, prefix: string, module: string, module_name: string, active: bool, declares: bool, css_file: string, gs_global: bool}>
	 */
	public static function reserved_hits( string $name, $attrs, ?array $keys = null ): array {
		try {
			return self::hits_for( self::block_class_tokens( $name, $attrs, $keys ) );
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/**
	 * 0.4.0-beta.4：區塊會輸出成 class 的類別 => 來自哪個屬性。一般區塊只看 className；greenshift-blocks/* 另看 dynamicGClasses
	 * 每項的 value（GreenShift 編輯器把它跟 className 合起來當區塊的類別，前台照它輸出全域、本頁 local 類別的 CSS；
	 * type=data 的 value 是 data 屬性名，不算）。同一區塊重複的類別只算一次（className 優先）。
	 *
	 * @param string        $name  區塊名。
	 * @param mixed         $attrs 屬性。
	 * @param string[]|null $keys  只看這些屬性（null＝都看）。
	 * @return array<string, string>
	 */
	public static function block_class_tokens( string $name, $attrs, ?array $keys = null ): array {
		$attrs = is_array( $attrs ) ? $attrs : [];
		$keys  = null === $keys ? self::CLASS_KEYS : array_map( 'strval', $keys );
		$out   = [];
		if ( in_array( 'className', $keys, true ) ) {
			foreach ( self::class_tokens( $attrs['className'] ?? null ) as $token ) {
				$out[ (string) $token ] = 'className';
			}
		}
		if ( 0 === strpos( $name, 'greenshift-blocks/' ) && in_array( 'dynamicGClasses', $keys, true ) && is_array( $attrs['dynamicGClasses'] ?? null ) ) {
			foreach ( $attrs['dynamicGClasses'] as $entry ) {
				if ( ! is_array( $entry ) || 'data' === (string) ( $entry['type'] ?? '' ) ) {
					continue;
				}
				foreach ( self::class_tokens( $entry['value'] ?? null ) as $token ) {
					$out += [ (string) $token => 'dynamicGClasses' ];
				}
			}
		}
		return $out;
	}

	/**
	 * 0.4.0-beta.4：保留前綴規則的核心（reserved_class_hits()、reserved_hits() 共用）。
	 *
	 * @param array<string, string> $tokens 類別 => 來自哪個屬性。
	 * @return array<int, array<string, mixed>>
	 */
	private static function hits_for( array $tokens ): array {
		if ( [] === $tokens ) {
			return [];
		}
		$map = YSGsEnvironment::reserved_prefix_map();
		if ( [] === $map ) {
			return [];
		}
		$declared = null;
		$front    = null;
		$globals  = null;
		$out      = [];
		foreach ( $tokens as $token => $attr ) {
			$token = (string) $token;
			$owner = YSGsEnvironment::reserved_prefix_for( $token, $map );
			if ( null === $owner || '' === $owner['module'] ) {
				continue;
			}
			$declared = $declared ?? YSGsEnvironment::module_class_names();
			if ( ( $declared[ $token ] ?? '' ) === $owner['module'] ) {
				continue; // 模組宣告能手寫的類別（GreenShift 全域類別或 local 類別裡有同名的不算放行理由）。
			}
			$front   = $front ?? YSGsEnvironment::module_front_class_sources();
			$globals = $globals ?? self::gs_global_names();
			$mod     = YSModuleRegistrations::module( $owner['module'] );
			$source  = is_array( $front[ $token ] ?? null ) ? $front[ $token ] : [];
			$out[]   = [
				'token'       => $token,
				'attr'        => (string) $attr,
				'prefix'      => $owner['prefix'],
				'module'      => $owner['module'],
				'module_name' => $owner['module_name'],
				'active'      => YSModuleRegistrations::is_active( $owner['module'] ),
				'declares'    => is_array( $mod['style_classes'] ?? null ) && [] !== $mod['style_classes'],
				'css_file'    => ( (string) ( $source['slug'] ?? '' ) ) === $owner['module'] ? (string) ( $source['file'] ?? '' ) : '',
				'gs_global'   => isset( $globals[ $token ] ),
			];
		}
		return $out;
	}

	/**
	 * 0.4.0-beta.4：GreenShift 全域類別名（gspb_global_settings 的 global_classes，class-upsert 管的與舊式的都算；只用來寫訊息）。
	 *
	 * @return array<string, bool>
	 */
	private static function gs_global_names(): array {
		try {
			return array_fill_keys( array_map( 'strval', array_keys( YSGsEnvironment::global_map() ) ), true );
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/**
	 * 0.4.0-beta.4：非 GreenShift 區塊的 className 用了模組前台 CSS 裡的類別（YSModuleRegistrations::front_css_class_sources()）、
	 * 這個類別不在任何保留前綴底下（保留前綴的交給 reserved_hits()）、也不是那個模組宣告的 style_classes（含修飾類別，
	 * 被排除的模組宣告的也算）：警告（不拒收）。WordPress、主題、GreenShift 自己的類別（FRONT_SKIP_*）不看。讀不到時當作沒有。
	 *
	 * @param string        $name  區塊名。
	 * @param mixed         $attrs 屬性。
	 * @param string[]|null $keys  只看這些屬性（null＝都看）。
	 * @return array<int, array{token: string, module: string, module_name: string, file: string}>
	 */
	public static function front_hits( string $name, $attrs, ?array $keys = null ): array {
		if ( 0 === strpos( $name, 'greenshift-blocks/' ) ) {
			return []; // GreenShift 區塊：沒定義的類別由 GreenShift 驗證器報 unknown_class。
		}
		try {
			$tokens = self::block_class_tokens( $name, $attrs, $keys );
			if ( [] === $tokens ) {
				return [];
			}
			$front = YSGsEnvironment::module_front_class_sources();
			if ( [] === $front ) {
				return [];
			}
			$map      = null;
			$declared = null;
			$out      = [];
			foreach ( array_keys( $tokens ) as $token ) {
				$token = (string) $token;
				$src   = $front[ $token ] ?? null;
				if ( ! is_array( $src ) || self::front_skip( $token ) ) {
					continue;
				}
				$map = $map ?? YSGsEnvironment::reserved_prefix_map();
				if ( null !== YSGsEnvironment::reserved_prefix_for( $token, $map ) ) {
					continue;
				}
				$declared = $declared ?? YSGsEnvironment::module_class_names( true );
				if ( ( $declared[ $token ] ?? '' ) === (string) ( $src['slug'] ?? '' ) ) {
					continue;
				}
				$out[] = [
					'token'       => $token,
					'module'      => (string) ( $src['slug'] ?? '' ),
					'module_name' => (string) ( $src['module'] ?? '' ),
					'file'        => (string) ( $src['file'] ?? '' ),
				];
			}
			return $out;
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/**
	 * 0.4.0-beta.4：前台 CSS 警告不看的類別（WordPress、主題、GreenShift 自己的）。
	 *
	 * @param string $token 類別。
	 */
	private static function front_skip( string $token ): bool {
		if ( in_array( $token, self::FRONT_SKIP_CLASSES, true ) ) {
			return true;
		}
		foreach ( self::FRONT_SKIP_PREFIXES as $prefix ) {
			if ( 0 === strpos( $token, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 0.4.0-beta.3：className 的保留前綴規則（block-update 的 attributes 用；整段內容由 YSBlockTools::check_nodes() 跨區塊比對）。
	 * 給 $old（原本的 className）時，原本就有的類別（多重集合）只算 legacy（呼叫端降成警告），新加的照擋。
	 * 0.4.0-beta.4：改走 class_check_attrs()（同時給模組前台 CSS 類別的警告）。
	 *
	 * @param string $name  區塊名。
	 * @param mixed  $value className 的新值。
	 * @param mixed  $old   原本的 className（null＝沒有）。
	 * @return array{errors: string[], warnings: string[], legacy: string[], residual: string[]}
	 */
	public static function class_check( string $name, $value, $old = null ): array {
		return self::class_check_attrs( $name, [ 'className' => $value ], [ 'className' ], null === $old ? null : [ 'className' => $old ] );
	}

	/**
	 * 0.4.0-beta.4：block-update 的 attributes 有動到 className（GreenShift 區塊另有 dynamicGClasses）時的類別規則。
	 * 只看動到的屬性裡的類別；給 $old（區塊原本的屬性）時，原本這個區塊就有的類別（className 與 dynamicGClasses 合起來，
	 * 同 YSBlockTools::check_nodes() 的多重集合鍵）用了保留前綴只算 legacy（呼叫端降成警告），模組前台 CSS 的類別不再警告；新加的照擋、照警告。
	 *
	 * @param string                    $name  區塊名。
	 * @param array<string, mixed>      $attrs 完整屬性（新值）。
	 * @param string[]                  $keys  這次動到的鍵（只看 CLASS_KEYS 裡的）。
	 * @param array<string, mixed>|null $old   區塊原本的屬性（null＝沒有）。
	 * @return array{errors: string[], warnings: string[], legacy: string[], residual: string[]}
	 */
	public static function class_check_attrs( string $name, array $attrs, array $keys, ?array $old = null ): array {
		$out  = [
			'errors'   => [],
			'warnings' => [],
			'legacy'   => [],
			'residual' => [],
		];
		$keys = array_values( array_intersect( self::CLASS_KEYS, array_map( 'strval', $keys ) ) );
		if ( [] === $keys ) {
			return $out;
		}
		$hits  = self::reserved_hits( $name, $attrs, $keys );
		$front = self::front_hits( $name, $attrs, $keys );
		if ( [] === $hits && [] === $front ) {
			return $out;
		}
		$pool = [];
		foreach ( null === $old ? [] : array_keys( self::block_class_tokens( $name, $old ) ) as $token ) {
			$pool[ (string) $token ] = 1;
		}
		$new  = [];
		$kept = [];
		foreach ( $hits as $hit ) {
			if ( ( $pool[ $hit['token'] ] ?? 0 ) > 0 ) {
				--$pool[ $hit['token'] ];
				$kept[] = $hit;
			} else {
				$new[] = $hit;
			}
		}
		$new_front = [];
		foreach ( $front as $hit ) {
			if ( ( $pool[ $hit['token'] ] ?? 0 ) > 0 ) {
				--$pool[ $hit['token'] ];
			} else {
				$new_front[] = $hit;
			}
		}
		if ( [] !== $new ) {
			$out['errors'][] = self::class_message( $name, $new );
		}
		if ( [] !== $kept ) {
			$out['legacy'][] = self::class_message( $name, $kept );
			$out['residual'] = array_values( array_unique( array_map( static fn( array $hit ): string => (string) $hit['attr'], $kept ) ) );
		}
		if ( [] !== $new_front ) {
			$out['warnings'][] = self::front_message( $name, $new_front );
		}
		return $out;
	}

	/**
	 * 0.4.0-beta.4：整段標記的類別規則（greenshift-markup-validate 用；沒有舊內容可比，全部當新的）。
	 * 錯誤：保留前綴（code 與 rule 都是 CLASS_RULE）；警告：模組前台 CSS 的類別（FRONT_CODE）。解析不了或出錯回空的。
	 *
	 * @param string $markup 區塊標記。
	 * @return array{errors: array<int, array<string, mixed>>, warnings: array<int, array<string, mixed>>}
	 */
	public static function markup_findings( string $markup ): array {
		$out = [
			'errors'   => [],
			'warnings' => [],
		];
		if ( '' === trim( $markup ) || false === strpos( $markup, '<!--' ) ) {
			return $out;
		}
		try {
			$tree = YSGsBlockText::tokenize( $markup );
			if ( is_wp_error( $tree ) ) {
				return $out;
			}
			foreach ( YSGsBlockText::flatten( $tree ) as $node ) {
				if ( empty( $node['json_ok'] ) ) {
					continue;
				}
				$name  = (string) $node['name'];
				$path  = (string) $node['path'];
				$attrs = (array) $node['attrs'];
				$hits  = self::reserved_hits( $name, $attrs );
				if ( [] !== $hits ) {
					$out['errors'][] = [
						'code'    => self::CLASS_RULE,
						'rule'    => self::CLASS_RULE,
						'path'    => $path,
						'block'   => $name,
						'classes' => array_values( array_unique( array_map( static fn( array $h ): string => (string) $h['token'], $hits ) ) ),
						'message' => self::class_message( $name, $hits ),
					];
				}
				$front = self::front_hits( $name, $attrs );
				if ( [] !== $front ) {
					$out['warnings'][] = [
						'code'    => self::FRONT_CODE,
						'path'    => $path,
						'block'   => $name,
						'classes' => array_values( array_unique( array_map( static fn( array $h ): string => (string) $h['token'], $front ) ) ),
						'message' => self::front_message( $name, $front ),
					];
				}
			}
		} catch ( \Throwable $e ) {
			return [
				'errors'   => [],
				'warnings' => [],
			];
		}
		return $out;
	}

	/**
	 * 0.4.0-beta.4：模組前台 CSS 的類別手寫在 className 的警告（依模組分組，寫出檔案）。
	 *
	 * @param string                           $name 區塊名。
	 * @param array<int, array<string, mixed>> $hits front_hits() 的結果（非空）。
	 */
	public static function front_message( string $name, array $hits ): string {
		$groups = [];
		foreach ( $hits as $hit ) {
			$slug = (string) $hit['module'];
			if ( ! isset( $groups[ $slug ] ) ) {
				$groups[ $slug ] = [
					'module'      => $slug,
					'module_name' => (string) $hit['module_name'],
					'files'       => [],
				];
			}
			$groups[ $slug ]['files'][ (string) $hit['file'] ][] = (string) $hit['token'];
		}
		$parts = [];
		foreach ( $groups as $g ) {
			$files = [];
			foreach ( $g['files'] as $file => $tokens ) {
				$list    = implode( __( '、', 'ys-mcp' ), array_slice( $tokens, 0, 6 ) ) . ( count( $tokens ) > 6 ? '…' : '' );
				$files[] = '' !== (string) $file ? sprintf( /* translators: 1: 類別名單 2: 檔案 */ __( '%1$s（%2$s）', 'ys-mcp' ), $list, $file ) : $list;
			}
			$parts[] = sprintf( /* translators: 1: 模組名稱 2: 類別名單 */ __( '模組「%1$s」前台 CSS 的 %2$s', 'ys-mcp' ), YSGsEnvironment::module_label( $g ), implode( __( '、', 'ys-mcp' ), array_slice( $files, 0, 4 ) ) );
		}
		return sprintf( /* translators: 1: 區塊名 2: 哪些模組的哪些類別 */ __( 'wp:%1$s 的 className 用了%2$s。這是模組 render 輸出的類別（不是模組宣告能手寫的 style_classes），手寫可能撞到模組的樣式（版面、間距、顏色被模組的 CSS 改掉）；要模組的樣子請用模組區塊，照 module-block-example 的真實寫法，自訂樣式請另取類別名（例 pg- 開頭）。這次沒擋。', 'ys-mcp' ), $name, implode( __( '；', 'ys-mcp' ), $parts ) );
	}

	/**
	 * 0.4.0-beta.3：className 切成類別（空白分隔，重複的只留一個）；不是字串回空陣列。
	 *
	 * @param mixed $value className。
	 * @return string[]
	 */
	public static function class_tokens( $value ): array {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return [];
		}
		return array_values( array_unique( preg_split( '/\s+/', trim( $value ) ) ?: [] ) );
	}

	/**
	 * 0.4.0-beta.3：className 用了模組保留前綴的說明（依模組與前綴分組）：哪個模組、哪個前綴、哪些類別；
	 * 模組前台 CSS 有的類別寫出檔案（是區塊 render 自己輸出的）；能手寫的類別去哪裡查。
	 * 0.4.0-beta.4：GreenShift 區塊的 dynamicGClasses 也寫出來；是 GreenShift 全域類別的寫明是舊的全域類別、不是放行理由；
	 * GreenShift 區塊的改法指到 greenshift-classes-list 的 source=module 與本頁 local 類別。
	 *
	 * @param string                           $name 區塊名。
	 * @param array<int, array<string, mixed>> $hits reserved_hits()／reserved_class_hits() 的結果（非空）。
	 */
	public static function class_message( string $name, array $hits ): string {
		$groups = [];
		$attrs  = [];
		foreach ( $hits as $hit ) {
			$key = (string) $hit['module'] . "\0" . (string) $hit['prefix'];

			$attrs[ (string) ( $hit['attr'] ?? 'className' ) ] = true;
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = $hit + [
					'tokens' => [],
					'css'    => [],
					'global' => [],
				];
			}
			$groups[ $key ]['tokens'][] = (string) $hit['token'];
			if ( '' !== (string) $hit['css_file'] ) {
				$groups[ $key ]['css'][ (string) $hit['css_file'] ][] = (string) $hit['token'];
			}
			if ( ! empty( $hit['gs_global'] ) ) {
				$groups[ $key ]['global'][] = (string) $hit['token'];
			}
		}
		$gs    = 0 === strpos( $name, 'greenshift-blocks/' );
		$parts = [];
		foreach ( $groups as $g ) {
			$label = YSGsEnvironment::module_label( $g );
			$text  = sprintf( /* translators: 1: 模組名稱 2: 前綴 3: 類別名單 */ __( '模組「%1$s」的保留前綴 %2$s：%3$s', 'ys-mcp' ), $label, $g['prefix'], implode( __( '、', 'ys-mcp' ), array_slice( $g['tokens'], 0, 8 ) ) . ( count( $g['tokens'] ) > 8 ? '…' : '' ) );
			foreach ( $g['css'] as $file => $tokens ) {
				$text = sprintf( /* translators: 1: 前面的說明 2: 類別名單 3: 檔案 */ __( '%1$s（%2$s 在模組的 %3$s，是區塊 render 自己輸出的類別，不要手寫）', 'ys-mcp' ), $text, implode( __( '、', 'ys-mcp' ), array_slice( $tokens, 0, 4 ) ), $file );
			}
			if ( [] !== $g['global'] ) {
				$text = sprintf( /* translators: 1: 前面的說明 2: 類別名單 */ __( '%1$s（%2$s 是 GreenShift 全域類別：greenshift-class-upsert 現在不能建保留前綴開頭的全域類別，站上這個是以前建的舊全域類別或在 GreenShift 介面手動建的，全域類別裡有它不代表能用）', 'ys-mcp' ), $text, implode( __( '、', 'ys-mcp' ), array_slice( $g['global'], 0, 4 ) ) );
			}
			if ( empty( $g['active'] ) ) {
				$text = sprintf( /* translators: 1: 前面的說明 2: 前綴 */ __( '%1$s；這個模組不在模組清單裡（被排除），%2$s 開頭的類別一律不收', 'ys-mcp' ), $text, $g['prefix'] );
			} elseif ( ! empty( $g['declares'] ) ) {
				$text = sprintf( /* translators: %s: 前面的說明 */ __( '%s；能手寫的只有模組宣告的 style_classes（module-get 的 registration.style_classes，或 greenshift-classes-list source=module）', 'ys-mcp' ), $text );
			} else {
				$text = sprintf( /* translators: 1: 前面的說明 2: 前綴 */ __( '%1$s；這個模組沒有宣告能手寫的 style_classes，%2$s 開頭的類別一律不收', 'ys-mcp' ), $text, $g['prefix'] );
			}
			$parts[] = $text;
		}
		$where = implode( __( '、', 'ys-mcp' ), array_keys( $attrs ) );
		if ( $gs ) {
			return sprintf( /* translators: 1: 區塊名 2: 屬性 3: 哪些模組的哪些類別 */ __( 'wp:%1$s 的 %2$s 用了%3$s。保留前綴開頭的類別由模組自己輸出；GreenShift 區塊要模組的樣式只能用模組宣告的類別（greenshift-classes-list 的 source=module），或改用模組區塊（module-block-example 看寫法）；自訂樣式請改用不是保留前綴開頭的類別名（例 pg- 開頭的本頁 local 類別，local_css 或 greenshift-local-css-set 定義）。', 'ys-mcp' ), $name, $where, implode( __( '；', 'ys-mcp' ), $parts ) );
		}
		return sprintf( /* translators: 1: 區塊名 2: 屬性 3: 哪些模組的哪些類別 */ __( 'wp:%1$s 的 %2$s 用了%3$s。保留前綴開頭的類別由模組自己輸出；要模組的樣式請用模組區塊（module-profile、module-block-example 看寫法），自訂樣式請改用不是保留前綴開頭的類別名（例 pg- 開頭）。', 'ys-mcp' ), $name, $where, implode( __( '；', 'ys-mcp' ), $parts ) );
	}

	/**
	 * 模組區塊沒宣告、站上也沒用過的屬性：回錯誤訊息；不用拒收回空字串（照 W1 給警告）。
	 *
	 * @param string $name 區塊名。
	 * @param string $key  屬性鍵。
	 */
	public static function undeclared_error( string $name, string $key ): string {
		try {
			if ( ! YSModuleRegistry::is_module_block( $name ) || in_array( $key, YSModuleRegistry::used_attr_keys( $name ), true ) ) {
				return '';
			}
		} catch ( \Throwable $e ) {
			return '';
		}
		return sprintf( /* translators: 1: 區塊名 2: 屬性 */ __( 'wp:%1$s 是這個站的自建模組區塊，沒有宣告屬性 %2$s，站上也沒用過；請照 module-block-get 的 attributes 或 module-block-example 的真實寫法。', 'ys-mcp' ), $name, $key );
	}

	/**
	 * 陣列屬性裡的項目與子欄位（0.3.0-beta.7）。
	 *
	 * 0.3.0-beta.12：給 $old（這個屬性原本的值）時，跟原本一樣的項目與子欄位不合規只算 legacy（呼叫端降成警告），
	 * 對應方式見 pair_items()。
	 *
	 * @param string               $name  區塊名。
	 * @param string               $key   屬性鍵。
	 * @param mixed                $value 新值。
	 * @param array<string, mixed> $def   屬性定義。
	 * @param array<string, mixed> $attrs 完整屬性（拿版型值）。
	 * @param mixed                $old   0.3.0-beta.12：原本的值（null＝沒有）。
	 * @return array{errors: string[], warnings: string[], legacy: string[], residual: string[]}
	 */
	public static function item_check( string $name, string $key, $value, array $def, array $attrs = [], $old = null ): array {
		$none = [
			'errors'   => [],
			'warnings' => [],
			'legacy'   => [],
			'residual' => [],
		];
		if ( ! is_array( $value ) || [] === $value || ! in_array( 'array', array_map( 'strval', (array) ( $def['type'] ?? [] ) ), true ) ) {
			return $none;
		}
		try {
			if ( ! YSModuleRegistry::is_module_block( $name ) ) {
				return $none;
			}
			$type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
			if ( ! $type instanceof \WP_Block_Type ) {
				return $none;
			}
			$kind_attr = YSModuleTools::default_kind_attribute( (array) $type->attributes );
			$kind      = '' !== $kind_attr ? YSModuleTools::kind_of( [ 'attrs' => $attrs ], $kind_attr, $type ) : '';
			$known     = self::known( self::spec( $name, $key, $def, $type, $kind_attr ), $kind );
			if ( [] !== $known['fields'] ) {
				return self::check_declared( $name, $key, $value, $known, '' !== $kind_attr && '' !== $kind ? $kind_attr . '=' . $kind : '', $old );
			}
			// 只知道項目的形狀（例 items.type 是 object、沒寫 properties）：核形狀，欄位照站上用法給警告。
			$shape        = [] !== $known['items'] ? self::check_declared( $name, $key, $value, $known, '', $old ) : $none;
			$shape_errors = $shape['errors'];
			$used         = array_map( 'strval', YSModuleRegistry::used_item_keys( $name, $key ) );
		} catch ( \Throwable $e ) {
			return $none;
		}
		$extra = [] === $used ? [] : array_values( array_diff( self::fields_of( $value ), $used ) );
		if ( [] === $extra ) {
			return [
				'errors'   => $shape_errors,
				'warnings' => [],
				'legacy'   => $shape['legacy'],
				'residual' => [],
			];
		}
		return [
			'errors'   => $shape_errors,
			'legacy'   => $shape['legacy'],
			'residual' => [],
			'warnings' => [
				sprintf( /* translators: 1: 區塊名 2: 屬性 3: 欄位名單 4: 認得的欄位名單 */ __( 'wp:%1$s 的 %2$s 項目有站上沒用過的欄位：%3$s。這個欄位區塊不認得，不會生效（這個區塊沒有宣告子欄位，是照站上已有的內容判斷的）；認得的欄位：%4$s。', 'ys-mcp' ), $name, $key, implode( __( '、', 'ys-mcp' ), array_slice( $extra, 0, 10 ) ), implode( __( '、', 'ys-mcp' ), array_slice( $used, 0, self::LIST_MAX ) ) ),
			],
		];
	}

	/**
	 * 物件屬性的子鍵（0.3.0-beta.8）。規則同 item_check()：有定義就拒收沒宣告的子鍵並核型別，只能看站上用法時給警告，都沒有不管。
	 *
	 * 0.3.0-beta.12：給 $old（這個屬性原本的值）時，子鍵與值都跟原本一樣的（含沒宣告的殘留子鍵）不合規只算 legacy
	 * （呼叫端降成警告），residual 列出殘留子鍵的點路徑（例 x.core）；新加的子鍵、值有改的子鍵照擋。
	 *
	 * @param string               $name  區塊名。
	 * @param string               $key   屬性鍵。
	 * @param mixed                $value 新值。
	 * @param array<string, mixed> $def   屬性定義。
	 * @param array<string, mixed> $attrs 完整屬性（拿版型值）。
	 * @param mixed                $old   0.3.0-beta.12：原本的值（null＝沒有）。
	 * @return array{errors: string[], warnings: string[], legacy: string[], residual: string[]}
	 */
	public static function object_check( string $name, string $key, $value, array $def, array $attrs = [], $old = null ): array {
		$none  = [
			'errors'   => [],
			'warnings' => [],
			'legacy'   => [],
			'residual' => [],
		];
		$types = array_map( 'strval', (array) ( $def['type'] ?? [] ) );
		if ( ! in_array( 'object', $types, true ) ) {
			return $none;
		}
		$shape = self::shape( $value );
		if ( 'map' !== $shape && 'list' !== $shape ) {
			return $none; // 空的照收（kses 會把 {} 存成 []）；文字、數字已經由型別檢查擋下。
		}
		try {
			if ( ! YSModuleRegistry::is_module_block( $name ) ) {
				return $none;
			}
			if ( 'list' === $shape ) {
				// rest_validate_value_from_schema 把清單也當物件收；type 同時允許 array 時交給 item_check。
				if ( in_array( 'array', $types, true ) ) {
					return $none;
				}
				$message = sprintf( /* translators: 1: 區塊名 2: 屬性 */ __( 'wp:%1$s 的 %2$s 應該是物件（{子鍵: 值}），收到清單（[…]）。', 'ys-mcp' ), $name, $key );
				// 0.3.0-beta.12：跟原本一模一樣的清單（沒改）只算 legacy。
				$same = null !== $old && self::same( $old, $value );
				return [
					'errors'   => $same ? [] : [ $message ],
					'warnings' => [],
					'legacy'   => $same ? [ $message ] : [],
					'residual' => [],
				];
			}
			$type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
			if ( ! $type instanceof \WP_Block_Type ) {
				return $none;
			}
			$kind_attr = YSModuleTools::default_kind_attribute( (array) $type->attributes );
			$kind      = '' !== $kind_attr ? YSModuleTools::kind_of( [ 'attrs' => $attrs ], $kind_attr, $type ) : '';
			$spec      = self::spec( $name, $key, $def, $type, $kind_attr, true );
			$known     = self::known( $spec, $kind );
			if ( [] !== $known['fields'] || ! empty( $spec['open'] ) ) {
				return self::check_object( $name, $key, (array) $value, $known, ! empty( $spec['open'] ), '' !== $kind_attr && '' !== $kind ? $kind_attr . '=' . $kind : '', $old );
			}
			$used = array_map( 'strval', YSModuleRegistry::used_object_keys( $name, $key ) );
		} catch ( \Throwable $e ) {
			return $none;
		}
		$extra = [] === $used ? [] : array_values( array_diff( array_map( 'strval', array_keys( (array) $value ) ), $used ) );
		if ( [] === $extra ) {
			return $none;
		}
		return [
			'errors'   => [],
			'legacy'   => [],
			'residual' => [],
			'warnings' => [
				sprintf( /* translators: 1: 區塊名 2: 屬性 3: 子鍵名單 4: 認得的子鍵名單 */ __( 'wp:%1$s 的 %2$s 有站上沒用過的子鍵：%3$s。這個欄位區塊不認得，不會生效（這個區塊沒有宣告子鍵，是照站上已有的內容判斷的）；認得的子鍵：%4$s。', 'ys-mcp' ), $name, $key, implode( __( '、', 'ys-mcp' ), array_slice( $extra, 0, 10 ) ), implode( __( '、', 'ys-mcp' ), array_slice( $used, 0, self::LIST_MAX ) ) ),
			],
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 物件屬性有定義時的核對（0.3.0-beta.8）：沒宣告的子鍵（open＝additionalProperties 開著時不擋）、子鍵型別與形狀。
	 *
	 * @param string               $name  區塊名。
	 * @param string               $key   屬性鍵。
	 * @param array<mixed>         $value 新值（物件）。
	 * @param array<string, mixed> $known known()。
	 * @param bool                 $open  沒宣告的子鍵也收。
	 * @param string               $kind  「kind=picks」這種標示（沒有版型空字串）。
	 * @param mixed                $old   0.3.0-beta.12：原本的值（null＝沒有）：子鍵與值都跟原本一樣的錯誤改進 legacy。
	 * @return array{errors: string[], warnings: string[], legacy: string[], residual: string[]}
	 */
	private static function check_object( string $name, string $key, array $value, array $known, bool $open, string $kind, $old = null ): array {
		$errors   = [];
		$legacy   = [];
		$unknown  = [ [], [] ]; // [ 這次新加或改值的, 跟原本一樣的 ]。
		$residual = [];
		$was      = is_array( $old ) && 'map' === self::shape( $old ) ? $old : [];
		foreach ( $value as $field => $sub ) {
			$field = (string) $field;
			// 0.3.0-beta.12：子鍵原本就有、值也一樣（遞迴照鍵排序後比）：沿用的，不合規只算 legacy。
			$same = array_key_exists( $field, $was ) && self::same( $was[ $field ], $sub );
			if ( ! isset( $known['fields'][ $field ] ) && ! isset( $known['props'][ $field ] ) ) {
				if ( ! $open ) {
					$unknown[ $same ? 1 : 0 ][ $field ] = true;
					if ( $same ) {
						$residual[] = $key . '.' . $field;
					}
				}
				continue;
			}
			if ( null === $sub ) {
				continue;
			}
			$path    = self::where( $name, $key . '.' . $field );
			$message = '';
			if ( isset( $known['props'][ $field ] ) ) {
				$valid = rest_validate_value_from_schema( $sub, $known['props'][ $field ], $key . '.' . $field );
				if ( is_wp_error( $valid ) ) {
					$message = sprintf( /* translators: 1: 位置 2: 原因 */ __( '%1$s：%2$s', 'ys-mcp' ), $path, $valid->get_error_message() );
				}
			} else {
				$shapes = (array) ( $known['fields'][ $field ] ?? [] );
				if ( [] !== $shapes && ! self::shape_ok( self::shape( $sub ), $shapes ) ) {
					$message = sprintf( /* translators: 1: 位置 2: 應該的格式 3: 收到的格式 */ __( '%1$s 應該是%2$s（照範例、預設值或範本裡的寫法），收到%3$s。', 'ys-mcp' ), $path, self::shape_label( $shapes ), self::shape_label( [ self::shape( $sub ) => true ] ) );
				}
			}
			if ( '' !== $message ) {
				if ( $same ) {
					$legacy[] = $message;
				} else {
					$errors[] = $message;
				}
			}
		}
		$unknown_message = static fn( array $fields ): string => sprintf(
			/* translators: 1: 位置 2: 子鍵名單 3: 認得的子鍵名單 4: 依據的來源 */
			__( '%1$s 有區塊沒有宣告的子鍵：%2$s。這個欄位區塊不認得，不會生效；認得的子鍵：%3$s（依據：%4$s）。請照 module-block-get 與 module-block-example 的寫法，不要自創子鍵。', 'ys-mcp' ),
			self::where( $name, $key, $kind ),
			implode( __( '、', 'ys-mcp' ), array_slice( array_keys( $fields ), 0, 10 ) ),
			implode( __( '、', 'ys-mcp' ), array_slice( array_keys( $known['fields'] ), 0, self::LIST_MAX ) ),
			self::source_list( $known['sources'] )
		);
		if ( [] !== $unknown[0] ) {
			array_unshift( $errors, $unknown_message( $unknown[0] ) );
		}
		if ( [] !== $unknown[1] ) {
			array_unshift( $legacy, $unknown_message( $unknown[1] ) );
		}
		return [
			'errors'   => array_slice( $errors, 0, 8 ),
			'warnings' => [],
			'legacy'   => array_slice( $legacy, 0, 8 ),
			'residual' => $residual,
		];
	}

	/**
	 * 0.3.0-beta.12：兩個值一不一樣（遞迴照鍵排序後的 JSON 比；清單照順序）。太深算不一樣。
	 *
	 * @param mixed $a 值。
	 * @param mixed $b 值。
	 */
	public static function same( $a, $b ): bool {
		try {
			return \YangSheep\MCP\Security\YSCanonicalJson::encode( $a ) === \YangSheep\MCP\Security\YSCanonicalJson::encode( $b );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * 0.3.0-beta.12：陣列屬性的新項目對到原本的哪一項（只用來判斷「沒變」）。
	 * 1. 整項一樣（多重集合，跟位置無關；原本有幾個就對幾個）：整項算沒變。
	 * 2. 其他的：項目有 uid（或 id）時找原本同一個 uid 的項目，沒有 uid 時找同一個位置的項目；只用還沒被第 1 步用掉的。
	 *    對到之後逐欄位比，值一樣的欄位算沒變。
	 *
	 * @param array<int, mixed> $items 新項目（array_values 後）。
	 * @param array<int, mixed> $olds  原本的項目（array_values 後）。
	 * @return array{whole: array<int, bool>, pair: array<int, int>}
	 */
	private static function pair_items( array $items, array $olds ): array {
		$pool  = [];
		$used  = [];
		$whole = [];
		$pair  = [];
		foreach ( $olds as $j => $o ) {
			$pool[ self::canon( $o ) ][] = $j;
		}
		foreach ( $items as $i => $item ) {
			$c = self::canon( $item );
			if ( '' !== $c && ! empty( $pool[ $c ] ) ) {
				$used[ (int) array_shift( $pool[ $c ] ) ] = true;
				$whole[ $i ]                              = true;
			}
		}
		foreach ( $items as $i => $item ) {
			if ( isset( $whole[ $i ] ) ) {
				continue;
			}
			$id = self::item_id( $item );
			if ( '' === $id ) {
				if ( array_key_exists( $i, $olds ) && ! isset( $used[ $i ] ) ) {
					$pair[ $i ]  = $i;
					$used[ $i ] = true;
				}
				continue;
			}
			foreach ( $olds as $j => $o ) {
				if ( ! isset( $used[ $j ] ) && self::item_id( $o ) === $id ) {
					$pair[ $i ]  = $j;
					$used[ $j ] = true;
					break;
				}
			}
		}
		return [
			'whole' => $whole,
			'pair'  => $pair,
		];
	}

	/**
	 * 0.3.0-beta.12：項目的 uid（或 id）；沒有回空字串。
	 *
	 * @param mixed $item 項目。
	 */
	private static function item_id( $item ): string {
		if ( ! is_array( $item ) ) {
			return '';
		}
		foreach ( [ 'uid', 'id' ] as $k ) {
			if ( isset( $item[ $k ] ) && ( is_string( $item[ $k ] ) || is_int( $item[ $k ] ) ) && '' !== (string) $item[ $k ] ) {
				return $k . ':' . (string) $item[ $k ];
			}
		}
		return '';
	}

	/**
	 * 0.3.0-beta.12：標準化 JSON（太深回空字串，對不到）。
	 *
	 * @param mixed $value 值。
	 */
	private static function canon( $value ): string {
		try {
			return \YangSheep\MCP\Security\YSCanonicalJson::encode( $value );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * 有定義時的核對：沒宣告的子欄位、項目形狀、子欄位型別（沒有欄位定義、只有項目形狀時只核形狀）。
	 *
	 * @param string               $name  區塊名。
	 * @param string               $key   屬性鍵。
	 * @param array<mixed>         $value 新值。
	 * @param array<string, mixed> $known known()。
	 * @param string               $kind  「kind=picks」這種標示（沒有版型空字串）。
	 * @param mixed                $old   0.3.0-beta.12：原本的值（null＝沒有）：跟原本一樣的項目、欄位的錯誤改進 legacy（pair_items()）。
	 * @return array{errors: string[], warnings: string[], legacy: string[], residual: string[]}
	 */
	private static function check_declared( string $name, string $key, array $value, array $known, string $kind, $old = null ): array {
		$errors   = [];
		$legacy   = [];
		$unknown  = [ [], [] ]; // [ 這次新加或改值的, 跟原本一樣的 ]。
		$residual = [];
		$want     = $known['items'];
		$items    = array_values( $value );
		$olds     = is_array( $old ) ? array_values( $old ) : [];
		$match    = self::pair_items( $items, $olds );
		foreach ( $items as $i => $item ) {
			if ( null === $item ) {
				continue;
			}
			$whole = isset( $match['whole'][ $i ] );
			$was   = isset( $match['pair'][ $i ] ) && is_array( $olds[ $match['pair'][ $i ] ] ) ? $olds[ $match['pair'][ $i ] ] : [];
			$shape = self::shape( $item );
			if ( [] !== $want && ! self::shape_ok( $shape, $want ) ) {
				$message = sprintf( /* translators: 1: 位置 2: 應該的格式 3: 收到的格式 */ __( '%1$s 應該是%2$s，收到%3$s。', 'ys-mcp' ), self::where( $name, $key . '[' . $i . ']' ), self::shape_label( $want ), self::shape_label( [ $shape => true ] ) );
				if ( $whole ) {
					$legacy[] = $message;
				} else {
					$errors[] = $message;
				}
				continue;
			}
			if ( 'map' !== $shape || [] === $known['fields'] ) {
				continue;
			}
			foreach ( (array) $item as $field => $sub ) {
				$field = (string) $field;
				$same  = $whole || ( array_key_exists( $field, $was ) && self::same( $was[ $field ], $sub ) );
				if ( ! isset( $known['fields'][ $field ] ) ) {
					$unknown[ $same ? 1 : 0 ][ $field ] = true;
					if ( $same ) {
						$residual[] = $key . '.' . $i . '.' . $field;
					}
					continue;
				}
				if ( null === $sub ) {
					continue;
				}
				$path    = self::where( $name, $key . '[' . $i . '].' . $field );
				$message = '';
				if ( isset( $known['props'][ $field ] ) ) {
					$valid = rest_validate_value_from_schema( $sub, $known['props'][ $field ], $key . '[' . $i . '].' . $field );
					if ( is_wp_error( $valid ) ) {
						$message = sprintf( /* translators: 1: 位置 2: 原因 */ __( '%1$s：%2$s', 'ys-mcp' ), $path, $valid->get_error_message() );
					}
				} else {
					$shapes = $known['fields'][ $field ];
					if ( [] !== $shapes && ! self::shape_ok( self::shape( $sub ), $shapes ) ) {
						$message = sprintf( /* translators: 1: 位置 2: 應該的格式 3: 收到的格式 */ __( '%1$s 應該是%2$s（照範例、預設值或範本裡的寫法），收到%3$s。', 'ys-mcp' ), $path, self::shape_label( $shapes ), self::shape_label( [ self::shape( $sub ) => true ] ) );
					}
				}
				if ( '' !== $message ) {
					if ( $same ) {
						$legacy[] = $message;
					} else {
						$errors[] = $message;
					}
				}
			}
		}
		$unknown_message = static fn( array $fields ): string => sprintf(
			/* translators: 1: 位置 2: 欄位名單 3: 認得的欄位名單 4: 依據的來源 */
			__( '%1$s 項目有區塊沒有宣告的欄位：%2$s。這個欄位區塊不認得，不會生效；認得的欄位：%3$s（依據：%4$s）。請照 module-block-get 與 module-block-example 的寫法，不要自創欄位。', 'ys-mcp' ),
			self::where( $name, $key, $kind ),
			implode( __( '、', 'ys-mcp' ), array_slice( array_keys( $fields ), 0, 10 ) ),
			[] !== $known['fields'] ? implode( __( '、', 'ys-mcp' ), array_slice( array_keys( $known['fields'] ), 0, self::LIST_MAX ) ) : __( '（沒有，項目不是物件）', 'ys-mcp' ),
			self::source_list( $known['sources'] )
		);
		if ( [] !== $unknown[0] ) {
			array_unshift( $errors, $unknown_message( $unknown[0] ) );
		}
		if ( [] !== $unknown[1] ) {
			array_unshift( $legacy, $unknown_message( $unknown[1] ) );
		}
		return [
			'errors'   => array_slice( $errors, 0, 8 ),
			'warnings' => [],
			'legacy'   => array_slice( $legacy, 0, 8 ),
			'residual' => $residual,
		];
	}

	/**
	 * 這個版型認得的子欄位：不分版型的＋（寫的版型有宣告就用它，否則全部版型的聯集）。
	 * 0.4.0-beta.3：block.json 有 items.properties（物件屬性是 properties）時以 schema 為準：認得的欄位只有 schema 寫的，
	 * 依據只寫 schema（範例、預設值、範本裡多寫的欄位不算；欄位形狀照舊參考範例）。
	 *
	 * @param array<string, mixed> $spec spec()。
	 * @param string               $kind 版型值。
	 * @return array{fields: array<string, array<string, bool>>, items: array<string, bool>, props: array<string, array<string, mixed>>, sources: string[]}
	 */
	private static function known( array $spec, string $kind ): array {
		$out = self::known_union( $spec, $kind );
		if ( [] !== ( $spec['schema'] ?? [] ) ) {
			$fields = [];
			foreach ( array_keys( $spec['schema'] ) as $field ) {
				$fields[ (string) $field ] = $out['fields'][ (string) $field ] ?? [];
			}
			$out['fields']  = $fields;
			$out['sources'] = [ (string) $spec['schema_from'] ];
		}
		return $out;
	}

	/**
	 * known() 的聯集部分（各來源、照版型）。
	 *
	 * @param array<string, mixed> $spec spec()。
	 * @param string               $kind 版型值。
	 * @return array{fields: array<string, array<string, bool>>, items: array<string, bool>, props: array<string, array<string, mixed>>, sources: string[]}
	 */
	private static function known_union( array $spec, string $kind ): array {
		$buckets = [ $spec['buckets'][ self::ANY ] ?? null ];
		if ( isset( $spec['buckets'][ $kind ] ) && self::ANY !== $kind ) {
			$buckets[] = $spec['buckets'][ $kind ];
		} else {
			foreach ( $spec['buckets'] as $bucket_kind => $bucket ) {
				if ( self::ANY !== (string) $bucket_kind ) {
					$buckets[] = $bucket;
				}
			}
		}
		$out = [
			'fields'  => [],
			'items'   => [],
			'props'   => $spec['props'],
			'sources' => [],
		];
		foreach ( array_filter( $buckets ) as $bucket ) {
			foreach ( $bucket['fields'] as $field => $shapes ) {
				$out['fields'][ $field ] = ( $out['fields'][ $field ] ?? [] ) + $shapes;
			}
			$out['items']  += $bucket['items'];
			$out['sources'] = array_merge( $out['sources'], array_keys( $bucket['sources'] ) );
		}
		$out['sources'] = array_values( array_unique( $out['sources'] ) );
		return $out;
	}

	/**
	 * 一個陣列屬性的子欄位定義，或（$object，0.3.0-beta.8）一個物件屬性的子鍵定義（同一請求內快取）。
	 * 物件屬性的每個範例值當成一個項目，所以下面的「項目」與「欄位」對物件屬性就是「整個值」與「子鍵」。
	 * 0.4.0-beta.3：schema（items.properties／properties 的欄位名）另外記在 schema、schema_from，known() 以它為準；
	 * 巢狀子區塊的定義也收（SKILLS .json 範例的標記裡有這個區塊就算、SKILLS .md 的 code fence、同模組 block.json 的 example.innerBlocks）。
	 *
	 * @param string               $name      區塊名。
	 * @param string               $key       屬性鍵。
	 * @param array<string, mixed> $def       屬性定義。
	 * @param \WP_Block_Type       $type      區塊定義。
	 * @param string               $kind_attr 版型屬性（可空）。
	 * @param bool                 $object    物件屬性（看 properties 與「屬性.子鍵」）。
	 * @return array{buckets: array<string, array<string, mixed>>, props: array<string, array<string, mixed>>, open: bool, schema: array<string, bool>, schema_from: string}
	 */
	private static function spec( string $name, string $key, array $def, \WP_Block_Type $type, string $kind_attr, bool $object = false ): array {
		$cache = $object ? self::ANY . $key : $key;
		if ( isset( self::$specs[ $name ][ $cache ] ) ) {
			return self::$specs[ $name ][ $cache ];
		}
		$spec = [
			'buckets'     => [],
			'props'       => [],
			'open'        => false,
			'schema'      => [],
			'schema_from' => '',
		];
		// 物件屬性：一個範例值＝一個項目。
		$wrap = static fn( $value ) => $object && null !== $value ? [ $value ] : $value;
		$add  = static function ( string $kind, string $source, $items ) use ( &$spec ): void {
			if ( ! is_array( $items ) || [] === $items ) {
				return;
			}
			$bucket = $spec['buckets'][ $kind ] ?? [
				'fields'  => [],
				'items'   => [],
				'sources' => [],
			];
			foreach ( $items as $item ) {
				if ( null === $item ) {
					continue;
				}
				$shape                     = self::shape( $item );
				$bucket['items'][ $shape ] = true;
				if ( 'map' !== $shape ) {
					continue;
				}
				foreach ( (array) $item as $field => $sub ) {
					$bucket['fields'][ (string) $field ] = $bucket['fields'][ (string) $field ] ?? [];
					if ( null !== $sub ) {
						$bucket['fields'][ (string) $field ][ self::shape( $sub ) ] = true;
					}
				}
			}
			$bucket['sources'][ $source ] = true;
			$spec['buckets'][ $kind ]     = $bucket;
		};
		$kind_of = static function ( array $attrs ) use ( $kind_attr, $type ): string {
			return '' === $kind_attr ? self::ANY : YSModuleTools::kind_of( [ 'attrs' => $attrs ], $kind_attr, $type );
		};

		// block.json：items（型別與 properties）、default、example。物件屬性看自己的 properties 與 additionalProperties。
		$items_def = ! $object && is_array( $def['items'] ?? null ) ? $def['items'] : [];
		$props     = $object ? ( is_array( $def['properties'] ?? null ) ? $def['properties'] : [] ) : ( is_array( $items_def['properties'] ?? null ) ? $items_def['properties'] : [] );
		$from      = $object ? 'block.json 的 properties' : 'block.json 的 items.properties';
		if ( $object ) {
			$extra        = $def['additionalProperties'] ?? null;
			$spec['open'] = true === $extra || is_array( $extra ); // 給 schema 也算允許其他子鍵。
		}
		foreach ( $props as $field => $schema ) {
			$field  = (string) $field;
			$schema = is_array( $schema ) ? self::field_schema( $schema ) : [];
			if ( [] !== $schema ) {
				$spec['props'][ $field ] = $schema; // 沒有型別的欄位只算認得，不核型別（rest_validate 沒有 type 會報 doing_it_wrong）。
			}
			$bucket                       = $spec['buckets'][ self::ANY ] ?? [
				'fields'  => [],
				'items'   => [],
				'sources' => [],
			];
			$bucket['fields'][ $field ]   = $bucket['fields'][ $field ] ?? [];
			$bucket['items']['map']       = true;
			$bucket['sources'][ $from ]   = true;
			$spec['buckets'][ self::ANY ] = $bucket;
			// 0.4.0-beta.3：schema 有寫的欄位（known() 以它為準）。
			$spec['schema'][ $field ] = true;
			$spec['schema_from']      = $from;
		}
		$item_types = array_map( 'strval', (array) ( $items_def['type'] ?? [] ) );
		if ( [] !== $item_types ) {
			$bucket = $spec['buckets'][ self::ANY ] ?? [
				'fields'  => [],
				'items'   => [],
				'sources' => [],
			];
			foreach ( $item_types as $item_type ) {
				$shape = 'object' === $item_type ? 'map' : ( 'array' === $item_type ? 'list' : ( in_array( $item_type, [ 'string', 'number', 'integer', 'boolean', 'rich-text' ], true ) ? 'scalar' : '' ) );
				if ( '' !== $shape ) {
					$bucket['items'][ $shape ] = true;
				}
			}
			$bucket['sources']['block.json 的 items'] = true;
			$spec['buckets'][ self::ANY ]             = $bucket;
		}
		$add( self::ANY, 'block.json 的 default', $wrap( $def['default'] ?? null ) );
		if ( is_array( $type->example ) && is_array( $type->example['attributes'] ?? null ) ) {
			$example = $type->example['attributes'];
			$add( $kind_of( $example ), 'block.json 的 example', $wrap( $example[ $key ] ?? null ) );
		}

		$slug = YSModuleRegistry::module_of_block( $name );
		// 0.4.0-beta.3：同模組各區塊 block.json 的 example.innerBlocks 裡的這個區塊（遞迴；例 hero-slider 的範例裡的 hero-slide）。
		foreach ( self::nested_block_examples( $slug, $name ) as $attrs ) {
			$add( $kind_of( $attrs ), 'block.json 的 example', $wrap( $attrs[ $key ] ?? null ) );
		}
		// 模組的範本 .json（[名稱, 屬性, 子區塊]）。
		foreach ( self::templates( $slug, $name ) as $attrs ) {
			$add( $kind_of( $attrs ), '模組範本檔', $wrap( $attrs[ $key ] ?? null ) );
		}
		// 註冊點或 ys_mcp_module_profile 的 examples。
		$n = 0;
		foreach ( (array) ( YSModuleRegistry::extra( $slug )['examples'] ?? [] ) as $example ) {
			foreach ( self::markup_attrs( (string) ( is_array( $example ) ? ( $example['markup'] ?? '' ) : '' ), $name ) as $attrs ) {
				if ( ++$n > self::SAMPLE_MAX ) {
					break 2;
				}
				$add( $kind_of( $attrs ), '模組的 examples', $wrap( $attrs[ $key ] ?? null ) );
			}
		}
		// SKILLS 的 .json 範例（範例自己寫了 kind、標記沒寫版型屬性時以範例為準）。
		// 0.4.0-beta.3：標記裡有這個區塊的範例都算（巢狀的子區塊，例 hero-slider 範例裡的 hero-slide）；範例的 kind 是外層區塊的版型，
		// 只套在 block 欄位就是這個區塊的範例。
		$n = 0;
		foreach ( self::skill_examples( $name ) as $example ) {
			$own = $name === (string) ( $example['block'] ?? '' );
			foreach ( self::markup_attrs( (string) ( $example['markup'] ?? '' ), $name ) as $attrs ) {
				if ( ++$n > self::SAMPLE_MAX ) {
					break 2;
				}
				if ( $own && '' !== $kind_attr && ! isset( $attrs[ $kind_attr ] ) && '' !== (string) ( $example['kind'] ?? '' ) ) {
					$attrs[ $kind_attr ] = (string) $example['kind'];
				}
				$add( $kind_of( $attrs ), 'SKILLS 範例', $wrap( $attrs[ $key ] ?? null ) );
			}
		}
		// 0.4.0-beta.3：SKILLS .md 的 code fence 裡的區塊標記（資訊字串標反例的不算）。
		foreach ( self::md_attrs( $name ) as $attrs ) {
			$add( $kind_of( $attrs ), self::MD_SOURCE, $wrap( $attrs[ $key ] ?? null ) );
		}
		// block_docs：「屬性[欄位/欄位]」（物件屬性是「屬性.子鍵」）；「- 版型：…」那一行的算那個版型（區塊有版型屬性時）。
		$doc = (string) ( YSModuleRegistry::extra( $slug )['block_docs'][ $name ] ?? '' );
		foreach ( self::doc_fields( $doc, $key, '' !== $kind_attr, $object ) as $kind => $fields ) {
			$bucket = $spec['buckets'][ $kind ] ?? [
				'fields'  => [],
				'items'   => [],
				'sources' => [],
			];
			foreach ( $fields as $field ) {
				$bucket['fields'][ $field ] = $bucket['fields'][ $field ] ?? [];
			}
			$bucket['items']['map']        = true;
			$bucket['sources']['block_docs'] = true;
			$spec['buckets'][ $kind ]      = $bucket;
		}

		self::$specs[ $name ][ $cache ] = $spec;
		return $spec;
	}

	/**
	 * 模組範本 .json 裡這個區塊的屬性（同一請求內快取；每個屬性的 spec() 共用，不重讀檔）。
	 *
	 * @param string $slug 模組代稱。
	 * @param string $name 區塊名。
	 * @return array<int, array<string, mixed>>
	 */
	private static function templates( string $slug, string $name ): array {
		if ( ! isset( self::$templates[ $name ] ) ) {
			self::$templates[ $name ] = YSModuleTools::template_attrs( $slug, $name, self::TEMPLATE_MAX );
		}
		return self::$templates[ $name ];
	}

	/**
	 * block_docs 裡寫的子欄位：版型（或 ANY）=> 欄位名。
	 * 格式：`items[ref/title/text]`（分隔可以是 / , ， 、 | 空白）；前面是英數或 . 的不算（例 `x.items[…]` 是物件屬性 x 的鍵）。
	 * 區塊有版型屬性時，以「- 版型：」或「* 版型：」開頭的那一行算那個版型；其他行不分版型。
	 * 物件屬性（$object，0.3.0-beta.8）：`x.count`、`x.layout` 這種「屬性.子鍵」，一樣是前面接英數、. 或 - 的不算。
	 *
	 * @param string $doc      說明。
	 * @param string $key      屬性鍵。
	 * @param bool   $has_kind 區塊有沒有版型屬性。
	 * @param bool   $object   物件屬性。
	 * @return array<string, string[]>
	 */
	private static function doc_fields( string $doc, string $key, bool $has_kind, bool $object = false ): array {
		$out = [];
		if ( '' === $doc || false === strpos( $doc, $key . ( $object ? '.' : '[' ) ) ) {
			return $out;
		}
		$pattern = $object
			? '/(?<![A-Za-z0-9_.\-])' . preg_quote( $key, '/' ) . '\.([A-Za-z_][A-Za-z0-9_-]{0,63})/u'
			: '/(?<![A-Za-z0-9_.\-])' . preg_quote( $key, '/' ) . '\[([^\]\n]{1,500})\]/u';
		foreach ( preg_split( '/\R/u', $doc ) ?: [] as $line ) {
			if ( ! preg_match_all( $pattern, $line, $m ) ) {
				continue;
			}
			$kind = self::ANY;
			if ( $has_kind && preg_match( '/^\s*[-*•]\s*([A-Za-z0-9][A-Za-z0-9_-]*)\s*[：:]/u', $line, $km ) ) {
				$kind = $km[1];
			}
			foreach ( $m[1] as $inner ) {
				foreach ( $object ? [ $inner ] : ( preg_split( '/[\/,，、|\s]+/u', $inner ) ?: [] ) as $field ) {
					if ( preg_match( '/^[A-Za-z_][A-Za-z0-9_-]{0,63}$/', $field ) ) {
						$out[ $kind ][] = $field;
					}
				}
			}
		}
		return array_map( static fn( $f ) => array_values( array_unique( $f ) ), $out );
	}

	/**
	 * 標記裡這個區塊的每個實例的屬性。
	 *
	 * @param string $markup 區塊標記。
	 * @param string $name   區塊名。
	 * @return array<int, array<string, mixed>>
	 */
	private static function markup_attrs( string $markup, string $name ): array {
		if ( '' === $markup || false === strpos( $markup, 'wp:' . preg_replace( '#^core/#', '', $name ) ) ) {
			return [];
		}
		$out  = [];
		$walk = static function ( array $blocks, int $level ) use ( &$walk, &$out, $name ): void {
			foreach ( $blocks as $block ) {
				if ( ! is_array( $block ) || $level > 30 || count( $out ) >= self::SAMPLE_MAX ) {
					continue;
				}
				if ( ( $block['blockName'] ?? '' ) === $name ) {
					$out[] = (array) ( $block['attrs'] ?? [] );
				}
				$walk( (array) ( $block['innerBlocks'] ?? [] ), $level + 1 );
			}
		};
		$walk( parse_blocks( $markup ), 0 );
		return $out;
	}

	/**
	 * SKILLS 的 .json 範例裡這個區塊的（出錯回空陣列）。
	 * 0.4.0-beta.3：block 欄位是它的排前面，再來是標記裡有它的（巢狀的子區塊）。
	 *
	 * @param string $name 區塊名。
	 * @return array<int, array<string, mixed>>
	 */
	private static function skill_examples( string $name ): array {
		if ( ! class_exists( YSSkillRepository::class ) ) {
			return [];
		}
		try {
			$examples = (array) ( YSSkillRepository::index( true )['examples'] ?? [] );
		} catch ( \Throwable $e ) {
			return [];
		}
		$needle = 'wp:' . preg_replace( '#^core/#', '', $name );
		$own    = [];
		$nested = [];
		foreach ( $examples as $example ) {
			if ( ! is_array( $example ) ) {
				continue;
			}
			if ( $name === ( $example['block'] ?? '' ) ) {
				$own[] = $example;
			} elseif ( false !== strpos( (string) ( $example['markup'] ?? '' ), $needle ) ) {
				$nested[] = $example;
			}
		}
		return array_merge( $own, $nested );
	}

	/**
	 * 0.4.0-beta.3：同模組各區塊（含自己）block.json 的 example.innerBlocks 裡這個區塊的屬性（遞迴，最多 NESTED_LEVEL_MAX 層、
	 * SAMPLE_MAX 個）。自己的 example.attributes 另外算（spec()）。
	 *
	 * @param string $slug 模組代稱。
	 * @param string $name 區塊名。
	 * @return array<int, array<string, mixed>>
	 */
	private static function nested_block_examples( string $slug, string $name ): array {
		$profile = '' !== $slug ? YSModuleRegistry::profile( $slug ) : null;
		if ( ! is_array( $profile ) || ! is_array( $profile['blocks'] ?? null ) ) {
			return [];
		}
		$registry = \WP_Block_Type_Registry::get_instance();
		$out      = [];
		$walk     = static function ( array $inner, int $level ) use ( &$walk, &$out, $name ): void {
			foreach ( $inner as $block ) {
				if ( ! is_array( $block ) || $level > self::NESTED_LEVEL_MAX || count( $out ) >= self::SAMPLE_MAX ) {
					continue;
				}
				if ( $name === ( $block['name'] ?? '' ) && is_array( $block['attributes'] ?? null ) ) {
					$out[] = $block['attributes'];
				}
				if ( is_array( $block['innerBlocks'] ?? null ) ) {
					$walk( $block['innerBlocks'], $level + 1 );
				}
			}
		};
		foreach ( array_keys( $profile['blocks'] ) as $block_name ) {
			$type = $registry->get_registered( (string) $block_name );
			if ( $type instanceof \WP_Block_Type && is_array( $type->example ) && is_array( $type->example['innerBlocks'] ?? null ) ) {
				$walk( $type->example['innerBlocks'], 0 );
			}
		}
		return $out;
	}

	/**
	 * 0.4.0-beta.3：SKILLS .md 的 code fence 裡這個區塊的每個實例的屬性（最多 SAMPLE_MAX 個；同一請求內快取）。
	 *
	 * @param string $name 區塊名。
	 * @return array<int, array<string, mixed>>
	 */
	private static function md_attrs( string $name ): array {
		if ( isset( self::$md_attrs[ $name ] ) ) {
			return self::$md_attrs[ $name ];
		}
		$out = [];
		foreach ( self::md_fences() as $fence ) {
			foreach ( self::markup_attrs( $fence, $name ) as $attrs ) {
				$out[] = $attrs;
				if ( count( $out ) >= self::SAMPLE_MAX ) {
					break 2;
				}
			}
		}
		self::$md_attrs[ $name ] = $out;
		return $out;
	}

	/**
	 * 0.4.0-beta.3：SKILLS（站台層與模組層、採用中的版本；共用層 YS MCP 內附的指引不算）.md 本文裡有區塊標記的 code fence。
	 * 本文照 skill-get 的方式重新讀檔（safe_path、read、parse_markdown，名稱要對得上）；最多讀 MD_FILES_MAX 個檔、收 MD_FENCES_MAX 段。
	 * 出錯回空陣列（同一請求內快取）。
	 *
	 * @return string[]
	 */
	private static function md_fences(): array {
		if ( null !== self::$md_fences ) {
			return self::$md_fences;
		}
		self::$md_fences = [];
		if ( ! class_exists( YSSkillRepository::class ) ) {
			return [];
		}
		try {
			$skills = (array) ( YSSkillRepository::index( true )['skills'] ?? [] );
			$files  = 0;
			$out    = [];
			foreach ( $skills as $skill ) {
				if ( ! is_array( $skill ) || ! empty( $skill['shadowed'] ) || 'shared' === (string) ( $skill['layer'] ?? '' ) ) {
					continue;
				}
				if ( ++$files > self::MD_FILES_MAX ) {
					break;
				}
				$dir    = (string) ( $skill['dir'] ?? '' );
				$anchor = (string) ( $skill['anchor'] ?? '' );
				$path   = YSSkillScanner::safe_path( $dir, (string) ( $skill['rel'] ?? '' ), $anchor );
				if ( is_wp_error( $path ) ) {
					continue;
				}
				$text = YSSkillScanner::read( (string) $path, $dir, $anchor );
				if ( null === $text || false === strpos( $text, '<!-- wp:' ) ) {
					continue;
				}
				$parsed = YSSkillParser::parse_markdown( $text );
				if ( ! is_array( $parsed['skill'] ) || (string) ( $parsed['skill']['name'] ?? '' ) !== (string) ( $skill['name'] ?? '' ) ) {
					continue;
				}
				foreach ( self::fences( (string) $parsed['body'] ) as $fence ) {
					$out[] = $fence;
					if ( count( $out ) >= self::MD_FENCES_MAX ) {
						break 2;
					}
				}
			}
		} catch ( \Throwable $e ) {
			return [];
		}
		self::$md_fences = $out;
		return $out;
	}

	/**
	 * 0.4.0-beta.3：Markdown 裡有區塊標記（<!-- wp:）的 code fence 內容（``` 或 ~~~，三個以上、前面最多 3 個空白；
	 * 結尾要同一種符號、至少一樣長）。沒關起來的 fence 不算；資訊字串標反例的不算（negative_fence()）。
	 *
	 * @param string $text Markdown 本文。
	 * @return string[]
	 */
	public static function fences( string $text ): array {
		$out  = [];
		$open = '';
		$info = '';
		$buf  = [];
		foreach ( explode( "\n", str_replace( [ "\r\n", "\r" ], "\n", $text ) ) as $line ) {
			if ( '' === $open ) {
				if ( preg_match( '/^ {0,3}(`{3,}|~{3,})(.*)$/', $line, $m ) && ( '~' === $m[1][0] || false === strpos( $m[2], '`' ) ) ) {
					$open = $m[1];
					$info = trim( $m[2] );
					$buf  = [];
				}
				continue;
			}
			if ( preg_match( '/^ {0,3}(' . preg_quote( $open[0], '/' ) . '{' . strlen( $open ) . ',})[ \t]*$/', $line ) ) {
				$body = implode( "\n", $buf );
				if ( false !== strpos( $body, '<!-- wp:' ) && ! self::negative_fence( $info ) ) {
					$out[] = $body;
				}
				$open = '';
				continue;
			}
			$buf[] = $line;
		}
		return $out;
	}

	/**
	 * 0.4.0-beta.3：code fence 的資訊字串是不是標了反例（FENCE_NEGATIVE；英文字不分大小寫、要是獨立的字）。
	 *
	 * @param string $info 資訊字串（``` 後面那段）。
	 */
	public static function negative_fence( string $info ): bool {
		if ( '' === $info ) {
			return false;
		}
		$lower = strtolower( $info );
		foreach ( self::FENCE_NEGATIVE as $word ) {
			if ( preg_match( '/^[a-z\']+$/', $word ) ) {
				if ( preg_match( '/(?<![a-z])' . preg_quote( $word, '/' ) . '(?![a-z])/', $lower ) ) {
					return true;
				}
			} elseif ( false !== strpos( $info, $word ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * items.properties 的欄位定義 → rest_validate_value_from_schema 用的 schema（rich-text 當 string；沒有型別就不核型別）。
	 *
	 * @param array<string, mixed> $schema 欄位定義。
	 * @return array<string, mixed>
	 */
	private static function field_schema( array $schema ): array {
		$out = [];
		if ( isset( $schema['type'] ) ) {
			$types = array_map( static fn( $t ) => 'rich-text' === $t ? 'string' : (string) $t, (array) $schema['type'] );
			$types = array_values( array_intersect( $types, [ 'string', 'number', 'integer', 'boolean', 'object', 'array', 'null' ] ) );
			if ( [] !== $types ) {
				$out['type'] = 1 === count( $types ) ? $types[0] : $types;
			}
		}
		if ( isset( $schema['enum'] ) && is_array( $schema['enum'] ) ) {
			$out['enum'] = $schema['enum'];
		}
		return $out;
	}

	/**
	 * 值的形狀：scalar（文字、數字、布林）、list（清單）、map（物件）、empty（空陣列或空物件，清單或物件都算）。
	 *
	 * @param mixed $value 值。
	 */
	private static function shape( $value ): string {
		if ( is_object( $value ) ) {
			return [] === get_object_vars( $value ) ? 'empty' : 'map';
		}
		if ( is_array( $value ) ) {
			if ( [] === $value ) {
				return 'empty';
			}
			return array_keys( $value ) === range( 0, count( $value ) - 1 ) ? 'list' : 'map'; // 同 array_is_list（PHP 8.1）；外掛要支援 8.0。
		}
		return 'scalar';
	}

	/**
	 * 形狀相容：空陣列（空物件）跟清單、物件都相容；範例只有空的時候什麼都收。
	 *
	 * @param string              $shape 值的形狀。
	 * @param array<string, bool> $want  定義的形狀。
	 */
	private static function shape_ok( string $shape, array $want ): bool {
		if ( isset( $want[ $shape ] ) ) {
			return true;
		}
		if ( 'empty' === $shape ) {
			return isset( $want['list'] ) || isset( $want['map'] );
		}
		return [ 'empty' ] === array_keys( $want );
	}

	/**
	 * 1.8.0：訊息開頭的位置：「wp:區塊 的 屬性路徑」，有版型時後面加（kind=…）。
	 *
	 * @param string $name 區塊名。
	 * @param string $path 屬性路徑（例 items[0].title）。
	 * @param string $kind 「kind=picks」這種標示（沒有版型空字串）。
	 */
	private static function where( string $name, string $path, string $kind = '' ): string {
		$where = sprintf( /* translators: 1: 區塊名 2: 屬性路徑 */ __( 'wp:%1$s 的 %2$s', 'ys-mcp' ), $name, $path );
		return '' !== $kind ? sprintf( /* translators: 1: 位置 2: 版型 */ __( '%1$s（%2$s）', 'ys-mcp' ), $where, $kind ) : $where;
	}

	/**
	 * 1.8.0：定義來源的顯示名稱（spec() 記的是原文，輸出時才換成目前語言）。
	 *
	 * @param string[] $sources 來源。
	 */
	private static function source_list( array $sources ): string {
		$labels = [
			'block.json 的 properties'       => __( 'block.json 的 properties', 'ys-mcp' ),
			'block.json 的 items.properties' => __( 'block.json 的 items.properties', 'ys-mcp' ),
			'block.json 的 items'            => __( 'block.json 的 items', 'ys-mcp' ),
			'block.json 的 default'          => __( 'block.json 的 default', 'ys-mcp' ),
			'block.json 的 example'          => __( 'block.json 的 example', 'ys-mcp' ),
			'模組範本檔'                     => __( '模組範本檔', 'ys-mcp' ),
			'模組的 examples'                => __( '模組的 examples', 'ys-mcp' ),
			'SKILLS 範例'                    => __( 'SKILLS 範例', 'ys-mcp' ),
			self::MD_SOURCE                  => __( 'SKILLS 的 .md 標記', 'ys-mcp' ),
		];
		return implode( __( '、', 'ys-mcp' ), array_map( static fn( $source ) => $labels[ $source ] ?? $source, $sources ) );
	}

	/**
	 * 形狀的說法（1.8.0 起跟著目前語言）。
	 *
	 * @param array<string, bool> $shapes 形狀。
	 */
	private static function shape_label( array $shapes ): string {
		$names = [
			'scalar' => __( '文字或數字', 'ys-mcp' ),
			'list'   => __( '清單（[…]）', 'ys-mcp' ),
			'map'    => __( '物件（{欄位: 值}）', 'ys-mcp' ),
			'empty'  => __( '空陣列', 'ys-mcp' ),
		];
		$out   = [];
		foreach ( array_keys( $shapes ) as $shape ) {
			if ( 'empty' !== $shape || 1 === count( $shapes ) ) {
				$out[] = $names[ $shape ] ?? $shape;
			}
		}
		return implode( __( '或', 'ys-mcp' ), $out );
	}

	/**
	 * 值裡物件項目用到的欄位名。
	 *
	 * @param array<mixed> $value 值。
	 * @return string[]
	 */
	private static function fields_of( array $value ): array {
		$out = [];
		foreach ( $value as $item ) {
			if ( is_array( $item ) || is_object( $item ) ) {
				foreach ( array_keys( (array) $item ) as $field ) {
					$out[ (string) $field ] = true;
				}
			}
		}
		return array_keys( $out );
	}
}
