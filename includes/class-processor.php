<?php
/**
 * Non-destructive native WP_Image_Editor processing, staging, and attachment creation engine.
 *
 * @package PixAlchemy
 */

declare(strict_types=1);

namespace PixAlchemy;

use WP_Error;
use WP_Image_Editor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Processor
 */
class Processor {

	private const MAX_DIM       = 8000;
	private const MAX_PIXELS    = 40000000;
	private const ALLOWED_MIMES = array( 'image/jpeg', 'image/png' );
	private const ALLOWED_EXTS  = array( 'jpg', 'jpeg', 'png' );
	private const ALLOWED_MODES = array( 'compress', 'resize', 'resize_crop' );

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
	 * Constructor.
	 *
	 * @param Settings  $settings  Settings instance.
	 * @param Storage   $storage   Storage instance.
	 * @param Relations $relations Relations instance.
	 */
	public function __construct( Settings $settings, Storage $storage, Relations $relations ) {
		$this->settings  = $settings;
		$this->storage   = $storage;
		$this->relations = $relations;
	}

	/**
	 * Register upload and staging cleanup hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_filter( 'wp_handle_upload', array( $this, 'handle_runtime_upload' ), 20, 1 );
		add_action( 'pixalchemy_cleanup_staging', array( $this->storage, 'purge_stale_staging' ) );
	}

	/**
	 * Optimize newly uploaded JPEG/PNG files when Runtime Auto-Optimizer is enabled.
	 *
	 * @param array<string, mixed> $upload Upload payload from WordPress.
	 * @return array<string, mixed>
	 */
	public function handle_runtime_upload( $upload ) {
		if ( ! $this->is_eligible_runtime_upload( $upload ) ) {
			return $upload;
		}

		$file  = (string) $upload['file'];
		$guard = $this->check_dimensions_guard( $file );
		if ( is_wp_error( $guard ) ) {
			return $upload;
		}

		$opts = $this->settings->get_all();
		$args = array(
			'mode'    => $this->normalize_mode( (string) $opts['runtime_mode'] ),
			'quality' => max( 10, min( 100, (int) $opts['runtime_quality'] ) ),
			'max_w'   => absint( $opts['runtime_max_w'] ),
			'max_h'   => absint( $opts['runtime_max_h'] ),
		);

		$this->process_file( $file, $file, (string) $upload['type'], $args );
		clearstatcache( true, $file );

		return $upload;
	}

	/**
	 * Process a single attachment into private out-of-webroot staging without altering the original.
	 *
	 * @param int                  $attachment_id Attachment post ID.
	 * @param array<string, mixed> $args          Optimization parameters.
	 * @return array<string, mixed>|WP_Error
	 */
	public function stage_attachment( int $attachment_id, array $args ) {
		$validated = $this->validate_attachment_source( $attachment_id );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		$staging_dir = $this->storage->get_staging_dir();
		if ( '' === $staging_dir ) {
			return new WP_Error( 'staging_unavailable', __( 'Temporary staging directory is not writable.', 'pixalchemy' ) );
		}

		$source       = (string) $validated['source'];
		$mime         = (string) $validated['mime'];
		$mode         = $this->normalize_mode( (string) ( $args['mode'] ?? 'compress' ) );
		$args['mode'] = $mode;
		$staged_path  = $staging_dir . $this->storage->build_staged_filename( $attachment_id, $mime );

		$result = $this->process_file( $source, $staged_path, $mime, $args );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $this->build_stage_payload( $attachment_id, $validated, $mode, $staged_path, $result, $args );
	}

	/**
	 * Commit a staged preview as a new Media Library attachment and link it to the original.
	 *
	 * @param int                  $original_id Original attachment ID.
	 * @param array<string, mixed> $entry       Staged session entry.
	 * @return int|WP_Error New optimized attachment ID on success.
	 */
	public function commit_staged_item( int $original_id, array $entry ) {
		if ( ! $this->is_active_attachment( $original_id ) ) {
			return new WP_Error( 'invalid_attachment', __( 'Original media attachment is no longer available.', 'pixalchemy' ) );
		}

		$staged_name = isset( $entry['staged_file'] ) ? (string) $entry['staged_file'] : '';
		$staged_path = $this->storage->get_valid_staged_path( $staged_name );
		if ( null === $staged_path ) {
			return new WP_Error( 'invalid_stage', __( 'Staged preview file is missing or expired.', 'pixalchemy' ) );
		}

		$new_id = $this->create_optimized_attachment( $original_id, $staged_path, $entry );
		if ( is_wp_error( $new_id ) ) {
			if ( file_exists( $staged_path ) ) {
				wp_delete_file( $staged_path );
			}
			return $new_id;
		}

		$this->copy_attachment_alt_text( $original_id, $new_id );
		$this->relations->link( $original_id, $new_id, $this->build_commit_stats( $entry ) );

		return $new_id;
	}

	/**
	 * Core WP_Image_Editor wrapper supporting compress, resize, resize_crop, and 1.1.0 crop_rect.
	 *
	 * @param string               $source      Source file path.
	 * @param string               $dest        Destination file path.
	 * @param string               $target_mime Target MIME type.
	 * @param array<string, mixed> $args        Processing arguments.
	 * @return array<string, mixed>|WP_Error
	 */
	public function process_file( string $source, string $dest, string $target_mime, array $args ) {
		$editor = wp_get_image_editor( $source );
		if ( is_wp_error( $editor ) ) {
			return $editor;
		}

		$parsed  = wp_parse_args( $args, array( 'mode' => 'compress', 'quality' => 80 ) );
		$mode    = (string) $parsed['mode'];
		$quality = max( 10, min( 100, (int) $parsed['quality'] ) );

		add_filter( 'image_strip_meta', '__return_true', 99 );
		try {
			$transformed = $this->apply_transform( $editor, $mode, $parsed );
			if ( is_wp_error( $transformed ) ) {
				return $transformed;
			}

			$editor->set_quality( $quality );
			return $editor->save( $dest, $target_mime );
		} finally {
			remove_filter( 'image_strip_meta', '__return_true', 99 );
		}
	}

	/**
	 * Guard against decompression bombs and managed-host 8000px / 40MP memory limits.
	 *
	 * @param string $path File path.
	 * @return array<string, int>|WP_Error
	 */
	public function check_dimensions_guard( string $path ) {
		$info = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $path ) : false;
		if ( ! is_array( $info ) || empty( $info[0] ) || empty( $info[1] ) ) {
			return new WP_Error( 'invalid_image', __( 'Unable to read image dimensions.', 'pixalchemy' ) );
		}

		$width  = (int) $info[0];
		$height = (int) $info[1];

		if ( $width > self::MAX_DIM || $height > self::MAX_DIM || ( $width * $height ) > self::MAX_PIXELS ) {
			return new WP_Error(
				'exceeds_limit',
				sprintf(
					/* translators: 1: image width, 2: image height */
					__( 'Skipped (%1$dx%2$d exceeds 8000px / 40MP host limit).', 'pixalchemy' ),
					$width,
					$height
				)
			);
		}

		return array(
			'width'  => $width,
			'height' => $height,
		);
	}

	/**
	 * Validate attachment type, MIME, disk path, and dimension guardrails.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, mixed>|WP_Error
	 */
	private function validate_attachment_source( int $attachment_id ) {
		if ( ! $this->is_active_attachment( $attachment_id ) ) {
			return new WP_Error( 'invalid_attachment', __( 'Invalid media attachment.', 'pixalchemy' ) );
		}

		$mime = (string) get_post_mime_type( $attachment_id );
		if ( ! in_array( $mime, self::ALLOWED_MIMES, true ) ) {
			return new WP_Error( 'unsupported_mime', __( 'Only JPEG and PNG images are supported.', 'pixalchemy' ) );
		}

		$source = get_attached_file( $attachment_id );
		if ( ! is_string( $source ) || '' === $source || ! file_exists( $source ) || ! $this->storage->is_within_uploads( $source ) ) {
			return new WP_Error( 'missing_file', __( 'Source file not found or outside uploads directory.', 'pixalchemy' ) );
		}

		$guard = $this->check_dimensions_guard( $source );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		return array(
			'source' => $source,
			'mime'   => $mime,
			'guard'  => $guard,
		);
	}

	/**
	 * Check whether an attachment ID is active and not trashed.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	private function is_active_attachment( int $attachment_id ): bool {
		$post = get_post( $attachment_id );
		return $post instanceof \WP_Post
			&& 'attachment' === $post->post_type
			&& 'trash' !== $post->post_status;
	}

	/**
	 * Validate eligibility for runtime upload optimization.
	 *
	 * @param mixed $upload Upload array.
	 * @return bool
	 */
	private function is_eligible_runtime_upload( $upload ): bool {
		if ( ! is_array( $upload ) || ! empty( $upload['error'] ) || empty( $upload['file'] ) ) {
			return false;
		}

		$opts = $this->settings->get_all();
		$mime = isset( $upload['type'] ) ? (string) $upload['type'] : '';
		if ( empty( $opts['runtime_enabled'] ) || ! in_array( $mime, self::ALLOWED_MIMES, true ) ) {
			return false;
		}

		return $this->is_writable_upload_file( (string) $upload['file'] );
	}

	/**
	 * Verify runtime upload file has a supported extension, is writable, and sits inside uploads.
	 *
	 * @param string $file Upload file path.
	 * @return bool
	 */
	private function is_writable_upload_file( string $file ): bool {
		$ext = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
		return in_array( $ext, self::ALLOWED_EXTS, true )
			&& is_readable( $file )
			&& wp_is_writable( $file )
			&& $this->storage->is_within_uploads( $file );
	}

	/**
	 * Apply image resize or coordinate crop transform without upscaling.
	 *
	 * @param WP_Image_Editor      $editor Active image editor.
	 * @param string               $mode   Transformation mode.
	 * @param array<string, mixed> $args   Transform arguments.
	 * @return true|WP_Error
	 */
	private function apply_transform( WP_Image_Editor $editor, string $mode, array $args ) {
		if ( 'compress' === $mode ) {
			return true;
		}

		if ( 'crop_rect' === $mode ) {
			return $this->apply_crop_rect( $editor, $args );
		}

		return $this->apply_resize_transform( $editor, $mode, $args );
	}

	/**
	 * Apply proportional or cropped downscale without upscaling.
	 *
	 * @param WP_Image_Editor      $editor Active image editor.
	 * @param string               $mode   Resize mode.
	 * @param array<string, mixed> $args   Resize bounds.
	 * @return true|WP_Error
	 */
	private function apply_resize_transform( WP_Image_Editor $editor, string $mode, array $args ) {
		$parsed = wp_parse_args( $args, array( 'max_w' => 0, 'max_h' => 0 ) );
		$size   = $editor->get_size();
		$max_w  = absint( $parsed['max_w'] );
		$max_h  = absint( $parsed['max_h'] );
		$over_w = $max_w > 0 && (int) $size['width'] > $max_w;
		$over_h = $max_h > 0 && (int) $size['height'] > $max_h;

		if ( ! $over_w && ! $over_h ) {
			return true;
		}

		$crop   = ( 'resize_crop' === $mode && $max_w > 0 && $max_h > 0 );
		$targ_w = $max_w > 0 ? $max_w : null;
		$targ_h = $max_h > 0 ? $max_h : null;

		return $editor->resize( $targ_w, $targ_h, $crop );
	}

	/**
	 * Apply bounded coordinate crop (extension seam for 1.1.0 Detailed Optimisation).
	 *
	 * @param WP_Image_Editor      $editor Active image editor.
	 * @param array<string, mixed> $args   Crop coordinates and output size.
	 * @return true|WP_Error
	 */
	private function apply_crop_rect( WP_Image_Editor $editor, array $args ) {
		$size   = $editor->get_size();
		$img_w  = (int) $size['width'];
		$img_h  = (int) $size['height'];
		$parsed = wp_parse_args(
			$args,
			array(
				'src_x' => 0,
				'src_y' => 0,
				'src_w' => $img_w,
				'src_h' => $img_h,
				'dst_w' => $img_w,
				'dst_h' => $img_h,
			)
		);

		$src_x = min( absint( $parsed['src_x'] ), max( 0, $img_w - 1 ) );
		$src_y = min( absint( $parsed['src_y'] ), max( 0, $img_h - 1 ) );
		$src_w = min( max( 1, absint( $parsed['src_w'] ) ), $img_w - $src_x );
		$src_h = min( max( 1, absint( $parsed['src_h'] ) ), $img_h - $src_y );
		$dst_w = min( max( 1, absint( $parsed['dst_w'] ) ), $src_w );
		$dst_h = min( max( 1, absint( $parsed['dst_h'] ) ), $src_h );

		return $editor->crop( $src_x, $src_y, $src_w, $src_h, $dst_w, $dst_h );
	}

	/**
	 * Register a staged file as a new Media Library attachment using native media_handle_sideload().
	 *
	 * @param int                  $original_id Original attachment ID.
	 * @param string               $staged_path Validated path in system temp staging.
	 * @param array<string, mixed> $entry       Staged session entry.
	 * @return int|WP_Error
	 */
	private function create_optimized_attachment( int $original_id, string $staged_path, array $entry ) {
		clearstatcache( true, $staged_path );
		if ( (int) filesize( $staged_path ) <= 0 || false === wp_getimagesize( $staged_path ) ) {
			return new WP_Error( 'empty_stage', __( 'Staged preview file is empty or unreadable.', 'pixalchemy' ) );
		}

		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$file_array = array(
			'name'     => $this->build_optimized_filename( $entry ),
			'tmp_name' => $staged_path,
		);
		$post_data  = $this->build_optimized_post_data( $original_id, $file_array['name'] );

		add_filter( 'big_image_size_threshold', '__return_false', 999 );
		try {
			return media_handle_sideload( $file_array, 0, null, $post_data );
		} finally {
			remove_filter( 'big_image_size_threshold', '__return_false', 999 );
		}
	}

	/**
	 * Build a sanitized filename for the newly created optimized attachment.
	 *
	 * @param array<string, mixed> $entry Staged entry data.
	 * @return string
	 */
	private function build_optimized_filename( array $entry ): string {
		$parsed    = wp_parse_args( $entry, array( 'mime' => 'image/jpeg', 'filename' => 'image' ) );
		$ext       = ( 'image/png' === $parsed['mime'] ) ? 'png' : 'jpg';
		$base_name = pathinfo( (string) $parsed['filename'], PATHINFO_FILENAME );

		return sanitize_file_name( $base_name . '-optimized.' . $ext );
	}

	/**
	 * Build attachment post metadata preserving original title, caption, and description.
	 *
	 * @param int    $original_id   Original attachment ID.
	 * @param string $fallback_name Fallback title if original post is missing.
	 * @return array<string, string>
	 */
	private function build_optimized_post_data( int $original_id, string $fallback_name ): array {
		$orig_post = get_post( $original_id );
		if ( ! $orig_post ) {
			return array(
				'post_title'   => pathinfo( $fallback_name, PATHINFO_FILENAME ),
				'post_excerpt' => '',
				'post_content' => '',
			);
		}

		return array(
			'post_title'   => sprintf(
				/* translators: %s: original media title */
				__( '%s (Optimized)', 'pixalchemy' ),
				$orig_post->post_title
			),
			'post_excerpt' => (string) $orig_post->post_excerpt,
			'post_content' => (string) $orig_post->post_content,
		);
	}

	/**
	 * Normalize commit statistics stored on the original attachment relation meta.
	 *
	 * @param array<string, mixed> $entry Staged entry data.
	 * @return array<string, int|string>
	 */
	private function build_commit_stats( array $entry ): array {
		$parsed = wp_parse_args(
			$entry,
			array(
				'mode'       => 'compress',
				'orig_bytes' => 0,
				'new_bytes'  => 0,
				'orig_w'     => 0,
				'orig_h'     => 0,
				'new_w'      => 0,
				'new_h'      => 0,
			)
		);

		return array(
			'mode'         => sanitize_key( (string) $parsed['mode'] ),
			'orig_bytes'   => absint( $parsed['orig_bytes'] ),
			'new_bytes'    => absint( $parsed['new_bytes'] ),
			'orig_w'       => absint( $parsed['orig_w'] ),
			'orig_h'       => absint( $parsed['orig_h'] ),
			'new_w'        => absint( $parsed['new_w'] ),
			'new_h'        => absint( $parsed['new_h'] ),
			'optimized_at' => time(),
		);
	}

	/**
	 * Copy alt text from the original attachment to the optimized attachment.
	 *
	 * @param int $original_id  Original attachment ID.
	 * @param int $optimized_id Optimized attachment ID.
	 * @return void
	 */
	private function copy_attachment_alt_text( int $original_id, int $optimized_id ): void {
		$alt = get_post_meta( $original_id, '_wp_attachment_image_alt', true );
		if ( is_string( $alt ) && '' !== $alt ) {
			update_post_meta( $optimized_id, '_wp_attachment_image_alt', sanitize_text_field( $alt ) );
		}
	}

	/**
	 * Build normalized metadata array for a staged preview item.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $validated     Validated source details.
	 * @param string               $mode          Optimization mode.
	 * @param string               $staged_path   Expected staged file path.
	 * @param array<string, mixed> $result        WP_Image_Editor save result.
	 * @return array<string, mixed>
	 */
	private function build_stage_payload(
		int $attachment_id,
		array $validated,
		string $mode,
		string $staged_path,
		array $result,
		array $args = array()
	): array {
		$source      = (string) $validated['source'];
		$guard       = $validated['guard'];
		$actual_path = ( ! empty( $result['path'] ) && file_exists( (string) $result['path'] ) ) ? (string) $result['path'] : $staged_path;

		clearstatcache( true, $source );
		clearstatcache( true, $actual_path );
		$orig_size  = (int) filesize( $source );
		$orig_mtime = (int) filemtime( $source );
		$new_size   = (int) filesize( $actual_path );
		$diff_bytes = $orig_size - $new_size;
		$diff_pct   = $orig_size > 0 ? round( ( $diff_bytes / $orig_size ) * 100, 1 ) : 0.0;
		$orig_url   = wp_get_attachment_url( $attachment_id );

		return array(
			'id'          => $attachment_id,
			'filename'    => basename( $source ),
			'thumb'       => (string) wp_get_attachment_image_url( $attachment_id, 'thumbnail' ),
			'orig_url'    => $orig_url ? add_query_arg( 'v', $orig_mtime, $orig_url ) : '',
			'staged_file' => basename( $actual_path ),
			'mime'        => (string) $validated['mime'],
			'mode'        => $mode,
			'orig_w'      => (int) $guard['width'],
			'orig_h'      => (int) $guard['height'],
			'orig_bytes'  => $orig_size,
			'new_w'       => (int) $result['width'],
			'new_h'       => (int) $result['height'],
			'new_bytes'   => $new_size,
			'diff_bytes'  => $diff_bytes,
			'diff_pct'    => $diff_pct,
			'note'        => $this->build_resize_note( $mode, (int) $guard['width'], (int) $guard['height'], $args, $diff_pct ),
		);
	}

	/**
	 * Build an informational note when resize/crop was skipped to avoid upscaling.
	 *
	 * @param string               $mode     Optimization mode.
	 * @param int                  $orig_w   Original image width.
	 * @param int                  $orig_h   Original image height.
	 * @param array<string, mixed> $args     Requested transform arguments.
	 * @param float                $diff_pct Percentage size reduction.
	 * @return string
	 */
	private function build_resize_note( string $mode, int $orig_w, int $orig_h, array $args, float $diff_pct ): string {
		if ( 'compress' === $mode || 'crop_rect' === $mode ) {
			return '';
		}

		$max_w  = absint( $args['max_w'] ?? 0 );
		$max_h  = absint( $args['max_h'] ?? 0 );
		$over_w = $max_w > 0 && $orig_w > $max_w;
		$over_h = $max_h > 0 && $orig_h > $max_h;

		if ( $over_w || $over_h ) {
			return '';
		}

		$target = sprintf( '%dx%d', $max_w, $max_h );
		if ( $diff_pct > 0 ) {
			return sprintf(
				/* translators: 1: original width, 2: original height, 3: target dimensions, 4: percentage saved */
				__( 'Resize skipped (%1$dx%2$d is smaller than %3$s) — compressed only (saved %4$s%%).', 'pixalchemy' ),
				$orig_w,
				$orig_h,
				$target,
				(string) $diff_pct
			);
		}

		return sprintf(
			/* translators: 1: original width, 2: original height, 3: target dimensions */
			__( 'Resize skipped (%1$dx%2$d is smaller than %3$s) — compressed only.', 'pixalchemy' ),
			$orig_w,
			$orig_h,
			$target
		);
	}

	/**
	 * Normalize optimization mode string against allowlist.
	 *
	 * @param string $mode Raw mode string.
	 * @return string
	 */
	private function normalize_mode( string $mode ): string {
		$allowed = apply_filters( 'pixalchemy_allowed_modes', self::ALLOWED_MODES );
		if ( ! is_array( $allowed ) ) {
			$allowed = self::ALLOWED_MODES;
		}

		return in_array( $mode, $allowed, true ) ? $mode : 'compress';
	}
}
