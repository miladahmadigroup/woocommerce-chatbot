<?php
if (!defined('ABSPATH')) {
    exit;
}

class WC_Chatbot_Memory_Manager {
    
    private $session_memory = array();
    private $conversation_context = array();
    
    public function __construct() {
        // بارگذاری حافظه در شروع
        add_action('init', array($this, 'load_session_memories'));
    }
    
    /**
     * ذخیره پیام در حافظه با جزئیات بیشتر
     */
    public function store_message($session_id, $content, $type, $metadata = array()) {
        if (!isset($this->session_memory[$session_id])) {
            $this->init_session_memory($session_id);
        }
        
        $memory = &$this->session_memory[$session_id];
        
        // استخراج اطلاعات مهم از پیام
        $extracted_info = $this->extract_message_info($content, $type);
        
        $message_data = array(
            'content' => $content,
            'type' => $type,
            'timestamp' => time(),
            'extracted_info' => $extracted_info,
            'metadata' => $metadata
        );
        
        $memory['messages'][] = $message_data;
        
        // بروزرسانی زمینه مکالمه
        $this->update_conversation_context($session_id, $content, $type, $extracted_info);
        
        // نگهداری آخرین 20 پیام (افزایش از 10)
        if (count($memory['messages']) > 20) {
            $memory['messages'] = array_slice($memory['messages'], -20);
        }
        
        // ذخیره در دیتابیس برای ماندگاری
        $this->persist_memory($session_id);
    }
    
    /**
     * دریافت حافظه مکالمه برای AI
     */
    public function get_conversation_memory($session_id) {
        if (!isset($this->session_memory[$session_id])) {
            $this->load_session_memory($session_id);
        }
        
        $memory = $this->session_memory[$session_id] ?? array('messages' => array());
        $conversation = '';
        $context_info = '';
        
        // اطلاعات زمینه
        if (isset($this->conversation_context[$session_id])) {
            $context = $this->conversation_context[$session_id];
            
            if (!empty($context['mentioned_products'])) {
                $context_info .= "محصولات ذکر شده قبلی: " . implode(', ', array_slice($context['mentioned_products'], -5)) . "\n";
            }
            
            if (!empty($context['user_interests'])) {
                $context_info .= "علایق کاربر: " . implode(', ', $context['user_interests']) . "\n";
            }
            
            if (!empty($context['current_topic'])) {
                $context_info .= "موضوع فعلی: " . $context['current_topic'] . "\n";
            }
            
            if (!empty($context['last_question_type'])) {
                $context_info .= "نوع آخرین سوال: " . $context['last_question_type'] . "\n";
            }
        }
        
        // تاریخچه مکالمه (آخرین 10 پیام)
        $recent_messages = array_slice($memory['messages'], -10);
        
        foreach ($recent_messages as $msg) {
            $clean_content = $this->clean_for_memory($msg['content']);
            
            if ($msg['type'] === 'user') {
                $conversation .= "مشتری: {$clean_content}\n";
            } else {
                $conversation .= "دستیار: {$clean_content}\n";
            }
        }
        
        return array(
            'context' => $context_info,
            'conversation' => $conversation
        );
    }
    
    /**
     * استخراج اطلاعات مهم از پیام
     */
    private function extract_message_info($content, $type) {
        $info = array(
            'products' => array(),
            'numbers' => array(),
            'keywords' => array(),
            'intent' => '',
            'entities' => array()
        );
        
        if ($type === 'user') {
            // تشخیص نیت کاربر
            $info['intent'] = $this->detect_user_intent($content);
            
            // استخراج اعداد و مراجع موقعیتی
            $info['numbers'] = $this->extract_positional_references($content);
            
            // استخراج نام محصولات
            $info['products'] = $this->extract_product_mentions($content);
            
            // استخراج کلمات کلیدی
            $info['keywords'] = $this->extract_keywords($content);
            
        } elseif ($type === 'bot') {
            // استخراج محصولات معرفی شده توسط بات
            $info['products'] = $this->extract_mentioned_products_from_response($content);
        }
        
        return $info;
    }
    
    /**
     * تشخیص نیت کاربر
     */
    private function detect_user_intent($message) {
        $message = mb_strtolower($message);
        
        $intents = array(
            'price_inquiry' => array('قیمت', 'چقدر', 'چند', 'هزینه', 'پول'),
            'product_search' => array('دارید', 'موجود', 'پیدا', 'جستجو', 'میخوام'),
            'comparison' => array('مقایسه', 'بهتر', 'فرق', 'تفاوت', 'کدوم'),
            'purchase_intent' => array('خرید', 'سفارش', 'کارت', 'سبد'),
            'specification' => array('مشخصات', 'ویژگی', 'جزئیات', 'اطلاعات'),
            'availability' => array('موجودی', 'stock', 'تموم', 'هست'),
            'positional_reference' => array('اول', 'دوم', 'سوم', 'چهارم', 'آخر', 'آخری')
        );
        
        foreach ($intents as $intent => $keywords) {
            foreach ($keywords as $keyword) {
                if (strpos($message, $keyword) !== false) {
                    return $intent;
                }
            }
        }
        
        return 'general';
    }
    
    /**
     * استخراج مراجع موقعیتی
     */
    private function extract_positional_references($content) {
        $positions = array();
        
        $position_map = array(
            'اول' => 1, 'یکم' => 1, 'first' => 1,
            'دوم' => 2, 'دومی' => 2, 'second' => 2,
            'سوم' => 3, 'سومی' => 3, 'third' => 3,
            'چهارم' => 4, 'چهارمی' => 4, 'fourth' => 4,
            'پنجم' => 5, 'پنجمی' => 5, 'fifth' => 5,
            'آخر' => -1, 'آخری' => -1, 'last' => -1
        );
        
        foreach ($position_map as $word => $position) {
            if (stripos($content, $word) !== false) {
                $positions[] = $position;
            }
        }
        
        // استخراج اعداد
        preg_match_all('/\b(\d+)\b/', $content, $matches);
        if (!empty($matches[1])) {
            foreach ($matches[1] as $num) {
                if ($num > 0 && $num <= 10) {
                    $positions[] = intval($num);
                }
            }
        }
        
        return array_unique($positions);
    }
    
    /**
     * استخراج محصولات ذکر شده
     */
    private function extract_product_mentions($content) {
        $products = array();
        
        if (!class_exists('WC_Chatbot_Database')) {
            return $products;
        }
        
        try {
            $knowledge_items = WC_Chatbot_Database::get_knowledge_base();
            
            foreach ($knowledge_items as $item) {
                if ($item->type === 'woocommerce') {
                    $product_name = mb_strtolower($item->name);
                    $content_lower = mb_strtolower($content);
                    
                    // جستجو برای نام کامل
                    if (strpos($content_lower, $product_name) !== false) {
                        $products[] = array(
                            'id' => $item->product_id,
                            'name' => $item->name,
                            'match_type' => 'exact'
                        );
                    } else {
                        // جستجو برای کلمات کلیدی
                        $words = explode(' ', $product_name);
                        $matches = 0;
                        foreach ($words as $word) {
                            if (strlen($word) > 2 && strpos($content_lower, $word) !== false) {
                                $matches++;
                            }
                        }
                        
                        if ($matches > 0 && $matches / count($words) > 0.5) {
                            $products[] = array(
                                'id' => $item->product_id,
                                'name' => $item->name,
                                'match_type' => 'partial',
                                'relevance' => $matches / count($words)
                            );
                        }
                    }
                }
            }
        } catch (Exception $e) {
            error_log('WC Chatbot: Error extracting products - ' . $e->getMessage());
        }
        
        return $products;
    }
    
    /**
     * استخراج محصولات از پاسخ بات
     */
    private function extract_mentioned_products_from_response($content) {
        $products = array();
        
        // پیدا کردن الگوهای معمول معرفی محصول
        $patterns = array(
            '/(\d+)\.\s*([^\n]+)/', // شماره‌گذاری شده
            '/محصول[:\s]*([^\n]+)/i',
            '/نام[:\s]*([^\n]+)/i'
        );
        
        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $content, $matches);
            if (!empty($matches[1])) {
                foreach ($matches[1] as $index => $match) {
                    $products[] = array(
                        'position' => isset($matches[0]) ? $index + 1 : 0,
                        'text' => trim($match),
                        'full_match' => trim($matches[0][$index] ?? '')
                    );
                }
            }
        }
        
        return $products;
    }
    
    /**
     * بروزرسانی زمینه مکالمه
     */
    private function update_conversation_context($session_id, $content, $type, $extracted_info) {
        if (!isset($this->conversation_context[$session_id])) {
            $this->conversation_context[$session_id] = array(
                'mentioned_products' => array(),
                'user_interests' => array(),
                'current_topic' => '',
                'last_question_type' => '',
                'positional_context' => array(),
                'conversation_flow' => array()
            );
        }
        
        $context = &$this->conversation_context[$session_id];
        
        if ($type === 'user') {
            // بروزرسانی نوع سوال
            $context['last_question_type'] = $extracted_info['intent'];
            
            // ذخیره موضوع فعلی
            if (!empty($extracted_info['keywords'])) {
                $context['current_topic'] = implode(' ', array_slice($extracted_info['keywords'], 0, 3));
            }
            
            // ذخیره علایق کاربر
            if (!empty($extracted_info['products'])) {
                foreach ($extracted_info['products'] as $product) {
                    if (!in_array($product['name'], $context['mentioned_products'])) {
                        $context['mentioned_products'][] = $product['name'];
                    }
                }
            }
            
        } elseif ($type === 'bot') {
            // ذخیره محصولات معرفی شده با موقعیت
            if (!empty($extracted_info['products'])) {
                $context['positional_context'] = $extracted_info['products'];
                
                foreach ($extracted_info['products'] as $product) {
                    if (!in_array($product['text'], $context['mentioned_products'])) {
                        $context['mentioned_products'][] = $product['text'];
                    }
                }
            }
        }
        
        // نگهداری فقط آیتم‌های اخیر
        $context['mentioned_products'] = array_slice($context['mentioned_products'], -10);
        
        // ذخیره جریان مکالمه
        $context['conversation_flow'][] = array(
            'type' => $type,
            'intent' => $extracted_info['intent'] ?? 'general',
            'timestamp' => time()
        );
        
        $context['conversation_flow'] = array_slice($context['conversation_flow'], -15);
    }
    
    /**
     * دریافت محصولات مرتبط بر اساس مراجع موقعیتی
     */
    public function resolve_positional_reference($session_id, $position) {
        if (!isset($this->conversation_context[$session_id]['positional_context'])) {
            return null;
        }
        
        $products = $this->conversation_context[$session_id]['positional_context'];
        
        if ($position === -1) { // آخر
            return end($products);
        } elseif ($position > 0 && isset($products[$position - 1])) {
            return $products[$position - 1];
        }
        
        return null;
    }
    
    /**
     * استخراج کلمات کلیدی
     */
    private function extract_keywords($content) {
        $stopwords = array('در', 'به', 'از', 'با', 'برای', 'که', 'این', 'آن', 'است', 'هست', 'می', 'و', 'یا', 'را', 'ها');
        
        $words = preg_split('/\s+/u', mb_strtolower($content));
        $keywords = array();
        
        foreach ($words as $word) {
            $word = trim($word, '.,!?;()[]');
            if (strlen($word) > 2 && !in_array($word, $stopwords) && !is_numeric($word)) {
                $keywords[] = $word;
            }
        }
        
        return array_slice(array_unique($keywords), 0, 10);
    }
    
    /**
     * پاک کردن متن برای حافظه
     */
    private function clean_for_memory($content) {
        $content = strip_tags($content);
        $content = preg_replace('/\s+/', ' ', $content);
        return trim(substr($content, 0, 300));
    }
    
    /**
     * مقداردهی اولیه حافظه جلسه
     */
    private function init_session_memory($session_id) {
        $this->session_memory[$session_id] = array(
            'messages' => array(),
            'started_at' => time(),
            'last_activity' => time()
        );
        
        $this->conversation_context[$session_id] = array(
            'mentioned_products' => array(),
            'user_interests' => array(),
            'current_topic' => '',
            'last_question_type' => '',
            'positional_context' => array(),
            'conversation_flow' => array()
        );
    }
    
    /**
     * بارگذاری حافظه جلسه از دیتابیس
     */
    private function load_session_memory($session_id) {
        $cached_memory = get_transient('wc_chatbot_memory_' . $session_id);
        $cached_context = get_transient('wc_chatbot_context_' . $session_id);
        
        if ($cached_memory) {
            $this->session_memory[$session_id] = $cached_memory;
        } else {
            $this->init_session_memory($session_id);
        }
        
        if ($cached_context) {
            $this->conversation_context[$session_id] = $cached_context;
        }
    }
    
    /**
     * ذخیره حافظه در دیتابیس
     */
    private function persist_memory($session_id) {
        if (isset($this->session_memory[$session_id])) {
            set_transient('wc_chatbot_memory_' . $session_id, $this->session_memory[$session_id], 7200); // 2 ساعت
        }
        
        if (isset($this->conversation_context[$session_id])) {
            set_transient('wc_chatbot_context_' . $session_id, $this->conversation_context[$session_id], 7200);
        }
    }
    
    /**
     * بارگذاری تمام حافظه‌های فعال
     */
    public function load_session_memories() {
        global $wpdb;
        
        if (!class_exists('WC_Chatbot_Database')) {
            return;
        }
        
        try {
            $sessions_table = $wpdb->prefix . 'chatbot_sessions';
            
            // بارگذاری جلسات فعال (آخرین 2 ساعت)
            $active_sessions = $wpdb->get_results(
                "SELECT session_id FROM $sessions_table 
                 WHERE started_at > DATE_SUB(NOW(), INTERVAL 2 HOUR) 
                 ORDER BY started_at DESC LIMIT 10"
            );
            
            foreach ($active_sessions as $session) {
                $this->load_session_memory($session->session_id);
            }
            
        } catch (Exception $e) {
            error_log('WC Chatbot: Error loading session memories - ' . $e->getMessage());
        }
    }
    
    /**
     * پاکسازی حافظه قدیمی
     */
    public function cleanup_old_memories() {
        global $wpdb;
        
        // پاک کردن transient های قدیمی
        $wpdb->query(
            "DELETE FROM {$wpdb->options} 
             WHERE option_name LIKE '_transient_wc_chatbot_memory_%' 
             OR option_name LIKE '_transient_wc_chatbot_context_%'"
        );
        
        // پاک کردن حافظه‌های در memory
        $current_time = time();
        foreach ($this->session_memory as $session_id => $memory) {
            if (($current_time - $memory['last_activity']) > 7200) { // 2 ساعت
                unset($this->session_memory[$session_id]);
                unset($this->conversation_context[$session_id]);
            }
        }
    }
}