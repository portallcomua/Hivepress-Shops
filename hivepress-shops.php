<?php
/**
 * Plugin Name: HivePress Shops
 * Description: Shop directory, application workflow, seller cabinet, UA Pay Box subscriptions and seller account navigation for HivePress.
 * Version: 1.6.2
 * Author: UAServer
 * Author URI: https://uaserver.pp.ua/
 * Update URI: https://github.com/portallcomua/Hivepress-Shops
 * Text Domain: hivepress-shops
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 */
if (!defined('ABSPATH')) {
    exit;
}

define('HPS_VERSION', '1.6.2');
define('HPS_FILE', __FILE__);
define('HPS_BASENAME', plugin_basename(__FILE__));
define('HPS_REPO', 'portallcomua/Hivepress-Shops');
define('HPS_SERVICE', 'hivepress-shops');

final class HPS_Plugin {
    private static $instance = null;
    private $lang = 'uk';
    private $assets_enqueued = false;
    private $contacts_rendered = false;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function on_activate() {
        self::instance()->activate();
    }

    public static function on_deactivate() {
        self::instance()->deactivate();
    }

    private function __construct() {
        $locale = function_exists('determine_locale') ? determine_locale() : get_locale();
        $this->lang = (0 === strpos(strtolower((string) $locale), 'uk')) ? 'uk' : 'en';

        add_action('init', array($this, 'register_role'));
        add_action('init', array($this, 'register_shortcodes'));
        add_action('init', array($this, 'register_np_fallbacks'), 99);
        add_action('init', array($this, 'maybe_upgrade'), 25);
        add_action('init', array($this, 'handle_frontend'));

        add_action('wp_enqueue_scripts', array($this, 'enqueue_front_assets'));
        add_action('admin_menu', array($this, 'admin_menu'));
        add_filter('plugin_action_links_' . HPS_BASENAME, array($this, 'plugin_links'));
        add_filter('wp_nav_menu_items', array($this, 'shop_account_menu_link'), 20, 2);
        add_action('pre_get_posts', array($this, 'filter_shop_listings'));
        add_filter('hivepress/v1/templates/listings_view_page', array($this, 'inject_shop_archive_banner'), 20);

        add_action('show_user_profile', array($this, 'user_profile_fields'));
        add_action('edit_user_profile', array($this, 'user_profile_fields'));
        add_action('personal_options_update', array($this, 'save_user_profile_fields'));
        add_action('edit_user_profile_update', array($this, 'save_user_profile_fields'));
        add_action('admin_post_hps_save_shop', array($this, 'save_shop_admin'));
        add_action('admin_post_hps_manual_payment', array($this, 'manual_payment'));
        add_action('admin_post_hps_sync_pages', array($this, 'sync_pages_admin'));
        add_action('admin_post_hps_save_pages', array($this, 'save_pages_admin'));
        add_action('admin_post_hps_download_template', array($this, 'download_xlsx_template'));

        add_action('wp_ajax_hps_csv_export', array($this, 'ajax_csv_export'));
        add_action('wp_ajax_hps_csv_export_batch', array($this, 'ajax_csv_export_batch'));
        add_action('wp_ajax_hps_csv_import_batch', array($this, 'ajax_csv_import_batch'));

        add_action('hps_expiry_check', array($this, 'expiry_check'));
        add_action('wp', array($this, 'schedule'));

        add_filter('hivepress/v1/templates/listing_view_page', array($this, 'inject_listing_contacts'), 90);
        add_filter('the_content', array($this, 'listing_contacts'), 30);

        add_action('admin_init', array($this, 'updater'));
        add_action('upgrader_process_complete', array($this, 'clear_update_cache'), 10, 2);
        add_action('plugins_loaded', array($this, 'paybox_service'), 30);
    }

    private function t($uk, $en) {
        return 'uk' === $this->lang ? $uk : $en;
    }

    private function is_shop($uid = 0) {
        $u = get_userdata($uid ? $uid : get_current_user_id());
        return $u instanceof WP_User && in_array('shop', (array) $u->roles, true);
    }

    private function is_shop_active($uid) {
        if (!$this->is_shop($uid)) {
            return false;
        }
        $end = (string) $this->meta($uid, 'expires');
        if ('' === $end) {
            return true;
        }
        $today = current_time('Y-m-d');
        return $end > $today;
    }

    public function shop_account_menu_link($items, $args) {
        if (!is_user_logged_in() || !$this->is_shop(get_current_user_id())) { return $items; }
        $url = $this->page_url('shop-account');
        if (false !== strpos((string) $items, esc_url($url))) { return $items; }
        return $items . '<li class="menu-item hps-shop-account-menu"><a href="' . esc_url($url) . '">' . esc_html($this->t('Кабінет крамниці', 'Shop account')) . '</a></li>';
    }

    private function set_shop_listings_active($uid, $active) {
        if (!post_type_exists('hp_listing')) { return; }
        $ids = get_posts(array('post_type' => 'hp_listing', 'post_status' => array('publish', 'draft', 'pending', 'private'), 'author' => absint($uid), 'posts_per_page' => -1, 'fields' => 'ids', 'suppress_filters' => true, 'no_found_rows' => true));
        foreach ($ids as $listing_id) {
            if (!$active && 'publish' === get_post_status($listing_id)) {
                update_post_meta($listing_id, '_hps_expired_shop_previous_status', 'publish');
                wp_update_post(array('ID' => $listing_id, 'post_status' => 'draft'));
            } elseif ($active) {
                $previous = get_post_meta($listing_id, '_hps_expired_shop_previous_status', true);
                if ('publish' === $previous && 'draft' === get_post_status($listing_id)) { wp_update_post(array('ID' => $listing_id, 'post_status' => 'publish')); }
                if ($previous) { delete_post_meta($listing_id, '_hps_expired_shop_previous_status'); }
            }
        }
    }

    private function can_manage() {
        return current_user_can('manage_options');
    }

    private function meta($uid, $key, $default = '') {
        $value = get_user_meta((int) $uid, 'hps_' . $key, true);
        return ('' === $value || null === $value) ? $default : $value;
    }

    private function notice($message, $type = 'success') {
        $allowed = array('success', 'error', 'warn', 'info');
        $cls = in_array($type, $allowed, true) ? $type : 'success';
        return '<div class="hps-notice hps-' . esc_attr($cls) . '">' . esc_html($message) . '</div>';
    }

    private function enqueue_front_assets_now() {
        if ($this->assets_enqueued) {
            return;
        }
        $this->assets_enqueued = true;
        wp_enqueue_style('hps-front', plugins_url('assets/shops.css', __FILE__), array(), HPS_VERSION);
        wp_enqueue_script('hps-csv', plugins_url('assets/csv-import.js', __FILE__), array(), HPS_VERSION, true);
        wp_localize_script('hps-csv', 'HPS_CSV', array(
            'ajax'    => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('hps_csv_nonce'),
            'targets' => $this->csv_target_defs(),
            'texts'   => array(
                'skipCol'     => $this->t('— Пропустити колонку —', '— Skip column —'),
                'matched'     => $this->t('Прив’язано', 'Matched'),
                'skipped'     => $this->t('Пропущено', 'Skipped'),
                'noRows'      => $this->t('Файл CSV порожній або не містить рядків даних.', 'CSV file is empty or contains no data rows.'),
                'chooseFile'  => $this->t('Спочатку оберіть файл CSV.', 'Choose a CSV file first.'),
                'needTitle'   => $this->t('Оберіть відповідність для колонки «Заголовок» (або ID / Артикул для оновлення).', 'Map the "Title" column (or ID / SKU for update mode).'),
                'rowsLbl'     => $this->t('рядків', 'rows'),
                'mappedLbl'   => $this->t('прив’язано', 'mapped'),
                'createdLbl'  => $this->t('створено', 'created'),
                'updatedLbl'  => $this->t('оновлено', 'updated'),
                'skippedLbl'  => $this->t('пропущено', 'skipped'),
                'failedLbl'   => $this->t('помилок', 'errors'),
                'done'        => $this->t('Імпорт завершено', 'Import completed'),
                'stopped'     => $this->t('Зупинено користувачем', 'Stopped by user'),
                'warningsLbl' => $this->t('Попередження', 'Warnings'),
                'errorsLbl'   => $this->t('Помилки', 'Errors'),
                'serverErr'   => $this->t('Помилка відповіді сервера. Спробуйте ще раз.', 'Server response error. Please try again.'),
                'exporting'   => $this->t('Підготовка експорту...', 'Preparing export...'),
                'exportDone'  => $this->t('Файл експорту готовий:', 'Export ready:'),
            ),
        ));
    }

    public function enqueue_front_assets() {
        if (is_singular('hp_listing') || is_post_type_archive('hp_listing') || !empty($_GET['hps_shop'])) {
            $this->enqueue_front_assets_now();
            return;
        }
        global $post;
        if ($post instanceof WP_Post) {
            foreach (array('hps_apply', 'hps_account', 'hps_shops', 'hps_instructions') as $sc) {
                if (has_shortcode((string) $post->post_content, $sc)) {
                    $this->enqueue_front_assets_now();
                    return;
                }
            }
        }
    }

    public function register_role() {
        $caps = array(
            'read'                 => true,
            'upload_files'         => true,
            'edit_posts'           => true,
            'edit_published_posts' => true,
            'publish_posts'        => true,
            'delete_posts'         => true,
        );
        $role = get_role('shop');
        if (!$role) {
            $role = add_role('shop', $this->t('Крамниця', 'Shop'), $caps);
        }
        if ($role instanceof WP_Role) {
            foreach ($caps as $cap => $grant) {
                $role->add_cap($cap);
            }
        }
    }

    public function register_shortcodes() {
        add_shortcode('hps_apply', array($this, 'application_form'));
        add_shortcode('hps_account', array($this, 'account'));
        add_shortcode('hps_shops', array($this, 'directory'));
        add_shortcode('hps_instructions', array($this, 'instructions'));
    }

    public function register_np_fallbacks() {
        if (!shortcode_exists('ua_hpnp_buyer_orders')) {
            add_shortcode('ua_hpnp_buyer_orders', array($this, 'render_np_missing_notice'));
        }
    }

    public function render_np_missing_notice() {
        return '<div class="hps-wrap"><section class="hps-card"><p>' . esc_html($this->t(
            'Список замовлень зʼявиться тут після активації плагіна UA HP Nova Poshta.',
            'Your order list will appear here once the UA HP Nova Poshta plugin is active.'
        )) . '</p></section></div>';
    }

    private function page_definitions() {
        return array(
            'shop-application'  => array('[hps_apply]', 'Заявка на створення крамниці', 'Apply for a shop'),
            'shop-account'      => array('[hps_account]', 'Кабінет крамниці', 'Shop account'),
            'shops'             => array('[hps_shops]', 'Крамниці', 'Shops'),
            'shop-instructions' => array('[hps_instructions]', 'Інструкція для крамниць', 'Shop instructions'),
            'my-orders'         => array('[ua_hpnp_buyer_orders]', 'Мої замовлення', 'My orders'),
        );
    }

    public function activate() {
        $this->register_role();
        $this->sync_pages();
        if (!wp_next_scheduled('hps_expiry_check')) {
            wp_schedule_event(time() + 3600, 'daily', 'hps_expiry_check');
        }
        update_option('hps_db_version', HPS_VERSION, false);
        flush_rewrite_rules();
    }

    public function maybe_upgrade() {
        if (get_option('hps_db_version') !== HPS_VERSION) {
            $this->register_role();
            $this->sync_pages();
            update_option('hps_db_version', HPS_VERSION, false);
        }
    }

    public function sync_pages() {
        $pages = $this->page_definitions();
        $saved_ids = get_option('hps_page_ids', array());
        if (!is_array($saved_ids)) {
            $saved_ids = array();
        }
        foreach ($pages as $slug => $data) {
            $page = null;
            if (!empty($saved_ids[$slug])) {
                $cand = get_post(absint($saved_ids[$slug]));
                if ($cand && 'page' === $cand->post_type && 'trash' !== $cand->post_status) {
                    $page = $cand;
                }
            }
            if (!$page) {
                $by_path = get_page_by_path($slug, OBJECT, 'page');
                if ($by_path && 'trash' !== $by_path->post_status) {
                    $page = $by_path;
                }
            }
            if (!$page) {
                $id = wp_insert_post(array(
                    'post_type'    => 'page',
                    'post_status'  => 'publish',
                    'post_name'    => $slug,
                    'post_title'   => $this->t($data[1], $data[2]),
                    'post_content' => $data[0],
                ));
                if ($id && !is_wp_error($id)) {
                    update_post_meta($id, '_hps_managed_page', $slug);
                    $saved_ids[$slug] = (int) $id;
                }
                continue;
            }
            $saved_ids[$slug] = (int) $page->ID;
            if ('publish' !== $page->post_status) {
                wp_update_post(array('ID' => $page->ID, 'post_status' => 'publish'));
            }
            if (false === strpos((string) $page->post_content, $data[0])) {
                wp_update_post(array(
                    'ID'           => $page->ID,
                    'post_content' => trim($page->post_content . "\n\n" . $data[0]),
                ));
            }
            update_post_meta($page->ID, '_hps_managed_page', $slug);
        }
        update_option('hps_page_ids', $saved_ids, false);
    }

    public function sync_pages_admin() {
        if (!$this->can_manage()) {
            wp_die('Forbidden');
        }
        check_admin_referer('hps_sync_pages');
        $this->sync_pages();
        flush_rewrite_rules();
        wp_safe_redirect(add_query_arg('hps_pages_synced', '1', admin_url('admin.php?page=hps-settings')));
        exit;
    }

    public function deactivate() {
        wp_clear_scheduled_hook('hps_expiry_check');
        flush_rewrite_rules();
    }

    public function paybox_service() {
        $register = '\\UAPM\\PayBox\\upb_register_service';
        if (function_exists($register)) {
            call_user_func($register, HPS_SERVICE, 'HivePress Shops', array(
                'service_type' => 'license',
                'enabled'      => 1,
                'days'         => 30,
            ));
        }
    }

    private function page_url($slug) {
        $saved = get_option('hps_page_ids', array());
        if (is_array($saved) && !empty($saved[$slug])) {
            $p = get_post(absint($saved[$slug]));
            if ($p && 'publish' === $p->post_status) {
                return get_permalink($p);
            }
        }
        $page = get_page_by_path($slug, OBJECT, 'page');
        return ($page && 'publish' === $page->post_status) ? get_permalink($page) : home_url('/' . $slug . '/');
    }

    private function logo_html($uid, $class = 'hps-logo') {
        $id = absint($this->meta($uid, 'logo_id'));
        $url = $id ? wp_get_attachment_image_url($id, 'medium') : '';
        return $url ? '<img class="' . esc_attr($class) . '" src="' . esc_url($url) . '" alt="' . esc_attr($this->meta($uid, 'name')) . '">' : '';
    }

    private function listings_url($uid) {
        $base = get_post_type_archive_link('hp_listing');
        if (!$base) {
            $hp_page_id = absint(get_option('hp_page_listings', 0));
            $base = $hp_page_id ? get_permalink($hp_page_id) : home_url('/');
        }
        return add_query_arg('hps_shop', absint($uid), $base);
    }

    public function filter_shop_listings($query) {
        if (is_admin() || !$query->is_main_query()) {
            return;
        }
        $uid = isset($_GET['hps_shop']) ? absint($_GET['hps_shop']) : 0;
        if ($uid > 0 && ($query->is_post_type_archive('hp_listing') || 'hp_listing' === $query->get('post_type'))) {
            $query->set('author', $uid);
            $query->set('post_type', 'hp_listing');
        }
    }

    public function inject_shop_archive_banner($template) {
        $uid = isset($_GET['hps_shop']) ? absint($_GET['hps_shop']) : 0;
        if (!$uid || !function_exists('hivepress')) {
            return $template;
        }
        $user = get_userdata($uid);
        if (!$user) {
            return $template;
        }
        $name = $this->meta($uid, 'name', $user->display_name);
        $site = $this->meta($uid, 'site');
        $phone = $this->meta($uid, 'phone');
        $address = $this->meta($uid, 'address');
        $desc = $this->meta($uid, 'description');
        $html = '<div class="hps-wrap"><section class="hps-card" style="display:flex;gap:16px;align-items:center;flex-wrap:wrap">'
            . $this->logo_html($uid)
            . '<div style="flex:1;min-width:220px"><h2 style="margin:0 0 6px">' . esc_html($name) . '</h2>'
            . ($desc ? '<p style="margin:0 0 6px">' . esc_html($desc) . '</p>' : '')
            . '<p class="hps-muted" style="margin:0">'
            . ($address ? esc_html($address) . ' · ' : '')
            . ($phone ? '<a href="tel:' . esc_attr(preg_replace('/[^0-9+]/', '', $phone)) . '">' . esc_html($phone) . '</a>' : '')
            . ($site ? ' · <a target="_blank" rel="noopener noreferrer" href="' . esc_url($site) . '">' . esc_html($site) . '</a>' : '')
            . '</p></div>'
            . '<div><a class="hps-btn hps-btn--secondary" href="' . esc_url($this->page_url('shops')) . '">' . esc_html($this->t('Усі крамниці', 'All shops')) . '</a></div>'
            . '</section></div>';

        return hivepress()->template->merge_blocks($template, array(
            'page_content' => array(
                'blocks' => array(
                    'hps_shop_banner' => array(
                        'type'    => 'content',
                        'content' => $html,
                        '_order'  => 5,
                    ),
                ),
            ),
        ));
    }

    private function listings_count($uid) {
        $counts = count_many_users_posts(array(absint($uid)), 'hp_listing', true);
        return isset($counts[$uid]) ? (int) $counts[$uid] : 0;
    }

    private function sync_vendor_post($uid) {
        if (!post_type_exists('hp_vendor')) {
            return 0;
        }
        $uid = absint($uid);
        $u = get_userdata($uid);
        if (!$u) {
            return 0;
        }
        $title = $this->meta($uid, 'name', $u->display_name);
        $desc = $this->meta($uid, 'description');
        $existing = get_posts(array(
            'post_type'        => 'hp_vendor',
            'post_status'      => array('publish', 'draft', 'pending'),
            'author'           => $uid,
            'posts_per_page'   => 1,
            'fields'           => 'ids',
            'suppress_filters' => true,
            'no_found_rows'    => true,
        ));
        if (!empty($existing)) {
            $vid = (int) $existing[0];
            wp_update_post(array(
                'ID'           => $vid,
                'post_title'   => $title,
                'post_content' => $desc,
                'post_status'  => 'publish',
            ));
        } else {
            $vid = wp_insert_post(array(
                'post_type'    => 'hp_vendor',
                'post_title'   => $title,
                'post_content' => $desc,
                'post_status'  => 'publish',
                'post_author'  => $uid,
            ));
            if (is_wp_error($vid)) {
                return 0;
            }
        }
        $logo_id = absint($this->meta($uid, 'logo_id'));
        if ($logo_id && $vid) {
            set_post_thumbnail($vid, $logo_id);
        }
        return (int) $vid;
    }

    private function find_vendor_post_id($uid) {
        static $vcache = array();
        $uid = absint($uid);
        if (!$uid || !post_type_exists('hp_vendor')) {
            return 0;
        }
        if (isset($vcache[$uid])) {
            return $vcache[$uid];
        }
        $ids = get_posts(array(
            'post_type'        => 'hp_vendor',
            'post_status'      => array('publish', 'draft', 'pending'),
            'author'           => $uid,
            'posts_per_page'   => 1,
            'fields'           => 'ids',
            'suppress_filters' => true,
            'no_found_rows'    => true,
        ));
        $vcache[$uid] = !empty($ids) ? (int) $ids[0] : 0;
        return $vcache[$uid];
    }

    public function application_form() {
        $this->enqueue_front_assets_now();
        if (!is_user_logged_in()) {
            $reg_url = wp_registration_url();
            $out = '<div class="hps-wrap"><section class="hps-card"><h2>' . esc_html($this->t('Заявка на створення крамниці', 'Apply for a shop')) . '</h2>';
            $out .= '<p>' . esc_html($this->t('Увійдіть або зареєструйтесь як звичайний користувач, щоб подати заявку на роль «Крамниця» або оновити контакти магазину.', 'Log in or register as a regular user to apply for the Shop role or edit your shop details.')) . '</p>';
            $out .= wp_login_form(array('echo' => false));
            if (get_option('users_can_register')) {
                $out .= '<p><a class="hps-btn hps-btn--secondary" href="' . esc_url($reg_url) . '">' . esc_html($this->t('Зареєструватися', 'Register')) . '</a></p>';
            }
            return $out . '</section></div>';
        }

        $uid = get_current_user_id();
        $u = wp_get_current_user();
        $is_shop = $this->is_shop($uid);
        $status = (string) $this->meta($uid, 'application_status');
        $message = '';

        if (isset($_GET['hps_saved'])) {
            $message .= $this->notice(
                $is_shop
                    ? $this->t('Дані крамниці оновлено.', 'Shop details updated.')
                    : $this->t('Заявку надіслано! Адміністратор перевірить дані та призначить роль «Крамниця».', 'Application saved! The administrator will review your details and assign the Shop role.')
            );
        }
        if (isset($_GET['hps_error'])) {
            $message .= $this->notice(sanitize_text_field(wp_unslash($_GET['hps_error'])), 'error');
        }
        if ($is_shop) {
            if ($this->is_shop_active($uid)) {
                $message .= $this->notice($this->t('Крамниця активна. Тут ви можете самостійно оновлювати назву, контакти, опис та логотип.', 'Your shop is active. You can update your name, contacts, description and logo below.'), 'info');
            } else {
                $message .= $this->notice($this->t('Термін дії вашої крамниці завершився. Оновіть дані тут або продовжіть доступ у кабінеті крамниці.', 'Your shop subscription has expired. You can update details below or renew in your shop account.'), 'warn');
            }
        } elseif ('pending' === $status) {
            $message .= $this->notice($this->t('Статус заявки: очікує перевірки адміністратором.', 'Application status: pending administrator review.'), 'info');
        }

        $logo = $this->logo_html($uid);
        $logo_id = absint($this->meta($uid, 'logo_id'));

        ob_start();
        echo '<div class="hps-wrap">' . $message . '<form class="hps-card" method="post" enctype="multipart/form-data">';
        wp_nonce_field('hps_save_front', 'hps_nonce');
        echo '<input type="hidden" name="hps_action" value="save_front">';
        echo '<h2>' . esc_html($is_shop ? $this->t('Керування даними крамниці', 'Manage shop details') : $this->t('Заявка на відкриття крамниці', 'Shop application')) . '</h2>';
        echo '<p class="hps-muted">' . esc_html($this->t('Заповніть або оновіть інформацію про вашу крамницю. Усі поля контактів бачитимуть покупці в каталозі та на сторінках оголошень.', 'Fill in or update your shop details. Buyers will see these contacts in the shop directory and on your listings.')) . '</p>';

        $fields = array(
            'name'    => array($this->t('Назва магазину *', 'Shop name *'), $this->meta($uid, 'name'), 'text', 'required maxlength="100"'),
            'site'    => array($this->t('Сайт', 'Website'), $this->meta($uid, 'site'), 'url', 'placeholder="https://"'),
            'email'   => array($this->t('Контактний email *', 'Contact email *'), $this->meta($uid, 'email', $u->user_email), 'email', 'required'),
            'phone'   => array($this->t('Телефон *', 'Phone *'), $this->meta($uid, 'phone'), 'tel', 'required inputmode="tel" maxlength="25" placeholder="+380 (__) ___-__-__"'),
            'address' => array($this->t('Адреса', 'Address'), $this->meta($uid, 'address'), 'text', 'maxlength="200"'),
        );
        foreach ($fields as $key => $field) {
            echo '<label>' . esc_html($field[0]) . '</label>';
            echo '<input type="' . esc_attr($field[2]) . '" name="shop_' . esc_attr($key) . '" value="' . esc_attr($field[1]) . '" ' . $field[3] . '>';
        }

        echo '<label>' . esc_html($this->t('Логотип магазину', 'Shop logo')) . '</label>';
        echo '<input type="file" name="shop_logo" accept="image/png,image/jpeg,image/webp">';
        echo '<p class="hps-muted">' . esc_html($this->t('Підтримуються файли PNG, JPG або WEBP (до 5 МБ).', 'PNG, JPG or WEBP files up to 5 MB are supported.')) . '</p>';
        if ($logo) {
            echo '<div style="margin:8px 0">' . $logo . '</div>';
            if ($logo_id) {
                echo '<label class="hps-check-label"><input type="checkbox" name="hps_remove_logo" value="1"> ' . esc_html($this->t('Видалити поточний логотип', 'Remove current logo')) . '</label>';
            }
        }

        echo '<label>' . esc_html($this->t('Короткий опис (до 300 символів)', 'Short description (up to 300 characters)')) . '</label>';
        echo '<textarea name="shop_description" maxlength="300" rows="4">' . esc_textarea($this->meta($uid, 'description')) . '</textarea>';
        echo '<p class="hps-muted"><span id="hps-chars">0</span>/300</p>';
        echo '<div class="hps-actions">';
        echo '<button class="hps-btn" type="submit">' . esc_html($is_shop ? $this->t('Зберегти зміни', 'Save changes') : $this->t('Подати заявку', 'Submit application')) . '</button>';
        echo '<a class="hps-btn hps-btn--secondary" href="' . esc_url($this->page_url('shop-account')) . '">' . esc_html($this->t('Перейти в кабінет', 'Go to cabinet')) . '</a>';
        echo '</div></form>';
        echo '<script>(function(){var t=document.querySelector("[name=shop_description]"),o=document.getElementById("hps-chars");if(t&&o){var f=function(){o.textContent=t.value.length};t.addEventListener("input",f);f();}var p=document.querySelector("[name=shop_phone]");if(p){p.addEventListener("input",function(){var d=this.value.replace(/\\D/g,"");if(d.indexOf("380")===0){d=d.substring(3,12);var a=d.substring(0,2),b=d.substring(2,5),c=d.substring(5,7),e=d.substring(7,9);this.value="+380"+(a?" ("+a:"")+(a.length===2?") ":"")+(b?b:"")+(c?"-"+c:"")+(e?"-"+e:"");}else{d=d.substring(0,15);this.value=d?"+"+d.replace(/(\\d{3})(?=\\d)/g,"$1 "):"";}});}})();</script></div>';
        return ob_get_clean();
    }

    public function handle_frontend() {
        if (empty($_POST['hps_action']) || 'save_front' !== sanitize_key(wp_unslash($_POST['hps_action'])) || !is_user_logged_in()) {
            return;
        }
        if (!isset($_POST['hps_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hps_nonce'])), 'hps_save_front')) {
            return;
        }
        $uid = get_current_user_id();
        $redirect_base = wp_get_referer() ?: $this->page_url('shop-application');
        $values = array(
            'name'        => sanitize_text_field(wp_unslash($_POST['shop_name'] ?? '')),
            'site'        => esc_url_raw(wp_unslash($_POST['shop_site'] ?? '')),
            'email'       => sanitize_email(wp_unslash($_POST['shop_email'] ?? '')),
            'phone'       => sanitize_text_field(wp_unslash($_POST['shop_phone'] ?? '')),
            'address'     => sanitize_text_field(wp_unslash($_POST['shop_address'] ?? '')),
            'description' => sanitize_textarea_field(wp_unslash($_POST['shop_description'] ?? '')),
        );
        $phone_digits = preg_replace('/\D/', '', $values['phone']);
        if ('' === $values['name'] || !is_email($values['email']) || strlen($phone_digits) < 9) {
            wp_safe_redirect(add_query_arg('hps_error', rawurlencode($this->t('Перевірте назву магазину, email та коректний номер телефону.', 'Check the shop name, email and phone number.')), $redirect_base));
            exit;
        }
        $values['description'] = function_exists('mb_substr') ? mb_substr($values['description'], 0, 300) : substr($values['description'], 0, 300);
        foreach ($values as $key => $value) {
            update_user_meta($uid, 'hps_' . $key, $value);
        }

        if (!empty($_POST['hps_remove_logo'])) {
            delete_user_meta($uid, 'hps_logo_id');
        }

        if (!empty($_FILES['shop_logo']['name'])) {
            $file = $_FILES['shop_logo'];
            if (!empty($file['error'])) {
                wp_safe_redirect(add_query_arg('hps_error', rawurlencode($this->t('Не вдалося завантажити логотип.', 'Logo upload failed.')), $redirect_base));
                exit;
            }
            if ((int) ($file['size'] ?? 0) > 5 * MB_IN_BYTES) {
                wp_safe_redirect(add_query_arg('hps_error', rawurlencode($this->t('Логотип не повинен перевищувати 5 МБ.', 'Logo size must not exceed 5 MB.')), $redirect_base));
                exit;
            }
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $checked = wp_check_filetype_and_ext($file['tmp_name'], $file['name']);
            if (empty($checked['type']) || !in_array($checked['type'], array('image/png', 'image/jpeg', 'image/webp'), true)) {
                wp_safe_redirect(add_query_arg('hps_error', rawurlencode($this->t('Дозволені лише зображення PNG, JPG або WEBP.', 'Only PNG, JPG or WEBP images are allowed.')), $redirect_base));
                exit;
            }
            $attachment = media_handle_upload('shop_logo', 0);
            if (is_wp_error($attachment)) {
                wp_safe_redirect(add_query_arg('hps_error', rawurlencode($attachment->get_error_message()), $redirect_base));
                exit;
            }
            update_user_meta($uid, 'hps_logo_id', (int) $attachment);
        }

        if ($this->is_shop($uid)) {
            update_user_meta($uid, 'hps_application_status', 'approved');
            $this->sync_vendor_post($uid);
        } else {
            $prev_status = (string) $this->meta($uid, 'application_status');
            update_user_meta($uid, 'hps_application_status', 'pending');
            update_user_meta($uid, 'hps_applied_at', current_time('mysql'));
            if ('pending' !== $prev_status) {
                $admin_email = sanitize_email((string) get_option('admin_email'));
                if ($admin_email && is_email($admin_email)) {
                    $u = get_userdata($uid);
                    $edit_link = get_edit_user_link($uid);
                    $body = $this->t("Надійшла нова заявка на створення крамниці:\n\n", "New shop application received:\n\n")
                        . $this->t('Користувач: ', 'User: ') . ($u ? $u->user_login . ' (' . $u->user_email . ')' : '#' . $uid) . "\n"
                        . $this->t('Назва крамниці: ', 'Shop name: ') . $values['name'] . "\n"
                        . $this->t('Телефон: ', 'Phone: ') . $values['phone'] . "\n"
                        . 'Email: ' . $values['email'] . "\n"
                        . ($values['site'] ? $this->t('Сайт: ', 'Website: ') . $values['site'] . "\n" : '')
                        . ($values['address'] ? $this->t('Адреса: ', 'Address: ') . $values['address'] . "\n" : '')
                        . ($values['description'] ? $this->t('Опис: ', 'Description: ') . $values['description'] . "\n" : '')
                        . "\n" . $this->t('Перевірити та призначити роль «Крамниця»: ', 'Review and assign Shop role: ') . $edit_link;
                    wp_mail($admin_email, $this->t('Нова заявка на Крамницю: ', 'New shop application: ') . $values['name'], $body);
                }
            }
        }

        wp_safe_redirect(add_query_arg('hps_saved', '1', $this->page_url('shop-application')));
        exit;
    }

    public function directory() {
        $this->enqueue_front_assets_now();
        $users = get_users(array('role' => 'shop', 'number' => -1, 'orderby' => 'display_name', 'order' => 'ASC'));
        $table_id = 'hps-directory-table';
        $cards_id = 'hps-directory-cards';

        $active_shops = array();
        foreach ($users as $user) {
            $uid = (int) $user->ID;
            if ($this->is_shop_active($uid)) {
                $active_shops[] = $user;
            }
        }

        ob_start();
        echo '<div class="hps-wrap">';
        echo '<div class="hps-actions">';
        echo '<button type="button" class="hps-btn" data-hps-view="table">' . esc_html($this->t('Таблиця', 'Table')) . '</button>';
        echo '<button type="button" class="hps-btn hps-btn--secondary" data-hps-view="cards">' . esc_html($this->t('Блоки', 'Cards')) . '</button>';
        echo '<input type="search" class="hps-directory-search" data-hps-search placeholder="' . esc_attr($this->t('Пошук крамниці...', 'Search shops...')) . '">';
        echo '</div>';

        if (empty($active_shops)) {
            echo '<section class="hps-card"><p>' . esc_html($this->t('Активних крамниць поки що немає.', 'No active shops yet.')) . '</p></section></div>';
            return ob_get_clean();
        }

        echo '<div class="hps-overflow hps-view" data-hps-panel="table" id="' . esc_attr($table_id) . '"><table class="hps-table"><thead><tr><th></th><th>' . esc_html($this->t('Магазин', 'Shop')) . '</th><th>' . esc_html($this->t('Адреса', 'Address')) . '</th><th>' . esc_html($this->t('Телефон', 'Phone')) . '</th><th>' . esc_html($this->t('Опис', 'Description')) . '</th><th></th></tr></thead><tbody>';
        $cards = '';
        foreach ($active_shops as $user) {
            $uid = (int) $user->ID;
            $name = $this->meta($uid, 'name', $user->display_name);
            $site = $this->meta($uid, 'site');
            $phone = $this->meta($uid, 'phone');
            $address = $this->meta($uid, 'address');
            $desc = $this->meta($uid, 'description');
            $list_url = $this->listings_url($uid);
            $site_url = $site ? $site : $list_url;
            $logo = $this->logo_html($uid);
            $search_attr = esc_attr($name . ' ' . $address . ' ' . $desc);

            echo '<tr data-hps-shop-item="' . $search_attr . '">';
            echo '<td><a href="' . esc_url($list_url) . '">' . $logo . '</a></td>';
            echo '<td><strong><a href="' . esc_url($site_url) . '"' . ($site ? ' target="_blank" rel="noopener noreferrer"' : '') . '>' . esc_html($name) . '</a></strong></td>';
            echo '<td>' . esc_html($address) . '</td>';
            echo '<td>' . ($phone ? '<a href="tel:' . esc_attr(preg_replace('/[^0-9+]/', '', $phone)) . '">' . esc_html($phone) . '</a>' : '—') . '</td>';
            echo '<td>' . esc_html($desc) . '</td>';
            echo '<td><a class="hps-btn" href="' . esc_url($list_url) . '">' . esc_html($this->t('Оголошення', 'Listings')) . ' (' . (int) $this->listings_count($uid) . ')</a></td>';
            echo '</tr>';

            $cards .= '<article class="hps-card" data-hps-shop-item="' . $search_attr . '">'
                . $logo
                . '<h3><a href="' . esc_url($site_url) . '"' . ($site ? ' target="_blank" rel="noopener noreferrer"' : '') . '>' . esc_html($name) . '</a></h3>'
                . ($address ? '<p>' . esc_html($address) . '</p>' : '')
                . ($phone ? '<p><a href="tel:' . esc_attr(preg_replace('/[^0-9+]/', '', $phone)) . '">' . esc_html($phone) . '</a></p>' : '')
                . ($desc ? '<p>' . esc_html($desc) . '</p>' : '')
                . '<a class="hps-btn" href="' . esc_url($list_url) . '">' . esc_html($this->t('Оголошення магазину', 'Shop listings')) . ' (' . (int) $this->listings_count($uid) . ')</a>'
                . '</article>';
        }
        echo '</tbody></table></div>';
        echo '<div class="hps-grid hps-view" data-hps-panel="cards" id="' . esc_attr($cards_id) . '" hidden>' . $cards . '</div>';
        echo '</div>';
        return ob_get_clean();
    }

    private function paybox_service_id() {
        $fn = '\\UAPM\\PayBox\\upb_service_id';
        return function_exists($fn) ? (int) call_user_func($fn, HPS_SERVICE) : 0;
    }

    private function freemius_checkout_url($uid) {
        $id = $this->paybox_service_id();
        if ($id && class_exists('\\UAPM\\PayBox\\UPB_Services') && class_exists('\\UAPM\\PayBox\\UPB_Freemius')) {
            $service = call_user_func('\\UAPM\\PayBox\\UPB_Services::get', $id);
            if ($service) {
                $url = call_user_func('\\UAPM\\PayBox\\UPB_Freemius::checkout_url', $service);
                $user = get_userdata($uid);
                if ($url && $user instanceof WP_User && is_email($user->user_email)) {
                    return add_query_arg(array('user_email' => $user->user_email, 'readonly_user' => 'true'), $url);
                }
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
        if (!$id || !class_exists('\\UAPM\\PayBox\\UPB_Premium')) {
            return array();
        }
        $state = call_user_func('\\UAPM\\PayBox\\UPB_Premium::state', (int) $uid, $id);
        global $wpdb;
        $table = $wpdb->prefix . 'upb_licenses';
        $user = get_userdata($uid);
        if (!$user instanceof WP_User) {
            return array();
        }
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if ($exists === $table && is_email($user->user_email)) {
            $email = sanitize_email($user->user_email);
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT license_id,status,expires,environment,payment_amount,payment_currency,updated_at FROM {$table} WHERE service_id=%d AND LOWER(email)=LOWER(%s) AND status='active' ORDER BY updated_at DESC,id DESC LIMIT 1",
                    $id,
                    $email
                ),
                ARRAY_A
            );
            if ($row) {
                $payment_key = 'upb:' . $row['license_id'] . ':' . $row['updated_at'];
                $history = get_user_meta($uid, 'hps_payments', true);
                if (!is_array($history)) {
                    $history = array();
                }
                $known = array_column($history, 'source_key');
                if (!in_array($payment_key, $known, true)) {
                    $history[] = array(
                        'source_key'     => $payment_key,
                        'amount'         => $row['payment_amount'] . ' ' . $row['payment_currency'],
                        'amount_numeric' => (float) $row['payment_amount'],
                        'currency'       => $row['payment_currency'],
                        'method'         => ('privat_konvert' === $row['environment'] ? 'privat' : 'freemius'),
                        'date'           => substr((string) $row['updated_at'], 0, 10),
                        'until'          => $row['expires'] ? wp_date('Y-m-d', (int) $row['expires']) : $this->t('Безстроково', 'Lifetime'),
                    );
                    update_user_meta($uid, 'hps_payments', $history);
                }
            }
        }
        if (!empty($state['expires'])) {
            update_user_meta($uid, 'hps_expires', wp_date('Y-m-d', (int) $state['expires']));
        } elseif (isset($state['state']) && 'unlimited' === $state['state']) {
            delete_user_meta($uid, 'hps_expires');
        }
        return is_array($state) ? $state : array();
    }

    public function download_xlsx_template() {
        if (!is_user_logged_in() || (!$this->is_shop() && !$this->can_manage())) {
            wp_die(esc_html($this->t('Доступ заборонено.', 'Access denied.')), '', array('response' => 403));
        }
        check_admin_referer('hps_download_template');
        if (!class_exists('ZipArchive')) {
            wp_die(esc_html($this->t('На сервері не доступний модуль ZIP, необхідний для створення Excel-файлу. Зверніться до адміністратора сайту.', 'The server ZIP extension required to create the Excel file is unavailable. Contact the site administrator.')));
        }

        $columns = $this->csv_columns();
        $headers = array();
        $sample = array();
        foreach ($columns as $column) {
            $headers[] = (string) $column[0];
            $key = (string) $column[1];
            if ('title' === $key) {
                $sample[] = $this->t('Приклад назви товару', 'Example product title');
            } elseif ('category' === $key) {
                $sample[] = $this->t('Книги', 'Books');
            } elseif ('description' === $key) {
                $sample[] = $this->t('Приклад опису товару', 'Example product description');
            } elseif ('__price' === $key) {
                $sample[] = '100';
            } elseif ('__images' === $key) {
                $sample[] = 'https://example.com/uploads/book-cover.jpg';
            } else {
                $sample[] = '';
            }
        }

        $cell = function($reference, $value) {
            return '<c r="' . $reference . '" t="inlineStr"><is><t xml:space="preserve">' . htmlspecialchars((string) $value, ENT_XML1 | ENT_COMPAT, 'UTF-8') . '</t></is></c>';
        };
        $column_name = function($number) {
            $name = '';
            while ($number > 0) {
                $remainder = ($number - 1) % 26;
                $name = chr(65 + $remainder) . $name;
                $number = (int) floor(($number - 1) / 26);
            }
            return $name;
        };
        $sheet_rows = '';
        foreach (array($headers, $sample) as $row_index => $row_values) {
            $row_number = $row_index + 1;
            $cells = '';
            foreach ($row_values as $index => $value) {
                $cells .= $cell($column_name($index + 1) . $row_number, $value);
            }
            $sheet_rows .= '<row r="' . $row_number . '">' . $cells . '</row>';
        }
        $sheet1 = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $sheet_rows . '</sheetData></worksheet>';

        $notes = array(
            $this->t('ІНСТРУКЦІЯ ДО ЗАПОВНЕННЯ', 'INSTRUCTIONS'),
            $this->t('Заповнюйте один рядок на один товар. Рядок із прикладом можна замінити своїми даними.', 'Use one row per product. Replace the example row with your own data.'),
            $this->t('Не змінюйте назви колонок. Зайві колонки можна залишити порожніми.', 'Do not change column headers. Unused columns may be left blank.'),
            $this->t('Для кількох зображень у колонці «Зображення» розділяйте URL або шляхи символом |.', 'For multiple images in the Images column, separate URLs or paths with |.'),
            $this->t('Після заповнення передайте файл адміністратору BookMarket. Імпорт виконує адміністратор.', 'After filling in the file, send it to the BookMarket administrator. The administrator performs the import.'),
            $this->t('Не додавайте формули та макроси. Використовуйте звичайний текст і числа.', 'Do not add formulas or macros. Use plain text and numbers.'),
        );
        $note_rows = '';
        foreach ($notes as $i => $note) {
            $note_rows .= '<row r="' . ($i + 1) . '">' . $cell('A' . ($i + 1), $note) . '</row>';
        }
        $sheet2 = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $note_rows . '</sheetData></worksheet>';

        $tmp = wp_tempnam('hps-template.xlsx');
        if (!$tmp) {
            wp_die(esc_html($this->t('Не вдалося створити тимчасовий файл.', 'Could not create a temporary file.')));
        }
        $zip = new ZipArchive();
        if (true !== $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE)) {
            @unlink($tmp);
            wp_die(esc_html($this->t('Не вдалося сформувати Excel-файл.', 'Could not build the Excel file.')));
        }
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Товари" sheetId="1" r:id="rId1"/><sheet name="Інструкція" sheetId="2" r:id="rId2"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet1);
        $zip->addFromString('xl/worksheets/sheet2.xml', $sheet2);
        $zip->close();

        nocache_headers();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="bookmarket-shop-template.xlsx"');
        header('Content-Length: ' . filesize($tmp));
        readfile($tmp);
        @unlink($tmp);
        exit;
    }

    public function account() {
        $this->enqueue_front_assets_now();
        if (!is_user_logged_in()) {
            return '<div class="hps-wrap"><section class="hps-card"><h2>' . esc_html($this->t('Кабінет продавця та крамниці', 'Seller & Shop cabinet')) . '</h2><p>' . esc_html($this->t('Увійдіть, щоб переглянути свої оголошення, замовлення та налаштування.', 'Log in to access your listings, orders and settings.')) . '</p>' . wp_login_form(array('echo' => false)) . '</section></div>';
        }

        $uid = get_current_user_id();
        if ($this->can_manage() && !empty($_GET['hps_preview_shop'])) {
            $preview_uid = absint($_GET['hps_preview_shop']);
            if ($preview_uid && $this->is_shop($preview_uid)) { $uid = $preview_uid; }
        }
        $count = $this->listings_count($uid);
        $listings_url = $this->listings_url($uid);

        if (!$this->is_shop($uid)) {
            $status = (string) $this->meta($uid, 'application_status');
            ob_start();
            echo '<div class="hps-wrap"><h2>' . esc_html($this->t('Мій кабінет продавця', 'My seller account')) . '</h2>';
            echo '<section class="hps-card"><h3>' . esc_html($this->t('Розділи кабінету', 'Account sections')) . '</h3><div class="hps-actions">';
            $user_links = array(
                array($listings_url, $this->t('Мої оголошення', 'My listings')),
                array('#hps-seller-orders', $this->t('Замовлення моїх товарів', 'Orders for my listings')),
                array('#hps-buyer-orders', $this->t('Мої покупки', 'My purchases')),
                array($this->page_url('my-orders'), $this->t('Сторінка моїх замовлень', 'My orders page')),
                array($this->page_url('shop-application'), $this->t('Заявка на Крамницю', 'Apply for a Shop')),
            );
            $extra_page_ids = get_option('hps_extra_page_ids', array());
            foreach (array('rules' => $this->t('Правила сайту', 'Site rules'), 'contacts' => $this->t('Контакти / Підтримка', 'Contacts / Support')) as $extra_key => $extra_label) {
                $extra_page = get_post(absint($extra_page_ids[$extra_key] ?? 0));
                if ($extra_page && 'publish' === $extra_page->post_status) {
                    $user_links[] = array(get_permalink($extra_page), $extra_label);
                }
            }
            foreach ($user_links as $user_link) {
                $tab_target = ('#hps-seller-orders' === $user_link[0]) ? 'seller-orders' : (('#hps-buyer-orders' === $user_link[0]) ? 'buyer-orders' : '');
                echo '<a class="hps-btn hps-btn--secondary"' . ($tab_target ? ' data-hps-open-tab="' . esc_attr($tab_target) . '"' : '') . ' href="' . esc_url($user_link[0]) . '">' . esc_html($user_link[1]) . '</a>';
            }
            echo '</div></section>';
            echo '<script>(function(){document.querySelectorAll("[data-hps-open-tab]").forEach(function(link){link.addEventListener("click",function(event){var target=this.getAttribute("data-hps-open-tab"),button=document.querySelector("[data-hps-tab=\"" + target + "\"]");if(button){event.preventDefault();button.click();var panel=document.querySelector("[data-hps-tabpanel=\"" + target + "\"]");if(panel){panel.scrollIntoView({behavior:"smooth",block:"start"});}}});});})();</script>';
            echo '<div class="hps-grid">';
            echo '<section class="hps-card"><h3>' . esc_html($this->t('Мої оголошення', 'My listings')) . '</h3><div class="hps-count">' . (int) $count . '</div><a class="hps-btn" href="' . esc_url($listings_url) . '">' . esc_html($this->t('Переглянути оголошення', 'View my listings')) . '</a></section>';
            echo '<section class="hps-card"><h3>' . esc_html($this->t('Статус Крамниці', 'Shop status')) . '</h3>';
            if ('pending' === $status) {
                echo '<p>' . esc_html($this->t('Вашу заявку на роль «Крамниця» надіслано та очікує перевірки адміністратором.', 'Your Shop application has been submitted and is waiting for administrator approval.')) . '</p>';
                echo '<a class="hps-btn hps-btn--secondary" href="' . esc_url($this->page_url('shop-application')) . '">' . esc_html($this->t('Редагувати заявку', 'Edit application')) . '</a>';
            } else {
                echo '<p>' . esc_html($this->t('Бажаєте отримати сторінку крамниці у каталозі та масовий імпорт оголошень з CSV?', 'Want a shop page in the directory and bulk CSV listing import?')) . '</p>';
                echo '<a class="hps-btn" href="' . esc_url($this->page_url('shop-application')) . '">' . esc_html($this->t('Подати заявку на Крамницю', 'Apply for a Shop')) . '</a>';
            }
            echo '</section></div>';

            echo '<div class="hps-tabs"><button type="button" class="hps-tab is-active" data-hps-tab="seller-orders">' . esc_html($this->t('Замовлення моїх товарів (Продавець)', 'Incoming seller orders')) . '</button><button type="button" class="hps-tab" data-hps-tab="buyer-orders">' . esc_html($this->t('Мої покупки (Нова пошта)', 'My purchases (Nova Poshta)')) . '</button></div>';
            echo '<div id="hps-seller-orders" data-hps-tabpanel="seller-orders">';
            if (shortcode_exists('ua_hpnp_seller_orders')) {
                echo do_shortcode('[ua_hpnp_seller_orders]');
            } else {
                echo '<section class="hps-card"><p>' . esc_html($this->t('Активуйте плагін UA HP Nova Poshta для прийому замовлень.', 'Activate UA HP Nova Poshta to manage orders.')) . '</p></section>';
            }
            echo '</div>';
            echo '<div id="hps-buyer-orders" data-hps-tabpanel="buyer-orders" hidden>';
            if (shortcode_exists('ua_hpnp_buyer_orders')) {
                echo do_shortcode('[ua_hpnp_buyer_orders]');
            }
            echo '</div></div>';
            return ob_get_clean();
        }

        $this->paybox_status($uid);
        $this->set_shop_listings_active($uid, $this->is_shop_active($uid));
        $end = (string) $this->meta($uid, 'expires');
        $today = current_time('Y-m-d');
        $is_expired = ('' !== $end && $end < $today);
        $days = $end ? max(0, (int) floor((strtotime($end . ' 23:59:59') - current_time('timestamp')) / DAY_IN_SECONDS)) : 0;

        $history = get_user_meta($uid, 'hps_payments', true);
        if (!is_array($history)) {
            $history = array();
        }
        $rows = '';
        foreach (array_reverse($history) as $payment) {
            $period = '—';
            $paid_from = isset($payment['date']) ? strtotime($payment['date']) : false;
            $paid_until = isset($payment['until']) ? strtotime($payment['until']) : false;
            if ($paid_from && $paid_until && $paid_until >= $paid_from) { $period = (string) (1 + (int) floor(($paid_until - $paid_from) / DAY_IN_SECONDS)) . ' ' . $this->t('дн.', 'days'); }
            $rows .= '<tr><td>' . esc_html($payment['date'] ?? '') . '</td><td>' . esc_html($payment['amount'] ?? '') . '</td><td>' . esc_html($this->method_label($payment['method'] ?? '')) . '</td><td>' . esc_html($period) . '</td><td>' . esc_html($payment['until'] ?? '') . '</td></tr>';
        }
        $freemius_url = $this->freemius_checkout_url($uid);
        $privat_url = $this->privat_checkout_url();

        ob_start();
        echo '<div class="hps-wrap"><h2>' . esc_html($this->t('Кабінет крамниці', 'Shop account')) . '</h2>';
        echo '<section class="hps-card"><h3>' . esc_html($this->t('Розділи кабінету', 'Account sections')) . '</h3><div class="hps-actions">';
        $account_links = array(
            array($this->page_url('shop-application'), $this->t('Профіль крамниці', 'Shop profile')),
            array($listings_url, $this->t('Мої оголошення', 'My listings')),
            array('#hps-seller-orders', $this->t('Замовлення покупців', 'Seller orders')),
            array('#hps-buyer-orders', $this->t('Мої покупки', 'My purchases')),
            array($this->page_url('shops'), $this->t('Каталог крамниць', 'Shop directory')),
            array($this->page_url('shop-instructions'), $this->t('Інструкція', 'Instructions')),
            array($this->page_url('my-orders'), $this->t('Сторінка моїх замовлень', 'My orders page')),
            array('#hps-template-download', $this->t('Excel-шаблон товарів', 'Product Excel template')),
            array('#hps-payment-history', $this->t('Баланс та історія оплат', 'Payments and history')),
        );
        $extra_page_ids = get_option('hps_extra_page_ids', array());
        foreach (array('rules' => $this->t('Правила сайту', 'Site rules'), 'contacts' => $this->t('Контакти / Підтримка', 'Contacts / Support')) as $extra_key => $extra_label) {
            $extra_page = get_post(absint($extra_page_ids[$extra_key] ?? 0));
            if ($extra_page && 'publish' === $extra_page->post_status) {
                $account_links[] = array(get_permalink($extra_page), $extra_label);
            }
        }
        foreach ($account_links as $account_link) {
            $tab_target = ('#hps-seller-orders' === $account_link[0]) ? 'seller-orders' : (('#hps-buyer-orders' === $account_link[0]) ? 'buyer-orders' : '');
            echo '<a class="hps-btn hps-btn--secondary"' . ($tab_target ? ' data-hps-open-tab="' . esc_attr($tab_target) . '"' : '') . ' href="' . esc_url($account_link[0]) . '">' . esc_html($account_link[1]) . '</a>';
        }
        echo '</div></section>';
        echo '<script>(function(){document.querySelectorAll("[data-hps-open-tab]").forEach(function(link){link.addEventListener("click",function(event){var target=this.getAttribute("data-hps-open-tab"),button=document.querySelector("[data-hps-tab=\"" + target + "\"]");if(button){event.preventDefault();button.click();var panel=document.querySelector("[data-hps-tabpanel=\"" + target + "\"]");if(panel){panel.scrollIntoView({behavior:"smooth",block:"start"});}}});});})();</script>';
        if (isset($_GET['hps_saved'])) {
            echo $this->notice($this->t('Дані оновлено.', 'Details updated.'));
        }
        if ($is_expired) {
            echo $this->notice($this->t('Термін дії крамниці завершився (' . $end . '). Ваша крамниця тимчасово прихована з каталогу до продовження.', 'Your shop subscription expired (' . $end . '). Renew below to restore visibility in the directory.'), 'warn');
        }

        echo '<div class="hps-grid">';
        echo '<section class="hps-card"><h3>' . esc_html($this->meta($uid, 'name', wp_get_current_user()->display_name)) . '</h3>' . $this->logo_html($uid) . '<p>' . esc_html($this->meta($uid, 'email')) . '</p>';
        $phone = $this->meta($uid, 'phone');
        if ($phone) {
            echo '<p><a href="tel:' . esc_attr(preg_replace('/[^0-9+]/', '', $phone)) . '">' . esc_html($phone) . '</a></p>';
        }
        echo '<p>' . esc_html($this->meta($uid, 'address')) . '</p>';
        echo '<a class="hps-btn" href="' . esc_url($this->page_url('shop-application')) . '">' . esc_html($this->t('Редагувати дані та логотип', 'Edit details & logo')) . '</a></section>';

        echo '<section class="hps-card"><h3>' . esc_html($this->t('Мої оголошення', 'My listings')) . '</h3><div class="hps-count">' . (int) $count . '</div>';
        echo '<a class="hps-btn" href="' . esc_url($listings_url) . '">' . esc_html($this->t('Переглянути оголошення', 'View listings')) . '</a>';
        echo '<a class="hps-btn hps-btn--secondary" href="' . esc_url($this->page_url('shops')) . '">' . esc_html($this->t('Каталог крамниць', 'Shop directory')) . '</a></section>';

        echo '<section class="hps-card"><h3>' . esc_html($this->t('Термін дії крамниці', 'Shop subscription')) . '</h3>';
        echo '<p><strong>' . esc_html($end ? $end : $this->t('Без обмеження терміну', 'No expiry date set')) . '</strong></p>';
        if ($end) {
            echo '<p class="hps-muted">' . esc_html($is_expired ? $this->t('Термін минув', 'Expired') : sprintf($this->t('Залишилося днів: %d', 'Days remaining: %d'), $days)) . '</p>';
        }
        echo '</section></div>';

        // Nova Poshta Orders tabs (Seller & Buyer)
        echo '<div class="hps-tabs">';
        echo '<button type="button" class="hps-tab is-active" data-hps-tab="seller-orders">' . esc_html($this->t('Замовлення покупців (Продавець)', 'Seller orders (Nova Poshta)')) . '</button>';
        echo '<button type="button" class="hps-tab" data-hps-tab="buyer-orders">' . esc_html($this->t('Мої покупки', 'My purchases')) . '</button>';
        echo '</div>';
        echo '<div id="hps-seller-orders" data-hps-tabpanel="seller-orders">';
        if (shortcode_exists('ua_hpnp_seller_orders')) {
            echo do_shortcode('[ua_hpnp_seller_orders]');
        }
        echo '</div>';
        echo '<div id="hps-buyer-orders" data-hps-tabpanel="buyer-orders" hidden>';
        if (shortcode_exists('ua_hpnp_buyer_orders')) {
            echo do_shortcode('[ua_hpnp_buyer_orders]');
        }
        echo '</div>';

        // Sellers receive a real Excel template; bulk import remains administrator-managed.
        $template_url = wp_nonce_url(
            add_query_arg('action', 'hps_download_template', admin_url('admin-post.php')),
            'hps_download_template'
        );
        echo '<section class="hps-card" id="hps-template-download"><h3>' . esc_html($this->t('Шаблон для додавання товарів', 'Product import template')) . '</h3>';
        echo '<p class="hps-muted">' . esc_html($this->t('Завантажте Excel-файл, заповніть дані товарів і передайте його адміністратору для імпорту. Самостійне завантаження та масовий імпорт у кабінеті крамниці недоступні.', 'Download the Excel file, fill in your products and send it to the administrator for import. Uploading and bulk importing from the shop account are not available.')) . '</p>';
        echo '<a class="hps-btn" href="' . esc_url($template_url) . '">' . esc_html($this->t('Завантажити Excel-шаблон (.xlsx)', 'Download Excel template (.xlsx)')) . '</a></section>';

        // Renew Shop Card
        echo '<section class="hps-card"><h3>' . esc_html($this->t('Продовжити крамницю', 'Renew shop')) . '</h3>';
        if ('uk' === $this->lang) {
            if ($freemius_url) {
                echo '<a class="hps-btn" target="_blank" rel="noopener noreferrer" href="' . esc_url($freemius_url) . '">' . esc_html($this->t('Оплатити Freemius', 'Pay with Freemius')) . '</a>';
            }
            if ($privat_url) {
                echo '<a class="hps-btn" target="_blank" rel="noopener noreferrer" href="' . esc_url($privat_url) . '">' . esc_html($this->t('Приват Конверт', 'Privat Envelope')) . '</a>';
            }
        } elseif ($freemius_url) {
            echo '<a class="hps-btn" target="_blank" rel="noopener noreferrer" href="' . esc_url($freemius_url) . '">' . esc_html($this->t('Оплатити Freemius', 'Pay with Freemius')) . '</a>';
        }
        if (!$freemius_url && !$privat_url) {
            echo '<p class="hps-muted">' . esc_html($this->t('Продовження терміну крамниці налаштовується через UA Project Manager → UA Pay Box або вручну адміністратором.', 'Renewals are managed via UA Project Manager → UA Pay Box or manually by the administrator.')) . '</p>';
        }
        echo '</section>';

        // Payment history
        echo '<section class="hps-card" id="hps-payment-history"><h3>' . esc_html($this->t('Баланс та історія оплат', 'Payments and history')) . '</h3><div class="hps-overflow"><table class="hps-table"><thead><tr><th>' . esc_html($this->t('Дата', 'Date')) . '</th><th>' . esc_html($this->t('Сума', 'Amount')) . '</th><th>' . esc_html($this->t('Метод', 'Method')) . '</th><th>' . esc_html($this->t('Оплачений термін', 'Paid period')) . '</th><th>' . esc_html($this->t('Діє до', 'Expires')) . '</th></tr></thead><tbody>' . ($rows ?: '<tr><td colspan="5">' . esc_html($this->t('Оплат поки немає.', 'No payments recorded yet.')) . '</td></tr>') . '</tbody></table></div></section>';
        echo '</div>';
        return ob_get_clean();
    }

    private function render_shop_csv_block() {
        $nonce = wp_create_nonce('hps_csv_nonce');
        $tpl_semi = add_query_arg(array('action' => 'hps_csv_export', 'tpl' => '1', 'sep' => 'semi', 'nonce' => $nonce), admin_url('admin-ajax.php'));
        $tpl_comma = add_query_arg(array('action' => 'hps_csv_export', 'tpl' => '1', 'sep' => 'comma', 'nonce' => $nonce), admin_url('admin-ajax.php'));

        ob_start();
        echo '<section class="hps-card" id="hps-csv-root">';
        echo '<h3>' . esc_html($this->t('Масове завантаження та експорт оголошень (CSV)', 'Bulk CSV import & export')) . '</h3>';
        echo '<p class="hps-muted">' . esc_html($this->t('Скачайте примірник CSV, заповніть оголошення та завантажте файл. Для кількох фото використовуйте колонку «Зображення» і розділяйте значення символом |, наприклад: books/cover.jpg|books/back.jpg. Підтримуються шляхи з папки uploads/books, URL та ID вкладень; до 8 фото на оголошення. Імпорт та оновлення працюють лише для оголошень вашої крамниці.', 'Download the CSV sample, fill in your listings, and upload it. For multiple photos, use the Images column and separate references with |, for example: books/cover.jpg|books/back.jpg. Uploads/books paths, URLs and attachment IDs are supported; up to 8 photos per listing. Imports and updates are limited to your own shop listings.')) . '</p>';

        // Step 1: Download template & Export
        echo '<div class="hps-actions">';
        echo '<a class="hps-btn" href="' . esc_url($tpl_semi) . '">' . esc_html($this->t('Скачати примірник файлу (CSV ;)', 'Download CSV sample (;)')) . '</a>';
        echo '<a class="hps-btn hps-btn--secondary" href="' . esc_url($tpl_comma) . '">' . esc_html($this->t('Примірник CSV (,)', 'CSV sample (,)')) . '</a>';
        echo '<button type="button" class="hps-btn hps-btn--secondary hps-csv-export-btn" data-sep=";">' . esc_html($this->t('Експортувати мої оголошення (CSV ;)', 'Export my listings (;)')) . '</button>';
        echo '<button type="button" class="hps-btn hps-btn--secondary hps-csv-export-btn" data-sep=",">' . esc_html($this->t('Експорт (,)', 'Export (,)')) . '</button>';
        echo '<button type="button" class="hps-btn hps-btn--danger" id="hps-exp-stop" style="display:none">' . esc_html($this->t('Зупинити експорт', 'Stop export')) . '</button>';
        echo '</div>';

        echo '<div id="hps-exp-prog-wrap" style="display:none"><div class="hps-progress-wrap"><div class="hps-progress-bar" id="hps-exp-prog-bar"></div></div><div class="hps-muted" id="hps-exp-prog-text"></div></div>';

        // Step 2: Upload & Map
        echo '<div class="hps-csv-box">';
        echo '<label for="hps-csv-file">' . esc_html($this->t('Завантажити файл CSV (.csv)', 'Upload CSV file (.csv)')) . '</label>';
        echo '<input type="file" id="hps-csv-file" accept=".csv,text/csv">';

        echo '<div class="hps-csv-modes">';
        echo '<label><input type="radio" name="hps_csv_mode" value="create" checked> ' . esc_html($this->t('Створити нові оголошення', 'Create new listings')) . '</label>';
        echo '<label><input type="radio" name="hps_csv_mode" value="id"> ' . esc_html($this->t('Оновити мої за ID', 'Update mine by ID')) . '</label>';
        echo '<label><input type="radio" name="hps_csv_mode" value="sku"> ' . esc_html($this->t('Оновити мої за Артикулом (SKU)', 'Update mine by SKU')) . '</label>';
        echo '</div>';

        echo '<div id="hps-csv-missing-wrap" style="display:none">';
        echo '<label class="hps-csv-check"><input type="checkbox" id="hps-csv-create-missing" checked> ' . esc_html($this->t('Створювати нове оголошення, якщо ID або Артикул не знайдено серед моїх товарів', 'Create a new listing if ID or SKU is not found among my listings')) . '</label>';
        echo '</div>';

        echo '<div id="hps-csv-map-wrap" style="display:none;margin-top:12px">';
        echo '<p class="hps-muted" id="hps-csv-summary"></p>';
        echo '<div class="hps-overflow"><table class="hps-table"><thead><tr><th>' . esc_html($this->t('Колонка у файлі', 'File column')) . '</th><th>' . esc_html($this->t('Приклад значення', 'Sample value')) . '</th><th>' . esc_html($this->t('Поле на сайті', 'Site field')) . '</th><th>' . esc_html($this->t('Статус', 'Status')) . '</th></tr></thead><tbody id="hps-csv-map-body"></tbody></table></div>';
        echo '<div class="hps-actions" style="margin-top:12px">';
        echo '<button type="button" class="hps-btn hps-btn--secondary" id="hps-csv-automatch">' . esc_html($this->t('Автопідбір колонок', 'Auto-match columns')) . '</button>';
        echo '<button type="button" class="hps-btn" id="hps-csv-import">' . esc_html($this->t('Імпортувати оголошення', 'Import listings')) . '</button>';
        echo '<button type="button" class="hps-btn hps-btn--secondary" id="hps-csv-analyze" style="display:none">' . esc_html($this->t('Перечитати файл', 'Re-read file')) . '</button>';
        echo '<button type="button" class="hps-btn hps-btn--danger" id="hps-csv-import-stop" style="display:none">' . esc_html($this->t('Зупинити імпорт', 'Stop import')) . '</button>';
        echo '</div></div>';

        echo '<div id="hps-csv-prog-wrap" style="display:none"><div class="hps-progress-wrap"><div class="hps-progress-bar" id="hps-csv-prog-bar"></div></div><div class="hps-muted" id="hps-csv-prog-text"></div></div>';
        echo '<div id="hps-csv-msg" class="hps-notice" style="display:none"></div>';
        echo '</div></section>';
        return ob_get_clean();
    }

    private function method_label($method) {
        $map = array(
            'freemius' => 'Freemius',
            'privat'   => $this->t('Приват Конверт', 'Privat Envelope'),
            'envelope' => $this->t('Приват Конверт', 'Privat Envelope'),
            'paypal'   => 'PayPal',
            'cash'     => $this->t('Готівка', 'Cash'),
            'liqpay'   => 'LiqPay',
        );
        return isset($map[$method]) ? $map[$method] : $method;
    }

    public function instructions() {
        $this->enqueue_front_assets_now();
        $default_items = array(
            $this->t('Зареєструйтесь на сайті як звичайний користувач.', 'Register on the site as a regular user.'),
            $this->t('Заповніть форму на сторінці «Заявка на створення крамниці»: назва, сайт, email, телефон, адреса, логотип та короткий опис до 300 символів.', 'Submit the shop application form: shop name, website, contact email, phone, address, logo and short description (up to 300 characters).'),
            $this->t('Після перевірки та призначення ролі «Крамниця» адміністратором ваш магазин зʼявиться у каталозі, а на оголошеннях відображатимуться контакти крамниці.', 'Once approved and assigned the Shop role by the administrator, your shop appears in the public directory and displays contacts on listings.'),
            $this->t('У кабінеті крамниці доступні профіль, оголошення, замовлення покупців, ваші покупки, каталог та історія оплат. Для додавання товарів завантажте Excel-шаблон, заповніть його та передайте адміністратору — масовий імпорт виконує адміністратор.', 'The Shop Cabinet provides your profile, listings, customer orders, purchases, directory and payment history. To add products, download and fill in the Excel template, then send it to the administrator — bulk import is performed by the administrator.'),
            $this->t('Змінювати контакти, опис, назву і логотип ви можете самостійно у будь-який час через сторінку «Заявка на створення крамниці».', 'You can update your shop contacts, description, name and logo anytime via the shop application page.'),
            $this->t('Крамниця працює як звичайний продавець: отримує замовлення, за потреби зв’язується з покупцем, пакує книгу та відносить її до відділення Нової пошти. Відправлення оформлює оператор пошти. Створювати ТТН або вносити її номер на BookMarket не потрібно.', 'A shop works like any regular seller: receive the order, contact the buyer if needed, pack the book and take it to a Nova Poshta branch. The postal clerk processes the shipment. No waybill needs to be created or entered on BookMarket.')
        );
        $saved_items = get_option('hps_instruction_items', array());
        $items = array();
        foreach ($default_items as $index => $default_item) {
            $items[] = (is_array($saved_items) && isset($saved_items[$index]) && '' !== trim((string) $saved_items[$index]))
                ? (string) $saved_items[$index]
                : $default_item;
        }
        $out = '<div class="hps-wrap"><section class="hps-card"><h2>' . esc_html($this->t('Інструкція для крамниці', 'Shop instructions')) . '</h2><ol>';
        foreach ($items as $item) {
            $out .= '<li style="margin-bottom:8px">' . esc_html($item) . '</li>';
        }
        $out .= '</ol><div class="hps-actions">';
        $out .= '<a class="hps-btn" href="' . esc_url($this->page_url('shop-application')) . '">' . esc_html($this->t('Заявка / Редагування крамниці', 'Shop application / Edit')) . '</a>';
        $out .= '<a class="hps-btn hps-btn--secondary" href="' . esc_url($this->page_url('shop-account')) . '">' . esc_html($this->t('Кабінет крамниці', 'Shop account')) . '</a>';
        $out .= '</div></section></div>';
        return $out;
    }

    private function build_listing_contacts_html($post) {
        if (!$post instanceof WP_Post) {
            return '';
        }
        $uid = (int) $post->post_author;
        if (!$this->is_shop_active($uid)) {
            return '';
        }
        $name = $this->meta($uid, 'name', get_the_author_meta('display_name', $uid));
        $phone = $this->meta($uid, 'phone');
        $address = $this->meta($uid, 'address');
        $site = $this->meta($uid, 'site');
        $desc = $this->meta($uid, 'description');
        $map = $address ? '<iframe class="hps-map" loading="lazy" referrerpolicy="no-referrer-when-downgrade" src="https://maps.google.com/maps?q=' . rawurlencode($address) . '&output=embed" title="' . esc_attr($this->t('Мапа магазину', 'Shop map')) . '"></iframe>' : '';
        return '<section class="hps-card hps-wrap"><h3>' . esc_html($this->t('Контакти крамниці', 'Shop contacts')) . '</h3><div class="hps-grid"><div>'
            . $this->logo_html($uid)
            . '<p><strong><a href="' . esc_url($this->listings_url($uid)) . '">' . esc_html($name) . '</a></strong></p>'
            . ($desc ? '<p class="hps-muted">' . esc_html($desc) . '</p>' : '')
            . ($site ? '<p><a target="_blank" rel="noopener noreferrer" href="' . esc_url($site) . '">' . esc_html($site) . '</a></p>' : '')
            . ($phone ? '<p><a href="tel:' . esc_attr(preg_replace('/[^0-9+]/', '', $phone)) . '">' . esc_html($phone) . '</a></p>' : '')
            . ($address ? '<p>' . esc_html($address) . '</p>' : '')
            . '</div>' . ($map ? '<div>' . $map . '</div>' : '') . '</div></section>';
    }

    public function inject_listing_contacts($template) {
        if (!function_exists('hivepress') || !is_singular('hp_listing')) {
            return $template;
        }
        $post = get_post(get_queried_object_id());
        $html = $this->build_listing_contacts_html($post);
        if ('' === $html) {
            return $template;
        }
        $this->contacts_rendered = true;
        return hivepress()->template->merge_blocks($template, array(
            'page_content' => array(
                'blocks' => array(
                    'hps_shop_contacts' => array(
                        'type'    => 'content',
                        'content' => $html,
                        '_order'  => 90,
                    ),
                ),
            ),
        ));
    }

    public function listing_contacts($content) {
        if (is_admin() || $this->contacts_rendered || !is_singular('hp_listing') || !in_the_loop() || !is_main_query()) {
            return $content;
        }
        $this->enqueue_front_assets_now();
        $post = get_post();
        $box = $this->build_listing_contacts_html($post);
        if ('' === $box) {
            return $content;
        }
        $this->contacts_rendered = true;
        return $content . $box;
    }

    public function schedule() {
        if (!wp_next_scheduled('hps_expiry_check')) {
            wp_schedule_event(time() + 3600, 'daily', 'hps_expiry_check');
        }
    }

    public function expiry_check() {
        $users = get_users(array('role' => 'shop', 'fields' => array('ID', 'user_email')));
        $today = current_time('Y-m-d');
        foreach ($users as $user) {
            $this->paybox_status($user->ID);
            $end = (string) $this->meta($user->ID, 'expires');
            if (!$end) {
                $this->set_shop_listings_active($user->ID, true);
                delete_user_meta($user->ID, 'hps_service_status');
                continue;
            }
            $diff = (int) floor((strtotime($end) - strtotime($today)) / DAY_IN_SECONDS);
            $notice_key = 'hps_expiry_notice_' . $end;
            if ($diff <= 7 && $diff > 0 && !get_user_meta($user->ID, $notice_key, true)) {
                if (is_email($user->user_email)) {
                    $subject = $this->t('Термін дії крамниці закінчується через тиждень', 'Your shop service expires in one week');
                    $body = $this->t('Нагадуємо: через тиждень завершується оплачений термін послуги крамниці. Щоб оголошення залишалися активними, продовжіть послугу в кабінеті: ', 'Reminder: your paid shop service expires in one week. Renew it to keep your listings active: ') . $this->page_url('shop-account');
                    wp_mail($user->user_email, $subject, $body);
                }
                update_user_meta($user->ID, $notice_key, 1);
            }
            if ($diff <= 0) {
                $this->set_shop_listings_active($user->ID, false);
                update_user_meta($user->ID, 'hps_service_status', 'expired');
                $expired_key = 'hps_expired_notice_' . $end;
                if (!get_user_meta($user->ID, $expired_key, true)) {
                    if (is_email($user->user_email)) {
                        $subject = $this->t('Послугу крамниці припинено', 'Your shop service has expired');
                        $body = $this->t('Оплачений термін послуги крамниці завершився. Оголошення деактивовано. Після продовження послуги вони будуть автоматично активовані знову. Продовжити: ', 'Your paid shop service has ended and your listings have been deactivated. They will be reactivated after renewal. Renew here: ') . $this->page_url('shop-account');
                        wp_mail($user->user_email, $subject, $body);
                    }
                    update_user_meta($user->ID, $expired_key, 1);
                }
            } else {
                $this->set_shop_listings_active($user->ID, true);
                delete_user_meta($user->ID, 'hps_service_status');
            }
        }
    }

    /* ====================================================================== */
    /* CSV Engine (adapted cleanly from Voice ADD for HivePress)              */
    /* ====================================================================== */

    private function csv_norm($s) {
        $s = html_entity_decode((string) $s, ENT_QUOTES, 'UTF-8');
        $s = str_replace("\xC2\xA0", ' ', $s);
        $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
        $s = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $s);
        return trim(preg_replace('/\s+/u', ' ', (string) $s));
    }

    private function csv_attribute_list() {
        static $cache = null;
        if (null !== $cache) {
            return $cache;
        }
        $cache = array();
        $seen = array();

        if (function_exists('hivepress') && isset(hivepress()->attribute) && method_exists(hivepress()->attribute, 'get_attributes')) {
            foreach ((array) hivepress()->attribute->get_attributes('listing') as $name => $a) {
                $slug = sanitize_key($name);
                $tax = taxonomy_exists('hp_listing_' . $slug) ? 'hp_listing_' . $slug : '';
                $label = isset($a['label']) && '' !== $a['label'] ? (string) $a['label'] : $slug;
                $cache[] = array('slug' => $slug, 'label' => $label, 'tax' => $tax, 'meta' => 'hp_' . $slug);
                $seen[$slug] = true;
            }
        }
        if (!$cache && post_type_exists('hp_listing_attribute')) {
            $posts = get_posts(array('post_type' => 'hp_listing_attribute', 'post_status' => 'publish', 'numberposts' => 500, 'orderby' => 'menu_order', 'order' => 'ASC'));
            foreach ($posts as $post) {
                $base = str_replace('-', '_', sanitize_title(urldecode($post->post_name)));
                $tname = substr($base, 0, 21);
                $tax = taxonomy_exists('hp_listing_' . $tname) ? 'hp_listing_' . $tname : '';
                $slug = $tax ? $tname : substr($base, 0, 29);
                if (isset($seen[$slug])) {
                    continue;
                }
                $seen[$slug] = true;
                $cache[] = array('slug' => $slug, 'label' => $post->post_title, 'tax' => $tax, 'meta' => 'hp_' . substr($base, 0, 29));
            }
        }
        if (post_type_exists('hp_listing')) {
            foreach (get_object_taxonomies('hp_listing', 'objects') as $tax_name => $tax_obj) {
                if (in_array($tax_name, array('hp_listing_category', 'hp_listing_tag'), true)) {
                    continue;
                }
                if (0 === strpos($tax_name, 'hp_listing_')) {
                    $slug = substr($tax_name, strlen('hp_listing_'));
                    if (!isset($seen[$slug])) {
                        $seen[$slug] = true;
                        $cache[] = array(
                            'slug'  => $slug,
                            'label' => !empty($tax_obj->labels->singular_name) ? $tax_obj->labels->singular_name : $slug,
                            'tax'   => $tax_name,
                            'meta'  => 'hp_' . $slug,
                        );
                    }
                }
            }
        }
        return $cache;
    }

    private function csv_attr_defs() {
        $out = array();
        foreach ($this->csv_attribute_list() as $a) {
            $out[] = array(
                'key'   => 'attr:' . $a['slug'],
                'slug'  => $a['slug'],
                'label' => $a['label'],
                'tax'   => $a['tax'],
                'meta'  => $a['meta'],
            );
        }
        return $out;
    }

    private function csv_attr_by_key($key) {
        foreach ($this->csv_attr_defs() as $a) {
            if ($a['key'] === $key) {
                return $a;
            }
        }
        return null;
    }

    private function csv_find_sku_attr() {
        $candidates = array('sku', 'artikul', 'articul', 'article', 'vendor code', 'product code', 'артикул', 'код', 'код товару');
        foreach ($this->csv_attr_defs() as $a) {
            $sn = $this->csv_norm($a['slug']);
            $ln = $this->csv_norm($a['label']);
            if (in_array($sn, $candidates, true) || in_array($ln, $candidates, true)) {
                return $a;
            }
        }
        return null;
    }

    private function csv_columns() {
        $cols = array();
        $cols[] = array('ID', '__id');
        $sku_attr = $this->csv_find_sku_attr();
        if (!$sku_attr) {
            $cols[] = array($this->t('Артикул', 'SKU'), '__sku');
        }
        $cols[] = array($this->t('Заголовок', 'Title'), 'title');
        $cols[] = array($this->t('Категорія', 'Category'), 'category');
        $cols[] = array($this->t('Опис', 'Description'), 'description');
        $has_price = false;
        foreach ($this->csv_attr_defs() as $a) {
            if (in_array($this->csv_norm($a['slug']), array('price', 'cina', 'ціна'), true)) {
                $has_price = true;
            }
            $cols[] = array($this->t('Атрибут ', 'Attribute ') . $a['label'], $a['key']);
        }
        if (!$has_price) {
            $cols[] = array($this->t('Ціна', 'Price'), '__price');
        }
        $cols[] = array($this->t('Зображення', 'Images'), '__images');
        return $cols;
    }

    private function csv_target_defs() {
        $sku_attr = $this->csv_find_sku_attr();
        $sku_key = $sku_attr ? $sku_attr['key'] : '__sku';
        $out = array();
        $out[] = array(
            'key'     => '__id',
            'label'   => $this->t('ID оголошення (для оновлення за ID)', 'Listing ID (for ID update)'),
            'aliases' => array('id', 'listing id', 'post id', 'айді', 'ід'),
        );
        $out[] = array(
            'key'     => $sku_key,
            'label'   => $sku_attr ? ($this->t('Атрибут ', 'Attribute ') . $sku_attr['label'] . ' (SKU)') : $this->t('Артикул (SKU)', 'SKU'),
            'aliases' => array('sku', 'артикул', 'artikul', 'articul', 'article', 'vendor code', 'product code', 'код', 'код товару'),
        );
        $out[] = array(
            'key'     => 'title',
            'label'   => $this->t('Заголовок', 'Title'),
            'aliases' => array('заголовок', 'title', 'назва', 'name', 'название', 'заголовок оголошення'),
        );
        $out[] = array(
            'key'     => 'category',
            'label'   => $this->t('Категорія', 'Category'),
            'aliases' => array('категорія', 'category', 'категорії', 'categories', 'категория'),
        );
        $out[] = array(
            'key'     => 'description',
            'label'   => $this->t('Опис', 'Description'),
            'aliases' => array('опис', 'description', 'описание', 'content', 'текст'),
        );
        $has_price = false;
        foreach ($this->csv_attr_defs() as $a) {
            if ($sku_attr && $a['key'] === $sku_attr['key']) {
                continue;
            }
            if (in_array($this->csv_norm($a['slug']), array('price', 'cina', 'ціна'), true)) {
                $has_price = true;
            }
            $out[] = array(
                'key'     => $a['key'],
                'label'   => $this->t('Атрибут ', 'Attribute ') . $a['label'],
                'aliases' => array_values(array_unique(array_filter(array(
                    'Атрибут ' . $a['label'],
                    'Attribute ' . $a['label'],
                    $a['label'],
                    $a['slug'],
                )))),
            );
        }
        if (!$has_price) {
            $out[] = array(
                'key'     => '__price',
                'label'   => $this->t('Ціна (hp_price)', 'Price (hp_price)'),
                'aliases' => array('ціна', 'price', 'цена', 'вартість', 'стоимость'),
            );
        }
        $out[] = array(
            'key'     => '__images',
            'label'   => $this->t('Зображення / Фото (URL, шлях або ID)', 'Images / Photos (URL, path or ID)'),
            'aliases' => array('зображення', 'images', 'image', 'фото', 'картинки', 'pictures', 'img', 'фотографії', 'photo', 'photos', 'image url', 'image urls'),
        );
        return $out;
    }

    private function csv_term_ids($names, $taxonomy) {
        if (!taxonomy_exists($taxonomy)) {
            return array();
        }
        $out = array();
        foreach ((array) $names as $name) {
            $name = sanitize_text_field(trim((string) $name));
            if ('' === $name) {
                continue;
            }
            $term = get_term_by('name', $name, $taxonomy);
            if ($term && !is_wp_error($term)) {
                $out[] = (int) $term->term_id;
                continue;
            }
            $created = wp_insert_term($name, $taxonomy);
            if (!is_wp_error($created) && !empty($created['term_id'])) {
                $out[] = (int) $created['term_id'];
            }
        }
        return array_values(array_unique(array_filter($out)));
    }

    private function csv_term_path($path, $taxonomy) {
        if (!taxonomy_exists($taxonomy)) {
            return 0;
        }
        $parts = array_values(array_filter(array_map('trim', preg_split('/\s*[>\/]+\s*/u', (string) $path))));
        if (!$parts) {
            return 0;
        }
        $parent = 0;
        foreach ($parts as $seg) {
            $seg = sanitize_text_field($seg);
            if ('' === $seg) {
                continue;
            }
            $existing = get_terms(array(
                'taxonomy'   => $taxonomy,
                'hide_empty' => false,
                'name'       => $seg,
                'parent'     => $parent,
                'number'     => 1,
            ));
            if (!is_wp_error($existing) && !empty($existing[0])) {
                $parent = (int) $existing[0]->term_id;
                continue;
            }
            $created = wp_insert_term($seg, $taxonomy, array('parent' => $parent));
            if (is_wp_error($created) || empty($created['term_id'])) {
                break;
            }
            $parent = (int) $created['term_id'];
        }
        return $parent;
    }

    private function csv_term_names($pid, $tax) {
        if (!$tax || !taxonomy_exists($tax)) {
            return '';
        }
        $terms = wp_get_object_terms($pid, $tax, array('fields' => 'names'));
        if (is_wp_error($terms) || !is_array($terms)) {
            return '';
        }
        return implode(', ', $terms);
    }

    private function csv_listing_images($pid) {
        $urls = array();
        if (has_post_thumbnail($pid)) {
            $u = get_the_post_thumbnail_url($pid, 'full');
            if ($u) {
                $urls[] = $u;
            }
        }
        $hp_imgs = get_post_meta($pid, 'hp_images', true);
        if (is_array($hp_imgs)) {
            foreach ($hp_imgs as $aid) {
                $u = wp_get_attachment_url((int) $aid);
                if ($u) {
                    $urls[] = $u;
                }
            }
        }
        $children = get_posts(array(
            'post_type'      => 'attachment',
            'post_mime_type' => 'image',
            'post_parent'    => $pid,
            'post_status'    => 'inherit',
            'numberposts'    => 15,
            'orderby'        => 'meta_value_num menu_order ID',
            'meta_key'       => 'hp_sort_order',
            'order'          => 'ASC',
        ));
        if (is_array($children)) {
            foreach ($children as $att) {
                $u = wp_get_attachment_url($att->ID);
                if ($u) {
                    $urls[] = $u;
                }
            }
        }
        return array_values(array_unique(array_filter($urls)));
    }

    private function csv_get_sku($pid) {
        $sku_attr = $this->csv_find_sku_attr();
        if ($sku_attr) {
            $v = $sku_attr['tax'] ? $this->csv_term_names($pid, $sku_attr['tax']) : (string) get_post_meta($pid, $sku_attr['meta'], true);
            if ('' !== trim($v)) {
                return trim($v);
            }
        }
        foreach (array('hp_sku', '_sku', 'hp_artikul', 'hp_articul', 'hp_article', 'sku') as $mk) {
            $v = trim((string) get_post_meta($pid, $mk, true));
            if ('' !== $v) {
                return $v;
            }
        }
        return '';
    }

    private function csv_save_sku($pid, $sku) {
        $sku = sanitize_text_field(trim((string) $sku));
        if ('' === $sku) {
            return;
        }
        $sku_attr = $this->csv_find_sku_attr();
        if ($sku_attr) {
            if ($sku_attr['tax']) {
                $tids = $this->csv_term_ids(array($sku), $sku_attr['tax']);
                if ($tids) {
                    wp_set_object_terms($pid, $tids, $sku_attr['tax']);
                }
            } else {
                update_post_meta($pid, $sku_attr['meta'], $sku);
            }
        } else {
            update_post_meta($pid, 'hp_sku', $sku);
        }
    }

    private function csv_find_own_listing_by_sku($sku, $uid) {
        $sku = sanitize_text_field(trim((string) $sku));
        if ('' === $sku || !$uid || !post_type_exists('hp_listing')) {
            return 0;
        }
        $statuses = array('publish', 'draft', 'pending', 'private');
        $sku_attr = $this->csv_find_sku_attr();
        if ($sku_attr && !empty($sku_attr['tax']) && taxonomy_exists($sku_attr['tax'])) {
            $ids = get_posts(array(
                'post_type'        => 'hp_listing',
                'post_status'      => $statuses,
                'author'           => (int) $uid,
                'posts_per_page'   => 1,
                'fields'           => 'ids',
                'suppress_filters' => true,
                'no_found_rows'    => true,
                'tax_query'        => array(array('taxonomy' => $sku_attr['tax'], 'field' => 'name', 'terms' => $sku)),
            ));
            if (!empty($ids)) {
                return (int) $ids[0];
            }
        }
        $keys = array('hp_sku', '_sku', 'hp_artikul', 'hp_articul', 'hp_article', 'sku');
        if ($sku_attr && !empty($sku_attr['meta'])) {
            array_unshift($keys, $sku_attr['meta']);
            $keys = array_values(array_unique($keys));
        }
        $mq = array('relation' => 'OR');
        foreach ($keys as $mk) {
            $mq[] = array('key' => $mk, 'value' => $sku, 'compare' => '=');
        }
        $ids = get_posts(array(
            'post_type'        => 'hp_listing',
            'post_status'      => $statuses,
            'author'           => (int) $uid,
            'posts_per_page'   => 1,
            'fields'           => 'ids',
            'suppress_filters' => true,
            'no_found_rows'    => true,
            'meta_query'       => $mq,
        ));
        return !empty($ids) ? (int) $ids[0] : 0;
    }

    private function csv_extract_sku(array $d) {
        if (!empty($d['__sku'])) {
            return trim((string) $d['__sku']);
        }
        $sku_attr = $this->csv_find_sku_attr();
        if ($sku_attr && !empty($d[$sku_attr['key']])) {
            return trim((string) $d[$sku_attr['key']]);
        }
        foreach ($d as $k => $v) {
            if (0 === strpos($k, 'attr:') && '' !== trim((string) $v) && preg_match('/(sku|artik|artic|артикул)/iu', $k)) {
                return trim((string) $v);
            }
        }
        return '';
    }

    private function csv_example_rows($cols) {
        $ex = array(
            '__id'        => '',
            '__sku'       => 'BM-1001',
            'title'       => $this->t('Кобзар — Тарас Шевченко', 'Kobzar — Taras Shevchenko'),
            'category'    => $this->t('Книги > Художня література', 'Books > Fiction'),
            'description' => $this->t('Стан відмінний, тверда обкладинка, 2023 рік.', 'Excellent condition, hardcover, 2023.'),
            '__price'     => '350',
            '__images'    => 'https://example.com/book-cover.jpg',
        );
        $sku_attr = $this->csv_find_sku_attr();
        if ($sku_attr) {
            $ex[$sku_attr['key']] = 'BM-1001';
        }
        foreach ($this->csv_attr_defs() as $a) {
            if (in_array($this->csv_norm($a['slug']), array('price', 'cina', 'ціна'), true)) {
                $ex[$a['key']] = '350';
            }
        }
        $row = array();
        foreach ($cols as $c) {
            $row[] = isset($ex[$c[1]]) ? $ex[$c[1]] : '';
        }
        return array($row);
    }

    private function csv_count_own_listings($uid) {
        global $wpdb;
        if (!post_type_exists('hp_listing')) {
            return 0;
        }
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'hp_listing' AND post_author = %d AND post_status IN ('publish','draft','pending')",
                (int) $uid
            )
        );
    }

    private function csv_export_own_rows($uid, $cols, $limit = -1, $offset = 0) {
        if (!post_type_exists('hp_listing')) {
            return array();
        }
        $attrs = $this->csv_attr_defs();
        $posts = get_posts(array(
            'post_type'        => 'hp_listing',
            'post_status'      => array('publish', 'draft', 'pending'),
            'author'           => (int) $uid,
            'posts_per_page'   => (int) $limit,
            'offset'           => max(0, (int) $offset),
            'orderby'          => 'ID',
            'order'            => 'DESC',
            'no_found_rows'    => true,
            'suppress_filters' => true,
        ));
        $rows = array();
        foreach ($posts as $post) {
            $vals = array(
                '__id'        => (string) $post->ID,
                '__sku'       => $this->csv_get_sku($post->ID),
                'title'       => $post->post_title,
                'category'    => $this->csv_term_names($post->ID, 'hp_listing_category'),
                'description' => $post->post_content,
                '__price'     => (string) get_post_meta($post->ID, 'hp_price', true),
                '__images'    => implode(', ', $this->csv_listing_images($post->ID)),
            );
            foreach ($attrs as $a) {
                $vals[$a['key']] = $a['tax'] ? $this->csv_term_names($post->ID, $a['tax']) : (string) get_post_meta($post->ID, $a['meta'], true);
            }
            $row = array();
            foreach ($cols as $c) {
                $v = isset($vals[$c[1]]) ? (string) $vals[$c[1]] : '';
                if ('' !== $v && preg_match('/^[=+\-@]/', $v)) {
                    $v = "'" . $v;
                }
                $row[] = $v;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    public function ajax_csv_export() {
        if (!is_user_logged_in() || !$this->is_shop() || !check_ajax_referer('hps_csv_nonce', 'nonce', false)) {
            wp_die('Forbidden', 403);
        }
        $uid = get_current_user_id();
        $sep = (isset($_GET['sep']) && 'comma' === $_GET['sep']) ? ',' : ';';
        $tpl = !empty($_GET['tpl']);
        $cols = $this->csv_columns();

        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="shop-' . ($tpl ? 'sample' : 'export') . '-' . gmdate('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_map(function ($c) { return $c[0]; }, $cols), $sep);
        foreach ($tpl ? $this->csv_example_rows($cols) : $this->csv_export_own_rows($uid, $cols, -1, 0) as $r) {
            fputcsv($out, $r, $sep);
        }
        fclose($out);
        exit;
    }

    public function ajax_csv_export_batch() {
        if (!is_user_logged_in() || !$this->is_shop() || !check_ajax_referer('hps_csv_nonce', 'nonce', false)) {
            wp_send_json_error('Forbidden', 403);
        }
        $uid = get_current_user_id();
        $offset = isset($_POST['offset']) ? absint($_POST['offset']) : 0;
        $limit = isset($_POST['limit']) ? min(500, max(10, absint($_POST['limit']))) : 200;
        $cols = $this->csv_columns();
        $total = $this->csv_count_own_listings($uid);
        $rows = $this->csv_export_own_rows($uid, $cols, $limit, $offset);
        $cnt = count($rows);
        $next = $offset + $cnt;

        wp_send_json_success(array(
            'headers'     => 0 === $offset ? array_map(function ($c) { return $c[0]; }, $cols) : array(),
            'rows'        => $rows,
            'total'       => $total,
            'count'       => $cnt,
            'next_offset' => $next,
            'has_more'    => $cnt === $limit && $next < $total,
        ));
    }

    private function csv_apply_fields($pid, array $d) {
        if (!empty($d['category']) && taxonomy_exists('hp_listing_category')) {
            $tids = array();
            foreach (array_filter(array_map('trim', explode(',', (string) $d['category']))) as $path) {
                $t = $this->csv_term_path($path, 'hp_listing_category');
                if ($t) {
                    $tids[] = $t;
                }
            }
            if ($tids) {
                wp_set_object_terms($pid, $tids, 'hp_listing_category');
            }
        }
        if (!empty($d['__sku'])) {
            $this->csv_save_sku($pid, $d['__sku']);
        }
        if (isset($d['__price']) && '' !== trim((string) $d['__price'])) {
            $price_clean = preg_replace('/[^0-9.,]/', '', str_replace(',', '.', (string) $d['__price']));
            if ('' !== $price_clean) {
                update_post_meta($pid, 'hp_price', (float) $price_clean);
            }
        }
        foreach ($d as $k => $v) {
            if (0 !== strpos($k, 'attr:')) {
                continue;
            }
            $a = $this->csv_attr_by_key($k);
            if (!$a) {
                continue;
            }
            if ($a['tax']) {
                $names = array_filter(array_map('trim', preg_split('/[,;]+/u', (string) $v)));
                $tids = $this->csv_term_ids($names, $a['tax']);
                if ($tids) {
                    wp_set_object_terms($pid, $tids, $a['tax']);
                }
            } else {
                update_post_meta($pid, $a['meta'], sanitize_text_field((string) $v));
            }
        }
    }

    /**
     * Resolve a local image reference only inside the configured WordPress uploads directory.
     * Accepted examples: books/cover.jpg, upload/books/cover.jpg, uploads/books/cover.jpg,
     * wp-content/uploads/books/cover.jpg, a filename inside uploads/books, or a same-site uploads URL.
     */
    private function csv_local_image_path($ref) {
        $uploads = wp_upload_dir();
        if (!empty($uploads['error']) || empty($uploads['basedir'])) {
            return '';
        }

        $base = realpath($uploads['basedir']);
        if (!$base || !is_dir($base)) {
            return '';
        }

        $ref = trim((string) $ref, " \t\n\r\0\x0B\"'");
        $ref = rawurldecode($ref);
        $candidate = '';

        if (preg_match('#^https?://#i', $ref)) {
            $url_host = strtolower((string) wp_parse_url($ref, PHP_URL_HOST));
            $uploads_host = strtolower((string) wp_parse_url($uploads['baseurl'], PHP_URL_HOST));
            $url_path = (string) wp_parse_url($ref, PHP_URL_PATH);
            $base_path = rtrim((string) wp_parse_url($uploads['baseurl'], PHP_URL_PATH), '/');
            if (!$url_host || $url_host !== $uploads_host || !$base_path || 0 !== strpos($url_path, $base_path . '/')) {
                return '';
            }
            $relative = ltrim(substr($url_path, strlen($base_path)), '/');
            $candidate = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        } else {
            $normalized = str_replace('\\', '/', $ref);
            if (preg_match('#^[A-Za-z]:/#', $normalized) || (0 === strpos($normalized, '/') && !preg_match('#^/(?:wp-content/)?uploads?/#i', $normalized))) {
                $candidate = $ref;
            } else {
                $relative = ltrim($normalized, '/');
                $relative = preg_replace('#^(?:wp-content/)?uploads?/#i', '', $relative);
                $relative = preg_replace('#^(?:\\./)+#', '', $relative);
                if ('' === $relative || preg_match('#(^|/)\\.\\.(?:/|$)#', $relative)) {
                    return '';
                }
                if (false === strpos($relative, '/')) {
                    $relative = 'books/' . $relative;
                }
                $candidate = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            }
        }

        $real = realpath($candidate);
        $base_prefix = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!$real || 0 !== strpos($real, $base_prefix) || !is_file($real)) {
            return '';
        }

        $checked = wp_check_filetype_and_ext($real, basename($real));
        if (empty($checked['type']) || 0 !== strpos($checked['type'], 'image/')) {
            return '';
        }

        return $real;
    }

    private function csv_attach_local_image($pid, $path) {
        $uploads = wp_upload_dir();
        $base = realpath($uploads['basedir']);
        $relative = ltrim(str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($base))), '/');

        $existing = get_posts(array(
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_key'       => '_wp_attached_file',
            'meta_value'     => $relative,
            'no_found_rows'  => true,
        ));
        if (!empty($existing)) {
            return (int) $existing[0];
        }

        $checked = wp_check_filetype_and_ext($path, basename($path));
        if (empty($checked['type']) || 0 !== strpos($checked['type'], 'image/')) {
            return 0;
        }

        $attachment_id = wp_insert_attachment(array(
            'post_mime_type' => $checked['type'],
            'post_title'     => sanitize_text_field(pathinfo($path, PATHINFO_FILENAME)),
            'post_content'   => '',
            'post_status'    => 'inherit',
            'post_author'    => get_current_user_id(),
        ), $path, $pid, true);

        if (is_wp_error($attachment_id) || !$attachment_id) {
            return 0;
        }

        $metadata = wp_generate_attachment_metadata($attachment_id, $path);
        if (is_array($metadata)) {
            wp_update_attachment_metadata($attachment_id, $metadata);
        }

        return (int) $attachment_id;
    }

    private function csv_sideload_images($pid, array $urls, array &$warnings) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $ids = array();
        foreach (array_slice($urls, 0, 8) as $ref) {
            $ref = trim((string) $ref, " \\t\\n\\r\\0\\x0B\\\"'");
            if ('' === $ref) {
                continue;
            }

            if (ctype_digit($ref)) {
                $att = get_post(absint($ref));
                if ($att && 'attachment' === $att->post_type && ((int) $att->post_author === get_current_user_id() || (int) $att->post_parent === $pid)) {
                    $ids[] = (int) $att->ID;
                    continue;
                }
            }

            // Local files in uploads/books are attached directly; no HTTP download is needed.
            $local_path = $this->csv_local_image_path($ref);
            if ($local_path) {
                $aid = $this->csv_attach_local_image($pid, $local_path);
                if ($aid) {
                    $ids[] = $aid;
                } else {
                    $warnings[] = $this->t('Не вдалося додати локальне фото: ', 'Could not attach local image: ') . $ref;
                }
                continue;
            }

            if (!preg_match('#^https?://#i', $ref)) {
                $warnings[] = $this->t('Не знайдено фото в uploads або некоректне посилання: ', 'Image not found in uploads or invalid reference: ') . $ref;
                continue;
            }

            $url = esc_url_raw($ref);
            $aid = $url ? media_sideload_image($url, $pid, null, 'id') : new WP_Error('bad_url', 'Invalid URL');
            if (!is_wp_error($aid) && $aid) {
                $ids[] = (int) $aid;
            } else {
                $warnings[] = $this->t('Не вдалося завантажити фото: ', 'Could not download image: ') . $ref;
            }
        }

        $ids = array_values(array_unique(array_filter(array_map('absint', $ids))));
        if ($ids) {
            set_post_thumbnail($pid, $ids[0]);
            update_post_meta($pid, 'hp_images', $ids);
            foreach ($ids as $i => $aid) {
                update_post_meta($aid, 'hp_parent_model', 'listing');
                update_post_meta($aid, 'hp_parent_field', 'images');
                update_post_meta($aid, 'hp_sort_order', $i);
            }
            clean_post_cache($pid);
        }
    }

    public function ajax_csv_import_batch() {
        if (!is_user_logged_in() || !$this->is_shop() || !check_ajax_referer('hps_csv_nonce', 'nonce', false)) {
            wp_send_json_error('Forbidden', 403);
        }
        if (!post_type_exists('hp_listing')) {
            wp_send_json_error($this->t('Плагін HivePress не активний.', 'HivePress is not active.'));
        }
        $uid = get_current_user_id();
        $vendor_id = $this->find_vendor_post_id($uid);
        $raw_rows = isset($_POST['rows']) ? wp_unslash($_POST['rows']) : '[]';
        $rows_in = is_string($raw_rows) ? json_decode($raw_rows, true) : array();
        if (!is_array($rows_in)) {
            wp_send_json_error($this->t('Некоректний формат пакету CSV.', 'Invalid CSV batch payload.'));
        }
        $mode = isset($_POST['mode']) ? sanitize_key(wp_unslash($_POST['mode'])) : 'create';
        if (!in_array($mode, array('create', 'id', 'sku'), true)) {
            $mode = 'create';
        }
        $create_missing = !isset($_POST['create_missing']) || '0' !== (string) wp_unslash($_POST['create_missing']);
        $row_offset = isset($_POST['row_offset']) ? absint($_POST['row_offset']) : 0;

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $failed = 0;
        $warnings = array();
        $errors = array();

        if (function_exists('wp_defer_term_counting')) {
            wp_defer_term_counting(true);
        }

        try {
            foreach ($rows_in as $idx => $raw_row) {
                if (!is_array($raw_row)) {
                    continue;
                }
                $row_num = $row_offset + $idx + 1;
                $data = array();
                $urls = array();
                foreach ($raw_row as $k => $val) {
                    $k = (string) $k;
                    $v = trim((string) $val);
                    if ('' === $k || '' === $v) {
                        continue;
                    }
                    if ('__images' === $k) {
                        $parts = array_filter(array_map('trim', preg_split('/[\r\n,;|]+/u', $v)));
                        $urls = array_merge($urls, $parts);
                    } else {
                        $data[$k] = $v;
                    }
                }
                if (empty($data) && empty($urls)) {
                    continue;
                }

                // Strict author isolation: only match & update posts owned by $uid.
                $target_id = 0;
                if ('id' === $mode && !empty($data['__id'])) {
                    $cand = get_post(absint($data['__id']));
                    if ($cand && 'hp_listing' === $cand->post_type && 'trash' !== $cand->post_status && (int) $cand->post_author === $uid) {
                        $target_id = (int) $cand->ID;
                    }
                } elseif ('sku' === $mode) {
                    $sku_val = $this->csv_extract_sku($data);
                    if ('' !== $sku_val) {
                        $target_id = $this->csv_find_own_listing_by_sku($sku_val, $uid);
                    }
                }

                if ($target_id > 0) {
                    $upd = array('ID' => $target_id);
                    $need = false;
                    if (!empty($data['title'])) {
                        $upd['post_title'] = sanitize_text_field($data['title']);
                        $need = true;
                    }
                    if (isset($data['description']) && '' !== $data['description']) {
                        $upd['post_content'] = wp_kses_post($data['description']);
                        $need = true;
                    }
                    if ($need) {
                        $res = wp_update_post($upd, true);
                        if (is_wp_error($res)) {
                            $failed++;
                            if (count($errors) < 20) {
                                $errors[] = '#' . $row_num . ': ' . $res->get_error_message();
                            }
                            continue;
                        }
                    }
                    $this->csv_apply_fields($target_id, $data);
                    if ($urls) {
                        $this->csv_sideload_images($target_id, $urls, $warnings);
                    }
                    $updated++;
                    continue;
                }

                if ('create' !== $mode && !$create_missing) {
                    $skipped++;
                    continue;
                }

                if (empty($data['title'])) {
                    $failed++;
                    if (count($errors) < 20) {
                        $errors[] = '#' . $row_num . ': ' . $this->t('Відсутній заголовок оголошення', 'Missing listing title');
                    }
                    continue;
                }

                $insert = array(
                    'post_type'    => 'hp_listing',
                    'post_title'   => sanitize_text_field($data['title']),
                    'post_content' => isset($data['description']) ? wp_kses_post($data['description']) : '',
                    'post_status'  => 'publish',
                    'post_author'  => $uid,
                );
                if ($vendor_id > 0) {
                    $insert['post_parent'] = $vendor_id;
                }
                $pid = wp_insert_post($insert, true);
                if (is_wp_error($pid) || !$pid) {
                    $failed++;
                    if (count($errors) < 20) {
                        $errors[] = '#' . $row_num . ': ' . (is_wp_error($pid) ? $pid->get_error_message() : $this->t('Помилка створення оголошення', 'Failed to create listing'));
                    }
                    continue;
                }
                $this->csv_apply_fields($pid, $data);
                if ($urls) {
                    $this->csv_sideload_images($pid, $urls, $warnings);
                }
                $created++;
            }
        } finally {
            if (function_exists('wp_defer_term_counting')) {
                wp_defer_term_counting(false);
            }
        }

        wp_send_json_success(array(
            'created'  => $created,
            'updated'  => $updated,
            'skipped'  => $skipped,
            'failed'   => $failed,
            'warnings' => array_slice($warnings, 0, 20),
            'errors'   => array_slice($errors, 0, 20),
        ));
    }

    /* ====================================================================== */
    /* Admin Menu, Pending Applicants, Settings & User Profile                */
    /* ====================================================================== */

    public function admin_menu() {
        add_menu_page(
            'HivePress Shops v' . HPS_VERSION,
            $this->t('Крамниці', 'Shops') . ' v' . HPS_VERSION,
            'manage_options',
            'hps-shops',
            array($this, 'admin_page'),
            'dashicons-store',
            58
        );
        add_submenu_page(
            'hps-shops',
            $this->t('Оплати та налаштування', 'Payments & settings') . ' v' . HPS_VERSION,
            $this->t('Налаштування', 'Settings') . ' v' . HPS_VERSION,
            'manage_options',
            'hps-settings',
            array($this, 'settings_page')
        );
    }

    public function plugin_links($links) {
        $url = admin_url('admin.php?page=hps-shops');
        array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html($this->t('Крамниці та заявки', 'Shops & applications')) . '</a>');
        return $links;
    }

    public function admin_page() {
        if (!$this->can_manage()) {
            return;
        }
        $shop_id = absint($_GET['shop_id'] ?? 0);
        if ($shop_id) {
            $user = get_userdata($shop_id);
            if (!$user || !$this->is_shop($shop_id)) {
                echo '<div class="wrap"><h1>' . esc_html($this->t('Крамницю не знайдено', 'Shop not found')) . ' <span style="font-size:13px;color:#646970;font-weight:400">v' . esc_html(HPS_VERSION) . '</span></h1><p><a href="' . esc_url(admin_url('admin.php?page=hps-shops')) . '">' . esc_html($this->t('← До переліку крамниць', '← Back to shops')) . '</a></p></div>';
                return;
            }
            $history = get_user_meta($shop_id, 'hps_payments', true);
            if (!is_array($history)) {
                $history = array();
            }
            $this->paybox_status($shop_id);
            echo '<div class="wrap"><h1>' . esc_html($this->meta($shop_id, 'name', $user->display_name)) . ' <span style="font-size:13px;color:#646970;font-weight:400">v' . esc_html(HPS_VERSION) . '</span></h1><p><a href="' . esc_url(admin_url('admin.php?page=hps-shops')) . '">' . esc_html($this->t('← До переліку крамниць', '← Back to shops')) . '</a></p>';
            echo '<div class="card" style="max-width:900px"><h2>' . esc_html($this->t('Дані крамниці', 'Shop details')) . '</h2><table class="widefat striped"><tbody>';
            $rows = array(
                $this->t('Власник', 'Owner')               => $user->display_name,
                'Email'                                    => $this->meta($shop_id, 'email', $user->user_email),
                $this->t('Телефон', 'Phone')               => $this->meta($shop_id, 'phone', '—'),
                $this->t('Сайт', 'Website')                => $this->meta($shop_id, 'site', '—'),
                $this->t('Адреса', 'Address')              => $this->meta($shop_id, 'address', '—'),
                $this->t('Опис', 'Description')            => $this->meta($shop_id, 'description', '—'),
                $this->t('Статус заявки', 'Application')   => $this->meta($shop_id, 'application_status', '—'),
                $this->t('Доступ діє до', 'Access expires') => $this->meta($shop_id, 'expires', '—'),
                $this->t('Оголошень', 'Listings')          => (string) $this->listings_count($shop_id),
            );
            foreach ($rows as $label => $value) {
                echo '<tr><th style="width:220px">' . esc_html($label) . '</th><td>' . esc_html((string) $value) . '</td></tr>';
            }
            $preview_url = add_query_arg('hps_preview_shop', $shop_id, $this->page_url('shop-account'));
            echo '</tbody></table><p style="margin-top:12px"><a class="button button-primary" href="' . esc_url(get_edit_user_link($shop_id)) . '">' . esc_html($this->t('Редагувати профіль / роль / термін', 'Edit user / role / expiry')) . '</a> <a class="button" href="' . esc_url($this->listings_url($shop_id)) . '" target="_blank" rel="noopener">' . esc_html($this->t('Переглянути оголошення', 'View listings')) . '</a> <a class="button" href="' . esc_url($preview_url) . '" target="_blank" rel="noopener">' . esc_html($this->t('Переглянути кабінет крамниці', 'Preview shop account')) . '</a></p></div>';
            echo '<h2>' . esc_html($this->t('Історія оплат', 'Payment history')) . '</h2>';
            if ($history) {
                echo '<table class="widefat striped" style="max-width:1100px"><thead><tr><th>' . esc_html($this->t('Сума', 'Amount')) . '</th><th>' . esc_html($this->t('Дата оплати', 'Payment date')) . '</th><th>' . esc_html($this->t('Спосіб оплати', 'Payment method')) . '</th><th>' . esc_html($this->t('Період до', 'Paid until')) . '</th><th>Ref</th></tr></thead><tbody>';
                foreach (array_reverse($history) as $p) {
                    echo '<tr><td>' . esc_html($p['amount'] ?? '—') . '</td><td>' . esc_html($p['date'] ?? '—') . '</td><td>' . esc_html($this->method_label($p['method'] ?? '')) . '</td><td>' . esc_html($p['until'] ?? '—') . '</td><td>' . esc_html($p['source_key'] ?? '—') . '</td></tr>';
                }
                echo '</tbody></table>';
            } else {
                echo '<p>' . esc_html($this->t('Оплат ще не зафіксовано.', 'No payments recorded yet.')) . '</p>';
            }
            echo '</div>';
            return;
        }

        // Pending applications section
        $pending = get_users(array(
            'meta_key'   => 'hps_application_status',
            'meta_value' => 'pending',
            'number'     => 100,
        ));
        $pending = array_values(array_filter($pending, function ($u) {
            return !$this->is_shop($u->ID);
        }));

        echo '<div class="wrap"><h1>HivePress Shops <span style="font-size:13px;color:#646970;font-weight:400">v' . esc_html(HPS_VERSION) . '</span></h1>';

        if ($pending) {
            echo '<h2>' . esc_html($this->t('Заявки на статус «Крамниця» (очікують перевірки)', 'Pending Shop applications')) . '</h2>';
            echo '<table class="widefat striped" style="margin-bottom:24px"><thead><tr><th>' . esc_html($this->t('Назва магазину', 'Shop name')) . '</th><th>' . esc_html($this->t('Користувач', 'User')) . '</th><th>' . esc_html($this->t('Контакти', 'Contacts')) . '</th><th>' . esc_html($this->t('Дата заявки', 'Applied at')) . '</th><th></th></tr></thead><tbody>';
            foreach ($pending as $app_user) {
                echo '<tr>';
                echo '<td><strong>' . esc_html($this->meta($app_user->ID, 'name', $app_user->display_name)) . '</strong></td>';
                echo '<td>' . esc_html($app_user->user_login) . ' (' . esc_html($app_user->user_email) . ')</td>';
                echo '<td>' . esc_html($this->meta($app_user->ID, 'phone', '—')) . '<br>' . esc_html($this->meta($app_user->ID, 'email', $app_user->user_email)) . '</td>';
                echo '<td>' . esc_html($this->meta($app_user->ID, 'applied_at', '—')) . '</td>';
                echo '<td><a class="button button-primary" href="' . esc_url(get_edit_user_link($app_user->ID)) . '">' . esc_html($this->t('Перевірити та призначити роль', 'Review & assign role')) . '</a></td>';
                echo '</tr>';
            }
            echo '</tbody></table>';
        }

        $users = get_users(array('role' => 'shop', 'number' => -1, 'orderby' => 'display_name', 'order' => 'ASC'));
        echo '<h2>' . esc_html($this->t('Активні та зареєстровані крамниці', 'Shops')) . '</h2>';
        echo '<p>' . esc_html($this->t('Натисніть назву крамниці, щоб переглянути картку та історію оплат, або відкрийте профіль користувача для зміни ролі й терміну дії.', 'Select a shop name to inspect details and payment history, or edit the user profile to adjust role and expiry.')) . '</p>';
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html($this->t('Крамниця', 'Shop')) . '</th><th>' . esc_html($this->t('Власник', 'Owner')) . '</th><th>Email</th><th>' . esc_html($this->t('Остання оплата', 'Latest payment')) . '</th><th>' . esc_html($this->t('Діє до', 'Expires')) . '</th><th>' . esc_html($this->t('Оголошення', 'Listings')) . '</th><th></th></tr></thead><tbody>';
        foreach ($users as $user) {
            $history = get_user_meta($user->ID, 'hps_payments', true);
            $last = is_array($history) && $history ? end($history) : array();
            $detail = add_query_arg(array('page' => 'hps-shops', 'shop_id' => $user->ID), admin_url('admin.php'));
            $exp = (string) $this->meta($user->ID, 'expires', '—');
            $expired_mark = ('—' !== $exp && $exp < current_time('Y-m-d')) ? ' <span style="color:#b91c1c;font-weight:600">(' . esc_html($this->t('прострочено', 'expired')) . ')</span>' : '';
            echo '<tr>';
            echo '<td><strong><a href="' . esc_url($detail) . '">' . esc_html($this->meta($user->ID, 'name', $user->display_name)) . '</a></strong></td>';
            echo '<td>' . esc_html($user->display_name) . '</td>';
            echo '<td>' . esc_html($this->meta($user->ID, 'email', $user->user_email)) . '</td>';
            echo '<td>' . esc_html($last['amount'] ?? '—') . '</td>';
            echo '<td>' . esc_html($exp) . $expired_mark . '</td>';
            echo '<td>' . (int) $this->listings_count($user->ID) . '</td>';
            echo '<td><a class="button button-small" href="' . esc_url(get_edit_user_link($user->ID)) . '">' . esc_html($this->t('Редагувати', 'Edit')) . '</a></td>';
            echo '</tr>';
        }
        if (!$users) {
            echo '<tr><td colspan="7">' . esc_html($this->t('Крамниць поки немає.', 'No shops yet.')) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    public function user_profile_fields($user) {
        if (!$this->can_manage() || !$user instanceof WP_User) {
            return;
        }
        $history = get_user_meta($user->ID, 'hps_payments', true);
        if (!is_array($history)) {
            $history = array();
        }
        echo '<h2>HivePress Shops v' . esc_html(HPS_VERSION) . '</h2>';
        echo '<input type="hidden" name="hps_profile_present" value="1">';
        echo '<table class="form-table">';
        echo '<tr><th>' . esc_html($this->t('Роль «Крамниця»', 'Shop role')) . '</th><td><label><input type="checkbox" name="hps_assign_shop" value="1" ' . checked($this->is_shop($user->ID), true, false) . '> ' . esc_html($this->t('Призначити роль «Крамниця»', 'Assign Shop role')) . '</label><p class="description">' . esc_html($this->t('Після збереження користувач отримає доступ до кабінету Крамниці, каталогу та імпорту оголошень з CSV.', 'After saving, the user unlocks the Shop cabinet, directory listing and CSV import tools.')) . '</p></td></tr>';
        echo '<tr><th>' . esc_html($this->t('Статус заявки', 'Application status')) . '</th><td><strong>' . esc_html($this->meta($user->ID, 'application_status', '—')) . '</strong></td></tr>';
        $logo = $this->logo_html($user->ID);
        if ($logo) {
            echo '<tr><th>' . esc_html($this->t('Логотип', 'Logo')) . '</th><td>' . $logo . '</td></tr>';
        }
        $fields = array(
            'name'    => array($this->t('Назва магазину', 'Shop name'), 'text'),
            'site'    => array($this->t('Сайт', 'Website'), 'url'),
            'email'   => array($this->t('Контактний email', 'Contact email'), 'email'),
            'phone'   => array($this->t('Телефон', 'Phone'), 'tel'),
            'address' => array($this->t('Адреса', 'Address'), 'text'),
        );
        foreach ($fields as $key => $cfg) {
            echo '<tr><th>' . esc_html($cfg[0]) . '</th><td><input class="regular-text" type="' . esc_attr($cfg[1]) . '" name="hps_profile[' . esc_attr($key) . ']" value="' . esc_attr($this->meta($user->ID, $key)) . '"></td></tr>';
        }
        echo '<tr><th>' . esc_html($this->t('Короткий опис (до 300 символів)', 'Short description (up to 300 chars)')) . '</th><td><textarea class="large-text" rows="3" maxlength="300" name="hps_profile[description]">' . esc_textarea($this->meta($user->ID, 'description')) . '</textarea></td></tr>';
        echo '<tr><th>' . esc_html($this->t('Термін дії Крамниці (діє до)', 'Shop expiry date')) . '</th><td><input type="date" name="hps_expires" value="' . esc_attr($this->meta($user->ID, 'expires')) . '"><p class="description">' . esc_html($this->t('Залиште порожнім для безстрокового доступу або вкажіть дату завершення.', 'Leave blank for unlimited access or pick an expiry date.')) . '</p></td></tr>';
        echo '<tr><th>' . esc_html($this->t('Додати оплату вручну — сума', 'Add manual payment — amount')) . '</th><td><input name="hps_payment[amount]" type="number" min="0" step="0.01"></td></tr>';
        echo '<tr><th>' . esc_html($this->t('Валюта', 'Currency')) . '</th><td><input name="hps_payment[currency]" value="' . esc_attr($this->t('UAH', 'USD')) . '" maxlength="5"></td></tr>';
        echo '<tr><th>' . esc_html($this->t('Метод оплати', 'Payment method')) . '</th><td><select name="hps_payment[method]"><option value="privat">Privat Envelope</option><option value="cash">' . esc_html($this->t('Готівка', 'Cash')) . '</option><option value="paypal">PayPal</option><option value="liqpay">LiqPay</option><option value="freemius">Freemius</option></select></td></tr>';
        echo '<tr><th>' . esc_html($this->t('Дата оплати', 'Payment date')) . '</th><td><input type="date" name="hps_payment[date]" value="' . esc_attr(current_time('Y-m-d')) . '"></td></tr>';
        echo '<tr><th>' . esc_html($this->t('Продовжити до дати', 'Paid until')) . '</th><td><input type="date" name="hps_payment[until]" value="' . esc_attr($this->meta($user->ID, 'expires')) . '"></td></tr>';
        echo '</table>';
        if ($history) {
            echo '<h3>' . esc_html($this->t('Історія оплат', 'Payment history')) . '</h3><table class="widefat striped" style="max-width:900px"><tr><th>' . esc_html($this->t('Дата', 'Date')) . '</th><th>' . esc_html($this->t('Сума', 'Amount')) . '</th><th>' . esc_html($this->t('Метод', 'Method')) . '</th><th>' . esc_html($this->t('Оплачений термін', 'Paid period')) . '</th><th>' . esc_html($this->t('Діє до', 'Expires')) . '</th></tr>';
            foreach (array_reverse($history) as $p) {
                $period = '—';
                $from_ts = isset($p['date']) ? strtotime($p['date']) : false;
                $until_ts = isset($p['until']) ? strtotime($p['until']) : false;
                if ($from_ts && $until_ts && $until_ts >= $from_ts) { $period = (string) (1 + (int) floor(($until_ts - $from_ts) / DAY_IN_SECONDS)) . ' ' . $this->t('дн.', 'days'); }
                echo '<tr><td>' . esc_html($p['date'] ?? '') . '</td><td>' . esc_html($p['amount'] ?? '') . '</td><td>' . esc_html($this->method_label($p['method'] ?? '')) . '</td><td>' . esc_html($period) . '</td><td>' . esc_html($p['until'] ?? '') . '</td></tr>';
            }
            echo '</table>';
        }
    }

    public function save_user_profile_fields($uid) {
        if (!$this->can_manage() || !current_user_can('edit_user', $uid) || empty($_POST['hps_profile_present'])) {
            return;
        }
        if (!isset($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'update-user_' . $uid)) {
            return;
        }
        $user = get_userdata($uid);
        if (!$user instanceof WP_User) {
            return;
        }

        if (isset($_POST['hps_profile']) && is_array($_POST['hps_profile'])) {
            $profile = wp_unslash($_POST['hps_profile']);
            update_user_meta($uid, 'hps_name', sanitize_text_field($profile['name'] ?? ''));
            update_user_meta($uid, 'hps_site', esc_url_raw($profile['site'] ?? ''));
            update_user_meta($uid, 'hps_email', sanitize_email($profile['email'] ?? ''));
            update_user_meta($uid, 'hps_phone', sanitize_text_field($profile['phone'] ?? ''));
            update_user_meta($uid, 'hps_address', sanitize_text_field($profile['address'] ?? ''));
            $description = sanitize_textarea_field($profile['description'] ?? '');
            update_user_meta($uid, 'hps_description', function_exists('mb_substr') ? mb_substr($description, 0, 300) : substr($description, 0, 300));
        }

        if (isset($_POST['hps_expires'])) {
            $exp = sanitize_text_field(wp_unslash($_POST['hps_expires']));
            if ('' === $exp) {
                delete_user_meta($uid, 'hps_expires');
            } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp)) {
                update_user_meta($uid, 'hps_expires', $exp);
            }
        }

        $payment_recorded = false;
        if (isset($_POST['hps_payment']) && is_array($_POST['hps_payment'])) {
            $payment = wp_unslash($_POST['hps_payment']);
            $amount_raw = trim((string) ($payment['amount'] ?? ''));
            if ('' !== $amount_raw && is_numeric($amount_raw) && (float) $amount_raw >= 0) {
                $date = sanitize_text_field($payment['date'] ?? current_time('Y-m-d'));
                $until = sanitize_text_field($payment['until'] ?? '');
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && ('' === $until || preg_match('/^\d{4}-\d{2}-\d{2}$/', $until))) {
                    $currency = strtoupper(sanitize_text_field($payment['currency'] ?? 'UAH'));
                    $method = sanitize_key($payment['method'] ?? 'cash');
                    if (!in_array($method, array('privat', 'cash', 'paypal', 'liqpay', 'freemius'), true)) {
                        $method = 'cash';
                    }
                    $history = get_user_meta($uid, 'hps_payments', true);
                    if (!is_array($history)) {
                        $history = array();
                    }
                    $amount = (float) $amount_raw;
                    $history[] = array(
                        'amount'         => number_format($amount, 2, '.', '') . ' ' . $currency,
                        'amount_numeric' => $amount,
                        'currency'       => $currency,
                        'method'         => $method,
                        'date'           => $date,
                        'until'          => $until ?: $this->t('Безстроково', 'Lifetime'),
                        'source_key'     => 'manual:' . wp_generate_uuid4(),
                    );
                    update_user_meta($uid, 'hps_payments', $history);
                    if ($until) {
                        update_user_meta($uid, 'hps_expires', $until);
                    }
                    $this->set_shop_listings_active($uid, true);
                    delete_user_meta($uid, 'hps_service_status');
                    update_user_meta($uid, 'hps_application_status', 'approved');
                    $payment_recorded = true;
                }
            }
        }

        $roles = (array) $user->roles;
        $assign_shop = !empty($_POST['hps_assign_shop']) || $payment_recorded;
        if ($assign_shop && !in_array('shop', $roles, true)) {
            $this->register_role();
            $user->add_role('shop');
            update_user_meta($uid, 'hps_application_status', 'approved');
            $this->sync_vendor_post($uid);
            if (is_email($user->user_email)) {
                wp_mail(
                    $user->user_email,
                    $this->t('Вашу крамницю схвалено', 'Your shop has been approved'),
                    $this->t("Вітаємо! Вам призначено роль «Крамниця».\nКабінет крамниці: ", "Congratulations! You have been assigned the Shop role.\nShop account: ") . $this->page_url('shop-account')
                        . "\n" . $this->t('Каталог крамниць: ', 'Shop directory: ') . $this->page_url('shops')
                );
            }
        } elseif ($assign_shop && in_array('shop', $roles, true)) {
            $this->sync_vendor_post($uid);
        } elseif (!$assign_shop && in_array('shop', $roles, true)) {
            $user->remove_role('shop');
            update_user_meta($uid, 'hps_application_status', 'revoked');
        }
    }

    public function save_shop_admin() {
        if (!$this->can_manage()) {
            wp_die('Forbidden');
        }
        check_admin_referer('hps_save_shop');
        $uid = absint($_POST['user_id'] ?? 0);
        if (!$uid || !get_userdata($uid)) {
            wp_die('Invalid user');
        }
        $end = sanitize_text_field(wp_unslash($_POST['expires'] ?? ''));
        if ('' === $end) {
            delete_user_meta($uid, 'hps_expires');
        } else {
            update_user_meta($uid, 'hps_expires', $end);
        }
        $this->set_shop_listings_active($uid, '' === $end || $end > current_time('Y-m-d'));
        wp_safe_redirect(get_edit_user_link($uid));
        exit;
    }

    public function manual_payment() {
        if (!$this->can_manage()) {
            wp_die('Forbidden');
        }
        check_admin_referer('hps_manual_payment');
        $uid = absint($_POST['user_id'] ?? 0);
        if (!$uid || !get_userdata($uid)) {
            wp_die('Invalid user');
        }
        $amount = (float) ($_POST['amount'] ?? 0);
        $currency = strtoupper(sanitize_text_field(wp_unslash($_POST['currency'] ?? 'UAH')));
        $method = sanitize_key(wp_unslash($_POST['method'] ?? 'cash'));
        if (!in_array($method, array('privat', 'cash', 'paypal', 'liqpay', 'freemius'), true)) {
            $method = 'cash';
        }
        $date = sanitize_text_field(wp_unslash($_POST['date'] ?? current_time('Y-m-d')));
        $until = sanitize_text_field(wp_unslash($_POST['until'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) {
            wp_die('Invalid date');
        }
        $history = get_user_meta($uid, 'hps_payments', true);
        if (!is_array($history)) {
            $history = array();
        }
        $history[] = array(
            'amount'         => number_format($amount, 2, '.', '') . ' ' . $currency,
            'amount_numeric' => $amount,
            'currency'       => $currency,
            'method'         => $method,
            'date'           => $date,
            'until'          => $until,
            'source_key'     => 'manual:' . wp_generate_uuid4(),
        );
        update_user_meta($uid, 'hps_payments', $history);
        update_user_meta($uid, 'hps_expires', $until);
        $this->set_shop_listings_active($uid, true);
        delete_user_meta($uid, 'hps_service_status');
        update_user_meta($uid, 'hps_application_status', 'approved');
        $user = get_userdata($uid);
        if ($user instanceof WP_User && !$this->is_shop($uid)) {
            $user->add_role('shop');
            $this->sync_vendor_post($uid);
        }
        wp_safe_redirect(get_edit_user_link($uid));
        exit;
    }

    public function settings_page() {
        if (!$this->can_manage()) {
            return;
        }
        echo '<div class="wrap"><h1>' . esc_html($this->t('Налаштування HivePress Shops', 'HivePress Shops Settings')) . ' <span style="font-size:13px;color:#646970;font-weight:400">v' . esc_html(HPS_VERSION) . '</span></h1>';
        if (!empty($_GET['hps_pages_saved'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($this->t('Сторінки та тексти збережено.', 'Pages and texts saved.')) . '</p></div>';
        }
        if (!empty($_GET['hps_pages_synced'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($this->t('Усі сторінки перевірено та створено.', 'All pages verified and synced.')) . '</p></div>';
        }
        $id = $this->paybox_service_id();
        echo '<div class="notice notice-info inline"><p>' . esc_html($this->t('Оплати та автоматичне продовження налаштовуються централізовано в UA Project Manager → UA Pay Box → Послуги.', 'Payments and automatic renewals are managed centrally in UA Project Manager → UA Pay Box → Services.')) . '</p></div>';
        echo '<table class="form-table"><tr><th>' . esc_html($this->t('Послуга Pay Box', 'Pay Box service')) . '</th><td><code>hivepress-shops</code></td></tr>';
        echo '<tr><th>' . esc_html($this->t('ID послуги', 'Service ID')) . '</th><td>' . ($id ? (int) $id : esc_html($this->t('Не зареєстрована (необовʼязково для ручного керування)', 'Not registered (optional for manual management)'))) . '</td></tr></table>';

        $saved_ids = get_option('hps_page_ids', array());
        if (!is_array($saved_ids)) { $saved_ids = array(); }
        $extra_ids = get_option('hps_extra_page_ids', array());
        if (!is_array($extra_ids)) { $extra_ids = array(); }
        echo '<h2>' . esc_html($this->t('Сторінки та їх вміст', 'Pages and their content')) . '</h2>';
        echo '<p>' . esc_html($this->t('Тут можна вибрати вже створену сторінку, змінити її заголовок і текст. Плагін не створюватиме копії вибраних сторінок.', 'Select an existing page and edit its title and content here. The plugin will not create duplicates of selected pages.')) . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="hps_save_pages">';
        wp_nonce_field('hps_save_pages');
        echo '<table class="widefat striped" style="max-width:1100px"><thead><tr><th>' . esc_html($this->t('Розділ', 'Section')) . '</th><th>' . esc_html($this->t('Існуюча сторінка', 'Existing page')) . '</th><th>' . esc_html($this->t('Заголовок', 'Title')) . '</th><th>' . esc_html($this->t('Текст / вміст', 'Text / content')) . '</th></tr></thead><tbody>';
        foreach ($this->page_definitions() as $slug => $data) {
            $page = !empty($saved_ids[$slug]) ? get_post(absint($saved_ids[$slug])) : null;
            if (!$page || 'page' !== $page->post_type) { $page = get_page_by_path($slug, OBJECT, 'page'); }
            $selected = $page ? (int) $page->ID : 0;
            echo '<tr><td><strong>' . esc_html($this->t($data[1], $data[2])) . '</strong><br><code>' . esc_html($slug) . '</code><br><code>' . esc_html($data[0]) . '</code></td>';
            echo '<td>' . wp_dropdown_pages(array('name' => 'hps_page_ids[' . esc_attr($slug) . ']', 'selected' => $selected, 'show_option_none' => $this->t('— Обрати сторінку —', '— Select page —'), 'option_none_value' => '0', 'echo' => 0)) . '</td>';
            echo '<td><input type="text" class="large-text" name="hps_page_titles[' . esc_attr($slug) . ']" value="' . esc_attr($page ? $page->post_title : $this->t($data[1], $data[2])) . '"></td>';
            echo '<td><textarea class="large-text" rows="4" name="hps_page_content[' . esc_attr($slug) . ']">' . esc_textarea($page ? $page->post_content : $data[0]) . '</textarea>';
            if ($page) { echo '<p><a href="' . esc_url(get_edit_post_link($page->ID)) . '">' . esc_html($this->t('Відкрити стандартний редактор WordPress', 'Open WordPress editor')) . '</a> · <a href="' . esc_url(get_permalink($page)) . '" target="_blank" rel="noopener">' . esc_html($this->t('Переглянути', 'View')) . '</a></p>'; }
            echo '</td></tr>';
        }
        echo '</tbody></table>';

        echo '<h3>' . esc_html($this->t('Додаткові сторінки кабінету', 'Additional account pages')) . '</h3>';
        echo '<p>' . esc_html($this->t('За потреби підключи вже створені сторінки «Правила» та «Контакти» — вони з’являться в меню кабінету обох типів користувачів.', 'Optionally connect existing Rules and Contacts pages; they will appear in both account menus.')) . '</p>';
        foreach (array('rules' => $this->t('Правила сайту', 'Site rules'), 'contacts' => $this->t('Контакти / Підтримка', 'Contacts / Support')) as $key => $label) {
            echo '<p><label><strong>' . esc_html($label) . '</strong><br>' . wp_dropdown_pages(array('name' => 'hps_extra_page_ids[' . esc_attr($key) . ']', 'selected' => absint($extra_ids[$key] ?? 0), 'show_option_none' => $this->t('— Не підключено —', '— Not connected —'), 'option_none_value' => '0', 'echo' => 0)) . '</label></p>';
        }
        $instruction_items = get_option('hps_instruction_items', array());
        $defaults = array(
            $this->t('Зареєструйтесь на сайті як звичайний користувач.', 'Register on the site as a regular user.'),
            $this->t('Заповніть форму на сторінці «Заявка на створення крамниці»: назва, сайт, email, телефон, адреса, логотип та короткий опис до 300 символів.', 'Submit the shop application form: shop name, website, contact email, phone, address, logo and short description (up to 300 characters).'),
            $this->t('Після перевірки та призначення ролі «Крамниця» адміністратором ваш магазин зʼявиться у каталозі, а на оголошеннях відображатимуться контакти крамниці.', 'Once approved and assigned the Shop role by the administrator, your shop appears in the public directory and displays contacts on listings.'),
            $this->t('У кабінеті крамниці доступні профіль, оголошення, замовлення покупців, ваші покупки, каталог та історія оплат. Для додавання товарів завантажте Excel-шаблон, заповніть його та передайте адміністратору — масовий імпорт виконує адміністратор.', 'The Shop Cabinet provides your profile, listings, customer orders, purchases, directory and payment history. To add products, download and fill in the Excel template, then send it to the administrator — bulk import is performed by the administrator.'),
            $this->t('Змінювати контакти, опис, назву і логотип ви можете самостійно у будь-який час через сторінку «Заявка на створення крамниці».', 'You can update your shop contacts, description, name and logo anytime via the shop application page.'),
            $this->t('Крамниця працює як звичайний продавець: отримує замовлення, за потреби зв’язується з покупцем, пакує книгу та відносить її до відділення Нової пошти. Відправлення оформлює оператор пошти. Створювати ТТН або вносити її номер на BookMarket не потрібно.', 'A shop works like any regular seller: receive the order, contact the buyer if needed, pack the book and take it to a Nova Poshta branch. The postal clerk processes the shipment. No waybill needs to be created or entered on BookMarket.')
        );
        echo '<h3>' . esc_html($this->t('Текст інструкції для крамниць', 'Shop instructions text')) . '</h3>';
        foreach ($defaults as $index => $default) {
            $value = isset($instruction_items[$index]) ? (string) $instruction_items[$index] : $default;
            echo '<p><label><strong>' . esc_html(sprintf($this->t('Пункт %d', 'Item %d'), $index + 1)) . '</strong><br><textarea class="large-text" rows="2" name="hps_instruction_items[' . (int) $index . ']">' . esc_textarea($value) . '</textarea></label></p>';
        }
        echo '<p><button type="submit" class="button button-primary">' . esc_html($this->t('Зберегти сторінки та тексти', 'Save pages and texts')) . '</button></p></form>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="hps_sync_pages">';
        wp_nonce_field('hps_sync_pages');
        echo '<button type="submit" class="button">' . esc_html($this->t('Перевірити / створити відсутні сторінки', 'Verify / create missing pages')) . '</button> ';
        echo '<a class="button" href="' . esc_url($this->page_url('shop-instructions')) . '" target="_blank">' . esc_html($this->t('Відкрити інструкцію', 'Open instructions')) . '</a>';
        echo '</form></div>';
    }

    public function save_pages_admin() {
        if (!$this->can_manage()) { wp_die('Forbidden'); }
        check_admin_referer('hps_save_pages');
        $page_ids = get_option('hps_page_ids', array());
        if (!is_array($page_ids)) { $page_ids = array(); }
        $submitted_ids = isset($_POST['hps_page_ids']) && is_array($_POST['hps_page_ids']) ? wp_unslash($_POST['hps_page_ids']) : array();
        $titles = isset($_POST['hps_page_titles']) && is_array($_POST['hps_page_titles']) ? wp_unslash($_POST['hps_page_titles']) : array();
        $contents = isset($_POST['hps_page_content']) && is_array($_POST['hps_page_content']) ? wp_unslash($_POST['hps_page_content']) : array();
        foreach ($this->page_definitions() as $slug => $definition) {
            $candidate_id = absint($submitted_ids[$slug] ?? ($page_ids[$slug] ?? 0));
            $page = $candidate_id ? get_post($candidate_id) : null;
            if (!$page || 'page' !== $page->post_type || 'trash' === $page->post_status) { continue; }
            $page_ids[$slug] = $candidate_id;
            $title = sanitize_text_field($titles[$slug] ?? $page->post_title);
            $content = wp_kses_post($contents[$slug] ?? $page->post_content);
            wp_update_post(array('ID' => $candidate_id, 'post_title' => $title, 'post_content' => $content));
            update_post_meta($candidate_id, '_hps_managed_page', $slug);
        }
        update_option('hps_page_ids', $page_ids, false);
        $extra_ids = get_option('hps_extra_page_ids', array());
        if (!is_array($extra_ids)) { $extra_ids = array(); }
        $submitted_extra = isset($_POST['hps_extra_page_ids']) && is_array($_POST['hps_extra_page_ids']) ? wp_unslash($_POST['hps_extra_page_ids']) : array();
        foreach (array('rules', 'contacts') as $key) {
            $candidate_id = absint($submitted_extra[$key] ?? 0);
            $page = $candidate_id ? get_post($candidate_id) : null;
            if ($candidate_id && $page && 'page' === $page->post_type && 'trash' !== $page->post_status) {
                $extra_ids[$key] = $candidate_id;
            } else {
                unset($extra_ids[$key]);
            }
        }
        update_option('hps_extra_page_ids', $extra_ids, false);
        $submitted_items = isset($_POST['hps_instruction_items']) && is_array($_POST['hps_instruction_items']) ? wp_unslash($_POST['hps_instruction_items']) : array();
        $clean_items = array();
        foreach (range(0, 5) as $index) {
            $clean_items[$index] = sanitize_textarea_field($submitted_items[$index] ?? '');
        }
        update_option('hps_instruction_items', $clean_items, false);
        wp_safe_redirect(add_query_arg('hps_pages_saved', '1', admin_url('admin.php?page=hps-settings')));
        exit;
    }

    /* ====================================================================== */
    /* GitHub Updater                                                         */
    /* ====================================================================== */

    public function updater() {
        add_filter('update_plugins_github.com', array($this, 'update_uri'), 10, 4);
        add_filter('pre_set_site_transient_update_plugins', array($this, 'check_update'));
        add_filter('plugins_api', array($this, 'plugin_info'), 10, 3);
        add_filter('upgrader_source_selection', array($this, 'fix_update_directory'), 10, 4);
    }

    public function update_uri($update, $plugin_data, $plugin_file, $locales) {
        if (HPS_BASENAME !== $plugin_file) {
            return $update;
        }
        $release = $this->latest_release();
        if (!$release || !version_compare(HPS_VERSION, $release['version'], '<')) {
            return false;
        }
        return array('slug' => 'hivepress-shops', 'version' => $release['version'], 'url' => $release['url'], 'package' => $release['package']);
    }

    private function latest_release() {
        $cached = get_transient('hps_latest_release');
        if (is_array($cached)) {
            return $cached;
        }
        $response = wp_remote_get('https://api.github.com/repos/' . HPS_REPO . '/releases/latest', array(
            'timeout' => 12,
            'headers' => array('Accept' => 'application/vnd.github+json', 'User-Agent' => 'HivePress-Shops-Updater'),
        ));
        $data = (!is_wp_error($response) && 200 === (int) wp_remote_retrieve_response_code($response)) ? json_decode(wp_remote_retrieve_body($response), true) : array();
        $tag = !empty($data['tag_name']) ? (string) $data['tag_name'] : '';
        $release_url = !empty($data['html_url']) ? esc_url_raw($data['html_url']) : 'https://github.com/' . HPS_REPO . '/releases/latest';
        if ('' === $tag) {
            $page = wp_remote_get('https://github.com/' . HPS_REPO . '/releases/latest', array(
                'timeout'     => 18,
                'redirection' => 5,
                'headers'     => array('User-Agent' => 'Mozilla/5.0 (compatible; HivePress-Shops-Updater/1.0)'),
            ));
            if (!is_wp_error($page) && 200 === (int) wp_remote_retrieve_response_code($page)) {
                $html = wp_remote_retrieve_body($page);
                if (is_string($html) && preg_match('~/' . preg_quote(HPS_REPO, '~') . '/releases/tag/([^"?#/<>]+)~i', $html, $match)) {
                    $tag = rawurldecode(html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'));
                }
            }
        }
        $version = ltrim($tag, 'vV');
        if (!preg_match('/^\d+(?:\.\d+){1,2}$/', $version)) {
            return null;
        }
        $package = 'https://github.com/' . HPS_REPO . '/releases/latest/download/hivepress-shops.zip';
        $release = array('version' => $version, 'url' => $release_url, 'package' => $package);
        set_transient('hps_latest_release', $release, 15 * MINUTE_IN_SECONDS);
        return $release;
    }

    public function check_update($transient) {
        if (!is_object($transient) || empty($transient->checked)) {
            return $transient;
        }
        $release = $this->latest_release();
        if ($release && version_compare(HPS_VERSION, $release['version'], '<')) {
            if (!isset($transient->response) || !is_array($transient->response)) {
                $transient->response = array();
            }
            $transient->response[HPS_BASENAME] = (object) array(
                'slug'        => 'hivepress-shops',
                'plugin'      => HPS_BASENAME,
                'new_version' => $release['version'],
                'url'         => $release['url'],
                'package'     => $release['package'],
            );
        }
        return $transient;
    }

    public function plugin_info($result, $action, $args) {
        if ('plugin_information' !== $action || empty($args->slug) || 'hivepress-shops' !== $args->slug) {
            return $result;
        }
        $release = $this->latest_release();
        return (object) array(
            'name'          => 'HivePress Shops',
            'slug'          => 'hivepress-shops',
            'version'       => $release ? $release['version'] : HPS_VERSION,
            'download_link' => $release ? $release['package'] : 'https://github.com/' . HPS_REPO . '/releases/latest/download/hivepress-shops.zip',
            'homepage'      => 'https://github.com/' . HPS_REPO,
            'sections'      => array('description' => $this->t('Каталог крамниць, заявка на роль і кабінет продавця HivePress.', 'Shop directory, application workflow and seller account for HivePress.')),
        );
    }

    public function fix_update_directory($source, $remote_source, $upgrader, $hook_extra) {
        global $wp_filesystem;
        if (empty($hook_extra['plugin']) || HPS_BASENAME !== $hook_extra['plugin'] || !$wp_filesystem) {
            return $source;
        }
        $corrected = trailingslashit($remote_source) . 'hivepress-shops/';
        if (untrailingslashit($source) === untrailingslashit($corrected)) {
            return $source;
        }
        return $wp_filesystem->move($source, $corrected, true) ? $corrected : $source;
    }

    public function clear_update_cache($upgrader, $options) {
        if (!empty($options['action']) && 'update' === $options['action'] && !empty($options['type']) && 'plugin' === $options['type']) {
            delete_transient('hps_latest_release');
        }
    }
}

HPS_Plugin::instance();
register_activation_hook(__FILE__, array('HPS_Plugin', 'on_activate'));
register_deactivation_hook(__FILE__, array('HPS_Plugin', 'on_deactivate'));
