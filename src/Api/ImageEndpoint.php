<?php

declare( strict_types=1 );

namespace BltGallery\Api;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use BltGallery\Core\GalleryRepository;
use BltGallery\Core\ImageEditor;
use BltGallery\Core\ImageFiles;
use BltGallery\Core\ImageRepository;
use BltGallery\Models\Image;

/**
 * REST API endpoints for Images within a Gallery.
 *
 * GET    /galleries/{gid}/images            – list images
 * GET    /galleries/{gid}/images/{id}       – single image
 * PATCH  /galleries/{gid}/images/{id}       – update metadata
 * DELETE /galleries/{gid}/images/{id}       – delete
 * POST   /galleries/{gid}/images/{id}/edit  – rotate / crop / restore original
 * POST   /galleries/{gid}/images/reorder    – reorder images
 */
class ImageEndpoint {

	const NAMESPACE = 'bltgallery/v1';

	public function register(): void {
		// Collection.
		register_rest_route(
			self::NAMESPACE,
			'/galleries/(?P<gallery_id>\d+)/images',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'index' ],
				'permission_callback' => '__return_true',
			]
		);

		// Single item.
		register_rest_route(
			self::NAMESPACE,
			'/galleries/(?P<gallery_id>\d+)/images/(?P<id>\d+)',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'show' ],
					'permission_callback' => '__return_true',
				],
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => [ $this, 'update' ],
					'permission_callback' => [ $this, 'manage_permission' ],
				],
				[
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => [ $this, 'delete' ],
					'permission_callback' => [ $this, 'manage_permission' ],
				],
			]
		);

		// Rotate / crop (or restore the original). Same capability as the
		// metadata PATCH above; the REST nonce is checked by core's cookie
		// authentication before the permission callback runs.
		register_rest_route(
			self::NAMESPACE,
			'/galleries/(?P<gallery_id>\d+)/images/(?P<id>\d+)/edit',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'edit' ],
				'permission_callback' => [ $this, 'manage_permission' ],
				'args'                => [
					'action' => [
						'type'    => 'string',
						'enum'    => [ 'apply', 'restore' ],
						'default' => 'apply',
					],
				],
			]
		);

		// Reorder.
		register_rest_route(
			self::NAMESPACE,
			'/galleries/(?P<gallery_id>\d+)/images/reorder',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'reorder' ],
				'permission_callback' => [ $this, 'manage_permission' ],
				'args'                => [
					'order' => [
						'type'     => 'array',
						'required' => true,
						'items'    => [ 'type' => 'integer' ],
					],
				],
			]
		);
	}

	// ------------------------------------------------------------------
	// Handlers
	// ------------------------------------------------------------------

	public function index( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$gallery_id = (int) $request->get_param( 'gallery_id' );

		if ( ! GalleryRepository::find( $gallery_id ) ) {
			return new WP_Error( 'not_found', __( 'Gallery not found.', 'bltgallery' ), [ 'status' => 404 ] );
		}

		$page     = max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) );
		$per_page = (int) ( $request->get_param( 'per_page' ) ?? 0 );
		$paginate = $per_page > 0;

		$all   = ImageRepository::find_by_gallery( $gallery_id );
		$total = count( $all );

		$slice = $paginate
			? array_slice( $all, ( $page - 1 ) * $per_page, $per_page )
			: $all;

		$response = new WP_REST_Response(
			[
				'images'    => array_map( fn( Image $img ) => $img->to_array(), $slice ),
				'page'      => $page,
				'per_page'  => $paginate ? $per_page : $total,
				'total'     => $total,
				'has_more'  => $paginate ? ( $page * $per_page ) < $total : false,
			]
		);

		// Logged-out + paginated reads are safe to cache on CDNs.
		if ( $paginate && ! is_user_logged_in() ) {
			$response->header( 'Cache-Control', 'public, max-age=120, s-maxage=300, stale-while-revalidate=600' );
		}
		$response->header( 'X-BLT-Total', (string) $total );

		// Back-compat: if the caller didn't ask for pagination AND didn't pass
		// _embed, return the bare array shape that older clients expect.
		if ( ! $paginate && ! $request->get_param( 'shape' ) ) {
			return new WP_REST_Response( array_map( fn( Image $img ) => $img->to_array(), $all ) );
		}

		return $response;
	}

	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		[ 'image' => $image, 'error' => $error ] = $this->resolve( $request );
		return $error ?? new WP_REST_Response( $image->to_array() );
	}

	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		[ 'image' => $image, 'error' => $error ] = $this->resolve( $request );
		if ( $error ) {
			return $error;
		}

		if ( null !== $request->get_param( 'alt_text' ) ) {
			$image->alt_text = sanitize_text_field( $request->get_param( 'alt_text' ) );
		}
		if ( null !== $request->get_param( 'caption' ) ) {
			$image->caption = wp_kses_post( $request->get_param( 'caption' ) );
		}
		if ( null !== $request->get_param( 'description' ) ) {
			$image->description = wp_kses_post( $request->get_param( 'description' ) );
		}
		if ( null !== $request->get_param( 'title' ) ) {
			$image->meta['title'] = sanitize_text_field( $request->get_param( 'title' ) );
		}

		$image = ImageRepository::save( $image );

		return new WP_REST_Response( $image->to_array() );
	}

	public function delete( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		[ 'image' => $image, 'error' => $error ] = $this->resolve( $request );
		if ( $error ) {
			return $error;
		}

		// Original, thumbnails, and any S3/R2 objects. This used to only
		// handle the 's3' driver, which left R2-offloaded objects stranded.
		ImageFiles::purge( $image );

		ImageRepository::delete( $image->id );

		return new WP_REST_Response( [ 'deleted' => true ] );
	}

	/**
	 * Rotate and/or crop an image, or restore its original.
	 *
	 * Body: { action: 'apply'|'restore', rotate: 0|90|180|270 (clockwise),
	 *         crop: null|{x,y,w,h} fractions of the rotated image }.
	 * Only ids are taken from the request — files come from the stored row.
	 */
	public function edit( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		[ 'image' => $image, 'error' => $error ] = $this->resolve( $request );
		if ( $error ) {
			return $error;
		}

		$gallery = GalleryRepository::find( (int) $request->get_param( 'gallery_id' ) );
		$action  = (string) $request->get_param( 'action' );

		if ( 'restore' !== $action ) {
			$ops = ImageEditor::validate_operations( $request->get_param( 'rotate' ), $request->get_param( 'crop' ) );
			if ( is_wp_error( $ops ) ) {
				return $ops;
			}
		}

		// One edit per image at a time; a second one would race the first
		// for which edited copy ends up saved.
		$lock = 'bltgallery_image_edit_' . $image->id;
		if ( get_transient( $lock ) ) {
			return new WP_Error( 'edit_in_progress', __( 'This image is already being edited. Please try again in a moment.', 'bltgallery' ), [ 'status' => 409 ] );
		}
		set_transient( $lock, 1, 2 * MINUTE_IN_SECONDS );

		try {
			$editor = new ImageEditor();
			$result = 'restore' === $action
				? $editor->restore( $image )
				: $editor->apply( $image, $gallery, $ops['rotate'], $ops['crop'] );

			$saved = ImageRepository::save( $result['image'] );

			// Only delete what was replaced once the row really points at the
			// new files; otherwise drop the new files and leave things as they were.
			$stored = ImageRepository::find( $saved->id );
			if ( ! $stored || $stored->filename !== $saved->filename ) {
				// A failed apply leaves a freshly rendered copy nobody points
				// at. A failed restore created nothing — never purge there,
				// or the original's files would go.
				if ( 'restore' !== $action ) {
					ImageFiles::purge( ImageEditor::edited_files( $result['image'] ) );
				}
				return new WP_Error( 'save_failed', __( 'The edited image could not be saved.', 'bltgallery' ), [ 'status' => 500 ] );
			}

			if ( $result['obsolete'] ) {
				ImageFiles::purge( $result['obsolete'] );
			}

			return new WP_REST_Response( $stored->to_array() );
		} catch ( \RuntimeException $e ) {
			// ImageEditor's messages are written to be shown; details are logged.
			return new WP_Error( 'edit_failed', $e->getMessage(), [ 'status' => 422 ] );
		} catch ( \Throwable $e ) {
			error_log( 'BLT Gallery image edit: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return new WP_Error( 'edit_failed', __( 'The image could not be edited.', 'bltgallery' ), [ 'status' => 500 ] );
		} finally {
			delete_transient( $lock );
		}
	}

	public function reorder( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$gallery_id = (int) $request->get_param( 'gallery_id' );

		if ( ! GalleryRepository::find( $gallery_id ) ) {
			return new WP_Error( 'not_found', __( 'Gallery not found.', 'bltgallery' ), [ 'status' => 404 ] );
		}

		$ordered_ids = array_map( 'intval', (array) $request->get_param( 'order' ) );
		ImageRepository::reorder( $gallery_id, $ordered_ids );

		return new WP_REST_Response( [ 'reordered' => true ] );
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	private function resolve( WP_REST_Request $request ): array {
		$gallery_id = (int) $request->get_param( 'gallery_id' );
		$image_id   = (int) $request->get_param( 'id' );

		if ( ! GalleryRepository::find( $gallery_id ) ) {
			return [ 'image' => null, 'error' => new WP_Error( 'not_found', __( 'Gallery not found.', 'bltgallery' ), [ 'status' => 404 ] ) ];
		}

		$image = ImageRepository::find( $image_id );
		if ( ! $image || $image->gallery_id !== $gallery_id ) {
			return [ 'image' => null, 'error' => new WP_Error( 'not_found', __( 'Image not found.', 'bltgallery' ), [ 'status' => 404 ] ) ];
		}

		return [ 'image' => $image, 'error' => null ];
	}

	public function manage_permission(): bool {
		return current_user_can( 'manage_options' );
	}
}
