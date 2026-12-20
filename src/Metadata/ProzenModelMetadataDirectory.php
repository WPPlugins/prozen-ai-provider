<?php

declare(strict_types=1);

namespace ProzenAiProvider\Metadata;

use WordPress\AiClient\Common\AbstractEnum;
use WordPress\AiClient\Common\Exception\RuntimeException;
use WordPress\AiClient\Files\Enums\FileTypeEnum;
use WordPress\AiClient\Files\Enums\MediaOrientationEnum;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\AiClient\Providers\OpenAiCompatibleImplementation\AbstractOpenAiCompatibleModelMetadataDirectory;
use ProzenAiProvider\Admin\Settings;
use ProzenAiProvider\Auth\Credentials;
use ProzenAiProvider\Http\RequestHeaders;
use ProzenAiProvider\Models\ModelsRepository;
use ProzenAiProvider\Provider\ProzenProvider;

/**
 * Manages model metadata and priority sorting for Prozen AI Provider.
 *
 * @since 1.0.0
 */
class ProzenModelMetadataDirectory extends AbstractOpenAiCompatibleModelMetadataDirectory
{
    /**
     * {@inheritDoc}
     */
    protected function sendListModelsRequest(): array
    {
        $result = ModelsRepository::getModelEntries();
        if ($result['error'] !== null) {
            throw new RuntimeException(sprintf(
                'Failed to fetch the models list (%s): %s',
                esc_html((string) $result['error']['code']),
                esc_html($result['error']['message'])
            ));
        }

        $modelMetadataMap = [];
        foreach ($this->buildModelMetadataList($result['entries']) as $modelMetadata) {
            $modelMetadataMap[$modelMetadata->getId()] = $modelMetadata;
        }

        return $modelMetadataMap;
    }

    /**
     * {@inheritDoc}
     */
    protected function createRequest(HttpMethodEnum $method, string $path, array $headers = [], $data = null): Request
    {
        $headers = array_merge(
            RequestHeaders::build(Settings::getBaseUrl(), Credentials::getApiKey(), $data !== null),
            $headers
        );

        return new Request(
            $method,
            ProzenProvider::url($path),
            $headers,
            $data
        );
    }

    /**
     * {@inheritDoc}
     */
    protected function parseResponseToModelMetadataList(Response $response): array
    {
        $responseData = $response->getData();
        if (!is_array($responseData) || !isset($responseData['data']) || !is_array($responseData['data'])) {
            throw ResponseException::fromMissingData('Prozen AI', 'data');
        }

        return $this->buildModelMetadataList($responseData['data']);
    }

    /**
     * Builds sorted model metadata from raw /models entries.
     *
     * @param list<array<string, mixed>> $items Raw or reduced model entries.
     * @return list<ModelMetadata> Model metadata sorted by priority.
     */
    protected function buildModelMetadataList(array $items): array
    {
        $modelsConfig = Settings::getModelsConfig();

        $models = [];
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['id']) || !is_string($item['id']) || $item['id'] === '') {
                continue;
            }

            $modelId = $item['id'];
            $config = isset($modelsConfig[$modelId]) ? $modelsConfig[$modelId] : ModelsRepository::autoDetectCapabilities($modelId, $item);

            $capabilities = [];
            $optionSets = [];

            if (!empty($config['image'])) {
                $capabilities[] = CapabilityEnum::imageGeneration();
                $optionSets[] = $this->buildImageOptions();
            }

            if (!empty($config['text'])) {
                $capabilities[] = CapabilityEnum::textGeneration();
                if (!empty($config['chat'])) {
                    $capabilities[] = CapabilityEnum::chatHistory();
                }
                $optionSets[] = $this->buildTextOptions(!empty($config['vision']));
            }

            if (empty($capabilities) && !empty($config['embedding'])) {
                $capabilities[] = CapabilityEnum::embeddingGeneration();
                $optionSets[] = $this->buildEmbeddingOptions();
            }

            if (empty($capabilities)) {
                // Hide TTS-only models (not implemented yet) and models explicitly disabled by unchecking all capabilities.
                continue;
            }

            $models[] = new ModelMetadata($modelId, $modelId, $capabilities, $this->mergeSupportedOptions($optionSets));
        }

        usort($models, [$this, 'modelSortCallback']);

        return $models;
    }

    /**
     * Builds supported options for image generation.
     *
     * @return list<SupportedOption> Supported options.
     */
    protected function buildImageOptions(): array
    {
        return [
            new SupportedOption(OptionEnum::inputModalities(), [[ModalityEnum::text()], [ModalityEnum::text(), ModalityEnum::image()]]),
            new SupportedOption(OptionEnum::outputModalities(), [[ModalityEnum::image()]]),
            new SupportedOption(OptionEnum::outputFileType(), [FileTypeEnum::inline(), FileTypeEnum::remote()]),
            new SupportedOption(OptionEnum::outputMediaOrientation(), [MediaOrientationEnum::square(), MediaOrientationEnum::landscape(), MediaOrientationEnum::portrait()]),
            new SupportedOption(OptionEnum::customOptions()),
        ];
    }

    /**
     * Builds supported options for text generation.
     *
     * @param bool $vision Whether the model accepts image input.
     * @return list<SupportedOption> Supported options.
     */
    protected function buildTextOptions(bool $vision): array
    {
        $inputModalities = $vision
            ? [[ModalityEnum::text()], [ModalityEnum::text(), ModalityEnum::image()]]
            : [[ModalityEnum::text()]];

        return [
            new SupportedOption(OptionEnum::systemInstruction()),
            new SupportedOption(OptionEnum::temperature()),
            new SupportedOption(OptionEnum::topP()),
            new SupportedOption(OptionEnum::maxTokens()),
            new SupportedOption(OptionEnum::stopSequences()),
            new SupportedOption(OptionEnum::customOptions()),
            new SupportedOption(OptionEnum::inputModalities(), $inputModalities),
            new SupportedOption(OptionEnum::outputModalities(), [[ModalityEnum::text()]]),
            new SupportedOption(OptionEnum::functionDeclarations()),
        ];
    }

    /**
     * Builds supported options for embedding generation.
     *
     * @return list<SupportedOption> Supported options.
     */
    protected function buildEmbeddingOptions(): array
    {
        return [
            new SupportedOption(OptionEnum::inputModalities(), [[ModalityEnum::text()]]),
            new SupportedOption(OptionEnum::dimensions()),
            new SupportedOption(OptionEnum::customOptions()),
        ];
    }

    /**
     * Merges several option sets into one, uniting supported values per option name.
     * The AI Client keeps one option per name, so options shared by several
     * capabilities must be combined instead of listed twice. An option that
     * accepts any value in at least one set accepts any value in the result.
     *
     * @param list<list<SupportedOption>> $optionSets Option sets, one per capability.
     * @return list<SupportedOption> Merged supported options.
     */
    protected function mergeSupportedOptions(array $optionSets): array
    {
        if (count($optionSets) === 1) {
            return $optionSets[0];
        }

        $merged = [];
        foreach ($optionSets as $options) {
            foreach ($options as $option) {
                $name = $option->getName()->value;

                if (!isset($merged[$name])) {
                    $merged[$name] = $option;
                    continue;
                }

                $knownValues = $merged[$name]->getSupportedValues();
                $newValues = $option->getSupportedValues();

                if ($knownValues === null || $newValues === null) {
                    $merged[$name] = new SupportedOption($option->getName());
                    continue;
                }

                $union = [];
                foreach (array_merge($knownValues, $newValues) as $value) {
                    $union[$this->getSupportedValueKey($value)] = $value;
                }

                $merged[$name] = new SupportedOption($option->getName(), array_values($union));
            }
        }

        return array_values($merged);
    }

    /**
     * Builds a stable comparison key for a supported option value.
     * Arrays are treated as sets, so element order does not matter.
     *
     * @param mixed $value Supported option value.
     * @return string Comparison key.
     */
    protected function getSupportedValueKey($value): string
    {
        if (is_array($value)) {
            $parts = array_map([$this, 'getSupportedValueKey'], $value);
            sort($parts);
            return '[' . implode(',', $parts) . ']';
        }

        if ($value instanceof AbstractEnum) {
            return 'enum:' . $value->value;
        }

        return serialize($value);
    }

    /**
     * Prioritizes default models selected in settings.
     *
     * @param ModelMetadata $a First model.
     * @param ModelMetadata $b Second model.
     * @return int
     */
    protected function modelSortCallback(ModelMetadata $a, ModelMetadata $b): int
    {
        $defaults = Settings::getDefaultModels();

        $aIsDefault = $this->isDefaultModel($a, $defaults);
        $bIsDefault = $this->isDefaultModel($b, $defaults);

        if ($aIsDefault && !$bIsDefault) {
            return -1;
        }
        if (!$aIsDefault && $bIsDefault) {
            return 1;
        }

        return strcmp($a->getId(), $b->getId());
    }

    /**
     * Checks whether a model is the configured default for one of its own capabilities.
     * A default selected for one capability never promotes a model that only
     * provides another capability.
     *
     * @param ModelMetadata                                        $model    Model metadata.
     * @param array{text: string, image: string, embedding: string} $defaults Default model IDs per capability.
     * @return bool True if the model is a default for at least one of its capabilities.
     */
    protected function isDefaultModel(ModelMetadata $model, array $defaults): bool
    {
        $modelId = $model->getId();

        foreach ($model->getSupportedCapabilities() as $capability) {
            $kind = null;
            if ($capability->isImageGeneration()) {
                $kind = 'image';
            } elseif ($capability->isTextGeneration()) {
                $kind = 'text';
            } elseif ($capability->isEmbeddingGeneration()) {
                $kind = 'embedding';
            }

            if ($kind === null) {
                continue;
            }

            $defaultId = isset($defaults[$kind]) ? $defaults[$kind] : '';
            if ($defaultId !== '' && $defaultId === $modelId) {
                return true;
            }
        }

        return false;
    }
}
