<?php

namespace PolyTrans\Core;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Runs one post write on behalf of a real person, without changing the current user.
 *
 * Translations and workflow writes often run with nobody logged in (the background
 * loopback, the receiver endpoint). Two things WordPress derives from the current user
 * matter for them, and this class supplies each one directly:
 *
 * - Markup. For a user without `unfiltered_html` WordPress passes post fields (and the
 *   footnotes meta) through kses, which strips iframes, scripts and embeds. When the
 *   person the write is done for has `unfiltered_html`, kses is lifted for this one
 *   write and re-initialised for the actual current user afterwards. When they do not,
 *   kses stays exactly as it is.
 * - Credit. A revision takes its author from the current user. Revisions created inside
 *   the scope are credited to the given user instead.
 * - Pending slugs. WordPress blanks the slug of a pending post when the current user
 *   cannot publish it; see keep_pending_slug().
 *
 * Nothing else changes: capability checks, other plugins and every later line of the
 * request still see the real current user (usually nobody). The plugin used to get
 * both effects by switching the current user with wp_set_current_user(); that also
 * lent the other user's capabilities to everything in between, which the WordPress.org
 * review rightly flagged.
 *
 * Deciding *who* the write is done for stays with the caller (ContentWriter, the
 * workflow's attribution user, a post's author).
 */
class WriteScope
{
    /**
     * @param int      $markup_user User whose `unfiltered_html` decides whether kses applies; 0 = unchanged.
     * @param int      $credit_user User credited as the author of revisions made in the scope; 0 = unchanged.
     * @param callable $write       The write.
     * @return mixed Whatever $write returns.
     */
    public static function run(int $markup_user, int $credit_user, callable $write)
    {
        $lift_kses = $markup_user > 0
            && !current_user_can('unfiltered_html')
            && user_can($markup_user, 'unfiltered_html')
            && false !== has_filter('content_save_pre', 'wp_filter_post_kses');

        $credit_user = $credit_user !== get_current_user_id() ? $credit_user : 0;
        $post_data = null;
        if ($credit_user > 0 || $markup_user > 0) {
            $post_data = static function ($data, $postarr = []) use ($credit_user, $markup_user) {
                if (!is_array($data)) {
                    return $data;
                }
                if ($credit_user > 0 && ($data['post_type'] ?? '') === 'revision') {
                    $data['post_author'] = $credit_user;
                }

                return self::keep_pending_slug($data, is_array($postarr) ? $postarr : [], $markup_user);
            };
            add_filter('wp_insert_post_data', $post_data, PHP_INT_MAX, 2);
        }

        if ($lift_kses) {
            kses_remove_filters();
            if (function_exists('_wp_footnotes_remove_filters')) {
                _wp_footnotes_remove_filters();
            }
            // WP 7.0+: block custom CSS is stripped for users without edit_css, which
            // maps to unfiltered_html. Hooked to set_current_user like kses.
            if (function_exists('wp_custom_css_remove_filters')) {
                wp_custom_css_remove_filters();
            }
        }

        try {
            return $write();
        } finally {
            if ($lift_kses) {
                // The same functions WordPress runs on `init` and `set_current_user`:
                // filters come back exactly as the real current user needs them.
                kses_init();
                if (function_exists('_wp_footnotes_kses_init')) {
                    _wp_footnotes_kses_init();
                }
                if (function_exists('wp_custom_css_kses_init')) {
                    wp_custom_css_kses_init();
                }
            }
            if ($post_data !== null) {
                remove_filter('wp_insert_post_data', $post_data, PHP_INT_MAX);
            }
        }
    }

    /**
     * Undo WordPress blanking the slug of a pending post.
     *
     * wp_insert_post() empties `post_name` of a pending post when the *current* user
     * cannot publish it ("contributors may not choose slugs"). With nobody logged in that
     * hit every write to a pending translation, transliterated slugs included. The slug
     * is kept when the person the write is done for could publish the post.
     *
     * @param array $data    Sanitised post data about to be saved.
     * @param array $postarr The array passed to wp_insert_post().
     * @return array
     */
    private static function keep_pending_slug(array $data, array $postarr, int $markup_user): array
    {
        $post_id = (int) ($postarr['ID'] ?? 0);
        $requested = (string) ($postarr['post_name'] ?? '');

        if ($markup_user <= 0 || $requested === ''
            || ($data['post_status'] ?? '') !== 'pending' || ($data['post_name'] ?? '') !== ''
        ) {
            return $data;
        }

        // The same capabilities wp_insert_post() checks: the primitive one for a new
        // post, the meta capability for an update.
        if ($post_id > 0) {
            $may_publish = static fn ($user) => user_can($user, 'publish_post', $post_id);
            $current_may_publish = current_user_can('publish_post', $post_id);
        } else {
            $type = get_post_type_object((string) ($data['post_type'] ?? 'post'));
            if (!$type) {
                return $data;
            }
            $may_publish = static fn ($user) => user_can($user, $type->cap->publish_posts);
            $current_may_publish = current_user_can($type->cap->publish_posts);
        }

        if ($current_may_publish || !$may_publish($markup_user)) {
            return $data;
        }

        $data['post_name'] = wp_unique_post_slug(
            sanitize_title($requested),
            $post_id,
            'pending',
            (string) ($data['post_type'] ?? 'post'),
            (int) ($data['post_parent'] ?? 0)
        );

        return $data;
    }
}
