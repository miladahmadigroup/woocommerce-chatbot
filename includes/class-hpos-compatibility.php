<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * HPOS Compatibility Checker and Handler
 */
class WC_Chatbot_HPOS_Compatibility {
    
    public function __construct() {
        // Check compatibility on admin init
        add_action('admin_init', array($this, 'check_hpos_compatibility'));
        
        // Add compatibility notices
        add_action('admin_notices', array($this, 'hpos_compatibility_notices'));
        
        // Handle HPOS migration if needed
        add_action('woocommerce_hpos_migration_complete', array($this, 'handle_hpos_migration'));
    }
    
    /**
     * Check HPOS compatibility
     */
    public function check_hpos_compatibility() {
        if (!$this->is_woocommerce_active()) {
            return;
        }
        
        // Log HPOS status
        if (defined('WC_CHATBOT_DEBUG') && WC_CHATBOT_DEBUG) {
            $hpos_enabled = $this->is_hpos_enabled();
            $hpos_compatible = $this->is_plugin_hpos_compatible();
            
            error_log('WC Chatbot HPOS Status:');
            error_log('- HPOS Enabled: ' . ($hpos_enabled ? 'Yes' : 'No'));
            error_log('- Plugin Compatible: ' . ($hpos_compatible ? 'Yes' : 'No'));
        }
        
        // Update compatibility status
        $this->update_compatibility_status();
    }
    
    /**
     * Check if WooCommerce is active
     */
    private function is_woocommerce_active() {
        return class_exists('WooCommerce');
    }
    
    /**
     * Check if HPOS is enabled
     */
    public function is_hpos_enabled() {
        if (class_exists('\Automattic\WooCommerce\Utilities\OrderUtil')) {
            return \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
        }
        return false;
    }
    
    /**
     * Check if plugin is HPOS compatible
     */
    public function is_plugin_hpos_compatible() {
        if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
            return \Automattic\WooCommerce\Utilities\FeaturesUtil::is_compatible(
                'custom_order_tables',
                WC_CHATBOT_PLUGIN_FILE
            );
        }
        return true; // Assume compatible if class doesn't exist (older WC versions)
    }
    
    /**
     * Check if HPOS migration is in progress
     */
    public function is_hpos_migration_in_progress() {
        if (class_exists('\Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer')) {
            $synchronizer = wc_get_container()->get(\Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class);
            return $synchronizer->data_sync_is_enabled() && $synchronizer->get_sync_status() !== $synchronizer::STATUS_COMPLETE;
        }
        return false;
    }
    
    /**
     * Get HPOS compatibility status
     */
    public function get_hpos_status() {
        return array(
            'hpos_enabled' => $this->is_hpos_enabled(),
            'plugin_compatible' => $this->is_plugin_hpos_compatible(),
            'migration_in_progress' => $this->is_hpos_migration_in_progress(),
            'wc_version' => defined('WC_VERSION') ? WC_VERSION : 'Unknown'
        );
    }
    
    /**
     * Update compatibility status in options
     */
    private function update_compatibility_status() {
        $status = $this->get_hpos_status();
        update_option('wc_chatbot_hpos_status', $status);
    }
    
    /**
     * Display HPOS compatibility notices
     */
    public function hpos_compatibility_notices() {
        if (!current_user_can('manage_options')) {
            return;
        }
        
        $status = get_option('wc_chatbot_hpos_status', array());
        
        // HPOS enabled but migration in progress
        if (!empty($status['hpos_enabled']) && !empty($status['migration_in_progress'])) {
            echo '<div class="notice notice-warning">';
            echo '<p><strong>چت بات هوشمند:</strong> مهاجرت HPOS در حال انجام است. ممکن است عملکرد افزونه موقتاً متأثر شود.</p>';
            echo '</div>';
        }
        
        // HPOS enabled and working
        if (!empty($status['hpos_enabled']) && !empty($status['plugin_compatible']) && empty($status['migration_in_progress'])) {
            // Only show success message on chatbot pages
            $screen = get_current_screen();
            if ($screen && strpos($screen->id, 'wc-chatbot') !== false) {
                echo '<div class="notice notice-success is-dismissible">';
                echo '<p><strong>چت بات هوشمند:</strong> افزونه با موفقیت با ویژگی HPOS ووکامرس سازگار است.</p>';
                echo '</div>';
            }
        }
        
        // HPOS enabled but plugin not compatible (should not happen with our code)
        if (!empty($status['hpos_enabled']) && empty($status['plugin_compatible'])) {
            echo '<div class="notice notice-error">';
            echo '<p><strong>چت بات هوشمند:</strong> ناسازگاری با HPOS تشخیص داده شد. لطفا افزونه را بروزرسانی کنید.</p>';
            echo '</div>';
        }
    }
    
    /**
     * Handle HPOS migration completion
     */
    public function handle_hpos_migration() {
        try {
            // Re-sync products after HPOS migration
            if (class_exists('WC_Chatbot_Knowledge_Base')) {
                $knowledge_base = new WC_Chatbot_Knowledge_Base();
                $knowledge_base->sync_all_products();
                
                error_log('WC Chatbot: Re-synced products after HPOS migration');
            }
            
            // Update compatibility status
            $this->update_compatibility_status();
            
        } catch (Exception $e) {
            error_log('WC Chatbot: Error handling HPOS migration - ' . $e->getMessage());
        }
    }
    
    /**
     * Get HPOS migration recommendations
     */
    public function get_migration_recommendations() {
        $recommendations = array();
        
        if ($this->is_hpos_enabled()) {
            $recommendations[] = 'HPOS فعال است - افزونه سازگار است';
        } else {
            $recommendations[] = 'HPOS غیرفعال است - می‌توانید آن را فعال کنید';
        }
        
        if ($this->is_hpos_migration_in_progress()) {
            $recommendations[] = 'مهاجرت HPOS در حال انجام است - صبر کنید تا تکمیل شود';
        }
        
        return $recommendations;
    }
    
    /**
     * Test HPOS functionality
     */
    public function test_hpos_functionality() {
        $results = array();
        
        try {
            // Test order creation
            if (class_exists('\Automattic\WooCommerce\Utilities\OrderUtil')) {
                $results['order_util'] = 'موجود';
            } else {
                $results['order_util'] = 'غیرموجود';
            }
            
            // Test product data access
            $test_products = wc_get_products(array('limit' => 1));
            if (!empty($test_products)) {
                $results['product_access'] = 'موفق';
            } else {
                $results['product_access'] = 'محصولی موجود نیست';
            }
            
            // Test knowledge base sync
            if (class_exists('WC_Chatbot_Knowledge_Base')) {
                $results['knowledge_sync'] = 'آماده';
            } else {
                $results['knowledge_sync'] = 'کلاس موجود نیست';
            }
            
        } catch (Exception $e) {
            $results['error'] = $e->getMessage();
        }
        
        return $results;
    }
    
    /**
     * Force compatibility declaration
     */
    public static function force_declare_compatibility() {
        if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
                'custom_order_tables',
                WC_CHATBOT_PLUGIN_FILE,
                true
            );
            
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
                'cart_checkout_blocks',
                WC_CHATBOT_PLUGIN_FILE,
                true
            );
        }
    }
}