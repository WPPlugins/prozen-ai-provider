<?php

declare(strict_types=1);

namespace ProzenAiProvider\Http;

/**
 * Parses OpenAI-compatible Responses API and Chat Completions payloads.
 *
 * Kept free of external SDK DTO dependencies so both runtime models and
 * admin test requests share identical response parsing logic.
 *
 * @since 1.0.0
 */
class ResponseParser
{
    /**
     * Parses a /v1/responses JSON payload into normalized parts, finish reason, and usage.
     *
     * @param array<string, mixed> $data Decoded response payload.
     * @return array{
     *     id: string,
     *     thought_parts: list<string>,
     *     text_parts: list<string>,
     *     tool_calls: list<array{id: string, name: string, args: array<string, mixed>|null}>,
     *     finish_reason: string,
     *     usage: array{
     *         prompt_tokens: int,
     *         completion_tokens: int,
     *         total_tokens: int,
     *         thought_tokens: int|null
     *     }
     * }|null Normalized payload or null if required output fields are missing.
     */
    public static function parseResponsesData(array $data): ?array
    {
        $hasOutputArray = isset($data['output']) && is_array($data['output']);
        $hasOutputText = isset($data['output_text']) && is_string($data['output_text']);

        if (!$hasOutputArray && !$hasOutputText) {
            return null;
        }

        $thoughtParts = [];
        $textParts = [];
        $toolCalls = [];
        $hasRefusal = false;

        if ($hasOutputArray) {
            foreach ($data['output'] as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $type = isset($item['type']) && is_string($item['type']) ? $item['type'] : '';

                if ($type === 'reasoning') {
                    foreach (['summary', 'content'] as $field) {
                        if (!isset($item[$field]) || !is_array($item[$field])) {
                            continue;
                        }
                        foreach ($item[$field] as $part) {
                            if (is_string($part) && $part !== '') {
                                $thoughtParts[] = $part;
                            } elseif (is_array($part) && isset($part['text']) && is_string($part['text']) && $part['text'] !== '') {
                                $thoughtParts[] = $part['text'];
                            }
                        }
                    }
                    if (isset($item['text']) && is_string($item['text']) && $item['text'] !== '') {
                        $thoughtParts[] = $item['text'];
                    }
                    continue;
                }

                if ($type === 'function_call') {
                    $callId = '';
                    if (isset($item['call_id']) && is_string($item['call_id']) && $item['call_id'] !== '') {
                        $callId = $item['call_id'];
                    } elseif (isset($item['id']) && is_string($item['id']) && $item['id'] !== '') {
                        $callId = $item['id'];
                    } else {
                        $callId = uniqid('call_', true);
                    }

                    $args = null;
                    if (isset($item['arguments'])) {
                        if (is_string($item['arguments']) && $item['arguments'] !== '') {
                            $decoded = json_decode($item['arguments'], true);
                            if (is_array($decoded)) {
                                $args = $decoded;
                            }
                        } elseif (is_array($item['arguments'])) {
                            $args = $item['arguments'];
                        }
                    }

                    $toolCalls[] = [
                        'id'   => $callId,
                        'name' => isset($item['name']) && is_string($item['name']) ? $item['name'] : '',
                        'args' => $args,
                    ];
                    continue;
                }

                if ($type === 'message' || ($type === '' && isset($item['content']))) {
                    if (isset($item['content']) && is_string($item['content'])) {
                        $textParts[] = $item['content'];
                    } elseif (isset($item['content']) && is_array($item['content'])) {
                        foreach ($item['content'] as $part) {
                            if (is_string($part)) {
                                $textParts[] = $part;
                                continue;
                            }
                            if (!is_array($part)) {
                                continue;
                            }

                            $partType = isset($part['type']) && is_string($part['type']) ? $part['type'] : '';
                            if (($partType === '' || $partType === 'output_text' || $partType === 'text') && isset($part['text']) && is_string($part['text'])) {
                                $textParts[] = $part['text'];
                            } elseif ($partType === 'refusal' && isset($part['refusal']) && is_string($part['refusal'])) {
                                $textParts[] = $part['refusal'];
                                $hasRefusal = true;
                            }
                        }
                    }
                }
            }
        }

        if (empty($textParts) && $hasOutputText && ($data['output_text'] !== '' || empty($toolCalls))) {
            $textParts[] = $data['output_text'];
        }

        $status = isset($data['status']) && is_string($data['status']) ? $data['status'] : 'completed';
        $incompleteReason = '';
        if (
            isset($data['incomplete_details']) &&
            is_array($data['incomplete_details']) &&
            isset($data['incomplete_details']['reason']) &&
            is_string($data['incomplete_details']['reason'])
        ) {
            $incompleteReason = $data['incomplete_details']['reason'];
        }

        if ($status === 'incomplete') {
            $finishReason = $incompleteReason === 'content_filter' ? 'content_filter' : 'length';
        } elseif ($status === 'failed' || $status === 'cancelled') {
            $finishReason = 'error';
        } elseif (!empty($toolCalls)) {
            $finishReason = 'tool_calls';
        } elseif ($hasRefusal) {
            $finishReason = 'content_filter';
        } else {
            $finishReason = 'stop';
        }

        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        $promptTokens = (int) ($usage['input_tokens'] ?? 0);
        $completionTokens = (int) ($usage['output_tokens'] ?? 0);
        $totalTokens = isset($usage['total_tokens']) && is_numeric($usage['total_tokens'])
            ? (int) $usage['total_tokens']
            : ($promptTokens + $completionTokens);

        $thoughtTokens = null;
        if (
            isset($usage['output_tokens_details']) &&
            is_array($usage['output_tokens_details']) &&
            isset($usage['output_tokens_details']['reasoning_tokens']) &&
            is_numeric($usage['output_tokens_details']['reasoning_tokens'])
        ) {
            $thoughtTokens = (int) $usage['output_tokens_details']['reasoning_tokens'];
        }

        return [
            'id'            => isset($data['id']) && is_string($data['id']) && $data['id'] !== '' ? $data['id'] : uniqid('resp-', true),
            'thought_parts' => $thoughtParts,
            'text_parts'    => $textParts,
            'tool_calls'    => $toolCalls,
            'finish_reason' => $finishReason,
            'usage'         => [
                'prompt_tokens'     => $promptTokens,
                'completion_tokens' => $completionTokens,
                'total_tokens'      => $totalTokens,
                'thought_tokens'    => $thoughtTokens,
            ],
        ];
    }

    /**
     * Extracts displayable response text for admin test requests.
     *
     * @param array<string, mixed> $data Decoded response payload.
     * @param string               $endpointType 'chat_completions' or 'responses'.
     * @return string Extracted response text.
     */
    public static function extractTextFromData(array $data, string $endpointType): string
    {
        if ($endpointType === 'responses') {
            $parsed = self::parseResponsesData($data);
            if ($parsed === null) {
                return '';
            }

            return implode('', $parsed['text_parts']);
        }

        if (isset($data['choices'][0]['message']['content']) && is_string($data['choices'][0]['message']['content'])) {
            return $data['choices'][0]['message']['content'];
        }

        return '';
    }
}
