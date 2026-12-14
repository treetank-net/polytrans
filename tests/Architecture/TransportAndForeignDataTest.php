<?php

declare(strict_types=1);

/*
 * Two things a reviewer greps for.
 *
 * TLS: until 1.28.4 HttpClient verified certificates only when the server had
 * WP_ENV=prod, so on an ordinary site every OpenAI/Claude/Gemini call — API key included —
 * went out without certificate checks. Provider APIs are always verified; requests to this
 * site follow core's `https_local_ssl_verify` (Core\Loopback); remote translation endpoints
 * follow `polytrans_remote_sslverify` (Core\RemoteEndpoint).
 *
 * Other plugins' data: the plugin wrote Permalink Manager's option directly. It now goes
 * through Permalink Manager's own API, only while that plugin is active.
 */

function transport_php_sources(): array
{
    $root = dirname(__DIR__, 2);
    $files = ['treetank-trans.php' => file_get_contents($root . '/treetank-trans.php')];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/includes'));
    foreach ($it as $file) {
        $path = str_replace($root . '/', '', $file->getPathname());
        if ($file->isFile() && str_ends_with($path, '.php') && !str_contains($path, '/Providers/Google/')) {
            $files[$path] = file_get_contents($file->getPathname());
        }
    }
    return $files;
}

test('certificate checks are never switched off in code or by environment', function () {
    $offending = [];
    foreach (transport_php_sources() as $path => $source) {
        foreach (explode("\n", $source) as $i => $line) {
            if (preg_match("#['\"]sslverify['\"]\s*=>\s*(false|0|\(getenv)#", $line) || str_contains($line, "getenv('WP_ENV')")) {
                $offending[] = "$path:" . ($i + 1) . ': ' . trim($line);
            }
        }
    }
    expect($offending)->toBe([]);
});

test('provider HTTP client verifies certificates by default', function () {
    $source = file_get_contents(dirname(__DIR__, 2) . '/includes/Core/Http/HttpClient.php');
    expect($source)->toContain('$default_sslverify === null ? true');
});

test('loopbacks use the core rule, remote endpoints their own filter', function () {
    $root = dirname(__DIR__, 2);
    expect(file_get_contents($root . '/includes/Core/Loopback.php'))->toContain("apply_filters('https_local_ssl_verify', false)")
        ->and(file_get_contents($root . '/includes/Core/RemoteEndpoint.php'))->toContain("apply_filters('polytrans_remote_sslverify', true, \$url)");
});

test('no other plugin\'s option is written directly', function () {
    $offending = [];
    foreach (transport_php_sources() as $path => $source) {
        if (str_contains($source, 'permalink-manager-uris')) {
            $offending[] = $path;
        }
    }
    expect($offending)->toBe([]);
});
