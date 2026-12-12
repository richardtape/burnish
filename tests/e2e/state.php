<?php
/**
 * What the browser specs ask of the throwaway WordPress, through `wp eval-file`: one line of JSON out.
 *
 *   reset SETTINGS-JSON   delete every attachment and post, and store these settings over the defaults
 *   images                every image: its files, as they are on disk, and Burnish's record
 *   version               WordPress's version
 *   lose ID               remove an image's main file, and nothing else
 *                         (strays: files on disk no image names; located: files on disk with a location)
 *   make NAME W H         an image of Fixtures.php's, as base64
 */
require_once dirname( __DIR__ ) . '/php/Fixtures.php';
$burnish_do = array_shift( $args );

if ( 'reset' === $burnish_do ) {
	foreach ( get_posts( array( 'post_type' => array( 'attachment', 'post' ), 'post_status' => 'any', 'numberposts' => -1 ) ) as $burnish_post ) {
		'attachment' === $burnish_post->post_type ? wp_delete_attachment( $burnish_post->ID, true ) : wp_delete_post( $burnish_post->ID, true );
	}
	$burnish_left = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( wp_upload_dir()['basedir'], FilesystemIterator::SKIP_DOTS ) );
	foreach ( $burnish_left as $burnish_file ) {
		$burnish_file->isFile() && unlink( $burnish_file->getPathname() );
	}
	update_option( 'burnish_settings', array_merge( burnish_default_settings(), json_decode( $args[0], true ) ) );
	echo '{}';
} elseif ( 'images' === $burnish_do ) {
	$burnish_out = array();
	foreach ( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC' ) ) as $burnish_post ) {
		$burnish_meta  = wp_get_attachment_metadata( $burnish_post->ID );
		$burnish_main  = get_attached_file( $burnish_post->ID );
		$burnish_files = array( 'full' => array( basename( $burnish_main ), $burnish_meta['filesize'] ?? 0 ) );
		foreach ( $burnish_meta['sizes'] ?? array() as $burnish_name => $burnish_size ) {
			$burnish_files[ $burnish_name ] = array( $burnish_size['file'], $burnish_size['filesize'] );
		}
		foreach ( $burnish_files as $burnish_name => list( $burnish_file, $burnish_said ) ) {
			$burnish_path                   = dirname( $burnish_main ) . '/' . $burnish_file;
			$burnish_files[ $burnish_name ] = array(
				'name'     => $burnish_file,
				'said'     => $burnish_said,
				'bytes'    => (int) filesize( $burnish_path ),
				'type'     => Burnish_File::type( $burnish_path ),
				'palette'  => Burnish_File::has_palette( $burnish_path ),
				'location' => Fixtures::has_location( $burnish_path ),
				'quality'  => ( new Imagick( $burnish_path ) )->getImageCompressionQuality(),
				'width'    => getimagesize( $burnish_path )[0],
			);
		}
		$burnish_out[] = array(
			'id'       => $burnish_post->ID,
			'files'    => $burnish_files,
			'original' => $burnish_meta['original_image'] ?? null,
			'record'   => burnish_record( $burnish_post->ID ),
		);
	}
	$burnish_all     = array();
	$burnish_located = array();
	$burnish_named   = array();
	foreach ( $burnish_out as $burnish_image ) {
		$burnish_named = array_merge( $burnish_named, array_column( $burnish_image['files'], 'name' ), array( $burnish_image['original'] ) );
	}
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( wp_upload_dir()['basedir'], FilesystemIterator::SKIP_DOTS ) ) as $burnish_file ) {
		$burnish_all[] = $burnish_file->getFilename();
		if ( Fixtures::has_location( $burnish_file->getPathname() ) ) {
			$burnish_located[] = $burnish_file->getFilename();
		}
	}
	echo wp_json_encode(
		array(
			'images'  => $burnish_out,
			'onDisk'  => $burnish_all,
			'strays'  => array_values( array_diff( $burnish_all, $burnish_named ) ),
			'located' => $burnish_located,
		)
	);
} elseif ( 'lose' === $burnish_do ) {
	unlink( get_attached_file( (int) $args[0] ) );
	echo '{}';
} elseif ( 'version' === $burnish_do ) {
	echo wp_json_encode( $GLOBALS['wp_version'] );
} elseif ( 'make' === $burnish_do ) {
	$burnish_dir = Fixtures::dir();
	$burnish_w   = (int) $args[1];
	$burnish_h   = (int) $args[2];
	$burnish_at  = 'drawing' === $args[0]
		? Fixtures::drawing_png( $burnish_dir, $burnish_w, $burnish_h )
		: Fixtures::photo_jpeg( $burnish_dir, $burnish_w, $burnish_h, 'sideways' === $args[0] ? 6 : 1 );
	echo wp_json_encode( base64_encode( file_get_contents( $burnish_at ) ) );
	Fixtures::remove( $burnish_dir );
}
