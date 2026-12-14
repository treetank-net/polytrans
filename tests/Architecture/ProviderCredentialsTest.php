<?php

declare(strict_types=1);

/*
 * Provider keys are read through Core\ProviderCredentials, which falls back to the key
 * WordPress 7.0+ keeps under Settings → Connectors. A direct `$settings['openai_api_key']`
 * read silently ignores that key: the provider looks unconfigured on a site that has one.
 *
 * The exceptions are the places that handle this plugin's own key as such: the settings
 * form (shows and saves only our key, so a borrowed one never reaches the browser or our
 * option) and the save path.
 */

function provider_credentials_php_files(): array
{
    $root = dirname(__DIR__, 2);
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/includes'));
    foreach ($it as $file) {
        $path = str_replace($root . '/', '', $file->getPathname());
        if ($file->isFile() && str_ends_with($path, '.php') && !str_contains($path, '/Providers/Google/')) {
            $files[$path] = file_get_contents($file->getPathname());
        }
    }
    $files['treetank-trans.php'] = file_get_contents($root . '/treetank-trans.php');
    return $files;
}

test('provider keys are read only through ProviderCredentials', function () {
    $allowed = [
        // The settings form: this plugin's own key, never a borrowed one.
        '#\$openai_api_key = \$settings\[\'openai_api_key\'\] \?\? \'\'; // Own key only#',
        // Saving and validating posted form data.
        '#\$(posted_data|validated|provider_settings)\[\'(openai|claude|gemini)_api_key\'\]#',
        '#\$settings\[\'openai_api_key\'\] = \$provider_settings\[#',
    ];
    $offending = [];
    foreach (provider_credentials_php_files() as $path => $source) {
        if ($path === 'includes/Core/ProviderCredentials.php') {
            continue;
        }
        foreach (explode("\n", $source) as $i => $line) {
            if (!preg_match('#\[\s*(\'(openai|claude|gemini)_api_key\'|\$api_key_setting|\$manifest\[\'api_key_setting\'\]|\$candidate \. \'_api_key\')\s*\]#', $line)) {
                continue;
            }
            foreach ($allowed as $pattern) {
                if (preg_match($pattern, $line)) {
                    continue 2;
                }
            }
            $offending[] = $path . ':' . ($i + 1) . ': ' . trim($line);
        }
    }
    expect($offending)->toBe([]);
});

test('the Connectors key is never printed into the settings form', function () {
    $template = file_get_contents(dirname(__DIR__, 2) . '/templates/admin/settings/tabs/universal-provider-ui.twig');
    expect($template)->toContain('settings[api_key_setting]')
        ->and($template)->not->toContain('ProviderCredentials')
        ->and($template)->not->toContain('connector_key');
});
