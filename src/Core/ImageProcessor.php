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
	 * Process an uploaded file and populate an Image model.
	 *
	 * @param string  $tmp_path Absolute path to the uploaded temp file.
	 * @param Gallery $gallery  Destination gallery (provides id + folder name).
	 * @return Image  Populated model (not yet persisted).
	 * @throws \RuntimeException On processing failure.
	 */
	public function process_upload( string $tmp_path, Gallery $gallery ): Image {
		// Determine destination directory inside WP uploads.
		$upload_dir = wp_upload_dir();
		$dest_dir   = trailingslashit( $upload_dir['basedir'] ) . 'bltgallery/' . $gallery->storage_folder() . '/';

		if ( ! wp_mkdir_p( $dest_dir ) ) {
			throw new \RuntimeException( 'Could not create upload directory.' );
		}

		// Sanitise filename and copy to destination.
		$original_name = sanitize_file_name( basename( $tmp_path ) );
		$dest_path     = $dest_dir . $original_name;
		$dest_path     = $this->unique_path( $dest_path );

		if ( ! copy( $tmp_path, $dest_path ) ) {
			throw new \RuntimeException( 'Could not move uploaded file.' );
		}

		// Read dimensions via WP image editor.
		$editor = wp_get_image_editor( $dest_path );
		if ( is_wp_error( $editor ) ) {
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
		$mime     = wp_check_filetype( $dest_path )['type'] ?: 'image/jpeg';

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
