<?php

return [
    'title' => 'AI Translations',
    'button' => 'AI Translations',
    'item' => [
        'provider' => [
            'display' => 'Provider',
            'instructions' => 'You can enable providers by modifying your .env',
            'placeholder' => 'No provider',
        ],
        'model' => [
            'display' => 'Model',
            'instructions' => 'The name of the model for the provider you selected',
            'placeholder' => 'gpt-4o-mini',
        ],
        'instructions' => [
            'display' => 'Instructions',
            'instructions' => 'Here you can specify custom instructions for your own site',
            'placeholder' => 'Use a cordial and friendly tone and...',
        ],
    ],
    'toast' => [
        'busy' => 'A translation is already in progress for this entry.',
        'in_progress' => 'Translation in progress…',
        'in_progress_fields' => 'Translation in progress… :done fields',
        'in_progress_pct' => 'Translation in progress… :bar :pct% · :done of :total fields',
        'entry_progress' => ' (entry :done/:total)',
        'completed_with_failures' => 'Translation completed with :count failed entry|Translation completed with :count failed entries',
        'completed' => 'Translation completed',
        'failed' => 'Translation failed: :message',
    ],
];
