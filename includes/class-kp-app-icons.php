<?php
defined( 'ABSPATH' ) || exit;

/**
 * Phone icons of the app, as real PNG files.
 *
 * Phones do not take an SVG or a transparent logo as a home-screen icon: iPhone ignores SVG and
 * paints transparency black; Android crops the icon to a circle. So from one picture — the app icon
 * chosen in the settings, else the site icon — these are made once in uploads/kp-app/:
 *   any 192 / 512       the picture as it is
 *   maskable 192 / 512  on a solid background, inside Android's safe circle
 *   apple 180           on a solid background, for «Add to Home Screen» on iPhone
 * No picture (or an unreadable one, e.g. SVG): the ready-made icons in assets/. File names carry a
 * hash, so a new picture gets new addresses and installed Android apps pick it up.
 */
class KP_App_Icons {

	const OPT   = 'kp_app_icons';
	const DIR   = 'kp-app';
	const FILES = array( 'any-192' => 192, 'any-512' => 512, 'maskable-192' => 192, 'maskable-512' => 512, 'apple-180' => 180 );

	/** kind => URL for every key of FILES. Cached; rebuilt when the picture or background changes. */
	public static function urls() {
		static $memo = array();
		$cfg = KP_App::cfg();
		$bg  = self::background( $cfg );
		$src = self::source( $cfg );
		$key = $src['file'] . '|' . $bg;
		if ( isset( $memo[ $key ] ) ) {
			return $memo[ $key ];
		}
		$out = $src['file'] ? self::built( $src['file'], $bg ) : array();
		if ( ! $out ) {
			foreach ( self::FILES as $k => $size ) {
				$out[ $k ] = KP_URL . 'assets/kp-app-icon-' . ( 'apple-180' === $k ? 180 : $size ) . '.png';
			}
		}
		return $memo[ $key ] = $out;
	}

	/** Notification badge: Android draws only its shape, so a colour picture would be a white square. */
	public static function badge() {
		return KP_URL . 'assets/kp-app-badge.png';
	}

	public static function manifest_icons() {
		$u   = self::urls();
		$out = array();
		foreach ( array( 'any', 'maskable' ) as $p ) {
			foreach ( array( 192, 512 ) as $s ) {
				$out[] = array( 'src' => $u[ "$p-$s" ], 'sizes' => "{$s}x{$s}", 'type' => 'image/png', 'purpose' => $p );
			}
		}
		return $out;
	}

	public static function background( array $cfg ) {
		return isset( $cfg['icon_bg'] ) && preg_match( '/^#[0-9a-f]{6}$/i', (string) $cfg['icon_bg'] ) ? strtolower( $cfg['icon_bg'] ) : '#ffffff';
	}

	/** Where the picture comes from: array( from: app | site | default, file: path or '' ). */
	public static function source( array $cfg ) {
		foreach ( array( 'app' => isset( $cfg['icon'] ) ? (int) $cfg['icon'] : 0, 'site' => (int) get_option( 'site_icon' ) ) as $from => $id ) {
			$f = $id ? get_attached_file( $id ) : '';
			if ( $f && is_file( $f ) ) {
				return array( 'from' => $from, 'file' => $f );
			}
		}
		return array( 'from' => 'default', 'file' => '' );
	}

	/** Did the last build of the current picture work? (for the settings page) */
	public static function ok() {
		self::urls();
		$c = get_option( self::OPT, array() );
		return ! empty( $c['ok'] );
	}

	/** Forget the last result, so a failed build is tried again. */
	public static function reset() {
		delete_option( self::OPT );
	}

	private static function built( $file, $bg ) {
		$sig = substr( md5( $file . '|' . filemtime( $file ) . '|' . filesize( $file ) . '|' . $bg . '|1' ), 0, 10 );
		$up  = wp_upload_dir( null, false );
		$dir = $up['basedir'] . '/' . self::DIR;
		$c   = get_option( self::OPT, array() );
		if ( ! is_array( $c ) || ! isset( $c['sig'] ) || $c['sig'] !== $sig || ( $c['ok'] && ! is_file( "$dir/$sig-apple-180.png" ) ) ) {
			$ok = wp_mkdir_p( $dir ) && self::build( $file, $bg, "$dir/$sig" );
			update_option( self::OPT, array( 'sig' => $sig, 'ok' => $ok ? 1 : 0 ) );
			$c = array( 'ok' => $ok );
		}
		if ( ! $c['ok'] ) {
			return array();
		}
		$out = array();
		foreach ( self::FILES as $k => $size ) {
			$out[ $k ] = set_url_scheme( $up['baseurl'] . '/' . self::DIR . "/$sig-$k.png" );
		}
		return $out;
	}

	/** Write every size to "$prefix-<kind>.png". False when the picture cannot be read or written. */
	public static function build( $file, $bg, $prefix ) {
		if ( ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'imagepng' ) ) {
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
		imagepalettetotruecolor( $img );
		$box   = self::content_box( $img );
		$solid = self::corner_color( $img );
		$rgb   = null !== $solid ? $solid : array( hexdec( substr( $bg, 1, 2 ) ), hexdec( substr( $bg, 3, 2 ) ), hexdec( substr( $bg, 5, 2 ) ) );
		$full  = array( 0, 0, $info[0], $info[1] );
		$ok    = true;
		foreach ( self::FILES as $k => $size ) {
			if ( 0 === strpos( $k, 'any' ) ) {
				$im = self::draw( $img, $full, $size, 1, null );
			} elseif ( 'apple-180' === $k ) {
				$im = null !== $solid ? self::draw( $img, $full, $size, 1, $rgb ) : self::draw( $img, $box, $size, 0.78, $rgb );
			} else {
				$im = null !== $solid ? self::draw( $img, $full, $size, 0.8, $rgb ) : self::draw( $img, $box, $size, 0.6, $rgb );
			}
			$ok = $ok && @imagepng( $im, "$prefix-$k.png", 9 ); // phpcs:ignore
		}
		return $ok;
	}

	/** $box of $img centred on a square, its longer side = $scale of the square. $rgb null = transparent. */
	private static function draw( $img, array $box, $size, $scale, $rgb ) {
		$im = imagecreatetruecolor( $size, $size );
		imagealphablending( $im, false );
		imagefill( $im, 0, 0, null === $rgb ? imagecolorallocatealpha( $im, 0, 0, 0, 127 ) : imagecolorallocate( $im, $rgb[0], $rgb[1], $rgb[2] ) );
		imagealphablending( $im, null !== $rgb );
		imagesavealpha( $im, null === $rgb );
		$r = $size * $scale / max( $box[2], $box[3] );
		$w = max( 1, (int) round( $box[2] * $r ) );
		$h = max( 1, (int) round( $box[3] * $r ) );
		imagecopyresampled( $im, $img, (int) round( ( $size - $w ) / 2 ), (int) round( ( $size - $h ) / 2 ), $box[0], $box[1], $w, $h, $box[2], $box[3] );
		return $im;
	}

	private static function alpha( $img, $x, $y ) {
		return ( imagecolorat( $img, $x, $y ) >> 24 ) & 127; // 127 = fully transparent
	}

	/** x, y, width, height of the visible part (transparent margins cut). */
	private static function content_box( $img ) {
		$w  = imagesx( $img );
		$h  = imagesy( $img );
		$st = max( 1, (int) floor( max( $w, $h ) / 256 ) );
		$x0 = $w;
		$y0 = $h;
		$x1 = $y1 = -1;
		for ( $y = 0; $y < $h; $y += $st ) {
			for ( $x = 0; $x < $w; $x += $st ) {
				if ( self::alpha( $img, $x, $y ) < 115 ) {
					$x0 = min( $x0, $x );
					$x1 = max( $x1, $x );
					$y0 = min( $y0, $y );
					$y1 = max( $y1, $y );
				}
			}
		}
		if ( $x1 < 0 ) {
			return array( 0, 0, $w, $h );
		}
		$x0 = max( 0, $x0 - $st );
		$y0 = max( 0, $y0 - $st );
		return array( $x0, $y0, min( $w, $x1 + $st + 1 ) - $x0, min( $h, $y1 + $st + 1 ) - $y0 );
	}

	/** Colour of the picture's own background when all four corners are opaque, else null. */
	private static function corner_color( $img ) {
		$w   = imagesx( $img ) - 1;
		$h   = imagesy( $img ) - 1;
		$sum = array( 0, 0, 0 );
		foreach ( array( array( 0, 0 ), array( $w, 0 ), array( 0, $h ), array( $w, $h ) ) as $p ) {
			if ( self::alpha( $img, $p[0], $p[1] ) > 10 ) {
				return null;
			}
			$c       = imagecolorat( $img, $p[0], $p[1] );
			$sum[0] += ( $c >> 16 ) & 255;
			$sum[1] += ( $c >> 8 ) & 255;
			$sum[2] += $c & 255;
		}
		return array( (int) round( $sum[0] / 4 ), (int) round( $sum[1] / 4 ), (int) round( $sum[2] / 4 ) );
	}

	/** WordPress prints the raw site icon for iPhone too; ours (with a background) must be the only one. */
	public static function drop_core_apple( $tags ) {
		return array_filter( (array) $tags, function ( $t ) {
			return false === strpos( $t, 'apple-touch-icon' );
		} );
	}

	/** «آیکون اپ» row of the settings page: picker, background and what the phones will show. */
	public static function field( array $cfg ) {
		wp_enqueue_media();
		$u    = self::urls();
		$src  = self::source( $cfg );
		$from = array( 'app' => 'تصویری که اینجا برگزیده‌اید', 'site' => 'نمادک سایت', 'default' => 'آیکون پیش‌فرض کوشا پلاس' );
		?>
		<tr><th>آیکون اپ روی گوشی</th><td>
			<div style="display:flex;gap:20px;align-items:flex-end;margin-bottom:10px">
				<span style="text-align:center"><img src="<?php echo esc_url( $u['maskable-192'] ); ?>" alt="" width="72" height="72" style="border-radius:50%;box-shadow:0 0 0 1px #ccd0d4;display:block;margin:0 auto 4px">اندروید</span>
				<span style="text-align:center"><img src="<?php echo esc_url( $u['apple-180'] ); ?>" alt="" width="72" height="72" style="border-radius:16px;box-shadow:0 0 0 1px #ccd0d4;display:block;margin:0 auto 4px">آیفون</span>
				<span id="kp-app-icon-new" hidden style="text-align:center"><img src="" alt="" width="72" height="72" style="object-fit:contain;display:block;margin:0 auto 4px">تازه (پس از ذخیره)</span>
			</div>
			<input type="hidden" name="icon" id="kp-app-icon" value="<?php echo isset( $cfg['icon'] ) ? (int) $cfg['icon'] : 0; ?>">
			<button type="button" class="button" id="kp-app-icon-pick">گزینش تصویر</button>
			<button type="button" class="button" id="kp-app-icon-clear">استفاده از نمادک سایت</button>
			<label style="margin-inline-start:12px">رنگ زمینه: <input type="color" name="icon_bg" value="<?php echo esc_attr( self::background( $cfg ) ); ?>"></label>
			<p class="description">اکنون از: <b><?php echo esc_html( $from[ $src['from'] ] ); ?></b>. تصویر مربع PNG یا JPG، بهتر است ۵۱۲×۵۱۲ یا بزرگ‌تر؛ اندازه‌های گوشی خودکار ساخته می‌شود. رنگ زمینه برای تصویرهای بی‌زمینه (شفاف) است.</p>
			<?php if ( $src['file'] && ! self::ok() ) : ?>
				<p style="color:#b32d2e">⚠️ از این تصویر آیکون ساخته نشد (شاید SVG یا بسیار بزرگ است، یا افزونهٔ GD یا اجازهٔ نوشتن در پوشهٔ uploads نیست) و آیکون پیش‌فرض به کار می‌رود. یک تصویر PNG برگزینید و ذخیره کنید.</p>
			<?php endif; ?>
			<script>
			jQuery( function ( $ ) {
				var frame, $new = $( '#kp-app-icon-new' );
				$( '#kp-app-icon-pick' ).on( 'click', function () {
					frame = frame || wp.media( { title: 'آیکون اپ', button: { text: 'همین تصویر' }, library: { type: [ 'image/png', 'image/jpeg', 'image/webp' ] }, multiple: false } )
						.on( 'select', function () {
							var a = frame.state().get( 'selection' ).first().toJSON();
							$( '#kp-app-icon' ).val( a.id );
							$new.prop( 'hidden', false ).find( 'img' ).attr( 'src', a.url );
						} );
					frame.open();
				} );
				$( '#kp-app-icon-clear' ).on( 'click', function () {
					$( '#kp-app-icon' ).val( 0 );
					$new.prop( 'hidden', true );
					$( this ).text( 'نمادک سایت (ذخیره کنید)' );
				} );
			} );
			</script>
		</td></tr>
		<?php
	}
}
