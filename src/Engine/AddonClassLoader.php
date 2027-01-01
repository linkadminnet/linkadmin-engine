<?php

namespace LinkAdmin\AddonEngine\Engine;

use Illuminate\Support\Str;

/**
 * `Addons\*` 命名空间的运行时兜底自动加载器。⚠️ 兜底，不是主力 —— 正常情况下 composer 的 classmap 先命中，这里根本不会触发。
 */
final class AddonClassLoader
{
    /** @var string|null addons/ 目录的绝对路径 */
    private static ?string $addonsDir = null;

    /** @var bool 防重复注册 */
    private static bool $registered = false;

    /**
     * 命名空间段（Studly）→ 插件目录绝对路径。⚠️ 只在「直接候选全落空」时才扫目录（罕见：目录名与 addon.json 的 name 不一致），且进程内只扫一次。
     *
     * @var array<string,string>|null
     */
    private static ?array $scanned = null;

    /**
     * @param  string|null  $baseDir  项目根目录（`bootstrap/app.php` 期容器还没起来，`base_path()` 不可用 → 由调用方传 `dirname(__DIR__)`）
     */
    public static function register(?string $baseDir = null): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        // ⚠️ `base_path()` 依赖容器（`app()->basePath()`）→ 容器起来之前调它会炸；所以优先用调用方传的 `$baseDir`，兜底才从本文件位置反推包根目录（不是宿主项目根 —— 包自己不知道宿主在哪）。
        $base = $baseDir;
        if ($base === null || $base === '') {
            try {
                $base = base_path();
            } catch (\Throwable $e) {
                $base = dirname(__DIR__, 2);
            }
        }

        self::$addonsDir = rtrim($base, '/').'/addons';

        spl_autoload_register([self::class, 'load']);
    }

    /** autoloader 本体：只处理 `Addons\` 前缀，其余类一律放行（交给 composer）。 */
    public static function load(string $class): void
    {
        if (! str_starts_with($class, 'Addons\\')) {
            return;
        }
        if (self::$addonsDir === null) {
            return;
        }

        $rel = str_replace('\\', '/', substr($class, 7)).'.php';
        if (! preg_match('#^([^/]+)/(.+)$#', $rel, $m)) {
            return;
        }

        [, $segment, $rest] = $m;

        // 1) 直接候选：命名空间段反推目录名（kebab 是主形态，snake / 全小写 / 原样是历史形态）
        foreach (self::directCandidates($segment) as $dir) {
            if (self::requireClassFile($dir, $rest)) {
                return;
            }
        }

        // 2) 兜底：扫一遍 addons/，按 toStudly(目录名) 反查（目录名与 addon.json 的 name 不一致时才会走到这里）
        foreach (self::scannedDirs() as $studly => $dir) {
            if ($studly === $segment && self::requireClassFile($dir, $rest)) {
                return;
            }
        }
    }

    /**
     * 命名空间段 → 候选插件目录（绝对路径）。1. kebab（主形态）：`SocialLogin` → `social-login` —— 与 `AddonManifest::toStudly()` 互逆；2. 原样：目录名与命名空间段完全一致。
     *
     * @return array<int,string>
     */
    private static function directCandidates(string $segment): array
    {
        $out = [];
        foreach ([Str::kebab($segment), $segment] as $guess) {
            if ($guess !== '' && ! isset($out[$guess])) {
                $out[$guess] = self::$addonsDir.'/'.$guess;
            }
        }

        return array_values($out);
    }

    /**
     * 插件目录 → 类文件。命中则 require 并返回 true。⚠️ 三种布局都试：裸 PSR-4 / `src/` 子目录 / `app/` 子目录。
     */
    private static function requireClassFile(string $dir, string $rest): bool
    {
        foreach ([$dir.'/'.$rest, $dir.'/src/'.$rest, $dir.'/app/'.$rest] as $file) {
            if (is_file($file)) {
                require_once $file;

                return true;
            }
        }

        return false;
    }

    /**
     * 扫 `addons/` → 命名空间段（Studly）→ 目录绝对路径。⚠️ 罕见兜底：平时不会命中 —— 留给「目录名与命名空间段对不上」的插件。
     *
     * @return array<string,string>
     */
    private static function scannedDirs(): array
    {
        if (self::$scanned !== null) {
            return self::$scanned;
        }

        self::$scanned = [];

        foreach (glob(self::$addonsDir.'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            self::$scanned[AddonManifest::toStudly($name)] = $dir;
        }

        return self::$scanned;
    }
}
