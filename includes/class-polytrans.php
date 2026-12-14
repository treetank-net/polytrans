<?php

/**
 * Main PolyTrans Plugin Class
 */

if (!defined('ABSPATH')) {
    exit;
}

class PolyTrans
{

    private static $instance = null;

    /**
     * Get singleton instance
     */
    public static function get_instance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor
     */
    private function __construct()
    {
        $this->init_hooks();
        $this->load_dependencies();
    }

    /**
     * Initialize hooks
     */
    private function init_hooks()
    {
        add_action('init', [$this, 'init']);
        // MetaCleanup is intentionally not attached to admin_init: its batch migration
        // touches wp_postmeta and must not run on every admin or AJAX request.
        add_action('admin_menu', [$this, 'add_admin_menus']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_scripts']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_public_scripts']);
        add_action('add_meta_boxes', [$this, 'add_meta_boxes']);
        // Registered separately because it needs the post to decide whether there is
        // anything to show, which the two-argument form of the hook provides.
        add_action('add_meta_boxes', function ($post_type, $post) {
            \PolyTrans\Core\UsageMetaBox::get_instance()->register($post_type, $post);
        }, 10, 2);
        add_action('save_post', [$this, 'save_post_meta']);
        \PolyTrans\Core\SettingsAuditLog::register();
        \PolyTrans\Core\RevisionedMeta::register();

        // AJAX handlers
        add_action('wp_ajax_polytrans_schedule_translation', [$this, 'ajax_schedule_translation']);
        add_action('wp_ajax_polytrans_refresh_logs', [PolyTrans_Logs_Manager::class, 'ajax_refresh_logs']);
        // Post status transition for notifications
        add_action('transition_post_status', [$this, 'handle_post_status_transition'], 10, 3);
    }

    /**
     * Load plugin dependencies
     * 
     * NOTE: Classes are now loaded via LegacyAutoloader (see includes/LegacyAutoloader.php).
     * Only interfaces need to be loaded manually as they're required before class definitions.
     * 
     * As we migrate classes to PSR-4 namespaces, they'll be removed from LegacyAutoloader
     * and loaded via Composer's PSR-4 autoloader instead.
     */
    private function load_dependencies()
    {
        $includes_dir = POLYTRANS_PLUGIN_DIR . 'includes/';

        // All interfaces and classes are now loaded via PSR-4 autoloader!
        // No manual require_once needed!
    }

    /**
     * Initialize plugin
     */
    public function init()
    {
        // Initialize components
        PolyTrans_Translation_Meta_Box::get_instance();
        PolyTrans_Translation_Scheduler::get_instance();
        PolyTrans_Translation_Handler::get_instance();
        PolyTrans_Translation_Notifications::get_instance();
        PolyTrans_Tag_Translation::get_instance();
        PolyTrans_User_Autocomplete::get_instance();
        PolyTrans_Post_Autocomplete::get_instance();
        PolyTrans_Postprocessing_Menu::get_instance();
        PolyTrans_Assistants_Menu::get_instance();
        
        // Initialize SettingsMenu early to register AJAX endpoints before requests
        PolyTrans_Settings_Menu::get_instance();
        
        // Debug menu removed - unused functionality

        // Initialize the translation extension (handles incoming translation requests)
        PolyTrans_Translation_Extension::get_instance();

        // Initialize post-processing workflow manager
        PolyTrans_Workflow_Manager::get_instance();

        // Initialize workflow meta box
        PolyTrans_Workflow_Metabox::get_instance();

        // Initialize the advanced receiver extension
        $receiver_extension = new \PolyTrans_Translation_Receiver_Extension();
        $receiver_extension->register();

        // Initialize provider-specific AJAX handlers
        $this->init_provider_ajax_handlers();

    }

    /**
     * Initialize AJAX handlers for all registered providers
     */
    private function init_provider_ajax_handlers()
    {
        // Initialize provider registry and let it handle provider initialization
        $registry = PolyTrans_Provider_Registry::get_instance();
        $registry->init_providers();
    }

    /**
     * Add admin menus
     * Order matters - this determines the menu item order
     */
    public function add_admin_menus()
    {
        // 1. Overview (main menu page)
        PolyTrans_Settings_Menu::get_instance()->add_admin_menu();
        
        // 2. Settings (already added by Settings Menu)
        
        // 3. AI Assistants
        PolyTrans_Assistants_Menu::get_instance()->add_admin_menu();
        
        // 4. Tag Translations
        PolyTrans_Tag_Translation::get_instance()->add_admin_menu();
        
        // 5. Post-Processing (Workflows)
        // 6. Execute Workflow (both added by Postprocessing Menu)
        PolyTrans_Postprocessing_Menu::get_instance()->add_admin_menu();
        
        // 7. AI Costs
        \PolyTrans\Menu\UsageMenu::get_instance()->add_admin_menu();

        // 8. Logs
        PolyTrans_Logs_Menu::get_instance()->add_logs_submenu();
    }


    /**
     * Enqueue admin scripts and styles
     */
    public function enqueue_admin_scripts($hook)
    {
        PolyTrans_Settings_Menu::get_instance()->add_scripts($hook);
        PolyTrans_Logs_Menu::get_instance()->add_scripts($hook);
        PolyTrans_Tag_Translation::get_instance()->enqueue_admin_scripts($hook);
        PolyTrans_Translation_Scheduler::get_instance()->enqueue_admin_scripts($hook);
        PolyTrans_Postprocessing_Menu::get_instance()->enqueue_assets($hook);
        PolyTrans_Assistants_Menu::get_instance()->enqueue_assets($hook);
        \PolyTrans\Menu\UsageMenu::get_instance()->add_scripts($hook);
        \PolyTrans\Core\UsageMetaBox::get_instance()->add_scripts($hook);
    }

    /**
     * Enqueue public scripts and styles
     */
    public function enqueue_public_scripts()
    {
        // Add any public scripts here if needed
    }

    /**
     * Add meta boxes
     */
    public function add_meta_boxes()
    {
        // Translation meta box
        add_meta_box(
            'polytrans_translation',
            __('Translation', 'treetank-trans'),
            [$this, 'translation_meta_box_callback'],
            ['post', 'page'],
            'side',
            'high'
        );

        // Translation scheduler meta box
        add_meta_box(
            'polytrans_translation_scheduler',
            __('Translation Scheduler', 'treetank-trans'),
            [$this, 'translation_scheduler_meta_box_callback'],
            ['post', 'page'],
            'side',
            'high'
        );
    }

    /**
     * Translation meta box callback
     */
    public function translation_meta_box_callback($post)
    {
        // TODO: it might not be rendering
        $meta_box = PolyTrans_Translation_Meta_Box::get_instance();
        $meta_box->render($post);
    }

    /**
     * Translation scheduler meta box callback
     */
    public function translation_scheduler_meta_box_callback($post)
    {
        $scheduler = PolyTrans_Translation_Scheduler::get_instance();
        $scheduler->render($post);
    }

    /**
     * Save post meta
     */
    public function save_post_meta($post_id)
    {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        // Handle translation meta box
        $meta_box = PolyTrans_Translation_Meta_Box::get_instance();
        $meta_box->save($post_id);
    }

    /**
     * AJAX handler for scheduling translation
     */
    public function ajax_schedule_translation()
    {
        $handler = PolyTrans_Translation_Handler::get_instance();
        $handler->handle_schedule_translation();
    }

    /**
     * AJAX handler for user search
     *
     * @deprecated The endpoint is registered by Core\UserAutocomplete. Kept as a
     * compatibility shim for integrations that call the legacy method directly.
     */
    public function ajax_search_users()
    {
        $user_autocomplete = PolyTrans_User_Autocomplete::get_instance();
        $user_autocomplete->ajax_search_users();
    }

    /**
     * Handle post status transitions for notifications
     */
    public function handle_post_status_transition($new_status, $old_status, $post)
    {
        $notifications = PolyTrans_Translation_Notifications::get_instance();
        $notifications->handle_post_status_transition($new_status, $old_status, $post);
    }


    /**
     * Get plugin version
     */
    public function get_version()
    {
        return POLYTRANS_VERSION;
    }

    /**
     * Get plugin directory path
     */
    public function get_plugin_dir()
    {
        return POLYTRANS_PLUGIN_DIR;
    }

    /**
     * Get plugin URL
     */
    public function get_plugin_url()
    {
        return POLYTRANS_PLUGIN_URL;
    }

}
