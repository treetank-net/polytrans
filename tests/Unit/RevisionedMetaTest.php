<?php

declare(strict_types=1);

use PolyTrans\Core\RevisionedMeta;

if (!function_exists('get_bloginfo')) {
    function get_bloginfo($show = '')
    {
        return $show === 'version' ? ($GLOBALS['polytrans_test_wp_version'] ?? '6.4.3') : '';
    }
}

if (!function_exists('add_filter')) {
    function add_filter($hook_name, $callback, $priority = 10, $accepted_args = 1)
    {
        $GLOBALS['polytrans_test_added_filters'][] = $hook_name;
        return true;
    }
}

if (!function_exists('get_metadata')) {
    function get_metadata($meta_type, $object_id, $meta_key = '', $single = false)
    {
        $values = $GLOBALS['polytrans_test_post_meta'][$object_id][$meta_key] ?? [];
        return $single ? ($values[0] ?? '') : $values;
    }
}

if (!function_exists('wp_save_post_revision')) {
    function wp_save_post_revision($post_id)
    {
        $GLOBALS['polytrans_test_saved_revisions'][] = [(int) $post_id, get_current_user_id()];
        return 1000 + (int) $post_id;
    }
}

beforeEach(function () {
    $GLOBALS['polytrans_test_options']['polytrans_settings'] = [
        RevisionedMeta::SETTING => "TRANSLATION_REVIEW\nKOREKTOR_REVIEW",
    ];
    $GLOBALS['polytrans_test_wp_version'] = '6.4.3';
    $GLOBALS['polytrans_test_added_filters'] = [];
    $GLOBALS['polytrans_test_saved_revisions'] = [];
});

afterEach(function () {
    unset($GLOBALS['polytrans_test_options']['polytrans_settings']);
});

// --- Ustawienie: lista kluczy ---

it('sanitizes the key list: trims, drops empty lines and duplicates, strips invalid characters', function () {
    $raw = "  TRANSLATION_REVIEW \r\n\r\nKOREKTOR_REVIEW\nTRANSLATION_REVIEW\nbad key!\n\n_yoast_wpseo_title";

    expect(RevisionedMeta::sanitize_keys($raw))
        ->toBe("TRANSLATION_REVIEW\nKOREKTOR_REVIEW\nbadkey\n_yoast_wpseo_title");
});

it('parses an empty or missing setting into no keys', function () {
    expect(RevisionedMeta::parse_keys(''))->toBe([]);

    $GLOBALS['polytrans_test_options']['polytrans_settings'] = [];
    expect(RevisionedMeta::get_keys())->toBe([]);
});

it('reads keys from the PolyTrans settings', function () {
    expect(RevisionedMeta::get_keys())->toBe(['TRANSLATION_REVIEW', 'KOREKTOR_REVIEW']);
});

// --- Filtr kluczy dla core (wp_post_revision_meta_keys) ---

it('adds the configured keys to the revisioned meta keys and keeps the others', function () {
    expect(RevisionedMeta::filter_meta_keys(['_acf_changed', 'TRANSLATION_REVIEW']))
        ->toBe(['_acf_changed', 'TRANSLATION_REVIEW', 'KOREKTOR_REVIEW']);
});

it('registers its filters only on WordPress 6.4 or later', function () {
    $GLOBALS['polytrans_test_wp_version'] = '6.3.2';
    RevisionedMeta::register();
    expect($GLOBALS['polytrans_test_added_filters'])->toBe([]);
    expect(RevisionedMeta::is_supported())->toBeFalse();

    $GLOBALS['polytrans_test_wp_version'] = '6.4.3';
    RevisionedMeta::register();
    expect($GLOBALS['polytrans_test_added_filters'])
        ->toContain('wp_post_revision_meta_keys')
        ->toContain('_wp_post_revision_fields');
});

// --- Podgląd w porównaniu rewizji ---

it('shows the keys as revision fields only on the revision screen', function () {
    $fields = ['post_title' => 'Title', 'post_content' => 'Content'];

    expect(RevisionedMeta::add_revision_fields($fields, false))->toBe($fields);

    expect(RevisionedMeta::add_revision_fields($fields, true))->toBe([
        'post_title' => 'Title',
        'post_content' => 'Content',
        'TRANSLATION_REVIEW' => 'TRANSLATION_REVIEW',
        'KOREKTOR_REVIEW' => 'KOREKTOR_REVIEW',
    ]);
});

it('recognises the revision screen and the diff ajax call, but not a restore', function () {
    expect(RevisionedMeta::is_revision_screen('revision.php', []))->toBeTrue();
    expect(RevisionedMeta::is_revision_screen('admin-ajax.php', ['action' => 'get-revision-diffs']))->toBeTrue();
    expect(RevisionedMeta::is_revision_screen('revision.php', ['action' => 'restore']))->toBeFalse();
    expect(RevisionedMeta::is_revision_screen('post.php', []))->toBeFalse();
    expect(RevisionedMeta::is_revision_screen('admin-ajax.php', ['action' => 'heartbeat']))->toBeFalse();
});

it('formats meta values for the diff', function () {
    expect(RevisionedMeta::format_value('## Verdict'))->toBe('## Verdict');
    expect(RevisionedMeta::format_value(42))->toBe('42');
    expect(RevisionedMeta::format_value(null))->toBe('');
    expect(RevisionedMeta::format_value(['a' => 'ż', 'b' => [1]]))
        ->toBe("{\n    \"a\": \"ż\",\n    \"b\": [\n        1\n    ]\n}");
});

it('reads the field value from the revision meta', function () {
    $GLOBALS['polytrans_test_post_meta'][555] = ['TRANSLATION_REVIEW' => ['Old review']];

    expect(RevisionedMeta::revision_field_value('', 'TRANSLATION_REVIEW', (object) ['ID' => 555], 'from'))
        ->toBe('Old review');
    expect(RevisionedMeta::revision_field_value('', 'TRANSLATION_REVIEW', null, 'from'))->toBe('');
});

// --- Wymuszanie rewizji po zapisie meta ---

it('decides to save a revision only when a written key is configured', function () {
    expect(RevisionedMeta::should_save_revision(['TRANSLATION_REVIEW']))->toBeTrue();
    expect(RevisionedMeta::should_save_revision(['NOTES', 'KOREKTOR_REVIEW']))->toBeTrue();
    expect(RevisionedMeta::should_save_revision(['NOTES']))->toBeFalse();
    expect(RevisionedMeta::should_save_revision([]))->toBeFalse();
});

it('does not save revisions on WordPress older than 6.4', function () {
    $GLOBALS['polytrans_test_wp_version'] = '6.3.2';

    RevisionedMeta::maybe_save_revision(123, ['TRANSLATION_REVIEW']);

    expect($GLOBALS['polytrans_test_saved_revisions'])->toBe([]);
});

it('saves a revision for a configured key and skips others', function () {
    RevisionedMeta::maybe_save_revision(123, ['NOTES']);
    expect($GLOBALS['polytrans_test_saved_revisions'])->toBe([]);

    RevisionedMeta::maybe_save_revision(123, ['TRANSLATION_REVIEW']);
    expect(array_column($GLOBALS['polytrans_test_saved_revisions'], 0))->toBe([123]);
});
