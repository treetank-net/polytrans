<?php

declare(strict_types=1);

/**
 * Unit Tests: request values and LIKE patterns in the logs and status queries.
 *
 * @package PolyTrans
 * @subpackage Tests\Unit
 */

use PolyTrans\Core\LogsManager;
use PolyTrans\Receiver\Managers\StatusManager;

/**
 * Records prepare() calls; esc_like() mirrors wpdb's (addcslashes on _%\).
 */
final class PolyTransSqlEscapingWpdb
{
    public $prefix = 'wp_';
    public $postmeta = 'wp_postmeta';
    public $prepared = [];

    public function esc_like($text)
    {
        return addcslashes($text, '_%\\');
    }

    public function prepare($query, ...$args)
    {
        $this->prepared[] = [$query, $args];

        return $query;
    }

    public function get_results($query, $output = null)
    {
        return [];
    }
}

describe('LogsManager::order_clause', function () {
    it('accepts the listed columns and directions', function () {
        expect(LogsManager::order_clause('level', 'asc'))->toBe(' ORDER BY level ASC, id ASC');
        expect(LogsManager::order_clause('id', 'DESC'))->toBe(' ORDER BY id DESC');
    });

    it('never lets a request value reach the SQL', function () {
        $clause = LogsManager::order_clause('created_at; DROP TABLE wp_users', 'DESC; --');

        expect($clause)->toBe(' ORDER BY created_at DESC, id DESC');
    });

    it('does not loosely match non-strings', function () {
        // in_array() without strict typing matched 0 against any non-numeric string on PHP 7.
        expect(LogsManager::order_clause(0, null))->toBe(' ORDER BY created_at DESC, id DESC');
        expect(LogsManager::order_clause(['id'], ['ASC']))->toBe(' ORDER BY created_at DESC, id DESC');
    });
});

describe('StatusManager LIKE patterns', function () {
    beforeEach(function () {
        $this->previous = $GLOBALS['wpdb'] ?? null;
        $this->wpdb = new PolyTransSqlEscapingWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
    });

    afterEach(function () {
        $GLOBALS['wpdb'] = $this->previous;
    });

    it('escapes the underscores of the status key prefix', function () {
        (new StatusManager())->get_status_summary();

        [$query, $args] = $this->wpdb->prepared[0];
        expect($query)->toContain('meta_key LIKE %s');
        expect($args)->toBe(['\\_polytrans\\_translation\\_status\\_%']);
    });
});
