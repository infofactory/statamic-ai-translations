<?php

return [
    'provider' => null,
    'model' => null,
    'instructions' => null,

    /*
     * Maximum output tokens per AI call. Prism defaults to 2048, which is too
     * low for long HTML (Bard) fields and causes "max tokens exceeded" errors.
     * Leave null to use the provider/model maximum (no explicit cap), or set an
     * integer to constrain it.
     */
    'max_tokens' => env('STATAMIC_AI_TRANSLATIONS_MAX_TOKENS', null),

    /*
     * HTTP timeout (in seconds) for each AI request. Laravel's HTTP client
     * defaults to 30s, which can be too short for large fields that take the
     * model longer to translate. Requests are not streamed, so this must cover
     * the model's full generation time for a single field. Raise it if you
     * still see "cURL error 28 / Operation timed out".
     */
    'request_timeout' => env('STATAMIC_AI_TRANSLATIONS_REQUEST_TIMEOUT', 600),

    /*
     * Reasoning effort for reasoning models (e.g. gpt-5 family). Translation
     * doesn't benefit from deep reasoning, so 'minimal' (or 'low') greatly
     * reduces latency and token usage on long fields. Allowed: minimal, low,
     * medium, high. Set to null for non-reasoning models (e.g. gpt-4o) that
     * reject the reasoning parameter.
     */
    'reasoning_effort' => env('STATAMIC_AI_TRANSLATIONS_REASONING_EFFORT', ''),

    /*
     * How long (in seconds) the per entry+locale lock is held. It prevents the
     * same translation from being queued twice. It's released automatically
     * when the job finishes; this TTL is just a safety net in case a worker
     * dies mid-job. Should comfortably exceed the longest expected job.
     */
    'lock_ttl' => env('STATAMIC_AI_TRANSLATIONS_LOCK_TTL', 3600),

    /*
     * When true, translations run in a queued job with CP progress polling.
     * When false (default), translations run inline in the request and the
     * page reloads on completion — same behaviour as before background jobs.
     */
    'use_queue' => env('STATAMIC_AI_TRANSLATIONS_USE_QUEUE', false),
];
