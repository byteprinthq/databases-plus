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
                'remove' => 'Удалена копия :name (:file)',
                'done' => 'База :name скопирована в :file',
                'failed' => 'Не удалось скопировать :name в :file',
                'stopped' => 'Остановлено копирование :name в :file',
            ],
            'empty' => [
                'done' => 'Очищена база данных :name',
                'failed' => 'Не удалось очистить базу данных :name',
                'stopped' => 'Остановлена очистка базы данных :name',
            ],
            'pipeline' => 'Выполнен конвейер по :table в :name',
            'make' => 'Создана база данных :name (:kind)',
            'renew' => 'Задан новый пароль для :name',
            'gone' => 'Удалена база данных :name',
            'save' => [
                'done' => 'Создана копия :name',
                'failed' => 'Не удалось создать копию :name',
                'stopped' => 'Создание копии :name остановлено',
            ],
            'back' => [
                'done' => 'Восстановлена копия :name',
                'failed' => 'Не удалось восстановить копию :name',
                'stopped' => 'Восстановление копии :name остановлено',
            ],
            'fetch' => [
                'done' => 'Перенесено из :file в :name',
                'failed' => 'Не удалось перенести :file в :name',
                'stopped' => 'Перенос :file в :name остановлен',
            ],
            'plan' => [
                'set' => 'Задан план копий для :name',
                'end' => 'План копий для :name отключён',
            ],
            'share' => [
                'add' => ':name теперь доступна и серверу :other',
                'remove' => 'Доступ сервера :other к :name закрыт',
            ],
            'reader' => [
                'add' => 'К :name добавлен пользователь только для чтения',
                'renew' => 'Задан новый пароль пользователю только для чтения в :name',
                'remove' => 'Из :name удалён пользователь только для чтения',
            ],
            'connection' => [
                'end' => 'Разорвано соединение с :name',
            ],
            'document' => [
                'add' => 'Добавлен документ в :table в :name',
                'change' => 'Изменён документ :table в :name',
                'remove' => 'Удалён документ :table в :name',
            ],
            'collection' => [
                'add' => 'Добавлена коллекция :table в :name',
                'remove' => 'Удалена коллекция :table из :name',
            ],
            'key' => [
                'add' => 'Добавлен ключ :table в :name',
                'change' => 'Изменён ключ :table в :name',
                'remove' => 'Удалено в :name: :table',
            ],
        ],
    ],
];
