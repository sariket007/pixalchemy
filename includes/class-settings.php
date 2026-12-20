<?php
/**
 * Plugin settings registration, sanitization, and big_image_size_threshold filter.
 *
 * @package PixAlchemy
 */

declare(strict_types=1);

namespace PixAlchemy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Settings
 */
class Settings {

	/**
	 * Allowed optimization modes.
	 *
	 * @var array<int, string>
	 */
	private const ALLOWED_MODES = array( 'compress', 'resize', 'resize_crop' );

	/**
	 * Register settings and WordPress threshold filter hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_filter( 'big_image_size_threshold', array( $this, 'filter_big_image_threshold' ), 20 );
	}

	/**
	 * Register the option group with WordPress Settings API.
	 *
	 * @return void
	 */
	public function register_settings(): void {
		register_setting(
			'pixalchemy_settings_group',
			PIXALCHEMY_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => $this->get_defaults(),
			)
		);
	}

	/**
	 * Return default plugin settings.
	 *
	 * @return array<string, int|string>
	 */
	public function get_defaults(): array {
		return array(
			'runtime_enabled'       => 0,
			'runtime_mode'          => 'compress',
			'runtime_quality'       => 80,
			'runtime_max_w'         => 1920,
			'runtime_max_h'         => 1920,
			'disable_wp_big_scaled' => 0,
		);
	}

	/**
	 * Retrieve merged plugin settings.
	 *
	 * @return array<string, int|string>
	 */
	public function get_all(): array {
		$saved = get_option( PIXALCHEMY_OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), $this->get_defaults() );
	}

	/**
	 * Sanitize incoming settings payload.
	 *
	 * @param mixed $input Raw form input.
	 * @return array<string, int|string>
	 */
	public function sanitize( $input ): array {
		$merged = wp_parse_args( is_array( $input ) ? $input : array(), $this->get_defaults() );
		$mode   = sanitize_key( (string) $merged['runtime_mode'] );

		if ( ! in_array( $mode, self::ALLOWED_MODES, true ) ) {
			$mode = 'compress';
		}

		return array(
			'runtime_enabled'       => ! empty( $merged['runtime_enabled'] ) ? 1 : 0,
			'runtime_mode'          => $mode,
			'runtime_quality'       => max( 10, min( 100, absint( $merged['runtime_quality'] ) ) ),
			'runtime_max_w'         => absint( $merged['runtime_max_w'] ),
			'runtime_max_h'         => absint( $merged['runtime_max_h'] ),
			'disable_wp_big_scaled' => ! empty( $merged['disable_wp_big_scaled'] ) ? 1 : 0,
		);
	}

	/**
	 * Optionally disable WordPress's default 2560px -scaled image threshold.
	 *
	 * @param int|false $threshold Current WordPress threshold.
	 * @return int|false
	 */
	public function filter_big_image_threshold( $threshold ) {
		$settings = $this->get_all();
		if ( ! empty( $settings['disable_wp_big_scaled'] ) ) {
			return false;
		}

		return $threshold;
	}
}
