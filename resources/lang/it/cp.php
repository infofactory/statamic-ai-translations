<?php

return [
    'title' => 'Traduzioni AI',
    'button' => 'Traduzioni AI',
    'item' => [
        'provider' => [
            'display' => 'Provider',
            'instructions' => 'Puoi abilitare i provider modificando il tuo .env',
            'placeholder' => 'Nessun provider',
        ],
        'model' => [
            'display' => 'Modello',
            'instructions' => 'Il nome del modello per il provider che hai selezionato',
            'placeholder' => 'gpt-4o-mini',
        ],
        'instructions' => [
            'display' => 'Istruzioni',
            'instructions' => 'Qui puoi specificare le istruzioni personalizzate per il tuo sito',
            'placeholder' => 'Usa un tono cordiale e amichevole...',
        ],
    ],
    'toast' => [
        'busy' => 'Una traduzione è già in corso per questa voce.',
        'in_progress' => 'Traduzione in corso…',
        'in_progress_fields' => 'Traduzione in corso… :done campi',
        'in_progress_pct' => 'Traduzione in corso… :bar :pct% · :done di :total campi',
        'entry_progress' => ' (voce :done/:total)',
        'completed_with_failures' => 'Traduzione completata con :count voce fallita|Traduzione completata con :count voci fallite',
        'completed' => 'Traduzione completata',
        'failed' => 'Traduzione fallita: :message',
    ],
];
