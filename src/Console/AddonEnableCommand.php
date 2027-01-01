<?php

namespace LinkAdmin\AddonEngine\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use LinkAdmin\AddonEngine\Console\Concerns\InteractsWithAddon;
use LinkAdmin\AddonEngine\Engine\AddonAbilityChecker;
use LinkAdmin\AddonEngine\Engine\AddonCompatibility;
use LinkAdmin\AddonEngine\Engine\AddonComposerDependencyChecker;
use LinkAdmin\AddonEngine\Engine\AddonDependencyChecker;
use LinkAdmin\AddonEngine\Engine\AddonExclusiveGroupChecker;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use LinkAdmin\AddonEngine\Engine\AddonManifest;
use LinkAdmin\AddonEngine\Engine\HostContracts;
use LinkAdmin\AddonEngine\Events\AddonEnabled;
use Symfony\Component\Console\Attribute\AsCommand;

/** 与 install 的区别：install 负责注册（建表/菜单/配置，status=0），enable 只切换状态且要求已 install，找不到记录时明确报错。 */
#[AsCommand(name: 'addon:enable')]
class AddonEnableCommand extends Command
{
    use InteractsWithAddon;

    protected $signature = 'addon:enable {addon : Addon name (kebab-case)}';

    protected $description = 'Enable an already-installed addon (status 0 → 1)';

    public function handle(AddonManager $manager): int
    {
        $name = (string) $this->argument('addon');

        if (! is_dir($manager->path($name))) {
            $this->error(__('linkadmin-engine::addon.Addon directory does not exist: addons/:name', [
                'name' => $name,
            ]));

            return self::FAILURE;
        }
        try {
            $manifest = AddonManifest::fromPath($manager->path($name));
        } catch (\Throwable $e) {
            $this->error(__('linkadmin-engine::addon.Failed to parse the addon manifest addon.json: :message', [
                'message' => $e->getMessage(),
            ]));

            return self::FAILURE;
        }

        // ⚠️ system 插件恒装载 → enable 只会给它造一行 sys_addon → 同时落在两个集合里 → 装载两遍。
        if ($this->rejectSystemAddon($name, $manifest)) {
            return self::FAILURE;
        }

        // ⚠️ 提示语**直接透到后台界面** → 必须走 __()（**跟随站点语言**）+ 用插件**展示名**。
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

        // ⚠️ 配置播种只补不存在的 key（管理员改过的值不动）；排在「已启用 → 幂等返回」之前，重复 enable 也顺手把缺项补上。
        $this->seedConfig($manager, $name);

        if ((int) $existing->status === 1) {
            $this->warn(__('linkadmin-engine::addon.Plugin [:label] is already enabled.', [
                'label' => $label,
            ]));

            return self::SUCCESS;
        }

        // ⚠️ 兼容性校验：插件声明的版本约束与系统不达标 → 阻断启用；排在「已启用 → 幂等返回」之后，但首次启用必须拦。
        $incompat = AddonCompatibility::check($manager->path($name), $manifest->platform);
        if ($incompat !== []) {
            $this->error(__(
                'linkadmin-engine::addon.Plugin [:label] is not compatible with the current system: :reasons (please upgrade LinkAdmin or the PHP/Laravel environment and retry)',
                ['label' => $label, 'reasons' => implode('；', $incompat)]
            ));

            return self::FAILURE;
        }

        // ⚠️ 依赖校验：`requires` 里的插件必须已装且已启用；排在「已启用 → 幂等返回」之后，启用期才硬阻断（安装期只提示）。提示语要单行、说清「缺哪几个、什么状态」。
        $missingDeps = $checker->missing($manifest->requires);
        if ($missingDeps !== []) {
            $this->error(__('linkadmin-engine::addon.Plugin [:label] is missing required plugins: :list', [
                'label' => $label,
                'list' => $checker->summarizeMissing($missingDeps),
            ]));

            // CLI 细节：每个缺什么该怎么装（`-v` 才看得到）
            foreach ($checker->missingCommands($manifest->requires) as $depName => $command) {
                if ($command !== '') {
                    $this->detail($depName.' → '.$command);
                }
            }

            return self::FAILURE;
        }

        // ⚠️ 能力依赖校验：`ability_requires` 要的能力没人提供 / 提供方版本不满足 → 阻断启用；与 `requires` 不同，这里不点名具体插件（「需要短信能力」而不是「需要 sms-tencent」），谁来提供由运行时决定。
        $abilityChecker = app(AddonAbilityChecker::class);
        $missingAbilities = $abilityChecker->missing($manifest->abilityRequires);
        if ($missingAbilities !== []) {
            $this->error(__('linkadmin-engine::addon.Plugin [:label] is missing required capabilities: :list', [
                'label' => $label,
                'list' => $abilityChecker->summarizeMissing($missingAbilities),
            ]));

            return self::FAILURE;
        }

        // ⚠️ composer 依赖校验：插件自带 composer.json 时，它的第三方 SDK 只有 `composer require` 才会拉；源码自带（addons/ 里就有）的插件通常被直接 enable → SDK 从来没被拉过 → 一跑就 Class not found（只有日志里一行 warning，后台看不出来）。
        // ⇒ 启用期硬阻断并提示重装插件（`addon:install` 的第 1.5 步会 composer require，把缺的依赖连带拉上）。
        $composerDeps = app(AddonComposerDependencyChecker::class)->missing($manager->path($name));
        if ($composerDeps !== []) {
            $this->error(__('linkadmin-engine::addon.Plugin [:label] is missing composer dependencies: :list — please reinstall the plugin', [
                'label' => $label,
                'list' => implode('、', $composerDeps),
                'name' => $name,
            ]));

            return self::FAILURE;
        }

        // ⚠️ 互斥组校验：`exclusive_groups` 声明「同一组只能启用一个」，同组已有插件开着 → 阻断启用；放在写 status=1 之前，避免留下副作用。互斥关系由插件自己声明，加新类型不用改引擎代码。
        $exclusive = app(AddonExclusiveGroupChecker::class);
        $conflicts = $exclusive->conflicts($name, $manifest);
        if ($conflicts !== []) {
            $this->error($exclusive->conflictMessage($label, $conflicts));

            return self::FAILURE;
        }

        // 不写 release_version —— version 由 addon.json 权威提供
        DB::table('sys_addon')->where('name', $name)->update([
            'status' => 1,
            // ⚠️ `sys_addon.updated_at` 是 **datetime** 列（不是 timestamp）
            'updated_at' => now(),
        ]);

        // ⚠️ 补齐静态资源：存量插件的 public/addons/<name> 可能压根不存在 → 启用即 404；dev 软链形态自动跳过，prod 已存在的文件默认不覆盖。
        $this->publishAssets($name);

        $manager->flushCache();

        $this->syncRules($manager, $name);

        try {
            $registrar = app(HostContracts::class)->ruleRegistrar();
            if ($registrar !== null) {
                $registrar->reEnableAddon($name);
                $this->detail(__('linkadmin-engine::addon.Rules and menu entries have been re-enabled.'));
            }
        } catch (\Throwable $e) {
            $this->detail(__('linkadmin-engine::addon.Failed to re-enable the rules: :message', [
                'message' => $e->getMessage(),
            ]));
        }

        $this->optimizeClear();

        // 钩子点：主动 require_once plugin.php，让本请求的事件被 plugin 的 listener 接住
        $this->requirePluginEntry($manager, $manifest->entry, $name);

        // 缓存已清 → 派发；排在插件入口加载之后（新启插件此刻才刚注册监听器）
        $this->dispatchCacheCleared('enable', $name);

        $this->dispatchEvent(new AddonEnabled($name, $manifest->version));

        $this->info(__('linkadmin-engine::addon.Plugin [:label] has been enabled.', [
            'label' => $label,
        ]));

        return self::SUCCESS;
    }
}
