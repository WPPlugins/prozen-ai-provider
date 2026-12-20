<?php

declare(strict_types=1);

namespace ProzenAiProvider\Models;

use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\OpenAiCompatibleImplementation\AbstractOpenAiCompatibleImageGenerationModel;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use ProzenAiProvider\Http\RequestHeaders;
use ProzenAiProvider\Admin\Settings;
use ProzenAiProvider\Auth\Credentials;
use ProzenAiProvider\Provider\ProzenProvider;

/**
 * Universal OpenAI-compatible image generation model.
 *
 * @since 1.0.0
 */
class ProzenImageGenerationModel extends AbstractOpenAiCompatibleImageGenerationModel
{
    /**
     * {@inheritDoc}
     */
    public function generateImageResult(array $prompt): GenerativeAiResult
    {
        $httpTransporter = $this->getHttpTransporter();
        $params = $this->prepareGenerateImageParams($prompt);

        $request = $this->createRequest(
            HttpMethodEnum::POST(),
            'images/generations',
            ['Content-Type' => 'application/json'],
            $params
        );
        $request = RequestHeaders::authenticateRequest($request, $this);

        $response = $httpTransporter->send($request);
        $this->throwIfNotSuccessful($response);

        $expectedMimeType = isset($params['output_format']) && is_string($params['output_format'])
            ? "image/{$params['output_format']}"
            : 'image/png';

        return $this->parseResponseToGenerativeAiResult($response, $expectedMimeType);
    }

    /**
     * {@inheritDoc}
     */
    protected function createRequest(
        HttpMethodEnum $method,
        string $path,
        array $headers = [],
        $data = null
    ): Request {
        $headers = array_merge(
            RequestHeaders::build(Settings::getBaseUrl(), Credentials::getApiKey(), $data !== null),
            $headers
        );

        return new Request(
            $method,
            ProzenProvider::url($path),
            $headers,
            $data,
            $this->getRequestOptions()
        );
    }
}
