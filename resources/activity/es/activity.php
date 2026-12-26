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
                'remove' => 'Eliminó una copia de :name (:file)',
                'done' => 'Copió :name en :file',
                'failed' => 'Falló la copia de :name en :file',
                'stopped' => 'Detuvo la copia de :name en :file',
            ],
            'empty' => [
                'done' => 'Vació la base de datos :name',
                'failed' => 'Falló el vaciado de la base de datos :name',
                'stopped' => 'Detuvo el vaciado de la base de datos :name',
            ],
            'pipeline' => 'Ejecutó un pipeline sobre :table en :name',
            'make' => 'Creó la base de datos :name (:kind)',
            'renew' => 'Puso una contraseña nueva a :name',
            'gone' => 'Eliminó la base de datos :name',
            'save' => [
                'done' => 'Creó una copia de :name',
                'failed' => 'Falló la copia de :name',
                'stopped' => 'Detuvo la copia de :name',
            ],
            'back' => [
                'done' => 'Restauró una copia de :name',
                'failed' => 'Falló la restauración de :name',
                'stopped' => 'Detuvo la restauración de :name',
            ],
            'fetch' => [
                'done' => 'Trajo :file a :name',
                'failed' => 'Falló el traslado de :file a :name',
                'stopped' => 'Detuvo el traslado de :file a :name',
            ],
            'plan' => [
                'set' => 'Fijó un plan de copias para :name',
                'end' => 'Terminó el plan de copias de :name',
            ],
            'share' => [
                'add' => 'Compartió :name con :other',
                'remove' => 'Dejó de compartir :name con :other',
            ],
            'reader' => [
                'add' => 'Añadió un usuario que solo lee a :name',
                'renew' => 'Puso una contraseña nueva a un usuario que solo lee :name',
                'remove' => 'Quitó de :name un usuario que solo lee',
            ],
            'connection' => [
                'end' => 'Cerró una conexión con :name',
            ],
            'document' => [
                'add' => 'Añadió un documento a :table en :name',
                'change' => 'Cambió un documento de :table en :name',
                'remove' => 'Eliminó un documento de :table en :name',
            ],
            'collection' => [
                'add' => 'Añadió la colección :table a :name',
                'remove' => 'Eliminó la colección :table de :name',
            ],
            'key' => [
                'add' => 'Añadió la clave :table a :name',
                'change' => 'Cambió la clave :table en :name',
                'remove' => 'Eliminó :table en :name',
            ],
        ],
    ],
];
