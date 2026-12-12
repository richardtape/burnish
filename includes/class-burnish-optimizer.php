<?php
/**
 * One image file, made smaller where it is, or left as it was.
 *
 * No WordPress functions, so that it is tested by itself.
 *
 * @package Burnish
 */

defined( 'ABSPATH' ) || exit;

/**
 * Optimizes one file at a time: PNGs with pngquant, JPEGs with Imagick, and the metadata out of both and of WebP.
 *
 * The file is replaced only by a whole image of the same kind and dimensions that is smaller. Whatever goes wrong, it
 * stays as it was, and nothing is thrown.
 */
final class Burnish_Optimizer {

	/** What a second lossy pass must save to be worth what it costs: the result at most this much of the file. */
	const WORTH_IT = 0.9;

	/**
	 * The pngquant to run, or ''.
	 *
	 * @var string
	 */
	private $pngquant;

	/**
	 * The sRGB profile's path.
	 *
	 * @var string
	 */
	private $srgb_profile;

	/**
	 * How many seconds pngquant may take.
	 *
	 * @var int
	 */
	private $timeout;

	/**
	 * The temporary files of the file being done.
	 *
	 * @var string[]
	 */
	private $temporary = array();

	/**
	 * Set up.
	 *
	 * @param string $pngquant     The pngquant to run, or '' for none: PNGs then only lose their metadata.
	 * @param string $srgb_profile The sRGB colour profile's path.
	 * @param int    $timeout      How many seconds pngquant may take.
	 */
	public function __construct( string $pngquant, string $srgb_profile, int $timeout = 30 ) {
		$this->pngquant     = $pngquant;
		$this->srgb_profile = $srgb_profile;
		$this->timeout      = $timeout;
	}

	/**
	 * Make a file smaller, where it is.
	 *
	 * @param string $path          The file.
	 * @param int    $photo_quality For a JPEG, 1 to 100.
	 * @param int    $png_quality   For a PNG, 1 to 100.
	 * @param bool   $encode_jpeg   Whether to encode a JPEG again. One that is not upright always is.
	 * @return array {
	 *     What happened.
	 *
	 *     @type string $status 'optimized' (the file changed, if only by losing its metadata), 'kept', or 'failed':
	 *                          worth trying again. What failed may still have lost its metadata.
	 *     @type int    $before The file's size before, in bytes.
	 *     @type int    $after  Its size now.
	 *     @type string $reason Why, when it was kept or failed: for a log, not for people.
	 * }
	 */
	public function optimize( string $path, int $photo_quality, int $png_quality, bool $encode_jpeg ): array {
		clearstatcache( true, $path );
		$before = is_file( $path ) ? (int) filesize( $path ) : 0;
		$result = array(
			'status' => 'failed',
			'before' => $before,
			'after'  => $before,
			'reason' => 'no such file',
		);
		if ( ! $before ) {
			return $result;
		}
		try {
			list( $result['status'], $result['reason'] ) = $this->replace( $path, $photo_quality, $png_quality, $encode_jpeg );
		} catch ( Throwable $error ) {
			$result['reason'] = $error->getMessage();
		} finally {
			foreach ( $this->temporary as $file ) {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
			$this->temporary = array();
		}
		clearstatcache( true, $path );
		$result['after'] = (int) filesize( $path );
		return $result;
	}

	/**
	 * The version pngquant says it is, or '' when it can't be run.
	 *
	 * @return string
	 */
	public function pngquant_version(): string {
		if ( '' === $this->pngquant || ! is_executable( $this->pngquant ) ) {
			return '';
		}
		list( $code, $output ) = $this->run( array( $this->pngquant, '--version' ) );
		return 0 === $code && preg_match( '/^\d+(\.\d+)+/', $output, $match ) ? $match[0] : '';
	}

	/**
	 * Choose what the file becomes, and put it in place.
	 *
	 * @param string $path          The file.
	 * @param int    $photo_quality For a JPEG.
	 * @param int    $png_quality   For a PNG.
	 * @param bool   $encode_jpeg   Whether to encode a JPEG again.
	 * @return string[] The status and the reason.
	 */
	private function replace( string $path, int $photo_quality, int $png_quality, bool $encode_jpeg ): array {
		$type = Burnish_File::type( $path );
		if ( '' === $type ) {
			return array( 'kept', 'not a JPEG, PNG or WebP' );
		}
		$status  = 'kept';
		$reason  = 'nothing to gain';
		$encoded = null;
		$turned  = 'jpeg' === $type && 1 !== Burnish_File::orientation( $path );
		$limit   = 1;

		if ( Burnish_File::is_animated( $path ) ) {
			$reason = 'animated';
		} elseif ( 'png' === $type ) {
			$limit                             = Burnish_File::has_palette( $path ) ? self::WORTH_IT : 1;
			list( $encoded, $status, $reason ) = $this->encode_png( $path, $png_quality );
		} elseif ( 'jpeg' === $type && ( $encode_jpeg || $turned ) ) {
			$limit   = self::WORTH_IT;
			$encoded = $this->encode_jpeg( $path, $photo_quality );
		}

		if ( null !== $encoded ) {
			$stripped = Burnish_File::stripped( (string) file_get_contents( $encoded ) );
			if ( null !== $stripped && ( $turned || strlen( $stripped ) < filesize( $path ) * $limit ) && $this->put( $path, $stripped, $turned ) ) {
				return array( 'optimized', '' );
			}
		}
		if ( $turned ) {
			// Its orientation is in the metadata: without it, the picture would lie on its side.
			return array( 'failed', 'could not be turned upright' );
		}

		$bytes    = (string) file_get_contents( $path );
		$stripped = Burnish_File::stripped( $bytes );
		if ( null === $stripped ) {
			return array( 'failed', 'could not be read to its end' );
		}
		if ( strlen( $stripped ) < strlen( $bytes ) && $this->put( $path, $stripped, false ) ) {
			return array( 'failed' === $status ? 'failed' : 'optimized', $reason );
		}
		return array( $status, $reason );
	}

	/**
	 * A PNG as pngquant makes it.
	 *
	 * @param string $path    The file.
	 * @param int    $quality The most to aim for, 1 to 100. Thirty less is the least to accept.
	 * @return array The new file's path or null; the status and the reason if it goes no further.
	 */
	private function encode_png( string $path, int $quality ): array {
		if ( '' === $this->pngquant ) {
			return array( null, 'kept', 'no pngquant' );
		}
		$source = $path;
		if ( Burnish_File::has_profile( $path ) ) {
			// pngquant drops the profile and leaves the numbers, which would change the colours.
			$source = $this->in_srgb( $path );
			if ( null === $source ) {
				return array( null, 'kept', 'its colours could not be converted' );
			}
		}
		$out          = $this->temporary_file( $path );
		list( $code ) = $this->run(
			array(
				$this->pngquant,
				'--quality=' . max( 0, $quality - 30 ) . '-' . $quality,
				'--speed',
				'3',
				'--strip',
				'--force',
				'--output',
				$out,
				'--',
				$source,
			)
		);
		if ( 98 === $code || 99 === $code ) {
			return array( null, 'kept', 'pngquant could not reach the quality asked for' );
		}
		if ( 0 !== $code || ! is_file( $out ) || 0 === filesize( $out ) ) {
			return array( null, 'failed', "pngquant ended with $code" );
		}
		return array( $out, 'kept', 'nothing to gain' );
	}

	/**
	 * A PNG with its colours in sRGB.
	 *
	 * @param string $path The file.
	 * @return string|null The new file's path.
	 */
	private function in_srgb( string $path ): ?string {
		if ( ! class_exists( 'Imagick' ) || ! is_file( $this->srgb_profile ) ) {
			return null;
		}
		try {
			$image = new Imagick( 'png:' . $path );
			$image->profileImage( 'icc', (string) file_get_contents( $this->srgb_profile ) );
			$image->removeImageProfile( 'icc' );
			$out = $this->temporary_file( $path );
			$image->writeImage( 'png32:' . $out );
			return $out;
		} catch ( ImagickException $error ) {
			return null;
		}
	}

	/**
	 * A JPEG, upright, at a quality.
	 *
	 * @param string $path    The file.
	 * @param int    $quality 1 to 100.
	 * @return string|null The new file's path.
	 */
	private function encode_jpeg( string $path, int $quality ): ?string {
		if ( ! class_exists( 'Imagick' ) ) {
			return null;
		}
		try {
			$image = new Imagick( 'jpeg:' . $path );
			$image->autoOrient();
			$image->setImageOrientation( Imagick::ORIENTATION_TOPLEFT );
			$image->setImageCompressionQuality( $quality );
			$image->setInterlaceScheme( Imagick::INTERLACE_PLANE );
			$out = $this->temporary_file( $path );
			$image->writeImage( 'jpeg:' . $out );
			return $out;
		} catch ( ImagickException $error ) {
			return null;
		}
	}

	/**
	 * Put new bytes in a file's place, if they are an image of the same kind and dimensions.
	 *
	 * @param string $path   The file.
	 * @param string $bytes  What it is to hold.
	 * @param bool   $turned Whether it was turned upright, which may swap its width and height.
	 * @return bool Whether it was done.
	 */
	private function put( string $path, string $bytes, bool $turned ): bool {
		$new = $this->temporary_file( $path );
		if ( file_put_contents( $new, $bytes ) !== strlen( $bytes ) ) {
			return false;
		}
		$was = getimagesize( $path );
		$is  = getimagesize( $new );
		if ( ! $was || ! $is || $was[2] !== $is[2] ) {
			return false;
		}
		$size = array( $was[0], $was[1] );
		if ( $turned && Burnish_File::orientation( $path ) >= 5 ) {
			$size = array_reverse( $size );
		}
		if ( array( $is[0], $is[1] ) !== $size ) {
			return false;
		}
		chmod( $new, fileperms( $path ) & 0777 );
		return rename( $new, $path );
	}

	/**
	 * A name for a temporary file beside another, removed when that one is done.
	 *
	 * @param string $path The file.
	 * @return string
	 */
	private function temporary_file( string $path ): string {
		$file              = dirname( $path ) . '/.burnish-' . bin2hex( random_bytes( 8 ) );
		$this->temporary[] = $file;
		return $file;
	}

	/**
	 * Run a program, with no shell, until it ends or its time is up.
	 *
	 * @param string[] $command The program and its arguments.
	 * @return array Its exit code (-1 when it couldn't be run or was stopped) and its standard output.
	 */
	private function run( array $command ): array {
		if ( ! function_exists( 'proc_open' ) || ! is_executable( $command[0] ) ) {
			return array( -1, '' );
		}
		$process = proc_open(
			$command,
			array(
				0 => array( 'file', '/dev/null', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'file', '/dev/null', 'w' ),
			),
			$pipes
		);
		if ( ! is_resource( $process ) ) {
			return array( -1, '' );
		}
		stream_set_blocking( $pipes[1], false );
		$until  = microtime( true ) + $this->timeout;
		$output = '';
		do {
			$state   = proc_get_status( $process );
			$output .= (string) stream_get_contents( $pipes[1] );
			if ( ! $state['running'] ) {
				break;
			}
			usleep( 10000 );
		} while ( microtime( true ) < $until );
		if ( $state['running'] ) {
			proc_terminate( $process, 9 );
		}
		fclose( $pipes[1] );
		proc_close( $process );
		return array( $state['running'] ? -1 : $state['exitcode'], $output );
	}
}
