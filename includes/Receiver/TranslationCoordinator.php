<?php

namespace PolyTrans\Receiver;

use PolyTrans\Core\ContentWriter;
use PolyTrans\Core\LogsManager;
use PolyTrans\Core\WriteScope;

/**
 * Coordinates the translation process by orchestrating all translation managers.
 */

if (!defined('ABSPATH')) {
    exit;
}

class TranslationCoordinator
{
    private $validator;
    private $post_creator;
    private $metadata_manager;
    private $taxonomy_manager;
    private $language_manager;
    private $notification_manager;
    private $status_manager;
    private $media_manager;

    public function __construct()
    {
        $this->validator = new Managers\RequestValidator();
        $this->post_creator = new Managers\PostCreator();
        $this->metadata_manager = new Managers\MetadataManager();
        $this->taxonomy_manager = new Managers\TaxonomyManager();
        $this->language_manager = new Managers\LanguageManager();
        $this->notification_manager = new Managers\NotificationManager();
        $this->status_manager = new Managers\StatusManager();
        $this->media_manager = new Managers\MediaManager();
    }

    /**
     * Processes a complete translation request.
     * 
     * @param array $params Translation request parameters
     * @return array Result with success status and data
     */
    public function process_translation(array $params)
    {
        try {
            // Validate the request
            $validation_result = $this->validator->validate($params);
            if (is_wp_error($validation_result)) {
                return [
                    'success' => false,
                    'error' => $validation_result->get_error_message(),
                    'code' => $validation_result->get_error_code()
                ];
            }

            $translated = $params['translated'];
            $source_language = $params['source_language'];
            $target_language = $params['target_language'];
            $original_post_id = $params['original_post_id'];

            // Check if this is an ephemeral post (e.g., for after_workflows dispatch mode)
            // Ephemeral posts skip notifications and status updates since they'll be deleted
            $is_ephemeral = $params['ephemeral'] ?? false;

            // In "update" mode the existing translation for this language is refreshed
            // instead of creating a new post. Ephemeral posts are scratch copies for
            // after-workflows dispatch and are always created.
            $existing_post_id = $is_ephemeral ? 0 : Managers\TargetPostResolver::resolve($original_post_id, $target_language);
            $updated_existing = $existing_post_id > 0;

            // Written as the person who last saved the original, not as nobody: every
            // write below (insert, then status/author/slug updates) runs the content
            // through kses, which strips iframes and scripts for nobody. See ContentWriter.
            $writer_id = ContentWriter::resolve($original_post_id, $existing_post_id);
            $new_post_id = WriteScope::run($writer_id, $writer_id, function () use ($updated_existing, $existing_post_id, $original_post_id, $source_language, $target_language, $translated, $is_ephemeral) {
                if ($updated_existing) {
                    return $this->update_existing_translation($existing_post_id, $original_post_id, $source_language, $target_language, $translated);
                }

                $created_post_id = $this->post_creator->create_post($translated, $original_post_id);
                if (is_wp_error($created_post_id)) {
                    return $created_post_id;
                }

                // Setup all post properties and relationships
                // For ephemeral posts, skip relationship setup (receiver will handle final relationships)
                $this->setup_translated_post($created_post_id, $original_post_id, $source_language, $target_language, $translated, $is_ephemeral);

                // Set slug AFTER all setup — wp_update_post calls in setup_translated_post clear post_name
                $this->apply_translated_slug($created_post_id, $original_post_id, $translated);

                return $created_post_id;
            });

            if (is_wp_error($new_post_id)) {
                if ($updated_existing || !$is_ephemeral) {
                    $this->status_manager->mark_as_failed($original_post_id, $target_language, $new_post_id->get_error_message());
                }
                return [
                    'success' => false,
                    'error' => ($updated_existing ? 'Could not update translated post: ' : 'Could not create translated post: ')
                        . $new_post_id->get_error_message()
                ];
            }

            $final_status = 'completed';

            // Skip notifications and status updates for ephemeral posts
            if (!$is_ephemeral) {
                // Check notification timing setting
                $settings = get_option('polytrans_settings', []);
                $notification_timing = $settings['notification_timing'] ?? 'after_workflows';

                if ($notification_timing === 'immediate') {
                    // Send notifications immediately (before workflows)
                    $final_status = $this->notification_manager->handle_notifications(
                        $new_post_id,
                        $original_post_id,
                        $target_language
                    );
                    LogsManager::log("Sent immediate notifications for post $new_post_id", "info");
                }
                // If 'after_workflows', notifications will be sent by TranslationReceiverExtension

                // Note: We do NOT update status to 'completed' here anymore.
                // Status will be updated by TranslationReceiverExtension AFTER workflows complete.
                // This allows the UI to show "post_processing" status while workflows run.
            } else {
                LogsManager::log("Skipping notifications and status updates for ephemeral post $new_post_id", "info");
            }

            LogsManager::log("Translation processing completed successfully for post $new_post_id", "info");

            return [
                'success' => true,
                'created_post_id' => $new_post_id,
                'updated_existing' => $updated_existing,
                'status' => $final_status
            ];
        } catch (\Exception $e) {
            $error_message = 'Translation processing failed: ' . $e->getMessage();
            LogsManager::log("$error_message", "info");

            if (isset($original_post_id) && isset($target_language)) {
                $this->status_manager->mark_as_failed($original_post_id, $target_language, $error_message);
            }

            return [
                'success' => false,
                'error' => $error_message
            ];
        }
    }

    /**
     * Sets the translated slug (and Permalink Manager URI) on a newly created post.
     *
     * Runs after all setup, because the wp_update_post() calls in
     * setup_translated_post() clear post_name.
     *
     * @param int   $new_post_id      New translated post ID
     * @param int   $original_post_id Original post ID
     * @param array $translated       Translated content data
     */
    private function apply_translated_slug($new_post_id, $original_post_id, array $translated)
    {
        if (!empty($translated['slug'])) {
            global $wpdb;
            $sanitized_slug = sanitize_title($translated['slug']);
            $wpdb->update($wpdb->posts, ['post_name' => $sanitized_slug], ['ID' => $new_post_id]);
            clean_post_cache($new_post_id);

            // Permalink Manager keeps its own URI per post. When the original has a custom one,
            // give the translation the same shape with the translated slug — through Permalink
            // Manager's API, never by writing its option, and only while it is active.
            $pm_api = 'Permalink_Manager_URI_Functions';
            $original_uri = (class_exists($pm_api) && method_exists($pm_api, 'get_single_uri') && method_exists($pm_api, 'save_single_uri'))
                ? (string) $pm_api::get_single_uri($original_post_id, false, true)
                : '';
            if ($original_uri !== '') {
                $original_parts = explode('/', $original_uri);
                $original_parts[count($original_parts) - 1] = $sanitized_slug;

                // Swap language prefix only if original URI already has one (Polylang adds prefix automatically)
                $lang = function_exists('pll_get_post_language') ? pll_get_post_language($new_post_id, 'slug') : '';
                $original_lang = function_exists('pll_get_post_language') ? pll_get_post_language($original_post_id, 'slug') : '';
                if ($lang && $original_lang && $original_parts[0] === $original_lang) {
                    $original_parts[0] = $lang;
                }

                // Swap category slugs with their translations
                if (function_exists('pll_get_term_translations') && count($original_parts) > 2) {
                    // Try to find and replace category slugs in the URI
                    $original_categories = wp_get_post_categories($original_post_id, ['fields' => 'all']);
                    foreach ($original_categories as $cat) {
                        $cat_translations = pll_get_term_translations($cat->term_id);
                        if (isset($cat_translations[$lang])) {
                            $translated_cat = get_term($cat_translations[$lang]);
                            if ($translated_cat && !is_wp_error($translated_cat)) {
                                // Replace original category slug with translated one
                                $key = array_search($cat->slug, $original_parts);
                                if ($key !== false) {
                                    $original_parts[$key] = $translated_cat->slug;
                                }
                            }
                        }
                    }
                }

                /**
                 * Filters the Permalink Manager URI given to a new translation.
                 *
                 * Return an empty string to leave the translation's URI to Permalink Manager.
                 *
                 * @param string $uri              URI built from the original's, with the translated slug.
                 * @param int    $new_post_id      The translation.
                 * @param int    $original_post_id The original post.
                 * @param string $original_uri     The original's Permalink Manager URI.
                 */
                $translated_uri = (string) apply_filters('polytrans_permalink_manager_uri', implode('/', $original_parts), $new_post_id, $original_post_id, $original_uri);
                if ($translated_uri !== '') {
                    $pm_api::save_single_uri($new_post_id, $translated_uri, false, true);
                }

                LogsManager::log("Set translated slug to '{$sanitized_slug}' for post {$new_post_id}", "info", [
                    'source' => 'translation_coordinator',
                    'permalink_manager_uri' => $translated_uri,
                ]);
            } else {
                LogsManager::log("Set translated slug to '{$sanitized_slug}' for post {$new_post_id}", "info", [
                    'source' => 'translation_coordinator',
                ]);
            }
        }
    }

    /**
     * Refreshes an existing translation with newly translated content.
     *
     * Writes title, content, excerpt and translated meta, rewrites the translation
     * markers and keeps the post in the original's Polylang group. Status, slug,
     * author, taxonomies and featured image are left as they are.
     *
     * @return int|\WP_Error Post ID or error
     */
    private function update_existing_translation($post_id, $original_post_id, $source_language, $target_language, array $translated)
    {
        $result = $this->post_creator->update_post($post_id, $translated);
        if (is_wp_error($result)) {
            return $result;
        }

        $this->metadata_manager->update_metadata($post_id, $original_post_id, $source_language, $translated);
        $this->language_manager->relink_existing($post_id, $original_post_id, $target_language);

        LogsManager::log("Updated existing translation $post_id ($target_language) from post $original_post_id", "info", [
            'source' => 'translation_coordinator',
            'original_post_id' => $original_post_id,
            'translated_post_id' => $post_id,
            'target_language' => $target_language,
        ]);

        return $post_id;
    }

    /**
     * Sets up all properties for the translated post.
     *
     * @param int $new_post_id New translated post ID
     * @param int $original_post_id Original post ID
     * @param string $source_language Source language code
     * @param string $target_language Target language code
     * @param array $translated Translated content data
     * @param bool $is_ephemeral Whether this is an ephemeral post (skip relationship setup)
     */
    private function setup_translated_post(
        $new_post_id,
        $original_post_id,
        $source_language,
        $target_language,
        $translated,
        $is_ephemeral = false
    ) {
        // Setup metadata (translation markers and copied meta)
        $this->metadata_manager->setup_metadata($new_post_id, $original_post_id, $source_language, $translated);

        // Setup taxonomies (categories and tags)
        $this->taxonomy_manager->setup_taxonomies($new_post_id, $original_post_id, $target_language);

        // Setup language and status
        // For ephemeral posts, only set language but skip relationships (receiver handles final setup)
        $this->language_manager->setup_language_and_status($new_post_id, $original_post_id, $target_language, $is_ephemeral);

        // Setup featured image with translated metadata
        $featured_image_data = $translated['featured_image'] ?? null;
        if ($featured_image_data) {
            // Handle legacy format: if featured_image is a string (ID), convert to array format
            if (is_string($featured_image_data) || is_numeric($featured_image_data)) {
                $attachment_id = (int) $featured_image_data;
                $attachment = get_post($attachment_id);
                if ($attachment) {
                    $featured_image_data = [
                        'id' => $attachment_id,
                        'alt' => get_post_meta($attachment_id, '_wp_attachment_image_alt', true),
                        'title' => $attachment->post_title,
                        'caption' => $attachment->post_excerpt,
                        'description' => $attachment->post_content,
                        'filename' => basename(get_attached_file($attachment_id))
                    ];
                } else {
                    LogsManager::log("Featured image ID $attachment_id not found, skipping", "warning", [
                        'post_id' => $new_post_id,
                        'attachment_id' => $attachment_id
                    ]);
                    $featured_image_data = null;
                }
            }
            
            if ($featured_image_data && isset($featured_image_data['id'])) {
                $this->media_manager->setup_featured_image(
                    $new_post_id,
                    $original_post_id,
                    $target_language,
                    $featured_image_data
                );
            } else {
                LogsManager::log("Invalid featured image data format for post $new_post_id", "warning", [
                    'featured_image_data' => $featured_image_data
                ]);
            }
        } else {
            LogsManager::log("No featured image data provided for post $new_post_id", "info", $translated);
        }
    }

    /**
     * Gets the status manager for external access.
     * 
     * @return PolyTrans_Translation_Status_Manager
     */
    public function get_status_manager()
    {
        return $this->status_manager;
    }
}
