<?php
/**
 * W15 §11/§13 — validates DOWNLOADED CONTENT, never trusting a URL's extension alone.
 * `getimagesizefromstring()` is a safe, native PHP function that only parses image headers —
 * it never executes or renders the payload — and returns false for anything that isn't a
 * genuine, well-formed raster image (HTML masquerading as an image, executable content,
 * malformed/corrupt files all fail here).
 *
 * SVG is deliberately NOT in the allowed list (§11): it is a different, XML/script-capable
 * format with its own XSS risk class, and is not required for the current real image path.
 */

namespace NewsCentralConnector\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Media_Type_Validator {

	const ALLOWED_MIME_TYPES = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );

	/** A generous but bounded pixel-count ceiling — a basic decompression-bomb / pathological-dimension guard, independent of the byte-size ceiling Media_Downloader already enforces. Not a locked commercial value. */
	const MAX_PIXELS = 40000000;

	private function __construct() {
	}

	/** @return array{ok:bool,mime:string|null,width:int|null,height:int|null,reason:string|null} */
	public static function validate( $bytes ) {
		if ( ! is_string( $bytes ) || '' === $bytes ) {
			return self::failure( null, null, null, 'empty_body' );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors -- deliberately silenced: a malformed/
		// truncated/non-image payload is an expected, handled input here, not a bug to surface.
		$info = @getimagesizefromstring( $bytes );
		if ( false === $info || ! isset( $info['mime'], $info[0], $info[1] ) ) {
			return self::failure( null, null, null, 'not_an_image' );
		}

		$mime = $info['mime'];
		if ( ! in_array( $mime, self::ALLOWED_MIME_TYPES, true ) ) {
			return self::failure( $mime, null, null, 'unsupported_mime' );
		}

		$width  = (int) $info[0];
		$height = (int) $info[1];
		if ( $width <= 0 || $height <= 0 ) {
			return self::failure( $mime, $width, $height, 'invalid_dimensions' );
		}

		if ( $width * $height > self::MAX_PIXELS ) {
			return self::failure( $mime, $width, $height, 'dimensions_too_large' );
		}

		return array( 'ok' => true, 'mime' => $mime, 'width' => $width, 'height' => $height, 'reason' => null );
	}

	private static function failure( $mime, $width, $height, $reason ) {
		return array( 'ok' => false, 'mime' => $mime, 'width' => $width, 'height' => $height, 'reason' => $reason );
	}
}
