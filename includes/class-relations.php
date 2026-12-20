<?php
/**
 * Tracks original-to-optimized attachment links and automatically dequeues originals on deletion.
 *
 * @package PixAlchemy
 */

declare(strict_types=1);

namespace PixAlchemy;

use WP_Error;
use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Relations
 */
class Relations {

	public const META_OPTIMIZED_ID = '_pixalchemy_optimized_id';
	public const META_SOURCE_ID    = '_pixalchemy_source_id';
	public const META_STATS        = '_pixalchemy_stats';

	/**
	 * Register attachment lifecycle hooks for automatic dequeue safety.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'delete_attachment', array( $this, 'handle_attachment_deleted' ), 10, 1 );
		add_action( 'wp_trash_post', array( $this, 'handle_attachment_trashed' ), 10, 1 );
		add_action( 'untrash_post', array( $this, 'handle_attachment_untrashed' ), 10, 1 );
	}

	/**
	 * Link an original attachment to its newly created optimized copy.
	 *
	 * @param int                  $original_id  Original attachment ID.
	 * @param int                  $optimized_id Newly created optimized attachment ID.
	 * @param array<string, mixed> $stats        Optimization summary metadata.
	 * @return void
	 */
	public function link( int $original_id, int $optimized_id, array $stats ): void {
		$previous_id = absint( get_post_meta( $original_id, self::META_OPTIMIZED_ID, true ) );
		if ( $previous_id > 0 && $previous_id !== $optimized_id ) {
			delete_post_meta( $previous_id, self::META_SOURCE_ID );
		}

		update_post_meta( $original_id, self::META_OPTIMIZED_ID, $optimized_id );
		update_post_meta( $original_id, self::META_STATS, $stats );
		update_post_meta( $optimized_id, self::META_SOURCE_ID, $original_id );
	}

	/**
	 * Remove an original from the cleanup queue.
	 *
	 * @param int $original_id Original attachment ID.
	 * @return void
	 */
	public function dequeue_original( int $original_id ): void {
		delete_post_meta( $original_id, self::META_OPTIMIZED_ID );
		delete_post_meta( $original_id, self::META_STATS );
	}

	/**
	 * Handle permanent attachment deletion anywhere in WordPress.
	 *
	 * If an optimized copy is deleted, immediately dequeue its original.
	 * If an original is deleted, clear the back-reference on its optimized copy.
	 *
	 * @param int|string $attachment_id Deleted attachment ID.
	 * @return void
	 */
	public function handle_attachment_deleted( $attachment_id ): void {
		$attachment_id = absint( $attachment_id );
		if ( 0 === $attachment_id ) {
			return;
		}

		$source_id = absint( get_post_meta( $attachment_id, self::META_SOURCE_ID, true ) );
		if ( $source_id > 0 ) {
			$linked_optimized = absint( get_post_meta( $source_id, self::META_OPTIMIZED_ID, true ) );
			if ( $linked_optimized === $attachment_id ) {
				$this->dequeue_original( $source_id );
			}
			delete_post_meta( $attachment_id, self::META_SOURCE_ID );
		}

		$optimized_id = absint( get_post_meta( $attachment_id, self::META_OPTIMIZED_ID, true ) );
		if ( $optimized_id > 0 ) {
			delete_post_meta( $optimized_id, self::META_SOURCE_ID );
			$this->dequeue_original( $attachment_id );
		}
	}

	/**
	 * Handle attachment trashing (when MEDIA_TRASH is enabled) so originals are dequeued immediately.
	 *
	 * @param int|string $post_id Trashed post ID.
	 * @return void
	 */
	public function handle_attachment_trashed( $post_id ): void {
		$post_id = absint( $post_id );
		if ( 'attachment' !== get_post_type( $post_id ) ) {
			return;
		}

		$source_id = absint( get_post_meta( $post_id, self::META_SOURCE_ID, true ) );
		if ( $source_id > 0 ) {
			$linked_optimized = absint( get_post_meta( $source_id, self::META_OPTIMIZED_ID, true ) );
			if ( $linked_optimized === $post_id ) {
				delete_post_meta( $source_id, self::META_OPTIMIZED_ID );
			}
		}
	}

	/**
	 * Re-link an original if its trashed optimized copy is restored from Trash.
	 *
	 * @param int|string $post_id Untrashed post ID.
	 * @return void
	 */
	public function handle_attachment_untrashed( $post_id ): void {
		$post_id = absint( $post_id );
		if ( 'attachment' !== get_post_type( $post_id ) ) {
			return;
		}

		$source_id = absint( get_post_meta( $post_id, self::META_SOURCE_ID, true ) );
		if ( $source_id > 0 && $this->is_active_attachment( $source_id ) ) {
			$current_opt = absint( get_post_meta( $source_id, self::META_OPTIMIZED_ID, true ) );
			if ( 0 === $current_opt ) {
				update_post_meta( $source_id, self::META_OPTIMIZED_ID, $post_id );
			}
		}
	}

	/**
	 * Verify an original can be safely deleted (its optimized copy is active and exists on disk).
	 * Automatically dequeues stale entries if the optimized copy is missing.
	 *
	 * @param int $original_id Original attachment ID.
	 * @return true|WP_Error
	 */
	public function verify_safe_to_delete( int $original_id ) {
		if ( ! $this->is_active_attachment( $original_id ) ) {
			return new WP_Error( 'invalid_original', __( 'Original attachment no longer exists.', 'pixalchemy' ) );
		}

		$optimized_id = absint( get_post_meta( $original_id, self::META_OPTIMIZED_ID, true ) );
		if ( 0 === $optimized_id || ! $this->is_active_attachment( $optimized_id ) ) {
			$this->dequeue_original( $original_id );
			return new WP_Error( 'missing_optimized', __( 'Optimized copy is missing; original was dequeued and preserved.', 'pixalchemy' ) );
		}

		$opt_file = get_attached_file( $optimized_id );
		if ( ! $opt_file || ! file_exists( $opt_file ) ) {
			$this->dequeue_original( $original_id );
			return new WP_Error( 'missing_optimized_file', __( 'Optimized file is missing on disk; original was dequeued and preserved.', 'pixalchemy' ) );
		}

		return true;
	}

	/**
	 * Query paginated original attachments eligible for cleanup.
	 *
	 * @param int $page     Current page number (1-indexed).
	 * @param int $per_page Items per page.
	 * @return array<string, mixed>
	 */
	public function get_cleanup_queue( int $page = 1, int $per_page = 30 ): array {
		$query = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => max( 1, min( 50, $per_page ) ),
				'paged'          => max( 1, $page ),
				'orderby'        => 'date',
				'order'          => 'DESC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin-only paginated cleanup screen querying indexed meta_key existence.
				'meta_query'     => array(
					array(
						'key'     => self::META_OPTIMIZED_ID,
						'compare' => 'EXISTS',
					),
				),
			)
		);

		$items = array();
		foreach ( $query->posts as $post ) {
			$row = $this->format_cleanup_row( (int) $post->ID, (int) $post->post_parent );
			if ( null !== $row ) {
				$items[] = $row;
			}
		}

		return array(
			'items'       => $items,
			'total_pages' => (int) $query->max_num_pages,
			'total_items' => (int) $query->found_posts,
			'page'        => max( 1, $page ),
		);
	}

	/**
	 * Format a single row for the Originals Cleanup tab, auto-dequeuing orphaned records.
	 *
	 * @param int $original_id Original attachment ID.
	 * @param int $post_parent Attached parent post ID (0 if unattached).
	 * @return array<string, mixed>|null
	 */
	private function format_cleanup_row( int $original_id, int $post_parent ): ?array {
		$safe = $this->verify_safe_to_delete( $original_id );
		if ( is_wp_error( $safe ) ) {
			return null;
		}

		$optimized_id = absint( get_post_meta( $original_id, self::META_OPTIMIZED_ID, true ) );
		$orig_file    = get_attached_file( $original_id );
		$opt_file     = get_attached_file( $optimized_id );

		if ( ! $orig_file || ! file_exists( $orig_file ) || ! $opt_file ) {
			return null;
		}

		$orig_bytes = (int) filesize( $orig_file );
		$opt_bytes  = (int) filesize( $opt_file );
		$stats      = get_post_meta( $original_id, self::META_STATS, true );
		$stats      = is_array( $stats ) ? $stats : array();

		return array(
			'original_id'    => $original_id,
			'optimized_id'   => $optimized_id,
			'orig_filename'  => basename( $orig_file ),
			'opt_filename'   => basename( $opt_file ),
			'thumb'          => (string) wp_get_attachment_image_url( $original_id, 'thumbnail' ),
			'orig_bytes'     => $orig_bytes,
			'orig_str'       => (string) size_format( $orig_bytes, 1 ),
			'opt_bytes'      => $opt_bytes,
			'opt_str'        => (string) size_format( $opt_bytes, 1 ),
			'mode'           => sanitize_key( (string) ( $stats['mode'] ?? '' ) ),
			'optimized_at'   => (int) ( $stats['optimized_at'] ?? 0 ),
			'attached_to_id' => $post_parent,
			'attached_title' => $post_parent > 0 ? get_the_title( $post_parent ) : '',
		);
	}

	/**
	 * Check whether an attachment ID is active (not deleted or trashed).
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
}
