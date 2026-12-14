<?php

declare(strict_types=1);

/**
 * Architecture tests: admin JavaScript and template findings from the WordPress.org review.
 *
 * Hardcoded REST/AJAX paths break on subdirectory installs and plain permalinks, unprefixed
 * globals collide with other plugins, and markup built from strings is where DOM XSS hides.
 * The URL, global and naming rules are checked literally; for XSS a static test cannot prove
 * much, so it pins the shared escape helper and the files that were moved onto it.
 */

/**
 * @return array<string, string> path relative to the plugin root => source
 */
function js_guidelines_sources(): array
{
    static $sources = null;
    if (null !== $sources) {
        return $sources;
    }

    $root = dirname(__DIR__, 2);
    $sources = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/assets/js', FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'js' && !str_ends_with($file->getFilename(), '.min.js')) {
            $sources[str_replace($root . '/', '', $file->getPathname())] = file_get_contents($file->getPathname());
        }
    }
    ksort($sources);

    return $sources;
}

/**
 * @return array<string, string> path relative to the plugin root => source
 */
function js_guidelines_templates(): array
{
    $root = dirname(__DIR__, 2);
    $templates = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/templates', FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'twig') {
            $templates[str_replace($root . '/', '', $file->getPathname())] = file_get_contents($file->getPathname());
        }
    }
    ksort($templates);

    return $templates;
}

/**
 * Lines of $source matching $pattern, as "path:line -- text".
 *
 * @return string[]
 */
function js_guidelines_matches(string $path, string $source, string $pattern): array
{
    $found = [];
    foreach (preg_split('/\R/', $source) as $number => $line) {
        if (preg_match($pattern, $line)) {
            $found[] = $path . ':' . ($number + 1) . ' -- ' . trim($line);
        }
    }

    return $found;
}

test('admin JavaScript has no hardcoded REST or AJAX paths', function () {
    // The URLs come from wp_localize_script (admin_url(), rest_url()) or the `ajaxurl` global.
    // admin_url() does not exist in JavaScript at all.
    $found = [];
    foreach (js_guidelines_sources() as $path => $source) {
        $found = array_merge($found, js_guidelines_matches($path, $source, '#/wp-json|admin-ajax\.php|\badmin_url\s*\(#'));
    }

    expect($found)->toBe([]);
});

test('admin JavaScript has no relative wp-admin URLs', function () {
    // 'admin.php?page=…' or 'post.php?…' on their own only work while the current page is in
    // wp-admin; they are allowed only appended to a base (`adminBase + 'post.php?…'`) derived
    // from the localized AJAX URL.
    $found = [];
    foreach (js_guidelines_sources() as $path => $source) {
        $found = array_merge($found, js_guidelines_matches($path, $source, '#(?<!\+ )(?<!\+)[\'"`](?:\.?/)?(?:wp-admin/)?(?:admin|post|edit)\.php\?#'));
    }

    expect($found)->toBe([]);
});

test('every global the admin JavaScript sets is prefixed', function () {
    $found = [];
    foreach (js_guidelines_sources() as $path => $source) {
        foreach (preg_split('/\R/', $source) as $number => $line) {
            if (!preg_match_all('/\bwindow\.([A-Za-z_$][\w$]*)\s*=(?!=)/', $line, $matches)) {
                continue;
            }
            foreach ($matches[1] as $name) {
                if ($name === 'location') {
                    continue; // Navigation, not a global of ours.
                }
                if (!preg_match('/^(PolyTrans|polytrans|polyTrans|POLYTRANS|TreeTank|treetank)/', $name)) {
                    $found[] = $path . ':' . ($number + 1) . ' -- window.' . $name;
                }
            }
        }
    }

    expect($found)->toBe([]);
});

test('no user-visible "PolyTrans" in templates', function () {
    // The product name is TreeTank Translation Workflows; WordPress.org rejected "PolyTrans".
    // Identifiers (polytrans_*, polytrans-*, page=polytrans) are not shown to users.
    $found = [];
    foreach (js_guidelines_templates() as $path => $source) {
        $without_comments = preg_replace('/\{#.*?#\}/s', '', $source);
        // Text between tags, and translated strings.
        $found = array_merge(
            $found,
            js_guidelines_matches($path, $without_comments, '/>[^<{]*\bPolyTrans\b/'),
            js_guidelines_matches($path, $without_comments, '/\b(__|_e|_x|_n|esc_html__|esc_attr__)\(\s*\'[^\']*\bPolyTrans\b/')
        );
    }

    expect($found)->toBe([]);
});

test('no user-visible "PolyTrans" in JavaScript strings', function () {
    // A string literal with a space in it is prose; identifiers such as PolyTransAjax are not.
    $found = [];
    foreach (js_guidelines_sources() as $path => $source) {
        $code = preg_replace('#/\*.*?\*/#s', '', $source);
        $code = preg_replace('#^\s*//.*$#m', '', $code);
        $found = array_merge(
            $found,
            js_guidelines_matches($path, $code, '/([\'"`])[^\'"`\n]*\bPolyTrans\b[^\'"`\n]*\s[^\'"`\n]*\1|([\'"`])[^\'"`\n]*\s[^\'"`\n]*\bPolyTrans\b[^\'"`\n]*\2/')
        );
    }

    expect($found)->toBe([]);
});

test('templates escape translated strings and do not print selected()/checked()', function () {
    // __() returns the translation unescaped; TemplateEscapingTest accepts it as a call, so this
    // closes the gap. selected()/checked()/disabled() echo and return, so in a Twig expression
    // the attribute can land twice; a ternary over string literals is used instead.
    $found = [];
    foreach (js_guidelines_templates() as $path => $source) {
        foreach (preg_split('/\R/', $source) as $number => $line) {
            if (!preg_match_all('/\{\{(.+?)\}\}/', $line, $matches)) {
                continue;
            }
            foreach ($matches[1] as $expression) {
                $expression = trim($expression);
                if (preg_match('/^(selected|checked|disabled)\s*\(/', $expression)) {
                    $found[] = $path . ':' . ($number + 1) . ' -- {{ ' . $expression . ' }}';
                    continue;
                }
                if (preg_match('/^(__|_n|_x|_nx)\s*\(/', $expression)
                    && !preg_match('/\|\s*(esc_html|esc_attr|esc_url|esc_textarea|wp_kses_post)\b/', $expression)) {
                    $found[] = $path . ':' . ($number + 1) . ' -- {{ ' . $expression . ' }}';
                }
            }
        }
    }

    expect($found)->toBe([]);
});

test('every |raw in a template is explained by a comment right above it', function () {
    $found = [];
    foreach (js_guidelines_templates() as $path => $source) {
        $lines = preg_split('/\R/', $source);
        foreach ($lines as $number => $line) {
            if (!preg_match('/\|\s*raw\b/', $line)) {
                continue;
            }
            $above = $lines[$number - 1] ?? '';
            if (!preg_match('/#\}\s*$/', $above)) {
                $found[] = $path . ':' . ($number + 1) . ' -- ' . trim($line);
            }
        }
    }

    expect($found)->toBe([]);
});

test('the shared escape helper escapes both quote characters', function () {
    $helper = file_get_contents(dirname(__DIR__, 2) . '/assets/js/core/escape.js');

    expect($helper)->toContain('window.PolyTransEscape');
    foreach (["'&': '&amp;'", "'<': '&lt;'", "'>': '&gt;'", "'\"': '&quot;'", "\"'\": '&#039;'"] as $entry) {
        expect($helper)->toContain($entry);
    }
});

test('scripts that build markup from data use the shared escape helper', function () {
    $sources = js_guidelines_sources();
    $files = [
        'assets/js/assistants-admin.js',
        'assets/js/postprocessing-admin.js',
        'assets/js/postprocessing/execute-workflow.js',
        'assets/js/settings/provider-settings-universal.js',
        'assets/js/settings/translation-settings-admin.js',
    ];

    foreach ($files as $file) {
        expect($sources)->toHaveKey($file);
        expect($sources[$file])->toContain('PolyTransEscape.html');
    }

    // The old helper (textContent → innerHTML) left quotes alone and broke out of attributes.
    foreach ($sources as $path => $source) {
        expect(str_contains($source, 'div.textContent = text;'))->toBeFalse("$path: quote-blind escape helper");
    }
});

test('a script that calls PolyTransEscape unguarded declares the polytrans-escape dependency', function () {
    $root = dirname(__DIR__, 2);
    $php = '';
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/includes', FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $php .= file_get_contents($file->getPathname()) . "\n";
        }
    }

    $missing = [];
    foreach (js_guidelines_sources() as $path => $source) {
        if ($path === 'assets/js/core/escape.js' || !str_contains($source, 'PolyTransEscape')) {
            continue;
        }
        if (str_contains($source, 'if (window.PolyTransEscape)')) {
            continue; // Guarded, with a local fallback.
        }
        $script = substr($path, strlen('assets/js/'));
        if (!preg_match_all('#' . preg_quote($script, '#') . '[\'"][^;]*?\);#s', $php, $calls)) {
            $missing[] = $path . ' (not enqueued)';
            continue;
        }
        foreach ($calls[0] as $call) {
            if (!str_contains($call, "'polytrans-escape'")) {
                $missing[] = $path;
            }
        }
    }

    expect($missing)->toBe([]);
});
