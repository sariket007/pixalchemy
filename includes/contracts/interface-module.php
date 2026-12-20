<?php
/**
 * Declarative module contract for PixAlchemy extensions (e.g., 1.1.0 Detailed Optimisation).
 *
 * @package PixAlchemy
 */

declare(strict_types=1);

namespace PixAlchemy\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Interface Module_Interface
 */
interface Module_Interface {

	/**
	 * Unique module identifier slug.
	 *
	 * @return string
	 */
	public function get_id(): string;

	/**
	 * Register WordPress hooks for this module.
	 *
	 * @return void
	 */
	public function register_hooks(): void;
}
