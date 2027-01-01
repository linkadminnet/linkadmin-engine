<?php

namespace LinkAdmin\AddonEngine\Engine;

use Composer\InstalledVersions;

/**
 * 插件「composer 第三方依赖装没装」的体检。⚠️ 插件自带 `composer.json` 时，第三方 SDK（如 `yansongda/laravel-pay`）**由 `composer require` 现场拉**（根 manifest 不写插件的 SDK）；而**源码自带**的插件通常被直接 enable → SDK 从来没被拉过 → 插件一跑就 `Class "xxx" not found`（**只有日志里一行 warning**，后台看不出来）。
 * ⇒ 体检结果用在**启用期**：缺依赖就**阻断启用**并提示「重装插件」（`addon:install` 会 `composer require` 把 SDK 连带拉上）。
 */
class AddonComposerDependencyChecker
{
    /**
     * 该插件**没装**的第三方依赖（包名数组）。
     * ⚠️ 判据 = 插件自己的 `composer.json` 的 `require` 段里除 php / ext-* 外的包是否都进了 vendor（插件自身是 path 包，不在 require 段里）。
     *
     * @return string[] 空数组 = 没声明第三方依赖 / 都装了
     */
    public function missing(string $addonPath): array
    {
        $composerJson = rtrim($addonPath, '/').'/composer.json';
        if (! is_file($composerJson)) {
            return [];   // 没有 composer.json = 零第三方依赖
        }

        $manifest = json_decode((string) file_get_contents($composerJson), true);
        if (! is_array($manifest)) {
            return [];
        }

        $missing = [];
        foreach (array_keys((array) ($manifest['require'] ?? [])) as $package) {
            $package = (string) $package;

            // php 版本约束 / 扩展不是 composer 包 → 不参与体检
            if ($package === 'php' || str_starts_with($package, 'ext-') || str_starts_with($package, 'lib-')) {
                continue;
            }

            if (! $this->isInstalled($package)) {
                $missing[] = $package;
            }
        }

        return $missing;
    }

    /**
     * 这个包装进 vendor 了没。
     * ⚠️ **用 Composer 的运行时 API，不读 `vendor/composer/installed.json`**（那个文件 300+ KB，每次请求 json_decode 一次要 ~0.5~1 ms）；`Composer\InstalledVersions` 读的是 `installed.php`，**autoloader 本来就加载了它**（零额外 I/O、零 json_decode），查询是 O(1) 的 isset。
     */
    private function isInstalled(string $package): bool
    {
        if (! class_exists(InstalledVersions::class)) {
            return true;   // 判不了就当装上了（别凭猜测报「依赖未安装」）
        }

        return InstalledVersions::isInstalled($package);
    }
}
