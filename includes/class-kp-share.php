<?php
/**
 * Sharing a product (single product page only).
 *
 * 1. Share button on the photo, top right corner. It needs JavaScript to do anything, so the script
 *    also builds it; the theme's templates stay untouched.
 * 2. Link preview: chat apps drop a heavy og:image and show the site icon instead. For a photo over
 *    MAX_BYTES, Yoast's tag gets a light JPEG made once in uploads/kp-share/. The page's photo is not touched.
 */

defined( 'ABSPATH' ) || exit;

class KP_Share {

	const DIR       = 'kp-share';
	const MAX_BYTES = 200000;
	const MAX_SIDE  = 800;

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'wpseo_frontend_presentation', array( __CLASS__, 'presentation' ) );
	}

	public static function assets() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		$id = get_queried_object_id();
		wp_enqueue_style( 'kp-share', KP_URL . 'assets/kp-share.css', array(), KP_VERSION );
		wp_enqueue_script( 'kp-share', KP_URL . 'assets/kp-share.js', array(), KP_VERSION, true );
		wp_localize_script( 'kp-share', 'kpShare', array(
			'url'   => get_permalink( $id ),
			'title' => html_entity_decode( wp_strip_all_tags( get_the_title( $id ) ), ENT_QUOTES, 'UTF-8' ),
		) );
	}

	/** Yoast's data for the page: heavy preview images are swapped for light ones. */
	public static function presentation( $p ) {
		if ( ! is_object( $p ) || ! function_exists( 'is_product' ) || ! is_product() ) {
			return $p;
		}
		$images = $p->open_graph_images;
		if ( is_array( $images ) && $images ) {
			$p->open_graph_images = array_map( array( __CLASS__, 'light' ), $images );
		}
		return $p;
	}

	/** One og:image entry (url, width, height, type) → its light version, or the same entry when that is not needed or not possible. */
	public static function light( $image ) {
		if ( ! is_array( $image ) || empty( $image['url'] ) ) {
			return $image;
		}
		$up   = wp_upload_dir( null, false );
		$base = preg_replace( '#^https?:#', '', $up['baseurl'] ) . '/';
		$url  = preg_replace( '#^https?:#', '', $image['url'] );
		if ( 0 !== strpos( $url, $base ) || false !== strpos( $url, '..' ) ) {
			return $image; // not one of our uploads
		}
		$rel  = substr( $url, strlen( $base ) );
		$file = $up['basedir'] . '/' . $rel;
		if ( ! is_file( $file ) ) {
			$file = $up['basedir'] . '/' . rawurldecode( $rel );
		}
		if ( ! is_file( $file ) || filesize( $file ) <= self::MAX_BYTES ) {
			return $image;
		}
		$sig = substr( md5( $rel . '|' . filemtime( $file ) . '|' . filesize( $file ) . '|1' ), 0, 16 );
		$out = $up['basedir'] . '/' . self::DIR . "/$sig.jpg";
		if ( ! is_file( $out ) ) {
			if ( get_transient( 'kp_share_no_' . $sig ) ) {
				return $image;
			}
			if ( ! wp_mkdir_p( dirname( $out ) ) || ! self::build( $file, $out ) ) {
				set_transient( 'kp_share_no_' . $sig, 1, DAY_IN_SECONDS ); // do not try again on every page view
				return $image;
			}
		}
		$size = @getimagesize( $out ); // phpcs:ignore
		if ( ! $size ) {
			return $image;
		}
		return array_merge( $image, array(
			'url'    => set_url_scheme( $up['baseurl'] . '/' . self::DIR . "/$sig.jpg" ),
			'width'  => $size[0],
			'height' => $size[1],
			'type'   => 'image/jpeg',
		) );
	}

	/** Write $file as a JPEG of at most MAX_SIDE pixels, on white, to $out. False when it cannot be read, written or made lighter. */
	public static function build( $file, $out ) {
		if ( ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'imagejpeg' ) ) {
			return false;
		}
		$info = @getimagesize( $file ); // phpcs:ignore
		if ( ! $info || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 16000000 ) {
			return false; // not a bitmap, or too big for the memory of a shared host
		}
		$img = @imagecreatefromstring( (string) file_get_contents( $file ) ); // phpcs:ignore
		if ( ! $img ) {
			return false;
		}
		$r  = min( 1, self::MAX_SIDE / max( $info[0], $info[1] ) );
		$w  = max( 1, (int) round( $info[0] * $r ) );
		$h  = max( 1, (int) round( $info[1] * $r ) );
		$im = imagecreatetruecolor( $w, $h );
		imagefill( $im, 0, 0, imagecolorallocate( $im, 255, 255, 255 ) ); // JPEG has no transparency
		imagecopyresampled( $im, $img, 0, 0, 0, 0, $w, $h, $info[0], $info[1] );
		$tmp = $out . '.' . uniqid( '', true ) . '.tmp'; // two visitors at once never see half a file
		$ok  = @imagejpeg( $im, $tmp, 82 ) && filesize( $tmp ) < filesize( $file ) && @rename( $tmp, $out ); // phpcs:ignore
		if ( ! $ok && is_file( $tmp ) ) {
			@unlink( $tmp ); // phpcs:ignore
		}
		return $ok;
	}
}
