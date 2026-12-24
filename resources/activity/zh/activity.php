<?php

return [
    'server' => [
        'databases' => [
            'row' => [
                'add' => '向 :name 的 :table 添加了一行',
                'change' => '更改了 :name 的 :table 中的一行',
                'remove' => '删除了 :name 的 :table 中的一行',
                'undo' => '已恢复 :name 中 :table 的一行',
            ],
            'sql' => '在 :name 上运行了 SQL：:what',
            'download' => '下载了 :file',
            'open' => '在 phpMyAdmin 中打开了 :name',
            'import' => [
                'done' => '已将 :file 导入 :name',
                'failed' => '将 :file 导入 :name 失败',
                'stopped' => '停止了将 :file 导入 :name',
            ],
            'export' => [
                'done' => '已将 :name 导出到 :file',
                'failed' => '导出 :name 失败',
                'stopped' => '停止了导出 :name',
            ],
            'copy' => [
                'done' => '已将 :name 复制到 :file',
                'failed' => '将 :name 复制到 :file 失败',
                'stopped' => '停止了将 :name 复制到 :file',
            ],
            'empty' => [
                'done' => '清空了数据库 :name',
                'failed' => '清空数据库 :name 失败',
                'stopped' => '停止了清空数据库 :name',
            ],
        ],
    ],
];
