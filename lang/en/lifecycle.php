<?php

/**
 * 引擎 —— 抛给宿主的文案（安装 / 卸载 / 升级失败原因、依赖状态、资源发布结果，英文站）。
 * ⚠️ **恒等包**（value 与 key 相同）；靠「别名 + 全角左括号」把别名换成展示名 —— 改成半角会让替换静默失效。
 */
return [
    // ── 安装 · 市场 ──
    'Plugin :label did not return a version number from the remote server' => 'Plugin :label did not return a version number from the remote server',
    'Failed to query the marketplace addon info: :msg' => 'Failed to query the marketplace addon info: :msg',
    'Plugin :label is not found on the marketplace (not signed in / no permission / not published)' => 'Plugin :label is not found on the marketplace (not signed in / no permission / not published)',
    'Plugin :label@:version is not compatible with the current system: :reasons' => 'Plugin :label@:version is not compatible with the current system: :reasons',
    'Plugin :label@:version did not return a package link from the remote server' => 'Plugin :label@:version did not return a package link from the remote server',

    // ── 安装 · 本地 ZIP ──
    'ZIP file does not exist: :path' => 'ZIP file does not exist: :path',
    'addon.json inside the ZIP is missing name/version' => 'addon.json inside the ZIP is missing name/version',
    'Plugin package addon.json validation failed: :message' => 'Plugin package addon.json validation failed: :message',
    'Cannot copy the ZIP to staging: :source → :target' => 'Cannot copy the ZIP to staging: :source → :target',
    'Plugin :name@:version is not compatible with the current system: :reasons' => 'Plugin :name@:version is not compatible with the current system: :reasons',
    'Plugin directory does not exist: addons/:name' => 'Plugin directory does not exist: addons/:name',

    // ── 依赖 · 启用收尾 ──
    'Dependencies are not ready, the plugin has not been enabled yet' => 'Dependencies are not ready, the plugin has not been enabled yet',
    'Required capabilities are not ready, the plugin has not been enabled yet' => 'Required capabilities are not ready, the plugin has not been enabled yet',
    'Plugin was installed but enabling it failed: :message' => 'Plugin was installed but enabling it failed: :message',
    'Failed to parse the rules file of the plugin addon.json: :msg' => 'Failed to parse the rules file of the plugin addon.json: :msg',
    'Failed to parse the requires section of the plugin package addon.json: :msg' => 'Failed to parse the requires section of the plugin package addon.json: :msg',
    'Plugin dependency cycle detected: :chain' => 'Plugin dependency cycle detected: :chain',
    'Plugin :label（version constraint cannot be parsed: :reason）' => 'Plugin :label（version constraint cannot be parsed: :reason）',
    'Plugin :label（cannot read the version, addons/:name/addon.json is missing）' => 'Plugin :label（cannot read the version, addons/:name/addon.json is missing）',
    'Plugin :label（version not satisfied: requires :constraint, current :version）' => 'Plugin :label（version not satisfied: requires :constraint, current :version）',

    // ── 升级 ──
    'Plugin :label is not installed' => 'Plugin :label is not installed',
    'Plugin :label has no version number (addon.json parsing failed)' => 'Plugin :label has no version number (addon.json parsing failed)',
    'Target version :toVersion is not higher than the current version :current' => 'Target version :toVersion is not higher than the current version :current',
    'Upgrade target :label@:version is not compatible with the current system: :reasons' => 'Upgrade target :label@:version is not compatible with the current system: :reasons',
    'Upgrade target :label@:version cannot be upgraded from the installed version :current (requires :constraint)' => 'Upgrade target :label@:version cannot be upgraded from the installed version :current (requires :constraint)',
    'Upgrade package addon.json parsing failed: :message' => 'Upgrade package addon.json parsing failed: :message',
    'Upgrade package addon.json does not match the expectation (expected :name@:version)' => 'Upgrade package addon.json does not match the expectation (expected :name@:version)',
    'addon.json not found in the upgrade package' => 'addon.json not found in the upgrade package',
    'Upgrade target :label@:version is missing required plugins: :dependencies' => 'Upgrade target :label@:version is missing required plugins: :dependencies',
    'Upgrade target :label@:version is missing required capabilities: :capabilities' => 'Upgrade target :label@:version is missing required capabilities: :capabilities',
    'Upgrade package validation failed: :message' => 'Upgrade package validation failed: :message',
    'Backup failed: :source → :target' => 'Backup failed: :source → :target',
    'Upgrade failed to apply: :message' => 'Upgrade failed to apply: :message',
    'addon.json validation failed after the upgrade: :message' => 'addon.json validation failed after the upgrade: :message',
    'The remote server did not pass the package validation: :name@:version' => 'The remote server did not pass the package validation: :name@:version',
    'The remote server rejected the upgrade package :name@:version' => 'The remote server rejected the upgrade package :name@:version',
    'Migration failed (the files are already in place, please fix them manually): :message' => 'Migration failed (the files are already in place, please fix them manually): :message',

    // ── 卸载 ──
    'addon:uninstall CLI exit code :code' => 'addon:uninstall CLI exit code :code',
    'addon:uninstall failed: :message' => 'addon:uninstall failed: :message',
    'Uninstall failed: :message' => 'Uninstall failed: :message',

    // ── 包校验 · 解压 · 落地 ──
    'addon.json not found in the plugin package' => 'addon.json not found in the plugin package',
    'addon.json validation failed: :message' => 'addon.json validation failed: :message',
    'Plugin package addon.json does not match the expectation (expected :name@:version, actually read :actualName@:actualVersion）' => 'Plugin package addon.json does not match the expectation (expected :name@:version, actually read :actualName@:actualVersion）',
    'addon:install CLI exit code :code' => 'addon:install CLI exit code :code',
    'addon:install failed (the directory is kept, try enable to troubleshoot): :message' => 'addon:install failed (the directory is kept, try enable to troubleshoot): :message',
    'Cannot open the ZIP: :path' => 'Cannot open the ZIP: :path',
    'addon.json not found in the ZIP' => 'addon.json not found in the ZIP',
    'Cannot read addon.json' => 'Cannot read addon.json',
    'addon.json is not valid JSON' => 'addon.json is not valid JSON',
    'ZIP contains an illegal path: :path' => 'ZIP contains an illegal path: :path',
    'ZIP extraction path is out of bounds: :path' => 'ZIP extraction path is out of bounds: :path',
    'Cannot read the ZIP entry: :path' => 'Cannot read the ZIP entry: :path',
    'Cannot write the ZIP entry: :path' => 'Cannot write the ZIP entry: :path',
    'Plugin :label already exists, please uninstall it before installing' => 'Plugin :label already exists, please uninstall it before installing',
    'System plugin :label cannot be installed (it is part of the framework)' => 'System plugin :label cannot be installed (it is part of the framework)',

    // ── 下载 ──
    'Download failed: cannot create the directory :path' => 'Download failed: cannot create the directory :path',
    'Download failed (:url): :message' => 'Download failed (:url): :message',
    'Download failed (:url): HTTP :status' => 'Download failed (:url): HTTP :status',
    'Download failed: cannot write :path' => 'Download failed: cannot write :path',
    'Download failed: the plugin package integrity check did not pass (expected sha256=:expected, actual=:actual)' => 'Download failed: the plugin package integrity check did not pass (expected sha256=:expected, actual=:actual)',
    'Download failed: the remote server did not provide a sha256 checksum; refusing to install an unverifiable plugin package' => 'Download failed: the remote server did not provide a sha256 checksum; refusing to install an unverifiable plugin package',
    'Cannot be read' => 'Cannot be read',
    'Cannot create the directory: :path' => 'Cannot create the directory: :path',

    // ── 资源发布 ──
    'addons/:name has no public/ directory, asset publishing skipped' => 'addons/:name has no public/ directory, asset publishing skipped',
    'public/addons/:name is a symlink, the assets are already visible, publishing skipped' => 'public/addons/:name is a symlink, the assets are already visible, publishing skipped',
    'Cannot create the directory public/addons/:name' => 'Cannot create the directory public/addons/:name',
    'Files published to public/addons/:name: :copied:details' => 'Files published to public/addons/:name: :copied:details',
    ' (skipped existing files: :count)' => ' (skipped existing files: :count)',
    'Files failed to publish (:count): :files' => 'Files failed to publish (:count): :files',
    'addons/:name has no public/ directory, asset linking skipped' => 'addons/:name has no public/ directory, asset linking skipped',
    'public/addons/:name is already a symlink, the assets are already visible' => 'public/addons/:name is already a symlink, the assets are already visible',
    'Cannot create the directory public/addons/' => 'Cannot create the directory public/addons/',
    'Cannot create the symlink public/addons/:name -> :target' => 'Cannot create the symlink public/addons/:name -> :target',
    'Cannot clean the published directory public/addons/:name, it was not replaced with a symlink' => 'Cannot clean the published directory public/addons/:name, it was not replaced with a symlink',
    'Cannot switch the symlink to public/addons/:name' => 'Cannot switch the symlink to public/addons/:name',
    'public/addons/:name is now linked to addons/:name/public (relative symlink)' => 'public/addons/:name is now linked to addons/:name/public (relative symlink)',

    // ── 依赖状态 ──
    'Version constraint cannot be parsed: :reason' => 'Version constraint cannot be parsed: :reason',
    'Version not satisfied: requires :constraint, current :version' => 'Version not satisfied: requires :constraint, current :version',
    'Dependency name :name is invalid (only letters / digits / - _ . / are allowed)' => 'Dependency name :name is invalid (only letters / digits / - _ . / are allowed)',
    'Please upgrade the plugin :name first' => 'Please upgrade the plugin :name first',
    'Plugin :label（not installed）' => 'Plugin :label（not installed）',
    'Plugin :label（not enabled）' => 'Plugin :label（not enabled）',
    'Plugin :label（:reason）' => 'Plugin :label（:reason）',
    'Plugin :label（not satisfied）' => 'Plugin :label（not satisfied）',
    'Plugin :label（does not exist）' => 'Plugin :label（does not exist）',

    // ── 能力依赖 ──
    'Capability :label（not provided by any enabled plugin）' => 'Capability :label（not provided by any enabled plugin）',
    'Capability :label（version constraint cannot be parsed: :reason）' => 'Capability :label（version constraint cannot be parsed: :reason）',
    'Capability :label（version not satisfied: requires :constraint, current :version）' => 'Capability :label（version not satisfied: requires :constraint, current :version）',
    'Capability name :name is invalid (only letters / digits / - _ . are allowed)' => 'Capability name :name is invalid (only letters / digits / - _ . are allowed)',

    // ── 互斥组 ──
    'Cannot enable plugin :addon: a plugin of the same kind (:conflict) is already enabled (only one plugin of the same kind can be enabled, please disable it first)' => 'Cannot enable plugin :addon: a plugin of the same kind (:conflict) is already enabled (only one plugin of the same kind can be enabled, please disable it first)',

    // ── 兼容性 ──
    'Requires system version :required, the current version is :current' => 'Requires system version :required, the current version is :current',
    'Requires PHP :required, the current PHP version is :current' => 'Requires PHP :required, the current PHP version is :current',
    'Requires Laravel :required, the current Laravel version is :current' => 'Requires Laravel :required, the current Laravel version is :current',
    'Plugin :label is currently enabled; disable it first before installing a local package' => 'Plugin :label is currently enabled; disable it first before installing a local package',
    'Plugin package path does not exist: :path' => 'Plugin package path does not exist: :path',
    'Plugin package path is empty' => 'Plugin package path is empty',
    'Plugin :name is not a public plugin and cannot be installed' => 'Plugin :name is not a public plugin and cannot be installed',
    'Plugin :name is a paid plugin; provide a market account or API key' => 'Plugin :name is a paid plugin; provide a market account or API key',
    'You do not have permission to download plugin :name' => 'You do not have permission to download plugin :name',
    'The version of plugin :name is not within your authorized range' => 'The version of plugin :name is not within your authorized range',
    'Plugin :name is not compatible with the current system version' => 'Plugin :name is not compatible with the current system version',
    'Plugin :name cannot be upgraded from the currently installed version' => 'Plugin :name cannot be upgraded from the currently installed version',
    'The package integrity check for plugin :name failed (hash mismatch)' => 'The package integrity check for plugin :name failed (hash mismatch)',
    'The version of plugin :name has no registered package hash and cannot be verified' => 'The version of plugin :name has no registered package hash and cannot be verified',
    'Plugin :name has no released version' => 'Plugin :name has no released version',
    'This installation channel requires a marketplace account or API key (password-free installs are only available for the installation wizard)' => 'This installation channel requires a marketplace account or API key (password-free installs are only available for the installation wizard)',
    'The marketplace service is unreachable, so the package could not be validated: :name@:version' => 'The marketplace service is unreachable, so the package could not be validated: :name@:version',
    'Sign in to the marketplace first (password-free package download is only available for the installation wizard)' => 'Sign in to the marketplace first (password-free package download is only available for the installation wizard)',
    'The package integrity credential is missing (cannot be verified) — refusing to install' => 'The package integrity credential is missing (cannot be verified) — refusing to install',
];
