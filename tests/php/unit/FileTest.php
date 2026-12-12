<?php
use PHPUnit\Framework\TestCase;

/** What Burnish reads from an image's bytes, and how it takes the metadata out of them. */
final class FileTest extends TestCase {

	private string $dir;

	protected function setUp(): void {
		$this->dir = Fixtures::dir();
	}

	protected function tearDown(): void {
		Fixtures::remove( $this->dir );
	}

	public function test_type_comes_from_the_bytes(): void {
		$this->assertSame( 'jpeg', Burnish_File::type( Fixtures::photo_jpeg( $this->dir, 60, 40, 1, true, 90, 'x.png' ) ) );
		$this->assertSame( 'png', Burnish_File::type( Fixtures::drawing_png( $this->dir, 60, 40 ) ) );
		$this->assertSame( 'webp', Burnish_File::type( Fixtures::webp( $this->dir, false ) ) );
		file_put_contents( "$this->dir/text.png", 'not an image' );
		$this->assertSame( '', Burnish_File::type( "$this->dir/text.png" ) );
		$this->assertSame( '', Burnish_File::type( "$this->dir/not-there.png" ) );
	}

	public function test_animated_png_and_webp_are_seen(): void {
		$this->assertTrue( Burnish_File::is_animated( Fixtures::animated_png( $this->dir ) ) );
		$this->assertTrue( Burnish_File::is_animated( Fixtures::animated_webp( $this->dir ) ) );
		$this->assertFalse( Burnish_File::is_animated( Fixtures::drawing_png( $this->dir, 60, 40 ) ) );
		$this->assertFalse( Burnish_File::is_animated( Fixtures::webp( $this->dir, true ) ) );
		$this->assertFalse( Burnish_File::is_animated( Fixtures::photo_jpeg( $this->dir, 60, 40 ) ) );
	}

	public function test_profile_and_palette_are_seen(): void {
		$p3      = Fixtures::p3_png( $this->dir, 'red' );
		$palette = Fixtures::palette_png( $this->dir );
		$this->assertTrue( Burnish_File::has_profile( $p3 ) );
		$this->assertFalse( Burnish_File::has_palette( $p3 ) );
		$this->assertTrue( Burnish_File::has_palette( $palette ) );
		$this->assertFalse( Burnish_File::has_profile( $palette ) );
	}

	public function test_orientation(): void {
		$this->assertSame( 6, Burnish_File::orientation( Fixtures::photo_jpeg( $this->dir, 60, 40, 6 ) ) );
		$this->assertSame( 1, Burnish_File::orientation( Fixtures::photo_jpeg( $this->dir, 60, 40, 1 ) ) );
		$this->assertSame( 1, Burnish_File::orientation( Fixtures::drawing_png( $this->dir, 60, 40 ) ) );
	}

	public function test_stripped_jpeg_has_no_location_and_the_same_pixels(): void {
		$path = Fixtures::photo_jpeg( $this->dir, 300, 200 );
		$this->assertArrayHasKey( 'GPSLatitude', exif_read_data( $path ) );
		$this->assertTrue( Fixtures::has_location( $path ) );

		$stripped = Burnish_File::stripped( file_get_contents( $path ) );
		file_put_contents( "$this->dir/out.jpg", $stripped );

		$this->assertArrayNotHasKey( 'GPSLatitude', exif_read_data( "$this->dir/out.jpg" ) );
		$this->assertFalse( Fixtures::has_location( "$this->dir/out.jpg" ) );
		$this->assertStringNotContainsString( 'a comment', $stripped );
		$this->assertSame( 0.0, Fixtures::pixels_changed( $path, "$this->dir/out.jpg" ) );
		$this->assertContains( 'icc', ( new Imagick( "$this->dir/out.jpg" ) )->getImageProfiles( '*', false ) );
	}

	public function test_stripped_png_has_no_location_and_the_same_pixels(): void {
		$path = Fixtures::png_with_metadata( $this->dir );
		$this->assertTrue( Fixtures::has_location( $path ) );
		$stripped = Burnish_File::stripped( file_get_contents( $path ) );
		file_put_contents( "$this->dir/out.png", $stripped );
		$this->assertFalse( Fixtures::has_location( "$this->dir/out.png" ) );
		foreach ( array( 'eXIf', 'tEXt', 'iTXt' ) as $chunk ) {
			$this->assertStringNotContainsString( $chunk, $stripped );
		}
		$this->assertSame( 0.0, Fixtures::pixels_changed( $path, "$this->dir/out.png" ) );
	}

	public function test_stripped_webp_has_no_location_and_the_same_pixels(): void {
		$path = Fixtures::webp( $this->dir, true );
		$this->assertTrue( Fixtures::has_location( $path ) );
		$stripped = Burnish_File::stripped( file_get_contents( $path ) );
		file_put_contents( "$this->dir/out.webp", $stripped );
		$this->assertFalse( Fixtures::has_location( "$this->dir/out.webp" ) );
		$this->assertStringNotContainsString( 'EXIF', $stripped );
		$this->assertSame( 0, ord( $stripped[20] ) & 0x0C, 'The flags for EXIF and XMP are cleared.' );
		$this->assertSame( strlen( $stripped ) - 8, unpack( 'V', substr( $stripped, 4, 4 ) )[1] );
		$this->assertSame( 0.0, Fixtures::pixels_changed( $path, "$this->dir/out.webp" ) );
	}

	public function test_an_image_with_nothing_to_strip_is_the_same_bytes(): void {
		foreach ( array( Fixtures::animated_png( $this->dir ), Fixtures::webp( $this->dir, false ) ) as $path ) {
			$this->assertSame( file_get_contents( $path ), Burnish_File::stripped( file_get_contents( $path ) ) );
		}
	}

	public function test_a_truncated_file_gives_null(): void {
		$jpeg = file_get_contents( Fixtures::photo_jpeg( $this->dir, 60, 40 ) );
		$png  = file_get_contents( Fixtures::drawing_png( $this->dir ) );
		$webp = file_get_contents( Fixtures::webp( $this->dir, true ) );
		$this->assertNull( Burnish_File::stripped( substr( $jpeg, 0, 100 ) ) );
		$this->assertNull( Burnish_File::stripped( substr( $png, 0, intdiv( strlen( $png ), 2 ) ) ) );
		$this->assertNull( Burnish_File::stripped( substr( $webp, 0, intdiv( strlen( $webp ), 2 ) ) ) );
		$this->assertNull( Burnish_File::stripped( 'not an image' ) );
		$this->assertNull( Burnish_File::stripped( '' ) );
	}
}
