<?php

declare( strict_types=1 );

namespace BltGallery\Core;

use BltGallery\Models\Image;

/**
 * Data-access layer for images.
 */
class ImageRepository {

	// ------------------------------------------------------------------
	// Read
	// ------------------------------------------------------------------

	public static function find( int $id ): ?Image {
		global $wpdb;
		$table = Database::images_table();

		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id ),
			ARRAY_A
		);

		return $row ? Image::from_row( $row ) : null;
	}

	/**
	 * @return Image[]
	 */
	public static function find_by_gallery( int $gallery_id ): array {
		global $wpdb;
		$table = Database::images_table();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE gallery_id = %d ORDER BY sort_order ASC, id ASC",
				$gallery_id
			),
			ARRAY_A
		);

		return array_map( [ Image::class, 'from_row' ], $rows ?: [] );
	}

	/**
	 * Every file name a gallery's rows record: each image's current file,
	 * plus the preserved original behind each edited image. Lets a new
	 * upload avoid a name whose file only lives in a bucket now.
	 *
	 * @return string[]
	 */
	public static function filenames_in_gallery( int $gallery_id ): array {
		global $wpdb;
		$table = Database::images_table();

		$names = (array) $wpdb->get_col(
			$wpdb->prepare( "SELECT filename FROM {$table} WHERE gallery_id = %d", $gallery_id )
		);

		// Only edited images carry an original; fetch just those rows' meta.
		$metas = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta FROM {$table} WHERE gallery_id = %d AND meta LIKE %s",
				$gallery_id,
				'%' . $wpdb->esc_like( '"original"' ) . '%'
			)
		);
		foreach ( $metas as $meta ) {
			$decoded = json_decode( (string) $meta, true );
			if ( is_array( $decoded ) && ! empty( $decoded['original']['filename'] ) ) {
				$names[] = (string) $decoded['original']['filename'];
			}
		}

		return array_values( array_filter( array_map( 'strval', $names ), 'strlen' ) );
	}

	public static function count_by_gallery( int $gallery_id ): int {
		global $wpdb;
		$table = Database::images_table();
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE gallery_id = %d", $gallery_id )
		);
	}

	/**
	 * Count images for several galleries at once.
	 *
	 * One grouped query rather than a count per row, so listing a hundred
	 * galleries costs the same as listing one. Galleries with no images are
	 * present in the result with a count of 0.
	 *
	 * @param int[] $gallery_ids
	 * @return array<int,int> gallery id => image count
	 */
	/**
	 * How many images are still on local storage and have a file to offload.
	 *
	 * Scoped to `local_path IS NOT NULL` so a row left over from some data
	 * anomaly (local driver, no path) can never keep a backfill run from
	 * ever reporting itself finished — there is nothing offload_batch() could
	 * do with such a row anyway.
	 *
	 * @param int[] $exclude_ids Image ids to leave out (e.g. ones that
	 *                           already brought a pass down and were given up
	 *                           on).
	 */
	public static function count_local( array $exclude_ids = [] ): int {
		global $wpdb;
		$table = Database::images_table();

		$where  = "storage_driver = 'local' AND local_path IS NOT NULL AND local_path != ''";
		$params = [];

		if ( $exclude_ids ) {
			$placeholders = implode( ',', array_fill( 0, count( $exclude_ids ), '%d' ) );
			$where       .= " AND id NOT IN ({$placeholders})";
			$params       = array_map( 'intval', $exclude_ids );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = "SELECT COUNT(*) FROM {$table} WHERE {$where}";

		return (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $sql, ...$params ) ) : $wpdb->get_var( $sql ) );
	}

	/**
	 * The next batch of local images to offload, oldest id first so a run
	 * makes steady, visible progress rather than jumping around.
	 *
	 * @param int[] $exclude_ids Same meaning as in count_local().
	 * @return Image[]
	 */
	public static function find_local_batch( int $limit, array $exclude_ids = [] ): array {
		global $wpdb;
		$table = Database::images_table();

		$where  = "storage_driver = 'local' AND local_path IS NOT NULL AND local_path != ''";
		$params = [];

		if ( $exclude_ids ) {
			$placeholders = implode( ',', array_fill( 0, count( $exclude_ids ), '%d' ) );
			$where       .= " AND id NOT IN ({$placeholders})";
			$params       = array_map( 'intval', $exclude_ids );
		}

		$params[] = max( 1, $limit );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = "SELECT * FROM {$table} WHERE {$where} ORDER BY id ASC LIMIT %d";

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$params ), ARRAY_A );

		return array_map( [ Image::class, 'from_row' ], $rows ?: [] );
	}

	public static function count_by_galleries( array $gallery_ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $gallery_ids ) ) ) );

		if ( ! $ids ) {
			return [];
		}

		$counts = array_fill_keys( $ids, 0 );

		$table        = Database::images_table();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT gallery_id, COUNT(*) AS total FROM {$table} WHERE gallery_id IN ({$placeholders}) GROUP BY gallery_id",
				...$ids
			),
			ARRAY_A
		);

		foreach ( $rows ?: [] as $row ) {
			$counts[ (int) $row['gallery_id'] ] = (int) $row['total'];
		}

		return $counts;
	}

	// ------------------------------------------------------------------
	// Write
	// ------------------------------------------------------------------

	public static function save( Image $image ): Image {
		global $wpdb;
		$table = Database::images_table();

		$data = [
			'gallery_id'     => $image->gallery_id,
			'filename'       => $image->filename,
			'alt_text'       => $image->alt_text,
			'caption'        => $image->caption,
			'description'    => $image->description,
			'sort_order'     => $image->sort_order,
			'width'          => $image->width,
			'height'         => $image->height,
			'filesize'       => $image->filesize,
			'mime_type'      => $image->mime_type,
			'storage_driver' => $image->storage_driver,
			'local_path'     => $image->local_path,
			's3_key'         => $image->s3_key,
			's3_bucket'      => $image->s3_bucket,
			'cloudfront_url' => $image->cloudfront_url,
			'meta'           => wp_json_encode( $image->meta ),
		];

		$format = [
			'%d', '%s', '%s', '%s', '%s', '%d',
			'%d', '%d', '%d', '%s', '%s', '%s',
			'%s', '%s', '%s', '%s',
		];

		if ( $image->id ) {
			$wpdb->update( $table, $data, [ 'id' => $image->id ], $format, [ '%d' ] );
		} else {
			$wpdb->insert( $table, $data, $format );
			$image->id = (int) $wpdb->insert_id;
		}

		return $image;
	}

	public static function delete( int $id ): bool {
		global $wpdb;
		return (bool) $wpdb->delete( Database::images_table(), [ 'id' => $id ], [ '%d' ] );
	}

	public static function reorder( int $gallery_id, array $ordered_ids ): void {
		global $wpdb;
		$table = Database::images_table();

		foreach ( $ordered_ids as $sort_order => $image_id ) {
			$wpdb->update(
				$table,
				[ 'sort_order' => (int) $sort_order ],
				[
					'id'         => (int) $image_id,
					'gallery_id' => $gallery_id,
				],
				[ '%d' ],
				[ '%d', '%d' ]
			);
		}
	}
}
