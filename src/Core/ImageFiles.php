<?php

declare( strict_types=1 );

namespace BltGallery\Core;

use BltGallery\Aws\S3Storage;
use BltGallery\Storage\R2Storage;
use BltGallery\Models\Image;

/**
 * Removes the files behind an image — the original plus every generated
 * thumbnail — from wherever they ended up.
 *
 * Both locations are checked rather than only the one named by
 * `storage_driver`: an image offloaded to S3 or R2 still has its local copies
 * unless "delete local after upload" was on, and skipping them would leave
 * the originals behind on disk.
 *
 * Deletion is best effort. A missing file or an unreachable bucket must not
 * stop a gallery from being removed, so failures are counted rather than
 * thrown — the alternative is a gallery the user cannot delete at all.
 */
class ImageFiles {

	/**
	 * Remote clients are reused across a batch: building one re-reads the
	 * settings and re-signs a client, which adds up over a few thousand
	 * images.
	 *
	 * @var array<string, object|null>
	 */
	private static array $clients = [];

	/**
	 * Delete everything belonging to one image, right now.
	 *
	 * Fine for a single image — four requests at worst. Removing a whole
	 * gallery goes the other way: local files inline, remote keys handed to
	 * StoragePurgeQueue.
	 *
	 * @return int How many files were removed.
	 */
	public static function purge( Image $image ): int {
		return self::purge_remote( $image ) + self::purge_local( $image );
	}

	/**
	 * The remote object keys belonging to an image — the original plus every
	 * thumbnail — or an empty array when it was never offloaded.
	 *
	 * @return string[]
	 */
	public static function remote_keys( Image $image ): array {
		if ( ! in_array( $image->storage_driver, [ 's3', 'r2' ], true ) ) {
			return [];
		}

		$keys = [];

		// An edited image's preserved original goes with it. Callers group
		// keys by the image's driver, so only keys on that same backend.
		foreach ( self::files_of( $image ) as $part ) {
			if ( $part->storage_driver !== $image->storage_driver ) {
				continue;
			}

			if ( $part->s3_key ) {
				$keys[] = (string) $part->s3_key;
			}

			foreach ( (array) ( $part->meta['thumbs'] ?? [] ) as $thumb ) {
				if ( ! empty( $thumb['s3_key'] ) ) {
					$keys[] = (string) $thumb['s3_key'];
				}
			}
		}

		return $keys;
	}

	/**
	 * The image itself plus, when it has been edited, its preserved
	 * original (see ImageEditor) — every set of files it owns.
	 *
	 * @return Image[]
	 */
	private static function files_of( Image $image ): array {
		$original = $image->get_original();

		return $original ? [ $image, $original ] : [ $image ];
	}

	/**
	 * Drop any cached storage clients. Worth calling between long batches so
	 * a settings change mid-run is picked up.
	 */
	public static function reset(): void {
		self::$clients = [];
	}

	// ------------------------------------------------------------------

	private static function purge_remote( Image $image ): int {
		$removed = 0;

		foreach ( self::files_of( $image ) as $part ) {
			$client = self::client( $part->storage_driver );

			if ( ! $client ) {
				continue;
			}

			if ( $part->s3_key ) {
				$client->delete( $part->s3_key );
				$removed++;
			}

			foreach ( (array) ( $part->meta['thumbs'] ?? [] ) as $thumb ) {
				if ( ! empty( $thumb['s3_key'] ) ) {
					$client->delete( (string) $thumb['s3_key'] );
					$removed++;
				}
			}
		}

		return $removed;
	}

	public static function purge_local( Image $image ): int {
		$removed = 0;

		$paths = [];

		foreach ( self::files_of( $image ) as $part ) {
			if ( $part->local_path ) {
				$paths[] = (string) $part->local_path;
			}

			foreach ( (array) ( $part->meta['thumbs'] ?? [] ) as $thumb ) {
				if ( ! empty( $thumb['path'] ) ) {
					$paths[] = (string) $thumb['path'];
				}
			}
		}

		$paths = array_unique( $paths );

		foreach ( $paths as $path ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( file_exists( $path ) && @unlink( $path ) ) {
				$removed++;
			}
		}

		return $removed;
	}

	/**
	 * The storage client for a driver, or null when the image is local-only
	 * or that backend is no longer configured.
	 */
	private static function client( string $driver ): ?object {
		if ( array_key_exists( $driver, self::$clients ) ) {
			return self::$clients[ $driver ];
		}

		self::$clients[ $driver ] = match ( $driver ) {
			's3'    => S3Storage::is_configured() ? new S3Storage() : null,
			'r2'    => R2Storage::is_configured() ? new R2Storage() : null,
			default => null,
		};

		return self::$clients[ $driver ];
	}
}
