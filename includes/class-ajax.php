<?php
/**
 * Authenticated AJAX endpoints for media browsing, staging, commit, and originals cleanup.
 *
 * @package PixAlchemy
 */

declare(strict_types=1);

namespace PixAlchemy;

use WP_Post;
use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Ajax
 */
class Ajax {

	/**
	 * Processor service.
	 *
	 * @var Processor
	 */
	private Processor $processor;

	/**
	 * Storage service.
	 *
	 * @var Storage
	 */
	private Storage $storage;

	/**
	 * Relations service.
	 *
	 * @var Relations
	 */
	private Relations $relations;

	/**
	 * Constructor.
	 *
	 * @param Processor $processor Processor instance.
	 * @param Storage   $storage   Storage instance.
	 * @param Relations $relations Relations instance.
	 */
	public function __construct( Processor $processor, Storage $storage, Relations $relations ) {
		$this->processor = $processor;
		$this->storage   = $storage;
		$this->relations = $relations;
	}

	/**
	 * Register WordPress AJAX handlers.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'wp_ajax_pixalchemy_fetch_media', array( $this, 'fetch_media' ) );
		add_action( 'wp_ajax_pixalchemy_stage_item', array( $this, 'stage_item' ) );
		add_action( 'wp_ajax_pixalchemy_view_staged', array( $this, 'view_staged' ) );
		add_action( 'wp_ajax_pixalchemy_commit_batch', array( $this, 'commit_batch' ) );
		add_action( 'wp_ajax_pixalchemy_discard_staging', array( $this, 'discard_staging' ) );
		add_action( 'wp_ajax_pixalchemy_fetch_cleanup', array( $this, 'fetch_cleanup' ) );
		add_action( 'wp_ajax_pixalchemy_delete_originals', array( $this, 'delete_originals' ) );
	}

	/**
	 * AJAX: Fetch paginated JPEG/PNG media attachments.
	 *
	 * @return void
	 */
	public function fetch_media(): void {
		$this->verify_request();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$page   = isset( $_POST['paged'] ) ? max( 1, absint( wp_unslash( $_POST['paged'] ) ) ) : 1;
		$search = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$query = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => array( 'image/jpeg', 'image/png' ),
				'posts_per_page' => 30,
				'paged'          => $page,
				's'              => $search,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);

		$items = array();
		foreach ( $query->posts as $post ) {
			if ( $post instanceof WP_Post ) {
				$formatted = $this->format_media_item( $post );
				if ( null !== $formatted ) {
					$items[] = $formatted;
				}
			}
		}

		wp_send_json_success(
			array(
				'items'       => $items,
				'total_pages' => (int) $query->max_num_pages,
				'page'        => $page,
			)
		);
	}

	/**
	 * AJAX: Stage a single attachment for Before/After review.
	 *
	 * @return void
	 */
	public function stage_item(): void {
		$this->verify_request();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$attachment_id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$reset_session = isset( $_POST['reset'] ) && 1 === absint( wp_unslash( $_POST['reset'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( $reset_session ) {
			$this->clear_user_staging();
		}

		$stage_key = $this->staging_transient_key();
		$session   = $this->get_user_staging_session( $stage_key );

		if ( count( $session ) >= PIXALCHEMY_MAX_BATCH ) {
			wp_send_json_error( array( 'message' => __( 'Maximum batch size of 20 reached.', 'pixalchemy' ) ) );
		}

		$result = $this->processor->stage_attachment( $attachment_id, $this->read_stage_args() );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'id'      => $attachment_id,
					'message' => $result->get_error_message(),
				)
			);
		}

		$session[ $attachment_id ] = $result;
		set_transient( $stage_key, $session, 2 * HOUR_IN_SECONDS );
		$this->track_stage_user( get_current_user_id() );

		wp_send_json_success( $this->format_stage_response( $attachment_id, $result ) );
	}

	/**
	 * AJAX: Stream a staged preview image strictly to the authenticated admin who staged it.
	 *
	 * @return void
	 */
	public function view_staged(): void {
		$this->verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified in verify_request().
		$attachment_id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		$session       = $this->get_user_staging_session( $this->staging_transient_key() );

		if ( empty( $session[ $attachment_id ]['staged_file'] ) ) {
			status_header( 404 );
			exit;
		}

		$entry = $session[ $attachment_id ];
		$path  = $this->storage->get_valid_staged_path( (string) $entry['staged_file'] );
		if ( null === $path ) {
			status_header( 404 );
			exit;
		}

		$mime = ( 'image/png' === ( $entry['mime'] ?? '' ) ) ? 'image/png' : 'image/jpeg';
		$this->stream_private_image( $path, $mime );
	}

	/**
	 * AJAX: Commit checked staged items as new Media Library attachments and discard unchecked ones.
	 *
	 * @return void
	 */
	public function commit_batch(): void {
		$this->verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$approved = isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ? array_values( array_filter( array_map( 'absint', wp_unslash( $_POST['ids'] ) ) ) ) : array();

		$stage_key = $this->staging_transient_key();
		$session   = $this->get_user_staging_session( $stage_key );

		if ( empty( $session ) ) {
			wp_send_json_error( array( 'message' => __( 'No staged items found or session expired.', 'pixalchemy' ) ) );
		}

		$summary = $this->process_commit_session( $session, $approved );

		delete_transient( $stage_key );
		$this->untrack_stage_user( get_current_user_id() );

		wp_send_json_success( $summary );
	}

	/**
	 * AJAX: Discard all staged previews for the current user.
	 *
	 * @return void
	 */
	public function discard_staging(): void {
		$this->verify_request();
		$this->clear_user_staging();
		wp_send_json_success();
	}

	/**
	 * AJAX: Fetch paginated originals eligible for cleanup.
	 *
	 * @return void
	 */
	public function fetch_cleanup(): void {
		$this->verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$page = isset( $_POST['paged'] ) ? max( 1, absint( wp_unslash( $_POST['paged'] ) ) ) : 1;

		wp_send_json_success( $this->relations->get_cleanup_queue( $page, 30 ) );
	}

	/**
	 * AJAX: Permanently delete user-selected originals after verifying safety and permissions.
	 *
	 * @return void
	 */
	public function delete_originals(): void {
		$this->verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$ids = isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ? array_values( array_unique( array_filter( array_map( 'absint', wp_unslash( $_POST['ids'] ) ) ) ) ) : array();

		if ( empty( $ids ) ) {
			wp_send_json_error( array( 'message' => __( 'No original images selected.', 'pixalchemy' ) ) );
		}

		$deleted = 0;
		$skipped = array();

		foreach ( $ids as $original_id ) {
			$error = $this->delete_single_original( $original_id );
			if ( null === $error ) {
				++$deleted;
			} else {
				$skipped[] = $error;
			}
		}

		wp_send_json_success(
			array(
				'deleted' => $deleted,
				'skipped' => $skipped,
			)
		);
	}

	/**
	 * Read and sanitize staging transform options from the current POST request.
	 *
	 * @return array<string, int|string>
	 */
	private function read_stage_args(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request() prior to calling this helper.
		return array(
			'mode'    => isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'compress',
			'quality' => isset( $_POST['quality'] ) ? absint( wp_unslash( $_POST['quality'] ) ) : 80,
			'max_w'   => isset( $_POST['max_w'] ) ? absint( wp_unslash( $_POST['max_w'] ) ) : 0,
			'max_h'   => isset( $_POST['max_h'] ) ? absint( wp_unslash( $_POST['max_h'] ) ) : 0,
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Commit approved session items and delete unapproved staged previews.
	 *
	 * @param array<int|string, array<string, mixed>> $session  Staged session entries.
	 * @param array<int, int>                         $approved Approved attachment IDs.
	 * @return array<string, mixed>
	 */
	private function process_commit_session( array $session, array $approved ): array {
		$saved   = 0;
		$created = array();
		$errors  = array();

		foreach ( $session as $id => $entry ) {
			$original_id = absint( $id );
			if ( ! in_array( $original_id, $approved, true ) ) {
				$this->storage->delete_staged_file( (string) ( $entry['staged_file'] ?? '' ) );
				continue;
			}

			$res = $this->processor->commit_staged_item( $original_id, $entry );
			if ( is_wp_error( $res ) ) {
				$label    = ! empty( $entry['filename'] ) ? (string) $entry['filename'] : '#' . $original_id;
				$errors[] = $label . ': ' . $res->get_error_message();
				continue;
			}

			++$saved;
			$created[] = $res;
		}

		return array(
			'saved'   => $saved,
			'created' => $created,
			'errors'  => $errors,
		);
	}

	/**
	 * Verify permissions and safety before permanently deleting a single original attachment.
	 *
	 * @param int $original_id Original attachment ID.
	 * @return string|null Error message when skipped, or null on successful deletion.
	 */
	private function delete_single_original( int $original_id ): ?string {
		if ( ! current_user_can( 'delete_post', $original_id ) ) {
			return sprintf(
				/* translators: %d: attachment ID */
				__( 'Attachment #%d: insufficient permissions.', 'pixalchemy' ),
				$original_id
			);
		}

		$safe = $this->relations->verify_safe_to_delete( $original_id );
		if ( is_wp_error( $safe ) ) {
			return sprintf( '#%d: %s', $original_id, $safe->get_error_message() );
		}

		$result = wp_delete_attachment( $original_id, true );
		if ( false === $result || null === $result ) {
			return sprintf(
				/* translators: %d: attachment ID */
				__( 'Attachment #%d: could not be deleted.', 'pixalchemy' ),
				$original_id
			);
		}

		return null;
	}

	/**
	 * Stream a validated binary image file with strict no-cache and nosniff headers.
	 *
	 * @param string $path Absolute path inside staging directory.
	 * @param string $mime Validated MIME type.
	 * @return void
	 */
	private function stream_private_image( string $path, string $mime ): void {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: private, no-store, max-age=0' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streaming authenticated binary image preview from out-of-webroot temp dir.
		readfile( $path );
		exit;
	}

	/**
	 * Format a single media attachment row for the library table.
	 *
	 * @param WP_Post $post Attachment post.
	 * @return array<string, mixed>|null
	 */
	private function format_media_item( WP_Post $post ): ?array {
		$file = get_attached_file( $post->ID );
		if ( ! $file || ! file_exists( $file ) ) {
			return null;
		}

		$meta  = wp_get_attachment_metadata( $post->ID );
		$bytes = (int) filesize( $file );

		return array(
			'id'                => $post->ID,
			'filename'          => basename( $file ),
			'thumb'             => (string) wp_get_attachment_image_url( $post->ID, 'thumbnail' ),
			'dims'              => $this->format_dimensions( $meta ),
			'bytes'             => $bytes,
			'size_str'          => (string) size_format( $bytes, 1 ),
			'mime'              => strtoupper( str_replace( 'image/', '', (string) $post->post_mime_type ) ),
			'has_optimized'     => absint( get_post_meta( $post->ID, Relations::META_OPTIMIZED_ID, true ) ) > 0,
			'is_optimized_copy' => absint( get_post_meta( $post->ID, Relations::META_SOURCE_ID, true ) ) > 0,
		);
	}

	/**
	 * Format width and height from attachment metadata array.
	 *
	 * @param mixed $meta Attachment metadata.
	 * @return string
	 */
	private function format_dimensions( $meta ): string {
		if ( ! is_array( $meta ) || empty( $meta['width'] ) || empty( $meta['height'] ) ) {
			return '—';
		}

		return sprintf( '%d x %d', (int) $meta['width'], (int) $meta['height'] );
	}

	/**
	 * Format stage response with authenticated preview proxy URL.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $result        Staged item data.
	 * @return array<string, mixed>
	 */
	private function format_stage_response( int $attachment_id, array $result ): array {
		$response               = $result;
		$response['orig_str']   = (string) size_format( (int) $result['orig_bytes'], 1 );
		$response['new_str']    = (string) size_format( (int) $result['new_bytes'], 1 );
		$response['diff_str']   = (string) size_format( abs( (int) $result['diff_bytes'] ), 1 );
		$response['staged_url'] = add_query_arg(
			array(
				'action' => 'pixalchemy_view_staged',
				'id'     => $attachment_id,
				'nonce'  => wp_create_nonce( 'pixalchemy_ajax_nonce' ),
				'v'      => time(),
			),
			admin_url( 'admin-ajax.php' )
		);
		unset( $response['staged_file'] );

		return $response;
	}

	/**
	 * Fetch normalized staging session array for a transient key.
	 *
	 * @param string $stage_key Transient key.
	 * @return array<int|string, array<string, mixed>>
	 */
	private function get_user_staging_session( string $stage_key ): array {
		$session = get_transient( $stage_key );
		return is_array( $session ) ? $session : array();
	}

	/**
	 * Delete staged files and transient for the active admin user.
	 *
	 * @return void
	 */
	private function clear_user_staging(): void {
		$stage_key = $this->staging_transient_key();
		$session   = $this->get_user_staging_session( $stage_key );

		foreach ( $session as $entry ) {
			if ( ! empty( $entry['staged_file'] ) ) {
				$this->storage->delete_staged_file( (string) $entry['staged_file'] );
			}
		}

		delete_transient( $stage_key );
		$this->untrack_stage_user( get_current_user_id() );
	}

	/**
	 * Record user ID with an active staging transient for clean uninstallation.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return void
	 */
	private function track_stage_user( int $user_id ): void {
		$users = get_option( 'pixalchemy_stage_users', array() );
		$users = is_array( $users ) ? array_map( 'absint', $users ) : array();
		if ( ! in_array( $user_id, $users, true ) ) {
			$users[] = $user_id;
			update_option( 'pixalchemy_stage_users', $users, false );
		}
	}

	/**
	 * Remove user ID from active staging tracker.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return void
	 */
	private function untrack_stage_user( int $user_id ): void {
		$users = get_option( 'pixalchemy_stage_users', array() );
		if ( ! is_array( $users ) ) {
			return;
		}
		$filtered = array_values( array_diff( array_map( 'absint', $users ), array( $user_id ) ) );
		update_option( 'pixalchemy_stage_users', $filtered, false );
	}

	/**
	 * Per-user staging transient key.
	 *
	 * @return string
	 */
	private function staging_transient_key(): string {
		return 'pixalchemy_stage_' . get_current_user_id();
	}

	/**
	 * Verify AJAX nonce and administrator capability.
	 *
	 * @return void
	 */
	private function verify_request(): void {
		check_ajax_referer( 'pixalchemy_ajax_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'pixalchemy' ) ), 403 );
		}
	}
}
