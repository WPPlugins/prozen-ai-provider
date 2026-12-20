<?php

declare(strict_types=1);

namespace ProzenAiProvider\Admin;

use ProzenAiProvider\Auth\Credentials;
use ProzenAiProvider\Http\Proxy;
use ProzenAiProvider\Models\ModelsRepository;

/**
 * Renders the plugin settings page and loads its assets.
 *
 * @since 1.0.0
 */
class SettingsPage
{
    /**
     * Admin page hook suffix of the settings page under the Settings menu.
     */
    private const HOOK_SUFFIX = 'settings_page_prozen-ai';

    /**
     * Handle of the settings page script.
     */
    private const SCRIPT_HANDLE = 'prozen-ai-settings';

    /**
     * Handle of the settings page stylesheet.
     */
    private const STYLE_HANDLE = 'prozen-ai-settings';

    /**
     * Version appended to the script URL for cache busting.
     */
    private const ASSET_VERSION = '1.0.0';

    /**
     * Enqueues the settings page script on the plugin page only.
     * @param string $hookSuffix Current admin page hook suffix.
     * @return void
     */
    public static function enqueueAssets(string $hookSuffix): void
    {
        if ($hookSuffix !== self::HOOK_SUFFIX) {
            return;
        }

        $pluginFile = dirname(__DIR__, 2) . '/prozen-ai-provider.php';

        wp_enqueue_style(
            self::STYLE_HANDLE,
            plugins_url('assets/css/settings.css', $pluginFile),
            [],
            self::ASSET_VERSION
        );

        wp_enqueue_script(
                self::SCRIPT_HANDLE,
                plugins_url('assets/js/settings.js', $pluginFile),
                [],
                self::ASSET_VERSION,
                true
        );

        wp_localize_script(self::SCRIPT_HANDLE, 'prozen_ai_settings', [
                'refreshNonce' => wp_create_nonce('prozen_ai_refresh_models'),
                'testNonce' => wp_create_nonce('prozen_ai_test_model'),
                'i18n' => [
                        'refreshFailed' => __('Failed to refresh models.', 'prozen-ai-provider'),
                        /* translators: %s: error message returned by the browser, for example "Failed to fetch". */
                        'networkError' => __('Network error: %s', 'prozen-ai-provider'),
                        'unknownError' => __('Unknown error', 'prozen-ai-provider'),
                        /* translators: 1: number of visible models, 2: total number of models. */
                        'modelsCount' => __('%1$s / %2$s models', 'prozen-ai-provider'),
                ],
        ]);
    }

    /**
     * Renders settings admin page.
     * @return void
     */
    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $baseUrl = Settings::getBaseUrl();
        $timeout = Settings::getTimeout();
        $endpointType = Settings::getEndpointType();
        $modelsConfig = Settings::getModelsConfig();
        $defaultModels = Settings::getDefaultModels();

        $options = (array)get_option(Settings::OPTION_NAME, []);
        $useApiKey = isset($options['use_api_key']) ? (bool)$options['use_api_key'] : true;

        $baseUrlConstant = Settings::isConstantConfigured('PROZEN_AI_BASE_URL');
        $proxyEnabledConstant = Settings::isConstantConfigured('PROZEN_AI_PROXY_ENABLED');
        $proxySchemeConstant = Settings::isConstantConfigured('PROZEN_AI_PROXY_SCHEME');
        $proxyHostConstant = Settings::isConstantConfigured('PROZEN_AI_PROXY_HOST');
        $proxyPortConstant = Settings::isConstantConfigured('PROZEN_AI_PROXY_PORT');
        $proxyUsernameConstant = Settings::isConstantConfigured('PROZEN_AI_PROXY_USERNAME');
        $proxyPasswordConstant = Settings::isConstantConfigured('PROZEN_AI_PROXY_PASSWORD');

        $proxyConfig = Proxy::getConfig();
        $proxyEnabled = $proxyEnabledConstant ? $proxyConfig['enabled'] : !empty($options['proxy_enabled']);
        $proxyScheme = $proxySchemeConstant
                ? $proxyConfig['scheme']
                : (isset($options['proxy_scheme']) && in_array($options['proxy_scheme'], ['http', 'socks5'], true) ? $options['proxy_scheme'] : 'http');
        $proxyHost = $proxyHostConstant
                ? $proxyConfig['host']
                : (isset($options['proxy_host']) && is_string($options['proxy_host']) ? $options['proxy_host'] : '');
        $proxyPort = $proxyPortConstant
                ? (string)$proxyConfig['port']
                : (isset($options['proxy_port']) && is_numeric($options['proxy_port']) ? (string)absint($options['proxy_port']) : '');
        $proxyUsername = $proxyUsernameConstant
                ? $proxyConfig['username']
                : (isset($options['proxy_username']) && is_string($options['proxy_username']) ? $options['proxy_username'] : '');
        $hasSavedProxyPassword = !$proxyPasswordConstant
                && isset($options['proxy_password'])
                && is_string($options['proxy_password'])
                && $options['proxy_password'] !== '';

        $cachedModels = ModelsRepository::getCachedModels($baseUrl, Credentials::getApiKey());
        $fetchedModels = is_array($cachedModels) ? $cachedModels : [];

        // Merge fetched model IDs into config with auto-detection if not previously configured.
        $allModelIds = array_unique(array_merge(array_keys($modelsConfig), $fetchedModels));
        sort($allModelIds);

        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Prozen AI Provider Settings', 'prozen-ai-provider'); ?></h1>
            <p><?php esc_html_e('Connect any OpenAI-compatible server (Ollama, LM Studio, vLLM, Groq, OpenRouter, or local proxies).', 'prozen-ai-provider'); ?></p>

            <form method="post" action="options.php">
                <?php settings_fields(Settings::OPTION_NAME); ?>

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label
                                    for="prozen_ai_base_url"><?php esc_html_e('API Base URL', 'prozen-ai-provider'); ?></label>
                        </th>
                        <td>
                            <input name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[base_url]" type="url"
                                   id="prozen_ai_base_url" value="<?php echo esc_attr($baseUrl); ?>"
                                   class="regular-text" <?php echo $baseUrlConstant ? 'disabled="disabled"' : 'required'; ?> />
                            <p class="description">
                                <?php
                                if ($baseUrlConstant) {
                                    esc_html_e('Configured via PROZEN_AI_BASE_URL constant in wp-config.php.', 'prozen-ai-provider');
                                } else {
                                    esc_html_e('E.g. http://localhost:11434/v1 for Ollama, http://192.168.1.10:1234/v1 for LM Studio.', 'prozen-ai-provider');
                                }
                                ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label
                                    for="prozen_ai_use_api_key"><?php esc_html_e('Use API Key', 'prozen-ai-provider'); ?></label>
                        </th>
                        <td>
                            <input name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[use_api_key]" type="checkbox"
                                   id="prozen_ai_use_api_key" value="1" <?php checked($useApiKey, true); ?> />
                            <p class="description"><?php esc_html_e('Enable to send the API Key (from Connector settings) in Authorization header. Disable for local servers like Ollama that do not require authentication.', 'prozen-ai-provider'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label
                                    for="prozen_ai_timeout"><?php esc_html_e('Request Timeout (seconds)', 'prozen-ai-provider'); ?></label>
                        </th>
                        <td>
                            <input name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[timeout]" type="number"
                                   id="prozen_ai_timeout" value="<?php echo esc_attr((string)$timeout); ?>"
                                   class="small-text" min="5" max="600"/>
                            <p class="description"><?php esc_html_e('Local models running on CPU/GPU may take longer to respond.', 'prozen-ai-provider'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label
                                    for="prozen_ai_endpoint_type"><?php esc_html_e('Text Generation API Mode', 'prozen-ai-provider'); ?></label>
                        </th>
                        <td>
                            <select name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[endpoint_type]"
                                    id="prozen_ai_endpoint_type">
                                <option value="chat_completions" <?php selected($endpointType, 'chat_completions'); ?>>
                                    /v1/chat/completions (Recommended for Ollama, vLLM, LM Studio)
                                </option>
                                <option value="responses" <?php selected($endpointType, 'responses'); ?>>/v1/responses
                                    (OpenAI Responses API)
                                </option>
                            </select>
                        </td>
                    </tr>
                </table>

                <hr/>

                <h2><?php esc_html_e('Proxy (optional)', 'prozen-ai-provider'); ?></h2>
                <p><?php esc_html_e('Route AI requests through an HTTP or SOCKS5 proxy. Leave disabled for a direct connection.', 'prozen-ai-provider'); ?></p>

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label
                                    for="prozen_ai_proxy_enabled"><?php esc_html_e('Enable Proxy', 'prozen-ai-provider'); ?></label>
                        </th>
                        <td>
                            <input name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[proxy_enabled]" type="checkbox"
                                   id="prozen_ai_proxy_enabled"
                                   value="1" <?php checked($proxyEnabled, true); ?> <?php echo $proxyEnabledConstant ? 'disabled="disabled"' : ''; ?> />
                            <p class="description">
                                <?php
                                if ($proxyEnabledConstant) {
                                    esc_html_e('Configured via PROZEN_AI_PROXY_ENABLED constant in wp-config.php.', 'prozen-ai-provider');
                                } else {
                                    esc_html_e('When enabled, AI requests to the configured endpoint are sent through the proxy instead of a direct connection.', 'prozen-ai-provider');
                                }
                                ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label
                                    for="prozen_ai_proxy_scheme"><?php esc_html_e('Proxy Type', 'prozen-ai-provider'); ?></label>
                        </th>
                        <td>
                            <select name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[proxy_scheme]"
                                    id="prozen_ai_proxy_scheme" <?php echo $proxySchemeConstant ? 'disabled="disabled"' : ''; ?>>
                                <option value="http" <?php selected($proxyScheme, 'http'); ?>>HTTP (CONNECT, supports
                                    HTTPS via tunnel)
                                </option>
                                <option value="socks5" <?php selected($proxyScheme, 'socks5'); ?>>SOCKS5</option>
                            </select>
                            <p class="description">
                                <?php
                                if ($proxySchemeConstant) {
                                    esc_html_e('Configured via PROZEN_AI_PROXY_SCHEME constant in wp-config.php.', 'prozen-ai-provider');
                                } else {
                                    esc_html_e('SOCKS5 requires the cURL extension (enabled on most WordPress installations).', 'prozen-ai-provider');
                                }
                                ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label
                                    for="prozen_ai_proxy_host"><?php esc_html_e('Proxy Host', 'prozen-ai-provider'); ?></label>
                        </th>
                        <td>
                            <input name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[proxy_host]" type="text"
                                   id="prozen_ai_proxy_host" value="<?php echo esc_attr($proxyHost); ?>"
                                   class="regular-text" <?php echo $proxyHostConstant ? 'disabled="disabled"' : ''; ?> />
                            <p class="description">
                                <?php
                                if ($proxyHostConstant) {
                                    esc_html_e('Configured via PROZEN_AI_PROXY_HOST constant in wp-config.php.', 'prozen-ai-provider');
                                } else {
                                    esc_html_e('Proxy server hostname or IP address.', 'prozen-ai-provider');
                                }
                                ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label
                                    for="prozen_ai_proxy_port"><?php esc_html_e('Proxy Port', 'prozen-ai-provider'); ?></label>
                        </th>
                        <td>
                            <input name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[proxy_port]" type="number"
                                   id="prozen_ai_proxy_port" value="<?php echo esc_attr($proxyPort); ?>"
                                   class="small-text" min="1"
                                   max="65535" <?php echo $proxyPortConstant ? 'disabled="disabled"' : ''; ?> />
                            <p class="description">
                                <?php
                                if ($proxyPortConstant) {
                                    esc_html_e('Configured via PROZEN_AI_PROXY_PORT constant in wp-config.php.', 'prozen-ai-provider');
                                } else {
                                    esc_html_e('Proxy server port.', 'prozen-ai-provider');
                                }
                                ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label
                                    for="prozen_ai_proxy_username"><?php esc_html_e('Proxy Username', 'prozen-ai-provider'); ?></label>
                        </th>
                        <td>
                            <input name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[proxy_username]" type="text"
                                   id="prozen_ai_proxy_username" value="<?php echo esc_attr($proxyUsername); ?>"
                                   class="regular-text"
                                   autocomplete="off" <?php echo $proxyUsernameConstant ? 'disabled="disabled"' : ''; ?> />
                            <p class="description">
                                <?php
                                if ($proxyUsernameConstant) {
                                    esc_html_e('Configured via PROZEN_AI_PROXY_USERNAME constant in wp-config.php.', 'prozen-ai-provider');
                                } else {
                                    esc_html_e('Leave empty for a proxy without authentication.', 'prozen-ai-provider');
                                }
                                ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label
                                    for="prozen_ai_proxy_password"><?php esc_html_e('Proxy Password', 'prozen-ai-provider'); ?></label>
                        </th>
                        <td>
                            <input name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[proxy_password]" type="password"
                                   id="prozen_ai_proxy_password" value="" class="regular-text"
                                   autocomplete="new-password"
                                   placeholder="<?php echo esc_attr($proxyPasswordConstant ? __('Configured via wp-config.php constant', 'prozen-ai-provider') : ($hasSavedProxyPassword ? __('•••••••• (saved — leave blank to keep)', 'prozen-ai-provider') : '')); ?>" <?php echo $proxyPasswordConstant ? 'disabled="disabled"' : ''; ?> />
                            <?php if ($hasSavedProxyPassword) : ?>
                                <p style="margin-top: 6px;">
                                    <label for="prozen_ai_proxy_clear_password">
                                        <input name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[proxy_clear_password]"
                                               type="checkbox" id="prozen_ai_proxy_clear_password" value="1"/>
                                        <?php esc_html_e('Clear saved proxy password', 'prozen-ai-provider'); ?>
                                    </label>
                                </p>
                            <?php endif; ?>
                            <p class="description">
                                <?php
                                if ($proxyPasswordConstant) {
                                    esc_html_e('Configured via PROZEN_AI_PROXY_PASSWORD constant in wp-config.php.', 'prozen-ai-provider');
                                } else {
                                    esc_html_e('Stored encrypted in the WordPress options table. For production sites, prefer defining PROZEN_AI_PROXY_PASSWORD in wp-config.php.', 'prozen-ai-provider');
                                }
                                ?>
                            </p>
                        </td>
                    </tr>
                </table>

                <hr/>

                <h2><?php esc_html_e('Model Capabilities and Priorities', 'prozen-ai-provider'); ?></h2>
                <p><?php esc_html_e('Select capabilities for each model and designate default models. The default model is placed at the top for WordPress features.', 'prozen-ai-provider'); ?></p>

                <div style="margin: 12px 0; display: flex; align-items: center; gap: 8px;">
                    <button type="button" id="prozen_ai_refresh_models_btn"
                            class="button button-secondary"><?php esc_html_e('Refresh Models', 'prozen-ai-provider'); ?></button>
                    <span id="prozen_ai_refresh_models_spinner" class="spinner"
                          style="float: none; margin: 0; display: none;"></span>
                    <span id="prozen_ai_refresh_models_status" class="description" style="margin: 0;"></span>
                </div>

                <?php if (empty($allModelIds)) : ?>
                    <div class="notice notice-warning inline">
                        <p><?php esc_html_e('No models cached yet. Click "Refresh Models" or save your connection settings to fetch models from the endpoint.', 'prozen-ai-provider'); ?></p>
                    </div>
                <?php else : ?>
                    <input type="hidden" name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[models_config_json]"
                           id="prozen_ai_models_config_json" value=""/>
                    <p class="description" style="margin-bottom: 8px;">
                        <label for="prozen-ai-model-search"
                               class="screen-reader-text"><?php esc_html_e('Filter models', 'prozen-ai-provider'); ?></label>
                        <input type="search" id="prozen-ai-model-search"
                               placeholder="<?php esc_attr_e('Filter models…', 'prozen-ai-provider'); ?>"
                               class="regular-text" style="max-width:300px;" aria-describedby="prozen-ai-model-count"/>
                        <span id="prozen-ai-model-count" class="description" style="margin-left: 8px;"><?php
                            /* translators: %d: number of models. */
                            printf(esc_html__('%d models', 'prozen-ai-provider'), count($allModelIds));
                            ?></span>
                        <?php if (count($allModelIds) > 50) : ?>
                            <span id="prozen-ai-model-toggle" style="margin-left: 8px;">
                                <a href="#"
                                   id="prozen-ai-show-all"><?php esc_html_e('Show all', 'prozen-ai-provider'); ?></a>
                                <a href="#" id="prozen-ai-show-limit" style="display: none;"><?php
                                    /* translators: %d: number of models shown. */
                                    printf(esc_html__('Show first %d', 'prozen-ai-provider'), 50);
                                    ?></a>
                            </span>
                        <?php endif; ?>
                    </p>

                    <h3><?php esc_html_e('Default Models', 'prozen-ai-provider'); ?></h3>
                    <p class="description"><?php esc_html_e('Select the default model for each capability. These are used by WordPress features when no specific model is chosen.', 'prozen-ai-provider'); ?></p>
                    <table class="form-table" role="presentation" style="max-width: 600px;">
                        <tr>
                            <th scope="row"><label
                                        for="prozen_ai_default_text_model"><?php esc_html_e('Default Text/Chat Model', 'prozen-ai-provider'); ?></label>
                            </th>
                            <td>
                                <select name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[default_text_model]"
                                        id="prozen_ai_default_text_model" class="regular-text">
                                    <option value=""><?php esc_html_e('— Select —', 'prozen-ai-provider'); ?></option>
                                    <?php foreach ($allModelIds as $modelId) : ?>
                                        <option value="<?php echo esc_attr($modelId); ?>" <?php selected($defaultModels['text'], $modelId); ?>><?php echo esc_html($modelId); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label
                                        for="prozen_ai_default_image_model"><?php esc_html_e('Default Image Generation Model', 'prozen-ai-provider'); ?></label>
                            </th>
                            <td>
                                <select name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[default_image_model]"
                                        id="prozen_ai_default_image_model" class="regular-text">
                                    <option value=""><?php esc_html_e('— Select —', 'prozen-ai-provider'); ?></option>
                                    <?php foreach ($allModelIds as $modelId) : ?>
                                        <option value="<?php echo esc_attr($modelId); ?>" <?php selected($defaultModels['image'], $modelId); ?>><?php echo esc_html($modelId); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label
                                        for="prozen_ai_default_embedding_model"><?php esc_html_e('Default Embedding Model', 'prozen-ai-provider'); ?></label>
                            </th>
                            <td>
                                <select name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[default_embedding_model]"
                                        id="prozen_ai_default_embedding_model" class="regular-text">
                                    <option value=""><?php esc_html_e('— Select —', 'prozen-ai-provider'); ?></option>
                                    <?php foreach ($allModelIds as $modelId) : ?>
                                        <option value="<?php echo esc_attr($modelId); ?>" <?php selected($defaultModels['embedding'], $modelId); ?>><?php echo esc_html($modelId); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                    </table>

                    <h3><?php esc_html_e('Model Capabilities', 'prozen-ai-provider'); ?></h3>
                    <p class="description"><?php esc_html_e('Enable capabilities for each model. Uncheck all boxes to hide an unsupported model from WordPress. Hover column headers for details.', 'prozen-ai-provider'); ?></p>
                    <table class="wp-list-table widefat fixed striped" id="prozen-ai-models-table">
                        <thead>
                        <tr>
                            <th><?php esc_html_e('Model ID', 'prozen-ai-provider'); ?></th>
                            <th title="<?php esc_attr_e('Text Generation', 'prozen-ai-provider'); ?>">💬</th>
                            <th title="<?php esc_attr_e('Chat Completion', 'prozen-ai-provider'); ?>">💭</th>
                            <th title="<?php esc_attr_e('Vision / Multimodal', 'prozen-ai-provider'); ?>">👁</th>
                            <th title="<?php esc_attr_e('Image Generation', 'prozen-ai-provider'); ?>">🎨</th>
                            <th title="<?php esc_attr_e('Embeddings', 'prozen-ai-provider'); ?>">📊</th>
                            <th title="<?php esc_attr_e('Text-to-Speech (not supported yet: TTS-only models are hidden from WordPress)', 'prozen-ai-provider'); ?>">
                                🔊
                            </th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($allModelIds as $index => $modelId) :
                            $caps = isset($modelsConfig[$modelId]) ? $modelsConfig[$modelId] : ModelsRepository::autoDetectCapabilities($modelId);
                            $hiddenClass = ($index >= 50 && count($allModelIds) > 50) ? ' prozen-ai-model-hidden' : '';
                            ?>
                            <tr data-model-id="<?php echo esc_attr(strtolower($modelId)); ?>"
                                data-model-key="<?php echo esc_attr($modelId); ?>"<?php if ($hiddenClass) echo ' class="' . esc_attr(trim($hiddenClass)) . '"'; ?>>
                                <td><strong><?php echo esc_html($modelId); ?></strong></td>
                                <td><input type="checkbox" data-cap="text"
                                           name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[models_config][<?php echo esc_attr($modelId); ?>][text]"
                                           value="1" <?php checked(!empty($caps['text'])); ?> /></td>
                                <td><input type="checkbox" data-cap="chat"
                                           name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[models_config][<?php echo esc_attr($modelId); ?>][chat]"
                                           value="1" <?php checked(!empty($caps['chat'])); ?> /></td>
                                <td><input type="checkbox" data-cap="vision"
                                           name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[models_config][<?php echo esc_attr($modelId); ?>][vision]"
                                           value="1" <?php checked(!empty($caps['vision'])); ?> /></td>
                                <td><input type="checkbox" data-cap="image"
                                           name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[models_config][<?php echo esc_attr($modelId); ?>][image]"
                                           value="1" <?php checked(!empty($caps['image'])); ?> /></td>
                                <td><input type="checkbox" data-cap="embedding"
                                           name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[models_config][<?php echo esc_attr($modelId); ?>][embedding]"
                                           value="1" <?php checked(!empty($caps['embedding'])); ?> /></td>
                                <td><input type="checkbox" data-cap="tts"
                                           name="<?php echo esc_attr(Settings::OPTION_NAME); ?>[models_config][<?php echo esc_attr($modelId); ?>][tts]"
                                           value="1" <?php checked(!empty($caps['tts'])); ?> /></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>

                    <hr/>

                    <h3><?php esc_html_e('Test Model', 'prozen-ai-provider'); ?></h3>
                    <p class="description"><?php esc_html_e('Send a test prompt to verify the model and connection work correctly.', 'prozen-ai-provider'); ?></p>
                    <div id="prozen-ai-test-model" style="max-width: 800px;">
                        <div style="display: flex; gap: 12px; align-items: flex-start; flex-wrap: wrap; margin-bottom: 12px;">
                            <div style="flex: 1; min-width: 200px;">
                                <label for="prozen_ai_test_model_select"
                                       class="screen-reader-text"><?php esc_html_e('Select model to test', 'prozen-ai-provider'); ?></label>
                                <select id="prozen_ai_test_model_select" class="regular-text" style="max-width: 100%;">
                                    <option value=""><?php esc_html_e('— Select a model —', 'prozen-ai-provider'); ?></option>
                                    <?php foreach ($allModelIds as $modelId) : ?>
                                        <option value="<?php echo esc_attr($modelId); ?>" <?php selected($defaultModels['text'], $modelId); ?>><?php echo esc_html($modelId); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div style="flex: 1; min-width: 200px;">
                                <label for="prozen_ai_test_endpoint_type"
                                       class="screen-reader-text"><?php esc_html_e('API endpoint type', 'prozen-ai-provider'); ?></label>
                                <select id="prozen_ai_test_endpoint_type" class="regular-text" style="max-width: 100%;">
                                    <option value="chat_completions" <?php selected($endpointType, 'chat_completions'); ?>><?php esc_html_e('/v1/chat/completions', 'prozen-ai-provider'); ?></option>
                                    <option value="responses" <?php selected($endpointType, 'responses'); ?>><?php esc_html_e('/v1/responses', 'prozen-ai-provider'); ?></option>
                                </select>
                            </div>
                        </div>
                        <div style="margin-bottom: 12px;">
                            <label for="prozen_ai_test_prompt"
                                   class="screen-reader-text"><?php esc_html_e('Test prompt', 'prozen-ai-provider'); ?></label>
                            <textarea id="prozen_ai_test_prompt" rows="4" class="large-text"
                                      style="width: 100%; max-width: 100%; box-sizing: border-box;"
                                      placeholder="<?php esc_attr_e('Enter your test prompt here…', 'prozen-ai-provider'); ?>"></textarea>
                        </div>
                        <button type="button" id="prozen_ai_test_send" class="button button-primary"
                                disabled><?php esc_html_e('Send Test Request', 'prozen-ai-provider'); ?></button>
                        <span id="prozen_ai_test_spinner" class="spinner"
                              style="float: none; margin: 0 12px; display: none;"></span>
                        <div id="prozen_ai_test_error" class="notice notice-error inline"
                             style="display: none; margin-top: 12px; max-width: 100%;"><p></p></div>
                        <div id="prozen_ai_test_response" style="display: none; margin-top: 12px;">
                            <h4><?php esc_html_e('Response', 'prozen-ai-provider'); ?></h4>
                            <div style="background: #f6f7f7; border: 1px solid #ddd; border-radius: 4px; padding: 12px; max-height: 400px; overflow: auto; white-space: pre-wrap; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; font-size: 14px; line-height: 1.5;"></div>
                        </div>
                    </div>
                <?php endif; ?>

                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }
}
