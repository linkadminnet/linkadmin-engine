<?php

namespace LinkAdmin\AddonEngine\Engine;

/**
 * addon 的前端产物描述（解析自 addon.json 的 `frontend` 段）；产物落位：dist/admin|web → public/addons/<name>/<端>/app/（SPA 入口），dist/assets → public/addons/<name>/assets/（共用 chunk）。
 * ⚠️ 通道段里除「有没有」之外的字段（entry / manifest / indexHtml / auth）全仓无读者 → 只留两个 bool。
 */
class FrontendSpec
{
    public function __construct(
        public string $buildDir = 'frontend/dist',
        public string $adminPublishSubdir = 'admin/app',
        public string $webPublishSubdir = 'web/app',
        public string $assetsPublishSubdir = 'assets',
        /** addon.json 的 `frontend.admin` 段存在（声明了 admin 端产物）。 */
        public bool $hasAdmin = false,
        /** addon.json 的 `frontend.web` 段存在（声明了 web 端产物）。 */
        public bool $hasWeb = false,
    ) {}

    /**
     * 解析 addon.json 的 `frontend` 段；该段缺失时返回 null（调用方按「没有前端产物」处理，不需要哨兵对象）。
     *
     * @param  array<string, mixed>  $raw
     */
    public static function fromArray(array $raw): ?self
    {
        if ($raw === []) {
            return null;
        }

        return new self(
            buildDir: (string) ($raw['buildDir'] ?? 'frontend/dist'),
            adminPublishSubdir: (string) ($raw['adminPublishSubdir'] ?? 'admin/app'),
            webPublishSubdir: (string) ($raw['webPublishSubdir'] ?? 'web/app'),
            assetsPublishSubdir: (string) ($raw['assetsPublishSubdir'] ?? 'assets'),
            hasAdmin: isset($raw['admin']) && is_array($raw['admin']),
            hasWeb: isset($raw['web']) && is_array($raw['web']),
        );
    }

    public function hasAnyChannel(): bool
    {
        return $this->hasAdmin || $this->hasWeb;
    }

    public function absoluteBuildDir(string $addonPath): string
    {
        return $addonPath.'/'.$this->buildDir;
    }

    /** publish 子路径（3 个独立位置：admin / web / assets），都相对 addon 根，与主项目 public/static/ 4+1 层同构。 */
    public function adminPublishSubpath(): string
    {
        return $this->adminPublishSubdir;
    }

    public function webPublishSubpath(): string
    {
        return $this->webPublishSubdir;
    }

    public function assetsPublishSubpath(): string
    {
        return $this->assetsPublishSubdir;
    }
}
