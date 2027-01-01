<?php

namespace LinkAdmin\AddonEngine\Console;

use Illuminate\Console\Command;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use LinkAdmin\AddonEngine\Engine\AddonRulesDefinition;
use LinkAdmin\AddonEngine\Engine\HostContracts;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * ⚠️ 与 `system:rbac-sync` 是一对：那条管框架的 `config/rbac.php`，这条管 `addons/<n>/rbac.php`，互不越界；规则表按身份域拆两张（`admin` 与自定义端 → `sys_admin_rule`，`web` / `api` → `sys_user_rule`），角色恒为后台侧（`sys_admin_role`）、用户组恒为前台侧（`sys_user_group`）。
 */
#[AsCommand(name: 'addon:rbac-sync')]
class AddonRbacSyncCommand extends Command
{
    protected $signature = 'addon:rbac-sync
        {--addon=* : 只同步指定插件（可重复；不给 = 全部已启用插件）}
        {--roles : 同时同步插件声明的内置角色与内置用户组（默认不同步）}
        {--prune : 清理残留（孤儿 parent_id / 未声明的规则行）}
        {--delete-stale : 残留规则真删（默认只停用；仍被角色引用的不动）}
        {--dry-run : 只报告，不写库}';

    protected $description = 'Sync addon rules / builtin roles / builtin groups from each addon rbac.php';

    public function handle(AddonManager $manager): int
    {
        $registrar = app(HostContracts::class)->ruleRegistrar();
        if ($registrar === null) {
            $this->error(__('linkadmin-engine::common.Rule sync is unavailable: the host does not provide a rule registrar.'));

            return self::FAILURE;
        }

        $targets = $this->resolveTargets($manager);
        if ($targets === null) {
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $withRoles = (bool) $this->option('roles');
        $failed = 0;

        foreach ($targets as $name) {
            $path = $manager->path($name);

            // ⚠️ 规则文件格式不对（非分区格式）→ **报错并跳过这个插件**（不中断整批同步）
            try {
                // ⚠️ 角色 / 用户组总是解析出来（哪怕没加 --roles）—— 不知道插件声明了什么，就没法告诉用户「加 --roles 就能一起同步」。
                $rules = AddonRulesDefinition::parse($path, $name);
                $roles = AddonRulesDefinition::parseRoles($path, $name);
                $groups = AddonRulesDefinition::parseGroups($path, $name);
            } catch (\Throwable $e) {
                $failed++;
                $this->error(__('linkadmin-engine::common.✗ :addon: :message', [
                    'addon' => $name,
                    'message' => $e->getMessage(),
                ]));

                continue;
            }

            if ($rules === [] && $roles === [] && $groups === []) {
                // ⚠️ 区分「没有 rbac.php」与「rbac.php 里没声明东西」—— 一律说「无规则文件」与事实不符。
                $this->line(AddonRulesDefinition::resolveFile($path) === null
                    ? __('linkadmin-engine::common.- :addon: no rules file (rbac.php), skipped', ['addon' => $name])
                    : __('linkadmin-engine::common.- :addon: rbac.php declares nothing, skipped', ['addon' => $name]));

                continue;
            }

            // ⚠️ 声明了内置角色 / 用户组却没加 --roles → **说清楚**（别让人以为「已经同步过了」）
            if (! $withRoles && ($roles !== [] || $groups !== [])) {
                $this->line(__('linkadmin-engine::common.- :addon: also declares :roles builtin roles + :groups builtin groups — add --roles to sync them too', [
                    'addon' => $name,
                    'roles' => count($roles),
                    'groups' => count($groups),
                ]));
            }

            $menus = count(array_filter($rules, fn ($r) => ! empty($r['is_menu'])));
            $permissions = count($rules) - $menus;

            if ($dryRun) {
                if ($rules !== []) {
                    $this->line(__('linkadmin-engine::common.- :addon: would sync :menus menu entries + :permissions permission rules', [
                        'addon' => $name,
                        'menus' => $menus,
                        'permissions' => $permissions,
                    ]));
                }

                if ($withRoles && ($roles !== [] || $groups !== [])) {
                    $this->line(__('linkadmin-engine::common.  + would sync :roles builtin roles + :groups builtin groups', [
                        'roles' => count($roles),
                        'groups' => count($groups),
                    ]));
                }
            } else {
                try {
                    // ⚠️ 报真实写入结果 —— 声明条数 ≠ 写入行数；只报「声明了几条」=「报成功却一行没写」（列名不同步 / 别名被占 / 写库报错）。
                    $stats = $registrar->syncAddon(
                        $name,
                        $rules,
                        $withRoles ? $roles : [],
                        $withRoles ? $groups : []
                    );

                    if ($rules !== []) {
                        $this->info(__('linkadmin-engine::common.✓ :addon: rules — written :written, unchanged :unchanged, skipped :skipped, failed :failed', [
                            'addon' => $name,
                            'written' => (int) ($stats['rules']['written'] ?? 0),
                            'unchanged' => (int) ($stats['rules']['unchanged'] ?? 0),
                            'skipped' => (int) ($stats['rules']['skipped'] ?? 0),
                            'failed' => (int) ($stats['rules']['failed'] ?? 0),
                        ]));
                    }

                    if ($withRoles && $roles !== []) {
                        $this->line(__('linkadmin-engine::common.  · builtin roles — written :written, unchanged :unchanged, skipped :skipped, failed :failed', [
                            'written' => (int) ($stats['roles']['written'] ?? 0),
                            'unchanged' => (int) ($stats['roles']['unchanged'] ?? 0),
                            'skipped' => (int) ($stats['roles']['skipped'] ?? 0),
                            'failed' => (int) ($stats['roles']['failed'] ?? 0),
                        ]));
                    }

                    if ($withRoles && $groups !== []) {
                        $this->line(__('linkadmin-engine::common.  · builtin groups — written :written, unchanged :unchanged, skipped :skipped, failed :failed', [
                            'written' => (int) ($stats['groups']['written'] ?? 0),
                            'unchanged' => (int) ($stats['groups']['unchanged'] ?? 0),
                            'skipped' => (int) ($stats['groups']['skipped'] ?? 0),
                            'failed' => (int) ($stats['groups']['failed'] ?? 0),
                        ]));
                    }

                    $failed += (int) ($stats['rules']['failed'] ?? 0)
                        + (int) ($stats['roles']['failed'] ?? 0)
                        + (int) ($stats['groups']['failed'] ?? 0);
                } catch (\Throwable $e) {
                    $failed++;
                    $this->error(__('linkadmin-engine::common.✗ :addon: :message', [
                        'addon' => $name,
                        'message' => $e->getMessage(),
                    ]));
                }
            }

            if ($this->option('prune')) {
                $this->prune($registrar, $name, $rules, (bool) $this->option('delete-stale'), $dryRun);
            }
        }

        if ($dryRun) {
            $this->line(__('linkadmin-engine::common.dry-run: nothing was written'));
        }

        if ($failed > 0) {
            $this->warn(__('linkadmin-engine::common.Some items failed — check the [admin-menu] warnings in storage/logs/'));
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * `--addon` 指定的那几个，或全部已启用插件（+ 系统插件）。
     *
     * @return array<int, string>|null null = 参数非法（已报错）
     */
    protected function resolveTargets(AddonManager $manager): ?array
    {
        $names = array_values(array_filter(array_map('trim', (array) $this->option('addon'))));

        if ($names === []) {
            $enabled = $manager->enabled()->map(fn ($manifest) => (string) $manifest->name)->all();

            // ⚠️ 系统插件（`system: true`）也要一起同步 —— 它们恒装载（每个请求都在跑），但不占 `sys_addon` 行 → 不在 `enabled()` 里 → 裸跑这条命令会被整个漏掉（内置角色也就永远同步不上）。
            $system = $manager->systemAddons()->map(fn ($manifest) => (string) $manifest->name)->all();

            return array_values(array_unique(array_merge($enabled, $system)));
        }

        foreach ($names as $name) {
            if (! is_dir($manager->path($name))) {
                $this->error(__('linkadmin-engine::addon.Addon directory does not exist: addons/:name', ['name' => $name]));

                return null;
            }
        }

        return $names;
    }

    /** 清理该插件的规则残留 —— 判定与写库都在宿主侧（引擎不认宿主规则表）。 */
    protected function prune(object $registrar, string $name, array $rules, bool $deleteStale, bool $dryRun): void
    {
        try {
            $stats = $registrar->pruneAddon($name, $rules, $deleteStale, $dryRun);
        } catch (\Throwable $e) {
            $this->error(__('linkadmin-engine::common.✗ :addon: prune failed: :message', [
                'addon' => $name,
                'message' => $e->getMessage(),
            ]));

            return;
        }

        $this->line(__('linkadmin-engine::common.  prune: disabled :disabled, deleted :deleted, orphan reattached :fixed, kept :kept', [
            'disabled' => (int) ($stats['disabled'] ?? 0),
            'deleted' => (int) ($stats['deleted'] ?? 0),
            'fixed' => (int) ($stats['orphan_fixed'] ?? 0),
            'kept' => (int) ($stats['kept'] ?? 0),
        ]));
    }
}
