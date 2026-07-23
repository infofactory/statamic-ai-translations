<?php

namespace Infofactory\StatamicAiTranslations\Actions;

use Locale;
use Statamic\Facades\Site;
use Statamic\Fields\Field;
use Illuminate\Support\Str;
use Statamic\Entries\Entry;
use Statamic\Fields\Fields;
use Statamic\Actions\Action;
use Statamic\Fieldtypes\Bard;
use Prism\Prism\Facades\Prism;
use Statamic\Fields\Blueprint;
use Illuminate\Support\Collection;
use Statamic\Fieldtypes\Bard\Augmentor;
use Illuminate\Support\Facades\Cache;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Infofactory\StatamicAiTranslations\Jobs\TranslateEntryJob;

/**
 * Handles AI-powered translation of Statamic content
 *
 * This class provides functionality to automatically translate content in Statamic
 * using AI (via Prism service) while maintaining the structure of complex fields.
 */
class Translate extends Action
{
    /**
     * Cache key the translation progress is reported to (set per entry by the
     * queued job). When null, progress reporting is skipped.
     */
    private ?string $progressKey = null;

    /**
     * When true, translateValue() tallies segments instead of calling the AI.
     * Used to compute the total number of segments up front for the progress
     * bar, walking the exact same fields as the real translation.
     */
    private bool $countOnly = false;

    /**
     * Running total of segments seen during a count pass.
     */
    private int $segmentCount = 0;

    /**
     * Recursively scans through all fields to identify which ones are translatable
     *
     * @param Collection $fields Collection of Field objects to check
     * @param bool|null $rootIsLocalizable Whether the root field is localizable
     * @return Collection Nested collection of field configurations that can be translated
     */
    private function getTranslatableFields(Collection $fields, bool | null $rootIsLocalizable = null): Collection
    {
        $fieldsData = collect();

        // Define which field types contain text that can be translated
        $textFieldTypes = collect(['text', 'code', 'markdown', 'textarea', 'slug', 'array', 'list', 'table', 'taggable', 'bard']);
        // Define field types that can contain other fields
        $containerFieldTypes = collect(['grid', 'group']);

        /** @var Field $field */
        foreach ($fields as $field) {

            $isLocalizable = $rootIsLocalizable ?? $field->isLocalizable();

            // Handle container fields (grid, group) that can contain other fields
            if ($containerFieldTypes->contains($field->type())) {
                $fieldConfig = $field->config();
                $fieldFields = new Fields($fieldConfig['fields']);
                $containerTranslatableFields = $this->getTranslatableFields($fieldFields->resolveFields(), $isLocalizable);
                if (!$containerTranslatableFields->isEmpty()) {
                    $fieldsData->put($field->handle(), collect([
                        'field' => $field,
                        'fields' => $containerTranslatableFields,
                    ]));
                }
                continue;
            }

            // Handle replicator fields and Bard fields with sets (complex content structures)
            if ($field->type() === 'replicator' || ($field->type() === 'bard' && isset($field->config()['sets']))) {
                $replicatorSets = collect();
                foreach ($field->config()['sets'] as $setGroup) {
                    foreach ($setGroup['sets'] as $setHandle => $set) {
                        $setFields = new Fields($set['fields']);
                        // Fix: Keep only the already existing set handles
                        if ($replicatorSets->has($setHandle)) {
                            continue;
                        }
                        $replicatorSets->put($setHandle, $this->getTranslatableFields($setFields->resolveFields(), $isLocalizable));
                    }
                }
                if (!$replicatorSets->isEmpty()) {
                    $fieldsData->put($field->handle(), collect([
                        'field' => $field,
                        'sets' => $replicatorSets,
                    ]));
                }
                continue;
            }

            // Handle regular text-based fields that are marked as localizable
            if ($textFieldTypes->contains($field->type()) && $isLocalizable) {
                $fieldsData->put($field->handle(), collect([
                    'field' => $field,
                ]));
                continue;
            }
        }

        return $fieldsData;
    }

    /**
     * Determines which field handles need translation by comparing with existing translations
     *
     * @param Collection $translatableFields All fields that can be translated
     * @param Collection $translatedFields Fields that already have translations
     * @return Collection Field handles that need translation
     */
    private function getHandlesToTranslate(Collection $translatableFields, Collection $translatedFields): Collection
    {
        $translatableHandles = $translatableFields->keys();
        $translatedHandles = $translatedFields->only($translatableHandles->toArray())->keys();
        return $translatableHandles->diff($translatedHandles);
    }

    /**
     * Main method to translate a set of fields based on their type
     *
     * @param array $origin Original content to translate from
     * @param array $item Existing translated content (to avoid retranslating)
     * @param Collection $translatableFields Collection of fields that can be translated
     * @param Collection $handlesToTranslate Specific field handles that need translation
     * @param string $targetLocaleName Target language/locale for translation
     * @return array Translated field values
     */
    private function translateFields(array $origin, array $item, Collection $translatableFields, Collection $handlesToTranslate, string $targetLocaleName)
    {
        $result = [];
        foreach ($handlesToTranslate as $fieldHandle) {
            $fieldData = $translatableFields[$fieldHandle];
            /** @var Field $field */
            $field = $fieldData->get('field');
            $originalValue = collect($origin)->get($fieldHandle);
            $originalItem = collect($item)->get($fieldHandle, []);
            if (is_null($originalValue)) continue;

            $value = null;

            // Route to the appropriate translation method based on field type
            if ($field->type() === 'group') {
                $value = $this->translateGroup($originalValue, $originalItem, $targetLocaleName, $fieldData);
            } else if ($field->type() === 'grid') {
                $value = $this->translateGrid($originalValue, $originalItem, $targetLocaleName, $fieldData);
            } else if ($field->type() === 'array') {
                $value = $this->translateArray($originalValue, $originalItem, $targetLocaleName, $fieldData);
            } else if ($field->type() === 'list') {
                $value = $this->translateList($originalValue, $originalItem, $targetLocaleName, $fieldData);
            } else if ($field->type() === 'table') {
                $value = $this->translateTable($originalValue, $originalItem, $targetLocaleName, $fieldData);
            } else if ($field->type() === 'taggable') {
                $value = $this->translateList($originalValue, $originalItem, $targetLocaleName, $fieldData);
            } else if ($field->type() === 'replicator') {
                $value = $this->translateReplicator($originalValue, $originalItem, $targetLocaleName, $fieldData);
            } else if ($field->type() === 'bard') {
                $value = $this->translateBard($originalValue, $originalItem, $targetLocaleName, $fieldData);
            } else {
                // Default translation for simple text fields
                $value = $this->translateValue($originalValue, $targetLocaleName);
            }

            $result[$fieldHandle] = $value;
        }

        return $result;
    }

    private function translateGroup(array $origin, array $item, $targetLocaleName, Collection $fieldData)
    {
        $handlesToTranslate = $this->getHandlesToTranslate($fieldData['fields'], collect($item));
        return array_merge($origin, $this->translateFields($origin, $item, $fieldData['fields'], $handlesToTranslate, $targetLocaleName));
    }

    private function translateGrid(array $origin, array $item, $targetLocaleName, Collection $fieldData)
    {
        $result = [];
        foreach ($origin as $data) {
            $translatedGridElement = $this->translateGroup($data, $item, $targetLocaleName, $fieldData);
            $translatedGridElement['id'] = $data['id'] ?? Str::uuid()->toString();
            $result[] = $translatedGridElement;
        }
        return $result;
    }

    private function translateArray(array $origin, array $item, $targetLocaleName, Collection $fieldData)
    {
        $handlesToTranslate = $this->getHandlesToTranslate(collect($origin), collect($item));
        $result = [];
        foreach ($handlesToTranslate as $fieldHandle) {
            $value = collect($origin)->get($fieldHandle);
            $result[$fieldHandle] = $this->translateValue($value, $targetLocaleName);
        }
        return $result;
    }

    private function translateList(array $origin, array $item, $targetLocaleName, Collection $fieldData)
    {
        $result = [];
        foreach ($origin as $value) {
            $result[] = $this->translateValue($value, $targetLocaleName);
        }
        return $result;
    }

    private function translateTable(array $origin, array $item, $targetLocaleName, Collection $fieldData)
    {
        $result = [];
        foreach ($origin as $row) {
            $newRow = [
                'cells' => []
            ];
            foreach ($row['cells'] as $col) {
                $newRow['cells'][] = $this->translateValue($col, $targetLocaleName);
            }
            $result[] = $newRow;
        }
        return $result;
    }


    private function translateSet(array $set, array $item, $targetLocaleName, Collection $fieldData): array
    {
        $setType = $set['type'];
        $setFields = $fieldData['sets'][$setType];
        $setResult = $this->translateGroup($set, $item, $targetLocaleName, collect(['fields' => $setFields]));
        $setResult['type'] = $setType;
        $setResult['id'] = $set['id'] ?? Str::uuid()->toString();
        $setResult['enabled'] = $set['enabled'] ?? true;
        return $setResult;
    }

    private function translateReplicator(array $origin, array $item, $targetLocaleName, Collection $fieldData)
    {
        $result = [];
        foreach ($origin as $set) {
            $result[] = $this->translateSet($set, $item, $targetLocaleName, $fieldData);
        }
        return $result;
    }

    /**
     * @param  array<string, mixed>|string  $origin  ProseMirror document array, or HTML/plain string when Bard stores text as a string
     */
    private function translateBard(array|string $origin, array $item, $targetLocaleName, Collection $fieldData)
    {
        if (is_string($origin)) {
            return $this->translateValue($origin, $targetLocaleName);
        }

        $field = $fieldData->get('field');
        $augmentor = new Augmentor((new Bard)->setField($field));
        $augmentedValue = $augmentor->augment($origin);
        if (is_array($augmentedValue)) {
            $translatedValues = [];
            foreach ($augmentedValue as $values) {
                if ($values->type === 'text') {
                    $translation = $this->translateValue($values->text, $targetLocaleName);
                    $proseTranslation = $augmentor->renderHtmlToProsemirror($translation)['content'];
                    $translatedValues = array_merge($translatedValues, $proseTranslation);
                } else {
                    $raw_values = [
                        'id' => $values->id ?? Str::uuid()->toString(),
                        'type' => $values->type,
                    ];
                    collect($values->toArray())->each(function ($value, $key) use (&$raw_values) {
                        if (array_key_exists($key, $raw_values)) {
                            return;
                        }
                        $raw_values[$key] = $value->raw();
                    });
                    $translatedSet = $this->translateSet($raw_values, $item, $targetLocaleName, $fieldData);
                    $setData = [
                        'type' => 'set',
                        'attrs' => [
                            'id' => $translatedSet['id'],
                            'values' => [],
                        ],
                    ];
                    unset($translatedSet['id']);
                    $setData['attrs']['values'] = $translatedSet;
                    $translatedValues[] = $setData;
                }
            }
            return $translatedValues;
        } else {
            $translation = $this->translateValue($augmentedValue, $targetLocaleName);
            return $translation;
        }
    }

    /**
     * Translates a single text value using the configured AI translation service
     *
     * @param string|null $value The text to translate
     * @param string $targetLocaleName The target language/locale for translation
     * @return string|null The translated text or null if input was null
     */
    private function translateValue(?string $value, $targetLocaleName): ?string
    {
        if (is_null($value)) {
            return null;
        }

        // Count-only pass: tally this segment and skip the (slow, paid) AI
        // call so we can report an accurate total up front.
        if ($this->countOnly) {
            $this->segmentCount++;

            return $value;
        }

        // Build the system prompt with translation instructions
        $systemPrompt = 'You are a translator that translates text from one language to another. '.
            'Keep the structure intact. Only translate the text. '.
            'Reply with just the translated text or HTML without any wrapper of any kind.';

        // Add any custom instructions from the config
        if (config('statamic-ai-translations.instructions')) {
            $systemPrompt .= "\n\n#Style Instructions  \n".config('statamic-ai-translations.instructions');
        }

        // Add the target language to the prompt
        $systemPrompt .= "\n\nTranslate the following text to $targetLocaleName.";

        // Call the AI translation service (Prism).
        // Prism defaults max output tokens to 2048, which truncates long HTML
        // (Bard) fields and triggers "max tokens exceeded". null = let the
        // provider use its own (model) maximum, effectively removing the cap.
        $pending = Prism::text()
            ->using(
                config('statamic-ai-translations.provider'),
                config('statamic-ai-translations.model')
            )
            ->withMaxTokens(config('statamic-ai-translations.max_tokens'))
            // Laravel's HTTP client defaults to 30s, too short for large fields.
            ->withClientOptions(['timeout' => config('statamic-ai-translations.request_timeout', 600)])
            ->withSystemPrompt($systemPrompt)
            ->withMessages([new UserMessage($value)]);

        // On reasoning models (e.g. gpt-5), reasoning tokens add a lot of
        // latency. Translation doesn't need deep reasoning, so a low/minimal
        // effort makes long fields far faster (and cheaper). Set to null in the
        // config for non-reasoning models that reject the parameter.
        if ($effort = config('statamic-ai-translations.reasoning_effort')) {
            $pending->withProviderOptions(['reasoning' => ['effort' => $effort]]);
        }

        $response = $pending->asText();

        // Add a small delay to prevent hitting rate limits
        usleep(500000); // 500ms

        // Report progress (one translated field/segment) so the CP toast can
        // show a live count.
        $this->bumpProgress();

        return $response->text;
    }

    /**
     * Increments the translated-segment counter in the progress cache entry,
     * preserving the status/total/done fields written by the queued job.
     */
    private function bumpProgress(): void
    {
        if (! $this->progressKey) {
            return;
        }

        $status = Cache::get($this->progressKey, []);
        $status['segments'] = ($status['segments'] ?? 0) + 1;
        Cache::put($this->progressKey, $status, now()->addHour());
    }

    /**
     * Main entry point for the translation action.
     *
     * When use_queue is enabled, translations run in a background job and the
     * Control Panel polls for completion. Otherwise they run inline and the
     * page reloads when finished.
     *
     * @param mixed $items Collection of items to translate
     * @param array $values Additional values from the action form (unused)
     * @return array
     */
    public function run($items, $values)
    {
        if (! config('statamic-ai-translations.use_queue')) {
            return $this->runSynchronously($items);
        }

        return $this->runViaQueue($items);
    }

    /**
     * Translate selected entries inline in the current request, using the same
     * per entry+locale locks and batch resilience as the queued path.
     *
     * @param mixed $items
     * @return array
     */
    private function runSynchronously($items): array
    {
        [$locked, $skippedNoOrigin] = $this->acquireLocks($items);

        if (empty($locked)) {
            return $this->emptySelectionResponse($skippedNoOrigin);
        }

        $succeeded = 0;
        $lastError = null;

        foreach ($locked as $entry) {
            try {
                $this->translateEntry($entry['item']);
                $succeeded++;
            } catch (\Throwable $e) {
                // One entry failing must not abort the rest of the batch.
                report($e);
                $lastError = $e;
            } finally {
                Cache::forget($entry['lock']);
            }
        }

        if ($succeeded === 0 && $lastError) {
            throw $lastError;
        }

        return [
            'message' => false,
            'callback' => ['reloadPage'],
        ];
    }

    /**
     * Queue translations and return a CP poll callback.
     *
     * @param mixed $items
     * @return array
     */
    private function runViaQueue($items): array
    {
        [$locked, $skippedNoOrigin] = $this->acquireLocks($items);

        if (empty($locked)) {
            return $this->emptySelectionResponse($skippedNoOrigin);
        }

        $entries = array_map(fn (array $entry) => [
            'id' => $entry['item']->id(),
            'locale' => $entry['item']->locale(),
            'lock' => $entry['lock'],
        ], $locked);

        // Unique key the job writes its status to and the frontend polls.
        $statusKey = 'ai-translations:'.Str::uuid()->toString();

        Cache::put($statusKey, [
            'status' => 'pending',
            'total' => count($entries),
            'done' => 0,
            'segments' => 0,
            'total_segments' => 0,
        ], now()->addHour());

        TranslateEntryJob::dispatch($entries, $statusKey);

        return [
            'message' => false,
            'callback' => [
                'pollTranslation',
                cp_route('statamic-ai-translations.translation-status', ['key' => $statusKey]),
            ],
        ];
    }

    /**
     * Acquire a per entry+locale lock for each translatable item.
     *
     * @param mixed $items
     * @return array{0: list<array{item: mixed, lock: string}>, 1: int}
     */
    private function acquireLocks($items): array
    {
        $lockTtl = (int) config('statamic-ai-translations.lock_ttl', 3600);
        $locked = [];
        $skippedNoOrigin = 0;

        foreach ($items as $item) {
            // Origin-locale entries have nothing to translate from. Skip them
            // so one bad selection can't fail the whole batch.
            if (! $item->hasOrigin()) {
                $skippedNoOrigin++;
                continue;
            }

            $lockKey = 'ai-translations:lock:'.$item->id().':'.$item->locale();
            // Cache::add is atomic: it only succeeds if the key doesn't exist yet.
            if (! Cache::add($lockKey, true, now()->addSeconds($lockTtl))) {
                continue; // already being translated
            }

            $locked[] = [
                'item' => $item,
                'lock' => $lockKey,
            ];
        }

        return [$locked, $skippedNoOrigin];
    }

    /**
     * Response when nothing could be locked for translation.
     *
     * @return array
     */
    private function emptySelectionResponse(int $skippedNoOrigin): array
    {
        if ($skippedNoOrigin > 0) {
            throw new \Exception('This action is only available for items with an origin.');
        }

        // Everything selected is already being translated.
        return [
            'message' => false,
            'callback' => ['translationBusy'],
        ];
    }

    /**
     * Translates a single entry and saves it. This is the heavy lifting that
     * runs inside the queued job.
     *
     * @param \Statamic\Entries\Entry $item
     * @param string|null $progressKey Cache key to report per-field progress to
     * @return void
     * @throws \Exception If the item doesn't have an origin
     */
    public function translateEntry($item, ?string $progressKey = null)
    {
        $this->progressKey = $progressKey;
        $this->countOnly = false;

        // Save the translated content back to the item
        $item->data($this->buildTranslatedData($item));
        $item->save();
    }

    /**
     * Counts how many segments (individual AI calls) translating this entry
     * would make, without calling the AI or saving anything. Used to report a
     * total up front so the Control Panel can show a determinate progress bar.
     *
     * @param \Statamic\Entries\Entry $item
     * @return int
     * @throws \Exception If the item doesn't have an origin
     */
    public function countSegments($item): int
    {
        $this->countOnly = true;
        $this->segmentCount = 0;

        $this->buildTranslatedData($item);

        $this->countOnly = false;

        return $this->segmentCount;
    }

    /**
     * Builds the translated data for an entry by walking its translatable
     * fields. Shared by the real translation and the count-only pass; the
     * difference is whether translateValue() actually calls the AI.
     *
     * @param \Statamic\Entries\Entry $item
     * @return array
     * @throws \Exception If the item doesn't have an origin
     */
    private function buildTranslatedData($item): array
    {
        $hasOrigin = $item->hasOrigin();

        // Ensure the item has an origin to translate from
        if (! $hasOrigin) {
            throw new \Exception('This action is only available for items with an origin.');
        }

        // Determine the target language/locale for translation
        $targetSite = Site::get($item->locale());
        $targetLocale = $targetSite->locale();
        $targetLocaleName = Locale::getDisplayName($targetLocale, 'en_US');

        // Get the original content to translate from
        $origin = $item->origin();

        // Get the blueprint to understand the field structure
        /** @var Blueprint $blueprint */
        $blueprint = $item->blueprint();

        // Find all translatable fields and which ones need translation
        $translatableFields = $this->getTranslatableFields($blueprint->fields()->resolveFields());
        $handlesToTranslate = $this->getHandlesToTranslate($translatableFields, $item->data());

        // Get the original data to translate
        $originData = $origin->data()->toArray();

        // Get the current data
        $currentData = $item->data()->toArray();

        // Translate the translatable
        $translatedData = $this->translateFields($originData, $currentData, $translatableFields, $handlesToTranslate, $targetLocaleName);

        // Merge existing translations with newly translated content
        return array_merge(
            $currentData,
            $translatedData,
        );
    }

    /**
     * Checks if the translation service is properly configured
     *
     * @return bool True if both provider and model are configured
     */
    private function isCorrectlySetup()
    {
        return config('statamic-ai-translations.provider') && config('statamic-ai-translations.model');
    }

    /**
     * Determines if the translation action should be visible for a given item
     *
     * @param mixed $item The item to check
     * @return bool True if the action should be visible for this item
     */
    public function visibleTo($item)
    {
        $isEntry = $item instanceof Entry;
        $isCorrectlySetup = $this->isCorrectlySetup();

        return $isEntry && $isCorrectlySetup;
    }
}
