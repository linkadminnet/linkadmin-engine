<?php

namespace LinkAdmin\AddonEngine\Engine;

use Symfony\Component\Process\Process;

/**
 * 插件骨架的落盘自检。⚠️ 自检不过 = 回滚 + 报错 —— 不能把「装完才发现少个路由文件」这种问题留给使用者。
 */
final class AddonTemplateChecker
{
    /**
     * 引擎按 area 名找路由文件（框架三端）—— 文件名错了这一端的路由一条都不会注册。
     *
     * @var array<string, string>
     */
    private const AREA_ROUTE_FILES = [
        'admin' => 'Admin/Routes/admin.php',
        'web' => 'Web/Routes/web.php',
        'api' => 'Api/Routes/api.php',
    ];

    /**
     * 检查生成的插件骨架。
     *
     * @param  string  $targetDir  产物目录（绝对路径）
     * @param  string  $addonName  插件名（kebab-case）
     * @param  string  $addonsRoot  addons 根目录（用于查迁移文件名是否撞车）
     * @param  array<int, string>  $ignorePaths  查撞车时忽略的路径（被替换掉的目标目录 —— 里面是同一个插件的旧产物）
     * @return array<int, string> 问题清单（空数组 = 全过）
     */
    public static function check(string $targetDir, string $addonName, string $addonsRoot, array $ignorePaths = []): array
    {
        $problems = [];

        // ⚠️ 语法检查排第一 —— 后面的检查要 include PHP 文件，语法错误会直接致命中断。
        foreach (self::phpFiles($targetDir) as $file) {
            $lint = self::lint($file);

            if ($lint !== null) {
                $problems[] = 'PHP 语法错误: '.basename($file).' —— '.$lint;
            }
        }

        $manifest = self::readManifest($targetDir);

        if ($manifest === null) {
            return array_merge($problems, ['addon.json 缺失或不是合法 JSON']);
        }

        $problems = array_merge($problems, self::checkManifest($manifest, $addonName));
        $problems = array_merge($problems, self::checkRouteFiles($targetDir, $manifest));
        $problems = array_merge($problems, self::checkRules($targetDir, $addonName));
        $problems = array_merge($problems, self::checkMigrationUniqueness($targetDir, $addonsRoot, $ignorePaths));

        return $problems;
    }

    /**
     * 清单自检：名字一致 / 零依赖 / 命名空间对得上 / 路由名前缀属于本插件。
     *
     * @param  array<string, mixed>  $manifest
     * @return array<int, string>
     */
    private static function checkManifest(array $manifest, string $addonName): array
    {
        $problems = [];

        $name = (string) ($manifest['name'] ?? '');

        if ($name !== $addonName) {
            $problems[] = "addon.json 的 name（{$name}）与命令行给的（{$addonName}）不一致";
        }

        // ⚠️ 零依赖 —— 模板不产出依附型插件。
        if (($manifest['requires'] ?? []) !== [] && $manifest['requires'] !== null) {
            $problems[] = 'addon.json 的 requires 必须为空 —— 模板不产出依赖其它插件的骨架';
        }

        $studly = str_replace(' ', '', ucwords(str_replace('-', ' ', $addonName)));
        $expectedNs = 'Addons\\'.$studly;

        foreach ((array) ($manifest['providers'] ?? []) as $provider) {
            if (! str_starts_with((string) $provider, $expectedNs.'\\')) {
                $problems[] = "providers 里的 {$provider} 不在命名空间 {$expectedNs} 下";
            }
        }

        // ⚠️ **路由名前缀必须属于本插件** —— 抄别的插件的 name_prefix 会让规则名与路由名对不上。
        foreach ((array) ($manifest['routes'] ?? []) as $area => $cfg) {
            $prefix = (string) (is_array($cfg) ? ($cfg['name_prefix'] ?? '') : '');

            if ($prefix === '') {
                continue;
            }

            $expected = $area.'.addon.'.$addonName.'.';

            if ($prefix !== $expected) {
                $problems[] = "routes.{$area}.name_prefix 是「{$prefix}」，应为「{$expected}」";
            }
        }

        return $problems;
    }

    /**
     * 路由文件自检 —— 引擎按 area 名找文件，文件名不对 = 这一端的路由一条都不注册。
     *
     * @param  array<string, mixed>  $manifest
     * @return array<int, string>
     */
    private static function checkRouteFiles(string $targetDir, array $manifest): array
    {
        $problems = [];

        foreach (self::AREA_ROUTE_FILES as $area => $rel) {
            $hasDir = is_dir($targetDir.'/'.$area);

            if ($hasDir && ! is_file($targetDir.'/'.$rel)) {
                $problems[] = "有 {$area}/ 目录但缺路由文件 {$rel} —— 引擎按 area 名找它，缺了这一端的路由一条都不会注册";
            }
        }

        foreach ((array) ($manifest['areas'] ?? []) as $area => $cfg) {
            $routes = (string) (is_array($cfg) ? ($cfg['routes'] ?? '') : '');

            if ($routes === '' || ! is_file($targetDir.'/'.$routes)) {
                $problems[] = "areas.{$area}.routes 指向的文件不存在: {$routes}";
            }
        }

        return $problems;
    }

    /**
     * 规则名自检 —— 规则名必须逐字等于路由名，所以它必须以「<area>.addon.<插件名>」开头。
     *
     * @return array<int, string>
     */
    private static function checkRules(string $targetDir, string $addonName): array
    {
        $file = $targetDir.'/rbac.php';

        if (! is_file($file)) {
            return [];
        }

        try {
            $rules = include $file;
        } catch (\Throwable) {
            return [];
        }

        if (! is_array($rules)) {
            return [];
        }

        $problems = [];

        foreach ($rules as $area => $nodes) {
            $expected = $area.'.addon.'.$addonName;

            foreach (self::flattenRuleNames($nodes) as $ruleName) {
                if (! str_starts_with($ruleName, $expected)) {
                    $problems[] = "规则名「{$ruleName}」不属于本插件 —— 规则名必须逐字等于路由名（应以 {$expected} 开头）";
                }
            }
        }

        return $problems;
    }

    /**
     * 迁移文件名自检 —— 迁移台账**按文件名记账**，全仓同名只有一个会执行。
     *
     * @return array<int, string>
     */
    private static function checkMigrationUniqueness(string $targetDir, string $addonsRoot, array $ignorePaths = []): array
    {
        $problems = [];
        $newFiles = glob($targetDir.'/database/migrations/*.php') ?: [];
        $ignored = array_map(fn ($p) => rtrim((string) realpath($p), '/'), $ignorePaths);

        foreach ($newFiles as $newFile) {
            $name = basename($newFile);

            foreach ((array) glob($addonsRoot.'/*/database/migrations/'.$name) as $other) {
                $real = realpath($other);

                if ($real === realpath($newFile)) {
                    continue;
                }

                // ⚠️ 被替换掉的目标目录要忽略 —— 里面是同一个插件的旧产物，撞上的是自己不是别人。
                if (in_array(rtrim((string) $real, '/'), $ignored, true)) {
                    continue;
                }

                $problems[] = "迁移文件名「{$name}」与别的插件重名 —— 台账按文件名记账，重名只有一个会执行";
            }
        }

        return $problems;
    }

    /**
     * 递归收集规则树里的全部规则名。
     *
     * @param  mixed  $nodes
     * @return array<int, string>
     */
    private static function flattenRuleNames($nodes): array
    {
        if (! is_array($nodes)) {
            return [];
        }

        $names = [];

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            if (isset($node['name']) && is_string($node['name'])) {
                $names[] = $node['name'];
            }

            $names = array_merge($names, self::flattenRuleNames($node['children'] ?? []));
        }

        return $names;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function readManifest(string $targetDir): ?array
    {
        $file = $targetDir.'/addon.json';

        if (! is_file($file)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    /**
     * PHP 语法检查 —— 通过返回 null，有错返回错误文案。
     * ⚠️ 用 `Process` 而不是 `exec()` —— 后者被 `disable_functions` 关掉时会直接炸掉整条命令。
     */
    private static function lint(string $file): ?string
    {
        $process = new Process([PHP_BINARY, '-l', $file]);
        $process->run();

        if ($process->isSuccessful()) {
            return null;
        }

        return trim($process->getErrorOutput()) ?: trim($process->getOutput());
    }

    /**
     * 产物里的 PHP 文件（相对路径）。
     *
     * @return array<int, string>
     */
    private static function phpFiles(string $targetDir): array
    {
        $files = [];

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($targetDir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($it as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
