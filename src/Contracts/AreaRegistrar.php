<?php

namespace LinkAdmin\AddonEngine\Contracts;

use LinkAdmin\AddonEngine\Engine\HostContracts;

/**
 * 端注册器 —— 宿主提供的「把插件声明的端写进端注册表」的入口。⚠️ 引擎包零 `App\` 引用是硬约束 → 只能通过宿主契约写进去。
 *
 * @see HostContracts::areaRegistrar()
 */
interface AreaRegistrar
{
    /**
     * ⚠️ `$attrs['domain']` 决定规则落哪张规则表（`admin` → `sys_admin_rule`，`user` → `sys_user_rule`）；`$attrs['guard']` = 规则名首段。
     *
     * @param  array<string, mixed>  $attrs
     */
    public function registerArea(string $area, array $attrs): void;
}
