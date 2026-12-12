<?php
/**
 * An image file's bytes: what kind it is, what is in it, and the same image without its metadata.
 *
 * No WordPress functions, so that it is tested by itself.
 *
 * @package Burnish
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads JPEG, PNG and WebP part by part, as their formats lay them out. The file's name is never asked.
 */
final class Burnish_File {

	const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

	/**
	 * What kind of image a file is.
	 *
	 * @param string $path The file.
	 * @return string 'jpeg', 'png', 'webp' or ''.
	 */
	public static function type( string $path ): string {
		return self::type_of( self::read( $path, 16 ) );
	}

	/**
	 * Whether an image moves.
	 *
	 * @param string $path The file.
	 * @return bool
	 */
	public static function is_animated( string $path ): bool {
		$bytes = self::read( $path );
		switch ( self::type_of( $bytes ) ) {
			case 'png':
				return in_array( 'acTL', self::png_header_chunks( $bytes ), true );
			case 'webp':
				foreach ( self::webp_chunks( $bytes ) ?? array() as list( $name ) ) {
					if ( 'ANIM' === $name || 'ANMF' === $name ) {
						return true;
					}
				}
		}
		return false;
	}

	/**
	 * Whether a PNG has a colour profile in it.
	 *
	 * @param string $path The file.
	 * @return bool
	 */
	public static function has_profile( string $path ): bool {
		$bytes = self::read( $path );
		return 'png' === self::type_of( $bytes ) && in_array( 'iCCP', self::png_header_chunks( $bytes ), true );
	}

	/**
	 * Whether a PNG already has a palette, as pngquant and TinyPNG leave one.
	 *
	 * @param string $path The file.
	 * @return bool
	 */
	public static function has_palette( string $path ): bool {
		$bytes = self::read( $path, 26 );
		return 'png' === self::type_of( $bytes ) && 26 === strlen( $bytes ) && 3 === ord( $bytes[25] );
	}

	/**
	 * The way up a JPEG says it is: EXIF's orientation, 1 to 8. 1, upright, when it doesn't say.
	 *
	 * @param string $path The file.
	 * @return int
	 */
	public static function orientation( string $path ): int {
		$bytes = self::read( $path );
		if ( 'jpeg' !== self::type_of( $bytes ) ) {
			return 1;
		}
		foreach ( self::jpeg_segments( $bytes ) ?? array() as list( $marker, $from, $length ) ) {
			if ( 0xE1 === $marker && "Exif\0\0" === substr( $bytes, $from + 4, 6 ) ) {
				return self::exif_orientation( substr( $bytes, $from + 10, $length - 10 ) );
			}
		}
		return 1;
	}

	/**
	 * The same image without its metadata: EXIF (which holds a photo's location), XMP, IPTC and comments. The picture
	 * is copied as it is, and the colour profile stays.
	 *
	 * @param string $bytes The whole file.
	 * @return string|null Null when the file can't be read to its end.
	 */
	public static function stripped( string $bytes ): ?string {
		switch ( self::type_of( $bytes ) ) {
			case 'jpeg':
				return self::stripped_jpeg( $bytes );
			case 'png':
				return self::stripped_png( $bytes );
			case 'webp':
				return self::stripped_webp( $bytes );
		}
		return null;
	}

	/**
	 * A file's first bytes, or all of them; '' when it can't be read.
	 *
	 * @param string   $path   The file.
	 * @param int|null $length How many bytes, or null for all.
	 * @return string
	 */
	private static function read( string $path, ?int $length = null ): string {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return '';
		}
		return (string) file_get_contents( $path, false, null, 0, $length );
	}

	/**
	 * What kind of image some bytes start.
	 *
	 * @param string $bytes The bytes.
	 * @return string
	 */
	private static function type_of( string $bytes ): string {
		if ( str_starts_with( $bytes, "\xff\xd8\xff" ) ) {
			return 'jpeg';
		}
		if ( str_starts_with( $bytes, self::PNG_SIGNATURE ) ) {
			return 'png';
		}
		if ( str_starts_with( $bytes, 'RIFF' ) && 'WEBP' === substr( $bytes, 8, 4 ) ) {
			return 'webp';
		}
		return '';
	}

	/**
	 * A JPEG's segments before its picture data: the marker, where it starts and its whole length. The last is the
	 * start of scan (0xDA), whose length is that of everything left.
	 *
	 * @param string $bytes The file.
	 * @return array[]|null Null when there is no picture data.
	 */
	private static function jpeg_segments( string $bytes ): ?array {
		$segments = array();
		$at       = 2;
		$end      = strlen( $bytes );
		while ( $at + 4 <= $end ) {
			if ( "\xff" !== $bytes[ $at ] ) {
				return null;
			}
			$marker = ord( $bytes[ $at + 1 ] );
			if ( 0xFF === $marker ) { // A fill byte.
				++$at;
				continue;
			}
			if ( 0xDA === $marker ) {
				$segments[] = array( $marker, $at, $end - $at );
				return $segments;
			}
			$length = 2 + unpack( 'n', $bytes, $at + 2 )[1];
			if ( $length < 4 || $at + $length > $end ) {
				return null;
			}
			$segments[] = array( $marker, $at, $length );
			$at        += $length;
		}
		return null;
	}

	/**
	 * A JPEG without APP1 (EXIF and XMP), APP13 (IPTC) and comments.
	 *
	 * @param string $bytes The file.
	 * @return string|null
	 */
	private static function stripped_jpeg( string $bytes ): ?string {
		$segments = self::jpeg_segments( $bytes );
		if ( null === $segments ) {
			return null;
		}
		$out = "\xff\xd8";
		foreach ( $segments as list( $marker, $from, $length ) ) {
			if ( ! in_array( $marker, array( 0xE1, 0xED, 0xFE ), true ) ) {
				$out .= substr( $bytes, $from, $length );
			}
		}
		return $out;
	}

	/**
	 * The orientation in EXIF's TIFF block.
	 *
	 * @param string $tiff The block.
	 * @return int
	 */
	private static function exif_orientation( string $tiff ): int {
		$order = substr( $tiff, 0, 2 );
		if ( strlen( $tiff ) < 10 || ( 'MM' !== $order && 'II' !== $order ) ) {
			return 1;
		}
		$short = 'MM' === $order ? 'n' : 'v';
		$long  = 'MM' === $order ? 'N' : 'V';
		$ifd   = unpack( $long, $tiff, 4 )[1];
		if ( $ifd + 2 > strlen( $tiff ) ) {
			return 1;
		}
		$count = unpack( $short, $tiff, $ifd )[1];
		for ( $i = 0; $i < $count; $i++ ) {
			$entry = $ifd + 2 + 12 * $i;
			if ( $entry + 12 > strlen( $tiff ) ) {
				return 1;
			}
			if ( 0x0112 === unpack( $short, $tiff, $entry )[1] ) {
				$value = unpack( $short, $tiff, $entry + 8 )[1];
				return $value >= 1 && $value <= 8 ? $value : 1;
			}
		}
		return 1;
	}

	/**
	 * The names of a PNG's chunks before its picture data.
	 *
	 * @param string $bytes The file.
	 * @return string[]
	 */
	private static function png_header_chunks( string $bytes ): array {
		$names = array();
		$at    = strlen( self::PNG_SIGNATURE );
		$end   = strlen( $bytes );
		while ( $at + 12 <= $end ) {
			$name = substr( $bytes, $at + 4, 4 );
			if ( 'IDAT' === $name ) {
				break;
			}
			$names[] = $name;
			$at     += 12 + unpack( 'N', $bytes, $at )[1];
		}
		return $names;
	}

	/**
	 * A PNG without eXIf and its text chunks (one of which holds XMP).
	 *
	 * @param string $bytes The file.
	 * @return string|null
	 */
	private static function stripped_png( string $bytes ): ?string {
		$out = self::PNG_SIGNATURE;
		$at  = strlen( self::PNG_SIGNATURE );
		$end = strlen( $bytes );
		while ( $at + 12 <= $end ) {
			$length = 12 + unpack( 'N', $bytes, $at )[1];
			$name   = substr( $bytes, $at + 4, 4 );
			if ( $at + $length > $end ) {
				return null;
			}
			if ( ! in_array( $name, array( 'eXIf', 'tEXt', 'zTXt', 'iTXt' ), true ) ) {
				$out .= substr( $bytes, $at, $length );
			}
			if ( 'IEND' === $name ) {
				return $out; // Anything after the end is no part of the image, and is left out too.
			}
			$at += $length;
		}
		return null;
	}

	/**
	 * A WebP's chunks: the name, where it starts and its whole length, padding included.
	 *
	 * @param string $bytes The file.
	 * @return array[]|null Null when they don't fill the file as it says they do.
	 */
	private static function webp_chunks( string $bytes ): ?array {
		if ( strlen( $bytes ) < 20 ) {
			return null;
		}
		$end = 8 + unpack( 'V', $bytes, 4 )[1];
		if ( $end > strlen( $bytes ) ) {
			return null;
		}
		$chunks = array();
		$at     = 12;
		while ( $at + 8 <= $end ) {
			$size   = unpack( 'V', $bytes, $at + 4 )[1];
			$length = 8 + $size + $size % 2;
			if ( $at + $length > $end ) {
				return null;
			}
			$chunks[] = array( substr( $bytes, $at, 4 ), $at, $length );
			$at      += $length;
		}
		return $chunks;
	}

	/**
	 * A WebP without its EXIF and XMP chunks, and the two flags that announce them.
	 *
	 * @param string $bytes The file.
	 * @return string|null
	 */
	private static function stripped_webp( string $bytes ): ?string {
		$chunks = self::webp_chunks( $bytes );
		if ( null === $chunks ) {
			return null;
		}
		$body = 'WEBP';
		foreach ( $chunks as list( $name, $from, $length ) ) {
			if ( 'EXIF' === $name || 'XMP ' === $name ) {
				continue;
			}
			$chunk = substr( $bytes, $from, $length );
			if ( 'VP8X' === $name && $length >= 18 ) {
				$chunk[8] = chr( ord( $chunk[8] ) & ~0x0C );
			}
			$body .= $chunk;
		}
		return 'RIFF' . pack( 'V', strlen( $body ) ) . $body;
	}
}
