<?php
defined( 'ABSPATH' ) || exit;

/** Admin for offers: tiers on products (edit, variations, bulk edit) and the group-rules page. */
class KP_Offers_Admin {

	public static function init() {
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'product_field' ), 20 );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'product_save' ) );
		add_action( 'woocommerce_variation_options_pricing', array( __CLASS__, 'variation_field' ), 30, 3 );
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'variation_save' ), 10, 2 );
		add_action( 'woocommerce_product_bulk_edit_end', array( __CLASS__, 'bulk_field' ) );
		add_action( 'woocommerce_product_bulk_edit_save', array( __CLASS__, 'bulk_save' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 61 );
		add_action( 'admin_post_kp_offer_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_kp_offer_delete', array( __CLASS__, 'handle_delete' ) );
		add_action( 'admin_post_kp_offer_general', array( __CLASS__, 'handle_general' ) );
	}

	private static function store( $id, $raw ) {
		$t = KP_Offers::parse_tiers( $raw );
		if ( $t ) {
			update_post_meta( $id, KP_Offers::META, KP_Offers::format_tiers( $t ) );
		} else {
			delete_post_meta( $id, KP_Offers::META );
		}
	}

	/* ---------- product ---------- */

	public static function product_field() {
		echo '<div class="options_group">';
		woocommerce_wp_text_input( array(
			'id'          => KP_Offers::META,
			'label'       => 'هدیهٔ کالایی همکار',
			'placeholder' => '4:1, 8:3',
			'desc_tip'    => true,
			'description' => 'تعداد خرید:تعداد هدیه، جدا با ویرگول. مثلاً 4:1, 8:3 یعنی با خرید ۴ عدد ۱ عدد و با خرید ۸ عدد ۳ عدد رایگان. خالی = بدون هدیه.',
			'custom_attributes' => array( 'dir' => 'ltr' ),
		) );
		woocommerce_wp_text_input( array(
			'id'          => KP_Offers::FAMILY,
			'label'       => 'خانوادهٔ هدیه',
			'placeholder' => 'خودکار از روی نام',
			'desc_tip'    => true,
			'description' => 'اختیاری. کالاهایی که این نام را دارند، به‌جای هم هدیه داده می‌شوند (مثلاً «گلاما پلاس» یا «رژلب تیامو»). خالی = خودکار: کالاهای هم‌نام و هم‌نوع.',
		) );
		woocommerce_wp_text_input( array(
			'id'          => KP_Qty_Step::META,
			'label'       => 'مضرب افزودن به سبد (همکار)',
			'placeholder' => 'خالی = یکی‌یکی',
			'type'        => 'number',
			'desc_tip'    => true,
			'description' => 'هر کلیک «افزودن به سبد» یا + و − چند عدد از این کالا باشد (مثلاً ۶). خالی یا ۱ = یکی‌یکی. به هدیه وابسته نیست. برای همکاران و سرپرستان فروش است؛ مشتری عادی همیشه یکی‌یکی می‌خرد.',
			'custom_attributes' => array( 'min' => '0', 'max' => '1000', 'step' => '1', 'dir' => 'ltr' ),
		) );
		echo '</div>';
	}

	private static function store_step( $id, $raw ) {
		$v = (int) KP_Auth::normalize_digits( (string) $raw );
		if ( $v <= 0 ) {
			delete_post_meta( $id, KP_Qty_Step::META );
		} else {
			update_post_meta( $id, KP_Qty_Step::META, min( 1000, $v ) );
		}
	}

	private static function clean_family( $raw ) {
		return trim( preg_replace( '/\s+/u', ' ', sanitize_text_field( (string) $raw ) ) );
	}

	private static function store_family( $id, $raw ) {
		$f = self::clean_family( $raw );
		if ( '' === $f ) {
			delete_post_meta( $id, KP_Offers::FAMILY );
		} else {
			update_post_meta( $id, KP_Offers::FAMILY, $f );
		}
	}

	public static function product_save( $post_id ) {
		if ( isset( $_POST[ KP_Offers::META ] ) ) { // phpcs:ignore
			self::store( $post_id, wp_unslash( $_POST[ KP_Offers::META ] ) ); // phpcs:ignore
		}
		if ( isset( $_POST[ KP_Offers::FAMILY ] ) ) { // phpcs:ignore
			self::store_family( $post_id, wp_unslash( $_POST[ KP_Offers::FAMILY ] ) ); // phpcs:ignore
		}
		if ( isset( $_POST[ KP_Qty_Step::META ] ) ) { // phpcs:ignore
			self::store_step( $post_id, wp_unslash( $_POST[ KP_Qty_Step::META ] ) ); // phpcs:ignore
		}
	}

	public static function variation_field( $loop, $data, $variation ) {
		woocommerce_wp_text_input( array(
			'id'            => 'kp_offer_tiers[' . $loop . ']',
			'name'          => 'kp_offer_tiers[' . $loop . ']',
			'label'         => 'هدیهٔ کالایی همکار',
			'value'         => get_post_meta( $variation->ID, KP_Offers::META, true ),
			'placeholder'   => 'خالی = همان هدیه محصول',
			'wrapper_class' => 'form-row form-row-full',
			'custom_attributes' => array( 'dir' => 'ltr' ),
		) );
		woocommerce_wp_text_input( array(
			'id'            => 'kp_qty_step[' . $loop . ']',
			'name'          => 'kp_qty_step[' . $loop . ']',
			'label'         => 'مضرب افزودن به سبد (همکار)',
			'value'         => get_post_meta( $variation->ID, KP_Qty_Step::META, true ),
			'placeholder'   => 'خالی = همان مضرب محصول',
			'type'          => 'number',
			'wrapper_class' => 'form-row form-row-full',
			'custom_attributes' => array( 'min' => '0', 'max' => '1000', 'step' => '1', 'dir' => 'ltr' ),
		) );
	}

	public static function variation_save( $variation_id, $i ) {
		if ( isset( $_POST['kp_offer_tiers'][ $i ] ) ) { // phpcs:ignore
			self::store( $variation_id, wp_unslash( $_POST['kp_offer_tiers'][ $i ] ) ); // phpcs:ignore
		}
		if ( isset( $_POST['kp_qty_step'][ $i ] ) ) { // phpcs:ignore
			self::store_step( $variation_id, wp_unslash( $_POST['kp_qty_step'][ $i ] ) ); // phpcs:ignore
		}
	}

	public static function bulk_field() {
		?>
		<div class="inline-edit-group kp-bulk-edit">
			<label class="alignleft">
				<span class="title">هدیهٔ کالایی همکار</span>
				<span class="input-text-wrap">
					<select class="kp-bulk-mode" name="kp_bulk_offer_mode">
						<option value="">— بدون تغییر —</option>
						<option value="set">تغییر به:</option>
						<option value="clear">حذف هدیه</option>
					</select>
				</span>
			</label>
			<label class="alignleft kp-bulk-input" style="display:none">
				<input type="text" name="kp_bulk_offer" class="text" value="" dir="ltr" placeholder="4:1, 8:3">
			</label>
			<br class="clear">
		</div>
		<div class="inline-edit-group kp-bulk-edit">
			<label class="alignleft">
				<span class="title">خانوادهٔ هدیه</span>
				<span class="input-text-wrap">
					<select class="kp-bulk-mode" name="kp_bulk_family_mode">
						<option value="">— بدون تغییر —</option>
						<option value="set">تغییر به:</option>
						<option value="clear">خودکار (پاک کردن)</option>
					</select>
				</span>
			</label>
			<label class="alignleft kp-bulk-input" style="display:none">
				<input type="text" name="kp_bulk_family" class="text" value="" placeholder="مثلاً گلاما پلاس">
			</label>
			<br class="clear">
		</div>
		<div class="inline-edit-group kp-bulk-edit">
			<label class="alignleft">
				<span class="title">مضرب افزودن به سبد (همکار)</span>
				<span class="input-text-wrap">
					<select class="kp-bulk-mode" name="kp_bulk_step_mode">
						<option value="">— بدون تغییر —</option>
						<option value="set">تغییر به:</option>
						<option value="clear">یکی‌یکی (پاک کردن)</option>
					</select>
				</span>
			</label>
			<label class="alignleft kp-bulk-input" style="display:none">
				<input type="number" name="kp_bulk_step" class="text" value="" min="1" max="1000" step="1" dir="ltr" placeholder="6">
			</label>
			<br class="clear">
		</div>
		<?php
	}

	public static function bulk_save( $product ) {
		$mode = isset( $_REQUEST['kp_bulk_offer_mode'] ) ? sanitize_key( wp_unslash( $_REQUEST['kp_bulk_offer_mode'] ) ) : ''; // phpcs:ignore
		if ( 'clear' === $mode ) {
			delete_post_meta( $product->get_id(), KP_Offers::META );
		} elseif ( 'set' === $mode ) {
			$raw = isset( $_REQUEST['kp_bulk_offer'] ) ? wp_unslash( $_REQUEST['kp_bulk_offer'] ) : ''; // phpcs:ignore
			if ( KP_Offers::parse_tiers( $raw ) ) {
				self::store( $product->get_id(), $raw );
			}
		}
		$fmode = isset( $_REQUEST['kp_bulk_family_mode'] ) ? sanitize_key( wp_unslash( $_REQUEST['kp_bulk_family_mode'] ) ) : ''; // phpcs:ignore
		if ( 'clear' === $fmode ) {
			delete_post_meta( $product->get_id(), KP_Offers::FAMILY );
		} elseif ( 'set' === $fmode && isset( $_REQUEST['kp_bulk_family'] ) ) { // phpcs:ignore
			self::store_family( $product->get_id(), wp_unslash( $_REQUEST['kp_bulk_family'] ) ); // phpcs:ignore
		}
		$smode = isset( $_REQUEST['kp_bulk_step_mode'] ) ? sanitize_key( wp_unslash( $_REQUEST['kp_bulk_step_mode'] ) ) : ''; // phpcs:ignore
		if ( 'clear' === $smode ) {
			delete_post_meta( $product->get_id(), KP_Qty_Step::META );
		} elseif ( 'set' === $smode && isset( $_REQUEST['kp_bulk_step'] ) ) { // phpcs:ignore
			self::store_step( $product->get_id(), wp_unslash( $_REQUEST['kp_bulk_step'] ) ); // phpcs:ignore
		}
	}

	/* ---------- group rules page ---------- */

	public static function menu() {
		add_submenu_page( KP_Admin::PARENT, 'هدیه‌های کالایی همکاران', 'هدیه‌های کالایی همکاران', 'manage_woocommerce', 'kp-offers', array( __CLASS__, 'render' ) );
	}

	/** Product taxonomies a rule can target: categories, tags, brands, attributes. */
	public static function taxonomies() {
		$out = array();
		foreach ( get_object_taxonomies( 'product', 'objects' ) as $t ) {
			if ( in_array( $t->name, array( 'product_type', 'product_visibility', 'product_shipping_class' ), true ) ) {
				continue;
			}
			$out[ $t->name ] = $t->labels->singular_name ? $t->labels->singular_name : $t->label;
		}
		return $out;
	}

	private static function blank_rule() {
		return array( 'title' => '', 'active' => 1, 'tax' => taxonomy_exists( 'product_brand' ) ? 'product_brand' : 'product_cat', 'terms' => array(), 'tiers' => array(), 'repeat' => 1, 'count' => 'najur', 'full' => 0, 'full_min' => 1, 'aud' => 'colleague', 'start' => '', 'end' => '' );
	}

	/** جور / ناجور explained once, with the example the admin knows. $group: also «هم‌نوع» for group offers. */
	private static function count_help( $group ) {
		return array(
			'jur'   => 'هر رنگ یا تنوع جداگانه باید به پله برسد و هدیه از همان رنگ است. با 12:1، هفت عدد رنگ ۰۱ و پنج عدد رنگ ۰۲ هدیه ندارد؛ دوازده عدد رنگ ۰۱ = ۱ عدد رنگ ۰۱.',
			'najur' => 'کالاهای هم‌نوع با هم شمرده می‌شوند و هدیه از ارزان‌ترینِ آن‌هاست. با 12:1، هفت عدد رنگ ۰۱ و پنج عدد رنگ ۰۲ = ۱ هدیه.'
				. ( $group ? ' هم‌نوع یعنی تنوع‌های یک محصول، کالاهای هم‌نام یک برند و یک دسته، یا کالاهایی با «خانوادهٔ هدیه»ی یکسان؛ پنکیک و کرم پودر هر کدام جدا شمرده می‌شوند.' : '' ),
		);
	}

	/** Radio list: $opts value => array( title, help ). */
	private static function radios( $name, array $opts, $current ) {
		foreach ( $opts as $v => $o ) {
			printf(
				'<label class="kp-of-radio"><input type="radio" name="%1$s" value="%2$s"%3$s> <b>%4$s</b><span class="description">%5$s</span></label>',
				esc_attr( $name ),
				esc_attr( $v ),
				checked( (string) $current, (string) $v, false ),
				esc_html( $o[0] ),
				esc_html( $o[1] )
			);
		}
	}

	private static function audience_select( $name, $current ) {
		printf(
			'<select name="%1$s"><option value="colleague"%2$s>فقط همکاران</option><option value="all"%3$s>همهٔ خریداران</option></select>',
			esc_attr( $name ),
			selected( $current, 'colleague', false ),
			selected( $current, 'all', false )
		);
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$cfg  = KP_Offers::config();
		$edit = isset( $_GET['edit'] ) ? sanitize_key( $_GET['edit'] ) : ''; // phpcs:ignore
		$base = admin_url( 'admin.php?page=kp-offers' );
		?>
		<div class="wrap kp-of" dir="rtl">
			<style>
				.kp-of .kp-of-radio{display:block;margin:0 0 10px}
				.kp-of .kp-of-radio .description{display:block;margin:2px 26px 0 0}
				.kp-of h2{margin-top:28px}
				.kp-of .kp-of-intro{max-width:900px}
			</style>
			<h1 class="wp-heading-inline">هدیه‌های کالایی همکاران</h1>
			<?php if ( '' === $edit ) : ?><a class="page-title-action" href="<?php echo esc_url( add_query_arg( 'edit', 'new', $base ) ); ?>">افزودن هدیهٔ گروهی</a><?php endif; ?>
			<hr class="wp-header-end">
			<?php if ( isset( $_GET['kp_done'] ) ) : // phpcs:ignore ?><div class="notice notice-success is-dismissible"><p>ذخیره شد.</p></div><?php endif; ?>
			<?php if ( isset( $_GET['kp_err'] ) ) : // phpcs:ignore ?><div class="notice notice-error"><p>پله‌های هدیه و دست‌کم یک برند/دسته را مشخص کنید.</p></div><?php endif; ?>
			<?php
			if ( '' !== $edit ) {
				self::rule_form( $edit, $cfg, $base );
			} else {
				echo '<p class="kp-of-intro">هدیه با پله‌هایی مانند <code>12:1, 24:3</code> تعریف می‌شود (تعداد خرید:تعداد هدیه) و به‌صورت <b>جور</b> یا <b>ناجور</b> شمرده می‌شود. هدیهٔ تک‌کالا روی خود محصول نوشته می‌شود؛ هدیهٔ گروهی برای یک یا چند برند یا دسته است. کالایی که هدیهٔ تک‌کالا دارد، در هدیهٔ گروهی دوباره شمرده نمی‌شود.</p>';
				self::rules_table( $cfg, $base );
				self::settings_form( $cfg );
			}
			?>
		</div>
		<?php
	}

	private static function rule_form( $edit, array $cfg, $base ) {
		$r = 'new' === $edit || ! isset( $cfg['rules'][ $edit ] ) ? self::blank_rule() : wp_parse_args( $cfg['rules'][ $edit ], self::blank_rule() );
		$h = self::count_help( true );
		?>
		<h2><?php echo 'new' === $edit ? 'هدیهٔ گروهی تازه' : 'ویرایش هدیهٔ گروهی'; ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="kp_offer_save">
			<input type="hidden" name="id" value="<?php echo esc_attr( $edit ); ?>">
			<?php wp_nonce_field( 'kp_offer_save' ); ?>
			<table class="form-table">
				<tr><th>کالاها</th><td>
					<select name="terms[]" multiple size="12" style="min-width:340px">
						<?php foreach ( self::taxonomies() as $tax => $tlabel ) :
							$terms = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false, 'number' => 400 ) );
							if ( is_wp_error( $terms ) || ! $terms ) {
								continue;
							}
							?>
							<optgroup label="<?php echo esc_attr( $tlabel ); ?>">
								<?php foreach ( $terms as $t ) : ?>
									<option value="<?php echo esc_attr( $tax . '|' . $t->term_id ); ?>" <?php selected( $tax === $r['tax'] && in_array( (int) $t->term_id, array_map( 'intval', $r['terms'] ), true ) ); ?>><?php echo esc_html( $t->name ); ?></option>
								<?php endforeach; ?>
							</optgroup>
						<?php endforeach; ?>
					</select>
					<p class="description">یک یا چند برند یا دسته را با Ctrl برگزینید، همه از یک گروه (مثلاً همه از «برند»).</p>
				</td></tr>
				<tr><th>پله‌ها</th><td><input type="text" name="tiers" value="<?php echo esc_attr( KP_Offers::format_tiers( $r['tiers'] ) ); ?>" dir="ltr" placeholder="12:1, 24:3" required>
					<label style="margin-inline-start:12px"><input type="checkbox" name="repeat" value="1" <?php checked( $r['repeat'] ); ?>> پلهٔ آخر تکرار شود (۲۴ عدد با 12:1 = ۲ هدیه)</label></td></tr>
				<tr><th>خرید کامل برند</th><td>
					<label><input type="checkbox" name="full" value="1" <?php checked( $r['full'] ); ?>> این هدیه فقط وقتی داده شود که مشتری <b>همهٔ کالاهای موجود</b> این برند/دسته را بردارد</label>
					<p>از هر کالا دست‌کم <input type="number" name="full_min" value="<?php echo (int) $r['full_min']; ?>" min="1" max="1000" style="width:70px"> عدد
					<?php if ( $r['full'] && $r['terms'] ) : ?> — اکنون <b><?php echo esc_html( KP_Jalali::fa( count( KP_Offers::rule_products( $r ) ) ) ); ?></b> کالای موجود لازم است<?php endif; ?></p>
					<p class="description">برای آفر جداگانهٔ کسانی که کل برند را می‌خرند: یک هدیهٔ گروهی دیگر برای همان برند بسازید، این گزینه را بزنید و پله‌های ویژه‌اش را بنویسید. وقتی سبد کامل باشد کالاها فقط در این هدیه شمرده می‌شوند؛ اگر کامل نباشد هدیهٔ معمولی برند داده می‌شود و زیر سبد نوشته می‌شود چه کالاهایی مانده است. کالاهای ناموجود لازم نیستند و هر تنوعِ یک محصول برای آن محصول بس است.</p></td></tr>
				<tr><th>شمارش</th><td><?php self::radios( 'count', array( 'jur' => array( 'جور', $h['jur'] ), 'najur' => array( 'ناجور', $h['najur'] ) ), KP_Offers::count_mode( $r['count'] ) ); ?></td></tr>
				<tr><th>برای</th><td><?php self::audience_select( 'aud', $r['aud'] ); ?></td></tr>
				<tr><th>بازهٔ زمانی (شمسی)</th><td>از <input type="text" name="start" value="<?php echo esc_attr( $r['start'] ? KP_Jalali::short( $r['start'] ) : '' ); ?>" dir="ltr" placeholder="1405/09/01" size="11"> تا <input type="text" name="end" value="<?php echo esc_attr( $r['end'] ? KP_Jalali::short( $r['end'] ) : '' ); ?>" dir="ltr" placeholder="1405/09/30" size="11"> <span class="description">خالی = بی‌پایان</span></td></tr>
				<tr><th>عنوان</th><td><input type="text" name="title" value="<?php echo esc_attr( $r['title'] ); ?>" class="regular-text" placeholder="خالی = نام برند/دسته"></td></tr>
				<tr><th>وضعیت</th><td><label><input type="checkbox" name="active" value="1" <?php checked( $r['active'] ); ?>> فعال</label></td></tr>
			</table>
			<?php submit_button( 'ذخیرهٔ هدیه', 'primary', 'submit', false ); ?>
			<a class="button" href="<?php echo esc_url( $base ); ?>">بازگشت</a>
		</form>
		<?php
	}

	private static function rules_table( array $cfg, $base ) {
		$taxes = self::taxonomies();
		?>
		<h2>هدیه‌های گروهی (برند / دسته)</h2>
		<table class="widefat striped">
			<thead><tr><th>هدیه</th><th>پله‌ها</th><th>شمارش</th><th>برای</th><th>بازه</th><th>وضعیت</th><th></th></tr></thead>
			<tbody>
			<?php if ( ! $cfg['rules'] ) : ?><tr><td colspan="7">هنوز هدیهٔ گروهی نساخته‌اید.</td></tr><?php endif; ?>
			<?php foreach ( $cfg['rules'] as $id => $r ) : $r = wp_parse_args( $r, self::blank_rule() ); ?>
				<tr>
					<td><strong><a href="<?php echo esc_url( add_query_arg( 'edit', $id, $base ) ); ?>"><?php echo esc_html( KP_Offers::rule_label( $r ) ); ?></a></strong><?php echo $r['full'] ? ' <span style="background:#fcf0e3;color:#8a4b00;border-radius:3px;padding:1px 6px;font-size:11px">خرید کامل' . ( $r['full_min'] > 1 ? ' — از هر کدام ' . esc_html( KP_Jalali::fa( $r['full_min'] ) ) : '' ) . '</span>' : ''; ?><br><small><?php echo esc_html( isset( $taxes[ $r['tax'] ] ) ? $taxes[ $r['tax'] ] : $r['tax'] ); ?></small></td>
					<td><?php echo esc_html( KP_Offers::tiers_text( $r['tiers'] ) ); ?><?php echo $r['repeat'] ? ' <small>(تکرار)</small>' : ''; ?></td>
					<td><?php echo esc_html( KP_Offers::count_options()[ KP_Offers::count_mode( $r['count'] ) ] ); ?></td>
					<td><?php echo 'all' === $r['aud'] ? 'همه' : 'همکاران'; ?></td>
					<td><?php echo esc_html( ( $r['start'] ? KP_Jalali::short( $r['start'] ) : '…' ) . ' تا ' . ( $r['end'] ? KP_Jalali::short( $r['end'] ) : '…' ) ); ?></td>
					<td><?php echo $r['active'] ? '<span style="color:#00631d">فعال</span>' : '<span style="color:#8a8a8a">خاموش</span>'; ?></td>
					<td><a href="<?php echo esc_url( add_query_arg( 'edit', $id, $base ) ); ?>">ویرایش</a> |
						<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=kp_offer_delete&id=' . $id ), 'kp_offer_delete_' . $id ) ); ?>" onclick="return confirm('این هدیه حذف شود؟');" style="color:#b32d2e">حذف</a></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function settings_form( array $cfg ) {
		$h = self::count_help( false );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="kp_offer_general">
			<?php wp_nonce_field( 'kp_offer_general' ); ?>

			<h2>هدیهٔ تک‌کالا</h2>
			<p>پله‌ها را در ویرایش هر محصول (زبانهٔ «عمومی»)، تنوع‌ها یا ویرایش دسته‌جمعی در فیلد «هدیهٔ کالایی همکار» بنویسید، مانند <code>4:1, 8:3</code>.</p>
			<table class="form-table">
				<tr><th>شمارش</th><td><?php self::radios( 'product_count', array( 'najur' => array( 'ناجور', $h['najur'] ), 'jur' => array( 'جور', $h['jur'] ) ), $cfg['product_count'] ); ?></td></tr>
				<tr><th>برای</th><td><?php self::audience_select( 'product_aud', $cfg['product_aud'] ); ?></td></tr>
				<tr><th>تکرار پلهٔ آخر</th><td><label><input type="checkbox" name="repeat_product" value="1" <?php checked( $cfg['repeat_product'] ); ?>> با 4:1, 8:3 خرید ۱۶ عدد = ۶ هدیه (۸+۸)؛ بدون تکرار = ۳</label></td></tr>
			</table>

			<h2>هدیه در سبد خرید</h2>
			<table class="form-table">
				<tr><th>عوض کردن هدیه</th><td><label><input type="checkbox" name="gift_choose" value="1" <?php checked( $cfg['gift_choose'] ); ?>> در ناجور، مشتری بتواند رنگ هدیه را از میان کالاهای هم‌نوعِ هم‌قیمت که برداشته عوض کند</label></td></tr>
				<tr><th>پیام افزودن هدیه</th><td><label><input type="checkbox" name="notify" value="1" <?php checked( $cfg['notify'] ); ?>> هنگام افزوده شدن هدیه، پیام «🎁 هدیه افزوده شد» نشان داده شود</label></td></tr>
			</table>

			<h2>مضرب افزودن به سبد</h2>
			<table class="form-table">
				<tr><th>برای</th><td><b>همکاران و سرپرستان فروش</b> — مشتری عادی و بازاریاب همیشه یکی‌یکی می‌خرند.
					<p class="description">شمار هر کلیک را برای هر کالا در فیلد «مضرب افزودن به سبد» (ویرایش محصول، تنوع‌ها یا ویرایش دسته‌جمعی) بنویسید؛ مثلاً ۶ یعنی هر کلیک «افزودن به سبد» یا + و − شش عدد. خالی یا ۱ = یکی‌یکی. به هدیه وابسته نیست.</p></td></tr>
			</table>
			<?php submit_button( 'ذخیرهٔ تنظیمات' ); ?>
		</form>
		<?php
	}

	private static function back( $arg ) {
		wp_safe_redirect( add_query_arg( $arg, 1, admin_url( 'admin.php?page=kp-offers' ) ) );
		exit;
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_offer_save' );
		$in    = wp_unslash( $_POST ); // phpcs:ignore
		$tax   = '';
		$terms = array();
		foreach ( (array) ( isset( $in['terms'] ) ? $in['terms'] : array() ) as $v ) {
			$parts = explode( '|', (string) $v );
			if ( 2 !== count( $parts ) || ! taxonomy_exists( $parts[0] ) ) {
				continue;
			}
			if ( '' === $tax ) {
				$tax = $parts[0];
			}
			if ( $parts[0] === $tax ) {
				$terms[] = (int) $parts[1]; // one taxonomy per rule; mixed picks keep the first group
			}
		}
		$tiers = KP_Offers::parse_tiers( isset( $in['tiers'] ) ? $in['tiers'] : '' );
		if ( ! $tiers || ! $terms ) {
			wp_safe_redirect( add_query_arg( array( 'edit' => sanitize_key( $in['id'] ), 'kp_err' => 1 ), admin_url( 'admin.php?page=kp-offers' ) ) );
			exit;
		}
		$rule = array(
			'title'  => sanitize_text_field( isset( $in['title'] ) ? $in['title'] : '' ),
			'active' => empty( $in['active'] ) ? 0 : 1,
			'tax'    => $tax,
			'terms'  => array_values( array_unique( $terms ) ),
			'tiers'  => $tiers,
			'repeat' => empty( $in['repeat'] ) ? 0 : 1,
			'full'     => empty( $in['full'] ) ? 0 : 1,
			'full_min' => isset( $in['full_min'] ) ? max( 1, min( 1000, (int) $in['full_min'] ) ) : 1,
			'count'  => KP_Offers::count_mode( isset( $in['count'] ) ? (string) $in['count'] : '' ),
			'aud'    => isset( $in['aud'] ) && 'all' === $in['aud'] ? 'all' : 'colleague',
			'start'  => KP_Jalali::parse( isset( $in['start'] ) ? $in['start'] : '' ),
			'end'    => KP_Jalali::parse( isset( $in['end'] ) ? $in['end'] : '' ),
		);
		$cfg = KP_Offers::config();
		$id  = isset( $in['id'] ) ? sanitize_key( $in['id'] ) : '';
		if ( '' === $id || 'new' === $id || ! isset( $cfg['rules'][ $id ] ) ) {
			$id = 'r' . substr( md5( uniqid( '', true ) ), 0, 8 );
		}
		$cfg['rules'][ $id ] = $rule;
		update_option( KP_Offers::OPT, $cfg, false );
		self::back( 'kp_done' );
	}

	public static function handle_delete() {
		$id = isset( $_GET['id'] ) ? sanitize_key( $_GET['id'] ) : ''; // phpcs:ignore
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_offer_delete_' . $id );
		$cfg = KP_Offers::config();
		unset( $cfg['rules'][ $id ] );
		update_option( KP_Offers::OPT, $cfg, false );
		self::back( 'kp_done' );
	}

	public static function handle_general() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'kp_offer_general' );
		$cfg                   = KP_Offers::config();
		$cfg['repeat_product'] = empty( $_POST['repeat_product'] ) ? 0 : 1; // phpcs:ignore
		$cfg['notify']         = empty( $_POST['notify'] ) ? 0 : 1; // phpcs:ignore
		$cfg['gift_choose']    = empty( $_POST['gift_choose'] ) ? 0 : 1; // phpcs:ignore
		unset( $cfg['step_aud'] ); // before v1.30.2: the multiple could be for everyone
		$cfg['product_count']  = isset( $_POST['product_count'] ) && 'jur' === $_POST['product_count'] ? 'jur' : 'najur'; // phpcs:ignore
		unset( $cfg['step_mode'], $cfg['mix'], $cfg['mix_tax'], $cfg['gift_tax'], $cfg['gift_pool'], $cfg['gift_similar'] ); // retired settings
		$cfg['product_aud']    = isset( $_POST['product_aud'] ) && 'all' === $_POST['product_aud'] ? 'all' : 'colleague'; // phpcs:ignore
		update_option( KP_Offers::OPT, $cfg, false );
		self::back( 'kp_done' );
	}
}
