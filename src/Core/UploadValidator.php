<?php

declare( strict_types=1 );

namespace BltGallery\Core;

use WP_Error;

/**
 * Shared validation for anything that becomes a gallery image via
 * ImageProcessor::process_upload() — a fresh multipart upload, a front-end
 * user's own upload, and a media-library import all funnel through the same
 * MIME whitelist and size cap here, so the two can't quietly drift apart
 * across upload paths.
 */
class UploadValidator {

	/** Maximum upload size in bytes (50 MB). Servers may enforce a lower limit. */
	const MAX_UPLOAD_SIZE = 52_428_800;

	/** Allowed MIME types. */
	const ALLOWED_TYPES = [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif' ];

	/**
	 * Validate a $_FILES-shaped upload entry.
	 */
	public static function validate( array $file ): true|WP_Error {
		if ( ! empty( $file['error'] ) ) {
			return self::upload_error( (int) $file['error'] );
		}

		if ( $file['size'] > self::MAX_UPLOAD_SIZE ) {
			return new WP_Error(
				'file_too_large',
				sprintf(
					/* translators: %s: max size in MB */
					__( 'File exceeds maximum size of %s MB.', 'bltgallery' ),
					self::MAX_UPLOAD_SIZE / 1_048_576
				),
				[ 'status' => 413 ]
			);
		}

		// Verify MIME by reading file magic bytes, not trusting $_FILES['type'].
		$finfo = finfo_open( FILEINFO_MIME_TYPE );
		$mime  = finfo_file( $finfo, $file['tmp_name'] );
		finfo_close( $finfo );

		if ( ! in_array( $mime, self::ALLOWED_TYPES, true ) ) {
			return new WP_Error(
				'invalid_type',
				__( 'Only JPEG, PNG, GIF, WebP, and AVIF images are allowed.', 'bltgallery' ),
				[ 'status' => 415 ]
			);
		}

		return true;
	}

	/**
	 * A short, specific reason for a failed PHP upload (UPLOAD_ERR_*), so a
	 * bulk upload can say why each file failed. Never includes server paths.
	 */
	private static function upload_error( int $code ): WP_Error {
		switch ( $code ) {
			case UPLOAD_ERR_INI_SIZE:
			case UPLOAD_ERR_FORM_SIZE:
				return new WP_Error(
					'file_too_large',
					sprintf(
						/* translators: %s: max size in MB */
						__( 'File too large for this server (max %s MB).', 'bltgallery' ),
						(string) round( wp_max_upload_size() / 1_048_576, 1 )
					),
					[ 'status' => 413 ]
				);
			case UPLOAD_ERR_PARTIAL:
				$message = __( 'The upload was interrupted. Please try again.', 'bltgallery' );
				break;
			case UPLOAD_ERR_NO_FILE:
				$message = __( 'No file uploaded.', 'bltgallery' );
				break;
			default: // UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION.
				$message = __( 'The server could not save the upload.', 'bltgallery' );
		}

		return new WP_Error( 'upload_error', $message, [ 'status' => 400 ] );
	}
}
