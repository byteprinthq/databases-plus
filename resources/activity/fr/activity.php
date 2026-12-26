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
                'remove' => 'A supprimé une copie de :name (:file)',
                'done' => 'A copié :name dans :file',
                'failed' => 'La copie de :name dans :file a échoué',
                'stopped' => 'A arrêté la copie de :name dans :file',
            ],
            'empty' => [
                'done' => 'A vidé la base de données :name',
                'failed' => 'Le vidage de la base :name a échoué',
                'stopped' => 'A arrêté le vidage de la base :name',
            ],
            'pipeline' => 'A exécuté un pipeline sur :table dans :name',
            'make' => 'A créé la base :name (:kind)',
            'renew' => 'A défini un nouveau mot de passe pour :name',
            'gone' => 'A supprimé la base :name',
            'save' => [
                'done' => 'A copié :name',
                'failed' => 'La copie de :name a échoué',
                'stopped' => 'A arrêté la copie de :name',
            ],
            'back' => [
                'done' => 'A restauré une copie de :name',
                'failed' => 'La restauration de :name a échoué',
                'stopped' => 'A arrêté la restauration de :name',
            ],
            'fetch' => [
                'done' => 'A importé :file dans :name',
                'failed' => 'L’import de :file dans :name a échoué',
                'stopped' => 'A arrêté l’import de :file dans :name',
            ],
            'plan' => [
                'set' => 'A réglé un plan de copies pour :name',
                'end' => 'A arrêté le plan de copies de :name',
            ],
            'share' => [
                'add' => 'A partagé :name avec :other',
                'remove' => 'A cessé de partager :name avec :other',
            ],
            'reader' => [
                'add' => 'A ajouté un utilisateur en lecture seule à :name',
                'renew' => 'A changé le mot de passe d’un utilisateur en lecture seule de :name',
                'remove' => 'A supprimé un utilisateur en lecture seule de :name',
            ],
            'connection' => [
                'end' => 'A coupé une connexion à :name',
            ],
            'document' => [
                'add' => 'A ajouté un document à :table dans :name',
                'change' => 'A modifié un document de :table dans :name',
                'remove' => 'A supprimé un document de :table dans :name',
            ],
            'collection' => [
                'add' => 'A ajouté la collection :table à :name',
                'remove' => 'A supprimé la collection :table de :name',
            ],
            'key' => [
                'add' => 'A ajouté la clé :table à :name',
                'change' => 'A modifié la clé :table dans :name',
                'remove' => 'A supprimé :table dans :name',
            ],
        ],
    ],
];
