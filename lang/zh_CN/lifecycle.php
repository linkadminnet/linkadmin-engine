<?php

/**
 * 引擎 —— 抛给宿主的文案（安装 / 卸载 / 升级失败原因、依赖状态、资源发布结果）。
 * ⚠️ 靠「别名 + 全角左括号」把别名换成插件展示名；改成半角会让替换静默失效。
 */
return [
    // ── 安装 · 市场 ──
    'Plugin :label did not return a version number from the remote server' => '插件「:label」远端未返回版本号',
    'Failed to query the marketplace addon info: :msg' => '查询市场插件信息失败：:msg',
    'Plugin :label is not found on the marketplace (not signed in / no permission / not published)' => '市场里查不到插件「:label」（未登录市场账号 / 没有权限 / 未上架）',
    'Plugin :label@:version is not compatible with the current system: :reasons' => '插件「:label」@:version 与当前系统不兼容：:reasons',
    'Plugin :label@:version did not return a package link from the remote server' => '插件「:label」@:version 远端未返回包链接',

    // ── 安装 · 本地 ZIP ──
    'ZIP file does not exist: :path' => 'ZIP 文件不存在: :path',
    'addon.json inside the ZIP is missing name/version' => 'ZIP 内 addon.json 缺 name/version',
    'Plugin package addon.json validation failed: :message' => '插件包 addon.json 校验失败: :message',
    'Cannot copy the ZIP to staging: :source → :target' => '无法把 ZIP 拷到 staging: :source → :target',
    'Plugin :name@:version is not compatible with the current system: :reasons' => '插件 :name@:version 与当前系统不兼容: :reasons',
    'Plugin directory does not exist: addons/:name' => '插件目录不存在：addons/:name',

    // ── 依赖 · 启用收尾 ──
    'Dependencies are not ready, the plugin has not been enabled yet' => '依赖未就绪，插件暂未启用',
    'Required capabilities are not ready, the plugin has not been enabled yet' => '所需能力未就绪，插件暂未启用',
    'Plugin was installed but enabling it failed: :message' => '插件已安装，但启用失败: :message',
    'Failed to parse the rules file of the plugin addon.json: :msg' => '插件 addon.json 的规则文件解析失败：:msg',
    'Failed to parse the requires section of the plugin package addon.json: :msg' => '插件包 addon.json 的 requires 段解析失败：:msg',
    'Plugin dependency cycle detected: :chain' => '插件依赖循环：:chain',
    'Plugin :label（version constraint cannot be parsed: :reason）' => ':label（版本约束无法解析：:reason）',
    'Plugin :label（cannot read the version, addons/:name/addon.json is missing）' => ':label（读不到版本，addons/:name/addon.json 缺失）',
    'Plugin :label（version not satisfied: requires :constraint, current :version）' => ':label（版本不满足：要求 :constraint，当前 :version）',

    // ── 升级 ──
    'Plugin :label is not installed' => '插件「:label」未安装',
    'Plugin :label has no version number (addon.json parsing failed)' => '插件「:label」缺版本号（addon.json 解析失败）',
    'Target version :toVersion is not higher than the current version :current' => '目标版本 :toVersion 不高于当前版本 :current',
    'Upgrade target :label@:version is not compatible with the current system: :reasons' => '升级目标「:label」@:version 与当前系统不兼容：:reasons',
    'Upgrade target :label@:version cannot be upgraded from the installed version :current (requires :constraint)' => '升级目标「:label」@:version 不能从当前已装版本 :current 升级上来（要求 :constraint）',
    'Upgrade package addon.json parsing failed: :message' => '升级包 addon.json 解析失败: :message',
    'Upgrade package addon.json does not match the expectation (expected :name@:version)' => '升级包 addon.json 与期望不符（期望 :name@:version）',
    'addon.json not found in the upgrade package' => '升级包内找不到 addon.json',
    'Upgrade target :label@:version is missing required plugins: :dependencies' => '升级目标「:label」@:version 缺少依赖插件：:dependencies',
    'Upgrade target :label@:version is missing required capabilities: :capabilities' => '升级目标「:label」@:version 缺少所需能力：:capabilities',
    'Upgrade package validation failed: :message' => '升级包校验失败: :message',
    'Backup failed: :source → :target' => '备份失败: :source → :target',
    'Upgrade failed to apply: :message' => '升级落地失败: :message',
    'addon.json validation failed after the upgrade: :message' => '升级后 addon.json 校验失败: :message',
    'The remote server did not pass the package validation: :name@:version' => '远端未通过包校验：:name@:version',
    'The remote server rejected the upgrade package :name@:version' => '远端拒绝升级包 :name@:version',
    'Migration failed (the files are already in place, please fix them manually): :message' => '迁移失败（文件已落地，请手动修复）: :message',

    // ── 卸载 ──
    'addon:uninstall CLI exit code :code' => 'addon:uninstall CLI 退出码 :code',
    'addon:uninstall failed: :message' => 'addon:uninstall 失败: :message',
    'Uninstall failed: :message' => '卸载失败: :message',

    // ── 包校验 · 解压 · 落地 ──
    'addon.json not found in the plugin package' => '插件包内找不到 addon.json',
    'addon.json validation failed: :message' => 'addon.json 校验失败: :message',
    'Plugin package addon.json does not match the expectation (expected :name@:version, actually read :actualName@:actualVersion）' => '插件包 addon.json 与期望不符（期望 :name@:version，实读 :actualName@:actualVersion）',
    'addon:install CLI exit code :code' => 'addon:install CLI 退出码 :code',
    'addon:install failed (the directory is kept, try enable to troubleshoot): :message' => 'addon:install 失败(目录已保留,可尝试 enable 排查): :message',
    'Cannot open the ZIP: :path' => '无法打开 ZIP: :path',
    'addon.json not found in the ZIP' => 'ZIP 内找不到 addon.json',
    'Cannot read addon.json' => 'addon.json 读取失败',
    'addon.json is not valid JSON' => 'addon.json 不是合法 JSON',
    'ZIP contains an illegal path: :path' => 'ZIP 含非法路径: :path',
    'ZIP extraction path is out of bounds: :path' => 'ZIP 解压路径越界: :path',
    'Cannot read the ZIP entry: :path' => 'ZIP 读取失败: :path',
    'Cannot write the ZIP entry: :path' => 'ZIP 写入失败: :path',
    'Plugin :label already exists, please uninstall it before installing' => '插件 :label 已存在，请先卸载再装',
    'System plugin :label cannot be installed (it is part of the framework)' => '系统插件「:label」不支持安装（它是框架的一部分）',

    // ── 下载 ──
    'Download failed: cannot create the directory :path' => '下载失败: 无法创建目录 :path',
    'Download failed (:url): :message' => '下载失败 (:url): :message',
    'Download failed (:url): HTTP :status' => '下载失败 (:url): HTTP :status',
    'Download failed: cannot write :path' => '下载失败: 无法写入 :path',
    'Download failed: the plugin package integrity check did not pass (expected sha256=:expected, actual=:actual)' => '下载失败: 插件包完整性校验不通过（期望 sha256=:expected，实际=:actual)',
    'Download failed: the remote server did not provide a sha256 checksum; refusing to install an unverifiable plugin package' => '下载失败: 市场未提供 sha256 校验值，拒绝安装无法校验的插件包',
    'Cannot be read' => '读取失败',
    'Cannot create the directory: :path' => '无法创建目录: :path',

    // ── 资源发布 ──
    'addons/:name has no public/ directory, asset publishing skipped' => 'addons/:name 没有 public/ 目录,跳过资源发布',
    'public/addons/:name is a symlink, the assets are already visible, publishing skipped' => 'public/addons/:name 已是软链,资源已直接可见,跳过发布',
    'Cannot create the directory public/addons/:name' => '无法创建 public/addons/:name 目录',
    'Files published to public/addons/:name: :copied:details' => '已发布 :copied 个文件 → public/addons/:name:details',
    ' (skipped existing files: :count)' => '（跳过 :count 个已存在）',
    'Files failed to publish (:count): :files' => ':count 个文件发布失败: :files',
    'addons/:name has no public/ directory, asset linking skipped' => 'addons/:name 没有 public/ 目录,跳过资源外链',
    'public/addons/:name is already a symlink, the assets are already visible' => 'public/addons/:name 已是软链,资源已直接可见',
    'Cannot create the directory public/addons/' => '无法创建 public/addons/ 目录',
    'Cannot create the symlink public/addons/:name -> :target' => '无法创建软链 public/addons/:name -> :target',
    'Cannot clean the published directory public/addons/:name, it was not replaced with a symlink' => '无法清理已发布目录 public/addons/:name,未改为软链',
    'Cannot switch the symlink to public/addons/:name' => '无法切换软链到 public/addons/:name',
    'public/addons/:name is now linked to addons/:name/public (relative symlink)' => 'public/addons/:name 已外链到 addons/:name/public（相对软链）',

    // ── 依赖状态 ──
    'Version constraint cannot be parsed: :reason' => '版本约束无法解析：:reason',
    'Version not satisfied: requires :constraint, current :version' => '版本不满足：要求 :constraint，当前 :version',
    'Dependency name :name is invalid (only letters / digits / - _ . / are allowed)' => "依赖名 ':name' 非法（只允许字母 / 数字 / `-` `_` `.` `/`）",
    'Please upgrade the plugin :name first' => '请先升级插件 :name',
    'Plugin :label（not installed）' => ':label（未安装）',
    'Plugin :label（not enabled）' => ':label（未启用）',
    'Plugin :label（:reason）' => ':label（:reason）',
    'Plugin :label（not satisfied）' => ':label（未满足）',
    'Plugin :label（does not exist）' => ':label（不存在）',

    // ── 能力依赖 ──
    'Capability :label（not provided by any enabled plugin）' => '能力「:label」（没有已启用的插件提供）',
    'Capability :label（version constraint cannot be parsed: :reason）' => '能力「:label」（版本约束无法解析：:reason）',
    'Capability :label（version not satisfied: requires :constraint, current :version）' => '能力「:label」（版本不满足：要求 :constraint，当前 :version）',
    'Capability name :name is invalid (only letters / digits / - _ . are allowed)' => "能力名 ':name' 非法（只允许字母 / 数字 / `-` `_` `.`）",

    // ── 互斥组 ──
    'Cannot enable plugin :addon: a plugin of the same kind (:conflict) is already enabled (only one plugin of the same kind can be enabled, please disable it first)' => '无法启用插件「:addon」：同类插件「:conflict」已启用（同类只能启用一个，请先停用它）',

    // ── 兼容性 ──
    'Requires system version :required, the current version is :current' => '要求系统版本 :required，当前版本 :current',
    'Requires PHP :required, the current PHP version is :current' => '要求 PHP :required，当前 PHP :current',
    'Requires Laravel :required, the current Laravel version is :current' => '要求 Laravel :required，当前 Laravel :current',
    'Plugin :label is currently enabled; disable it first before installing a local package' => '插件「:label」当前处于启用状态：请先停用，再安装本地包',
    'Plugin package path does not exist: :path' => '插件包路径不存在：:path',
    'Plugin package path is empty' => '插件包路径为空',
    'Plugin :name is not a public plugin and cannot be installed' => '插件「:name」不是公开插件，无法安装',
    'Plugin :name is a paid plugin; provide a market account or API key' => '插件「:name」是付费插件，请提供市场账号或 API Key',
    'You do not have permission to download plugin :name' => '您没有插件「:name」的下载权限',
    'The version of plugin :name is not within your authorized range' => '插件「:name」的该版本不在您的授权范围内',
    'Plugin :name is not compatible with the current system version' => '插件「:name」与当前系统版本不兼容',
    'Plugin :name cannot be upgraded from the currently installed version' => '插件「:name」不能从当前已装版本升级上来',
    'The package integrity check for plugin :name failed (hash mismatch)' => '插件「:name」的包完整性校验不通过（哈希不一致）',
    'The version of plugin :name has no registered package hash and cannot be verified' => '插件「:name」的该版本未登记包哈希，无法校验',
    'Plugin :name has no released version' => '插件「:name」没有已发布的版本',
    'This installation channel requires a marketplace account or API key (password-free installs are only available for the installation wizard)' => '该安装渠道需要市场账号或 API Key 才能安装插件「:name」（免密安装仅保留给安装向导）',
    'The marketplace service is unreachable, so the package could not be validated: :name@:version' => '插件市场服务不可达，无法完成包校验：:name@:version（包本身未被判定为不合规，市场恢复后可重试）',
    'Sign in to the marketplace first (password-free package download is only available for the installation wizard)' => '请先登录插件市场（免密取包仅安装向导可用；命令行装 / 升级插件必须带 API Key）',
    'The package integrity credential is missing (cannot be verified) — refusing to install' => '缺少包完整性凭据（无法校验）—— 拒绝安装',
];
