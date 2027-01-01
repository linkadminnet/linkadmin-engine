<?php

/**
 * 引擎 —— 跨命令共用的助手文案（InteractsWithAddon / RunsComposerSubprocess）的文案（英文站）。
 * ⚠️ **恒等包**：value 与 key 完全相同 —— 兼作「key 登记表」。
 */
return [
    // ── InteractsWithAddon ──
    'plugin.php failed to load: :message' => 'plugin.php failed to load: :message',
    'Cannot :verb plugin [:label]: the following plugins depend on the capability it provides: :names (please :verb them first; add --force to :verb anyway)' => 'Cannot :verb plugin [:label]: the following plugins depend on the capability it provides: :names (please :verb them first; add --force to :verb anyway)',
    'Cannot :verb plugin [:label]: the following plugins depend on it: :names (please :verb them first; add --force to :verb anyway)' => 'Cannot :verb plugin [:label]: the following plugins depend on it: :names (please :verb them first; add --force to :verb anyway)',
    'disable' => 'disable',
    'uninstall' => 'uninstall',
    'synced :menus menu entries + :permissions permission rules' => 'synced :menus menu entries + :permissions permission rules',
    'synced :menus menu entries + :permissions permission rules + :roles builtin roles' => 'synced :menus menu entries + :permissions permission rules + :roles builtin roles',
    'synced :menus menu entries + :permissions permission rules + :roles builtin roles + :groups builtin groups' => 'synced :menus menu entries + :permissions permission rules + :roles builtin roles + :groups builtin groups',
    'Rule sync failed: :message' => 'Rule sync failed: :message',
    'assets: :message' => 'assets: :message',
    'assets publish failed: :message' => 'assets publish failed: :message',
    'seeded :count config item(s) into sys_addon_config' => 'seeded :count config item(s) into sys_addon_config',
    'Config seeding failed: :message' => 'Config seeding failed: :message',
    ':event event dispatch failed: :message' => ':event event dispatch failed: :message',
    'optimize:clear failed (exit code :exit)' => 'optimize:clear failed (exit code :exit)',
    'optimize:clear failed: :message' => 'optimize:clear failed: :message',

    // ── AddonRbacSyncCommand ──
    'Rule sync is unavailable: the host does not provide a rule registrar.' => 'Rule sync is unavailable: the host does not provide a rule registrar.',
    '- :addon: no rules file (rbac.php), skipped' => '- :addon: no rules file (rbac.php), skipped',
    '- :addon: rbac.php declares nothing, skipped' => '- :addon: rbac.php declares nothing, skipped',
    '- :addon: also declares :roles builtin roles + :groups builtin groups — add --roles to sync them too' => '- :addon: also declares :roles builtin roles + :groups builtin groups — add --roles to sync them too',
    '- :addon: would sync :menus menu entries + :permissions permission rules' => '- :addon: would sync :menus menu entries + :permissions permission rules',
    '  + would sync :roles builtin roles + :groups builtin groups' => '  + would sync :roles builtin roles + :groups builtin groups',
    '✓ :addon: rules — written :written, unchanged :unchanged, skipped :skipped, failed :failed' => '✓ :addon: rules — written :written, unchanged :unchanged, skipped :skipped, failed :failed',
    '  · builtin roles — written :written, unchanged :unchanged, skipped :skipped, failed :failed' => '  · builtin roles — written :written, unchanged :unchanged, skipped :skipped, failed :failed',
    '  · builtin groups — written :written, unchanged :unchanged, skipped :skipped, failed :failed' => '  · builtin groups — written :written, unchanged :unchanged, skipped :skipped, failed :failed',
    'Some items failed — check the [admin-menu] warnings in storage/logs/' => 'Some items failed — check the [admin-menu] warnings in storage/logs/',
    '✗ :addon: :message' => '✗ :addon: :message',
    '  prune: disabled :disabled, deleted :deleted, orphan reattached :fixed, kept :kept' => '  prune: disabled :disabled, deleted :deleted, orphan reattached :fixed, kept :kept',
    '✗ :addon: prune failed: :message' => '✗ :addon: prune failed: :message',
    'dry-run: nothing was written' => 'dry-run: nothing was written',

    // ── RunsComposerSubprocess ──
    'Cannot read composer.json: :path' => 'Cannot read composer.json: :path',
    ':path is invalid, or the string field name is missing' => ':path is invalid, or the string field name is missing',
    'The name field [:name] in composer.json is not a valid packagist package name' => 'The name field [:name] in composer.json is not a valid packagist package name',
    'Cannot find the composer executable (set the COMPOSER_BIN_PATH environment variable, or install composer into PATH)' => 'Cannot find the composer executable (set the COMPOSER_BIN_PATH environment variable, or install composer into PATH)',
    'Cannot find the composer executable — the stale require entries in the root composer.json cannot be removed: :packages' => 'Cannot find the composer executable — the stale require entries in the root composer.json cannot be removed: :packages',
    'Removing require entries that point to missing addons: :packages' => 'Removing require entries that point to missing addons: :packages',
    'Failed to remove the stale require entries (exit code :exit) — the root composer.json may still contain packages that cannot be resolved' => 'Failed to remove the stale require entries (exit code :exit) — the root composer.json may still contain packages that cannot be resolved',
];
