<?php
use PHPUnit\Framework\TestCase;

/** Uploads whose copies WordPress makes on the server, against a real WordPress. */
final class UploadTest extends TestCase {

	private string $dir;
	/** @var int[] */
	private array $uploaded = array();

	protected function setUp(): void {
		$this->dir = Fixtures::dir();
		array_map( 'unlink', glob( wp_upload_dir()['path'] . '/test-*' ) ); // Left by a run that was stopped.
		delete_option( 'burnish_settings' );
	}

	protected function tearDown(): void {
		$folder = wp_upload_dir()['path'];
		foreach ( $this->uploaded as $id ) {
			wp_delete_attachment( $id, true );
		}
		Fixtures::remove( $this->dir );
		delete_option( 'burnish_settings' );
		$this->assertSame( array(), glob( "$folder/.burnish-*" ), 'No temporary file is left.' );
		$this->assertSame( array(), glob( "$folder/test-*" ), 'Deleting an image deletes every file of it.' );
	}

	private function settings( array $changes ): void {
		update_option( 'burnish_settings', array_merge( burnish_default_settings(), $changes ) );
	}

	private function upload( string $path, ?string $name = null ): int {
		$copy = wp_tempnam();
		copy( $path, $copy );
		$id = media_handle_sideload(
			array(
				'name'     => $name ?? 'test-' . basename( $path ),
				'tmp_name' => $copy,
			)
		);
		$this->assertIsInt( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );
		$this->uploaded[] = $id;
		clearstatcache();
		return $id;
	}

	/** Every file of an image, by what WordPress calls it: full, original and each size. */
	private function files( int $id ): array {
		$meta  = wp_get_attachment_metadata( $id );
		$main  = get_attached_file( $id );
		$files = array( 'full' => $main );
		foreach ( $meta['sizes'] ?? array() as $name => $size ) {
			$files[ $name ] = dirname( $main ) . '/' . $size['file'];
		}
		if ( ! empty( $meta['original_image'] ) ) {
			$files['original'] = dirname( $main ) . '/' . $meta['original_image'];
		}
		return $files;
	}

	private function assert_metadata_is_true( int $id ): void {
		$meta = wp_get_attachment_metadata( $id );
		$main = get_attached_file( $id );
		$this->assertSame( $main, wp_upload_dir()['basedir'] . '/' . $meta['file'] );
		$this->assertSame( filesize( $main ), $meta['filesize'] );
		$this->assertSame( array( $meta['width'], $meta['height'] ), array_slice( getimagesize( $main ), 0, 2 ) );
		foreach ( $meta['sizes'] as $name => $size ) {
			$this->assertSame( filesize( dirname( $main ) . '/' . $size['file'] ), $size['filesize'], $name );
		}
	}

	public function test_a_large_png_and_every_copy_shrink(): void {
		$path = Fixtures::drawing_png( $this->dir, 3000, 2000 );
		$this->settings( array( 'enabled' => false ) );
		$without = $this->files( $this->upload( $path, 'test-without.png' ) );
		$this->settings( array() );
		$id   = $this->upload( $path, 'test-with.png' );
		$with = $this->files( $id );

		$this->assertSame( 2560, wp_get_attachment_metadata( $id )['width'] );
		$this->assertGreaterThan( 4, count( $with ) );
		foreach ( $with as $name => $file ) {
			$this->assertLessThan( filesize( $without[ $name ] ) * 0.7, filesize( $file ), $name );
		}
		$this->assert_metadata_is_true( $id );

		$record = burnish_record( $id );
		$this->assertSame( filesize( $path ), $record['before'] );
		$this->assertSame( filesize( $with['full'] ), $record['after'] );
		foreach ( $with as $file ) {
			$this->assertSame( sha1_file( $file ), $record['files'][ basename( $file ) ] );
		}
	}

	public function test_jpeg_copies_use_the_chosen_quality(): void {
		$this->settings( array( 'photo_quality' => 71 ) );
		foreach ( array( 3000, 1400 ) as $width ) {
			$id    = $this->upload( Fixtures::photo_jpeg( $this->dir, $width, 800 ) );
			$files = $this->files( $id );
			foreach ( array( 'full', 'large', 'thumbnail' ) as $name ) {
				$this->assertSame( 71, ( new Imagick( $files[ $name ] ) )->getImageCompressionQuality(), "$name of $width" );
			}
			$this->assert_metadata_is_true( $id );
		}
	}

	public function test_no_file_holds_a_location(): void {
		foreach ( array( 3000, 1000 ) as $width ) {
			$id    = $this->upload( Fixtures::photo_jpeg( $this->dir, $width, 700, 1, true ) );
			$files = $this->files( $id );
			$this->assertGreaterThan( 2, count( $files ) );
			foreach ( $files as $name => $file ) {
				$this->assertFalse( Fixtures::has_location( $file ), "$name of $width" );
			}
		}
	}

	public function test_a_sideways_photo_is_upright_in_every_size(): void {
		$id = $this->upload( Fixtures::photo_jpeg( $this->dir, 1200, 800, 6 ) );
		foreach ( array( 'full', 'large', 'medium' ) as $name ) {
			list( $width, $height ) = getimagesize( $this->files( $id )[ $name ] );
			$this->assertLessThan( $height, $width, $name );
		}
		$this->assert_metadata_is_true( $id );
	}

	public function test_the_original_goes_and_its_name_is_kept(): void {
		$id = $this->upload( Fixtures::drawing_png( $this->dir, 3000, 2000 ), 'test-in-place.png' );
		$this->assertSame( 'test-in-place.png', basename( get_attached_file( $id ) ) );
		$this->assertArrayNotHasKey( 'original_image', wp_get_attachment_metadata( $id ) );
		$this->assertSame( get_attached_file( $id ), wp_get_original_image_path( $id ) );
		$this->assertSame( 2560, getimagesize( get_attached_file( $id ) )[0] );
		$this->assertFileDoesNotExist( wp_upload_dir()['path'] . '/test-in-place-scaled.png' );
		$this->assert_metadata_is_true( $id );
	}

	public function test_the_original_stays_when_asked(): void {
		$this->settings( array( 'keep_original' => true ) );
		$path = Fixtures::drawing_png( $this->dir, 3000, 2000 );
		$id   = $this->upload( $path, 'test-kept.png' );
		$this->assertSame( 'test-kept-scaled.png', basename( get_attached_file( $id ) ) );
		$this->assertSame( sha1_file( $path ), sha1_file( wp_get_original_image_path( $id ) ) );
	}

	public function test_the_original_of_an_animated_image_stays(): void {
		$this->settings( array( 'max_size' => 100 ) );
		$path = Fixtures::animated_png( $this->dir, 200 );
		$id   = $this->upload( $path );
		$this->assertNotSame( get_attached_file( $id ), wp_get_original_image_path( $id ) );
		$this->assertSame( sha1_file( $path ), sha1_file( wp_get_original_image_path( $id ) ) );
	}

	public function test_no_largest_size(): void {
		$this->settings( array( 'max_size' => 0 ) );
		$id = $this->upload( Fixtures::drawing_png( $this->dir, 3000, 2000 ) );
		$this->assertSame( 3000, getimagesize( get_attached_file( $id ) )[0] );
	}

	public function test_webp_when_asked(): void {
		$this->settings( array( 'webp' => true ) );
		foreach ( array( 3000, 900 ) as $width ) {
			$id = $this->upload( Fixtures::drawing_png( $this->dir, $width, 600 ), "test-webp-$width.png" );
			$this->assertSame( "test-webp-$width.webp", basename( get_attached_file( $id ) ) );
			foreach ( $this->files( $id ) as $name => $file ) {
				$this->assertSame( 'webp', Burnish_File::type( $file ), $name );
			}
			$this->assertFileDoesNotExist( wp_upload_dir()['path'] . "/test-webp-$width.png" );
			$this->assert_metadata_is_true( $id );
		}
	}

	public function test_an_animated_image_is_not_made_webp(): void {
		$this->settings( array( 'webp' => true ) );
		$path = Fixtures::animated_png( $this->dir );
		$this->assertSame( sha1_file( $path ), sha1_file( get_attached_file( $this->upload( $path ) ) ) );
	}

	public function test_nothing_changes_when_off(): void {
		$path = Fixtures::photo_jpeg( $this->dir, 3000, 1000 );
		$this->settings( array( 'enabled' => false ) );
		$off = $this->upload( $path, 'test-off.jpg' );

		$hooks = array( 'wp_editor_set_quality', 'big_image_size_threshold', 'image_editor_output_format', 'wp_generate_attachment_metadata' );
		$saved = array();
		foreach ( $hooks as $hook ) {
			$saved[ $hook ] = $GLOBALS['wp_filter'][ $hook ] ?? null;
			unset( $GLOBALS['wp_filter'][ $hook ] );
		}
		$gone                  = $this->upload( $path, 'test-gone.jpg' );
		$GLOBALS['wp_filter'] += array_filter( $saved );

		$this->assertSame( array_map( 'sha1_file', $this->files( $gone ) ), array_map( 'sha1_file', $this->files( $off ) ) );
		$this->assertNull( burnish_record( $off ) );
	}

	public function test_regenerating(): void {
		// 2:1, so that no size is rounded: from 2560x1707, WordPress makes 2048x1366 where 3000x2000 gave 2048x1365.
		$path   = Fixtures::drawing_png( $this->dir, 3000, 1500 );
		$id     = $this->upload( $path, 'test-again.png' );
		$main   = get_attached_file( $id );
		$files  = $this->files( $id );
		$before = array_map( 'sha1_file', $files );
		unlink( $files['medium'] );

		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $main ) );
		clearstatcache();

		// Posts link to these names.
		$this->assertSame( $files, $this->files( $id ) );
		$this->assertSame( $before['full'], sha1_file( $main ) );
		$record = burnish_record( $id );
		$this->assertSame( sha1_file( $files['medium'] ), $record['files'][ basename( $files['medium'] ) ] );
		$this->assertTrue( Burnish_File::has_palette( $files['medium'] ) );
		$this->assertSame( filesize( $path ), $record['before'] );
		$this->assert_metadata_is_true( $id );
	}

	/** An image from before Burnish: regenerating it changes no address, and its original stays. */
	public function test_regenerating_an_older_image_keeps_its_names(): void {
		foreach ( array( false, true ) as $webp ) {
			foreach ( array( 3000, 1400 ) as $width ) {
				$path = Fixtures::photo_jpeg( $this->dir, $width, $width / 2 );
				$this->settings( array( 'enabled' => false ) );
				$id       = $this->upload( $path, "test-older-$width.jpg" );
				$files    = $this->files( $id );
				$original = wp_get_original_image_path( $id );
				$this->settings( array( 'webp' => $webp ) );

				wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $original ) );
				$this->assertSame( $files, $this->files( $id ) );
				$this->assertSame( $original, wp_get_original_image_path( $id ) );
				if ( 3000 === $width ) {
					$this->assertSame( sha1_file( $path ), sha1_file( $original ) );
				}
				$this->assert_metadata_is_true( $id );
				wp_delete_attachment( array_pop( $this->uploaded ), true );
			}
		}
	}

	public function test_regenerating_after_the_button_or_after_keeping_the_original(): void {
		$this->settings( array( 'keep_original' => true ) );
		$kept = $this->upload( Fixtures::drawing_png( $this->dir, 3000, 1500 ), 'test-was-kept.png' );
		$this->settings( array( 'enabled' => false ) );
		$button = $this->upload( Fixtures::drawing_png( $this->dir, 3000, 1500 ), 'test-by-button.png' );
		burnish_optimize_existing( $button );
		$this->settings( array() );
		foreach ( array( $kept, $button ) as $id ) {
			$files = $this->files( $id );
			$this->assertArrayHasKey( 'original', $files );
			wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $files['original'] ) );
			$this->assertSame( $files, $this->files( $id ) );
		}
	}

	/** Chrome makes a JPEG of a HEIC, and WordPress keeps the HEIC beside it as source_image. */
	public function test_a_heic_kept_beside_its_jpeg_goes_too(): void {
		$id   = $this->upload( Fixtures::photo_jpeg( $this->dir, 1000, 700 ), 'test-heic.jpg' );
		$main = get_attached_file( $id );
		$heic = dirname( $main ) . '/test-heic.heic';
		file_put_contents( $heic, 'stands in for a HEIC: only its name is asked' );
		$metadata = array_merge( wp_get_attachment_metadata( $id ), array( 'source_image' => 'test-heic.heic' ) );
		$metadata = burnish_process( $id, $metadata, 'upload' );
		$this->assertFileDoesNotExist( $heic );
		$this->assertArrayNotHasKey( 'source_image', $metadata );
		$this->assertFileExists( $main );
	}

	/** An upload as it stands when WordPress is asked to finish it: the original, its scaled copy, nothing done yet. */
	private function unfinished( string $name ): array {
		$this->settings( array( 'enabled' => false ) );
		$id = $this->upload( Fixtures::drawing_png( $this->dir, 3000, 1500 ), $name );
		$this->settings( array() );
		burnish_remember_upload( $id );
		update_post_meta( $id, '_burnish_upload', $name );
		return array( $id, wp_get_attachment_metadata( $id ) );
	}

	public function test_an_upload_finished_twice_at_once_keeps_its_image(): void {
		list( $id, $metadata ) = $this->unfinished( 'test-twice.png' );
		$inside                = false;
		$second                = function ( $path ) use ( &$inside, $id, $metadata ) {
			if ( ! $inside ) {
				// The other request does all its work between this one's checks and its delete.
				$inside = true;
				wp_update_attachment_metadata( $id, burnish_filter_metadata( $metadata, $id ) );
			}
			return $path;
		};
		add_filter( 'wp_delete_file', $second );
		wp_update_attachment_metadata( $id, burnish_filter_metadata( $metadata, $id ) );
		remove_filter( 'wp_delete_file', $second );
		$this->assertTrue( $inside );
		$this->assertFileExists( get_attached_file( $id ) );
		$this->assert_metadata_is_true( $id );
	}

	public function test_an_upload_finished_again_still_names_its_image(): void {
		list( $id, $metadata ) = $this->unfinished( 'test-replayed.png' );
		for ( $i = 0; $i < 2; $i++ ) {
			wp_update_attachment_metadata( $id, burnish_filter_metadata( $metadata, $id ) );
			$this->assertSame( 'test-replayed.png', basename( get_attached_file( $id ) ) );
			$this->assertArrayNotHasKey( 'original_image', wp_get_attachment_metadata( $id ) );
			$this->assert_metadata_is_true( $id );
		}
	}

	public function test_without_pngquant_a_png_is_still_to_do(): void {
		add_filter( 'burnish_pngquant_path', '__return_empty_string' );
		$png  = $this->upload( Fixtures::drawing_png( $this->dir, 900, 600 ) );
		$jpeg = $this->upload( Fixtures::photo_jpeg( $this->dir, 900, 600 ) );
		$this->assertNull( burnish_record( $png ) );
		$this->assertNotNull( burnish_record( $jpeg ) );
		// Nor can the button do it, so it isn't offered.
		$this->assertNotContains( $png, burnish_pending_ids() );
		$answer = burnish_optimize_existing( $png );
		$this->assertSame( 'no-pngquant', $answer['status'] );
		$this->assertNull( burnish_record( $png ) );
		remove_filter( 'burnish_pngquant_path', '__return_empty_string' );

		$this->assertContains( $png, burnish_pending_ids() );
		$this->assertSame( 'optimized', burnish_optimize_existing( $png )['status'] );
	}

	public function test_a_png_pngquant_failed_on_is_tried_again(): void {
		$fail = static fn() => '/bin/false';
		add_filter( 'burnish_pngquant_path', $fail );
		$id = $this->upload( Fixtures::drawing_png( $this->dir, 900, 600 ) );
		remove_filter( 'burnish_pngquant_path', $fail );
		$main = get_attached_file( $id );
		$this->assertArrayNotHasKey( basename( $main ), burnish_record( $id )['files'] );
		burnish_process( $id, wp_get_attachment_metadata( $id ), 'again' );
		$this->assertTrue( Burnish_File::has_palette( $main ) );
	}

	public function test_a_broken_png_uploads_as_it_would_without_burnish(): void {
		$whole = file_get_contents( Fixtures::drawing_png( $this->dir ) );
		file_put_contents( "$this->dir/broken.png", substr( $whole, 0, intdiv( strlen( $whole ), 2 ) ) );
		$this->settings( array( 'enabled' => false ) );
		$off = wp_get_attachment_metadata( $this->upload( "$this->dir/broken.png", 'test-broken-off.png' ) );
		$this->settings( array() );
		$id = $this->upload( "$this->dir/broken.png", 'test-broken-on.png' );
		$on = wp_get_attachment_metadata( $id );
		$this->assertSame( array( $off['width'], $off['height'], array_keys( $off['sizes'] ) ), array( $on['width'], $on['height'], array_keys( $on['sizes'] ) ) );
		$this->assertFileExists( get_attached_file( $id ) );
	}

	public function test_other_attachments_are_not_touched(): void {
		file_put_contents( "$this->dir/notes.txt", str_repeat( 'Some words. ', 50 ) );
		$id = $this->upload( "$this->dir/notes.txt" );
		$this->assertNull( burnish_record( $id ) );
		$this->assertSame( array( 'a' => 1 ), burnish_process( $id, array( 'a' => 1 ), 'upload' ) );
	}
}
