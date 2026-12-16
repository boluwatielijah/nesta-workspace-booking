<?php
/**
 * Plugin Name: Nesta Workspace Booking
 * Description: Workspace packages, dedicated package pages, reservations, holiday calendar and Elementor presentation tools for Nesta Workspace.
 * Version: 0.8.3
 * Author: Nesta Workspace
 * Text Domain: nesta-workspace-booking
 */
if (!defined('ABSPATH')) exit;

final class Nesta_Workspace_Booking {
    const VERSION = '0.8.3';
    const OPTION = 'nesta_wsb_settings';
    private static $instance = null;

    public static function instance() { if (null === self::$instance) self::$instance = new self(); return self::$instance; }

    private function __construct() {
        register_activation_hook(__FILE__, [$this, 'activate']);
        register_deactivation_hook(__FILE__, [$this, 'deactivate']);
        add_action('init', [$this, 'register_content_types']);
        add_action('init', [$this, 'maybe_upgrade']);
        add_action('nesta_wsb_daily_holiday_sync', [$this, 'scheduled_holiday_sync']);
        add_action('add_meta_boxes', [$this, 'add_package_meta_boxes']);
        add_action('save_post_nesta_package', [$this, 'save_package_meta'], 10, 2);
        add_action('save_post_nesta_coupon', [$this, 'save_package_meta'], 10, 2);
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_init', [$this, 'maybe_export_bookings'], 1);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_post_nesta_wsb_test_notification', [$this, 'send_test_notification']);
        add_action('admin_enqueue_scripts', [$this, 'admin_assets']);
        add_action('wp_enqueue_scripts', [$this, 'register_assets']);
        add_action('elementor/frontend/after_enqueue_styles', [$this, 'register_assets']);
        add_filter('template_include', [$this, 'single_package_template']);
        add_shortcode('nesta_packages', [$this, 'packages_shortcode']);
        add_shortcode('nesta_package_detail', [$this, 'package_detail_shortcode']);
        add_shortcode('nesta_booking_form', [$this, 'booking_shortcode']);
        add_action('rest_api_init', [$this, 'register_rest_routes']);
        add_action('elementor/widgets/register', [$this, 'register_elementor_widgets']);
    }

    public function activate() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $this->register_content_types();
        $charset = $wpdb->get_charset_collate();
        $bookings = $wpdb->prefix . 'nesta_bookings';
        $holidays = $wpdb->prefix . 'nesta_holidays';
        $payments = $wpdb->prefix . 'nesta_payments';
        dbDelta("CREATE TABLE $bookings (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            booking_ref VARCHAR(40) NOT NULL,
            package_id BIGINT UNSIGNED NOT NULL,
            customer_name VARCHAR(190) NOT NULL,
            customer_email VARCHAR(190) NOT NULL,
            customer_phone VARCHAR(50) NOT NULL DEFAULT '',
            start_date DATE NOT NULL,
            end_date DATE NOT NULL,
            period VARCHAR(20) NOT NULL DEFAULT 'day',
            duration INT UNSIGNED NOT NULL DEFAULT 1,
            start_time TIME NULL,
            end_time TIME NULL,
            quantity INT UNSIGNED NOT NULL DEFAULT 1,
            amount BIGINT UNSIGNED NOT NULL,
            discount_amount BIGINT UNSIGNED NOT NULL DEFAULT 0,
            coupon_code VARCHAR(60) NULL,
            expires_at DATETIME NULL,
            currency CHAR(3) NOT NULL DEFAULT 'NGN',
            status VARCHAR(30) NOT NULL DEFAULT 'pending_payment',
            payment_status VARCHAR(30) NOT NULL DEFAULT 'unpaid',
            gateway VARCHAR(30) NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id), UNIQUE KEY booking_ref (booking_ref), KEY package_dates (package_id,start_date,end_date), KEY status (status)
        ) $charset;");
        dbDelta("CREATE TABLE $holidays (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            title VARCHAR(190) NOT NULL,
            start_date DATE NOT NULL,
            end_date DATE NOT NULL,
            scope VARCHAR(20) NOT NULL DEFAULT 'all',
            package_id BIGINT UNSIGNED NULL,
            opening_time TIME NULL,
            closing_time TIME NULL,
            is_closed TINYINT(1) NOT NULL DEFAULT 1,
            notes TEXT NULL,
            source_key VARCHAR(100) NULL,
            PRIMARY KEY (id), UNIQUE KEY source_key (source_key), KEY holiday_dates (start_date,end_date)
        ) $charset;");
        dbDelta("CREATE TABLE $payments (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            booking_id BIGINT UNSIGNED NOT NULL,
            gateway VARCHAR(30) NOT NULL,
            transaction_ref VARCHAR(100) NOT NULL,
            gateway_transaction_id VARCHAR(100) NULL,
            amount BIGINT UNSIGNED NOT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'initiated',
            raw_response LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id), UNIQUE KEY transaction_ref (transaction_ref), KEY booking_id (booking_id)
        ) $charset;");
        if (!get_option(self::OPTION)) add_option(self::OPTION, $this->defaults());
        update_option('nesta_wsb_db_version', self::VERSION);
        $this->seed_default_packages();
        $this->seed_default_space_categories();
        if (!wp_next_scheduled('nesta_wsb_daily_holiday_sync')) wp_schedule_event(time() + 300, 'daily', 'nesta_wsb_daily_holiday_sync');
        $this->generate_recurring_holidays((int) current_time('Y'));
        $this->generate_recurring_holidays((int) current_time('Y') + 1);
        flush_rewrite_rules();
    }

    public function deactivate() {
        $timestamp = wp_next_scheduled('nesta_wsb_daily_holiday_sync');
        if ($timestamp) wp_unschedule_event($timestamp, 'nesta_wsb_daily_holiday_sync');
        flush_rewrite_rules();
    }

    public function maybe_upgrade() {
        if (get_option('nesta_wsb_db_version') !== self::VERSION) {
            $this->activate_schema_only();
            update_option('nesta_wsb_db_version', self::VERSION);
            $this->generate_recurring_holidays((int)current_time('Y'));
            $this->generate_recurring_holidays((int)current_time('Y') + 1);
            $this->seed_default_packages();
            $this->seed_default_space_categories();
            flush_rewrite_rules();
        }
        if (!get_option('nesta_wsb_rewrite_flushed')) { flush_rewrite_rules(); update_option('nesta_wsb_rewrite_flushed', 1); }
    }

    private function activate_schema_only() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $bookings = $wpdb->prefix . 'nesta_bookings';
        $holidays = $wpdb->prefix . 'nesta_holidays';
        $payments = $wpdb->prefix . 'nesta_payments';
        dbDelta("CREATE TABLE $bookings (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, booking_ref VARCHAR(40) NOT NULL, package_id BIGINT UNSIGNED NOT NULL, customer_name VARCHAR(190) NOT NULL, customer_email VARCHAR(190) NOT NULL, customer_phone VARCHAR(50) NOT NULL DEFAULT '', start_date DATE NOT NULL, end_date DATE NOT NULL, period VARCHAR(20) NOT NULL DEFAULT 'day', duration INT UNSIGNED NOT NULL DEFAULT 1, start_time TIME NULL, end_time TIME NULL, quantity INT UNSIGNED NOT NULL DEFAULT 1, amount BIGINT UNSIGNED NOT NULL, discount_amount BIGINT UNSIGNED NOT NULL DEFAULT 0, coupon_code VARCHAR(60) NULL, expires_at DATETIME NULL, currency CHAR(3) NOT NULL DEFAULT 'NGN', status VARCHAR(30) NOT NULL DEFAULT 'pending_payment', payment_status VARCHAR(30) NOT NULL DEFAULT 'unpaid', gateway VARCHAR(30) NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY booking_ref (booking_ref), KEY package_dates (package_id,start_date,end_date), KEY status (status)) $charset;");
        dbDelta("CREATE TABLE $holidays (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, title VARCHAR(190) NOT NULL, start_date DATE NOT NULL, end_date DATE NOT NULL, scope VARCHAR(20) NOT NULL DEFAULT 'all', package_id BIGINT UNSIGNED NULL, opening_time TIME NULL, closing_time TIME NULL, is_closed TINYINT(1) NOT NULL DEFAULT 1, notes TEXT NULL, source_key VARCHAR(100) NULL, PRIMARY KEY (id), UNIQUE KEY source_key (source_key), KEY holiday_dates (start_date,end_date)) $charset;");
        dbDelta("CREATE TABLE $payments (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, booking_id BIGINT UNSIGNED NOT NULL, gateway VARCHAR(30) NOT NULL, transaction_ref VARCHAR(100) NOT NULL, gateway_transaction_id VARCHAR(100) NULL, amount BIGINT UNSIGNED NOT NULL, status VARCHAR(30) NOT NULL DEFAULT 'initiated', raw_response LONGTEXT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY transaction_ref (transaction_ref), KEY booking_id (booking_id)) $charset;");
        if (!wp_next_scheduled('nesta_wsb_daily_holiday_sync')) wp_schedule_event(time() + 300, 'daily', 'nesta_wsb_daily_holiday_sync');
    }

    private function defaults() { return [
        'primary_color' => '#52593a', 'accent_color' => '#eb6d57', 'text_color' => '#25271f', 'card_bg' => '#ffffff',
        'font_family' => 'inherit', 'card_radius' => '16', 'card_shadow' => '0 8px 28px rgba(25,30,15,.09)',
        'currency' => 'NGN', 'timezone' => 'Africa/Lagos', 'business_open' => '08:00', 'business_close' => '18:00',
        'terms_url' => '', 'holiday_auto_close' => 1, 'holiday_auto_generate' => 1,
        'paystack_enabled' => 0, 'paystack_test' => 1, 'paystack_public' => '', 'paystack_secret' => '',
        'flutterwave_enabled' => 0, 'flutterwave_test' => 1, 'flutterwave_public' => '', 'flutterwave_secret' => '',
        'remita_enabled' => 0, 'remita_test' => 1, 'remita_merchant_id' => '', 'remita_service_type_id' => '', 'remita_api_key' => '',
        'opay_enabled' => 0, 'opay_test' => 1, 'opay_merchant_id' => '', 'opay_public_key' => '', 'opay_private_key' => '',
        'notification_emails' => [], 'notify_new_booking' => 1, 'notify_payment_confirmed' => 1, 'notify_payment_failed' => 1, 'notify_booking_expired' => 1
    ]; }

    public function register_content_types() {
        register_post_type('nesta_package', [
            'labels' => ['name' => __('Workspace Packages','nesta-workspace-booking'), 'singular_name' => __('Workspace Package','nesta-workspace-booking'), 'add_new_item' => __('Add Workspace Package','nesta-workspace-booking'), 'edit_item' => __('Edit Workspace Package','nesta-workspace-booking')],
            'public' => true, 'publicly_queryable' => true, 'show_ui' => true, 'show_in_menu' => 'nesta-workspace-booking',
            'show_in_rest' => true, 'has_archive' => 'spaces', 'rewrite' => ['slug' => 'spaces', 'with_front' => false],
            'supports' => ['title','editor','thumbnail','excerpt','page-attributes'], 'menu_icon' => 'dashicons-building'
        ]);
        register_taxonomy('nesta_package_type', ['nesta_package'], [
            'labels' => ['name' => __('Space Categories','nesta-workspace-booking'), 'singular_name' => __('Space Category','nesta-workspace-booking'), 'menu_name' => __('Space Categories','nesta-workspace-booking')],
            'public' => true, 'hierarchical' => true, 'show_ui' => true, 'show_admin_column' => true, 'show_in_rest' => true,
            'rewrite' => ['slug' => 'space-type']
        ]);
        register_post_type('nesta_coupon', [
            'labels' => ['name' => __('Coupons','nesta-workspace-booking'), 'singular_name' => __('Coupon','nesta-workspace-booking'), 'add_new_item' => __('Add Coupon','nesta-workspace-booking')],
            'public' => false, 'show_ui' => true, 'show_in_menu' => 'nesta-workspace-booking', 'supports' => ['title'],
        ]);
    }

    public function add_package_meta_boxes() {
        add_meta_box('nesta_package_booking_details', 'Package booking details', [$this, 'render_package_meta_box'], 'nesta_package', 'normal', 'high');
        add_meta_box('nesta_coupon_details', 'Coupon settings', [$this, 'render_coupon_meta_box'], 'nesta_coupon', 'normal', 'high');
    }

    public function render_package_meta_box($post) {
        wp_enqueue_media();
        wp_nonce_field('nesta_save_package_meta', 'nesta_package_meta_nonce');
        $prices = get_post_meta($post->ID, '_nesta_prices', true); if (!is_array($prices)) $prices = [];
        $benefits = get_post_meta($post->ID, '_nesta_benefits', true); if (!is_array($benefits)) $benefits = [];
        $audience = get_post_meta($post->ID, '_nesta_audience', true); if (!is_array($audience)) $audience = [];
        $amenities = get_post_meta($post->ID, '_nesta_amenities', true); if (!is_array($amenities)) $amenities = [];
        $featured = get_post_meta($post->ID, '_nesta_featured', true);
        $capacity = get_post_meta($post->ID, '_nesta_capacity', true);
        $available = get_post_meta($post->ID, '_nesta_available_spaces', true);
        $hours = get_post_meta($post->ID, '_nesta_operating_hours', true) ?: '8:00 AM – 6:00 PM';
        $closed_days = (array) get_post_meta($post->ID, '_nesta_closed_days', true);
        echo '<div class="nesta-package-editor-intro"><span class="dashicons dashicons-building"></span><div><strong>Build your workspace package</strong><p>Start with the package name and featured photo. Add a short customer-facing summary in Excerpt, describe the space in the main editor, then complete the booking and pricing details below. Only published packages appear on the Spaces page.</p></div></div><div class="nesta-package-editor-section"><h3><span class="dashicons dashicons-money-alt"></span> Pricing, capacity & availability</h3><p class="description">Enter the plans customers can book. Leave a price blank if that plan is not available for this package.</p><table class="form-table nesta-package-meta-table">';
        foreach (['hour'=>'Hourly price (₦)','day'=>'Daily price (₦)','week'=>'Weekly price (₦)','month'=>'Monthly price (₦)'] as $key=>$label) {
            echo '<tr><th><label for="nesta_price_'.esc_attr($key).'">'.esc_html($label).'</label></th><td><input type="number" min="0" step="0.01" class="regular-text" id="nesta_price_'.esc_attr($key).'" name="nesta_prices['.esc_attr($key).']" value="'.esc_attr($prices[$key] ?? '').'"></td></tr>';
        }
        echo '<tr><th>Capacity</th><td><input type="number" min="0" name="nesta_capacity" value="'.esc_attr($capacity).'" class="small-text"> <span class="description">Maximum simultaneous bookings. Use 0 if not tracked.</span></td></tr>';
        echo '<tr><th>Available units</th><td><input type="number" min="0" name="nesta_available_spaces" value="'.esc_attr($available).'" class="small-text"> <span class="description">Displayed on the package details page.</span></td></tr>';
        echo '<tr><th>Operating hours</th><td><input type="text" name="nesta_operating_hours" value="'.esc_attr($hours).'" class="regular-text"></td></tr>';
        echo '<tr><th>Closed weekdays</th><td>';
        $days = [0=>'Sunday',1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday'];
        foreach ($days as $day=>$label) echo '<label style="display:inline-block;margin:0 14px 8px 0"><input type="checkbox" name="nesta_closed_days[]" value="'.esc_attr($day).'" '.checked(in_array((string)$day, array_map('strval',$closed_days), true), true, false).'> '.esc_html($label).'</label>';
        echo '</td></tr>';
        echo '<tr><th><label for="nesta_benefits">Benefits (one per line)</label></th><td><textarea class="large-text" rows="4" id="nesta_benefits" name="nesta_benefits">'.esc_textarea(implode("\n", $benefits)).'</textarea></td></tr>';
        echo '<tr><th><label for="nesta_audience">Ideal for (one per line)</label></th><td><textarea class="large-text" rows="3" id="nesta_audience" name="nesta_audience">'.esc_textarea(implode("\n", $audience)).'</textarea><p class="description">Short audience labels shown on the Spaces listing, e.g. Freelancers, Digital Nomads.</p></td></tr>';
        echo '<tr><th><label for="nesta_amenities">Amenities (one per line)</label></th><td><textarea class="large-text" rows="4" id="nesta_amenities" name="nesta_amenities">'.esc_textarea(implode("\n", $amenities)).'</textarea></td></tr>';
        $gallery = get_post_meta($post->ID,'_nesta_gallery',true); if (!is_array($gallery)) $gallery = [];
        echo '<tr><th>Space photo gallery</th><td><input type="hidden" id="nesta_gallery_ids" name="nesta_gallery_ids" value="'.esc_attr(implode(',',array_map('absint',$gallery))).'"><button type="button" class="button" id="nesta-gallery-select">Select gallery images</button> <button type="button" class="button" id="nesta-gallery-clear">Clear gallery</button><div id="nesta-gallery-preview" style="display:flex;gap:10px;flex-wrap:wrap;margin-top:12px">';
        foreach ($gallery as $image_id) echo wp_get_attachment_image(absint($image_id),'thumbnail',false,['style'=>'width:76px;height:76px;object-fit:cover;border-radius:6px']);
        echo '</div><p class="description">Select up to three images for the dedicated space page. The featured image is shown first.</p></td></tr>';
        echo '<script>(function($){$(function(){var frame;$("#nesta-gallery-select").on("click",function(e){e.preventDefault();if(frame){frame.open();return;}frame=wp.media({title:"Select space gallery images",button:{text:"Use selected images"},multiple:true,library:{type:"image"}});frame.on("select",function(){var selection=frame.state().get("selection");var ids=[];var preview=$("#nesta-gallery-preview").empty();selection.each(function(item){if(ids.length>=3)return;var image=item.toJSON();ids.push(image.id);var src=image.sizes&&image.sizes.thumbnail?image.sizes.thumbnail.url:image.url;$("<img>").attr("src",src).css({width:"76px",height:"76px",objectFit:"cover",borderRadius:"6px"}).appendTo(preview);});$("#nesta_gallery_ids").val(ids.slice(0,3).join(","));});frame.open();});$("#nesta-gallery-clear").on("click",function(e){e.preventDefault();$("#nesta_gallery_ids").val("");$("#nesta-gallery-preview").empty();});});})(jQuery);</script>';
        echo '<tr><th>Featured package</th><td><label><input type="checkbox" name="nesta_featured" value="1" '.checked($featured, '1', false).'> Highlight this package as a popular choice</label></td></tr></table></div>';
    }

    public function render_coupon_meta_box($post) {
        wp_nonce_field('nesta_save_coupon_meta', 'nesta_coupon_meta_nonce');
        $type = get_post_meta($post->ID, '_nesta_coupon_type', true) ?: 'percent';
        $value = get_post_meta($post->ID, '_nesta_coupon_value', true);
        $expiry = get_post_meta($post->ID, '_nesta_coupon_expiry', true);
        $limit = get_post_meta($post->ID, '_nesta_coupon_limit', true);
        echo '<p>Use the coupon title as the code customers enter at checkout. Publish the coupon to activate it.</p><table class="form-table">';
        echo '<tr><th>Discount type</th><td><select name="nesta_coupon_type"><option value="percent" '.selected($type,'percent',false).'>Percentage (%)</option><option value="fixed" '.selected($type,'fixed',false).'>Fixed amount (₦)</option></select></td></tr>';
        echo '<tr><th>Discount value</th><td><input type="number" min="0.01" step="0.01" name="nesta_coupon_value" value="'.esc_attr($value).'" required></td></tr>';
        echo '<tr><th>Expiry date</th><td><input type="date" name="nesta_coupon_expiry" value="'.esc_attr($expiry).'"> <span class="description">Leave blank for no expiry.</span></td></tr>';
        echo '<tr><th>Usage limit</th><td><input type="number" min="0" name="nesta_coupon_limit" value="'.esc_attr($limit).'"> <span class="description">0 means unlimited. Usage counting is finalized when payment integration is enabled.</span></td></tr></table>';
    }

    public function save_package_meta($post_id, $post) {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (!current_user_can('edit_post', $post_id)) return;
        if (isset($_POST['nesta_package_meta_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nesta_package_meta_nonce'])), 'nesta_save_package_meta')) {
            $raw = isset($_POST['nesta_prices']) && is_array($_POST['nesta_prices']) ? wp_unslash($_POST['nesta_prices']) : [];
            $prices = [];
            foreach (['hour','day','week','month'] as $period) { $value = isset($raw[$period]) ? sanitize_text_field($raw[$period]) : ''; if ($value !== '' && is_numeric($value) && (float)$value > 0) $prices[$period] = (string)(float)$value; }
            update_post_meta($post_id, '_nesta_prices', $prices);
            foreach (['benefits'=>'_nesta_benefits','amenities'=>'_nesta_amenities','audience'=>'_nesta_audience'] as $field=>$meta_key) {
                $raw_text = isset($_POST['nesta_'.$field]) ? sanitize_textarea_field(wp_unslash($_POST['nesta_'.$field])) : '';
                update_post_meta($post_id, $meta_key, array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $raw_text)))));
            }
            $gallery_raw = sanitize_text_field(wp_unslash($_POST['nesta_gallery_ids'] ?? ''));
            $gallery_ids = array_slice(array_values(array_unique(array_filter(array_map('absint',explode(',',$gallery_raw))))),0,3);
            update_post_meta($post_id,'_nesta_gallery',$gallery_ids);
            update_post_meta($post_id, '_nesta_featured', isset($_POST['nesta_featured']) ? '1' : '0');
            update_post_meta($post_id, '_nesta_capacity', absint($_POST['nesta_capacity'] ?? 0));
            update_post_meta($post_id, '_nesta_available_spaces', absint($_POST['nesta_available_spaces'] ?? 0));
            update_post_meta($post_id, '_nesta_operating_hours', sanitize_text_field(wp_unslash($_POST['nesta_operating_hours'] ?? '')));
            $closed = isset($_POST['nesta_closed_days']) && is_array($_POST['nesta_closed_days']) ? array_values(array_unique(array_map('absint', wp_unslash($_POST['nesta_closed_days'])))) : [];
            update_post_meta($post_id, '_nesta_closed_days', $closed);
        }
        if (get_post_type($post_id) === 'nesta_coupon' && isset($_POST['nesta_coupon_meta_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nesta_coupon_meta_nonce'])), 'nesta_save_coupon_meta')) {
            update_post_meta($post_id, '_nesta_coupon_type', sanitize_key($_POST['nesta_coupon_type'] ?? 'percent'));
            update_post_meta($post_id, '_nesta_coupon_value', max(0, (float)($_POST['nesta_coupon_value'] ?? 0)));
            update_post_meta($post_id, '_nesta_coupon_expiry', sanitize_text_field($_POST['nesta_coupon_expiry'] ?? ''));
            update_post_meta($post_id, '_nesta_coupon_limit', absint($_POST['nesta_coupon_limit'] ?? 0));
        }
    }

    private function seed_default_space_categories() {
        $defaults = [
            'co-working-spaces' => 'Co-work Spaces',
            'event-spaces' => 'Event Spaces',
            'meeting-rooms' => 'Meeting Rooms'
        ];
        foreach ($defaults as $slug => $name) {
            $term = get_term_by('slug',$slug,'nesta_package_type');
            if (!$term) {
                wp_insert_term($name,'nesta_package_type',['slug'=>$slug]);
            } elseif ($term->name !== $name) {
                wp_update_term((int)$term->term_id,'nesta_package_type',['name'=>$name]);
            }
        }
        $packages = get_posts(['post_type'=>'nesta_package','post_status'=>'any','posts_per_page'=>-1,'fields'=>'ids']);
        foreach ($packages as $id) {
            $title = strtolower(get_the_title($id));
            if (!wp_get_object_terms($id,'nesta_package_type',['fields'=>'ids'])) {
                $slug = (strpos($title,'event') !== false) ? 'event-spaces' : ((strpos($title,'meeting') !== false) ? 'meeting-rooms' : 'co-working-spaces');
                $term = get_term_by('slug',$slug,'nesta_package_type');
                if ($term) wp_set_object_terms($id,[(int)$term->term_id],'nesta_package_type',false);
            }
            $audience = []; $capacity = 0; $default_excerpt = ''; $default_content = '';
            if (strpos($title,'hot desk') !== false) {
                $audience = ['Freelancers','Digital Nomads','One-time Users']; $capacity = 40;
                $default_excerpt = 'Ideal for freelancers and single-use.';
                $default_content = "Ideas don’t always wait for the perfect moment—sometimes, you need a place to plug in and flow.\n\nHot Desks at The Assembly are designed for the agile builder: drop in, dial in, and get things done in a space that breathes clarity and focus. Here, hard work meets hospitality.";
            } elseif (strpos($title,'dedicated desk') !== false) {
                $audience = ['Remote Professionals','Regular Creators','Long-term Solo Builders']; $capacity = 20;
                $default_excerpt = 'For those who build better with a daily anchor.';
            } elseif (strpos($title,'private office') !== false && strpos($title,'4-person') !== false) {
                $audience = ['Small Teams','Startups','Short-term HQs']; $capacity = 4;
                $default_excerpt = 'Think Bigger. Work Quieter. Lead Stronger.';
            } elseif (strpos($title,'private office') !== false && strpos($title,'1-person') !== false) {
                $audience = ['Remote Professionals','Long-term Solo Builders','Regular Creators']; $capacity = 4;
                $default_excerpt = 'Think Bigger. Work Quieter. Lead Stronger.';
            }
            if ($default_excerpt && !has_excerpt($id)) wp_update_post(['ID'=>$id,'post_excerpt'=>$default_excerpt]);
            if ($default_content && !trim((string)get_post_field('post_content',$id))) wp_update_post(['ID'=>$id,'post_content'=>$default_content]);
            if ($audience && !get_post_meta($id,'_nesta_audience',true)) update_post_meta($id,'_nesta_audience',$audience);
            if (strpos($title,'hot desk') !== false) {
                $saved_prices = get_post_meta($id,'_nesta_prices',true);
                if (!is_array($saved_prices)) $saved_prices = [];
                update_post_meta($id,'_nesta_prices',array_merge($saved_prices,['day'=>3000,'week'=>16000,'month'=>48000]));
            }
            if ($capacity && (int)get_post_meta($id,'_nesta_capacity',true)<=0) update_post_meta($id,'_nesta_capacity',$capacity);
            $saved_capacity = (int)get_post_meta($id,'_nesta_capacity',true);
            if ($saved_capacity>0 && (int)get_post_meta($id,'_nesta_available_spaces',true)<=0) update_post_meta($id,'_nesta_available_spaces',$saved_capacity);
            $saved_hours = get_post_meta($id,'_nesta_operating_hours',true);
            if ($capacity && (!$saved_hours || $saved_hours==='9:00 AM – 5:00 PM')) update_post_meta($id,'_nesta_operating_hours','8:00 AM – 6:00 PM');
            $saved_closed_days = (array)get_post_meta($id,'_nesta_closed_days',true);
            if ($capacity && !$saved_closed_days) update_post_meta($id,'_nesta_closed_days',[0]);
        }
    }

    private function seed_default_packages() {
        $existing = get_posts(['post_type'=>'nesta_package','post_status'=>'any','posts_per_page'=>1,'fields'=>'ids']);
        if ($existing) return;
        $packages = [
            ['title'=>'Hub Day Pass','excerpt'=>'Perfect for those who need a productive space for the day.','content'=>'<p>Enjoy a productive day at Nesta with access to our shared hot-desk area and high-speed connectivity.</p>','prices'=>['hour'=>1000,'day'=>4000],'benefits'=>['Access to hot desks from 9 AM to 5 PM','High-speed Starlink Wi-Fi']],
            ['title'=>'Hub Part-Time Plan','excerpt'=>'Ideal for freelancers and remote workers who need occasional access to a coworking space.','content'=>'<p>A flexible monthly option for people who need a professional place to work without visiting every day.</p>','prices'=>['month'=>37000],'benefits'=>['10 days of coworking access per month','High-speed Starlink Wi-Fi','Access to community events']],
            ['title'=>'Hub Full-Time Plan','excerpt'=>'Hub Full-Time Membership','content'=>'<p>Unlimited hot-desk access for members who want a consistent, productive workspace.</p>','prices'=>['week'=>18500,'month'=>68000],'benefits'=>['Unlimited access to hot desks','High-speed Starlink Wi-Fi','Priority access to community events'],'featured'=>1],
            ['title'=>'The Forge','excerpt'=>'The Forge is our dedicated desk, perfect for professionals who want their own reserved space.','content'=>'<p>A dedicated desk for professionals who prefer a consistent workspace and a place to keep their work essentials.</p>','prices'=>['day'=>4500,'week'=>20000,'month'=>75000],'benefits'=>['Your own reserved desk with a lockable drawer','Priority access to community events','High-speed Starlink Wi-Fi']],
            ['title'=>'Forge Part-time','excerpt'=>'Ideal for freelancers and remote workers who need occasional access to a dedicated space.','content'=>'<p>Enjoy the consistency of a dedicated desk with a flexible monthly access allowance.</p>','prices'=>['month'=>40000],'benefits'=>['10 days of coworking access per month','High-speed Starlink Wi-Fi','Access to community events']],
            ['title'=>'The Dock','excerpt'=>'The Dock is our private office, ideal for individuals or a team of two (2), and startups needing privacy and focus.','content'=>'<p>A private, furnished office for individuals, small teams and startups that need a quiet place to focus.</p>','prices'=>['day'=>6500,'week'=>30000,'month'=>110000],'benefits'=>['Private, furnished, dedicated office','High-speed Starlink Wi-Fi','Priority access to community events']],
            ['title'=>'The Cabin','excerpt'=>'The Cabin is our executive private office, ideal for individuals, small teams of four (4) and startups needing privacy and focus.','content'=>'<p>An executive private office designed for individuals and small teams who value privacy, comfort and focus.</p>','prices'=>['day'=>10000,'week'=>45000,'month'=>170000],'benefits'=>['Private, fully furnished office','High-speed Starlink Wi-Fi','Priority access to community events']],
            ['title'=>'Event Space Rental','excerpt'=>'Host your meetings, workshops, or book club gatherings at Nesta.','content'=>'<p>Host your meetings, workshops and community gatherings in Nesta’s modern event space.</p>','prices'=>['hour'=>10000],'benefits'=>['Access to our modern, fully-equipped event space','High-speed Starlink Wi-Fi (additional cost)','On-site support team']],
            ['title'=>'Meeting Rooms','excerpt'=>'Host team meetings and mini-workshops at Nesta.','content'=>'<p>Book a professional meeting space for team meetings, discussions and mini-workshops.</p>','prices'=>['hour'=>10000],'benefits'=>['Access to our modern, fully-equipped meeting space','High-speed Starlink Wi-Fi (additional cost)','On-site support team']],
        ];
        foreach ($packages as $package) {
            $id = wp_insert_post(['post_type'=>'nesta_package','post_status'=>'publish','post_title'=>$package['title'],'post_excerpt'=>$package['excerpt'],'post_content'=>$package['content'],'menu_order'=>count(get_posts(['post_type'=>'nesta_package','post_status'=>'any','numberposts'=>-1,'fields'=>'ids']))], true);
            if (is_wp_error($id) || !$id) continue;
            update_post_meta($id,'_nesta_prices',$package['prices']);
            update_post_meta($id,'_nesta_benefits',$package['benefits']);
            update_post_meta($id,'_nesta_amenities',[]);
            update_post_meta($id,'_nesta_featured',!empty($package['featured'])?'1':'0');
            update_post_meta($id,'_nesta_capacity',0);
            update_post_meta($id,'_nesta_available_spaces','');
            update_post_meta($id,'_nesta_operating_hours','');
            update_post_meta($id,'_nesta_closed_days',[]);
        }
    }

    private function formatted_default_hours() {
        $s = $this->settings();
        $open = strtotime($s['business_open']); $close = strtotime($s['business_close']);
        return ($open ? date_i18n('g:i A',$open) : '8:00 AM') . ' – ' . ($close ? date_i18n('g:i A',$close) : '6:00 PM');
    }

    public function admin_menu() {
        add_menu_page('Nesta Bookings','Nesta Bookings','manage_options','nesta-workspace-booking',[$this,'admin_dashboard'],'dashicons-calendar-alt',26);
        add_submenu_page('nesta-workspace-booking','Bookings','Bookings','manage_options','nesta-wsb-bookings',[$this,'admin_bookings']);
        add_submenu_page('nesta-workspace-booking','Holidays & Closures','Business Calendar', 'manage_options','nesta-wsb-holidays',[$this,'admin_holidays']);
        add_submenu_page('nesta-workspace-booking','Settings','Settings','manage_options','nesta-wsb-settings',[$this,'settings_page']);
        add_submenu_page('nesta-workspace-booking','Booking Notifications','Notifications','manage_options','nesta-wsb-notifications',[$this,'notifications_page']);
    }

    public function register_settings() { register_setting('nesta_wsb_group', self::OPTION, ['sanitize_callback'=>[$this,'sanitize_settings']]); }
    public function sanitize_settings($input) {
        $out = $this->settings();
        foreach (['primary_color','accent_color','text_color','card_bg'] as $k) $out[$k] = sanitize_hex_color($input[$k] ?? '') ?: $out[$k];
        foreach (['font_family','card_shadow','business_open','business_close','currency','terms_url'] as $k) $out[$k] = sanitize_text_field($input[$k] ?? $out[$k]);
        $out['terms_url'] = esc_url_raw($input['terms_url'] ?? '');
        $out['card_radius'] = (string) max(0, min(64, absint($input['card_radius'] ?? 16)));
        foreach (['holiday_auto_close','holiday_auto_generate','paystack_enabled','paystack_test','flutterwave_enabled','flutterwave_test','remita_enabled','remita_test','opay_enabled','opay_test'] as $k) $out[$k] = empty($input[$k]) ? 0 : 1;
        foreach (['paystack_public','paystack_secret','flutterwave_public','flutterwave_secret','remita_merchant_id','remita_service_type_id','remita_api_key','opay_merchant_id','opay_public_key','opay_private_key'] as $k) $out[$k] = sanitize_text_field($input[$k] ?? '');
        $raw_recipients = isset($input['notification_emails']) ? (array)$input['notification_emails'] : [];
        if (isset($input['notification_emails']) && !is_array($input['notification_emails'])) $raw_recipients = preg_split('/[\\r\\n,;]+/', (string)$input['notification_emails']);
        $recipients = [];
        foreach ($raw_recipients as $address) { $address = sanitize_email(trim((string)$address)); if ($address && is_email($address)) $recipients[] = strtolower($address); }
        $out['notification_emails'] = array_values(array_unique($recipients));
        foreach (['notify_new_booking','notify_payment_confirmed','notify_payment_failed','notify_booking_expired'] as $key) $out[$key] = empty($input[$key]) ? 0 : 1;
        return $out;
    }
    private function settings() { return wp_parse_args(get_option(self::OPTION, []), $this->defaults()); }

    private function email_team_booking_notification($booking_id, $event = 'new_booking') {
        $settings = $this->settings();
        $event_keys = ['payment_confirmed'=>'notify_payment_confirmed','payment_failed'=>'notify_payment_failed','booking_expired'=>'notify_booking_expired'];
        $event_key = $event_keys[$event] ?? 'notify_new_booking';
        if (empty($settings[$event_key])) return;
        $recipients = isset($settings['notification_emails']) && is_array($settings['notification_emails']) ? $settings['notification_emails'] : [];
        $recipients = array_values(array_unique(array_filter(array_map('sanitize_email', $recipients), 'is_email')));
        if (!$recipients) return;
        global $wpdb;
        $booking = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}nesta_bookings WHERE id=%d LIMIT 1", absint($booking_id)));
        if (!$booking) return;
        $space = get_the_title((int)$booking->package_id);
        $event_titles = ['payment_confirmed'=>'Payment confirmed — booking secured','payment_failed'=>'Payment failed — action may be required','booking_expired'=>'Unpaid booking expired'];
        $event_title = $event_titles[$event] ?? 'New workspace booking received';
        $subject = '[Nesta Workspace] '.$event_title.' — '.$booking->booking_ref;
        $amount = '₦'.number_format(((int)$booking->amount)/100, 2);
        $date = esc_html($booking->start_date === $booking->end_date ? $booking->start_date : $booking->start_date.' to '.$booking->end_date);
        $time = ($booking->start_time && $booking->end_time) ? '<tr><td style="padding:9px;border-bottom:1px solid #eee">Time</td><td style="padding:9px;border-bottom:1px solid #eee">'.esc_html($booking->start_time.' – '.$booking->end_time).'</td></tr>' : '';
        $status = esc_html(ucwords(str_replace('_',' ',$booking->status)).' / '.ucwords($booking->payment_status));
        $event_intros = ['payment_confirmed'=>'Payment has been verified and this booking is confirmed.','payment_failed'=>'The payment provider reported that this booking payment was not completed.','booking_expired'=>'The payment window elapsed before payment was confirmed. The booking has been marked as expired.'];
        $intro = $event_intros[$event] ?? 'A customer has submitted a workspace booking and a payment session has been created.';
        $html = '<div style="font-family:Arial,sans-serif;max-width:620px;margin:0 auto;color:#25271f;background:#fff"><div style="padding:24px 28px;background:#52593a;color:#fff"><strong style="font-size:24px;color:#fff">nesta</strong><p style="margin:10px 0 0;color:#fff">'.esc_html($event_title).'</p></div><div style="padding:26px 28px;border:1px solid #e5e7df"><p>'.esc_html($intro).'</p><h2 style="color:#52593a">Booking details</h2><table style="width:100%;border-collapse:collapse"><tr><td style="padding:9px;border-bottom:1px solid #eee">Reference</td><td style="padding:9px;border-bottom:1px solid #eee"><strong>'.esc_html($booking->booking_ref).'</strong></td></tr><tr><td style="padding:9px;border-bottom:1px solid #eee">Customer</td><td style="padding:9px;border-bottom:1px solid #eee">'.esc_html($booking->customer_name).'</td></tr><tr><td style="padding:9px;border-bottom:1px solid #eee">Email</td><td style="padding:9px;border-bottom:1px solid #eee">'.esc_html($booking->customer_email).'</td></tr><tr><td style="padding:9px;border-bottom:1px solid #eee">Phone</td><td style="padding:9px;border-bottom:1px solid #eee">'.esc_html($booking->customer_phone).'</td></tr><tr><td style="padding:9px;border-bottom:1px solid #eee">Workspace</td><td style="padding:9px;border-bottom:1px solid #eee">'.esc_html($space ?: 'Workspace').'</td></tr><tr><td style="padding:9px;border-bottom:1px solid #eee">Plan</td><td style="padding:9px;border-bottom:1px solid #eee">'.esc_html(ucfirst($booking->period)).' · '.esc_html($this->booking_duration_label($booking->period,$booking->duration)).'</td></tr><tr><td style="padding:9px;border-bottom:1px solid #eee">Booking date</td><td style="padding:9px;border-bottom:1px solid #eee">'.$date.'</td></tr>'.$time.'<tr><td style="padding:9px;border-bottom:1px solid #eee">Amount</td><td style="padding:9px;border-bottom:1px solid #eee"><strong>'.esc_html($amount).'</strong></td></tr><tr><td style="padding:9px">Status</td><td style="padding:9px">'.$status.'</td></tr></table><p style="margin-top:24px">Sign in to the WordPress dashboard and open Nesta Bookings → Bookings to manage this reservation.</p><p>Nesta Workspace Booking System</p></div></div>';
        $headers = ['Content-Type: text/html; charset=UTF-8'];
        foreach ($recipients as $recipient) wp_mail($recipient, $subject, $html, $headers);
    }

    public function send_test_notification() {
        if (!current_user_can('manage_options')) wp_die('You are not allowed to do this.');
        check_admin_referer('nesta_wsb_test_notification');
        $settings = $this->settings();
        $recipients = isset($settings['notification_emails']) && is_array($settings['notification_emails']) ? $settings['notification_emails'] : [];
        $sent = 0;
        foreach ($recipients as $recipient) if (is_email($recipient) && wp_mail($recipient, '[Nesta Workspace] Test notification', '<p>This is a test email from the Nesta Workspace Booking plugin. Email notifications are connected.</p>', ['Content-Type: text/html; charset=UTF-8'])) $sent++;
        $url = add_query_arg(['page'=>'nesta-wsb-notifications','nesta_test_sent'=>$sent], admin_url('admin.php'));
        wp_safe_redirect($url); exit;
    }

    public function notifications_page() {
        if (!current_user_can('manage_options')) return;
        $s = $this->settings();
        $emails = isset($s['notification_emails']) && is_array($s['notification_emails']) ? implode("\\n", $s['notification_emails']) : '';
        echo '<div class="wrap nesta-admin-wrap"><h1>Booking Notifications</h1><p>Choose which team members receive booking emails. Notifications are sent separately from customer receipts.</p>';
        if (isset($_GET['settings-updated'])) echo '<div class="notice notice-success is-dismissible"><p>Notification settings saved.</p></div>';
        if (isset($_GET['nesta_test_sent'])) echo '<div class="notice notice-info is-dismissible"><p>Test email accepted by WordPress for '.absint($_GET['nesta_test_sent']).' recipient(s). Check their inboxes and spam folders.</p></div>';
        echo '<form method="post" action="options.php">'; settings_fields('nesta_wsb_group');
        echo '<div class="nesta-admin-panel"><h2>Email recipients</h2><p>Add one email address per line. Every active address will receive the selected booking notifications.</p><table class="form-table"><tr><th><label for="nesta-notification-emails">Recipient email addresses</label></th><td><textarea id="nesta-notification-emails" class="large-text" rows="6" name="'.self::OPTION.'[notification_emails]" placeholder="operations@nestaworkspace.com&#10;accounts@nestaworkspace.com">'.esc_textarea($emails).'</textarea><p class="description">You can add multiple recipients. Invalid addresses are ignored when settings are saved.</p></td></tr></table></div>';
        echo '<div class="nesta-admin-panel"><h2>Notification events</h2><table class="form-table"><tr><th>New booking submitted</th><td><label><input type="checkbox" name="'.self::OPTION.'[notify_new_booking]" value="1" '.checked(!empty($s['notify_new_booking']),true,false).'> Email the team when a booking and payment session are successfully created.</label></td></tr><tr><th>Payment confirmed</th><td><label><input type="checkbox" name="'.self::OPTION.'[notify_payment_confirmed]" value="1" '.checked(!empty($s['notify_payment_confirmed']),true,false).'> Email the team after the payment gateway verifies payment.</label></td></tr><tr><th>Payment failed</th><td><label><input type="checkbox" name="'.self::OPTION.'[notify_payment_failed]" value="1" '.checked(!empty($s['notify_payment_failed']),true,false).'> Notify the team when Paystack or OPay reports a failed or abandoned payment.</label></td></tr><tr><th>Booking expired</th><td><label><input type="checkbox" name="'.self::OPTION.'[notify_booking_expired]" value="1" '.checked(!empty($s['notify_booking_expired']),true,false).'> Notify the team when an unpaid booking expires.</label></td></tr></table></div>';
        submit_button('Save notification settings'); echo '</form>';
        echo '<div class="nesta-admin-panel"><h2>Test email delivery</h2><p>Send a test message to all the email addresses listed above. WordPress must have working email delivery configured.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'; wp_nonce_field('nesta_wsb_test_notification'); echo '<input type="hidden" name="action" value="nesta_wsb_test_notification"><button class="button button-secondary" type="submit" '.(empty($s['notification_emails'])?'disabled':'').'>Send test email</button></form></div></div>';
    }

    public function admin_assets($hook) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $is_package_screen = $screen && in_array($screen->post_type, ['nesta_package','nesta_coupon'], true);
        $is_booking_screen = strpos((string)$hook, 'nesta') !== false;
        if (!$is_package_screen && !$is_booking_screen) return;
        wp_enqueue_style('nesta-wsb-admin', plugins_url('assets/nesta-wsb-admin.css', __FILE__), [], self::VERSION);
    }

    public function register_assets() {
        wp_register_style('nesta-wsb', plugins_url('assets/nesta-wsb.css', __FILE__), [], self::VERSION);
        wp_register_script('nesta-paystack', 'https://js.paystack.co/v2/inline.js', [], null, true);
        wp_register_script('nesta-wsb', plugins_url('assets/nesta-wsb.js', __FILE__), ['nesta-paystack'], self::VERSION, true);
        $s = $this->settings();
        $css = ':root{--nesta-primary:'.esc_attr($s['primary_color']).';--nesta-accent:'.esc_attr($s['accent_color']).';--nesta-text:'.esc_attr($s['text_color']).';--nesta-card-bg:'.esc_attr($s['card_bg']).';--nesta-radius:'.absint($s['card_radius']).'px;--nesta-shadow:'.esc_attr($s['card_shadow']).';--nesta-font:'.esc_attr($s['font_family']).'}';
        wp_add_inline_style('nesta-wsb', $css);
        wp_localize_script('nesta-wsb','NestaWSB',['restUrl'=>esc_url_raw(rest_url('nesta-wsb/v1/')),'nonce'=>wp_create_nonce('wp_rest'),'termsUrl'=>esc_url_raw($s['terms_url']),'businessOpen'=>($s['business_open'] ?: '08:00'),'businessClose'=>($s['business_close'] ?: '18:00'),'paystackEnabled'=>!empty($s['paystack_enabled']) && !empty($s['paystack_public']) && !empty($s['paystack_secret']),'paystackPublicKey'=>sanitize_text_field($s['paystack_public'])]);
    }

    public function packages_shortcode($atts) {
        $atts = shortcode_atts(['columns'=>3,'columns_tablet'=>2,'columns_mobile'=>1,'layout'=>'grid','ids'=>'','category'=>''], $atts, 'nesta_packages');
        $args = ['post_type'=>'nesta_package','post_status'=>'publish','posts_per_page'=>-1,'orderby'=>'menu_order title','order'=>'ASC'];
        if (!empty($atts['ids'])) $args['post__in'] = array_filter(array_map('absint', explode(',', $atts['ids'])));
        if (!empty($atts['category'])) $args['tax_query'] = [['taxonomy'=>'nesta_package_type','field'=>'slug','terms'=>sanitize_title($atts['category'])]];
        $q = new WP_Query($args);
        wp_enqueue_style('nesta-wsb');
        if (!$q->have_posts()) return current_user_can('manage_options') ? '<p>Add and publish packages under Nesta Bookings → Workspace Packages.</p>' : '';
        $desktop = max(1,min(4,absint($atts['columns']))); $tablet = max(1,min(3,absint($atts['columns_tablet']))); $mobile = max(1,min(2,absint($atts['columns_mobile'])));
        ob_start();
        echo '<div class="nesta-packages nesta-layout-'.esc_attr($atts['layout']).'" style="--nesta-columns:'.$desktop.';--nesta-columns-tablet:'.$tablet.';--nesta-columns-mobile:'.$mobile.'">';
        while ($q->have_posts()) {
            $q->the_post();
            $id=get_the_ID();
            $prices=get_post_meta($id,'_nesta_prices',true); if(!is_array($prices)) $prices=[];
            $capacity=(int)get_post_meta($id,'_nesta_capacity',true);
            $audience=(array)get_post_meta($id,'_nesta_audience',true);
            $hours=get_post_meta($id,'_nesta_operating_hours',true) ?: $this->formatted_default_hours();
            $image=get_the_post_thumbnail_url($id,'large');
            echo '<article class="nesta-package-card">';
            if($image) echo '<a class="nesta-package-image" href="'.esc_url(get_permalink($id)).'"><img src="'.esc_url($image).'" alt="'.esc_attr(get_the_title()).'" loading="lazy"></a>';
            echo '<div class="nesta-package-content">';
            echo '<div class="nesta-card-meta">';
            if($capacity>0) echo '<span class="nesta-capacity"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM20 8v6m3-3h-6"/></svg>Capacity: '.esc_html($capacity).'</span>';
            echo '</div>';
            echo '<h3><a href="'.esc_url(get_permalink($id)).'">'.esc_html(get_the_title($id)).'</a></h3>';
            echo '<div class="nesta-package-description">'.wp_kses_post(get_the_excerpt() ?: wpautop(get_the_content())).'</div>';
            if($audience) { echo '<div class="nesta-audience-tags">'; foreach($audience as $label) echo '<span>'.esc_html($label).'</span>'; echo '</div>'; }
            if($hours) echo '<div class="nesta-card-hours"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>'.esc_html($hours).'</div>';
            if($prices) { $starting=(float)min($prices); echo '<div class="nesta-card-starting-price"><span>Plans from</span><strong>₦'.esc_html(number_format_i18n($starting)).'</strong></div>'; }
            echo '<a class="nesta-button" href="'.esc_url(get_permalink($id)).'">Explore space <svg class="nesta-button-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M7 17 17 7M7 7h10v10"/></svg></a></div></article>';
        }
        echo '</div>'; wp_reset_postdata(); return ob_get_clean();
    }

    private function period_label($period) { $labels = ['hour'=>'Per hour','day'=>'Per day','week'=>'Per week','month'=>'Per month']; return $labels[$period] ?? ucfirst($period); }

    private function booking_duration_label($period, $duration) {
        $duration = max(1, (int) $duration);
        $units = ['hour'=>'hour', 'day'=>'day', 'week'=>'week', 'month'=>'month'];
        $unit = $units[$period] ?? 'unit';
        return $duration . ' ' . $unit . ($duration === 1 ? '' : 's');
    }

    private function booking_time_label($start_time, $end_time) {
        if (!$start_time || !$end_time) return '';
        return date_i18n('g:i A', strtotime($start_time)) . ' – ' . date_i18n('g:i A', strtotime($end_time));
    }

    private function booking_schedule_date($booking, $field) {
        $value = $booking->{$field} ?? '';
        if (!$value) return '';
        $label = wp_date('D, M j, y', strtotime($value));
        if (($booking->period ?? '') === 'hour') {
            $timeField = $field === 'start_date' ? 'start_time' : 'end_time';
            $time = $booking->{$timeField} ?? '';
            if ($time) $label .= ' - ' . date_i18n('g:i A', strtotime($time));
        } elseif (($booking->period ?? '') === 'day') {
            $hours = get_post_meta((int)$booking->package_id, '_nesta_operating_hours', true) ?: $this->formatted_default_hours();
            $label .= ' · ' . $hours;
        }
        return $label;
    }

    public function single_package_template($template) {
        if (is_singular('nesta_package')) {
            $plugin_template = plugin_dir_path(__FILE__) . 'templates/single-nesta-package.php';
            if (file_exists($plugin_template)) return $plugin_template;
        }
        if (is_post_type_archive('nesta_package')) {
            $plugin_template = plugin_dir_path(__FILE__) . 'templates/archive-nesta-package.php';
            if (file_exists($plugin_template)) return $plugin_template;
        }
        return $template;
    }

    public function package_detail_shortcode($atts = []) {
        $package_id = absint($atts['package_id'] ?? get_the_ID());
        if (!$package_id || get_post_type($package_id) !== 'nesta_package') return '';
        wp_enqueue_style('nesta-wsb');
        wp_enqueue_script('nesta-wsb');

        $prices = get_post_meta($package_id, '_nesta_prices', true);
        if (!is_array($prices)) $prices = [];
        $gallery_ids = get_post_meta($package_id, '_nesta_gallery', true);
        if (!is_array($gallery_ids)) $gallery_ids = [];
        $attached_ids = get_posts(['post_type'=>'attachment','post_mime_type'=>'image','post_parent'=>$package_id,'posts_per_page'=>6,'orderby'=>'menu_order ID','order'=>'ASC','fields'=>'ids']);
        $image_ids = array_merge($gallery_ids, $attached_ids);
        $featured_id = get_post_thumbnail_id($package_id);
        if ($featured_id) array_unshift($image_ids, $featured_id);
        $image_ids = array_slice(array_values(array_unique(array_map('absint', $image_ids))), 0, 3);
        $capacity = (int)get_post_meta($package_id, '_nesta_capacity', true);
        $available = get_post_meta($package_id, '_nesta_available_spaces', true);
        if ($available === '') $available = $capacity;
        $hours = get_post_meta($package_id, '_nesta_operating_hours', true) ?: $this->formatted_default_hours();
        $closed_days = array_map('intval', (array)get_post_meta($package_id, '_nesta_closed_days', true));
        $amenities = get_post_meta($package_id, '_nesta_amenities', true);
        if (!is_array($amenities)) $amenities = [];
        $terms = $this->settings()['terms_url'];
        $settings = $this->settings();
        $test_keys_match = strpos((string)$settings['paystack_public'], 'pk_test_') === 0 && strpos((string)$settings['paystack_secret'], 'sk_test_') === 0;
        $live_keys_match = strpos((string)$settings['paystack_public'], 'pk_live_') === 0 && strpos((string)$settings['paystack_secret'], 'sk_live_') === 0;
        $paystack_ready = !empty($settings['paystack_enabled']) && ((!empty($settings['paystack_test']) && $test_keys_match) || (empty($settings['paystack_test']) && $live_keys_match));
        $opay_ready = !empty($settings['opay_enabled']) && !empty($settings['opay_merchant_id']) && !empty($settings['opay_public_key']) && !empty($settings['opay_private_key']);
        $closed_labels = [0=>'Sundays',1=>'Mondays',2=>'Tuesdays',3=>'Wednesdays',4=>'Thursdays',5=>'Fridays',6=>'Saturdays'];
        $plan_titles = ['hour'=>'Hourly Plan','day'=>'Daily Plan','week'=>'Weekly Plan','month'=>'Monthly Plan'];
        $plan_descriptions = ['hour'=>'Need a space for a few hours? Book time that works for you.','day'=>'Just passing through? Book a desk for the day—no strings attached.','week'=>'Here for a focused stretch? Settle in for the week. Find your flow.','month'=>'Looking to build for the long-term? Claim your space for the long haul.'];
        $first_period = '';
        foreach (['day','week','month','hour'] as $candidate) {
            if (isset($prices[$candidate]) && (float)$prices[$candidate] > 0) { $first_period = $candidate; break; }
        }
        ob_start(); ?>
        <div class="nesta-package-page-shell">
          <header class="nesta-package-page-hero">
            <nav class="nesta-breadcrumb" aria-label="Breadcrumb"><a href="<?php echo esc_url(home_url('/')); ?>">Home</a><span aria-hidden="true">/</span><a href="<?php echo esc_url(get_post_type_archive_link('nesta_package')); ?>">Spaces</a><span aria-hidden="true">/</span><span aria-current="page"><?php echo esc_html(get_the_title($package_id)); ?></span></nav>
            <div class="nesta-package-detail-hero-copy">
              <h1><?php echo esc_html(get_the_title($package_id)); ?></h1>
              <?php if (has_excerpt($package_id)): ?><p class="nesta-detail-tagline"><?php echo esc_html(get_the_excerpt($package_id)); ?></p><?php endif; ?>
            </div>
          </header>

          <div class="nesta-package-detail">
            <main class="nesta-detail-main">
          <?php if ($image_ids): ?>
            <section class="nesta-space-gallery" aria-label="<?php echo esc_attr(get_the_title($package_id)); ?> photos">
              <div class="nesta-space-gallery-main">
                <?php echo wp_get_attachment_image($image_ids[0], 'full', false, ['loading'=>'eager','fetchpriority'=>'high','decoding'=>'async','alt'=>esc_attr(get_the_title($package_id).' workspace'),'sizes'=>'(max-width: 767px) 100vw, 1240px']); ?>
              </div>
              <?php if (count($image_ids) > 1): ?><div class="nesta-space-gallery-thumbs"><?php foreach (array_slice($image_ids,1) as $thumb_id) echo wp_get_attachment_image($thumb_id,'medium_large',false,['loading'=>'lazy','decoding'=>'async','alt'=>esc_attr(get_the_title($package_id).' workspace view')]); ?></div><?php endif; ?>
            </section>
          <?php endif; ?>

              <section class="nesta-detail-section nesta-space-overview-section">
                <div class="nesta-space-overview-copy">
                  <h2>About the space</h2>
                  <div class="nesta-detail-copy"><?php echo apply_filters('the_content', get_post_field('post_content', $package_id)); ?></div>
                  <ul class="nesta-space-facts">
                    <?php if ($capacity > 0): ?><li><span>Capacity</span><strong><?php echo esc_html($capacity); ?> people</strong></li><?php endif; ?>
                    <?php if ($available !== '' && (int)$available >= 0): ?><li><span>Available spaces</span><strong><?php echo esc_html($available); ?></strong></li><?php endif; ?>
                    <?php if ($hours): ?><li><span>Operating hours</span><strong><?php echo esc_html($hours); ?></strong></li><?php endif; ?>
                  </ul>
                  <?php if ($closed_days): ?><p class="nesta-closed-days-note"><?php echo esc_html(implode(', ', array_filter(array_map(function($day) use ($closed_labels) { return $closed_labels[$day] ?? ''; }, $closed_days)))); ?> are excluded from all bookings.</p><?php endif; ?>
                </div>
              </section>

              <?php if ($amenities): ?>
                <section class="nesta-detail-section nesta-amenities-section">
                  <h2>Amenities</h2>
                  <ul class="nesta-amenities-grid">
                    <?php foreach ($amenities as $amenity):
                      $amenity_name = is_array($amenity) ? (string)($amenity['label'] ?? $amenity['name'] ?? '') : (string)$amenity;
                      if ($amenity_name === '') continue;
                      $included = !is_array($amenity) || !isset($amenity['included']) || !empty($amenity['included']); ?>
                      <li><span aria-hidden="true"><?php echo $included ? '✓' : '₦'; ?></span><?php echo esc_html($amenity_name); ?></li>
                    <?php endforeach; ?>
                  </ul>
                </section>
              <?php endif; ?>

            </main>
            <aside class="nesta-booking-sidebar" aria-label="Booking details">
              <section class="nesta-detail-section nesta-inline-booking-section" id="nesta-booking">
                <div class="nesta-booking-sidebar-head"><h2>Booking Details</h2>
                <p>Select your preferred plan and booking date to continue.</p></div>
                <form class="nesta-booking-form nesta-detail-booking-form" data-package="<?php echo esc_attr($package_id); ?>" data-business-open="<?php echo esc_attr($settings['business_open'] ?: '08:00'); ?>" data-business-close="<?php echo esc_attr($settings['business_close'] ?: '18:00'); ?>" data-operating-hours="<?php echo esc_attr($hours); ?>">
                  <div class="nesta-field nesta-plan-select-field">
                    <label for="nesta_plan">Plan</label>
                    <select id="nesta_plan" name="period" required>
                      <option value="">Please select a plan</option>
                      <?php foreach ($prices as $period=>$price): if ((float)$price <= 0) continue; ?>
                        <option value="<?php echo esc_attr($period); ?>" data-price="<?php echo esc_attr((float)$price); ?>" <?php selected($period, $first_period); ?>><?php echo esc_html($plan_titles[$period] ?? ucfirst($period).' Plan'); ?> — ₦<?php echo esc_html(number_format_i18n((float)$price)); ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div class="nesta-field nesta-calendar-field"><label class="nesta-calendar-label">Choose your date</label><button type="button" class="nesta-calendar-toggle" data-calendar-toggle aria-expanded="false" aria-controls="nesta-calendar-<?php echo esc_attr($package_id); ?>"><span class="nesta-calendar-toggle-label"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg><span data-calendar-selected-label>Select an available date</span></span><span class="nesta-calendar-toggle-chevron" aria-hidden="true">⌄</span></button><div class="nesta-calendar" id="nesta-calendar-<?php echo esc_attr($package_id); ?>" data-calendar hidden>
                    <div class="nesta-calendar-header"><button type="button" class="nesta-calendar-nav" data-calendar-prev aria-label="Previous month">‹</button><strong data-calendar-month>Loading calendar…</strong><button type="button" class="nesta-calendar-nav" data-calendar-next aria-label="Next month">›</button></div>
                    <div class="nesta-calendar-weekdays" aria-hidden="true"><span>Sun</span><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span></div>
                    <div class="nesta-calendar-days" data-calendar-days aria-live="polite"></div>
                    <div class="nesta-calendar-legend"><span><i class="is-available"></i> Available</span><span><i class="is-unavailable"></i> Fully booked / Closed</span><span><i class="is-selected"></i> Selected</span></div>
                  </div>
                  <input id="nesta_start_date" class="nesta-visually-hidden-date" type="date" name="start_date" min="<?php echo esc_attr(wp_date('Y-m-d')); ?>" aria-required="true" tabindex="-1" aria-hidden="true">
                  <small class="nesta-availability-message" aria-live="polite">Choose an available date.</small></div>
                  <div class="nesta-field nesta-duration-field"><label for="nesta_duration">Duration</label><div class="nesta-duration-control"><input id="nesta_duration" type="number" name="duration" min="1" max="12" value="1" step="1" placeholder="e.g. 1" aria-describedby="nesta-duration-help" required><span class="nesta-duration-unit">Choose a plan</span></div><small id="nesta-duration-help" class="nesta-duration-help">Enter the number of hours, days, weeks or months for your selected plan.</small></div>
                  <div class="nesta-field nesta-hour-fields" hidden><div class="nesta-hour-time-field"><label for="nesta_start_time">Start time</label><div class="nesta-icon-input"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg><input id="nesta_start_time" type="time" name="start_time" aria-label="Booking start time"></div></div><div class="nesta-hour-time-field"><label for="nesta_end_time">End time</label><div class="nesta-icon-input"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg><input id="nesta_end_time" type="time" name="end_time" readonly aria-readonly="true" aria-label="Calculated booking end time"></div></div><small class="nesta-hour-help">End time is calculated automatically from your start time and duration.</small></div>
                  <div class="nesta-field"><label for="nesta_end_date">End date</label><input id="nesta_end_date" type="date" name="end_date" readonly required></div>
                  <div class="nesta-coupon"><label for="nesta_coupon_code">Got a coupon?</label><div class="nesta-coupon-row"><input id="nesta_coupon_code" type="text" name="coupon_code" placeholder="Enter coupon code"><button type="button" class="nesta-coupon-apply">Apply</button></div><small class="nesta-coupon-message" aria-live="polite"></small></div>
                  <div class="nesta-summary"><h3>Booking Summary</h3><dl><div><dt>Space:</dt><dd><?php echo esc_html(get_the_title($package_id)); ?></dd></div><div><dt>Plan:</dt><dd data-summary-plan><?php echo esc_html($first_period ? ($plan_titles[$first_period] ?? ucfirst($first_period).' Plan') : 'Please select a plan'); ?></dd></div><div><dt>Duration:</dt><dd data-summary-duration>1 day</dd></div><div><dt>Start Date:</dt><dd data-summary-start>--</dd></div><div><dt>End Date:</dt><dd data-summary-end>--</dd></div><div class="nesta-discount-row" hidden><dt>Discount:</dt><dd data-summary-discount>₦0</dd></div><div class="nesta-summary-total"><dt>Total:</dt><dd data-summary-total>₦<?php echo esc_html(number_format_i18n($first_period ? (float)($prices[$first_period] ?? 0) : 0)); ?></dd></div></dl></div>
                  <label class="nesta-terms"><input type="checkbox" name="accept_terms" value="1" data-checkout-required> <span>I agree to the <?php if ($terms): ?><a href="<?php echo esc_url($terms); ?>" target="_blank" rel="noopener">Terms and Conditions</a><?php else: ?>Terms and Conditions<?php endif; ?>.</span></label>
                  <div class="nesta-booking-message nesta-sidebar-message" role="status" aria-live="polite"></div>
                  <button class="nesta-button nesta-booking-submit nesta-open-checkout" type="button">Complete Payment</button>
                  <div class="nesta-checkout-modal" hidden aria-hidden="true">
                    <div class="nesta-checkout-backdrop" data-checkout-close></div>
                    <div class="nesta-checkout-panel" role="dialog" aria-modal="true" aria-labelledby="nesta-checkout-title">
                      <button type="button" class="nesta-checkout-close" data-checkout-close aria-label="Back to booking"><span aria-hidden="true">×</span><span class="nesta-checkout-close-label">Back to booking</span></button>
                      <div class="nesta-checkout-heading"><span>SECURE CHECKOUT</span><h2 id="nesta-checkout-title">Complete your booking</h2><p>Your space is almost yours. Enter your details to continue to secure payment.</p><div class="nesta-checkout-progress" aria-label="Checkout progress"><div><span>Details</span><span>Payment</span></div><i><b></b></i></div></div>
                  <div class="nesta-customer-checkout-fields">
                    <div class="nesta-field"><label for="nesta_customer_name">Full name</label><input id="nesta_customer_name" name="customer_name" autocomplete="name" data-checkout-required></div>
                    <div class="nesta-field"><label for="nesta_customer_email">Email address</label><input id="nesta_customer_email" type="email" name="customer_email" autocomplete="email" data-checkout-required></div>
                    <div class="nesta-field"><label for="nesta_customer_phone">Phone number</label><input id="nesta_customer_phone" type="tel" name="customer_phone" autocomplete="tel" data-checkout-required></div>
                    <div class="nesta-field nesta-payment-field"><label for="nesta_payment_gateway">Payment method</label>
                      <?php if ($paystack_ready || $opay_ready): ?><select id="nesta_payment_gateway" name="payment_gateway" data-checkout-required><?php if ($paystack_ready): ?><option value="paystack">Paystack <?php echo !empty($settings['paystack_test']) ? '(Test mode)' : ''; ?></option><?php endif; ?><?php if ($opay_ready): ?><option value="opay">OPay <?php echo !empty($settings['opay_test']) ? '(Test mode)' : ''; ?></option><?php endif; ?></select><?php else: ?><p class="nesta-payment-unavailable">Online payment is not configured yet. Please contact Nesta to complete your reservation.</p><?php endif; ?>
                    </div>
                  </div>
                  <button class="nesta-button nesta-booking-submit nesta-pay-submit" type="submit">Make Payment</button>
                  <div class="nesta-booking-message nesta-modal-message" role="status" aria-live="polite"></div>
                  <p class="nesta-secure-note">Your reservation is confirmed only after payment has been verified.</p>
                  <div class="nesta-payment-processing" hidden role="status" aria-live="polite">
                    <span class="nesta-processing-spinner" aria-hidden="true"></span>
                    <p class="nesta-processing-eyebrow">SECURE PAYMENT</p>
                    <h2>Confirming your booking</h2>
                    <p class="nesta-processing-message">We're securely verifying your payment with Paystack. Please keep this window open.</p>
                    <div class="nesta-processing-progress"><span></span></div>
                    <small>This usually takes a few seconds. Please don't pay again.</small>
                  </div>
                  <div class="nesta-receipt" hidden>
                    <button type="button" class="nesta-receipt-close" aria-label="Close receipt">×</button>
                    <div class="nesta-receipt-success"><span aria-hidden="true">✓</span><h2 id="nesta-receipt-title">Booking confirmed</h2><p>Your payment has been verified. Your receipt has also been sent to your email address. Present the QR code on your PDF receipt at the front desk for verification.</p></div>
                    <div class="nesta-receipt-details"></div>
                    <div class="nesta-receipt-actions">
                      <button type="button" class="nesta-button nesta-download-receipt">Download receipt (PDF)</button>
                      <a class="nesta-button nesta-book-another" href="<?php echo esc_url(get_post_type_archive_link('nesta_package')); ?>">Explore our space</a>
                    </div>
                  </div>
                    </div>
                  </div>
                </form>
              </section>
            </aside>
          </div>
        </div>
        <?php return ob_get_clean();
    }

    public function booking_shortcode($atts) {
        $package_id = absint($_GET['nesta_package'] ?? ($atts['package_id'] ?? 0));
        if (!$package_id || get_post_type($package_id)!=='nesta_package') return '<p>Please select a workspace package to continue.</p>';
        return $this->package_detail_shortcode(['package_id'=>$package_id]);
    }

    public function register_rest_routes() {
        register_rest_route('nesta-wsb/v1','/availability',['methods'=>'GET','callback'=>[$this,'rest_availability'],'permission_callback'=>'__return_true']);
        register_rest_route('nesta-wsb/v1','/availability/month',['methods'=>'GET','callback'=>[$this,'rest_month_availability'],'permission_callback'=>'__return_true']);
        register_rest_route('nesta-wsb/v1','/bookings',['methods'=>'POST','callback'=>[$this,'rest_create_booking'],'permission_callback'=>'__return_true']);
        register_rest_route('nesta-wsb/v1','/coupons/validate',['methods'=>'POST','callback'=>[$this,'rest_validate_coupon'],'permission_callback'=>'__return_true']);
        register_rest_route('nesta-wsb/v1','/payments/verify',['methods'=>'POST','callback'=>[$this,'rest_verify_payment'],'permission_callback'=>'__return_true']);
        register_rest_route('nesta-wsb/v1','/payments/webhook',['methods'=>'POST','callback'=>[$this,'rest_paystack_webhook'],'permission_callback'=>'__return_true']);
        register_rest_route('nesta-wsb/v1','/payments/opay-webhook',['methods'=>'POST','callback'=>[$this,'rest_opay_webhook'],'permission_callback'=>'__return_true']);
        register_rest_route('nesta-wsb/v1','/receipts/(?P<reference>[A-Za-z0-9-]+)',['methods'=>'GET','callback'=>[$this,'rest_download_receipt'],'permission_callback'=>'__return_true']);
        register_rest_route('nesta-wsb/v1','/receipts/verify/(?P<reference>[A-Za-z0-9-]+)',['methods'=>'GET','callback'=>[$this,'rest_verify_receipt_public'],'permission_callback'=>'__return_true']);
    }

    public function rest_availability($request) {
        global $wpdb;
        $package = absint($request['package_id']); $date = sanitize_text_field($request['date']);
        if (!$package || get_post_type($package) !== 'nesta_package' || !$this->valid_date($date)) return new WP_Error('invalid_request','Invalid package or date',['status'=>400]);
        $holiday = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}nesta_holidays WHERE start_date<=%s AND end_date>=%s AND is_closed=1 AND (scope='all' OR (scope='package' AND package_id=%d)) LIMIT 1",$date,$date,$package));
        $closed_days = (array)get_post_meta($package, '_nesta_closed_days', true);
        $weekday = (int)wp_date('w', strtotime($date));
        $closed_weekday = in_array($weekday, array_map('intval',$closed_days), true);
        return rest_ensure_response(['available'=>!$holiday && !$closed_weekday,'holiday'=>$holiday ? $holiday->title : null,'reason'=>$holiday ? 'Public holiday' : ($closed_weekday ? 'This workspace is not open on this weekday.' : '')]);
    }

    /** Return availability for an entire visible calendar month in one request. */
    public function rest_month_availability($request) {
        global $wpdb;
        $package = absint($request['package_id']);
        $month = sanitize_text_field($request['month']);
        $period = sanitize_key($request['period'] ?: 'day');
        $duration = max(1, min(12, absint($request['duration'] ?: 1)));
        if (!$package || get_post_type($package) !== 'nesta_package' || !preg_match('/^\\d{4}-\\d{2}$/', $month) || !in_array($period, ['hour','day','week','month'], true)) {
            return new WP_Error('invalid_request', 'Invalid package or calendar month.', ['status'=>400]);
        }
        $first = DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01');
        if (!$first || $first->format('Y-m') !== $month) return new WP_Error('invalid_month', 'Invalid calendar month.', ['status'=>400]);
        $last = $first->modify('last day of this month');
        $today = current_time('Y-m-d');
        $capacity = (int)get_post_meta($package, '_nesta_capacity', true);
        $closed_days = array_map('intval', (array)get_post_meta($package, '_nesta_closed_days', true));
        $maxEnd = $last->modify('+12 months')->format('Y-m-d');
        $holidayRows = $wpdb->get_results($wpdb->prepare(
            "SELECT title,start_date,end_date FROM {$wpdb->prefix}nesta_holidays WHERE is_closed=1 AND start_date<=%s AND end_date>=%s AND (scope='all' OR (scope='package' AND package_id=%d))",
            $maxEnd, $first->format('Y-m-d'), $package
        ));
        $bookings = $wpdb->get_results($wpdb->prepare(
            "SELECT start_date,end_date,quantity,status,expires_at FROM {$wpdb->prefix}nesta_bookings WHERE package_id=%d AND start_date<=%s AND end_date>=%s AND (status='confirmed' OR (status='pending_payment' AND expires_at>%s))",
            $package, $maxEnd, $first->format('Y-m-d'), current_time('mysql')
        ));
        $days = [];
        for ($cursor = $first; $cursor <= $last; $cursor = $cursor->modify('+1 day')) {
            $date = $cursor->format('Y-m-d');
            $endDate = $this->booking_end_date($date, $period, $duration);
            if (!$endDate) $endDate = $date;
            $reason = '';
            if ($date < $today) $reason = 'Past date';
            $rangeStart = $period === 'week' || $period === 'month' ? $date : $date;
            $rangeEnd = $period === 'week' || $period === 'month' ? $date : $endDate;
            if (!$reason) {
                for ($check = new DateTimeImmutable($rangeStart); $check <= new DateTimeImmutable($rangeEnd); $check = $check->modify('+1 day')) {
                    $checkDate = $check->format('Y-m-d');
                    if (in_array((int)$check->format('w'), $closed_days, true)) { $reason = 'This workspace is closed on one or more selected dates.'; break; }
                    foreach ($holidayRows as $holiday) {
                        if ($holiday->start_date <= $checkDate && $holiday->end_date >= $checkDate) { $reason = $holiday->title ?: 'Public holiday'; break 2; }
                    }
                }
            }
            if (!$reason && $capacity > 0) {
                $occupied = 0;
                foreach ($bookings as $booking) {
                    if ($booking->start_date <= $endDate && $booking->end_date >= $date) $occupied += (int)$booking->quantity;
                }
                if ($occupied >= $capacity) $reason = 'Fully booked';
            }
            $days[] = ['date'=>$date, 'available'=>$reason === '', 'reason'=>$reason];
        }
        return rest_ensure_response(['month'=>$month, 'days'=>$days]);
    }

    public function rest_validate_coupon($request) {
        $data = $request->get_json_params();
        $code = strtoupper(sanitize_text_field($data['code'] ?? ''));
        $subtotal = max(0, (float)($data['subtotal'] ?? 0));
        $coupon = $this->find_coupon($code);
        if (!$coupon) return new WP_Error('invalid_coupon','This coupon is invalid or inactive.',['status'=>404]);
        $expiry = get_post_meta($coupon->ID, '_nesta_coupon_expiry', true);
        if ($expiry && $expiry < current_time('Y-m-d')) return new WP_Error('expired_coupon','This coupon has expired.',['status'=>400]);
        $limit = (int)get_post_meta($coupon->ID, '_nesta_coupon_limit', true);
        $used = (int)get_post_meta($coupon->ID, '_nesta_coupon_used', true);
        if ($limit > 0 && $used >= $limit) return new WP_Error('coupon_limit','This coupon has reached its usage limit.',['status'=>400]);
        $type = get_post_meta($coupon->ID, '_nesta_coupon_type', true) ?: 'percent';
        $value = (float)get_post_meta($coupon->ID, '_nesta_coupon_value', true);
        $discount = $type === 'percent' ? $subtotal * min(100,$value) / 100 : min($subtotal,$value);
        return rest_ensure_response(['valid'=>true,'code'=>$code,'discount'=>round($discount,2),'message'=>'Coupon applied successfully.']);
    }

    private function find_coupon($code) {
        if (!$code) return false;
        $matches = get_posts(['post_type'=>'nesta_coupon','post_status'=>'publish','posts_per_page'=>100,'fields'=>'all']);
        foreach ($matches as $coupon) {
            if (strtoupper(trim($coupon->post_title)) === $code) return $coupon;
            $stored = strtoupper((string)get_post_meta($coupon->ID, '_nesta_coupon_code', true));
            if ($stored && $stored === $code) return $coupon;
        }
        return false;
    }

    public function rest_create_booking($request) {
        $data = $request->get_json_params();
        $package = absint($data['package_id'] ?? 0); $name = sanitize_text_field($data['customer_name'] ?? ''); $email = sanitize_email($data['customer_email'] ?? ''); $phone = sanitize_text_field($data['customer_phone'] ?? '');
        $start = sanitize_text_field($data['start_date'] ?? ''); $end = sanitize_text_field($data['end_date'] ?? '');
        if (!$package || get_post_type($package)!=='nesta_package' || !$name || !is_email($email) || !$phone || !$this->valid_date($start) || !$this->valid_date($end) || $end < $start || empty($data['accept_terms'])) return new WP_Error('invalid_booking','Please complete all booking details and accept the terms.',['status'=>400]);
        $period = sanitize_key($data['period'] ?? ''); $allowed = ['hour','day','week','month'];
        if (!in_array($period,$allowed,true)) return new WP_Error('invalid_period','Please select an available booking plan.',['status'=>400]);
        $prices = get_post_meta($package,'_nesta_prices',true); $unit_price = (float)($prices[$period] ?? 0);
        if ($unit_price <= 0) return new WP_Error('price_unavailable','This booking option is not currently available.',['status'=>400]);
        if ($period === 'hour') {
            if ($start !== $end) return new WP_Error('invalid_hour_date','Hourly bookings must be for a single date.',['status'=>400]);
            $start_time = sanitize_text_field($data['start_time'] ?? ''); $end_time = sanitize_text_field($data['end_time'] ?? '');
            if (!$this->valid_time($start_time) || !$this->valid_time($end_time) || $end_time <= $start_time) return new WP_Error('invalid_time','Please choose a valid start and end time.',['status'=>400]);
            $business_hours = $this->settings();
            $opening_time = sanitize_text_field($business_hours['business_open'] ?? '08:00') ?: '08:00';
            $closing_time = sanitize_text_field($business_hours['business_close'] ?? '18:00') ?: '18:00';
            if ($start_time < $opening_time || $end_time > $closing_time) return new WP_Error('outside_business_hours','Hourly bookings are only available between '.date('g:i A',strtotime($opening_time)).' and '.date('g:i A',strtotime($closing_time)).'. Please choose a time within our operating hours.',['status'=>400]);
            $hours = (strtotime($end_time) - strtotime($start_time)) / 3600;
            if ($hours <= 0 || $hours > 12) return new WP_Error('invalid_duration','Hourly bookings must be between 1 and 12 hours.',['status'=>400]);
            $units = (int)ceil($hours);
        } else {
            $start_time = null; $end_time = null;
            $duration = isset($data['duration']) ? absint($data['duration']) : 1;
            if ($duration < 1 || $duration > 12) return new WP_Error('invalid_duration','Choose a duration between 1 and 12 booking periods.',['status'=>400]);
            $expected_end = $this->booking_end_date($start, $period, $duration);
            if (!$expected_end || $end !== $expected_end) {
                return new WP_Error('invalid_booking_dates','The selected end date does not match the chosen booking duration. Please refresh the dates and try again.',['status'=>400]);
            }
            // Charge by the selected number of calendar units. Never infer
            // months from approximate 30-day blocks.
            $units = $duration;
        }
        // Membership periods may span Sundays/public holidays; only their chosen start date must be open. Day/hour bookings must use open dates throughout.
        $closed = in_array($period, ['week','month'], true) ? $this->date_range_has_closure($package,$start,$start) : $this->date_range_has_closure($package,$start,$end);
        if ($closed) return new WP_Error('closed_date','The selected date range includes a day when this workspace is closed. Please choose other dates.',['status'=>409]);
        global $wpdb;
        $capacity = (int)get_post_meta($package, '_nesta_capacity', true);
        if ($capacity > 0) {
            $now = current_time('mysql');
            $occupied = (int)$wpdb->get_var($wpdb->prepare(
                "SELECT COALESCE(SUM(quantity),0) FROM {$wpdb->prefix}nesta_bookings WHERE package_id=%d AND start_date<=%s AND end_date>=%s AND (status='confirmed' OR (status='pending_payment' AND expires_at>%s))",
                $package, $end, $start, $now
            ));
            if ($occupied >= $capacity) return new WP_Error('no_capacity','Sorry, this workspace is fully booked for the selected dates. Please choose another date.',['status'=>409]);
        }
        $subtotal = $unit_price * $units; $coupon_code = strtoupper(sanitize_text_field($data['coupon_code'] ?? '')); $discount = 0;
        if ($coupon_code) {
            $coupon = $this->find_coupon($coupon_code);
            if (!$coupon) return new WP_Error('invalid_coupon','The coupon code is invalid.',['status'=>400]);
            $expiry = get_post_meta($coupon->ID,'_nesta_coupon_expiry',true); $limit=(int)get_post_meta($coupon->ID,'_nesta_coupon_limit',true); $used=(int)get_post_meta($coupon->ID,'_nesta_coupon_used',true);
            if (($expiry && $expiry < current_time('Y-m-d')) || ($limit>0 && $used >= $limit)) return new WP_Error('invalid_coupon','This coupon is expired or has reached its usage limit.',['status'=>400]);
            $type=get_post_meta($coupon->ID,'_nesta_coupon_type',true) ?: 'percent'; $value=(float)get_post_meta($coupon->ID,'_nesta_coupon_value',true);
            $discount = $type==='percent' ? $subtotal*min(100,$value)/100 : min($subtotal,$value);
        }
        $total = max(0,$subtotal-$discount);
        $ref = 'NSTA-'.strtoupper(wp_generate_password(12,false,false)); $now = current_time('mysql');
        $expires_at = wp_date('Y-m-d H:i:s', current_time('timestamp') + (20 * MINUTE_IN_SECONDS));
        $ok = $wpdb->insert($wpdb->prefix.'nesta_bookings',[
            'booking_ref'=>$ref,'package_id'=>$package,'customer_name'=>$name,'customer_email'=>$email,'customer_phone'=>$phone,'start_date'=>$start,'end_date'=>$end,
            'period'=>$period,'duration'=>($period==='hour' ? $units : $duration),'start_time'=>$start_time,'end_time'=>$end_time,'quantity'=>1,'amount'=>(int)round($total*100),'discount_amount'=>(int)round($discount*100),'coupon_code'=>$coupon_code ?: null,'expires_at'=>$expires_at,
            'currency'=>'NGN','status'=>'pending_payment','payment_status'=>'unpaid','created_at'=>$now,'updated_at'=>$now
        ]);
        if (!$ok) return new WP_Error('booking_error','We could not create your booking. Please try again.',['status'=>500]);
        $booking_id = (int)$wpdb->insert_id;
        $gateway = sanitize_key($data['payment_gateway'] ?? '');
        if ($gateway === 'paystack') {
            $settings = $this->settings();
            $test_keys_match = strpos((string)$settings['paystack_public'],'pk_test_')===0 && strpos((string)$settings['paystack_secret'],'sk_test_')===0;
            $live_keys_match = strpos((string)$settings['paystack_public'],'pk_live_')===0 && strpos((string)$settings['paystack_secret'],'sk_live_')===0;
            $mode_matches = !empty($settings['paystack_test']) ? $test_keys_match : $live_keys_match;
            if (empty($settings['paystack_enabled']) || empty($settings['paystack_public']) || empty($settings['paystack_secret']) || !$mode_matches) {
                return new WP_Error('gateway_not_configured','Paystack is not fully configured or the API key type does not match the selected test/live mode. No payment has been taken.',['status'=>503]);
            }
            $initialise = wp_remote_post('https://api.paystack.co/transaction/initialize', [
                'timeout'=>30,
                'headers'=>['Authorization'=>'Bearer '.$settings['paystack_secret'],'Content-Type'=>'application/json','Cache-Control'=>'no-cache'],
                'body'=>wp_json_encode([
                    'email'=>$email,
                    'amount'=>(int)round($total*100),
                    'currency'=>'NGN',
                    'reference'=>$ref,
                    'callback_url'=>add_query_arg('nesta_payment_return','1',get_permalink($package)),
                    'metadata'=>['booking_reference'=>$ref,'package_id'=>$package,'customer_name'=>$name]
                ])
            ]);
            if (is_wp_error($initialise)) {
                $wpdb->delete($wpdb->prefix.'nesta_bookings',['booking_ref'=>$ref]);
                return new WP_Error('payment_initialisation_failed','We could not connect to Paystack. Please try again. No payment has been taken.',['status'=>502]);
            }
            $initialise_body = json_decode(wp_remote_retrieve_body($initialise),true);
            if (wp_remote_retrieve_response_code($initialise)>=300 || empty($initialise_body['status']) || empty($initialise_body['data']['access_code'])) {
                $wpdb->update($wpdb->prefix.'nesta_bookings',['status'=>'payment_initialization_failed','updated_at'=>current_time('mysql')],['id'=>$booking_id]);
                return new WP_Error('payment_initialisation_failed',sanitize_text_field($initialise_body['message'] ?? 'Paystack could not prepare checkout. Please try again.'),['status'=>502]);
            }
            $payment_saved = $wpdb->insert($wpdb->prefix.'nesta_payments',[
                'booking_id'=>$booking_id,'gateway'=>'paystack','transaction_ref'=>$ref,
                'amount'=>(int)round($total*100),'status'=>'initiated','raw_response'=>wp_json_encode($initialise_body),'created_at'=>$now
            ]);
            if (!$payment_saved) {
                $wpdb->update($wpdb->prefix.'nesta_bookings',['status'=>'payment_initialization_failed','updated_at'=>current_time('mysql')],['id'=>$booking_id]);
                return new WP_Error('payment_record_failed','We could not save the payment session. Please contact Nesta before trying again.',['status'=>500]);
            }
            $this->email_team_booking_notification($booking_id, 'new_booking');
            return rest_ensure_response([
                'booking_ref'=>$ref,'subtotal'=>round($subtotal,2),'discount'=>round($discount,2),'total'=>round($total,2),
                'payment'=>['gateway'=>'paystack','reference'=>$ref,'access_code'=>sanitize_text_field($initialise_body['data']['access_code']),'amount'=>(int)round($total*100)],
                'message'=>'Your booking is ready. Complete payment in the secure Paystack window.'
            ]);
        }
        if ($gateway === 'opay') {
            $settings = $this->settings();
            if (empty($settings['opay_enabled']) || empty($settings['opay_merchant_id']) || empty($settings['opay_public_key']) || empty($settings['opay_private_key'])) {
                return new WP_Error('gateway_not_configured','OPay is not fully configured. No payment has been taken.',['status'=>503]);
            }
            $return_url = add_query_arg(['nesta_opay_return'=>'1','reference'=>$ref],get_permalink($package));
            $callback_url = rest_url('nesta-wsb/v1/payments/opay-webhook');
            $plan_names = ['hour'=>'Hourly plan','day'=>'Daily plan','week'=>'Weekly plan','month'=>'Monthly plan'];
            $opay_payload = [
                'country'=>'NG',
                'reference'=>$ref,
                'amount'=>['total'=>(int)round($total*100),'currency'=>'NGN'],
                'returnUrl'=>$return_url,
                'callbackUrl'=>$callback_url,
                'cancelUrl'=>add_query_arg('nesta_opay_cancelled','1',$return_url),
                'expireAt'=>30,
                'userInfo'=>['userEmail'=>$email,'userMobile'=>$phone,'userName'=>$name],
                'product'=>['name'=>get_the_title($package),'description'=>($plan_names[$period] ?? ucfirst($period).' plan').' · '.$this->booking_duration_label($period,$duration)]
            ];
            $endpoint = !empty($settings['opay_test'])
                ? 'https://testapi.opaycheckout.com/api/v1/international/cashier/create'
                : 'https://liveapi.opaycheckout.com/api/v1/international/cashier/create';
            $initialise = wp_remote_post($endpoint,[
                'timeout'=>30,
                'headers'=>['Authorization'=>'Bearer '.$settings['opay_public_key'],'MerchantId'=>$settings['opay_merchant_id'],'Content-Type'=>'application/json','Accept'=>'application/json'],
                'body'=>wp_json_encode($opay_payload)
            ]);
            if (is_wp_error($initialise)) {
                $wpdb->update($wpdb->prefix.'nesta_bookings',['status'=>'payment_initialization_failed','updated_at'=>current_time('mysql')],['id'=>$booking_id]);
                return new WP_Error('payment_initialisation_failed','We could not connect to OPay. Please try again. No payment has been taken.',['status'=>502]);
            }
            $opay_body = json_decode(wp_remote_retrieve_body($initialise),true);
            if (wp_remote_retrieve_response_code($initialise)>=300 || ($opay_body['code'] ?? '')!=='00000' || empty($opay_body['data']['cashierUrl'])) {
                $wpdb->update($wpdb->prefix.'nesta_bookings',['status'=>'payment_initialization_failed','updated_at'=>current_time('mysql')],['id'=>$booking_id]);
                return new WP_Error('payment_initialisation_failed',sanitize_text_field($opay_body['message'] ?? 'OPay could not prepare checkout. Please try again. No payment has been taken.'),['status'=>502]);
            }
            $payment_saved = $wpdb->insert($wpdb->prefix.'nesta_payments',[
                'booking_id'=>$booking_id,'gateway'=>'opay','transaction_ref'=>$ref,
                'amount'=>(int)round($total*100),'status'=>'initiated','raw_response'=>wp_json_encode($opay_body),'created_at'=>$now
            ]);
            if (!$payment_saved) {
                $wpdb->update($wpdb->prefix.'nesta_bookings',['status'=>'payment_initialization_failed','updated_at'=>current_time('mysql')],['id'=>$booking_id]);
                return new WP_Error('payment_record_failed','We could not save the OPay payment session. Please contact Nesta before trying again.',['status'=>500]);
            }
            $this->email_team_booking_notification($booking_id, 'new_booking');
            return rest_ensure_response([
                'booking_ref'=>$ref,'subtotal'=>round($subtotal,2),'discount'=>round($discount,2),'total'=>round($total,2),
                'payment'=>['gateway'=>'opay','reference'=>$ref,'checkout_url'=>esc_url_raw($opay_body['data']['cashierUrl']),'amount'=>(int)round($total*100)],
                'message'=>'Your booking is ready. Continue to the secure OPay checkout page.'
            ]);
        }
        if ($gateway && !in_array($gateway,['paystack','opay'],true)) return new WP_Error('unsupported_gateway','That payment method is not available yet.',['status'=>400]);
        $this->email_team_booking_notification($booking_id, 'new_booking');
        return rest_ensure_response(['booking_ref'=>$ref,'subtotal'=>round($subtotal,2),'discount'=>round($discount,2),'total'=>round($total,2),'message'=>'Your booking request has been saved, but online payment is not available yet. No payment has been taken. Please contact Nesta to complete this reservation.']);
    }

    public function rest_verify_payment($request) {
        $data = $request->get_json_params();
        $reference = sanitize_text_field($data['reference'] ?? '');
        if (!$reference) return new WP_Error('missing_reference','A payment reference is required.',['status'=>400]);
        global $wpdb;
        $gateway = $wpdb->get_var($wpdb->prepare("SELECT gateway FROM {$wpdb->prefix}nesta_payments WHERE transaction_ref=%s LIMIT 1",$reference));
        if ($gateway === 'opay') {
            $receipt = $this->verify_opay_transaction($reference);
        } else {
            $receipt = $this->verify_paystack_transaction($reference);
        }
        if (is_wp_error($receipt)) return $receipt;
        return rest_ensure_response(['success'=>true,'receipt'=>$receipt]);
    }

    public function rest_opay_webhook($request) {
        $event = $request->get_json_params();
        $payload = is_array($event) ? ($event['payload'] ?? []) : [];
        $reference = sanitize_text_field($payload['reference'] ?? '');
        if (!$reference || ($event['type'] ?? '') !== 'transaction-status') return rest_ensure_response(['received'=>true]);
        // Never trust the callback alone: independently query OPay's signed status API.
        $result = $this->verify_opay_transaction($reference);
        if (is_wp_error($result) && !in_array($result->get_error_code(),['payment_pending','payment_failed'],true)) return $result;
        return rest_ensure_response(['received'=>true]);
    }

    public function rest_paystack_webhook($request) {
        $settings = $this->settings();
        if (empty($settings['paystack_secret'])) return new WP_Error('gateway_not_configured','Paystack webhook is not configured.',['status'=>503]);
        $signature = (string)$request->get_header('x-paystack-signature');
        $expected = hash_hmac('sha512',$request->get_body(),$settings['paystack_secret']);
        if (!$signature || !hash_equals($expected,$signature)) return new WP_Error('invalid_signature','Invalid Paystack signature.',['status'=>401]);
        $event = json_decode($request->get_body(),true);
        $event_type = is_array($event) ? (string)($event['event'] ?? '') : '';
        if (!in_array($event_type,['charge.success','charge.failed'],true)) return rest_ensure_response(['received'=>true]);
        $reference = sanitize_text_field($event['data']['reference'] ?? '');
        if ($reference) {
            $result = $this->verify_paystack_transaction($reference);
            if (is_wp_error($result) && !in_array($result->get_error_code(),['payment_pending','payment_failed'],true)) return $result;
        }
        return rest_ensure_response(['received'=>true]);
    }

    private function verify_paystack_transaction($reference) {
        global $wpdb;
        $payment_table = $wpdb->prefix.'nesta_payments';
        $booking_table = $wpdb->prefix.'nesta_bookings';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT p.id AS payment_id,p.amount AS payment_amount,p.status AS payment_record_status,p.gateway_transaction_id,b.id AS booking_id,b.booking_ref,b.package_id,b.customer_name,b.customer_email,b.customer_phone,b.start_date,b.end_date,b.period,b.duration,b.start_time,b.end_time,b.coupon_code,b.amount AS booking_amount,b.currency,b.status AS booking_status,b.payment_status,b.gateway,b.created_at
             FROM $payment_table p INNER JOIN $booking_table b ON b.id=p.booking_id WHERE p.transaction_ref=%s AND p.gateway='paystack' LIMIT 1",
            $reference
        ));
        if (!$row) return new WP_Error('unknown_reference','We could not find a booking for this payment reference.',['status'=>404]);
        if ($row->payment_status === 'paid' && $row->booking_status === 'confirmed') return $this->receipt_payload($row);
        $settings = $this->settings();
        if (empty($settings['paystack_secret'])) return new WP_Error('gateway_not_configured','Paystack verification is not configured.',['status'=>503]);
        $response = wp_remote_get('https://api.paystack.co/transaction/verify/'.rawurlencode($reference),[
            'timeout'=>30,
            'headers'=>['Authorization'=>'Bearer '.$settings['paystack_secret'],'Cache-Control'=>'no-cache']
        ]);
        if (is_wp_error($response)) return new WP_Error('verification_unavailable','We could not verify the payment just yet. Please wait a moment and try again.',['status'=>503]);
        $body = json_decode(wp_remote_retrieve_body($response),true);
        $transaction = $body['data'] ?? [];
        if (wp_remote_retrieve_response_code($response)>=300 || empty($body['status']) || empty($transaction)) return new WP_Error('verification_failed','Paystack could not verify this transaction.',['status'=>502]);
        if (($transaction['reference'] ?? '') !== $reference) return new WP_Error('verification_failed','Paystack returned a different payment reference.',['status'=>409]);
        $transaction_status = strtolower((string)($transaction['status'] ?? ''));
        if (in_array($transaction_status,['failed','abandoned'],true)) {
            $wpdb->update($payment_table,['status'=>'failed','raw_response'=>wp_json_encode($body)],['id'=>(int)$row->payment_id]);
            $failed = $wpdb->update($booking_table,['status'=>'payment_failed','updated_at'=>current_time('mysql')],['id'=>(int)$row->booking_id,'status'=>'pending_payment','payment_status'=>'unpaid']);
            if ($failed === 1) $this->email_team_booking_notification((int)$row->booking_id, 'payment_failed');
            return new WP_Error('payment_failed','Paystack reports that this payment was not completed. You can return to checkout and try again.',['status'=>409]);
        }
        if ($transaction_status !== 'success') return new WP_Error('payment_pending','Payment has not been confirmed by Paystack yet.',['status'=>409]);
        if ((int)($transaction['amount'] ?? 0) !== (int)$row->payment_amount || strtoupper((string)($transaction['currency'] ?? '')) !== 'NGN') {
            return new WP_Error('payment_amount_mismatch','The verified payment amount or currency does not match this booking. Please contact Nesta.',['status'=>409]);
        }
        $wpdb->update($payment_table,[
            'status'=>'success',
            'gateway_transaction_id'=>sanitize_text_field((string)($transaction['id'] ?? '')),
            'raw_response'=>wp_json_encode($body)
        ],['id'=>(int)$row->payment_id]);
        $updated = $wpdb->update($booking_table,[
            'status'=>'confirmed','payment_status'=>'paid','gateway'=>'paystack','updated_at'=>current_time('mysql')
        ],['id'=>(int)$row->booking_id,'payment_status'=>'unpaid']);
        if ($updated === 1) {
            if (!empty($row->coupon_code)) {
                $coupon = $this->find_coupon(strtoupper($row->coupon_code));
                if ($coupon) update_post_meta($coupon->ID,'_nesta_coupon_used',(int)get_post_meta($coupon->ID,'_nesta_coupon_used',true)+1);
            }
            $fresh = $wpdb->get_row($wpdb->prepare(
                "SELECT p.id AS payment_id,p.amount AS payment_amount,p.status AS payment_record_status,p.gateway_transaction_id,b.id AS booking_id,b.booking_ref,b.package_id,b.customer_name,b.customer_email,b.customer_phone,b.start_date,b.end_date,b.period,b.duration,b.start_time,b.end_time,b.amount AS booking_amount,b.currency,b.status AS booking_status,b.payment_status,b.gateway,b.created_at
                 FROM $payment_table p INNER JOIN $booking_table b ON b.id=p.booking_id WHERE p.transaction_ref=%s LIMIT 1",
                $reference
            ));
            $this->email_booking_receipt($fresh);
            $this->email_team_booking_notification((int)$fresh->booking_id, 'payment_confirmed');
            $row = $fresh;
        } else {
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT p.id AS payment_id,p.amount AS payment_amount,p.status AS payment_record_status,p.gateway_transaction_id,b.id AS booking_id,b.booking_ref,b.package_id,b.customer_name,b.customer_email,b.customer_phone,b.start_date,b.end_date,b.period,b.duration,b.start_time,b.end_time,b.amount AS booking_amount,b.currency,b.status AS booking_status,b.payment_status,b.gateway,b.created_at
                 FROM $payment_table p INNER JOIN $booking_table b ON b.id=p.booking_id WHERE p.transaction_ref=%s LIMIT 1",
                $reference
            ));
        }
        return $this->receipt_payload($row);
    }


    private function verify_opay_transaction($reference) {
        global $wpdb;
        $payment_table = $wpdb->prefix.'nesta_payments';
        $booking_table = $wpdb->prefix.'nesta_bookings';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT p.id AS payment_id,p.amount AS payment_amount,p.status AS payment_record_status,p.gateway_transaction_id,b.id AS booking_id,b.booking_ref,b.package_id,b.customer_name,b.customer_email,b.customer_phone,b.start_date,b.end_date,b.period,b.duration,b.start_time,b.end_time,b.coupon_code,b.amount AS booking_amount,b.currency,b.status AS booking_status,b.payment_status,b.gateway,b.created_at
             FROM $payment_table p INNER JOIN $booking_table b ON b.id=p.booking_id WHERE p.transaction_ref=%s AND p.gateway='opay' LIMIT 1",
            $reference
        ));
        if (!$row) return new WP_Error('unknown_reference','We could not find an OPay booking for this payment reference.',['status'=>404]);
        if ($row->payment_status === 'paid' && $row->booking_status === 'confirmed') return $this->receipt_payload($row);
        $settings = $this->settings();
        if (empty($settings['opay_merchant_id']) || empty($settings['opay_private_key'])) return new WP_Error('gateway_not_configured','OPay payment verification is not configured.',['status'=>503]);
        $payload = ['country'=>'NG','reference'=>$reference];
        $body_json = wp_json_encode($payload);
        $signature = hash_hmac('sha512',$body_json,$settings['opay_private_key']);
        $endpoint = !empty($settings['opay_test'])
            ? 'https://testapi.opaycheckout.com/api/v1/international/cashier/status'
            : 'https://liveapi.opaycheckout.com/api/v1/international/cashier/status';
        $response = wp_remote_post($endpoint,[
            'timeout'=>30,
            'headers'=>['Authorization'=>'Bearer '.$signature,'MerchantId'=>$settings['opay_merchant_id'],'Content-Type'=>'application/json','Accept'=>'application/json'],
            'body'=>$body_json
        ]);
        if (is_wp_error($response)) return new WP_Error('verification_unavailable','We could not verify your OPay payment just yet. Please try again shortly.',['status'=>503]);
        $status_body = json_decode(wp_remote_retrieve_body($response),true);
        $transaction = $status_body['data'] ?? [];
        if (wp_remote_retrieve_response_code($response)>=300 || ($status_body['code'] ?? '')!=='00000' || !is_array($transaction)) {
            return new WP_Error('verification_failed',sanitize_text_field($status_body['message'] ?? 'OPay could not verify this payment.'),['status'=>502]);
        }
        if (($transaction['reference'] ?? '') !== $reference) return new WP_Error('verification_failed','OPay returned a different payment reference.',['status'=>409]);
        $status = strtoupper((string)($transaction['status'] ?? ''));
        if ($status === 'FAIL' || $status === 'CLOSE') {
            $wpdb->update($payment_table,['status'=>'failed','raw_response'=>wp_json_encode($status_body)],['id'=>(int)$row->payment_id]);
            $failed = $wpdb->update($booking_table,['status'=>'payment_failed','updated_at'=>current_time('mysql')],['id'=>(int)$row->booking_id,'status'=>'pending_payment','payment_status'=>'unpaid']);
            if ($failed === 1) $this->email_team_booking_notification((int)$row->booking_id, 'payment_failed');
            return new WP_Error('payment_failed','OPay reports that this payment was not completed. You can return to checkout and try again.',['status'=>409]);
        }
        if ($status !== 'SUCCESS') return new WP_Error('payment_pending','OPay has not confirmed this payment yet.',['status'=>409]);
        $paid_amount = (int)($transaction['amount']['total'] ?? 0);
        $currency = strtoupper((string)($transaction['amount']['currency'] ?? ''));
        if ($paid_amount !== (int)$row->payment_amount || $currency !== 'NGN') {
            return new WP_Error('payment_amount_mismatch','The verified OPay amount or currency does not match this booking. Please contact Nesta.',['status'=>409]);
        }
        $transaction_id = sanitize_text_field((string)($transaction['orderNo'] ?? $transaction['transactionId'] ?? ''));
        $wpdb->update($payment_table,['status'=>'success','gateway_transaction_id'=>$transaction_id,'raw_response'=>wp_json_encode($status_body)],['id'=>(int)$row->payment_id]);
        $updated = $wpdb->update($booking_table,['status'=>'confirmed','payment_status'=>'paid','gateway'=>'opay','updated_at'=>current_time('mysql')],['id'=>(int)$row->booking_id,'payment_status'=>'unpaid']);
        if ($updated === 1) {
            if (!empty($row->coupon_code)) {
                $coupon = $this->find_coupon(strtoupper($row->coupon_code));
                if ($coupon) update_post_meta($coupon->ID,'_nesta_coupon_used',(int)get_post_meta($coupon->ID,'_nesta_coupon_used',true)+1);
            }
            $fresh = $wpdb->get_row($wpdb->prepare(
                "SELECT p.id AS payment_id,p.amount AS payment_amount,p.status AS payment_record_status,p.gateway_transaction_id,b.id AS booking_id,b.booking_ref,b.package_id,b.customer_name,b.customer_email,b.customer_phone,b.start_date,b.end_date,b.period,b.duration,b.start_time,b.end_time,b.amount AS booking_amount,b.currency,b.status AS booking_status,b.payment_status,b.gateway,b.created_at
                 FROM $payment_table p INNER JOIN $booking_table b ON b.id=p.booking_id WHERE p.transaction_ref=%s LIMIT 1",
                $reference
            ));
            $this->email_booking_receipt($fresh);
            $this->email_team_booking_notification((int)$fresh->booking_id, 'payment_confirmed');
            $row = $fresh;
        } else {
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT p.id AS payment_id,p.amount AS payment_amount,p.status AS payment_record_status,p.gateway_transaction_id,b.id AS booking_id,b.booking_ref,b.package_id,b.customer_name,b.customer_email,b.customer_phone,b.start_date,b.end_date,b.period,b.duration,b.start_time,b.end_time,b.amount AS booking_amount,b.currency,b.status AS booking_status,b.payment_status,b.gateway,b.created_at
                 FROM $payment_table p INNER JOIN $booking_table b ON b.id=p.booking_id WHERE p.transaction_ref=%s LIMIT 1",
                $reference
            ));
        }
        return $this->receipt_payload($row);
    }

    private function receipt_payload($row) {
        return [
            'reference'=>$row->booking_ref,
            'customer_name'=>$row->customer_name,
            'customer_email'=>$row->customer_email,
            'customer_phone'=>$row->customer_phone,
            'package'=>get_the_title($row->package_id),
            'plan'=>ucfirst($row->period).' plan',
            'duration'=>(int)$row->duration,
            'duration_label'=>$this->booking_duration_label($row->period, $row->duration),
            'time'=>$this->booking_time_label($row->start_time ?? null, $row->end_time ?? null),
            'start_date'=>$row->start_date,
            'end_date'=>$row->end_date,
            'start_display'=>$this->booking_schedule_date($row, 'start_date'),
            'end_display'=>$this->booking_schedule_date($row, 'end_date'),
            'amount'=>number_format_i18n(((int)$row->booking_amount)/100),
            'currency'=>'NGN',
            'gateway'=>($row->gateway === 'opay' ? 'OPay' : 'Paystack'),
            'transaction_id'=>$row->gateway_transaction_id,
            'paid_at'=>current_time('mysql')
        ];
    }

    private function email_booking_receipt($row) {
        if (!$row || !is_email($row->customer_email)) return;
        $receipt = $this->receipt_payload($row);
        $subject = 'Your Nesta Workspace booking receipt — '.$receipt['reference'];
        $logo_id = absint(get_theme_mod('custom_logo'));
        $logo_url = $logo_id ? wp_get_attachment_image_url($logo_id, 'full') : '';
        $brand_header = $logo_url
            ? '<img src="'.esc_url($logo_url).'" alt="Nesta Workspace" style="display:block;max-width:190px;max-height:64px;width:auto;height:auto;object-fit:contain">'
            : '<strong style="font-size:24px;letter-spacing:-.5px;color:#fff">nesta</strong>';
        $html = '<div style="font-family:Arial,sans-serif;max-width:620px;margin:0 auto;color:#25271f;background:#fff"><div style="padding:26px 28px;background:#52593a;color:#fff">'.$brand_header.'<p style="margin:12px 0 0;color:#fff">Booking payment receipt</p></div><div style="padding:28px;border:1px solid #e5e7df"><p>Hello '.esc_html($receipt['customer_name']).',</p><p>Your payment has been verified and your workspace booking is confirmed. Thank you for choosing Nesta Workspace.</p><h2 style="color:#52593a">Booking details</h2><table style="width:100%;border-collapse:collapse"><tr><td style="padding:9px;border-bottom:1px solid #eee">Reference</td><td style="padding:9px;border-bottom:1px solid #eee"><strong>'.esc_html($receipt['reference']).'</strong></td></tr><tr><td style="padding:9px;border-bottom:1px solid #eee">Space</td><td style="padding:9px;border-bottom:1px solid #eee">'.esc_html($receipt['package']).'</td></tr><tr><td style="padding:9px;border-bottom:1px solid #eee">Plan</td><td style="padding:9px;border-bottom:1px solid #eee">'.esc_html($receipt['plan']).'</td></tr><tr><td style="padding:9px;border-bottom:1px solid #eee">Duration</td><td style="padding:9px;border-bottom:1px solid #eee">'.esc_html($receipt['duration_label']).'</td></tr><tr><td style="padding:9px;border-bottom:1px solid #eee">Start date</td><td style="padding:9px;border-bottom:1px solid #eee">'.esc_html($receipt['start_display']).'</td></tr><tr><td style="padding:9px;border-bottom:1px solid #eee">End date</td><td style="padding:9px;border-bottom:1px solid #eee">'.esc_html($receipt['end_display']).'</td></tr><tr><td style="padding:9px;border-bottom:1px solid #eee">Payment method</td><td style="padding:9px;border-bottom:1px solid #eee">'.esc_html($receipt['gateway']).'</td></tr><tr><td style="padding:9px">Amount paid</td><td style="padding:9px"><strong>NGN '.esc_html($receipt['amount']).'</strong></td></tr></table><p style="margin-top:24px">Your PDF receipt is attached to this email. You can also present its QR code at the front desk for verification.</p><p>We look forward to welcoming you.</p><p>Nesta Workspace Team</p></div></div>';
        $headers = ['Content-Type: text/html; charset=UTF-8'];
        $pdf = $this->build_receipt_pdf($receipt);
        $tmp = tempnam(function_exists('get_temp_dir') ? get_temp_dir() : sys_get_temp_dir(), 'nesta-receipt-');
        if ($tmp) {
            $attachment = $tmp.'.pdf';
            @unlink($attachment);
            $written = file_put_contents($attachment, $pdf, LOCK_EX);
            @unlink($tmp);
            if ($written !== false && $written === strlen($pdf)) {
                wp_mail($row->customer_email, $subject, $html, $headers, [$attachment]);
                @unlink($attachment);
                return;
            }
        }
        wp_mail($row->customer_email, $subject, $html, $headers);
    }

    /**
     * Convert an image file to JPEG bytes for embedding in the lightweight PDF receipt.
     * WordPress' configured image editor is used so PNG/WebP theme logos are supported.
     */
    private function receipt_jpeg_image($source_path) {
        if (!$source_path || !file_exists($source_path)) return false;
        $editor = wp_get_image_editor($source_path);
        if (is_wp_error($editor)) return false;
        $editor->set_quality(88);
        $target = $source_path . '.nesta-receipt.jpg';
        $saved = $editor->save($target, 'image/jpeg');
        if (is_wp_error($saved) || empty($saved['path']) || !file_exists($saved['path'])) return false;
        $bytes = file_get_contents($saved['path']);
        @unlink($saved['path']);
        if (!$bytes) return false;
        $size = @getimagesizefromstring($bytes);
        if (!$size || empty($size[0]) || empty($size[1])) return false;
        return ['data'=>$bytes,'width'=>(int)$size[0],'height'=>(int)$size[1],'channels'=>(int)($size['channels'] ?? 3)];
    }

    private function receipt_qr_image($verification_url) {
        $url = 'https://quickchart.io/qr?size=240&margin=1&format=png&text=' . rawurlencode($verification_url);
        $response = wp_remote_get($url, ['timeout'=>15, 'redirection'=>2]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) return false;
        $body = wp_remote_retrieve_body($response);
        if (!$body) return false;
        // wp_tempnam() is not guaranteed to be loaded on front-end REST requests.
        // Use PHP's built-in temporary-file API, which is available without admin includes.
        $tmp = function_exists('get_temp_dir') ? tempnam(get_temp_dir(), 'nesta-qr-') : tempnam(sys_get_temp_dir(), 'nesta-qr-');
        if (!$tmp) return false;
        $written = file_put_contents($tmp, $body, LOCK_EX);
        if ($written === false || $written !== strlen($body)) {
            @unlink($tmp);
            return false;
        }
        $image = $this->receipt_jpeg_image($tmp);
        @unlink($tmp);
        return $image;
    }

    private function build_receipt_pdf($receipt) {
        $pdf_text = function($value) {
            $value = (string)$value;
            $ascii = function_exists('iconv') ? iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$value) : $value;
            $ascii = $ascii === false ? $value : $ascii;
            $ascii = preg_replace('/[^\\x20-\\x7E]/','',$ascii);
            return str_replace(['\\','(',')'],['\\\\','\\(','\\)'],$ascii);
        };
        $text = function($x,$y,$font,$size,$value,$color='0.16 0.18 0.14') use ($pdf_text) {
            return "BT\n/".$font." ".$size." Tf\n".$color." rg\n".$x." ".$y." Td\n(".$pdf_text($value).") Tj\nET\n";
        };
        $line = function($y) { return "0.89 0.90 0.86 RG\n0.7 w\n48 ".$y." m\n547 ".$y." l\nS\n"; };

        $images = [];
        $logo_id = absint(get_theme_mod('custom_logo'));
        if ($logo_id) {
            $logo_path = get_attached_file($logo_id);
            $logo_image = $this->receipt_jpeg_image($logo_path);
            if ($logo_image) $images[] = ['name'=>'ImLogo','image'=>$logo_image,'x'=>48,'y'=>770,'w'=>190,'h'=>54];
        }
        $verification_url = rest_url('nesta-wsb/v1/receipts/verify/' . rawurlencode($receipt['reference']));
        $qr_image = $this->receipt_qr_image($verification_url);
        if ($qr_image) $images[] = ['name'=>'ImQR','image'=>$qr_image,'x'=>470,'y'=>64,'w'=>76,'h'=>76];

        $stream = "q\n1 1 1 rg\n0 735 595 107 re\nf\nQ\n";
        $stream .= "q\n0.32 0.35 0.23 rg\n48 735 499 5 re\nf\nQ\n";
        $stream .= $text(390,795,'F2',10,'BOOKING PAYMENT RECEIPT','0.32 0.35 0.23');
        if (!$logo_id || !$images || ($images[0]['name'] ?? '') !== 'ImLogo') {
            $stream .= $text(48,790,'F2',23,'NESTA WORKSPACE','0.16 0.18 0.14');
        }
        $stream .= $text(48,700,'F2',18,'Booking confirmed');
        $stream .= $text(48,679,'F1',10,'Your payment has been verified and this reservation is confirmed.','0.39 0.42 0.35');

        $rows = [
            ['Booking reference',$receipt['reference']],
            ['Customer',$receipt['customer_name']],
            ['Email address',$receipt['customer_email']],
            ['Space',$receipt['package']],
            ['Plan',$receipt['plan']],
            ['Duration',$receipt['duration_label']],
            ['Start date',$receipt['start_display']],
            ['End date',$receipt['end_display']],
            ['Payment method',$receipt['gateway']],
            ['Transaction ID',$receipt['transaction_id'] ?: 'Verified by Paystack']
        ];
        $y = 630;
        foreach ($rows as $row) {
            $stream .= $text(48,$y,'F1',10,$row[0],'0.43 0.46 0.40');
            $stream .= $text(220,$y,'F2',10,$row[1]);
            $stream .= $line($y-13);
            $y -= 37;
        }
        $stream .= "q\n0.95 0.96 0.93 rg\n48 230 499 62 re\nf\nQ\n";
        $stream .= $text(66,269,'F1',10,'TOTAL PAID','0.39 0.42 0.35');
        $stream .= $text(66,246,'F2',19,'NGN '.$receipt['amount'],'0.32 0.35 0.23');
        $stream .= $text(48,175,'F1',10,'Payment status: PAID','0.14 0.48 0.27');
        $stream .= $text(48,145,'F1',10,'Thank you for choosing Nesta Workspace.','0.39 0.42 0.35');
        $stream .= $text(48,105,'F1',8,'Scan the QR code to verify this receipt against Nesta Workspace records.','0.48 0.50 0.45');
        if (!$qr_image) $stream .= $text(48,88,'F1',7,'Verification URL: '.$verification_url,'0.35 0.38 0.31');
        $stream .= $text(48,72,'F1',8,'Keep this receipt for your records. For assistance, contact the Nesta Workspace team.','0.48 0.50 0.45');
        foreach ($images as $image) {
            $stream .= "q\n".$image['w']." 0 0 ".$image['h']." ".$image['x']." ".$image['y']." cm /".$image['name']." Do\nQ\n";
        }
        if ($qr_image) $stream .= $text(480,48,'F1',7,'SCAN TO VERIFY','0.39 0.42 0.35');

        $xobject_resources = '';
        $image_objects = [];
        foreach ($images as $index=>$image) {
            $object_id = 7 + $index;
            $xobject_resources .= '/'.$image['name'].' '.$object_id.' 0 R ';
            $data = $image['image']['data'];
            // QR encoders and image editors may produce grayscale JPEGs. Declaring
            // those as DeviceRGB can make PDF viewers omit the image completely.
            $color_space = ((int)($image['image']['channels'] ?? 3) === 1) ? '/DeviceGray' : '/DeviceRGB';
            $image_objects[] = $object_id." 0 obj << /Type /XObject /Subtype /Image /Width ".$image['image']['width']." /Height ".$image['image']['height']." /ColorSpace ".$color_space." /BitsPerComponent 8 /Filter /DCTDecode /Length ".strlen($data)." >> stream\n".$data."\nendstream endobj\n";
        }
        $page_resources = "/Font << /F1 4 0 R /F2 5 0 R >>";
        if ($xobject_resources) $page_resources .= " /XObject << ".$xobject_resources.">>";
        $objects = [
            "1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n",
            "2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n",
            "3 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << ".$page_resources." >> /Contents 6 0 R >> endobj\n",
            "4 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica >> endobj\n",
            "5 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >> endobj\n",
            "6 0 obj << /Length ".strlen($stream)." >> stream\n".$stream."endstream endobj\n"
        ];
        $objects = array_merge($objects,$image_objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $object) { $offsets[] = strlen($pdf); $pdf .= $object; }
        $xref = strlen($pdf);
        $size = count($objects) + 1;
        $pdf .= "xref\n0 ".$size."\n0000000000 65535 f \n";
        for ($i=1; $i<$size; $i++) $pdf .= sprintf("%010d 00000 n \n",$offsets[$i]);
        $pdf .= "trailer << /Size ".$size." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF";
        return $pdf;
    }

    public function rest_verify_receipt_public($request) {
        global $wpdb;
        $reference = sanitize_text_field($request['reference']);
        $booking = $wpdb->get_row($wpdb->prepare(
            "SELECT booking_ref,package_id,start_date,end_date,period,duration,start_time,end_time,amount,currency,status,payment_status,expires_at FROM {$wpdb->prefix}nesta_bookings WHERE booking_ref=%s LIMIT 1",
            $reference
        ));
        $verified = $booking && $booking->payment_status === 'paid' && $booking->status === 'confirmed';
        $today = wp_date('Y-m-d');
        $expired = $booking && (
            $booking->status === 'expired'
            || ($booking->payment_status !== 'paid' && !empty($booking->expires_at) && $booking->expires_at < current_time('mysql'))
            || ($verified && $booking->end_date < $today)
        );
        $status = $expired ? 'EXPIRED' : (!$verified ? 'NOT VERIFIED' : 'VALID');
        $space = $verified ? get_the_title((int)$booking->package_id) : '';
        $start = $verified ? $this->booking_schedule_date($booking, 'start_date') : '';
        $end = $verified ? $this->booking_schedule_date($booking, 'end_date') : '';
        $amount = $verified ? number_format(((float)$booking->amount)/100,2,'.',',') : '';
        $duration_label = $verified ? $this->booking_duration_label($booking->period, $booking->duration) : '';
        $time_label = $verified ? $this->booking_time_label($booking->start_time, $booking->end_time) : '';
        $reference_display = $booking ? $booking->booking_ref : $reference;
        $status_color = $status === 'VALID' ? '#23764b' : ($status === 'EXPIRED' ? '#9a6416' : '#a33c32');
        $status_message = $status === 'VALID'
            ? 'This booking has a verified payment and is valid for the dates shown below.'
            : ($status === 'EXPIRED'
                ? ($verified ? 'Payment was verified successfully, but the booking validity period has ended.' : 'This reservation or its payment window has expired and is no longer valid.')
                : 'We could not verify this booking as a confirmed, paid reservation. Please contact Nesta Workspace.');
        nocache_headers();
        status_header(200);
        header('Content-Type: text/html; charset=' . get_bloginfo('charset'));
        header('X-Robots-Tag: noindex, nofollow', true);
        $brand = esc_html(get_bloginfo('name') ?: 'Nesta Workspace');
        echo '<!doctype html><html lang="' . esc_attr(get_bloginfo('language') ?: 'en') . '"><head><meta charset="' . esc_attr(get_bloginfo('charset')) . '"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Booking verification | ' . $brand . '</title><style>
        *{box-sizing:border-box}body{margin:0;min-height:100vh;padding:32px 18px;background:#f5f6f1;color:#25291f;font-family:Inter,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;display:flex;align-items:center;justify-content:center}.verify-card{width:min(100%,560px);background:#fff;border:1px solid #e5e8df;border-radius:22px;padding:clamp(24px,5vw,42px);box-shadow:0 18px 55px rgba(35,39,22,.09)}.brand{font-size:13px;font-weight:800;letter-spacing:.12em;color:#525c40;text-transform:uppercase}.eyebrow{margin:30px 0 8px;color:#747a6d;font-size:11px;font-weight:800;letter-spacing:.14em;text-transform:uppercase}h1{font-size:clamp(27px,6vw,36px);line-height:1.1;margin:0 0 16px;letter-spacing:-.04em}.status{display:inline-flex;padding:9px 14px;border-radius:99px;background:' . esc_attr($status_color) . '15;color:' . esc_attr($status_color) . ';font-size:12px;font-weight:800;letter-spacing:.08em}.message{font-size:14px;line-height:1.7;color:#606658;margin:18px 0 26px}.details{border-top:1px solid #eceee8}.details div{display:flex;justify-content:space-between;gap:20px;padding:14px 0;border-bottom:1px solid #eceee8;font-size:13px}.details span{color:#777d70}.details strong{text-align:right;overflow-wrap:anywhere}.foot{margin:24px 0 0;color:#858a80;font-size:11px;line-height:1.6}
        </style></head><body><main class="verify-card"><div class="brand">' . $brand . '</div><p class="eyebrow">Secure booking verification</p><h1>Booking verification</h1><span class="status">' . esc_html($status) . '</span><p class="message">' . esc_html($status_message) . '</p><div class="details"><div><span>Booking reference</span><strong>' . esc_html($reference_display) . '</strong></div>';
        if ($verified) {
            echo '<div><span>Workspace</span><strong>' . esc_html($space) . '</strong></div><div><span>Booking duration</span><strong>' . esc_html($duration_label) . '</strong></div>' . '<div><span>Start date</span><strong>' . esc_html($start) . '</strong></div><div><span>End date</span><strong>' . esc_html($end) . '</strong></div><div><span>Payment</span><strong>PAID · ' . esc_html($booking->currency) . ' ' . esc_html($amount) . '</strong></div>';
        } else {
            echo '<div><span>Payment status</span><strong>Not verified</strong></div>';
        }
        echo '</div><p class="foot">This page displays booking verification details only. It does not expose customer contact information. For assistance, contact the Nesta Workspace team.</p></main></body></html>';
        exit;
    }

    public function rest_download_receipt($request) {
        global $wpdb;
        $reference = sanitize_text_field($request['reference']);
        $booking = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}nesta_bookings WHERE booking_ref=%s AND payment_status='paid' AND status='confirmed' LIMIT 1",$reference));
        if (!$booking) return new WP_Error('receipt_unavailable','A receipt is available only after payment has been verified.',['status'=>404]);
        $payment = $wpdb->get_row($wpdb->prepare("SELECT gateway_transaction_id FROM {$wpdb->prefix}nesta_payments WHERE booking_id=%d AND status='success' ORDER BY id DESC LIMIT 1",$booking->id));
        $row = (object)[
            'booking_ref'=>$booking->booking_ref,'customer_name'=>$booking->customer_name,'customer_email'=>$booking->customer_email,
            'customer_phone'=>$booking->customer_phone,'package_id'=>$booking->package_id,'period'=>$booking->period,'duration'=>$booking->duration,
            'start_time'=>$booking->start_time,'end_time'=>$booking->end_time,
            'start_date'=>$booking->start_date,'end_date'=>$booking->end_date,'booking_amount'=>$booking->amount,
            'gateway_transaction_id'=>$payment ? $payment->gateway_transaction_id : ''
        ];
        $pdf = $this->build_receipt_pdf($this->receipt_payload($row));
        return rest_ensure_response([
            'filename'=>'nesta-receipt-'.$reference.'.pdf',
            'content'=>base64_encode($pdf),
            'content_type'=>'application/pdf'
        ]);
    }

    /** Calculate the inclusive end date for a calendar-based booking plan. */
    private function booking_end_date($start, $period, $duration) {
        try {
            $date = new DateTimeImmutable($start);
            if ($period === 'day') return $date->modify('+' . ($duration - 1) . ' days')->format('Y-m-d');
            if ($period === 'week') return $date->modify('+' . (($duration * 7) - 1) . ' days')->format('Y-m-d');
            if ($period === 'month') {
                $day = (int) $date->format('j');
                $target = $date->modify('first day of this month')->modify('+' . $duration . ' months');
                $target = $target->setDate((int)$target->format('Y'), (int)$target->format('n'), min($day, (int)$target->format('t')));
                return $target->modify('-1 day')->format('Y-m-d');
            }
        } catch (Exception $e) { return false; }
        return false;
    }

    private function date_range_has_closure($package,$start,$end) {
        global $wpdb;
        $holiday = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}nesta_holidays WHERE start_date<=%s AND end_date>=%s AND is_closed=1 AND (scope='all' OR (scope='package' AND package_id=%d)) LIMIT 1",$end,$start,$package));
        if ($holiday) return true;
        $closed_days = array_map('intval',(array)get_post_meta($package,'_nesta_closed_days',true));
        if (!$closed_days) return false;
        $cursor = new DateTimeImmutable($start); $last = new DateTimeImmutable($end);
        while ($cursor <= $last) { if (in_array((int)$cursor->format('w'),$closed_days,true)) return true; $cursor = $cursor->modify('+1 day'); }
        return false;
    }
    private function valid_date($date) { if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)) return false; $d=DateTime::createFromFormat('Y-m-d',$date); return $d && $d->format('Y-m-d')===$date; }
    private function valid_time($time) { return is_string($time) && (bool)preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/',$time); }

    public function register_elementor_widgets($manager) {
        if (!class_exists('\\Elementor\\Widget_Base')) return;
        require_once __DIR__.'/includes/class-nesta-elementor-packages.php';
        $manager->register(new Nesta_Elementor_Packages_Widget());
    }

    public function admin_dashboard() {
        global $wpdb;
        $count=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}nesta_bookings");
        $pending=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}nesta_bookings WHERE status='pending_payment'");
        $packages=(int)wp_count_posts('nesta_package')->publish;
        echo '<div class="wrap nesta-admin-wrap"><h1>Nesta Workspace Booking</h1><p class="nesta-admin-intro">Manage packages, bookings, business hours and customer reservations from one place.</p><div class="nesta-admin-stats"><div><span>Published packages</span><strong>'.esc_html($packages).'</strong></div><div><span>Total reservations</span><strong>'.esc_html($count).'</strong></div><div><span>Awaiting payment</span><strong>'.esc_html($pending).'</strong></div></div><div class="nesta-admin-actions"><a class="button button-primary" href="'.esc_url(admin_url('post-new.php?post_type=nesta_package')).'">Add workspace package</a><a class="button" href="'.esc_url(admin_url('admin.php?page=nesta-wsb-holidays')).'">Manage business calendar</a><a class="button" href="'.esc_url(admin_url('admin.php?page=nesta-wsb-settings')).'">Booking settings</a></div><div class="notice notice-info inline"><p><strong>Getting started:</strong> Add your packages, publish them, then use the Nesta Workspace Packages widget in Elementor. Each package automatically gets its own details and booking page.</p></div></div>';
    }

    public function maybe_export_bookings() {
        if (!is_admin() || empty($_GET['page']) || $_GET['page'] !== 'nesta-wsb-bookings' || empty($_GET['nesta_export']) || $_GET['nesta_export'] !== '1') return;
        if (!current_user_can('manage_options')) wp_die('You are not allowed to export bookings.');
        check_admin_referer('nesta_export_bookings');
        global $wpdb;
        $start = sanitize_text_field(wp_unslash($_GET['start_date'] ?? ''));
        $end = sanitize_text_field(wp_unslash($_GET['end_date'] ?? ''));
        $status = sanitize_key(wp_unslash($_GET['status'] ?? ''));
        $payment_status = sanitize_key(wp_unslash($_GET['payment_status'] ?? ''));
        $search = sanitize_text_field(wp_unslash($_GET['s'] ?? ''));
        $where = []; $params = [];
        if ($this->valid_date($start)) { $where[] = 'b.start_date >= %s'; $params[] = $start; }
        if ($this->valid_date($end)) { $where[] = 'b.start_date <= %s'; $params[] = $end; }
        $allowed_statuses = ['pending_payment','confirmed','expired','payment_initialization_failed'];
        if (in_array($status,$allowed_statuses,true)) { $where[] = 'b.status = %s'; $params[] = $status; }
        if (in_array($payment_status,['paid','unpaid'],true)) { $where[] = 'b.payment_status = %s'; $params[] = $payment_status; }
        if ($search !== '') {
            $like = '%'.$wpdb->esc_like($search).'%';
            $where[] = '(b.booking_ref LIKE %s OR b.customer_name LIKE %s OR b.customer_email LIKE %s OR b.customer_phone LIKE %s OR package.post_title LIKE %s)';
            array_push($params,$like,$like,$like,$like,$like);
        }
        $sql = "SELECT b.* FROM {$wpdb->prefix}nesta_bookings b LEFT JOIN {$wpdb->posts} package ON package.ID=b.package_id";
        if ($where) $sql .= ' WHERE '.implode(' AND ',$where);
        $sql .= ' ORDER BY b.created_at DESC';
        $query = $params ? $wpdb->prepare($sql,$params) : $sql;
        $rows = $wpdb->get_results($query);
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=nesta-bookings-'.current_time('Y-m-d').'.csv');
        $output = fopen('php://output','w');
        fwrite($output,"\xEF\xBB\xBF");
        fputcsv($output,['Reference','Customer name','Email','Phone','Space','Plan','Duration','Start time','End time','Start date','End date','Amount (NGN)','Booking status','Payment status','Gateway','Created at']);
        foreach ($rows as $row) {
            $values = [$row->booking_ref,$row->customer_name,$row->customer_email,$row->customer_phone,get_the_title($row->package_id),ucfirst($row->period),$this->booking_duration_label($row->period,$row->duration),$row->start_time ?: '',$row->end_time ?: '',$row->start_date,$row->end_date,number_format(((int)$row->amount)/100,2,'.',''),$row->status,$row->payment_status,$row->gateway,$row->created_at];
            $values = array_map(function($value){ $value=(string)$value; return preg_match('/^[=+@-]/',$value) ? "'".$value : $value; },$values);
            fputcsv($output,$values);
        }
        fclose($output);
        exit;
    }

    public function admin_bookings() {
        global $wpdb;
        $table = $wpdb->prefix.'nesta_bookings';
        $start_date = sanitize_text_field(wp_unslash($_GET['start_date'] ?? ''));
        $end_date = sanitize_text_field(wp_unslash($_GET['end_date'] ?? ''));
        $status = sanitize_key(wp_unslash($_GET['status'] ?? ''));
        $payment_status = sanitize_key(wp_unslash($_GET['payment_status'] ?? ''));
        $search = sanitize_text_field(wp_unslash($_GET['s'] ?? ''));
        $paged = max(1, absint($_GET['paged'] ?? 1));
        $per_page = 20;
        $allowed_statuses = ['pending_payment','confirmed','expired','payment_initialization_failed'];
        $where = []; $params = [];
        if ($this->valid_date($start_date)) { $where[] = 'b.start_date >= %s'; $params[] = $start_date; }
        if ($this->valid_date($end_date)) { $where[] = 'b.start_date <= %s'; $params[] = $end_date; }
        if (in_array($status,$allowed_statuses,true)) { $where[] = 'b.status = %s'; $params[] = $status; }
        if (in_array($payment_status,['paid','unpaid'],true)) { $where[] = 'b.payment_status = %s'; $params[] = $payment_status; }
        if ($search !== '') {
            $like = '%'.$wpdb->esc_like($search).'%';
            $where[] = '(b.booking_ref LIKE %s OR b.customer_name LIKE %s OR b.customer_email LIKE %s OR b.customer_phone LIKE %s OR package.post_title LIKE %s)';
            array_push($params,$like,$like,$like,$like,$like);
        }
        $where_sql = $where ? ' WHERE '.implode(' AND ',$where) : '';
        $join = " FROM $table b LEFT JOIN {$wpdb->posts} package ON package.ID=b.package_id";
        $total = (int)$wpdb->get_var($params ? $wpdb->prepare("SELECT COUNT(*)".$join.$where_sql,$params) : "SELECT COUNT(*)".$join.$where_sql);
        $pages = max(1,(int)ceil($total/$per_page));
        $paged = min($paged,$pages);
        $offset = ($paged-1)*$per_page;
        $query = "SELECT b.*".$join.$where_sql." ORDER BY b.created_at DESC LIMIT %d OFFSET %d";
        $rows = $wpdb->get_results($wpdb->prepare($query,array_merge($params,[$per_page,$offset])));
        $stats = $wpdb->get_row("SELECT COUNT(*) AS total, SUM(payment_status='paid') AS paid, SUM(status='pending_payment' AND payment_status='unpaid') AS awaiting FROM $table");

        if (!empty($_GET['nesta_export']) && $_GET['nesta_export']==='1') {
            check_admin_referer('nesta_export_bookings');
            $export_query = "SELECT b.*".$join.$where_sql." ORDER BY b.created_at DESC";
            $export_rows = $wpdb->get_results($params ? $wpdb->prepare($export_query,$params) : $export_query);
            nocache_headers();
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename=nesta-bookings-'.current_time('Y-m-d').'.csv');
            $output = fopen('php://output','w');
            fwrite($output,"\xEF\xBB\xBF");
            fputcsv($output,['Reference','Customer name','Email','Phone','Space','Plan','Duration','Start time','End time','Start date','End date','Amount (NGN)','Booking status','Payment status','Gateway','Created at']);
            foreach ($export_rows as $row) {
                $values = [$row->booking_ref,$row->customer_name,$row->customer_email,$row->customer_phone,get_the_title($row->package_id),ucfirst($row->period),$this->booking_duration_label($row->period,$row->duration),$row->start_time ?: '',$row->end_time ?: '',$row->start_date,$row->end_date,number_format(((int)$row->amount)/100,2,'.',''),$row->status,$row->payment_status,$row->gateway,$row->created_at];
                $values = array_map(function($value){ $value=(string)$value; return preg_match('/^[=+@-]/',$value) ? "'".$value : $value; },$values);
                fputcsv($output,$values);
            }
            fclose($output);
            exit;
        }

        $filter_args = ['page'=>'nesta-wsb-bookings','start_date'=>$start_date,'end_date'=>$end_date,'status'=>$status,'payment_status'=>$payment_status,'s'=>$search];
        $export_url = wp_nonce_url(add_query_arg(array_merge($filter_args,['nesta_export'=>'1']),admin_url('admin.php')),'nesta_export_bookings');
        $pagination_base = add_query_arg(array_merge($filter_args,['paged'=>'%#%']),admin_url('admin.php'));
        echo '<div class="wrap nesta-admin-wrap nesta-bookings-admin"><h1>Workspace Bookings</h1><p class="nesta-admin-intro">Search and manage reservations, check payment confirmation, review booking dates and export filtered records.</p>';
        echo '<div class="nesta-booking-stat-cards"><div><span>Total reservations</span><strong>'.esc_html(number_format_i18n((int)$stats->total)).'</strong></div><div><span>Paid bookings</span><strong>'.esc_html(number_format_i18n((int)$stats->paid)).'</strong></div><div><span>Awaiting payment</span><strong>'.esc_html(number_format_i18n((int)$stats->awaiting)).'</strong></div></div>';
        echo '<div class="nesta-admin-panel"><h2>Find a booking</h2><p class="description">Search by booking reference, customer name, email, phone number or workspace name. Combine search with date and status filters.</p><form method="get" class="nesta-booking-filters"><input type="hidden" name="page" value="nesta-wsb-bookings"><label class="nesta-booking-search">Search bookings<input type="search" name="s" value="'.esc_attr($search).'" placeholder="e.g. NSTA-…, customer email or Hub Day Pass"></label><label>Start date from<input type="date" name="start_date" value="'.esc_attr($start_date).'"></label><label>Start date to<input type="date" name="end_date" value="'.esc_attr($end_date).'"></label><label>Booking status<select name="status"><option value="">All statuses</option>';
        foreach ($allowed_statuses as $option) echo '<option value="'.esc_attr($option).'" '.selected($status,$option,false).'>'.esc_html(ucwords(str_replace('_',' ',$option))).'</option>';
        echo '</select></label><label>Payment status<select name="payment_status"><option value="">All payments</option><option value="paid" '.selected($payment_status,'paid',false).'>Paid</option><option value="unpaid" '.selected($payment_status,'unpaid',false).'>Unpaid</option></select></label><button class="button button-primary" type="submit">Search bookings</button><a class="button" href="'.esc_url(admin_url('admin.php?page=nesta-wsb-bookings')).'">Clear filters</a><a class="button nesta-export-button" href="'.esc_url($export_url).'">Export results (CSV)</a></form></div>';
        echo '<div class="nesta-bookings-results-head"><strong>'.esc_html(number_format_i18n($total)).' booking(s) found</strong><span>Showing '.esc_html($total ? ($offset+1) : 0).'–'.esc_html(min($offset+$per_page,$total)).' of '.esc_html($total).'</span></div>';
        echo '<div class="nesta-bookings-table-wrap"><table class="widefat striped"><thead><tr><th>Booking reference</th><th>Customer</th><th>Workspace</th><th>Plan</th><th>Booking dates</th><th>Amount paid / due</th><th>Booking status</th><th>Payment status</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $booking_status = ucwords(str_replace('_',' ',$r->status));
            $payment_label = ucfirst($r->payment_status);
            $status_class = $r->status==='confirmed' ? 'is-confirmed' : ($r->status==='expired' ? 'is-expired' : 'is-pending');
            $payment_class = $r->payment_status==='paid' ? 'is-paid' : 'is-unpaid';
            echo '<tr><td><strong>'.esc_html($r->booking_ref).'</strong><br><small>Created '.esc_html(mysql2date('M j, Y · g:i a',$r->created_at)).'</small></td><td><strong>'.esc_html($r->customer_name).'</strong><br><a href="mailto:'.esc_attr($r->customer_email).'">'.esc_html($r->customer_email).'</a><br><small>'.esc_html($r->customer_phone).'</small></td><td>'.esc_html(get_the_title($r->package_id) ?: 'Deleted workspace').'</td><td>'.esc_html(ucfirst($r->period)).'<br><small>'.esc_html($this->booking_duration_label($r->period,$r->duration)).'</small>'.($r->period==='hour' && $r->start_time && $r->end_time ? '<br><small>'.esc_html($this->booking_time_label($r->start_time,$r->end_time)).'</small>' : '').'</td><td><small>Start: '.esc_html($this->booking_schedule_date($r,'start_date')).'</small><br><small>End: '.esc_html($this->booking_schedule_date($r,'end_date')).'</small></td><td><strong>₦'.esc_html(number_format_i18n($r->amount/100)).'</strong></td><td><span class="nesta-admin-status '.esc_attr($status_class).'">'.esc_html($booking_status).'</span></td><td><span class="nesta-admin-status '.esc_attr($payment_class).'">'.esc_html($payment_label).'</span>'.($r->gateway?'<br><small>'.esc_html(ucfirst($r->gateway)).'</small>':'').'</td></tr>';
        }
        if (!$rows) echo '<tr><td colspan="8">No bookings match these filters. Try clearing a filter or changing your search.</td></tr>';
        echo '</tbody></table></div>';
        if ($pages>1) echo '<div class="tablenav"><div class="tablenav-pages">'.paginate_links(['base'=>$pagination_base,'format'=>'','current'=>$paged,'total'=>$pages,'prev_text'=>'‹ Previous','next_text'=>'Next ›']).'</div></div>';
        echo '</div>';
    }

    public function admin_holidays() {
        global $wpdb;
        if (isset($_POST['nesta_generate_holidays']) && check_admin_referer('nesta_generate_holidays')) {
            $year = absint($_POST['holiday_year'] ?? current_time('Y'));
            $added = $this->generate_recurring_holidays($year);
            echo '<div class="notice notice-success"><p>Holiday calendar checked for '.esc_html($year).'. '.esc_html($added).' new dates added. Existing entries were preserved.</p></div>';
        }
        if (isset($_POST['nesta_add_holiday']) && check_admin_referer('nesta_add_holiday')) {
            $title=sanitize_text_field($_POST['title']??''); $start=sanitize_text_field($_POST['start_date']??''); $end=sanitize_text_field($_POST['end_date']??'');
            if ($title && $this->valid_date($start) && $this->valid_date($end) && $end >= $start) {
                $wpdb->insert($wpdb->prefix.'nesta_holidays',['title'=>$title,'start_date'=>$start,'end_date'=>$end,'scope'=>sanitize_key($_POST['scope']??'all'),'package_id'=>absint($_POST['package_id']??0) ?: null,'is_closed'=>empty($_POST['is_closed'])?0:1,'notes'=>sanitize_textarea_field($_POST['notes']??''),'source_key'=>null]);
                echo '<div class="notice notice-success"><p>Calendar entry saved.</p></div>';
            } else echo '<div class="notice notice-error"><p>Please enter a valid title and date range.</p></div>';
        }
        if (isset($_POST['nesta_toggle_holiday']) && check_admin_referer('nesta_toggle_holiday')) {
            $id=absint($_POST['holiday_id']??0); $current=(int)$wpdb->get_var($wpdb->prepare("SELECT is_closed FROM {$wpdb->prefix}nesta_holidays WHERE id=%d",$id));
            if ($id) $wpdb->update($wpdb->prefix.'nesta_holidays',['is_closed'=>$current?0:1],['id'=>$id]);
            echo '<div class="notice notice-success"><p>Holiday availability updated.</p></div>';
        }
        $rows=$wpdb->get_results("SELECT * FROM {$wpdb->prefix}nesta_holidays ORDER BY start_date ASC");
        echo '<div class="wrap nesta-admin-wrap"><h1>Business Calendar & Holidays</h1><p>Automatically generate recurring Nigerian public-holiday dates, then decide whether Nesta will close or operate on each date.</p>';
        echo '<div class="nesta-admin-panel"><h2>Automatic annual holiday calendar</h2><p>Fixed-date public holidays and Easter dates are generated automatically for the selected year. The daily background task checks the current and next year, so you do not need to re-enter these every year.</p><form method="post" class="nesta-inline-form">'; wp_nonce_field('nesta_generate_holidays'); echo '<label>Year <input type="number" min="2024" max="2100" name="holiday_year" value="'.esc_attr(current_time('Y')).'"></label><button class="button button-primary" name="nesta_generate_holidays" value="1">Generate / refresh holidays</button></form><p class="description">Eid dates and additional government-declared holidays can change at short notice. Review official announcements and add or adjust those dates here. Imported dates do not override an administrator’s existing changes.</p></div>';
        echo '<div class="nesta-admin-panel"><h2>Add a special closure</h2><form method="post">'; wp_nonce_field('nesta_add_holiday'); echo '<table class="form-table"><tr><th>Holiday / closure name</th><td><input name="title" required class="regular-text"></td></tr><tr><th>Start date</th><td><input type="date" name="start_date" required></td></tr><tr><th>End date</th><td><input type="date" name="end_date" required></td></tr><tr><th>Applies to</th><td><select name="scope"><option value="all">Entire workspace</option></select></td></tr><tr><th>Close bookings?</th><td><label><input type="checkbox" name="is_closed" value="1" checked> Block new bookings for these dates</label></td></tr><tr><th>Notes</th><td><textarea name="notes" class="large-text"></textarea></td></tr></table><p><button class="button button-primary" name="nesta_add_holiday" value="1">Add calendar entry</button></p></form></div>';
        echo '<div class="nesta-admin-panel"><h2>Upcoming calendar entries</h2><table class="widefat striped"><thead><tr><th>Holiday / closure</th><th>Date</th><th>Source</th><th>Booking availability</th><th>Action</th></tr></thead><tbody>';
        foreach($rows as $r) { echo '<tr><td><strong>'.esc_html($r->title).'</strong></td><td>'.esc_html($r->start_date).($r->end_date!==$r->start_date?' – '.esc_html($r->end_date):'').'</td><td>'.esc_html($r->source_key?'Automatic calendar':'Added by admin').'</td><td>'.($r->is_closed?'<span class="nesta-status-closed">Closed</span>':'<span class="nesta-status-open">Open</span>').'</td><td><form method="post">'; wp_nonce_field('nesta_toggle_holiday'); echo '<input type="hidden" name="holiday_id" value="'.esc_attr($r->id).'"><button class="button" name="nesta_toggle_holiday" value="1">Mark '.($r->is_closed?'open':'closed').'</button></form></td></tr>'; }
        if(!$rows) echo '<tr><td colspan="5">No calendar entries yet.</td></tr>';
        echo '</tbody></table></div></div>';
    }

    public function scheduled_holiday_sync() {
        global $wpdb;
        $expired_ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$wpdb->prefix}nesta_bookings WHERE status='pending_payment' AND expires_at IS NOT NULL AND expires_at<=%s", current_time('mysql')));
        foreach ($expired_ids as $expired_id) {
            $changed = $wpdb->update($wpdb->prefix.'nesta_bookings',['status'=>'expired','updated_at'=>current_time('mysql')],['id'=>(int)$expired_id,'status'=>'pending_payment']);
            if ($changed === 1) $this->email_team_booking_notification((int)$expired_id, 'booking_expired');
        }
        $s=$this->settings(); if (empty($s['holiday_auto_generate'])) return;
        $year=(int)current_time('Y'); $this->generate_recurring_holidays($year); $this->generate_recurring_holidays($year+1);
    }

    /** Calculate Gregorian Easter Sunday without requiring PHP's Calendar extension. */
    private function calculate_easter_sunday($year) {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);

        $value = $h + $l - 7 * $m + 114;
        $month = intdiv($value, 31);
        $day = ($value % 31) + 1;

        return new DateTimeImmutable(
            sprintf('%04d-%02d-%02d', $year, $month, $day),
            wp_timezone()
        );
    }

    private function generate_recurring_holidays($year) {
        global $wpdb;
        $dates = [
            ['New Year’s Day', sprintf('%04d-01-01',$year)],
            ['Workers’ Day', sprintf('%04d-05-01',$year)],
            ['Democracy Day', sprintf('%04d-06-12',$year)],
            ['Independence Day', sprintf('%04d-10-01',$year)],
            ['Christmas Day', sprintf('%04d-12-25',$year)],
            ['Boxing Day', sprintf('%04d-12-26',$year)],
        ];
        $easter = $this->calculate_easter_sunday($year);
        $good_friday = $easter->modify('-2 days')->format('Y-m-d');
        $easter_monday = $easter->modify('+1 day')->format('Y-m-d');
        $dates[] = ['Good Friday',$good_friday]; $dates[] = ['Easter Monday',$easter_monday];
        $s=$this->settings(); $closed = !empty($s['holiday_auto_close']) ? 1 : 0; $added=0;
        foreach ($dates as $item) {
            $key='NG-'.$year.'-'.sanitize_title($item[0]);
            $exists=$wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}nesta_holidays WHERE source_key=%s",$key));
            if (!$exists) {
                $ok=$wpdb->insert($wpdb->prefix.'nesta_holidays',['title'=>$item[0],'start_date'=>$item[1],'end_date'=>$item[1],'scope'=>'all','is_closed'=>$closed,'notes'=>'Automatically generated recurring Nigerian public-holiday date. Confirm official announcements and operating policy.','source_key'=>$key]);
                if ($ok) $added++;
            }
        }
        return $added;
    }

    public function settings_page() {
        $s=$this->settings();
        echo '<div class="wrap nesta-admin-wrap"><h1>Nesta Booking Settings</h1><p>Set the booking experience to match Nesta. Changes apply to package cards and booking pages.</p><form method="post" action="options.php">';
        settings_fields('nesta_wsb_group');
        echo '<div class="nesta-admin-panel"><h2>Brand & appearance</h2><p class="description">Default styles can still be overridden in Elementor on individual package widgets.</p><table class="form-table">';
        $fields=['primary_color'=>'Primary colour','accent_color'=>'Accent colour','text_color'=>'Text colour','card_bg'=>'Card background'];
        foreach($fields as $k=>$label) echo '<tr><th>'.esc_html($label).'</th><td><input type="color" name="'.self::OPTION.'['.$k.']" value="'.esc_attr($s[$k]).'"></td></tr>';
        echo '<tr><th>Font family</th><td><input class="regular-text" name="'.self::OPTION.'[font_family]" value="'.esc_attr($s['font_family']).'"><p class="description">Use <code>inherit</code> to follow your active theme and Elementor global typography.</p></td></tr><tr><th>Card radius</th><td><input type="number" min="0" max="64" name="'.self::OPTION.'[card_radius]" value="'.esc_attr($s['card_radius']).'"> px</td></tr><tr><th>Card shadow</th><td><input class="large-text" name="'.self::OPTION.'[card_shadow]" value="'.esc_attr($s['card_shadow']).'"></td></tr><tr><th>Terms and conditions URL</th><td><input type="url" class="regular-text" name="'.self::OPTION.'[terms_url]" value="'.esc_attr($s['terms_url']).'" placeholder="https://nestaworkspace.com/terms/"></td></tr></table></div>';
        echo '<div class="nesta-admin-panel"><h2>Business hours & holidays</h2><table class="form-table"><tr><th>Default opening time</th><td><input type="time" name="'.self::OPTION.'[business_open]" value="'.esc_attr($s['business_open']).'"></td></tr><tr><th>Default closing time</th><td><input type="time" name="'.self::OPTION.'[business_close]" value="'.esc_attr($s['business_close']).'"></td></tr><tr><th>Automatically generate recurring holidays</th><td><label><input type="checkbox" name="'.self::OPTION.'[holiday_auto_generate]" value="1" '.checked($s['holiday_auto_generate'],1,false).'> Generate current and next year’s recurring dates automatically</label></td></tr><tr><th>Close on generated holidays by default</th><td><label><input type="checkbox" name="'.self::OPTION.'[holiday_auto_close]" value="1" '.checked($s['holiday_auto_close'],1,false).'> Mark automatically generated dates as closed (you can reopen any date in Business Calendar)</label></td></tr></table></div>';
        echo '<div class="nesta-admin-panel"><h2>Payment gateway credentials</h2><p class="description">Paystack and OPay hosted checkout with server-side payment verification are supported. Start with test credentials and keep all private keys on the server. Flutterwave and Remita settings are reserved for a later integration.</p><p><strong>Paystack webhook URL:</strong> <code>'.esc_html(rest_url('nesta-wsb/v1/payments/webhook')).'</code></p><table class="form-table">';
        $gateway_fields=['paystack_enabled'=>'Enable Paystack','paystack_test'=>'Paystack test mode','paystack_public'=>'Paystack public key','paystack_secret'=>'Paystack secret key','opay_enabled'=>'Enable OPay','opay_test'=>'OPay test mode','opay_merchant_id'=>'OPay merchant ID','opay_public_key'=>'OPay public key','opay_private_key'=>'OPay private key','flutterwave_enabled'=>'Enable Flutterwave','flutterwave_test'=>'Flutterwave test mode','flutterwave_public'=>'Flutterwave public key','flutterwave_secret'=>'Flutterwave secret key','remita_enabled'=>'Enable Remita','remita_test'=>'Remita test mode','remita_merchant_id'=>'Remita merchant ID','remita_service_type_id'=>'Remita service type ID','remita_api_key'=>'Remita API key'];
        foreach($gateway_fields as $k=>$label) { $type=(strpos($k,'enabled')!==false||strpos($k,'test')!==false)?'checkbox':((strpos($k,'secret')!==false||strpos($k,'api_key')!==false||strpos($k,'private_key')!==false)?'password':'text'); echo '<tr><th>'.esc_html($label).'</th><td><input type="'.esc_attr($type).'" name="'.self::OPTION.'['.$k.']" value="'.($type==='checkbox'?'1':esc_attr($s[$k])).'" '.($type==='checkbox' && $s[$k]?'checked':'').' '.($type==='text'?'class="regular-text"':'').'></td></tr>'; }
        echo '<tr><th>OPay webhook URL</th><td><code>'.esc_html(rest_url('nesta-wsb/v1/payments/opay-webhook')).'</code><p class="description">Add this URL to your OPay merchant dashboard webhook settings. Nesta also verifies payment status directly with OPay before confirming bookings.</p></td></tr></table></div>'; submit_button('Save booking settings'); echo '</form></div>';
    }
}
Nesta_Workspace_Booking::instance();
