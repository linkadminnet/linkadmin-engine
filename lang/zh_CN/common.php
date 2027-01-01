<?php

/**
 * 引擎 —— 跨命令共用的助手文案（InteractsWithAddon / RunsComposerSubprocess）的文案。
 * ⚠️ **占位符用 Laravel 约定 `:name`**（小写，与传入数组的键一致）—— key 与译文的**占位符集合必须完全一致**。
 */
return [
    // ── InteractsWithAddon ──
    'plugin.php failed to load: :message' => 'plugin.php 加载失败：:message',
    'Cannot :verb plugin [:label]: the following plugins depend on the capability it provides: :names (please :verb them first; add --force to :verb anyway)' => '无法:verb插件「:label」：以下插件依赖它提供的能力：:names（请先:verb它们；确需强制:verb请加 --force）',
    'Cannot :verb plugin [:label]: the following plugins depend on it: :names (please :verb them first; add --force to :verb anyway)' => '无法:verb插件「:label」：以下插件依赖它：:names（请先:verb它们；确需强制:verb请加 --force）',
    'disable' => '停用',
    'uninstall' => '卸载',
    'synced :menus menu entries + :permissions permission rules' => '已同步 :menus 个菜单条目 + :permissions 条权限规则',
    'synced :menus menu entries + :permissions permission rules + :roles builtin roles' => '已同步 :menus 个菜单条目 + :permissions 条权限规则 + :roles 个内置角色',
    'synced :menus menu entries + :permissions permission rules + :roles builtin roles + :groups builtin groups' => '已同步 :menus 个菜单条目 + :permissions 条权限规则 + :roles 个内置角色 + :groups 个内置用户组',
    'Rule sync failed: :message' => '规则同步失败：:message',
    'assets: :message' => 'assets: :message',
    'assets publish failed: :message' => '资源发布失败：:message',
    'seeded :count config item(s) into sys_addon_config' => '已向 sys_addon_config 播种 :count 条配置项',
    'Config seeding failed: :message' => '配置播种失败：:message',
    ':event event dispatch failed: :message' => ':event 事件派发失败：:message',
    'optimize:clear failed (exit code :exit)' => 'optimize:clear 失败（退出码 :exit）',
    'optimize:clear failed: :message' => 'optimize:clear 失败：:message',

    // ── AddonRbacSyncCommand ──
    'Rule sync is unavailable: the host does not provide a rule registrar.' => '规则同步不可用：宿主没有提供规则注册器。',
    '- :addon: no rules file (rbac.php), skipped' => '- :addon：没有规则文件（rbac.php），跳过',
    '- :addon: rbac.php declares nothing, skipped' => '- :addon：rbac.php 里没有声明任何规则，跳过',
    '- :addon: also declares :roles builtin roles + :groups builtin groups — add --roles to sync them too' => '- :addon：还声明了 :roles 个内置角色 + :groups 个内置用户组 —— 加 --roles 一起同步',
    '- :addon: would sync :menus menu entries + :permissions permission rules' => '- :addon：将同步 :menus 个菜单条目 + :permissions 条权限规则',
    '  + would sync :roles builtin roles + :groups builtin groups' => '  + 将同步 :roles 个内置角色 + :groups 个内置用户组',
    '✓ :addon: rules — written :written, unchanged :unchanged, skipped :skipped, failed :failed' => '✓ :addon：规则 —— 写入 :written 条，未变 :unchanged 条，跳过 :skipped 条，失败 :failed 条',
    '  · builtin roles — written :written, unchanged :unchanged, skipped :skipped, failed :failed' => '  · 内置角色 —— 写入 :written 条，未变 :unchanged 条，跳过 :skipped 条，失败 :failed 条',
    '  · builtin groups — written :written, unchanged :unchanged, skipped :skipped, failed :failed' => '  · 内置用户组 —— 写入 :written 条，未变 :unchanged 条，跳过 :skipped 条，失败 :failed 条',
    'Some items failed — check the [admin-menu] warnings in storage/logs/' => '有项目失败 —— 看 storage/logs/ 下的 [admin-menu] 警告',
    '✗ :addon: :message' => '✗ :addon：:message',
    '  prune: disabled :disabled, deleted :deleted, orphan reattached :fixed, kept :kept' => '  清理：停用 :disabled 条，删除 :deleted 条，孤儿重挂 :fixed 条，保留 :kept 条',
    '✗ :addon: prune failed: :message' => '✗ :addon：清理失败：:message',
    'dry-run: nothing was written' => 'dry-run：本次没有写库',

    // ── RunsComposerSubprocess ──
    'Cannot read composer.json: :path' => '无法读取 composer.json：:path',
    ':path is invalid, or the string field name is missing' => ':path 无效，或缺少字符串字段 name',
    'The name field [:name] in composer.json is not a valid packagist package name' => 'composer.json 的 name 字段「:name」不是合法的 packagist 包名',
    'Cannot find the composer executable (set the COMPOSER_BIN_PATH environment variable, or install composer into PATH)' => '找不到 composer 可执行文件（请设置 COMPOSER_BIN_PATH 环境变量，或把 composer 装到 PATH 里）',
    'Cannot find the composer executable — the stale require entries in the root composer.json cannot be removed: :packages' => '找不到 composer 可执行文件 —— 根 composer.json 里的残留 require 条目清不掉：:packages',
    'Removing require entries that point to missing addons: :packages' => '移除指向已不存在 addon 的 require: :packages',
    'Failed to remove the stale require entries (exit code :exit) — the root composer.json may still contain packages that cannot be resolved' => '摘除残留 require 失败（退出码 :exit）—— 根 composer.json 里可能还留着解析不了的包',
];
