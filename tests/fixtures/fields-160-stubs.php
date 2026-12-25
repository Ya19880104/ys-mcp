<?php
/**
 * tests/selftest-160-fields.php 的替身：沒有 WordPress 時，A～E 純函式測試要用到的幾個核心函式。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable Generic.Files.OneObjectStructurePerFile, WordPress.NamingConventions.PrefixAllGlobals -- 測試替身，名稱照核心

class WP_Error {

	/** @var string */
	private $code;

	/** @var string */
	private $message;

	public function __construct( $code = '', $message = '' ) {
		$this->code    = (string) $code;
		$this->message = (string) $message;
	}

	public function get_error_code() {
		return $this->code;
	}

	public function get_error_message() {
		return $this->message;
	}
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function is_serialized( $data ) {
	$data = is_string( $data ) ? trim( $data ) : '';
	return 'N;' === $data || 1 === preg_match( '/^(?:[aOE]:\d+:.*[;}]|s:\d+:".*";|[bid]:[0-9.E+-]+;)$/s', $data );
}

function sanitize_text_field( $text ) {
	return trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $text ) ) );
}
