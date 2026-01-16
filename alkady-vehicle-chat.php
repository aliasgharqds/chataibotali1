<?php
/**
 * Plugin Name: Alkady Vehicle Chat
 * Description: Floating chat widget with quick buttons (About Vehicle, WhatsApp, Request Call Back, Call Assistant). Generates a clean ENGLISH summary and saves leads to WordPress + optional Google Sheet webhook.
 * Version: 1.3.1
 * Author: AlkadyCars
 */

if (!defined('ABSPATH')) exit;

class Alkady_Vehicle_Chat {
  const NONCE_ACTION = 'avc_nonce';

  public function __construct() {
    add_action('wp_enqueue_scripts', [$this, 'assets']);
    add_shortcode('vehicle_chat', [$this, 'shortcode_widget']);
    add_action('wp_footer', [$this, 'maybe_auto_inject_widget'], 20);

    add_action('admin_menu', [$this, 'settings_menu']);
    add_action('admin_init', [$this, 'register_settings']);

    add_action('wp_ajax_avc_vehicle_summary', [$this, 'ajax_vehicle_summary']);
    add_action('wp_ajax_nopriv_avc_vehicle_summary', [$this, 'ajax_vehicle_summary']);

    add_action('wp_ajax_avc_save_lead', [$this, 'ajax_save_lead']);
    add_action('wp_ajax_nopriv_avc_save_lead', [$this, 'ajax_save_lead']);

    add_action('wp_ajax_avc_vehicle_qa', [$this, 'ajax_vehicle_qa']);
    add_action('wp_ajax_nopriv_avc_vehicle_qa', [$this, 'ajax_vehicle_qa']);
  }

  public static function activate() {
    global $wpdb;
    $table = $wpdb->prefix . 'avc_leads';
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE IF NOT EXISTS $table (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      post_id BIGINT UNSIGNED NOT NULL,
      vehicle VARCHAR(255) NULL,
      url TEXT NULL,
      phone VARCHAR(60) NOT NULL,
      chat_note LONGTEXT NULL,
      created_at DATETIME NOT NULL,
      PRIMARY KEY (id),
      KEY post_id (post_id),
      KEY created_at (created_at)
    ) $charset;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);
  }


            private function avc_get_page_document($post_id){
              $post = get_post($post_id);
              if(!$post) return '';
            
              $title = get_the_title($post_id);
            
              // rendered content
              $rendered = apply_filters('the_content', $post->post_content);
              $content_text = $this->clean_text($rendered);
            
              // OPTIONAL: include selected meta (whitelist)
              $meta_keys = [
                'price','vehicle_price','price_aed','price_usd',
                'engine','engine_size','vehicle_engine',
                'transmission','vehicle_transmission',
                'drive','drive_type','vehicle_drive',
                'seats','vehicle_seats',
                'year','vehicle_year',
                'make','vehicle_make','model','vehicle_model',
              ];
            
              $meta_text_parts = [];
              foreach($meta_keys as $k){
                $v = get_post_meta($post_id, $k, true);
                if(is_array($v)) $v = implode(' ', $v);
                $v = $this->clean_text($v);
                if($v !== '') $meta_text_parts[] = "{$k}: {$v}";
              }
            
              $meta_text = implode(' | ', $meta_text_parts);
            
              // categories/tags
              $terms = wp_get_post_terms($post_id, ['category','post_tag'], ['fields'=>'names']);
              $terms_text = !is_wp_error($terms) && !empty($terms) ? implode(', ', $terms) : '';
            
              $doc = trim($title . "\n" . $meta_text . "\n" . $terms_text . "\n" . $content_text);
              return $doc;
            }
            
            private function avc_answer_from_document($question, $doc){
              $q = strtolower($this->clean_text($question));
              if($q === '' || $doc === '') return '';
            
              // basic stopwords (you can expand)
              $stop = ['what','is','the','a','an','and','or','to','for','of','in','on','with','about','please','tell','me'];
              $words = preg_split('/\s+/', $q);
              $keywords = [];
              foreach($words as $w){
                $w = preg_replace('/[^a-z0-9]+/i','', $w);
                if($w === '' || strlen($w) < 3) continue;
                if(in_array($w, $stop, true)) continue;
                $keywords[] = $w;
              }
              $keywords = array_values(array_unique($keywords));
              if(empty($keywords)) return '';
            
              // split doc into sentences
              $text = $this->clean_text($doc);
              $sentences = preg_split('/(?<=[\.\!\?])\s+/', $text);
              if(!$sentences) return '';
            
              $scored = [];
              foreach($sentences as $s){
                $ls = strtolower($s);
                $score = 0;
                foreach($keywords as $k){
                  if(strpos($ls, $k) !== false) $score++;
                }
                if($score > 0){
                  $scored[] = ['s'=>$s,'score'=>$score];
                }
              }
            
              if(empty($scored)) return '';
            
              usort($scored, fn($a,$b) => $b['score'] <=> $a['score']);
            
              // take top 3 distinct sentences
              $out = [];
              foreach($scored as $row){
                $s = trim($row['s']);
                if($s === '') continue;
                $out[] = $s;
                if(count($out) >= 3) break;
              }
            
              return implode("\n", $out);
            }

  public function assets() {
    if (!is_singular()) return;

    $css_path = plugin_dir_path(__FILE__) . 'assets/avc.css';
    $js_path  = plugin_dir_path(__FILE__) . 'assets/avc.js';

    $css_ver  = file_exists($css_path) ? filemtime($css_path) : '1.0.0';
    $js_ver   = file_exists($js_path) ? filemtime($js_path) : '1.0.0';

    wp_register_style('avc-style', plugin_dir_url(__FILE__) . 'assets/avc.css', [], $css_ver);
    wp_register_script('avc-script', plugin_dir_url(__FILE__) . 'assets/avc.js', ['jquery'], $js_ver, true);
   

    wp_enqueue_style('avc-style');
    wp_enqueue_script('avc-script');

    wp_localize_script('avc-script', 'AVC', [
      'ajax_url' => admin_url('admin-ajax.php'),
      'nonce'    => wp_create_nonce(self::NONCE_ACTION),
      'whatsapp_link' => esc_url_raw($this->opt('avc_whatsapp_link', 'https://wa.me/971563552376')),
      'sales_phone'   => $this->opt('avc_sales_phone', '+971563552376'),
      'agent_name'    => $this->opt('avc_agent_name', 'Ali'),
      'strings'  => [
        'about_user'    => 'Tell me about this vehicle',
        'about_error'   => 'Sorry, vehicle details are not available on this page.',
        'server_error'  => 'Server error. Please try again.',
        'phone_prompt'  => 'Please type your phone number (with country code), then press Send.',
        'phone_invalid' => 'Please enter a valid phone number.',
        'lead_thanks'   => 'Thank you! Our agent will call you shortly.',
      ],
    ]);
  }

  private function opt($key, $default='') {
    $val = get_option($key, $default);
    if (is_string($val)) return trim($val);
    return $val;
  }

  public function register_settings() {
    register_setting('avc_settings', 'avc_sales_phone', ['type'=>'string','sanitize_callback'=>'sanitize_text_field']);
    register_setting('avc_settings', 'avc_whatsapp_link', ['type'=>'string','sanitize_callback'=>'esc_url_raw']);
    register_setting('avc_settings', 'avc_agent_name', ['type'=>'string','sanitize_callback'=>'sanitize_text_field']);
    register_setting('avc_settings', 'avc_notify_email', ['type'=>'string','sanitize_callback'=>'sanitize_email']);
    register_setting('avc_settings', 'avc_enable_callback', ['type'=>'string','sanitize_callback'=>'sanitize_text_field']);
    register_setting('avc_settings', 'avc_auto_inject', ['type'=>'string','sanitize_callback'=>'sanitize_text_field']);
    register_setting('avc_settings', 'avc_post_types', ['type'=>'string','sanitize_callback'=>'sanitize_text_field']);
    register_setting('avc_settings', 'avc_google_sheet_webhook', ['type'=>'string','sanitize_callback'=>'esc_url_raw']);

    add_settings_section('avc_main', 'Widget Settings', function(){
      echo '<p>Configure the widget, contact CTA, and (optional) Google Sheet webhook.</p>';
    }, 'avc_settings');

    $this->add_field('avc_sales_phone', 'Sales Phone (CTA)', '+971563552376');
    $this->add_field('avc_whatsapp_link', 'WhatsApp Link (optional)', 'https://wa.me/971563552376');
    $this->add_field('avc_agent_name', 'Agent Name', 'Ali');
    $this->add_field('avc_notify_email', 'Notify Email (Leads)', get_option('admin_email'));
    $this->add_field('avc_google_sheet_webhook', 'Google Sheet Webhook (optional)', 'https://script.google.com/macros/s/XXXXX/exec');
    $this->add_field_checkbox('avc_enable_callback', 'Enable "Request Call Back" Button', '1');
    $this->add_field_checkbox('avc_auto_inject', 'Auto Inject Widget on Single Pages', '1');
    $this->add_field('avc_post_types', 'Post Types (comma-separated)', 'vehicle,cars,car,product,post');
  }

  private function add_field($key, $label, $placeholder='') {
    add_settings_field($key, $label, function() use ($key, $placeholder){
      $val = esc_attr($this->opt($key, ''));
      $ph  = esc_attr($placeholder);
      echo "<input type='text' name='{$key}' value='{$val}' placeholder='{$ph}' class='regular-text' />";
    }, 'avc_settings', 'avc_main');
  }

  private function add_field_checkbox($key, $label, $checkedValue='1') {
    add_settings_field($key, $label, function() use ($key, $checkedValue){
      $val = $this->opt($key, '1');
      $checked = ($val === $checkedValue) ? 'checked' : '';
      echo "<label><input type='checkbox' name='{$key}' value='{$checkedValue}' {$checked} /> Enable</label>";
    }, 'avc_settings', 'avc_main');
  }

  public function settings_menu() {
    add_options_page('Alkady Vehicle Chat', 'Vehicle Chat', 'manage_options', 'avc-settings', [$this, 'settings_page']);
  }

  public function settings_page() {
    if (!current_user_can('manage_options')) return;
    echo '<div class="wrap"><h1>Alkady Vehicle Chat</h1>';
    echo '<form method="post" action="options.php">';
    settings_fields('avc_settings');
    do_settings_sections('avc_settings');
    submit_button('Save Changes');
    echo '</form></div>';
  }

  public function shortcode_widget($atts=[]) {
    if (!is_singular()) return '';
    return $this->widget_html(get_the_ID());
  }

  public function maybe_auto_inject_widget() {
    if (!is_singular()) return;
    if ($this->opt('avc_auto_inject', '1') !== '1') return;

    $allowed = array_filter(array_map('trim', explode(',', $this->opt('avc_post_types', 'vehicle,cars,car,product,post'))));
    if (!in_array(get_post_type(), $allowed, true)) return;

    echo $this->widget_html(get_the_ID());
  }

  private function widget_html($post_id) {
    $agent = esc_html($this->opt('avc_agent_name', 'Ali'));
    $enable_cb = ($this->opt('avc_enable_callback', '1') === '1');
    $wa = esc_url($this->opt('avc_whatsapp_link', 'https://wa.me/971563552376'));

    ob_start(); ?>
      <div class="avc-widget" data-post-id="<?php echo esc_attr($post_id); ?>" data-wa="<?php echo esc_attr($wa); ?>">
        <button class="avc-fab" type="button">Ask From Us</button>

        <div class="avc-panel" role="dialog" aria-label="Vehicle chat">
          <div class="avc-header">
            <div class="avc-avatar" aria-hidden="true"></div>
            <div class="avc-headtxt">
              <div class="avc-title">Hello, I’m <?php echo $agent; ?></div>
              <div class="avc-subtitle">How can I help?</div>
            </div>
            <button class="avc-close" type="button" aria-label="Close">×</button>
          </div>

          <div class="avc-body">
            <div class="avc-messages" aria-live="polite"></div>

            <div class="avc-buttons">
              <button class="avc-btn primary" data-action="about_vehicle">About this vehicle</button>
              <button class="avc-btn" data-action="whatsapp">Get Details On <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" class="bi bi-whatsapp" viewBox="0 0 16 16">
  <path d="M13.601 2.326A7.85 7.85 0 0 0 7.994 0C3.627 0 .068 3.558.064 7.926c0 1.399.366 2.76 1.057 3.965L0 16l4.204-1.102a7.9 7.9 0 0 0 3.79.965h.004c4.368 0 7.926-3.558 7.93-7.93A7.9 7.9 0 0 0 13.6 2.326zM7.994 14.521a6.6 6.6 0 0 1-3.356-.92l-.24-.144-2.494.654.666-2.433-.156-.251a6.56 6.56 0 0 1-1.007-3.505c0-3.626 2.957-6.584 6.591-6.584a6.56 6.56 0 0 1 4.66 1.931 6.56 6.56 0 0 1 1.928 4.66c-.004 3.639-2.961 6.592-6.592 6.592m3.615-4.934c-.197-.099-1.17-.578-1.353-.646-.182-.065-.315-.099-.445.099-.133.197-.513.646-.627.775-.114.133-.232.148-.43.05-.197-.1-.836-.308-1.592-.985-.59-.525-.985-1.175-1.103-1.372-.114-.198-.011-.304.088-.403.087-.088.197-.232.296-.346.1-.114.133-.198.198-.33.065-.134.034-.248-.015-.347-.05-.099-.445-1.076-.612-1.47-.16-.389-.323-.335-.445-.34-.114-.007-.247-.007-.38-.007a.73.73 0 0 0-.529.247c-.182.198-.691.677-.691 1.654s.71 1.916.81 2.049c.098.133 1.394 2.132 3.383 2.992.47.205.84.326 1.129.418.475.152.904.129 1.246.08.38-.058 1.171-.48 1.338-.943.164-.464.164-.86.114-.943-.049-.084-.182-.133-.38-.232"/>
</svg></i></button>
        
              <button class="avc-btn" data-action="callback">Request Call Back</button>

            </div>

            <div class="avc-input">
              <input type="text" class="avc-text" placeholder="Type here..." />
              <button class="avc-send" type="button" aria-label="Send">➤</button>
            </div>
          </div>

          <div class="avc-call-overlay" aria-hidden="true">
            <div class="avc-call-card">
              <div class="avc-call-title">Need help? I’m available 24/7</div>
              <div class="avc-call-sub">Enter your phone number to get started</div>
              <input type="text" class="avc-call-phone" placeholder="+9715XXXXXXXX" />
              <button type="button" class="avc-call-start">Call</button>
              <button type="button" class="avc-call-cancel">Cancel</button>
            </div>
          </div>

          <div class="avc-connecting" aria-hidden="true">
            <div class="avc-connecting-card">
              <div class="avc-connecting-title">Your request is being sent. Please wait…</div>
              <div class="avc-connecting-dots"><span></span><span></span><span></span></div>
            </div>
          </div>
        </div>
      </div>
    <?php
    return ob_get_clean();
  }

  // ---------- TEXT HELPERS ----------

  private function clean_text_lines($html){
    $html = (string)$html;
    $html = str_replace(["<br>","<br/>","<br />","</p>","</li>"], "\n", $html);
    $txt = wp_strip_all_tags($html);
    $txt = html_entity_decode($txt, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $txt = preg_replace('/[✅✔✓•]+/u', ' ', $txt);
    $txt = preg_replace("/\r/", "\n", $txt);
    $txt = preg_replace("/\n{2,}/", "\n", $txt);
    $txt = preg_replace('/[ \t]+/', ' ', $txt);
    return trim($txt);
  }

  private function clean_one_line($txt){
    $txt = $this->clean_text_lines($txt);
    $txt = preg_replace('/\s+/', ' ', $txt);
    return trim($txt);
  }

  private function get_meta($post_id, $key) {
    if (function_exists('get_field')) {
      $val = get_field($key, $post_id);
      if (!empty($val) || $val === "0") return $val;
    }
    return get_post_meta($post_id, $key, true);
  }

  private function best_value($post_id, $keys) {
    foreach ($keys as $k) {
      $v = $this->get_meta($post_id, $k);
      if (is_array($v)) $v = implode(', ', array_filter(array_map('trim', $v)));
      if (!empty($v) || $v === "0") return $this->clean_one_line($v);
    }
    return '';
  }

  private function find_label_value($text_lines, $labels){
    $t = "\n" . $text_lines . "\n";
    foreach ($labels as $label){
      $label = preg_quote($label, '/');
      if (preg_match('/\n\s*' . $label . '\s*:\s*([^\n]{1,80})/i', $t, $m)) {
        return $this->clean_one_line($m[1]);
      }
    }
    return '';
  }

  private function normalize_engine($raw, $fallback_text){
    $raw = $this->clean_one_line($raw);
    if ($raw) {
      if (preg_match('/\b\d(?:\.\d)?\s?L\b/i', $raw, $m)) return strtoupper(str_replace(' ', '', $m[0]));
      return $raw;
    }
    if (preg_match('/\b\d(?:\.\d)?\s?L\b/i', $fallback_text, $m)) return strtoupper(str_replace(' ', '', $m[0]));
    if (preg_match('/\b\d{3,4}\s?cc\b/i', $fallback_text, $m)) return strtoupper(str_replace(' ', '', $m[0]));
    return '';
  }

  private function normalize_drive($raw, $fallback_text){
    $raw = strtoupper($this->clean_one_line($raw));
    $t = strtoupper($fallback_text);
    $v = $raw ?: $t;
    if (strpos($v, '4WD') !== false || strpos($v, 'AWD') !== false) return '4WD/AWD';
    if (strpos($v, 'FWD') !== false) return 'FWD';
    if (strpos($v, 'RWD') !== false) return 'RWD';
    return $raw;
  }

  private function normalize_trans($raw, $fallback_text){
    $raw = $this->clean_one_line($raw);
    if ($raw) {
      if (stripos($raw, 'auto') !== false) return 'Automatic';
      if (stripos($raw, 'manual') !== false) return 'Manual';
      return $raw;
    }
    if (preg_match('/\bautomatic\b/i', $fallback_text)) return 'Automatic';
    if (preg_match('/\bmanual\b/i', $fallback_text)) return 'Manual';
    return '';
  }

  private function normalize_seats($raw, $fallback_text){
    $raw = $this->clean_one_line($raw);
    if ($raw && preg_match('/\d+/', $raw, $m)) return $m[0];
    if (preg_match('/\b(\d+)\s*(seats|seater)\b/i', $fallback_text, $m)) return $m[1];
    return '';
  }

  private function normalize_year($raw, $title){
    $raw = $this->clean_one_line($raw);
    if ($raw && preg_match('/\b(19\d{2}|20\d{2})\b/', $raw, $m)) return $m[1];
    if (preg_match('/\b(19\d{2}|20\d{2})\b/', $title, $m)) return $m[1];
    return '';
  }

  private function build_summary($post_id) {
    $make  = $this->best_value($post_id, ['make', 'vehicle_make']);
    $model = $this->best_value($post_id, ['model', 'vehicle_model']);
    $year_raw  = $this->best_value($post_id, ['year', 'vehicle_year']);
    $price = $this->best_value($post_id, ['price', 'vehicle_price', 'price_usd', 'price_aed']);

    $engine_raw= $this->best_value($post_id, ['engine_size', 'engine', 'vehicle_engine', 'vehicle_engine_size']);
    $trans_raw = $this->best_value($post_id, ['transmission', 'vehicle_transmission']);
    $drive_raw = $this->best_value($post_id, ['drive_type', 'drive', 'vehicle_drive']);
    $seats_raw = $this->best_value($post_id, ['seats', 'vehicle_seats']);

    $post = get_post($post_id);
    $content_html = $post ? $post->post_content : '';
    $content_lines = $this->clean_text_lines(apply_filters('the_content', $content_html));
    $title = get_the_title($post_id);

    // fallback from page labels (if meta empty)
    if (!$engine_raw) $engine_raw = $this->find_label_value($content_lines, ['Engine Size','Engine','Engine Type','Displacement']);
    if (!$trans_raw)  $trans_raw  = $this->find_label_value($content_lines, ['Transmission']);
    if (!$drive_raw)  $drive_raw  = $this->find_label_value($content_lines, ['Drive Type','Drivetrain']);
    if (!$seats_raw)  $seats_raw  = $this->find_label_value($content_lines, ['Seats','Seating Capacity']);
    if (!$year_raw)   $year_raw   = $this->find_label_value($content_lines, ['Year']);

    $year   = $this->normalize_year($year_raw, $title);
    $engine = $this->normalize_engine($engine_raw, $content_lines);
    $trans  = $this->normalize_trans($trans_raw, $content_lines);
    $drive  = $this->normalize_drive($drive_raw, $content_lines);
    $seats  = $this->normalize_seats($seats_raw, $content_lines);

        $carName = trim(implode(' ', array_filter([$make, $model, $year])));
        
        // fallback to post title if make/model missing
        if (mb_strlen($carName) < 6) {
            $carName = get_the_title($post_id);
        }


    $lines = [];
    $lines[] = "Here are the details for:<br><strong>{$carName}</strong>";
    if ($price) $lines[] = "<strong>Price:</strong> {$price}";

    $specs = [];
    if ($engine) $specs[] = "Engine: {$engine}";
    if ($trans)  $specs[] = "Transmission: {$trans}";
    if ($drive)  $specs[] = "Drive Type: {$drive}";
    if ($seats)  $specs[] = "Seats: {$seats}";
    if ($year)   $specs[] = "Year: {$year}";

    if (!empty($specs)) {
      $lines[] = "<strong>Specification:</strong><br>" . implode('<br>', $specs);
    }

    $phone = $this->opt('avc_sales_phone', '+971563552376');
    if ($phone) $lines[] = "For more information, Call or WhatsApp:<strong> {$phone}</strong>";


    return implode('<br><br>', array_filter($lines));
  }

  private function post_to_webhook($url, $payload){
    if (!$url) return;
    wp_remote_post($url, [
      'timeout' => 12,
      'headers' => ['Content-Type' => 'application/json'],
      'body'    => wp_json_encode($payload),
    ]);
  }

  public function ajax_vehicle_summary() {
    check_ajax_referer(self::NONCE_ACTION, 'nonce');
    $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
    if (!$post_id) wp_send_json_error(['message'=>'Invalid post.']);
    wp_send_json_success(['summary' => $this->build_summary($post_id)]);
  }

  public function ajax_save_lead() {
    check_ajax_referer(self::NONCE_ACTION, 'nonce');

    $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
    $phone   = isset($_POST['phone']) ? sanitize_text_field($_POST['phone']) : '';
    $chat    = isset($_POST['chat_note']) ? (string)$_POST['chat_note'] : '';

    if (!$post_id || strlen($phone) < 7) wp_send_json_error(['message' => 'Invalid phone number.']);

    $vehicle = get_the_title($post_id);
    $url     = get_permalink($post_id);

    global $wpdb;
    $table = $wpdb->prefix . 'avc_leads';
    $wpdb->insert($table, [
      'post_id' => $post_id,
      'vehicle' => $vehicle,
      'url' => $url,
      'phone' => $phone,
      'chat_note' => wp_strip_all_tags($chat),
      'created_at' => current_time('mysql'),
    ]);

    $notify = $this->opt('avc_notify_email', get_option('admin_email'));
    $body   = "Lead\n\nVehicle: {$vehicle}\nPhone: {$phone}\nLink: {$url}\n\nNote:\n" . wp_strip_all_tags($chat);
    if ($notify) wp_mail($notify, "Lead: {$vehicle}", $body);

    $webhook = $this->opt('avc_google_sheet_webhook', '');
    if ($webhook) {
      $this->post_to_webhook($webhook, [
        'date'   => current_time('mysql'),
        'vehicle'=> $vehicle,
        'url'    => $url,
        'phone'  => $phone,
        'note'   => wp_strip_all_tags($chat),
      ]);
    }

    wp_send_json_success(['message' => $this->opt('avc_lead_thanks', 'Thank you! Our agent will call you shortly.') ?: 'Thank you! Our agent will call you shortly.']);
  }

                                 public function ajax_vehicle_qa() {
                check_ajax_referer(self::NONCE_ACTION, 'nonce');
            
                $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
                $q = isset($_POST['q']) ? strtolower(trim((string)$_POST['q'])) : '';
            
                if (!$post_id) wp_send_json_error(['message' => 'Invalid post.']);
            
                // 1. Get Title and Raw Content
                $title = get_the_title($post_id);
                $post = get_post($post_id);
                
                // Pure page ki text extraction (Elementor aur Vehica widgets ko process karne ke baad)
                $full_html = apply_filters('the_content', $post->post_content);
                $clean_text = $this->clean_text_lines($full_html);
                
                // 2. High-Detail Data Scraping Logic
                // Price Extraction (Vehica Specific + Pattern Matching)
                $price = get_post_meta($post_id, 'vehica_price', true) ?: get_post_meta($post_id, 'price', true);
                if (!$price) {
                    // Pure text scan for AED/USD patterns
                    if (preg_match('/(?:AED|USD|\$)\s?([\d,]{4,})/i', $clean_text, $m)) {
                        $price = $m[0];
                    }
                }
            
                // Spec Extraction (Color, Transmission, Engine)
                $engine = $this->find_label_value($clean_text, ['Engine', 'Motor', 'Displacement', 'Engine Size']);
                $color  = $this->find_label_value($clean_text, ['Color', 'Exterior', 'Exterior Color']);
                $trans  = $this->find_label_value($clean_text, ['Transmission', 'Gearbox']);
                $year   = $this->normalize_year(get_post_meta($post_id, 'vehica_attribute_year', true), $title);
            
                // 3. AI-Style Decision Making
                $ans = '';
            
                // A. Price related questions
                if (preg_match('/(price|cost|how much|amount|aed|usd)/i', $q)) {
                    if ($price) {
                        $ans = "The **price** for this **$title** is **$price**. We can also discuss a special discount if you visit our showroom!";
                    } else {
                        $ans = "I couldn't find the exact price listed on this page, but I can get a quick quote from our sales team. Would you like me to 'Request Call Back' for you?";
                    }
                }
                // B. Engine & Specs related
                elseif (preg_match('/(engine|v6|v8|cc|hp|power|cylinder)/i', $q)) {
                    if ($engine) {
                        $ans = "This vehicle comes with a **$engine** engine. It's built for great performance!";
                    } else {
                        $ans = "This **$title** has a powerful engine configuration. You can find the exact displacement in the 'Specifications' table above.";
                    }
                }
                // C. Color & Looks
                elseif (preg_match('/(color|paint|exterior|interior)/i', $q)) {
                    $ans = $color ? "The exterior color is **$color**. It looks stunning in person!" : "The color details are shown in the gallery. Most of our $title models come in premium shades.";
                }
                // D. General "Tell me more" or unknown questions
                else {
                    // Deep document search (Scrapes every sentence on the page)
                    $doc_ans = $this->avc_answer_from_document($q, $clean_text);
                    
                    if ($doc_ans) {
                        $ans = $doc_ans;
                    } else {
                        // Intelligent Fallback
                        $ans = "I am Ali, your vehicle assistant. I can give you details about the **price, engine, or features** of this **$title**. What exactly are you looking for?";
                    }
                }
            
                // Final response send karne se pehle sanitize karein
                wp_send_json_success(['answer' => $ans]);
            }
}

register_activation_hook(__FILE__, ['Alkady_Vehicle_Chat', 'activate']);
new Alkady_Vehicle_Chat();
