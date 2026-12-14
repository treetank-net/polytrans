<?php

namespace PolyTrans\Receiver\Managers;

use PolyTrans\Core\EndpointAuth;
use PolyTrans\Core\IpAllowList;

/**
 * Handles security validation for translation receiver endpoints.
 */

if (!defined('ABSPATH')) {
    exit;
}

class SecurityManager
{
    /**
     * Validates permission for translation receiver endpoints.
     * 
     * @param WP_REST_Request $request The REST API request
     * @return bool True if authorized, false otherwise
     */
    public function validate_permission($request)
    {
        $settings = get_option('polytrans_settings', []);
        $secret = isset($settings['translation_receiver_secret']) ? $settings['translation_receiver_secret'] : '';
        $method = isset($settings['translation_receiver_secret_method']) ? $settings['translation_receiver_secret_method'] : 'header_bearer';
        $custom_header_name = isset($settings['translation_receiver_secret_custom_header']) ? $settings['translation_receiver_secret_custom_header'] : 'x-polytrans-secret';

        // "none" alone is not consent. It opens this endpoint only together with
        // TREETANK_TRANS_ALLOW_UNAUTHENTICATED_ENDPOINTS in wp-config.php, because this
        // endpoint creates posts and triggers workflows. See EndpointAuth.
        if (EndpointAuth::is_unauthenticated_method($method)) {
            if (EndpointAuth::allows_unauthenticated()) {
                return true;
            }

            \PolyTrans_Logs_Manager::log(EndpointAuth::refusal_message(), 'warning');

            return false;
        }

        if (!$secret) {
            \PolyTrans_Logs_Manager::log(
                'Translation receiver request rejected: no receiver secret is configured. '
                    . 'Set one under Translations → Settings → Advanced.',
                'warning'
            );
            return false;
        }

        $provided_secret = '';

        switch ($method) {
            case 'get_param':
                $provided_secret = $request->get_param('secret') ?: '';
                break;
            case 'header_bearer':
                $auth_header = $request->get_header('authorization');
                if ($auth_header && strpos($auth_header, 'Bearer ') === 0) {
                    $provided_secret = substr($auth_header, 7);
                }
                break;
            case 'header_custom':
                $provided_secret = $request->get_header($custom_header_name) ?: '';
                break;
            case 'post_param':
                $body = $request->get_json_params();
                $provided_secret = isset($body['secret']) ? $body['secret'] : '';
                break;
        }

        // Cast: get_header() returns null for an absent header, and hash_equals() takes strings.
        $is_valid = hash_equals($secret, is_string($provided_secret) ? $provided_secret : '');

        if (!$is_valid) {
            \PolyTrans_Logs_Manager::log("Translation receiver authentication failed", "info");
        }

        return $is_valid;
    }

    /**
     * Validates the optional IP allow-list. See Core\IpAllowList.
     *
     * @param WP_REST_Request $request The REST API request (unused: the address comes from the connection)
     * @return bool True if IP is allowed, false otherwise
     */
    public function validate_ip_address($request)
    {
        return IpAllowList::permits_current_request();
    }
}
