<?php

declare(strict_types=1);

/**
 * Architecture Tests: what the WordPress.org reviewer rejects regardless of annotations.
 *
 * The reviewer reads the shipped code, not our phpcs:ignore comments. Each rule here is a
 * finding from a review round that a suppression had hidden from our own gates — the
 * 2026-10-16 round found a cURL fallback, forwarded $_COOKIE and twelve
 * `echo TemplateRenderer::render()` calls, all annotated and all "passing".
 */

/**
 * PHP files that ship: includes/ and the main file, minus what .distignore removes.
 *
 * @return array<string, string> relative path => source without comments
 */
function review_guidelines_shipped_sources(): array
{
    static $sources = null;
    if (null !== $sources) {
        return $sources;
    }

    $root = dirname(__DIR__, 2);
    $excluded = [];
    foreach (file($root . '/.distignore', FILE_IGNORE_NEW_LINES) as $line) {
        if (str_starts_with($line, '/includes/')) {
            $excluded[] = ltrim($line, '/');
        }
    }

    $files = [$root . '/treetank-trans.php'];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/includes', FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }

    $sources = [];
    foreach ($files as $file) {
        $relative = str_replace($root . '/', '', $file);
        foreach ($excluded as $prefix) {
            if (str_starts_with($relative, $prefix)) {
                continue 2;
            }
        }
        $sources[$relative] = file_get_contents($file);
    }

    return $sources;
}

/**
 * Lines of $source matching $pattern after comments are blanked (line numbers kept).
 *
 * @return list<string> "path:line"
 */
function review_guidelines_matches(string $pattern, bool $strip_comments = true): array
{
    $hits = [];
    foreach (review_guidelines_shipped_sources() as $path => $source) {
        if ($strip_comments) {
            $source = preg_replace_callback(
                '!//[^\n]*|/\*.*?\*/!s',
                static fn (array $m): string => preg_replace('/[^\n]/', ' ', $m[0]),
                $source
            );
        }
        foreach (explode("\n", $source) as $index => $line) {
            if (preg_match($pattern, $line)) {
                $hits[] = $path . ':' . ($index + 1);
            }
        }
    }

    return $hits;
}

test('HTTP goes through the WordPress HTTP API, never cURL or PHP streams', function () {
    expect(review_guidelines_matches('/(?<![\w$>:])curl_[a-z_]+\s*\(/'))->toBe([]);
    expect(review_guidelines_matches('/(?<![\w$>:])(fsockopen|stream_socket_client)\s*\(/'))->toBe([]);
    // file_get_contents()/fopen() on a URL — local files are fine, remote ones are not.
    expect(review_guidelines_matches('/(?<![\w$>:])(file_get_contents|fopen)\s*\(\s*(\$url|[\'"]https?:)/'))->toBe([]);
    expect(review_guidelines_matches('/(?<![\w$>:])stream_context_create\s*\(/'))->toBe([]);
});

test('requests from the site to itself go through Core\\Loopback', function () {
    // A fire-and-forget loopback that bypasses Loopback::post() ignores
    // TREETANK_TRANS_LOOPBACK_URL, and on a host that cannot reach its public URL it
    // is dropped with no error: background translations stayed queued on trans.info.
    $hits = array_filter(
        review_guidelines_matches("/['\"]blocking['\"]\\s*=>\\s*false/"),
        // TranslationHandler posts to a separately configured external translator,
        // not to this site.
        static fn (string $hit): bool => !str_starts_with($hit, 'includes/Scheduler/TranslationHandler.php:')
    );
    expect(array_values($hits))->toBe([]);
});

test('the background endpoint runs after every other init callback', function () {
    // handle_request() runs the task and exits. Registered early, it fired
    // polytrans_translation_completed before WorkflowManager (init, 10) listened, and
    // translations made in the background never started their workflows (1.24.3).
    $main = file_get_contents(dirname(__DIR__, 2) . '/treetank-trans.php');
    expect($main)->toMatch("/add_action\\('init', \\[\\\\PolyTrans\\\\Core\\\\BackgroundProcessor::class, 'handle_request'\\], PHP_INT_MAX\\);/");
});

test('$_COOKIE is never read or forwarded', function () {
    expect(review_guidelines_matches('/\$_COOKIE\b/'))->toBe([]);
});

test('templates reach the screen only through TemplateRenderer::display()', function () {
    // display() runs the markup through wp_kses(); an echo of render() is unescaped output.
    expect(review_guidelines_matches('/\becho\s+[^;]*TemplateRenderer::render\s*\(/'))->toBe([]);
});

/**
 * "Escape late" means at the echo itself. A bare `echo $html;` is what the reviewer's
 * heuristic flags, even when the variable was escaped three lines earlier.
 */
test('no bare variable is echoed', function () {
    expect(review_guidelines_matches('/\becho\s+\$[A-Za-z_][\w\->\[\]\'"]*\s*;/'))->toBe([]);
});

/**
 * Suppressions the reviewer does not accept. The annotation silences our gate and
 * nothing else; the code still gets flagged in the review email.
 */
test('rejected findings are fixed, not suppressed', function () {
    $forbidden = [
        'WordPress.WP.AlternativeFunctions.curl_',
        'RestrictedVariables.cache_constraints___COOKIE',
        'WordPress.Security.EscapeOutput.OutputNotEscaped',
    ];

    $hits = [];
    foreach ($forbidden as $sniff) {
        foreach (review_guidelines_matches('/phpcs:(ignore|disable)[^\n]*' . preg_quote($sniff, '/') . '/', false) as $hit) {
            $hits[] = $hit . ' ' . $sniff;
        }
    }

    expect($hits)->toBe([]);
});

test('inline CSS is not built in PHP', function () {
    // Styles belong in assets/css/, enqueued on the screen that needs them.
    expect(review_guidelines_matches('/(?<![\w$>:])wp_add_inline_style\s*\(/'))->toBe([]);
});

test('prompt text from a request is never run through a tag-stripping sanitizer', function () {
    // 1.24.0 saved assistants through sanitize_textarea_field(), which deleted every tag
    // and <!--more--> from the system prompt: instructions such as "preserve <p> and
    // <iframe>" never reached the model. Prompts take sanitize_prompt_template().
    $hits = review_guidelines_matches(
        '/(sanitize_textarea_field|sanitize_text_field|wp_strip_all_tags|strip_tags|wp_kses\w*)\s*\(\s*(wp_unslash\s*\(\s*)?\$_(POST|GET|REQUEST)\[[\'"]\w*(prompt|template|criteria|objective|purpose|schema|user_message|instruction)\w*[\'"]\]/'
    );

    expect($hits)->toBe([], "Use sanitize_prompt_template() for prompt fields:\n" . implode("\n", $hits));
});

test('inline scripts only carry data encoded with wp_json_encode()', function () {
    // The 2026-12 round flagged TemplateAssets::add_inline_script(), a wrapper that
    // passed any string to wp_add_inline_script(). Inline scripts here only hand data
    // to an enqueued script, so each call must encode it at the call site.
    $hits = [];
    foreach (review_guidelines_shipped_sources() as $path => $source) {
        $offset = 0;
        while (preg_match('/(?<![\w$>:])wp_add_inline_script\s*\(/', $source, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $start = $m[0][1] + strlen($m[0][0]);
            $depth = 1;
            $end = $start;
            for ($i = $start, $n = strlen($source); $i < $n && $depth > 0; $i++) {
                $depth += $source[$i] === '(' ? 1 : ($source[$i] === ')' ? -1 : 0);
                $end = $i;
            }
            if (!str_contains(substr($source, $start, $end - $start), 'wp_json_encode(')) {
                $hits[] = $path . ':' . (substr_count(substr($source, 0, $m[0][1]), "\n") + 1);
            }
            $offset = $end;
        }
    }

    expect($hits)->toBe([]);
});

test('client addresses never come from forwarding headers', function () {
    // The receiver's IP allow-list trusted X-Forwarded-For / Client-IP, which the client
    // writes itself (2026-12 round). Core\IpAllowList reads REMOTE_ADDR only.
    expect(review_guidelines_matches('/HTTP_(X_FORWARDED_FOR|CLIENT_IP|X_REAL_IP|FORWARDED)\b/'))->toBe([]);
});

test('plugin tables are migrated with dbDelta(), never dropped', function () {
    // LogsManager compared column types itself, took MySQL 8's `bigint unsigned` for
    // corruption and dropped the logs table on reactivation, keeping 1,000 rows
    // (2026-12 round). Schema changes go through dbDelta(), which only adds.
    expect(review_guidelines_matches('/\bDROP\s+TABLE\b/i'))->toBe([]);
});

/**
 * The plugin directory is read-only to the plugin: it is replaced on every update, and a
 * world-writable directory inside it is the first thing the reviewer flags. Twig used to
 * compile into cache/twig with chmod 0777 (1.28.3 removed the cache).
 */
test('nothing creates, chmods or opens up directories', function () {
    expect(review_guidelines_matches('/\b0777\b/'))->toBe([]);
    expect(review_guidelines_matches('/(?<![\w$>:])(chmod|chown|chgrp|mkdir|rmdir|tempnam)\s*\(/'))->toBe([]);
    // wp_mkdir_p() is the WordPress way, but nothing here needs a directory of its own.
    expect(review_guidelines_matches('/(?<![\w$>:])wp_mkdir_p\s*\(/'))->toBe([]);
});

test('Twig environments run without a filesystem compile cache', function () {
    $root = dirname(__DIR__, 2);
    foreach (['includes/Templating/TwigEngine.php', 'includes/Templating/TemplateRenderer.php'] as $file) {
        $source = file_get_contents($root . '/' . $file);
        expect($source)->toContain('new Environment(');
        expect(preg_match_all("/['\"]cache['\"]\\s*=>\\s*([^,\\n]+)/", $source, $m))->toBeGreaterThan(0, $file);
        foreach ($m[1] as $value) {
            expect(trim($value))->toBe('false', $file);
        }
    }
});

test('the plugin writes and deletes no files directly', function () {
    // Uploads are copied with wp_upload_bits() (Receiver\Managers\MediaManager);
    // nothing else writes to disk. polytrans_cleanup_bg_log() unlinked a path taken
    // from a cron argument and was removed in 1.28.3.
    expect(review_guidelines_matches('/(?<![\w$>:])(unlink|file_put_contents|copy|rename|fwrite|fputs)\s*\(/'))->toBe([]);
    expect(review_guidelines_matches('/(?<![\w$>:])wp_delete_file\s*\(/'))->toBe([]);
});

test('errors are not silenced with the @ operator', function () {
    // @set_time_limit(), @ob_end_flush(), @preg_match() and friends: check first
    // (function_exists(), ob_get_level(), a validated pattern) instead of hiding the warning.
    $hits = review_guidelines_matches('/(?<![\w\'"@.])@\s*\\\\?[A-Za-z_][\w\\\\]*\s*\(/');

    expect($hits)->toBe([], "Replace the @ with a check:\n" . implode("\n", $hits));
});

test('stored data is never unserialized into objects', function () {
    // PHP serialisation of our own data was replaced by JSON (RefinementRunStorage,
    // 1.28.3). unserialize() must forbid classes.
    $hits = array_filter(
        review_guidelines_matches('/(?<![\w$>:])unserialize\s*\(/'),
        static function (string $hit): bool {
            [$path, $line] = explode(':', $hit);
            $text = explode("\n", review_guidelines_shipped_sources()[$path])[(int) $line - 1];
            return !str_contains($text, "'allowed_classes' => false");
        }
    );
    expect(array_values($hits))->toBe([]);

    // maybe_unserialize() is WordPress's own reader for post meta, which WordPress
    // itself stores serialised. Only the meta readers may use it.
    $meta_readers = [
        'includes/PostProcessing/Providers/MetaDataProvider.php',
        'includes/PostProcessing/Providers/PostDataProvider.php',
        'includes/Receiver/Managers/MetadataManager.php',
    ];
    $hits = array_filter(
        review_guidelines_matches('/(?<![\w$>:])maybe_unserialize\b/'),
        static fn (string $hit): bool => !in_array(explode(':', $hit)[0], $meta_readers, true)
    );
    expect(array_values($hits))->toBe([]);
});

test('schema upgrades run once per version, not on every admin request', function () {
    // admin_init used to run SHOW TABLES, SHOW COLUMNS, ALTER and dbDelta() on every
    // admin page load. The stored polytrans_db_version gates it now.
    $main = file_get_contents(dirname(__DIR__, 2) . '/treetank-trans.php');
    expect($main)->toMatch("/get_option\\('polytrans_db_version', 0\\) === POLYTRANS_DB_VERSION/");
    expect(review_guidelines_matches('/\bALTER\s+TABLE\b/i'))->toBe([]);
});
