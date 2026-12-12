<?php
use PHPUnit\Framework\TestCase;

/** The savings shown, and the images that were there before Burnish. */
final class LibraryTest extends TestCase {

	private string $dir;
	/** @var int[] */
	private array $uploaded = array();
	private int $author     = 0;

	protected function setUp(): void {
		$this->dir = Fixtures::dir();
		update_option( 'burnish_settings', array_merge( burnish_default_settings(), array( 'enabled' => false, 'webp' => true ) ) );
	}

	protected function tearDown(): void {
		foreach ( $this->uploaded as $id ) {
			wp_delete_attachment( $id, true );
		}
		if ( $this->author ) {
			wp_delete_user( $this->author );
		}
		wp_set_current_user( 0 );
		Fixtures::remove( $this->dir );
		delete_option( 'burnish_settings' );
	}

	private function upload( string $path ): int {
		$copy = wp_tempnam();
		copy( $path, $copy );
		$id = media_handle_sideload( array( 'name' => 'test-' . basename( $path ), 'tmp_name' => $copy ) );
		$this->assertIsInt( $id );
		$this->uploaded[] = $id;
		return $id;
	}

	private function ask( int $id ): WP_REST_Response {
		return rest_do_request( new WP_REST_Request( 'POST', "/burnish/v1/optimize/$id" ) );
	}

	/** Name => size, of every file of an image on disk. */
	private function on_disk( int $id ): array {
		clearstatcache();
		$sizes = array();
		foreach ( glob( dirname( get_attached_file( $id ) ) . '/test-*' ) as $file ) {
			$sizes[ basename( $file ) ] = filesize( $file );
		}
		return $sizes;
	}

	public function test_the_saving_reads_as_the_design_says(): void {
		$id = $this->upload( Fixtures::drawing_png( $this->dir, 200, 100 ) );
		$this->assertSame( '', burnish_saving_text( $id ) );
		$say = function ( int $before, int $after ) use ( $id ): string {
			update_post_meta( $id, '_burnish', array( 'before' => $before, 'after' => $after, 'files' => array() ) );
			return burnish_saving_text( $id );
		};
		$this->assertSame( '4.2 MB to 965 KB (78% smaller)', $say( 4404019, 988160 ) );
		$this->assertSame( 'Already small', $say( 1000, 1000 ) );
		$this->assertSame( 'Already small', $say( 1000, 1200 ) );
		$this->assertSame( 'Already small', $say( 1000, 999 ) );
		$this->assertSame( 'File missing', $say( 0, 0 ) );
	}

	public function test_library_mode_keeps_every_name(): void {
		wp_set_current_user( 1 );
		foreach ( array( Fixtures::drawing_png( $this->dir, 3000, 1500 ), Fixtures::photo_jpeg( $this->dir, 3000, 1000 ) ) as $path ) {
			$id       = $this->upload( $path );
			$before   = $this->on_disk( $id );
			$original = basename( wp_get_original_image_path( $id ) );
			$this->assertContains( $id, burnish_pending_ids() );

			$answer = $this->ask( $id );
			$this->assertSame( 200, $answer->get_status() );
			$after = $this->on_disk( $id );
			$this->assertSame( array_keys( $before ), array_keys( $after ) );
			$this->assertSame( $before[ $original ], $after[ $original ], 'The original is not touched.' );
			foreach ( array_diff_key( $after, array( $original => 1 ) ) as $name => $size ) {
				$this->assertLessThan( $before[ $name ], $size, $name );
			}
			$this->assertSame( 'optimized', $answer->get_data()['status'] );
			$this->assertSame( array_sum( $before ) - array_sum( $after ), $answer->get_data()['saved'] );
			$this->assertSame( burnish_saving_text( $id ), $answer->get_data()['text'] );
			$this->assertSame( $before[ basename( get_attached_file( $id ) ) ], burnish_record( $id )['before'] );
			$this->assertSame( filesize( get_attached_file( $id ) ), wp_get_attachment_metadata( $id )['filesize'] );
			$this->assertNotContains( $id, burnish_pending_ids() );
			wp_delete_attachment( array_pop( $this->uploaded ), true );
		}
	}

	public function test_a_missing_file_is_reported_and_not_offered_again(): void {
		wp_set_current_user( 1 );
		$id = $this->upload( Fixtures::drawing_png( $this->dir, 900, 600 ) );
		unlink( get_attached_file( $id ) );
		$answer = $this->ask( $id );
		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame( 'missing', $answer->get_data()['status'] );
		$this->assertSame( 0, $answer->get_data()['saved'] );
		$this->assertNotContains( $id, burnish_pending_ids() );
	}

	public function test_only_jpeg_and_png_are_offered(): void {
		$webp = $this->upload( Fixtures::webp( $this->dir, false ) );
		file_put_contents( "$this->dir/notes.txt", str_repeat( 'Some words. ', 50 ) );
		$text = $this->upload( "$this->dir/notes.txt" );
		$this->assertNotContains( $webp, burnish_pending_ids() );
		$this->assertNotContains( $text, burnish_pending_ids() );
		wp_set_current_user( 1 );
		$this->assertSame( 404, $this->ask( $text )->get_status() );
		$this->assertSame( 404, $this->ask( 99999999 )->get_status() );
	}

	public function test_the_route_needs_manage_options(): void {
		$id = $this->upload( Fixtures::drawing_png( $this->dir, 300, 200 ) );
		$this->assertSame( 401, $this->ask( $id )->get_status() );
		$this->author = wp_insert_user( array( 'user_login' => 'burnish-author', 'user_pass' => wp_generate_password(), 'role' => 'author' ) );
		wp_set_current_user( $this->author );
		$this->assertSame( 403, $this->ask( $id )->get_status() );
		$this->assertNull( burnish_record( $id ) );
	}
}
