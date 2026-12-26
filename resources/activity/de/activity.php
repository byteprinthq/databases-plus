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
                'remove' => 'Kopie von :name gelöscht (:file)',
                'done' => ':name in :file kopiert',
                'failed' => 'Kopieren von :name in :file fehlgeschlagen',
                'stopped' => 'Kopieren von :name in :file angehalten',
            ],
            'empty' => [
                'done' => 'Datenbank :name geleert',
                'failed' => 'Leeren der Datenbank :name fehlgeschlagen',
                'stopped' => 'Leeren der Datenbank :name angehalten',
            ],
            'pipeline' => 'Pipeline auf :table in :name ausgeführt',
            'make' => 'Datenbank :name (:kind) angelegt',
            'renew' => 'Neues Passwort für :name gesetzt',
            'gone' => 'Datenbank :name gelöscht',
            'save' => [
                'done' => 'Kopie von :name erstellt',
                'failed' => 'Kopie von :name fehlgeschlagen',
                'stopped' => 'Kopie von :name angehalten',
            ],
            'back' => [
                'done' => 'Kopie von :name zurückgeholt',
                'failed' => 'Zurückholen einer Kopie von :name fehlgeschlagen',
                'stopped' => 'Zurückholen einer Kopie von :name angehalten',
            ],
            'fetch' => [
                'done' => ':file in :name geholt',
                'failed' => 'Holen von :file in :name fehlgeschlagen',
                'stopped' => 'Holen von :file in :name angehalten',
            ],
            'plan' => [
                'set' => 'Plan für Kopien von :name festgelegt',
                'end' => 'Plan für Kopien von :name beendet',
            ],
            'share' => [
                'add' => ':name mit :other geteilt',
                'remove' => 'Teilen von :name mit :other beendet',
            ],
            'reader' => [
                'add' => 'Benutzer, der nur liest, zu :name hinzugefügt',
                'renew' => 'Neues Passwort für einen Benutzer, der :name nur liest',
                'remove' => 'Benutzer, der nur liest, aus :name entfernt',
            ],
            'connection' => [
                'end' => 'Verbindung zu :name getrennt',
            ],
            'document' => [
                'add' => 'Dokument in :table in :name hinzugefügt',
                'change' => 'Dokument von :table in :name geändert',
                'remove' => 'Dokument von :table in :name gelöscht',
            ],
            'collection' => [
                'add' => 'Sammlung :table in :name hinzugefügt',
                'remove' => 'Sammlung :table von :name gelöscht',
            ],
            'key' => [
                'add' => 'Schlüssel :table in :name hinzugefügt',
                'change' => 'Schlüssel :table in :name geändert',
                'remove' => ':table in :name gelöscht',
            ],
        ],
    ],
];
