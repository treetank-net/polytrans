<?php

declare(strict_types=1);

use PolyTrans\PostProcessing\WorkflowOutputProcessor;

if (!function_exists('get_current_user_id')) {
    function get_current_user_id()
    {
        return $GLOBALS['polytrans_test_current_user'] ?? 1;
    }
}

if (!function_exists('get_post')) {
    function get_post($post_id)
    {
        return $GLOBALS['polytrans_test_posts'][$post_id] ?? null;
    }
}

if (!function_exists('update_post_meta')) {
    function update_post_meta($post_id, $meta_key, $meta_value)
    {
        $GLOBALS['polytrans_test_post_meta'][$post_id][$meta_key] = [$meta_value];
        return true;
    }
}

if (!function_exists('get_post_meta')) {
    function get_post_meta($post_id, $key = '', $single = false)
    {
        $meta = $GLOBALS['polytrans_test_post_meta'][$post_id] ?? [];

        if ($key === '') {
            return $meta;
        }

        $values = $meta[$key] ?? [];
        if ($single) {
            return $values[0] ?? '';
        }

        return $values;
    }
}

if (!function_exists('maybe_unserialize')) {
    function maybe_unserialize($value)
    {
        return $value;
    }
}

if (!function_exists('get_userdata')) {
    function get_userdata($user_id)
    {
        return (object) [
            'display_name' => 'Test User',
            'user_email' => 'test@example.com',
        ];
    }
}

if (!function_exists('get_the_category')) {
    function get_the_category($post_id)
    {
        return [];
    }
}

if (!function_exists('get_the_tags')) {
    function get_the_tags($post_id)
    {
        return [];
    }
}

if (!function_exists('has_post_thumbnail')) {
    function has_post_thumbnail($post_id)
    {
        return false;
    }
}

if (!function_exists('get_permalink')) {
    function get_permalink($post_id)
    {
        return 'https://example.com/post-' . $post_id;
    }
}

if (!function_exists('get_edit_post_link')) {
    function get_edit_post_link($post_id)
    {
        return 'https://example.com/wp-admin/post.php?post=' . $post_id;
    }
}

if (!function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags($text)
    {
        return strip_tags((string) $text);
    }
}

// --- Atrybucja: śledzimy każdą podmianę użytkownika, żeby dało się sprawdzić zakres. ---

if (!function_exists('wp_set_current_user')) {
    function wp_set_current_user($user_id)
    {
        $GLOBALS['polytrans_test_current_user'] = (int) $user_id;
        $GLOBALS['polytrans_test_user_swaps'][] = (int) $user_id;

        return (object) ['ID' => (int) $user_id];
    }
}

// Core\WriteScope needs these. add_filter() records hook names in the same global as
// RevisionedMetaTest's stub, so assertions hold whichever file defines it first.
if (!function_exists('add_filter')) {
    function add_filter($hook_name, $callback, $priority = 10, $accepted_args = 1)
    {
        $GLOBALS['polytrans_test_added_filters'][] = $hook_name;
        return true;
    }
}

if (!function_exists('remove_filter')) {
    function remove_filter($hook_name, $callback, $priority = 10)
    {
        return true;
    }
}

if (!function_exists('has_filter')) {
    function has_filter($hook_name, $callback = false)
    {
        return false;
    }
}

if (!function_exists('current_user_can')) {
    function current_user_can($capability, ...$args)
    {
        return in_array($capability, $GLOBALS['polytrans_test_current_caps'] ?? [], true);
    }
}

// get_user_by() is stubbed by whichever unit-test file happens to declare it first
// (MetadataManagerTest does), so this file must not assume which user object comes back.
// What it does control is the capability answer, which is the branch under test.
if (!function_exists('user_can')) {
    function user_can($user, $capability, ...$args)
    {
        return (bool) ($GLOBALS['polytrans_test_user_can'] ?? false);
    }
}

beforeEach(function () {
    $GLOBALS['polytrans_test_posts'] = [
        123 => (object) [
            'ID' => 123,
            'post_author' => 1,
            'post_title' => 'Translated title',
            'post_content' => 'Translated content',
            'post_excerpt' => '',
            'post_name' => 'translated-title',
            'post_status' => 'draft',
            'post_type' => 'post',
            'post_date' => '2026-04-24 10:00:00',
            'post_date_gmt' => '2026-04-24 08:00:00',
            'post_modified' => '2026-04-24 10:00:00',
            'post_modified_gmt' => '2026-04-24 08:00:00',
            'post_parent' => 0,
            'menu_order' => 0,
            'comment_status' => 'closed',
            'ping_status' => 'closed',
        ],
    ];
    $GLOBALS['polytrans_test_post_meta'] = [
        123 => [],
    ];
    $GLOBALS['polytrans_test_current_user'] = 7;   // who actually made the request
    $GLOBALS['polytrans_test_user_swaps'] = [];
    $GLOBALS['polytrans_test_added_filters'] = [];
    $GLOBALS['polytrans_test_user_can'] = false;   // each test states what it needs
});

it('preserves uppercase post meta keys in production context refresh', function () {
    $processor = WorkflowOutputProcessor::get_instance();

    $result = $processor->process_step_outputs(
        [
            'success' => true,
            'data' => [
                'ai_response' => 'Review notes from the first assistant step.',
            ],
        ],
        [
            [
                'type' => 'update_post_meta',
                'source_variable' => 'ai_response',
                'target' => 'TRANSLATION_REVIEW',
            ],
        ],
        [
            'translated_post_id' => 123,
            'target_language' => 'pl',
        ],
        false
    );

    expect($result['success'])->toBeTrue();
    expect($GLOBALS['polytrans_test_post_meta'][123])->toHaveKey('TRANSLATION_REVIEW');
    expect($GLOBALS['polytrans_test_post_meta'][123])->not->toHaveKey('translation_review');
    expect($result['updated_context']['translated']['meta']['TRANSLATION_REVIEW'])
        ->toBe('Review notes from the first assistant step.');
});


/*
 * Atrybucja tylko podpisuje zmianę — nie zmienia bieżącego użytkownika.
 *
 * Dawniej zapis szedł przez wp_set_current_user(), co pożyczało też uprawnienia
 * wskazanego użytkownika (redaktor mógł wskazać admina; review WordPress.org 2026-12).
 * Teraz Core\WriteScope ustawia tylko autora rewizji filtrem wp_insert_post_data.
 * Stub wp_set_current_user() wyżej zostaje jako czujka: każde wywołanie to błąd.
 */

it('credits the attributed user without switching the current user', function () {
    $GLOBALS['polytrans_test_user_can'] = true;
    $processor = WorkflowOutputProcessor::get_instance();

    $result = $processor->process_step_outputs(
        ['success' => true, 'data' => ['ai_response' => 'Notes']],
        [['type' => 'update_post_meta', 'source_variable' => 'ai_response', 'target' => 'NOTES']],
        ['translated_post_id' => 123, 'target_language' => 'pl'],
        false,
        ['name' => 'W', 'attribution_user' => 42]
    );

    expect($result['success'])->toBeTrue();
    expect($GLOBALS['polytrans_test_user_swaps'])->toBe([]);
    expect(get_current_user_id())->toBe(7);
    // The credit is a scoped filter on the revision's post_author.
    expect($GLOBALS['polytrans_test_added_filters'])->toContain('wp_insert_post_data');
});

it('ignores an attribution user who cannot edit the post', function () {
    $GLOBALS['polytrans_test_user_can'] = false;
    $processor = WorkflowOutputProcessor::get_instance();

    $result = $processor->process_step_outputs(
        ['success' => true, 'data' => ['ai_response' => 'Notes']],
        [['type' => 'update_post_meta', 'source_variable' => 'ai_response', 'target' => 'NOTES']],
        ['translated_post_id' => 123, 'target_language' => 'pl'],
        false,
        ['name' => 'W', 'attribution_user' => 42]
    );

    // The write still happens, credited to the requesting user as WordPress would.
    expect($result['success'])->toBeTrue();
    expect($GLOBALS['polytrans_test_user_swaps'])->toBe([]);
    expect($GLOBALS['polytrans_test_added_filters'])->not->toContain('wp_insert_post_data');
    expect(get_current_user_id())->toBe(7);
});

it('applies no write scope in test mode', function () {
    $GLOBALS['polytrans_test_user_can'] = true;
    $processor = WorkflowOutputProcessor::get_instance();

    $processor->process_step_outputs(
        ['success' => true, 'data' => ['ai_response' => 'Notes']],
        [['type' => 'update_post_meta', 'source_variable' => 'ai_response', 'target' => 'NOTES']],
        ['translated_post_id' => 123, 'target_language' => 'pl'],
        true,
        ['name' => 'W', 'attribution_user' => 42]
    );

    expect($GLOBALS['polytrans_test_user_swaps'])->toBe([]);
    expect($GLOBALS['polytrans_test_added_filters'])->not->toContain('wp_insert_post_data');
});

/*
 * update_post_meta_object: one action for a reply whose meta keys vary per post
 * (assets of different types), and polytrans_workflow_change as the last word.
 */

it('writes every scalar key of a meta object', function () {
    $processor = WorkflowOutputProcessor::get_instance();

    $result = $processor->process_step_outputs(
        ['success' => true, 'data' => ['meta' => ['tta_f_headline' => 'Neu', 'tta_f_cta' => 'Los', 'nested' => ['x' => 1]]]],
        [['type' => 'update_post_meta_object', 'source_variable' => 'meta']],
        ['translated_post_id' => 123, 'target_language' => 'de'],
        false
    );

    expect($result['success'])->toBeTrue();
    expect($GLOBALS['polytrans_test_post_meta'][123]['tta_f_headline'])->toBe(['Neu']);
    expect($GLOBALS['polytrans_test_post_meta'][123]['tta_f_cta'])->toBe(['Los']);
    expect($GLOBALS['polytrans_test_post_meta'][123])->not->toHaveKey('nested');
});

it('accepts the meta object as a JSON string and previews it in test mode', function () {
    $processor = WorkflowOutputProcessor::get_instance();

    $result = $processor->process_step_outputs(
        ['success' => true, 'data' => ['meta' => '{"tta_f_headline":"Neu"}']],
        [['type' => 'update_post_meta_object', 'source_variable' => 'meta']],
        ['translated_post_id' => 123, 'target_language' => 'de'],
        true
    );

    expect($result['success'])->toBeTrue();
    expect($GLOBALS['polytrans_test_post_meta'][123])->toBe([]);
    expect($result['updated_context']['translated']['meta']['tta_f_headline'])->toBe('Neu');
    expect($result['changes'][0]['target_description'])->toBe('Post Meta: tta_f_headline');
});

it('lets polytrans_workflow_change modify or skip a change', function () {
    $GLOBALS['polytrans_test_filters']['polytrans_workflow_change'] = function ($change, $context, $test_mode) {
        if ($change['action'] === 'update_post_title') {
            return false;
        }
        unset($change['value']['tta_f_cta']);
        return $change;
    };
    $processor = WorkflowOutputProcessor::get_instance();

    try {
        $result = $processor->process_step_outputs(
            ['success' => true, 'data' => ['title' => 'Kept', 'meta' => ['tta_f_headline' => 'Neu', 'tta_f_cta' => 'Locked']]],
            [
                ['type' => 'update_post_title', 'source_variable' => 'title'],
                ['type' => 'update_post_meta_object', 'source_variable' => 'meta'],
            ],
            ['translated_post_id' => 123, 'target_language' => 'de'],
            false
        );
    } finally {
        unset($GLOBALS['polytrans_test_filters']['polytrans_workflow_change']);
    }

    expect($result['success'])->toBeTrue();
    expect($result['processed_actions'])->toBe(1);
    expect($GLOBALS['polytrans_test_posts'][123]->post_title)->toBe('Translated title');
    expect($GLOBALS['polytrans_test_post_meta'][123]['tta_f_headline'])->toBe(['Neu']);
    expect($GLOBALS['polytrans_test_post_meta'][123])->not->toHaveKey('tta_f_cta');
});

/*
 * Rewizje meta: zapis klucza z ustawienia "revisioned_meta_keys" dostaje własną
 * rewizję, z tym samym autorem co zapis. Inne klucze i tryb testowy rewizji nie robią.
 */

if (!function_exists('get_bloginfo')) {
    function get_bloginfo($show = '')
    {
        return $show === 'version' ? ($GLOBALS['polytrans_test_wp_version'] ?? '6.4.3') : '';
    }
}

if (!function_exists('wp_save_post_revision')) {
    function wp_save_post_revision($post_id)
    {
        $GLOBALS['polytrans_test_saved_revisions'][] = [(int) $post_id, get_current_user_id()];
        return 1000 + (int) $post_id;
    }
}

describe('revisioned meta', function () {
    beforeEach(function () {
        $GLOBALS['polytrans_test_options']['polytrans_settings'] = [
            \PolyTrans\Core\RevisionedMeta::SETTING => 'TRANSLATION_REVIEW',
        ];
        $GLOBALS['polytrans_test_wp_version'] = '6.4.3';
        $GLOBALS['polytrans_test_saved_revisions'] = [];
    });

    afterEach(function () {
        unset($GLOBALS['polytrans_test_options']['polytrans_settings']);
    });

    it('saves a revision credited to the attributed user after writing a configured key', function () {
        $GLOBALS['polytrans_test_user_can'] = true;

        $result = WorkflowOutputProcessor::get_instance()->process_step_outputs(
            ['success' => true, 'data' => ['ai_response' => 'Review']],
            [['type' => 'update_post_meta', 'source_variable' => 'ai_response', 'target' => 'TRANSLATION_REVIEW']],
            ['translated_post_id' => 123, 'target_language' => 'pl'],
            false,
            ['name' => 'W', 'attribution_user' => 42]
        );

        expect($result['success'])->toBeTrue();
        // Saved while the real user (7) stays current; the scoped wp_insert_post_data
        // filter credits the revision row to 42.
        expect($GLOBALS['polytrans_test_saved_revisions'])->toBe([[123, 7]]);
        expect($GLOBALS['polytrans_test_added_filters'])->toContain('wp_insert_post_data');
    });

    it('does not save a revision for a key outside the list', function () {
        WorkflowOutputProcessor::get_instance()->process_step_outputs(
            ['success' => true, 'data' => ['ai_response' => 'Notes']],
            [['type' => 'update_post_meta', 'source_variable' => 'ai_response', 'target' => 'NOTES']],
            ['translated_post_id' => 123, 'target_language' => 'pl'],
            false
        );

        expect($GLOBALS['polytrans_test_saved_revisions'])->toBe([]);
    });

    it('does not save a revision in test mode', function () {
        WorkflowOutputProcessor::get_instance()->process_step_outputs(
            ['success' => true, 'data' => ['ai_response' => 'Review']],
            [['type' => 'update_post_meta', 'source_variable' => 'ai_response', 'target' => 'TRANSLATION_REVIEW']],
            ['translated_post_id' => 123, 'target_language' => 'pl'],
            true
        );

        expect($GLOBALS['polytrans_test_saved_revisions'])->toBe([]);
    });

    it('saves one revision for a meta object that contains a configured key', function () {
        WorkflowOutputProcessor::get_instance()->process_step_outputs(
            ['success' => true, 'data' => ['meta' => ['TRANSLATION_REVIEW' => 'Review', 'NOTES' => 'x']]],
            [['type' => 'update_post_meta_object', 'source_variable' => 'meta']],
            ['translated_post_id' => 123, 'target_language' => 'pl'],
            false
        );

        expect(array_column($GLOBALS['polytrans_test_saved_revisions'], 0))->toBe([123]);
    });
});
