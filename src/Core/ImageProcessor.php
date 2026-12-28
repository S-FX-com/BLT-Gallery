<?php

declare( strict_types=1 );

namespace BltGallery\Core;

use BltGallery\Models\Gallery;
use BltGallery\Models\Image;

/**
 * Handles image upload processing: dimension extraction, thumbnail generation,
 * WebP/AVIF conversion, and EXIF stripping.
 *
 * All resize work flows through the WordPress WP_Image_Editor API so the
 * host's preferred image library (GD or Imagick) is respected automatically,
 * `image_resize_dimensions` / `wp_image_editor_supports` filters fire, and
 * the resulting files behave exactly like core-generated intermediate sizes.
 */
class ImageProcessor {

	/**
	 * Logical → physical dimensions for every thumbnail we generate.
	 * Each size name also has a matching `bltgallery-{name}` entry registered
	 * with `add_image_size()` in Plugin::register_image_sizes().
	 *
	 * Values: [width, height, crop].
	 */
	const THUMBNAIL_SIZES = [
		'thumb'  => [ 320, 320, true ],
		'medium' => [ 800, 600, false ],
		'large'  => [ 1600, 1200, false ],
	];

	/**
	 * File extensions accepted for each image type. The first one is used
	 * when the uploaded name carries none of them.
	 */
	const TYPE_EXTENSIONS = [
		'image/jpeg' => [ 'jpg', 'jpeg', 'jpe' ],
		'image/png'  => [ 'png' ],
		'image/gif'  => [ 'gif' ],
		'image/webp' => [ 'webp' ],
		'image/avif' => [ 'avif' ],
	];

	/**
	 * Longest stored file name stem, in bytes. Leaves room under the usual
	 * 255-byte file name limit for a "-123" collision suffix and the longest
	 * derived name ("{stem}-edited-xxxxxxxx-medium.webp").
	 */
	const MAX_STEM_BYTES = 150;

	/**
	 * Process an uploaded file and populate an Image model.
	 *
	 * @param string      $tmp_path      Absolute path to the uploaded temp file.
	 * @param Gallery     $gallery       Destination gallery (provides id + folder name).
	 * @param string|null $original_name The name the file had on the uploader's
	 *                                   computer ($_FILES[..]['name']). When given,
	 *                                   the file is stored under that name, made
	 *                                   safe and unique, with an extension that
	 *                                   matches its real type. When null, the
	 *                                   name of $tmp_path is used as before
	 *                                   (media library and importer copies,
	 *                                   whose source files have real names,
	 *                                   and the front-end uploader).
	 * @return Image  Populated model (not yet persisted).
	 * @throws \RuntimeException On processing failure.
	 */
	public function process_upload( string $tmp_path, Gallery $gallery, ?string $original_name = null ): Image {
		// Determine destination directory inside WP uploads.
		$upload_dir = wp_upload_dir();
		$dest_dir   = trailingslashit( $upload_dir['basedir'] ) . 'bltgallery/' . $gallery->storage_folder() . '/';

		if ( ! wp_mkdir_p( $dest_dir ) ) {
			throw new \RuntimeException( 'Could not create upload directory.' );
		}

		// The real type, read from the file's content — never from its name
		// or the type the browser claimed.
		$mime = self::detect_mime( $tmp_path );

		if ( null !== $original_name ) {
			if ( ! isset( self::TYPE_EXTENSIONS[ $mime ] ) ) {
				throw new \RuntimeException( 'The file is not a recognised image.' );
			}

			// Reserve a unique name built from the uploader's own file name,
			// then fill it.
			$dest_path = $this->reserve_upload_path( $dest_dir, $original_name, $mime, $gallery );

			if ( ! copy( $tmp_path, $dest_path ) ) {
				wp_delete_file( $dest_path );
				throw new \RuntimeException( 'Could not move uploaded file.' );
			}
		} else {
			// Sanitise filename and copy to destination.
			$source_name = sanitize_file_name( basename( $tmp_path ) );
			$dest_path   = $dest_dir . $source_name;
			$dest_path   = $this->unique_path( $dest_path );

			if ( ! copy( $tmp_path, $dest_path ) ) {
				throw new \RuntimeException( 'Could not move uploaded file.' );
			}

			// Importer and media library copies may be types the uploader
			// doesn't take; fall back to the type their name implies.
			if ( '' === $mime ) {
				$mime = (string) wp_check_filetype( $dest_path )['type'];
			}
		}

		// Read dimensions via WP image editor.
		$editor = wp_get_image_editor( $dest_path );
		if ( is_wp_error( $editor ) ) {
			if ( null !== $original_name ) {
				// Free the name, so retrying the same file gets it back.
				wp_delete_file( $dest_path );
			}
			throw new \RuntimeException( 'Image editor error: ' . $editor->get_error_message() );
		}

		// Record the dimensions the image is displayed at, not its raw pixel
		// grid, so a portrait photo stored sideways + EXIF tag reads as portrait.
		$this->apply_exif_orientation( $editor );

		$size     = $editor->get_size();
		$width    = (int) ( $size['width'] ?? 0 );
		$height   = (int) ( $size['height'] ?? 0 );
		unset( $editor ); // No longer needed; thumbnails open their own instances.

		$filesize = (int) filesize( $dest_path );

		// Generate thumbnails and WebP variants.
		$thumbs = $this->generate_thumbnails( $dest_dir, basename( $dest_path ) );

		// Build the Image model.
		$image                 = new Image();
		$image->gallery_id     = $gallery->id;
		$image->filename       = basename( $dest_path );
		$image->width          = $width;
		$image->height         = $height;
		$image->filesize       = $filesize;
		$image->mime_type      = $mime;
		$image->storage_driver = 'local';
		$image->local_path     = $dest_path;
		$image->meta           = [ 'thumbs' => $thumbs ];

		return $image;
	}

	/**
	 * Generate thumbnail images and, when supported, WebP versions.
	 *
	 * @param \WP_Image_Editor $editor
	 * @param string           $dest_dir  Absolute path ending with /
	 * @param string           $base_name  Original file name (with extension)
	 * @return array  Keyed by size name; each value has 'path', 'url', 'width', 'height'.
	 */
	private function generate_thumbnails( string $dest_dir, string $base_name ): array {
		$upload_dir       = wp_upload_dir();
		$src_path         = $dest_dir . $base_name;
		$name_without_ext = pathinfo( $base_name, PATHINFO_FILENAME );

		// Detect WebP support via wp_image_editor_supports() – public WP API.
		$webp_supported = wp_image_editor_supports( [ 'mime_type' => 'image/webp' ] );

		$thumbs = [];

		foreach ( self::THUMBNAIL_SIZES as $size_name => [ $w, $h, $crop ] ) {
			// Fresh editor instance per size so resize calls don't stack.
			$thumb_editor = wp_get_image_editor( $src_path );
			if ( is_wp_error( $thumb_editor ) ) {
				continue;
			}

			// Thumbnails are saved without EXIF, so the orientation has to be
			// baked into their pixels or they come out sideways.
			$this->apply_exif_orientation( $thumb_editor );

			// Skip generation entirely when the source is already smaller
			// than the target — matches WordPress core behaviour.
			$dims = image_resize_dimensions(
				$thumb_editor->get_size()['width']  ?? 0,
				$thumb_editor->get_size()['height'] ?? 0,
				$w,
				$h,
				$crop
			);
			if ( false === $dims ) {
				continue;
			}

			$result = $thumb_editor->resize( $w, $h, $crop );
			if ( is_wp_error( $result ) ) {
				continue;
			}

			$actual_size = $thumb_editor->get_size();

			if ( $webp_supported ) {
				$thumb_name = "{$name_without_ext}-{$size_name}.webp";
				$save_mime  = 'image/webp';
			} else {
				$ext        = pathinfo( $base_name, PATHINFO_EXTENSION );
				$thumb_name = "{$name_without_ext}-{$size_name}.{$ext}";
				$save_mime  = null;
			}

			$saved = $thumb_editor->save( $dest_dir . $thumb_name, $save_mime );
			if ( is_wp_error( $saved ) ) {
				continue;
			}

			$saved_path = $saved['path'] ?? ( $dest_dir . $thumb_name );
			$saved_url  = $upload_dir['baseurl'] . '/' . ltrim(
				str_replace( $upload_dir['basedir'], '', $saved_path ),
				'/\\'
			);

			$thumbs[ $size_name ] = [
				'path'   => $saved_path,
				'url'    => $saved_url,
				'width'  => (int) ( $actual_size['width'] ?? $w ),
				'height' => (int) ( $actual_size['height'] ?? $h ),
			];
		}

		return $thumbs;
	}

	/**
	 * Rotate/flip an editor's in-memory image upright according to its EXIF
	 * Orientation tag.
	 *
	 * Cameras and phones usually store a portrait photo as landscape pixels
	 * plus an Orientation tag, and most "rotate" tools only change that tag.
	 * wp_get_image_editor() loads the raw pixels and ignores the tag; core
	 * only applies it inside wp_create_image_subsizes(), which this plugin
	 * does not use. Without this step, thumbnails (written without EXIF) come
	 * out sideways and the stored width/height are swapped.
	 *
	 * Uses core's WP_Image_Editor::maybe_exif_rotate(), so the
	 * `wp_image_maybe_exif_rotate` filter is honoured and Imagick resets the
	 * tag on the rotated image (no double rotation). Only the in-memory copy
	 * changes: the original file on disk is left exactly as uploaded. A
	 * failure is non-fatal: the image is then processed as it was before.
	 *
	 * @param \WP_Image_Editor $editor Editor holding a freshly loaded image.
	 */
	public function apply_exif_orientation( \WP_Image_Editor $editor ): void {
		$editor->maybe_exif_rotate();
	}

	/**
	 * Generate the standard thumbnail set for an image file that already
	 * sits in its gallery folder — used by ImageEditor for edited copies.
	 *
	 * @param string $path Absolute path to the image file.
	 * @return array Same shape as meta['thumbs'].
	 */
	public function build_thumbnails( string $path ): array {
		return $this->generate_thumbnails( trailingslashit( dirname( $path ) ), basename( $path ) );
	}

	/**
	 * An image's real MIME type, read from the file's content (magic bytes),
	 * or '' when the content is not an image.
	 */
	public static function detect_mime( string $path ): string {
		$mime = (string) wp_get_image_mime( $path );

		// wp_get_image_mime() relies on the host's image functions, which on
		// older PHP builds may not know AVIF; fileinfo is the fallback.
		if ( '' === $mime && function_exists( 'finfo_open' ) ) {
			$finfo = finfo_open( FILEINFO_MIME_TYPE );
			if ( $finfo ) {
				$mime = (string) finfo_file( $finfo, $path );
				finfo_close( $finfo );
			}
		}

		return str_starts_with( $mime, 'image/' ) ? $mime : '';
	}

	/**
	 * Default title for an upload: the uploader's file name without its
	 * extension, the way WordPress titles a media library upload
	 * ("IMG_2045.jpg" → "IMG_2045").
	 */
	public static function title_from_filename( string $name ): string {
		$name = wp_basename( $name );
		$ext  = pathinfo( $name, PATHINFO_EXTENSION );
		$stem = '' !== $ext ? wp_basename( $name, '.' . $ext ) : $name;

		return sanitize_text_field( $stem );
	}

	/**
	 * Build the stored file name for an upload from the uploader's own file
	 * name, and claim it on disk.
	 *
	 * The name is sanitised with sanitize_file_name(), given an extension
	 * that matches the file's real type (a PNG named "photo.jpg" becomes
	 * "photo.png"; a matching extension is kept, lower-cased like core does:
	 * ".JPG" → ".jpg", ".jpeg" stays), and made unique within the gallery: "photo.jpg",
	 * then "photo-1.jpg", "photo-2.jpg" …
	 *
	 * A name counts as taken when its stem is already used in the gallery
	 * folder or by a row of this gallery (so a file whose local copy was
	 * deleted after offloading still blocks its bucket key), or when this
	 * upload's thumbnails ("{stem}-thumb.webp" …) would land on an existing
	 * file. Stems compare case-insensitively, for case-insensitive disks.
	 *
	 * The file is created empty with an exclusive open before returning, so
	 * two uploads of the same name running at once can't both take it.
	 *
	 * @return string Absolute path of the claimed (empty) file.
	 * @throws \RuntimeException When no name can be claimed.
	 */
	private function reserve_upload_path( string $dest_dir, string $original_name, string $mime, Gallery $gallery ): string {
		$client = wp_basename( str_replace( '\\', '/', $original_name ) );
		$ext    = (string) pathinfo( $client, PATHINFO_EXTENSION );
		$stem   = '' !== $ext ? wp_basename( $client, '.' . $ext ) : $client;

		// Keep the uploader's extension only when it matches the real type.
		// Lower-cased, as wp_unique_filename() does for media uploads.
		$ext     = strtolower( $ext );
		$allowed = self::TYPE_EXTENSIONS[ $mime ];
		if ( ! in_array( $ext, $allowed, true ) ) {
			$ext = $allowed[0];
		}

		$safe = sanitize_file_name( ( '' !== trim( $stem ) ? $stem : 'image' ) . '.' . $ext );
		$stem = (string) pathinfo( $safe, PATHINFO_FILENAME );
		if ( strlen( $stem ) > self::MAX_STEM_BYTES ) {
			$stem = function_exists( 'mb_strcut' )
				? mb_strcut( $stem, 0, self::MAX_STEM_BYTES, 'UTF-8' )
				: substr( $stem, 0, self::MAX_STEM_BYTES );
			$stem = rtrim( $stem, '.-_' );
		}
		if ( '' === $stem ) {
			$stem = 'image';
		}

		$taken = $this->taken_stems( $dest_dir, $gallery );

		for ( $i = 0; $i < 1000; $i++ ) {
			$candidate = 0 === $i ? $stem : "{$stem}-{$i}";
			if ( $this->stem_taken( $candidate, $taken ) ) {
				continue;
			}

			// Core's own check (and its filter). It may pick another name, e.g.
			// "photo-800x600.jpg" → "photo-800x600-1.jpg"; take that only if
			// it is free by the rules above too and keeps the extension.
			$file   = "{$candidate}.{$ext}";
			$unique = wp_unique_filename( $dest_dir, $file );
			if ( $unique !== $file ) {
				if ( pathinfo( $unique, PATHINFO_EXTENSION ) !== $ext
					|| $this->stem_taken( (string) pathinfo( $unique, PATHINFO_FILENAME ), $taken )
				) {
					continue;
				}
				$file = $unique;
			}

			// Exclusive create: fails if another request claimed it first.
			$handle = @fopen( $dest_dir . $file, 'x' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( false === $handle ) {
				continue;
			}
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			return $dest_dir . $file;
		}

		throw new \RuntimeException( 'Could not find a free file name for the upload.' );
	}

	/**
	 * Lower-cased file name stems already in use for a gallery: every file in
	 * its folder, plus every file name its rows record (current and, for
	 * edited images, preserved original), with the thumbnail names derived
	 * from them.
	 *
	 * @return array<string, true>
	 */
	private function taken_stems( string $dest_dir, Gallery $gallery ): array {
		$taken = [];

		foreach ( (array) scandir( $dest_dir ) as $entry ) {
			$entry = (string) $entry;
			if ( '' !== $entry && '.' !== $entry[0] ) {
				$taken[ strtolower( pathinfo( $entry, PATHINFO_FILENAME ) ) ] = true;
			}
		}

		foreach ( ImageRepository::filenames_in_gallery( $gallery->id ) as $filename ) {
			$base           = strtolower( pathinfo( $filename, PATHINFO_FILENAME ) );
			$taken[ $base ] = true;
			foreach ( array_keys( self::THUMBNAIL_SIZES ) as $size ) {
				$taken[ "{$base}-{$size}" ] = true;
			}
		}

		return $taken;
	}

	/**
	 * Whether a stem — or one of the thumbnail names it would produce —
	 * is already in use.
	 *
	 * @param array<string, true> $taken From taken_stems().
	 */
	private function stem_taken( string $stem, array $taken ): bool {
		$stem = strtolower( $stem );
		if ( isset( $taken[ $stem ] ) ) {
			return true;
		}
		foreach ( array_keys( self::THUMBNAIL_SIZES ) as $size ) {
			if ( isset( $taken[ "{$stem}-{$size}" ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * If a file at $path already exists, append a numeric suffix until unique.
	 */
	private function unique_path( string $path ): string {
		if ( ! file_exists( $path ) ) {
			return $path;
		}

		$dir  = dirname( $path );
		$ext  = pathinfo( $path, PATHINFO_EXTENSION );
		$name = pathinfo( $path, PATHINFO_FILENAME );

		$i = 1;
		do {
			$candidate = "{$dir}/{$name}-{$i}.{$ext}";
			++$i;
		} while ( file_exists( $candidate ) );

		return $candidate;
	}
}
