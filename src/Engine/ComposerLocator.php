<?php

namespace LinkAdmin\AddonEngine\Engine;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/** composer 可执行文件的**唯一定位口径**（引擎内）—— 引擎里调 composer 的每条路径都走这里。 */
final class ComposerLocator
{
    /** 找 composer 二进制；找不到返回 null。 */
    public static function locate(): ?string
    {
        // 1. ENV 覆盖（`COMPOSER_BIN_PATH` 优先；`COMPOSER_BINARY` = 老部署用的另一个名字，两个都认）
        foreach (['COMPOSER_BIN_PATH', 'COMPOSER_BINARY'] as $envKey) {
            $envPath = (string) (getenv($envKey) ?: '');
            if ($envPath !== '' && is_executable($envPath)) {
                return $envPath;
            }
        }

        // 2. `which composer`
        try {
            $which = new Process(['which', 'composer']);
            $which->setTimeout(5);
            $which->run();
            if ($which->isSuccessful()) {
                $path = trim($which->getOutput());
                if ($path !== '' && is_executable($path)) {
                    return $path;
                }
            }
        } catch (\Throwable $e) {
            // 不中断 —— 下面还有硬编码回退；但记一条，免得 PATH 坏了都没人知道
            Log::debug('[addon-composer] `which composer` 执行失败：'.$e->getMessage());
        }

        // 3. 常见 PATH 硬编码
        foreach (self::knownPaths() as $path) {
            if ($path !== '' && is_executable($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * 补全子进程环境变量 —— ⚠️ PHP-FPM / queue worker 不继承 shell 的 PATH。
     */
    public static function processEnv(): array
    {
        $env = $_ENV + getenv() ?: [];

        $pathAdditions = [
            '/usr/local/bin', '/usr/bin', '/bin', '/usr/sbin', '/sbin',
            '/opt/homebrew/bin', '/opt/homebrew/sbin',
        ];
        $home = $_SERVER['HOME'] ?? getenv('HOME') ?: '';
        if ($home !== '') {
            $pathAdditions[] = $home.'/.composer/vendor/bin';
            $pathAdditions[] = $home.'/.local/bin';
        }

        $currentPath = (string) ($env['PATH'] ?? '');
        $env['PATH'] = implode(':', array_unique(array_merge($pathAdditions, explode(':', $currentPath))));

        return $env;
    }

    /** @return array<int,string> */
    private static function knownPaths(): array
    {
        $home = $_SERVER['HOME'] ?? getenv('HOME') ?: '';

        return [
            '/usr/local/bin/composer',
            '/usr/bin/composer',
            '/opt/homebrew/bin/composer',
            $home.'/.composer/vendor/bin/composer',
            $home.'/.local/bin/composer',
        ];
    }
}
