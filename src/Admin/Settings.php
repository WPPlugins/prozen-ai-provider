<?php

declare(strict_types=1);

namespace ProzenAiProvider\Admin;

use ProzenAiProvider\Auth\Credentials;
use ProzenAiProvider\Http\Proxy;
use ProzenAiProvider\Http\RequestHeaders;
use ProzenAiProvider\Http\ResponseParser;
use ProzenAiProvider\Models\ModelsRepository;

/**
 * Manages plugin settings, admin handlers, and WordPress SSRF whitelist for local endpoints.
 */
class Settings
{
    public const OPTION_NAME = 'prozen_ai_settings';

    /**
     * Option key for the "Use API Key" checkbox setting.
     */
    public const USE_API_KEY_OPTION = 'use_api_key';

    /**
     * Cache lifetime in seconds for the fetched models list.
     */
    public const MODELS_CACHE_TTL = 300;

    /**
     * Cache lifetime in seconds for a failed models request, to avoid repeated slow requests.
     */
    public const MODELS_ERROR_CACHE_TTL = 60;

    /**
     * Short-lived transient flag indicating connection settings changed and models should refresh.
     */
    public const MODELS_REFRESH_FLAG_TRANSIENT = 'prozen_ai_should_refresh_models';

    /**
     * Short-lived transient holding the outcome of a manual AJAX models refresh for notice display.
     */
    public const MODELS_REFRESH_NOTICE_TRANSIENT = 'prozen_ai_refresh_notice';

    /**
     * Stores the outcome of the on-save models fetch so admin_notices can render it.
     * @var array{
     *     success: bool,
     *     count: int,
     *     error: array{code: int|string, message: string}|null
     * }
     */
    private static array $fetchOutcome = [
        'success' => false,
        'count'   => 0,
        'error'   => null,
    ];

    /**
     * Initializes hooks.
     * @return void
     */
    public static function init(): void
    {
        add_action('admin_menu', [__CLASS__, 'registerAdminMenu']);
        add_action('admin_init', [__CLASS__, 'registerSettings']);
        add_action('admin_init', [__CLASS__, 'handleFetchModelsAction'], 1);
        add_action('admin_notices', [__CLASS__, 'adminNotices']);
        add_action('admin_enqueue_scripts', [SettingsPage::class, 'enqueueAssets']);
        add_action('wp_ajax_prozen_ai_test_model', [__CLASS__, 'handleTestModelAjax']);
        add_action('wp_ajax_prozen_ai_refresh_models', [__CLASS__, 'handleRefreshModelsAjax']);
        add_filter('http_request_host_is_external', [__CLASS__, 'allowLocalhostHost'], 10, 3);
        add_filter('http_request_args', [__CLASS__, 'allowUnsafeUrlsAndSetTimeout'], 10, 2);
        add_filter('http_request_args', [Proxy::class, 'applyToRequestArgs'], 10, 2);
        add_filter('http_api_curl', [Proxy::class, 'applyCurlOptions'], 10, 3);
    }

    /**
     * Returns the configured API base URL.
     * @return string The base URL.
     */
    public static function getBaseUrl(): string
    {
        if (defined('PROZEN_AI_BASE_URL') && is_string(constant('PROZEN_AI_BASE_URL')) && constant('PROZEN_AI_BASE_URL') !== '') {
            return rtrim((string) constant('PROZEN_AI_BASE_URL'), '/');
        }

        $options = (array) get_option(self::OPTION_NAME, []);
        $url = isset($options['base_url']) && is_string($options['base_url']) && $options['base_url'] !== ''
            ? $options['base_url']
            : 'http://localhost:11434/v1';

        return rtrim($url, '/');
    }

    /**
     * Returns the configured request timeout in seconds.
     * @return int Timeout in seconds.
     */
    public static function getTimeout(): int
    {
        $options = (array) get_option(self::OPTION_NAME, []);
        return isset($options['timeout']) && is_numeric($options['timeout']) && (int) $options['timeout'] > 0
            ? (int) $options['timeout']
            : 60;
    }

    /**
     * Returns the preferred endpoint mode: 'chat_completions' or 'responses'.
     * @return string Endpoint type.
     */
    public static function getEndpointType(): string
    {
        $options = (array) get_option(self::OPTION_NAME, []);
        return isset($options['endpoint_type']) && $options['endpoint_type'] === 'responses'
            ? 'responses'
            : 'chat_completions';
    }

    /**
     * Returns the capability configuration array for models.
     * @return array<string, array<string, bool|int>> Model capability settings.
     */
    public static function getModelsConfig(): array
    {
        $options = (array) get_option(self::OPTION_NAME, []);
        return isset($options['models_config']) && is_array($options['models_config'])
            ? $options['models_config']
            : [];
    }

    /**
     * Returns default model identifiers for capabilities.
     * @return array{text: string, image: string, embedding: string}
     */
    public static function getDefaultModels(): array
    {
        $options = (array) get_option(self::OPTION_NAME, []);
        return [
            'text'      => isset($options['default_text_model']) && is_string($options['default_text_model']) ? $options['default_text_model'] : '',
            'image'     => isset($options['default_image_model']) && is_string($options['default_image_model']) ? $options['default_image_model'] : '',
            'embedding' => isset($options['default_embedding_model']) && is_string($options['default_embedding_model']) ? $options['default_embedding_model'] : '',
        ];
    }

    /**
     * Bypasses WordPress external host check for the configured base URL host.
     * @param bool   $allow Whether host is allowed.
     * @param string $host Target host.
     * @param string $url Target URL.
     * @return bool
     */
    public static function allowLocalhostHost(bool $allow, string $host, string $url): bool
    {
        if (Proxy::isPluginRequest($url)) {
            return true;
        }
        return $allow;
    }

    /**
     * Adjusts HTTP request arguments to allow unsafe (local/LAN) URLs and increases timeout.
     * @param array<string, mixed> $args Request arguments.
     * @param string               $url Target URL.
     * @return array<string, mixed>
     */
    public static function allowUnsafeUrlsAndSetTimeout(array $args, string $url): array
    {
        if (Proxy::isPluginRequest($url)) {
            $args['reject_unsafe_urls'] = false;
            $configuredTimeout = self::getTimeout();
            if (!isset($args['timeout']) || (int) $args['timeout'] < $configuredTimeout) {
                $args['timeout'] = $configuredTimeout;
            }
        }

        return $args;
    }

    /**
     * Registers settings in the WordPress Settings API.
     * @return void
     */
    public static function registerSettings(): void
    {
        register_setting(self::OPTION_NAME, self::OPTION_NAME, [
            'type'              => 'array',
            'sanitize_callback' => [__CLASS__, 'sanitizeSettings'],
            'default'           => [],
        ]);
    }

    /**
     * Sanitizes settings input.
     * @param array<string, mixed> $input Raw input.
     * @return array<string, mixed> Sanitized output.
     */
    public static function sanitizeSettings(array $input): array
    {
        $existing = (array) get_option(self::OPTION_NAME, []);
        $sanitized = [];

        if (self::isConstantConfigured('PROZEN_AI_BASE_URL')) {
            $sanitized['base_url'] = isset($existing['base_url']) && is_string($existing['base_url']) && $existing['base_url'] !== ''
                ? $existing['base_url']
                : 'http://localhost:11434/v1';
        } else {
            $sanitized['base_url'] = isset($input['base_url']) ? esc_url_raw(trim((string) $input['base_url'])) : 'http://localhost:11434/v1';
        }

        $sanitized['use_api_key'] = !empty($input['use_api_key']) ? true : false;
        $sanitized['timeout'] = isset($input['timeout']) ? max(5, absint($input['timeout'])) : 60;

        if (self::isConstantConfigured('PROZEN_AI_PROXY_ENABLED')) {
            $sanitized['proxy_enabled'] = !empty($existing['proxy_enabled']);
        } else {
            $sanitized['proxy_enabled'] = !empty($input['proxy_enabled']) ? true : false;
        }

        if (self::isConstantConfigured('PROZEN_AI_PROXY_SCHEME')) {
            $sanitized['proxy_scheme'] = isset($existing['proxy_scheme']) && in_array($existing['proxy_scheme'], ['http', 'socks5'], true)
                ? $existing['proxy_scheme']
                : 'http';
        } else {
            $proxyScheme = isset($input['proxy_scheme']) && is_string($input['proxy_scheme'])
                ? $input['proxy_scheme']
                : 'http';
            $sanitized['proxy_scheme'] = in_array($proxyScheme, ['http', 'socks5'], true) ? $proxyScheme : 'http';
        }

        if (self::isConstantConfigured('PROZEN_AI_PROXY_HOST')) {
            $sanitized['proxy_host'] = isset($existing['proxy_host']) && is_string($existing['proxy_host'])
                ? $existing['proxy_host']
                : '';
        } else {
            $sanitized['proxy_host'] = isset($input['proxy_host']) && is_string($input['proxy_host'])
                ? sanitize_text_field(trim($input['proxy_host']))
                : '';
        }

        if (self::isConstantConfigured('PROZEN_AI_PROXY_PORT')) {
            $sanitized['proxy_port'] = isset($existing['proxy_port']) && is_numeric($existing['proxy_port'])
                ? absint($existing['proxy_port'])
                : '';
        } else {
            $sanitized['proxy_port'] = isset($input['proxy_port']) && is_numeric($input['proxy_port']) && (int) $input['proxy_port'] > 0 && (int) $input['proxy_port'] <= 65535
                ? absint($input['proxy_port'])
                : '';
        }

        if (self::isConstantConfigured('PROZEN_AI_PROXY_USERNAME')) {
            $sanitized['proxy_username'] = isset($existing['proxy_username']) && is_string($existing['proxy_username'])
                ? $existing['proxy_username']
                : '';
        } else {
            $sanitized['proxy_username'] = isset($input['proxy_username']) && is_string($input['proxy_username'])
                ? sanitize_text_field($input['proxy_username'])
                : '';
        }

        $existingPassword = isset($existing['proxy_password']) && is_string($existing['proxy_password'])
            ? $existing['proxy_password']
            : '';
        if (self::isConstantConfigured('PROZEN_AI_PROXY_PASSWORD')) {
            $sanitized['proxy_password'] = $existingPassword;
        } elseif (!empty($input['proxy_clear_password'])) {
            $sanitized['proxy_password'] = '';
        } elseif (isset($input['proxy_password']) && is_string($input['proxy_password']) && trim($input['proxy_password']) !== '') {
            $sanitized['proxy_password'] = Credentials::encryptSecret(trim($input['proxy_password']));
        } else {
            $sanitized['proxy_password'] = Credentials::isEncryptedSecret($existingPassword)
                ? $existingPassword
                : Credentials::encryptSecret($existingPassword);
        }

        $sanitized['endpoint_type'] = isset($input['endpoint_type']) && $input['endpoint_type'] === 'responses' ? 'responses' : 'chat_completions';

        $sanitized['default_text_model'] = isset($input['default_text_model']) ? sanitize_text_field((string) $input['default_text_model']) : '';
        $sanitized['default_image_model'] = isset($input['default_image_model']) ? sanitize_text_field((string) $input['default_image_model']) : '';
        $sanitized['default_embedding_model'] = isset($input['default_embedding_model']) ? sanitize_text_field((string) $input['default_embedding_model']) : '';

        $rawModelsConfig = null;
        if (isset($input['models_config_json']) && is_string($input['models_config_json']) && $input['models_config_json'] !== '') {
            $decodedConfig = json_decode($input['models_config_json'], true);
            if (is_array($decodedConfig)) {
                $rawModelsConfig = $decodedConfig;
            }
        }
        if ($rawModelsConfig === null && isset($input['models_config']) && is_array($input['models_config'])) {
            $rawModelsConfig = $input['models_config'];
        }

        $modelsConfig = [];
        if (is_array($rawModelsConfig)) {
            foreach ($rawModelsConfig as $modelId => $caps) {
                $safeId = sanitize_text_field((string) $modelId);
                if ($safeId === '' || !is_array($caps)) {
                    continue;
                }
                $modelsConfig[$safeId] = [
                    'text'      => !empty($caps['text']),
                    'chat'      => !empty($caps['chat']),
                    'vision'    => !empty($caps['vision']),
                    'image'     => !empty($caps['image']),
                    'embedding' => !empty($caps['embedding']),
                    'tts'       => !empty($caps['tts']),
                ];
            }
        }
        $sanitized['models_config'] = $modelsConfig;

        $oldBaseUrl = isset($existing['base_url']) && is_string($existing['base_url']) && $existing['base_url'] !== ''
            ? rtrim($existing['base_url'], '/')
            : 'http://localhost:11434/v1';
        $newBaseUrl = rtrim((string) $sanitized['base_url'], '/');
        $apiKey = Credentials::getApiKey();

        ModelsRepository::invalidateModelsCache($oldBaseUrl, $apiKey);
        ModelsRepository::invalidateModelsCache($newBaseUrl, $apiKey);
        ModelsRepository::invalidateDirectoryCache();

        $connectionKeys = [
            'base_url',
            'use_api_key',
            'proxy_enabled',
            'proxy_scheme',
            'proxy_host',
            'proxy_port',
            'proxy_username',
            'proxy_password',
        ];
        $connectionChanged = false;
        foreach ($connectionKeys as $key) {
            if (($existing[$key] ?? null) !== ($sanitized[$key] ?? null)) {
                $connectionChanged = true;
                break;
            }
        }

        if ($connectionChanged || empty($modelsConfig)) {
            set_transient(self::MODELS_REFRESH_FLAG_TRANSIENT, 1, 60);
        }

        return $sanitized;
    }

    /**
     * Checks whether a configuration constant is defined with a non-empty value.
     *
     * @param string $constantName Constant name.
     * @return bool True if defined and not an empty string.
     */
    public static function isConstantConfigured(string $constantName): bool
    {
        return defined($constantName) && constant($constantName) !== '';
    }

    /**
     * Checks whether the endpoint was configured explicitly by the site owner.
     * The default URL is only a form placeholder and is never contacted on its own.
     *
     * @return bool True if a base URL constant or a saved base URL exists.
     */
    public static function isConfigured(): bool
    {
        if (self::isConstantConfigured('PROZEN_AI_BASE_URL')) {
            return true;
        }

        $options = (array) get_option(self::OPTION_NAME, []);

        return isset($options['base_url']) && is_string($options['base_url']) && $options['base_url'] !== '';
    }

    /**
     * Handles fetching models after connection settings are saved or initially configured.
     * @return void
     */
    public static function handleFetchModelsAction(): void
    {
        if (!self::isProzenPage() || !self::isSettingsUpdated() || !current_user_can('manage_options')) {
            return;
        }

        if (!get_transient(self::MODELS_REFRESH_FLAG_TRANSIENT)) {
            return;
        }
        delete_transient(self::MODELS_REFRESH_FLAG_TRANSIENT);

        $result = ModelsRepository::refreshModels(self::getBaseUrl(), Credentials::getApiKey(), true);
        if ($result['error'] !== null) {
            self::$fetchOutcome = [
                'success' => false,
                'count'   => 0,
                'error'   => $result['error'],
            ];
            return;
        }

        self::$fetchOutcome = [
            'success' => true,
            'count'   => count($result['models']),
            'error'   => null,
        ];
    }

    /**
     * AJAX handler for refreshing the cached models list from the endpoint.
     * @return void
     */
    public static function handleRefreshModelsAjax(): void
    {
        check_ajax_referer('prozen_ai_refresh_models', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Insufficient permissions.', 'prozen-ai-provider')]);
        }

        $result = ModelsRepository::refreshModels(self::getBaseUrl(), Credentials::getApiKey());
        if ($result['error'] !== null) {
            $code = $result['error']['code'] ?? 'unknown';
            $message = $result['error']['message'] ?? __('Unknown error', 'prozen-ai-provider');
            wp_send_json_error([
                'code'    => (string) $code,
                'message' => sprintf('%s: %s', (string) $code, $message),
            ]);
        }

        $count = count($result['models']);
        set_transient(self::MODELS_REFRESH_NOTICE_TRANSIENT, [
            'success' => true,
            'count'   => $count,
            'error'   => null,
        ], 30);

        wp_send_json_success([
            'count'   => $count,
            'models'  => $result['models'],
            'message' => sprintf(
                /* translators: %d: number of models fetched from the endpoint. */
                __('Models updated: %d models fetched.', 'prozen-ai-provider'),
                $count
            ),
        ]);
    }

    /**
     * Renders admin notices after a models fetch attempt.
     * @return void
     */
    public static function adminNotices(): void
    {
        if (!self::isProzenPage()) {
            return;
        }

        $outcome = self::$fetchOutcome;
        if (!$outcome['success'] && $outcome['error'] === null) {
            $transientOutcome = get_transient(self::MODELS_REFRESH_NOTICE_TRANSIENT);
            if (is_array($transientOutcome)) {
                delete_transient(self::MODELS_REFRESH_NOTICE_TRANSIENT);
                $outcome = $transientOutcome;
            } else {
                return;
            }
        }

        if ($outcome['success']) {
            printf(
                '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
                esc_html(sprintf(
                    /* translators: %d: number of models fetched from the endpoint. */
                    __('Models updated: %d models fetched.', 'prozen-ai-provider'),
                    (int) $outcome['count']
                ))
            );
            return;
        }

        $error = $outcome['error'];
        $code = $error['code'] ?? 'unknown';
        $message = $error['message'] ?? __('Unknown error', 'prozen-ai-provider');

        printf(
            '<div class="notice notice-error is-dismissible"><p>%1$s: <strong>%2$s</strong> — %3$s.</p></div>',
            esc_html(__('Failed to fetch models', 'prozen-ai-provider')),
            esc_html((string) $code),
            esc_html($message)
        );
    }

    /**
     * Checks whether the current admin request targets the plugin settings page.
     * @return bool True on the plugin settings page.
     */
    private static function isProzenPage(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page check, no state is changed.
        $page = isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';

        return $page === 'prozen-ai';
    }

    /**
     * Checks whether core redirected back after saving the settings.
     * @return bool True when the settings-updated flag is set.
     */
    private static function isSettingsUpdated(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Flag set by core after options.php redirect; capability is checked by the caller.
        $flag = isset($_GET['settings-updated']) && is_string($_GET['settings-updated']) ? sanitize_key(wp_unslash($_GET['settings-updated'])) : '';

        return $flag === 'true';
    }

    /**
     * AJAX handler for testing a model with a prompt.
     * @return void
     */
    public static function handleTestModelAjax(): void
    {
        check_ajax_referer('prozen_ai_test_model', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Insufficient permissions.', 'prozen-ai-provider')]);
        }

        $prompt = isset($_POST['prompt']) ? sanitize_textarea_field(wp_unslash($_POST['prompt'])) : '';
        $modelId = isset($_POST['model_id']) ? sanitize_text_field(wp_unslash($_POST['model_id'])) : '';
        $endpointType = isset($_POST['endpoint_type']) && sanitize_key(wp_unslash($_POST['endpoint_type'])) === 'responses' ? 'responses' : 'chat_completions';

        if ($prompt === '') {
            wp_send_json_error(['message' => __('Prompt cannot be empty.', 'prozen-ai-provider')]);
        }
        if ($modelId === '') {
            wp_send_json_error(['message' => __('Model not selected.', 'prozen-ai-provider')]);
        }

        $baseUrl = self::getBaseUrl();
        $apiKey = Credentials::getApiKey();
        $timeout = self::getTimeout();

        $result = self::sendTestRequest($baseUrl, $apiKey, $modelId, $prompt, $endpointType, $timeout);

        if ($result['error'] !== null) {
            wp_send_json_error($result['error']);
        }

        wp_send_json_success(['response' => $result['response']]);
    }

    /**
     * Sends a test request to the configured endpoint.
     * @param string $baseUrl Base URL.
     * @param string $apiKey API Key.
     * @param string $modelId Model identifier.
     * @param string $prompt User prompt.
     * @param string $endpointType 'chat_completions' or 'responses'.
     * @param int $timeout Request timeout in seconds.
     * @return array{response: string, error: array{code: string, message: string}|null}
     */
    protected static function sendTestRequest(string $baseUrl, string $apiKey, string $modelId, string $prompt, string $endpointType, int $timeout): array
    {
        $url = rtrim($baseUrl, '/') . '/' . ($endpointType === 'responses' ? 'responses' : 'chat/completions');
        $headers = RequestHeaders::build($baseUrl, $apiKey, true);

        if ($endpointType === 'responses') {
            $body = wp_json_encode([
                'model' => $modelId,
                'input' => [[
                    'role'    => 'user',
                    'content' => [['type' => 'input_text', 'text' => $prompt]],
                ]],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            $body = wp_json_encode([
                'model' => $modelId,
                'messages' => [[
                    'role'    => 'user',
                    'content' => $prompt,
                ]],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $args = [
            'method'  => 'POST',
            'headers' => $headers,
            'body'    => $body,
            'timeout' => $timeout,
        ];

        $response = wp_remote_post($url, $args);

        if (is_wp_error($response)) {
            return [
                'response' => '',
                'error'    => [
                    'code'    => 'wp_error',
                    'message' => $response->get_error_message(),
                ],
            ];
        }

        $code = wp_remote_retrieve_response_code($response);
        $responseBody = wp_remote_retrieve_body($response);

        if ($code !== 200) {
            $preview = strlen($responseBody) > 500 ? substr($responseBody, 0, 500) . '...' : $responseBody;
            return [
                'response' => '',
                'error'    => [
                    'code'    => (string) $code,
                    'message' => sprintf('HTTP %d: %s', $code, $preview),
                ],
            ];
        }

        $data = json_decode($responseBody, true);
        if (!is_array($data)) {
            return [
                'response' => '',
                'error'    => [
                    'code'    => 'invalid_json',
                    'message' => __('Invalid JSON response.', 'prozen-ai-provider'),
                ],
            ];
        }

        $text = ResponseParser::extractTextFromData($data, $endpointType);

        return [
            'response' => $text,
            'error'    => null,
        ];
    }

    /**
     * Registers settings admin page.
     * @return void
     */
    public static function registerAdminMenu(): void
    {
        add_options_page(
            __('Prozen AI Provider', 'prozen-ai-provider'),
            __('Prozen AI Provider', 'prozen-ai-provider'),
            'manage_options',
            'prozen-ai',
            [__CLASS__, 'renderSettingsPage']
        );
    }

    /**
     * Renders settings admin page.
     * @return void
     */
    public static function renderSettingsPage(): void
    {
        SettingsPage::render();
    }
}
