<?php

namespace PolyTrans\Core;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The optional IP allow-list of the two REST endpoints (`/translation/translate` and
 * `/translation/receive-post`), set under Translations → Settings → Advanced.
 *
 * The address compared is `REMOTE_ADDR` and nothing else. `X-Forwarded-For` and
 * `Client-IP` are written by the client, so trusting them let anybody satisfy the list
 * with one header. Behind a reverse proxy `REMOTE_ADDR` is the proxy, and the proxy's
 * address is what belongs on the list.
 *
 * An empty list means no IP restriction: the endpoints then rely on the shared secret
 * alone, as they always have.
 */
class IpAllowList
{
    /** Key in `polytrans_settings`. */
    public const SETTING = 'allowed_ips';

    /**
     * Turn the settings textarea into a list of valid entries.
     *
     * Entries are separated by new lines, commas or spaces. Anything that is not an
     * IPv4/IPv6 address or a CIDR range is dropped, so a typo cannot widen the list.
     *
     * @param string|array $input Raw textarea value, or an already stored list.
     * @return list<string>
     */
    public static function parse($input): array
    {
        if (is_array($input)) {
            $input = implode("\n", array_map('strval', $input));
        }

        $entries = [];
        foreach (preg_split('/[\s,]+/', (string) $input, -1, PREG_SPLIT_NO_EMPTY) as $entry) {
            if (self::is_valid_entry($entry) && !in_array($entry, $entries, true)) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * Whether the current request may reach an endpoint under the stored list.
     */
    public static function permits_current_request(): bool
    {
        $settings = get_option('polytrans_settings', []);
        $entries = self::parse(is_array($settings) ? ($settings[self::SETTING] ?? []) : []);

        if ($entries === []) {
            return true;
        }

        $client_ip = self::client_ip();
        if (self::allows($client_ip, $entries)) {
            return true;
        }

        LogsManager::log('Endpoint request refused: client IP is not on the allow-list', 'warning', [
            'source' => 'ip_allow_list',
            'client_ip' => $client_ip,
        ]);

        return false;
    }

    /**
     * The address the connection came from. Never a request header.
     */
    public static function client_ip(): string
    {
        $remote = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';

        return filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : '';
    }

    /**
     * Whether $ip matches one of $entries (exact addresses or CIDR ranges, IPv4 or IPv6).
     *
     * @param string       $ip
     * @param list<string> $entries
     */
    public static function allows(string $ip, array $entries): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $packed_ip = inet_pton($ip);

        foreach ($entries as $entry) {
            if (self::matches($packed_ip, (string) $entry)) {
                return true;
            }
        }

        return false;
    }

    private static function is_valid_entry(string $entry): bool
    {
        if (strpos($entry, '/') === false) {
            return filter_var($entry, FILTER_VALIDATE_IP) !== false;
        }

        [$subnet, $bits] = explode('/', $entry, 2);
        if (filter_var($subnet, FILTER_VALIDATE_IP) === false || !ctype_digit($bits)) {
            return false;
        }

        $max = filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? 32 : 128;

        return (int) $bits <= $max;
    }

    private static function matches(string $packed_ip, string $entry): bool
    {
        if (!self::is_valid_entry($entry)) {
            return false;
        }

        $bits = null;
        if (strpos($entry, '/') !== false) {
            [$entry, $bits] = explode('/', $entry, 2);
            $bits = (int) $bits;
        }

        $packed_entry = inet_pton($entry);
        if ($packed_entry === false || strlen($packed_entry) !== strlen($packed_ip)) {
            return false; // IPv4 never matches an IPv6 entry, and the other way round.
        }

        if ($bits === null) {
            return $packed_entry === $packed_ip;
        }

        $whole_bytes = intdiv($bits, 8);
        if (substr($packed_ip, 0, $whole_bytes) !== substr($packed_entry, 0, $whole_bytes)) {
            return false;
        }

        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed_ip[$whole_bytes]) & $mask) === (ord($packed_entry[$whole_bytes]) & $mask);
    }
}
