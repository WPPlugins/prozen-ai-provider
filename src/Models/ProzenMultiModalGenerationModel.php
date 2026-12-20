<?php

declare(strict_types=1);

namespace ProzenAiProvider\Models;

use WordPress\AiClient\Common\Exception\RuntimeException;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel;
use WordPress\AiClient\Providers\Models\ImageGeneration\Contracts\ImageGenerationModelInterface;
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;

/**
 * Model that provides both text and image generation under a single model ID.
 *
 * The AI Client creates exactly one model object per model ID and checks the
 * implemented interfaces to decide what the model can do. This class implements
 * both interfaces and delegates each call to the dedicated model class.
 *
 * @since 1.0.0
 */
class ProzenMultiModalGenerationModel extends AbstractApiBasedModel implements
    TextGenerationModelInterface,
    ImageGenerationModelInterface
{
    /**
     * {@inheritDoc}
     */
    public function generateTextResult(array $prompt): GenerativeAiResult
    {
        $delegate = new ProzenTextGenerationModel($this->metadata(), $this->providerMetadata());
        $this->configureDelegate($delegate);

        return $delegate->generateTextResult($prompt);
    }

    /**
     * {@inheritDoc}
     */
    public function generateImageResult(array $prompt): GenerativeAiResult
    {
        $delegate = new ProzenImageGenerationModel($this->metadata(), $this->providerMetadata());
        $this->configureDelegate($delegate);

        return $delegate->generateImageResult($prompt);
    }

    /**
     * Copies runtime dependencies and configuration into a delegate model.
     * Delegates are created lazily because the AI Client injects the HTTP
     * transporter, authentication and configuration after model creation.
     *
     * @param AbstractApiBasedModel $delegate Delegate model instance.
     * @return void
     */
    private function configureDelegate(AbstractApiBasedModel $delegate): void
    {
        $delegate->setConfig($this->getConfig());

        $requestOptions = $this->getRequestOptions();
        if ($requestOptions !== null) {
            $delegate->setRequestOptions($requestOptions);
        }

        $delegate->setHttpTransporter($this->getHttpTransporter());

        try {
            $delegate->setRequestAuthentication($this->getRequestAuthentication());
        } catch (RuntimeException $e) {
            // Authentication is optional for keyless local endpoints.
            return;
        }
    }
}
