=== Prozen AI Provider ===
Contributors: fromgate
Tags: ai, ollama, lm-studio, openai, openrouter
Requires at least: 7.0
Requires PHP: 7.4
Tested up to: 7.2
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://spdx.org/licenses/GPL-2.0-or-later.html

Universal OpenAI-compatible AI Provider for WordPress AI Client with built-in HTTP/SOCKS5 proxy support for local and cloud endpoints.

== Description ==

Prozen AI Provider bridges WordPress AI Client with any OpenAI-compatible API endpoint. It enables you to run AI models locally (Ollama, LM Studio, vLLM) or use cloud providers (Groq, OpenRouter, custom proxies) without vendor lock-in.

**Key Features**

* **Universal Compatibility** — Works with any OpenAI-compatible API: Ollama, vLLM, LM Studio, Groq, OpenRouter, custom endpoints.
* **Local-First** — Run models on your own hardware via Ollama or LM Studio. Zero data leaves your server.
* **No API Key Required** — Optional authentication for local endpoints that don't require keys.
* **Proxy Support** — Route requests through HTTP or SOCKS5 proxies (with authentication).
* **Flexible Endpoint Modes** — Choose between Chat Completions (`/v1/chat/completions`) and OpenAI Responses API (`/v1/responses`).
* **Model Discovery** — Auto-fetch available models from the `/models` endpoint with one click.
* **Capability Mapping** — Define per-model capabilities: text, chat, vision, image generation, embedding, TTS.
* **Default Models** — Set preferred models for text/chat, image generation, and embeddings.
* **Configurable Timeout** — Adjust request timeout for slow local models (default 60s, min 5s).
* **WP CLI Constants** — Override all settings via `wp-config.php` constants for deployment automation.

**Supported Endpoints (tested)**

* Ollama (local)
* LM Studio (local)
* vLLM (local/remote)
* Yandex AI Studio
* OpenRouter
* Any OpenAI-compatible proxy or gateway

**Requirements**

* WordPress 7.1 or higher
* PHP 7.4 or higher
* WordPress AI Client plugin (core dependency)

== Installation ==

1. Upload `prozen-ai-provider` to the `/wp-content/plugins/` directory.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Go to **Settings → Prozen AI** to configure your endpoint.
4. Enter your API Base URL (e.g., `http://localhost:11434/v1` for Ollama).
5. Enable "Use API Key" if your endpoint requires authentication, then add the key via the WordPress AI Client Connectors UI.
6. Click "Fetch Models" to auto-discover available models.
7. Configure model capabilities and default models as needed.

== Configuration ==

**Admin Settings (Settings → Prozen AI)**

* **API Base URL** — Full base URL including `/v1` path. Default: `http://localhost:11434/v1`
* **Use API Key** — Toggle to send `Authorization: Bearer <key>` header. Disable for keyless local servers.
* **Request Timeout** — Seconds to wait for a response. Increase for large local models.
* **Text Generation API Mode** — Choose `chat/completions` (most compatible) or `responses` (OpenAI Responses API).
* **Proxy** — Optional HTTP or SOCKS5 proxy with authentication.
* **Model Capabilities** — Per-model toggles for text, chat, vision, image, embedding, TTS.
* **Default Models** — Preferred model for each capability type.

**wp-config.php Constants (override admin settings)**

    // Required: API base URL (include /v1)
    define('PROZEN_AI_BASE_URL', 'http://localhost:11434/v1');

    // Optional: API key (takes priority over Connector/UI setting)
    define('PROZEN_AI_API_KEY', 'your-api-key');

    // Optional: Disable API key usage entirely (for keyless local endpoints)
    // define('PROZEN_AI_API_KEY', '');

    // Optional: Proxy configuration
    define('PROZEN_AI_PROXY_ENABLED', true);
    define('PROZEN_AI_PROXY_SCHEME', 'http'); // or 'socks5'
    define('PROZEN_AI_PROXY_HOST', '127.0.0.1');
    define('PROZEN_AI_PROXY_PORT', 7890);
    define('PROZEN_AI_PROXY_USERNAME', 'user');     // optional
    define('PROZEN_AI_PROXY_PASSWORD', 'pass');     // optional

**Environment Variables** (alternative to constants)

    PROZEN_AI_BASE_URL=http://localhost:11434/v1
    PROZEN_AI_API_KEY=your-api-key
    PROZEN_AI_PROXY_ENABLED=1
    PROZEN_AI_PROXY_SCHEME=http
    PROZEN_AI_PROXY_HOST=127.0.0.1
    PROZEN_AI_PROXY_PORT=7890

== Frequently Asked Questions ==

= Why do I need the WordPress AI Client plugin? =

Prozen AI Provider is a *connector* for the WordPress AI Client framework. The AI Client provides the core infrastructure (model registry, request routing, UI integrations) while this plugin adds support for OpenAI-compatible endpoints.

= Can I use this with Ollama running on another machine? =

Yes. Set **API Base URL** to `http://<ollama-host>:11434/v1`. The plugin automatically allows the configured host through WordPress's SSRF protection.

= My local models are slow and requests time out. =

Increase **Request Timeout** in settings (default 60s, max 600s). For very large models on CPU, try 180–300s.

= How do I use a proxy? =

Enable **Proxy** in settings, choose HTTP or SOCKS5, enter host/port, and optionally username/password. The plugin handles CONNECT tunnels for HTTPS over HTTP proxies automatically.

= Can I use this without an API key? =

Yes. Disable **Use API Key** in settings. This is the default for local endpoints like Ollama that don't require authentication.

= The "Fetch Models" button shows an error. =

1. Verify the **API Base URL** is correct and includes `/v1`.
2. Ensure the endpoint is accessible from your WordPress server (test with `curl` from the server).
3. If using a proxy, verify proxy settings.
4. Check PHP error log for detailed connection diagnostics.

= How are model capabilities used? =

WordPress AI Client uses capabilities to route tasks to appropriate models. For example, an embedding task will use a model with `embedding` enabled. Set capabilities per model after fetching, or they will be auto-detected from model names.

= Can I define model capabilities via constants? =

Not currently. Use the admin UI to configure `models_config`. This is stored in the database and synced on settings save.

== Screenshots ==

1. Settings page — General tab with API URL, timeout, endpoint mode.
2. Settings page — Proxy configuration.
3. Settings page — Default model selectors.
4. Settings page — Model capabilities table
5. Model test modal — Send a test prompt to any configured model.

== Changelog ==

= 1.0.0 =
* Initial release.
* Universal OpenAI-compatible provider for WordPress AI Client.
* Supports chat/completions and responses API modes.
* Auto model discovery from `/models` endpoint.
* Per-model capability configuration (text, chat, vision, image, embedding, TTS).
* Default model selection per capability.
* HTTP and SOCKS5 proxy support with authentication.
* Local endpoint SSRF bypass and configurable timeouts.
* wp-config.php constants for all settings.
* Admin UI with model testing.

== Upgrade Notice ==

= 1.0.0 =
Initial release.