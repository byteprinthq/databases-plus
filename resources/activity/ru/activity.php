<?php

return [
    'server' => [
        'databases' => [
            'row' => [
                'add' => 'Добавлена строка в :table в :name',
                'change' => 'Изменена строка :table в :name',
                'remove' => 'Удалена строка :table в :name',
                'undo' => 'Возвращена прежняя строка таблицы :table в :name',
            ],
            'sql' => 'Выполнен SQL в :name: :what',
            'download' => 'Скачан :file',
            'open' => 'База :name открыта в phpMyAdmin',
            'import' => [
                'done' => 'Импортирован :file в :name',
                'failed' => 'Не удался импорт :file в :name',
                'stopped' => 'Остановлен импорт :file в :name',
            ],
            'export' => [
                'done' => 'База :name экспортирована в :file',
                'failed' => 'Не удался экспорт :name',
                'stopped' => 'Остановлен экспорт :name',
            ],
            'copy' => [
                'done' => 'База :name скопирована в :file',
                'failed' => 'Не удалось скопировать :name в :file',
                'stopped' => 'Остановлено копирование :name в :file',
            ],
            'empty' => [
                'done' => 'Очищена база данных :name',
                'failed' => 'Не удалось очистить базу данных :name',
                'stopped' => 'Остановлена очистка базы данных :name',
            ],
        ],
    ],
];
