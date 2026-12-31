<?php
/**
 * 自建模組註冊點：WordPress 核心與常見第三方的名稱（sec030）
 *
 * 註冊點的前綴與 option 核對用：模組宣告的前綴不能蓋到核心 option（nav_menu → nav_menu_options、sticky → sticky_posts…），
 * 也不能落在核心的 option 家族底下（widget_<id_base>、theme_mods_<佈景>、recovery_…）；宣告的 option 不能是核心 option。
 *
 * 清單來源（WordPress 7.1 核對）：wp-admin/includes/schema.php populate_options() 的全部 option，
 * 加上 wp-includes、wp-admin/includes 執行期用 update_option／add_option 寫的 option（cron、sidebars_widgets、
 * nav_menu_options、recovery_keys…）與 $wpdb->prefix . 'user_roles'。
 *
 * THIRD_PARTY：不一定裝在站上、但資料表或 option 常見的第三方前綴（Action Scheduler 是內嵌在 WooCommerce 等外掛裡的函式庫，
 * 主檔看不到；Gravity Forms 的 gf_、Wordfence Login Security 的 wfls_…）。只當「別人的識別字」用（只會更嚴）。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

defined( 'ABSPATH' ) || exit;

final class YSModuleCoreNames {

	/** 核心 option（完整名稱，小寫）。 */
	public const CORE_OPTIONS = [
		// populate_options()
		'active_plugins', 'admin_email', 'admin_email_lifespan', 'auto_plugin_theme_update_emails', 'auto_update_core_dev',
		'auto_update_core_major', 'auto_update_core_minor', 'avatar_default', 'avatar_rating', 'blog_charset', 'blogdescription',
		'blogname', 'blog_public', 'category_base', 'close_comments_days_old', 'close_comments_for_old_posts', 'comment_max_links',
		'comment_moderation', 'comment_order', 'comment_previously_approved', 'comment_registration', 'comments_notify',
		'comments_per_page', 'date_format', 'db_version', 'default_category', 'default_comments_page', 'default_comment_status',
		'default_email_category', 'default_link_category', 'default_pingback_flag', 'default_ping_status', 'default_post_format',
		'default_role', 'disallowed_keys', 'finished_splitting_shared_terms', 'gmt_offset', 'hack_file', 'home', 'html_type',
		'image_default_align', 'image_default_link_type', 'image_default_size', 'large_size_h', 'large_size_w',
		'link_manager_enabled', 'links_updated_date_format', 'mailserver_login', 'mailserver_pass', 'mailserver_port',
		'mailserver_url', 'medium_large_size_h', 'medium_large_size_w', 'medium_size_h', 'medium_size_w', 'moderation_keys',
		'moderation_notify', 'page_comments', 'page_for_posts', 'page_on_front', 'permalink_structure', 'ping_sites',
		'posts_per_page', 'posts_per_rss', 'recently_edited', 'require_name_email', 'rewrite_rules', 'rss_use_excerpt',
		'show_avatars', 'show_comments_cookies_opt_in', 'show_on_front', 'site_icon', 'siteurl', 'start_of_week', 'sticky_posts',
		'stylesheet', 'tag_base', 'template', 'thread_comments', 'thread_comments_depth', 'thumbnail_crop', 'thumbnail_size_h',
		'thumbnail_size_w', 'time_format', 'timezone_string', 'uninstall_plugins', 'upload_path', 'uploads_use_yearmonth_folders',
		'upload_url_path', 'use_balancetags', 'users_can_register', 'use_smilies', 'use_trackback', 'widget_categories',
		'widget_rss', 'widget_text', 'wp_attachment_pages_enabled', 'wp_force_deactivated_plugins', 'wp_notes_notify',
		'wp_page_for_privacy_policy', 'initial_db_version', 'wplang', 'user_count',
		// 執行期（wp-includes、wp-admin/includes 的 update_option／add_option）
		'adminhash', 'allowedthemes', 'auto_update_plugins', 'auto_update_themes', 'can_compress_scripts', 'cron', 'current_theme',
		'customize_stashed_theme_mods', 'dashboard_widget_options', 'db_upgraded', 'finished_updating_comment_type', 'fresh_site',
		'ftp_credentials', 'https_detection_errors', 'https_migration_required', 'layout_columns', 'nav_menu_options', 'post_count',
		'recently_activated', 'recovery_keys', 'recovery_mode_email_last_sent', 'sidebars_widgets', 'site_logo', 'stylesheet_root',
		'template_root', 'theme_switched', 'theme_switched_via_customizer', 'theme_switch_menu_locations',
		'wp_calendar_block_has_published_posts', 'active_sitewide_plugins', 'user_roles',
	];

	/** 核心的 option 家族（前綴，含結尾底線）：底下的名稱都是核心的（或核心替別人存的，例如 widget_<id_base>）。 */
	public const CORE_FAMILIES = [
		'nav_menu_',
		'sticky_',
		'recovery_',
		'permalink_',
		'widget_',
		'theme_mods_',
		'mods_',
		'auto_core_update_',
		'auto_update_',
		'default_term_',
	];

	/** 常見第三方前綴（不一定裝在站上；見檔頭）。 */
	public const THIRD_PARTY = [
		'actionscheduler',
		'action_scheduler',
		'wpseo',
		'yoast',
		'wpforms',
		'gf',
		'rg_form',
		'rg_lead',
		'wfls',
		'wordfence',
		'wpml',
		'icl',
		'litespeed',
		'w3tc',
		'aioseo',
		'wpcf7',
		'rank_math',
		'elementor',
		'jetpack',
		'woocommerce',
		'wc',
	];

	/**
	 * 前綴跟核心 option 衝突的原因（空字串＝沒衝突）：等於核心 option、蓋到核心 option（核心 option 以「前綴_」開頭）、
	 * 落在核心家族底下或蓋到核心家族。
	 *
	 * @param string $token 正規化過的前綴（小寫底線）。
	 */
	public static function prefix_problem( string $token ): string {
		$token = strtolower( $token );
		if ( '' === $token ) {
			return '';
		}
		foreach ( self::core_options() as $core ) {
			if ( $token === $core || 0 === strpos( $core, $token . '_' ) ) {
				return sprintf( /* translators: %s: option 名稱 */ __( '蓋到 WordPress 核心的 option（%s）', 'ys-mcp' ), $core );
			}
		}
		foreach ( self::CORE_FAMILIES as $family ) {
			$bare = rtrim( $family, '_' );
			if ( 0 === strpos( $token . '_', $family ) || 0 === strpos( $bare, $token . '_' ) ) {
				return sprintf( /* translators: %s: option 名稱的開頭 */ __( '在 WordPress 核心的 option 家族（%s…）裡', 'ys-mcp' ), $family );
			}
		}
		return '';
	}

	/**
	 * option 名稱是不是核心的（完整名稱或核心家族底下）。
	 *
	 * @param string $name option 名稱。
	 */
	public static function is_core_option( string $name ): bool {
		$name = strtolower( $name );
		if ( in_array( $name, self::core_options(), true ) ) {
			return true;
		}
		foreach ( self::CORE_FAMILIES as $family ) {
			if ( 0 === strpos( $name, $family ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 核心 option 加上這個站的 {prefix}user_roles。
	 *
	 * @return string[]
	 */
	private static function core_options(): array {
		global $wpdb;
		$out = self::CORE_OPTIONS;
		if ( isset( $wpdb->prefix ) && is_string( $wpdb->prefix ) && '' !== $wpdb->prefix ) {
			$out[] = strtolower( $wpdb->prefix ) . 'user_roles';
		}
		return $out;
	}
}
