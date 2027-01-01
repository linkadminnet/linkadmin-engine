<?php

namespace LinkAdmin\AddonEngine\Contracts;

/**
 * 插件规则生命周期管理器 —— 插件的菜单 / 权限规则在宿主规则体系里的增删改查。引擎只管「在生命周期的哪个节点动规则」，「怎么写」由宿主实现本接口决定。
 */
interface AddonRuleRegistrar
{
    /**
     * 同步单个插件的规则（upsert，不删）。⚠️ 角色必须在规则之后导入（`rules` 写的是规则名，要等规则落库拿到 id 才能换算）；返回值必须是实际写入行数，只报声明数 = 报成功却一行没写。
     * @param  string  $addonName  插件名（kebab-case）
     * @param  array<int, array<string, mixed>>  $rules  归一化后的规则节点
     * @param  array<int, array<string, mixed>>  $roles  插件声明的内置角色（后台侧）
     * @param  array<int, array<string, mixed>>  $groups  插件声明的内置用户组（前台侧）
     * @return array<string, array<string, int>> 写入结果：`rules` / `roles` / `groups` 三段，各段含 written / unchanged / skipped / failed
     */
    public function syncAddon(string $addonName, array $rules, array $roles = [], array $groups = []): array;

    /**
     * 清理某个插件的规则残留（孤儿 parent_id / 未声明的行）。⚠️ 引擎不知道宿主的规则树、角色引用、授权串 → 判定与写库全在宿主侧实现。
     * @param  string  $addonName  插件名（kebab-case）
     * @param  array<int, array<string, mixed>>  $rules  本次声明解析出的规则节点（判定「已声明」用）
     * @param  bool  $deleteStale  残留行真删（false = 只停用）
     * @param  bool  $dryRun  只统计不写库
     * @return array<string, int> 统计（键名由宿主给定，引擎只透传打印）
     */
    public function pruneAddon(string $addonName, array $rules, bool $deleteStale = false, bool $dryRun = false): array;

    /**
     * 删除某个插件归属的用户组（插件卸载时调用）。⚠️ 判据 = 用户组的归属列 = 插件名（与角色同口径）。
     * @param  string  $addonName  插件名（kebab-case）
     * @return int 删除行数
     */
    public function deleteAddonGroups(string $addonName): int;

    /**
     * 删除某个插件归属的角色（插件卸载时调用）。⚠️ 判据 = 角色行的归属列 = 插件名，不依赖「这次声明了哪些角色」（升级改了声明，卸载也要清旧角色）。
     * @param  string  $addonName  插件名（kebab-case）
     * @return int 删除行数
     */
    public function deleteAddonRoles(string $addonName): int;

    /** 停用插件的全部规则 + 菜单。返回受影响行数。 */
    public function disableAddon(string $addonName): int;

    /** 恢复插件的全部规则 + 菜单为启用态。返回受影响行数。 */
    public function reEnableAddon(string $addonName): int;

    /** 把插件规则从各角色的授权里摘掉（规则行保留）。返回解绑数。 */
    public function hardDeleteAddon(string $addonName): int;

    /** 真删插件的全部规则行。返回删除行数。 */
    public function deleteAddonRules(string $addonName): int;
}
