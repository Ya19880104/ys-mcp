<?php
/**
 * 開核准單之前，先用 YS CACHE 自己的檢查看會不會被擋、會不會動到別的東西
 *
 * 送出時 YS CACHE 還是會自己再檢查一次；這裡先看，是為了不要讓使用者核准一張做不到的單。
 * 它沒有公開的檢查就跳過，送出後照它的回應說明。
 *
 * @package YangSheep\MCP\Tools\YSCache
 */

namespace YangSheep\MCP\Tools\YSCache;

defined( 'ABSPATH' ) || exit;

final class YSCacheChecks {

	/** 「永遠清除這些頁面」一行不能用的原因。 */
	private const PURGE_REASONS = [
		'host'     => '不是這個網站的網址',
		'query'    => '不能有 ? 後面的查詢參數',
		'wildcard' => '不能用萬用字元 *',
	];

	/**
	 * 規則寫法與「能不能打開」。
	 *
	 * @param array<string, mixed>                $site    YSCacheEnv::site()。
	 * @param array<string, mixed>                $changes 要改的格子 => 整理好的值。
	 * @param array<string, array<string, mixed>> $fields  現在的每一格。
	 */
	public static function refusal( array $site, array $changes, array $fields ): ?\WP_Error {
		foreach ( $changes as $name => $value ) {
			$why = self::rule_problem( (string) $name, $value, $fields[ $name ]['value'] );
			if ( '' !== $why ) {
				return self::bad_value( $fields[ $name ], $why );
			}
			if ( true === $value && 1 === preg_match( '/^providers\.cdn\[(\d+)-[^.]*\.enabled$/D', (string) $name, $hit ) ) {
				$layer = [ 'enabled' => true ] + YSCacheFields::cdn( $site['settings'] )[ (int) $hit[1] - 1 ];
				if ( false === YSCacheEnv::call( 'YSCacheProviders::cdnPurgeReady', [ $layer ] ) ) {
					return self::not_connected( $fields[ $name ]['label'] . '：這一層的金鑰、區域／資源 ID 或主機名稱', 'cdn' );
				}
			}
		}
		if ( true === ( $changes['enabled'] ?? null ) ) {
			$blocked = YSCacheEnv::blocked_by( [ 'enabled' => true ] + $site['settings'] );
			if ( '' !== $blocked ) {
				return new \WP_Error( 'ys_mcp_yscache_blocked', '現在不能打開 YS CACHE 的頁面快取，什麼都沒有改。原因：' . $blocked );
			}
		}
		if ( true === ( $changes['providers.enhance.enabled'] ?? null ) && ! $site['connected'] ) {
			return self::not_connected( 'YS CLOUD 的控制面板網址、網域 ID 或權杖', 'ys-cloud' );
		}
		return null;
	}

	/**
	 * 連線資料還沒填好，不能打開。
	 *
	 * @param string $what 缺什麼。
	 * @param string $tab  在哪個分頁填。
	 */
	private static function not_connected( string $what, string $tab ): \WP_Error {
		return new \WP_Error( 'ys_mcp_yscache_not_connected', $what . '還沒填好，不能打開。什麼都沒有改；請使用者到後台填：' . YSCacheEnv::page_url( $tab ) );
	}

	/**
	 * 一格的值不能用。
	 *
	 * @param array<string, mixed> $m   這一格。
	 * @param string               $why 原因。
	 */
	public static function bad_value( array $m, string $why ): \WP_Error {
		return new \WP_Error( 'ys_mcp_yscache_bad_value', "「{$m['label']}」（{$m['name']}）" . $why . '什麼都沒有改。' );
	}

	/**
	 * 一格的規則哪裡不對；沒問題回空字串。
	 *
	 * @param string $name  名稱。
	 * @param mixed  $value 整理好的值。
	 * @param mixed  $now   現值。
	 */
	private static function rule_problem( string $name, $value, $now ): string {
		$why = YSCachePathRules::problem( $name, (string) $value, (string) $now ) . YSCacheNameRules::problem( $name, (string) $value, (string) $now );
		if ( '' !== $why ) {
			return $why;
		}
		if ( 'exclude_paths' === $name || 'preload_exclude' === $name ) {
			$rule = YSCacheEnv::call( 'YSCache::wholeSiteRule', [ $value, 'preload_exclude' === $name ] );
			return is_array( $rule ) ? "第 {$rule['line']} 行（{$rule['rule']}）會符合整個網站，YS CACHE 不收。請拿掉或寫窄一點。" : '';
		}
		if ( 'always_purge' === $name ) {
			$list = YSCacheEnv::call( 'YSCache::alwaysPurgeList', [ $value ], [] );
			if ( ! empty( $list['overflow'] ) ) {
				return '最多 ' . YSCacheEnv::constant( 'YSCache::MAX_ALWAYS_PURGE', 50 ) . ' 行。';
			}
			$error = $list['errors'][0] ?? null;
			return is_array( $error ) ? "第 {$error['line']} 行（{$error['value']}）" . ( self::PURGE_REASONS[ $error['reason'] ] ?? '不是正確的路徑' ) . '，YS CACHE 不收。' : '';
		}
		return 'ttl_paths' === $name ? self::lifetime_problem( (string) $value, (string) $now ) : '';
	}

	/**
	 * 「依路徑縮短」這次多出來的行 YS CACHE 看不看得懂：看不懂的它照存、但沒有作用，也不會說。
	 *
	 * @param string $value 多行文字。
	 * @param string $now   現值。
	 */
	private static function lifetime_problem( string $value, string $now ): string {
		foreach ( array_diff( YSCacheInput::numbered( $value ), YSCacheInput::lines( $now ) ) as $at => $line ) {
			$path = str_replace( '*', '', (string) strtok( $line, " \t" ) );
			if ( PHP_INT_MAX === YSCacheEnv::call( 'YSCache::pathLifetime', [ PHP_INT_MAX, $line, $path ] ) ) {
				return "第 {$at} 行（{$line}）YS CACHE 看不懂。要寫成「路徑 秒數」，路徑以 / 開頭，例如 /news/* 300。";
			}
		}
		return '';
	}

	/**
	 * 送出後會不會動到沒有要改的東西，或存不進去。
	 *
	 * YS CACHE 每次儲存都會自己換掉的（every_save()）不擋，核准單會說。人工確認、金鑰這些認得的，會不見就一律擋。
	 *
	 * @param array<string, array<string, mixed>> $before  現在的每一格。
	 * @param array<string, array<string, mixed>> $after   試算後的每一格。
	 * @param array<string, array<string, mixed>> $idle    同樣送那幾組、什麼都沒改，試算後的每一格。
	 * @param array<string, mixed>                $changes 要改的格子 => 整理好的值。
	 */
	public static function trial_problem( array $before, array $after, array $idle, array $changes ): ?\WP_Error {
		foreach ( $changes as $name => $value ) {
			$lost = self::not_kept( $before[ $name ], $value, $after[ $name ]['value'] ?? null );
			if ( '' !== $lost ) {
				return new \WP_Error( 'ys_mcp_yscache_not_kept', "「{$before[ $name ]['label']}」（{$name}）送出去，存下來會跟要的不一樣：{$lost}什麼都沒有改。" );
			}
		}
		$side = array_diff_key( YSCacheFields::differences( $before, $after, array_keys( $changes ) ), self::every_save( $before, $after, $idle ) );
		if ( [] === $side ) {
			return null;
		}
		$ours = array_filter( $side, static fn( array $m ): bool => isset( $m['why'] ) || ! isset( $m['value'], $after[ $m['name'] ]['value'] ) || isset( YSCacheFields::differences( $idle, $after, [] )[ $m['name'] ] ) );
		if ( [] === $ours ) {
			return self::badly_stored( $side, $after );
		}
		$side = $ours;
		$tab = (string) reset( $side )['tab'];
		return new \WP_Error( 'ys_mcp_yscache_side_effect', '這樣改，YS CACHE 會一起清掉或改掉這些沒有要改的設定：' . self::listed( $side ) . '。什麼都沒有改；請使用者到後台自己改：' . YSCacheEnv::page_url( $tab ) );
	}

	/**
	 * 原本存著的內容就不合規則：不是這次的改動造成的，YS CACHE 每次儲存都會把它改掉。
	 *
	 * @param array<string, array<string, mixed>> $side  會變的格子（現在的）。
	 * @param array<string, array<string, mixed>> $after 試算後的每一格。
	 */
	private static function badly_stored( array $side, array $after ): \WP_Error {
		$say = [];
		foreach ( array_slice( $side, 0, 3 ) as $name => $m ) {
			$new   = $after[ $name ]['value'];
			$say[] = "「{$m['label']}」（{$name}）" . ( 'textarea' === $m['kind'] ? self::rewritten( $m['value'], $new ) : YSCacheCard::text( $m, $m['value'] ) . ' 會改成 ' . YSCacheCard::text( $m, $new ) );
		}
		return new \WP_Error( 'ys_mcp_yscache_side_effect', '原本存的內容 YS CACHE 會改寫：' . implode( '；', $say ) . ( count( $side ) > 3 ? '；等 ' . count( $side ) . ' 格' : '' ) . '。什麼都沒有改；請使用者先到後台按一次儲存，或這次一起改那一格：' . YSCacheEnv::page_url( (string) reset( $side )['tab'] ) );
	}

	/**
	 * 跟這次的改動無關、YS CACHE 每次儲存都會自己補上、換掉或拿掉的：不認得的格子（新版多出來的、舊版留下的）、最外層它不要的格子、它自己決定的開關。
	 *
	 * 使用者自己到後台按儲存也一樣會變。拿這個擋的話，YS CACHE 一多出我們不認得的開關，整支工具就不能用。
	 *
	 * @param array<string, array<string, mixed>> $before 現在的每一格。
	 * @param array<string, array<string, mixed>> $after  試算後的每一格。
	 * @param array<string, array<string, mixed>> $idle   同樣送那幾組、什麼都沒改，試算後的每一格。
	 * @return array<string, array<string, mixed>> 每一格多一個 lost：現在有內容，存完就沒有了。
	 */
	public static function every_save( array $before, array $after, array $idle ): array {
		$out  = array_filter(
			array_diff_key( YSCacheFields::differences( $before, $after, [] ), YSCacheFields::differences( $idle, $after, [] ) ),
			static fn( array $m ): bool => YSCacheCatalog::OTHER_TAB === $m['tab'] || isset( YSCacheCatalog::def( $m['name'] )['auto'] ) || ( false === strpos( $m['name'], '.' ) && ! isset( $after[ $m['name'] ] ) )
		);
		$has  = static fn( ?array $m ): bool => null !== $m && ( $m['filled'] ?? ! empty( $m['value'] ) );
		$lost = static fn( array $m ): array => [ 'lost' => YSCacheCatalog::OTHER_TAB === $m['tab'] && $has( $before[ $m['name'] ] ?? null ) && ! $has( $after[ $m['name'] ] ?? null ) ] + $m;
		return array_map( $lost, $out );
	}

	/**
	 * 要存的值跟會存下的值差在哪裡：第幾行不收、會變成什麼；一樣回空字串。
	 *
	 * @param array<string, mixed> $m      這一格。
	 * @param mixed                $wanted 要存的。
	 * @param mixed                $stored 會存下的。
	 */
	private static function not_kept( array $m, $wanted, $stored ): string {
		if ( null === $stored && 0 !== strpos( YSCacheCatalog::key( $m['name'] ), YSCacheCatalog::LAYER ) ) {
			return '這個網站的 YS CACHE 沒有這一格。';
		}
		if ( 'textarea' !== $m['kind'] ) {
			return YSCacheInput::same( $m, $wanted, $stored ) ? '' : '缺少它需要的設定（例如 CDN 的主機名稱），或這一層不適用。';
		}
		$say = self::rewritten( (string) $wanted, (string) $stored );
		return '' === $say ? '' : $say . '。這一格的寫法：' . $m['hint'];
	}

	/**
	 * 多行的內容存下去會怎麼變：第幾行會存成什麼、哪幾行不收；沒有變回空字串。
	 *
	 * @param string $wanted 要存的。
	 * @param string $stored 會存下的。
	 */
	private static function rewritten( string $wanted, string $stored ): string {
		[ , $other ] = self::line_changes( $wanted, $stored );
		$lost        = array_diff( array_unique( YSCacheInput::numbered( $wanted ) ), YSCacheInput::lines( $stored ) );
		$pairs       = count( $lost ) === count( $other ); // 一行換一行：說得出哪一行變成什麼。
		$rest        = [] === $other || $pairs ? '' : '，存下來的只有：' . YSCacheInput::quoted( $other );
		$say         = [];
		foreach ( $lost as $at => $line ) {
			$say[] = "第 {$at} 行（{$line}）" . ( $pairs ? '會存成 ' . array_shift( $other ) : ( '' === $rest ? 'YS CACHE 不收' : '不會照原來的寫法存' ) );
		}
		return [] === $say ? '' : implode( '、', array_slice( $say, 0, 5 ) ) . $rest;
	}

	/**
	 * 要存的行跟存下的行差在哪裡（純函式）。
	 *
	 * @param string $wanted 要存的。
	 * @param string $stored 存下的。
	 * @return array{0: string[], 1: string[]} [ 沒存下的行, 存下來但寫法不同的行 ]
	 */
	public static function line_changes( string $wanted, string $stored ): array {
		$wanted = array_unique( YSCacheInput::lines( $wanted ) );
		$stored = YSCacheInput::lines( $stored );
		return [ array_values( array_diff( $wanted, $stored ) ), array_values( array_diff( $stored, $wanted ) ) ];
	}

	/**
	 * 幾格的名稱列成一句。
	 *
	 * @param array<string, array<string, mixed>> $fields 幾格。
	 */
	public static function listed( array $fields ): string {
		$names = array_map( static fn( string $label ): string => sprintf( /* translators: %s: 名稱 */ __( '「%s」', 'ys-mcp' ), $label ), array_column( array_slice( $fields, 0, 6 ), 'label' ) );
		$first = implode( __( '、', 'ys-mcp' ), $names );
		return count( $fields ) > 6 ? sprintf( /* translators: 1: 前幾項的名稱 2: 一共幾項 */ __( '%1$s 等 %2$d 項', 'ys-mcp' ), $first, count( $fields ) ) : $first;
	}
}
