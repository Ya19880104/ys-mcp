<?php
/**
 * 記住成功註冊過的模組，註冊失效時模組工具不開放它的資料表與設定（1.7.0）
 *
 * 註冊的回呼拋出例外、沒有掛上、代稱寫錯、跟別人撞名、契約版本不支援時，這個請求就當它沒註冊。以前會退回自動偵測：
 * 前綴相同的表與設定全部可以查，宣告過的個資、唯讀、核准等級都不套用。現在：
 * - 永不開放的表（註冊的 closed_tables）：任何情況都查不到，不管是哪個模組要查、模組還在不在。
 * - 成功註冊過、現在註冊沒有生效的模組：資料表查詢與模組的設定工具都不開放（通用的 option-get 另外授權，不在這裡管）；它前綴的也不會改算到前綴比較短的別的模組。
 *   從來沒有成功過、但這個請求看得出它要註冊只是出錯的，也一樣。
 * - 宣告過「永遠要核准」的工具照樣永遠要核准。不知道宣告了什麼的（從來沒有成功過、或紀錄是舊格式），它自己的非唯讀工具一律永遠要核准。
 * - 註冊修好就照註冊；真的不註冊了，網站管理員在後台「模組註冊」改回自動偵測（released）。永不開放的表、永遠要核准的工具
 *   這時還留著，要另外再清一次。
 *
 * 失效時拿不到宣告，所以成功註冊時把前綴、永不開放的表、工具的核准等級記在設定表（鍵 module_memory，以完整身分
 * YSModuleOwnership::identity() 為鍵）。內容變了才寫；核准前驗證與預覽（YSReadOnlyGuard）不寫；資料庫讀不到舊紀錄時也不寫，
 * 免得蓋掉別的模組的。
 *
 * 只在後台頁面掛註冊的模組，後台看起來是採用中，AI 連線時卻收不到。note_connection() 在 AI 連線時把「沒收到」記下來（missed），
 * 後台才看得到；AI 連線收到之後清掉。改回自動偵測也是 AI 連線收到註冊才結束，後台收到不算。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Security\YSReadOnlyGuard;
use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

final class YSModuleMemory {

	/** 設定鍵。 */
	private const KEY = 'module_memory';

	/** 最多記幾個模組（超過時丟最早記的）。 */
	private const MAX = 200;

	/** 一個模組最多記幾個工具。 */
	private const MAX_TOOLS = 300;

	/** 這些註冊問題＝這個模組要註冊，但沒有收下。 */
	private const LOST_CODES = [ 'exception', 'slug_mismatch', 'slug_collision', 'contract_missing', 'contract_unsupported', 'late', 'owner_unknown' ];

	/** AI 連線剛收到過註冊，多久內不再記「沒收到」（秒）：註冊程式有條件時，才不會每個連線都寫一次。 */
	private const QUIET = 600;

	/** AI 連線一直收不到時，多久更新一次時間（秒）。 */
	private const REFRESH = 86400;

	/** 後台顯示多久以內的「AI 連線沒收到」（秒）：之後都沒有再發生就不提了。 */
	private const SHOW = 604800;

	/** @var array<string, array<string, mixed>>|null 這個請求讀到的紀錄（身分 => 一筆）；null＝還沒讀。 */
	private static ?array $rows = null;

	/** @var bool 紀錄讀不到（資料庫沒有正常回覆）。 */
	private static bool $unreadable = false;

	/** @var array{0: string, 1: array<string, string>}|null vague() 的結果（收件狀態 => 身分 => 代稱）。 */
	private static ?array $vague = null;

	/** 清同一請求內讀到的紀錄（註冊點重置時一起清）。 */
	public static function reset(): void {
		self::$rows       = null;
		self::$unreadable = false;
		self::$vague      = null;
	}

	/* ───────────── 記住 ───────────── */

	/**
	 * 記一筆成功的註冊（宣告跟記過的一樣就不寫）。管理員的解除、AI 連線的狀態照原樣留著：後台收到註冊，不代表 AI 連線也收得到。
	 *
	 * @param string                $id       完整身分。
	 * @param string                $slug     代稱。
	 * @param string                $name     顯示名稱。
	 * @param string[]              $prefixes 自己的前綴（不看別人有沒有撞）。
	 * @param string[]              $closed   永不開放的表（不含資料表前綴）。
	 * @param array<string, string> $tools    工具 => 宣告的核准等級（always、approval）。
	 */
	public static function remember( string $id, string $slug, string $name, array $prefixes, array $closed, array $tools ): void {
		if ( YSReadOnlyGuard::active() ) {
			return;
		}
		$row  = self::clean( [ 'slug' => $slug, 'name' => $name, 'prefixes' => $prefixes, 'closed' => $closed, 'tools' => $tools, 'time' => time() ] );
		$told = [ 'slug' => 1, 'prefixes' => 1, 'closed' => 1, 'tools' => 1 ]; // 名稱不比：可能跟著語系變。
		$same = static fn( ?array $rows ): bool => null === $rows || ( isset( $rows[ $id ] ) && array_intersect_key( $rows[ $id ], $told ) === array_intersect_key( $row, $told ) );
		if ( $same( self::rows() ) ) {
			return;
		}
		self::reset(); // 寫之前重讀：別的請求可能剛寫過。
		$rows = self::rows();
		if ( ! $same( $rows ) ) {
			self::save( [ $id => array_intersect_key( $rows[ $id ] ?? [], [ 'released' => 1, 'missed' => 1, 'met' => 1 ] ) + $row ] + (array) $rows );
		}
	}

	/**
	 * AI 連線時記下哪些模組沒有收到註冊；收到了就清掉。狀態沒變不寫資料庫（YSMcpServer::dispatch() 用）。
	 * 收到註冊、但還沒有紀錄的（剛升級，或那次連線沒有程式問到模組）順便驗證並記一次：不然下一次註冊沒有掛上時，不知道哪些表不能開放。
	 */
	public static function note_connection(): void {
		$rows = self::rows();
		if ( null === $rows ) {
			return;
		}
		foreach ( YSModuleRegistrations::registered() as $slug => $reg ) {
			if ( ! isset( $rows[ $reg['id'] ] ) ) {
				YSModuleRegistrations::module( (string) $slug ); // 驗證完會記（remember()）。
			}
		}
		$rows = (array) self::rows();
		if ( [] === $rows || self::connected( $rows ) === $rows ) {
			return;
		}
		self::reset(); // 寫之前重讀。
		$rows = self::rows();
		if ( null !== $rows ) {
			self::save( self::connected( $rows ) );
		}
	}

	/**
	 * 照這個請求（AI 連線）收到的註冊更新狀態。
	 *
	 * @param array<string, array<string, mixed>> $rows 全部紀錄。
	 * @return array<string, array<string, mixed>>
	 */
	private static function connected( array $rows ): array {
		$got = self::received();
		$now = time();
		foreach ( $rows as $id => $row ) {
			if ( isset( $got[ $id ] ) ) {
				if ( 1 === $row['released'] || $row['missed'] > 0 ) {
					$rows[ $id ] = array_replace( $row, [ 'released' => 0, 'missed' => 0, 'met' => $now ] );
				}
			} elseif ( 0 === $row['released'] && self::id_of( $row['slug'] ) === $id && $now - max( $row['missed'], $row['met'] ) >= ( $row['missed'] > 0 ? self::REFRESH : self::QUIET ) ) {
				$rows[ $id ]['missed'] = $now;
			}
		}
		return $rows;
	}

	/* ───────────── 給資料表、設定查詢用 ───────────── */

	/**
	 * 永不開放的表：表名（小寫、不含資料表前綴）=> 是哪個模組宣告的。
	 * 這個請求收到的註冊以現在的宣告為準（被黑名單排除的也算），其他的看紀錄。
	 *
	 * @return array<string, string>
	 */
	public static function closed(): array {
		$out = [];
		$now = [];
		foreach ( YSModuleRegistrations::registered() as $slug => $reg ) {
			$mod = YSModuleRegistrations::module( (string) $slug );
			if ( null === $mod ) {
				continue;
			}
			if ( ! in_array( $mod['status'], [ 'pending', 'error' ], true ) ) {
				$now[ $reg['id'] ] = true;
			}
			$out += array_fill_keys( (array) $mod['closed_tables'], (string) $mod['name'] );
		}
		foreach ( array_diff_key( (array) self::rows(), $now ) as $row ) {
			$out += array_fill_keys( $row['closed'], $row['name'] );
		}
		return $out;
	}

	/**
	 * 拿掉永不開放的表。
	 *
	 * @param string[] $tables 資料表全名。
	 * @return string[]
	 */
	public static function without_closed( array $tables ): array {
		$closed = [] === $tables ? [] : self::closed();
		return [] === $closed ? $tables : array_values( array_filter( $tables, static fn( string $full ): bool => ! isset( $closed[ self::bare( $full ) ] ) ) );
	}

	/**
	 * 模組的註冊是不是沒有生效。
	 *
	 * @param string $slug 代稱。
	 * @return string 原因（給人看的一句話）；空字串＝沒有這回事（註冊正常，或本來就是自動偵測的）。
	 */
	public static function lost( string $slug ): string {
		$slug = strtolower( $slug );
		if ( YSModuleRegistrations::is_active( $slug ) ) {
			return '';
		}
		$rows = self::rows();
		if ( null === $rows ) {
			return '讀不到模組註冊的紀錄，資料庫沒有正常回覆';
		}
		$row = $rows[ self::id_of( $slug ) ] ?? null;
		if ( null !== $row && 1 === $row['released'] ) {
			return '';
		}
		$error = self::error_of( $slug );
		$known = null !== $row || [] !== array_filter( $rows, static fn( array $one ): bool => $slug === $one['slug'] && 0 === $one['released'] );
		if ( '' !== $error ) {
			return YSModuleRegistrations::ERROR_LABELS[ $error ];
		}
		return $known ? '這次連線沒有收到它的註冊；後台頁面收得到的話，是註冊程式只在後台頁面執行，要改成每個請求都執行' : '';
	}

	/**
	 * 註冊沒有生效時，查資料表、讀寫設定的錯誤（1.7.0）；null＝沒有這回事。
	 *
	 * @param string $slug 代稱。
	 */
	public static function lost_error( string $slug ): ?\WP_Error {
		$lost = self::lost( $slug );
		return '' === $lost ? null : new \WP_Error( 'ys_mcp_module_registration_lost', '模組 ' . $slug . ' 的註冊沒有生效（' . $lost . '），模組工具先不能讀寫它的設定、查它的資料表。請網站管理員到「MCP 系統設定 → 模組註冊」看原因，由模組開發者修好；這個模組以後都不註冊的話，在那裡改回自動偵測。' );
	}

	/**
	 * 這個名稱（資料表、設定）屬於哪個註冊沒有生效的模組：它的前綴要比要查的模組長才算。
	 * 一樣長時看前綴是誰的本名：它的代稱就是這個前綴才算（同一外掛的另一份、Text Domain 寫它的附加外掛，不能接手它的內容）；
	 * 只是 Text Domain 或 prefixes 寫到的不算，附加外掛停用不能害母外掛自己的也查不到。
	 *
	 * @param string $bare 名稱（小寫；資料表不含資料表前綴）。
	 * @param int    $own  要查的模組符合的前綴長度。
	 * @return string 模組名稱；空字串＝沒有。
	 */
	public static function held_by( string $bare, int $own ): string {
		foreach ( (array) self::rows() as $id => $row ) {
			$length = YSModuleSource::owns_name( $bare, $row['prefixes'] );
			$named  = YSModuleSource::normalize( 0 === strpos( $row['slug'], 'theme-' ) ? substr( $row['slug'], 6 ) : $row['slug'] );
			$its    = $length > $own || ( $length > 0 && $length === $own && YSModuleSource::owns_name( $bare, [ $named ] ) === $length );
			if ( 0 === $row['released'] && $its && ! ( YSModuleRegistrations::is_active( $row['slug'] ) && self::id_of( $row['slug'] ) === $id ) ) {
				return $row['name'];
			}
		}
		return '';
	}

	/**
	 * 設定被別的、註冊沒有生效的模組擋住時的錯誤（1.7.0）；null＝沒有被擋。
	 *
	 * @param string $slug 要查的模組。
	 * @param string $name 設定名稱。
	 */
	public static function held_option_error( string $slug, string $name ): ?\WP_Error {
		$held = YSModuleRegistrations::is_active( $slug ) ? '' : self::held_by( strtolower( $name ), YSModuleRegistry::owns_length( $slug, strtolower( $name ) ) );
		return '' === $held ? null : new \WP_Error( 'ys_mcp_module_option_held', '「' . mb_substr( $name, 0, 191 ) . '」看名稱是模組「' . $held . '」的設定，那個模組的註冊現在沒有生效，所以不開放，也不會算到別的模組。請網站管理員到「MCP 系統設定 → 模組註冊」處理。' );
	}

	/**
	 * 去掉資料表前綴的表名（小寫）。
	 *
	 * @param string $table 全名或短名。
	 */
	public static function bare( string $table ): string {
		global $wpdb;
		$table  = strtolower( $table );
		$prefix = strtolower( (string) $wpdb->prefix );
		return '' !== $prefix && 0 === strpos( $table, $prefix ) ? substr( $table, strlen( $prefix ) ) : $table;
	}

	/* ───────────── 給工具的核准等級用 ───────────── */

	/**
	 * 註冊沒有生效的模組，它的工具要多嚴（1.7.0；YSModuleRegistrations::ability_approval() 用）。這次有收到註冊的模組不看紀錄。
	 * 改回自動偵測之後，紀錄裡的核准等級照樣有效。宣告的是別人的工具時，那個模組停用或移除之後就不算了。
	 *
	 * @param string $name ability 名稱。
	 * @return string always、approval 或空字串。
	 */
	public static function tool_approval( string $name ): string {
		$levels = [];
		foreach ( array_diff_key( (array) self::rows(), self::received() ) as $id => $row ) {
			if ( isset( $row['tools'][ $name ] ) && ( self::id_of( $row['slug'] ) === $id || in_array( self::owner_of_tool( $name ), [ '', $id ], true ) ) ) {
				$levels[] = $row['tools'][ $name ];
			}
		}
		if ( in_array( 'always', $levels, true ) || self::is_vague_tool( $name ) ) {
			return 'always';
		}
		return in_array( 'approval', $levels, true ) ? 'approval' : '';
	}

	/**
	 * 是不是「註冊沒有生效、又不知道宣告了什麼」的模組自己的非唯讀工具：執行回呼在它的檔案裡，或命名空間就是它的代稱。
	 *
	 * @param string $name ability 名稱。
	 */
	private static function is_vague_tool( string $name ): bool {
		$vague   = self::vague();
		$ability = [] !== $vague && function_exists( 'wp_has_ability' ) && wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
		if ( ! $ability instanceof \WP_Ability || YSAbilityPolicy::RISK_READ === YSAbilityPolicy::risk( $ability ) ) {
			return false;
		}
		return isset( $vague[ self::owner_of_tool( $name ) ] )
			|| in_array( YSModuleSource::normalize( (string) strtok( $name, '/' ) ), array_map( [ YSModuleSource::class, 'normalize' ], $vague ), true );
	}

	/**
	 * 工具的執行回呼在哪個模組的檔案裡（完整身分；工具沒有註冊、看不出來時是空字串）。
	 *
	 * @param string $name ability 名稱。
	 */
	private static function owner_of_tool( string $name ): string {
		$ability = function_exists( 'wp_has_ability' ) && wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
		$file    = $ability instanceof \WP_Ability ? YSModuleRegistrations::callback_file( YSModuleRegistrations::execute_callback( $ability ) ) : '';
		return '' === $file ? '' : (string) ( YSModuleOwnership::owner_of_file( $file )['id'] ?? '' );
	}

	/**
	 * 註冊沒有生效、又不知道宣告了什麼的模組：這次出錯而且從來沒有成功過的、紀錄是舊格式的；紀錄讀不到時，全部偵測到的模組都算。
	 *
	 * @return array<string, string> 身分 => 代稱。
	 */
	private static function vague(): array {
		$key = count( YSModuleRegistrations::errors() ) . ( YSModuleRegistrations::collecting() ? '+' : '' );
		if ( null !== self::$vague && $key === self::$vague[0] ) {
			return self::$vague[1];
		}
		$rows = self::rows();
		$out  = [];
		foreach ( array_keys( YSModuleDetector::modules() ) as $slug ) {
			$id  = self::id_of( (string) $slug );
			$row = $rows[ $id ] ?? null;
			if ( null === $rows || ( null !== $row && 0 === $row['released'] && null === $row['tools'] ) ) {
				$out[ $id ] = (string) $slug;
			}
		}
		foreach ( YSModuleRegistrations::errors() as $error ) {
			if ( '' !== $error['slug'] && in_array( $error['code'], self::LOST_CODES, true ) ) {
				foreach ( array_diff( YSModuleOwnership::identities_of( $error['slug'] ), array_keys( (array) $rows ) ) as $id ) {
					$out[ $id ] = $error['slug'];
				}
			}
		}
		self::$vague = [ $key, array_diff_key( $out, self::received() ) ];
		return self::$vague[1];
	}

	/* ───────────── 後台 ───────────── */

	/**
	 * 後台要列的：註冊沒有生效的、AI 連線時沒有收到的（後台收得到），與已經改回自動偵測、還有東西要說的模組。
	 *
	 * @return array<string, array{slug: string, name: string, why: string, closed: string[], always: string[], vague: bool, released: bool, here: bool, step: string}>
	 *         身分 => 一筆；vague＝不知道宣告了什麼；here＝後台這個請求收得到它的註冊；step＝可以按的下一步（detect、clear 或空字串）。
	 */
	public static function admin_rows(): array {
		$out  = [];
		$rows = (array) self::rows();
		foreach ( YSModuleDetector::modules() as $slug => $info ) { // 從來沒有成功過、這次出錯的。
			$id = self::id_of( (string) $slug );
			if ( ! isset( $rows[ $id ] ) && '' !== self::error_of( (string) $slug ) && ! YSModuleRegistrations::is_registered( (string) $slug ) ) {
				$rows[ $id ] = self::clean( [ 'slug' => (string) $slug, 'name' => YSModuleDetector::display_name( $info ) ] );
			}
		}
		$received = self::received();
		foreach ( $rows as $id => $row ) {
			$here     = isset( $received[ $id ] );
			$released = 1 === $row['released'];
			$always   = array_keys( (array) $row['tools'], 'always', true );
			$kept     = [] !== $row['closed'] || [] !== $always;
			if ( $here ? ! $released && time() - $row['missed'] >= self::SHOW : $released && ! $kept ) {
				continue;
			}
			$out[ (string) $id ] = [
				'slug'     => $row['slug'],
				'name'     => $row['name'],
				'why'      => $here ? self::why_ai( $row ) : self::why( (string) $id, $row['slug'] ),
				'closed'   => $row['closed'],
				'always'   => $always,
				'vague'    => null === $row['tools'] && ! $released,
				'released' => $released,
				'here'     => $here,
				// 後台收得到註冊的，清掉紀錄也會馬上再記一次，所以不給清。
				'step'     => $released ? ( $here ? '' : 'clear' ) : 'detect',
			];
		}
		return $out;
	}

	/**
	 * 管理員解除。detect＝改回自動偵測（永不開放的表、永遠要核准的工具留著）；clear＝把留著的也清掉（要先改回自動偵測）。
	 *
	 * @param string $id   完整身分。
	 * @param string $step detect 或 clear。
	 * @return true|\WP_Error
	 */
	public static function release( string $id, string $step ) {
		self::reset();
		$rows = self::rows();
		$row  = self::admin_rows()[ $id ] ?? null;
		if ( null === $rows || null === $row || $step !== $row['step'] ) {
			return new \WP_Error( 'ys_mcp_module_release', null === $rows ? __( '讀不到模組註冊的紀錄，沒有變更，請再試一次。', 'ys-mcp' ) : __( '這個模組的狀態已經變了，沒有變更。請重新整理這一頁再看。', 'ys-mcp' ) );
		}
		$new  = array_replace( $rows[ $id ] ?? self::clean( $row ), [ 'released' => 1, 'missed' => 0, 'time' => time() ], 'clear' === $step ? [ 'closed' => [], 'tools' => [] ] : [] );
		$keep = array_diff_key( $rows, [ $id => 1 ] );
		// 模組已經不在站上，也沒有要留著的限制：不用再記。
		$gone = [] === $new['closed'] && ! in_array( 'always', (array) $new['tools'], true ) && ! in_array( $id, YSModuleOwnership::identities_of( $row['slug'] ), true );
		return self::save( $gone ? $keep : [ $id => $new ] + $keep ) ? true : new \WP_Error( 'ys_mcp_module_release', __( '沒有存進資料庫，請再試一次。', 'ys-mcp' ) );
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 設定值的清理（YSSettings::sanitize() 用）。
	 *
	 * @param mixed $value 原始值。
	 * @return array<string, array<string, mixed>>
	 */
	public static function normalize( $value ): array {
		$out = [];
		foreach ( is_array( $value ) ? $value : [] as $id => $row ) {
			if ( is_string( $id ) && strlen( $id ) <= 200 && is_array( $row ) && is_string( $row['slug'] ?? null ) && '' !== $row['slug'] ) {
				$out[ $id ] = self::clean( $row );
			}
		}
		if ( count( $out ) > self::MAX ) {
			uasort( $out, static fn( array $a, array $b ): int => $b['time'] <=> $a['time'] );
			$out = array_slice( $out, 0, self::MAX, true );
		}
		return $out;
	}

	/**
	 * 一筆紀錄的固定格式。沒有 tools 的（舊格式、從來沒有成功註冊過）是 null：不知道宣告了什麼。
	 *
	 * @param array<string, mixed> $row 原始。
	 * @return array{slug: string, name: string, prefixes: string[], closed: string[], tools: array<string, string>|null, released: int, missed: int, met: int, time: int}
	 */
	private static function clean( array $row ): array {
		$names = static function ( $list ): array {
			$list = array_filter( is_array( $list ) ? $list : [], static fn( $one ): bool => is_string( $one ) && 1 === preg_match( '/^[a-z0-9_]{1,64}$/', $one ) );
			$list = array_values( array_unique( $list ) );
			sort( $list );
			return $list;
		};
		$name  = is_string( $row['name'] ?? null ) ? $row['name'] : '';
		$tools = null;
		if ( is_array( $row['tools'] ?? null ) ) {
			$tools = array_filter( $row['tools'], static fn( $level, $tool ): bool => in_array( $level, [ 'always', 'approval' ], true ) && 1 === preg_match( '#^[a-z0-9-]+(?:/[a-z0-9-]+)+$#', (string) $tool ), ARRAY_FILTER_USE_BOTH );
			ksort( $tools, SORT_STRING );
			$tools = array_slice( $tools, 0, self::MAX_TOOLS, true );
		}
		return [
			'slug'     => strtolower( (string) $row['slug'] ),
			'name'     => '' !== $name ? $name : (string) $row['slug'],
			'prefixes' => $names( $row['prefixes'] ?? [] ),
			'closed'   => $names( $row['closed'] ?? [] ),
			'tools'    => $tools,
			'released' => empty( $row['released'] ) ? 0 : 1,
			'missed'   => (int) ( $row['missed'] ?? 0 ),
			'met'      => (int) ( $row['met'] ?? 0 ),
			'time'     => (int) ( $row['time'] ?? 0 ),
		];
	}

	/**
	 * 全部紀錄；null＝資料庫讀不到。YSSettings 讀失敗時回預設值，看不出是「沒有紀錄」還是「讀不到」，所以自己查。
	 *
	 * @return array<string, array<string, mixed>>|null
	 */
	private static function rows(): ?array {
		if ( null === self::$rows && ! self::$unreadable ) {
			global $wpdb;
			$table  = YSTableMaker::table( 'settings' );
			$before = $wpdb->suppress_errors( true );
			$json   = $wpdb->get_var( $wpdb->prepare( "SELECT setting_value FROM {$table} WHERE setting_key = %s", self::KEY ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定
			$wpdb->suppress_errors( $before );
			self::$unreadable = '' !== (string) $wpdb->last_error;
			self::$rows       = self::$unreadable ? null : self::normalize( json_decode( (string) $json, true ) );
		}
		return self::$rows;
	}

	/**
	 * 寫回全部紀錄。
	 *
	 * @param array<string, array<string, mixed>> $rows 全部。
	 */
	private static function save( array $rows ): bool {
		$ok = YSSettings::set( self::KEY, $rows );
		self::reset();
		return $ok;
	}

	/**
	 * 這個請求收下註冊的模組。
	 *
	 * @return array<string, bool> 身分 => true。
	 */
	private static function received(): array {
		return array_fill_keys( array_column( YSModuleRegistrations::registered(), 'id' ), true );
	}

	/**
	 * 模組清單裡這個代稱的完整身分（不在清單裡回空字串）。
	 *
	 * @param string $slug 代稱。
	 */
	private static function id_of( string $slug ): string {
		$info = YSModuleDetector::modules()[ $slug ] ?? null;
		return is_array( $info ) ? YSModuleDetector::identity_of( $info, $slug ) : '';
	}

	/**
	 * 這個請求裡，這個模組的註冊為什麼沒有收下：錯誤代碼（空字串＝沒有這種錯誤）。
	 * 1.8.0：回代碼不回文字；回給 AI 的用 ERROR_LABELS（中文），後台顯示的用 error_labels()。
	 *
	 * @param string $slug 代稱。
	 */
	private static function error_of( string $slug ): string {
		foreach ( YSModuleRegistrations::errors() as $error ) {
			if ( $slug === $error['slug'] && in_array( $error['code'], self::LOST_CODES, true ) ) {
				return (string) $error['code'];
			}
		}
		return '';
	}

	/**
	 * 後台寫的原因：後台這次也沒有收到註冊。
	 *
	 * @param string $id   完整身分。
	 * @param string $slug 代稱。
	 */
	private static function why( string $id, string $slug ): string {
		$error = self::error_of( $slug );
		if ( '' !== $error ) {
			return sprintf( /* translators: %s: 註冊問題的名稱 */ __( '%s（詳細說明在下面的「註冊問題」）', 'ys-mcp' ), YSModuleRegistrations::error_labels()[ $error ] );
		}
		if ( self::id_of( $slug ) === $id ) {
			return __( '這次沒有收到它的註冊。請把這段文字轉給模組的開發者：註冊程式要在每個請求都執行，不能只在某些頁面', 'ys-mcp' );
		}
		return in_array( $id, YSModuleOwnership::identities_of( $slug ), true ) ? __( '模組沒有啟用，或不在模組清單', 'ys-mcp' ) : __( '模組已經不在站上', 'ys-mcp' );
	}

	/**
	 * 後台寫的原因：後台收得到註冊，但 AI 連線時沒有。
	 *
	 * @param array<string, mixed> $row 紀錄。
	 */
	private static function why_ai( array $row ): string {
		if ( 1 === $row['released'] ) {
			return __( '後台收得到它的註冊，AI 連線還沒有收到。AI 下次連線收到之後，就恢復照註冊，並從這裡消失；AI 連過了還列在這裡的話，請把這段文字轉給模組的開發者：註冊程式要在每個請求都執行，不能只在後台頁面', 'ys-mcp' );
		}
		return sprintf( /* translators: %s: 時間 */ __( 'AI 連線時沒有註冊到（%s），後台收得到。請把這段文字轉給模組的開發者：註冊程式要在每個請求都執行，不能只在後台頁面。改好之後，下一次 AI 連線收到就會從這裡消失', 'ys-mcp' ), wp_date( 'Y-m-d H:i', $row['missed'] ) );
	}
}
