<?php

namespace LinkAdmin\AddonEngine\Console\Concerns;

use Illuminate\Support\Facades\Artisan;
use LinkAdmin\AddonEngine\Engine\AddonAbilityChecker;
use LinkAdmin\AddonEngine\Engine\AddonDependencyChecker;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use LinkAdmin\AddonEngine\Engine\AddonManifest;
use LinkAdmin\AddonEngine\Engine\AddonRegistrar;
use LinkAdmin\AddonEngine\Events\CacheCleared;
use LinkAdmin\AddonEngine\Exceptions\AddonRuleFormatException;

/** 插件生命周期控制台命令的共用动作（install / enable / disable / uninstall …）。 */
trait InteractsWithAddon
{
    /**
     * 细节行 —— 只在 verbose 模式（`-v`）输出。⚠️ 命令输出整段被后台控制器（`Artisan::output()`）当 message 回给前端 toast（单行渲染）—— 过程日志塞进去 = 一长串读不下去的话。
     */
    protected function detail(string $message): void
    {
        if (! $this->output->isVerbose()) {
            return;
        }

        // 调用方给的文案可能自带 `  → ` 前缀 → 别叠成两个
        $this->line(str_starts_with($message, '  → ') ? $message : '  → '.$message);
    }

    /**
     * 主动 require_once 插件的 `plugin.php` —— 让 plugin 里的 Event::listen 立即注册。⚠️ 失败只 warn 不阻断（与「菜单同步失败不阻断」同策略）。
     *
     * @param  string|null  $entry  addon.json 的 `entry` 段（null = 插件没有入口文件 → 跳过）
     */
    protected function requirePluginEntry(AddonManager $manager, ?string $entry, string $name): void
    {
        $error = app(AddonRegistrar::class)->requireEntry($name, $entry);
        if ($error !== null) {
            $this->detail(__('linkadmin-engine::common.plugin.php failed to load: :message', [
                'message' => $error,
            ]));
        }
    }
    /**
     * 反向依赖保护 —— 有插件硬依赖它时拒绝并报错。⚠️ `--force` 会人为制造「依赖方装着、依赖被停用」的状态 → 运行时靠能力守卫兜底（503 提示页），不是 500。
     *
     * @param  string  $verb  动词（停用 / 卸载）—— 会被翻译成站点语言（见 {@see addonVerbPhrase()}）
     * @return bool true = 有依赖且已拒绝（调用方应返回 FAILURE）
     */
    protected function assertNoDependents(
        AddonDependencyChecker $checker,
        string $name,
        string $label,
        string $verb,
    ): bool {
        $dependents = $checker->dependents($name);

        if ($this->assertNoAbilityDependents($name, $label, $verb)) {
            return true;
        }

        if ($dependents === [] || $this->option('force')) {
            return false;
        }

        $names = implode('、', array_map(fn ($d) => $checker->label($d), $dependents));
        $this->error(__('linkadmin-engine::common.Cannot :verb plugin [:label]: the following plugins depend on it: :names (please :verb them first; add --force to :verb anyway)', [
            'verb' => $this->addonVerbPhrase($verb),
            'label' => $label,
            'names' => $names,
        ]));

        return true;
    }

    /**
     * **能力依赖**的反向保护 —— 有插件需要这个插件提供的能力时，拒绝停用 / 卸载它。⚠️ 与 {@see assertNoDependents()}（插件硬依赖）分开报（原因不同）；`--force` 放行，与硬依赖同款。
     *
     * @param  string  $verb  动词（停用 / 卸载）
     * @return bool true = 有能力依赖方且已拒绝（调用方应返回 FAILURE）
     */
    protected function assertNoAbilityDependents(string $name, string $label, string $verb): bool
    {
        if ($this->option('force')) {
            return false;
        }

        try {
            $checker = app(AddonAbilityChecker::class);
            $dependents = $checker->dependents($name);
        } catch (\Throwable $e) {
            // 检查器不可用（引擎未就绪 / DB 断）→ 不拦（与硬依赖检查同款：fail open）
            return false;
        }

        if ($dependents === []) {
            return false;
        }

        // ⚠️ **用展示名**（addon.json 的 title）—— 别把别名（phone-auth）甩给用户，他看不懂。
        $labels = app(AddonDependencyChecker::class);

        $names = implode('、', array_map(fn ($d) => $labels->label($d), $dependents));
        $this->error(__('linkadmin-engine::common.Cannot :verb plugin [:label]: the following plugins depend on the capability it provides: :names (please :verb them first; add --force to :verb anyway)', [
            'verb' => $this->addonVerbPhrase($verb),
            'label' => $label,
            'names' => $names,
        ]));

        return true;
    }

    /**
     * 生命周期动词短语（停用 / 卸载）—— 跟随站点语言。⚠️ 调用方传进来的可能是中文（`停用` / `卸载`），也可能是英文（`disable` / `uninstall`）→ 两种都要能翻译。
     *
     * @param  string  $verb  调用方给的动词
     * @return string 已翻译的动词短语（未知动词原样返回）
     */
    protected function addonVerbPhrase(string $verb): string
    {
        return match ($verb) {
            '停用', 'disable' => __('linkadmin-engine::common.disable'),
            '卸载', 'uninstall' => __('linkadmin-engine::common.uninstall'),
            default => $verb,
        };
    }

    /**
     * system 插件不可装 / 启 / 停 / 卸 —— `addon.json` 里 `system: true` 的插件是框架的一部分，引擎恒装载它。
     * ⚠️ 不拦是静默破坏：install 造出 sys_addon 行 → 同时落在 `systemAddons()` 与 `enabled()` 里 → 装载两遍；disable 只置 status=0 →「停用了却还在跑」；uninstall 对「没装的插件」返 SUCCESS → 物理删掉插件目录。
     *
     * @param  string  $name  插件名
     * @param  AddonManifest|null  $manifest  已解析的清单（省一次读盘）；null = 自己读
     * @return bool true = 已拦截（调用方应返回 FAILURE）
     */
    protected function rejectSystemAddon(string $name, ?AddonManifest $manifest = null): bool
    {
        try {
            $manifest ??= AddonManifest::fromPath(app(AddonManager::class)->path($name));
        } catch (\Throwable $e) {
            return false;   // 清单读不到 → 交给各命令自己的错误分支
        }

        if (! $manifest->system) {
            return false;
        }

        $label = app(AddonDependencyChecker::class)->label($name);

        $this->error(__('linkadmin-engine::addon.System plugins are always loaded and cannot be installed, enabled, disabled or uninstalled.', [
            'label' => $label,
        ]));

        return true;
    }

    /** 同步插件的菜单 + 权限规则 + 内置角色到宿主的规则表（失败不阻断）。 */
    protected function syncRules(AddonManager $manager, string $name): void
    {
        try {
            $counts = app(AddonRegistrar::class)->syncRules($name);
        } catch (AddonRuleFormatException $e) {
            // ⚠️ **格式错不兜底** —— 兜住的后果 = 插件装上了但**菜单静默消失**（规则一行都没写）；这类是「包本身的问题」→ 直接抛出去让命令失败。
            throw $e;
        } catch (\Throwable $e) {
            $this->detail(__('linkadmin-engine::common.Rule sync failed: :message', [
                'message' => $e->getMessage(),
            ]));

            return;
        }

        if ($counts === null) {
            return;
        }

        $this->detail(match (true) {
            $counts['groups'] > 0 => __('linkadmin-engine::common.synced :menus menu entries + :permissions permission rules + :roles builtin roles + :groups builtin groups', $counts),
            $counts['roles'] > 0 => __('linkadmin-engine::common.synced :menus menu entries + :permissions permission rules + :roles builtin roles', $counts),
            default => __('linkadmin-engine::common.synced :menus menu entries + :permissions permission rules', $counts),
        });
    }
    /**
     * 落地插件静态资源（失败不阻断）。⚠️ 走 `publishOrLink()`：优先外链（装完即生效、升级即更新），建不成才回落物理副本。
     */
    protected function publishAssets(string $name, bool $force = false): void
    {
        try {
            $result = app(AddonRegistrar::class)->publishAssets($name, $force);
        } catch (\Throwable $e) {
            $this->detail(__('linkadmin-engine::common.assets publish failed: :message', [
                'message' => $e->getMessage(),
                'name' => $name,
            ]));

            return;
        }

        if ($result['skipped'] || $result['ok']) {
            $this->detail(__('linkadmin-engine::common.assets: :message', [
                'message' => $result['message'],
            ]));

            return;
        }

        $this->detail(__('linkadmin-engine::common.assets publish failed: :message', [
            'message' => $result['message'],
            'name' => $name,
        ]));
    }
    /** 播种插件配置字段（只补不存在的 key —— 管理员改过的值不动；失败不阻断）。 */
    protected function seedConfig(AddonManager $manager, string $name): void
    {
        try {
            $seeded = app(AddonRegistrar::class)->seedConfig($name);
        } catch (\Throwable $e) {
            $this->detail(__('linkadmin-engine::common.Config seeding failed: :message', [
                'message' => $e->getMessage(),
            ]));

            return;
        }

        if ($seeded > 0) {
            $this->detail(__('linkadmin-engine::common.seeded :count config item(s) into sys_addon_config', [
                'count' => $seeded,
            ]));
        }
    }
    /** 派发生命周期事件（失败只记细节，不阻断）。 */
    protected function dispatchEvent(object $event): void
    {
        $error = app(AddonRegistrar::class)->dispatch($event);
        if ($error !== null) {
            $this->detail(__('linkadmin-engine::common.:event event dispatch failed: :message', [
                'event' => class_basename($event),
                'message' => $error,
            ]));
        }
    }
    /**
     * 清框架缓存（`optimize:clear`）—— 失败只记细节，不阻断。
     * ⚠️ **只清缓存，不派事件** —— 派发走 `dispatchCacheCleared()`，那里要排在插件入口（plugin.php）加载**之后**（新装 / 新启的插件此刻才刚注册监听器）。
     */
    protected function optimizeClear(): void
    {
        $error = app(AddonRegistrar::class)->optimizeClear();
        if ($error !== null) {
            $this->detail(__('linkadmin-engine::common.optimize:clear failed: :message', [
                'message' => $error,
            ]));
        }
    }
    /**
     * 派发「缓存已清」事件 —— 插件据此重建自己的缓存。⚠️ **必须在插件入口（plugin.php）加载之后派** —— 新装 / 新启的插件本次命令里才刚注册监听器 → 提前派 = 插件收不到（且零报错）。
     */
    protected function dispatchCacheCleared(string $source, ?string $addon = null): void
    {
        $this->dispatchEvent(new CacheCleared($source, $addon, ['optimize:clear']));
    }
}
