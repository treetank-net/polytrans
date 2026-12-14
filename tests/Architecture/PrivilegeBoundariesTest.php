<?php

declare(strict_types=1);

/*
 * Who may do what with workflows, and what a workflow may reach.
 *
 * WordPress.org review 2026-12 found an editor naming an administrator; the audit after it
 * found the same class one step further: `edit_posts` was enough to save a workflow, and a
 * workflow could write any option and show any option in its test preview. These tests pin
 * the boundaries so a new handler or step cannot quietly reopen them.
 */

function polytrans_priv_source(string $relative): string
{
    return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $relative);
}

/** Body of the first `function $name(` in $source. */
function polytrans_priv_method(string $source, string $name): string
{
    if (!preg_match('/function\s+' . preg_quote($name, '/') . '\s*\(/', $source, $m, PREG_OFFSET_CAPTURE)) {
        return '';
    }

    $start = strpos($source, '{', $m[0][1]);
    $depth = 0;
    for ($i = $start, $n = strlen($source); $i < $n; $i++) {
        if ($source[$i] === '{') {
            $depth++;
        } elseif ($source[$i] === '}' && --$depth === 0) {
            return substr($source, $start, $i - $start + 1);
        }
    }

    return '';
}

/** @return array<string, string> relative path => source, for includes/ and the main file */
function polytrans_priv_all_sources(): array
{
    $root = dirname(__DIR__, 2);
    $sources = ['treetank-trans.php' => polytrans_priv_source('treetank-trans.php')];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/includes', FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->getExtension() === 'php') {
            $sources[substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
        }
    }

    return $sources;
}

test('defining, testing and migrating workflows requires manage_options', function (string $file, string $method) {
    $body = polytrans_priv_method(polytrans_priv_source($file), $method);

    expect($body)->not->toBe('', "$method not found in $file")
        ->and($body)->toContain("current_user_can('manage_options')")
        ->and($body)->not->toContain("current_user_can('edit_posts')");
})->with([
    ['includes/Menu/PostprocessingMenu.php', 'ajax_save_workflow'],
    ['includes/Menu/PostprocessingMenu.php', 'ajax_migrate_workflow'],
    ['includes/Menu/PostprocessingMenu.php', 'ajax_delete_workflow'],
    ['includes/Menu/PostprocessingMenu.php', 'ajax_duplicate_workflow'],
    ['includes/PostProcessing/WorkflowManager.php', 'ajax_test_workflow'],
]);

test('the workflow editor screen requires manage_options', function () {
    $source = polytrans_priv_source('includes/Menu/PostprocessingMenu.php');

    expect(preg_match("/'manage_options',\s*'polytrans-workflows'/", $source))->toBe(1);
});

test('running a saved workflow checks edit_post on every post it touches', function () {
    $body = polytrans_priv_method(polytrans_priv_source('includes/PostProcessing/WorkflowManager.php'), 'ajax_execute_workflow_manual');

    expect($body)->toContain("current_user_can('edit_post', \$checked_post_id)");
});

test('save_to_option writes and previews only through the namespace check', function () {
    $source = polytrans_priv_source('includes/PostProcessing/WorkflowOutputProcessor.php');

    // Every update_option/get_option in the processor takes a name that went through
    // workflow_option_name() — the only variables allowed are the ones it returned.
    preg_match_all('/\b(update_option|get_option)\s*\(\s*([^,)]+)/', $source, $calls, PREG_SET_ORDER);
    expect($calls)->not->toBeEmpty();
    foreach ($calls as [$call, $function, $argument]) {
        expect(trim($argument))->toBeIn(['$option_name', '$allowed_option'], "$function called with " . trim($argument));
    }

    expect(polytrans_priv_method($source, 'save_to_option'))->toContain('self::workflow_option_name(');
    expect($source)->toMatch('/\$allowed_option = self::workflow_option_name\(/');
    expect(polytrans_priv_method(polytrans_priv_source('includes/Menu/PostprocessingMenu.php'), 'ajax_save_workflow'))
        ->toContain('invalid_option_targets(');
});

test('IDs that unlock a result are random and bound to the person who started the job', function () {
    $source = polytrans_priv_source('includes/PostProcessing/WorkflowManager.php');

    expect($source)->not->toMatch('/\$(test|execution)_id\s*=\s*uniqid\(/');
    expect(polytrans_priv_method($source, 'ajax_check_execution_status'))->toContain('job_belongs_to_current_user(');
    expect(polytrans_priv_method($source, 'ajax_test_workflow'))->toContain('job_belongs_to_current_user(');

    foreach (['includes/Core/BackgroundProcessor.php', 'includes/Core/AsyncJobRunner.php'] as $file) {
        expect(polytrans_priv_source($file))->not->toMatch('/\$token\s*=\s*md5\(/', "$file derives a token from the clock");
    }
});

test('a nonce check never passes because the nonce is missing', function () {
    foreach (polytrans_priv_all_sources() as $file => $source) {
        // isset($_GET['nonce']) && !wp_verify_nonce(...) skips the check when the nonce is absent.
        expect(preg_match('/isset\(\s*\$_(GET|POST|REQUEST)\[[^\]]*nonce[^\]]*\]\s*\)\s*&&\s*!\s*wp_verify_nonce/i', $source))
            ->toBe(0, "$file verifies a nonce only when one was sent");
    }
});

test('no state change is triggered by a bare GET parameter on admin_init or init', function () {
    // The old `?check_stuck=1` rewrote translation statuses on any admin page load.
    foreach (polytrans_priv_all_sources() as $file => $source) {
        expect($source)->not->toContain("\$_GET['check_stuck']", $file);
    }
});

test('provider API keys are sent in headers, never in a URL', function () {
    foreach (polytrans_priv_all_sources() as $file => $source) {
        expect(preg_match('/[?&]key=\'\s*\.\s*(urlencode\()?\$/', $source))->toBe(0, "$file puts an API key in a query string");
    }
});

test('workflow variables expose no e-mail address, admin URL or plugin list', function () {
    foreach (['includes/PostProcessing/Providers/ContextDataProvider.php', 'includes/PostProcessing/Providers/PostDataProvider.php'] as $file) {
        $source = polytrans_priv_source($file);
        foreach (['admin_email', 'user_email', 'active_plugins', 'admin_url('] as $needle) {
            expect($source)->not->toContain($needle, "$file exposes $needle to prompts");
        }
    }
});

test('retrying a translation accepts only a configured target language', function () {
    $body = polytrans_priv_method(polytrans_priv_source('includes/Scheduler/TranslationHandler.php'), 'ajax_retry_translation');

    expect($body)->toContain("in_array(\$lang, \$allowed_targets, true)");
});

test('detaching a translation writes to the original only with edit_post on it', function () {
    $body = polytrans_priv_method(polytrans_priv_source('includes/Scheduler/TranslationHandler.php'), 'ajax_detach_translation');

    expect($body)->toContain("current_user_can('edit_post', (int) \$original_id)");
});
