<?php
if (!defined('ABSPATH')) {
    exit;
}

class WC_Chatbot_Ajax_Handler {
    
    private $memory_cache = array();
    
    public function __construct() {
        add_action('wp_ajax_wc_chatbot_send_message', array($this, 'handle_send_message'));
        add_action('wp_ajax_nopriv_wc_chatbot_send_message', array($this, 'handle_send_message'));
        add_action('wp_ajax_wc_chatbot_start_session', array($this, 'handle_start_session'));
        add_action('wp_ajax_nopriv_wc_chatbot_start_session', array($this, 'handle_start_session'));
    }
    
    public function handle_start_session() {
        try {
            if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'wc_chatbot_nonce')) {
                wp_send_json_error('Security check failed');
                return;
            }
            
            $session_id = 'chat_' . uniqid() . '_' . time();
            $user_ip = $this->get_user_ip();
            $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
            
            if (class_exists('WC_Chatbot_Database')) {
                WC_Chatbot_Database::create_chat_session($session_id, $user_ip, $user_agent);
            }
            
            wp_send_json_success(array(
                'session_id' => $session_id,
                'timestamp' => time()
            ));
            
        } catch (Exception $e) {
            error_log('WC Chatbot: Session start error - ' . $e->getMessage());
            wp_send_json_error('خطا در شروع جلسه چت');
        }
    }
    
    public function handle_send_message() {
        try {
            if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'wc_chatbot_nonce')) {
                wp_send_json_error('Security check failed');
                return;
            }
            
            $message = sanitize_textarea_field($_POST['message'] ?? '');
            $session_id = sanitize_text_field($_POST['session_id'] ?? '');
            
            if (empty($message) || empty($session_id)) {
                wp_send_json_error('پیام یا شناسه جلسه خالی است');
                return;
            }
            
            // Validate message
            if (!$this->validate_message($message, $session_id)) {
                return;
            }
            
            // Store user message
            $this->store_message($session_id, $message, 'user');
            
            if (class_exists('WC_Chatbot_Database')) {
                WC_Chatbot_Database::add_chat_message($session_id, $message, '', 'user');
            }
            
            // Check for positional reference
            $positional_response = $this->check_positional_reference($session_id, $message);
            if ($positional_response) {
                $this->store_message($session_id, $positional_response, 'bot');
                
                wp_send_json_success(array(
                    'response' => $positional_response,
                    'timestamp' => time()
                ));
                return;
            }
            
            // Get AI response
            $start_time = microtime(true);
            $response = $this->get_ai_response($message, $session_id);
            $response_time = microtime(true) - $start_time;
            
            if ($response && !$this->is_error_response($response)) {
                $clean_response = $this->clean_response($response);
                
                $this->store_message($session_id, $clean_response, 'bot');
                
                if (class_exists('WC_Chatbot_Database')) {
                    WC_Chatbot_Database::add_chat_message($session_id, '', $clean_response, 'bot', $response_time);
                }
                
                wp_send_json_success(array(
                    'response' => $clean_response,
                    'response_time' => round($response_time, 2),
                    'timestamp' => time()
                ));
            } else {
                wp_send_json_error($this->get_friendly_error($response));
            }
            
        } catch (Exception $e) {
            error_log('WC Chatbot: Send message error - ' . $e->getMessage());
            wp_send_json_error('خطای داخلی در پردازش پیام');
        }
    }
    
    private function store_message($session_id, $content, $type) {
        if (!isset($this->memory_cache[$session_id])) {
            $this->memory_cache[$session_id] = array(
                'messages' => array(),
                'last_products' => array(),
                'last_update' => time()
            );
        }
        
        $memory = &$this->memory_cache[$session_id];
        
        $message_data = array(
            'type' => $type,
            'content' => $content,
            'timestamp' => time()
        );
        
        // Extract products from bot responses
        if ($type === 'bot') {
            $products = $this->extract_products($content);
            if (!empty($products)) {
                $memory['last_products'] = $products;
            }
        }
        
        $memory['messages'][] = $message_data;
        
        // Keep last 20 messages
        if (count($memory['messages']) > 20) {
            $memory['messages'] = array_slice($memory['messages'], -20);
        }
        
        $memory['last_update'] = time();
        
        // Save to transient for persistence
        set_transient('wc_chatbot_memory_' . $session_id, $memory, 7200);
    }
    
    private function check_positional_reference($session_id, $message) {
        $message_lower = mb_strtolower($message);
        
        // Check for positional keywords
        $positions = array(
            'اول' => 1, 'یکم' => 1,
            'دوم' => 2, 'دومی' => 2,
            'سوم' => 3, 'سومی' => 3,
            'چهارم' => 4, 'چهارمی' => 4,
            'پنجم' => 5, 'پنجمی' => 5,
            'آخر' => -1, 'آخری' => -1
        );
        
        $detected_position = null;
        foreach ($positions as $word => $position) {
            if (strpos($message_lower, $word) !== false) {
                $detected_position = $position;
                break;
            }
        }
        
        if ($detected_position === null) {
            return false;
        }
        
        // Load memory if not exists
        if (!isset($this->memory_cache[$session_id])) {
            $cached_memory = get_transient('wc_chatbot_memory_' . $session_id);
            if ($cached_memory) {
                $this->memory_cache[$session_id] = $cached_memory;
            } else {
                return false;
            }
        }
        
        $memory = $this->memory_cache[$session_id];
        $last_products = $memory['last_products'] ?? array();
        
        if (empty($last_products)) {
            return false;
        }
        
        $target_product = null;
        if ($detected_position === -1) {
            $target_product = end($last_products);
        } elseif ($detected_position > 0 && isset($last_products[$detected_position - 1])) {
            $target_product = $last_products[$detected_position - 1];
        }
        
        if (!$target_product) {
            return 'متاسفانه نتوانستم محصول مورد نظر شما را شناسایی کنم.';
        }
        
        return $this->generate_position_response($target_product, $message, $detected_position);
    }
    
    private function extract_products($content) {
        $products = array();
        
        // Extract numbered products
        if (preg_match_all('/(\d+)[\.\-\s]*([^\n\d]+?)(?=\d+[\.\-]|$)/u', $content, $matches)) {
            foreach ($matches[2] as $index => $product_text) {
                $products[] = trim($product_text);
            }
        }
        
        return $products;
    }
    
    private function generate_position_response($product, $message, $position) {
        $position_text = $this->get_position_text($position);
        $intent = $this->detect_intent($message);
        
        switch ($intent) {
            case 'price':
                return "قیمت {$product} ({$position_text}) را برای شما بررسی می‌کنم...";
            case 'details':
                return "مشخصات {$product} ({$position_text}): " . $this->get_product_info($product);
            case 'availability':
                return "موجودی {$product} ({$position_text}) را چک می‌کنم...";
            case 'purchase':
                return "برای خرید {$product} ({$position_text}) راهنمایی‌تان می‌کنم...";
            default:
                return "درباره {$product} ({$position_text}) چه اطلاعات خاصی می‌خواهید؟";
        }
    }
    
    private function get_position_text($position) {
        $texts = array(
            1 => 'اولی', 2 => 'دومی', 3 => 'سومی', 
            4 => 'چهارمی', 5 => 'پنجمی', -1 => 'آخری'
        );
        return $texts[$position] ?? 'مورد ' . $position;
    }
    
    private function detect_intent($message) {
        $message = mb_strtolower($message);
        
        if (preg_match('/\b(قیمت|چقدر|چند|هزینه)\b/', $message)) return 'price';
        if (preg_match('/\b(موجود|موجودی|stock)\b/', $message)) return 'availability';
        if (preg_match('/\b(مشخصات|ویژگی|جزئیات)\b/', $message)) return 'details';
        if (preg_match('/\b(خرید|سفارش|کارت)\b/', $message)) return 'purchase';
        
        return 'general';
    }
    
    private function get_product_info($product_name) {
        if (!class_exists('WC_Chatbot_Database')) {
            return 'اطلاعات بیشتری در دسترس نیست.';
        }
        
        try {
            $knowledge_items = WC_Chatbot_Database::get_knowledge_base();
            foreach ($knowledge_items as $item) {
                if (stripos($item->name, $product_name) !== false) {
                    $desc = strip_tags($item->description);
                    return strlen($desc) > 100 ? substr($desc, 0, 100) . '...' : $desc;
                }
            }
        } catch (Exception $e) {
            // Silent fail
        }
        
        return 'اطلاعات بیشتری در دسترس نیست.';
    }
    
    private function get_ai_response($message, $session_id) {
        $settings = get_option('wc_chatbot_settings', array());
        $api_key = $settings['api_key'] ?? '';
        
        if (empty($api_key)) {
            return 'کلید API تنظیم نشده است.';
        }
        
        try {
            $context = $this->prepare_context($session_id);
            $conversation_history = $this->get_conversation_history($session_id);
            $system_prompt = $this->create_system_prompt($context, $conversation_history);
            
            return $this->call_api($system_prompt, $message, $api_key);
            
        } catch (Exception $e) {
            error_log('WC Chatbot: AI error - ' . $e->getMessage());
            return 'خطای داخلی در دریافت پاسخ.';
        }
    }
    
    private function prepare_context($session_id) {
        if (!class_exists('WC_Chatbot_Database')) {
            return '';
        }
        
        try {
            $knowledge_items = WC_Chatbot_Database::get_knowledge_base();
            $context = '';
            $count = 0;
            
            foreach (array_slice($knowledge_items, 0, 8) as $item) {
                $count++;
                $context .= "\n{$count}. {$item->name}";
                if (!empty($item->description)) {
                    $desc = strip_tags($item->description);
                    $desc = strlen($desc) > 150 ? substr($desc, 0, 150) . '...' : $desc;
                    $context .= " - {$desc}";
                }
                if (!empty($item->link)) {
                    $context .= " ({$item->link})";
                }
            }
            
            return $context;
            
        } catch (Exception $e) {
            return '';
        }
    }
    
    private function get_conversation_history($session_id) {
        if (!isset($this->memory_cache[$session_id])) {
            $cached_memory = get_transient('wc_chatbot_memory_' . $session_id);
            if ($cached_memory) {
                $this->memory_cache[$session_id] = $cached_memory;
            } else {
                return '';
            }
        }
        
        $memory = $this->memory_cache[$session_id];
        $conversation = '';
        
        // Get last 10 messages
        $recent_messages = array_slice($memory['messages'], -10);
        
        foreach ($recent_messages as $msg) {
            $clean_content = substr($msg['content'], 0, 300);
            if ($msg['type'] === 'user') {
                $conversation .= "مشتری: {$clean_content}\n";
            } else {
                $conversation .= "دستیار: {$clean_content}\n";
            }
        }
        
        return $conversation;
    }
    
    private function create_system_prompt($context, $conversation_history) {
        $site_name = get_bloginfo('name');
        $settings = get_option('wc_chatbot_settings', array());
        $custom_prompt = $settings['custom_prompt'] ?? '';
        
        $tasks = !empty($custom_prompt) ? $custom_prompt : 
            'پاسخگویی دقیق به سوالات مشتریان و کمک در انتخاب و خرید محصولات';
        
        $prompt = "شما دستیار فروش هوشمند فروشگاه {$site_name} هستید.

وظیفه شما: {$tasks}

قوانین مهم:
- همیشه به زبان فارسی پاسخ دهید
- پاسخ‌های کوتاه و مفید ارائه دهید (حداکثر 100 کلمه)
- هنگام معرفی چند محصول، حتماً شماره‌گذاری کنید
- هیچ کد HTML یا تگ استفاده نکنید
- لیست‌ها را در یک خط با • جدا کنید
- لینک‌ها را به صورت متن ساده ارائه دهید

اطلاعات محصولات:
{$context}

تاریخچه مکالمه:
{$conversation_history}

نکته: از تاریخچه مکالمه استفاده کنید و وقتی کاربر به \"اول\"، \"دوم\" اشاره می‌کند، دقیقاً به همان محصولی که در همان موقعیت ذکر کردید ارجاع دهید.";
        
        return $prompt;
    }
    
    private function call_api($system_prompt, $message, $api_key) {
        $api_url = 'https://api.x.ai/v1/chat/completions';
        
        $headers = array(
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer ' . $api_key,
            'User-Agent' => 'WooCommerce-Chatbot/1.1'
        );
        
        $body = array(
            'messages' => array(
                array('role' => 'system', 'content' => $system_prompt),
                array('role' => 'user', 'content' => $message)
            ),
            'model' => 'grok-2-latest',
            'stream' => false,
            'temperature' => 0.7,
            'max_tokens' => 300
        );
        
        $response = wp_remote_post($api_url, array(
            'headers' => $headers,
            'body' => json_encode($body),
            'timeout' => 25,
            'sslverify' => true
        ));
        
        if (is_wp_error($response)) {
            return 'خطا در ارتباط با سرویس: ' . $response->get_error_message();
        }
        
        $response_code = wp_remote_retrieve_response_code($response);
        $response_body = wp_remote_retrieve_body($response);
        
        if ($response_code !== 200) {
            return 'خطای سرویس (کد: ' . $response_code . ')';
        }
        
        $data = json_decode($response_body, true);
        
        if (!isset($data['choices'][0]['message']['content'])) {
            return 'پاسخ نامعتبر از سرویس';
        }
        
        return trim($data['choices'][0]['message']['content']);
    }
    
    private function clean_response($response) {
        // Remove HTML completely
        $response = strip_tags($response);
        
        // Remove HTML attributes
        $response = preg_replace('/\s*(target|rel|class|title|style)=["\'"][^"\']*["\']/i', '', $response);
        
        // Fix Persian characters
        $response = str_replace(array('ي', 'ك'), array('ی', 'ک'), $response);
        
        // Clean whitespace
        $response = preg_replace('/\s+/', ' ', $response);
        $response = preg_replace('/\n{3,}/', "\n\n", $response);
        
        return trim($response);
    }
    
    private function validate_message($message, $session_id) {
        $settings = get_option('wc_chatbot_settings', array());
        $max_length = intval($settings['max_message_length'] ?? 1000);
        
        if (strlen($message) > $max_length) {
            wp_send_json_error("پیام بیش از حد طولانی است");
            return false;
        }
        
        if ($this->is_rate_limited($session_id)) {
            wp_send_json_error('لطفا کمی صبر کنید');
            return false;
        }
        
        return true;
    }
    
    private function is_error_response($response) {
        return empty($response) || strpos($response, 'خطا') === 0;
    }
    
    private function get_friendly_error($error) {
        return 'متاسفانه در حال حاضر قادر به پاسخگویی نیستم. لطفا چند لحظه بعد تلاش کنید.';
    }
    
    private function is_rate_limited($session_id) {
        $transient_key = 'wc_chatbot_rate_' . $session_id;
        $requests = get_transient($transient_key) ?: 0;
        
        if ($requests >= 6) {
            return true;
        }
        
        set_transient($transient_key, $requests + 1, 60);
        return false;
    }
    
    private function get_user_ip() {
        return $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    }
}