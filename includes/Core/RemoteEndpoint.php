<?php

namespace PolyTrans\Core;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * TLS rules for requests to the translation endpoints of another site (multi-server mode).
 *
 * The certificate is verified. A staging setup whose endpoints have no valid certificate
 * can switch that off for these requests only, with the `polytrans_remote_sslverify`
 * filter, instead of the whole site losing verification. Provider APIs are always
 * verified (`Http\HttpClient`); requests to this site follow WordPress's
 * `https_local_ssl_verify` (`Loopback`).
 */
final class RemoteEndpoint
{
    public static function sslverify(string $url): bool
    {
        /**
         * Whether to verify the certificate of a remote translation endpoint.
         *
         * @param bool   $verify Default true.
         * @param string $url    The endpoint URL.
         */
        return (bool) apply_filters('polytrans_remote_sslverify', true, $url);
    }
}
