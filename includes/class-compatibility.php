<?php
/**
 * Runtime environment and compatibility diagnostics.
 *
 * @package PixAlchemy
 */

declare(strict_types=1);

namespace PixAlchemy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Compatibility
 */
class Compatibility {

	/**
	 * Evaluate server and WordPress compatibility requirements.
	 *
	 * @return array<string, mixed>
	 */
	public function evaluate(): array {
		global $wp_version;

		$current_wp  = isset( $wp_version ) ? (string) $wp_version : '0.0';
		$current_php = PHP_VERSION;
		$checks      = array(
			$this->build_check( __( 'PHP Version', 'pixalchemy' ), $current_php, PIXALCHEMY_MIN_PHP . '+', version_compare( $current_php, PIXALCHEMY_MIN_PHP, '>=' ) ),
			$this->build_check( __( 'WordPress Version', 'pixalchemy' ), $current_wp, PIXALCHEMY_MIN_WP . '+', version_compare( $current_wp, PIXALCHEMY_MIN_WP, '>=' ) ),
			$this->check_image_editor(),
			$this->check_uploads_writable(),
			$this->check_temp_writable(),
		);

		return array(
			'compatible' => $this->all_checks_passed( $checks ),
			'checks'     => $checks,
			'warnings'   => $this->collect_warnings( $current_php, $current_wp ),
		);
	}

	/**
	 * Check whether Imagick or GD is available.
	 *
	 * @return array<string, mixed>
	 */
	private function check_image_editor(): array {
		$has_imagick = extension_loaded( 'imagick' ) && class_exists( '\Imagick' );
		$has_gd      = extension_loaded( 'gd' ) && function_exists( 'imagecreatetruecolor' );

		return $this->build_check(
			__( 'Image Editor Extension', 'pixalchemy' ),
			$this->format_editor_label( $has_imagick, $has_gd ),
			__( 'Imagick or GD', 'pixalchemy' ),
			$has_imagick || $has_gd
		);
	}

	/**
	 * Check whether WordPress uploads directory is writable.
	 *
	 * @return array<string, mixed>
	 */
	private function check_uploads_writable(): array {
		$upload_dir = wp_upload_dir( null, false );
		$writable   = empty( $upload_dir['error'] )
			&& ! empty( $upload_dir['basedir'] )
			&& is_dir( (string) $upload_dir['basedir'] )
			&& wp_is_writable( (string) $upload_dir['basedir'] );

		return $this->build_check(
			__( 'Uploads Directory', 'pixalchemy' ),
			$writable ? __( 'Writable', 'pixalchemy' ) : __( 'Not writable', 'pixalchemy' ),
			__( 'Writable', 'pixalchemy' ),
			$writable
		);
	}

	/**
	 * Check whether system temp directory is writable for private staging.
	 *
	 * @return array<string, mixed>
	 */
	private function check_temp_writable(): array {
		$temp_dir = get_temp_dir();
		$writable = '' !== $temp_dir && is_dir( $temp_dir ) && wp_is_writable( $temp_dir );

		return $this->build_check(
			__( 'System Temp Directory', 'pixalchemy' ),
			$writable ? __( 'Writable', 'pixalchemy' ) : __( 'Not writable', 'pixalchemy' ),
			__( 'Writable', 'pixalchemy' ),
			$writable
		);
	}

	/**
	 * Build a normalized compatibility check row.
	 *
	 * @param string $label   Requirement label.
	 * @param string $current Detected state.
	 * @param string $req     Minimum requirement label.
	 * @param bool   $passed  Whether requirement passed.
	 * @return array<string, mixed>
	 */
	private function build_check( string $label, string $current, string $req, bool $passed ): array {
		return array(
			'label'   => $label,
			'current' => $current,
			'req'     => $req,
			'ok'      => $passed,
		);
	}

	/**
	 * Format detected PHP image libraries for display.
	 *
	 * @param bool $has_imagick Whether Imagick is loaded.
	 * @param bool $has_gd      Whether GD is loaded.
	 * @return string
	 */
	private function format_editor_label( bool $has_imagick, bool $has_gd ): string {
		if ( $has_imagick && $has_gd ) {
			return 'Imagick + GD';
		}
		if ( $has_imagick ) {
			return 'Imagick';
		}
		if ( $has_gd ) {
			return 'GD';
		}

		return __( 'None detected', 'pixalchemy' );
	}

	/**
	 * Determine whether all mandatory compatibility checks passed.
	 *
	 * @param array<int, array<string, mixed>> $checks Check rows.
	 * @return bool
	 */
	private function all_checks_passed( array $checks ): bool {
		foreach ( $checks as $check ) {
			if ( empty( $check['ok'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Collect non-blocking tested-version advisories.
	 *
	 * @param string $current_php Running PHP version.
	 * @param string $current_wp  Running WordPress version.
	 * @return array<int, string>
	 */
	private function collect_warnings( string $current_php, string $current_wp ): array {
		$warnings = array();

		if ( version_compare( $current_php, PIXALCHEMY_TESTED_PHP . '.99', '>' ) ) {
			$warnings[] = sprintf(
				/* translators: 1: running PHP version, 2: tested PHP version */
				__( 'PHP %1$s is newer than the tested PHP %2$s baseline.', 'pixalchemy' ),
				$current_php,
				PIXALCHEMY_TESTED_PHP
			);
		}

		if ( version_compare( $current_wp, PIXALCHEMY_TESTED_WP . '.99', '>' ) ) {
			$warnings[] = sprintf(
				/* translators: 1: running WordPress version, 2: tested WordPress version */
				__( 'WordPress %1$s is newer than the tested WordPress %2$s baseline.', 'pixalchemy' ),
				$current_wp,
				PIXALCHEMY_TESTED_WP
			);
		}

		return $warnings;
	}
}
