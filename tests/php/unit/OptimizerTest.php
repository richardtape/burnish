<?php
use PHPUnit\Framework\TestCase;

/** One file made smaller, or left as it was. Uses the real pngquant and Imagick. */
final class OptimizerTest extends TestCase {

	private string $dir;

	protected function setUp(): void {
		$this->dir = Fixtures::dir();
	}

	protected function tearDown(): void {
		$left = glob( "$this->dir/.burnish-*" );
		Fixtures::remove( $this->dir );
		$this->assertSame( array(), $left, 'No temporary file is left.' );
	}

	private function optimizer( string $pngquant = '/usr/bin/pngquant', int $timeout = 30 ): Burnish_Optimizer {
		return new Burnish_Optimizer( $pngquant, dirname( __DIR__, 3 ) . '/assets/sRGB-v2-micro.icc', $timeout );
	}

	/** Take out what Imagick writes into a file of its own accord, so that "unchanged" can mean every byte. */
	private function plain( string $path ): string {
		file_put_contents( $path, Burnish_File::stripped( file_get_contents( $path ) ) );
		return $path;
	}

	private function assert_unchanged( string $path, ?Burnish_Optimizer $optimizer = null, string $status = 'kept' ): void {
		$before = file_get_contents( $path );
		$got    = ( $optimizer ?? $this->optimizer() )->optimize( $path, 80, 85, false );
		$this->assertSame( $status, $got['status'], $got['reason'] );
		$this->assertTrue( file_get_contents( $path ) === $before, basename( $path ) . ' is unchanged.' );
		$this->assertSame( strlen( $before ), $got['before'] );
		$this->assertSame( strlen( $before ), $got['after'] );
	}

	public function test_a_truecolour_png_shrinks_by_half_or_more(): void {
		$path = Fixtures::drawing_png( $this->dir );
		$got  = $this->optimizer()->optimize( $path, 80, 85, false );
		clearstatcache();
		$this->assertSame( 'optimized', $got['status'], $got['reason'] );
		$this->assertSame( filesize( $path ), $got['after'] );
		$this->assertLessThan( $got['before'] / 2, $got['after'] );
		$this->assertSame( array( 1200, 800, IMAGETYPE_PNG ), array_slice( getimagesize( $path ), 0, 3 ) );
	}

	public function test_the_file_keeps_its_permissions(): void {
		$path = Fixtures::drawing_png( $this->dir, 300, 200 );
		chmod( $path, 0664 );
		$this->optimizer()->optimize( $path, 80, 85, false );
		clearstatcache();
		$this->assertSame( 0664, fileperms( $path ) & 0777 );
	}

	public function test_display_p3_colours_are_converted_not_dropped(): void {
		// rgb(200,60,40) in Display P3 is rgb(217,42,23) in sRGB.
		$path = Fixtures::p3_png( $this->dir, 'rgb(200,60,40)' );
		$got  = $this->optimizer()->optimize( $path, 80, 85, false );
		$this->assertSame( 'optimized', $got['status'], $got['reason'] );
		$this->assertFalse( Burnish_File::has_profile( $path ) );
		$color = ( new Imagick( $path ) )->getImagePixelColor( 5, 5 )->getColor();
		$this->assertEqualsWithDelta( 217, $color['r'], 6 );
		$this->assertEqualsWithDelta( 42, $color['g'], 6 );
		$this->assertEqualsWithDelta( 23, $color['b'], 6 );
	}

	public function test_a_profile_that_cannot_be_converted_leaves_the_file(): void {
		$path      = $this->plain( Fixtures::p3_png( $this->dir, 'red' ) );
		$optimizer = new Burnish_Optimizer( '/usr/bin/pngquant', '/not/there.icc' );
		$this->assert_unchanged( $path, $optimizer );
	}

	public function test_soft_transparency_survives(): void {
		$path = Fixtures::soft_png( $this->dir );
		$got  = $this->optimizer()->optimize( $path, 80, 85, false );
		$this->assertSame( 'optimized', $got['status'], $got['reason'] );
		$image = new Imagick( $path );
		foreach ( array( 50 => 0.0, 150 => 0.5, 250 => 1.0 ) as $x => $alpha ) {
			$this->assertEqualsWithDelta( $alpha, $image->getImagePixelColor( $x, 50 )->getColorValue( Imagick::COLOR_ALPHA ), 0.05 );
		}
	}

	public function test_an_animated_png_is_unchanged(): void {
		$this->assert_unchanged( Fixtures::animated_png( $this->dir ) );
	}

	public function test_a_noisy_png_below_the_floor_is_unchanged(): void {
		$this->assert_unchanged( $this->plain( Fixtures::noisy_png( $this->dir ) ) );
	}

	public function test_a_palette_png_that_would_save_little_is_unchanged(): void {
		// pngquant's own output, at the quality it would be given again.
		$path = Fixtures::palette_png( $this->dir );
		$this->optimizer()->optimize( $path, 80, 85, false );
		$this->assertTrue( Burnish_File::has_palette( $path ) );
		$this->assert_unchanged( $path );
	}

	public function test_a_jpeg_is_re_encoded_when_asked_and_not_otherwise(): void {
		$path = Fixtures::photo_jpeg( $this->dir, 900, 600 );
		$copy = "$this->dir/copy.jpg";
		copy( $path, $copy );

		$this->optimizer()->optimize( $path, 80, 85, false );
		$this->assertSame( 0.0, Fixtures::pixels_changed( $copy, $path ) );

		$got = $this->optimizer()->optimize( $path, 80, 85, true );
		$this->assertSame( 'optimized', $got['status'], $got['reason'] );
		$this->assertLessThan( $got['before'] * 0.9, $got['after'] );
		$image = new Imagick( $path );
		$this->assertSame( 80, $image->getImageCompressionQuality() );
		$this->assertContains( 'icc', $image->getImageProfiles( '*', false ) );
	}

	public function test_a_jpeg_that_would_save_under_ten_percent_keeps_its_pixels(): void {
		$path = Fixtures::photo_jpeg( $this->dir, 900, 600, 1, true, 80 );
		$copy = "$this->dir/copy.jpg";
		copy( $path, $copy );
		$got = $this->optimizer()->optimize( $path, 80, 85, true );
		$this->assertSame( 'optimized', $got['status'], $got['reason'] );
		$this->assertSame( 0.0, Fixtures::pixels_changed( $copy, $path ) );
		$this->assertFalse( Fixtures::has_location( $path ) );
	}

	public function test_a_sideways_jpeg_is_turned_upright(): void {
		$path = Fixtures::photo_jpeg( $this->dir, 60, 40, 6 );
		$got  = $this->optimizer()->optimize( $path, 80, 85, false );
		$this->assertSame( 'optimized', $got['status'], $got['reason'] );
		$this->assertSame( array( 40, 60 ), array_slice( getimagesize( $path ), 0, 2 ) );
		$this->assertSame( 1, Burnish_File::orientation( $path ) );
		$this->assertFalse( Fixtures::has_location( $path ) );
	}

	public function test_an_animated_image_loses_its_location_and_keeps_moving(): void {
		$path  = Fixtures::animated_png( $this->dir );
		$exif  = file_get_contents( Fixtures::png_with_metadata( $this->dir ) );
		$at    = strpos( $exif, 'eXIf' ) - 4;
		$chunk = substr( $exif, $at, 12 + unpack( 'N', $exif, $at )[1] );
		$bytes = file_get_contents( $path );
		file_put_contents( $path, substr( $bytes, 0, 33 ) . $chunk . substr( $bytes, 33 ) );
		$this->assertTrue( Fixtures::has_location( $path ) );
		$this->optimizer()->optimize( $path, 80, 85, false );
		$this->assertSame( $bytes, file_get_contents( $path ) );
	}

	public function test_broken_and_misnamed_files(): void {
		$whole = file_get_contents( Fixtures::drawing_png( $this->dir ) );
		file_put_contents( "$this->dir/broken.png", substr( $whole, 0, intdiv( strlen( $whole ), 2 ) ) );
		$got = $this->optimizer()->optimize( "$this->dir/broken.png", 80, 85, false );
		$this->assertNotSame( 'optimized', $got['status'] );
		$this->assertSame( intdiv( strlen( $whole ), 2 ), strlen( file_get_contents( "$this->dir/broken.png" ) ) );

		file_put_contents( "$this->dir/text.png", 'not an image' );
		$this->assert_unchanged( "$this->dir/text.png" );

		$got = $this->optimizer()->optimize( "$this->dir/not-there.png", 80, 85, false );
		$this->assertSame( array( 'failed', 0, 0 ), array( $got['status'], $got['before'], $got['after'] ) );

		// A JPEG called .png: were it given to this pngquant, the second's limit would be reached and it would fail.
		$path = Fixtures::photo_jpeg( $this->dir, 300, 200, 1, true, 96, 'really-a-jpeg.png' );
		$got  = $this->optimizer( $this->slow(), 1 )->optimize( $path, 80, 85, true );
		$this->assertSame( 'optimized', $got['status'], $got['reason'] );
		$this->assertSame( 'jpeg', Burnish_File::type( $path ) );
	}

	private function slow(): string {
		return dirname( __DIR__, 2 ) . '/fixtures/slow-pngquant.sh';
	}

	public function test_pngquant_missing_failing_or_slow_leaves_the_file(): void {
		$path = $this->plain( Fixtures::drawing_png( $this->dir, 300, 200 ) );
		$this->assert_unchanged( $path, $this->optimizer( '' ) );
		$this->assert_unchanged( $path, $this->optimizer( '/not/there' ), 'failed' );
		$this->assert_unchanged( $path, $this->optimizer( '/bin/false' ), 'failed' );
		$this->assert_unchanged( $path, $this->optimizer( '/bin/true' ), 'failed' ); // It says it worked, and wrote nothing.
		$from = microtime( true );
		$this->assert_unchanged( $path, $this->optimizer( $this->slow(), 1 ), 'failed' );
		$this->assertLessThan( 3, microtime( true ) - $from );
	}

	public function test_a_name_with_spaces_and_shell_characters(): void {
		$path = Fixtures::drawing_png( $this->dir, 300, 200, '-a $(touch x) \'b\'.png' );
		$this->assertSame( 'optimized', $this->optimizer()->optimize( $path, 80, 85, false )['status'] );
		$this->assertFileDoesNotExist( "$this->dir/x" );
	}

	public function test_pngquant_version(): void {
		$this->assertMatchesRegularExpression( '/^\d+\.\d+/', $this->optimizer()->pngquant_version() );
		$this->assertSame( '', $this->optimizer( '' )->pngquant_version() );
		$this->assertSame( '', $this->optimizer( '/bin/false' )->pngquant_version() );
	}
}
