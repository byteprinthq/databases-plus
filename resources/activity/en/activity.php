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
                'done' => 'Copied :name into :file',
                'failed' => 'Copying :name into :file failed',
                'stopped' => 'Stopped copying :name into :file',
            ],
            'empty' => [
                'done' => 'Emptied the database :name',
                'failed' => 'Emptying the database :name failed',
                'stopped' => 'Stopped emptying the database :name',
            ],
        ],
    ],
];
