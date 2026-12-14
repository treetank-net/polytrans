<?php

declare(strict_types=1);

use PolyTrans\Core\IpAllowList;

if (!function_exists('wp_unslash')) {
    function wp_unslash($value)
    {
        return is_string($value) ? stripslashes($value) : $value;
    }
}

/**
 * The 2026-12 review round: the receiver took the client address from
 * X-Forwarded-For / Client-IP, which the client writes itself, so one header
 * satisfied the allow-list.
 */
afterEach(function () {
    unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CLIENT_IP']);
});

it('takes the client address from the connection, never from forwarding headers', function () {
    $_SERVER['REMOTE_ADDR'] = '198.51.100.7';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.10';
    $_SERVER['HTTP_CLIENT_IP'] = '203.0.113.10';

    expect(IpAllowList::client_ip())->toBe('198.51.100.7');
    expect(IpAllowList::allows(IpAllowList::client_ip(), ['203.0.113.10']))->toBeFalse();
});

it('returns no address when REMOTE_ADDR is missing or malformed', function () {
    expect(IpAllowList::client_ip())->toBe('');
    $_SERVER['REMOTE_ADDR'] = 'not-an-ip';
    expect(IpAllowList::client_ip())->toBe('');
    expect(IpAllowList::allows('', ['0.0.0.0/0']))->toBeFalse();
});

it('matches exact IPv4 addresses and CIDR ranges', function () {
    $entries = ['203.0.113.10', '10.0.0.0/8', '192.168.1.0/25'];

    expect(IpAllowList::allows('203.0.113.10', $entries))->toBeTrue();
    expect(IpAllowList::allows('203.0.113.11', $entries))->toBeFalse();
    expect(IpAllowList::allows('10.200.3.4', $entries))->toBeTrue();
    expect(IpAllowList::allows('11.0.0.1', $entries))->toBeFalse();
    expect(IpAllowList::allows('192.168.1.127', $entries))->toBeTrue();
    expect(IpAllowList::allows('192.168.1.128', $entries))->toBeFalse();
});

it('matches IPv6 and never mixes address families', function () {
    $entries = ['2001:db8::/32', '::1'];

    expect(IpAllowList::allows('2001:db8:abcd::5', $entries))->toBeTrue();
    expect(IpAllowList::allows('2001:db9::5', $entries))->toBeFalse();
    expect(IpAllowList::allows('::1', $entries))->toBeTrue();
    expect(IpAllowList::allows('127.0.0.1', $entries))->toBeFalse();
    expect(IpAllowList::allows('2001:db8::1', ['0.0.0.0/0']))->toBeFalse();
});

it('drops invalid entries when parsing, so a typo cannot widen the list', function () {
    $parsed = IpAllowList::parse("203.0.113.10\n10.0.0.0/8, 2001:db8::/32\nfoo\n1.2.3.4/33\n10.0.0.0/x\n203.0.113.10");

    expect($parsed)->toBe(['203.0.113.10', '10.0.0.0/8', '2001:db8::/32']);
    expect(IpAllowList::parse(['1.2.3.4', 'bad']))->toBe(['1.2.3.4']);
    expect(IpAllowList::parse(''))->toBe([]);
});
