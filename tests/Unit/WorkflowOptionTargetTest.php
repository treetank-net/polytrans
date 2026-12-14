<?php

declare(strict_types=1);

use PolyTrans\PostProcessing\WorkflowOutputProcessor;

/*
 * A `save_to_option` action used to write any option at all. A workflow runs whenever
 * someone who may edit the post triggers it, so the target decided what an editor could
 * change site-wide: `default_role`, `users_can_register`, the plugin's own settings.
 */

if (!function_exists('sanitize_key')) {
    function sanitize_key($key)
    {
        return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
    }
}

test('save_to_option accepts only options in the workflow namespace', function (string $requested, ?string $expected) {
    expect(WorkflowOutputProcessor::workflow_option_name($requested))->toBe($expected);
})->with([
    'workflow option' => ['polytrans_wf_last_run', 'polytrans_wf_last_run'],
    'sanitised into the namespace' => ['Polytrans_WF_Last Run', 'polytrans_wf_lastrun'],
    'core role setting' => ['default_role', null],
    'core registration' => ['users_can_register', null],
    'plugin settings with API keys' => ['polytrans_settings', null],
    'bare prefix' => ['polytrans_wf_', null],
    'prefix not at start' => ['x_polytrans_wf_y', null],
    'empty' => ['', null],
]);
