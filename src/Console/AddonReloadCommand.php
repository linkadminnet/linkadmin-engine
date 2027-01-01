<?php

namespace LinkAdmin\AddonEngine\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use LinkAdmin\AddonEngine\Console\Concerns\InteractsWithAddon;
use LinkAdmin\AddonEngine\Engine\AddonDependencyChecker;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * ⚠️ 只支持「已安装」的插件（判据 = `sys_addon` 里有行）—— 本命令只补依赖，**不改任何数据库状态**、不跑迁移 / 种子 / 规则同步 / 状态机。
 * 覆盖的「改过」：composer.json 增删 / 放宽依赖、增删类文件（根 `classmap: addons/` 靠重新 dump 才认）、composer.json 被删、版本号升了。⚠️ 一律 `require` 不用 `update`（包不在根 require 里时 `update` 什么也不做）。
 */
#[AsCommand(name: 'addon:reload')]
class AddonReloadCommand extends Command
{
    use InteractsWithAddon;
    use RunsComposerSubprocess;

    protected $signature = 'addon:reload
        {addon? : Addon name (kebab-case, already under addons/)}
        {--all : Reload every installed addon under addons/ that ships a composer.json}';

    protected $description = 'Re-run composer require for an installed addon (or --all): local vendor/ + composer.lock only, no database state is changed';

    public function handle(AddonManager $manager): int
    {
        $name = (string) ($this->argument('addon') ?? '');
        $all = (bool) $this->option('all');

        if ($name !== '' && $all) {
            $this->error(__('linkadmin-engine::addon.Pass either a plugin name or --all, not both.'));

            return self::FAILURE;
        }
        if ($name === '' && ! $all) {
            $this->error(__('linkadmin-engine::addon.Specify a plugin name, or pass --all to reload every installed addon under addons/.'));

            return self::FAILURE;
        }

        // 先清掉根 composer.json 里指向「已不存在 addon」的 require 条目 —— 残留一条，后面每一次 composer 解析都会直接失败。
        // ⚠️ 必须排在所有提前 return 之前：插件没了 composer.json 时它根本不在下面的名单里，只剩这一步能救。
        $this->pruneStaleAddonRequirements();

        $checker = app(AddonDependencyChecker::class);

        // ⚠️ 「已装」名单一次读全表；读库失败直接失败、不猜：猜「没装」= 该补的 SDK 没补；猜「装了」= 给没装过的插件白拉一遍依赖。
        try {
            $installed = DB::table('sys_addon')->pluck('name')->all();
        } catch (\Throwable $e) {
            $this->error(__('linkadmin-engine::addon.Cannot read the installed addon list (sys_addon): :message', [
                'message' => $e->getMessage(),
            ]));

            return self::FAILURE;
        }

        if ($all) {
            // ⚠️ 只认「自带 composer.json」的插件；用 scandir + is_file 不用 `glob('addons/*/composer.json')`：多仓工作区里 `addons/<n>` 本身可能是软链，glob 会漏掉 → `--all` 静默少装一个插件的 SDK。
            $onDisk = [];
            foreach (scandir($manager->basePath()) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (is_file($manager->path($entry).'/composer.json')) {
                    $onDisk[] = $entry;
                }
            }

            // 只 reload 已装的；躺在 addons/ 里没 install 过的跳过（install 自己会跑 composer require）。
            $names = array_values(array_intersect($onDisk, $installed));
            sort($names);
            $skipped = array_values(array_diff($onDisk, $installed));
            sort($skipped);

            if ($skipped !== []) {
                $this->line('  → '.__('linkadmin-engine::addon.Skipped :count addon(s) that are not installed: :list', [
                    'count' => count($skipped),
                    'list' => implode(', ', $skipped),
                ]));
            }

            if ($names === []) {
                // 不 return：下面「一个都没 require 成 → dump-autoload」仍要跑（增删过类文件时靠它）。
                $this->info(__('linkadmin-engine::addon.No installed addon under addons/ ships a composer.json — nothing to reload.'));
            }
        } else {
            if (! is_dir($manager->path($name))) {
                $this->error(__('linkadmin-engine::addon.Addon directory does not exist: addons/:name', [
                    'name' => $name,
                ]));

                return self::FAILURE;
            }
            if (! in_array($name, $installed, true)) {
                $this->error(__('linkadmin-engine::addon.Plugin [:label] is not installed — install it first', [
                    'label' => $checker->label($name),
                    'name' => $name,
                ]));

                return self::FAILURE;
            }

            $names = [$name];
        }

        $reloaded = 0;
        $failed = [];

        foreach ($names as $addon) {
            $composerJson = $manager->path($addon).'/composer.json';

            if (! is_file($composerJson)) {
                // 显式点名 → 说明一句；--all 扫出来的必然有 composer.json，不会走到这里。
                $this->line('  → '.__('linkadmin-engine::addon.No composer.json (no third-party dependencies) — skipping composer require'));

                continue;
            }

            $package = $this->readComposerPackageName($composerJson);
            if ($package === null) {
                $failed[] = $addon;       // 错误信息已打印

                continue;
            }

            $this->detail(__('linkadmin-engine::addon.composer.json detected, running composer require :package', [
                'package' => $package,
            ]));

            // ⚠️ 一律 `require`（不用 `update`）：包不在根 require 里时 `composer update <包名>` 什么也不做；已在根 require 里时 `require` 同样会重读 path 包的 composer.json 并重新解析它的依赖。
            $exit = $this->runComposerProcess(['require', $package, '--no-interaction', '--ignore-platform-req=php']);
            if ($exit !== 0) {
                $this->error(__('linkadmin-engine::addon.composer require failed (exit code :exit) while reloading :package. Please check the network / composer.json syntax / vendor directory permissions.', [
                    'exit' => $exit,
                    'package' => $package,
                ]));
                $failed[] = $addon;

                continue;
            }

            $reloaded++;
            $this->info(__('linkadmin-engine::addon.Plugin [:label] composer dependencies reloaded (composer require :package).', [
                'label' => $checker->label($addon),
                'package' => $package,
            ]));
        }

        if ($failed !== []) {
            $this->error(__('linkadmin-engine::addon.Failed to reload composer dependencies for :count plugin(s): :list', [
                'count' => count($failed),
                'list' => implode(', ', $failed),
            ]));

            return self::FAILURE;
        }

        // ⚠️ 一个都没 require 成 → 补一次 dump-autoload：根 composer.json 的 `classmap: addons/` 靠它才认插件里新加的类、忘掉删掉的类；require 成功过就不用再跑（它自带一次完整的 autoload dump）。
        if ($reloaded === 0) {
            $this->detail(__('linkadmin-engine::addon.No composer require ran — running composer dump-autoload to refresh the classmap'));
            $exit = $this->runComposerProcess(['dump-autoload', '--no-interaction']);
            if ($exit !== 0) {
                $this->error(__('linkadmin-engine::addon.composer dump-autoload failed (exit code :exit), please run composer dump-autoload manually.', [
                    'exit' => $exit,
                ]));

                return self::FAILURE;
            }
        }

        if ($all && $reloaded > 0) {
            $this->info(__('linkadmin-engine::addon.Reloaded composer dependencies for :count plugin(s).', [
                'count' => $reloaded,
            ]));
        }

        return self::SUCCESS;
    }
}
