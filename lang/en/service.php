<?php

/**
 * 引擎 —— 服务诊断命令（ext:doctor / ext:list）的文案（英文站）。
 * ⚠️ **恒等包**：value 与 key 完全相同 —— 兼作「key 登记表」。
 */
return [
    // ── ext:doctor ──
    'The extension for service [:key] was rejected: :reason (:impl, source: :source)' => 'The extension for service [:key] was rejected: :reason (:impl, source: :source)',
    'Service [:key] was resolved before bindAll() was called, so the container instance is cached and later provide() calls may not take effect. Do not resolve services inside boot() or register().' => 'Service [:key] was resolved before bindAll() was called, so the container instance is cached and later provide() calls may not take effect. Do not resolve services inside boot() or register().',
    'Conflict: :describe → please set priority explicitly' => 'Conflict: :describe → please set priority explicitly',
    'The default implementation of service [:key] was defined more than once (the first one is kept, later ones: :later)' => 'The default implementation of service [:key] was defined more than once (the first one is kept, later ones: :later)',
    'A route name that does not exist was disabled: :id (the route may have been renamed or overridden)' => 'A route name that does not exist was disabled: :id (the route may have been renamed or overridden)',
    'A menu rule name that does not exist was disabled: :id (the menu rule is not in the database)' => 'A menu rule name that does not exist was disabled: :id (the menu rule is not in the database)',
    'A core framework menu was disabled: :id → the admin sidebar may show an empty branch' => 'A core framework menu was disabled: :id → the admin sidebar may show an empty branch',
    'A permission rule name that does not exist was revoked: :id (the rule is not in the database)' => 'A permission rule name that does not exist was revoked: :id (the rule is not in the database)',
    'Permissions were revoked by :source but no route was disabled by the same source → the matching route is still reachable (the super administrator can still enter)' => 'Permissions were revoked by :source but no route was disabled by the same source → the matching route is still reachable (the super administrator can still enter)',
    'All good: no conflicts, no broken masks, no boot-time resolution.' => 'All good: no conflicts, no broken masks, no boot-time resolution.',
    'Check finished: :errors errors, :warnings warnings' => 'Check finished: :errors errors, :warnings warnings',

    // ── ext:list ──
    'No service matches [:only].' => 'No service matches [:only].',
    'Defined services: :list' => 'Defined services: :list',
    '(none)' => '(none)',
    'Services: :services · Candidates: :candidates · Interceptors: :interceptors · Disabled: :disabled · Revoked permissions: :denied · Conflicts: :conflicts' => 'Services: :services · Candidates: :candidates · Interceptors: :interceptors · Disabled: :disabled · Revoked permissions: :denied · Conflicts: :conflicts',
    'Service' => 'Service',
    'Current provider' => 'Current provider',
    'Priority' => 'Priority',
    'Candidates' => 'Candidates',
    'Interceptors' => 'Interceptors',
    'Conflicts' => 'Conflicts',
    'Description' => 'Description',
    'Default' => 'Default',
    '(No replaceable services yet)' => '(No replaceable services yet)',
    'Disabled (nobody can access them):' => 'Disabled (nobody can access them):',
    'Revoked permissions (not even the super administrator can use them; the route is still there):' => 'Revoked permissions (not even the super administrator can use them; the route is still there):',
    'Conflicts found: :count' => 'Conflicts found: :count',
    'When priorities are equal the later registration wins and the order depends on the plugin loading order; set priority explicitly to remove the ambiguity' => 'When priorities are equal the later registration wins and the order depends on the plugin loading order; set priority explicitly to remove the ambiguity',
];
