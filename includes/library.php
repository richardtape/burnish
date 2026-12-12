<?php
/**
 * The media library: what was saved on each image, and the images that were there before Burnish.
 *
 * @package Burnish
 */

defined( 'ABSPATH' ) || exit;

add_filter( 'manage_media_columns', 'burnish_media_columns' );
add_action( 'manage_media_custom_column', 'burnish_media_column', 10, 2 );
add_filter( 'attachment_fields_to_edit', 'burnish_attachment_fields', 10, 2 );
add_action( 'rest_api_init', 'burnish_register_route' );
add_action( 'admin_init', 'burnish_register_library_field', 11 );
add_action( 'admin_enqueue_scripts', 'burnish_enqueue_library_script' );

/**
 * What was saved on an image, in words: "4.2 MB to 965 KB (78% smaller)".
 *
 * @param int $id The attachment.
 * @return string '' when Burnish has not done it.
 */
function burnish_saving_text( $id ) {
	$record = burnish_record( $id );
	if ( null === $record ) {
		return '';
	}
	if ( ! $record['before'] ) {
		return __( 'File missing', 'burnish' );
	}
	$percent = (int) round( 100 * ( 1 - $record['after'] / $record['before'] ) );
	if ( $percent < 1 ) {
		return __( 'Already small', 'burnish' );
	}
	$size = static function ( $bytes ) {
		return size_format( $bytes, $bytes >= MB_IN_BYTES ? 1 : 0 );
	};
	/* translators: 1: a file size, such as 4.2 MB. 2: a smaller file size. 3: a number. */
	return sprintf( __( '%1$s to %2$s (%3$d%% smaller)', 'burnish' ), $size( $record['before'] ), $size( $record['after'] ), $percent );
}

/**
 * The images Burnish has not done yet, of the kinds it can do here.
 *
 * @return int[]
 */
function burnish_pending_ids() {
	return array_map(
		'intval',
		get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'post_mime_type' => '' === burnish_pngquant_path() ? array( 'image/jpeg' ) : array( 'image/jpeg', 'image/png' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'DESC',
				// Asked once, when someone who manages the site opens Settings > Media.
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => '_burnish',
						'compare' => 'NOT EXISTS',
					),
				),
			)
		)
	);
}

/**
 * Optimize an image that was in the library already. Every file keeps its name.
 *
 * @param int $id The attachment.
 * @return array {
 *     What happened.
 *
 *     @type int    $id     The attachment.
 *     @type string $status 'optimized', 'small' (nothing was saved), 'missing' (its file is not there) or 'no-pngquant'.
 *     @type int    $saved  The bytes saved, over all its files.
 *     @type string $text   The saving in words.
 * }
 */
function burnish_optimize_existing( $id ) {
	$main     = get_attached_file( $id );
	$metadata = wp_get_attachment_metadata( $id );
	if ( ! $main || ! is_file( $main ) || ! is_array( $metadata ) ) {
		update_post_meta(
			$id,
			'_burnish',
			array(
				'before' => 0,
				'after'  => 0,
				'files'  => array(),
			)
		);
		$status = 'missing';
		$saved  = 0;
	} elseif ( 'png' === Burnish_File::type( $main ) && '' === burnish_pngquant_path() ) {
		$status = 'no-pngquant';
		$saved  = 0;
	} else {
		$weigh = static function () use ( $metadata, $main ) {
			clearstatcache();
			$bytes = 0;
			foreach ( burnish_files( $metadata, $main ) as $name ) {
				$bytes += wp_filesize( dirname( $main ) . '/' . $name );
			}
			return $bytes;
		};

		$before = $weigh();
		wp_update_attachment_metadata( $id, burnish_process( $id, $metadata, 'library' ) );
		delete_post_meta( $id, '_burnish_upload' ); // Left by an upload that never finished. It isn't new any more.
		$saved  = max( 0, $before - $weigh() );
		$status = $saved ? 'optimized' : 'small';
	}
	return array(
		'id'     => (int) $id,
		'status' => $status,
		'saved'  => $saved,
		'text'   => burnish_saving_text( $id ),
	);
}

/**
 * POST burnish/v1/optimize/ID.
 */
function burnish_register_route() {
	register_rest_route(
		'burnish/v1',
		'/optimize/(?P<id>\d+)',
		array(
			'methods'             => 'POST',
			'permission_callback' => static function () {
				return current_user_can( 'manage_options' );
			},
			'callback'            => static function ( $request ) {
				$id = (int) $request['id'];
				if ( ! in_array( get_post_mime_type( $id ), array( 'image/jpeg', 'image/png' ), true ) || 'attachment' !== get_post_type( $id ) ) {
					return new WP_Error( 'burnish_not_an_image', __( 'There is no such JPEG or PNG image.', 'burnish' ), array( 'status' => 404 ) );
				}
				return rest_ensure_response( burnish_optimize_existing( $id ) );
			},
		)
	);
}

/**
 * The last field of the section on Settings > Media: the images already in the library.
 */
function burnish_register_library_field() {
	add_settings_field( 'burnish-library', __( 'Images already in the library', 'burnish' ), 'burnish_field_library', 'media', 'burnish' );
}

/**
 * The button, or that there is nothing to do.
 */
function burnish_field_library() {
	$count = count( burnish_pending_ids() );
	echo '<div id="burnish-library">';
	if ( 0 === $count ) {
		echo '<p>' . esc_html__( 'Every image is optimized.', 'burnish' ) . '</p></div>';
		return;
	}
	printf(
		'<button type="button" class="button" id="burnish-library-start">%s</button> <button type="button" class="button" id="burnish-library-stop" hidden>%s</button> ',
		/* translators: %d: a number of images. */
		esc_html( sprintf( _n( 'Optimize %d image', 'Optimize %d images', $count, 'burnish' ), $count ) ),
		esc_html__( 'Stop', 'burnish' )
	);
	printf( '<progress id="burnish-library-progress" max="%d" value="0" aria-labelledby="burnish-library-status" hidden></progress> ', (int) $count );
	echo '<span id="burnish-library-status"></span>';
	echo '<p class="description">' . esc_html__( 'Files are replaced where they are. Back up your uploads first if you want to undo this.', 'burnish' ) . '</p></div>';
}

/**
 * The button's script, on Settings > Media only.
 *
 * @param string $screen The admin page.
 */
function burnish_enqueue_library_script( $screen ) {
	if ( 'options-media.php' !== $screen || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$ids = burnish_pending_ids();
	if ( ! $ids ) {
		return;
	}
	wp_enqueue_script( 'burnish-library', BURNISH_URL . 'assets/js/library.js', array( 'wp-api-fetch', 'wp-i18n', 'wp-a11y' ), BURNISH_VERSION, true );
	wp_add_inline_script( 'burnish-library', 'window.BurnishPending = ' . wp_json_encode( $ids ) . ';', 'before' );
	wp_set_script_translations( 'burnish-library', 'burnish', BURNISH_DIR . 'languages' );
}

/**
 * A column in the media library's list.
 *
 * @param string[] $columns The columns.
 * @return string[]
 */
function burnish_media_columns( $columns ) {
	$columns['burnish'] = __( 'Optimized', 'burnish' );
	return $columns;
}

/**
 * That column, for one attachment.
 *
 * @param string $column The column.
 * @param int    $id     The attachment.
 */
function burnish_media_column( $column, $id ) {
	if ( 'burnish' === $column ) {
		echo esc_html( burnish_saving_text( $id ) );
	}
}

/**
 * A line in an image's details.
 *
 * @param array   $fields The fields.
 * @param WP_Post $post   The attachment.
 * @return array
 */
function burnish_attachment_fields( $fields, $post ) {
	$text = burnish_saving_text( $post->ID );
	if ( '' !== $text ) {
		$fields['burnish'] = array(
			'label' => __( 'Optimized', 'burnish' ),
			'input' => 'html',
			'html'  => '<span class="burnish-saving">' . esc_html( $text ) . '</span>',
		);
	}
	return $fields;
}
