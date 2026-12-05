<?php
/**
 * Elementor 官方 ability（elementor/ 命名空間，Elementor 4.4 起開 MCP 時註冊）的 YS MCP 規則（1.2.0）
 *
 * 這些 ability 不是本外掛的，經 Abilities API 直接執行；YS MCP 只在執行前加規則：
 * - 依輸入升級成破壞性（YSAbilityPolicy::KNOWN_RISK_NOTES）：manage-elements 有 delete、build-composition 用 replace_children、
 *   目標是全站區塊（範本庫的頁首頁尾、單篇／彙整範本、彈出視窗、Kit，元件、浮動按鈕、全域類別、預設樣式）。
 * - 帶 post_id 的寫入先查 edit_post：Elementor 的 permission_callback 只看 edit_posts，逐篇的檢查在執行裡面，
 *   不先查的話要核准的工具會開一張注定失敗的核准單。
 *
 * @package YangSheep\MCP\Tools\Elementor
 */

namespace YangSheep\MCP\Tools\Elementor;

use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

final class YSElementorOfficial {

	/** Elementor 官方 ability 的命名空間。 */
	public const NS = 'elementor/';

	/**
	 * 全站區塊的文章類型（Elementor 4.4.2 實際註冊的）→ 顯示名稱。改這些會影響很多頁面（頁首頁尾、範本、元件的每個實例）。
	 * elementor_library 的範本類型存在 _elementor_template_type（header、footer、single、archive、popup、loop-item、kit…）。
	 */
	public const SITE_PART_POST_TYPES = [
		'elementor_library'   => 'Elementor 範本庫',
		'elementor_component' => 'Elementor 元件',
		'e-floating-buttons'  => 'Elementor 浮動按鈕',
		'e_global_class'      => 'Elementor 全域類別',
		'e_default_style'     => 'Elementor 預設樣式',
	];

	/** 輸入裡指到文章的參數（manage-component 的 source_post_id 也算）。 */
	public const POST_ID_KEYS = [ 'post_id', 'source_post_id' ];

	/**
	 * 是不是 Elementor 官方的 ability。
	 *
	 * @param string $name ability 名稱。
	 */
	public static function is_official( string $name ): bool {
		return 0 === strpos( $name, self::NS );
	}

	/**
	 * 這篇是不是全站區塊：是的話回說明（例「Elementor 範本庫（header）」），不是回空字串。
	 * filter ys_mcp_elementor_site_part_post_types 只能加文章類型（例：Elementor Pro 或其他外掛的全站區塊）。
	 *
	 * @param int $post_id 文章 ID。
	 */
	public static function site_part( int $post_id ): string {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return '';
		}
		$types = self::SITE_PART_POST_TYPES;
		/**
		 * 額外算成全站區塊的文章類型（類型 => 顯示名稱）。只能加，內建的拿不掉。
		 *
		 * @param array<string, string> $extra 類型 => 名稱。
		 */
		$extra = (array) apply_filters( 'ys_mcp_elementor_site_part_post_types', [] );
		foreach ( $extra as $type => $label ) {
			if ( is_string( $type ) && '' !== $type && ! isset( $types[ $type ] ) ) {
				$types[ $type ] = is_string( $label ) && '' !== $label ? $label : $type;
			}
		}
		if ( ! isset( $types[ $post->post_type ] ) ) {
			return '';
		}
		$template = (string) get_post_meta( $post->ID, '_elementor_template_type', true );
		return $types[ $post->post_type ] . ( '' !== $template ? '（' . sanitize_key( $template ) . '）' : '' );
	}

	/**
	 * 這次輸入為什麼算破壞性（YSAbilityPolicy::KNOWN_RISK_NOTES 的判斷）；不算回空字串。
	 *
	 * @param string               $name  ability 名稱。
	 * @param array<string, mixed> $input 已驗證的輸入。
	 */
	public static function destructive_reason( string $name, array $input ): string {
		if ( 'elementor/manage-elements' === $name ) {
			foreach ( array_values( is_array( $input['operations'] ?? null ) ? $input['operations'] : [] ) as $i => $op ) {
				$action = is_array( $op ) && is_string( $op['action'] ?? null ) ? strtolower( trim( $op['action'] ) ) : '';
				if ( 'delete' === $action ) {
					return 'operations 第 ' . ( $i + 1 ) . ' 項是 delete（刪除元素）';
				}
			}
		}
		if ( 'elementor/build-composition' === $name ) {
			$mode = is_string( $input['mode'] ?? null ) ? strtolower( trim( $input['mode'] ) ) : '';
			if ( 'replace_children' === $mode ) {
				return 'mode 是 replace_children（先刪掉 parent_id 底下原有的元素）';
			}
		}
		foreach ( self::POST_ID_KEYS as $key ) {
			$id   = self::post_id( $input, $key );
			$part = $id > 0 ? self::site_part( $id ) : '';
			if ( '' !== $part ) {
				return '目標 #' . $id . ' 是全站區塊（' . $part . '）';
			}
		}
		return '';
	}

	/**
	 * 帶文章 ID 的寫入：目前使用者對那篇要有 edit_post，沒有（或文章不存在）就拒絕，不開核准單、不執行。
	 * 只看 Elementor 官方的非唯讀 ability；唯讀的照 Elementor 自己的檢查（不會開核准單）。
	 *
	 * @param string $name  ability 名稱。
	 * @param string $risk  這次的風險。
	 * @param mixed  $input 已驗證的輸入。
	 * @return true|\WP_Error
	 */
	public static function post_permission( string $name, string $risk, $input ) {
		if ( ! self::is_official( $name ) || YSAbilityPolicy::RISK_READ === $risk || ! is_array( $input ) ) {
			return true;
		}
		foreach ( self::POST_ID_KEYS as $key ) {
			$id = self::post_id( $input, $key );
			if ( $id > 0 && ! current_user_can( 'edit_post', $id ) ) {
				return new \WP_Error(
					'forbidden',
					"綁定的 WordPress 帳號不能編輯文章 #{$id}（{$key}；或這篇不存在），Elementor 會拒絕這次操作，所以沒有執行、也沒有建立核准單。請確認文章 ID，或請使用者換有權限的帳號。"
				);
			}
		}
		return true;
	}

	/**
	 * 輸入裡的文章 ID（正整數或純數字字串；其他回 0）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @param string               $key   參數名。
	 */
	private static function post_id( array $input, string $key ): int {
		$raw = $input[ $key ] ?? null;
		if ( is_int( $raw ) ) {
			return max( 0, $raw );
		}
		return is_string( $raw ) && ctype_digit( $raw ) ? (int) $raw : 0;
	}
}
