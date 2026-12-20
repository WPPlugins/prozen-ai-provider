<?php

/**
 * Plugin Name:       Prozen AI Provider
 * Description:       Universal OpenAI-compatible AI Provider for WordPress AI Client with built-in HTTP/SOCKS5 proxy support for local and cloud endpoints.
 * Requires at least: 7.0
 * Requires PHP:      7.4
 * Version:           1.0.0
 * Author:            Igor Torkhov
 * Author URI:        https://prozen.ru/
 * License:           GPL-2.0-or-later
 * License URI:       https://spdx.org/licenses/GPL-2.0-or-later.html
 * Text Domain:       prozen-ai-provider
 * Domain Path:       /languages
 *
 * @package ProzenAiProvider
 */

declare(strict_types=1);

namespace ProzenAiProvider;

use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use ProzenAiProvider\Admin\Settings;
use ProzenAiProvider\Auth\Credentials;
use ProzenAiProvider\Provider\ProzenProvider;

if (!defined('ABSPATH')) {
    return;
}

require_once __DIR__ . '/src/autoload.php';

Settings::init();

/**
 * Registers the Prozen AI Provider with the AI Client.
 *
 * @since 1.0.0
 *
 * @return void
 */
function register_provider(): void
{
    if (!class_exists(AiClient::class)) {
        return;
    }

    $registry = AiClient::defaultRegistry();

    if ($registry->hasProvider(ProzenProvider::class)) {
        return;
    }

    $registry->registerProvider(ProzenProvider::class);
}

add_action('init', __NAMESPACE__ . '\\register_provider', 5);

/**
 * Registers fallback request authentication after core has supplied credentials.
 *
 * An empty API key allows local OpenAI-compatible endpoints without authentication.
 *
 * @since 1.0.0
 *
 * @return void
 */
function register_fallback_authentication(): void
{
    if (!class_exists(AiClient::class) || !class_exists(ApiKeyRequestAuthentication::class)) {
        return;
    }

    $registry = AiClient::defaultRegistry();
    if (!$registry->hasProvider(ProzenProvider::ID)) {
        return;
    }

    if ($registry->getProviderRequestAuthentication(ProzenProvider::ID) !== null) {
        return;
    }

    $registry->setProviderRequestAuthentication(
        ProzenProvider::ID,
        new ApiKeyRequestAuthentication(Credentials::getApiKey())
    );
}

add_action('init', __NAMESPACE__ . '\\register_fallback_authentication', 15);

/**
 * Declares the keyless-capable Prozen connector as configured to the AI plugin.
 *
 * @since 1.0.0
 *
 * @param bool                $hasCredentials Whether credentials are already available.
 * @param array<string,mixed> $connectors     Registered active AI connectors.
 * @return bool Whether AI credentials or a keyless connector are available.
 */
function filter_ai_credentials(bool $hasCredentials, array $connectors): bool
{
    return $hasCredentials || isset($connectors[ProzenProvider::ID]);
}

add_filter('wpai_has_ai_credentials', __NAMESPACE__ . '\\filter_ai_credentials', 10, 2);
