<?php

return [
    'server' => [
        'databases' => [
            'row' => [
                'add' => 'A ajouté une ligne à :table dans :name',
                'change' => 'A modifié une ligne de :table dans :name',
                'remove' => 'A supprimé une ligne de :table dans :name',
                'undo' => 'Ligne de :table rétablie dans :name',
            ],
            'sql' => 'A exécuté du SQL sur :name : :what',
            'download' => 'A téléchargé :file',
            'open' => 'A ouvert :name dans phpMyAdmin',
            'import' => [
                'done' => 'A importé :file dans :name',
                'failed' => 'L’import de :file dans :name a échoué',
                'stopped' => 'A arrêté l’import de :file dans :name',
            ],
            'export' => [
                'done' => 'A exporté :name dans :file',
                'failed' => 'L’export de :name a échoué',
                'stopped' => 'A arrêté l’export de :name',
            ],
            'copy' => [
                'done' => 'A copié :name dans :file',
                'failed' => 'La copie de :name dans :file a échoué',
                'stopped' => 'A arrêté la copie de :name dans :file',
            ],
            'empty' => [
                'done' => 'A vidé la base de données :name',
                'failed' => 'Le vidage de la base :name a échoué',
                'stopped' => 'A arrêté le vidage de la base :name',
            ],
        ],
    ],
];
