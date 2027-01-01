<?php

namespace LinkAdmin\AddonEngine\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use LinkAdmin\AddonEngine\Console\Concerns\InteractsWithAddon;
use LinkAdmin\AddonEngine\Engine\AddonDependencyChecker;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use LinkAdmin\AddonEngine\Engine\HostContracts;
use LinkAdmin\AddonEngine\Events\AddonDisabled;
use Symfony\Component\Console\Attribute\AsCommand;

/** `php artisan addon:disable <name>` — 把 addon 切换为已停用（status 1 → 0，菜单软隐藏）。 */
#[AsCommand(name: 'addon:disable')]
class AddonDisableCommand extends Command
{
    use InteractsWithAddon;

    protected $signature = 'addon:disable {addon : Addon name (kebab-case)}
                            {--force : Ignore dependents (breaks their hard dependency)}';

    protected $description = 'Disable an addon (status 1 → 0, soft-hide menus)';

    public function handle(AddonManager $manager): int
    {
        $name = (string) $this->argument('addon');

        // ⚠️ **system 插件拒绝停用** —— 它恒装载（systemAddons()），status=0 拦不住它
        //   → 用户看到「已停用」，插件其实还在跑（**静默失效**）。
        if ($this->rejectSystemAddon($name)) {
            return self::FAILURE;
        }

        // ⚠️ 提示语**直接透到后台界面**（控制器用 Artisan::output() 回给前端）→
        //    必须走 __()（**跟随站点语言**）+ 用插件**展示名**（不是 pay 这种别名）+ **单行**（toast 是 textContent 渲染）。
        $checker = app(AddonDependencyChecker::class);
        $label = $checker->label($name);

        $existing = DB::table('sys_addon')->where('name', $name)->first();
        if (! $existing) {
            $this->error(__('linkadmin-engine::addon.Plugin [:label] is not installed — install it first', [
                'label' => $label,
                'name' => $name,
            ]));

            return self::FAILURE;
        }

        if ((int) $existing->status === 0) {
            $this->warn(__('linkadmin-engine::addon.Plugin [:label] is already disabled.', [
                'label' => $label,
            ]));

            return self::SUCCESS;
        }

        // 反向保护 —— 有插件硬依赖它时拒绝停用
        if ($this->assertNoDependents($checker, $name, $label, '停用')) {
            return self::FAILURE;
        }

        DB::table('sys_addon')->where('name', $name)->update([
            'status' => 0,
            // ⚠️ `sys_addon.updated_at` 是 **datetime** 列（不是 timestamp）
            'updated_at' => now(),
        ]);
        $manager->flushCache();

        try {
            $registrar = app(HostContracts::class)->ruleRegistrar();
            if ($registrar !== null) {
                $registrar->disableAddon($name);
                $this->detail(__('linkadmin-engine::addon.Permission rules and menu entries have been disabled.'));
            }
        } catch (\Throwable $e) {
            $this->detail(__('linkadmin-engine::addon.Failed to disable the permission rules / menu entries: :message', [
                'message' => $e->getMessage(),
            ]));
        }

        $this->optimizeClear();

        // 缓存已清 → 派发（该插件此前已启用 → 监听器在 boot 时已注册）
        $this->dispatchCacheCleared('disable', $name);

        $this->dispatchEvent(new AddonDisabled($name));

        $this->info(__('linkadmin-engine::addon.Plugin [:label] has been disabled.', [
            'label' => $label,
        ]));

        return self::SUCCESS;
    }
}
