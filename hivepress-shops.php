<?php
/**
 * Plugin Name: HivePress Shops
 * Description: Каталог магазинів, кабінет продавця, керування оплатами та масове додавання оголошень для HivePress.
 * Version: 1.0.0
 * Author: UAServer
 * Author URI: https://uaserver.pp.ua/
 * Update URI: https://github.com/portallcomua/Hivepress-Shops
 * Text Domain: hivepress-shops
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 */
if (!defined('ABSPATH')) exit;
define('HPS_VERSION','1.0.0');
define('HPS_FILE',__FILE__);
define('HPS_DIR',plugin_dir_path(__FILE__));
define('HPS_REPO','portallcomua/Hivepress-Shops');

final class HPS_Plugin {
 private static $instance;
 private $ua;
 public static function instance(){ return self::$instance ?: (self::$instance=new self()); }
 private function __construct(){
  $this->ua = (strpos(strtolower(get_locale()),'uk')===0);
  add_action('init',[$this,'register_role']);
  add_action('init',[$this,'register_shop_type']);
  add_action('init',[$this,'shortcodes']);
  add_action('init',[$this,'handle_post']);
  add_action('admin_menu',[$this,'admin_menu']);
  add_action('admin_post_hps_save_shop',[$this,'save_shop_admin']);
  add_action('admin_post_hps_manual_payment',[$this,'manual_payment']);
  add_action('hps_expiry_check',[$this,'expiry_check']);
  add_action('wp',[$this,'maybe_schedule']);
  add_filter('the_content',[$this,'listing_contacts'],30);
  add_action('admin_init',[$this,'updater']);
 }
 private function t($ua,$en){ return $this->ua?$ua:$en; }
 public function register_role(){
  if(!get_role('shop')) add_role('shop',$this->t('Крамниця','Shop'),['read'=>true,'upload_files'=>true]);
 }
 public function register_shop_type(){
  register_post_type('hps_shop',['labels'=>['name'=>$this->t('Крамниці','Shops'),'singular_name'=>$this->t('Крамниця','Shop')],'public'=>false,'show_ui'=>false,'supports'=>['title','editor','thumbnail'],'capability_type'=>'post']);
 }
 public function shortcodes(){
  add_shortcode('hps_apply',[$this,'application_form']);
  add_shortcode('hps_account',[$this,'account']);
  add_shortcode('hps_shops',[$this,'directory']);
  add_shortcode('hps_instructions',[$this,'instructions']);
 }
 public function activate(){
  $this->register_role(); $this->register_shop_type();
  $pages=[
   'shop-account'=>['[hps_account]',$this->t('Кабінет крамниці','Shop account')],
   'shops'=>['[hps_shops]',$this->t('Крамниці','Shops')],
   'shop-instructions'=>['[hps_instructions]',$this->t('Інструкція для крамниць','Shop instructions')],
   'shop-application'=>['[hps_apply]',$this->t('Заявка на створення крамниці','Shop application')]
  ];
  foreach($pages as $slug=>$p){
   if(!get_page_by_path($slug)) wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_name'=>$slug,'post_title'=>$p[1],'post_content'=>$p[0]]);
  }
  if(!wp_next_scheduled('hps_expiry_check')) wp_schedule_event(time()+3600,'daily','hps_expiry_check');
  flush_rewrite_rules();
 }
 public function deactivate(){ wp_clear_scheduled_hook('hps_expiry_check'); flush_rewrite_rules(); }
 private function current_shop(){ $u=wp_get_current_user(); return in_array('shop',(array)$u->roles,true); }
 private function meta($id,$key,$default=''){ $v=get_user_meta($id,'hps_'.$key,true); return $v===''?$default:$v; }
 private function url($key){ $s=get_option('hps_settings',[]); return !empty($s[$key])?$s[$key]:''; }
 private function notice($msg,$ok=true){ return '<div class="hps-notice '.($ok?'success':'error').'">'.esc_html($msg).'</div>'; }
 private function styles(){ return '<style>
 .hps-wrap{max-width:1100px;margin:20px auto;color:inherit}.hps-card{border:1px solid #ddd;border-radius:10px;padding:18px;margin:14px 0;background:#fff;color:#222}.hps-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:14px}.hps-wrap label{display:block;font-weight:600;margin:10px 0 5px}.hps-wrap input,.hps-wrap textarea,.hps-wrap select{width:100%;padding:10px;border:1px solid #bbb;border-radius:5px;box-sizing:border-box}.hps-wrap button,.hps-btn{display:inline-block;background:#2271b1;color:#fff!important;border:0;border-radius:5px;padding:10px 16px;text-decoration:none;cursor:pointer;margin:5px 5px 5px 0}.hps-table{width:100%;border-collapse:collapse}.hps-table td,.hps-table th{padding:10px;border-bottom:1px solid #ddd;text-align:left}.hps-logo{width:64px;height:64px;object-fit:contain}.hps-muted{color:#666;font-size:13px}.hps-notice{padding:12px;margin:12px 0;border-radius:5px}.hps-notice.success{background:#e8f5e9}.hps-notice.error{background:#ffebee}.hps-view[hidden]{display:none}@media(max-width:650px){.hps-table{font-size:13px}.hps-table td,.hps-table th{padding:6px}.hps-logo{width:42px;height:42px}}
 </style>'; }
 public function application_form(){
  if(!is_user_logged_in()) return $this->styles().'<div class="hps-wrap">'.$this->t('Увійдіть у свій обліковий запис, щоб подати заявку.','Please log in to submit an application.').'</div>';
  $uid=get_current_user_id(); $msg='';
  if(isset($_GET['hps_sent'])) $msg=$this->notice($this->t('Заявку збережено. Очікуйте призначення ролі крамниці адміністратором.','Application saved. An administrator will review it and assign the Shop role.'));
  return $this->styles().'<div class="hps-wrap">'.$msg.'<form class="hps-card" method="post" enctype="multipart/form-data"><h3>'.$this->t('Заявка на створення крамниці','Shop application').'</h3>'.wp_nonce_field('hps_apply','hps_nonce',true,false).'<input type="hidden" name="hps_action" value="apply"/>
  <label>'.$this->t('Назва магазину','Shop name').'</label><input required name="shop_name" maxlength="100" value="'.esc_attr($this->meta($uid,'name')).'"/>
  <label>'.$this->t('Сайт магазину','Website').'</label><input name="shop_site" type="url" placeholder="https://" value="'.esc_attr($this->meta($uid,'site')).'"/>
  <label>'.$this->t('Логотип','Logo').'</label><input type="file" name="shop_logo" accept="image/png,image/jpeg,image/webp"/><p class="hps-muted">'.$this->t('Рекомендована назва файлу: логін-користувача.png (наприклад, ivan.png).','Recommended filename: your-login.png (for example, john.png).').'</p>
  <label>Email</label><input required type="email" name="shop_email" value="'.esc_attr($this->meta($uid,'email',wp_get_current_user()->user_email)).'"/>
  <label>'.$this->t('Телефон','Phone').'</label><input required type="tel" name="shop_phone" placeholder="+380 (__) ___-__-__" value="'.esc_attr($this->meta($uid,'phone')).'"/>
  <label>'.$this->t('Адреса','Address').'</label><input name="shop_address" value="'.esc_attr($this->meta($uid,'address')).'"/>
  <label>'.$this->t('Короткий опис (до 300 символів)','Short description (up to 300 characters)').'</label><textarea name="shop_description" maxlength="300" rows="4">'.esc_textarea($this->meta($uid,'description')).'</textarea>
  <button type="submit">'.$this->t('Надіслати заявку','Submit application').'</button></form></div>';
 }
 public function handle_post(){
  if(empty($_POST['hps_action'])||$_POST['hps_action']!=='apply'||!is_user_logged_in()) return;
  if(!isset($_POST['hps_nonce'])||!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hps_nonce'])),'hps_apply')) return;
  $uid=get_current_user_id();
  $fields=['name'=>'shop_name','site'=>'shop_site','email'=>'shop_email','phone'=>'shop_phone','address'=>'shop_address','description'=>'shop_description'];
  foreach($fields as $k=>$f){ $v=isset($_POST[$f])?wp_unslash($_POST[$f]):''; $v=$k==='description'?sanitize_textarea_field($v):sanitize_text_field($v); if($k==='site')$v=esc_url_raw($v); if($k==='email')$v=sanitize_email($v); update_user_meta($uid,'hps_'.$k,$v); }
  update_user_meta($uid,'hps_application_status','pending');
  if(!empty($_FILES['shop_logo']['name'])){
   require_once ABSPATH.'wp-admin/includes/file.php'; require_once ABSPATH.'wp-admin/includes/media.php'; require_once ABSPATH.'wp-admin/includes/image.php';
   $f=$_FILES['shop_logo']; $type=wp_check_filetype_and_ext($f['tmp_name'],$f['name']);
   if(in_array($type['type'],['image/png','image/jpeg','image/webp'],true)){
    $id=media_handle_upload('shop_logo',0); if(!is_wp_error($id)) update_user_meta($uid,'hps_logo_id',$id);
   }
  }
  wp_safe_redirect(add_query_arg('hps_sent','1',wp_get_referer()?:home_url('/shop-application/'))); exit;
 }
 public function directory(){
  $users=get_users(['role'=>'shop','number'=>500,'orderby'=>'display_name']);
  $out=$this->styles().'<div class="hps-wrap"><div><button type="button" class="hps-btn" onclick="document.getElementById(\'hps-table\').hidden=false;document.getElementById(\'hps-blocks\').hidden=true">'.$this->t('Таблиця','Table').'</button><button type="button" class="hps-btn" onclick="document.getElementById(\'hps-table\').hidden=true;document.getElementById(\'hps-blocks\').hidden=false">'.$this->t('Блоки','Cards').'</button></div><div id="hps-table" class="hps-view"><table class="hps-table"><thead><tr><th></th><th>'.$this->t('Магазин','Shop').'</th><th>'.$this->t('Адреса','Address').'</th><th>'.$this->t('Телефон','Phone').'</th><th>'.$this->t('Опис','Description').'</th></tr></thead><tbody>';
  $cards='';
  foreach($users as $u){
   $name=$this->meta($u->ID,'name',$u->display_name); $logo=$this->logo($u->ID); $site=$this->meta($u->ID,'site'); $phone=$this->meta($u->ID,'phone'); $addr=$this->meta($u->ID,'address'); $desc=$this->meta($u->ID,'description'); $list=$this->listing_url($u->ID);
   $out.='<tr><td><a target="_blank" rel="noopener" href="'.esc_url($list).'">'.$logo.'</a></td><td><a target="_blank" rel="noopener" href="'.esc_url($site?:$list).'">'.esc_html($name).'</a></td><td>'.esc_html($addr).'</td><td><a href="tel:'.esc_attr(preg_replace('/[^0-9+]/','',$phone)).'">'.esc_html($phone).'</a></td><td>'.esc_html($desc).'</td></tr>';
   $cards.='<div class="hps-card">'.$logo.'<h3><a target="_blank" rel="noopener" href="'.esc_url($site?:$list).'">'.esc_html($name).'</a></h3><p>'.esc_html($addr).'</p><p><a href="tel:'.esc_attr(preg_replace('/[^0-9+]/','',$phone)).'">'.esc_html($phone).'</a></p><p>'.esc_html($desc).'</p><a class="hps-btn" target="_blank" rel="noopener" href="'.esc_url($list).'">'.$this->t('Оголошення магазину','Shop listings').'</a></div>';
  }
  return $out.'</tbody></table></div><div id="hps-blocks" class="hps-grid hps-view" hidden>'.$cards.'</div></div>';
 }
 private function logo($uid){ $id=(int)$this->meta($uid,'logo_id'); if(!$id)$id=(int)$this->meta($uid,'logo_id',get_user_meta($uid,'hps_logo_id',true)); $src=$id?wp_get_attachment_image_url($id,'thumbnail'):''; return $src?'<img class="hps-logo" src="'.esc_url($src).'" alt="">':''; }
 private function listing_url($uid){
  $ids=get_posts(['post_type'=>'hp_listing','author'=>$uid,'post_status'=>['publish','pending'],'numberposts'=>1,'fields'=>'ids']);
  if($ids) return get_author_posts_url($uid);
  return get_author_posts_url($uid);
 }
 public function account(){
  if(!is_user_logged_in()) return $this->styles().'<div class="hps-wrap">'.$this->t('Увійдіть, щоб відкрити кабінет.','Log in to access your account.').'</div>';
  $uid=get_current_user_id(); if(!$this->current_shop()) return $this->styles().'<div class="hps-wrap">'.$this->t('Ваш обліковий запис ще не має ролі «Крамниця».','Your account has not been assigned the Shop role yet.').'<p><a class="hps-btn" href="'.esc_url(home_url('/shop-application/')).'">'.$this->t('Подати заявку','Apply').'</a></p></div>';
  $count=count_user_posts($uid,'hp_listing',true); $end=$this->meta($uid,'expires'); $days=$end?max(0,(int)floor((strtotime($end.' 23:59:59')-current_time('timestamp'))/DAY_IN_SECONDS)):0;
  $ua=$this->ua; $pay='<div class="hps-card"><h3>'.$this->t('Продовжити крамницю','Renew shop').'</h3>';
  $methods=$ua?['freemius'=>'Freemius','envelope'=>$this->t('Приват Конверт','Privat Envelope'),'paypal'=>'PayPal']:['freemius'=>'Freemius'];
  foreach($methods as $k=>$label){ $url=$this->url($k.'_url'); if($url)$pay.='<a class="hps-btn" target="_blank" rel="noopener" href="'.esc_url($url).'">'.esc_html($label).'</a>'; }
  $pay.='<p class="hps-muted">'.$this->t('Після оплати через Freemius дата продовжується автоматично за webhook. Оплати конвертом/готівкою підтверджує адміністратор.','Freemius renewals are applied by webhook. Envelope/cash payments are recorded by the administrator.').'</p></div>';
  $import=$this->voice_import_url();
  $hist=get_user_meta($uid,'hps_payments',true); if(!is_array($hist))$hist=[];
  $rows=''; foreach(array_reverse($hist) as $p)$rows.='<tr><td>'.esc_html($p['date']??'').'</td><td>'.esc_html($p['amount']??'').'</td><td>'.esc_html($p['method']??'').'</td><td>'.esc_html($p['until']??'').'</td></tr>';
  return $this->styles().'<div class="hps-wrap"><h2>'.$this->t('Кабінет крамниці','Shop account').'</h2><div class="hps-grid"><div class="hps-card"><b>'.esc_html($this->meta($uid,'name')).'</b><p>'.esc_html($this->meta($uid,'email')).'</p><p><a href="tel:'.esc_attr($this->meta($uid,'phone')).'">'.esc_html($this->meta($uid,'phone')).'</a></p><p>'.esc_html($this->meta($uid,'address')).'</p><a class="hps-btn" href="'.esc_url(home_url('/shop-application/')).'">'.$this->t('Редагувати дані','Edit details').'</a></div><div class="hps-card"><h3>'.$this->t('Оголошення','Listings').'</h3><p><strong>'.(int)$count.'</strong></p><a class="hps-btn" href="'.esc_url($this->listing_url($uid)).'">'.$this->t('Переглянути оголошення','View listings').'</a></div><div class="hps-card"><h3>'.$this->t('Термін дії','Subscription').'</h3><p>'.esc_html($end?:$this->t('Не встановлено','Not set')).'</p><p>'.($end?sprintf($this->t('Залишилося днів: %d','Days remaining: %d'),$days):'').'</p></div></div>'.$pay.'<div class="hps-card"><h3>'.$this->t('Масове додавання оголошень','Bulk listing upload').'</h3><a class="hps-btn" href="'.esc_url($import).'">'.$this->t('Завантажити / Імпорт','Upload / Import').'</a><a class="hps-btn" href="'.esc_url($import).'">'.$this->t('Скачати файл імпорту','Download import template').'</a><a class="hps-btn" href="'.esc_url(home_url('/shop-instructions/')).'">'.$this->t('Інструкція','Instructions').'</a><p class="hps-muted">'.$this->t('Імпорт використовує модуль імпорту/експорту Voice ADD for HivePress, якщо він активний.','Import uses the Voice ADD for HivePress import/export module when it is active.').'</p></div><div class="hps-card"><h3>'.$this->t('Історія оплат','Payment history').'</h3><table class="hps-table"><tr><th>'.$this->t('Дата','Date').'</th><th>'.$this->t('Сума','Amount').'</th><th>'.$this->t('Метод','Method').'</th><th>'.$this->t('Сплачено до','Paid until').'</th></tr>'.$rows.'</table></div></div>';
 }
 private function voice_import_url(){
  $p=get_posts(['post_type'=>'page','post_status'=>'publish','numberposts'=>50]); foreach($p as $page){ if(has_shortcode($page->post_content,'vahp_import_export')||has_shortcode($page->post_content,'voice_add_import'))return get_permalink($page); }
  return admin_url('admin.php?page=voice-add-hivepress');
 }
 public function instructions(){
  return $this->styles().'<div class="hps-wrap"><div class="hps-card"><h2>'.$this->t('Інструкція для крамниці','Shop instructions').'</h2><ol><li>'.$this->t('Заповніть профіль крамниці та завантажте логотип із назвою файлу за вашим логіном.','Complete your shop profile and upload a logo named after your login.').'</li><li>'.$this->t('Для масового додавання оголошень відкрийте розділ імпорту Voice ADD for HivePress.','Use the Voice ADD for HivePress import section for bulk listings.').'</li><li>'.$this->t('Завантажте шаблон, заповніть його та імпортуйте файл.','Download the template, fill it in, and import it.').'</li><li>'.$this->t('Контролюйте кількість оголошень і термін дії у кабінеті.','Check listing totals and subscription expiry in your account.').'</li></ol></div></div>';
 }
 public function listing_contacts($content){
  if(is_admin()||!is_singular('hp_listing')||!in_the_loop()||!is_main_query())return $content;
  $post=get_post(); if(!$post)return $content; $uid=(int)$post->post_author; $u=get_userdata($uid);
  if(!$u||!in_array('shop',(array)$u->roles,true))return $content;
  $phone=$this->meta($uid,'phone'); $addr=$this->meta($uid,'address'); $name=$this->meta($uid,'name',$u->display_name);
  $map=$addr?'<iframe loading="lazy" width="100%" height="220" style="border:0" src="https://maps.google.com/maps?q='.rawurlencode($addr).'&output=embed"></iframe>':'';
  $box='<div class="hps-card hps-wrap"><h3>'.$this->t('Магазин продавця','Seller shop').'</h3>'.$this->logo($uid).'<strong>'.esc_html($name).'</strong><p><a href="tel:'.esc_attr(preg_replace('/[^0-9+]/','',$phone)).'">'.esc_html($phone).'</a></p><p>'.esc_html($addr).'</p>'.$map.'</div>';
  return $content.$box;
 }
 public function maybe_schedule(){ if(!wp_next_scheduled('hps_expiry_check'))wp_schedule_event(time()+3600,'daily','hps_expiry_check'); }
 public function expiry_check(){
  $users=get_users(['role'=>'shop','fields'=>['ID','user_email']]); $today=current_time('Y-m-d');
  foreach($users as $u){ $end=$this->meta($u->ID,'expires'); if(!$end)continue; $diff=(int)floor((strtotime($end)-strtotime($today))/DAY_IN_SECONDS);
   if($diff===7&&!get_user_meta($u->ID,'hps_expiry_notice_'.$end,true)){ $subject=$this->t('Термін крамниці закінчується через 7 днів','Your shop expires in 7 days'); $body=$this->t('Будь ласка, продовжіть крамницю у кабінеті: ','Please renew your shop in your account: ').home_url('/shop-account/'); wp_mail($u->user_email,$subject,$body); update_user_meta($u->ID,'hps_expiry_notice_'.$end,1); }
  }
 }
 public function admin_menu(){ add_menu_page('HivePress Shops','Крамниці','manage_options','hps-shops',[$this,'admin_page'],'dashicons-store',58); add_submenu_page('hps-shops',$this->t('Оплати та налаштування','Payments & settings'),$this->t('Оплати та налаштування','Payments & settings'),'manage_options','hps-settings',[$this,'settings_page']); }
 public function admin_page(){
  if(!current_user_can('manage_options'))return;
  $users=get_users(['role'=>'shop','number'=>500]); echo '<div class="wrap"><h1>HivePress Shops</h1><p>'.$this->t('Крамниці, статуси та керування оплатами.','Shops, statuses and payment management.').'</p><table class="widefat striped"><thead><tr><th>'.$this->t('Крамниця / користувач','Shop / user').'</th><th>Email</th><th>'.$this->t('Сума останньої оплати','Last payment').'</th><th>'.$this->t('Метод','Method').'</th><th>'.$this->t('Дата оплати','Payment date').'</th><th>'.$this->t('Діє до','Expires').'</th><th>'.$this->t('Дії','Actions').'</th></tr></thead><tbody>';
  foreach($users as $u){ $h=get_user_meta($u->ID,'hps_payments',true); $last=is_array($h)&&$h?end($h):[]; echo '<tr><td>'.esc_html($this->meta($u->ID,'name',$u->display_name)).'<br>'.esc_html($u->user_login).'</td><td>'.esc_html($u->user_email).'</td><td>'.esc_html($last['amount']??'—').'</td><td>'.esc_html($last['method']??'—').'</td><td>'.esc_html($last['date']??'—').'</td><td>'.esc_html($this->meta($u->ID,'expires','—')).'</td><td><a href="'.esc_url(admin_url('user-edit.php?user_id='.$u->ID)).'">'.$this->t('Профіль / оплата','Profile / payment').'</a></td></tr>'; }
  echo '</tbody></table><p>'.$this->t('Для призначення ролі відкрийте профіль користувача. Для ручної оплати використовуйте блок HivePress Shops у профілі.','Assign the Shop role in the user profile. Record manual payments in the HivePress Shops profile box.').'</p></div>';
 }
 public function settings_page(){
  if(!current_user_can('manage_options'))return;
  if(isset($_POST['hps_settings_nonce'])&&wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hps_settings_nonce'])),'hps_settings')){
   $s=[]; foreach(['freemius_url','envelope_url','paypal_url','liqpay_url','freemius_product','freemius_plan','freemius_secret'] as $k)$s[$k]=isset($_POST[$k])?sanitize_text_field(wp_unslash($_POST[$k])):'';
   update_option('hps_settings',$s); echo '<div class="updated"><p>Saved.</p></div>';
  }
  $s=get_option('hps_settings',[]); echo '<div class="wrap"><h1>'.$this->t('Налаштування оплат','Payment settings').'</h1><form method="post">'.wp_nonce_field('hps_settings','hps_settings_nonce',true,false);
  $fields=['freemius_url'=>'Freemius checkout URL','envelope_url'=>$this->t('Посилання на Приват Конверт','Privat Envelope URL'),'paypal_url'=>'PayPal URL','liqpay_url'=>'LiqPay URL','freemius_product'=>'Freemius Product ID','freemius_plan'=>'Freemius Plan ID','freemius_secret'=>'Freemius webhook secret'];
  foreach($fields as $k=>$label)echo '<p><label><strong>'.esc_html($label).'</strong><br><input class="regular-text" name="'.esc_attr($k).'" value="'.esc_attr($s[$k]??'').'"></label></p>';
  echo '<p><button class="button button-primary">'.$this->t('Зберегти','Save').'</button> <a class="button" href="'.esc_url(home_url('/shop-instructions/')).'">'.$this->t('Інструкція','Instructions').'</a></p></form></div>';
 }
 public function save_shop_admin($uid=null){}
 public function manual_payment(){
  if(!current_user_can('manage_options'))wp_die('Forbidden');
  check_admin_referer('hps_manual_payment');
  $uid=absint($_POST['user_id']??0); $amount=sanitize_text_field(wp_unslash($_POST['amount']??'')); $method=sanitize_key($_POST['method']??'cash'); $date=sanitize_text_field(wp_unslash($_POST['date']??current_time('Y-m-d'))); $until=sanitize_text_field(wp_unslash($_POST['until']??''));
  if($uid&&get_userdata($uid)){ $h=get_user_meta($uid,'hps_payments',true); if(!is_array($h))$h=[]; $h[]=['amount'=>$amount,'method'=>$method,'date'=>$date,'until'=>$until]; update_user_meta($uid,'hps_payments',$h); if($until)update_user_meta($uid,'hps_expires',$until); }
  wp_safe_redirect(wp_get_referer()?:admin_url('users.php')); exit;
 }
 public function updater(){
  if(!is_admin()||!current_user_can('update_plugins'))return;
  add_filter('pre_set_site_transient_update_plugins',function($t){
   if(empty($t->checked))return $t;
   $r=wp_remote_get('https://api.github.com/repos/'.HPS_REPO.'/releases/latest',['timeout'=>8,'headers'=>['Accept'=>'application/vnd.github+json','User-Agent'=>'HivePress-Shops-Updater']]);
   if(is_wp_error($r)||wp_remote_retrieve_response_code($r)!==200)return $t;
   $d=json_decode(wp_remote_retrieve_body($r)); if(empty($d->tag_name))return $t;
   $v=ltrim($d->tag_name,'v'); if(version_compare($v,HPS_VERSION,'<='))return $t;
   $slug=plugin_basename(HPS_FILE); $t->response[$slug]=(object)['slug'=>'hivepress-shops','plugin'=>$slug,'new_version'=>$v,'url'=>'https://github.com/'.HPS_REPO,'package'=>'https://github.com/'.HPS_REPO.'/releases/latest/download/hivepress-shops.zip'];
   return $t;
  });
 }
}
HPS_Plugin::instance();
register_activation_hook(__FILE__,['HPS_Plugin','instance']);
register_activation_hook(__FILE__,function(){ HPS_Plugin::instance()->activate(); });
register_deactivation_hook(__FILE__,function(){ HPS_Plugin::instance()->deactivate(); });
add_action('show_user_profile','hps_user_profile_box');
add_action('edit_user_profile','hps_user_profile_box');
function hps_user_profile_box($u){
 if(!current_user_can('manage_options'))return;
 $m=function($k,$d='')use($u){$v=get_user_meta($u->ID,'hps_'.$k,true);return $v===''?$d:$v;};
 echo '<h2>HivePress Shops — '.$m('name').'</h2><table class="form-table"><tr><th>Статус заявки</th><td>'.esc_html($m('application_status','—')).'</td></tr><tr><th>Сума оплати</th><td><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="hps_manual_payment"><input type="hidden" name="user_id" value="'.(int)$u->ID.'">'.wp_nonce_field('hps_manual_payment','_wpnonce',true,false).'<input name="amount" placeholder="Сума" required> <select name="method"><option value="cash">Готівка</option><option value="envelope">Приват Конверт</option><option value="freemius">Freemius</option><option value="paypal">PayPal</option><option value="liqpay">LiqPay</option></select><input type="date" name="date" value="'.esc_attr(current_time('Y-m-d')).'"><input type="date" name="until" value="'.esc_attr($m('expires')).'"><button class="button button-primary">Додати оплату</button></form></td></tr></table>';
}
add_action('rest_api_init',function(){
 register_rest_route('hps/v1','/freemius-webhook',['methods'=>'POST','permission_callback'=>'__return_true','callback'=>function($req){
  $s=get_option('hps_settings',[]); $secret=$s['freemius_secret']??''; $sig=$req->get_header('x-hps-signature');
  if($secret && !hash_equals(hash_hmac('sha256',$req->get_body(),$secret),$sig))return new WP_Error('bad_signature','Invalid signature',['status'=>403]);
  $data=$req->get_json_params(); $email=sanitize_email($data['user']['email']??$data['email']??''); $u=$email?get_user_by('email',$email):false; if(!$u)return new WP_Error('not_found','User not found',['status'=>404]);
  $days=max(1,absint($data['subscription']['billing_cycle']['period']??30)); $base=max(strtotime(current_time('Y-m-d')),strtotime(get_user_meta($u->ID,'hps_expires',true)?:'1970-01-01')); $until=date('Y-m-d',strtotime('+'.$days.' days',$base));
  update_user_meta($u->ID,'hps_expires',$until); $h=get_user_meta($u->ID,'hps_payments',true); if(!is_array($h))$h=[]; $h[]=['amount'=>sanitize_text_field($data['amount']??''),'method'=>'freemius','date'=>current_time('Y-m-d'),'until'=>$until]; update_user_meta($u->ID,'hps_payments',$h);
  return ['success'=>true,'expires'=>$until];
 }]);
});
