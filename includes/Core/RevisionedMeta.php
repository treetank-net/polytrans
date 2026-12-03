<?php

namespace PolyTrans\Core;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Revisioned Meta
 *
 * Puts selected post meta keys under WordPress revisions, so a value a workflow
 * writes (a review, a summary, any variable) has a history next to the content.
 *
 * WordPress 6.4 does the storage itself once a key is returned from the
 * `wp_post_revision_meta_keys` filter: it copies the key to every new revision,
 * counts a changed value as a change worth a revision, and restores it with the
 * revision. What core does not do is show such keys on the revision comparison
 * screen, so they are added there as extra fields, the way ACF shows its fields
 * (only on that screen, because the same filter also drives saving and restoring).
 *
 * Core only makes a revision when the post itself is saved. A workflow step that
 * writes only meta would leave no trace, so WorkflowOutputProcessor calls
 * maybe_save_revision() after writing a listed key.
 *
 * The list of keys is a PolyTrans setting: one exact key per line.
 */
final class RevisionedMeta
{
    /** Key of the list inside the polytrans_settings option. */
    const SETTING = 'revisioned_meta_keys';

    /** First WordPress version with revisioned post meta. */
    const MIN_WP_VERSION = '6.4';

    /**
     * Hook into WordPress. Does nothing on WordPress older than 6.4.
     */
    public static function register(): void
    {
        if (!self::is_supported()) {
            return;
        }

        add_filter('wp_post_revision_meta_keys', [self::class, 'filter_meta_keys']);
        add_filter('_wp_post_revision_fields', [self::class, 'filter_revision_fields'], 10, 2);
    }

    /**
     * Whether this WordPress revisions post meta.
     */
    public static function is_supported(): bool
    {
        return version_compare((string) get_bloginfo('version'), self::MIN_WP_VERSION, '>=');
    }

    /**
     * Normalise the textarea value: one key per line, trimmed, characters a meta key
     * written by a workflow cannot contain stripped, empty lines and duplicates dropped.
     *
     * @param string $raw Textarea value.
     * @return string Keys joined with "\n".
     */
    public static function sanitize_keys($raw): string
    {
        return implode("\n", self::parse_keys((string) $raw));
    }

    /**
     * @param string $raw Stored or submitted list.
     * @return string[]
     */
    public static function parse_keys(string $raw): array
    {
        $keys = [];
        foreach (preg_split('/\R/', $raw) as $line) {
            // Same rule as WorkflowOutputProcessor::sanitize_meta_key_preserving_case().
            $key = preg_replace('/[^A-Za-z0-9_\-]/', '', trim($line));
            if ($key !== '' && !in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Keys configured in the PolyTrans settings.
     *
     * @return string[]
     */
    public static function get_keys(): array
    {
        $settings = get_option('polytrans_settings', []);
        $raw = is_array($settings) ? ($settings[self::SETTING] ?? '') : '';

        return self::parse_keys((string) $raw);
    }

    /**
     * Filter: wp_post_revision_meta_keys.
     *
     * @param array $keys Keys other code already revisions.
     * @return array
     */
    public static function filter_meta_keys($keys): array
    {
        $keys = is_array($keys) ? $keys : [];

        return array_values(array_unique(array_merge($keys, self::get_keys())));
    }

    /**
     * Filter: _wp_post_revision_fields.
     *
     * @param array        $fields Revision fields (key => label).
     * @param array|object $post   Post being compared or saved.
     * @return array
     */
    public static function filter_revision_fields($fields, $post = null)
    {
        global $pagenow;

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check of which screen is rendering; nothing is changed here.
        $request = ['action' => isset($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : ''];

        return self::add_revision_fields(is_array($fields) ? $fields : [], self::is_revision_screen((string) $pagenow, $request));
    }

    /**
     * Add the configured keys as revision fields, and the filters that supply their
     * values, when the revision comparison is being rendered.
     *
     * @param array $fields          Revision fields (key => label).
     * @param bool  $revision_screen Whether the comparison is being rendered.
     * @return array
     */
    public static function add_revision_fields(array $fields, bool $revision_screen): array
    {
        if (!$revision_screen) {
            return $fields;
        }

        foreach (self::get_keys() as $key) {
            if (isset($fields[$key])) {
                continue;
            }
            $fields[$key] = $key;
            add_filter("_wp_post_revision_field_{$key}", [self::class, 'revision_field_value'], 10, 4);
        }

        return $fields;
    }

    /**
     * The revision screen (revision.php) and its diff AJAX call, but not a restore:
     * restoring copies every revision field into wp_update_post(), and the meta is
     * already restored by core.
     *
     * @param string $pagenow Current admin page.
     * @param array  $request Request with 'action'.
     */
    public static function is_revision_screen(string $pagenow, array $request): bool
    {
        $action = (string) ($request['action'] ?? '');

        if ($pagenow === 'revision.php') {
            return $action !== 'restore';
        }

        return $pagenow === 'admin-ajax.php' && $action === 'get-revision-diffs';
    }

    /**
     * Filter: _wp_post_revision_field_{$key}. Value of the key stored on the revision.
     *
     * @param mixed       $value     Value core found on the post object.
     * @param string      $field     Meta key.
     * @param object|null $post      Revision (or post) being compared.
     * @param string|bool $direction 'from' or 'to'.
     */
    public static function revision_field_value($value, $field, $post = null, $direction = false): string
    {
        if (!is_object($post) || empty($post->ID)) {
            return '';
        }

        return self::format_value(get_metadata('post', (int) $post->ID, (string) $field, true));
    }

    /**
     * Text for the diff: strings as they are, arrays and objects as pretty JSON.
     *
     * @param mixed $value Meta value.
     */
    public static function format_value($value): string
    {
        if (is_array($value) || is_object($value)) {
            return (string) wp_json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return (string) $value;
    }

    /**
     * Whether any of the written keys is configured.
     *
     * @param string[] $written_keys Keys just written.
     */
    public static function should_save_revision(array $written_keys): bool
    {
        return (bool) array_intersect($written_keys, self::get_keys());
    }

    /**
     * Save a revision after a workflow wrote meta, if a written key is configured.
     * Core skips the revision when nothing changed, so an identical value adds none.
     * Runs as the current user, which is the attributed user inside a workflow write.
     *
     * @param int      $post_id      Post the meta was written to.
     * @param string[] $written_keys Keys just written.
     */
    public static function maybe_save_revision(int $post_id, array $written_keys): void
    {
        if ($post_id <= 0 || !self::is_supported() || !self::should_save_revision($written_keys)) {
            return;
        }

        if (function_exists('wp_save_post_revision')) {
            wp_save_post_revision($post_id);
        }
    }
}
