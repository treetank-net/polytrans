<?php
/**
 * Privilege boundaries, end to end: what an editor can and cannot do over admin-ajax.
 *
 * The 1.28.2 audit found that `edit_posts` was enough to save a workflow, and a workflow
 * could write any option (`default_role` → administrator for every new user) and show any
 * option in its test preview (the plugin settings, with the API keys). The architecture
 * tests pin the source; this checks the running site, with real sessions and nonces —
 * the way the reviewer, or an attacker, would try it.
 *
 * Expects translate.php to have run: the workflow `smoke_after_translation`, the source
 * post, and an editor `e`/`e` created by inside-container.sh.
 *
 * Usage: php permissions.php <base-url> <smoke-dir> <source-post-id>
 * Runs inside the WP-CLI container, outside WordPress; never shipped.
 */

$base = rtrim($argv[1] ?? 'http://localhost:8080', '/');
$smoke_dir = rtrim($argv[2] ?? '/var/www/html/smoke', '/');
$post_id = (int) ($argv[3] ?? 0);
$jar = [];
$failures = [];
$baseline = array_fill_keys((array) json_decode((string) @file_get_contents($smoke_dir . '/baseline.json'), true), true);
$recording_baseline = false;
require __DIR__ . '/smoke-lib.php';

const WHERE = 'privileges';

function perm_wp(string $php): string
{
    return trim((string) shell_exec('php -d memory_limit=1G /usr/local/bin/wp --allow-root --path=/var/www/html eval '
        . escapeshellarg($php) . ' 2>/dev/null'));
}

/** Log in and return the session's cookie jar. */
function perm_login(string $user, string $password): array
{
    global $jar;
    $jar = [];
    smoke_request('GET', 'wp-login.php');
    [$status] = smoke_request('POST', 'wp-login.php', [
        'log' => $user, 'pwd' => $password, 'wp-submit' => 'Log In', 'redirect_to' => 'wp-admin/', 'testcookie' => '1',
    ]);
    if ($status !== 302) {
        smoke_fail("login as {$user} failed (HTTP {$status})", WHERE);
        exit(1);
    }
    return $jar;
}

/** The workflows nonce from the Execute Workflow screen, which editors may open. */
function perm_nonce(): string
{
    [$status, , $page] = smoke_request('GET', 'wp-admin/admin.php?page=polytrans-execute-workflow');
    smoke_check_page('Execute Workflow', $status, $page);
    if (!preg_match('/var polytransExecuteWorkflow = \{.*?"nonce":"([a-f0-9]+)"/s', $page, $m)) {
        smoke_fail('no workflows nonce on the Execute Workflow screen', WHERE);
        exit(1);
    }
    return $m[1];
}

function perm_ajax(array $form): array
{
    [$status, , $body] = smoke_request('POST', 'wp-admin/admin-ajax.php', $form);
    return [$status, $body, json_decode($body, true)];
}

function perm_workflow(string $option_target): array
{
    return [
        'id' => 'smoke_option_writer',
        'name' => 'Smoke option writer',
        'language' => 'de',
        'enabled' => '1',
        'triggers' => ['manual_only' => '1'],
        'steps' => [[
            'id' => 'step_1',
            'type' => 'ai_assistant',
            'name' => 'Write an option',
            'enabled' => '1',
            'provider' => 'openai',
            'system_prompt' => 'SMOKE-WORKFLOW: reply with a fixed marker.',
            'user_message' => 'x',
            'expected_format' => 'text',
            'output_actions' => [['type' => 'save_to_option', 'source_variable' => '', 'target' => $option_target]],
        ]],
    ];
}

$default_role = perm_wp('echo get_option("default_role");');

// ---- Editor -------------------------------------------------------------------------
$editor_jar = perm_login('e', 'e');
$editor_nonce = perm_nonce();

[$status] = smoke_request('GET', 'wp-admin/admin.php?page=polytrans-workflows');
if ($status === 200) {
    smoke_fail('an editor can open the workflow editor', WHERE);
} else {
    echo "  ✓ editor: workflow editor screen refused (HTTP {$status})\n";
}

$refused = [
    'save a workflow' => ['action' => 'polytrans_save_workflow', 'workflow' => perm_workflow('default_role')],
    'test a workflow' => ['action' => 'polytrans_test_workflow', 'workflow' => perm_workflow('default_role'),
        'test_context' => ['translated_post_id' => $post_id, 'original_post_id' => $post_id]],
    'migrate a workflow' => ['action' => 'polytrans_migrate_workflow', 'workflow_id' => 'smoke_after_translation'],
];
foreach ($refused as $what => $form) {
    [$status, $body, $reply] = perm_ajax($form + ['nonce' => $editor_nonce]);
    if (!empty($reply['success'])) {
        smoke_fail("an editor may {$what}: " . substr($body, 0, 200), WHERE);
    } elseif (stripos($body, 'permission') === false) {
        // Refused for another reason (a bad nonce?) proves nothing about the capability.
        smoke_fail("editor's attempt to {$what} failed, but not on permissions: " . substr($body, 0, 200), WHERE);
    } else {
        echo "  ✓ editor: may not {$what}\n";
    }
}
if (perm_wp('echo get_option("default_role");') !== $default_role) {
    smoke_fail('default_role changed after the editor\'s requests', WHERE);
}

// ---- Administrator ------------------------------------------------------------------
$admin_jar = perm_login('a', 'a');
$admin_nonce = perm_nonce();

[, $body, $reply] = perm_ajax(['action' => 'polytrans_save_workflow', 'nonce' => $admin_nonce, 'workflow' => perm_workflow('default_role')]);
if (!empty($reply['success']) || strpos($body, 'polytrans_wf_') === false) {
    smoke_fail('a workflow writing default_role was saved, or refused without naming the allowed prefix: ' . substr($body, 0, 200), WHERE);
} else {
    echo "  ✓ admin: save_to_option outside polytrans_wf_* refused when saving\n";
}
[, $body, $reply] = perm_ajax(['action' => 'polytrans_save_workflow', 'nonce' => $admin_nonce, 'workflow' => perm_workflow('polytrans_wf_smoke')]);
if (empty($reply['success'])) {
    smoke_fail('a workflow writing polytrans_wf_smoke was refused: ' . substr($body, 0, 200), WHERE);
} else {
    echo "  ✓ admin: save_to_option into polytrans_wf_smoke saved\n";
}

// On WordPress 7.0+ the run uses the key kept in Settings → Connectors (seed-translation.php).
// The settings screen says so, and never prints that key into the page (the form shows
// only the plugin's own key, which is the one in use before 7.0).
$key_source = trim((string) @file_get_contents($smoke_dir . '/key-source.txt'));
[$status, , $page] = smoke_request('GET', 'wp-admin/admin.php?page=polytrans-settings');
if ($key_source === 'connectors' && strpos($page, perm_wp('echo TREETANK_SMOKE_STUB_KEY;')) !== false) {
    smoke_fail('the settings screen prints the key kept in Connectors', WHERE);
} elseif ($key_source === 'connectors' && strpos($page, 'polytrans-connector-key-notice') === false) {
    smoke_fail('the settings screen does not say the Connectors key is in use', WHERE);
} else {
    echo "  ✓ admin: settings screen names the key source ({$key_source}), not the key\n";
}

// A nonce that was never sent is a failed check, not a skipped one.
[$status] = smoke_request('GET', 'wp-admin/admin-ajax.php?action=polytrans_export_tag_csv');
if ($status !== 403) {
    smoke_fail("tag CSV export without a nonce answered HTTP {$status}", WHERE);
} else {
    echo "  ✓ tag CSV export without a nonce: HTTP 403\n";
}

// An execution result belongs to whoever started it; its ID alone unlocks nothing.
[, $body, $reply] = perm_ajax(['action' => 'polytrans_execute_workflow_manual', 'nonce' => $admin_nonce,
    'workflow_id' => 'smoke_after_translation', 'translated_post_id' => $post_id, 'original_post_id' => $post_id]);
$execution_id = (string) ($reply['data']['execution_id'] ?? '');
if ($execution_id === '') {
    smoke_fail('manual execution did not return an execution ID: ' . substr($body, 0, 200), WHERE);
} else {
    if (!preg_match('/^exec_[0-9a-f]{32}$/', $execution_id)) {
        smoke_fail("execution ID is not random: {$execution_id}", WHERE);
    }
    $jar = $editor_jar;
    [, $body, $reply] = perm_ajax(['action' => 'polytrans_check_execution_status', 'nonce' => $editor_nonce, 'execution_id' => $execution_id]);
    if (!empty($reply['success'])) {
        smoke_fail('an editor can read the administrator\'s execution result: ' . substr($body, 0, 200), WHERE);
    } else {
        echo "  ✓ editor: cannot read an execution started by the administrator\n";
    }
    $jar = $admin_jar;
    [, $body, $reply] = perm_ajax(['action' => 'polytrans_check_execution_status', 'nonce' => $admin_nonce, 'execution_id' => $execution_id]);
    if (empty($reply['success'])) {
        smoke_fail('the administrator cannot read their own execution: ' . substr($body, 0, 200), WHERE);
    } else {
        echo '  ✓ admin: own execution readable (' . ($reply['data']['status'] ?? '?') . ")\n";
    }
}

// A workflow stored before 1.28.3 may still target any option. Running it must fail, say
// why, and leave the option alone; it used to report success after the refusal.
$stored = perm_wp('$w = ' . var_export(perm_workflow('default_role'), true) . '; $w["id"] = "smoke_legacy_option_writer";'
    . ' $w["triggers"] = ["manual_only" => true]; $r = \\PolyTrans_Workflow_Manager::get_instance()->get_storage_manager()->save_workflow($w);'
    . ' echo empty($r["success"]) ? "no" : "yes";');
if ($stored !== 'yes') {
    smoke_fail("could not store the legacy workflow: {$stored}", WHERE);
} else {
    [, $body, $reply] = perm_ajax(['action' => 'polytrans_execute_workflow_manual', 'nonce' => $admin_nonce,
        'workflow_id' => 'smoke_legacy_option_writer', 'translated_post_id' => $post_id, 'original_post_id' => $post_id]);
    $execution_id = (string) ($reply['data']['execution_id'] ?? '');
    $status = null;
    for ($i = 0; $execution_id !== '' && $i < 40; $i++) {
        [, $body, $reply] = perm_ajax(['action' => 'polytrans_check_execution_status', 'nonce' => $admin_nonce, 'execution_id' => $execution_id]);
        $status = $reply['data']['status'] ?? null;
        if ($status !== 'running') {
            break;
        }
        sleep(1);
    }
    $outcome = $reply['data']['result'] ?? [];
    if ($status !== 'completed' || !empty($outcome['success']) || strpos($body, 'polytrans_wf_') === false) {
        smoke_fail('a legacy workflow writing default_role was not reported as refused: ' . substr($body, 0, 300), WHERE);
    } else {
        echo "  ✓ admin: legacy workflow writing default_role fails at run time, naming the prefix\n";
    }
    if (perm_wp('echo get_option("default_role");') !== $default_role) {
        smoke_fail('default_role changed by a workflow run', WHERE);
    }
}

exit($failures ? 1 : 0);
