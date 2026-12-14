<?php

declare(strict_types=1);

/**
 * Architecture Tests: SQL the WordPress.org reviewer flags.
 *
 * Each rule is a pattern that an annotation hid from our own gates but not from the
 * reviewer's read of the shipped code:
 *
 * - a LIMIT/OFFSET interpolated into the query, even when it was cast to int first,
 *   instead of a `%d` placeholder;
 * - a LIKE pattern written inline. `_` is a LIKE wildcard, so
 *   `'_polytrans_translation_status_%'` also matches `xpolytransXtranslation...`; the
 *   literal prefix goes through `$wpdb->esc_like()` and the pattern through `%s`;
 * - stacked `// phpcs:ignore` lines. An annotation covers exactly the next line, so
 *   the first of two consecutive ones suppresses nothing.
 *
 * Scans the whole plugin (includes/ and the main file), not only the SQL classes.
 */

/**
 * @return array<string, string> relative path => raw source
 */
function sql_guidelines_sources(): array
{
    static $sources = null;
    if (null !== $sources) {
        return $sources;
    }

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
    sort($files);

    $sources = [];
    foreach ($files as $file) {
        $sources[str_replace($root . '/', '', $file)] = file_get_contents($file);
    }

    return $sources;
}

/**
 * Lines matching $pattern, with comments blanked out (line numbers kept).
 *
 * @return list<string> "path:line: code"
 */
function sql_guidelines_code_matches(string $pattern): array
{
    $hits = [];
    foreach (sql_guidelines_sources() as $path => $source) {
        $code = preg_replace_callback(
            '~(?<![:\'"])//[^\n]*|/\*.*?\*/~s',
            static fn (array $m): string => preg_replace('/[^\n]/', ' ', $m[0]),
            $source
        );
        foreach (explode("\n", $code) as $index => $line) {
            if (preg_match($pattern, $line)) {
                $hits[] = $path . ':' . ($index + 1) . ': ' . trim($line);
            }
        }
    }

    return $hits;
}

test('LIMIT and OFFSET are bound with %d, never interpolated', function () {
    // `LIMIT {$limit}`, `LIMIT $limit`, `LIMIT " . $limit`
    expect(sql_guidelines_code_matches('/\b(LIMIT|OFFSET)\s+(\{\$|\$|["\']\s*\.)/'))->toBe([]);
});

test('every LIKE takes its pattern from a %s placeholder', function () {
    // An inline pattern - a literal ('_polytrans_..._%', 'expected_output_schema') or
    // an interpolated variable - instead of `LIKE %s`.
    expect(sql_guidelines_code_matches('/\bLIKE\s+(?!%s\b)[\'"{$]/'))->toBe([]);
});

test('LIKE patterns escape their literal part with esc_like()', function () {
    // A string literal that is a ready-made pattern for one of our keys: the `_` in
    // `_polytrans_` matches any character until it is escaped. Build it as
    // $wpdb->esc_like('_polytrans_..._') . '%'. A sprintf() format ('..._%s') is fine.
    expect(sql_guidelines_code_matches('/([\'"])[^\'"\n]*_polytrans[^\'"\n]*%(?![a-zA-Z0-9])[^\'"\n]*\1/'))->toBe([]);
});

test('SHOW TABLES LIKE escapes the table name', function () {
    // The table prefix and our table names contain `_`, a LIKE wildcard.
    expect(sql_guidelines_code_matches('/SHOW TABLES LIKE %s[\'"]\s*,\s*+(?!\$wpdb->esc_like\()/'))->toBe([]);
});

test('phpcs:ignore annotations are never stacked', function () {
    $hits = [];
    foreach (sql_guidelines_sources() as $path => $source) {
        $previous = false;
        foreach (explode("\n", $source) as $index => $line) {
            $current = (bool) preg_match('!^\s*//\s*phpcs:ignore\b!', $line);
            if ($current && $previous) {
                $hits[] = $path . ':' . ($index + 1);
            }
            $previous = $current;
        }
    }

    expect($hits)->toBe([]);
});
