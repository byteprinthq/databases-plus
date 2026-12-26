<?php

return [
    'server' => [
        'databases' => [
            'row' => [
                'add' => 'Added a row to :table in :name',
                'change' => 'Changed a row of :table in :name',
                'remove' => 'Deleted a row of :table in :name',
                'undo' => 'Put back a row of :table in :name',
            ],
            'sql' => 'Ran SQL on :name: :what',
            'download' => 'Downloaded :file',
            'open' => 'Opened :name in phpMyAdmin',
            'import' => [
                'done' => 'Imported :file into :name',
                'failed' => 'Importing :file into :name failed',
                'stopped' => 'Stopped importing :file into :name',
            ],
            'export' => [
                'done' => 'Exported :name to :file',
                'failed' => 'Exporting :name failed',
                'stopped' => 'Stopped exporting :name',
            ],
            'copy' => [
                'remove' => 'Deleted a copy of :name (:file)',
                'done' => 'Copied :name into :file',
                'failed' => 'Copying :name into :file failed',
                'stopped' => 'Stopped copying :name into :file',
            ],
            'empty' => [
                'done' => 'Emptied the database :name',
                'failed' => 'Emptying the database :name failed',
                'stopped' => 'Stopped emptying the database :name',
            ],
            'pipeline' => 'Ran a pipeline on :table in :name',
            'make' => 'Made the :kind database :name',
            'renew' => 'Set a new password for :name',
            'gone' => 'Deleted the database :name',
            'save' => [
                'done' => 'Made a copy of :name',
                'failed' => 'Making a copy of :name failed',
                'stopped' => 'Stopped making a copy of :name',
            ],
            'back' => [
                'done' => 'Brought back a copy of :name',
                'failed' => 'Bringing back a copy of :name failed',
                'stopped' => 'Stopped bringing back a copy of :name',
            ],
            'fetch' => [
                'done' => 'Brought :file over into :name',
                'failed' => 'Bringing :file over into :name failed',
                'stopped' => 'Stopped bringing :file over into :name',
            ],
            'plan' => [
                'set' => 'Set a plan for copies of :name',
                'end' => 'Ended the plan for copies of :name',
            ],
            'share' => [
                'add' => 'Shared :name with :other',
                'remove' => 'Ended sharing :name with :other',
            ],
            'reader' => [
                'add' => 'Added a user who only reads to :name',
                'renew' => 'Set a new password for a user who only reads :name',
                'remove' => 'Removed a user who only reads from :name',
            ],
            'connection' => [
                'end' => 'Closed a connection to :name',
            ],
            'document' => [
                'add' => 'Added a document to :table in :name',
                'change' => 'Changed a document of :table in :name',
                'remove' => 'Deleted a document of :table in :name',
            ],
            'collection' => [
                'add' => 'Added the collection :table to :name',
                'remove' => 'Deleted the collection :table of :name',
            ],
            'key' => [
                'add' => 'Added the key :table to :name',
                'change' => 'Changed the key :table in :name',
                'remove' => 'Deleted :table in :name',
            ],
        ],
    ],
];
