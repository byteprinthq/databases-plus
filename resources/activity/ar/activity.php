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
                'remove' => 'حذف نسخة من :name ‏(:file)',
                'done' => 'نسخ :name إلى :file',
                'failed' => 'تعذّر نسخ :name إلى :file',
                'stopped' => 'أوقف نسخ :name إلى :file',
            ],
            'empty' => [
                'done' => 'أفرغ قاعدة البيانات :name',
                'failed' => 'تعذّر إفراغ قاعدة البيانات :name',
                'stopped' => 'أوقف إفراغ قاعدة البيانات :name',
            ],
            'pipeline' => 'نفّذ خط معالجة على :table في :name',
            'make' => 'أنشأ قاعدة البيانات :name (:kind)',
            'renew' => 'عيّن كلمة مرور جديدة لـ :name',
            'gone' => 'حذف قاعدة البيانات :name',
            'save' => [
                'done' => 'أنشأ نسخة من :name',
                'failed' => 'تعذّر إنشاء نسخة من :name',
                'stopped' => 'أوقف إنشاء نسخة من :name',
            ],
            'back' => [
                'done' => 'استعاد نسخة من :name',
                'failed' => 'تعذّرت استعادة نسخة من :name',
                'stopped' => 'أوقف استعادة نسخة من :name',
            ],
            'fetch' => [
                'done' => 'جلب :file إلى :name',
                'failed' => 'تعذّر جلب :file إلى :name',
                'stopped' => 'أوقف جلب :file إلى :name',
            ],
            'plan' => [
                'set' => 'ضبط خطة لنسخ :name',
                'end' => 'أنهى خطة نسخ :name',
            ],
            'share' => [
                'add' => 'شارك :name مع :other',
                'remove' => 'أنهى مشاركة :name مع :other',
            ],
            'reader' => [
                'add' => 'أضاف مستخدمًا للقراءة فقط إلى :name',
                'renew' => 'عيّن كلمة مرور جديدة لمستخدم للقراءة فقط في :name',
                'remove' => 'أزال مستخدمًا للقراءة فقط من :name',
            ],
            'connection' => [
                'end' => 'أغلق اتصالًا بـ :name',
            ],
            'document' => [
                'add' => 'أضاف مستندًا إلى :table في :name',
                'change' => 'غيّر مستندًا من :table في :name',
                'remove' => 'حذف مستندًا من :table في :name',
            ],
            'collection' => [
                'add' => 'أضاف المجموعة :table إلى :name',
                'remove' => 'حذف المجموعة :table من :name',
            ],
            'key' => [
                'add' => 'أضاف المفتاح :table إلى :name',
                'change' => 'غيّر المفتاح :table في :name',
                'remove' => 'حذف :table في :name',
            ],
        ],
    ],
];
