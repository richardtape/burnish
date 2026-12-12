<?php
/**
 * Every uploaded image, and the copies WordPress makes of it.
 *
 * WordPress's own filters set the quality of the copies, the largest size and the format, so each copy is encoded once,
 * from the original. burnish_process() then does what WordPress can't, once the copies are made.
 *
 * @package Burnish
 */

defined( 'ABSPATH' ) || exit;

add_filter( 'wp_editor_set_quality', 'burnish_filter_quality', 10, 2 );
add_filter( 'big_image_size_threshold', 'burnish_filter_largest_size', 10, 4 );
add_filter( 'image_editor_output_format', 'burnish_filter_output_format', 10, 3 );
add_action( 'add_attachment', 'burnish_remember_upload' );
add_filter( 'wp_generate_attachment_metadata', 'burnish_filter_metadata', 20, 2 );
add_filter( 'rest_request_before_callbacks', 'burnish_before_rest_request', 10, 3 );
add_filter( 'rest_request_after_callbacks', 'burnish_after_rest_request' );

/**
 * The quality WordPress encodes photos at.
 *
 * @param int    $quality WordPress's.
 * @param string $mime    The kind of image being made.
 * @return int
 */
function burnish_filter_quality( $quality, $mime = '' ) {
	$settings = burnish_settings();
	return $settings['enabled'] && in_array( $mime, array( 'image/jpeg', 'image/webp' ), true ) ? $settings['photo_quality'] : $quality;
}

/**
 * The longest side WordPress lets a new image keep.
 *
 * On the server, WordPress asks this first of all when it is about to make an image's copies, and says whose: so it is
 * also where Burnish learns that they are an older image's.
 *
 * @param int|bool $threshold WordPress's, in pixels.
 * @param int[]    $size      The image's width and height.
 * @param string   $path      The image.
 * @param int      $id        The attachment, or 0 when WordPress asks about none in particular.
 * @return int|bool False for no limit.
 */
function burnish_filter_largest_size( $threshold, $size = array(), $path = '', $id = 0 ) {
	burnish_older_image( $id && '' === burnish_uploaded_name( $id ) );
	$settings = burnish_settings();
	if ( ! $settings['enabled'] ) {
		return $threshold;
	}
	return 0 === $settings['max_size'] ? false : $settings['max_size'];
}

/**
 * The kind of image WordPress makes of another.
 *
 * @param string[] $formats From one mime type to another.
 * @param string   $path    The image, when WordPress knows it.
 * @return string[]
 */
function burnish_filter_output_format( $formats, $path = '' ) {
	$settings = burnish_settings();
	if ( $settings['enabled'] && $settings['webp'] && ! burnish_older_image() && burnish_can_make_webp() && ! ( $path && Burnish_File::is_animated( $path ) ) ) {
		$formats['image/jpeg'] = 'image/webp';
		$formats['image/png']  = 'image/webp';
	}
	return $formats;
}

/**
 * Whether the copies being made are of an image that was in the library before. Posts have its files' addresses, so it
 * is not made WebP.
 *
 * @param bool|null $set What it is from now on; null only asks.
 * @return bool
 */
function burnish_older_image( $set = null ) {
	static $older = false;
	if ( null !== $set ) {
		$older = $set;
	}
	return $older;
}

/**
 * An image has been uploaded. Until its copies are made, its file's name is kept: it is what marks the image as new, so
 * that its files may be renamed and removed, and it is the only sure way to know the original. (For a photo that lies on
 * its side and is too large, Chrome sends one turned upright and then one scaled down, and WordPress's "original_image"
 * is the first of those: nothing names the file uploaded any more.)
 *
 * @param int $id The attachment.
 */
function burnish_remember_upload( $id ) {
	if ( burnish_settings()['enabled'] && wp_attachment_is_image( $id ) ) {
		update_post_meta( $id, '_burnish_upload', wp_slash( basename( get_attached_file( $id ) ) ) );
	}
}

/**
 * The name an image was uploaded with, while it is new.
 *
 * @param int $id The attachment.
 * @return string '' when it isn't new.
 */
function burnish_uploaded_name( $id ) {
	return basename( (string) get_post_meta( $id, '_burnish_upload', true ) );
}

/**
 * WordPress has made an image's copies.
 *
 * @param array $metadata The attachment's metadata, not stored yet.
 * @param int   $id       The attachment.
 * @return array
 */
function burnish_filter_metadata( $metadata, $id ) {
	burnish_older_image( false );
	if ( ! is_array( $metadata ) || ! burnish_settings()['enabled'] || burnish_waiting_for_copies() ) {
		return $metadata;
	}
	// Only one request may rename and remove an upload's files, however many are told to finish it: the one whose
	// delete finds the mark still there.
	$uploaded = burnish_uploaded_name( $id );
	$new      = '' !== $uploaded && delete_post_meta( $id, '_burnish_upload' );
	return burnish_process( (int) $id, $metadata, $new ? 'upload' : 'again', $new ? $uploaded : '' );
}

/**
 * Whether the image being uploaded is one whose copies the browser makes. They come after it, one by one, and then a
 * "finalize" request runs wp_generate_attachment_metadata again: that is when there is something to do.
 *
 * @param bool|null $set What it is from now on; null only asks.
 * @return bool
 */
function burnish_waiting_for_copies( $set = null ) {
	static $waiting = false;
	if ( null !== $set ) {
		$waiting = $set;
	}
	return $waiting;
}

/**
 * A REST request is about to be answered: is it such an upload?
 *
 * @param mixed           $response What the request is answered with so far.
 * @param array           $handler  The route's handler.
 * @param WP_REST_Request $request  The request.
 * @return mixed The response, as it came.
 */
function burnish_before_rest_request( $response, $handler, $request ) {
	burnish_waiting_for_copies(
		'POST' === $request->get_method() && '/wp/v2/media' === untrailingslashit( $request->get_route() ) && false === $request['generate_sub_sizes']
	);
	return $response;
}

/**
 * A REST request has been answered.
 *
 * @param mixed $response The response.
 * @return mixed The response, as it came.
 */
function burnish_after_rest_request( $response ) {
	burnish_waiting_for_copies( false );
	return $response;
}

/**
 * The optimizer, as this site is set up.
 *
 * @return Burnish_Optimizer
 */
function burnish_optimizer() {
	return new Burnish_Optimizer( burnish_pngquant_path(), BURNISH_DIR . 'assets/sRGB-v2-micro.icc' );
}

/**
 * What Burnish has done to an attachment.
 *
 * @param int $id The attachment.
 * @return array|null {
 *     Null when it has done nothing.
 *
 *     @type int      $before The size of the file uploaded, in bytes.
 *     @type int      $after  The size of the full-size image now.
 *     @type string[] $files  The SHA-1 of each file as Burnish left it, by name.
 * }
 */
function burnish_record( $id ) {
	$record = get_post_meta( $id, '_burnish', true );
	return is_array( $record ) && isset( $record['before'], $record['after'], $record['files'] ) ? $record : null;
}

/**
 * Optimize an attachment's files: the main image and each copy.
 *
 * @param int    $id       The attachment.
 * @param array  $metadata Its metadata.
 * @param string $mode     'upload' for a new image. 'again' when WordPress has made an older one's copies again, and
 *                         'library' for one the button does: posts have their addresses, so no file is renamed or
 *                         removed.
 * @param string $uploaded For a new image, the name of the file uploaded, when it is known.
 * @return array The metadata, true of the files as they are now. It is for the caller to store.
 */
function burnish_process( $id, $metadata, $mode, $uploaded = '' ) {
	$main = get_attached_file( $id );
	if ( empty( $metadata['file'] ) || ! $main || ! wp_attachment_is_image( $id ) ) {
		return $metadata;
	}
	if ( basename( $metadata['original_image'] ?? '' ) === basename( $main ) ) {
		// WordPress was asked to finish an upload again: the image has had its original's name since the first time.
		$metadata['file'] = _wp_relative_upload_path( $main );
		unset( $metadata['original_image'] );
	}
	wp_raise_memory_limit( 'image' );
	$settings = burnish_settings();
	$folder   = dirname( $main ) . '/';
	$record   = burnish_record( $id );
	$done     = $record['files'] ?? array();
	$library  = 'library' === $mode;
	$uploaded = '' !== $uploaded ? $uploaded : basename( $metadata['original_image'] ?? $main );
	$before   = $record['before'] ?? wp_filesize( $folder . ( $library ? basename( $main ) : $metadata['source_image'] ?? $uploaded ) );

	// WordPress encoded everything but an image it left as it was uploaded, at the quality it was told. What was in the
	// library before was encoded at another.
	$encode_main = empty( $metadata['original_image'] );
	$no_tool     = '' === burnish_pngquant_path();
	$to_do       = false;
	$optimizer   = burnish_optimizer();
	$files       = array();
	foreach ( burnish_files( $metadata, $main ) as $name ) {
		if ( ! is_file( $folder . $name ) ) {
			continue;
		}
		$to_do = $to_do || ( $no_tool && 'png' === Burnish_File::type( $folder . $name ) );
		if ( sha1_file( $folder . $name ) !== ( $done[ $name ] ?? '' ) ) {
			$result = $optimizer->optimize( $folder . $name, $settings['photo_quality'], $settings['png_quality'], $library || ( $encode_main && basename( $main ) === $name ) );
			if ( 'failed' === $result['status'] ) {
				continue; // Not recorded, so that it is tried again if there is a next time.
			}
		}
		$files[ $name ] = sha1_file( $folder . $name );
	}

	if ( 'upload' === $mode ) {
		$metadata = $settings['keep_original'] ? burnish_keep_upload( $metadata, $main, $uploaded ) : burnish_remove_originals( $id, $metadata, $uploaded );
		$new_main = get_attached_file( $id );
		if ( $new_main !== $main ) {
			if ( isset( $files[ basename( $main ) ] ) ) {
				$files = array( basename( $new_main ) => $files[ basename( $main ) ] ) + $files;
				unset( $files[ basename( $main ) ] );
			}
			$main = $new_main;
		}
	}

	$metadata = burnish_true_sizes( $metadata, $main );
	if ( $to_do ) {
		return $metadata; // With no record, the button offers it once there is a pngquant.
	}
	update_post_meta(
		$id,
		'_burnish',
		array(
			'before' => (int) $before,
			'after'  => (int) wp_filesize( $main ),
			'files'  => $files,
		)
	);
	return $metadata;
}

/**
 * The names of an image's files: the main one, then each copy once.
 *
 * @param array  $metadata The attachment's metadata.
 * @param string $main     The main file's path.
 * @return string[]
 */
function burnish_files( $metadata, $main ) {
	$names = array( basename( $main ) );
	foreach ( $metadata['sizes'] ?? array() as $size ) {
		if ( ! empty( $size['file'] ) ) {
			$names[] = basename( $size['file'] );
		}
	}
	return array_values( array_unique( $names ) );
}

/**
 * Metadata with every file's size as it is now.
 *
 * @param array  $metadata The attachment's metadata.
 * @param string $main     The main file's path.
 * @return array
 */
function burnish_true_sizes( $metadata, $main ) {
	clearstatcache();
	$metadata['filesize'] = wp_filesize( $main );
	foreach ( $metadata['sizes'] ?? array() as $name => $size ) {
		if ( ! empty( $size['file'] ) && is_file( dirname( $main ) . '/' . $size['file'] ) ) {
			$metadata['sizes'][ $name ]['filesize'] = wp_filesize( dirname( $main ) . '/' . $size['file'] );
		}
	}
	return $metadata;
}

/**
 * Remove the original, and whatever else was made on the way to the image, and give the image the original's name.
 *
 * The name matters later: copies made again from photo-scaled.png would be called photo-scaled-300x200.png, and the
 * addresses in posts would lead nowhere.
 *
 * @param int    $id       The attachment.
 * @param array  $metadata Its metadata.
 * @param string $uploaded The name of the file uploaded.
 * @return array
 */
function burnish_remove_originals( $id, $metadata, $uploaded ) {
	$main   = get_attached_file( $id );
	$folder = dirname( $main ) . '/';
	if ( ! is_file( $main ) || ! wp_getimagesize( $main ) ) {
		return $metadata;
	}
	$in_use = burnish_files( $metadata, $main );
	// The last is the HEIC WordPress keeps when the browser made a JPEG of it.
	$spare = array_filter(
		array_unique( array( $uploaded, basename( $metadata['original_image'] ?? '' ), basename( $metadata['source_image'] ?? '' ) ) ),
		static function ( $name ) use ( $folder, $in_use ) {
			return '' !== $name && ! in_array( $name, $in_use, true ) && is_file( $folder . $name );
		}
	);
	foreach ( $spare as $name ) {
		if ( ! burnish_may_remove( $folder . $name ) ) {
			return $metadata;
		}
	}
	foreach ( $spare as $name ) {
		wp_delete_file( $folder . $name );
	}
	unset( $metadata['original_image'], $metadata['source_image'] );

	$name = pathinfo( $uploaded, PATHINFO_FILENAME ) . '.' . pathinfo( $main, PATHINFO_EXTENSION );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- within the uploads folder, in one step.
	if ( basename( $main ) !== $name && ! file_exists( $folder . $name ) && ! in_array( basename( $main ), array_slice( $in_use, 1 ), true ) && rename( $main, $folder . $name ) ) {
		update_attached_file( $id, $folder . $name );
		$metadata['file'] = _wp_relative_upload_path( $folder . $name );
	}
	return $metadata;
}

/**
 * Keep the file uploaded as the original, where WordPress holds one it made on the way to be that.
 *
 * @param array  $metadata The attachment's metadata.
 * @param string $main     The main file's path.
 * @param string $uploaded The name of the file uploaded.
 * @return array
 */
function burnish_keep_upload( $metadata, $main, $uploaded ) {
	$folder = dirname( $main ) . '/';
	$held   = basename( $metadata['original_image'] ?? '' );
	if ( '' === $held || $held === $uploaded || basename( $main ) === $uploaded || ! is_file( $folder . $uploaded ) ) {
		return $metadata;
	}
	if ( ! in_array( $held, burnish_files( $metadata, $main ), true ) ) {
		wp_delete_file( $folder . $held );
	}
	$metadata['original_image'] = $uploaded;
	return $metadata;
}

/**
 * Whether an original may go. One that moves may not, as WordPress's scaled copy of it doesn't; nor may anything whose
 * kind isn't known, a GIF included.
 *
 * @param string $path The original.
 * @return bool
 */
function burnish_may_remove( $path ) {
	if ( in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), array( 'heic', 'heif' ), true ) ) {
		return true;
	}
	return '' !== Burnish_File::type( $path ) && ! Burnish_File::is_animated( $path );
}
