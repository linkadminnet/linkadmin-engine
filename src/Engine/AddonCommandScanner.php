<?php

namespace LinkAdmin\AddonEngine\Engine;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use ReflectionClass;
use Symfony\Component\Finder\Finder;

/**
 * 插件 Artisan 命令的自动发现。⚠️ 不能直接用 Laravel 的 `withCommands()`：框架按「app 命名空间 + 相对 app/ 的路径」反推类名，插件命令不在 app/ 下 → 类名必然不对。
 * ⚠️ 类名从文件里解析（读 `namespace` + 第一个 `class` 声明），不靠目录名反推 —— 猜错的代价是「命令静默不出现」。
 */
final class AddonCommandScanner
{
    /** 插件命令目录（相对插件根） */
    public const DIR = 'Console/Commands';

    /**
     * 扫一个插件的命令目录 → 命令类 FQCN 列表。
     *
     * @param  string  $addonPath  插件根目录（绝对路径）
     * @param  string  $addonName  插件名（仅用于日志）
     * @return array<int,class-string<Command>>
     */
    public static function scan(string $addonPath, string $addonName = ''): array
    {
        $dir = rtrim($addonPath, '/').'/'.self::DIR;

        if (! is_dir($dir)) {
            return [];
        }

        $classes = [];

        foreach (Finder::create()->files()->name('*.php')->in($dir) as $file) {
            $class = self::classFromFile($file->getRealPath());

            if ($class === null) {
                continue;
            }

            // ⚠️ autoload 不到（多半是新增类后没 `composer dump-autoload`）→ 记一条告警，**不要静默跳过**：命令不出现且零报错是这个链路最容易踩的坑。
            if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class)) {
                Log::warning('[addon-commands] '.($addonName !== '' ? $addonName.' ' : '')
                    ."命令类 {$class} 无法 autoload（是否忘了 composer dump-autoload？）");

                continue;
            }

            if (! is_subclass_of($class, Command::class)) {
                continue;
            }

            if ((new ReflectionClass($class))->isAbstract()) {
                continue;
            }

            $classes[] = $class;
        }

        return $classes;
    }

    /**
     * 插件命令的最终命令名 = `<插件名>:<业务名>`。⚠️ 幂等：原名已经以插件名开头（`demo:hello` 在 demo 插件里）→ 原样返回，不会变成 `demo:demo:hello`。
     * ⚠️ 为什么要统一加前缀：Artisan 命令名是全局一张表，不加前缀会跟框架 / 别的插件命令撞名，Symfony 的 `add()` 是静默覆盖。
     */
    public static function commandName(string $addonName, string $commandName): string
    {
        $commandName = trim($commandName);

        if ($addonName === '' || $commandName === '') {
            return $commandName;
        }

        $prefix = $addonName.':';

        return str_starts_with($commandName, $prefix) ? $commandName : $prefix.$commandName;
    }

    /**
     * 命令类 → 已改名的命令实例（名字统一加插件名前缀）。⚠️ 用实例而不是类名注册：类名注册会走 `Application::resolve()` → 带 `#[AsCommand]` 时按属性里的名字注册（且懒加载 → 改名被丢弃）。
     *
     * @param  array<int,class-string<Command>>  $classes
     * @return array<int,Command>
     */
    public static function prefixedInstances(array $classes, string $addonName): array
    {
        $commands = [];

        foreach ($classes as $class) {
            $command = app($class);

            $final = self::commandName($addonName, (string) $command->getName());

            if ($final !== $command->getName()) {
                $command->setName($final);
            }

            $commands[] = $command;
        }

        return $commands;
    }

    /**
     * 从命令文件里解析出 FQCN（读 `namespace` + 第一个 `class` 声明）。
     *
     * @param  string  $file  文件绝对路径
     */
    private static function classFromFile(string $file): ?string
    {
        $src = @file_get_contents($file);

        if (! is_string($src) || $src === '') {
            return null;
        }

        if (! preg_match('/^\s*namespace\s+([A-Za-z_][A-Za-z0-9_\\\\]*)\s*[;{]/m', $src, $ns)) {
            return null;
        }

        if (! preg_match('/^\s*(?:final\s+|abstract\s+|readonly\s+)*class\s+([A-Za-z_][A-Za-z0-9_]*)/m', $src, $cl)) {
            return null;
        }

        return $ns[1].'\\'.$cl[1];
    }
}
