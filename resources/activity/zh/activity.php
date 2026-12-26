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
                'remove' => '删除了 :name 的副本（:file）',
                'done' => '已将 :name 复制到 :file',
                'failed' => '将 :name 复制到 :file 失败',
                'stopped' => '停止了将 :name 复制到 :file',
            ],
            'empty' => [
                'done' => '清空了数据库 :name',
                'failed' => '清空数据库 :name 失败',
                'stopped' => '停止了清空数据库 :name',
            ],
            'pipeline' => '在 :name 的 :table 上运行了聚合管道',
            'make' => '创建了数据库 :name（:kind）',
            'renew' => '为 :name 设置了新密码',
            'gone' => '删除了数据库 :name',
            'save' => [
                'done' => '创建了 :name 的副本',
                'failed' => '创建 :name 的副本失败',
                'stopped' => '停止了创建 :name 的副本',
            ],
            'back' => [
                'done' => '恢复了 :name 的副本',
                'failed' => '恢复 :name 的副本失败',
                'stopped' => '停止了恢复 :name 的副本',
            ],
            'fetch' => [
                'done' => '已将 :file 导入 :name',
                'failed' => '将 :file 导入 :name 失败',
                'stopped' => '停止了将 :file 导入 :name',
            ],
            'plan' => [
                'set' => '设置了 :name 的副本计划',
                'end' => '结束了 :name 的副本计划',
            ],
            'share' => [
                'add' => '与 :other 共享了 :name',
                'remove' => '停止与 :other 共享 :name',
            ],
            'reader' => [
                'add' => '为 :name 添加了只读用户',
                'renew' => '为 :name 的只读用户设置了新密码',
                'remove' => '移除了 :name 的只读用户',
            ],
            'connection' => [
                'end' => '断开了到 :name 的一个连接',
            ],
            'document' => [
                'add' => '向 :name 的 :table 添加了一个文档',
                'change' => '更改了 :name 的 :table 中的一个文档',
                'remove' => '删除了 :name 的 :table 中的一个文档',
            ],
            'collection' => [
                'add' => '向 :name 添加了集合 :table',
                'remove' => '删除了 :name 的集合 :table',
            ],
            'key' => [
                'add' => '向 :name 添加了键 :table',
                'change' => '更改了 :name 中的键 :table',
                'remove' => '删除了 :name 中的 :table',
            ],
        ],
    ],
];
