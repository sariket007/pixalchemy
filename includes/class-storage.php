<?php
/**
 * Out-of-webroot staging storage and strict filesystem boundary checks.
 *
 * @package PixAlchemy
 */

declare(strict_types=1);

namespace PixAlchemy;

use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Storage
 */
class Storage {

	/**
	 * Strict allowlist pattern for staged filenames.
	 *
	 * @var string
	 */
	private const STAGED_FILE_PATTERN = '/^pxa-\d+-[a-f0-9]{32}\.(jpg|png)$/';

	/**
	 * Ensure and return the private staging directory inside system temp (outside webroot).
	 *
	 * @return string Empty string if directory cannot be created or written.
	 */
	public function get_staging_dir(): string {
		$base = trailingslashit( get_temp_dir() );
		$site = substr( hash_hmac( 'sha256', ABSPATH, wp_salt( 'nonce' ) ), 0, 12 );
		$dir  = $base . 'pixalchemy-' . $site . '/';

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return '';
		}

		if ( ! wp_is_writable( $dir ) ) {
			return '';
		}

		return $dir;
	}

	/**
	 * Build a unique, unguessable staged filename for an attachment.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $mime          Validated MIME type.
	 * @return string
	 */
	public function build_staged_filename( int $attachment_id, string $mime ): string {
		$ext = ( 'image/png' === $mime ) ? 'png' : 'jpg';
		return sprintf( 'pxa-%d-%s.%s', absint( $attachment_id ), $this->generate_token(), $ext );
	}

	/**
	 * Resolve a staged filename strictly within the private staging directory.
	 *
	 * @param string $filename Staged filename.
	 * @return string|null
	 */
	public function get_valid_staged_path( string $filename ): ?string {
		$safe_name = basename( $filename );
		if ( 1 !== preg_match( self::STAGED_FILE_PATTERN, $safe_name ) ) {
			return null;
		}

		$staging_dir = $this->get_staging_dir();
		if ( '' === $staging_dir ) {
			return null;
		}

		$candidate = $staging_dir . $safe_name;
		if ( ! is_file( $candidate ) || ! is_readable( $candidate ) ) {
			return null;
		}

		if ( ! $this->is_within_dir( $candidate, $staging_dir ) ) {
			return null;
		}

		$resolved = realpath( $candidate );
		return false !== $resolved ? $resolved : null;
	}

	/**
	 * Delete a single staged file safely.
	 *
	 * @param string $filename Staged filename.
	 * @return void
	 */
	public function delete_staged_file( string $filename ): void {
		$target = $this->get_valid_staged_path( $filename );
		if ( null !== $target ) {
			wp_delete_file( $target );
		}
	}

	/**
	 * Remove abandoned staged files older than $max_age seconds.
	 *
	 * @param int $max_age Age threshold in seconds (0 removes all staged files).
	 * @return void
	 */
	public function purge_stale_staging( int $max_age = 7200 ): void {
		$dir = $this->get_staging_dir();
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}

		$files = glob( $dir . 'pxa-*' );
		if ( ! is_array( $files ) ) {
			return;
		}

		$cutoff = time() - max( 0, $max_age );
		foreach ( $files as $file ) {
			if ( ! is_file( $file ) || ! $this->is_within_dir( $file, $dir ) ) {
				continue;
			}

			if ( 0 === $max_age || (int) filemtime( $file ) < $cutoff ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Verify a file path resolves inside the WordPress uploads directory.
	 *
	 * @param string $path Target path.
	 * @return bool
	 */
	public function is_within_uploads( string $path ): bool {
		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) ) {
			return false;
		}

		return $this->is_within_dir( $path, (string) $upload['basedir'] );
	}

	/**
	 * Verify $path resolves strictly inside $dir using realpath and trailing separator.
	 *
	 * @param string $path Target path.
	 * @param string $dir  Allowed parent directory.
	 * @return bool
	 */
	public function is_within_dir( string $path, string $dir ): bool {
		$real_dir  = realpath( $dir );
		$real_path = realpath( $path );

		if ( false === $real_dir || false === $real_path ) {
			return false;
		}

		$real_dir = rtrim( $real_dir, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
		return 0 === strpos( $real_path, $real_dir );
	}

	/**
	 * Generate a cryptographically secure 32-character hex token.
	 *
	 * @return string
	 */
	public function generate_token(): string {
		try {
			return bin2hex( random_bytes( 16 ) );
		} catch ( Throwable $exception ) {
			return substr( hash( 'sha256', wp_generate_password( 32, true, true ) . microtime( true ) ), 0, 32 );
		}
	}
}
