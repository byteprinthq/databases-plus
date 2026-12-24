<?php

return [
    'server' => [
        'databases' => [
            'row' => [
                'add' => 'Zeile in :table in :name hinzugefügt',
                'change' => 'Zeile von :table in :name geändert',
                'remove' => 'Zeile von :table in :name gelöscht',
                'undo' => 'Zeile von :table in :name wiederhergestellt',
            ],
            'sql' => 'SQL in :name ausgeführt: :what',
            'download' => ':file heruntergeladen',
            'open' => ':name in phpMyAdmin geöffnet',
            'import' => [
                'done' => ':file in :name importiert',
                'failed' => 'Import von :file in :name fehlgeschlagen',
                'stopped' => 'Import von :file in :name angehalten',
            ],
            'export' => [
                'done' => ':name in :file exportiert',
                'failed' => 'Export von :name fehlgeschlagen',
                'stopped' => 'Export von :name angehalten',
            ],
            'copy' => [
                'done' => ':name in :file kopiert',
                'failed' => 'Kopieren von :name in :file fehlgeschlagen',
                'stopped' => 'Kopieren von :name in :file angehalten',
            ],
            'empty' => [
                'done' => 'Datenbank :name geleert',
                'failed' => 'Leeren der Datenbank :name fehlgeschlagen',
                'stopped' => 'Leeren der Datenbank :name angehalten',
            ],
        ],
    ],
];
