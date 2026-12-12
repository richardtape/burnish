<?php
/** The images the tests use, made when asked for, in a folder the test gives. Each method gives back the path. */
final class Fixtures {

	/** A new, empty folder. */
	public static function dir(): string {
		$dir = sys_get_temp_dir() . '/burnish-' . bin2hex( random_bytes( 6 ) );
		mkdir( $dir );
		return $dir;
	}

	/** Remove a folder made by dir(), and what is in it. */
	public static function remove( string $dir ): void {
		foreach ( array_diff( scandir( $dir ), array( '.', '..' ) ) as $name ) {
			unlink( "$dir/$name" );
		}
		rmdir( $dir );
	}

	/** Something like a screenshot: smooth edges, text-like bars and a soft gradient. */
	private static function drawing( int $width, int $height, string $background = 'white' ): Imagick {
		$image = new Imagick();
		$image->newPseudoImage( $width, $height, 'gradient:#f4f4ff-#d8e8f0' );
		$draw = new ImagickDraw();
		mt_srand( 7 );
		for ( $i = 0; $i < 60; $i++ ) {
			$draw->setFillColor( sprintf( 'rgb(%d,%d,%d)', mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 255 ) ) );
			$x = mt_rand( 0, $width );
			$y = mt_rand( 0, $height );
			$draw->circle( $x, $y, $x + mt_rand( 5, (int) ( $height / 8 ) ), $y );
		}
		$image->drawImage( $draw );
		$image->setImageDepth( 8 );
		return $image;
	}

	public static function drawing_png( string $dir, int $width = 1200, int $height = 800, string $name = 'drawing.png' ): string {
		$image = self::drawing( $width, $height );
		$image->writeImage( "png24:$dir/$name" );
		return "$dir/$name";
	}

	public static function palette_png( string $dir ): string {
		$image = self::drawing( 600, 400 );
		$image->quantizeImage( 64, Imagick::COLORSPACE_SRGB, 0, false, false );
		$image->writeImage( "png8:$dir/palette.png" );
		return "$dir/palette.png";
	}

	/** One flat colour, its numbers meant in Display P3. */
	public static function p3_png( string $dir, string $color ): string {
		$image = new Imagick();
		$image->newImage( 50, 50, $color );
		$image->profileImage( 'icc', file_get_contents( dirname( __DIR__ ) . '/fixtures/DisplayP3-v2-micro.icc' ) );
		$image->writeImage( "png24:$dir/p3.png" );
		return "$dir/p3.png";
	}

	/** Left third clear, middle third half clear, right third solid. */
	public static function soft_png( string $dir ): string {
		$image = new Imagick();
		$image->newImage( 300, 100, 'transparent' );
		$draw = new ImagickDraw();
		$draw->setFillColor( 'rgba(20,60,200,0.5)' );
		$draw->rectangle( 100, 0, 199, 99 );
		$draw->setFillColor( 'rgba(20,60,200,1)' );
		$draw->rectangle( 200, 0, 299, 99 );
		$image->drawImage( $draw );
		$image->writeImage( "png32:$dir/soft.png" );
		return "$dir/soft.png";
	}

	/** So many colours that 256 cannot stand for them. */
	public static function noisy_png( string $dir ): string {
		mt_srand( 3 );
		$bytes = '';
		for ( $i = 0; $i < 400 * 300 * 3; $i++ ) {
			$bytes .= chr( mt_rand( 0, 255 ) );
		}
		$image = new Imagick();
		$image->setSize( 400, 300 );
		$image->setOption( 'depth', '8' );
		$image->readImageBlob( "P6\n400 300\n255\n" . $bytes );
		$image->writeImage( "png24:$dir/noisy.png" );
		return "$dir/noisy.png";
	}

	/** Two frames, red then blue. */
	public static function animated_png( string $dir, int $size = 64 ): string {
		$frame = static fn( string $pixel ): string => gzcompress( str_repeat( "\0" . str_repeat( $pixel, $size ), $size ) );
		$fctl  = static fn( int $n ): string => self::png_chunk( 'fcTL', pack( 'NNNNNnnCC', $n, $size, $size, 0, 0, 1, 2, 0, 0 ) );
		$bytes = "\x89PNG\r\n\x1a\n" . self::png_chunk( 'IHDR', pack( 'NNCCCCC', $size, $size, 8, 2, 0, 0, 0 ) )
			. self::png_chunk( 'acTL', pack( 'NN', 2, 0 ) )
			. $fctl( 0 ) . self::png_chunk( 'IDAT', $frame( "\xff\0\0" ) )
			. $fctl( 1 ) . self::png_chunk( 'fdAT', pack( 'N', 2 ) . $frame( "\0\0\xff" ) )
			. self::png_chunk( 'IEND', '' );
		file_put_contents( "$dir/animated.png", $bytes );
		return "$dir/animated.png";
	}

	/** A PNG with a location and some text in it. */
	public static function png_with_metadata( string $dir ): string {
		$path  = self::drawing_png( $dir, 300, 200, 'metadata.png' );
		$bytes = file_get_contents( $path );
		$at    = 33; // Past the signature and IHDR.
		$extra = self::png_chunk( 'eXIf', self::exif( 1, true ) ) . self::png_chunk( 'tEXt', "Comment\0hello" )
			. self::png_chunk( 'iTXt', "XML:com.adobe.xmp\0\0\0\0\0<x/>" );
		file_put_contents( $path, substr( $bytes, 0, $at ) . $extra . substr( $bytes, $at ) );
		return $path;
	}

	private static function png_chunk( string $type, string $data ): string {
		return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
	}

	/**
	 * A photo-like JPEG with a colour profile, EXIF (an orientation, a location if asked) and a comment.
	 */
	public static function photo_jpeg( string $dir, int $width, int $height, int $orientation = 1, bool $gps = true, int $quality = 96, string $name = 'photo.jpg' ): string {
		$image = self::drawing( $width, $height );
		$image->blurImage( 2, 1 );
		mt_srand( 5 );
		$image->addNoiseImage( Imagick::NOISE_GAUSSIAN );
		$image->profileImage( 'icc', file_get_contents( dirname( __DIR__, 2 ) . '/assets/sRGB-v2-micro.icc' ) );
		$image->setImageCompressionQuality( $quality );
		$image->setImageFormat( 'jpeg' );
		$bytes   = $image->getImageBlob();
		$segment = static fn( int $marker, string $data ): string => "\xff" . chr( $marker ) . pack( 'n', strlen( $data ) + 2 ) . $data;
		$bytes   = "\xff\xd8" . $segment( 0xE1, "Exif\0\0" . self::exif( $orientation, $gps ) ) . $segment( 0xFE, 'a comment' ) . substr( $bytes, 2 );
		file_put_contents( "$dir/$name", $bytes );
		return "$dir/$name";
	}

	public static function webp( string $dir, bool $exif ): string {
		$image = self::drawing( 300, 200 );
		$image->setImageFormat( 'webp' );
		$bytes = $image->getImageBlob();
		if ( $exif ) {
			// The simple file wrapped in the extended one, with an EXIF chunk after the picture.
			$u24     = static fn( int $n ): string => substr( pack( 'V', $n ), 0, 3 );
			$data    = self::exif( 1, true );
			$picture = substr( $bytes, 12 );
			if ( 'VP8X' === substr( $picture, 0, 4 ) ) {
				$picture = substr( $picture, 18 );
			}
			$body  = 'VP8X' . pack( 'V', 10 ) . "\x08\0\0\0" . $u24( 299 ) . $u24( 199 ) . $picture
				. 'EXIF' . pack( 'V', strlen( $data ) ) . $data . ( strlen( $data ) % 2 ? "\0" : '' );
			$bytes = 'RIFF' . pack( 'V', strlen( $body ) + 4 ) . 'WEBP' . $body;
		}
		file_put_contents( "$dir/picture.webp", $bytes );
		return "$dir/picture.webp";
	}

	public static function animated_webp( string $dir ): string {
		$all = new Imagick();
		foreach ( array( 'red', 'blue' ) as $color ) {
			$frame = new Imagick();
			$frame->newImage( 64, 64, $color );
			$frame->setImageFormat( 'webp' );
			$frame->setImageDelay( 50 );
			$all->addImage( $frame );
		}
		$all->writeImages( "webp:$dir/animated.webp", true );
		return "$dir/animated.webp";
	}

	/** EXIF's TIFF block, big-endian: an orientation, and 49 degrees north, 123 degrees west if asked. */
	private static function exif( int $orientation, bool $gps ): string {
		$entry = static fn( int $tag, int $type, int $count, string $value ): string => pack( 'nnN', $tag, $type, $count ) . str_pad( $value, 4, "\0" );
		$ifd0  = array( $entry( 0x0112, 3, 1, pack( 'n', $orientation ) ) );
		$after = 8 + 2 + 12 * ( $gps ? 2 : 1 ) + 4;
		if ( ! $gps ) {
			return 'MM' . pack( 'nN', 42, 8 ) . pack( 'n', 1 ) . $ifd0[0] . pack( 'N', 0 );
		}
		$ifd0[] = $entry( 0x8825, 4, 1, pack( 'N', $after ) );
		$values = $after + 2 + 12 * 4 + 4;
		$place  = pack( 'n', 4 )
			. $entry( 1, 2, 2, "N\0" ) . $entry( 2, 5, 3, pack( 'N', $values ) )
			. $entry( 3, 2, 2, "W\0" ) . $entry( 4, 5, 3, pack( 'N', $values + 24 ) )
			. pack( 'N', 0 )
			. pack( 'N6', 49, 1, 15, 1, 0, 1 ) . pack( 'N6', 123, 1, 6, 1, 0, 1 );
		return 'MM' . pack( 'nN', 42, 8 ) . pack( 'n', 2 ) . implode( '', $ifd0 ) . pack( 'N', 0 ) . $place;
	}

	/** Whether a file's bytes hold EXIF with a location: looked for as bytes, whatever the kind of file. */
	public static function has_location( string $path ): bool {
		$bytes = file_get_contents( $path );
		// The GPS pointer's entry: tag 0x8825, type 4, count 1, in either byte order.
		return str_contains( $bytes, "\x88\x25\0\x04\0\0\0\x01" ) || str_contains( $bytes, "\x25\x88\x04\0\x01\0\0\0" );
	}

	/** How many pixels differ between two images. */
	public static function pixels_changed( string $a, string $b ): float {
		$one = new Imagick( $a );
		$two = new Imagick( $b );
		return (float) $one->compareImages( $two, Imagick::METRIC_ABSOLUTEERRORMETRIC )[1];
	}
}
