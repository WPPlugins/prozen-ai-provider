<?php

declare(strict_types=1);

namespace ProzenAiProvider\Models;

use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessagePartChannelEnum;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Http\Util\ResponseUtil;
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;
use WordPress\AiClient\Tools\DTO\FunctionCall;
use WordPress\AiClient\Tools\DTO\FunctionDeclaration;
use ProzenAiProvider\Admin\Settings;
use ProzenAiProvider\Auth\Credentials;
use ProzenAiProvider\Http\RequestHeaders;
use ProzenAiProvider\Http\ResponseParser;
use ProzenAiProvider\Provider\ProzenProvider;

/**
 * Universal text generation model supporting /chat/completions and /responses.
 *
 * @since 1.0.0
 */
class ProzenTextGenerationModel extends AbstractApiBasedModel implements TextGenerationModelInterface
{
    /**
     * {@inheritDoc}
     */
    public function generateTextResult(array $prompt): GenerativeAiResult
    {
        $endpointType = Settings::getEndpointType();

        return $endpointType === 'responses'
            ? $this->generateViaResponsesApi($prompt)
            : $this->generateViaChatCompletionsApi($prompt);
    }

    /**
     * Executes generation via standard /v1/chat/completions.
     *
     * @param list<Message> $prompt The prompt messages.
     * @return GenerativeAiResult Result.
     */
    protected function generateViaChatCompletionsApi(array $prompt): GenerativeAiResult
    {
        $params = $this->prepareChatCompletionsParams($prompt);

        $headers = RequestHeaders::build(Settings::getBaseUrl(), Credentials::getApiKey(), true);

        $request = new Request(
            HttpMethodEnum::POST(),
            ProzenProvider::url('chat/completions'),
            $headers,
            $params,
            $this->getRequestOptions()
        );

        $request = RequestHeaders::authenticateRequest($request, $this);

        $response = $this->getHttpTransporter()->send($request);
        ResponseUtil::throwIfNotSuccessful($response);

        return $this->parseChatCompletionsResponse($response);
    }

    /**
     * Prepares parameters for /chat/completions.
     *
     * @param list<Message> $prompt The prompt messages.
     * @return array<string, mixed> Request parameters.
     */
    protected function prepareChatCompletionsParams(array $prompt): array
    {
        $config = $this->getConfig();
        $messages = [];

        $systemInstruction = $config->getSystemInstruction();
        if ($systemInstruction) {
            $messages[] = [
                'role'    => 'system',
                'content' => $systemInstruction,
            ];
        }

        foreach ($prompt as $msg) {
            $role = $msg->getRole()->isModel() ? 'assistant' : 'user';
            $content = [];
            $toolCalls = [];
            $toolMessages = [];

            foreach ($msg->getParts() as $part) {
                $partType = $part->getType();

                if ($partType->isFunctionResponse()) {
                    $functionResponse = $part->getFunctionResponse();
                    if ($functionResponse !== null) {
                        $rawResponse = $functionResponse->getResponse();
                        if (is_string($rawResponse)) {
                            $toolContent = $rawResponse;
                        } else {
                            $encoded = wp_json_encode($rawResponse, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                            $toolContent = is_string($encoded) ? $encoded : '';
                        }

                        $toolMessages[] = [
                            'role'         => 'tool',
                            'tool_call_id' => (string) ($functionResponse->getId() ?? $functionResponse->getName() ?? ''),
                            'content'      => $toolContent,
                        ];
                    }
                    continue;
                }

                if ($partType->isFunctionCall()) {
                    $functionCall = $part->getFunctionCall();
                    if ($functionCall !== null) {
                        $args = $functionCall->getArgs();
                        if ($args === null || (is_array($args) && count($args) === 0)) {
                            $args = new \stdClass();
                        }
                        if (is_string($args)) {
                            $encodedArgs = $args;
                        } else {
                            $encoded = wp_json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                            $encodedArgs = is_string($encoded) ? $encoded : '{}';
                        }

                        $toolCalls[] = [
                            'id'       => (string) ($functionCall->getId() ?? $functionCall->getName() ?? ''),
                            'type'     => 'function',
                            'function' => [
                                'name'      => (string) ($functionCall->getName() ?? ''),
                                'arguments' => $encodedArgs,
                            ],
                        ];
                    }
                    continue;
                }

                if ($partType->isText()) {
                    if ($part->getChannel()->isThought()) {
                        continue;
                    }
                    $content[] = [
                        'type' => 'text',
                        'text' => (string) $part->getText(),
                    ];
                } elseif ($partType->isFile()) {
                    $file = $part->getFile();
                    if ($file !== null && $file->isImage()) {
                        $url = $file->isRemote() ? $file->getUrl() : $file->getDataUri();
                        if ($url) {
                            $content[] = [
                                'type'      => 'image_url',
                                'image_url' => ['url' => $url],
                            ];
                        }
                    } elseif ($file !== null && $file->isAudio() && !$file->isRemote()) {
                        $base64 = $file->getBase64Data();
                        if ($base64 !== null) {
                            $content[] = [
                                'type'        => 'input_audio',
                                'input_audio' => [
                                    'data'   => $base64,
                                    'format' => $file->getMimeTypeObject()->toExtension(),
                                ],
                            ];
                        }
                    }
                }
            }

            if (!empty($content) || !empty($toolCalls)) {
                if (empty($content) && !empty($toolCalls)) {
                    $finalContent = null;
                } elseif (count($content) === 1 && $content[0]['type'] === 'text') {
                    $finalContent = $content[0]['text'];
                } else {
                    $finalContent = $content;
                }

                $messageData = [
                    'role'    => $role,
                    'content' => $finalContent,
                ];
                if (!empty($toolCalls)) {
                    $messageData['tool_calls'] = $toolCalls;
                }
                $messages[] = $messageData;
            }

            foreach ($toolMessages as $toolMessage) {
                $messages[] = $toolMessage;
            }
        }

        $params = [
            'model'    => $this->metadata()->getId(),
            'messages' => $messages,
        ];

        if ($config->getCandidateCount() !== null) {
            $params['n'] = $config->getCandidateCount();
        }
        if ($config->getTemperature() !== null) {
            $params['temperature'] = $config->getTemperature();
        }
        if ($config->getTopP() !== null) {
            $params['top_p'] = $config->getTopP();
        }
        if ($config->getMaxTokens() !== null) {
            $params['max_tokens'] = $config->getMaxTokens();
        }
        $stopSequences = $config->getStopSequences();
        if (is_array($stopSequences) && !empty($stopSequences)) {
            $params['stop'] = $stopSequences;
        }
        if ($config->getPresencePenalty() !== null) {
            $params['presence_penalty'] = $config->getPresencePenalty();
        }
        if ($config->getFrequencyPenalty() !== null) {
            $params['frequency_penalty'] = $config->getFrequencyPenalty();
        }
        if ($config->getLogprobs() !== null) {
            $params['logprobs'] = $config->getLogprobs();
        }
        if ($config->getTopLogprobs() !== null) {
            $params['top_logprobs'] = $config->getTopLogprobs();
        }
        if ($config->getOutputMimeType() === 'application/json') {
            $outputSchema = $config->getOutputSchema();
            $params['response_format'] = is_array($outputSchema)
                ? ['type' => 'json_schema', 'json_schema' => $outputSchema]
                : ['type' => 'json_object'];
        }

        $functionDeclarations = $config->getFunctionDeclarations();
        if (is_array($functionDeclarations) && !empty($functionDeclarations)) {
            $tools = [];
            foreach ($functionDeclarations as $decl) {
                if ($decl instanceof FunctionDeclaration) {
                    $tools[] = [
                        'type'     => 'function',
                        'function' => $decl->toArray(),
                    ];
                }
            }
            if (!empty($tools)) {
                $params['tools'] = $tools;
            }
        }

        foreach ($config->getCustomOptions() as $key => $val) {
            $params[$key] = $val;
        }

        return $params;
    }

    /**
     * Parses standard /chat/completions response.
     *
     * @param Response $response API response.
     * @return GenerativeAiResult Generative AI result.
     */
    protected function parseChatCompletionsResponse(Response $response): GenerativeAiResult
    {
        $data = $response->getData();
        if (!is_array($data) || !isset($data['choices']) || !is_array($data['choices'])) {
            throw ResponseException::fromMissingData(esc_html($this->providerMetadata()->getName()), 'choices');
        }
        if (empty($data['choices'])) {
            throw ResponseException::fromInvalidData(esc_html($this->providerMetadata()->getName()), 'choices', 'The choices array must not be empty.');
        }

        $finishReasonMap = [
            'stop'           => FinishReasonEnum::stop(),
            'length'         => FinishReasonEnum::length(),
            'content_filter' => FinishReasonEnum::contentFilter(),
            'tool_calls'     => FinishReasonEnum::toolCalls(),
            'function_call'  => FinishReasonEnum::toolCalls(),
            'error'          => FinishReasonEnum::error(),
        ];

        $candidates = [];
        foreach ($data['choices'] as $choice) {
            if (!is_array($choice)) {
                continue;
            }

            $messageData = isset($choice['message']) && is_array($choice['message']) ? $choice['message'] : [];
            $role = isset($messageData['role']) && $messageData['role'] === 'user'
                ? MessageRoleEnum::user()
                : MessageRoleEnum::model();

            $parts = [];
            $reasoning = null;
            if (isset($messageData['reasoning_content']) && is_string($messageData['reasoning_content']) && $messageData['reasoning_content'] !== '') {
                $reasoning = $messageData['reasoning_content'];
            } elseif (isset($messageData['reasoning']) && is_string($messageData['reasoning']) && $messageData['reasoning'] !== '') {
                $reasoning = $messageData['reasoning'];
            }
            if ($reasoning !== null) {
                $parts[] = new MessagePart($reasoning, MessagePartChannelEnum::thought());
            }

            $hasToolCalls = !empty($messageData['tool_calls']) && is_array($messageData['tool_calls']);
            if (isset($messageData['content']) && is_string($messageData['content']) && ($messageData['content'] !== '' || !$hasToolCalls)) {
                $parts[] = new MessagePart($messageData['content']);
            }

            if ($hasToolCalls) {
                foreach ($messageData['tool_calls'] as $toolCall) {
                    if (!is_array($toolCall)) {
                        continue;
                    }
                    $func = isset($toolCall['function']) && is_array($toolCall['function']) ? $toolCall['function'] : [];
                    $args = null;
                    if (isset($func['arguments'])) {
                        if (is_string($func['arguments']) && $func['arguments'] !== '') {
                            $decoded = json_decode($func['arguments'], true);
                            if (is_array($decoded)) {
                                $args = $decoded;
                            }
                        } elseif (is_array($func['arguments'])) {
                            $args = $func['arguments'];
                        }
                    }
                    $parts[] = new MessagePart(new FunctionCall(
                        isset($toolCall['id']) && is_string($toolCall['id']) && $toolCall['id'] !== '' ? $toolCall['id'] : uniqid('call_', true),
                        isset($func['name']) && is_string($func['name']) ? $func['name'] : '',
                        $args
                    ));
                }
            }

            $rawFinishReason = isset($choice['finish_reason']) && is_string($choice['finish_reason'])
                ? $choice['finish_reason']
                : 'stop';
            $finishReason = $finishReasonMap[$rawFinishReason] ?? FinishReasonEnum::stop();

            $candidates[] = new Candidate(new Message($role, $parts), $finishReason);
        }

        if (empty($candidates)) {
            throw ResponseException::fromInvalidData(esc_html($this->providerMetadata()->getName()), 'choices', 'No valid candidates found in choices.');
        }

        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        $thoughtTokens = null;
        if (
            isset($usage['completion_tokens_details']) &&
            is_array($usage['completion_tokens_details']) &&
            isset($usage['completion_tokens_details']['reasoning_tokens']) &&
            is_numeric($usage['completion_tokens_details']['reasoning_tokens'])
        ) {
            $thoughtTokens = (int) $usage['completion_tokens_details']['reasoning_tokens'];
        }

        $tokenUsage = new TokenUsage(
            (int) ($usage['prompt_tokens'] ?? 0),
            (int) ($usage['completion_tokens'] ?? 0),
            (int) ($usage['total_tokens'] ?? 0),
            $thoughtTokens
        );

        return new GenerativeAiResult(
            (string) ($data['id'] ?? uniqid('chat-', true)),
            $candidates,
            $tokenUsage,
            $this->providerMetadata(),
            $this->metadata(),
            $data
        );
    }

    /**
     * Executes generation via /v1/responses.
     *
     * @param list<Message> $prompt The prompt messages.
     * @return GenerativeAiResult Result.
     */
    protected function generateViaResponsesApi(array $prompt): GenerativeAiResult
    {
        $params = $this->prepareResponsesParams($prompt);
        $headers = RequestHeaders::build(Settings::getBaseUrl(), Credentials::getApiKey(), true);

        $request = new Request(
            HttpMethodEnum::POST(),
            ProzenProvider::url('responses'),
            $headers,
            $params,
            $this->getRequestOptions()
        );

        $request = RequestHeaders::authenticateRequest($request, $this);

        $response = $this->getHttpTransporter()->send($request);
        ResponseUtil::throwIfNotSuccessful($response);

        return $this->parseResponsesResponse($response);
    }

    /**
     * Prepares parameters for /responses.
     *
     * @param list<Message> $prompt The prompt messages.
     * @return array<string, mixed> Request parameters.
     */
    protected function prepareResponsesParams(array $prompt): array
    {
        $config = $this->getConfig();
        $input = [];

        foreach ($prompt as $msg) {
            $isModel = $msg->getRole()->isModel();
            $role = $isModel ? 'assistant' : 'user';
            $contentItems = [];
            $functionCalls = [];
            $functionOutputs = [];

            foreach ($msg->getParts() as $part) {
                $partType = $part->getType();

                if ($partType->isFunctionResponse()) {
                    $functionResponse = $part->getFunctionResponse();
                    if ($functionResponse !== null) {
                        $rawResponse = $functionResponse->getResponse();
                        if (is_string($rawResponse)) {
                            $output = $rawResponse;
                        } else {
                            $encoded = wp_json_encode($rawResponse, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                            $output = is_string($encoded) ? $encoded : '';
                        }

                        $functionOutputs[] = [
                            'type'    => 'function_call_output',
                            'call_id' => (string) ($functionResponse->getId() ?? $functionResponse->getName() ?? ''),
                            'output'  => $output,
                        ];
                    }
                    continue;
                }

                if ($partType->isFunctionCall()) {
                    $functionCall = $part->getFunctionCall();
                    if ($functionCall !== null) {
                        $args = $functionCall->getArgs();
                        if ($args === null || (is_array($args) && count($args) === 0)) {
                            $args = new \stdClass();
                        }
                        if (is_string($args)) {
                            $encodedArgs = $args;
                        } else {
                            $encoded = wp_json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                            $encodedArgs = is_string($encoded) ? $encoded : '{}';
                        }

                        $functionCalls[] = [
                            'type'      => 'function_call',
                            'call_id'   => (string) ($functionCall->getId() ?? $functionCall->getName() ?? ''),
                            'name'      => (string) ($functionCall->getName() ?? ''),
                            'arguments' => $encodedArgs,
                        ];
                    }
                    continue;
                }

                if ($partType->isText()) {
                    if ($part->getChannel()->isThought()) {
                        continue;
                    }
                    $contentItems[] = [
                        'type' => $isModel ? 'output_text' : 'input_text',
                        'text' => (string) $part->getText(),
                    ];
                } elseif ($partType->isFile()) {
                    $file = $part->getFile();
                    if ($file !== null && $file->isImage()) {
                        $url = $file->isRemote() ? $file->getUrl() : $file->getDataUri();
                        if ($url) {
                            $contentItems[] = [
                                'type'      => 'input_image',
                                'image_url' => $url,
                            ];
                        }
                    }
                }
            }

            if (!empty($contentItems)) {
                $input[] = [
                    'role'    => $role,
                    'content' => $contentItems,
                ];
            }

            foreach ($functionCalls as $callItem) {
                $input[] = $callItem;
            }

            foreach ($functionOutputs as $outputItem) {
                $input[] = $outputItem;
            }
        }

        $params = [
            'model' => $this->metadata()->getId(),
            'input' => $input,
        ];

        $systemInstruction = $config->getSystemInstruction();
        if ($systemInstruction !== null && $systemInstruction !== '') {
            $params['instructions'] = $systemInstruction;
        }
        if ($config->getTemperature() !== null) {
            $params['temperature'] = $config->getTemperature();
        }
        if ($config->getTopP() !== null) {
            $params['top_p'] = $config->getTopP();
        }
        if ($config->getMaxTokens() !== null) {
            $params['max_output_tokens'] = $config->getMaxTokens();
        }
        if ($config->getTopLogprobs() !== null) {
            $params['top_logprobs'] = $config->getTopLogprobs();
        }
        if ($config->getLogprobs() === true) {
            $params['include'] = ['message.output_text.logprobs'];
        }
        if ($config->getOutputMimeType() === 'application/json') {
            $outputSchema = $config->getOutputSchema();
            $params['text'] = [
                'format' => is_array($outputSchema)
                    ? ['type' => 'json_schema', 'name' => 'response', 'schema' => $outputSchema]
                    : ['type' => 'json_object'],
            ];
        }

        $functionDeclarations = $config->getFunctionDeclarations();
        if (is_array($functionDeclarations) && !empty($functionDeclarations)) {
            $tools = [];
            foreach ($functionDeclarations as $decl) {
                if ($decl instanceof FunctionDeclaration) {
                    $tool = [
                        'type'        => 'function',
                        'name'        => $decl->getName(),
                        'description' => $decl->getDescription(),
                    ];
                    if ($decl->getParameters() !== null) {
                        $tool['parameters'] = $decl->getParameters();
                    }
                    $tools[] = $tool;
                }
            }
            if (!empty($tools)) {
                $params['tools'] = $tools;
            }
        }

        foreach ($config->getCustomOptions() as $key => $val) {
            $params[$key] = $val;
        }

        return $params;
    }

    /**
     * Parses /responses API response.
     *
     * @param Response $response API response.
     * @return GenerativeAiResult Generative AI result.
     */
    protected function parseResponsesResponse(Response $response): GenerativeAiResult
    {
        $data = $response->getData();
        if (!is_array($data)) {
            throw ResponseException::fromMissingData(esc_html($this->providerMetadata()->getName()), 'output');
        }

        $parsed = ResponseParser::parseResponsesData($data);
        if ($parsed === null) {
            throw ResponseException::fromMissingData(esc_html($this->providerMetadata()->getName()), 'output');
        }

        $parts = [];
        foreach ($parsed['thought_parts'] as $thoughtText) {
            $parts[] = new MessagePart($thoughtText, MessagePartChannelEnum::thought());
        }
        foreach ($parsed['text_parts'] as $text) {
            $parts[] = new MessagePart($text);
        }
        foreach ($parsed['tool_calls'] as $toolCall) {
            $parts[] = new MessagePart(new FunctionCall(
                $toolCall['id'],
                $toolCall['name'],
                $toolCall['args']
            ));
        }

        $finishReasonMap = [
            'stop'           => FinishReasonEnum::stop(),
            'length'         => FinishReasonEnum::length(),
            'content_filter' => FinishReasonEnum::contentFilter(),
            'tool_calls'     => FinishReasonEnum::toolCalls(),
            'error'          => FinishReasonEnum::error(),
        ];
        $finishReason = $finishReasonMap[$parsed['finish_reason']] ?? FinishReasonEnum::stop();

        $usage = $parsed['usage'];
        $tokenUsage = new TokenUsage(
            $usage['prompt_tokens'],
            $usage['completion_tokens'],
            $usage['total_tokens'],
            $usage['thought_tokens']
        );

        $candidates = [
            new Candidate(new Message(MessageRoleEnum::model(), $parts), $finishReason),
        ];

        return new GenerativeAiResult(
            $parsed['id'],
            $candidates,
            $tokenUsage,
            $this->providerMetadata(),
            $this->metadata(),
            $data
        );
    }
}
