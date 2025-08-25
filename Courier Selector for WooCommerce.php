<?php
/**
 * Plugin Name: RB Courier Selector for WooCommerce
 * Description: Adds a courier selector after payment methods on checkout. Admin can manage courier list and optional courier fee. Hides the selector for Cash on Delivery (or any gateways you choose).
 * Version: 1.0.0
 * Author: Rahim Badsa
 * License: GPLv2 or later
 * Requires Plugins: woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class RB_Courier_Selector {
    const OPT_KEY = 'rbcs_settings';

    public function __construct() {
        // Admin
        add_action('admin_menu', [$this,'admin_menu']);
        add_action('admin_init', [$this,'maybe_save_settings']);

        // Frontend checkout
        add_action('woocommerce_review_order_before_submit', [$this,'render_courier_box'], 9);
        add_action('wp_footer', [$this,'footer_script'], 99);
        add_action('woocommerce_checkout_process', [$this,'validate_field']);
        add_action('woocommerce_checkout_create_order', [$this,'save_order_meta']);
        add_action('woocommerce_admin_order_data_after_billing_address', [$this,'admin_order_meta']);
        add_action('woocommerce_cart_calculate_fees', [$this,'maybe_add_courier_fee']);
    }

    /** Get settings with defaults */
    public static function get_settings() {
        $defaults = [
            'gateways_mode' => 'hide_for', // hide_for or show_for
            'gateways_list' => ['cod'],
            'required'      => 1,
            'fee_taxable'   => 0,
            'couriers'      => [
                ['name'=>'Sundarban Courier', 'fee'=>'0'],
                ['name'=>'SA Paribahan', 'fee'=>'0'],
                ['name'=>'Pathao Courier', 'fee'=>'0'],
                ['name'=>'RedX', 'fee'=>'0'],
                ['name'=>'Other', 'fee'=>'0'],
            ],
        ];
        $opt = get_option(self::OPT_KEY, []);
        if (!is_array($opt)) $opt = [];
        // merge
        $settings = wp_parse_args($opt, $defaults);
        // sanitize structure
        if (!is_array($settings['couriers'])) $settings['couriers'] = [];
        return $settings;
    }

    /** Admin menu under WooCommerce */
    public function admin_menu() {
        add_submenu_page(
            'woocommerce',
            __('Courier Selector','rbcs'),
            __('Courier Selector','rbcs'),
            'manage_woocommerce',
            'rbcs-settings',
            [$this,'settings_page']
        );
    }

    /** Save settings on POST */
    public function maybe_save_settings() {
        if ( !is_admin() ) return;
        if ( empty($_POST['rbcs_save']) ) return;
        if ( ! current_user_can('manage_woocommerce') ) return;
        check_admin_referer('rbcs_save_settings');

        $gateways_mode = isset($_POST['gateways_mode']) && $_POST['gateways_mode'] === 'show_for' ? 'show_for' : 'hide_for';
        $gateways_list = isset($_POST['gateways_list']) ? array_filter(array_map('sanitize_text_field', array_map('trim', explode(',', $_POST['gateways_list'])))) : [];
        if (empty($gateways_list)) $gateways_list = ['cod'];

        $required    = !empty($_POST['required']) ? 1 : 0;
        $fee_taxable = !empty($_POST['fee_taxable']) ? 1 : 0;

        $couriers = [];
        if ( isset($_POST['courier_name']) && is_array($_POST['courier_name']) ) {
            $names = $_POST['courier_name'];
            $fees  = isset($_POST['courier_fee']) ? $_POST['courier_fee'] : [];
            for ($i=0;$i<count($names);$i++) {
                $name = trim(wp_unslash($names[$i]));
                if ($name==='') continue;
                $fee  = isset($fees[$i]) ? floatval($fees[$i]) : 0;
                $couriers[] = ['name'=>sanitize_text_field($name), 'fee'=>strval($fee)];
            }
        }
        if (empty($couriers)) {
            $couriers = [['name'=>'Sundarban Courier','fee'=>'0']];
        }

        update_option(self::OPT_KEY, [
            'gateways_mode' => $gateways_mode,
            'gateways_list' => $gateways_list,
            'required'      => $required,
            'fee_taxable'   => $fee_taxable,
            'couriers'      => $couriers,
        ]);

        wp_safe_redirect( add_query_arg(['page'=>'rbcs-settings','updated'=>'1'], admin_url('admin.php')) );
        exit;
    }

    /** Settings page HTML */
    public function settings_page() {
        if ( ! class_exists('WooCommerce') ) {
            echo '<div class="notice notice-error"><p>WooCommerce must be active to use RB Courier Selector.</p></div>';
        }
        $s = self::get_settings();
        // Get currently available gateways for hints
        $available = [];
        if ( function_exists('WC') ) {
            $gws = WC()->payment_gateways() ? WC()->payment_gateways->get_available_payment_gateways() : [];
            if (is_array($gws)) foreach ($gws as $id=>$gw) { $available[] = $id; }
        }
        ?>
        <div class="wrap">
            <h1>RB Courier Selector</h1>
            <?php if ( isset($_GET['updated']) ) echo '<div class="updated notice"><p>Settings saved.</p></div>'; ?>

            <form method="post" action="">
                <?php wp_nonce_field('rbcs_save_settings'); ?>

                <h2 class="title">Display rules</h2>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label>Gateways mode</label></th>
                        <td>
                            <label><input type="radio" name="gateways_mode" value="hide_for" <?php checked($s['gateways_mode'],'hide_for'); ?>> Hide for these gateways</label>
                            &nbsp;&nbsp;
                            <label><input type="radio" name="gateways_mode" value="show_for" <?php checked($s['gateways_mode'],'show_for'); ?>> Show only for these gateways</label>
                            <p class="description">Payment gateway IDs (comma separated). Example: <code>cod</code>, <code>bkash</code>, <code>rocket</code>, <code>nagad</code>. Available now: <code><?php echo esc_html(implode(', ', $available)); ?></code></p>
                            <input type="text" class="regular-text" name="gateways_list" value="<?php echo esc_attr(implode(', ', (array)$s['gateways_list'])); ?>">
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label>Field required?</label></th>
                        <td><label><input type="checkbox" name="required" value="1" <?php checked($s['required'],1); ?>> Require a courier selection when shown</label></td>
                    </tr>
                    <tr>
                        <th scope="row"><label>Courier fee taxable?</label></th>
                        <td><label><input type="checkbox" name="fee_taxable" value="1" <?php checked($s['fee_taxable'],1); ?>> Mark the additional courier fee as taxable</label></td>
                    </tr>
                </table>

                <h2 class="title" style="margin-top:20px">Couriers</h2>
                <p class="description">Add each courier and an optional extra fee to apply at checkout.</p>

                <table class="widefat fixed striped" id="rbcs-couriers-table" style="max-width:900px">
                    <thead>
                        <tr>
                            <th style="width:60%">Courier name</th>
                            <th style="width:20%">Extra fee</th>
                            <th style="width:20%">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($s['couriers'] as $row): ?>
                        <tr>
                            <td><input type="text" name="courier_name[]" class="regular-text" value="<?php echo esc_attr($row['name']); ?>" /></td>
                            <td><input type="number" step="0.01" min="0" name="courier_fee[]" value="<?php echo esc_attr($row['fee']); ?>" /></td>
                            <td><button class="button rbcs-remove-row" type="button">Remove</button></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="3"><button type="button" class="button button-secondary" id="rbcs-add-row">+ Add courier</button></td>
                        </tr>
                    </tfoot>
                </table>

                <p class="submit">
                    <input type="hidden" name="rbcs_save" value="1">
                    <button type="submit" class="button button-primary">Save changes</button>
                </p>
            </form>
        </div>

        <script>
        (function(){
            const addBtn = document.getElementById('rbcs-add-row');
            const table  = document.getElementById('rbcs-couriers-table').getElementsByTagName('tbody')[0];
            if (!addBtn || !table) return;
            addBtn.addEventListener('click', function(){
                const tr = document.createElement('tr');
                tr.innerHTML = '<td><input type="text" name="courier_name[]" class="regular-text" value="" /></td>'+
                               '<td><input type="number" step="0.01" min="0" name="courier_fee[]" value="0" /></td>'+
                               '<td><button class="button rbcs-remove-row" type="button">Remove</button></td>';
                table.appendChild(tr);
            });
            document.addEventListener('click', function(e){
                if (e.target && e.target.classList.contains('rbcs-remove-row')) {
                    e.preventDefault();
                    const tr = e.target.closest('tr'); if (tr) tr.remove();
                }
            });
        })();
        </script>
        <?php
    }

    /** Utility: check if we should show field for selected gateway */
    protected static function show_for_gateway($pm_id) {
        $s = self::get_settings();
        $list = array_map('strval', (array)$s['gateways_list']);
        if ($s['gateways_mode'] === 'show_for') {
            return in_array($pm_id, $list, true);
        } else {
            // hide_for
            return ! in_array($pm_id, $list, true);
        }
    }

    /** Output the checkout box (HTML only; visibility via JS) */
public function render_courier_box() {
    $s = self::get_settings();
    static $printed_css = false;
    if ( ! $printed_css ) {
        $printed_css = true;
        ?>
        <style>
        .rbcs-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;margin-top:8px}
        .rbcs-card{display:flex;align-items:center;gap:10px;border:1px solid #dcdcdc;border-radius:8px;padding:10px;cursor:pointer;background:#fff;transition:all .15s ease}
        .rbcs-card:hover{box-shadow:0 1px 6px rgba(0,0,0,.08)}
        .rbcs-card input[type=radio]{margin:0}
        .rbcs-title{font-weight:600}
        .rbcs-fee{margin-left:auto;opacity:.8;font-size:.9em}
        .rbcs-card.selected{border-color:#4f46e5;box-shadow:0 0 0 2px rgba(79,70,229,.15)}
        </style>
        <?php
    }
    $posted = isset($_POST['rb_courier']) ? wc_clean(wp_unslash($_POST['rb_courier'])) : '';
    ?>
    <div id="rb_courier_box" style="display:none;margin-top:18px">
        <h3 style="margin-bottom:8px"><?php echo esc_html__('Select Courier Service','rbcs'); ?></h3>
        <div class="rbcs-grid">
            <?php foreach ( (array) $s['couriers'] as $i => $row ):
                $name = isset($row['name']) ? $row['name'] : '';
                if ($name==='') continue;
                $fee  = isset($row['fee']) ? floatval($row['fee']) : 0;
                $id   = 'rbcs_courier_' . intval($i);
                $checked = ($posted !== '' && $posted === $name) ? 'checked' : '';
            ?>
            <label class="rbcs-card<?php echo $checked ? ' selected' : ''; ?>" for="<?php echo esc_attr($id); ?>">
                <input type="radio" name="rb_courier" id="<?php echo esc_attr($id); ?>" value="<?php echo esc_attr($name); ?>" disabled <?php echo $checked; ?> />
                <span class="rbcs-title"><?php echo esc_html($name); ?></span>
                <?php if ($fee > 0): ?>
                    <span class="rbcs-fee">+ <?php echo wc_price($fee); ?></span>
                <?php endif; ?>
            </label>
            <?php endforeach; ?>
        </div>
    </div>
    <?php
}


    /** Inject JS in footer to toggle visibility by payment method and handle WC refreshes */
public function footer_script() {
    if ( ! (is_checkout() && ! is_order_received_page()) ) return;
    $s = self::get_settings();
    $mode = esc_js($s['gateways_mode']);
    $list = array_map('esc_js', (array)$s['gateways_list']);
    $required = $s['required'] ? 'true' : 'false';
    ?>
    <script>
    (function($){
        var rbcs = {
            mode: "<?php echo $mode; ?>",
            list: <?php echo wp_json_encode(array_values($list)); ?>,
            required: <?php echo $required; ?>
        };
        function shouldShowFor(pm){
            if(!pm) return false;
            if(rbcs.mode === 'show_for'){
                return rbcs.list.indexOf(pm) !== -1;
            } else {
                return rbcs.list.indexOf(pm) === -1;
            }
        }

        var lastVisible = null;

        function toggleCourierBox(){
            var pm = $('input[name=payment_method]:checked').val() || '';
            var $box = $('#rb_courier_box');
            var $radios = $box.find('input[name=rb_courier]');
            var show = shouldShowFor(pm);
            var wasVisible = lastVisible;
            lastVisible = show;

            if ( show ) {
                $box.stop(true,true).slideDown(150);
                $radios.prop('disabled', false);
                if (rbcs.required) $radios.prop('required', true);
            } else {
                // If user had selected a courier, clear it and trigger ONE recalculation
                var hadSelection = $radios.filter(':checked').length > 0;
                $box.stop(true,true).slideUp(150);
                $radios.prop('disabled', true).prop('required', false).prop('checked', false);
                $('.rbcs-card').removeClass('selected');
                if (hadSelection) {
                    // Trigger a SINGLE update only when we clear a previous selection
                    $(document.body).trigger('update_checkout');
                }
            }
        }

        function syncSelectedClass(){
            $('.rbcs-card').removeClass('selected');
            var $c = $('input[name=rb_courier]:checked');
            if ($c.length) $c.closest('.rbcs-card').addClass('selected');
        }

        $(function(){
            // WooCommerce already triggers update_checkout on payment method change,
            // so we DO NOT trigger update here to avoid loops.
            $(document.body).on('payment_method_selected updated_checkout', function(){
                toggleCourierBox();
                syncSelectedClass();
            });
            $(document).on('change','input[name=payment_method]', function(){
                toggleCourierBox();
                syncSelectedClass();
            });
            // Recalculate totals ONLY when the user changes courier
            $(document).on('change','input[name=rb_courier]', function(){
                syncSelectedClass();
                $(document.body).trigger('update_checkout');
            });

            toggleCourierBox();
            syncSelectedClass();
        });
    })(jQuery);
    </script>
    <?php
}
    /** Validate selection if required and shown */
    public function validate_field() {
        $s = self::get_settings();
        $pm = isset($_POST['payment_method']) ? wc_clean($_POST['payment_method']) : '';
        $required = $s['required'] ? true : false;
        $is_shown = self::show_for_gateway($pm);
        if ( $required && $is_shown ) {
            $val = isset($_POST['rb_courier']) ? wc_clean($_POST['rb_courier']) : '';
            if ( empty($val) ) {
                wc_add_notice(__('Please select your courier service.'),'error');
            }
        }
    }

    /** Save order meta */
    public function save_order_meta( $order ) {
        if ( isset($_POST['rb_courier']) && $_POST['rb_courier'] !== '' ) {
            $order->update_meta_data('Courier Service', sanitize_text_field($_POST['rb_courier']));
        }
    }

    /** Admin order screen */
    public function admin_order_meta( $order ) {
        $courier = $order->get_meta('Courier Service');
        if ($courier) {
            echo '<p><strong>'.esc_html__('Courier Service','rbcs').':</strong> '.esc_html($courier).'</p>';
        }
    }

    /** Helper: read posted checkout data during AJAX updates */
    protected static function posted_value( $key ) {
        if ( isset($_POST['post_data']) ) {
            parse_str($_POST['post_data'], $data);
            if ( isset($data[$key]) ) return wc_clean($data[$key]);
        }
        if ( isset($_POST[$key]) ) return wc_clean($_POST[$key]);
        return '';
    }

    /** Add a fee based on selected courier (only when field is shown) */
    public function maybe_add_courier_fee( $cart ) {
        if ( is_admin() && ! defined('DOING_AJAX') ) return;
        if ( ! is_checkout() ) return;

        $s  = self::get_settings();
        $pm = self::posted_value('payment_method');
        if ( ! self::show_for_gateway($pm) ) return;

        $sel = self::posted_value('rb_courier');
        if ( empty($sel) ) return;

        $fee  = 0;
        foreach ( (array)$s['couriers'] as $row ) {
            if ( isset($row['name']) && $row['name'] === $sel ) {
                $fee = floatval( $row['fee'] );
                break;
            }
        }
        if ( $fee > 0 ) {
            $taxable = !empty($s['fee_taxable']);
            $label   = sprintf( __('Courier (%s) fee','rbcs'), $sel );
            $cart->add_fee( $label, $fee, $taxable );
        }
    }
}

new RB_Courier_Selector();
