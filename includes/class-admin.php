<?php
/**
 * Admin UI with declarative tab registry (Settings, Optimization, Originals Cleanup).
 *
 * @package PixAlchemy
 */

declare(strict_types=1);

namespace PixAlchemy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Admin
 */
class Admin {

	/**
	 * Settings service.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Compatibility validator.
	 *
	 * @var Compatibility
	 */
	private Compatibility $compatibility;

	/**
	 * Constructor.
	 *
	 * @param Settings      $settings      Settings instance.
	 * @param Compatibility $compatibility Compatibility instance.
	 */
	public function __construct( Settings $settings, Compatibility $compatibility ) {
		$this->settings      = $settings;
		$this->compatibility = $compatibility;
	}

	/**
	 * Register admin menu and asset hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'render_compatibility_notice' ) );
	}

	/**
	 * Add PixAlchemy submenu under Media.
	 *
	 * @return void
	 */
	public function register_menu(): void {
		add_media_page(
			__( 'PixAlchemy', 'pixalchemy' ),
			__( 'PixAlchemy', 'pixalchemy' ),
			'manage_options',
			'pixalchemy',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueue styles and scripts strictly on the PixAlchemy admin screen.
	 *
	 * @param string $hook_suffix Current admin screen hook.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( 'media_page_pixalchemy' !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style( 'pixalchemy-admin', PIXALCHEMY_URL . 'assets/admin.css', array(), PIXALCHEMY_VERSION );
		wp_enqueue_script( 'pixalchemy-admin', PIXALCHEMY_URL . 'assets/admin.js', array(), PIXALCHEMY_VERSION, true );

		wp_localize_script(
			'pixalchemy-admin',
			'pixalchemyConfig',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'pixalchemy_ajax_nonce' ),
				'maxBatch'   => PIXALCHEMY_MAX_BATCH,
				'cleanupUrl' => admin_url( 'upload.php?page=pixalchemy&tab=cleanup' ),
				'i18n'       => $this->get_js_strings(),
			)
		);
	}

	/**
	 * Render main PixAlchemy admin page with extensible tab registry.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'pixalchemy' ) );
		}

		$tabs = $this->get_tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab navigation parameter.
		$requested_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings';
		$active_tab    = isset( $tabs[ $requested_tab ] ) ? $requested_tab : 'settings';
		?>
		<div class="wrap pixalchemy-wrap" data-active-tab="<?php echo esc_attr( $active_tab ); ?>">
			<h1><?php esc_html_e( 'PixAlchemy — Image Resize & Optimisation', 'pixalchemy' ); ?></h1>

			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'PixAlchemy sections', 'pixalchemy' ); ?>">
				<?php foreach ( $tabs as $slug => $tab_def ) : ?>
					<a href="<?php echo esc_url( admin_url( 'upload.php?page=pixalchemy&tab=' . $slug ) ); ?>"
					   class="nav-tab <?php echo esc_attr( $active_tab === $slug ? 'nav-tab-active' : '' ); ?>">
						<?php echo esc_html( (string) $tab_def['label'] ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="pixalchemy-tab-content">
				<?php
				if ( is_callable( $tabs[ $active_tab ]['callback'] ) ) {
					call_user_func( $tabs[ $active_tab ]['callback'] );
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Return declarative tab registry (extensible in 1.1.0 via pixalchemy_admin_tabs filter).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function get_tabs(): array {
		$default_tabs = array(
			'settings'     => array(
				'label'    => __( 'Settings', 'pixalchemy' ),
				'callback' => array( $this, 'render_settings_tab' ),
			),
			'optimization' => array(
				'label'    => __( 'Optimization', 'pixalchemy' ),
				'callback' => array( $this, 'render_optimization_tab' ),
			),
			'cleanup'      => array(
				'label'    => __( 'Originals Cleanup', 'pixalchemy' ),
				'callback' => array( $this, 'render_cleanup_tab' ),
			),
		);

		/**
		 * Filter PixAlchemy admin tabs so extension modules (e.g., 1.1.0 Detailed Optimisation) can register tabs.
		 *
		 * @param array<string, array<string, mixed>> $tabs Registered tabs keyed by slug.
		 */
		$filtered = apply_filters( 'pixalchemy_admin_tabs', $default_tabs );
		return is_array( $filtered ) && ! empty( $filtered ) ? $filtered : $default_tabs;
	}

	/**
	 * Return localized strings passed to admin.js.
	 *
	 * @return array<string, string>
	 */
	private function get_js_strings(): array {
		return array(
			'selected'            => __( 'selected', 'pixalchemy' ),
			'loading'             => __( 'Loading...', 'pixalchemy' ),
			'loadFailed'          => __( 'Failed to load images.', 'pixalchemy' ),
			'noImages'            => __( 'No JPEG/PNG images found.', 'pixalchemy' ),
			'networkError'        => __( 'Network error loading images.', 'pixalchemy' ),
			'cropDimsRequired'    => __( 'Cropped resize requires both Max Width and Max Height greater than 0.', 'pixalchemy' ),
			'saveBtn'             => __( 'Save as Optimized Copies', 'pixalchemy' ),
			'compareBtn'          => __( 'Compare', 'pixalchemy' ),
			'discardedMsg'        => __( 'Staged previews discarded. Original files untouched.', 'pixalchemy' ),
			'commitError'         => __( 'Network error while saving optimized copies.', 'pixalchemy' ),
			'processingPrefix'    => __( 'Processing', 'pixalchemy' ),
			'savingProgress'      => __( 'Creating optimized Media Library copies...', 'pixalchemy' ),
			'savedCountPrefix'    => __( 'Created optimized copies:', 'pixalchemy' ),
			'originalsSafeNote'   => __( 'Originals were kept untouched and added to Originals Cleanup.', 'pixalchemy' ),
			'badgeOptimizedCopy'  => __( 'Optimized copy', 'pixalchemy' ),
			'badgeHasOptimized'   => __( 'Has optimized copy', 'pixalchemy' ),
			'cleanupEmpty'        => __( 'No original images are queued for cleanup.', 'pixalchemy' ),
			'cleanupConfirm'      => __( 'Permanently delete the selected original images? Their optimized copies will remain in the Media Library. Any posts still linking directly to an original file URL will need updating.', 'pixalchemy' ),
			'cleanupDeleting'     => __( 'Deleting selected original images...', 'pixalchemy' ),
			'cleanupDeletedLabel' => __( 'Permanently deleted originals:', 'pixalchemy' ),
			'cleanupSkippedLabel' => __( 'Skipped:', 'pixalchemy' ),
			'cleanupError'        => __( 'Network error while deleting originals.', 'pixalchemy' ),
			'attachedToPrefix'    => __( 'Attached to:', 'pixalchemy' ),
			'unattachedLabel'     => __( 'Unattached', 'pixalchemy' ),
			'pageLabel'           => __( 'Page', 'pixalchemy' ),
			'ofLabel'             => __( 'of', 'pixalchemy' ),
			'prevLabel'           => __( 'Previous', 'pixalchemy' ),
			'nextLabel'           => __( 'Next', 'pixalchemy' ),
			'savedSuffix'         => __( 'saved', 'pixalchemy' ),
			'largerSuffix'        => __( 'larger', 'pixalchemy' ),
		);
	}

	/**
	 * Render Settings tab with Runtime options, big_image_size_threshold toggle, and Compatibility card.
	 *
	 * @return void
	 */
	public function render_settings_tab(): void {
		$opts   = $this->settings->get_all();
		$report = $this->compatibility->evaluate();
		?>
		<div class="pixalchemy-settings-layout">
			<form method="post" action="options.php" class="pixalchemy-settings-form">
				<?php settings_fields( 'pixalchemy_settings_group' ); ?>
				<h2><?php esc_html_e( 'Runtime & Upload Settings', 'pixalchemy' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Runtime Auto-Optimizer', 'pixalchemy' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( PIXALCHEMY_OPTION ); ?>[runtime_enabled]" value="1" <?php checked( (int) $opts['runtime_enabled'], 1 ); ?>>
								<?php esc_html_e( 'Optimize new JPEG/PNG uploads automatically', 'pixalchemy' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Off by default. Runs during upload using WordPress native image editors.', 'pixalchemy' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Disable WordPress Auto-Scaling', 'pixalchemy' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( PIXALCHEMY_OPTION ); ?>[disable_wp_big_scaled]" value="1" <?php checked( (int) $opts['disable_wp_big_scaled'], 1 ); ?>>
								<?php esc_html_e( 'Disable native 2560px big_image_size_threshold (-scaled copies)', 'pixalchemy' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Applies the big_image_size_threshold filter directly without modifying your theme.', 'pixalchemy' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Runtime Mode', 'pixalchemy' ); ?></th>
						<td>
							<select name="<?php echo esc_attr( PIXALCHEMY_OPTION ); ?>[runtime_mode]">
								<option value="compress" <?php selected( (string) $opts['runtime_mode'], 'compress' ); ?>><?php esc_html_e( 'Compress Only (keep dimensions)', 'pixalchemy' ); ?></option>
								<option value="resize" <?php selected( (string) $opts['runtime_mode'], 'resize' ); ?>><?php esc_html_e( 'Resize + Compress (no crop)', 'pixalchemy' ); ?></option>
								<option value="resize_crop" <?php selected( (string) $opts['runtime_mode'], 'resize_crop' ); ?>><?php esc_html_e( 'Resize + Compress (cropped)', 'pixalchemy' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Compression Quality', 'pixalchemy' ); ?></th>
						<td>
							<input type="number" name="<?php echo esc_attr( PIXALCHEMY_OPTION ); ?>[runtime_quality]" value="<?php echo esc_attr( (string) $opts['runtime_quality'] ); ?>" min="10" max="100" class="small-text"> %
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Max Dimensions (Resize modes)', 'pixalchemy' ); ?></th>
						<td>
							<input type="number" name="<?php echo esc_attr( PIXALCHEMY_OPTION ); ?>[runtime_max_w]" value="<?php echo esc_attr( (string) $opts['runtime_max_w'] ); ?>" min="0" class="small-text">
							<?php esc_html_e( 'px (Width)', 'pixalchemy' ); ?> &times;
							<input type="number" name="<?php echo esc_attr( PIXALCHEMY_OPTION ); ?>[runtime_max_h]" value="<?php echo esc_attr( (string) $opts['runtime_max_h'] ); ?>" min="0" class="small-text">
							<?php esc_html_e( 'px (Height)', 'pixalchemy' ); ?>
							<p class="description">
								<?php esc_html_e( 'Use 0 on either side to constrain one axis (no-crop mode). Cropped mode requires both values > 0. Images are never upscaled.', 'pixalchemy' ); ?>
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Settings', 'pixalchemy' ) ); ?>
			</form>

			<?php $this->render_compatibility_card( $report ); ?>
		</div>
		<?php
	}

	/**
	 * Render Optimization tab (staged 20-image non-destructive review & side-by-side modal).
	 *
	 * @return void
	 */
	public function render_optimization_tab(): void {
		?>
		<div class="pixalchemy-panel">
			<div class="pixalchemy-controls">
				<div class="pixalchemy-field">
					<label for="pixalchemy-mode"><?php esc_html_e( 'Action', 'pixalchemy' ); ?></label>
					<select id="pixalchemy-mode">
						<option value="compress"><?php esc_html_e( 'Compress Only (keep dimensions)', 'pixalchemy' ); ?></option>
						<option value="resize"><?php esc_html_e( 'Resize + Compress (no crop)', 'pixalchemy' ); ?></option>
						<option value="resize_crop"><?php esc_html_e( 'Resize + Compress (cropped)', 'pixalchemy' ); ?></option>
					</select>
				</div>

				<div class="pixalchemy-field">
					<label for="pixalchemy-quality"><?php esc_html_e( 'Quality (%)', 'pixalchemy' ); ?></label>
					<input type="number" id="pixalchemy-quality" value="80" min="10" max="100" class="small-text">
				</div>

				<div class="pixalchemy-field pixalchemy-resize-only" hidden>
					<label for="pixalchemy-max-w"><?php esc_html_e( 'Max Width (px)', 'pixalchemy' ); ?></label>
					<input type="number" id="pixalchemy-max-w" value="1600" min="0" class="small-text">
				</div>

				<div class="pixalchemy-field pixalchemy-resize-only" hidden>
					<label for="pixalchemy-max-h"><?php esc_html_e( 'Max Height (px)', 'pixalchemy' ); ?></label>
					<input type="number" id="pixalchemy-max-h" value="1600" min="0" class="small-text">
				</div>
			</div>

			<div class="pixalchemy-toolbar">
				<div class="pixalchemy-search-group">
					<input type="search" id="pixalchemy-search" placeholder="<?php esc_attr_e( 'Search filename...', 'pixalchemy' ); ?>" class="regular-text">
					<button type="button" id="pixalchemy-search-btn" class="button"><?php esc_html_e( 'Filter', 'pixalchemy' ); ?></button>
				</div>
				<div class="pixalchemy-selection-bar">
					<span id="pixalchemy-selected-count">0 / <?php echo esc_html( (string) PIXALCHEMY_MAX_BATCH ); ?> <?php esc_html_e( 'selected', 'pixalchemy' ); ?></span>
					<button type="button" id="pixalchemy-clear-sel" class="button" disabled><?php esc_html_e( 'Clear', 'pixalchemy' ); ?></button>
					<button type="button" id="pixalchemy-preview-btn" class="button button-primary" disabled><?php esc_html_e( 'Preview Optimization', 'pixalchemy' ); ?></button>
				</div>
			</div>
			<p class="description pixalchemy-toolbar-note">
				<?php esc_html_e( 'Showing JPEG & PNG images only. WebP files are excluded as they are already web-optimized.', 'pixalchemy' ); ?>
			</p>
		</div>

		<div id="pixalchemy-notice" class="notice" hidden><p></p></div>

		<div id="pixalchemy-progress" class="pixalchemy-progress" hidden>
			<div class="pixalchemy-progress-bar"><span id="pixalchemy-progress-fill"></span></div>
			<span id="pixalchemy-progress-text"></span>
		</div>

		<?php
		$this->render_optimization_tables();
		$this->render_compare_modal();
	}

	/**
	 * Render staged Before/After review table and Media Library browser table.
	 *
	 * @return void
	 */
	private function render_optimization_tables(): void {
		?>
		<div id="pixalchemy-review-section" class="pixalchemy-review" hidden>
			<div class="pixalchemy-review-header">
				<div>
					<h2><?php esc_html_e( 'Before vs. After Review', 'pixalchemy' ); ?></h2>
					<p class="description">
						<?php esc_html_e( 'Approved items are saved as new Media Library copies. Original files stay intact and appear in Originals Cleanup.', 'pixalchemy' ); ?>
					</p>
				</div>
				<div class="pixalchemy-review-actions">
					<button type="button" id="pixalchemy-discard-btn" class="button"><?php esc_html_e( 'Discard All', 'pixalchemy' ); ?></button>
					<button type="button" id="pixalchemy-commit-btn" class="button button-primary"><?php esc_html_e( 'Save as Optimized Copies', 'pixalchemy' ); ?></button>
				</div>
			</div>
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<td class="check-column"><input type="checkbox" id="pixalchemy-review-all" checked aria-label="<?php esc_attr_e( 'Select all staged items', 'pixalchemy' ); ?>"></td>
						<th class="pixalchemy-col-thumb"><?php esc_html_e( 'Image', 'pixalchemy' ); ?></th>
						<th><?php esc_html_e( 'File', 'pixalchemy' ); ?></th>
						<th><?php esc_html_e( 'Before', 'pixalchemy' ); ?></th>
						<th><?php esc_html_e( 'After', 'pixalchemy' ); ?></th>
						<th><?php esc_html_e( 'Difference', 'pixalchemy' ); ?></th>
						<th class="pixalchemy-col-compare"><?php esc_html_e( 'Compare', 'pixalchemy' ); ?></th>
					</tr>
				</thead>
				<tbody id="pixalchemy-review-body"></tbody>
			</table>
		</div>

		<div id="pixalchemy-library-section">
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<td class="check-column"></td>
						<th class="pixalchemy-col-thumb"><?php esc_html_e( 'Preview', 'pixalchemy' ); ?></th>
						<th><?php esc_html_e( 'Filename', 'pixalchemy' ); ?></th>
						<th><?php esc_html_e( 'Dimensions', 'pixalchemy' ); ?></th>
						<th><?php esc_html_e( 'File Size', 'pixalchemy' ); ?></th>
						<th><?php esc_html_e( 'Type', 'pixalchemy' ); ?></th>
					</tr>
				</thead>
				<tbody id="pixalchemy-media-body">
					<tr><td colspan="6"><?php esc_html_e( 'Loading images...', 'pixalchemy' ); ?></td></tr>
				</tbody>
			</table>
			<div class="tablenav bottom">
				<div class="tablenav-pages" id="pixalchemy-pagination"></div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render Originals Cleanup tab for selective bulk deletion of originals with active optimized copies.
	 *
	 * @return void
	 */
	public function render_cleanup_tab(): void {
		?>
		<div class="pixalchemy-panel">
			<div class="pixalchemy-cleanup-header">
				<div>
					<h2><?php esc_html_e( 'Originals Cleanup Queue', 'pixalchemy' ); ?></h2>
					<p class="description">
						<?php esc_html_e( 'Original images listed here each have an active optimized copy in your Media Library. If an optimized copy is deleted or trashed, its original is automatically dequeued from this list so you never lose the last copy.', 'pixalchemy' ); ?>
					</p>
				</div>
				<div class="pixalchemy-selection-bar">
					<span id="pixalchemy-cleanup-count">0 <?php esc_html_e( 'selected', 'pixalchemy' ); ?></span>
					<button type="button" id="pixalchemy-cleanup-refresh" class="button"><?php esc_html_e( 'Refresh', 'pixalchemy' ); ?></button>
					<button type="button" id="pixalchemy-cleanup-delete" class="button button-link-delete pixalchemy-btn-danger" disabled><?php esc_html_e( 'Delete Selected Originals', 'pixalchemy' ); ?></button>
				</div>
			</div>
		</div>

		<div id="pixalchemy-cleanup-notice" class="notice" hidden><p></p></div>

		<table class="wp-list-table widefat fixed striped">
			<thead>
				<tr>
					<td class="check-column"><input type="checkbox" id="pixalchemy-cleanup-all" aria-label="<?php esc_attr_e( 'Select all originals on page', 'pixalchemy' ); ?>"></td>
					<th class="pixalchemy-col-thumb"><?php esc_html_e( 'Original', 'pixalchemy' ); ?></th>
					<th><?php esc_html_e( 'Original File', 'pixalchemy' ); ?></th>
					<th><?php esc_html_e( 'Optimized Copy', 'pixalchemy' ); ?></th>
					<th><?php esc_html_e( 'Size Comparison', 'pixalchemy' ); ?></th>
					<th><?php esc_html_e( 'Usage Note', 'pixalchemy' ); ?></th>
				</tr>
			</thead>
			<tbody id="pixalchemy-cleanup-body">
				<tr><td colspan="6"><?php esc_html_e( 'Loading originals queue...', 'pixalchemy' ); ?></td></tr>
			</tbody>
		</table>

		<div class="tablenav bottom">
			<div class="tablenav-pages" id="pixalchemy-cleanup-pagination"></div>
		</div>
		<?php
	}

	/**
	 * Render live System Compatibility status card.
	 *
	 * @param array<string, mixed> $report Evaluated compatibility data.
	 * @return void
	 */
	private function render_compatibility_card( array $report ): void {
		$is_compatible = ! empty( $report['compatible'] );
		$status_class  = $is_compatible ? 'pixalchemy-badge-ok' : 'pixalchemy-badge-fail';
		$status_label  = $is_compatible
			? __( 'Compatible', 'pixalchemy' )
			: __( 'Action Required', 'pixalchemy' );
		?>
		<div class="pixalchemy-compat-card">
			<div class="pixalchemy-compat-header">
				<h2><?php esc_html_e( 'System Compatibility', 'pixalchemy' ); ?></h2>
				<span class="pixalchemy-badge <?php echo esc_attr( $status_class ); ?>"><?php echo esc_html( $status_label ); ?></span>
			</div>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Requirement', 'pixalchemy' ); ?></th>
						<th><?php esc_html_e( 'Detected', 'pixalchemy' ); ?></th>
						<th><?php esc_html_e( 'Minimum', 'pixalchemy' ); ?></th>
						<th><?php esc_html_e( 'Status', 'pixalchemy' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $report['checks'] as $check ) : ?>
						<tr>
							<td><?php echo esc_html( (string) $check['label'] ); ?></td>
							<td><?php echo esc_html( (string) $check['current'] ); ?></td>
							<td><?php echo esc_html( (string) $check['req'] ); ?></td>
							<?php $check_ok = ! empty( $check['ok'] ); ?>
							<td>
								<span class="<?php echo esc_attr( $check_ok ? 'pixalchemy-diff-saved' : 'pixalchemy-diff-larger' ); ?>">
									<?php echo esc_html( $check_ok ? __( 'Pass', 'pixalchemy' ) : __( 'Fail', 'pixalchemy' ) ); ?>
								</span>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<?php if ( ! empty( $report['warnings'] ) ) : ?>
				<div class="notice notice-warning inline pixalchemy-compat-warning">
					<?php foreach ( $report['warnings'] as $warning ) : ?>
						<p><?php echo esc_html( (string) $warning ); ?></p>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render side-by-side comparison modal markup.
	 *
	 * @return void
	 */
	private function render_compare_modal(): void {
		?>
		<div id="pixalchemy-compare-modal" class="pixalchemy-modal" role="dialog" aria-modal="true" aria-labelledby="pixalchemy-modal-title" hidden>
			<div class="pixalchemy-modal-backdrop" data-close="1"></div>
			<div class="pixalchemy-modal-dialog">
				<div class="pixalchemy-modal-header">
					<div>
						<h2 id="pixalchemy-modal-title"></h2>
						<span id="pixalchemy-modal-diff" class="pixalchemy-modal-diff"></span>
					</div>
					<button type="button" id="pixalchemy-modal-close" class="pixalchemy-modal-close" aria-label="<?php esc_attr_e( 'Close', 'pixalchemy' ); ?>">&times;</button>
				</div>
				<div class="pixalchemy-modal-body">
					<div class="pixalchemy-compare-pane">
						<div class="pixalchemy-compare-meta">
							<strong><?php esc_html_e( 'Before (Original)', 'pixalchemy' ); ?></strong>
							<span id="pixalchemy-modal-before-meta"></span>
						</div>
						<div class="pixalchemy-compare-stage">
							<img id="pixalchemy-modal-before-img" src="" alt="<?php esc_attr_e( 'Original image', 'pixalchemy' ); ?>">
						</div>
					</div>
					<div class="pixalchemy-compare-pane">
						<div class="pixalchemy-compare-meta">
							<strong><?php esc_html_e( 'After (Optimized)', 'pixalchemy' ); ?></strong>
							<span id="pixalchemy-modal-after-meta"></span>
						</div>
						<div class="pixalchemy-compare-stage">
							<img id="pixalchemy-modal-after-img" src="" alt="<?php esc_attr_e( 'Optimized image', 'pixalchemy' ); ?>">
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Display a non-blocking admin notice when runtime requirements are missing.
	 *
	 * @return void
	 */
	public function render_compatibility_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'media_page_pixalchemy' ), true ) ) {
			return;
		}

		$report = $this->compatibility->evaluate();
		if ( ! empty( $report['compatible'] ) ) {
			return;
		}

		$missing = $this->format_missing_checks( $report['checks'] );
		if ( empty( $missing ) ) {
			return;
		}
		?>
		<div class="notice notice-warning is-dismissible">
			<p>
				<strong><?php esc_html_e( 'PixAlchemy:', 'pixalchemy' ); ?></strong>
				<?php
				echo esc_html(
					__( 'Image optimization is currently unavailable because the following requirements were not met: ', 'pixalchemy' )
					. implode( '; ', $missing )
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Format failed compatibility checks into readable messages.
	 *
	 * @param array<int, array<string, mixed>> $checks Evaluated check rows.
	 * @return array<int, string>
	 */
	private function format_missing_checks( array $checks ): array {
		$missing = array();
		foreach ( $checks as $check ) {
			if ( empty( $check['ok'] ) ) {
				$missing[] = sprintf(
					/* translators: 1: requirement label, 2: detected value, 3: minimum requirement */
					__( '%1$s: %2$s (requires %3$s)', 'pixalchemy' ),
					(string) $check['label'],
					(string) $check['current'],
					(string) $check['req']
				);
			}
		}

		return $missing;
	}
}
