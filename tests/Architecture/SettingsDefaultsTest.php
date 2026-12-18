<?php

declare(strict_types=1);

/**
 * Architecture Tests: a setting has one default, wherever it is spelled.
 *
 * `polytrans_activate()` seeded `translation_transport_mode` with 'external' while the
 * settings form, the template and every reader assumed 'internal'. A fresh installation
 * therefore started in multi-server mode with no endpoints, and its first translation
 * failed with "No endpoint configured" (pactus.eu, 2026-12-18) although nobody had ever
 * chosen that mode.
 */

/**
 * Every literal default given to translation_transport_mode in shipped PHP and templates.
 *
 * @return array<int, array{file: string, value: string}>
 */
function settings_defaults_transport_mode(): array
{
    $root = dirname(__DIR__, 2);
    $files = [$root . '/treetank-trans.php'];
    foreach (['includes', 'templates'] as $dir) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && in_array($file->getExtension(), ['php', 'twig'], true)) {
                $files[] = $file->getPathname();
            }
        }
    }

    $patterns = [
        // 'translation_transport_mode' => 'x'  (seeded defaults)
        "/'translation_transport_mode'\s*=>\s*'([a-z]+)'/",
        // $x['translation_transport_mode'] ?? 'x'  and  $_POST[...] ?? 'x'
        "/\['translation_transport_mode'\]\s*\)?\s*\?\?\s*'([a-z]+)'/",
        // isset($x['translation_transport_mode']) ? $x[...] : 'x'
        "/\['translation_transport_mode'\]\s*:\s*'([a-z]+)'/",
        // Twig: settings.translation_transport_mode|default('x')
        "/translation_transport_mode\|default\('([a-z]+)'\)/",
    ];

    $found = [];
    foreach ($files as $path) {
        $source = file_get_contents($path);
        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $source, $matches)) {
                foreach ($matches[1] as $value) {
                    $found[] = ['file' => substr($path, strlen($root) + 1), 'value' => $value];
                }
            }
        }
    }

    return $found;
}

test('translation_transport_mode defaults to internal everywhere, activation included', function () {
    $defaults = settings_defaults_transport_mode();
    $files = array_column($defaults, 'file');

    // The scan must still see the places that matter; otherwise a reworded default
    // would make this test pass by finding nothing.
    expect($files)->toContain('treetank-trans.php')
        ->and($files)->toContain('includes/Core/TranslationSettings.php')
        ->and($files)->toContain('templates/admin/settings/tabs/advanced-settings.twig');

    $wrong = array_filter($defaults, fn ($d) => $d['value'] !== 'internal');
    expect(array_values($wrong))->toBe([]);
});
