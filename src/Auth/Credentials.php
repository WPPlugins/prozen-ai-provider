<?php

declare(strict_types=1);

namespace ProzenAiProvider\Auth;

use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use ProzenAiProvider\Admin\Settings;
use ProzenAiProvider\Provider\ProzenProvider;

/**
 * Resolves the API key and protects secrets stored in the options table.
 *
 * @since 1.0.0
 */
class Credentials
{
    /**
     * Prefix marking a secret value that is stored encrypted.
     */
    private const SECRET_PREFIX = 'prozen-ai-enc:v1:';

    /**
     * Returns the API key explicitly configured via constant only.
     *
     * @return string Explicit API key or empty string.
     */
    public static function getExplicitApiKey(): string
    {
        if (defined('PROZEN_AI_API_KEY') && is_string(constant('PROZEN_AI_API_KEY'))) {
            return (string) constant('PROZEN_AI_API_KEY');
        }

        return '';
    }

    /**
     * Returns whether API key authentication is enabled in plugin settings.
     *
     * @return bool True if API key usage is enabled.
     */
    public static function isApiKeyEnabled(): bool
    {
        $options = (array) get_option(Settings::OPTION_NAME, []);
        return isset($options[Settings::USE_API_KEY_OPTION]) ? (bool) $options[Settings::USE_API_KEY_OPTION] : true;
    }

    /**
     * Returns the active API key from the constant, the environment or the AI Client authentication.
     * Respects the "Use API Key" setting and returns an empty string when disabled.
     *
     * @return string Active API key.
     */
    public static function getApiKey(): string
    {
        if (!self::isApiKeyEnabled()) {
            return '';
        }

        $explicit = self::getExplicitApiKey();
        if ($explicit !== '') {
            return $explicit;
        }

        $environmentApiKey = getenv('PROZEN_AI_API_KEY');
        if (is_string($environmentApiKey) && trim($environmentApiKey) !== '') {
            return trim($environmentApiKey);
        }

        return self::getRegistryApiKey();
    }

    /**
     * Returns the API key held by the AI Client request authentication of this provider.
     *
     * @return string API key or empty string.
     */
    private static function getRegistryApiKey(): string
    {
        if (!class_exists(AiClient::class) || !class_exists(ApiKeyRequestAuthentication::class)) {
            return '';
        }

        try {
            $registry = AiClient::defaultRegistry();
            if (!$registry->hasProvider(ProzenProvider::ID)) {
                return '';
            }

            $authentication = $registry->getProviderRequestAuthentication(ProzenProvider::ID);
        } catch (\Throwable $e) {
            return '';
        }

        return $authentication instanceof ApiKeyRequestAuthentication
            ? trim($authentication->getApiKey())
            : '';
    }

    /**
     * Checks whether a stored value carries the encrypted-secret prefix.
     *
     * @param string $value Stored value.
     * @return bool True if the value was encrypted by this plugin.
     */
    public static function isEncryptedSecret(string $value): bool
    {
        return strncmp($value, self::SECRET_PREFIX, strlen(self::SECRET_PREFIX)) === 0;
    }

    /**
     * Derives the symmetric key used to protect stored secrets.
     *
     * @return string Raw 32-byte key.
     */
    private static function getSecretKey(): string
    {
        return hash('sha256', wp_salt('auth'), true);
    }

    /**
     * Encrypts a secret for storage in the options table.
     *
     * Empty and already encrypted values are returned unchanged. When libsodium
     * is unavailable the value is returned as is.
     *
     * @param string $plain Plain text secret.
     * @return string Encrypted value with prefix, or the input unchanged.
     */
    public static function encryptSecret(string $plain): string
    {
        if ($plain === '' || self::isEncryptedSecret($plain)) {
            return $plain;
        }

        if (!function_exists('sodium_crypto_secretbox') || !defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES')) {
            return $plain;
        }

        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plain, $nonce, self::getSecretKey());

        return self::SECRET_PREFIX . base64_encode($nonce . $cipher);
    }

    /**
     * Decrypts a stored secret.
     *
     * Values without the encrypted prefix are treated as legacy plain text and
     * returned unchanged. Returns an empty string if decryption fails, for
     * example after the WordPress salts were rotated.
     *
     * @param string $stored Stored value.
     * @return string Plain text secret.
     */
    public static function decryptSecret(string $stored): string
    {
        if (!self::isEncryptedSecret($stored)) {
            return $stored;
        }

        if (!function_exists('sodium_crypto_secretbox_open') || !defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES')) {
            return '';
        }

        $raw = base64_decode(substr($stored, strlen(self::SECRET_PREFIX)), true);
        if (!is_string($raw) || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return '';
        }

        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open($cipher, $nonce, self::getSecretKey());

        return is_string($plain) ? $plain : '';
    }
}
