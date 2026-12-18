<?php

/**
 * Plugin Name: TreeTank Translation Workflows
 * Plugin URI: https://github.com/treetank-net/polytrans
 * Description: Advanced multilingual translation management system with AI-powered translation, scheduling, and review workflow
 * Version: 1.28.5
 * Author: treetank
 * Author URI: https://treetank.net
 * Text Domain: treetank-trans
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 8.1
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Define plugin constants
define('POLYTRANS_VERSION', '1.28.5');
define('POLYTRANS_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('POLYTRANS_PLUGIN_URL', plugin_dir_url(__FILE__));
define('POLYTRANS_PLUGIN_FILE', __FILE__);
// Raise when a table owned by the plugin changes shape or a one-off upgrade step is
// added: polytrans_check_workflows_table() then runs once more on the next admin request.
define('POLYTRANS_DB_VERSION', 2);

// Initialize Bootstrap (handles autoloading and compatibility)
require_once POLYTRANS_PLUGIN_DIR . 'includes/Bootstrap.php';
\PolyTrans\Bootstrap::init();

// Include the main plugin class (still needed until we migrate it)
require_once POLYTRANS_PLUGIN_DIR . 'includes/class-polytrans.php';

// Background processor is now autoloaded via PSR-4
// (PolyTrans\Core\BackgroundProcessor)
add_action('polytrans_bg_process_async_job', [\PolyTrans\Core\AsyncJobRunner::class, 'executeBackgroundJob']);

// The loopback dispatch endpoint lives in the class that owns the route. It runs the
// task and exits, so it must come after every other init callback: at priority 5 it
// ran before WorkflowManager (init, 10) had hooked polytrans_translation_completed,
// and no post-processing workflow ever started after a background translation.
add_action('init', [\PolyTrans\Core\BackgroundProcessor::class, 'handle_request'], PHP_INT_MAX);

/**
 * Register default providers (Google, OpenAI, Claude)
 * These are registered via hook for consistency with external plugins
 */
add_action('polytrans_register_providers', function($registry) {
    if (defined('POLYTRANS_ENABLE_GOOGLE') && POLYTRANS_ENABLE_GOOGLE
        && class_exists(\PolyTrans\Providers\Google\GoogleProvider::class)) {
        $registry->register_provider(new \PolyTrans\Providers\Google\GoogleProvider());
    }
    $registry->register_provider(new \PolyTrans\Providers\OpenAI\OpenAIProvider());
    $registry->register_provider(new \PolyTrans\Providers\Claude\ClaudeProvider());
    $registry->register_provider(new \PolyTrans\Providers\Gemini\GeminiProvider());
}, 10, 1);

/**
 * Register default chat clients (OpenAI, Claude)
 * These are registered via filter for consistency with external plugins
 */
add_filter('polytrans_chat_client_factory_create', function($client, $provider_id, $settings) {
    // OpenAI chat client
    if ($provider_id === 'openai' && $client === null) {
        $api_key = \PolyTrans\Core\ProviderCredentials::key('openai_api_key', (array) $settings);
        if (!empty($api_key)) {
            // Class is autoloaded via PSR-4, no require_once needed
            return new \PolyTrans\Providers\OpenAI\OpenAIChatClientAdapter($api_key);
        }
    }
    
    // Claude chat client
    if ($provider_id === 'claude' && $client === null) {
        $api_key = \PolyTrans\Core\ProviderCredentials::key('claude_api_key', (array) $settings);
        if (!empty($api_key)) {
            return new \PolyTrans\Providers\Claude\ClaudeChatClientAdapter($api_key);
        }
    }
    
    // Gemini chat client
    if ($provider_id === 'gemini' && $client === null) {
        $api_key = \PolyTrans\Core\ProviderCredentials::key('gemini_api_key', (array) $settings);
        if (!empty($api_key)) {
            return new \PolyTrans\Providers\Gemini\GeminiChatClientAdapter($api_key);
        }
    }
    
    // Future: Other providers can be registered here via filter
    // External plugins can use 'polytrans_chat_client_factory_create' filter
    
    return $client;
}, 10, 3);

/**
 * Initialize the plugin
 */
function polytrans_init()
{
    PolyTrans::get_instance();
}
add_action('plugins_loaded', 'polytrans_init');

/**
 * Initialize the new Workflow system bridge
 */
function polytrans_init_workflow_bridge()
{
    // Initialize WorkflowBridge for virtual workflow support
    if (class_exists(\PolyTrans\Workflows\WorkflowBridge::class)) {
        \PolyTrans\Workflows\WorkflowBridge::get_instance();
    }
}
add_action('plugins_loaded', 'polytrans_init_workflow_bridge', 20);

/**
 * Bring the plugin's tables up to date on admin_init, in case the plugin was updated
 * without being reactivated.
 *
 * The schema work (dbDelta) runs only when the stored `polytrans_db_version` differs
 * from POLYTRANS_DB_VERSION, so an ordinary admin request costs one option read.
 * dbDelta() only adds columns and indexes, never drops (see CLAUDE.md "Database tables");
 * `expected_output_schema` on the assistants table is part of its CREATE TABLE, so
 * dbDelta() adds it to older tables without a hand-written ALTER.
 */
function polytrans_check_workflows_table()
{
    \PolyTrans\Core\LogsManager::maybe_cleanup_old_logs();

    if ((int) get_option('polytrans_db_version', 0) === POLYTRANS_DB_VERSION) {
        return;
    }

    \PolyTrans\PostProcessing\Managers\WorkflowStorageManager::initialize();
    \PolyTrans\Assistants\AssistantManager::create_table();
    \PolyTrans\PromptRefinement\RefinementRunStorage::initialize();

    // Versions before 1.28.3 could leave events for a removed log-cleanup hook.
    // wp_unschedule_hook() clears them whatever their arguments were.
    wp_unschedule_hook('polytrans_cleanup_bg_log');

    update_option('polytrans_db_version', POLYTRANS_DB_VERSION);
}
add_action('admin_init', 'polytrans_check_workflows_table');

/**
 * Plugin activation hook
 */
function polytrans_activate()
{
    // Set default options
    $default_settings = [
        'translation_provider' => 'openai',
        // Must match the form and every reader (SettingsDefaultsTest): 'external'
        // without endpoints fails the first translation with "No endpoint configured".
        'translation_transport_mode' => 'internal',
        'translation_endpoint' => '',
        'translation_receiver_endpoint' => '',
        'translation_receiver_secret' => '',
        'translation_receiver_secret_method' => 'header_bearer',
        'allowed_sources' => [],
        'allowed_targets' => [],
        'reviewer_email' => '',
        'reviewer_email_title' => 'Translation ready for review: {title}',
        'author_email' => '',
        'author_email_title' => 'Your translation has been published: {title}',
        'enable_db_logging' => '1', // Enable DB logging by default
    ];

    add_option('polytrans_settings', $default_settings);

    // Ensure Bootstrap is loaded for autoloading
    if (!class_exists('\PolyTrans\Bootstrap')) {
        require_once POLYTRANS_PLUGIN_DIR . 'includes/Bootstrap.php';
    }
    \PolyTrans\Bootstrap::init();

    // Create database tables if needed and enabled in settings
    if (\PolyTrans\Core\LogsManager::is_db_logging_enabled()) {
        \PolyTrans\Core\LogsManager::create_logs_table();
        \PolyTrans\Core\LogsManager::log(
            \PolyTrans\Core\PluginInfo::name() . " plugin activated",
            "info",
            ['version' => POLYTRANS_VERSION, 'source' => 'activation']
        );
    } else {
        \PolyTrans\Core\Diagnostics::log("Plugin activated, database logging disabled in settings");
    }

    // Initialize workflows table
    \PolyTrans\PostProcessing\Managers\WorkflowStorageManager::initialize();

    // Initialize assistants table
    \PolyTrans\Assistants\AssistantManager::create_table();

    // Initialize prompt refinement runtime storage table
    \PolyTrans\PromptRefinement\RefinementRunStorage::initialize();

    // Initialize token usage / cost table
    \PolyTrans\Core\UsageRecorder::initialize();

    // Initialize the parent ledger for complete translation processes
    \PolyTrans\Core\TranslationRunManager::initialize();

    // Run migration from ai_assistant to managed_assistant (one-time)
    if (\PolyTrans\Assistants\AssistantMigration::is_migration_needed()) {
        \PolyTrans\Assistants\AssistantMigration::migrate_workflows_to_managed_assistants();
    }

    // Schedule cron job to check for stuck translations (daily)
    if (!wp_next_scheduled('polytrans_check_stuck_translations')) {
        wp_schedule_event(time(), 'daily', 'polytrans_check_stuck_translations');
    }
}
register_activation_hook(__FILE__, 'polytrans_activate');

/**
 * Plugin deactivation hook
 */
function polytrans_deactivate()
{
    // Clean up any scheduled tasks
    wp_clear_scheduled_hook('polytrans_cleanup');
    wp_clear_scheduled_hook('polytrans_check_stuck_translations');
    wp_unschedule_hook('polytrans_cleanup_bg_log');
}
register_deactivation_hook(__FILE__, 'polytrans_deactivate');

/**
 * Create plugin database tables
 */
function polytrans_create_tables()
{
    // Load the settings to check if database logging is enabled
    $settings = get_option('polytrans_settings', []);
    $db_logging_enabled = isset($settings['enable_db_logging']) ? (bool)$settings['enable_db_logging'] : true;

    // Create logs table using the Logs Manager if database logging is enabled
    if ($db_logging_enabled) {
        // Ensure Bootstrap is loaded for autoloading
        if (!class_exists('\PolyTrans\Bootstrap')) {
            require_once POLYTRANS_PLUGIN_DIR . 'includes/Bootstrap.php';
        }
        \PolyTrans\Bootstrap::init();

        \PolyTrans\Core\LogsManager::create_logs_table();
    } else {
        \PolyTrans\Core\Diagnostics::log("Database logging is disabled, skipping logs table creation");
    }

    // Any additional tables can be created here
}

/**
 * Schedule cleanup tasks
 */
function polytrans_schedule_cleanup()
{
    if (!wp_next_scheduled('polytrans_cleanup')) {
        wp_schedule_event(time(), 'daily', 'polytrans_cleanup');
    }
}
add_action('wp', 'polytrans_schedule_cleanup');

/**
 * Run cleanup tasks
 */
function polytrans_run_cleanup()
{
    $handler = \PolyTrans\Scheduler\TranslationHandler::get_instance();
    $fixed = $handler->fix_stuck_translations(24);

    if ($fixed > 0) {
        \PolyTrans\Core\Diagnostics::log("Fixed $fixed stuck translations");
    }
}
add_action('polytrans_cleanup', 'polytrans_run_cleanup');

/**
 * Check for stuck translations and mark them as failed
 */
function polytrans_check_stuck_translations()
{
    $status_manager = new \PolyTrans\Receiver\Managers\StatusManager();
    $results = $status_manager->check_stuck_translations(24);

    if ($results['fixed'] > 0) {
        \PolyTrans\Core\Diagnostics::log("Fixed {$results['fixed']} stuck translations out of {$results['checked']} checked");
    }
}
add_action('polytrans_check_stuck_translations', 'polytrans_check_stuck_translations');
