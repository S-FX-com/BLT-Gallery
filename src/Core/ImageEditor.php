<?php

declare( strict_types=1 );

namespace BltGallery\Core;

use BltGallery\Aws\CloudFrontCDN;
use BltGallery\Aws\S3Storage;
use BltGallery\Models\Gallery;
use BltGallery\Models\Image;
use BltGallery\Storage\R2Storage;
use WP_Error;

/**
 * Rotates and crops gallery images without ever touching the upload.
 *
 * How an edit is stored:
 *
 *   - The uploaded original and its thumbnails are left exactly as they are,
 *     and recorded in meta['original'] the first time the image is edited.
 *   - The edit (meta['edit'] = rotation + crop) is rendered from that
 *     original into a NEW file next to it, "{name}-edited-{random}.{ext}",
 *     with its own thumbnail set. The image row then points at that file,
 *     so every display path (grids, slider, lightbox, offloading, Cloudflare
 *     Images) shows the edit with no changes of its own.
 *   - Re-editing renders from the original again, so repeated edits never
 *     stack compression loss; the edited copy it replaces is deleted only
 *     after the new state is saved. Restoring points the row back at the
 *     original and deletes the edited copy.
 *   - New file names mean new URLs, so browser, CDN and Cloudflare caches
 *     can never serve the previous pixels for the edited image.
 *
 * Orientation: the original is first turned upright from its EXIF tag (the
 * same step as uploads, ImageProcessor::apply_exif_orientation), then the
 * rotation, then the crop. The admin preview draws the original the same
 * way (browsers honour EXIF), so the saved file matches what was shown and
 * nothing is rotated twice. Crop coordinates are fractions (0–1) of the
 * rotated image, so they do not depend on the preview's pixel size.
 *
 * Every method returns the new state without persisting it; the caller
 * saves it and then deletes the files in 'obsolete'.
 */
class ImageEditor {

	/** Types that can be edited — still images WordPress's editors can write. */
	const EDITABLE_TYPES = [ 'image/jpeg', 'image/png', 'image/webp' ];

	/** File extension written for each editable type. */
	const EXTENSIONS = [ 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' ];

	/** Clockwise rotations accepted. */
	const ROTATIONS = [ 0, 90, 180, 270 ];

	/** Smallest crop side, in pixels of the rotated original. */
	const MIN_CROP_PX = 10;

	/** Save quality for lossy formats; WordPress's default is 82. */
	const QUALITY = 90;

	/** @var callable(Image, string): Image */
	private $offload;

	/**
	 * @param callable|null $offload Sends an image to a remote driver, as
	 *                               StorageOffloader::offload_to() does.
	 *                               Injectable for tests.
	 */
	public function __construct( ?callable $offload = null ) {
		$this->offload = $offload ?? [ StorageOffloader::class, 'offload_to' ];
	}

	// ------------------------------------------------------------------
	// Input validation
	// ------------------------------------------------------------------

	/**
	 * Validate and normalise requested operations.
	 *
	 * @param mixed $rotate Clockwise degrees: 0, 90, 180, 270 (or -90 etc.).
	 * @param mixed $crop   Null, or ['x','y','w','h'] as fractions 0–1 of
	 *                      the rotated image.
	 * @return array{rotate: int, crop: ?array}|WP_Error
	 */
	public static function validate_operations( mixed $rotate, mixed $crop ): array|WP_Error {
		$rotate = null === $rotate || '' === $rotate ? 0 : $rotate;

		if ( ! is_numeric( $rotate ) || (float) $rotate !== (float) (int) $rotate ) {
			return new WP_Error( 'invalid_rotation', __( 'Invalid rotation.', 'bltgallery' ), [ 'status' => 400 ] );
		}

		$rotate = ( ( (int) $rotate % 360 ) + 360 ) % 360;
		if ( ! in_array( $rotate, self::ROTATIONS, true ) ) {
			return new WP_Error( 'invalid_rotation', __( 'Images can only be rotated in 90° steps.', 'bltgallery' ), [ 'status' => 400 ] );
		}

		if ( null === $crop || '' === $crop || [] === $crop ) {
			return [ 'rotate' => $rotate, 'crop' => null ];
		}

		$invalid = new WP_Error( 'invalid_crop', __( 'Invalid crop area.', 'bltgallery' ), [ 'status' => 400 ] );

		if ( ! is_array( $crop ) ) {
			return $invalid;
		}

		$rect = [];
		foreach ( [ 'x', 'y', 'w', 'h' ] as $key ) {
			if ( ! isset( $crop[ $key ] ) || ! is_numeric( $crop[ $key ] ) ) {
				return $invalid;
			}
			$value = (float) $crop[ $key ];
			if ( ! is_finite( $value ) ) {
				return $invalid;
			}
			$rect[ $key ] = $value;
		}

		// Rounding slack for fractions coming from a browser.
		$eps = 0.0001;
		if (
			$rect['x'] < 0 || $rect['y'] < 0 ||
			$rect['w'] <= 0 || $rect['h'] <= 0 ||
			$rect['x'] + $rect['w'] > 1 + $eps ||
			$rect['y'] + $rect['h'] > 1 + $eps
		) {
			return $invalid;
		}

		$rect = [
			'x' => round( $rect['x'], 6 ),
			'y' => round( $rect['y'], 6 ),
			'w' => round( min( $rect['w'], 1 - $rect['x'] ), 6 ),
			'h' => round( min( $rect['h'], 1 - $rect['y'] ), 6 ),
		];

		// The whole frame is no crop at all.
		if ( $rect['x'] <= $eps && $rect['y'] <= $eps && $rect['w'] >= 1 - $eps && $rect['h'] >= 1 - $eps ) {
			return [ 'rotate' => $rotate, 'crop' => null ];
		}

		return [ 'rotate' => $rotate, 'crop' => $rect ];
	}

	/**
	 * Pixel rectangle for a fractional crop on a W×H image. The admin script
	 * uses the same rounding to show the result's dimensions.
	 *
	 * @return array{0:int,1:int,2:int,3:int} [x, y, width, height]
	 */
	public static function crop_pixels( array $crop, int $width, int $height ): array {
		$x0 = (int) max( 0, min( $width, round( $crop['x'] * $width ) ) );
		$y0 = (int) max( 0, min( $height, round( $crop['y'] * $height ) ) );
		$x1 = (int) max( 0, min( $width, round( ( $crop['x'] + $crop['w'] ) * $width ) ) );
		$y1 = (int) max( 0, min( $height, round( ( $crop['y'] + $crop['h'] ) * $height ) ) );

		return [ $x0, $y0, $x1 - $x0, $y1 - $y0 ];
	}

	// ------------------------------------------------------------------
	// Operations
	// ------------------------------------------------------------------

	/**
	 * Render the given rotation + crop from the image's original.
	 *
	 * @return array{image: Image, obsolete: ?Image} The new state (not yet
	 *         saved) and the files it replaces (delete after saving).
	 * @throws \RuntimeException With a message safe to show the user.
	 */
	public function apply( Image $image, Gallery $gallery, int $rotate, ?array $crop ): array {
		$original = $image->get_original() ?? $this->snapshot( $image );

		if ( ! in_array( self::detected_mime( $original ), self::EDITABLE_TYPES, true ) ) {
			self::fail( __( 'Only JPEG, PNG and WebP images can be rotated or cropped.', 'bltgallery' ) );
		}

		$dest_dir = $this->dest_dir( $original, $gallery );
		if ( ! wp_mkdir_p( $dest_dir ) ) {
			self::fail( __( 'Could not write the edited image.', 'bltgallery' ), 'mkdir failed: ' . $dest_dir );
		}

		[ $source, $temp ] = $this->source_file( $original );
		$new_files         = [];

		try {
			// The file's own type decides how it is written, never the
			// recorded one (see detected_mime()).
			$mime = (string) wp_get_image_mime( $source );
			if ( ! in_array( $mime, self::EDITABLE_TYPES, true ) ) {
				self::fail( __( 'Only JPEG, PNG and WebP images can be rotated or cropped.', 'bltgallery' ), 'source type: ' . $mime );
			}

			if ( function_exists( 'wp_raise_memory_limit' ) ) {
				wp_raise_memory_limit( 'image' );
			}

			$editor = wp_get_image_editor( $source );
			if ( is_wp_error( $editor ) ) {
				self::fail( __( 'This image could not be opened for editing.', 'bltgallery' ), $editor->get_error_message() );
			}

			// 1. Upright from EXIF — the same step uploads get, never twice.
			( new ImageProcessor() )->apply_exif_orientation( $editor );

			// 2. Rotate. WP_Image_Editor::rotate() turns counter-clockwise.
			if ( $rotate ) {
				$result = $editor->rotate( 360 - $rotate );
				if ( is_wp_error( $result ) ) {
					self::fail( __( 'The image could not be rotated.', 'bltgallery' ), $result->get_error_message() );
				}
			}

			// 3. Crop, in pixels of the rotated image.
			if ( $crop ) {
				$size                  = $editor->get_size();
				[ $cx, $cy, $cw, $ch ] = self::crop_pixels( $crop, (int) $size['width'], (int) $size['height'] );
				$min_w                 = min( self::MIN_CROP_PX, (int) $size['width'] );
				$min_h                 = min( self::MIN_CROP_PX, (int) $size['height'] );

				if ( $cw < $min_w || $ch < $min_h ) {
					self::fail( __( 'The crop area is too small.', 'bltgallery' ) );
				}

				$result = $editor->crop( $cx, $cy, $cw, $ch );
				if ( is_wp_error( $result ) ) {
					self::fail( __( 'The image could not be cropped.', 'bltgallery' ), $result->get_error_message() );
				}
			}

			$editor->set_quality( self::QUALITY );

			$dest  = $this->edited_path( $dest_dir, $original, $mime );
			$saved = $editor->save( $dest, $mime );
			if ( is_wp_error( $saved ) || empty( $saved['path'] ) ) {
				self::fail(
					__( 'Could not write the edited image.', 'bltgallery' ),
					is_wp_error( $saved ) ? $saved->get_error_message() : 'save returned no path'
				);
			}

			$saved_path  = (string) $saved['path'];
			$new_files[] = $saved_path;

			// Verify what landed on disk before anything points at it.
			$check = file_exists( $saved_path ) ? wp_getimagesize( $saved_path ) : false;
			if ( ! $check || (int) $check[0] !== (int) $saved['width'] || (int) $check[1] !== (int) $saved['height'] ) {
				self::fail( __( 'Could not write the edited image.', 'bltgallery' ), 'verification failed for ' . $saved_path );
			}

			$thumbs = ( new ImageProcessor() )->build_thumbnails( $saved_path );
			foreach ( $thumbs as $thumb ) {
				$new_files[] = (string) $thumb['path'];
			}

			$edited                 = clone $image;
			$edited->filename       = basename( $saved_path );
			$edited->width          = (int) $saved['width'];
			$edited->height         = (int) $saved['height'];
			$edited->filesize       = (int) filesize( $saved_path );
			$edited->mime_type      = $mime;
			$edited->storage_driver = 'local';
			$edited->local_path     = $saved_path;
			$edited->s3_key         = null;
			$edited->s3_bucket      = null;
			$edited->cloudfront_url = null;
			$edited->meta           = array_merge(
				$image->meta,
				[
					'thumbs'   => $thumbs,
					'original' => $image->is_edited() ? $image->meta['original'] : $this->record( $original ),
					'edit'     => [
						'rotate'    => $rotate,
						'crop'      => $crop,
						'edited_at' => gmdate( 'c' ),
					],
				]
			);

			// Keep the edit on the same backend as the image it replaces.
			if ( in_array( $image->storage_driver, [ 's3', 'r2' ], true ) ) {
				$driver = $image->storage_driver;
				$edited = ( $this->offload )( $edited, $driver );

				if ( $edited->storage_driver !== $driver ) {
					self::fail( __( 'The edited image could not be uploaded to remote storage. Nothing was changed.', 'bltgallery' ) );
				}
			}
		} catch ( \Throwable $e ) {
			foreach ( $new_files as $file ) {
				if ( file_exists( $file ) ) {
					wp_delete_file( $file );
				}
			}
			throw $e;
		} finally {
			if ( $temp && file_exists( $temp ) ) {
				wp_delete_file( $temp );
			}
		}

		return [
			'image'    => $edited,
			'obsolete' => $image->is_edited() ? self::edited_files( $image ) : null,
		];
	}

	/**
	 * Point an edited image back at its original.
	 *
	 * @return array{image: Image, obsolete: ?Image}
	 */
	public function restore( Image $image ): array {
		$original = $image->get_original();

		if ( ! $original ) {
			return [ 'image' => $image, 'obsolete' => null ];
		}

		$this->refresh_remote_urls( $original );

		$restored                 = clone $image;
		$restored->filename       = $original->filename;
		$restored->width          = $original->width;
		$restored->height         = $original->height;
		$restored->filesize       = $original->filesize;
		$restored->mime_type      = $original->mime_type;
		$restored->storage_driver = $original->storage_driver;
		$restored->local_path     = $original->local_path;
		$restored->s3_key         = $original->s3_key;
		$restored->s3_bucket      = $original->s3_bucket;
		$restored->cloudfront_url = $original->cloudfront_url;
		$restored->meta           = array_diff_key( $image->meta, [ 'original' => true, 'edit' => true ] );
		$restored->meta['thumbs'] = $original->meta['thumbs'];

		return [
			'image'    => $restored,
			'obsolete' => self::edited_files( $image ),
		];
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	/**
	 * Log the detail (which may hold server paths) and throw a message that
	 * is safe to show.
	 *
	 * @throws \RuntimeException Always.
	 */
	private static function fail( string $public, string $detail = '' ): never {
		if ( '' !== $detail ) {
			error_log( 'BLT Gallery image edit: ' . $detail ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		throw new \RuntimeException( $public );
	}

	/** An unedited image, as the original to edit from. */
	private function snapshot( Image $image ): Image {
		$original       = clone $image;
		$original->meta = [ 'thumbs' => (array) ( $image->meta['thumbs'] ?? [] ) ];
		return $original;
	}

	/** The meta['original'] record for an original. */
	private function record( Image $original ): array {
		return [
			'filename'       => $original->filename,
			'width'          => $original->width,
			'height'         => $original->height,
			'filesize'       => $original->filesize,
			'mime_type'      => $original->mime_type,
			'storage_driver' => $original->storage_driver,
			'local_path'     => $original->local_path,
			's3_key'         => $original->s3_key,
			's3_bucket'      => $original->s3_bucket,
			'cloudfront_url' => $original->cloudfront_url,
			'thumbs'         => (array) ( $original->meta['thumbs'] ?? [] ),
		];
	}

	/**
	 * Just an edited image's own files (the edited copy and its thumbnails),
	 * for deletion — never the preserved original.
	 */
	public static function edited_files( Image $image ): Image {
		$files       = clone $image;
		$files->meta = [ 'thumbs' => (array) ( $image->meta['thumbs'] ?? [] ) ];
		return $files;
	}

	/**
	 * An image's real type. Before 4.0.4 the admin uploader stored files
	 * under PHP's temporary upload name, so for those the recorded type is
	 * image/jpeg whatever the file really is. When a local file's name has
	 * no image extension, ask the file itself; otherwise trust the record.
	 */
	public static function detected_mime( Image $image ): string {
		$path = (string) $image->local_path;
		if ( '' !== $path
			&& ! preg_match( '/\.(jpe?g|png|webp|gif|avif|heic|heif)$/i', (string) $image->filename )
			&& self::inside_root( $path )
			&& is_readable( $path )
		) {
			$mime = wp_get_image_mime( $path );
			if ( $mime ) {
				return $mime;
			}
		}
		return (string) $image->mime_type;
	}

	/** Absolute path of the plugin's upload root, with a trailing slash. */
	private static function gallery_root(): string {
		return trailingslashit( wp_normalize_path( wp_upload_dir()['basedir'] ) ) . 'bltgallery/';
	}

	/**
	 * Whether a path sits inside the plugin's upload root. Stored paths are
	 * the only paths used, but this keeps a damaged row from pointing the
	 * editor anywhere else.
	 */
	private static function inside_root( string $path ): bool {
		$path = wp_normalize_path( $path );
		return str_starts_with( $path, self::gallery_root() ) && ! str_contains( $path, '../' );
	}

	/**
	 * The folder the edited copy goes in: the original's own folder, so it
	 * stays with the gallery locally and in the bucket.
	 *
	 * Paths are built exactly the way ImageProcessor builds them (from the
	 * raw uploads basedir, not a normalised copy): Image::get_url() and the
	 * thumbnail URLs map a path to a URL by stripping that same basedir, so
	 * a differently-slashed path would yield a broken URL on Windows hosts.
	 */
	private function dest_dir( Image $original, Gallery $gallery ): string {
		if ( $original->local_path && self::inside_root( $original->local_path ) ) {
			return trailingslashit( dirname( $original->local_path ) );
		}

		$root = trailingslashit( wp_upload_dir()['basedir'] ) . 'bltgallery/';

		if ( $original->s3_key ) {
			// Offloaded keys mirror the local layout: galleries/{folder}/{file}.
			$folder = sanitize_file_name( basename( dirname( $original->s3_key ) ) );
			if ( '' !== $folder && '.' !== $folder ) {
				return $root . $folder . '/';
			}
		}

		return $root . $gallery->storage_folder() . '/';
	}

	/** A fresh, unused file name for an edited copy. */
	private function edited_path( string $dir, Image $original, string $mime ): string {
		$name = pathinfo( $original->filename, PATHINFO_FILENAME );
		// From the type, not the stored name: uploads can carry a temporary
		// name with no (or a ".tmp") extension.
		$ext = self::EXTENSIONS[ $mime ] ?? 'jpg';

		// Strip a previous "-edited-xxxxxxxx" so names don't grow.
		$name = (string) preg_replace( '/-edited-[a-f0-9]{8}$/', '', $name );
		$name = sanitize_file_name( '' !== $name ? $name : 'image' );

		do {
			$path = $dir . $name . '-edited-' . bin2hex( random_bytes( 4 ) ) . '.' . $ext;
		} while ( file_exists( $path ) );

		return $path;
	}

	/**
	 * A readable copy of the original: the local file when present, or a
	 * temporary download of its public URL when it only lives in a bucket.
	 *
	 * @return array{0: string, 1: ?string} [path, temp file to remove]
	 */
	private function source_file( Image $original ): array {
		if ( $original->local_path && file_exists( $original->local_path ) ) {
			if ( ! self::inside_root( $original->local_path ) ) {
				self::fail( __( 'The original image is not available on this server.', 'bltgallery' ), 'original outside upload root: ' . $original->local_path );
			}
			return [ $original->local_path, null ];
		}

		$url = $original->get_url();
		if ( '' === $url ) {
			self::fail( __( 'The original image is not available on this server.', 'bltgallery' ) );
		}

		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$temp = download_url( $url, 60 );
		if ( is_wp_error( $temp ) ) {
			self::fail( __( 'The original image could not be downloaded from storage.', 'bltgallery' ), $temp->get_error_message() );
		}

		// Only ever edit what is really an image of the expected type.
		$mime = wp_get_image_mime( $temp );
		if ( ! $mime || ! in_array( $mime, self::EDITABLE_TYPES, true ) ) {
			wp_delete_file( $temp );
			self::fail( __( 'The original image could not be read.', 'bltgallery' ), 'downloaded original is ' . (string) $mime );
		}

		return [ $temp, $temp ];
	}

	/**
	 * Rebuild an offloaded original's public URLs from its object keys, the
	 * way offloading does, so a bucket/CDN address changed since the edit
	 * (e.g. by the R2 URL migrator) is picked up on restore.
	 */
	private function refresh_remote_urls( Image $original ): void {
		try {
			if ( 'r2' === $original->storage_driver && R2Storage::is_configured() ) {
				$r2  = new R2Storage();
				$url = $original->s3_key ? $r2->get_public_url( $original->s3_key ) : '';
				if ( '' !== $url ) {
					$original->cloudfront_url = $url;
				}
				foreach ( (array) $original->meta['thumbs'] as $size => $thumb ) {
					$thumb_url = ! empty( $thumb['s3_key'] ) ? $r2->get_public_url( (string) $thumb['s3_key'] ) : '';
					if ( '' !== $thumb_url ) {
						$original->meta['thumbs'][ $size ]['url'] = $thumb_url;
					}
				}
			} elseif ( 's3' === $original->storage_driver && S3Storage::is_configured() ) {
				$cdn = new CloudFrontCDN();
				if ( $cdn->is_configured() ) {
					$cdn->apply_to_image( $original );
				} else {
					$s3 = new S3Storage();
					if ( $original->s3_key ) {
						$original->cloudfront_url = $s3->get_public_url( $original->s3_key );
					}
					foreach ( (array) $original->meta['thumbs'] as $size => $thumb ) {
						if ( ! empty( $thumb['s3_key'] ) ) {
							$original->meta['thumbs'][ $size ]['url'] = $s3->get_public_url( (string) $thumb['s3_key'] );
						}
					}
				}
			}
		} catch ( \Throwable $e ) {
			// Keep the stored URLs — still the best information available.
			error_log( 'BLT Gallery image restore: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
