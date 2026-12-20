<?php

declare(strict_types=1);

namespace ProzenAiProvider\Provider;

use WordPress\AiClient\AiClient;
use WordPress\AiClient\Common\Exception\RuntimeException;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiProvider;
use WordPress\AiClient\Providers\ApiBasedImplementation\ListModelsApiBasedProviderAvailability;
use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Http\Enums\RequestAuthenticationMethod;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\EmbeddingGeneration\Contracts\EmbeddingGenerationModelInterface;
use ProzenAiProvider\Admin\Settings;
use ProzenAiProvider\Metadata\ProzenModelMetadataDirectory;
use ProzenAiProvider\Models\ProzenEmbeddingGenerationModel;
use ProzenAiProvider\Models\ProzenImageGenerationModel;
use ProzenAiProvider\Models\ProzenMultiModalGenerationModel;
use ProzenAiProvider\Models\ProzenTextGenerationModel;

/**
 * Universal OpenAI-compatible AI Provider.
 *
 * @since 1.0.0
 */
class ProzenProvider extends AbstractApiProvider
{
    /**
     * Public provider and connector identifier.
     */
    public const ID = 'prozen_ai';

    /**
     * {@inheritDoc}
     */
    protected static function baseUrl(): string
    {
        return Settings::getBaseUrl();
    }

    /**
     * {@inheritDoc}
     */
    protected static function createModel(
        ModelMetadata $modelMetadata,
        ProviderMetadata $providerMetadata
    ): ModelInterface {
        $capabilities = $modelMetadata->getSupportedCapabilities();
        $hasText = false;
        $hasImage = false;
        foreach ($capabilities as $capability) {
            if ($capability->isTextGeneration()) {
                $hasText = true;
            }
            if ($capability->isImageGeneration()) {
                $hasImage = true;
            }
        }

        if ($hasText && $hasImage) {
            return new ProzenMultiModalGenerationModel($modelMetadata, $providerMetadata);
        }

        foreach ($capabilities as $capability) {
            if ($capability->isTextGeneration()) {
                return new ProzenTextGenerationModel($modelMetadata, $providerMetadata);
            }
            if ($capability->isImageGeneration()) {
                return new ProzenImageGenerationModel($modelMetadata, $providerMetadata);
            }
            if (
                $capability->isEmbeddingGeneration() &&
                interface_exists(EmbeddingGenerationModelInterface::class)
            ) {
                return new ProzenEmbeddingGenerationModel($modelMetadata, $providerMetadata);
            }
        }

        $capabilityNames = array_map(
            static function ($capability): string {
                return $capability->value;
            },
            $capabilities
        );

        throw new RuntimeException(
            sprintf(
                'Unsupported model capabilities (%s) for model "%s".',
                esc_html(implode(', ', $capabilityNames)),
                esc_html($modelMetadata->getId())
            )
        );
    }

    /**
     * {@inheritDoc}
     */
    protected static function createProviderMetadata(): ProviderMetadata
    {
        try {
            $providerType = ProviderTypeEnum::local();
        } catch (\Throwable $e) {
            $providerType = ProviderTypeEnum::cloud();
        }

        $settingsUrl = function_exists('admin_url')
            ? admin_url('options-general.php?page=prozen-ai')
            : 'https://prozen.ru/';

        $providerMetadataArgs = [
            self::ID,
            'Prozen AI (OpenAI Compatible)',
            $providerType,
            $settingsUrl,
            RequestAuthenticationMethod::apiKey()
        ];

        if (version_compare(AiClient::VERSION, '1.2.0', '>=')) {
            $providerMetadataArgs[] = function_exists('__')
                ? __('Universal OpenAI-compatible provider for local (Ollama, vLLM) and remote endpoints.', 'prozen-ai-provider')
                : 'Universal OpenAI-compatible provider for local (Ollama, vLLM) and remote endpoints.';
        }

        if (version_compare(AiClient::VERSION, '1.3.0', '>=')) {
            $providerMetadataArgs[] = dirname(__DIR__, 2) . '/assets/images/icon-128x128.png';
        }
        return new ProviderMetadata(...$providerMetadataArgs);
    }

    /**
     * {@inheritDoc}
     */
    protected static function createProviderAvailability(): ProviderAvailabilityInterface
    {
        return new ListModelsApiBasedProviderAvailability(
            static::modelMetadataDirectory()
        );
    }

    /**
     * {@inheritDoc}
     */
    protected static function createModelMetadataDirectory(): ModelMetadataDirectoryInterface
    {
        return new ProzenModelMetadataDirectory();
    }
}
