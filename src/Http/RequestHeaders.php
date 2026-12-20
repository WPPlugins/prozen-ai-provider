<?php

declare(strict_types=1);

namespace ProzenAiProvider\Http;

use WordPress\AiClient\Common\Exception\RuntimeException;
use WordPress\AiClient\Providers\Http\Contracts\WithRequestAuthenticationInterface;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WordPress\AiClient\Providers\Http\DTO\Request;
use ProzenAiProvider\Admin\Settings;
use ProzenAiProvider\Auth\Credentials;

/**
 * Builds consistent HTTP headers and handles conditional request authentication.
 *
 * @since 1.0.0
 */
class RequestHeaders
{
    public const USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) ProzenAIProvider/1.0';

    /**
     * Builds standard request headers for the configured OpenAI-compatible endpoint.
     *
     * @param string|null $baseUrl Target base URL (defaults to Settings::getBaseUrl()).
     * @param string|null $apiKey API key (defaults to Credentials::getApiKey()).
     * @param bool        $includeJsonContentType Whether to include Content-Type: application/json.
     * @return array<string, string> Request headers.
     */
    public static function build(
        ?string $baseUrl = null,
        ?string $apiKey = null,
        bool $includeJsonContentType = true
    ): array {
        $resolvedBaseUrl = $baseUrl !== null ? $baseUrl : Settings::getBaseUrl();
        $resolvedApiKey = $apiKey !== null ? $apiKey : Credentials::getApiKey();

        $headers = [];
        if ($includeJsonContentType) {
            $headers['Content-Type'] = 'application/json';
        }

        if ($resolvedApiKey !== '' && Credentials::isApiKeyEnabled()) {
            $headers['Authorization'] = 'Bearer ' . $resolvedApiKey;
        }

        // OpenRouter (and many proxies) may block the default WordPress User-Agent.
        $userAgent = function_exists('apply_filters')
            ? apply_filters('prozen_ai_user_agent', self::USER_AGENT, $resolvedBaseUrl)
            : self::USER_AGENT;
        $headers['User-Agent'] = is_string($userAgent) && $userAgent !== '' ? $userAgent : self::USER_AGENT;

        $baseHost = wp_parse_url($resolvedBaseUrl, PHP_URL_HOST);

        if (is_string($baseHost) && stripos($baseHost, 'openrouter.ai') !== false) {
            if (function_exists('get_site_url')) {
                $headers['HTTP-Referer'] = (string) get_site_url();
            }
            if (function_exists('get_bloginfo')) {
                $headers['X-Title'] = (string) get_bloginfo('name');
            }
        }

        return $headers;
    }

    /**
     * Applies registry request authentication only when API key usage is enabled and non-empty.
     * Prevents WordPress Connectors API or empty fallback credentials from sending
     * an Authorization header when "Use API Key" is disabled or when using keyless endpoints.
     *
     * @param Request                            $request Request DTO.
     * @param WithRequestAuthenticationInterface $subject Model or metadata directory holding auth.
     * @return Request Authenticated request or original request.
     */
    public static function authenticateRequest(Request $request, WithRequestAuthenticationInterface $subject): Request
    {
        if (!Credentials::isApiKeyEnabled() || $request->hasHeader('Authorization')) {
            return $request;
        }

        try {
            $authentication = $subject->getRequestAuthentication();
        } catch (RuntimeException $e) {
            return $request;
        }

        if ($authentication instanceof ApiKeyRequestAuthentication && trim($authentication->getApiKey()) === '') {
            return $request;
        }

        return $authentication->authenticateRequest($request);
    }
}
