<?php

namespace LinkAdmin\AddonEngine\Engine;

use FilesystemIterator;
use Illuminate\Support\Facades\Log;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

/**
 * 插件包的落地 IO —— 引擎内唯一一份（addon:bootstrap 与市场生命周期服务共用）。⚠️ 零 DB / 零 Artisan：addon:bootstrap 要在表还没建的 fresh clone 上反复执行且完全无副作用。
 */
final class AddonPackageIo
{
    /**
     * 在解压目录里找含 addon.json 的「根」（兼容 ZIP 把所有内容包一层的情况）：$dir/addon.json 存在 → 返 $dir；否则扫一级子目录取第一个含 addon.json 的。
     */
    public static function locateAddonRoot(string $dir): ?string
    {
        if (is_file($dir.'/addon.json')) {
            return $dir;
        }

        foreach (scandir($dir) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $candidate = $dir.'/'.$e;
            if (is_dir($candidate) && is_file($candidate.'/addon.json')) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * 递归删目录 —— 软链只摘链本身（顶层与嵌套都判），真身一个字节都不动。⚠️ Laravel 的 File::deleteDirectory() 会跟随软链把目标目录里的真实文件删光 → 开发态 addons/<插件> 是指向插件仓的软链，直接删 = 把插件仓源码清空。
     */
    public static function removeDirectory(string $dir): void
    {
        if (is_link($dir)) {
            @unlink($dir);

            return;
        }
        if (! is_dir($dir)) {
            return;
        }

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isLink()) {
                @unlink($item->getPathname());

                continue;
            }
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    /** classmap 里是否还有这个插件的类条目（只在「需要判断」时调用 —— 整个 classmap 读一次不算便宜）。 */
    public static function classmapHasAddon(string $name): bool
    {
        $file = base_path('vendor/composer/autoload_classmap.php');
        if (! is_file($file) || ! is_readable($file)) {
            return false;
        }

        $prefix = 'Addons\\'.AddonManifest::toStudly($name).'\\';

        try {
            $map = require $file;
        } catch (Throwable $e) {
            return false;
        }

        if (! is_array($map)) {
            return false;
        }

        foreach ($map as $class => $path) {
            if (str_starts_with((string) $class, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * ZIP → 目录。zip-slip 防护取两套判据的并集：① 条目名黑名单（空名 / NUL / 绝对路径 / 盘符 / 反斜杠开头 / 裸 .. 段）；② 落地路径的 realpath 包含校验（防目录里已有软链把写入带出去）。⚠️ 用 extractTo() 写盘（保住包里的可执行位）—— 逐条 file_put_contents 会丢 mode。
     */
    public static function extractZip(string $zipPath, string $targetDir): void
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP 缺 ext-zip，无法解包');
        }

        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException(__('linkadmin-engine::lifecycle.Cannot open the ZIP: :path', [
                'path' => $zipPath,
            ]));
        }

        try {
            // ⚠️ 根与条目父目录用同一套解析口径（都走 resolveExistingParent），否则目标根含软链时会误判越界
            $checkRoot = self::resolveExistingParent($targetDir);

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = (string) ($stat['name'] ?? '');

                if ($name === '' || str_contains($name, "\0")
                    || str_starts_with($name, '/') || str_starts_with($name, '\\')
                    || preg_match('#^[A-Za-z]:#', $name) === 1
                    || in_array('..', preg_split('#[/\\\\]#', $name) ?: [], true)) {
                    throw new RuntimeException(__('linkadmin-engine::lifecycle.ZIP contains an illegal path: :path', [
                        'path' => $name,
                    ]));
                }

                $dest = $targetDir.'/'.$name;
                $base = self::resolveExistingParent(dirname($dest));

                // 最终落地路径必须在 $checkRoot 之内（按路径边界比，别让 `/x` 认下 `/xy`）
                if ($base !== $checkRoot && ! str_starts_with($base, rtrim($checkRoot, '/').'/')) {
                    throw new RuntimeException(__('linkadmin-engine::lifecycle.ZIP extraction path is out of bounds: :path', [
                        'path' => $name,
                    ]));
                }
            }

            if (! is_dir($targetDir) && ! @mkdir($targetDir, 0755, true) && ! is_dir($targetDir)) {
                throw new RuntimeException('无法创建解包目录：'.$targetDir);
            }

            if (! $zip->extractTo($targetDir)) {
                throw new RuntimeException('解包失败');
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * 目录路径 → 「已存在的最深祖先的真实路径 + 剩下还没建的段」。⚠️ 预扫描时父目录还没建出来 → realpath() 返 false；此时若直接拿字面路径去比，目标根只要含软链（如 macOS 的 /tmp → /private/tmp）就会被误判成越界。
     */
    private static function resolveExistingParent(string $parent): string
    {
        $pending = [];
        $probe = $parent;

        while (true) {
            $real = realpath($probe);
            if ($real !== false) {
                return $pending === [] ? $real : rtrim($real, '/').'/'.implode('/', array_reverse($pending));
            }

            $up = dirname($probe);
            if ($up === $probe) {
                return $parent;   // 一路到根都解析不了 → 退回字面路径
            }
            $pending[] = basename($probe);
            $probe = $up;
        }
    }

    /**
     * 跑一次 composer 子进程 —— 定位与 env 补全统一走 {@see ComposerLocator}。
     * @param  array<int,string>  $args  composer 参数（不含二进制本身）
     * @param  bool  $noScripts  是否追加 `--no-scripts`（`addon:bootstrap` 用它防递归）
     * @param  int  $timeout  子进程超时（秒）
     * @return bool|null null = 找不到 composer 二进制（调用方自己决定 warn 还是 error）；true / false = 跑成功 / 失败
     */
    public static function runComposer(array $args, bool $noScripts = false, int $timeout = 300): ?bool
    {
        $bin = ComposerLocator::locate();
        if ($bin === null) {
            return null;
        }

        $cmd = array_merge([$bin], $args);
        if ($noScripts) {
            $cmd[] = '--no-scripts';
        }

        try {
            $process = new Process($cmd, base_path(), ComposerLocator::processEnv(), null, $timeout);
            $process->run();
        } catch (Throwable $e) {
            Log::warning('[addon-composer] composer 子进程异常: '.$e->getMessage(), ['cmd' => $cmd]);

            return false;
        }

        if (! $process->isSuccessful()) {
            Log::warning('[addon-composer] composer 命令失败', [
                'cmd' => $cmd,
                'exit' => $process->getExitCode(),
                'stderr' => $process->getErrorOutput(),
                'stdout' => $process->getOutput(),
            ]);

            return false;
        }

        return true;
    }
}
