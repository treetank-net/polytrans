<?php

namespace PolyTrans\Core;

use PolyTrans\Templating\TemplateRenderer;

/**
 * PolyTrans Logs Manager
 * Handles logs database table creation and management
 */

if (!defined('ABSPATH')) {
    exit;
}

class LogsManager
{
    /**
     * Create the logs table, or bring an existing one up to the current schema.
     *
     * dbDelta() only ever adds: missing columns and indexes are created, nothing is
     * dropped or rewritten. An earlier version compared column types itself, read
     * MySQL 8's `bigint unsigned` (no display width) as a mismatch with
     * `bigint(20) unsigned`, and on every reactivation dropped the table and restored
     * only its last 1,000 rows. dbDelta() ignores integer display widths (WP 5.5+).
     *
     * @return bool True if the table exists afterwards, or logging is disabled.
     */
    public static function create_logs_table()
    {
        global $wpdb;

        $table_name = $wpdb->prefix . 'polytrans_logs';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like($table_name))) === $table_name;

        // If the database logging is disabled, don't create the table
        if (!$exists && !self::is_db_logging_enabled()) {
            return true;
        }

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');

        $charset_collate = $wpdb->get_charset_collate();

        // Using created_at instead of timestamp to avoid conflicts with reserved words.
        $sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            level varchar(20) NOT NULL DEFAULT 'info',
            message text NOT NULL,
            context text,
            process_id int(11),
            source varchar(20),
            user_id bigint(20) unsigned,
            post_id bigint(20) unsigned,
            PRIMARY KEY  (id),
            KEY level (level),
            KEY created_at (created_at),
            KEY source (source),
            KEY user_id (user_id),
            KEY post_id (post_id)
        ) $charset_collate;";

        dbDelta($sql);

        delete_option('polytrans_logs_table_needed');

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $created = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like($table_name))) === $table_name;
        if (!$created) {
            Diagnostics::log("Could not create logs table $table_name: " . $wpdb->last_error);
        }

        return $created;
    }

    /**
     * Clean varchar value
     * 
     * @param mixed $value The value to clean
     * @param int $max_length Maximum length
     * @return string|null Clean varchar or null
     */
    private static function clean_varchar_value($value, $max_length)
    {
        if ($value === null) {
            return null;
        }

        return substr(sanitize_text_field($value), 0, $max_length);
    }

    /**
     * Get logs with pagination and filtering
     * 
     * @param array $args Query arguments
     * @return array Array of logs
     */
    public static function get_logs($args = [])
    {
        global $wpdb;

        $defaults = [
            'page' => 1,
            'per_page' => 50,
            'level' => '',
            'source' => '',
            'post_id' => 0,
            'search' => '',
            'orderby' => 'created_at',
            'order' => 'DESC',
            'date_from' => '',
            'date_to' => '',
        ];

        $args = wp_parse_args($args, $defaults);
        $table_name = $wpdb->prefix . 'polytrans_logs';

        // Start building the query -- table name comes directly from $wpdb->prefix (safe)
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from trusted source ($wpdb->prefix)
        $sql = "SELECT * FROM {$wpdb->prefix}polytrans_logs WHERE 1=1";
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from trusted source ($wpdb->prefix)
        $count_sql = "SELECT COUNT(id) FROM {$wpdb->prefix}polytrans_logs WHERE 1=1";

        // Apply filters
        if (!empty($args['level'])) {
            $level = sanitize_text_field($args['level']);
            $sql .= $wpdb->prepare(" AND level = %s", $level);
            $count_sql .= $wpdb->prepare(" AND level = %s", $level);
        }

        if (!empty($args['source'])) {
            $source = sanitize_text_field($args['source']);
            $sql .= $wpdb->prepare(" AND source = %s", $source);
            $count_sql .= $wpdb->prepare(" AND source = %s", $source);
        }

        if (!empty($args['post_id'])) {
            $post_id = intval($args['post_id']);
            $post_pattern = '%' . $wpdb->esc_like('"post_id":' . $post_id) . '%';
            $sql .= $wpdb->prepare(" AND context LIKE %s", $post_pattern);
            $count_sql .= $wpdb->prepare(" AND context LIKE %s", $post_pattern);
        }

        if (!empty($args['search'])) {
            $search = sanitize_text_field($args['search']);
            $sql .= $wpdb->prepare(" AND message LIKE %s", '%' . $wpdb->esc_like($search) . '%');
            $count_sql .= $wpdb->prepare(" AND message LIKE %s", '%' . $wpdb->esc_like($search) . '%');
        }

        if (!empty($args['date_from'])) {
            $date_from = sanitize_text_field($args['date_from']);
            $sql .= $wpdb->prepare(" AND created_at >= %s", $date_from);
            $count_sql .= $wpdb->prepare(" AND created_at >= %s", $date_from);
        }

        if (!empty($args['date_to'])) {
            $date_to = sanitize_text_field($args['date_to']);
            $sql .= $wpdb->prepare(" AND created_at <= %s", $date_to);
            $count_sql .= $wpdb->prepare(" AND created_at <= %s", $date_to);
        }

        // Order: the request only selects one of these fixed clauses, it never reaches the SQL.
        $sql .= self::order_clause($args['orderby'], $args['order']);

        // Pagination
        $page = max(1, intval($args['page']));
        $per_page = max(1, intval($args['per_page']));
        $offset = ($page - 1) * $per_page;

        $sql .= $wpdb->prepare(" LIMIT %d OFFSET %d", $per_page, $offset);

        // Get the total count
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query built with $wpdb->prepare() for all user inputs
        $total_items = $wpdb->get_var($count_sql);

        // Get the logs
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query built with $wpdb->prepare() for all user inputs
        $logs = $wpdb->get_results($sql);
        if ($logs === null) {
            Diagnostics::log("Error fetching logs: " . $wpdb->last_error);
            return [];
        }

        // Process the logs to format context data
        foreach ($logs as &$log) {
            if (!empty($log->context)) {
                $log->context = json_decode($log->context, true);
            } else {
                $log->context = [];
            }
        }

        return [
            'logs' => $logs,
            'total' => intval($total_items),
            'pages' => ceil($total_items / $per_page),
            'page' => $page,
        ];
    }

    /**
     * Clear logs older than a certain number of days
     * 
     * @param int $days Number of days to keep logs (default: 30)
     * @return int Number of logs deleted
     */
    public static function clear_old_logs($days = 30)
    {
        global $wpdb;

        if (!self::logs_table_exists() || !self::is_db_logging_enabled()) {
            return 0;
        }

        $table_name = $wpdb->prefix . 'polytrans_logs';
        $date = gmdate('Y-m-d H:i:s', strtotime('-' . intval($days) . ' days'));

        // Get the date column name (timestamp or created_at)
        $columns = self::get_table_columns($table_name);
        $date_column = in_array('created_at', $columns, true) ? 'created_at' : null;

        // If we can't find a date column, we can't delete by date
        if (!$date_column) {
            Diagnostics::log("Cannot clear logs: No date column found in logs table");
            return 0;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from trusted source ($wpdb->prefix)
        $result = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->prefix}polytrans_logs WHERE created_at < %s",
                $date
            )
        );

        if ($result === false) {
            Diagnostics::log("Error clearing logs: " . $wpdb->last_error);
            return 0;
        }

        return $result;
    }

    /**
     * @return array<string,mixed>
     */
    public static function get_storage_stats($retention_days = null): array
    {
        global $wpdb;

        if (!self::logs_table_exists()) {
            return [
                'total_logs' => 0,
                'old_logs' => 0,
                'total_payload_size' => 0,
                'oldest_created_at' => '',
                'newest_created_at' => '',
                'last_cleanup_at' => (int) get_option('polytrans_logs_cleanup_at', 0),
                'retention_days' => self::get_retention_days($retention_days),
            ];
        }

        $table_name = $wpdb->prefix . 'polytrans_logs';
        $retention_days = self::get_retention_days($retention_days);
        $cutoff = gmdate('Y-m-d H:i:s', strtotime('-' . $retention_days . ' days'));

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Admin maintenance stats for plugin-owned table.
        $row = $wpdb->get_row("SELECT COUNT(*) AS total_logs, COALESCE(SUM(CHAR_LENGTH(message) + COALESCE(CHAR_LENGTH(context), 0)), 0) AS total_payload_size, MIN(created_at) AS oldest_created_at, MAX(created_at) AS newest_created_at FROM {$table_name}", ARRAY_A);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Admin maintenance stats for plugin-owned table.
        $old_logs = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table_name} WHERE created_at < %s", $cutoff));

        return [
            'total_logs' => (int) ($row['total_logs'] ?? 0),
            'old_logs' => $old_logs,
            'total_payload_size' => (int) ($row['total_payload_size'] ?? 0),
            'oldest_created_at' => (string) ($row['oldest_created_at'] ?? ''),
            'newest_created_at' => (string) ($row['newest_created_at'] ?? ''),
            'last_cleanup_at' => (int) get_option('polytrans_logs_cleanup_at', 0),
            'retention_days' => $retention_days,
        ];
    }

    public static function truncate_logs(): int
    {
        global $wpdb;

        if (!self::logs_table_exists()) {
            return 0;
        }

        $stats = self::get_storage_stats();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Manual admin maintenance for plugin-owned table.
        $truncated = $wpdb->query("TRUNCATE TABLE " . $wpdb->prefix . 'polytrans_logs');

        return $truncated !== false ? (int) ($stats['total_logs'] ?? 0) : 0;
    }

    public static function maybe_cleanup_old_logs(): int
    {
        $settings = get_option('polytrans_settings', []);
        // Cleanup is opt-in: a fresh install has no retention setting until it is saved.
        if (!is_array($settings) || !is_numeric($settings['logs_retention_days'] ?? null)) {
            return 0;
        }
        $retention_days = self::get_retention_days($settings['logs_retention_days']);
        $last_cleanup = (int) get_option('polytrans_logs_cleanup_at', 0);
        if ($last_cleanup > 0 && (time() - $last_cleanup) < DAY_IN_SECONDS) {
            return 0;
        }

        update_option('polytrans_logs_cleanup_at', time(), false);
        return self::clear_old_logs($retention_days);
    }

    private static function get_retention_days($days = null): int
    {
        if ($days === null) {
            $settings = get_option('polytrans_settings', []);
            $days = $settings['logs_retention_days'] ?? 30;
        }

        return max(1, min(365, intval($days)));
    }

    /**
     * Create admin interface to view logs
     */
    public static function admin_logs_page()
    {
        // Check if the logs table exists
        $table_exists = self::logs_table_exists();

        // Check if database logging is enabled
        $db_logging_enabled = self::is_db_logging_enabled();

        // Prepare warning message
        $warning_message = '';
        if (!$db_logging_enabled || !$table_exists) {
            if (!$db_logging_enabled) {
                $warning_message = esc_html__('Database logging is currently disabled. Logs are only being written to the WordPress error log and post meta. Enable database logging under Translations → Settings to view logs here.', 'treetank-trans');
            } else {
                $warning_message = esc_html__('Logs database table does not exist. Logs are only being written to the WordPress error log and post meta.', 'treetank-trans');
                $warning_message .= ' <a href="' . esc_url(admin_url('admin.php?page=polytrans-settings')) . '">' . esc_html__('Go to Settings', 'treetank-trans') . '</a>';
            }
        }

        // Prepare success message
        $success_message = '';
        if ($table_exists && isset($_POST['polytrans_clear_logs']) && check_admin_referer('polytrans_clear_logs')) {
            $days = isset($_POST['days']) ? intval($_POST['days']) : 30;
            $deleted = self::clear_old_logs($days);

            $success_message = sprintf(
                /* translators: %d: number of log entries deleted */
                _n(
                    '%d log entry cleared.',
                    '%d log entries cleared.',
                    $deleted,
                    'treetank-trans'
                ),
                $deleted
            );
        }

        // Process filters and pagination
        $current_page = isset($_GET['paged']) ? max(1, intval($_GET['paged'])) : 1;
        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $level = isset($_GET['level']) ? sanitize_text_field(wp_unslash($_GET['level'])) : '';
        $source = isset($_GET['source']) ? sanitize_text_field(wp_unslash($_GET['source'])) : '';
        $post_id = isset($_GET['post_id']) ? intval($_GET['post_id']) : 0;

        // Get logs
        $logs_data = self::get_logs([
            'page' => $current_page,
            'per_page' => 50,
            'search' => $search,
            'level' => $level,
            'source' => $source,
            'post_id' => $post_id
        ]);

        // Generate pagination links
        $top_page_links = paginate_links([
            'base' => add_query_arg('paged', '%#%'),
            'format' => '',
            'prev_text' => '&laquo;',
            'next_text' => '&raquo;',
            'total' => $logs_data['pages'],
            'current' => $current_page,
        ]);

        $top_pagination = '';
        if ($top_page_links) {
            $top_pagination = '<span class="pagination-links">' . $top_page_links . '</span>';
        }

        // Generate bottom pagination
        $bottom_page_links = paginate_links([
            'base' => add_query_arg('paged', '%#%'),
            'format' => '',
            'prev_text' => '&laquo;',
            'next_text' => '&raquo;',
            'total' => $logs_data['pages'],
            'current' => $current_page,
        ]);

        $bottom_pagination = '';
        if ($bottom_page_links) {
            $bottom_pagination = '<span class="pagination-links">' . $bottom_page_links . '</span>';
        }

        // Render template
        TemplateRenderer::display('admin/logs/page.twig', [
            'warning_message' => $warning_message,
            'success_message' => $success_message,
            'current_page' => $current_page,
            'search' => $search,
            'level' => $level,
            'source' => $source,
            'post_id' => $post_id,
            'logs_data' => $logs_data,
            'top_pagination' => $top_pagination,
            'bottom_pagination' => $bottom_pagination,
        ]);
    }

    /**
     * Check if database logging is enabled in settings
     * 
     * @return bool True if database logging is enabled
     */
    public static function is_db_logging_enabled()
    {
        $settings = get_option('polytrans_settings', []);
        // Default to true if not set - backward compatibility
        return isset($settings['enable_db_logging']) ? (bool)$settings['enable_db_logging'] : true;
    }

    /**
     * Check if the logs table exists
     * 
     * @return bool True if the table exists
     */
    public static function logs_table_exists()
    {
        global $wpdb;

        if (!is_object($wpdb) || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'prepare') || !method_exists($wpdb, 'esc_like')) {
            return false;
        }

        $table_name = $wpdb->prefix . 'polytrans_logs';

        // Check if the table exists
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like($table_name))) === $table_name);
    }

    /**
     * Add an entry to the logs
     * Gracefully handles cases where the table doesn't exist or has different structure
     * Always logs to WordPress error log regardless of database settings
     * 
     * @param string $message The log message
     * @param string $level The log level (info, warning, error, debug)
     * @param array $context Additional context for the log
     * @return bool True if successful
     */
    public static function log($message, $level = 'info', $context = [])
    {
        // Always log to WordPress error log
        $context_string = !empty($context) ? ' | Context: ' . wp_json_encode($context) : '';
        Diagnostics::log("[$level] $message $context_string");

        // If database logging is disabled, we're done
        if (!self::is_db_logging_enabled()) {
            return true;
        }

        // Check if the table exists
        if (!self::logs_table_exists()) {
            return false;
        }

        try {
            global $wpdb;
            $table_name = $wpdb->prefix . 'polytrans_logs';

            // Process context data
            $source = !empty($context['source']) ? $context['source'] : 'system';
            $process_id = !empty($context['process_id']) ? (int)$context['process_id'] : 0;
            $post_id = !empty($context['post_id']) ? (int)$context['post_id'] : 0;
            $user_id = get_current_user_id();

            // Format context as JSON
            $context_json = !empty($context) ? wp_json_encode($context) : null;

            // Get the actual columns that exist in the table
            $existing_columns = self::get_table_columns($table_name);

            // If no columns were retrieved, don't try to insert
            if (empty($existing_columns) || is_null($existing_columns)) {
                Diagnostics::log("Could not determine columns for $table_name, skipping database logging");
                return false;
            }

            // Build data array based on available columns only
            $data = [];

            // Map our data to existing columns
            $column_mappings = [
                'created_at' => ['timestamp', 'log_time', 'created_at', 'date'],
                'level' => ['level', 'log_level', 'severity'],
                'message' => ['message', 'log_message', 'content'],
                'context' => ['context', 'data', 'metadata'],
                'source' => ['source', 'log_source'],
                'process_id' => ['process_id', 'pid'],
                'user_id' => ['user_id'],
                'post_id' => ['post_id']
            ];

            // Find the best column matches for our data
            $time_column = self::find_first_match($existing_columns, $column_mappings['created_at']);

            if ($time_column) {
                $data[$time_column] = current_time('mysql');
            }

            $level_column = self::find_first_match($existing_columns, $column_mappings['level']);
            if ($level_column) {
                $data[$level_column] = $level;
            }

            $message_column = self::find_first_match($existing_columns, $column_mappings['message']);
            if ($message_column) {
                $data[$message_column] = $message;
            }

            $context_column = self::find_first_match($existing_columns, $column_mappings['context']);
            if ($context_column && !empty($context)) {
                $data[$context_column] = $context_json;
            }

            $source_column = self::find_first_match($existing_columns, $column_mappings['source']);
            if ($source_column) {
                $data[$source_column] = self::clean_varchar_value($source, 20);
            }

            $process_id_column = self::find_first_match($existing_columns, $column_mappings['process_id']);
            if ($process_id_column) {
                $data[$process_id_column] = $process_id;
            }

            $user_id_column = self::find_first_match($existing_columns, $column_mappings['user_id']);
            if ($user_id_column) {
                $data[$user_id_column] = $user_id;
            }

            $post_id_column = self::find_first_match($existing_columns, $column_mappings['post_id']);
            if ($post_id_column && $post_id > 0) {
                $data[$post_id_column] = $post_id;
            }

            // Insert the log entry if we have data and required columns
            if (!empty($data) && isset($data[$message_column])) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $result = $wpdb->insert($table_name, $data);
                if ($result === false) {
                    Diagnostics::log("Database error when inserting log: " . $wpdb->last_error);
                    return false;
                }
                return true;
            } else {
                Diagnostics::log("Missing required columns for logging to database");
                return false;
            }
        } catch (\Exception $e) {
            Diagnostics::log("Error logging to database: " . $e->getMessage());
            return false;
        }
    }

    /**
     * ORDER BY clause for get_logs(), chosen from fixed SQL fragments.
     *
     * A column or direction cannot be a prepared value (and %i needs WordPress 6.2,
     * above our minimum), so the request value is only used as a lookup key. Anything
     * not in the table falls back to newest first. The id tiebreaker keeps rows with
     * the same timestamp in a stable order across pages.
     *
     * @param mixed $orderby Requested column.
     * @param mixed $order   Requested direction.
     * @return string Clause starting with a space.
     */
    public static function order_clause($orderby, $order): string
    {
        $directions = [
            'ASC' => 'ASC',
            'DESC' => 'DESC',
        ];
        $direction = is_string($order) ? strtoupper($order) : '';
        $direction = $directions[$direction] ?? 'DESC';

        $columns = [
            'id' => 'id',
            'created_at' => 'created_at',
            'level' => 'level',
            'source' => 'source',
            'user_id' => 'user_id',
        ];
        $column = is_string($orderby) && in_array($orderby, array_keys($columns), true)
            ? $columns[$orderby]
            : 'created_at';

        if ($column === 'id') {
            return ' ORDER BY id ' . $direction;
        }

        return ' ORDER BY ' . $column . ' ' . $direction . ', id ' . $direction;
    }

    /**
     * Get all column names for a table
     * 
     * @param string $table Table name
     * @return array Array of column names
     */
    private static function get_table_columns($table)
    {
        global $wpdb;
        static $columns_cache = [];

        // Return from cache if available
        if (isset($columns_cache[$table])) {
            return $columns_cache[$table];
        }

        // Get all columns for this table
        $columns = [];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A table name cannot be a prepared value; it is built from $wpdb->prefix, never from a request. Result cached in $columns_cache above.
        $cols = $wpdb->get_results("SHOW COLUMNS FROM `{$table}`");

        if ($cols) {
            foreach ($cols as $col) {
                $columns[] = $col->Field;
            }
            $columns_cache[$table] = $columns;
            return $columns;
        }

        // Return empty array if table doesn't exist or has no columns
        $columns_cache[$table] = [];
        return [];
    }

    /**
     * Find the first matching column name from a list of possibilities
     * 
     * @param array $existing_columns Columns that exist in the table
     * @param array $possible_columns Possible column names to look for
     * @return string|null First matching column or null if none found
     */
    private static function find_first_match($existing_columns, $possible_columns)
    {
        foreach ($possible_columns as $column) {
            if (in_array($column, $existing_columns, true)) {
                return $column;
            }
        }
        return null;
    }

    /**
     * Check if a column exists in a table
     * 
     * @param string $table Table name
     * @param string $column Column name
     * @return bool True if the column exists
     */
    private static function column_exists($table, $column)
    {
        global $wpdb;
        static $columns_cache = [];

        // Cache the column information to avoid repeated queries
        $cache_key = $table . '_columns';

        if (!isset($columns_cache[$cache_key])) {
            // Get all columns for this table
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A table name cannot be a prepared value; it is built from $wpdb->prefix, never from a request. Result cached in $columns_cache above.
            $cols = $wpdb->get_results("SHOW COLUMNS FROM `{$table}`");
            $columns_cache[$cache_key] = [];

            if ($cols) {
                foreach ($cols as $col) {
                    $columns_cache[$cache_key][] = $col->Field;
                }
            }
        }

        return in_array($column, $columns_cache[$cache_key], true);
    }

    /**
     * AJAX handler for refreshing logs table
     */
    public static function ajax_refresh_logs()
    {
        // Check nonce
        if (!check_ajax_referer('polytrans_refresh_logs', 'nonce', false)) {
            wp_die('Security check failed');
        }

        // Check permissions
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions');
        }

        // Parse the filters from the form data
        $filters = isset($_POST['filters']) ? sanitize_text_field(wp_unslash($_POST['filters'])) : '';
        parse_str($filters, $filter_params);

        // Process filters
        $current_page = isset($filter_params['paged']) ? max(1, intval($filter_params['paged'])) : 1;
        $search = isset($filter_params['s']) ? sanitize_text_field($filter_params['s']) : '';
        $level = isset($filter_params['level']) ? sanitize_text_field($filter_params['level']) : '';
        $source = isset($filter_params['source']) ? sanitize_text_field($filter_params['source']) : '';
        $post_id = isset($filter_params['post_id']) ? intval($filter_params['post_id']) : 0;

        // Get logs
        $logs_data = self::get_logs([
            'page' => $current_page,
            'per_page' => 50,
            'search' => $search,
            'level' => $level,
            'source' => $source,
            'post_id' => $post_id
        ]);

        // Generate table HTML using Twig
        $html = self::render_logs_table($logs_data, $current_page, $search, $level, $source, $post_id);

        // Generate top pagination HTML (same as bottom, but for top nav)
        $base_url = admin_url('admin.php');
        $args = ['page' => 'polytrans-logs'];
        if (!empty($search)) {
            $args['s'] = $search;
        }
        if (!empty($level)) {
            $args['level'] = $level;
        }
        if (!empty($source)) {
            $args['source'] = $source;
        }
        if (!empty($post_id)) {
            $args['post_id'] = $post_id;
        }
        $base_url = add_query_arg($args, $base_url);
        
        $top_page_links = paginate_links([
            'base' => add_query_arg('paged', '%#%', $base_url),
            'format' => '',
            'prev_text' => '&laquo;',
            'next_text' => '&raquo;',
            'total' => $logs_data['pages'],
            'current' => $current_page,
        ]);
        
        $top_pagination_html = '';
        if ($top_page_links) {
            $top_pagination_html = '<span class="pagination-links">' . $top_page_links . '</span>';
        }

        wp_send_json_success([
            'html' => $html,
            'current_page' => $current_page,
            'total_pages' => $logs_data['pages'],
            'top_pagination' => $top_pagination_html
        ]);
    }

    /**
     * Render just the logs table (for AJAX refresh)
     */
    private static function render_logs_table($logs_data, $current_page, $search = '', $level = '', $source = '', $post_id = 0)
    {
        // Build the base URL for pagination with all current filters
        $base_url = admin_url('admin.php');
        $args = ['page' => 'polytrans-logs'];

        if (!empty($search)) {
            $args['s'] = $search;
        }
        if (!empty($level)) {
            $args['level'] = $level;
        }
        if (!empty($source)) {
            $args['source'] = $source;
        }
        if (!empty($post_id)) {
            $args['post_id'] = $post_id;
        }

        $base_url = add_query_arg($args, $base_url);

        $page_links = paginate_links([
            'base' => add_query_arg('paged', '%#%', $base_url),
            'format' => '',
            'prev_text' => '&laquo;',
            'next_text' => '&raquo;',
            'total' => $logs_data['pages'],
            'current' => $current_page,
        ]);

        $bottom_pagination = '';
        if ($page_links) {
            $bottom_pagination = '<span class="pagination-links">' . $page_links . '</span>';
        }

        // Render table template
        return TemplateRenderer::render('admin/logs/table.twig', [
            'logs_data' => $logs_data,
            'bottom_pagination' => $bottom_pagination,
        ], false); // Don't enqueue assets for AJAX responses
    }
}
