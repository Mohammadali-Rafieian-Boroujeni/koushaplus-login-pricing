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
			'label'       => 'مضرب همکار',
			'placeholder' => 'خالی = خودکار',
			'type'        => 'number',
			'desc_tip'    => true,
			'description' => 'همکار این کالا را در بسته‌های چندتایی می‌خرد و هر کلیک + یا − به این اندازه تغییر می‌کند (مثلاً ۶). ۱ = بدون مضرب. خالی = طبق تنظیم «مضرب همکار» در برگهٔ هدیه‌ها.',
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
			'label'         => 'مضرب همکار',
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
		return array( 'title' => '', 'active' => 1, 'tax' => taxonomy_exists( 'product_brand' ) ? 'product_brand' : 'product_cat', 'terms' => array(), 'tiers' => array(), 'repeat' => 1, 'count' => 'each', 'pool' => 'cart', 'value' => 'avg', 'aud' => 'colleague', 'start' => '', 'end' => '' );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$cfg   = KP_Offers::config();
		$edit  = isset( $_GET['edit'] ) ? sanitize_key( $_GET['edit'] ) : ''; // phpcs:ignore
		$base  = admin_url( 'admin.php?page=kp-offers' );
		$taxes = self::taxonomies();
		?>
		<div class="wrap" dir="rtl">
			<h1 class="wp-heading-inline">هدیه‌های کالایی همکاران</h1>
			<?php if ( '' === $edit ) : ?><a class="page-title-action" href="<?php echo esc_url( add_query_arg( 'edit', 'new', $base ) ); ?>">افزودن هدیهٔ گروهی</a><?php endif; ?>
			<?php if ( isset( $_GET['kp_done'] ) ) : // phpcs:ignore ?><div class="notice notice-success is-dismissible"><p>ذخیره شد.</p></div><?php endif; ?>
			<?php if ( isset( $_GET['kp_err'] ) ) : // phpcs:ignore ?><div class="notice notice-error"><p>پله‌های هدیه و دست‌کم یک برند/دسته را مشخص کنید.</p></div><?php endif; ?>

			<?php if ( '' !== $edit ) :
				$r = 'new' === $edit || ! isset( $cfg['rules'][ $edit ] ) ? self::blank_rule() : wp_parse_args( $cfg['rules'][ $edit ], self::blank_rule() );
				?>
				<h2><?php echo 'new' === $edit ? 'هدیهٔ گروهی تازه' : 'ویرایش هدیه'; ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="kp_offer_save">
					<input type="hidden" name="id" value="<?php echo esc_attr( $edit ); ?>">
					<?php wp_nonce_field( 'kp_offer_save' ); ?>
					<table class="form-table">
						<tr><th>عنوان</th><td><input type="text" name="title" value="<?php echo esc_attr( $r['title'] ); ?>" class="regular-text" placeholder="مثلاً: جشنوارهٔ برند X"><p class="description">خالی = نام برند/دسته نمایش داده می‌شود.</p></td></tr>
						<tr><th>فعال</th><td><label><input type="checkbox" name="active" value="1" <?php checked( $r['active'] ); ?>> این هدیه فعال باشد</label></td></tr>
						<tr><th>شامل کالاهای</th><td>
							<select name="terms[]" multiple size="12" style="min-width:340px">
								<?php foreach ( $taxes as $tax => $tlabel ) :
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
							<p class="description">یک یا چند برند/دسته/ویژگی را با Ctrl برگزینید (همه از یک گروه، مثلاً همه از «برند»). تعداد همهٔ کالاهای این گروه در سبد با هم جمع می‌شود.</p>
						</td></tr>
						<tr><th>پله‌های هدیه</th><td><input type="text" name="tiers" value="<?php echo esc_attr( KP_Offers::format_tiers( $r['tiers'] ) ); ?>" dir="ltr" placeholder="12:1, 24:3" required><p class="description">تعداد خرید:تعداد هدیه. مثلاً <code>12:1</code> یعنی با خرید ۱۲ عدد (با قیمت‌های گوناگون) ۱ عدد رایگان.</p></td></tr>
						<tr><th>شمارش</th><td><select name="count">
							<option value="each" <?php selected( $r['count'], 'each' ); ?>>هر کالا جداگانه (۴ عدد از هر کالا ← ۱ هدیه، ۸ عدد از یک کالا ← ۳ هدیه)</option>
							<option value="group" <?php selected( $r['count'], 'group' ); ?>>جمع همهٔ کالاهای گروه (مثلاً ۱۲ عدد از کالاهای گوناگون ← هدیه)</option>
						</select><p class="description">در هر دو حالت، مشتری در سبد می‌تواند شمار هدیه‌ها را میان کالاهای گروه بچیند (سقف ارزش = شمار هدیه × میانگین).</p></td></tr>
						<tr><th>تکرار</th><td><label><input type="checkbox" name="repeat" value="1" <?php checked( $r['repeat'] ); ?>> پلهٔ آخر تکرار شود (مثلاً ۲۴ عدد با پلهٔ 12:1 = ۲ هدیه)</label></td></tr>
						<tr><th>کالای هدیه از میان</th><td><select name="pool">
							<option value="cart" <?php selected( $r['pool'], 'cart' ); ?>>کالاهای همین گروه که در سبد است</option>
							<option value="group" <?php selected( $r['pool'], 'group' ); ?>>همهٔ کالاهای ساده و موجودِ این گروه</option>
						</select></td></tr>
						<tr><th>ارزش کالای هدیه</th><td><select name="value">
							<option value="avg" <?php selected( $r['value'], 'avg' ); ?>>میانگین رو به پایین: گران‌ترین کالایی که از میانگین وزنی قیمت سبد بیشتر نباشد</option>
							<option value="cheapest" <?php selected( $r['value'], 'cheapest' ); ?>>ارزان‌ترین کالا</option>
						</select><p class="description">مشتری می‌تواند در سبد، کالای دیگری تا همین سقف قیمت برگزیند.</p></td></tr>
						<tr><th>برای</th><td><select name="aud">
							<option value="colleague" <?php selected( $r['aud'], 'colleague' ); ?>>فقط همکاران</option>
							<option value="all" <?php selected( $r['aud'], 'all' ); ?>>همهٔ خریداران</option>
						</select></td></tr>
						<tr><th>بازهٔ زمانی (شمسی)</th><td>از <input type="text" name="start" value="<?php echo esc_attr( $r['start'] ? KP_Jalali::short( $r['start'] ) : '' ); ?>" dir="ltr" placeholder="1405/09/01" size="11"> تا <input type="text" name="end" value="<?php echo esc_attr( $r['end'] ? KP_Jalali::short( $r['end'] ) : '' ); ?>" dir="ltr" placeholder="1405/09/30" size="11"><p class="description">خالی = بی‌پایان.</p></td></tr>
					</table>
					<?php submit_button( 'ذخیرهٔ هدیه' ); ?>
					<a href="<?php echo esc_url( $base ); ?>">بازگشت</a>
				</form>
			<?php else : ?>
				<h2>هدیه‌های کالایی گروهی (برند / دسته)</h2>
				<table class="widefat striped">
					<thead><tr><th>هدیه</th><th>پله‌ها</th><th>کالای هدیه</th><th>برای</th><th>بازه</th><th>وضعیت</th><th></th></tr></thead>
					<tbody>
					<?php if ( ! $cfg['rules'] ) : ?><tr><td colspan="7">هنوز هدیهٔ گروهی نساخته‌اید.</td></tr><?php endif; ?>
					<?php foreach ( $cfg['rules'] as $id => $r ) : $r = wp_parse_args( $r, self::blank_rule() ); ?>
						<tr>
							<td><strong><a href="<?php echo esc_url( add_query_arg( 'edit', $id, $base ) ); ?>"><?php echo esc_html( KP_Offers::rule_label( $r ) ); ?></a></strong><br><small><?php echo esc_html( isset( $taxes[ $r['tax'] ] ) ? $taxes[ $r['tax'] ] : $r['tax'] ); ?></small></td>
							<td><?php echo esc_html( KP_Offers::tiers_text( $r['tiers'] ) ); ?><?php echo $r['repeat'] ? ' <small>(تکرار)</small>' : ''; ?><br><small><?php echo 'group' === $r['count'] ? 'جمع گروه' : 'هر کالا جداگانه'; ?></small></td>
							<td><?php echo 'avg' === $r['value'] ? 'میانگین رو به پایین' : 'ارزان‌ترین'; ?> — <?php echo 'cart' === $r['pool'] ? 'از سبد' : 'از کل گروه'; ?></td>
							<td><?php echo 'all' === $r['aud'] ? 'همه' : 'همکاران'; ?></td>
							<td><?php echo esc_html( ( $r['start'] ? KP_Jalali::short( $r['start'] ) : '…' ) . ' تا ' . ( $r['end'] ? KP_Jalali::short( $r['end'] ) : '…' ) ); ?></td>
							<td><?php echo $r['active'] ? '<span style="color:#00631d">فعال</span>' : '<span style="color:#8a8a8a">خاموش</span>'; ?></td>
							<td><a href="<?php echo esc_url( add_query_arg( 'edit', $id, $base ) ); ?>">ویرایش</a> |
								<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=kp_offer_delete&id=' . $id ), 'kp_offer_delete_' . $id ) ); ?>" onclick="return confirm('این هدیه حذف شود؟');" style="color:#b32d2e">حذف</a></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>

				<h2 style="margin-top:28px">هدیهٔ تک‌کالا</h2>
				<p>در ویرایش هر محصول (زبانهٔ «عمومی»)، تنوع‌ها یا ویرایش دسته‌جمعی، فیلد «هدیهٔ کالایی همکار» را مانند <code>4:1, 8:3</code> پر کنید. کالایی که هدیهٔ تک‌کالا گرفته، در هدیهٔ گروهی دوباره شمرده نمی‌شود.</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="kp_offer_general">
					<?php wp_nonce_field( 'kp_offer_general' ); ?>
					<table class="form-table">
						<tr><th>تکرار پلهٔ آخر</th><td><label><input type="checkbox" name="repeat_product" value="1" <?php checked( $cfg['repeat_product'] ); ?>> با 4:1, 8:3 خرید ۱۶ عدد = ۶ هدیه (۸+۸)؛ بدون تکرار = ۳</label></td></tr>
						<tr><th>هدیهٔ تک‌کالا برای</th><td><select name="product_aud">
							<option value="colleague" <?php selected( $cfg['product_aud'], 'colleague' ); ?>>فقط همکاران</option>
							<option value="all" <?php selected( $cfg['product_aud'], 'all' ); ?>>همهٔ خریداران</option>
						</select></td></tr>
						<tr><th>چیدن هدیه‌ها به دست مشتری</th><td><label><input type="checkbox" name="gift_choose" value="1" <?php checked( $cfg['gift_choose'] ); ?>> مشتری بتواند شمار هدیه‌هایش را میان کالاهای هم‌گروه بچیند</label>
							<p class="description">هر کالا هدیهٔ خودش را می‌گیرد (۴ عدد ← ۱، ۸ عدد ← ۳) و پیش‌فرض، هدیه از همان کالاست. مثلاً کرم ۴ عدد + سرم ۸ عدد = ۴ هدیه؛
							مشتری می‌تواند این ۴ هدیه را از هر کالای هم‌گروه که قیمتش از میانگین وزنی کالاهای هدیه‌دار سبد بیشتر نباشد («میانگین رو به پایین») بردارد.</p>
							<p>گروه:
							<select name="gift_tax">
								<option value="" <?php selected( $cfg['gift_tax'], '' ); ?>>همهٔ کالاهای هدیه‌دار با هم</option>
								<?php foreach ( self::taxonomies() as $tax => $tl ) : ?>
									<option value="<?php echo esc_attr( $tax ); ?>" <?php selected( $cfg['gift_tax'], $tax ); ?>><?php echo esc_html( $tl ); ?></option>
								<?php endforeach; ?>
							</select>
							— انتخاب از میان:
							<select name="gift_pool">
								<option value="cart" <?php selected( $cfg['gift_pool'], 'cart' ); ?>>کالاهای هم‌گروهِ داخل سبد</option>
								<option value="group" <?php selected( $cfg['gift_pool'], 'group' ); ?>>همهٔ کالاهای ساده و موجودِ آن گروه</option>
							</select></p>
							<p>کالای هدیه فقط از کالاهای همانند:
							<select name="gift_similar">
								<option value="name" <?php selected( $cfg['gift_similar'], 'name' ); ?>>هم‌نام و هم‌نوع (گلاما پلاس ← گلاما پلاس، رژلب ← رژلب) — پیشنهادی</option>
								<option value="cat" <?php selected( $cfg['gift_similar'], 'cat' ); ?>>هم‌دسته (دقیق‌ترین دستهٔ محصول)</option>
								<option value="any" <?php selected( $cfg['gift_similar'], 'any' ); ?>>هر کالای گروه</option>
							</select></p>
							<p class="description">«خانوادهٔ هدیه» در ویرایش محصول (یا ویرایش دسته‌جمعی)، اگر پر شود، بر این تنظیم مقدم است.</p></td></tr>
						<tr><th>مضرب همکار</th><td><select name="step_mode">
							<option value="tier" <?php selected( $cfg['step_mode'], 'tier' ); ?>>برابر نخستین پلهٔ هدیه (6:1 ← هر کلیک ۶ عدد) — پیشنهادی</option>
							<option value="off" <?php selected( $cfg['step_mode'], 'off' ); ?>>خاموش (فقط کالاهایی که «مضرب همکار» دارند)</option>
						</select>
							<p class="description">برای کاهش کلیک همکار: دکمه‌های + و − در برگهٔ محصول و سبد به اندازهٔ مضرب جابه‌جا می‌شوند و تعداد افزوده‌شده به مضرب گرد می‌شود. فیلد «مضرب همکار» در ویرایش هر محصول بر این تنظیم مقدم است (۱ = بدون مضرب). برای مشتری عادی اعمال نمی‌شود.</p></td></tr>
						<tr><th>پیام افزودن هدیه</th><td><label><input type="checkbox" name="notify" value="1" <?php checked( $cfg['notify'] ); ?>> هنگام افزوده شدن هدیه به سبد، پیام «🎁 هدیه افزوده شد» نشان داده شود</label></td></tr>
					</table>
					<?php submit_button( 'ذخیرهٔ تنظیمات هدیه', 'secondary' ); ?>
				</form>
			<?php endif; ?>
		</div>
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
			'count'  => isset( $in['count'] ) && 'group' === $in['count'] ? 'group' : 'each',
			'pool'   => isset( $in['pool'] ) && 'group' === $in['pool'] ? 'group' : 'cart',
			'value'  => isset( $in['value'] ) && 'cheapest' === $in['value'] ? 'cheapest' : 'avg',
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
		$tax                   = isset( $_POST['gift_tax'] ) ? sanitize_key( wp_unslash( $_POST['gift_tax'] ) ) : ''; // phpcs:ignore
		$cfg['gift_tax']       = ( '' === $tax || taxonomy_exists( $tax ) ) ? $tax : '';
		$cfg['gift_pool']      = isset( $_POST['gift_pool'] ) && 'group' === $_POST['gift_pool'] ? 'group' : 'cart'; // phpcs:ignore
		$cfg['gift_similar']   = isset( $_POST['gift_similar'] ) && in_array( $_POST['gift_similar'], array( 'name', 'cat', 'any' ), true ) ? sanitize_key( $_POST['gift_similar'] ) : 'name'; // phpcs:ignore
		$cfg['step_mode']      = isset( $_POST['step_mode'] ) && 'off' === $_POST['step_mode'] ? 'off' : 'tier'; // phpcs:ignore
		unset( $cfg['mix'], $cfg['mix_tax'] );
		$cfg['product_aud']    = isset( $_POST['product_aud'] ) && 'all' === $_POST['product_aud'] ? 'all' : 'colleague'; // phpcs:ignore
		update_option( KP_Offers::OPT, $cfg, false );
		self::back( 'kp_done' );
	}
}
