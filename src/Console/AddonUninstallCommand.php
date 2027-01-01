<?php

namespace LinkAdmin\AddonEngine\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use LinkAdmin\AddonEngine\Console\Concerns\InteractsWithAddon;
use LinkAdmin\AddonEngine\Engine\AddonDependencyChecker;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use LinkAdmin\AddonEngine\Engine\AddonManifest;
use LinkAdmin\AddonEngine\Engine\HostContracts;
use LinkAdmin\AddonEngine\Events\AddonUninstalled;
use LinkAdmin\AddonEngine\Market\AddonLifecycleService;
use Symfony\Component\Console\Attribute\AsCommand;

/** ⚠️ `--keep-config` 保留插件配置（sys_addon_config），默认清掉；`--purge-tables` 删掉插件自己的数据表（不可逆），默认不动表。 */
#[AsCommand(name: 'addon:uninstall')]
class AddonUninstallCommand extends Command
{
    use InteractsWithAddon;
    use RunsComposerSubprocess;

    protected $signature = 'addon:uninstall {addon : Addon name (kebab-case)}
                            {--force : Ignore dependents (breaks their hard dependency)}
                            {--keep-config : 保留插件配置（sys_addon_config）—— 重装后旧值还在}
                            {--purge-tables : 删掉插件自己的数据表（<name>_* 前缀）—— 不可逆}';

    protected $description = 'Uninstall an addon: must be disabled first. Deletes menus and addon row.';

    public function handle(AddonManager $manager): int
    {
        $name = (string) $this->argument('addon');

        // ⚠️ system 插件拒绝卸载 —— 它恒装载、不占 sys_addon 行；必须排在下面「未安装 → 返 SUCCESS」之前：那一步返 0，`AddonLifecycleService::uninstall()` 只看退出码 → 以为成功 → 继续物理删目录。
        if ($this->rejectSystemAddon($name)) {
            return self::FAILURE;
        }

        // ⚠️ 提示语直接透到后台界面 → 必须走 __()（跟随站点语言）+ 用插件展示名。
        $checker = app(AddonDependencyChecker::class);
        $label = $checker->label($name);

        $existing = DB::table('sys_addon')->where('name', $name)->first();
        if (! $existing) {
            $this->warn(__('linkadmin-engine::addon.Plugin [:label] is not installed, no need to uninstall.', [
                'label' => $label,
            ]));
            $this->line(__('linkadmin-engine::addon.(Install it in the plugin management page if needed)', [
                'name' => $name,
            ]));

            return self::SUCCESS;
        }

        if ((int) $existing->status === 1) {
            $this->error(__('linkadmin-engine::addon.Plugin [:label] is currently enabled, please disable it first.', [
                'label' => $label,
                'name' => $name,
            ]));

            return self::FAILURE;
        }

        // ⚠️ 反向保护：有插件硬依赖它时拒绝卸载；提示语必须单行（toast 是 textContent 渲染，文案走 __()）。
        if ($this->assertNoDependents($checker, $name, $label, '卸载')) {
            return self::FAILURE;
        }

        $this->info(__('linkadmin-engine::addon.Uninstalling plugin [:label]…', [
            'label' => $label,
        ]));

        // ⚠️ 清单读不到不阻断卸载 —— 目录已经被删（孤儿状态）/ 断了链时读不到 addon.json 是正常的；阻断 = 孤儿永远卸不干净（`AddonLifecycleService::uninstall()` 的孤儿分支形同虚设）。
        try {
            $manifest = AddonManifest::fromPath($manager->path($name));
        } catch (\Throwable $e) {
            $manifest = null;
            $this->detail(__('linkadmin-engine::addon.Failed to parse the addon manifest addon.json: :message', [
                'message' => $e->getMessage(),
            ]));
        }

        if ($this->rejectSystemAddon($name, $manifest)) {
            return self::FAILURE;
        }
        if ($manifest !== null) {
            $this->detail(__('linkadmin-engine::addon.Current version: :version', [
                'version' => $manifest->version,
            ]));
        }
        $this->detail(__('linkadmin-engine::addon.Current state: :status', [
            'status' => $existing->status,
        ]));

        // ⚠️ 清掉根 composer.json 里指向「已不存在 addon」的 require 条目；与 install 镜像 —— 必须无条件跑：插件可能没有 composer.json，但根 require 里还留着 `linkadmin/addon-xxx` → 客户站 composer install 直接失败。
        $this->pruneStaleAddonRequirements();

        // composer remove —— best-effort 清理 vendor symlink + lock entry；与 install 镜像；关键差异：**失败不阻塞 uninstall**（DB 行已删，vendor 清理是尽力而为）。
        $composerJson = $manager->path($name).'/composer.json';
        if (is_file($composerJson)) {
            $pkg = $this->readComposerPackageName($composerJson);
            if ($pkg !== null) {
                $this->detail(__('linkadmin-engine::addon.composer.json detected, running composer remove :package', [
                    'package' => $pkg,
                ]));
                $exit = $this->runComposerProcess(['remove', $pkg, '--no-interaction', '--ignore-platform-req=php']);
                if ($exit !== 0) {
                    $this->detail(__('linkadmin-engine::addon.composer remove failed (exit code :exit), :package may still be left in vendor/ (run composer remove :package manually to clean it up)', [
                        'exit' => $exit,
                        'package' => $pkg,
                    ]));
                }
            }
            // readComposerPackageName 已打 error + 返回 null：best-effort，静默继续
        }

        // 先解绑 admin group 与插件规则的关联，规则行还在
        try {
            $registrar = app(HostContracts::class)->ruleRegistrar();
            if ($registrar !== null) {
                $detached = $registrar->hardDeleteAddon($name);
                $this->detail(__('linkadmin-engine::addon.Unbound :count addon permission rules from the administrator roles', [
                    'count' => $detached,
                ]));
            }
        } catch (\Throwable $e) {
            $this->detail(__('linkadmin-engine::addon.Failed to unbind the permission rules: :message', [
                'message' => $e->getMessage(),
            ]));
        }

        // 删掉插件的全部规则（菜单 + 权限）—— 归属判定只靠 name 前缀 `addon.<name>.`，插件的每条规则都必须落在这个前缀段里，否则卸载会留残渣。
        try {
            $registrar = app(HostContracts::class)->ruleRegistrar();
            if ($registrar !== null) {
                $count = $registrar->deleteAddonRules($name);
                $this->detail(__('linkadmin-engine::addon.Deleted :count permission rules (prefix addon.:name.)', [
                    'count' => $count,
                    'name' => $name,
                ]));
            }
        } catch (\Throwable $e) {
            $this->detail(__('linkadmin-engine::addon.Failed to delete the permission rules: :message', [
                'message' => $e->getMessage(),
            ]));
        }

        // ⚠️ 删掉该插件归属的角色（`sys_auth_role.owner` = 插件名）：判据是归属列 —— 不依赖「这次声明了哪些角色」（插件升级改了声明也清得干净）。
        try {
            $registrar = app(HostContracts::class)->ruleRegistrar();
            if ($registrar !== null) {
                $deleted = $registrar->deleteAddonRoles($name);
                $this->detail(__('linkadmin-engine::addon.Deleted :count builtin addon roles', [
                    'count' => $deleted,
                ]));
            }
        } catch (\Throwable $e) {
            $this->detail(__('linkadmin-engine::addon.Failed to delete the builtin addon roles: :message', [
                'message' => $e->getMessage(),
            ]));
        }

        // ⚠️ 删掉该插件归属的用户组（`sys_user_group.owner` = 插件名）：与角色同一口径 —— 插件卸载后它声明的前台用户组不该留在库里。
        try {
            $registrar = app(HostContracts::class)->ruleRegistrar();
            if ($registrar !== null) {
                $deleted = $registrar->deleteAddonGroups($name);
                $this->detail(__('linkadmin-engine::addon.Deleted :count builtin addon user groups', [
                    'count' => $deleted,
                ]));
            }
        } catch (\Throwable $e) {
            $this->detail(__('linkadmin-engine::addon.Failed to delete the builtin addon user groups: :message', [
                'message' => $e->getMessage(),
            ]));
        }

        // ⚠️ 清掉插件的全部配置（sys_addon_config）：后台卸载弹窗让用户自己勾「同时清除插件配置」，CLI 也要认这个开关（`--keep-config` 由市场卸载那条路传下来），否则勾选项形同虚设；默认仍然清。
        if ($this->option('keep-config')) {
            $this->detail(__('linkadmin-engine::addon.The addon configuration has been kept (--keep-config)'));
        } else {
            try {
                $store = app(HostContracts::class)->configStore();
                if ($store !== null) {
                    $count = $store->purge($name);
                    $this->detail(__('linkadmin-engine::addon.Deleted :count addon configuration items', [
                        'count' => $count,
                    ]));
                }
            } catch (\Throwable $e) {
                $this->detail(__('linkadmin-engine::addon.Failed to clean up the addon configuration: :message', [
                    'message' => $e->getMessage(),
                ]));
            }
        }

        // ⚠️ 删掉插件自己的数据表（`--purge-tables`）—— 不可逆；必须排在「删 addon 记录」之前（迁移名要从 `addons/<name>/` 里读）；迁移台账同步作废，否则重装时 Laravel 认为「已跑」→ 不再建表。
        if ($this->option('purge-tables')) {
            try {
                $dropped = AddonLifecycleService::make()->purgeTables($name);
                $this->detail(__('linkadmin-engine::addon.Dropped :count addon data table(s)', [
                    'count' => count($dropped),
                ]));
            } catch (\Throwable $e) {
                $this->detail(__('linkadmin-engine::addon.Failed to drop the addon data tables: :message', [
                    'message' => $e->getMessage(),
                ]));
            }
        }

        // ⚠️ `sys_addon` 没有 deleted_at 软删列 → 这里硬删（「是否已装」的权威是磁盘目录，重装时 addon:install 会重新登记这一行）。
        DB::table('sys_addon')->where('name', $name)->delete();

        $manager->flushCache();

        $this->optimizeClear();

        // 钩子点：主动 require_once plugin.php（让 plugin 里的 Event listener 立即生效）
        $this->requirePluginEntry($manager, $manifest?->entry ?? 'plugin.php', $name);

        // 缓存已清 → 派发（排在插件入口加载之后）
        $this->dispatchCacheCleared('uninstall', $name);

        $this->dispatchEvent(new AddonUninstalled($name));

        $this->info(__('linkadmin-engine::addon.Plugin [:label] has been uninstalled.', [
            'label' => $label,
        ]));

        // ⚠️ 外链（开发态指向插件仓）→ 摘掉站点里那个链：插件仓源码留着，但站点里不再有这个插件 —— 目录还占着的话，插件页仍显示「已装」，重装还会被 `guardNotInstalled()`（判据 `is_dir`）拦下；实体目录（客户站的正常形态）不动，源码留给运维手工处理。
        $addonDir = $manager->path($name);
        if (is_link($addonDir)) {
            @unlink($addonDir);

            // public/addons/<name> 也是软链（指回 addons/<name>/public）→ 一起摘，别留断链
            $publicAddon = public_path('addons/'.$name);
            if (is_link($publicAddon)) {
                @unlink($publicAddon);
            }

            $this->detail(__('linkadmin-engine::addon.addons/:name/ was a symlink — the link was removed; the source files in the plugin repository are kept.', [
                'name' => $name,
            ]));
        } else {
            $this->detail(__('linkadmin-engine::addon.The source files in the plugin directory addons/:name/ have been kept.', [
                'name' => $name,
            ]));
        }

        // ⚠️ 回滚提示只在迁移目录还在时给 —— 外链摘掉之后那个路径已经没了（命令会失败）。
        if (is_dir($addonDir.'/database/migrations')) {
            $this->detail(__('linkadmin-engine::addon.To delete the plugin data tables as well, select them in the uninstall dialog.', [
                'name' => $name,
            ]));
        }

        return self::SUCCESS;
    }
}
