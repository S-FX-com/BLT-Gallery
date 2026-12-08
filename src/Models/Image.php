<?php

declare( strict_types=1 );

namespace BltGallery\Models;

/**
 * Value object representing an image row.
 */
class Image {

	public int    $id             = 0;
	public int    $gallery_id     = 0;
	public string $filename       = '';
	public string $alt_text       = '';
	public string $caption        = '';
	public string $description    = '';
	public int    $sort_order     = 0;
	public int    $width          = 0;
	public int    $height         = 0;
	public int    $filesize       = 0;
	public string $mime_type      = '';
	public string $storage_driver = 'local'; // 'local' | 's3' | 'r2'
	public ?string $local_path    = null;
	public ?string $s3_key        = null;
	public ?string $s3_bucket     = null;
	public ?string $cloudfront_url = null;
	public array  $meta           = [];
	public string $created_at     = '';
	public string $updated_at     = '';

	// ------------------------------------------------------------------
	// Factory
	// ------------------------------------------------------------------

	public static function from_row( array $row ): self {
		$img                 = new self();
		$img->id             = (int) ( $row['id'] ?? 0 );
		$img->gallery_id     = (int) ( $row['gallery_id'] ?? 0 );
		$img->filename       = $row['filename'] ?? '';
		$img->alt_text       = $row['alt_text'] ?? '';
		$img->caption        = $row['caption'] ?? '';
		$img->description    = $row['description'] ?? '';
		$img->sort_order     = (int) ( $row['sort_order'] ?? 0 );
		$img->width          = (int) ( $row['width'] ?? 0 );
		$img->height         = (int) ( $row['height'] ?? 0 );
		$img->filesize       = (int) ( $row['filesize'] ?? 0 );
		$img->mime_type      = $row['mime_type'] ?? '';
		$img->storage_driver = $row['storage_driver'] ?? 'local';
		$img->local_path     = $row['local_path'] ?? null;
		$img->s3_key         = $row['s3_key'] ?? null;
		$img->s3_bucket      = $row['s3_bucket'] ?? null;
		$img->cloudfront_url = $row['cloudfront_url'] ?? null;
		$img->meta           = ! empty( $row['meta'] )
			? (array) json_decode( $row['meta'], true )
			: [];
		$img->created_at     = $row['created_at'] ?? '';
		$img->updated_at     = $row['updated_at'] ?? '';

		return $img;
	}

	// ------------------------------------------------------------------
	// URL helpers
	// ------------------------------------------------------------------

	/**
	 * Returns the public-facing URL for the full-size image.
	 * Prefers CloudFront if available, else falls back to a local WP URL.
	 */
	public function get_url(): string {
		if ( $this->cloudfront_url ) {
			return esc_url_raw( $this->cloudfront_url );
		}

		if ( $this->local_path ) {
			// Convert absolute path to URL.
			$uploads   = wp_upload_dir();
			$base_path = $uploads['basedir'];
			$base_url  = $uploads['baseurl'];
			$relative  = str_replace( $base_path, '', $this->local_path );
			return esc_url_raw( $base_url . $relative );
		}

		return '';
	}

	/**
	 * Returns a thumbnail URL if stored as meta (generated during upload).
	 * When Cloudflare Image Resizing is enabled, the full-size URL is
	 * rewritten through `/cdn-cgi/image/` at the requested width.
	 */
	public function get_thumb_url( string $size = 'medium' ): string {
		$baked = $this->meta['thumbs'][ $size ]['url'] ?? null;

		if ( \BltGallery\Storage\CloudflareImages::is_enabled() ) {
			$widths = [ 'thumb' => 320, 'medium' => 800, 'large' => 1600 ];
			$width  = $widths[ $size ] ?? 800;
			$src    = $baked ?: $this->get_url();
			return \BltGallery\Storage\CloudflareImages::transform( $src, [ 'width' => $width ] );
		}

		return $baked ?? $this->get_url();
	}

	// ------------------------------------------------------------------
	// Serialisation
	// ------------------------------------------------------------------

	public function get_title(): string {
		return (string) ( $this->meta['title'] ?? '' );
	}

	// ------------------------------------------------------------------
	// Editing (rotate / crop) — see BltGallery\Core\ImageEditor
	// ------------------------------------------------------------------

	/**
	 * Whether this image currently shows an edited copy of its upload.
	 */
	public function is_edited(): bool {
		return ! empty( $this->meta['original'] ) && is_array( $this->meta['original'] );
	}

	/**
	 * The untouched upload behind an edited image, as its own model (same
	 * id and gallery), or null when the image has never been edited.
	 */
	public function get_original(): ?self {
		if ( ! $this->is_edited() ) {
			return null;
		}

		$o = $this->meta['original'];

		$img                 = new self();
		$img->id             = $this->id;
		$img->gallery_id     = $this->gallery_id;
		$img->filename       = (string) ( $o['filename'] ?? '' );
		$img->width          = (int) ( $o['width'] ?? 0 );
		$img->height         = (int) ( $o['height'] ?? 0 );
		$img->filesize       = (int) ( $o['filesize'] ?? 0 );
		$img->mime_type      = (string) ( $o['mime_type'] ?? '' );
		$img->storage_driver = (string) ( $o['storage_driver'] ?? 'local' );
		$img->local_path     = isset( $o['local_path'] ) ? (string) $o['local_path'] : null;
		$img->s3_key         = isset( $o['s3_key'] ) ? (string) $o['s3_key'] : null;
		$img->s3_bucket      = isset( $o['s3_bucket'] ) ? (string) $o['s3_bucket'] : null;
		$img->cloudfront_url = isset( $o['cloudfront_url'] ) ? (string) $o['cloudfront_url'] : null;
		$img->meta           = [ 'thumbs' => (array) ( $o['thumbs'] ?? [] ) ];

		return $img;
	}

	/**
	 * The saved rotate/crop settings, or null when unedited.
	 *
	 * @return array{rotate: int, crop: ?array}|null
	 */
	public function get_edit(): ?array {
		if ( ! $this->is_edited() ) {
			return null;
		}

		$edit = (array) ( $this->meta['edit'] ?? [] );

		return [
			'rotate' => (int) ( $edit['rotate'] ?? 0 ),
			'crop'   => isset( $edit['crop'] ) && is_array( $edit['crop'] ) ? $edit['crop'] : null,
		];
	}

	public function to_array(): array {
		// The file edits start from: the preserved upload, or this image.
		$source = $this->get_original() ?? $this;

		$thumbs = [];
		foreach ( [ 'thumb', 'medium', 'large' ] as $size ) {
			$baked = $this->meta['thumbs'][ $size ] ?? null;
			$thumbs[ $size ] = [
				'url'    => $this->get_thumb_url( $size ),
				'width'  => (int) ( $baked['width']  ?? 0 ),
				'height' => (int) ( $baked['height'] ?? 0 ),
			];
		}

		return [
			'id'             => $this->id,
			'gallery_id'     => $this->gallery_id,
			'filename'       => $this->filename,
			'title'          => $this->get_title(),
			'alt_text'       => $this->alt_text,
			'caption'        => $this->caption,
			'description'    => $this->description,
			'sort_order'     => $this->sort_order,
			'width'          => $this->width,
			'height'         => $this->height,
			'filesize'       => $this->filesize,
			'mime_type'      => $this->mime_type,
			'storage_driver' => $this->storage_driver,
			'url'            => $this->get_url(),
			'thumb_url'      => $this->get_thumb_url(),
			'thumbs'         => $thumbs,
			// The preserved original's record holds server paths, so it is
			// summarised under 'original' instead of being echoed in meta.
			'meta'           => array_diff_key( $this->meta, [ 'original' => true ] ),
			'editable'       => in_array( \BltGallery\Core\ImageEditor::detected_mime( $source ), \BltGallery\Core\ImageEditor::EDITABLE_TYPES, true ),
			'edit'           => $this->get_edit(),
			'original'       => [
				'url'    => $source->get_url(),
				'width'  => $source->width,
				'height' => $source->height,
			],
			'created_at'     => $this->created_at,
			'updated_at'     => $this->updated_at,
		];
	}
}
