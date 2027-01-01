<?php

namespace LinkAdmin\AddonEngine\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use LinkAdmin\AddonEngine\Console\Concerns\InteractsWithAddon;
use LinkAdmin\AddonEngine\Engine\AddonAbilityChecker;
use LinkAdmin\AddonEngine\Engine\AddonCompatibility;
use LinkAdmin\AddonEngine\Engine\AddonDependencyChecker;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use LinkAdmin\AddonEngine\Engine\AddonManifest;
use LinkAdmin\AddonEngine\Engine\AddonRegistrar;
use LinkAdmin\AddonEngine\Engine\AddonSeedRunner;
use LinkAdmin\AddonEngine\Events\AddonInstalled;
use LinkAdmin\AddonEngine\Exceptions\AddonInstallException;
use LinkAdmin\AddonEngine\Market\AddonLifecycleService;
use Symfony\Component\Console\Attribute\AsCommand;

/** 负责注册（建表/菜单/配置）；enable 只切状态且要求已 install。`<source>` 三种写法：`demo`（已在 `addons/` 下，只注册不动文件）/ 绝对路径目录 / 绝对路径 ZIP（落地到 `addons/<name>/` 后注册）。 */
#[AsCommand(name: 'addon:install')]
class AddonInstallCommand extends Command
{
    use InteractsWithAddon;
    use RunsComposerSubprocess;

    protected $signature = 'addon:install
        {source : Plugin name (kebab-case, already under addons/) | absolute path to a package directory | absolute path to a package .zip}
        {--with-demo-data : Also import demo/test data seeders (default: skip — demo data is opt-in)}';

    protected $description = 'Install an addon (by name, package directory or package ZIP): run migrations, sync menus, mark installed-but-disabled';

    public function handle(AddonManager $manager): int
    {
        $source = (string) $this->argument('source');

        // ⚠️ 本地包（目录 / ZIP）先落地到 addons/<name>/（= 覆盖）→ 已启用的插件要先停用，否则装到一半状态打架。
        if ($this->isLocalPackage($source)) {
            $landed = $this->landLocalPackage($manager, $source);
            if ($landed === null) {
                return self::FAILURE;
            }
            $name = $landed;
        } else {
            $name = $source;
        }

        // ⚠️ 面向用户的提示用**展示名**（addon.json 的 title），不是 pay 这种别名。
        $label = app(AddonDependencyChecker::class)->label($name);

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

        // ⚠️ system 插件拒绝安装 —— 它恒装载、不占 sys_addon 行；装了会同时落在 systemAddons() 与 enabled() 两个集合里 → 装载两遍。
        if ($this->rejectSystemAddon($name, $manifest)) {
            return self::FAILURE;
        }

        // ⚠️ 兼容性校验：插件声明的版本约束与系统不达标 → 阻断；查包内自己声明的约束（`platform.*`），放在 composer require / migrate 之前，不达标时一个字节都不落地。
        $incompat = AddonCompatibility::check($manager->path($name), $manifest->platform);
        if ($incompat !== []) {
            $this->error(__(
                'linkadmin-engine::addon.Plugin [:label] is not compatible with the current system: :reasons (please upgrade LinkAdmin or the PHP/Laravel environment and retry)',
                ['label' => $label, 'reasons' => implode('；', $incompat)]
            ));

            return self::FAILURE;
        }

        // ⚠️ 依赖校验：缺依赖不阻断安装，只提示（启用时才硬阻断，未启用的插件引擎不加载）；提示语直接透到后台界面 → 必须单行、说清缺哪几个。
        $checker = app(AddonDependencyChecker::class);
        $missingDeps = $checker->missing(
            $manifest->requires,
            requireEnabled: false,
        );
        if ($missingDeps !== []) {
            $this->warn(__('linkadmin-engine::addon.Plugin [:label] is missing required plugins: :list (the installation continues, they must be installed before enabling)', [
                'label' => $label,
                'list' => $checker->summarizeMissing($missingDeps),
            ]));
        }

        // ⚠️ 能力依赖校验：缺能力不阻断安装，只提示（启用时才硬阻断）。
        $abilityChecker = app(AddonAbilityChecker::class);
        $missingAbilities = $abilityChecker->missing($manifest->abilityRequires);
        if ($missingAbilities !== []) {
            $this->warn(__('linkadmin-engine::addon.Plugin [:label] is missing required capabilities: :list (the installation continues, they must be provided before enabling)', [
                'label' => $label,
                'list' => $abilityChecker->summarizeMissing($missingAbilities),
            ]));
        }

        // ⚠️ 清掉根 composer.json 里指向「已不存在 addon」的 require 条目；必须无条件跑（与插件自己有没有 composer.json 无关）：残留的 `linkadmin/addon-xxx` 解析不了 → 客户站 composer install / update 直接失败 → 站点卡死。
        $this->pruneStaleAddonRequirements();

        // addon 自带 composer.json 时自动 `composer require <pkg>`，让 path repo 把 ./addons/<n> symlink 到 vendor/ 并拉取 require 段声明的 SDK。
        $composerJson = $manager->path($name).'/composer.json';
        if (is_file($composerJson)) {
            $pkg = $this->readComposerPackageName($composerJson);
            if ($pkg === null) {
                return self::FAILURE;        // 错误信息已打印
            }
            $this->detail(__('linkadmin-engine::addon.composer.json detected, running composer require :package', [
                'package' => $pkg,
            ]));
            $exit = $this->runComposerProcess(['require', $pkg, '--no-interaction', '--ignore-platform-req=php']);
            if ($exit !== 0) {
                $this->error(__('linkadmin-engine::addon.composer require failed (exit code :exit), the addon installation has been aborted. Please check the network / composer.json syntax / vendor directory permissions.', [
                    'exit' => $exit,
                ]));

                return $exit;
            }
        } else {
            $this->line('  → '.__('linkadmin-engine::addon.No composer.json (no third-party dependencies) — skipping composer require'));
        }

        // ⚠️ 只跑当前 addon 的 migrations（避免触发主项目全量 migrate）：`AddonRegistrar::migrate()` 先作废「台账说已跑、表却不在」的迁移记录，再跑迁移并**查退出码**。
        // ⚠️ 必须排在「已装检查」之前：`sync_sys_addon_from_addon_json` 会给每个 `addons/*` 写一行 status=0 → 全新安装全命中「已装」直接 return → 表一张没建。
        try {
            $stale = app(AddonRegistrar::class)->migrate($name);
            if ($stale !== []) {
                $this->detail(__('linkadmin-engine::addon.Invalidated :count stale migration records (the tables no longer exist and will be recreated)', [
                    'count' => count($stale),
                ]));
            }
            if (is_dir($manager->path($name).'/database/migrations')) {
                $this->detail(__('linkadmin-engine::addon.Migrations applied from addons/:name/database/migrations', [
                    'name' => $name,
                ]));
            }
        } catch (AddonInstallException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // ⚠️ 基线种子（扫 `addons/<name>/database/seeders/`，只跑实现 BaselineSeeder 的）：必须排在 migrations 之后（种子假设表已建好）、「已装检查」之前（重装能修回基线数据缺失）；同目录的演示种子（建弱密码账号 + 假订单）不能一起跑。
        $seedResult = app(AddonRegistrar::class)->seedBaseline(
            $name,
            $manifest->studlyName,
            fn (string $msg) => $this->detail($msg),
        );
        if ($seedResult['ok'] > 0) {
            $this->detail(__('linkadmin-engine::addon.Seeded :count baseline seeder(s)', [
                'count' => $seedResult['ok'],
            ]));
        }

        // ⚠️ 演示（测试）数据默认不灌：演示种子会建弱密码账号 + 几百条假订单，进客户库是事故不是功能；CLI 无人机交互，只有显式带 `--with-demo-data` 才跑。
        if ($this->option('with-demo-data')) {
            $demoResult = app(AddonSeedRunner::class)->runDemo(
                $manager->path($name),
                $manifest->studlyName,
                fn (string $msg) => $this->detail($msg),
            );
            if ($demoResult['ok'] > 0) {
                $this->detail(__('linkadmin-engine::addon.Imported :count demo seeder(s)', [
                    'count' => $demoResult['ok'],
                ]));
            }
            foreach ($demoResult['failed'] as $failedClass) {
                $this->warn(__('linkadmin-engine::addon.Demo data import failed (the rest is ignored): :class', [
                    'class' => $failedClass,
                ]));
            }
        } else {
            $demoCount = count(app(AddonSeedRunner::class)->discoverDemo($manager->path($name), $manifest->studlyName));
            if ($demoCount > 0) {
                $this->detail(__('linkadmin-engine::addon.This addon contains :count demo data items (not imported) — use --with-demo-data when needed', [
                    'count' => $demoCount,
                ]));
            }
        }

        // ⚠️ 静态资源发布（`addons/<name>/public` → `public/addons/<name>`）：必须排在「已装检查」之前 —— 资源是构建产物，重跑 install 应顺手补齐；引擎装载流程不含 publish，缺失则 CSS/JS/mod 全 404。失败不阻断安装。
        $this->publishAssets($name);

        // ⚠️ 配置播种：把 config.php 的默认值写进 sys_addon_config（装上后值以表为准，配置文件退化成「有哪些字段、什么类型」的权威来源）；只补不存在的 key（管理员改过的值不动），排在「已装检查」之前；失败不阻断安装。
        $this->seedConfig($manager, $name);

        // ⚠️ `sys_addon.status` 是二值（0=停用 / 1=启用），「已装未启用」与「已停用」库里无法区分 → 统一按「已装、需 enable」处理（迁移与基线种子已在上一步跑过）。
        $existing = DB::table('sys_addon')->where('name', $name)->first();
        if ($existing && (int) $existing->status === 1) {
            $this->error(__('linkadmin-engine::addon.Plugin [:label] is currently enabled, please disable it first and then reinstall.', [
                'label' => $label,
                'name' => $name,
            ]));

            return self::FAILURE;
        }
        if ($existing && (int) $existing->status === 0) {
            $this->warn(__('linkadmin-engine::addon.Plugin [:label] has been installed, you can enable it now.', [
                'label' => $label,
                'name' => $name,
            ]));

            return self::SUCCESS;
        }

        $this->syncRules($manager, $name);

        // 写 addon.status=0（不写 release_version —— version 由 addon.json 权威提供）
        app(AddonRegistrar::class)->upsertRow($name, 0);

        app(AddonRegistrar::class)->flushCaches();

        $this->optimizeClear();

        // 钩子点：主动 require_once plugin.php，让 plugin 里 Event::listen 立即注册（默认只在 boot 时 require_once 一次，新 install 的 addon 不会自动 require）
        $this->requirePluginEntry($manager, $manifest->entry, $name);

        // 缓存已清 → 派发；排在插件入口加载之后（新装插件此刻才刚注册监听器）
        $this->dispatchCacheCleared('install', $name);

        $this->dispatchEvent(new AddonInstalled($name, $manifest->version));

        $this->info(__('linkadmin-engine::addon.Plugin [:label] has been installed (installed but not enabled).', [
            'label' => $label,
        ]));
        if ($missingDeps !== []) {
            $this->warn(__('linkadmin-engine::addon.Missing required plugins: :list (they must be installed before enabling)', [
                'list' => $checker->summarizeMissing($missingDeps),
            ]));
        }
        $this->line(__('linkadmin-engine::addon.Enable it in the plugin management page.', [
            'name' => $name,
        ]));

        return self::SUCCESS;
    }

    /** 是「本地包」（目录 / ZIP）而非 `addons/` 下的插件名。 */
    protected function isLocalPackage(string $source): bool
    {
        if (is_dir($source)) {
            return true;
        }

        return is_file($source) && strtolower((string) pathinfo($source, PATHINFO_EXTENSION)) === 'zip';
    }

    /**
     * 本地包 → 落地到 `addons/<name>/`（覆盖）。
     *
     * @return string|null 落地后的插件名；null = 已报错（调用方直接返回 FAILURE）
     */
    protected function landLocalPackage(AddonManager $manager, string $path): ?string
    {
        try {
            $landed = AddonLifecycleService::make()->landLocalPackage($path);
        } catch (\Throwable $e) {
            $this->error(__('linkadmin-engine::addon.Failed to apply the local package :path: :message', [
                'path' => $path,
                'message' => $e->getMessage(),
            ]));

            return null;
        }

        $name = (string) $landed['name'];
        $this->line(__('linkadmin-engine::addon.Unpacked the local package into addons/:name (:version)', [
            'name' => $name,
            'version' => (string) $landed['version'],
        ]));

        return $name;
    }
}
