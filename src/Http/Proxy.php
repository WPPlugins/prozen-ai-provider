<?php

declare(strict_types=1);

namespace ProzenAiProvider\Http;

use ProzenAiProvider\Admin\Settings;
use ProzenAiProvider\Auth\Credentials;

/**
 * Resolves proxy configuration and applies it to requests sent to the plugin endpoint.
 *
 * @since 1.0.0
 */
class Proxy
{
    /**
     * Returns the resolved proxy configuration.
     * Constants PROZEN_AI_PROXY_* take precedence over the database options.
     *
     * @return array{
     *     enabled: bool,
     *     scheme: string,
     *     host: string,
     *     port: int,
     *     username: string,
     *     password: string
     * } Proxy configuration.
     */
    public static function getConfig(): array
    {
        $options = (array) get_option(Settings::OPTION_NAME, []);

        $enabled = false;
        if (defined('PROZEN_AI_PROXY_ENABLED') && constant('PROZEN_AI_PROXY_ENABLED') !== '') {
            $enabled = (bool) constant('PROZEN_AI_PROXY_ENABLED');
        } elseif (!empty($options['proxy_enabled'])) {
            $enabled = true;
        }

        if (!$enabled) {
            return [
                'enabled'   => false,
                'scheme'    => 'http',
                'host'      => '',
                'port'      => 0,
                'username'  => '',
                'password'  => '',
            ];
        }

        $scheme = 'http';
        if (defined('PROZEN_AI_PROXY_SCHEME') && constant('PROZEN_AI_PROXY_SCHEME') !== '') {
            $scheme = (string) constant('PROZEN_AI_PROXY_SCHEME');
        } elseif (isset($options['proxy_scheme']) && is_string($options['proxy_scheme'])) {
            $scheme = $options['proxy_scheme'];
        }
        $scheme = strtolower($scheme);
        if ($scheme !== 'http' && $scheme !== 'socks5') {
            $scheme = 'http';
        }

        $host = '';
        if (defined('PROZEN_AI_PROXY_HOST') && constant('PROZEN_AI_PROXY_HOST') !== '') {
            $host = (string) constant('PROZEN_AI_PROXY_HOST');
        } elseif (isset($options['proxy_host']) && is_string($options['proxy_host'])) {
            $host = trim($options['proxy_host']);
        }

        $port = 0;
        if (defined('PROZEN_AI_PROXY_PORT') && constant('PROZEN_AI_PROXY_PORT') !== '') {
            $port = absint(constant('PROZEN_AI_PROXY_PORT'));
        } elseif (isset($options['proxy_port']) && is_numeric($options['proxy_port'])) {
            $port = absint($options['proxy_port']);
        }

        $username = '';
        if (defined('PROZEN_AI_PROXY_USERNAME') && constant('PROZEN_AI_PROXY_USERNAME') !== '') {
            $username = (string) constant('PROZEN_AI_PROXY_USERNAME');
        } elseif (isset($options['proxy_username']) && is_string($options['proxy_username'])) {
            $username = $options['proxy_username'];
        }

        $password = '';
        if (defined('PROZEN_AI_PROXY_PASSWORD') && constant('PROZEN_AI_PROXY_PASSWORD') !== '') {
            $password = (string) constant('PROZEN_AI_PROXY_PASSWORD');
        } elseif (isset($options['proxy_password']) && is_string($options['proxy_password'])) {
            $password = Credentials::decryptSecret($options['proxy_password']);
        }

        return [
            'enabled'   => true,
            'scheme'    => $scheme,
            'host'      => $host,
            'port'      => $port,
            'username'  => $username,
            'password'  => $password,
        ];
    }

    /**
     * Checks whether the given URL targets the configured plugin API endpoint.
     * Compares scheme, host, effective port, and configured base path prefix so
     * unrelated requests (such as WordPress core updates or loopback requests on
     * another port of localhost) are never matched.
     *
     * @param string $url Target URL.
     * @return bool True if the URL targets the configured plugin endpoint.
     */
    public static function isPluginRequest(string $url): bool
    {
        $targetParts = wp_parse_url($url);
        $baseParts = wp_parse_url(Settings::getBaseUrl());

        if (!is_array($targetParts) || !is_array($baseParts)) {
            return false;
        }

        $targetHost = isset($targetParts['host']) && is_string($targetParts['host']) ? $targetParts['host'] : '';
        $baseHost = isset($baseParts['host']) && is_string($baseParts['host']) ? $baseParts['host'] : '';
        if ($targetHost === '' || $baseHost === '' || strcasecmp($targetHost, $baseHost) !== 0) {
            return false;
        }

        $targetScheme = isset($targetParts['scheme']) && is_string($targetParts['scheme']) ? strtolower($targetParts['scheme']) : '';
        $baseScheme = isset($baseParts['scheme']) && is_string($baseParts['scheme']) ? strtolower($baseParts['scheme']) : '';
        if ($targetScheme === '' || $baseScheme === '' || $targetScheme !== $baseScheme) {
            return false;
        }

        $defaultPort = static function (string $scheme): int {
            if ($scheme === 'https') {
                return 443;
            }
            if ($scheme === 'http') {
                return 80;
            }
            return 0;
        };

        $targetPort = isset($targetParts['port']) ? (int) $targetParts['port'] : $defaultPort($targetScheme);
        $basePort = isset($baseParts['port']) ? (int) $baseParts['port'] : $defaultPort($baseScheme);
        if ($targetPort !== $basePort) {
            return false;
        }

        $basePath = isset($baseParts['path']) && is_string($baseParts['path']) ? rtrim($baseParts['path'], '/') : '';
        if ($basePath !== '') {
            $targetPath = isset($targetParts['path']) && is_string($targetParts['path']) ? $targetParts['path'] : '';
            if ($targetPath !== $basePath && strncmp($targetPath, $basePath . '/', strlen($basePath) + 1) !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns whether the proxy should be applied for the given URL.
     *
     * @param string $url Target URL.
     * @return bool True if proxy should be applied.
     */
    public static function shouldApply(string $url): bool
    {
        $config = self::getConfig();
        if (!$config['enabled'] || $config['host'] === '' || $config['port'] === 0) {
            return false;
        }

        if (!self::isPluginRequest($url)) {
            return false;
        }

        $targetHost = wp_parse_url($url, PHP_URL_HOST);
        if (!is_string($targetHost) || $targetHost === '') {
            return false;
        }

        $isLoopback = in_array(strtolower($targetHost), ['localhost', '127.0.0.1', '::1', '[::1]'], true);
        $bypassLoopback = function_exists('apply_filters')
            ? (bool) apply_filters('prozen_ai_proxy_bypass_localhost', $isLoopback, $url, $config)
            : $isLoopback;

        if ($bypassLoopback) {
            return false;
        }

        return true;
    }

    /**
     * Injects proxy settings into WordPress HTTP request arguments for plugin requests.
     * Applied via http_api_curl in applyCurlOptions() for both HTTP
     * (CONNECT tunnel for HTTPS) and SOCKS5 proxy schemes.
     *
     * @param array<string, mixed> $args Request arguments.
     * @param string               $url Target URL.
     * @return array<string, mixed>
     */
    public static function applyToRequestArgs(array $args, string $url): array
    {
        if (!self::shouldApply($url)) {
            return $args;
        }

        $args['prozen_ai_proxy_config'] = self::getConfig();

        return $args;
    }

    /**
     * Applies proxy options to the cURL handle.
     * Hooked on http_api_curl. Handles both HTTP (CONNECT tunnel for HTTPS)
     * and SOCKS5 proxy schemes.
     *
     * @param resource $handle cURL handle.
     * @param array<string, mixed> $args Request arguments.
     * @param string $url Target URL.
     * @return resource
     */
    public static function applyCurlOptions($handle, array $args, string $url)
    {
        $isCurlHandle = is_resource($handle) || (is_object($handle) && get_class($handle) === 'CurlHandle');
        if (!$isCurlHandle) {
            return $handle;
        }

        if (!isset($args['prozen_ai_proxy_config']) || !is_array($args['prozen_ai_proxy_config'])) {
            return $handle;
        }

        $config = $args['prozen_ai_proxy_config'];
        if (!$config['enabled'] || $config['host'] === '' || $config['port'] === 0) {
            return $handle;
        }

        if ($config['scheme'] !== 'http' && $config['scheme'] !== 'socks5') {
            return $handle;
        }

        $options = [
            CURLOPT_PROXY => $config['host'] . ':' . $config['port'],
        ];

        if ($config['scheme'] === 'socks5') {
            $options[CURLOPT_PROXYTYPE] = defined('CURLPROXY_SOCKS5_HOSTNAME') ? CURLPROXY_SOCKS5_HOSTNAME : CURLPROXY_SOCKS5;
        } elseif (wp_parse_url($url, PHP_URL_SCHEME) === 'https') {
            // HTTP proxy: force CONNECT tunnel for HTTPS targets.
            $options[CURLOPT_HTTPPROXYTUNNEL] = true;
        }

        if ($config['username'] !== '') {
            $userpwd = $config['username'];
            if ($config['password'] !== '') {
                $userpwd .= ':' . $config['password'];
            }
            $options[CURLOPT_PROXYUSERPWD] = $userpwd;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- The http_api_curl hook is the only way to configure SOCKS5 proxies.
        curl_setopt_array($handle, $options);

        return $handle;
    }
}
