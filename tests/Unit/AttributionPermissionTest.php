<?php

declare(strict_types=1);

use PolyTrans\Menu\PostprocessingMenu;

/**
 * A workflow's writes run with its attribution user's capabilities. Saving a
 * workflow needs only edit_posts, so an editor who could name an administrator
 * would borrow unfiltered_html and the rest (WordPress.org review, 2026-12).
 */
if (!function_exists('get_current_user_id')) {
    function get_current_user_id()
    {
        return $GLOBALS['polytrans_test_current_user'] ?? 1;
    }
}

if (!function_exists('current_user_can')) {
    function current_user_can($capability, ...$args)
    {
        return in_array($capability, $GLOBALS['polytrans_test_current_caps'] ?? [], true);
    }
}

beforeEach(function () {
    $GLOBALS['polytrans_test_current_user'] = 7;
    $GLOBALS['polytrans_test_current_caps'] = ['edit_posts', 'edit_others_posts'];
});

afterEach(function () {
    unset($GLOBALS['polytrans_test_current_caps']);
});

it('lets anyone attribute a workflow to themselves', function () {
    expect(PostprocessingMenu::may_attribute_to(7))->toBeTrue();
});

it('refuses an editor naming another user, an administrator included', function () {
    expect(PostprocessingMenu::may_attribute_to(1))->toBeFalse();
});

it('allows naming another user only to someone who may edit that user', function () {
    $GLOBALS['polytrans_test_current_caps'][] = 'edit_user';
    expect(PostprocessingMenu::may_attribute_to(1))->toBeTrue();
});

it('refuses when nobody is logged in or the id is not a user id', function () {
    $GLOBALS['polytrans_test_current_user'] = 0;
    expect(PostprocessingMenu::may_attribute_to(7))->toBeFalse();
    $GLOBALS['polytrans_test_current_user'] = 7;
    expect(PostprocessingMenu::may_attribute_to(0))->toBeFalse();
});
