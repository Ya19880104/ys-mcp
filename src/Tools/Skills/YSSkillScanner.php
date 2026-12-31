<?php
/**
 * SKILLS：讀資料夾（0.3.0-beta.1）
 *
 * 一個 skills 根資料夾（站台層、某個外掛或主題的 ys-mcp-skills/、YS MCP 內附的 guides/）只往下讀一層子資料夾；
 * 只收 .md 與 .json；每個根資料夾最多 50 個檔、單檔 200 KB、合計 1 MB。
 * 符號連結（檔案、資料夾、根資料夾本身）一律不跟隨；realpath 必須留在根資料夾裡；隱藏檔略過；檔名像金鑰的不讀。
 * 根資料夾帶 anchor（站台層＝wp-content、模組層＝外掛或主題資料夾、共用層＝YS MCP 資料夾）時，anchor 到根資料夾之間
 * 每一段都不准是符號連結（例：wp-content/ys-mcp-skills/sites 是連結，子站資料夾整個不讀）。
 * 讀檔（read）帶根資料夾時：開檔讀完後再核一次 realpath 在根資料夾裡、路上沒有連結、開的就是那個檔（inode），
 * 關掉「檢查完、讀檔前被換成連結」的空窗。
 * 只讀檔、不執行任何東西；錯誤的 source 一律是相對路徑（不含主機路徑）。
 *
 * @package YangSheep\MCP\Tools\Skills
 */

namespace YangSheep\MCP\Tools\Skills;

use YangSheep\MCP\Tools\YSComponents\YSComponentRegistry;

defined( 'ABSPATH' ) || exit;

final class YSSkillScanner {

	/** 每個根資料夾最多幾個檔（.md＋.json）。 */
	public const MAX_FILES = 50;

	/** 單檔上限（byte）。 */
	public const MAX_FILE_BYTES = 204800;

	/** 每個根資料夾合計上限（byte）。 */
	public const MAX_FOLDER_BYTES = 1048576;

	/** 一個資料夾最多看幾個項目（防止超大資料夾拖慢）。 */
	public const MAX_ENTRIES = 500;

	/** 收的副檔名。 */
	public const EXTENSIONS = [ 'md', 'json' ];

	/**
	 * 掃一個根資料夾。
	 *
	 * @param array<string, mixed> $root 根資料夾（dir、label、layer、reserved）。
	 * @return array{exists: bool, files: array<int, array{rel: string, abs: string, ext: string, size: int}>, bytes: int, errors: array<int, array{code: string, message: string, source: string}>}
	 */
	public static function scan( array $root ): array {
		$dir      = rtrim( str_replace( '\\', '/', (string) ( $root['dir'] ?? '' ) ), '/' );
		$label    = (string) ( $root['label'] ?? '' );
		$reserved = array_map( 'strval', (array) ( $root['reserved'] ?? [] ) );
		$out      = [
			'exists' => false,
			'files'  => [],
			'bytes'  => 0,
			'errors' => [],
		];
		if ( '' === $dir ) {
			return $out;
		}
		clearstatcache();
		if ( is_link( $dir ) ) {
			$out['exists']   = true;
			$out['errors'][] = self::error( 'symlink', $label, __( '這個 skills 資料夾本身是符號連結，整個不讀。', 'ys-mcp' ) );
			return $out;
		}
		if ( self::has_link_between( (string) ( $root['anchor'] ?? '' ), $dir ) ) {
			$out['exists']   = true;
			$out['errors'][] = self::error( 'symlink', $label, __( '這個 skills 資料夾的上層資料夾有符號連結，整個不讀。', 'ys-mcp' ) );
			return $out;
		}
		if ( ! is_dir( $dir ) ) {
			return $out;
		}
		$out['exists'] = true;
		$base          = realpath( $dir );
		if ( false === $base ) {
			$out['errors'][] = self::error( 'unreadable', $label, __( '讀不到這個資料夾。', 'ys-mcp' ) );
			return $out;
		}
		$base = rtrim( str_replace( '\\', '/', $base ), '/' ) . '/';

		$candidates = [];
		foreach ( self::entries( $dir, $label, $out['errors'] ) as $item ) {
			$path = $dir . '/' . $item;
			if ( is_link( $path ) ) {
				$out['errors'][] = self::error( 'symlink', $label . '/' . $item, sprintf( /* translators: %s: 說明 */ __( '%s。', 'ys-mcp' ), self::label_of( 'symlink' ) ) );
				continue;
			}
			if ( is_dir( $path ) ) {
				if ( in_array( $item, $reserved, true ) ) {
					continue; // 保留資料夾（站台層的 sites/）由另一個根資料夾讀。
				}
				foreach ( self::entries( $path, $label . '/' . $item, $out['errors'] ) as $sub ) {
					$sub_path = $path . '/' . $sub;
					if ( is_link( $sub_path ) ) {
						$out['errors'][] = self::error( 'symlink', $label . '/' . $item . '/' . $sub, sprintf( /* translators: %s: 說明 */ __( '%s。', 'ys-mcp' ), self::label_of( 'symlink' ) ) );
					} elseif ( is_dir( $sub_path ) ) {
						$out['errors'][] = self::error( 'too_deep', $label . '/' . $item . '/' . $sub, sprintf( /* translators: %s: 說明 */ __( '%s，這個資料夾不讀。', 'ys-mcp' ), self::label_of( 'too_deep' ) ) );
					} elseif ( is_file( $sub_path ) ) {
						$candidates[] = $item . '/' . $sub;
					}
				}
				continue;
			}
			if ( is_file( $path ) ) {
				$candidates[] = $item;
			}
		}

		$skipped = [];
		foreach ( $candidates as $rel ) {
			$source = $label . '/' . $rel;
			$ext    = strtolower( (string) pathinfo( $rel, PATHINFO_EXTENSION ) );
			if ( 'index.php' === strtolower( basename( $rel ) ) ) {
				continue; // WordPress 慣用的「silence is golden」空檔，不算錯。
			}
			if ( ! in_array( $ext, self::EXTENSIONS, true ) ) {
				$out['errors'][] = self::error( 'unsupported_type', $source, sprintf( /* translators: %s: 說明 */ __( '%s，這個檔不讀。', 'ys-mcp' ), self::label_of( 'unsupported_type' ) ) );
				continue;
			}
			if ( YSComponentRegistry::is_sensitive_doc_name( $rel ) ) {
				$out['errors'][] = self::error( 'sensitive_name', $source, sprintf( /* translators: %s: 說明 */ __( '%s。', 'ys-mcp' ), self::label_of( 'sensitive_name' ) ) );
				continue;
			}
			$abs  = $dir . '/' . $rel;
			$real = realpath( $abs );
			if ( false === $real || 0 !== strpos( str_replace( '\\', '/', $real ), $base ) ) {
				$out['errors'][] = self::error( 'outside_root', $source, sprintf( /* translators: %s: 說明 */ __( '%s。', 'ys-mcp' ), self::label_of( 'outside_root' ) ) );
				continue;
			}
			$size = (int) @filesize( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 掃描中被刪的檔案當 0。
			if ( $size > self::MAX_FILE_BYTES ) {
				$out['errors'][] = self::error( 'too_large', $source, sprintf( /* translators: 1: 說明 2: 檔案大小 */ __( '%1$s（%2$s），這個檔不讀。', 'ys-mcp' ), self::label_of( 'too_large' ), size_format( $size ) ) );
				continue;
			}
			if ( count( $out['files'] ) >= self::MAX_FILES ) {
				$skipped[] = $rel;
				continue;
			}
			if ( $out['bytes'] + $size > self::MAX_FOLDER_BYTES ) {
				$out['errors'][] = self::error( 'folder_total_exceeded', $source, sprintf( /* translators: %s: 說明 */ __( '%s，這個檔起不讀。', 'ys-mcp' ), self::label_of( 'folder_total_exceeded' ) ) );
				continue;
			}
			$out['bytes']  += $size;
			$out['files'][] = [
				'rel'  => $rel,
				'abs'  => str_replace( '\\', '/', $real ),
				'ext'  => $ext,
				'size' => $size,
			];
		}
		if ( [] !== $skipped ) {
			$out['errors'][] = self::error(
				'too_many_files',
				$label,
				sprintf( /* translators: 1: 說明 2: 個數 3: 檔案清單 */ __( '%1$s，有 %2$s 個檔沒讀（%3$s）。', 'ys-mcp' ), self::label_of( 'too_many_files' ), count( $skipped ), implode( __( '、', 'ys-mcp' ), array_slice( $skipped, 0, 5 ) ) . ( count( $skipped ) > 5 ? '…' : '' ) )
			);
		}
		return $out;
	}

	/**
	 * 根資料夾的指紋列（相對路徑:修改時間:大小）：根與一層子資料夾的所有項目（含資料夾本身、被拒收的檔、符號連結的名字）。
	 *
	 * @param array<string, mixed> $root 根資料夾。
	 * @param int                  $max  最多幾列。
	 * @return string[]
	 */
	public static function stat_rows( array $root, int $max ): array {
		$dir = rtrim( str_replace( '\\', '/', (string) ( $root['dir'] ?? '' ) ), '/' );
		clearstatcache();
		$linked = '' !== $dir && ( is_link( $dir ) || self::has_link_between( (string) ( $root['anchor'] ?? '' ), $dir ) );
		if ( '' === $dir || $linked || ! is_dir( $dir ) ) {
			return [ (string) ( $root['id'] ?? '' ) . ':' . ( $linked ? 'link' : 'missing' ) ];
		}
		$rows   = [ (string) ( $root['id'] ?? '' ) . ':' . self::stat( $dir ) ];
		$ignore = [];
		foreach ( self::entries( $dir, '', $ignore ) as $item ) {
			$path   = $dir . '/' . $item;
			$rows[] = $item . ':' . ( is_link( $path ) ? 'link' : self::stat( $path ) );
			if ( ! is_link( $path ) && is_dir( $path ) ) {
				foreach ( self::entries( $path, '', $ignore ) as $sub ) {
					$sub_path = $path . '/' . $sub;
					$rows[]   = $item . '/' . $sub . ':' . ( is_link( $sub_path ) ? 'link' : self::stat( $sub_path ) );
					if ( count( $rows ) >= $max ) {
						return $rows;
					}
				}
			}
			if ( count( $rows ) >= $max ) {
				return $rows;
			}
		}
		return $rows;
	}

	/**
	 * 讀一個檔要用的完整路徑（skill-get 用）：相對路徑最多兩段（一層子資料夾）、不准絕對路徑、..、隱藏檔、反斜線、磁碟代號、NUL；
	 * 只收 .md 與 .json；路徑上任何一段是符號連結都拒收（給了 anchor 時，anchor 到根資料夾之間也算）；realpath 必須在根資料夾裡；不超過 200 KB。
	 *
	 * @param string $base   根資料夾。
	 * @param string $rel    相對路徑。
	 * @param string $anchor 根資料夾的起算點（roots() 的 anchor；空字串＝只檢查根資料夾本身）。
	 * @return string|\WP_Error 檔案的完整路徑。
	 */
	public static function safe_path( string $base, string $rel, string $anchor = '' ) {
		$bad = new \WP_Error( 'ys_mcp_skill_bad_path', 'skill 的路徑不合法（只能是 skills 資料夾裡、最多一層子資料夾的 .md 或 .json，不能用絕對路徑、..、隱藏檔、符號連結）。' );
		if ( '' === $rel || preg_match( '/[\x00-\x1F\x7F\\\\:]/', $rel ) || 0 === strpos( $rel, '/' ) ) {
			return $bad;
		}
		$parts = explode( '/', $rel );
		if ( count( $parts ) > 2 ) {
			return $bad;
		}
		foreach ( $parts as $part ) {
			if ( '' === $part || '.' === $part[0] ) {
				return $bad;
			}
		}
		if ( ! in_array( strtolower( (string) pathinfo( $rel, PATHINFO_EXTENSION ) ), self::EXTENSIONS, true ) ) {
			return $bad;
		}
		$base = rtrim( str_replace( '\\', '/', $base ), '/' );
		clearstatcache();
		if ( '' !== $base && self::has_link_between( $anchor, $base ) ) {
			return $bad;
		}
		if ( '' === $base || is_link( $base ) || ! is_dir( $base ) ) {
			return new \WP_Error( 'ys_mcp_skill_not_found', '找不到 skills 資料夾。' );
		}
		$walk = $base;
		foreach ( $parts as $part ) {
			$walk .= '/' . $part;
			if ( is_link( $walk ) ) {
				return $bad;
			}
		}
		$root = realpath( $base );
		$real = realpath( $walk );
		if ( false === $root || false === $real || ! is_file( $real ) ) {
			return new \WP_Error( 'ys_mcp_skill_not_found', '找不到這個 skill 檔案（可能剛被刪掉）。' );
		}
		$root = rtrim( str_replace( '\\', '/', $root ), '/' ) . '/';
		$real = str_replace( '\\', '/', $real );
		if ( 0 !== strpos( $real, $root ) ) {
			return $bad;
		}
		if ( (int) filesize( $real ) > self::MAX_FILE_BYTES ) {
			return new \WP_Error( 'ys_mcp_skill_too_large', 'skill 檔案超過 200 KB。' );
		}
		return $real;
	}

	/**
	 * 讀檔（已經過 scan 或 safe_path 的完整路徑）；超過單檔上限、讀不到、或不在根資料夾裡回 null。
	 * 給了根資料夾時：讀之前、讀完之後各核一次「實際位置在根資料夾裡、從根資料夾到檔案沒有符號連結」，
	 * 讀完再比對開的檔跟現在那個位置的檔是同一個（inode；平台不提供時略過），檢查與讀檔之間被換成連結就拒收。
	 *
	 * @param string $abs    完整路徑。
	 * @param string $root   根資料夾（空字串＝只看檔案本身，舊行為）。
	 * @param string $anchor 根資料夾的起算點（roots() 的 anchor）。
	 */
	public static function read( string $abs, string $root = '', string $anchor = '' ): ?string {
		clearstatcache();
		$abs = str_replace( '\\', '/', $abs );
		if ( '' !== $root && null === self::inside_root( $abs, $root, $anchor ) ) {
			return null;
		}
		if ( is_link( $abs ) || ! is_file( $abs ) ) {
			return null;
		}
		$handle = @fopen( $abs, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- 讀本機的 skills 檔。
		if ( false === $handle ) {
			return null;
		}
		try {
			$opened = fstat( $handle );
			if ( ! is_array( $opened ) || (int) $opened['size'] > self::MAX_FILE_BYTES ) {
				return null;
			}
			$text = stream_get_contents( $handle, self::MAX_FILE_BYTES + 1 );
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		if ( false === $text || strlen( $text ) > self::MAX_FILE_BYTES ) {
			return null;
		}
		if ( '' !== $root ) {
			clearstatcache();
			$real = self::inside_root( $abs, $root, $anchor );
			if ( null === $real ) {
				return null;
			}
			$now = @stat( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! is_array( $now ) || ( 0 !== (int) $opened['ino'] && ( (int) $now['ino'] !== (int) $opened['ino'] || (int) $now['dev'] !== (int) $opened['dev'] ) ) ) {
				return null;
			}
		}
		return (string) $text;
	}

	/**
	 * 檔案的實際位置在根資料夾裡、從根資料夾到檔案每一段都不是符號連結（給了 anchor 時，anchor 到根資料夾也算）：回實際位置；否則 null。
	 *
	 * @param string $abs    完整路徑。
	 * @param string $root   根資料夾。
	 * @param string $anchor 根資料夾的起算點。
	 */
	private static function inside_root( string $abs, string $root, string $anchor ): ?string {
		$root = rtrim( str_replace( '\\', '/', $root ), '/' );
		if ( '' === $root || is_link( $root ) || self::has_link_between( $anchor, $root ) ) {
			return null;
		}
		$root_real = realpath( $root );
		$real      = realpath( $abs );
		if ( false === $root_real || false === $real ) {
			return null;
		}
		$root_real = rtrim( str_replace( '\\', '/', $root_real ), '/' );
		$real      = str_replace( '\\', '/', $real );
		if ( 0 !== strpos( $real, $root_real . '/' ) ) {
			return null;
		}
		// 從根資料夾往下逐段看（用 abs 自己的寫法；abs 跟根資料夾的寫法不同時改用實際位置）。
		$base = 0 === strpos( $abs, $root . '/' ) ? $root : $root_real;
		$path = 0 === strpos( $abs, $root . '/' ) ? $abs : $real;
		return self::has_link_between( $base, $path ) ? null : $real;
	}

	/**
	 * anchor 到 dir 之間（不含 anchor 本身、含 dir）有沒有哪一段是符號連結；dir 不在 anchor 底下也當作有。anchor 是空字串時回 false。
	 *
	 * @param string $anchor 起算點。
	 * @param string $dir    資料夾或檔案。
	 */
	private static function has_link_between( string $anchor, string $dir ): bool {
		$anchor = rtrim( str_replace( '\\', '/', $anchor ), '/' );
		$dir    = rtrim( str_replace( '\\', '/', $dir ), '/' );
		if ( '' === $anchor || $dir === $anchor ) {
			return false;
		}
		if ( 0 !== strpos( $dir, $anchor . '/' ) ) {
			return true;
		}
		$walk = $anchor;
		foreach ( explode( '/', substr( $dir, strlen( $anchor ) + 1 ) ) as $part ) {
			if ( '' === $part || '.' === $part || '..' === $part ) {
				return true;
			}
			$walk .= '/' . $part;
			if ( is_link( $walk ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 錯誤列。
	 *
	 * @param string $code    代碼。
	 * @param string $source  相對路徑。
	 * @param string $message 訊息。
	 * @return array{code: string, message: string, source: string}
	 */
	public static function error( string $code, string $source, string $message ): array {
		return [
			'code'    => $code,
			'message' => $message,
			'source'  => $source,
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 資料夾的項目（排序、略過 . 開頭的隱藏項目，最多 MAX_ENTRIES 個）。
	 *
	 * @param string                                                   $dir    資料夾。
	 * @param string                                                   $label  相對路徑（錯誤訊息用）。
	 * @param array<int, array{code: string, message: string, source: string}> $errors 錯誤（累加）。
	 * @return string[]
	 */
	private static function entries( string $dir, string $label, array &$errors ): array {
		$items = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 讀不到就當空。
		if ( false === $items ) {
			if ( '' !== $label ) {
				$errors[] = self::error( 'unreadable', $label, __( '讀不到這個資料夾。', 'ys-mcp' ) );
			}
			return [];
		}
		$out = [];
		foreach ( $items as $item ) {
			if ( '' === $item || '.' === $item[0] ) {
				continue;
			}
			if ( count( $out ) >= self::MAX_ENTRIES ) {
				if ( '' !== $label ) {
					$errors[] = self::error( 'too_many_files', $label, sprintf( /* translators: %s: 個數 */ __( '這個資料夾的項目超過 %s 個，後面的不看。', 'ys-mcp' ), self::MAX_ENTRIES ) );
				}
				break;
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * 修改時間:大小。
	 *
	 * @param string $path 路徑。
	 */
	private static function stat( string $path ): string {
		return (int) @filemtime( $path ) . ':' . ( is_dir( $path ) ? 'd' : (string) (int) @filesize( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * 錯誤代碼的說明。
	 *
	 * @param string $code 代碼。
	 */
	private static function label_of( string $code ): string {
		return YSSkillParser::error_labels()[ $code ] ?? $code;
	}
}
