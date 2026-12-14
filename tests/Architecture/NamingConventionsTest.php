<?php

declare(strict_types=1);

/**
 * Architecture Tests: Naming Conventions
 *
 * Enforces consistent naming across the codebase (basic structure validation)
 */

arch('no dangerous global functions are used')
    ->expect('PolyTrans')
    ->not()->toUse([
        'eval',
        'create_function',
    ]);

test('admin menus delegate prompt refinement execution', function () {
    $menu_files = [
        dirname(__DIR__, 2) . '/includes/Menu/AssistantsMenu.php',
        dirname(__DIR__, 2) . '/includes/Menu/PostprocessingMenu.php',
    ];

    foreach ($menu_files as $file) {
        $source = file_get_contents($file);

        expect($source)->not->toContain('PolyTrans\\Core\\ChatClientFactory');
        expect($source)->not->toContain('PolyTrans\\Templating\\TwigEngine');
        expect($source)->not->toContain('PolyTrans\\PromptRefinement\\EvaluationScoreExtractor');
        expect($source)->not->toContain('PolyTrans\\PromptRefinement\\PromptChatRunner');
        expect($source)->not->toContain('PolyTrans\\PromptRefinement\\PromptPackNormalizer');
        expect($source)->not->toContain('PolyTrans\\PromptRefinement\\PromptPackParser');
        expect($source)->not->toContain('PolyTrans\\PromptRefinement\\PromptTemplateRenderer');
        expect($source)->not->toContain('ChatClientFactory::create');
        expect($source)->not->toContain('TwigEngine::render');
        expect($source)->not->toContain('PromptChatRunner::execute');
        expect($source)->not->toContain('PromptPackParser::parse');
        expect($source)->not->toContain('PromptTemplateRenderer::render');
        expect($source)->not->toContain('EvaluationScoreExtractor::extract');
    }
});

/**
 * The plugin never changes the current user. The reviewer's scan flags every
 * `wp_set_current_user()` as "creating / logging in users", and the 2026-12 round showed
 * why: a swap made for credit lent the other user's capabilities to the whole write
 * (an editor could name an administrator). What the swaps were for is supplied directly
 * by Core\\WriteScope: kses lifted for one write, revision authors, pending slugs.
 */
test('the current user is never switched', function () {
    $root = dirname(__DIR__, 2);
    $files = [$root . '/treetank-trans.php'];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/includes', FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }

    $callers = [];

    foreach ($files as $file) {
        // Skip comments mentioning the functions; only real calls matter.
        $source = preg_replace('!//[^\n]*|/\*.*?\*/!s', '', file_get_contents($file));
        if (preg_match('/(?<![\w$>:])(wp_set_current_user|wp_set_auth_cookie|wp_signon|wp_insert_user|wp_create_user)\s*\(/', $source)) {
            $callers[] = str_replace($root . '/', '', $file);
        }
    }

    expect($callers)->toBe([]);
});

/**
 * The PHP error log belongs to the site owner, not to us. Everything a site owner
 * needs to read goes to LogsManager; developer breadcrumbs go through
 * Core\\Diagnostics, which stays silent unless debug logging is on. Bootstrap is the
 * one exception — it reports a missing Composer autoloader, so no autoloaded class
 * is available to it yet.
 */
test('only Core\\Diagnostics writes to the PHP error log', function () {
    $root = dirname(__DIR__, 2);
    $files = [$root . '/treetank-trans.php'];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/includes', FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }

    $allowed = [
        'includes/Core/Diagnostics.php',
        'includes/Bootstrap.php',
    ];

    $callers = [];

    foreach ($files as $file) {
        $source = preg_replace('!//[^\n]*|/\*.*?\*/!s', '', file_get_contents($file));

        if (preg_match('/(?<![\w$>:])error_log\s*\(/', $source)) {
            $relative = str_replace($root . '/', '', $file);

            if (!in_array($relative, $allowed, true)) {
                $callers[] = $relative;
            }
        }
    }

    expect($callers)->toBe([]);

    $diagnostics = file_get_contents($root . '/includes/Core/Diagnostics.php');
    expect($diagnostics)->toContain('WP_DEBUG');
});

test('admin screens are recognised by page slug, never by the menu-title prefix', function () {
    // WordPress derives `{prefix}_page_{slug}` from the translated top-level menu
    // title. A literal prefix broke every settings script when the menu was renamed.
    $root = dirname(__DIR__, 2);
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/includes'));
    $offenders = [];

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php' || $file->getFilename() === 'AdminPage.php') {
            continue;
        }
        if (preg_match('/[\'"][a-z]+_page_/', file_get_contents($file->getPathname()))) {
            $offenders[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }

    expect($offenders)->toBe([]);
});
