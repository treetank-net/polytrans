<?php

declare(strict_types=1);

use PolyTrans\Core\ProviderCredentials;

/*
 * WordPress 7.0 keeps provider keys under Settings → Connectors (or in an environment
 * variable or a wp-config.php constant). A key entered in the plugin wins; without one the
 * plugin borrows WordPress's, in the order WordPress itself reads them.
 */

if (!function_exists('wp_get_connector')) {
    function wp_get_connector(string $id): ?array
    {
        $connectors = $GLOBALS['polytrans_test_connectors'] ?? [];
        return $connectors[$id] ?? null;
    }
}

function provider_credentials_connector(string $id, string $constant): array
{
    return ['authentication' => [
        'method' => 'api_key',
        'setting_name' => "connectors_ai_{$id}_api_key",
        'constant_name' => $constant,
        'env_var_name' => $constant,
    ]];
}

beforeEach(function () {
    $GLOBALS['polytrans_test_options'] = [];
    $GLOBALS['polytrans_test_connectors'] = [
        'openai' => provider_credentials_connector('openai', 'POLYTRANS_TEST_OPENAI_API_KEY'),
        'anthropic' => provider_credentials_connector('anthropic', 'POLYTRANS_TEST_ANTHROPIC_API_KEY'),
        'google' => provider_credentials_connector('google', 'POLYTRANS_TEST_GOOGLE_API_KEY'),
    ];
    putenv('POLYTRANS_TEST_OPENAI_API_KEY');
});

afterEach(function () {
    putenv('POLYTRANS_TEST_OPENAI_API_KEY');
    unset($GLOBALS['polytrans_test_connectors']);
});

test('a key entered in the plugin wins over WordPress', function () {
    $GLOBALS['polytrans_test_options']['connectors_ai_openai_api_key'] = 'sk-wordpress';

    expect(ProviderCredentials::key('openai_api_key', ['openai_api_key' => 'sk-plugin']))->toBe('sk-plugin');
});

test('without its own key the plugin uses the key saved in Connectors', function (string $setting, string $connector) {
    $GLOBALS['polytrans_test_options']["connectors_ai_{$connector}_api_key"] = "key-{$connector}";

    expect(ProviderCredentials::key($setting, [$setting => '  ']))->toBe("key-{$connector}")
        ->and(ProviderCredentials::has_key($setting, []))->toBeTrue()
        ->and(ProviderCredentials::connector_source($setting))->toBe('database');
})->with([
    'OpenAI' => ['openai_api_key', 'openai'],
    'Claude is "anthropic" in WordPress' => ['claude_api_key', 'anthropic'],
    'Gemini is "google" in WordPress' => ['gemini_api_key', 'google'],
]);

test('an environment variable comes before a stored option, as in WordPress', function () {
    $GLOBALS['polytrans_test_options']['connectors_ai_openai_api_key'] = 'sk-database';
    putenv('POLYTRANS_TEST_OPENAI_API_KEY=sk-env');

    expect(ProviderCredentials::key('openai_api_key', []))->toBe('sk-env')
        ->and(ProviderCredentials::connector_source('openai_api_key'))->toBe('env');
});

test('a wp-config constant is used when there is no environment variable', function () {
    define('POLYTRANS_TEST_ANTHROPIC_API_KEY', 'sk-ant-constant');
    $GLOBALS['polytrans_test_options']['connectors_ai_anthropic_api_key'] = 'sk-ant-database';

    expect(ProviderCredentials::key('claude_api_key', []))->toBe('sk-ant-constant')
        ->and(ProviderCredentials::connector_source('claude_api_key'))->toBe('constant');
});

test('nothing is borrowed without a connector (WordPress before 7.0, AI support off)', function () {
    $GLOBALS['polytrans_test_connectors'] = [];
    $GLOBALS['polytrans_test_options']['connectors_ai_openai_api_key'] = 'sk-orphan';

    expect(ProviderCredentials::key('openai_api_key', []))->toBe('')
        ->and(ProviderCredentials::has_key('openai_api_key', []))->toBeFalse()
        ->and(ProviderCredentials::connector_source('openai_api_key'))->toBe('');
});

test('a connector that does not authenticate with an API key lends nothing', function () {
    $GLOBALS['polytrans_test_connectors']['openai']['authentication']['method'] = 'none';
    $GLOBALS['polytrans_test_options']['connectors_ai_openai_api_key'] = 'sk-x';

    expect(ProviderCredentials::key('openai_api_key', []))->toBe('');
});

test('a provider WordPress has no connector for keeps only its own key', function () {
    expect(ProviderCredentials::key('deepl_api_key', ['deepl_api_key' => 'k']))->toBe('k')
        ->and(ProviderCredentials::key('deepl_api_key', []))->toBe('');
});

test('without settings passed in, the plugin settings option is read', function () {
    $GLOBALS['polytrans_test_options']['polytrans_settings'] = ['gemini_api_key' => 'g-own'];

    expect(ProviderCredentials::key('gemini_api_key'))->toBe('g-own');
});

test('the settings screen names where the borrowed key lives, never the key', function () {
    $GLOBALS['polytrans_test_options']['connectors_ai_openai_api_key'] = 'sk-secret-value';

    $notice = ProviderCredentials::connector_notice('openai_api_key', []);
    expect($notice)->toContain('Settings → Connectors')
        ->and($notice)->not->toContain('sk-secret-value')
        ->and(ProviderCredentials::connector_notice('openai_api_key', ['openai_api_key' => 'sk-own']))->toBe('')
        ->and(ProviderCredentials::connector_notice('gemini_api_key', []))->toBe('');
});
