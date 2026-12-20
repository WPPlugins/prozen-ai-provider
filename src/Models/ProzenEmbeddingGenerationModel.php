<?php

declare(strict_types=1);

namespace ProzenAiProvider\Models;

use WordPress\AiClient\Common\Exception\InvalidArgumentException;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Http\Util\ResponseUtil;
use WordPress\AiClient\Providers\Models\EmbeddingGeneration\Contracts\EmbeddingGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Embedding;
use WordPress\AiClient\Results\DTO\EmbeddingResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use ProzenAiProvider\Admin\Settings;
use ProzenAiProvider\Auth\Credentials;
use ProzenAiProvider\Http\RequestHeaders;
use ProzenAiProvider\Provider\ProzenProvider;

/**
 * Universal OpenAI-compatible embedding model.
 *
 * @since 1.0.0
 */
class ProzenEmbeddingGenerationModel extends AbstractApiBasedModel implements EmbeddingGenerationModelInterface
{
    /**
     * {@inheritDoc}
     */
    public function generateEmbeddingResult(array $input): EmbeddingResult
    {
        if (empty($input)) {
            throw new InvalidArgumentException('Input cannot be empty for embedding generation.');
        }

        $texts = [];
        foreach ($input as $part) {
            if ($part instanceof MessagePart && $part->getType()->isText() && $part->getText() !== null) {
                $texts[] = $part->getText();
            }
        }
        if (empty($texts)) {
            throw new InvalidArgumentException('At least one text part is required for embedding generation.');
        }

        $params = [
            'model' => $this->metadata()->getId(),
            'input' => $texts,
        ];

        if ($this->getConfig()->getDimensions() !== null) {
            $params['dimensions'] = $this->getConfig()->getDimensions();
        }

        $headers = RequestHeaders::build(Settings::getBaseUrl(), Credentials::getApiKey(), true);

        $request = new Request(
            HttpMethodEnum::POST(),
            ProzenProvider::url('embeddings'),
            $headers,
            $params,
            $this->getRequestOptions()
        );

        $request = RequestHeaders::authenticateRequest($request, $this);

        $response = $this->getHttpTransporter()->send($request);
        ResponseUtil::throwIfNotSuccessful($response);

        return $this->parseEmbeddingResponse($response);
    }

    /**
     * Parses standard /embeddings response.
     *
     * @param Response $response API response.
     * @return EmbeddingResult Parsed embedding result.
     */
    protected function parseEmbeddingResponse(Response $response): EmbeddingResult
    {
        $data = $response->getData();
        if (!is_array($data) || !isset($data['data']) || !is_array($data['data'])) {
            throw ResponseException::fromMissingData(esc_html($this->providerMetadata()->getName()), 'data');
        }

        $embeddings = [];
        foreach ($data['data'] as $item) {
            if (is_array($item) && isset($item['embedding']) && is_array($item['embedding'])) {
                $embeddings[] = new Embedding($item['embedding'], count($item['embedding']));
            }
        }

        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        $tokenUsage = new TokenUsage(
            (int) ($usage['prompt_tokens'] ?? 0),
            0,
            (int) ($usage['total_tokens'] ?? 0)
        );

        return new EmbeddingResult(
            (string) ($data['id'] ?? ''),
            $embeddings,
            !empty($embeddings) ? count($embeddings[0]->getValues()) : 0,
            $tokenUsage,
            $this->providerMetadata(),
            $this->metadata(),
            $data
        );
    }
}
