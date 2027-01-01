<?php

/**
 * 引擎 —— 构建与链接命令（build / link）的文案。
 * ⚠️ **占位符用 Laravel 约定 `:name`**（小写，与传入数组的键一致）—— key 与译文的**占位符集合必须完全一致**。
 */
return [
    // ── addon:build ──
    'Addon [:name] not found at :path' => '插件 [:name] 不存在：:path',
    'Addon [:name] addon.json missing or invalid' => '插件 [:name] 的 addon.json 缺失或无效',
    'Addon [:name] has no `frontend` block in addon.json — skipping build.' => '插件 [:name] 的 addon.json 没有 `frontend` 段 —— 跳过构建。',
    'Addon [:name] declares frontend but frontend/ is missing' => '插件 [:name] 声明了 frontend，但 frontend/ 目录缺失',
    '--channel must be one or more of: admin, web' => '--channel 必须是以下之一或多个：admin、web',
    'Addon [:name] frontend/ has no admin/ or web/ subproject with package.json' => '插件 [:name] 的 frontend/ 下没有带 package.json 的 admin/ 或 web/ 子工程',
    'Each subproject must have its own package.json (separate npm package).' => 'Each subproject must have its own package.json (独立 npm package).',
    '→ npm install in :path (:side)' => '→ 在 :path 执行 npm install（:side）',
    '→ watching (dev mode): npm run dev in :path (:side)' => '→ 监听中（dev 模式）：在 :path 执行 npm run dev（:side）',
    '→ npm run build in :path (:package)' => '→ 在 :path 执行 npm run build（:package）',
    'Build succeeded but [:side] index.html not found at :path' => '构建成功，但未在 :path 找到 [:side] 的 index.html',
    '✓ :side: :path' => '✓ :side: :path',
    'Build complete.' => '构建完成。',
    '  ↳ dev-sync failed (cannot write :path)' => '  ↳ dev-sync 失败（无法写入 :path）',
    '  ↳ dev-synced: :src → :dst' => '  ↳ dev-synced: :src → :dst',

    // ── addon:link ──
    'Addon name and --all cannot be used together.' => 'addon 名与 --all 不能同时使用。',
    'Status' => '状态',
    'Description' => '说明',
    'No addons found under the addons/ directory' => 'addons/ 目录下没有发现任何 addon。',
    'public/addons/:name already exists as a real directory (publish snapshot) — not replaced automatically; add --force to confirm.' => 'public/addons/:name 已存在实体目录（publish 快照）—— 不擅自替换，确认后加 --force。',
    'No public/ directory' => '没有 public/ 目录',
    'A real directory already exists (add --force to replace it)' => '已存在实体目录（加 --force 才替换）',
    'Please specify an addon name, or use --all to link all addons.' => '请指定 addon 名，或用 --all 链接全部 addon。',
    '  Example: php artisan addon:link ai' => '  例：php artisan addon:link ai',
    '      php artisan addon:link --all --force' => '      php artisan addon:link --all --force',
    '      php artisan addon:link --all' => '      php artisan addon:link --all',

];
