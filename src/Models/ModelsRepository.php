<?php

declare(strict_types=1);

namespace ProzenAiProvider\Models;

use ProzenAiProvider\Admin\Settings;
use ProzenAiProvider\Auth\Credentials;
use ProzenAiProvider\Http\Proxy;
use ProzenAiProvider\Http\RequestHeaders;
use ProzenAiProvider\Provider\ProzenProvider;

/**
 * Fetches, caches and classifies the models exposed by the configured endpoint.
 *
 * @since 1.0.0
 */
class ModelsRepository
{
    /**
     * Returns the transient cache key for a base URL and API key combination.
     *
     * @param string $baseUrl Base URL.
     * @param string $apiKey API key.
     * @return string Transient key.
     */
    public static function getModelsCacheKey(string $baseUrl, string $apiKey): string
    {
        return 'prozen_ai_models_' . md5(rtrim($baseUrl, '/') . '|' . sha1($apiKey));
    }

    /**
     * Returns cached model IDs if present.
     *
     * @param string $baseUrl Base URL.
     * @param string $apiKey API key.
     * @return list<string>|null Cached model IDs or null on cache miss.
     */
    public static function getCachedModels(string $baseUrl, string $apiKey): ?array
    {
        $cached = get_transient(self::getModelsCacheKey($baseUrl, $apiKey));
        if (!is_array($cached)) {
            return null;
        }

        $models = [];
        foreach ($cached as $item) {
            if (is_string($item) && $item !== '') {
                $models[] = $item;
            }
        }

        return $models;
    }

    /**
     * Stores fetched model IDs in a WordPress transient.
     *
     * @param string       $baseUrl Base URL.
     * @param string       $apiKey API key.
     * @param list<string> $models List of model IDs.
     * @return void
     */
    public static function setCachedModels(string $baseUrl, string $apiKey, array $models): void
    {
        set_transient(self::getModelsCacheKey($baseUrl, $apiKey), array_values($models), Settings::MODELS_CACHE_TTL);
    }

    /**
     * Reduces raw /models entries to the fields the plugin actually uses.
     *
     * @param array<int|string, mixed> $modelDetails Raw model entries keyed by model ID.
     * @return list<array{id: string, architecture?: array<string, mixed>}> Reduced entries.
     */
    private static function reduceModelEntries(array $modelDetails): array
    {
        $entries = [];
        foreach ($modelDetails as $modelId => $item) {
            $id = (string) $modelId;
            if ($id === '') {
                continue;
            }

            $entry = ['id' => $id];
            if (is_array($item) && isset($item['architecture']) && is_array($item['architecture'])) {
                $entry['architecture'] = $item['architecture'];
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * Returns the transient cache key for the reduced model entries of an endpoint.
     *
     * @param string $baseUrl Base URL.
     * @param string $apiKey API key.
     * @return string Transient key.
     */
    private static function getModelEntriesCacheKey(string $baseUrl, string $apiKey): string
    {
        return 'prozen_ai_model_entries_' . md5(rtrim($baseUrl, '/') . '|' . sha1($apiKey));
    }

    /**
     * Returns the transient cache key for the last failed models request of an endpoint.
     *
     * @param string $baseUrl Base URL.
     * @param string $apiKey  API key.
     * @return string Transient key.
     */
    private static function getModelsErrorCacheKey(string $baseUrl, string $apiKey): string
    {
        return 'prozen_ai_models_error_' . md5(rtrim($baseUrl, '/') . '|' . sha1($apiKey));
    }

    /**
     * Stores reduced model entries in a WordPress transient.
     *
     * @param string                                                       $baseUrl Base URL.
     * @param string                                                       $apiKey  API key.
     * @param list<array{id: string, architecture?: array<string, mixed>}> $entries Reduced entries.
     * @return void
     */
    private static function setCachedModelEntries(string $baseUrl, string $apiKey, array $entries): void
    {
        set_transient(self::getModelEntriesCacheKey($baseUrl, $apiKey), $entries, Settings::MODELS_CACHE_TTL);
    }

    /**
     * Returns reduced /models entries, fetching them once and caching the result.
     * Single source of the models list shared by the settings page and the
     * AI Client metadata directory. Errors are cached briefly to avoid repeated slow requests.
     *
     * @param string|null $baseUrl Base URL (defaults to Settings::getBaseUrl()).
     * @param string|null $apiKey API key (defaults to Credentials::getApiKey()).
     * @return array{
     *     entries: list<array{id: string, architecture?: array<string, mixed>}>,
     *     error: array{code: int|string, message: string}|null
     * }
     */
    public static function getModelEntries(?string $baseUrl = null, ?string $apiKey = null): array
    {
        if ($baseUrl === null && !Settings::isConfigured()) {
            return [
                'entries' => [],
                'error'   => [
                    'code'    => 'not_configured',
                    'message' => __('The API base URL has not been configured yet.', 'prozen-ai-provider'),
                ],
            ];
        }

        $resolvedBaseUrl = $baseUrl !== null ? $baseUrl : Settings::getBaseUrl();
        $resolvedApiKey = $apiKey !== null ? $apiKey : Credentials::getApiKey();

        $cached = get_transient(self::getModelEntriesCacheKey($resolvedBaseUrl, $resolvedApiKey));
        if (is_array($cached)) {
            $cachedEntries = [];
            foreach ($cached as $entry) {
                if (is_array($entry) && isset($entry['id']) && is_string($entry['id']) && $entry['id'] !== '') {
                    $cachedEntries[] = $entry;
                }
            }

            return ['entries' => $cachedEntries, 'error' => null];
        }

        $errorKey = self::getModelsErrorCacheKey($resolvedBaseUrl, $resolvedApiKey);
        $cachedError = get_transient($errorKey);
        if (is_array($cachedError) && isset($cachedError['code'], $cachedError['message'])) {
            return ['entries' => [], 'error' => $cachedError];
        }

        $result = self::fetchModelsWithDetails($resolvedBaseUrl, $resolvedApiKey);
        if ($result['error'] !== null) {
            set_transient($errorKey, $result['error'], Settings::MODELS_ERROR_CACHE_TTL);
            return ['entries' => [], 'error' => $result['error']];
        }

        $details = isset($result['model_details']) && is_array($result['model_details'])
            ? $result['model_details']
            : [];
        $entries = self::reduceModelEntries($details);

        self::setCachedModels($resolvedBaseUrl, $resolvedApiKey, $result['models']);
        self::setCachedModelEntries($resolvedBaseUrl, $resolvedApiKey, $entries);

        return ['entries' => $entries, 'error' => null];
    }

    /**
     * Deletes the cached models list transients for the given or current endpoint.
     *
     * @param string|null $baseUrl Base URL (defaults to Settings::getBaseUrl()).
     * @param string|null $apiKey API key (defaults to Credentials::getApiKey()).
     * @return void
     */
    public static function invalidateModelsCache(?string $baseUrl = null, ?string $apiKey = null): void
    {
        $resolvedBaseUrl = $baseUrl !== null ? $baseUrl : Settings::getBaseUrl();
        $resolvedApiKey = $apiKey !== null ? $apiKey : Credentials::getApiKey();
        delete_transient(self::getModelsCacheKey($resolvedBaseUrl, $resolvedApiKey));
        delete_transient(self::getModelEntriesCacheKey($resolvedBaseUrl, $resolvedApiKey));
        delete_transient(self::getModelsErrorCacheKey($resolvedBaseUrl, $resolvedApiKey));
    }

    /**
     * Invalidates the AI Client model metadata directory cache if loaded.
     *
     * @return void
     */
    public static function invalidateDirectoryCache(): void
    {
        if (!class_exists(ProzenProvider::class)) {
            return;
        }

        $directory = ProzenProvider::modelMetadataDirectory();
        if (method_exists($directory, 'invalidateCaches')) {
            $directory->invalidateCaches();
        }
    }

    /**
     * Returns the request timeout in seconds for /models discovery calls.
     *
     * @param bool $interactive Whether the request was started by an administrator action.
     * @return int Timeout in seconds.
     */
    public static function getModelsFetchTimeout(bool $interactive = false): int
    {
        $limit = $interactive ? 10 : 3;
        $defaultTimeout = min($limit, max(3, Settings::getTimeout()));
        $filtered = function_exists('apply_filters')
            ? (int) apply_filters('prozen_ai_models_fetch_timeout', $defaultTimeout)
            : $defaultTimeout;

        return max(2, $filtered);
    }

    /**
     * Fetches models from /models, updates the cache, and merges into models_config.
     * Preserves user-configured capabilities for models that remain available
     * and auto-detects capabilities only for newly discovered models.
     *
     * @param string $baseUrl Base URL.
     * @param string $apiKey API key.
     * @param bool   $preserveExisting Whether to keep existing capability settings.
     * @return array{
     *     models: list<string>,
     *     error: array{code: int|string, message: string}|null
     * }
     */
    public static function refreshModels(string $baseUrl, string $apiKey, bool $preserveExisting = false): array
    {
        $result = self::fetchModelsWithDetails($baseUrl, $apiKey, true);
        $errorKey = self::getModelsErrorCacheKey($baseUrl, $apiKey);
        if ($result['error'] !== null) {
            set_transient($errorKey, $result['error'], Settings::MODELS_ERROR_CACHE_TTL);
        } else {
            delete_transient($errorKey);
        }
        if ($result['error'] !== null) {
            return $result;
        }

        $models = $result['models'];
        $modelDetails = isset($result['model_details']) && is_array($result['model_details'])
            ? $result['model_details']
            : [];
        self::setCachedModels($baseUrl, $apiKey, $models);
        self::setCachedModelEntries($baseUrl, $apiKey, self::reduceModelEntries($modelDetails));

        $options = (array) get_option(Settings::OPTION_NAME, []);
        $existingConfig = isset($options['models_config']) && is_array($options['models_config'])
            ? $options['models_config']
            : [];

        $modelsConfig = [];
        foreach ($models as $modelId) {
            $id = (string) $modelId;
            $details = isset($modelDetails[$id]) && is_array($modelDetails[$id]) ? $modelDetails[$id] : [];
            $modelsConfig[$id] = ($preserveExisting && isset($existingConfig[$id]) && is_array($existingConfig[$id]))
                ? $existingConfig[$id]
                : self::autoDetectCapabilities($id, $details);
        }

        $options['models_config'] = $modelsConfig;

        foreach (['default_text_model', 'default_image_model', 'default_embedding_model'] as $key) {
            $current = $options[$key] ?? '';
            if ($current !== '' && !in_array($current, $models, true)) {
                $options[$key] = '';
            }
        }

        update_option(Settings::OPTION_NAME, $options);
        self::invalidateDirectoryCache();

        return $result;
    }

    /**
     * Queries the /models endpoint to retrieve model IDs with error details.
     * Proxy (HTTP/SOCKS5) is applied automatically via the global
     * http_request_args / http_api_curl filters.
     *
     * @param string $baseUrl Base URL.
     * @param string $apiKey API Key.
     * @param bool   $interactive Whether the request was started by an administrator action.
     * @return array{
     *     models: list<string>,
     *     model_details: array<string, array<string, mixed>>,
     *     error: array{code: int|string, message: string}|null
     * }
     */
    private static function fetchModelsWithDetails(string $baseUrl, string $apiKey, bool $interactive = false): array
    {
        $url = rtrim($baseUrl, '/') . '/models';
        $proxyConfig = Proxy::getConfig();
        $headers = RequestHeaders::build($baseUrl, $apiKey, false);

        $response = wp_remote_get($url, [
            'headers' => $headers,
            'timeout' => self::getModelsFetchTimeout($interactive),
        ]);

        if (is_wp_error($response)) {
            self::logFetchError($url, $apiKey, $proxyConfig, 'wp_error', $response->get_error_message());
            return [
                'models'        => [],
                'model_details' => [],
                'error'         => [
                    'code'    => 'wp_error',
                    'message' => $response->get_error_message(),
                ],
            ];
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            $body = wp_remote_retrieve_body($response);
            $bodyPreview = strlen($body) > 300 ? substr($body, 0, 300) . '...' : $body;
            self::logFetchError($url, $apiKey, $proxyConfig, (string) $code, sprintf('HTTP %d: %s', $code, $bodyPreview));
            return [
                'models'        => [],
                'model_details' => [],
                'error'         => [
                    'code'    => $code,
                    'message' => sprintf('HTTP %d', $code),
                ],
            ];
        }

        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (!is_array($data) || !isset($data['data']) || !is_array($data['data'])) {
            self::logFetchError($url, $apiKey, $proxyConfig, 'invalid_response', __('Invalid response format from endpoint.', 'prozen-ai-provider'));
            return [
                'models'        => [],
                'model_details' => [],
                'error'         => [
                    'code'    => 'invalid_response',
                    'message' => __('Invalid response format from endpoint.', 'prozen-ai-provider'),
                ],
            ];
        }

        $ids = [];
        $modelDetails = [];
        foreach ($data['data'] as $item) {
            if (is_array($item) && isset($item['id']) && is_string($item['id']) && $item['id'] !== '') {
                $ids[] = $item['id'];
                $modelDetails[$item['id']] = $item;
            }
        }

        return [
            'models'        => $ids,
            'model_details' => $modelDetails,
            'error'         => null,
        ];
    }

    /**
     * Logs detailed debug information about a failed models fetch to error_log.
     * Includes the requested URL, whether an API key is set, and proxy address/port
     * (or "direct" when no proxy is used) so connection issues can be traced.
     *
     * @param string $url Requested URL.
     * @param string $apiKey API key (never written to the log).
     * @param array<string, mixed> $proxyConfig Proxy configuration.
     * @param int|string $errorCode Error code.
     * @param string $errorMessage Error message.
     * @return void
     */
    private static function logFetchError(string $url, string $apiKey, array $proxyConfig, $errorCode, string $errorMessage): void
    {
        $keyDisplay = $apiKey !== '' ? '(set)' : '(empty)';
        $proxyDisplay = $proxyConfig['enabled'] && $proxyConfig['host'] !== '' && $proxyConfig['port'] !== 0
            ? sprintf('%s://%s:%d', $proxyConfig['scheme'], $proxyConfig['host'], $proxyConfig['port'])
            : 'direct';
        $message = sprintf(
            '[Prozen AI Provider] Models fetch error: url=%s key=%s proxy=%s error=%s: %s',
            $url,
            $keyDisplay,
            $proxyDisplay,
            (string) $errorCode,
            $errorMessage
        );
        if (!defined('WP_DEBUG_LOG') || !WP_DEBUG_LOG) {
            return;
        }

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostics are logged only when WP_DEBUG_LOG is enabled.
        error_log($message);
    }

    /**
     * Auto-detects model capabilities from /models metadata and model ID tokens.
     * Uses architecture.input_modalities / output_modalities / modality (provided by
     * OpenRouter and compatible gateways) when available, falling back to token
     * matching on the model identifier.
     *
     * @param string               $modelId Model identifier.
     * @param array<string, mixed> $modelInfo Optional raw model entry from /models.
     * @return array<string, bool> Detected capability flags.
     */
    public static function autoDetectCapabilities(string $modelId, array $modelInfo = []): array
    {
        $id = strtolower($modelId);
        $tokens = preg_split('/[-_\/:.\s]+/', $id, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($tokens)) {
            $tokens = [];
        }

        $hasAnyToken = static function (array $candidates) use ($tokens): bool {
            foreach ($candidates as $candidate) {
                if (in_array($candidate, $tokens, true)) {
                    return true;
                }
            }
            return false;
        };

        $isEmbedding = $hasAnyToken(['embed', 'embedding', 'embeddings', 'embedder', 'bge', 'e5']);
        $isTts = $hasAnyToken(['tts', 'speech']);
        $isImage = $hasAnyToken(['flux', 'sdxl', 'imagen'])
            || (bool) preg_match('/(?:^|[-_\/:.])(dall-e|gpt-(?:\d+-)?image|stable-diffusion)(?:$|[-_\/:.])/', $id)
            || (bool) preg_match('/-image(?:-preview|-mini)?$/', $id);

        $isText = !$isEmbedding && !$isImage && !$isTts;
        $isVision = $isText && (
            $hasAnyToken(['vl', 'vision', 'llava', 'bakllava', 'pixtral', 'internvl', 'moondream', 'paligemma'])
            || (bool) preg_match('/(?:^|[-_\/:.])gpt-4o(?:$|[-_\/:.])/', $id)
        );
        $isChat = $isText
            && !$hasAnyToken(['base'])
            && strpos($id, 'instruct-only') === false;

        $architecture = isset($modelInfo['architecture']) && is_array($modelInfo['architecture'])
            ? $modelInfo['architecture']
            : [];

        $normalizeList = static function ($raw): array {
            if (!is_array($raw)) {
                return [];
            }
            $list = [];
            foreach ($raw as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $list[] = strtolower(trim($item));
                }
            }
            return array_values(array_unique($list));
        };

        $inputModalities = $normalizeList($architecture['input_modalities'] ?? null);
        $outputModalities = $normalizeList($architecture['output_modalities'] ?? null);

        if (
            empty($inputModalities) &&
            empty($outputModalities) &&
            isset($architecture['modality']) &&
            is_string($architecture['modality']) &&
            strpos($architecture['modality'], '->') !== false
        ) {
            $parts = explode('->', strtolower($architecture['modality']), 2);
            $inputModalities = $normalizeList(explode('+', $parts[0]));
            $outputModalities = $normalizeList(explode('+', $parts[1]));
        }

        if (!empty($outputModalities)) {
            $hasEmbeddingOutput = in_array('embedding', $outputModalities, true)
                || in_array('embeddings', $outputModalities, true);
            $hasTextOutput = in_array('text', $outputModalities, true);
            $hasImageOutput = in_array('image', $outputModalities, true);
            $hasAudioOutput = in_array('audio', $outputModalities, true);

            if ($hasEmbeddingOutput) {
                $isEmbedding = true;
                $isImage = false;
                $isTts = false;
                $isText = false;
                $isChat = false;
                $isVision = false;
            } elseif ($hasImageOutput) {
                $isImage = true;
                $isEmbedding = false;
                $isTts = false;
                $isText = $hasTextOutput;
                $isChat = $hasTextOutput && !$hasAnyToken(['base']) && strpos($id, 'instruct-only') === false;
            } elseif ($hasAudioOutput && !$hasTextOutput && !$isImage && !$isEmbedding) {
                $isTts = true;
                $isText = false;
                $isChat = false;
                $isVision = false;
            } elseif ($hasTextOutput && !$isImage && !$isEmbedding && !$isTts) {
                $isText = true;
                $isChat = !$hasAnyToken(['base']) && strpos($id, 'instruct-only') === false;
            }
        }

        if (!empty($inputModalities)) {
            $isVision = ($isText || $isImage) && in_array('image', $inputModalities, true);
        }

        return [
            'text'      => $isText,
            'chat'      => $isChat,
            'vision'    => $isVision,
            'image'     => $isImage,
            'embedding' => $isEmbedding,
            'tts'       => $isTts,
        ];
    }
}
