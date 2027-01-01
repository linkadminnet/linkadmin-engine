<?php

/**
 * 引擎 —— 构建与链接命令（build / link）的文案（英文站）。
 * ⚠️ **恒等包**：value 与 key 完全相同 —— 兼作「key 登记表」。
 */
return [
    // ── addon:build ──
    'Addon [:name] not found at :path' => 'Addon [:name] not found at :path',
    'Addon [:name] addon.json missing or invalid' => 'Addon [:name] addon.json missing or invalid',
    'Addon [:name] has no `frontend` block in addon.json — skipping build.' => 'Addon [:name] has no `frontend` block in addon.json — skipping build.',
    'Addon [:name] declares frontend but frontend/ is missing' => 'Addon [:name] declares frontend but frontend/ is missing',
    '--channel must be one or more of: admin, web' => '--channel must be one or more of: admin, web',
    'Addon [:name] frontend/ has no admin/ or web/ subproject with package.json' => 'Addon [:name] frontend/ has no admin/ or web/ subproject with package.json',
    'Each subproject must have its own package.json (separate npm package).' => 'Each subproject must have its own package.json (separate npm package).',
    '→ npm install in :path (:side)' => '→ npm install in :path (:side)',
    '→ watching (dev mode): npm run dev in :path (:side)' => '→ watching (dev mode): npm run dev in :path (:side)',
    '→ npm run build in :path (:package)' => '→ npm run build in :path (:package)',
    'Build succeeded but [:side] index.html not found at :path' => 'Build succeeded but [:side] index.html not found at :path',
    '✓ :side: :path' => '✓ :side: :path',
    'Build complete.' => 'Build complete.',
    '  ↳ dev-sync failed (cannot write :path)' => '  ↳ dev-sync failed (cannot write :path)',
    '  ↳ dev-synced: :src → :dst' => '  ↳ dev-synced: :src → :dst',
    // ── addon:link ──
    'Addon name and --all cannot be used together.' => 'Addon name and --all cannot be used together.',
    'Status' => 'Status',
    'Description' => 'Description',
    'No addons found under the addons/ directory' => 'No addons found under the addons/ directory',
    'public/addons/:name already exists as a real directory (publish snapshot) — not replaced automatically; add --force to confirm.' => 'public/addons/:name already exists as a real directory (publish snapshot) — not replaced automatically; add --force to confirm.',
    'No public/ directory' => 'No public/ directory',
    'A real directory already exists (add --force to replace it)' => 'A real directory already exists (add --force to replace it)',
    'Please specify an addon name, or use --all to link all addons.' => 'Please specify an addon name, or use --all to link all addons.',
    '  Example: php artisan addon:link ai' => '  Example: php artisan addon:link ai',
    '      php artisan addon:link --all --force' => '      php artisan addon:link --all --force',
    '      php artisan addon:link --all' => '      php artisan addon:link --all',
];
