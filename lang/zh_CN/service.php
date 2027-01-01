<?php

/**
 * 引擎 —— 服务诊断命令（ext:doctor / ext:list）的文案。
 * ⚠️ **占位符用 Laravel 约定 `:name`**（小写，与传入数组的键一致）—— key 与译文的**占位符集合必须完全一致**。
 */
return [
    // ── ext:doctor ──
    'The extension for service [:key] was rejected: :reason (:impl, source: :source)' => '服务 [:key] 的扩展被拒绝：:reason（:impl，来源：:source）',
    'Service [:key] was resolved before bindAll() was called, so the container instance is cached and later provide() calls may not take effect. Do not resolve services inside boot() or register().' => '服务 [:key] 在 bindAll() 之前就被解析过 → 容器里的实例被缓存 → 之后的 provide 可能不生效。 请勿在 boot()/register() 里 resolve 服务。',
    'Conflict: :describe → please set priority explicitly' => '冲突：:describe → 请显式设置 priority',
    'The default implementation of service [:key] was defined more than once (the first one is kept, later ones: :later)' => '服务 [:key] 的默认实现被重复定义（保留第一个，后来者：:later）',
    'A route name that does not exist was disabled: :id (the route may have been renamed or overridden)' => '关掉了一个不存在的路由名：:id（可能路由已被覆盖改名）',
    'A menu rule name that does not exist was disabled: :id (the menu rule is not in the database)' => '关掉了一个不存在的菜单规则名：:id（菜单规则不在库里）',
    'A core framework menu was disabled: :id → the admin sidebar may show an empty branch' => '关掉了框架核心菜单：:id → 后台侧栏可能出现空分支',
    'A permission rule name that does not exist was revoked: :id (the rule is not in the database)' => '收回了一个不存在的权限规则名：:id（规则不在库里）',
    'Permissions were revoked by :source but no route was disabled by the same source → the matching route is still reachable (the super administrator can still enter)' => '来源 :source 收回了权限但没有关掉路由 → 对应路由仍可访问（超管仍能进）',
    'All good: no conflicts, no broken masks, no boot-time resolution.' => '一切正常：没有冲突，没有失效遮罩，没有 boot 期解析。',
    'Check finished: :errors errors, :warnings warnings' => '检查完成：:errors 个错误 · :warnings 个警告',

    // ── ext:list ──
    'No service matches [:only].' => '没有匹配 [:only] 的服务。',
    'Defined services: :list' => '已定义的服务：:list',
    '(none)' => '（无）',
    'Services: :services · Candidates: :candidates · Interceptors: :interceptors · Disabled: :disabled · Revoked permissions: :denied · Conflicts: :conflicts' => '服务 :services 个 · 候选 :candidates 个 · 拦截 :interceptors 个 · 关掉 :disabled 条 · 收回权限 :denied 条 · 冲突 :conflicts 处',
    'Service' => '服务',
    'Current provider' => '当前提供者',
    'Priority' => '优先级',
    'Candidates' => '候选',
    'Interceptors' => '拦截',
    'Conflicts' => '冲突',
    'Description' => '说明',
    'Default' => '默认',
    '(No replaceable services yet)' => '（还没有任何可替换的服务）',
    'Disabled (nobody can access them):' => '关掉（谁也访问不到）：',
    'Revoked permissions (not even the super administrator can use them; the route is still there):' => '收回权限（超管也拿不到；路由仍在）：',
    'Conflicts found: :count' => ':count 处冲突：',
    'When priorities are equal the later registration wins and the order depends on the plugin loading order; set priority explicitly to remove the ambiguity' => '同优先级时「后注册者胜」，顺序取决于插件加载顺序；请显式设置 priority 消除歧义。',
];
