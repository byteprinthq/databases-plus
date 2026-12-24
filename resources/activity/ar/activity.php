<?php

return [
    'server' => [
        'databases' => [
            'row' => [
                'add' => 'أضاف صفًا إلى :table في :name',
                'change' => 'غيّر صفًا من :table في :name',
                'remove' => 'حذف صفًا من :table في :name',
                'undo' => 'أعاد صفًا في :table ضمن :name كما كان',
            ],
            'sql' => 'نفّذ SQL على :name: :what',
            'download' => 'نزّل :file',
            'open' => 'فتح :name في phpMyAdmin',
            'import' => [
                'done' => 'استورد :file إلى :name',
                'failed' => 'تعذّر استيراد :file إلى :name',
                'stopped' => 'أوقف استيراد :file إلى :name',
            ],
            'export' => [
                'done' => 'صدّر :name إلى :file',
                'failed' => 'تعذّر تصدير :name',
                'stopped' => 'أوقف تصدير :name',
            ],
            'copy' => [
                'done' => 'نسخ :name إلى :file',
                'failed' => 'تعذّر نسخ :name إلى :file',
                'stopped' => 'أوقف نسخ :name إلى :file',
            ],
            'empty' => [
                'done' => 'أفرغ قاعدة البيانات :name',
                'failed' => 'تعذّر إفراغ قاعدة البيانات :name',
                'stopped' => 'أوقف إفراغ قاعدة البيانات :name',
            ],
        ],
    ],
];
