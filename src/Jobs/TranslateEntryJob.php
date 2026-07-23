<?php

namespace Infofactory\StatamicAiTranslations\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Infofactory\StatamicAiTranslations\Actions\Translate;
use Statamic\Facades\Entry;

/**
 * Runs the (potentially long) entry translation in the background so the
 * Control Panel request returns immediately. Progress and the final outcome
 * are written to a cache key the frontend polls.
 */
class TranslateEntryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Give the job plenty of time; long pages do many AI calls.
     */
    public int $timeout = 1800;

    /**
     * @param array<int, array{id: string, locale: string, lock: string}> $entries
     * @param string $statusKey Cache key used to report progress/status
     */
    public function __construct(
        public array $entries,
        public string $statusKey,
    ) {}

    public function handle(): void
    {
        $total = count($this->entries);
        $done = 0;
        $failed = 0;
        $lastError = null;

        $this->putStatus('running', $total, $done);

        $translator = new Translate;

        // Count the total translatable segments up front (a dry run that makes
        // no AI calls) so the frontend can show a determinate progress bar.
        $this->putTotalSegments($this->countSegments($translator));

        foreach ($this->entries as $entry) {
            try {
                $model = $this->resolveModel($entry);

                if ($model) {
                    $translator->translateEntry($model, $this->statusKey);
                }
            } catch (\Throwable $e) {
                // One entry failing (e.g. a transient AI error) must not abort
                // the rest of the batch: record it and keep going.
                report($e);
                $failed++;
                $lastError = $e->getMessage();
            } finally {
                // Release the lock for this entry as soon as it's done (or it
                // threw) so it can be translated again.
                $this->releaseLock($entry);
            }

            $this->putStatus('running', $total, ++$done);
        }

        if ($failed === $total) {
            $this->mergeStatus(['status' => 'failed', 'message' => $lastError]);

            return;
        }

        $this->putStatus('done', $total, $done, [
            'failed_entries' => $failed,
            'message' => $lastError,
        ]);
    }

    public function failed(\Throwable $e): void
    {
        // Make sure no lock is left dangling if the job blew up.
        foreach ($this->entries as $entry) {
            $this->releaseLock($entry);
        }

        $this->mergeStatus([
            'status' => 'failed',
            'message' => $e->getMessage(),
        ]);
    }

    private function releaseLock(array $entry): void
    {
        if (! empty($entry['lock'])) {
            Cache::forget($entry['lock']);
        }
    }

    /**
     * Resolves an entry payload to the Entry model in its target locale.
     * Localizations share the same id, so we resolve the target locale.
     */
    private function resolveModel(array $entry)
    {
        $model = Entry::find($entry['id']);

        return $model ? $model->in($entry['locale']) : null;
    }

    /**
     * Sums the translatable segments across every entry without translating.
     */
    private function countSegments(Translate $translator): int
    {
        $total = 0;

        foreach ($this->entries as $entry) {
            try {
                $model = $this->resolveModel($entry);

                if ($model) {
                    $total += $translator->countSegments($model);
                }
            } catch (\Throwable $e) {
                // An entry the dry run can't count will fail (and be reported)
                // in the translate loop; don't let it kill the whole batch.
                report($e);
            }
        }

        return $total;
    }

    private function putTotalSegments(int $totalSegments): void
    {
        $this->mergeStatus(['total_segments' => $totalSegments]);
    }

    private function putStatus(string $status, int $total, int $done, array $extra = []): void
    {
        $this->mergeStatus(array_merge([
            'status' => $status,
            'total' => $total,
            'done' => $done,
        ], $extra));
    }

    /**
     * Merges fields into the status cache entry, so concurrent counters (e.g.
     * the per-field "segments" written by the translator) aren't wiped out.
     */
    private function mergeStatus(array $patch): void
    {
        $existing = Cache::get($this->statusKey, []);
        Cache::put($this->statusKey, array_merge($existing, $patch), now()->addHour());
    }
}
