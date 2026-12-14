<?php

namespace PolyTrans\Core;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The API key in effect for a provider.
 *
 * A key entered in this plugin's settings wins. Without one, WordPress 7.0+ may hold a key
 * for the same provider under Settings → Connectors, as an environment variable, a
 * constant in wp-config.php or an option — in that order, the order WordPress itself uses.
 * The key is only borrowed: calls still go through this plugin's own clients.
 *
 * Every read of a provider key goes through here (`ProviderCredentialsTest` in
 * tests/Architecture). The settings screen is the exception: it shows and saves only this
 * plugin's own key, so a borrowed key never reaches the browser or our option.
 */
final class ProviderCredentials
{
    /** This plugin's setting name => the WordPress connector ID for the same provider. */
    private const CONNECTORS = [
        'openai_api_key' => 'openai',
        'claude_api_key' => 'anthropic',
        'gemini_api_key' => 'google',
    ];

    /**
     * @param string     $setting  Setting name, e.g. 'openai_api_key'.
     * @param array|null $settings The plugin settings, when the caller already has them.
     */
    public static function key(string $setting, ?array $settings = null): string
    {
        if ($settings === null) {
            $settings = (array) get_option('polytrans_settings', []);
        }
        $own = isset($settings[$setting]) && is_string($settings[$setting]) ? trim($settings[$setting]) : '';

        return $own !== '' ? $own : self::connector_key($setting);
    }

    /** Whether a key is available for the provider, from either source. */
    public static function has_key(string $setting, ?array $settings = null): bool
    {
        return self::key($setting, $settings) !== '';
    }

    /**
     * The key WordPress holds for the provider, or ''.
     */
    public static function connector_key(string $setting): string
    {
        $auth = self::connector_auth($setting);
        if ($auth === null) {
            return '';
        }

        $env = (string) ($auth['env_var_name'] ?? '');
        if ($env !== '') {
            $value = getenv($env);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        $constant = (string) ($auth['constant_name'] ?? '');
        if ($constant !== '' && defined($constant)) {
            $value = constant($constant);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        $option = (string) ($auth['setting_name'] ?? '');
        if ($option !== '') {
            $value = get_option($option, '');
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '';
    }

    /**
     * Where the borrowed key comes from: 'env', 'constant', 'database' or '' when WordPress
     * has none. For the settings screen, which names the source and never the key.
     */
    public static function connector_source(string $setting): string
    {
        $auth = self::connector_auth($setting);
        if ($auth === null) {
            return '';
        }
        $env = (string) ($auth['env_var_name'] ?? '');
        if ($env !== '' && is_string(getenv($env)) && trim((string) getenv($env)) !== '') {
            return 'env';
        }
        $constant = (string) ($auth['constant_name'] ?? '');
        if ($constant !== '' && defined($constant) && is_string(constant($constant)) && trim(constant($constant)) !== '') {
            return 'constant';
        }
        $option = (string) ($auth['setting_name'] ?? '');
        if ($option !== '' && is_string(get_option($option, '')) && trim((string) get_option($option, '')) !== '') {
            return 'database';
        }

        return '';
    }

    /**
     * One line for the settings screen when this plugin has no key of its own but WordPress
     * has one, or ''. Names where the key lives, never the key.
     */
    public static function connector_notice(string $setting, array $settings): string
    {
        $own = isset($settings[$setting]) && is_string($settings[$setting]) ? trim($settings[$setting]) : '';
        if ($own !== '') {
            return '';
        }
        switch (self::connector_source($setting)) {
            case 'env':
                $where = __('an environment variable', 'treetank-trans');
                break;
            case 'constant':
                $where = __('a constant in wp-config.php', 'treetank-trans');
                break;
            case 'database':
                $where = __('Settings → Connectors', 'treetank-trans');
                break;
            default:
                return '';
        }

        /* translators: %s: where WordPress keeps the key, e.g. "Settings → Connectors". */
        return sprintf(__('No key entered here: the key WordPress keeps in %s is used. A key entered here takes precedence.', 'treetank-trans'), $where);
    }

    /**
     * The connector's authentication block, or null before WordPress 7.0, before `init`,
     * with AI support switched off (`wp_supports_ai()`), or for a provider without one.
     */
    private static function connector_auth(string $setting): ?array
    {
        if (!isset(self::CONNECTORS[$setting]) || !function_exists('wp_get_connector')) {
            return null;
        }
        $connector = wp_get_connector(self::CONNECTORS[$setting]);
        $auth = is_array($connector) ? ($connector['authentication'] ?? null) : null;
        if (!is_array($auth) || ($auth['method'] ?? '') !== 'api_key') {
            return null;
        }

        return $auth;
    }
}
