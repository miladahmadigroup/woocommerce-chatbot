<?php
if (!defined('ABSPATH')) {
    exit;
}

class WC_Chatbot_Ajax_Handler_Improved {
    
    private $memory_manager;
    
    public function __construct() {
        // Initialize memory manager
        require_once WC_CHATBOT_PLUGIN_PATH . 'includes/class-memory-manager.php';
        $this->memory_manager = new WC_Chatbot_Memory_Manager();
        
        add_action('wp_ajax_wc_chatbot_send_message', array($this, 'handle_send_message'));
        add_action('wp_ajax_nopriv_wc_chatbot_send_message', array($this, 'handle_send_message'));
        add_action('wp_ajax_wc_chatbot_start_session', array($this, 'handle_start_session'));
        add_action('wp_ajax_nopriv_wc_chatbot_start_session', array($this, 'handle_start_session'));
    }
    
    /**
     * Handle chat session start
     */
    public function handle_start_session() {
        try {
            if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'wc_chatbot_nonce')) {
                wp_send_json_error('Security check failed');
                return;
            }
            
            $session_id = 'chat_' . uniqid() . '_' . time();
            $user_ip = $this->get_user_ip();
            $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
            
            // Save in database
            if (class_exists('WC_Chatbot_Database')) {
                WC_Chatbot_Database::create_chat_session($session_id, $user_ip, $user_agent);
            }
            
            if (defined('WC_CHATBOT_DEBUG') && WC_CHATBOT_DEBUG) {
                error_log('WC Chatbot: Session created - ' . $session_id);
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
    
    /**
     * Handle message sending with enhanced memory
     */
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
            
            if (defined('WC_CHATBOT_DEBUG') && WC_CHATBOT_DEBUG) {
                error_log('WC Chatbot: Processing message - ' . substr($message, 0, 100));
            }
            
            // Validate message
            if (!$this->validate_message($message, $session_id)) {
                return;
            }
            
            // Store user message in enhanced memory
            $this->memory_manager->store_message($session_id, $message, 'user');
            
            // Save to database
            if (class_exists('WC_Chatbot_Database')) {
                WC_Chatbot_Database::add_chat_message($session_id, $message, '', 'user');
            }
            
            // Check if this is a positional reference
            $positional_response = $this->handle_positional_reference($session_id, $message);
            if ($positional_response) {
                wp_send_json_success(array(
                    'response' => $positional_response,
                    'timestamp' => time()
                ));
                return;
            }
            
            // Get AI response with enhanced context
            $start_time = microtime(true);
            $response = $this->get_enhanced_ai_response($message, $session_id);
            $response_time = microtime(true) - $start_time;
            
            if ($response && !$this->is_error_response($response)) {
                // Clean response
                $clean_response = $this->clean_ai_response($response);
                
                // Store bot response in memory
                $this->memory_manager->store_message($session_id, $clean_response, 'bot');
                
                // Save to database
                if (class_exists('WC_Chatbot_Database')) {
                    WC_Chatbot_Database::add_chat_message($session_id, '', $clean_response, 'bot', $response_time);
                }
                
                wp_send_json_success(array(
                    'response' => $clean_response,
                    'response_time' => round($response_time, 2),
                    'timestamp' => time()
                ));
            } else {
                error_log('WC Chatbot: AI Response Error - ' . $response);
                wp_send_json_error($this->get_user_friendly_error($response));
            }
            
        } catch (Exception $e) {
            error_log('WC Chatbot: Send message error - ' . $e->getMessage());
            wp_send_json_error('خطای داخلی در پردازش پیام');
        }
    }
    
    /**
     * Handle positional references (اول، دوم، سوم...)
     */
    private function handle_positional_reference($session_id, $message) {
        $message_lower = mb_strtolower($message);
        
        // Check for positional keywords
        $position_patterns = array(
            '/\b(اول|یکم|first)\b/' => 1,
            '/\b(دوم|دومی|second)\b/' => 2,
            '/\b(سوم|سومی|third)\b/' => 3,
            '/\b(چهارم|چهارمی|fourth)\b/' => 4,
            '/\b(پنجم|پنجمی|fifth)\b/' => 5,
            '/\b(آخر|آخری|last)\b/' => -1
        );
        
        $detected_position = null;
        foreach ($position_patterns as $pattern => $position) {
            if (preg_match($pattern, $message_lower)) {
                $detected_position = $position;
                break;
            }
        }
        
        if ($detected_position !== null) {
            $referenced_product = $this->memory_manager->resolve_positional_reference($session_id, $detected_position);
            
            if ($referenced_product) {
                // Generate contextual response based on user intent
                $intent = $this->detect_simple_intent($message);
                $response = $this->generate_positional_response($referenced_product, $intent, $detected_position);
                
                // Store this interaction
                $this->memory_manager->store_message($session_id, $response, 'bot');
                
                return $response;
            } else {
                return 'متاسفانه نتوانستم محصول مورد نظر شما را شناسایی کنم. لطفا نام محصول را مشخص کنید.';
            }
        }
        
        return false;
    }
    
    /**
     * Generate response for positional reference
     */
    private function generate_positional_response($product, $intent, $position) {
        $position_text = $this->get_position_text($position);
        $product_name = $product['text'] ?? $product['name'] ?? 'محصول';
        
        switch ($intent) {
            case 'price':
                return "قیمت {$product_name} ({$position_text}) را برای شما بررسی می‌کنم...";
                
            case 'details':
                return "جزئیات کامل {$product_name} ({$position_text}) را برای شما توضیح می‌دهم...";
                
            case 'availability':
                return "موجودی {$product_name} ({$position_text}) را برای شما چک می‌کنم...";
                
            case 'purchase':
                return "برای خرید {$product_name} ({$position_text}) راهنمایی‌تان می‌کنم...";
                
            default:
                return "اطلاعات {$product_name} ({$position_text}): این محصول در فهرست قبلی معرفی شده بود. چه اطلاعات خاصی درباره آن می‌خواهید؟";
        }
    }
    
    /**
     * Get position text in Persian
     */
    private function get_position_text($position) {
        $positions = array(
            1 => 'اولی',
            2 => 'دومی', 
            3 => 'سومی',
            4 => 'چهارمی',
            5 => 'پنجمی',
            -1 => 'آخری'
        );
        
        return $positions[$position] ?? 'مورد ' . $position;
    }
    
    /**
     * Detect simple intent from message
     */
    private function detect_simple_intent($message) {
        $message_lower = mb_strtolower($message);
        
        if (preg_match('/\b(قیمت|چقدر|چند|هزینه)\b/', $message_lower)) {
            return 'price';
        } elseif (preg_match('/\b(موجود|موجودی|stock|تموم|هست)\b/', $message_lower)) {
            return 'availability';
        } elseif (preg_match('/\b(مشخصات|ویژگی|جزئیات|اطلاعات)\b/', $message_lower)) {
            return 'details';
        } elseif (preg_match('/\b(خرید|سفارش|کارت|سبد)\b/', $message_lower)) {
            return 'purchase';
        }
        
        return 'general';
    }
    
    /**
     * Get enhanced AI response with better context
     */
    private function get_enhanced_ai_response($message, $session_id) {
        $settings = get_option('wc_chatbot_settings', array());
        $api_key = $settings['api_key'] ?? '';
        
        if (empty($api_key)) {
            return 'کلید API تنظیم نشده است.';
        }
        
        try {
            // Get memory context
            $memory_data = $this->memory_manager->get_conversation_memory($session_id);
            
            // Build context
            $context = $this->prepare_enhanced_context($message, $memory_data);
            
            // Create system prompt
            $system_prompt = $this->create_context_aware_prompt($context, $memory_data);
            
            // Call API
            return $this->call_grok_api($system_prompt, $message, $api_key);
            
        } catch (Exception $e) {
            error_log('WC Chatbot: Enhanced AI error - ' . $e->getMessage());
            return 'خطای داخلی در دریافت پاسخ.';
        }
    }
    
    /**
     * Prepare enhanced context
     */
    private function prepare_enhanced_context($message, $memory_data) {
        $context = array(
            'knowledge_base' => $this->get_relevant_knowledge($message),
            'user_context' => $memory_data['context'] ?? '',
            'conversation_history' => $memory_data['conversation'] ?? ''
        );
        
        return $context;
    }
    
    /**
     * Get relevant knowledge based on message
     */
    private function get_relevant_knowledge($message) {
        if (!class_exists('WC_Chatbot_Database')) {
            return '';
        }
        
        try {
            $knowledge_items = WC_Chatbot_Database::get_knowledge_base();
            $relevant_items = array();
            
            // Simple keyword matching
            $message_words = preg_split('/\s+/u', mb_strtolower($message));
            
            foreach ($knowledge_items as $item) {
                $item_text = mb_strtolower($item->name . ' ' . $item->description);
                $relevance = 0;
                
                foreach ($message_words as $word) {
                    if (strlen($word) > 2 && strpos($item_text, $word) !== false) {
                        $relevance++;
                    }
                }
                
                if ($relevance > 0) {
                    $item->relevance = $relevance;
                    $relevant_items[] = $item;
                }
            }
            
            // Sort by relevance
            usort($relevant_items, function($a, $b) {
                return ($b->relevance ?? 0) - ($a->relevance ?? 0);
            });
            
            // Build context string
            $context = '';
            $count = 0;
            foreach (array_slice($relevant_items, 0, 5) as $item) {
                $count++;
                $context .= "\n{$count}. {$item->name}";
                if (!empty($item->description)) {
                    $desc = strip_tags($item->description);
                    $desc = strlen($desc) > 200 ? substr($desc, 0, 200) . '...' : $desc;
                    $context .= " - {$desc}";
                }
                if (!empty($item->link)) {
                    $context .= " (لینک: {$item->link})";
                }
                $context .= "\n";
            }
            
            return $context;
            
        } catch (Exception $e) {
            error_log('WC Chatbot: Knowledge retrieval error - ' . $e->getMessage());
            return '';
        }
    }
    
    /**
     * Create context-aware prompt
     */
    private function create_context_aware_prompt($context, $memory_data) {
        $site_name = get_bloginfo('name');
        $settings = get_option('wc_chatbot_settings', array());
        $custom_prompt = $settings['custom_prompt'] ?? '';
        
        $base_tasks = !empty($custom_prompt) ? $custom_prompt : 
            "پاسخگویی دقیق به سوالات مشتریان و کمک در انتخاب و خرید محصولات";
        
        $prompt = "شما دستیار فروش هوشمند فروشگاه {$site_name} هستید.

وظیفه شما: {$base_tasks}

قوانین مهم:
- همیشه به زبان فارسی پاسخ دهید
- پاسخ‌های کوتاه و مفید ارائه دهید (حداکثر 120 کلمه)
- وقتی چند محصول معرفی می‌کنید، حتماً شماره‌گذاری کنید
- هیچ کد HTML یا تگ استفاده نکنید
- لینک‌ها را به صورت متن ساده ارائه دهید

زمینه مکالمه قبلی:
{$memory_data['context']}

تاریخچه مکالمه:
{$memory_data['conversation']}

اطلاعات مرتبط با سوال:
{$context['knowledge_base']}

نکته: از اطلاعات مکالمه قبلی استفاده کنید و وقتی کاربر به \"اول\"، \"دوم\" اشاره می‌کند، دقیقاً به همان محصولی که در همان موقعیت ذکر کردید ارجاع دهید.";
        
        return $prompt;
    }
    
    /**
     * Call Grok API
     */
    private function call_grok_api($system_prompt, $message, $api_key) {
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
            'max_tokens' => 400
        );
        
        $response = wp_remote_post($api_url, array(
            'headers' => $headers,
            'body' => json_encode($body),
            'timeout' => 25,
            'sslverify' => true
        ));
        
        if (is_wp_error($response)) {
            return 'خطا در ارتباط با سرویس AI: ' . $response->get_error_message();
        }
        
        $response_code = wp_remote_retrieve_response_code($response);
        $response_body = wp_remote_retrieve_body($response);
        
        if ($response_code !== 200) {
            return 'خطای سرویس AI (کد: ' . $response_code . ')';
        }
        
        $data = json_decode($response_body, true);
        
        if (!isset($data['choices'][0]['message']['content'])) {
            return 'پاسخ نامعتبر از سرویس AI';
        }
        
        return trim($data['choices'][0]['message']['content']);
    }
    
    /**
     * Clean AI response
     */
    private function clean_ai_response($response) {
        // Remove HTML completely
        $response = strip_tags($response);
        
        // Remove HTML attributes in text
        $response = preg_replace('/\s*(target|rel|class|title|style)=["\'"][^"\']*["\']/i', '', $response);
        
        // Fix Persian characters
        $response = str_replace(array('ي', 'ك'), array('ی', 'ک'), $response);
        
        // Clean whitespace
        $response = preg_replace('/\s+/', ' ', $response);
        $response = preg_replace('/\n{3,}/', "\n\n", $response);
        
        return trim($response);
    }
    
    /**
     * Validate message
     */
    private function validate_message($message, $session_id) {
        $settings = get_option('wc_chatbot_settings', array());
        $max_length = intval($settings['max_message_length'] ?? 1000);
        
        if (strlen($message) > $max_length) {
            wp_send_json_error("پیام بیش از حد طولانی است (حداکثر {$max_length} کاراکتر)");
            return false;
        }
        
        if ($this->is_rate_limited($session_id)) {
            wp_send_json_error('لطفا کمی صبر کنید');
            return false;
        }
        
        return true;
    }
    
    /**
     * Check if response is error
     */
    private function is_error_response($response) {
        return empty($response) || strpos($response, 'خطا') === 0;
    }
    
    /**
     * Get user friendly error
     */
    private function get_user_friendly_error($error) {
        return 'متاسفانه در حال حاضر قادر به پاسخگویی نیستم. لطفا چند لحظه بعد تلاش کنید.';
    }
    
    /**
     * Rate limiting
     */
    private function is_rate_limited($session_id) {
        $transient_key = 'wc_chatbot_rate_' . $session_id;
        $requests = get_transient($transient_key) ?: 0;
        
        if ($requests >= 6) { // Max 6 messages per minute
            return true;
        }
        
        set_transient($transient_key, $requests + 1, 60);
        return false;
    }
    
    /**
     * Get user IP
     */
    private function get_user_ip() {
        return $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    }
}