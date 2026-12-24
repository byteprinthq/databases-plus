<?php

return [
    'server' => [
        'databases' => [
            'row' => [
                'add' => 'Añadió una fila a :table en :name',
                'change' => 'Cambió una fila de :table en :name',
                'remove' => 'Eliminó una fila de :table en :name',
                'undo' => 'Fila de :table restaurada en :name',
            ],
            'sql' => 'Ejecutó SQL en :name: :what',
            'download' => 'Descargó :file',
            'open' => 'Abrió :name en phpMyAdmin',
            'import' => [
                'done' => 'Importó :file en :name',
                'failed' => 'Falló la importación de :file en :name',
                'stopped' => 'Detuvo la importación de :file en :name',
            ],
            'export' => [
                'done' => 'Exportó :name a :file',
                'failed' => 'Falló la exportación de :name',
                'stopped' => 'Detuvo la exportación de :name',
            ],
            'copy' => [
                'done' => 'Copió :name en :file',
                'failed' => 'Falló la copia de :name en :file',
                'stopped' => 'Detuvo la copia de :name en :file',
            ],
            'empty' => [
                'done' => 'Vació la base de datos :name',
                'failed' => 'Falló el vaciado de la base de datos :name',
                'stopped' => 'Detuvo el vaciado de la base de datos :name',
            ],
        ],
    ],
];
