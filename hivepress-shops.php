<?php
/**
 * Plugin Name: HivePress Shops
 * Description: Shop directory, seller cabinet and UA Pay Box subscription integration for HivePress.
 * Version: 1.4.1
 * Author: UAServer
 * Author URI: https://uaserver.pp.ua/
 * Update URI: https://github.com/portallcomua/Hivepress-Shops
 * Text Domain: hivepress-shops
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 */
if (!defined('ABSPATH')) exit;

define('HPS_VERSION', '1.4.1');
define('HPS_FILE', __FILE__);
define('HPS_BASENAME', plugin_basename(__FILE__));
define('HPS_REPO', 'portallcomua/Hivepress-Shops');
define('HPS_SERVICE', 'hivepress-shops');

final class HPS_Plugin {
    private static $instance = null;
    private $lang = 'uk';
    private $contacts_template_rendered = false;

    public static function instance() {
        if (null === self::$instance) self::$instance = new self();
        return self::$instance;
    }

    private function __construct() {
        $locale = function_exists('determine_locale') ? determine_locale() : get_locale();
        $this->lang = (0 === strpos(strtolower((string)$locale), 'uk')) ? 'uk' : 'en';
        add_action('init', array($this, 'register_role'));
        add_action('init', array($this, 'sync_shop_vendor_roles'), 99);
        add_action('add_user_role', array($this, 'sync_vendor_role'), 10, 2);
        add_action('remove_user_role', array($this, 'sync_vendor_role'), 10, 2);
        add_action('set_user_role', array($this, 'sync_vendor_role'), 10, 3);
        add_action('init', array($this, 'register_shortcodes'));
        add_action('init', array($this, 'maybe_upgrade'), 25);
        add_action('init', array($this, 'handle_frontend'));
        add_action('admin_menu', array($this, 'admin_menu'));
        add_action('pre_get_posts', array($this, 'filter_shop_listings'));
        add_action('show_user_profile', array($this, 'user_profile_fields'));
        add_action('edit_user_profile', array($this, 'user_profile_fields'));
        add_action('personal_options_update', array($this, 'save_user_profile_fields'));
        add_action('edit_user_profile_update', array($this, 'save_user_profile_fields'));
        add_action('admin_post_hps_save_shop', array($this, 'save_shop_admin'));
        add_action('admin_post_hps_manual_payment', array($this, 'manual_payment'));
        add_action('hps_expiry_check', array($this, 'expiry_check'));
        add_action('wp', array($this, 'schedule'));
        add_filter('hivepress/v1/templates/listing_view_page', array($this, 'listing_contacts_template'), 100);
        add_filter('the_content', array($this, 'listing_contacts'), 30);
        add_action('admin_init', array($this, 'updater'));
        add_action('upgrader_process_complete', array($this, 'clear_update_cache'), 10, 2);
        add_action('plugins_loaded', array($this, 'paybox_service'), 30);
    }

    private function t($uk, $en) { return 'uk' === $this->lang ? $uk : $en; }
    private function is_shop($uid = 0) {
        $u = get_userdata($uid ? $uid : get_current_user_id());
        return $u && in_array('shop', (array)$u->roles, true);
    }
    private function can_manage() { return current_user_can('manage_options'); }

    public function sync_vendor_role($user_id, $role = '', $old_roles = array()) {
        $user = get_userdata((int)$user_id);
        if (!$user || !get_role('hp_vendor')) return;
        $has_shop = in_array('shop', (array)$user->roles, true);
        $has_vendor = in_array('hp_vendor', (array)$user->roles, true);
        if ($has_shop && !$has_vendor) {
            $user->add_role('hp_vendor');
        } elseif (!$has_shop && $has_vendor) {
            $user->remove_role('hp_vendor');
        }
    }

    public function sync_shop_vendor_roles() {
        if (!get_role('hp_vendor')) return;
        $users = get_users(array('role' => 'shop', 'fields' => 'ID', 'number' => -1));
        foreach ($users as $user_id) $this->sync_vendor_role($user_id);
    }

    private function shop_is_expired($uid) {
        $end = trim((string)$this->meta($uid, 'expires'));
        return (bool)($end && preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) && $end < current_time('Y-m-d'));
    }
    private function meta($uid, $key, $default = '') {
        $value = get_user_meta((int)$uid, 'hps_' . $key, true);
        return '' === $value || null === $value ? $default : $value;
    }
    private function setting($key, $default = '') {
        $s = get_option('hps_settings', array());
        return isset($s[$key]) ? $s[$key] : $default;
    }
    private function notice($message, $type = 'success') {
        return '<div class="hps-notice hps-' . esc_attr($type) . '">' . esc_html($message) . '</div>';
    }
    private function styles() {
        return '<style>
        .hps-wrap{max-width:1120px;margin:22px auto;color:inherit}.hps-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:15px}
        .hps-card{background:#fff;color:#202124;border:1px solid #dcdcde;border-radius:10px;padding:18px;margin:14px 0;box-sizing:border-box}
        .hps-wrap label{display:block;font-weight:600;margin:10px 0 5px}.hps-wrap input,.hps-wrap textarea,.hps-wrap select{width:100%;max-width:100%;padding:10px;border:1px solid #a7aaad;border-radius:5px;box-sizing:border-box}
        .hps-btn{display:inline-block;background:#2271b1;color:#fff!important;text-decoration:none!important;border:0;border-radius:5px;padding:10px 15px;margin:5px 5px 5px 0;cursor:pointer}
        .hps-muted{font-size:13px;color:#646970}.hps-notice{padding:12px;margin:12px 0;border-radius:5px}.hps-success{background:#edfaef}.hps-error{background:#fcf0f1}
        .hps-table{width:100%;border-collapse:collapse}.hps-table th,.hps-table td{padding:10px;border-bottom:1px solid #ddd;text-align:left;vertical-align:middle}
        .hps-logo{width:66px;height:66px;object-fit:contain;display:inline-block}.hps-view[hidden]{display:none!important}.hps-map{width:100%;height:230px;border:0;border-radius:8px}
        .hps-actions{display:flex;flex-wrap:wrap;gap:6px}.hps-count{font-size:28px;font-weight:700}
        @media(max-width:650px){.hps-table{font-size:12px}.hps-table th,.hps-table td{padding:6px}.hps-logo{width:44px;height:44px}.hps-overflow{overflow-x:auto}}
        </style>';
    }

    public function register_role() {
        $role = get_role('shop');
        if (!$role) $role = add_role('shop', $this->t('Крамниця', 'Shop'), array('read'=>true,'upload_files'=>true));
        if ($role) {
            $role->add_cap('read');
            $role->add_cap('upload_files');
        }
        // Shop owners do not receive Voice ADD bulk import/export access.
        if (function_exists('vahpp_setup')) {
            $roles = (array)get_option('vahp_allowed_roles', array('administrator','vahp_manager'));
            $roles = array_values(array_diff($roles, array('shop')));
            update_option('vahp_allowed_roles', $roles);
        }
    }

    public function register_shortcodes() {
        add_shortcode('hps_apply', array($this, 'application_form'));
        add_shortcode('hps_account', array($this, 'account'));
        add_shortcode('hps_shops', array($this, 'directory'));
        add_shortcode('hps_instructions', array($this, 'instructions'));
    }

    public function activate() {
        $this->register_role();
        $pages = array(
            'shop-application' => array('[hps_apply]', $this->t('Заявка на створення крамниці','Apply for a shop')),
            'shop-account' => array('[hps_account]', $this->t('Кабінет крамниці','Shop account')),
            'shops' => array('[hps_shops]', $this->t('Крамниці','Shops')),
            'shop-instructions' => array('[hps_instructions]', $this->t('Інструкція для крамниць','Shop instructions')),
        );
        foreach ($pages as $slug => $page) {
            $existing = get_page_by_path($slug, OBJECT, 'page');
            if (!$existing) {
                wp_insert_post(array('post_type'=>'page','post_status'=>'publish','post_name'=>$slug,'post_title'=>$page[1],'post_content'=>$page[0]));
            } elseif (false === strpos($existing->post_content, $page[0])) {
                wp_update_post(array('ID'=>$existing->ID,'post_content'=>trim($existing->post_content . "\n\n" . $page[0])));
            }
        }
        if (!wp_next_scheduled('hps_expiry_check')) wp_schedule_event(time()+3600, 'daily', 'hps_expiry_check');
        update_option('hps_db_version', HPS_VERSION, false);
        flush_rewrite_rules();
    }

    public function maybe_upgrade() {
        if (get_option('hps_db_version') !== HPS_VERSION) {
            $this->sync_pages();
            update_option('hps_db_version', HPS_VERSION, false);
        }
    }

    public function sync_pages() {
        $pages = array(
            'shop-application' => array('[hps_apply]', 'Заявка на створення крамниці', 'Apply for a shop'),
            'shop-account' => array('[hps_account]', 'Кабінет крамниці', 'Shop account'),
            'shops' => array('[hps_shops]', 'Крамниці', 'Shops'),
            'shop-instructions' => array('[hps_instructions]', 'Інструкція для крамниць', 'Shop instructions'),
        );
        foreach ($pages as $slug => $data) {
            $page = get_page_by_path($slug, OBJECT, 'page');
            if (!$page) {
                $id = wp_insert_post(array('post_type'=>'page','post_status'=>'publish','post_name'=>$slug,'post_title'=>$this->t($data[1],$data[2]),'post_content'=>$data[0]));
                if ($id && !is_wp_error($id)) update_post_meta($id,'_hps_managed_page',$slug);
                continue;
            }
            if (false === strpos($page->post_content,$data[0])) {
                wp_update_post(array('ID'=>$page->ID,'post_content'=>trim($page->post_content . "\n\n" . $data[0])));
            }
            $managed = get_post_meta($page->ID,'_hps_managed_page',true);
            if ($managed === $slug || in_array($page->post_title,array($data[1],$data[2]),true)) {
                update_post_meta($page->ID,'_hps_managed_page',$slug);
                $title = $this->t($data[1],$data[2]);
                if ($page->post_title !== $title) wp_update_post(array('ID'=>$page->ID,'post_title'=>$title));
            }
        }
    }

    public function deactivate() {
        wp_clear_scheduled_hook('hps_expiry_check');
        flush_rewrite_rules();
    }

    public function paybox_service() {
        $register = '\\UAPM\\PayBox\\upb_register_service';
        if (function_exists($register)) call_user_func($register, HPS_SERVICE, 'HivePress Shops', array('service_type'=>'license','enabled'=>1,'days'=>30));
    }

    private function page_url($slug) {
        $page = get_page_by_path($slug);
        return $page ? get_permalink($page) : home_url('/' . $slug . '/');
    }

    private function logo_html($uid, $class = 'hps-logo') {
        $id = absint($this->meta($uid, 'logo_id'));
        $url = $id ? wp_get_attachment_image_url($id, 'medium') : '';
        return $url ? '<img class="' . esc_attr($class) . '" src="' . esc_url($url) . '" alt="' . esc_attr($this->meta($uid,'name')) . '">' : '';
    }

    private function listings_url($uid) {
        $base = get_post_type_archive_link('hp_listing');
        if (!$base) $base = home_url('/');
        return add_query_arg('hps_shop', absint($uid), $base);
    }

    public function filter_shop_listings($query) {
        if (is_admin() || !$query->is_main_query()) return;
        $uid = isset($_GET['hps_shop']) ? absint($_GET['hps_shop']) : 0;
        if ($uid && $query->is_post_type_archive('hp_listing')) {
            $query->set('author', $uid);
            $query->set('post_type', 'hp_listing');
        }
    }

    private function listings_count($uid) {
        $counts = count_many_users_posts(array(absint($uid)), 'hp_listing', true);
        return isset($counts[$uid]) ? (int)$counts[$uid] : 0;
    }

    public function application_form() {
        if (!is_user_logged_in()) return $this->styles() . '<div class="hps-wrap">' . esc_html($this->t('Увійдіть, щоб подати заявку або відредагувати дані крамниці.','Log in to apply or edit your shop details.')) . '</div>';
        $uid = get_current_user_id();
        $message = '';
        if (isset($_GET['hps_saved'])) $message = $this->notice($this->t('Дані крамниці збережено.','Shop details saved.'));
        if (isset($_GET['hps_error'])) $message = $this->notice(sanitize_text_field(wp_unslash($_GET['hps_error'])), 'error');
        $u = wp_get_current_user();
        ob_start();
        echo $this->styles() . '<div class="hps-wrap">' . $message . '<form class="hps-card" method="post" enctype="multipart/form-data">';
        wp_nonce_field('hps_save_front', 'hps_nonce');
        echo '<input type="hidden" name="hps_action" value="save_front">';
        echo '<h2>' . esc_html($this->t('Дані магазину','Shop details')) . '</h2>';
        $fields = array(
            'name'=>array($this->t('Назва магазину','Shop name'),$this->meta($uid,'name'), 'text','required maxlength="100"'),
            'site'=>array($this->t('Сайт магазину','Shop website'),$this->meta($uid,'site'),'url','placeholder="https://"'),
            'email'=>array('Email',$this->meta($uid,'email',$u->user_email),'email','required'),
            'phone'=>array($this->t('Телефон','Phone'),$this->meta($uid,'phone'),'tel','required inputmode="tel" maxlength="25" placeholder="+380 (__) ___-__-__"'),
            'address'=>array($this->t('Адреса','Address'),$this->meta($uid,'address'),'text',''),
        );
        foreach ($fields as $key=>$field) {
            echo '<label>' . esc_html($field[0]) . '</label><input type="' . esc_attr($field[2]) . '" name="shop_' . esc_attr($key) . '" value="' . esc_attr($field[1]) . '" ' . $field[3] . '>';
        }
        echo '<label>' . esc_html($this->t('Логотип магазину','Shop logo')) . '</label><input type="file" name="shop_logo" accept="image/png,image/jpeg,image/webp">';
        echo '<p class="hps-muted">' . esc_html(sprintf($this->t('Назва файлу має відповідати логіну користувача: %s.png','Filename should match the user login: %s.png'), $u->user_login)) . '</p>';
        echo $this->logo_html($uid);
        echo '<label>' . esc_html($this->t('Короткий опис (до 300 символів)','Short description (up to 300 characters)')) . '</label><textarea name="shop_description" maxlength="300" rows="4">' . esc_textarea($this->meta($uid,'description')) . '</textarea>';
        echo '<p class="hps-muted"><span id="hps-chars">0</span>/300</p><button class="hps-btn" type="submit">' . esc_html($this->t('Зберегти дані','Save details')) . '</button></form>';
        echo '<script>(function(){var t=document.querySelector("[name=shop_description]"),o=document.getElementById("hps-chars");if(t&&o){var f=function(){o.textContent=t.value.length};t.addEventListener("input",f);f();}var p=document.querySelector("[name=shop_phone]");if(p){p.addEventListener("input",function(){var d=this.value.replace(/\\D/g,"");if(d.indexOf("380")===0){d=d.substring(3,12);var a=d.substring(0,2),b=d.substring(2,5),c=d.substring(5,7),e=d.substring(7,9);this.value="+380"+(a?" ("+a:"")+(a.length===2?") ":"")+(b?b:"")+(c?"-"+c:"")+(e?"-"+e:"");}else{d=d.substring(0,15);this.value=d?"+"+d.replace(/(\\d{3})(?=\\d)/g,"$1 "):"";}});}})();</script></div>';
        return ob_get_clean();
    }

    public function handle_frontend() {
        if (empty($_POST['hps_action']) || 'save_front' !== sanitize_key(wp_unslash($_POST['hps_action'])) || !is_user_logged_in()) return;
        if (!isset($_POST['hps_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hps_nonce'])), 'hps_save_front')) return;
        $uid = get_current_user_id();
        $values = array(
            'name'=>sanitize_text_field(wp_unslash($_POST['shop_name'] ?? '')),
            'site'=>esc_url_raw(wp_unslash($_POST['shop_site'] ?? '')),
            'email'=>sanitize_email(wp_unslash($_POST['shop_email'] ?? '')),
            'phone'=>sanitize_text_field(wp_unslash($_POST['shop_phone'] ?? '')),
            'address'=>sanitize_text_field(wp_unslash($_POST['shop_address'] ?? '')),
            'description'=>sanitize_textarea_field(wp_unslash($_POST['shop_description'] ?? '')),
        );
        if ('' === $values['name'] || !is_email($values['email']) || '' === $values['phone']) {
            wp_safe_redirect(add_query_arg('hps_error', rawurlencode($this->t('Перевірте назву, email і телефон.','Check the shop name, email and phone.')), wp_get_referer() ?: $this->page_url('shop-application'))); exit;
        }
        $values['description'] = function_exists('mb_substr') ? mb_substr($values['description'],0,300) : substr($values['description'],0,300);
        foreach ($values as $key=>$value) update_user_meta($uid,'hps_'.$key,$value);
        if (!empty($_FILES['shop_logo']['name'])) {
            $file = $_FILES['shop_logo'];
            if (!empty($file['error'])) {
                wp_safe_redirect(add_query_arg('hps_error', rawurlencode($this->t('Не вдалося завантажити логотип.','Logo upload failed.')), wp_get_referer())); exit;
            }
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $checked = wp_check_filetype_and_ext($file['tmp_name'], $file['name']);
            if (!in_array($checked['type'], array('image/png','image/jpeg','image/webp'), true)) {
                wp_safe_redirect(add_query_arg('hps_error', rawurlencode($this->t('Дозволені PNG, JPG або WEBP.','Only PNG, JPG or WEBP images are allowed.')), wp_get_referer())); exit;
            }
            $attachment = media_handle_upload('shop_logo', 0);
            if (!is_wp_error($attachment)) {
                update_user_meta($uid,'hps_logo_id',(int)$attachment);
            }
        }
        if (!$this->is_shop($uid)) update_user_meta($uid,'hps_application_status','pending');
        wp_safe_redirect(add_query_arg('hps_saved','1',wp_get_referer() ?: $this->page_url('shop-account'))); exit;
    }

    public function directory() {
        $users = get_users(array('role'=>'shop','number'=>-1,'orderby'=>'display_name','order'=>'ASC'));
        $table_id = 'hps-directory-table';
        $cards_id = 'hps-directory-cards';
        ob_start();
        echo $this->styles() . '<div class="hps-wrap"><div class="hps-actions"><button type="button" class="hps-btn" data-hps-view="table">' . esc_html($this->t('Таблиця','Table')) . '</button><button type="button" class="hps-btn" data-hps-view="cards">' . esc_html($this->t('Блоки','Cards')) . '</button></div>';
        echo '<div class="hps-overflow hps-view" id="' . esc_attr($table_id) . '"><table class="hps-table"><thead><tr><th></th><th>' . esc_html($this->t('Магазин','Shop')) . '</th><th>' . esc_html($this->t('Адреса','Address')) . '</th><th>' . esc_html($this->t('Телефон','Phone')) . '</th><th>' . esc_html($this->t('Опис','Description')) . '</th></tr></thead><tbody>';
        $cards = '';
        foreach ($users as $user) {
            if ($this->shop_is_expired((int)$user->ID)) continue;
            $uid = (int)$user->ID;
            if ('approved' === $this->meta($uid,'application_status','approved') || $this->is_shop($uid)) {
                $name = $this->meta($uid,'name',$user->display_name);
                $site = $this->meta($uid,'site');
                $phone = $this->meta($uid,'phone');
                $address = $this->meta($uid,'address');
                $desc = $this->meta($uid,'description');
                $list_url = $this->listings_url($uid);
                $site_url = $site ? $site : $list_url;
                $logo = $this->logo_html($uid);
                echo '<tr><td><a target="_blank" rel="noopener noreferrer" href="' . esc_url($list_url) . '">' . $logo . '</a></td><td><a target="_blank" rel="noopener noreferrer" href="' . esc_url($site_url) . '">' . esc_html($name) . '</a></td><td>' . esc_html($address) . '</td><td><a href="tel:' . esc_attr(preg_replace('/[^0-9+]/','',$phone)) . '">' . esc_html($phone) . '</a></td><td>' . esc_html($desc) . '</td></tr>';
                $cards .= '<article class="hps-card">' . $logo . '<h3><a target="_blank" rel="noopener noreferrer" href="' . esc_url($site_url) . '">' . esc_html($name) . '</a></h3><p>' . esc_html($address) . '</p><p><a href="tel:' . esc_attr(preg_replace('/[^0-9+]/','',$phone)) . '">' . esc_html($phone) . '</a></p><p>' . esc_html($desc) . '</p><a class="hps-btn" target="_blank" rel="noopener noreferrer" href="' . esc_url($list_url) . '">' . esc_html($this->t('Оголошення магазину','Shop listings')) . '</a></article>';
            }
        }
        echo '</tbody></table></div><div class="hps-grid hps-view" id="' . esc_attr($cards_id) . '" hidden>' . $cards . '</div>';
        echo '<script>(function(){var w=document.currentScript.parentNode;w.querySelectorAll("[data-hps-view]").forEach(function(b){b.addEventListener("click",function(){var c=b.getAttribute("data-hps-view")==="cards";w.querySelector("#' . esc_js($table_id) . '").hidden=c;w.querySelector("#' . esc_js($cards_id) . '").hidden=!c;});});})();</script></div>';
        return ob_get_clean();
    }

    private function paybox_service_id() {
        $fn = '\\UAPM\\PayBox\\upb_service_id';
        return function_exists($fn) ? (int)call_user_func($fn, HPS_SERVICE) : 0;
    }

    private function freemius_checkout_url($uid) {
        $id = $this->paybox_service_id();
        if ($id && class_exists('\\UAPM\\PayBox\\UPB_Services') && class_exists('\\UAPM\\PayBox\\UPB_Freemius')) {
            $service = call_user_func('\\UAPM\\PayBox\\UPB_Services::get', $id);
            if ($service) {
                $url = call_user_func('\\UAPM\\PayBox\\UPB_Freemius::checkout_url', $service);
                $user = get_userdata($uid);
                if ($url && $user instanceof WP_User && is_email($user->user_email)) return add_query_arg(array('user_email'=>$user->user_email,'readonly_user'=>'true'),$url);
            }
        }
        return '';
    }

    private function privat_checkout_url() {
        $id = $this->paybox_service_id();
        if ($id && class_exists('\\UAPM\\PayBox\\UPB_Services')) {
            $service = call_user_func('\\UAPM\\PayBox\\UPB_Services::get', $id);
            if ($service && !empty($service['privat_konvert_enabled']) && !empty($service['privat_konvert_url'])) {
                return esc_url_raw($service['privat_konvert_url']);
            }
        }
        return '';
    }

    private function paybox_status($uid) {
        $id = $this->paybox_service_id();
        if (!$id || !class_exists('\\UAPM\\PayBox\\UPB_Premium')) return array();
        $state = call_user_func('\\UAPM\\PayBox\\UPB_Premium::state', (int)$uid, $id);
        global $wpdb;
        $table = $wpdb->prefix . 'upb_licenses';
        $user = get_userdata($uid);
        if (!$user instanceof WP_User) return array();
        $email = sanitize_email($user->user_email);
        $row = $wpdb->get_row($wpdb->prepare("SELECT license_id,status,expires,environment,payment_amount,payment_currency,updated_at FROM {$table} WHERE service_id=%d AND LOWER(email)=LOWER(%s) AND status='active' ORDER BY updated_at DESC,id DESC LIMIT 1", $id, $email), ARRAY_A);
        if ($row) {
            $payment_key = 'upb:' . $row['license_id'] . ':' . $row['updated_at'];
            $history = get_user_meta($uid,'hps_payments',true);
            if (!is_array($history)) $history = array();
            $known = array_column($history,'source_key');
            if (!in_array($payment_key,$known,true)) {
                $history[] = array('source_key'=>$payment_key,'amount'=>$row['payment_amount'].' '.$row['payment_currency'],'amount_numeric'=>(float)$row['payment_amount'],'currency'=>$row['payment_currency'],'method'=>('privat_konvert' === $row['environment'] ? 'privat' : 'freemius'),'date'=>substr($row['updated_at'],0,10),'until'=>$row['expires'] ? wp_date('Y-m-d',(int)$row['expires']) : $this->t('Безстроково','Lifetime'));
                update_user_meta($uid,'hps_payments',$history);
            }
        }
        if (!empty($state['expires'])) update_user_meta($uid,'hps_expires',wp_date('Y-m-d',(int)$state['expires']));
        elseif (isset($state['state']) && 'unlimited' === $state['state']) delete_user_meta($uid,'hps_expires');
        return $state;
    }

    public function account() {
        if (!is_user_logged_in()) return $this->styles() . '<div class="hps-wrap">' . esc_html($this->t('Увійдіть, щоб відкрити кабінет крамниці.','Log in to access the shop account.')) . '</div>';
        $uid = get_current_user_id();
        if (!$this->is_shop($uid)) {
            $listings_url = $this->listings_url($uid);
            $output = $this->styles() . '<div class="hps-wrap"><h2>' . esc_html($this->t('Мій кабінет продавця','My seller account')) . '</h2>';
            $output .= '<section class="hps-card"><h3>' . esc_html($this->t('Мої оголошення','My listings')) . '</h3><p>' . esc_html($this->t('Керуйте своїми оголошеннями та замовленнями в одному місці.','Manage your listings and orders in one place.')) . '</p><a class="hps-btn" href="' . esc_url($listings_url) . '">' . esc_html($this->t('Переглянути мої оголошення','View my listings')) . '</a> <a class="hps-btn" href="' . esc_url($this->page_url('shop-application')) . '">' . esc_html($this->t('Подати заявку на Крамницю','Apply for a Shop')) . '</a></section>';
            if (shortcode_exists('ua_hpnp_seller_orders')) {
                $output .= do_shortcode('[ua_hpnp_seller_orders]');
            }
            if (shortcode_exists('ua_hpnp_buyer_orders')) {
                $output .= do_shortcode('[ua_hpnp_buyer_orders]');
            }
            if (!shortcode_exists('ua_hpnp_seller_orders')) {
                $output .= '<section class="hps-card"><p>' . esc_html($this->t('Для керування доставкою активуйте плагін UA HP Nova Poshta.','Activate UA HP Nova Poshta to manage delivery orders.')) . '</p></section>';
            }
            $output .= '</div>';
            return $output;
        }
        $state = $this->paybox_status($uid);
        $end = $this->meta($uid,'expires');
        $days = $end ? max(0,(int)floor((strtotime($end . ' 23:59:59') - current_time('timestamp')) / DAY_IN_SECONDS)) : 0;
        $count = $this->listings_count($uid);
        $history = get_user_meta($uid,'hps_payments',true);
        if (!is_array($history)) $history = array();
        $rows = '';
        foreach (array_reverse($history) as $payment) {
            $rows .= '<tr><td>' . esc_html($payment['date'] ?? '') . '</td><td>' . esc_html($payment['amount'] ?? '') . '</td><td>' . esc_html($this->method_label($payment['method'] ?? '')) . '</td><td>' . esc_html($payment['until'] ?? '') . '</td></tr>';
        }
        $freemius_url = $this->freemius_checkout_url($uid);
        $privat_url = $this->privat_checkout_url();
        $paypal_url = '';
        ob_start();
        echo $this->styles() . '<div class="hps-wrap"><h2>' . esc_html($this->t('Кабінет крамниці','Shop account')) . '</h2>';
        if (shortcode_exists('ua_hpnp_seller_orders')) { echo do_shortcode('[ua_hpnp_seller_orders]'); }
        if (shortcode_exists('ua_hpnp_buyer_orders')) { echo do_shortcode('[ua_hpnp_buyer_orders]'); }
        if (isset($_GET['hps_saved'])) echo $this->notice($this->t('Дані оновлено.','Details updated.'));
        echo '<div class="hps-grid"><section class="hps-card"><h3>' . esc_html($this->meta($uid,'name')) . '</h3>' . $this->logo_html($uid) . '<p>' . esc_html($this->meta($uid,'email')) . '</p><p><a href="tel:' . esc_attr(preg_replace('/[^0-9+]/','',$this->meta($uid,'phone'))) . '">' . esc_html($this->meta($uid,'phone')) . '</a></p><p>' . esc_html($this->meta($uid,'address')) . '</p><a class="hps-btn" href="' . esc_url($this->page_url('shop-application')) . '">' . esc_html($this->t('Редагувати дані','Edit details')) . '</a></section>';
        echo '<section class="hps-card"><h3>' . esc_html($this->t('Мої оголошення','My listings')) . '</h3><div class="hps-count">' . (int)$count . '</div><a class="hps-btn" href="' . esc_url($this->listings_url($uid)) . '">' . esc_html($this->t('Переглянути оголошення','View listings')) . '</a></section>';
        echo '<section class="hps-card"><h3>' . esc_html($this->t('Термін дії крамниці','Shop subscription')) . '</h3><p><strong>' . esc_html($end ? $end : $this->t('Не встановлено','Not set')) . '</strong></p><p>' . esc_html($end ? sprintf($this->t('Залишилося днів: %d','Days remaining: %d'),$days) : '') . '</p></section></div>';
        echo '<section class="hps-card"><h3>' . esc_html($this->t('Продовжити крамницю','Renew shop')) . '</h3>';
        if ('uk' === $this->lang) {
            if ($freemius_url) echo '<a class="hps-btn" target="_blank" rel="noopener noreferrer" href="' . esc_url($freemius_url) . '">' . esc_html($this->t('Оплатити Freemius','Pay with Freemius')) . '</a>';
            if ($privat_url) echo '<a class="hps-btn" target="_blank" rel="noopener noreferrer" href="' . esc_url($privat_url) . '">' . esc_html($this->t('Приват Конверт','Privat Envelope')) . '</a>';
            if ($paypal_url) echo '<a class="hps-btn" target="_blank" rel="noopener noreferrer" href="' . esc_url($paypal_url) . '">PayPal</a>';
        } else {
            if ($freemius_url) echo '<a class="hps-btn" target="_blank" rel="noopener noreferrer" href="' . esc_url($freemius_url) . '">' . esc_html($this->t('Оплатити Freemius','Pay with Freemius')) . '</a>';
        }
        if (!$freemius_url && !$privat_url) echo '<p class="hps-muted">' . esc_html($this->t('Оплату ще не налаштовано. Перевірте послугу hivepress-shops у UA Project Manager → UA Pay Box.','Payments are not configured yet. Check the hivepress-shops service in UA Project Manager → UA Pay Box.')) . '</p>';
        echo '<p class="hps-muted">' . esc_html($this->t('Платежі Freemius синхронізуються через UA Project Manager / Pay Box. Приват Конверт і готівку адміністратор додає вручну після перевірки.','Freemius payments sync through UA Project Manager / Pay Box. Privat Envelope and cash payments are entered manually by the administrator after verification.')) . '</p></section>';
        echo '<section class="hps-card"><h3>' . esc_html($this->t('Додавання оголошень','Listing management')) . '</h3><p class="hps-muted">' . esc_html($this->t('Масове завантаження оголошень виконує адміністратор. Щоб додати або оновити багато оголошень, зверніться до адміністрації сайту. Самостійний CSV-імпорт та експорт для крамниць не передбачений.','Bulk listing uploads are handled by the site administrator. Contact the administrator to add or update many listings. Self-service CSV import and export are not available to shops.')) . '</p></section>';
        echo '<section class="hps-card"><h3>' . esc_html($this->t('Історія оплат','Payment history')) . '</h3><div class="hps-overflow"><table class="hps-table"><thead><tr><th>' . esc_html($this->t('Дата','Date')) . '</th><th>' . esc_html($this->t('Сума','Amount')) . '</th><th>' . esc_html($this->t('Метод','Method')) . '</th><th>' . esc_html($this->t('Діє до','Expires')) . '</th></tr></thead><tbody>' . ($rows ?: '<tr><td colspan="4">' . esc_html($this->t('Оплат поки немає.','No payments recorded yet.')) . '</td></tr>') . '</tbody></table></div></section></div>';
        return ob_get_clean();
    }

    private function method_label($method) {
        $map = array('freemius'=>'Freemius','privat'=>$this->t('Приват Конверт','Privat Envelope'),'envelope'=>$this->t('Приват Конверт','Privat Envelope'),'paypal'=>'PayPal','cash'=>$this->t('Готівка','Cash'),'liqpay'=>'LiqPay');
        return isset($map[$method]) ? $map[$method] : $method;
    }

    public function instructions() {
        $items = array(
            $this->t('Заповніть дані магазину в кабінеті та завантажте логотип. Назвіть файл відповідно до логіну WordPress, наприклад username.png.','Complete your shop profile and upload a logo. Name the file after your WordPress login, for example username.png.'),
            $this->t('Після призначення ролі «Крамниця» ваші оголошення автоматично належать вашому магазину.','After the Shop role is assigned, listings you create belong to your shop automatically.'),
            $this->t('Публічний каталог показує крамниці, яким адміністратор призначив відповідну роль.','The public directory displays shops approved by the administrator.'),
            $this->t('У кабінеті доступні статистика оголошень, історія оплат і дата завершення підписки. За 7 днів до завершення ми надішлемо нагадування.','Your account shows listing statistics, payment history and subscription expiry. We send a reminder 7 days before expiry.'),
        );
        $out = $this->styles() . '<div class="hps-wrap"><section class="hps-card"><h2>' . esc_html($this->t('Інструкція для крамниці','Shop instructions')) . '</h2><ol>';
        foreach ($items as $item) $out .= '<li>' . esc_html($item) . '</li>';
        return $out . '</ol><p>' . esc_html($this->t('Замовлення Нової пошти та оголошення доступні у вашому кабінеті продавця.','Nova Poshta orders and listings are available in your seller account.')) . '</p></section></div>';
    }

    private function listing_contacts_markup($uid) {
        $name = $this->meta($uid,'name',get_the_author_meta('display_name',$uid));
        $phone = $this->meta($uid,'phone');
        $address = $this->meta($uid,'address');
        $site = $this->meta($uid,'site');
        $map = $address ? '<iframe class="hps-map" loading="lazy" referrerpolicy="no-referrer-when-downgrade" src="https://maps.google.com/maps?q=' . rawurlencode($address) . '&output=embed" title="' . esc_attr($this->t('Мапа магазину','Shop map')) . '"></iframe>' : '';
        return '<section class="hps-card hps-wrap hps-shop-contacts"><h3>' . esc_html($this->t('Контакти магазину','Shop contacts')) . '</h3><div class="hps-grid"><div>' . $this->logo_html($uid) . '<p><strong>' . esc_html($name) . '</strong></p>' . ($site ? '<p><a target="_blank" rel="noopener noreferrer" href="' . esc_url($site) . '">' . esc_html($site) . '</a></p>' : '') . '<p><a href="tel:' . esc_attr(preg_replace('/[^0-9+]/','',$phone)) . '">' . esc_html($phone) . '</a></p><p>' . esc_html($address) . '</p></div><div>' . $map . '</div></div></section>';
    }

    public function listing_contacts_template($template) {
        if (is_admin() || !is_singular('hp_listing')) return $template;
        $post = get_post();
        if (!$post || !$this->is_shop((int)$post->post_author) || !function_exists('hivepress')) return $template;
        $markup = $this->listing_contacts_markup((int)$post->post_author);
        $merged = hivepress()->template->merge_blocks($template, array(
            'listing_content' => array(
                'blocks' => array(
                    'hps_shop_contacts' => array('type'=>'content','content'=>$markup,'_order'=>90),
                ),
            ),
        ));
        $json = wp_json_encode($merged);
        $this->contacts_template_rendered = is_string($json) && false !== strpos($json,'hps_shop_contacts');
        return $merged;
    }

    public function listing_contacts($content) {
        if (is_admin() || $this->contacts_template_rendered || !is_singular('hp_listing') || !in_the_loop() || !is_main_query()) return $content;
        $post = get_post();
        if (!$post || !$this->is_shop((int)$post->post_author) || false !== strpos($content,'hps-shop-contacts')) return $content;
        return $content . $this->listing_contacts_markup((int)$post->post_author);
    }

    public function schedule() {
        if (!wp_next_scheduled('hps_expiry_check')) wp_schedule_event(time()+3600,'daily','hps_expiry_check');
    }

    public function expiry_check() {
        $users = get_users(array('role'=>'shop','fields'=>array('ID','user_email')));
        $today = current_time('Y-m-d');
        foreach ($users as $user) {
            $this->paybox_status($user->ID);
            $end = $this->meta($user->ID,'expires');
            if (!$end) continue;
            $diff = (int)floor((strtotime($end) - strtotime($today)) / DAY_IN_SECONDS);
            $key = 'hps_expiry_notice_' . $end;
            if (7 === $diff && !get_user_meta($user->ID,$key,true)) {
                $subject = $this->t('Термін дії крамниці закінчується через 7 днів','Your shop subscription expires in 7 days');
                $body = $this->t('Вітаємо! Термін дії вашої крамниці завершується через 7 днів. Продовжіть підписку в кабінеті: ','Hello! Your shop subscription expires in 7 days. Renew it in your account: ') . $this->page_url('shop-account');
                wp_mail($user->user_email,$subject,$body);
                update_user_meta($user->ID,$key,1);
            }
        }
    }

    public function admin_menu() {
        add_menu_page('HivePress Shops v' . HPS_VERSION,$this->t('Крамниці','Shops'),'manage_options','hps-shops',array($this,'admin_page'),'dashicons-store',58);
        add_submenu_page('hps-shops',$this->t('Оплати та налаштування','Payments & settings') . ' v' . HPS_VERSION,$this->t('Оплати та налаштування','Payments & settings') . ' v' . HPS_VERSION,'manage_options','hps-settings',array($this,'settings_page'));
    }

    public function admin_page() {
        if (!$this->can_manage()) return;
        $shop_id = absint($_GET['shop_id'] ?? 0);
        if ($shop_id) {
            $user = get_userdata($shop_id);
            if (!$user || !$this->is_shop($shop_id)) {
                echo '<div class="wrap"><h1>' . esc_html($this->t('Крамницю не знайдено','Shop not found')) . '</h1><p><a href="' . esc_url(admin_url('admin.php?page=hps-shops')) . '">' . esc_html($this->t('← До переліку крамниць','← Back to shops')) . '</a></p></div>';
                return;
            }
            $history = get_user_meta($shop_id,'hps_payments',true);
            if (!is_array($history)) $history = array();
            $this->paybox_status($shop_id);
            echo '<div class="wrap"><h1>' . esc_html($this->meta($shop_id,'name',$user->display_name)) . ' <span style="font-size:13px;color:#646970;font-weight:400">v' . esc_html(HPS_VERSION) . '</span></h1><p><a href="' . esc_url(admin_url('admin.php?page=hps-shops')) . '">' . esc_html($this->t('← До переліку крамниць','← Back to shops')) . '</a></p>';
            echo '<div class="card" style="max-width:900px"><h2>' . esc_html($this->t('Дані крамниці','Shop details')) . '</h2><table class="widefat striped"><tbody>';
            $rows = array($this->t('Власник','Owner')=>$user->display_name,'Email'=>$user->user_email,$this->t('Телефон','Phone')=>$this->meta($shop_id,'phone','—'),$this->t('Сайт','Website')=>$this->meta($shop_id,'site','—'),$this->t('Адреса','Address')=>$this->meta($shop_id,'address','—'),$this->t('Статус заявки','Application status')=>$this->meta($shop_id,'application_status','—'),$this->t('Доступ діє до','Access expires')=>$this->meta($shop_id,'expires','—'),$this->t('Кількість оголошень','Listings')=>(string)$this->listings_count($shop_id));
            foreach ($rows as $label=>$value) echo '<tr><th style="width:220px">' . esc_html($label) . '</th><td>' . esc_html((string)$value) . '</td></tr>';
            echo '</tbody></table><p><a class="button" href="' . esc_url(get_edit_user_link($shop_id)) . '">' . esc_html($this->t('Редагувати дані власника','Edit owner profile')) . '</a> <a class="button" href="' . esc_url($this->listings_url($shop_id)) . '" target="_blank" rel="noopener">' . esc_html($this->t('Переглянути оголошення','View listings')) . '</a></p></div>';
            echo '<h2>' . esc_html($this->t('Історія оплат','Payment history')) . '</h2>';
            if ($history) {
                echo '<table class="widefat striped" style="max-width:1100px"><thead><tr><th>' . esc_html($this->t('Сума','Amount')) . '</th><th>' . esc_html($this->t('Дата оплати','Payment date')) . '</th><th>' . esc_html($this->t('Спосіб оплати','Payment method')) . '</th><th>' . esc_html($this->t('Період до','Paid until')) . '</th><th>Ref</th></tr></thead><tbody>';
                foreach (array_reverse($history) as $p) echo '<tr><td>' . esc_html($p['amount'] ?? '—') . '</td><td>' . esc_html($p['date'] ?? '—') . '</td><td>' . esc_html($this->method_label($p['method'] ?? '')) . '</td><td>' . esc_html($p['until'] ?? '—') . '</td><td>' . esc_html($p['source_key'] ?? '—') . '</td></tr>';
                echo '</tbody></table>';
            } else echo '<p>' . esc_html($this->t('Оплат ще не зафіксовано.','No payments recorded yet.')) . '</p>';
            echo '</div>';
            return;
        }
        $users = get_users(array('role'=>'shop','number'=>-1,'orderby'=>'display_name','order'=>'ASC'));
        echo '<div class="wrap"><h1>' . esc_html($this->t('Крамниці','Shops')) . ' <span style="font-size:13px;color:#646970;font-weight:400">v' . esc_html(HPS_VERSION) . '</span></h1><p>' . esc_html($this->t('Натисніть назву крамниці, щоб переглянути картку та історію оплат.','Select a shop name to view its details and payment history.')) . '</p>';
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html($this->t('Крамниця','Shop')) . '</th><th>' . esc_html($this->t('Власник','Owner')) . '</th><th>Email</th><th>' . esc_html($this->t('Остання оплата','Latest payment')) . '</th><th>' . esc_html($this->t('Діє до','Expires')) . '</th><th>' . esc_html($this->t('Оголошення','Listings')) . '</th></tr></thead><tbody>';
        foreach ($users as $user) {
            $history = get_user_meta($user->ID,'hps_payments',true);
            $last = is_array($history) && $history ? end($history) : array();
            $detail = add_query_arg(array('page'=>'hps-shops','shop_id'=>$user->ID),admin_url('admin.php'));
            echo '<tr><td><strong><a href="' . esc_url($detail) . '">' . esc_html($this->meta($user->ID,'name',$user->display_name)) . '</a></strong></td><td>' . esc_html($user->display_name) . '</td><td>' . esc_html($user->user_email) . '</td><td>' . esc_html($last['amount'] ?? '—') . '</td><td>' . esc_html($this->meta($user->ID,'expires','—')) . '</td><td>' . (int)$this->listings_count($user->ID) . '</td></tr>';
        }
        if (!$users) echo '<tr><td colspan="6">' . esc_html($this->t('Крамниць поки немає.','No shops yet.')) . '</td></tr>';
        echo '</tbody></table></div>';
    }

    public function user_profile_fields($user) {
        if (!$this->can_manage()) return;
        $history = get_user_meta($user->ID,'hps_payments',true);
        if (!is_array($history)) $history = array();
        echo '<h2>HivePress Shops</h2><table class="form-table">';
        echo '<tr><th>' . esc_html($this->t('Роль крамниці','Shop role')) . '</th><td><label><input type="checkbox" name="hps_assign_shop" value="1" ' . checked($this->is_shop($user->ID),true,false) . '> ' . esc_html($this->t('Призначити роль «Крамниця»','Assign Shop role')) . '</label><p class="description">' . esc_html($this->t('Після збереження користувач отримає доступ до кабінету крамниці. Масове завантаження оголошень виконує адміністратор.','After saving, the user can access the shop account. Bulk listing uploads are handled by the site administrator.')) . '</p></td></tr>';
        echo '<tr><th>' . esc_html($this->t('Статус заявки','Application status')) . '</th><td>' . esc_html($this->meta($user->ID,'application_status','—')) . '</td></tr>';
        foreach (array('name'=>'Назва магазину','site'=>'Сайт','phone'=>'Телефон','address'=>'Адреса') as $key=>$label) {
            $type = 'site' === $key ? 'url' : ('phone' === $key ? 'tel' : 'text');
            echo '<tr><th>' . esc_html($this->t($label,$key)) . '</th><td><input class="regular-text" type="' . esc_attr($type) . '" name="hps_profile[' . esc_attr($key) . ']" value="' . esc_attr($this->meta($user->ID,$key)) . '"></td></tr>';
        }
        echo '<tr><th>' . esc_html($this->t('Короткий опис','Short description')) . '</th><td><textarea class="large-text" rows="3" maxlength="300" name="hps_profile[description]">' . esc_textarea($this->meta($user->ID,'description')) . '</textarea></td></tr>';
        echo '<tr><th>' . esc_html($this->t('Додати оплату вручну — сума','Add manual payment — amount')) . '</th><td><input name="hps_payment[amount]" type="number" min="0" step="0.01"></td></tr><tr><th>' . esc_html($this->t('Валюта','Currency')) . '</th><td><input name="hps_payment[currency]" value="' . esc_attr($this->t('UAH','USD')) . '" maxlength="5"></td></tr><tr><th>' . esc_html($this->t('Метод оплати','Payment method')) . '</th><td><select name="hps_payment[method]"><option value="privat">Privat Envelope</option><option value="cash">' . esc_html($this->t('Готівка','Cash')) . '</option><option value="paypal">PayPal</option><option value="liqpay">LiqPay</option><option value="freemius">Freemius</option></select></td></tr><tr><th>' . esc_html($this->t('Дата оплати','Payment date')) . '</th><td><input type="date" name="hps_payment[date]" value="' . esc_attr(current_time('Y-m-d')) . '"></td></tr><tr><th>' . esc_html($this->t('Дата завершення','Expiry date')) . '</th><td><input type="date" name="hps_payment[until]" value="' . esc_attr($this->meta($user->ID,'expires')) . '"></td></tr></table><p class="description">' . esc_html($this->t('Заповніть суму, щоб додати оплату; після збереження профілю термін буде оновлено.','Enter an amount to record a payment; saving the profile also updates the expiry date.')) . '</p>';
        if ($history) {
            echo '<h3>' . esc_html($this->t('Історія оплат','Payment history')) . '</h3><table class="widefat striped"><tr><th>' . esc_html($this->t('Дата','Date')) . '</th><th>' . esc_html($this->t('Сума','Amount')) . '</th><th>' . esc_html($this->t('Метод','Method')) . '</th><th>' . esc_html($this->t('Діє до','Expires')) . '</th></tr>';
            foreach (array_reverse($history) as $p) echo '<tr><td>' . esc_html($p['date'] ?? '') . '</td><td>' . esc_html($p['amount'] ?? '') . '</td><td>' . esc_html($this->method_label($p['method'] ?? '')) . '</td><td>' . esc_html($p['until'] ?? '') . '</td></tr>';
            echo '</table>';
        }
    }

    public function save_user_profile_fields($uid) {
        if (!$this->can_manage() || !current_user_can('edit_user',$uid) || !isset($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])),'update-user_'.$uid)) return;
        $user = get_userdata($uid);
        if (!$user) return;
        if (isset($_POST['hps_profile']) && is_array($_POST['hps_profile'])) {
            $profile = wp_unslash($_POST['hps_profile']);
            update_user_meta($uid,'hps_name',sanitize_text_field($profile['name'] ?? ''));
            update_user_meta($uid,'hps_site',esc_url_raw($profile['site'] ?? ''));
            update_user_meta($uid,'hps_phone',sanitize_text_field($profile['phone'] ?? ''));
            update_user_meta($uid,'hps_address',sanitize_text_field($profile['address'] ?? ''));
            $description = sanitize_textarea_field($profile['description'] ?? '');
            update_user_meta($uid,'hps_description',function_exists('mb_substr') ? mb_substr($description,0,300) : substr($description,0,300));
        }
        $payment_recorded = false;
        if (isset($_POST['hps_payment']) && is_array($_POST['hps_payment'])) {
            $payment = wp_unslash($_POST['hps_payment']);
            $amount_raw = trim((string)($payment['amount'] ?? ''));
            if ('' !== $amount_raw && is_numeric($amount_raw) && (float)$amount_raw >= 0) {
                $date = sanitize_text_field($payment['date'] ?? current_time('Y-m-d'));
                $until = sanitize_text_field($payment['until'] ?? '');
                if (preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$date) && preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$until)) {
                    $currency = strtoupper(sanitize_text_field($payment['currency'] ?? 'UAH'));
                    $method = sanitize_key($payment['method'] ?? 'cash');
                    if (!in_array($method,array('privat','cash','paypal','liqpay','freemius'),true)) $method='cash';
                    $history = get_user_meta($uid,'hps_payments',true);
                    if (!is_array($history)) $history=array();
                    $amount = (float)$amount_raw;
                    $history[] = array('amount'=>number_format($amount,2,'.','').' '.$currency,'amount_numeric'=>$amount,'currency'=>$currency,'method'=>$method,'date'=>$date,'until'=>$until,'source_key'=>'manual:'.wp_generate_uuid4());
                    update_user_meta($uid,'hps_payments',$history);
                    update_user_meta($uid,'hps_expires',$until);
                    update_user_meta($uid,'hps_application_status','approved');
                    $payment_recorded = true;
                }
            }
        }
        $roles = (array)$user->roles;
        $assign_shop = !empty($_POST['hps_assign_shop']) || $payment_recorded;
        if ($assign_shop && !in_array('shop',$roles,true)) {
            $user->add_role('shop');
            update_user_meta($uid,'hps_application_status','approved');
            wp_mail($user->user_email,$this->t('Вашу крамницю схвалено','Your shop has been approved'),$this->t('Вам призначено роль «Крамниця». Відкрийте кабінет: ','You have been assigned the Shop role. Open your account: ') . $this->page_url('shop-account'));
        } elseif (!$assign_shop && in_array('shop',$roles,true)) {
            $user->remove_role('shop');
        }
    }

    public function save_shop_admin() {
        if (!$this->can_manage()) wp_die('Forbidden');
        check_admin_referer('hps_save_shop');
        $uid = absint($_POST['user_id'] ?? 0);
        if (!$uid || !get_userdata($uid)) wp_die('Invalid user');
        $end = sanitize_text_field(wp_unslash($_POST['expires'] ?? ''));
        update_user_meta($uid,'hps_expires',$end);
        wp_safe_redirect(get_edit_user_link($uid)); exit;
    }

    public function manual_payment() {
        if (!$this->can_manage()) wp_die('Forbidden');
        check_admin_referer('hps_manual_payment');
        $uid = absint($_POST['user_id'] ?? 0);
        if (!$uid || !get_userdata($uid)) wp_die('Invalid user');
        $amount = (float)($_POST['amount'] ?? 0);
        $currency = strtoupper(sanitize_text_field(wp_unslash($_POST['currency'] ?? 'UAH')));
        $method = sanitize_key(wp_unslash($_POST['method'] ?? 'cash'));
        $allowed = array('privat','cash','paypal','liqpay','freemius');
        if (!in_array($method,$allowed,true)) $method='cash';
        $date = sanitize_text_field(wp_unslash($_POST['date'] ?? current_time('Y-m-d')));
        $until = sanitize_text_field(wp_unslash($_POST['until'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$until)) wp_die('Invalid date');
        $history = get_user_meta($uid,'hps_payments',true);
        if (!is_array($history)) $history=array();
        $history[] = array('amount'=>number_format($amount,2,'.','').' '.$currency,'amount_numeric'=>$amount,'currency'=>$currency,'method'=>$method,'date'=>$date,'until'=>$until,'source_key'=>'manual:'.wp_generate_uuid4());
        update_user_meta($uid,'hps_payments',$history);
        update_user_meta($uid,'hps_expires',$until);
        update_user_meta($uid,'hps_application_status','approved');
        $user=get_userdata($uid);
        if ($user && !$this->is_shop($uid)) $user->add_role('shop');
        wp_safe_redirect(get_edit_user_link($uid)); exit;
    }

    public function settings_page() {
        if (!$this->can_manage()) return;
        echo '<div class="wrap"><h1>' . esc_html($this->t('Оплати HivePress Shops','HivePress Shops payments')) . ' <span style="font-size:13px;color:#646970;font-weight:400">v' . esc_html(HPS_VERSION) . '</span></h1>';
        $id = $this->paybox_service_id();
        echo '<div class="notice notice-info inline"><p>' . esc_html($this->t('Оплати та автоматичне продовження налаштовуються централізовано в UA Project Manager → UA Pay Box → Послуги. Тут не потрібно вводити окремі посилання чи секрети.','Payments and automatic renewals are managed centrally in UA Project Manager → UA Pay Box → Services. No separate URLs or secrets are required here.')) . '</p></div>';
        echo '<table class="form-table"><tr><th>' . esc_html($this->t('Послуга Pay Box','Pay Box service')) . '</th><td><code>hivepress-shops</code></td></tr><tr><th>' . esc_html($this->t('ID послуги','Service ID')) . '</th><td>' . ($id ? (int)$id : esc_html($this->t('Не зареєстрована — перевірте UA Project Manager','Not registered — check UA Project Manager'))) . '</td></tr></table>';
        echo '<p><a class="button" href="' . esc_url($this->page_url('shop-instructions')) . '">' . esc_html($this->t('Відкрити інструкцію','Open instructions')) . '</a></p></div>';
    }

    public function updater() {
        add_filter('update_plugins_github.com', array($this,'update_uri'), 10, 4);
        add_filter('pre_set_site_transient_update_plugins', array($this,'check_update'));
        add_filter('plugins_api', array($this,'plugin_info'), 10, 3);
        add_filter('upgrader_source_selection', array($this,'fix_update_directory'), 10, 4);
    }
    public function update_uri($update,$plugin_data,$plugin_file,$locales) {
        if (HPS_BASENAME !== $plugin_file) return $update;
        $release=$this->latest_release();
        if (!$release || !version_compare(HPS_VERSION,$release['version'],'<')) return false;
        return array('slug'=>'hivepress-shops','version'=>$release['version'],'url'=>$release['url'],'package'=>$release['package']);
    }
    private function latest_release() {
        $cached=get_transient('hps_latest_release');
        if (is_array($cached)) return $cached;
        $response=wp_remote_get('https://api.github.com/repos/'.HPS_REPO.'/releases/latest',array('timeout'=>12,'headers'=>array('Accept'=>'application/vnd.github+json','User-Agent'=>'HivePress-Shops-Updater')));
        $data = (!is_wp_error($response) && 200 === (int)wp_remote_retrieve_response_code($response)) ? json_decode(wp_remote_retrieve_body($response),true) : array();
        $tag = !empty($data['tag_name']) ? (string)$data['tag_name'] : '';
        $release_url = !empty($data['html_url']) ? esc_url_raw($data['html_url']) : 'https://github.com/'.HPS_REPO.'/releases/latest';
        // HTML fallback avoids GitHub REST API rate limits on shared hosting.
        if ('' === $tag) {
            $page = wp_remote_get('https://github.com/'.HPS_REPO.'/releases/latest',array('timeout'=>18,'redirection'=>5,'headers'=>array('User-Agent'=>'Mozilla/5.0 (compatible; HivePress-Shops-Updater/1.0)')));
            if (!is_wp_error($page) && 200 === (int)wp_remote_retrieve_response_code($page)) {
                $html = wp_remote_retrieve_body($page);
                if (is_string($html) && preg_match('~/'.preg_quote(HPS_REPO,'~').'/releases/tag/([^"?#/<>]+)~i',$html,$match)) $tag = rawurldecode(html_entity_decode($match[1],ENT_QUOTES,'UTF-8'));
            }
        }
        $version=ltrim($tag,'vV');
        if (!preg_match('/^\d+(?:\.\d+){1,2}$/',$version)) return null;
        $package='https://github.com/'.HPS_REPO.'/releases/latest/download/hivepress-shops.zip';
        $release=array('version'=>$version,'url'=>$release_url,'package'=>$package);
        set_transient('hps_latest_release',$release,15*MINUTE_IN_SECONDS);
        return $release;
    }
    public function check_update($transient) {
        if (!is_object($transient) || empty($transient->checked)) return $transient;
        $release=$this->latest_release();
        if ($release && is_array($transient->response) && version_compare(HPS_VERSION,$release['version'],'<')) {
            $transient->response[HPS_BASENAME]=(object)array('slug'=>'hivepress-shops','plugin'=>HPS_BASENAME,'new_version'=>$release['version'],'url'=>$release['url'],'package'=>$release['package']);
        }
        return $transient;
    }
    public function plugin_info($result,$action,$args) {
        if ('plugin_information' !== $action || empty($args->slug) || 'hivepress-shops' !== $args->slug) return $result;
        $release=$this->latest_release();
        if (!$release) return $result;
        return (object)array('name'=>'HivePress Shops','slug'=>'hivepress-shops','version'=>$release['version'],'download_link'=>$release['package'],'requires_php'=>'7.4','sections'=>array('description'=>'Shop directory, seller account and payment management for HivePress.'));
    }
    public function fix_update_directory($source,$remote_source,$upgrader,$hook_extra) {
        if (empty($hook_extra['plugin']) || HPS_BASENAME !== $hook_extra['plugin']) return $source;
        global $wp_filesystem;
        $target=trailingslashit($remote_source).'hivepress-shops/';
        if (untrailingslashit($source) !== untrailingslashit($target) && $wp_filesystem && $wp_filesystem->move($source,$target,true)) return $target;
        return $source;
    }
    public function clear_update_cache($upgrader,$options) {
        if (!empty($options['action']) && 'update' === $options['action'] && (!isset($options['type']) || 'plugin' === $options['type'])) {
            delete_transient('hps_latest_release');
            delete_site_transient('update_plugins');
        }
    }
}
HPS_Plugin::instance();
register_activation_hook(__FILE__, function(){ HPS_Plugin::instance()->activate(); });
register_deactivation_hook(__FILE__, function(){ HPS_Plugin::instance()->deactivate(); });


/* UA Tools shared admin footer and UA Project Manager advertising integration. */
if (!class_exists('UA_Tools_Admin_Promo', false)) {
    final class UA_Tools_Admin_Promo {
        private static $items = array();

        public static function boot($slug, $title) {
            $slug = preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$slug));
            if (!$slug || isset(self::$items[$slug])) return;
            self::$items[$slug] = array('title' => trim(strip_tags((string)$title)));
            add_action('admin_menu', function() use ($slug, $title) {
                add_options_page(
                    $title . ' — ' . (strpos((string)get_locale(), 'uk') === 0 ? 'Реклама' : 'Promotion'),
                    $title . ' — ' . (strpos((string)get_locale(), 'uk') === 0 ? 'Реклама' : 'Promotion'),
                    'manage_options',
                    'ua-tools-promo-' . $slug,
                    function() use ($slug) { UA_Tools_Admin_Promo::settings_page($slug); }
                );
            }, 99);
            add_action('admin_enqueue_scripts', function($hook) use ($slug) {
                if (strpos((string)$hook, 'ua-tools-promo-' . $slug) === false) return;
                wp_enqueue_media();
                wp_add_inline_script('jquery', "jQuery(function($){var frame;$('#uatp-select-{$slug}').on('click',function(e){e.preventDefault();frame=wp.media({title:'Select banner',button:{text:'Use banner'},multiple:false,library:{type:'image'}});frame.on('select',function(){var a=frame.state().get('selection').first().toJSON();$('#uatp-image-id-{$slug}').val(a.id);$('#uatp-preview-{$slug}').attr('src',a.url).show();});frame.open();});$('#uatp-clear-{$slug}').on('click',function(e){e.preventDefault();$('#uatp-image-id-{$slug}').val('');$('#uatp-preview-{$slug}').hide();});});");
            });
            add_action('admin_footer', function() use ($slug) { UA_Tools_Admin_Promo::render_footer($slug); }, 99);
        }

        private static function option_key($slug) { return 'ua_tools_admin_promo_' . preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$slug)); }

        public static function settings_page($slug) {
            if (!current_user_can('manage_options')) wp_die('Access denied');
            $o = get_option(self::option_key($slug), array());
            $o = wp_parse_args(is_array($o) ? $o : array(), array(
                'enabled' => 0, 'html' => '', 'url' => '', 'image_id' => 0, 'project_id' => 0
            ));
            $uk = strpos((string)get_locale(), 'uk') === 0;
            $save_url = admin_url('options.php');
            echo '<div class="wrap"><h1>' . esc_html(self::$items[$slug]['title']) . ' — ' . esc_html($uk ? 'Блок «Всі плагіни» та реклама' : 'All plugins and advertising') . '</h1>';
            echo '<form method="post" action="' . esc_url($save_url) . '">';
            settings_fields('ua_tools_admin_promo_group_' . $slug);
            echo '<input type="hidden" name="' . esc_attr(self::option_key($slug)) . '[enabled]" value="0">';
            echo '<p><label><input type="checkbox" name="' . esc_attr(self::option_key($slug)) . '[enabled]" value="1" ' . checked(!empty($o['enabled']), true, false) . '> ' . esc_html($uk ? 'Показувати блок унизу адмінки' : 'Show the block at the bottom of the admin area') . '</label></p>';
            echo '<h2>' . esc_html($uk ? 'Рекламний блок' : 'Advertising block') . '</h2>';
            echo '<p>' . esc_html($uk ? 'Вкажіть HTML або виберіть банер із медіатеки. Посилання застосовується до банера.' : 'Enter HTML or select a banner from the media library. The URL is used for the banner.') . '</p>';
            echo '<p><label>' . esc_html($uk ? 'HTML-код реклами' : 'Advertisement HTML') . '</label><textarea class="large-text code" rows="6" name="' . esc_attr(self::option_key($slug)) . '[html]">' . esc_textarea($o['html']) . '</textarea></p>';
            echo '<p><label>' . esc_html($uk ? 'URL переходу' : 'Target URL') . '</label><input class="regular-text" type="url" name="' . esc_attr(self::option_key($slug)) . '[url]" value="' . esc_attr($o['url']) . '" placeholder="https://"></p>';
            $image = $o['image_id'] ? wp_get_attachment_image_url((int)$o['image_id'], 'large') : '';
            echo '<input type="hidden" id="uatp-image-id-' . esc_attr($slug) . '" name="' . esc_attr(self::option_key($slug)) . '[image_id]" value="' . absint($o['image_id']) . '">';
            echo '<p><button class="button" id="uatp-select-' . esc_attr($slug) . '">' . esc_html($uk ? 'Вибрати банер із медіатеки' : 'Choose banner from media library') . '</button> <button class="button" id="uatp-clear-' . esc_attr($slug) . '">' . esc_html($uk ? 'Очистити' : 'Clear') . '</button></p>';
            echo '<img id="uatp-preview-' . esc_attr($slug) . '" src="' . esc_url($image ?: '') . '" style="max-width:360px;height:auto;' . ($image ? '' : 'display:none;') . '">';
            echo '<h2>' . esc_html($uk ? 'Зв’язок з UA Project Manager' : 'UA Project Manager connection') . '</h2>';
            echo '<p>' . esc_html($uk ? 'ID проєкту з рекламним блоком у UA Project Manager. Якщо активний блок знайдено, він має пріоритет над локальним банером.' : 'Project ID with an advertising block in UA Project Manager. An active linked block takes priority over the local banner.') . '</p>';
            $projects = class_exists('UAPM_Projects') ? UAPM_Projects::get_all(array('limit' => 200, 'orderby' => 'name', 'order' => 'ASC')) : array();
            if (is_array($projects) && !empty($projects)) {
                echo '<select name="' . esc_attr(self::option_key($slug)) . '[project_id]"><option value="0">' . esc_html($uk ? '— Не вибрано —' : '— Not selected —') . '</option>';
                foreach ($projects as $project) {
                    $pid = absint($project->id ?? 0);
                    if (!$pid) continue;
                    echo '<option value="' . $pid . '" ' . selected(absint($o['project_id']), $pid, false) . '>' . esc_html($project->name ?? ('Project #' . $pid)) . '</option>';
                }
                echo '</select>';
            } else {
                echo '<input type="number" min="0" name="' . esc_attr(self::option_key($slug)) . '[project_id]" value="' . absint($o['project_id']) . '">';
            }
            submit_button($uk ? 'Зберегти' : 'Save');
            echo '</form></div>';
        }

        public static function register_settings() {
            foreach (self::$items as $slug => $item) {
                register_setting('ua_tools_admin_promo_group_' . $slug, self::option_key($slug), array(
                    'type' => 'array',
                    'sanitize_callback' => function($value) {
                        $value = is_array($value) ? $value : array();
                        return array(
                            'enabled' => !empty($value['enabled']) ? 1 : 0,
                            'html' => current_user_can('unfiltered_html') ? (string)($value['html'] ?? '') : wp_kses_post((string)($value['html'] ?? '')),
                            'url' => esc_url_raw($value['url'] ?? ''),
                            'image_id' => absint($value['image_id'] ?? 0),
                            'project_id' => absint($value['project_id'] ?? 0),
                        );
                    },
                    'default' => array()
                ));
            }
        }

        private static function project_ad($project_id) {
            global $wpdb;
            if (!$project_id) return null;
            $table = $wpdb->prefix . 'uapm_ad_blocks';
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
            if ($exists !== $table) return null;
            $today = current_time('Y-m-d');
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT banner_html,banner_image,target_url,project_ids FROM {$table} WHERE status='active' AND start_date<=%s AND end_date>=%s ORDER BY id DESC LIMIT 50",
                $today, $today
            ), ARRAY_A);
            foreach ((array)$rows as $row) {
                $ids = json_decode((string)$row['project_ids'], true);
                if (is_array($ids) && in_array((int)$project_id, array_map('intval', $ids), true)) return $row;
            }
            return null;
        }

        public static function render_footer($slug) {
            if (!current_user_can('manage_options')) return;
            $o = get_option(self::option_key($slug), array());
            if (empty($o['enabled'])) return;
            $ad = self::project_ad(absint($o['project_id'] ?? 0));
            $html = '';
            if ($ad) {
                if (!empty($ad['banner_html'])) {
                    $html = wp_kses_post($ad['banner_html']);
                    if (!empty($ad['target_url']) && stripos($html, '<a ') === false) $html = '<a href="' . esc_url($ad['target_url']) . '" target="_blank" rel="noopener noreferrer">' . $html . '</a>';
                } elseif (!empty($ad['banner_image'])) $html = '<a href="' . esc_url($ad['target_url']) . '" target="_blank" rel="noopener noreferrer"><img src="' . esc_url($ad['banner_image']) . '" alt="" style="max-width:100%;height:auto"></a>';
            }
            if (!$html && !empty($o['html'])) {
                $html = current_user_can('unfiltered_html') ? $o['html'] : wp_kses_post($o['html']);
                if (!empty($o['url']) && stripos($html, '<a ') === false) $html = '<a href="' . esc_url($o['url']) . '" target="_blank" rel="noopener noreferrer">' . $html . '</a>';
            }
            if (!$html && !empty($o['image_id'])) {
                $src = wp_get_attachment_image_url((int)$o['image_id'], 'large');
                if ($src) { $img = '<img src="' . esc_url($src) . '" alt="" style="max-width:100%;height:auto">'; $html = !empty($o['url']) ? '<a href="' . esc_url($o['url']) . '" target="_blank" rel="noopener noreferrer">' . $img . '</a>' : $img; }
            }
            $uk = strpos((string)get_locale(), 'uk') === 0;
            echo '<div class="ua-tools-admin-promo" style="box-sizing:border-box;margin:24px 20px 12px 0;padding:14px 18px;background:#fff;border:1px solid #dcdcde;border-radius:8px;display:flex;align-items:center;justify-content:space-between;gap:18px;flex-wrap:wrap">';
            echo '<a href="https://uaserver.pp.ua" target="_blank" rel="noopener noreferrer" style="font-weight:700;text-decoration:none">' . esc_html($uk ? 'Всі плагіни' : 'All plugins') . '</a>';
            if ($html) echo '<div style="flex:1;min-width:240px;text-align:center">' . $html . '</div>';
            echo '</div>';
        }
    }
    add_action('admin_init', array('UA_Tools_Admin_Promo', 'register_settings'), 20);
}

if (class_exists('UA_Tools_Admin_Promo')) { UA_Tools_Admin_Promo::boot('hivepress-shops', 'HivePress Shops'); }
