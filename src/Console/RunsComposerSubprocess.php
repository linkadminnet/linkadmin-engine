<?php

namespace LinkAdmin\AddonEngine\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use LinkAdmin\AddonEngine\Engine\ComposerLocator;
use Symfony\Component\Process\Process;

/**
 * Console 子进程调 composer 的标准 helper。
 * ⚠️ 命令一律用 `array` 形式传（避免 shell 注入）；`timeout 0` —— composer 子任务可能很慢。
 */
trait RunsComposerSubprocess
{
    /**
     * 解析 `addons/<n>/composer.json`，取顶层 `name` 字段并校验 packagist 格式。
     * 失败：`$this->error()` + 返回 null（常见人为错误，曝光给 addon 作者）。
     */
    private function readComposerPackageName(string $composerJson): ?string
    {
        $raw = @file_get_contents($composerJson);
        if ($raw === false) {
            $this->error(__('linkadmin-engine::common.Cannot read composer.json: :path', [
                'path' => $composerJson,
            ]));

            return null;
        }

        $data = json_decode($raw, true);
        if (! is_array($data) || ! isset($data['name']) || ! is_string($data['name'])) {
            $this->error(__('linkadmin-engine::common.:path is invalid, or the string field name is missing', [
                'path' => $composerJson,
            ]));

            return null;
        }

        $name = $data['name'];
        // packagist 命名: <vendor>/<name>，字母数字 + . _ -
        if (! preg_match('#^[A-Za-z0-9][A-Za-z0-9._-]*[A-Za-z0-9]/[A-Za-z0-9][A-Za-z0-9._-]*[A-Za-z0-9]$#', $name)) {
            $this->error(__('linkadmin-engine::common.The name field [:name] in composer.json is not a valid packagist package name', [
                'name' => $name,
            ]));

            return null;
        }

        return $name;
    }

    /**
     * 跑 composer 子进程（流式输出），返回 exit code。
     * ⚠️ PHP-FPM / queue worker 没继承 shell PATH → composer wrapper（`#!/usr/bin/env php`）找不到 php，得自己把常用 bin 目录补进子进程 PATH（见 `ComposerLocator::processEnv()`）。
     *
     * @param  string|null  $composerBin  已定位的 composer 二进制；null = 自己找（调用方已定位过就传进来，别重复定位）
     */
    private function runComposerProcess(array $args, ?string $composerBin = null): int
    {
        $composerBin ??= $this->findComposerBinary();
        if ($composerBin === null) {
            Log::error(
                '[RunsComposerSubprocess] composer binary not found. '
                .'Set COMPOSER_BIN_PATH env or install composer to one of: '
                .'/usr/local/bin/composer, /opt/homebrew/bin/composer, ~/.composer/vendor/bin/composer, ~/.local/bin/composer. '
                .'Addons/Composer integration broken until fixed.'
            );
            $this->error(__('linkadmin-engine::common.Cannot find the composer executable (set the COMPOSER_BIN_PATH environment variable, or install composer into PATH)'));

            return 127;
        }

        $cmd = array_merge([$composerBin], $args);
        $process = new Process($cmd, base_path(), $this->buildProcessEnv(), null, 0);
        $process->run(function ($type, $buffer): void {
            $this->output->write($buffer);
        });
        $exit = $process->getExitCode() ?? Command::FAILURE;

        if ($exit !== 0) {
            Log::warning('[RunsComposerSubprocess] composer command failed', [
                'cmd' => $cmd,
                'cwd' => base_path(),
                'exit' => $exit,
                'stderr' => $process->getErrorOutput(),
                'stdout' => $process->getOutput(),
            ]);
        }

        return $exit;
    }

    /**
     * 摘掉根 composer.json 里「指向已不存在 addon」的 require 条目 —— 独立入口。
     * ⚠️ 根 require 里的 `linkadmin/addon-xxx` 靠 path repo 解析成本地包 —— 只要一个 addon 目录不在，composer 的任何解析都会失败 → 装任何 addon 直接退出码 2。
     *
     * @return bool 是否真的摘掉了东西（false = 无残留 / 没找到 composer）
     */
    protected function pruneStaleAddonRequirements(): bool
    {
        $missing = $this->staleAddonRequirements();
        if ($missing === []) {
            return false;   // 没有残留 → 不起 composer 子进程（省 4~6 秒）
        }

        $composerBin = $this->findComposerBinary();
        if ($composerBin === null) {
            Log::warning(
                '[RunsComposerSubprocess] 找不到 composer 可执行文件 —— 根 composer.json 里的'
                .'残留 require 条目清不掉：'.implode(', ', $missing)
            );
            $this->warn(__('linkadmin-engine::common.Cannot find the composer executable — the stale require entries in the root composer.json cannot be removed: :packages', [
                'packages' => implode(', ', $missing),
            ]));

            return false;
        }

        $this->warn(__('linkadmin-engine::common.Removing require entries that point to missing addons: :packages', [
            'packages' => implode(', ', $missing),
        ]));

        // 子进程本身交给 runComposerProcess()（流式输出 + 失败进日志）；这里只管「找到 bin / 返回 bool」
        $exit = $this->runComposerProcess(
            array_merge(['remove'], $missing, ['--no-interaction', '--ignore-platform-req=php']),
            $composerBin,
        );
        if ($exit !== 0) {
            $this->warn(__('linkadmin-engine::common.Failed to remove the stale require entries (exit code :exit) — the root composer.json may still contain packages that cannot be resolved', [
                'exit' => $exit,
            ]));

            return false;
        }

        return true;
    }

    /**
     * 根 composer.json 里当前解析不了的 `linkadmin/*` require 条目。
     * ⚠️ 不能只看 `addons/*` —— 引擎包自己绝不能被摘（`readOwnPackageName()` 兜底）。
     *
     * @return string[] 摘不掉的包名
     */
    private function staleAddonRequirements(): array
    {
        $rootJson = base_path('composer.json');
        if (! is_file($rootJson)) {
            return [];
        }

        $data = json_decode((string) @file_get_contents($rootJson), true);
        if (! is_array($data)) {
            return [];
        }

        $addonRequires = array_values(array_filter(
            array_keys((array) ($data['require'] ?? [])),
            fn (string $n) => str_starts_with($n, 'linkadmin/')
        ));
        if ($addonRequires === []) {
            return [];
        }

        $available = $this->collectResolvablePackageNames($data);

        // ★ 兜底:引擎包自己绝不能被摘掉 —— 摘掉自己 = vendor 里没了 = 之后每个 artisan 命令都 Class not found。
        $self = $this->readOwnPackageName();
        if ($self !== null) {
            $available[] = $self;
        }

        return array_values(array_filter(
            $addonRequires,
            fn (string $n) => ! in_array($n, $available, true)
        ));
    }

    /**
     * root composer.json 配置的 path 仓库里当前真实存在的包名。
     * 逐个 path repo 展开 url 再 glob 其下的 `composer.json` 取 `name` —— 这正是 composer 自己判定「这个包还能不能被解析」的依据。
     *
     * @return string[]
     */
    private function collectResolvablePackageNames(array $rootData): array
    {
        $urls = [];
        foreach ((array) ($rootData['repositories'] ?? []) as $repo) {
            if (! is_array($repo) || ($repo['type'] ?? null) !== 'path') {
                continue;
            }
            $url = trim((string) ($repo['url'] ?? ''));
            if ($url !== '') {
                $urls[] = $url;
            }
        }

        $names = [];
        foreach ($urls as $url) {
            foreach (glob($this->absoluteRepoPath($url).'/composer.json') ?: [] as $file) {
                $j = json_decode((string) @file_get_contents($file), true);
                if (is_array($j) && ! empty($j['name'])) {
                    $names[] = (string) $j['name'];
                }
            }
        }

        return $names;
    }

    /**
     * path repo 的 url → 绝对路径（相对路径落到 `base_path()`）。
     * ⚠️ url 里的 `*` 要原样保留 —— 它是 glob 的通配符（`./addons/*`）。
     */
    private function absoluteRepoPath(string $url): string
    {
        $url = str_replace('\\', '/', trim($url));
        if (str_starts_with($url, './')) {
            $url = substr($url, 2);
        }
        $url = rtrim($url, '/');

        return str_starts_with($url, '/') ? $url : base_path($url);
    }

    /**
     * 本引擎包自己的 composer 包名（包根 composer.json 的 `name`）。
     * ⚠️ 装成 vendor 包或 path repo 软链时 `__DIR__` 都在 `<pkg>/src/Console` → 两次 dirname 即包根。
     */
    private function readOwnPackageName(): ?string
    {
        $file = dirname(__DIR__, 2).'/composer.json';
        if (! is_file($file)) {
            return null;
        }
        $j = json_decode((string) @file_get_contents($file), true);

        return is_array($j) && ! empty($j['name']) ? (string) $j['name'] : null;
    }

    /**
     * 找 composer 二进制（4 步回退链）。
     * ⚠️ 口径统一在 {@see ComposerLocator} —— 市场安装流程（`AddonLifecycleService`）也调它，两边必须同一条链。
     */
    private function findComposerBinary(): ?string
    {
        return ComposerLocator::locate();
    }

    private function buildProcessEnv(): array
    {
        return ComposerLocator::processEnv();
    }
}
