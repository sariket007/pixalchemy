<?php
/**
 * Central plugin container, activation compatibility gate, and extension module registry.
 *
 * @package PixAlchemy
 */

declare(strict_types=1);

namespace PixAlchemy;

use PixAlchemy\Contracts\Module_Interface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Plugin
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Compatibility validator.
	 *
	 * @var Compatibility
	 */
	private Compatibility $compatibility;

	/**
	 * Settings service.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Storage service.
	 *
	 * @var Storage
	 */
	private Storage $storage;

	/**
	 * Attachment relations service.
	 *
	 * @var Relations
	 */
	private Relations $relations;

	/**
	 * Image processor service.
	 *
	 * @var Processor
	 */
	private Processor $processor;

	/**
	 * Registered extension modules (e.g., 1.1.0 Detailed Optimisation).
	 *
	 * @var array<string, Module_Interface>
	 */
	private array $modules = array();

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->compatibility = new Compatibility();
		$this->settings      = new Settings();
		$this->storage       = new Storage();
		$this->relations     = new Relations();
		$this->processor     = new Processor( $this->settings, $this->storage, $this->relations );
	}

	/**
	 * Retrieve singleton instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Boot plugin services on plugins_loaded.
	 *
	 * @return void
	 */
	public static function boot(): void {
		self::instance()->init();
	}

	/**
	 * Activation handler with strict environment compatibility gate.
	 *
	 * @return void
	 */
	public static function activate(): void {
		$compatibility = new Compatibility();
		$report        = $compatibility->evaluate();

		if ( empty( $report['compatible'] ) ) {
			self::abort_activation( $report );
		}

		if ( ! wp_next_scheduled( 'pixalchemy_cleanup_staging' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'pixalchemy_cleanup_staging' );
		}
	}

	/**
	 * Deactivation cleanup handler.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'pixalchemy_cleanup_staging' );
		( new Storage() )->purge_stale_staging( 0 );
	}

	/**
	 * Wire up core services, admin UI, AJAX endpoints, and registered extension modules.
	 *
	 * @return void
	 */
	public function init(): void {
		$this->settings->register_hooks();
		$this->relations->register_hooks();
		$this->processor->register_hooks();

		if ( is_admin() ) {
			( new Admin( $this->settings, $this->compatibility ) )->register_hooks();
			( new Ajax( $this->processor, $this->storage, $this->relations ) )->register_hooks();
		}

		/**
		 * Allow extension modules (such as 1.1.0 Detailed Optimisation) to register cleanly.
		 *
		 * @param Plugin $plugin Active plugin container.
		 */
		do_action( 'pixalchemy_register_modules', $this );

		foreach ( $this->modules as $module ) {
			$module->register_hooks();
		}
	}

	/**
	 * Register a declarative module implementing Module_Interface.
	 *
	 * @param Module_Interface $module Module instance.
	 * @return void
	 */
	public function register_module( Module_Interface $module ): void {
		$this->modules[ $module->get_id() ] = $module;
	}

	/**
	 * Expose Processor service for extension modules (e.g., 1.1.0 Detailed Optimisation).
	 *
	 * @return Processor
	 */
	public function processor(): Processor {
		return $this->processor;
	}

	/**
	 * Expose Storage service for extension modules.
	 *
	 * @return Storage
	 */
	public function storage(): Storage {
		return $this->storage;
	}

	/**
	 * Expose Relations service for extension modules.
	 *
	 * @return Relations
	 */
	public function relations(): Relations {
		return $this->relations;
	}

	/**
	 * Deactivate plugin and display failed environment requirements.
	 *
	 * @param array<string, mixed> $report Compatibility evaluation report.
	 * @return void
	 */
	private static function abort_activation( array $report ): void {
		deactivate_plugins( plugin_basename( PIXALCHEMY_FILE ) );

		$failed = array();
		foreach ( $report['checks'] as $check ) {
			if ( empty( $check['ok'] ) ) {
				$failed[] = sprintf(
					'%s: %s (requires %s)',
					(string) $check['label'],
					(string) $check['current'],
					(string) $check['req']
				);
			}
		}

		wp_die(
			esc_html__( 'PixAlchemy could not be activated because your environment does not meet minimum requirements: ', 'pixalchemy' ) . esc_html( implode( '; ', $failed ) ),
			esc_html__( 'Plugin Activation Blocked', 'pixalchemy' ),
			array( 'back_link' => true )
		);
	}
}
