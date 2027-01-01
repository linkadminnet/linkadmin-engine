<?php

namespace LinkAdmin\AddonEngine\Market;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LinkAdmin\AddonEngine\Engine\AddonAbilityChecker;
use LinkAdmin\AddonEngine\Engine\AddonCompatibility;
use LinkAdmin\AddonEngine\Engine\AddonDependencyChecker;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use LinkAdmin\AddonEngine\Engine\AddonManifest;
use LinkAdmin\AddonEngine\Engine\AddonPackageIo;
use LinkAdmin\AddonEngine\Engine\AddonRegistrar;
use LinkAdmin\AddonEngine\Engine\AddonPlatform;
use LinkAdmin\AddonEngine\Engine\AddonRequires;
use LinkAdmin\AddonEngine\Engine\AddonRulesDefinition;
use LinkAdmin\AddonEngine\Engine\AddonSeedRunner;
use LinkAdmin\AddonEngine\Engine\HostContracts;
use LinkAdmin\AddonEngine\Engine\VersionConstraint;
use LinkAdmin\AddonEngine\Exceptions\AddonInstallException;
use LinkAdmin\AddonEngine\Exceptions\AddonRuleFormatException;
use LinkAdmin\AddonEngine\Exceptions\AddonUninstallException;
use LinkAdmin\AddonEngine\Exceptions\MarketException;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * 插件生命周期编排服务（装 / 升 / 卸）。失败时抛 {@see AddonInstallException} / {@see AddonUninstallException}，并尽量把中间产物（staging / 已解压目录）清干净。
 */
class AddonLifecycleService
{
    /** 依赖策略：**不装任何依赖**（只提示缺哪些）—— CLI 默认。 */
    public const DEP_PLAN_NONE = 'none';

    /** 依赖策略：**自动装全部可安装的依赖** —— 安装向导用（无人值守，没弹窗可选）。 */
    public const DEP_PLAN_AUTO = 'auto';

    // ── 安装渠道（`POST /v1/market/valid` 的 `channel` 参数）────────────────
    // ⚠️ 渠道决定「是否走包的合规校验」（市场端按插件 config.php 的 `valid_<渠道>` 开关查）与「是否带凭据」—— `cli` / `upgrade` 必须带凭据（命令行不再支持免密装 / 升级插件）；新增渠道时市场端也要加同名开关（否则按「未知渠道 = 校验」处理）。

    /** 本地安装：后台上传 ZIP / 命令行装本地文件夹 —— 包可能来自任何渠道（**不要求凭据**：包在本地）。 */
    public const CHANNEL_LOCAL = 'local';

    /** 命令行安装：`addon:marketplace-install` 从市场取包（**必须带 API Key**）。 */
    public const CHANNEL_CLI = 'cli';

    /** 安装引导时安装：安装向导（首次安装的引导流程）里从市场取包（**免密 —— 唯一豁免**）。 */
    public const CHANNEL_WIZARD = 'wizard';

    /** 后台从市场安装：后台「插件管理」页点「安装」（浏览器会话 token）。 */
    public const CHANNEL_ADMIN = 'admin';

    /** 插件升级：把已装插件升到市场上的新版本（**必须带凭据**：API Key / 会话 token）。 */
    public const CHANNEL_UPGRADE = 'upgrade';

    /** staging 目录：下载的 ZIP 与解压产物。 */
    private const STAGING_DIR = 'app/addons-staging';

    /** 本地包缓存目录：`peek`（读依赖）下的包放这里，`install` / `upgrade` 命中就不再调市场。 */
    private const PACKAGE_CACHE_DIR = 'app/addons-staging/cache';

    /** 包缓存有效期（秒）—— 只为覆盖「读依赖 → 真安装」这一段，不做长期缓存。 */
    private const PACKAGE_CACHE_TTL = 1800;

    /** 备份目录：升级 / 卸载前的 `addons/<name>/` 副本（回收见 `addon:backup-prune`）。 */
    public const BACKUP_DIR = 'app/addons-backup';

    /** 当前安装链（插件名）—— 硬依赖递归安装时用来发现依赖循环。 */
    protected array $installStack = [];

    public function __construct(
        protected readonly AddonMarketClient $client,
        protected readonly AddonManager $manager,
        protected readonly MarketConfig $config,
        protected readonly HostContracts $host,
    ) {}

    public static function make(): self
    {
        return new self(
            AddonMarketClient::make(),
            app(AddonManager::class),
            // ⚠️ 市场地址写死（`MarketConfig::BASE_URL`）⇒ 构造期**不抛异常** —— 否则 installFromLocal（本地 ZIP 安装）这类不依赖市场的能力会 500。
            MarketConfig::current(),
            app(HostContracts::class),
        );
    }

    // ─────────────── 装 ───────────────

    /**
     * 从远端市场装插件。
     *
     * @param  string|null  $version  指定版本（null = 市场当前发布版）
     * @param  mixed  $depPlan  依赖安装策略（见类常量 DEP_PLAN_*）：'none' · 'auto' · string[]（按名单装，后台弹窗「用户勾选」的结果）
     * @param  bool  $enableSelf  依赖齐备时是否顺带启用本体
     * @return array{name:string, version:string, source:string, dependencies_installed:array<int,string>,
     *               dependencies_skipped:array<int,string>, missing_dependencies:array<string,string>,
     *               enabled:bool, warnings:array<int,string>}
     *
     * @throws AddonInstallException|MarketException
     */
    public function installFromMarket(
        string $name,
        ?string $token,
        ?string $version = null,
        mixed $depPlan = self::DEP_PLAN_NONE,
        bool $enableSelf = false,
        ?string $apiKey = null,
        string $channel = self::CHANNEL_CLI,
    ): array {
        // ⚠️ 名字进路径（staging / addons/<name>）→ 先过白名单（2026-11-26 安全修复）
        try {
            AddonManifest::assertValidName($name);
        } catch (Throwable $e) {
            throw new AddonInstallException($e->getMessage(), 'validate');
        }

        $this->guardNotInstalled($name);

        // 1) **定版** —— 调用方没给版本号时，问市场端要版本（`version` 空 = 当前发布版）。
        try {
            $version = $this->resolveVersion($name, $version, $token, $apiKey);
        } catch (AddonInstallException $e) {
            // ⚠️ **失败要进操作日志**（审计）—— 定版失败 = 装不上，与原先 `/info` 失败同一条记录。
            $this->logFailure('install', $name, 'resolve', $e);
            throw $e;
        }

        // ⚠️ 版本号也进路径（staging / 备份目录）→ 白名单（2026-11-26 安全修复）
        try {
            AddonManifest::assertValidVersion($version);
        } catch (Throwable $e) {
            throw new AddonInstallException($e->getMessage(), 'market');
        }

        // 2) 按 (name, version) 拿包（每个版本可能用不同 CDN）—— 先看本地缓存（`peek` 读依赖时已下过），命中就不再调市场
        $stagingZip = $this->stagingZipPath($name, $version);
        $this->useCachedPackage($name, $version, $token, $apiKey, $stagingZip, 'install', $channel);

        // 3) **落地前的兜底裁决** —— 包已在手上 → 带**实际 sha256** 给市场端比（`sha256_mismatch`，完整性这一层这才真正生效），权限 / 平台版本 / 升级来源也都在这一轮判（市场端规则唯一真源）；⚠️ 放在**落地之前** → 不合规直接阻断，不用回滚。
        $this->assertPackageValid(
            $name,
            $version,
            $channel,
            $this->packageSha256($stagingZip),
            $token,
            $apiKey,
        );

        // 4) **依赖** —— 按 $depPlan 装依赖（递归），再装本体；依赖的 `requires` 从**已下载的 ZIP 里 peek**（市场 API 不返回 addon.json），装不上的依赖**不阻断本体安装**，缺哪些如实回报。
        $depResult = $this->installDependencies($stagingZip, $name, $token, $depPlan, 'install', $apiKey, $channel);

        // 5) 解压 / 校验 / migrate / 落地 / 写表 / 同步菜单（共用 installStagedZip）
        try {
            $install = $this->installStagedZip($stagingZip, $name, $version, 'market');
        } catch (AddonInstallException $e) {
            $this->logFailure('install', $name, $e->stage, $e);
            throw $e;
        }

        return $this->finishInstall($name, $version, 'market', $depResult, $install['missing'], $install['missing_abilities'], $enableSelf);
    }

    /**
     * **定版** —— 调用方没给版本号时，问市场端要版本。⚠️ 这一轮**手上还没包** → sha256 那层跳过；市场端判不通过就地阻断（不下载）。
     */
    protected function resolveVersion(
        string $name,
        ?string $version,
        ?string $token,
        ?string $apiKey,
    ): string {
        // ⚠️ **版本已确定 → 原样用，直接去取包**（不再多问一端点）。
        $version = trim((string) $version);
        if ($version !== '') {
            return $version;
        }

        // ⚠️ **定版走 `/info`（查），不拿 `/valid` 顶** —— `/info` 返回的行顶层 `version` = **当前系统能用的那一版**（与 `/list` 表格显示的版本**同一口径**）→ 显示 = 实际；
        //    而 `/valid` 给的是 `release_version`（当前发布版，**不看系统版本兼容**），且它要带**本地文件算出的 sha256** 比完整性 → 定版时判不了，让它兼职定版就是**语义漂移**。
        try {
            $info = $this->client->info($name, $token, null, $apiKey);
        } catch (MarketException $e) {
            // ⚠️ **市场端的失败原样抛**（别包成 AddonInstallException）—— 401/403（登录过期）要原样冒到框架那层 → 才会返回 `auth_expired` → 前端弹登录窗；包成 422 就只剩一句「安装失败」。
            throw $e;
        } catch (\Throwable $e) {
            throw new AddonInstallException(__('linkadmin-engine::lifecycle.Failed to query the marketplace addon info: :msg', [
                'label' => $this->label($name),
                'msg' => $e->getMessage(),
            ]), 'market');
        }

        $resolved = trim((string) ($info['version'] ?? ''));
        if ($resolved === '') {
            throw new AddonInstallException(__('linkadmin-engine::lifecycle.Plugin :label is not found on the marketplace (not signed in / no permission / not published)', [
                'label' => $this->label($name),
            ]), 'market', is_array($info) ? $info : []);
        }

        return $resolved;
    }

    /**
     * 市场端拒绝时的**人话** —— 优先用它给的消息；没有就按原因码兜一句。
     *
     * @param  array{ok:bool, message:string, reason:string, version:string}  $verdict
     */
    protected function marketRejectMessage(string $name, array $verdict): string
    {
        // ⚠️ 市场端给的消息优先（那边是中文原文）—— 它没给才用引擎自己的兜底。
        $message = trim((string) ($verdict['message'] ?? ''));
        if ($message !== '') {
            return $message;
        }

        $reason = (string) ($verdict['reason'] ?? '');

        // ⚠️ **兜底文案走引擎的语言包** —— 引擎是带 en/zh 的可分发包，别在这里写死中文。
        return match ($reason) {
            'not_public' => __('linkadmin-engine::lifecycle.Plugin :name is not a public plugin and cannot be installed', [
                'name' => $this->label($name),
            ]),
            'paid_without_credential' => __('linkadmin-engine::lifecycle.Plugin :name is a paid plugin; provide a market account or API key', [
                'name' => $this->label($name),
            ]),
            'no_permission' => __('linkadmin-engine::lifecycle.You do not have permission to download plugin :name', [
                'name' => $this->label($name),
            ]),
            'version_not_allowed' => __('linkadmin-engine::lifecycle.The version of plugin :name is not within your authorized range', [
                'name' => $this->label($name),
            ]),
            'system_version_incompatible' => __('linkadmin-engine::lifecycle.Plugin :name is not compatible with the current system version', [
                'name' => $this->label($name),
            ]),
            'upgrade_source_incompatible' => __('linkadmin-engine::lifecycle.Plugin :name cannot be upgraded from the currently installed version', [
                'name' => $this->label($name),
            ]),
            'sha256_mismatch' => __('linkadmin-engine::lifecycle.The package integrity check for plugin :name failed (hash mismatch)', [
                'name' => $this->label($name),
            ]),
            'sha256_not_registered' => __('linkadmin-engine::lifecycle.The version of plugin :name has no registered package hash and cannot be verified', [
                'name' => $this->label($name),
            ]),
            'no_release_version' => __('linkadmin-engine::lifecycle.Plugin :name has no released version', [
                'name' => $this->label($name),
            ]),
            // ⚠️ **渠道要凭据** —— 命令行装 / 升级插件不再支持免密（免密只留给安装向导）。
            'credential_required' => __('linkadmin-engine::lifecycle.This installation channel requires a marketplace account or API key (password-free installs are only available for the installation wizard)', [
                'name' => $this->label($name),
            ]),
            // ⚠️ **市场不可达 ≠ 包不合规** —— 原来落进 default → 报「远端未通过包校验」，用户以为包坏了（实际是市场挂了，重试就好）。
            'market_unreachable' => __('linkadmin-engine::lifecycle.The marketplace service is unreachable, so the package could not be validated: :name@:version', [
                'name' => $this->label($name),
                'version' => (string) ($verdict['version'] ?? ''),
            ]),
            default => __('linkadmin-engine::lifecycle.The remote server did not pass the package validation: :name@:version', [
                'name' => $this->label($name),
                'version' => (string) ($verdict['version'] ?? ''),
            ]),
        };
    }

    /**
     * 从市场**取包但不装** —— 只为读到包内 `addon.json` 的依赖声明（**依赖的唯一权威来源 = 插件包自己的 `addon.json`**，市场 API 不返回它）。⚠️ 包**留在本地缓存里**（不删）→ 随后的 `install` / `upgrade` 命中缓存就不再下载。
     * @param  string|null  $version  指定版本（null = 市场当前发布版）
     * @return array{name:string, version:string, title:string, requires:array<string,string>, manifest:array<string,mixed>}
     * @throws AddonInstallException|MarketException
     */
    public function peekFromMarket(
        string $name,
        ?string $version = null,
        ?string $token = null,
        ?string $apiKey = null,
        string $channel = self::CHANNEL_ADMIN,
    ): array {
        // 1) 版本号（市场 info 不带包地址，但带当前发布版号）
        $info = $this->client->info($name, $token, $version, $apiKey);
        $version = (string) ($info['version'] ?? '');
        if ($version === '') {
            throw new AddonInstallException(__('linkadmin-engine::lifecycle.Plugin :label did not return a version number from the remote server', [
                'label' => $this->label($name),
            ]), 'market', $info);
        }

        // ⚠️ 名字 / 版本号都进路径（缓存文件名 / staging）→ 白名单（2026-11-26 安全修复）
        try {
            AddonManifest::assertValidName($name);
            AddonManifest::assertValidVersion($version);
        } catch (Throwable $e) {
            throw new AddonInstallException($e->getMessage(), 'market', $info);
        }

        // 2) 取包（先看本地缓存，没命中才下载）→ peek 包内 addon.json
        $cached = $this->cachedPackage($name, $version, $token, $apiKey, 'peek', $channel);
        try {
            $meta = $this->peekAddonJson($cached);
        } catch (Throwable $e) {
            // 包读不出来（坏包）→ 删掉缓存，下次重新下载
            $this->forgetCachedPackage($cached);

            throw $e;
        }

        return [
            'name' => $name,
            'version' => $version,
            'title' => (string) ($meta['title'] ?? ''),
            // ⚠️ 用引擎自己的解析器（`AddonRequires::parse`）—— 归一化约束（旧写法会报错）
            'requires' => AddonRequires::parse($meta['requires'] ?? []),
            'manifest' => $meta,
        ];
    }

    /**
     * 从本地上传的 ZIP 装插件。⚠️ **依赖仍从市场装** —— 本地包只提供本体。
     *
     * @param  string  $zipPath  本地 ZIP 包绝对路径
     * @param  mixed  $depPlan  依赖安装策略（见类常量 DEP_PLAN_*）
     * @param  bool  $enableSelf  依赖齐备时是否顺带启用本体
     * @return array{name:string, version:string, source:string, dependencies_installed:array<int,string>,
     *               dependencies_skipped:array<int,string>, missing_dependencies:array<string,string>,
     *               enabled:bool, warnings:array<int,string>}
     *
     * @throws AddonInstallException
     */
    public function installFromLocal(
        string $zipPath,
        ?string $token = null,
        mixed $depPlan = self::DEP_PLAN_NONE,
        bool $enableSelf = false,
    ): array {
        if (! is_file($zipPath)) {
            throw new AddonInstallException(__('linkadmin-engine::lifecycle.ZIP file does not exist: :path', [
                'path' => $zipPath,
            ]), 'extract');
        }

        // 1) 解压 + 读 addon.json 拿到 name/version（再判断是否已装）
        $meta = $this->peekAddonJson($zipPath);
        $name = $meta['name'] ?? '';
        $version = $meta['version'] ?? '';

        if ($name === '' || $version === '') {
            throw new AddonInstallException(__('linkadmin-engine::lifecycle.addon.json inside the ZIP is missing name/version'), 'validate', $meta);
        }

        // ⚠️ **name / version 白名单** —— 这两个值会**直接拼进路径**（staging / 备份目录）：ZIP 里写 `name = "../../public"` → **任意文件写 → RCE**；⚠️ 触发门槛低：本地 ZIP 装只要 `addon.json` 不写 `requires` 就**完全不调市场**，只需 admin.addon.install 权限。
        try {
            AddonManifest::assertValidName($name);
            AddonManifest::assertValidVersion($version);
        } catch (Throwable $e) {
            throw new AddonInstallException(
                __('linkadmin-engine::lifecycle.Plugin package addon.json validation failed: :message', [
                    'message' => $e->getMessage(),
                ]),
                'validate',
                $meta,
            );
        }

        $this->guardNotInstalled($name);

        // 1.4) **system 插件拒绝安装** —— 放在**市场合规闸门之前**（报错准，且不为一个装不上的插件去打扰市场）。
        $this->guardNotSystemAddon(
            (bool) ($meta['system'] ?? false),
            (string) ($meta['title'] ?? $name),
        );

        // 1.5) 兼容性预检（**不落任何文件**就能判的不达标 → 立刻阻断）。
        $this->guardPlatformCompatible(AddonPlatform::parse($meta), $name, $version);

        // 1.55) **包的合规闸门** —— 本地 ZIP 可能不是官网那一份 → 问市场端合不合规；⚠️ **allowOffline = true** —— 市场不可达时**放行**（本地安装不能因为市场挂了就没法用）。
        $marketReachable = $this->assertPackageValid(
            $name,
            $version,
            self::CHANNEL_LOCAL,
            $this->packageSha256($zipPath),
            $token,
            null,
            allowOffline: true,
        );

        // 1.6) **依赖** —— 按 $depPlan 装（依赖本体从市场来）；⚠️ 无论 $depPlan 是什么都要跑这一段：depPlan 决定「要不要**装**新插件」，而**磁盘上已有的依赖**需要的是「恢复登记 + 启用」；⚠️ **市场不可达（离线）→ 一个新依赖都不装**（依赖本体在市场上，取不到），没装的记成 skipped 报给用户。
        $depResult = $this->installDependencies(
            $zipPath,
            $name,
            $token,
            $marketReachable ? $depPlan : self::DEP_PLAN_NONE,
            'install',
            null,
            self::CHANNEL_LOCAL,
        );

        // 2) 拷到 staging（保留原始 zip 路径以便 finally 清理）
        $stagingZip = $this->stagingZipPath($name, $version);
        $this->ensureDir(dirname($stagingZip));
        if (! @copy($zipPath, $stagingZip)) {
            throw new AddonInstallException(
                __('linkadmin-engine::lifecycle.Cannot copy the ZIP to staging: :source → :target', [
                    'source' => $zipPath,
                    'target' => $stagingZip,
                ]),
                'extract',
            );
        }

        // 3) 解压 / 校验 / migrate / 落地 / 写表 / 同步菜单（共用 installStagedZip）
        try {
            $install = $this->installStagedZip($stagingZip, $name, $version, 'local');
        } catch (AddonInstallException $e) {
            $this->logFailure('install', $name, $e->stage, $e);
            throw $e;
        }

        return $this->finishInstall($name, $version, 'local', $depResult, $install['missing'], $install['missing_abilities'], $enableSelf, offline: ! $marketReachable);
    }

    /**
     * 把「本地包」（**目录** 或 **ZIP**）落地到 `addons/<name>/` —— **只落地，不注册**。⚠️ 落地 = 覆盖 `addons/<name>/`；若是**软链**（开发态指向插件仓）只 unlink 软链本身 —— 见 {@see removeDirectorySafely()}。
     * @return array{name:string, version:string}
     * @throws AddonInstallException
     */
    public function landLocalPackage(string $path): array
    {
        $path = trim($path);
        if ($path === '') {
            throw new AddonInstallException(__('linkadmin-engine::lifecycle.Plugin package path is empty'), 'validate');
        }

        $stagingExtract = null;

        try {
            // 1) 定位包根：目录直用；ZIP 先解到 staging
            if (is_dir($path)) {
                $root = realpath($path) ?: $path;
            } elseif (is_file($path) && strtolower((string) pathinfo($path, PATHINFO_EXTENSION)) === 'zip') {
                $stagingExtract = $this->stagingExtractPath('local', substr(sha1($path), 0, 12));
                $this->ensureDir($stagingExtract);
                AddonPackageIo::extractZip($path, $stagingExtract);
                $found = AddonPackageIo::locateAddonRoot($stagingExtract);
                if ($found === null) {
                    throw new AddonInstallException(__('linkadmin-engine::lifecycle.addon.json not found in the plugin package'), 'validate');
                }
                $root = $found;
            } else {
                throw new AddonInstallException(__('linkadmin-engine::lifecycle.Plugin package path does not exist: :path', [
                    'path' => $path,
                ]), 'validate');
            }

            // 2) 读 manifest + 白名单（name/version 会拼进路径）
            try {
                $manifest = AddonManifest::fromPath($root);
            } catch (Throwable $e) {
                throw new AddonInstallException(
                    __('linkadmin-engine::lifecycle.addon.json validation failed: :message', [
                        'message' => $e->getMessage(),
                    ]),
                    'validate',
                );
            }

            $name = (string) $manifest->name;
            $version = (string) $manifest->version;

            try {
                AddonManifest::assertValidName($name);
                AddonManifest::assertValidVersion($version);
            } catch (Throwable $e) {
                throw new AddonInstallException(
                    __('linkadmin-engine::lifecycle.Plugin package addon.json validation failed: :message', [
                        'message' => $e->getMessage(),
                    ]),
                    'validate',
                    ['manifest' => ['name' => $name, 'version' => $version]],
                );
            }

            // 3) 兼容性预检 —— 不达标时**一个字节都不落地**
            $incompat = AddonCompatibility::check($root, $manifest->platform);
            if ($incompat !== []) {
                throw new AddonInstallException(
                    __('linkadmin-engine::lifecycle.Plugin :label@:version is not compatible with the current system: :reasons', [
                        'label' => $this->label($name),
                        'version' => $version,
                        'reasons' => AddonCompatibility::summary($incompat),
                    ]),
                    'compat',
                );
            }

            // 3.2) **system 插件拒绝安装**
            $this->guardNotSystemAddon($manifest->system, $manifest->displayName());

            // 3.5) **包的合规闸门** —— 命令行装本地包（目录 / ZIP）→ 问市场端合不合规；⚠️ **只有「本地目录」没有包的哈希** → sha256 传 null；⚠️ **渠道 = local**（不是 cli）—— 本地包不在市场取包，市场只裁决「这个包合不合规」，凭据不是这条路的门槛。
            $isDirectory = is_dir($path);
            $this->assertPackageValid(
                $name,
                $version,
                self::CHANNEL_LOCAL,
                $isDirectory ? null : $this->packageSha256($path),
                null,
                null,
                sha256Optional: $isDirectory,
                // ⚠️ **allowOffline = true** —— 市场不可达时放行（命令行离线装本地包不能因为市场挂了就不行）
                allowOffline: true,
            );

            // 4) 落地（覆盖）—— ⚠️ **已启用的插件不覆盖**：落地会换掉正在跑的代码，而 enable/disable 的状态机还在「已启用」上 → 状态与文件对不上。
            $row = DB::table('sys_addon')->where('name', $name)->first();
            if ($row && (int) $row->status === 1) {
                throw new AddonInstallException(__('linkadmin-engine::lifecycle.Plugin :label is currently enabled; disable it first before installing a local package', [
                    'label' => $this->label($name),
                ]), 'validate');
            }

            $this->replaceAddonDirectory($this->manager->path($name), $root);

            return ['name' => $name, 'version' => $version];
        } finally {
            if ($stagingExtract !== null && is_dir($stagingExtract)) {
                File::deleteDirectory($stagingExtract);
            }
        }
    }

    /**
     * 删掉插件自己的表（`<name>_*` 前缀）+ 作废对应迁移台账 —— 供 CLI `--purge-tables` 用。⚠️ **不可逆**（表数据没了）；台账必须同步作废：表没了 = 迁移等于没跑过，台账不删的话重装时 Laravel 认为「已跑」→ 不再建表 → 插件页面 500。
     * @return array<int,string> 被删掉的表名
     */
    public function purgeTables(string $name): array
    {
        $migrationNames = $this->addonMigrationNames($this->manager->path($name));
        $dropped = $this->dropAddonTables($name);
        $this->forgetMigrationRecords($migrationNames, $dropped);

        return $dropped;
    }

    /**
     * 删一个目录 —— **软链只摘链本身，真身一个字节都不动**（实现见 {@see AddonPackageIo::removeDirectory()}）。⚠️ **为什么不能直接 `File::deleteDirectory()`**：它会**跟随软链**，逐个删掉**软链目标目录里的真实文件** → 开发态 `addons/<插件>` 指向插件仓 → 直接删 = **把插件仓的源码清空**。
     */
    protected function removeDirectorySafely(string $dir): void
    {
        AddonPackageIo::removeDirectory($dir);
    }

    /**
     * 用 `$sourceDir` 覆盖 `$addonDir`。⚠️ **软链安全**：见 {@see removeDirectorySafely()} —— 软链只摘链本身，真身不碰。
     */
    protected function replaceAddonDirectory(string $addonDir, string $sourceDir): void
    {
        $this->removeDirectorySafely($addonDir);

        $this->ensureDir(dirname($addonDir));
        File::copyDirectory($sourceDir, $addonDir);
    }

    /**
     * 装完的收尾：合并依赖失败原因 → 写操作日志 → 依赖齐备则顺带启用本体。
     *
     * @param  array{installed:array<int,string>, skipped:array<int,string>, failed?:array<string,string>}  $depResult
     * @param  array<string,string>  $missing  未满足的依赖「插件名 => 原因」
     * @param  array<string,string>  $missingAbilities  未满足的能力依赖「能力名 => 原因」
     */
    protected function finishInstall(
        string $name,
        string $version,
        string $source,
        array $depResult,
        array $missing,
        array $missingAbilities,
        bool $enableSelf,
        bool $offline = false,
    ): array {
        // ⚠️ 依赖**装上了但启用不了** → 如实回报（安装期不阻断），并带上真实原因
        foreach ((array) ($depResult['failed'] ?? []) as $depName => $reason) {
            $missing[(string) $depName] = (string) $reason;
        }

        $this->host->operationLogger()?->record(
            'install',
            'addons',
            ['label' => $name, 'version' => $version, 'source' => $source],
        );

        $enable = $this->enableSelfIfReady($name, $missing, $missingAbilities, $enableSelf);

        return [
            'name' => $name,
            'version' => $version,
            'source' => $source,
            'dependencies_installed' => $depResult['installed'],
            'dependencies_skipped' => $depResult['skipped'],
            'missing_dependencies' => $missing,
            'missing_abilities' => $missingAbilities,
            'enabled' => $enable['enabled'],
            'warnings' => $enable['warnings'],
            // ⚠️ **离线装标记** —— 市场不可达时放行的（没做完整性 / 权限 / 授权区间校验）→ 宿主据此告诉用户「市场恢复后建议重装一次」。
            'offline' => $offline,
        ];
    }

    /**
     * 依赖齐备 → 顺带启用本体；不齐 / 不要求启用 → 留在 status=0 并说明原因。
     *
     * @param  array<string,string>  $missing  未满足的依赖「插件名 => 原因」
     * @param  array<string,string>  $missingAbilities  未满足的能力依赖「能力名 => 原因」
     * @return array{enabled:bool, warnings:array<int,string>}
     */
    protected function enableSelfIfReady(string $name, array $missing, array $missingAbilities = [], bool $enableSelf = false): array
    {
        if (! $enableSelf) {
            return ['enabled' => false, 'warnings' => []];
        }

        if ($missing !== []) {
            return ['enabled' => false, 'warnings' => [
                __('linkadmin-engine::lifecycle.Dependencies are not ready, the plugin has not been enabled yet'),
            ]];
        }

        if ($missingAbilities !== []) {
            return ['enabled' => false, 'warnings' => [
                __('linkadmin-engine::lifecycle.Required capabilities are not ready, the plugin has not been enabled yet'),
            ]];
        }

        $exit = Artisan::call('addon:enable', ['addon' => $name]);
        if ($exit !== 0) {
            return ['enabled' => false, 'warnings' => [
                __('linkadmin-engine::lifecycle.Plugin was installed but enabling it failed: :message', [
                    'message' => trim(Artisan::output()),
                ]),
            ]];
        }

        return ['enabled' => true, 'warnings' => []];
    }

    /**
     * 列出某个**已安装**插件的演示（测试）数据种子 —— 只报告，不执行。⚠️ **只对已落地的插件有效** —— 判别靠 `class_implements()`，要求插件目录已在 `addons/<name>/` 且类可加载。
     * @return array<int,array{class:string, name:string, label:string, marked:bool}>
     */
    public function demoSeeders(string $name): array
    {
        $addonDir = $this->manager->path($name);
        if (! is_dir($addonDir)) {
            return [];
        }

        return app(AddonSeedRunner::class)->discoverDemo(
            $addonDir,
            $this->studlyNameOf($addonDir, $name),
        );
    }

    /**
     * 导入某个插件的**演示（测试）数据** —— 用户在安装结果里点了「导入测试数据」才走这条。⚠️ **幂等性由种子作者负责**；**单个种子失败不阻断其余种子**。
     * @return array{imported:array<int,string>, failed:array<int,string>}
     */
    public function importDemoData(string $name): array
    {
        $addonDir = $this->manager->path($name);
        if (! is_dir($addonDir)) {
            throw new AddonInstallException(__('linkadmin-engine::lifecycle.Plugin directory does not exist: addons/:name', [
                'name' => $name,
            ]), 'validate');
        }

        $result = app(AddonSeedRunner::class)->runDemo(
            $addonDir,
            $this->studlyNameOf($addonDir, $name),
        );

        return [
            'imported' => $result['imported'],
            'failed' => $result['failed'],
        ];
    }

    // ─────────────── 升 ───────────────

    /**
     * 升级插件到指定版本（失败时自动从备份回滚）。
     *
     * @param  mixed  $depPlan  依赖安装策略（见类常量 DEP_PLAN_*）
     * @return array{name:string, from:string, to:string, dependencies_installed:array<int,string>,
     *               missing_dependencies:array<string,string>, warnings:array<int,string>}
     *
     * @throws AddonInstallException|MarketException|AddonUninstallException
     */
    public function upgrade(
        string $name,
        string $toVersion,
        ?string $token,
        mixed $depPlan = self::DEP_PLAN_NONE,
        ?string $apiKey = null,
        string $channel = self::CHANNEL_UPGRADE,
    ): array {
        $addonDir = $this->manager->path($name);
        $label = $this->label($name);

        if (! is_dir($addonDir)) {
            throw new AddonInstallException(__('linkadmin-engine::lifecycle.Plugin :label is not installed', [
                'label' => $label,
            ]), 'validate');
        }

        // 1) 拿当前版本（读 addons/<name>/addon.json，不读 sys_addon.release_version）
        try {
            $current = AddonManifest::fromPath($addonDir)->version;
        } catch (Throwable $e) {
            throw new AddonInstallException(__('linkadmin-engine::lifecycle.Plugin :label has no version number (addon.json parsing failed)', [
                'label' => $label,
            ]), 'validate');
        }

        if (version_compare($toVersion, $current, '<=')) {
            throw new AddonInstallException(
                __('linkadmin-engine::lifecycle.Target version :toVersion is not higher than the current version :current', [
                    'toVersion' => $toVersion,
                    'current' => $current,
                ]),
                'validate',
            );
        }

        // 2) 取新版本包到 staging（先看本地缓存，命中就不再调市场）—— ⚠️ **平台的权限闸门在这一步**（`/download` 判权限 / 版本行 / 完整性登记）→ 不合规就地拒。
        $stagingZip = $this->stagingZipPath($name, $toVersion);
        $this->useCachedPackage($name, $toVersion, $token, $apiKey, $stagingZip, 'upgrade', $channel);

        // 3) 校验 staging 内 addon.json name/version 一致
        try {
            $meta = $this->peekAddonJson($stagingZip);
        } catch (Throwable $e) {
            $this->cleanupStagingZip($stagingZip);
            throw new AddonInstallException(__('linkadmin-engine::lifecycle.Upgrade package addon.json parsing failed: :message', [
                'message' => $e->getMessage(),
            ]), 'validate');
        }
        if (($meta['name'] ?? '') !== $name || ($meta['version'] ?? '') !== $toVersion) {
            $this->cleanupStagingZip($stagingZip);
            throw new AddonInstallException(
                __('linkadmin-engine::lifecycle.Upgrade package addon.json does not match the expectation (expected :name@:version)', [
                    'name' => $name,
                    'version' => $toVersion,
                ]),
                'validate',
                $meta,
            );
        }

        // 3.5) **落地前的兜底裁决** —— 包已在手上 → 带**实际 sha256** 给市场端比（`sha256_mismatch`，完整性这一层这才真正生效），平台版本 / 权限 / 授权区间 / 升级来源也都在这一轮判（市场端规则唯一真源）；⚠️ 放在**备份 / 覆盖旧版本之前** → 不合规直接阻断，旧版本原地不动（不用回滚）。
        $this->assertPackageValid(
            $name,
            $toVersion,
            $channel,
            $this->packageSha256($stagingZip),
            $token,
            $apiKey,
            $current,
        );

        // 4) 兼容性 + 依赖校验 —— **在覆盖旧版本之前**：解压到临时目录 → 读包内声明 → 不达标就阻断（旧版本原地不动）。
        $stagingExtract = $this->stagingExtractPath($name, $toVersion);
        try {
            if (is_dir($stagingExtract)) {
                File::deleteDirectory($stagingExtract);
            }
            AddonPackageIo::extractZip($stagingZip, $stagingExtract);

            $rootWithManifest = AddonPackageIo::locateAddonRoot($stagingExtract);
            if ($rootWithManifest === null) {
                throw new AddonInstallException(__('linkadmin-engine::lifecycle.addon.json not found in the upgrade package'), 'validate');
            }

            $newManifest = AddonManifest::fromPath($rootWithManifest);

            $incompat = AddonCompatibility::check($rootWithManifest, $newManifest->platform);
            if ($incompat !== []) {
                throw new AddonInstallException(
                    __('linkadmin-engine::lifecycle.Upgrade target :label@:version is not compatible with the current system: :reasons', [
                        'label' => $label,
                        'version' => $toVersion,
                        'reasons' => AddonCompatibility::summary($incompat),
                    ]),
                    'compat',
                );
            }

            // 4.05) **升级来源版本校验（包内声明兜底）** —— 目标版本声明「我兼容哪些旧版本」；⚠️ 市场端那一维已在步骤 3.5 判过（`upgrade_source_incompatible`），这里判的是**包内那份声明**（插件作者自己的契约，随包走）→ 市场不可达 / 市场端没给结论时，它是**唯一**的兜底；⚠️ 位置在**备份 / 覆盖之前** → 不达标时旧版本原地不动。
            $this->assertCompatibleConstraint($name, $toVersion, $current, $newManifest->compatible);

            // 5.1) 新版本可能**新增依赖** → 先按 $depPlan 把勾选的依赖装上，再校验还缺不缺；⚠️ 升级与安装语义不同：安装期缺依赖可「先装本体、后续补依赖」，升级对象**已在跑** → 仍然**阻断**；且**总是**跑依赖处理（depPlan 只决定装不装新插件）。
            $depResult = $this->installDependencies($stagingZip, $name, $token, $depPlan, 'upgrade', $apiKey, $channel);

            $missingDeps = $this->checker()->missing($newManifest->requires);
            if ($missingDeps !== []) {
                throw new AddonInstallException(
                    __('linkadmin-engine::lifecycle.Upgrade target :label@:version is missing required plugins: :dependencies', [
                        'label' => $label,
                        'version' => $toVersion,
                        'dependencies' => $this->checker()->summarizeMissing($missingDeps),
                    ]),
                    'dependency',
                );
            }

            // 5.2) **能力依赖校验** —— 同 `requires`：升级对象已在跑 → 缺能力**阻断**。
            $abilityChecker = app(AddonAbilityChecker::class);
            $missingAbilities = $abilityChecker->missing($newManifest->abilityRequires);
            if ($missingAbilities !== []) {
                throw new AddonInstallException(
                    __('linkadmin-engine::lifecycle.Upgrade target :label@:version is missing required capabilities: :capabilities', [
                        'label' => $label,
                        'version' => $toVersion,
                        'capabilities' => $abilityChecker->summarizeMissing($missingAbilities),
                    ]),
                    'dependency',
                );
            }
        } catch (AddonInstallException $e) {
            File::deleteDirectory($stagingExtract);
            $this->cleanupStagingZip($stagingZip);
            throw $e;
        } catch (Throwable $e) {
            File::deleteDirectory($stagingExtract);
            $this->cleanupStagingZip($stagingZip);
            throw new AddonInstallException(__('linkadmin-engine::lifecycle.Upgrade package validation failed: :message', [
                'message' => $e->getMessage(),
            ]), 'validate');
        }
        File::deleteDirectory($stagingExtract);

        // 6) 备份旧版 → addons-backup/<name>/<version>-<ts>/
        $backupDir = $this->stagingBackupPath($name, $current);
        $this->ensureDir(dirname($backupDir));
        if (! @File::copyDirectory($addonDir, $backupDir)) {
            throw new AddonInstallException(__('linkadmin-engine::lifecycle.Backup failed: :source → :target', [
                'source' => $addonDir,
                'target' => $backupDir,
            ]), 'fs');
        }

        // 7) 覆盖 addons/<name>/ —— ⚠️ **软链只摘链**（开发态指向插件仓）：真身是插件仓源码，删了就找不回来。
        try {
            $this->removeDirectorySafely($addonDir);
            AddonPackageIo::extractZip($stagingZip, $addonDir);
        } catch (Throwable $e) {
            $this->removeDirectorySafely($addonDir);
            @File::copyDirectory($backupDir, $addonDir);
            $this->cleanupStagingZip($stagingZip);
            throw new AddonInstallException(__('linkadmin-engine::lifecycle.Upgrade failed to apply: :message', [
                'message' => $e->getMessage(),
            ]), 'extract');
        }

        // 8) 校验覆盖后的 manifest
        try {
            AddonManifest::fromPath($addonDir);
        } catch (Throwable $e) {
            $this->rollbackTo($addonDir, $backupDir, $stagingZip);
            throw new AddonInstallException(__('linkadmin-engine::lifecycle.addon.json validation failed after the upgrade: :message', [
                'message' => $e->getMessage(),
            ]), 'validate');
        }

        // 9) ⚠️ 包的合规校验**已挪到 4.5**（覆盖之前）—— 不合规在那边就断了，磁盘上不会有半升级状态。

        // 10) ~ 13) 注册流程 —— 与 `addon:install` **同一套实现**（AddonRegistrar）；升级对象已在跑，所以策略与安装略有不同：种子失败只告警、写 status=1（保持启用）、资源强制重落地。
        $registrar = app(AddonRegistrar::class);

        // 10) 增量 migrate（先作废「台账说已跑、表却不在」的记录，再查退出码；已跑的 batch 不会重复）
        try {
            $registrar->migrate($name);
        } catch (Throwable $e) {
            // migrate 失败不回滚文件，但提示用户检查
            throw new AddonInstallException(__('linkadmin-engine::lifecycle.Migration failed (the files are already in place, please fix them manually): :message', [
                'message' => $e->getMessage(),
            ]), 'migrate');
        }

        // 10.5) 基线种子（扫 database/seeders/，只跑实现 BaselineSeeder 的）—— 与 `addon:install` 同一套机制（升级后基线数据也必须在位）。种子自己必须幂等。
        $entry = null;
        try {
            $upgraded = AddonManifest::fromPath($addonDir);
            $registrar->seedBaseline($name, $upgraded->studlyName);
            $entry = $upgraded->entry;
        } catch (Throwable $e) {
            // 不阻断升级：基线数据可以事后手工补跑
            Log::warning("[addon-seeders] {$name} upgrade seeder failed: ".$e->getMessage());
        }

        // 11) 更新 addons 表状态行（status=1 保持启用；版本号以磁盘上的 addon.json 为准，不写库）
        $registrar->upsertRow($name, 1);

        // 11.5) 配置播种（补齐新版本 config.php 新增的字段）—— **只补不存在的 key**：管理员改过的值不动。
        try {
            $seeded = $registrar->seedConfig($name);
            if ($seeded > 0) {
                Log::info("[addon-config] {$name} upgrade: seeded {$seeded} item(s)");
            }
        } catch (Throwable $e) {
            Log::warning("[addon-config] {$name} upgrade seeding failed: ".$e->getMessage());
        }

        // 12) menus + permissions 可能改了，重新 upsert
        try {
            $registrar->syncRules($name);
        } catch (AddonRuleFormatException $e) {
            // ⚠️ **格式错不兜底** —— 兜住的后果 = 插件升上去了但**菜单静默消失**（规则一行都没写）。
            throw new AddonInstallException(
                __('linkadmin-engine::lifecycle.Failed to parse the rules file of the plugin addon.json: :msg', [
                    'msg' => $e->getMessage(),
                ]),
                'validate'
            );
        } catch (Throwable $e) {
            // 同步失败不阻塞整个升级
            Log::warning("addon authoritative sync failed: {$name} - ".$e->getMessage());
        }

        // 12.5) 静态资源重新落地 —— 新版本往往带**新资源**，不重落地会 404；失败**不阻断升级**。
        //       外链形态下软链自动指向新版目录，实体副本形态会被换成软链。
        try {
            $assets = $registrar->publishAssets($name, true);
            Log::info("[addon-assets] {$name} upgrade: ".$assets['message']);
        } catch (Throwable $e) {
            Log::warning("[addon-assets] {$name} upgrade publish failed: ".$e->getMessage());
        }

        // 13) 缓存（引擎 + 菜单树 + 框架 optimize:clear）→ 加载插件入口 → 派「缓存已清」—— ⚠️ 与 install / enable / disable 同口径：入口加载必须排在派事件之前（新版本的监听器此刻才注册）。
        $registrar->flushCaches();
        if (($error = $registrar->optimizeClear()) !== null) {
            Log::warning("[addon] {$name} upgrade optimize:clear failed: ".$error);
        }
        $registrar->requireEntry($name, $entry);
        if (($error = $registrar->dispatchCacheCleared('upgrade', $name)) !== null) {
            Log::warning("[addon] {$name} upgrade CacheCleared dispatch failed: ".$error);
        }

        // 14) composer dump（**按需**：classmap 里还有这个插件的旧条目时才跑）
        $this->composerDumpAutoloadQuiet($name);

        $this->cleanupStagingZip($stagingZip);

        $this->host->operationLogger()?->record(
            'upgrade',
            'addons',
            ['label' => $name, 'from' => $current, 'to' => $toVersion],
        );

        return [
            'name' => $name,
            'from' => $current,
            'to' => $toVersion,
            'dependencies_installed' => $depResult['installed'],
            'missing_dependencies' => [],
            'warnings' => [],
        ];
    }

    // ─────────────── 卸 ───────────────

    /**
     * 卸载插件（删菜单 + 软删 addon 行 + 删目录 + 清理 published 资源）。
     *
     * @param  bool  $purgeTables  true = drop 该插件的表（如 crm_*）
     * @param  bool  $purgeConfig  true = 清该插件的配置（sys_addon_config 里的行）
     * @param  bool  $force  true = 有插件硬依赖 / 能力依赖它时照卸（透传 `addon:uninstall --force`）
     *
     * @throws AddonUninstallException
     */
    public function uninstall(string $name, bool $purgeTables = false, bool $purgeConfig = true, bool $force = false): void
    {
        $addonDir = $this->manager->path($name);
        $isOrphan = ! is_dir($addonDir);

        // 孤儿状态（addon 行还在，但 addons/<name>/ 目录被前一次失败 install 删了）→ 不拒绝，让用户能继续卸干净。
        if ($isOrphan) {
            Log::warning("addon uninstall: orphan state for {$name} (no addons/{$name} dir) — proceeding to clean residue");
        }

        $backupDir = null;

        try {
            // 1) 备份当前 addons/<name>/ 到备份目录（孤儿状态跳过：没源文件可备）
            $currentVersion = $isOrphan ? 'unknown' : AddonManifest::fromPath($addonDir)->version;
            if (! $isOrphan) {
                $backupDir = $this->stagingBackupPath($name, $currentVersion);
                $this->ensureDir(dirname($backupDir));
                File::copyDirectory($addonDir, $backupDir);
            }

            // 2) 调 addon:uninstall CLI —— 自动 disable + 删菜单 + 软删 add 表 + 触发 AddonUninstalled 事件；marketplace 只负责「文件物理删除」这一段。
            try {
                // 先 force-disable（CLI 要求 status≠1）
                $cur = DB::table('sys_addon')->where('name', $name)->first();
                if ($cur && (int) $cur->status === 1) {
                    Artisan::call('addon:disable', $force ? ['addon' => $name, '--force' => true] : ['addon' => $name]);
                }
                // 用户没勾「清除插件配置」→ 传 --keep-config，否则 CLI 无条件清、勾选项形同虚设。
                $uninstallParams = ['addon' => $name];
                if (! $purgeConfig) {
                    $uninstallParams['--keep-config'] = true;
                }
                if ($force) {
                    $uninstallParams['--force'] = true;
                }
                $exit = Artisan::call('addon:uninstall', $uninstallParams);
                if ($exit !== 0) {
                    // ⚠️ **把 CLI 的真实原因带出来** —— 只报「退出码 1」等于没告诉用户哪儿错了
                    $out = trim(Artisan::output());
                    throw new AddonUninstallException(
                        $out !== '' ? $out : __('linkadmin-engine::lifecycle.addon:uninstall CLI exit code :code', [
                            'code' => $exit,
                        ]),
                        'register',
                    );
                }
            } catch (Throwable $e) {
                throw new AddonUninstallException(
                    __('linkadmin-engine::lifecycle.addon:uninstall failed: :message', [
                        'message' => $e->getMessage(),
                    ]),
                    'register',
                );
            }

            // 3) 删 addons/<name>/ 目录（marketplace 独有）；⚠️ 迁移名必须在删目录**之前**取 —— purge 删表时要靠它作废迁移台账；⚠️ **软链只摘链**（开发态指向插件仓）：真身是插件仓源码，删了就找不回来。孤儿状态无目录可删；断链残渣会被顺手摘掉。
            $migrationNames = $this->addonMigrationNames($addonDir);
            $this->removeDirectorySafely($addonDir);

            // 4) 删 published 静态资源；⚠️ `public/addons/<name>` 在外链形态下**本身就是软链**（指回 `addons/<name>/public`）→ 只能摘链；跟过去删 = 把插件仓的资源删了。
            $publicAddon = public_path('addons/'.$name);
            if (is_dir($publicAddon) || is_link($publicAddon)) {
                $this->removeDirectorySafely($publicAddon);
            }

            // 4.5) 清插件配置 KV（sys_addon_config）+ 缓存（**可由用户选择**）。
            if ($purgeConfig) {
                try {
                    $this->host->configStore()?->purge($name);
                } catch (Throwable $e) {
                    // 表未迁移等情况忽略
                }
            }

            // 5) 可选：drop 前缀表（孤儿状态时尤其重要：上次失败 install 留下的表在这里清）
            if ($purgeTables) {
                $dropped = $this->dropAddonTables($name);
                // 表没了 = 迁移的「效果」没了 → 迁移台账同步作废；⚠️ 不作废的后果：重装时 Laravel 认为「已跑」→ 表一张没建 → 插件页面 500。
                $this->forgetMigrationRecords($migrationNames, $dropped);
            }

            // 6) 缓存 + composer dump（**按需**：classmap 里还有这个插件的旧条目时才跑）
            $this->manager->flushCache();
            $this->host->menuCache()?->flush();
            $this->composerDumpAutoloadQuiet($name);
        } catch (AddonUninstallException $e) {
            // 已 disable 但中途失败 — 不回滚，交给用户手动清理；⚠️ 备份目录路径必须进日志 —— 目录可能已被删了一半，备份是唯一的人工恢复源。
            $this->logFailure('uninstall', $name, $e->stage, $e, $backupDir);
            throw $e;
        } catch (Throwable $e) {
            $this->logFailure('uninstall', $name, 'unknown', $e, $backupDir);
            throw new AddonUninstallException(
                __('linkadmin-engine::lifecycle.Uninstall failed: :message', [
                    'message' => $e->getMessage(),
                ]),
                'unknown',
            );
        }

        $this->host->operationLogger()?->record(
            'uninstall',
            'addons',
            ['label' => $name, 'purge_tables' => $purgeTables, 'purge_config' => $purgeConfig, 'force' => $force, 'backup' => $backupDir],
        );
    }

    // ─────────────── 内部：依赖 ───────────────

    /**
     * 装依赖（递归）—— 装 / 升 / 本地装三条链路共用的入口。
     *
     * @param  mixed  $depPlan  'none'（一个都不装）· 'auto'（全装可安装的）· string[]（按名单）
     * @return array{installed:array<int,string>, skipped:array<int,string>, failed:array<string,string>}
     *
     * @throws AddonInstallException
     */
    protected function installDependencies(
        string $zipPath,
        string $name,
        ?string $token,
        mixed $depPlan,
        string $action = 'install',
        ?string $apiKey = null,
        string $channel = self::CHANNEL_CLI,
    ): array {
        try {
            return $this->withInstallStack($name, fn (): array => $this->installDependenciesFromMarket(
                $zipPath, $name, $token, $depPlan, $apiKey, $channel,
            ));
        } catch (AddonInstallException $e) {
            $this->logFailure($action, $name, 'dependency', $e);
            throw $e;
        }
    }

    /**
     * 从市场递归安装本体依赖的插件（装完顺带启用）。
     * ⚠️ `$this->installStack` 是当前安装链 —— 命中即依赖循环，直接报错。
     *
     * @param  mixed  $depPlan  'none'（一个都不装）· 'auto'（全装可安装的）· string[]（按名单）
     * @return array{installed:array<int,string>, skipped:array<int,string>, failed:array<string,string>}
     */
    protected function installDependenciesFromMarket(
        string $zipPath,
        string $name,
        ?string $token,
        mixed $depPlan = self::DEP_PLAN_NONE,
        ?string $apiKey = null,
        string $channel = self::CHANNEL_CLI,
    ): array {
        $result = ['installed' => [], 'skipped' => [], 'failed' => []];

        try {
            $meta = $this->peekAddonJson($zipPath);
        } catch (Throwable $e) {
            return $result;   // 读不到 addon.json → 交给后面的 installStagedZip 去报错
        }

        // ⚠️ `requires` 段只认**对象写法** —— 旧的字符串数组直接报错（依赖检查形同虚设）；市场里可能还有旧包 → 给一条能看懂的错，而不是裸异常。
        try {
            $requires = AddonRequires::parse($meta['requires'] ?? []);
        } catch (Throwable $e) {
            throw new AddonInstallException(
                __('linkadmin-engine::lifecycle.Failed to parse the requires section of the plugin package addon.json: :msg', [
                    'msg' => $e->getMessage(),
                ])
            );
        }

        if ($requires === []) {
            return $result;
        }

        foreach ($requires as $depName => $versionConstraint) {
            $depName = (string) $depName;
            $versionConstraint = (string) $versionConstraint;

            if ($depName === '' || $depName === $name) {
                continue;
            }

            if (in_array($depName, $this->installStack, true)) {
                throw new AddonInstallException(
                    __('linkadmin-engine::lifecycle.Plugin dependency cycle detected: :chain', [
                        'chain' => implode(' -> ', $this->installStack).' -> '.$depName,
                    ]),
                    'dependency',
                );
            }

            // ⚠️ **「已装」按磁盘目录判定（权威），不看 sys_addon** —— DB 可能来自另一台服务器，行可能不存在或被软删 → 会把「磁盘上明明在」的插件判成「没装」→ 整个升级被依赖拖死；⚠️ 这一段必须排在「勾没勾」之前：磁盘上已经有的依赖**不需要用户勾选**（勾选只决定「要不要**装**新插件」）。
            $onDisk = is_dir($this->manager->path($depName));
            $row = $onDisk
                ? DB::table('sys_addon')->where('name', $depName)->first()
                : null;
            $enabled = $row !== null && (int) $row->status === 1;

            if ($onDisk) {
                // 已装 → **绝不重装**（重装必撞 guardNotInstalled）→ 只校验版本约束；
                // 未启用就把行恢复 + 启用它（依赖校验要求 status=1）。
                $this->assertDependencyVersion($depName, $versionConstraint);

                if (! $enabled) {
                    // 行缺失 → 先**登记回来**（status=0），否则 addon:enable 会因「找不到记录」直接失败。
                    $this->restoreAddonRow($depName);
                    $this->enableDependency($depName, $result);
                    $result['installed'][] = $depName;
                }

                continue;
            }

            // 磁盘上没有 → 才轮到「勾没勾」（'none' → 一个都不装；数组 → 只装名单里的）
            if (! $this->depPlanAllows($depPlan, $depName)) {
                $result['skipped'][] = $depName;

                continue;
            }

            // ⚠️ **依赖装哪一版 = 问市场端要版本列表**，挑「能用在我这儿」的那一版；⚠️ 与依赖弹窗（显示侧）**同一个判据** → 弹窗显示的版本 = 实际装的版本。
            $depVersion = $this->pickDependencyVersion($depName, $versionConstraint, $token, $apiKey);

            $sub = $this->withInstallStack(
                $depName,
                // ⚠️ 递归时**带上选好的版本**（null = 市场当前发布版 —— 没挑到可用版本时的回落）。
                fn (): array => $this->installFromMarket($depName, $token, $depVersion, $depPlan, false, $apiKey, $channel),
            );

            // 版本约束：装完的版本也必须满足（市场给的最新版本可能仍不满足）
            $this->assertDependencyVersion($depName, $versionConstraint);

            // 装完仍**未启用** → 也要启用（依赖校验要求 status=1）
            $after = DB::table('sys_addon')->where('name', $depName)->first();
            if ($after === null || (int) $after->status !== 1) {
                $this->enableDependency($depName, $result);
            }

            $result['installed'][] = $depName;

            // ⚠️ **传递依赖也要如实回报** —— 递归装 dep 时它自己的依赖链也一并装上了，只报直接依赖 → 前端提示漏掉了实际装上的传递依赖。
            foreach ((array) ($sub['dependencies_installed'] ?? []) as $subDep) {
                $subDep = (string) $subDep;
                if ($subDep !== '' && ! in_array($subDep, $result['installed'], true)) {
                    $result['installed'][] = $subDep;
                }
            }
        }

        return $result;
    }

    /**
     * **依赖该装哪一版** —— 问市场端要版本列表（`/info`），挑「第一个 allowed 且满足约束」的版本；⚠️ **必须带凭据**（`versions[].allowed` 的「权限」维度按 uid 算，不带凭据 → 付费 / 非公开插件一个都选不出来）；**没挑到就返 null**（= 走市场当前发布版）→ 装完由 `assertDependencyVersion()` 给准确报错；选版本判据与**依赖弹窗（显示侧）共用一份** → 弹窗显示的版本 = 实际装的版本。
     */
    protected function pickDependencyVersion(string $name, string $constraint, ?string $token, ?string $apiKey): ?string
    {
        if (trim($constraint) === '') {
            return null;   // 不限版本 → 市场当前发布版
        }

        try {
            $info = $this->client->info($name, $token, null, $apiKey);
        } catch (\Throwable $e) {
            return null;   // 查不到 → 回落当前发布版（后面会给出准确报错）
        }

        if (! is_array($info) || $info === []) {
            return null;
        }

        $picked = AddonDependencyInspector::pickUsableVersion($info, $constraint);

        return $picked !== '' ? $picked : null;
    }

    /**
     * 某个依赖该不该装（按 $depPlan 判定）。
     *
     * @param  mixed  $depPlan  'none' | 'auto' | string[]
     */
    protected function depPlanAllows(mixed $depPlan, string $depName): bool
    {
        if (is_array($depPlan)) {
            return in_array($depName, $depPlan, true);
        }

        return $depPlan === self::DEP_PLAN_AUTO;
    }

    /**
     * 把「磁盘上已装、但 sys_addon 行缺失」的插件**登记回来**。
     * ⚠️ 为什么需要：`addon:enable` 查的是 `sys_addon` 里**存在**的行 —— 行缺失它看不见，会直接报「插件 X 未安装」⇒ 依赖启用失败 ⇒ 升级被「缺少依赖」挡住。
     */
    protected function restoreAddonRow(string $name): void
    {
        $existing = DB::table('sys_addon')->where('name', $name)->first();

        if ($existing !== null && (int) $existing->status === 1) {
            return;   // 已是「启用」→ 什么都不用做
        }

        DB::table('sys_addon')->updateOrInsert(
            ['name' => $name],
            [
                'status' => 0,          // 交给 addon:enable 去置 1
                'updated_at' => now(),
                'created_at' => $existing->created_at ?? now(),
            ],
        );
    }

    /**
     * 启用依赖插件。
     * ⚠️ **启用失败不抛异常**（安装期语义）：依赖装上了但**启用不了**时只记进 `$result['failed']`。
     *
     * @param  array<int|string,mixed>  $result  本次依赖安装结果（`failed` 由本方法写入）
     */
    protected function enableDependency(string $depName, array &$result): void
    {
        $exit = Artisan::call('addon:enable', ['addon' => $depName]);

        if ($exit !== 0) {
            $result['failed'][$depName] = trim(Artisan::output());
        }
    }

    /**
     * 依赖插件的**版本约束**校验 —— 约束来自 `requires`（`"pay >= 1.0"` / `"pay: ^1.0"`）；比对的是**磁盘上已安装的版本**（`addons/<name>/addon.json` 的 `version`）—— 那才是真正在跑的代码版本。
     * @throws AddonInstallException
     */
    protected function assertDependencyVersion(string $depName, string $versionConstraint): void
    {
        if ($versionConstraint === '') {
            return;   // 没写版本约束 = 不限版本
        }

        $unsupported = VersionConstraint::unsupportedReason($versionConstraint);
        if ($unsupported !== null) {
            throw new AddonInstallException(
                __('linkadmin-engine::lifecycle.Plugin :label（version constraint cannot be parsed: :reason）', [
                    'label' => $this->label($depName),
                    'reason' => $unsupported,
                ]),
                'dependency',
            );
        }

        $installed = $this->installedVersion($depName);

        if ($installed === '') {
            throw new AddonInstallException(
                __('linkadmin-engine::lifecycle.Plugin :label（cannot read the version, addons/:name/addon.json is missing）', [
                    'label' => $this->label($depName),
                    'name' => $depName,
                ]),
                'dependency',
            );
        }

        if (! VersionConstraint::satisfies($versionConstraint, $installed)) {
            throw new AddonInstallException(
                __('linkadmin-engine::lifecycle.Plugin :label（version not satisfied: requires :constraint, current :version）', [
                    'label' => $this->label($depName),
                    'constraint' => $versionConstraint,
                    'version' => $installed,
                ]),
                'dependency',
            );
        }
    }

    // ─────────────── 内部：staging → addons/<name>/ 共用流程 ───────────────

    /**
     * 解压 + 校验 + 落地 + 注册（市场 / 本地 ZIP 共用）。
     *
     * @param  string  $source  'market' | 'local'
     * @return array{missing: array<string,string>, missing_abilities: array<string,string>} 未满足的依赖 / 能力
     */
    protected function installStagedZip(string $stagingZip, string $name, string $version, string $source): array
    {
        $addonDir = $this->manager->path($name);
        $stagingExtract = $this->stagingExtractPath($name, $version);

        if (is_dir($stagingExtract)) {
            File::deleteDirectory($stagingExtract);
        }

        // 未满足的依赖「插件名 => 原因」（3.6 步填充，空 = 依赖齐备）
        $missing = [];

        // 未满足的**能力依赖**「能力名 => 原因」（3.7 步填充，空 = 能力齐备）
        $missingAbilities = [];

        try {
            AddonPackageIo::extractZip($stagingZip, $stagingExtract);

            // 2) ZIP 可能把 addon.json 嵌在子目录里：找根
            $rootWithManifest = AddonPackageIo::locateAddonRoot($stagingExtract);
            if ($rootWithManifest === null) {
                throw new AddonInstallException(__('linkadmin-engine::lifecycle.addon.json not found in the plugin package'), 'validate');
            }

            try {
                $manifest = AddonManifest::fromPath($rootWithManifest);
            } catch (Throwable $e) {
                throw new AddonInstallException(
                    __('linkadmin-engine::lifecycle.addon.json validation failed: :message', [
                        'message' => $e->getMessage(),
                    ]),
                    'validate',
                );
            }
            if ($manifest->name !== $name || $manifest->version !== $version) {
                throw new AddonInstallException(
                    __('linkadmin-engine::lifecycle.Plugin package addon.json does not match the expectation (expected :name@:version, actually read :actualName@:actualVersion）', [
                        'name' => $name,
                        'version' => $version,
                        'actualName' => $manifest->name,
                        'actualVersion' => $manifest->version,
                    ]),
                    'validate',
                    ['manifest' => ['name' => $manifest->name, 'version' => $manifest->version]],
                );
            }

            // 3.2) **system 插件拒绝安装** —— 放在**落地之前** → 拒绝时 addons/<name>/ 一个字节都没写。
            $this->guardNotSystemAddon($manifest->system, $manifest->displayName());

            // 3.5) 兼容性校验 —— **在落地之前**：查的是**包自己声明**的约束（`platform.*`），不达标时 addons/<name>/ 目录**一个字节都不会写**。
            $incompat = AddonCompatibility::check($rootWithManifest, $manifest->platform);
            if ($incompat !== []) {
                throw new AddonInstallException(
                    __('linkadmin-engine::lifecycle.Plugin :label@:version is not compatible with the current system: :reasons', [
                        'label' => $this->label($name),
                        'version' => $version,
                        'reasons' => AddonCompatibility::summary($incompat),
                    ]),
                    'compat',
                );
            }

            // 3.6) **依赖校验** —— 缺依赖**不阻断安装**，只如实回报；语义 = 安装期依赖是「软依赖」，**启用期**才硬阻断（未启用的插件引擎**不加载** → 「装了缺依赖」不会产生运行期故障）。
            $missing = $this->checker()->missing($manifest->requires);

            // 3.7) **能力依赖校验** —— 同上：安装期只如实回报，**启用期**才硬阻断；⚠️ 判据是「已启用的插件里有没有人提供这个能力」—— 装了没启用的短信插件不算数。
            $missingAbilities = app(AddonAbilityChecker::class)->missing($manifest->abilityRequires);

            // 4) 落地到 addons/<name>/ —— ⚠️ **软链安全**：见 {@see removeDirectorySafely()} —— 软链只摘链本身，真身（插件仓源码）不碰。
            $this->removeDirectorySafely($addonDir);
            $this->ensureDir(dirname($addonDir));
            // rootWithManifest == stagingExtract（最常见）→ 整体 rename，失败 fallback copy
            if ($rootWithManifest === $stagingExtract) {
                if (! @rename($stagingExtract, $addonDir)) {
                    File::copyDirectory($stagingExtract, $addonDir);
                    File::deleteDirectory($stagingExtract);
                }
            } else {
                File::copyDirectory($rootWithManifest, $addonDir);
            }

            // 5) 调 addon:install CLI —— 自动跑迁移 + 写 add 表 + 同步菜单 + 触发 AddonInstalled 事件（插件可监听）；register 失败时**不删** addons/<name>/ —— 文件保留让用户 enable 时再发现错误。
            try {
                $exit = Artisan::call('addon:install', ['source' => $name]);
                if ($exit !== 0) {
                    // ⚠️ **把 CLI 的真实原因带出来** —— 只报「退出码 1」等于没告诉用户哪儿错了
                    $out = trim(Artisan::output());
                    throw new AddonInstallException(
                        $out !== '' ? $out : __('linkadmin-engine::lifecycle.addon:install CLI exit code :code', [
                            'code' => $exit,
                        ]),
                        'register',
                    );
                }
            } catch (Throwable $e) {
                throw new AddonInstallException(
                    __('linkadmin-engine::lifecycle.addon:install failed (the directory is kept, try enable to troubleshoot): :message', [
                        'message' => $e->getMessage(),
                    ]),
                    'register',
                    null,
                    $e,
                );
            }

            // 6) 缓存 + composer dump（**按需**：新插件的类不在 classmap 里 → 通常不跑；重装 / 升级时 classmap 里有旧条目 → 跑一次清掉）
            $this->manager->flushCache();
            $this->host->menuCache()?->flush();
            $this->composerDumpAutoloadQuiet($name);
        } finally {
            if (is_dir($stagingExtract)) {
                File::deleteDirectory($stagingExtract);
            }
            $this->cleanupStagingZip($stagingZip);
        }

        return ['missing' => $missing, 'missing_abilities' => $missingAbilities];
    }

    /**
     * 探测 ZIP 里 addon.json 的内容（**不解压**整个包）—— 给「装之前看依赖」用。
     *
     * @return array<string,mixed> addon.json 的原始内容
     */
    public function peekManifest(string $zipPath): array
    {
        return $this->peekAddonJson($zipPath);
    }

    /** 探测 ZIP 里 addon.json 的 name / version（不解压整个包）。 */
    protected function peekAddonJson(string $zipPath): array
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException(__('linkadmin-engine::lifecycle.Cannot open the ZIP: :path', [
                'path' => $zipPath,
            ]));
        }
        try {
            $entry = $zip->locateName('addon.json', ZipArchive::FL_NOCASE);
            if ($entry === false) {
                // 也可能在子目录里
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $stat = $zip->statIndex($i);
                    if ($stat && str_ends_with(strtolower($stat['name']), '/addon.json')) {
                        $entry = $i;
                        break;
                    }
                }
            }
            if ($entry === false) {
                throw new RuntimeException(__('linkadmin-engine::lifecycle.addon.json not found in the ZIP'));
            }
            $raw = $zip->getFromIndex($entry);
            if ($raw === false) {
                throw new RuntimeException(__('linkadmin-engine::lifecycle.Cannot read addon.json'));
            }
            $data = json_decode($raw, true);
            if (! is_array($data)) {
                throw new RuntimeException(__('linkadmin-engine::lifecycle.addon.json is not valid JSON'));
            }

            return $data;
        } finally {
            $zip->close();
        }
    }

    protected function upsertAddonRow(string $name): void
    {
        $existing = DB::table('sys_addon')->where('name', $name)->first();

        DB::table('sys_addon')->updateOrInsert(
            ['name' => $name],
            [
                'status' => 1,
                'updated_at' => now(),
                'created_at' => $existing->created_at ?? now(),
            ],
        );
    }

    protected function syncAddonAuthoritative(string $name): void
    {
        try {
            $rules = AddonRulesDefinition::parse($this->manager->path($name), $name);
            $roles = AddonRulesDefinition::parseRoles($this->manager->path($name), $name);
            $groups = AddonRulesDefinition::parseGroups($this->manager->path($name), $name);
            if ($rules === [] && $roles === [] && $groups === []) {
                return;
            }
            $this->host->ruleRegistrar()?->syncAddon($name, $rules, $roles, $groups);
        } catch (AddonRuleFormatException $e) {
            // ⚠️ **格式错不兜底** —— 兜住的后果 = 插件装上了但**菜单静默消失**（规则一行都没写）；这类是「包本身的问题」→ 抛出去，让安装失败并说清原因。
            throw new AddonInstallException(
                __('linkadmin-engine::lifecycle.Failed to parse the rules file of the plugin addon.json: :msg', [
                    'msg' => $e->getMessage(),
                ]),
                'validate'
            );
        } catch (Throwable $e) {
            // 同步失败不阻塞整个安装/升级
            Log::warning("addon authoritative sync failed: {$name} - ".$e->getMessage());
        }
    }

    /** 拒绝已装的同名插件（幂等保护）。 */
    protected function guardNotInstalled(string $name): void
    {
        if (is_dir($this->manager->path($name))) {
            throw new AddonInstallException(
                __('linkadmin-engine::lifecycle.Plugin :label already exists, please uninstall it before installing', [
                    'label' => $this->label($name),
                ]),
                'guard',
            );
        }
    }

    /**
     * 拒绝安装 **system 插件** —— 它是框架的一部分（`addon.json` 里 `system: true`）：恒装载、不占 `sys_addon` 行、不可启用 / 停用 / 卸载。⚠️ **判据 = 包自己的 `addon.json`**（包是唯一权威；市场的「是否系统插件」是**运营口径**，只管「列不列出来」，管不了「能不能装」）；⚠️ **`addon:bootstrap` 不走这里** —— 它装的是「安装向导」这个 system 插件，是**装系统的必需品**。
     * @param  bool  $isSystem  包内 addon.json 的 `system` 段
     * @param  string  $label  展示名（包内 title；缺省回落插件名）
     * @throws AddonInstallException
     */
    protected function guardNotSystemAddon(bool $isSystem, string $label): void
    {
        if (! $isSystem) {
            return;
        }

        throw new AddonInstallException(
            __('linkadmin-engine::lifecycle.System plugin :label cannot be installed (it is part of the framework)', [
                'label' => $label,
            ]),
            'validate',
        );
    }

    /**
     * 兼容性预检 —— 不达标就抛（阻断安装）。
     * ⚠️ 插件标识拆成 `name` + `version` 两个参数 —— 提示语走 `__()`，「插件」这个词属于译文的一部分，不能拼在参数里（英文站会露出中文）。
     *
     * @param  array<string,string>  $platform  包内声明的平台约束
     * @param  string  $name  插件别名（提示文案里的插件标识）
     * @param  string  $version  插件版本（提示文案里的插件标识）
     *
     * @throws AddonInstallException
     */
    protected function guardPlatformCompatible(array $platform, string $name, string $version): void
    {
        $reasons = AddonCompatibility::checkPlatform($platform);

        if ($reasons !== []) {
            throw new AddonInstallException(
                __('linkadmin-engine::lifecycle.Plugin :name@:version is not compatible with the current system: :reasons', [
                    'name' => $name,
                    'version' => $version,
                    'reasons' => AddonCompatibility::summary($reasons),
                ]),
                'compat',
            );
        }
    }

    /**
     * 一条版本约束的判定 —— 已装版本不满足就抛。
     *
     * @param  string  $constraint  约束串（空 = 不约束）
     *
     * @throws AddonInstallException
     */
    protected function assertCompatibleConstraint(
        string $name,
        string $toVersion,
        string $current,
        string $constraint,
    ): void {
        $constraint = trim($constraint);

        if ($constraint === '') {
            return;
        }

        if (AddonCompatibility::upgradeSourceSatisfied($constraint, $current)) {
            return;
        }

        throw new AddonInstallException(
            __('linkadmin-engine::lifecycle.Upgrade target :label@:version cannot be upgraded from the installed version :current (requires :constraint)', [
                'label' => $this->label($name),
                'version' => $toVersion,
                'current' => $current,
                'constraint' => $constraint,
            ]),
            'compat',
        );
    }

    /**
     * 该插件**实际拥有**的表（卸载时会删的那些）。
     * ⚠️ **插件名里的 '-' 在表名里通常写成 '_'**（wechat-mp → `wechat_mp_*`）—— 只按 `wechat-mp_` 找会**一张都找不到**，所以两种写法都要匹配。
     *
     * @return string[] 表名（已带 DB 前缀）
     */
    public function addonTables(string $name): array
    {
        $prefix = (string) (DB::getTablePrefix() ?? '');

        $needles = [$prefix.$name.'_'];
        if (str_contains($name, '-')) {
            $needles[] = $prefix.str_replace('-', '_', $name).'_';
        }
        $needles = array_values(array_unique($needles));

        // 仅 MySQL 走 information_schema；其他数据库退回 SHOW TABLES
        try {
            $driver = DB::connection()->getDriverName();
            if ($driver === 'mysql') {
                $dbName = DB::connection()->getDatabaseName();
                $where = implode(' OR ', array_fill(0, count($needles), 'TABLE_NAME LIKE ?'));
                $rows = DB::select(
                    "SELECT TABLE_NAME AS name FROM information_schema.tables WHERE table_schema = ? AND ({$where})",
                    array_merge([$dbName], array_map(fn ($n) => $n.'%', $needles)),
                );
                $tables = array_map(fn ($r) => $r->name, $rows);
            } else {
                $tables = DB::select('SHOW TABLES');
                $tables = array_map(fn ($r) => (array) $r[array_key_first((array) $r)], $tables);
                $tables = array_values(array_filter(
                    $tables,
                    fn ($t) => is_string($t) && (bool) array_filter($needles, fn ($n) => str_starts_with($t, $n)),
                ));
            }
        } catch (Throwable $e) {
            Log::warning('addonTables: enumerate failed: '.$e->getMessage());

            return [];
        }

        sort($tables);

        return array_values($tables);
    }

    /**
     * drop 该插件的表（仅 purge_tables=true 时调）。
     *
     * @return string[] 实际删掉的表名（用于同步作废迁移台账）
     */
    protected function dropAddonTables(string $name): array
    {
        $dropped = [];
        foreach ($this->addonTables($name) as $table) {
            try {
                DB::statement("DROP TABLE IF EXISTS `{$table}`");
                $dropped[] = $table;
            } catch (Throwable $e) {
                Log::warning("dropAddonTables: drop failed: {$table} - ".$e->getMessage());
            }
        }

        return $dropped;
    }

    /** 插件自己的迁移名（不含 .php）—— 目录不存在时返回空数组。 */
    protected function addonMigrationNames(string $addonDir): array
    {
        if (! is_dir($addonDir)) {
            return [];
        }
        $files = glob($addonDir.'/database/migrations/*.php') ?: [];

        return array_map(fn ($f) => basename($f, '.php'), $files);
    }

    /**
     * 从迁移台账里删掉「表已被删掉」的迁移记录。
     * ⚠️ 调用时机：**表已经被 drop 之后**。表没了 = 迁移等于没跑过 → 台账不删的话，重装时 Laravel 认为「已跑」→ 不再建表 → 插件页面 500。
     */
    protected function forgetMigrationRecords(array $migrationNames, array $droppedTables): void
    {
        if ($migrationNames === [] || $droppedTables === []) {
            return;
        }
        try {
            $repository = app('migrator')->getRepository();
            foreach ($migrationNames as $migration) {
                if (! preg_match('/_create_(.+)_table$/', $migration, $mm)) {
                    continue;
                }
                if (! in_array($mm[1], $droppedTables, true)) {
                    continue;
                }
                // ⚠️ Laravel 13 的 delete() 收的是 `{migration: string}` **对象**，不是字符串
                $repository->delete((object) ['migration' => $migration]);
            }
        } catch (Throwable $e) {
            Log::warning('forgetMigrationRecords failed: '.$e->getMessage());
        }
    }

    // ─────────────── 内部：下载 / 路径 / 杂项 ───────────────

    /**
     * 取「已校验的包」到本地缓存 —— **命中就不再调市场**（下载数只 +1），没命中才下载。⚠️ 缓存按 (name, version, **凭据**) 分桶：`/download` 是付费包的权限闸门，不分桶的话「别人下过的包」会被没权限的人复用 → 绕过闸门。
     * @return string 缓存里的 ZIP 路径（调用方负责消费 / 删除）
     * @throws AddonInstallException|MarketException
     */
    protected function cachedPackage(string $name, string $version, ?string $token, ?string $apiKey, string $action, string $channel = self::CHANNEL_ADMIN): string
    {
        // ⚠️ 名字 / 版本号都进文件名 → 白名单（upgrade 入口不校验版本，这里兜住）
        try {
            AddonManifest::assertValidName($name);
            AddonManifest::assertValidVersion($version);
        } catch (Throwable $e) {
            throw new AddonInstallException($e->getMessage(), 'validate');
        }

        $dir = storage_path(self::PACKAGE_CACHE_DIR);
        // 缓存键 = 凭据（token / apiKey）—— ⚠️ **不再混入 uid**（token 本身就指向用户，uid 冗余）
        $base = $dir.'/'.$name.'-'.$version.'-'.substr(hash('sha256', ($token ?? '').'|'.($apiKey ?? '')), 0, 16);
        $zip = $base.'.zip';
        $sidecar = $base.'.sha256';

        // 命中判据：ZIP + 哈希记录都在、未过期、且**重算的哈希与记录一致**（防盘上被改 / 写坏）；⚠️ **还要市场给的 sha256 非空**（记录的第二行）—— 2026-12-09 起市场不再下发缺 sha256 的包，存量缓存条目（只有一行记录）因此**不命中** → 重新下载 → 走市场那道闸门。
        if (is_file($zip) && is_file($sidecar) && (time() - (int) filemtime($zip)) <= self::PACKAGE_CACHE_TTL) {
            $recorded = (string) @file_get_contents($sidecar);
            [$fileHash, $marketHash] = array_pad(explode("\n", $recorded, 2), 2, '');
            $fileHash = trim($fileHash);
            $marketHash = trim($marketHash);
            $actual = hash_file('sha256', $zip);
            if ($fileHash !== '' && $marketHash !== '' && is_string($actual)
                && hash_equals($fileHash, $actual) && hash_equals($marketHash, $actual)) {
                return $zip;
            }
        }

        $this->ensureDir($dir);
        $this->sweepExpiredPackages($dir);

        // 先下到 .part 再改名 → 并发下不会让半截文件被当成缓存
        $part = $zip.'.'.bin2hex(random_bytes(4)).'.part';
        try {
            $marketSha = $this->downloadPackage($name, $version, $token, $part, $action, $apiKey, $channel);
            $hash = hash_file('sha256', $part);
            if (! is_string($hash) || ! @rename($part, $zip)) {
                throw new MarketException(__('linkadmin-engine::lifecycle.Download failed: cannot write :path', [
                    'path' => $zip,
                ]), null, 0);
            }
            // 记两行：① 盘上文件的**实际**哈希 ② **市场给的** sha256（命中判据要用它）
            @file_put_contents($sidecar, $hash."\n".strtolower(trim((string) $marketSha)));
        } finally {
            if (is_file($part)) {
                @unlink($part);
            }
        }

        return $zip;
    }

    /**
     * 包的**合规闸门** —— 问市场端「这个包准不准装」（`POST /v1/market/valid`）；⚠️ **不合规 = 阻断安装**（抛 {@see AddonInstallException}）—— 包不是官网那一份 / 没权限装 → 一步都不往下走，且**调用时机 = 落地之前**（包已到 staging、`addons/<name>/` 还没被动）→ 阻断时不需要回滚；⚠️ **渠道（channel）决定要不要真的校验**（市场端按插件 config.php 的 `valid_<渠道>` 开关查），**权限 / 平台版本 / 授权区间 / 升级来源也都在这一轮判** —— 市场端是规则唯一真源。
     * @param  string|null  $sha256  客户端手上这个包的 sha256（装本地文件夹时没有 → null → 市场端不比这一层）
     * @param  string  $localVersion  本站已装的这个插件的版本（升级时给 → 市场端判「能不能从当前版本升上来」）
     * @param  bool  $allowOffline  **市场不可达时是否放行**（= 离线安装豁免，见下）
     * @return bool  **市场可达且放行 = true；市场不可达（离线放行）= false**
     * @throws AddonInstallException
     */
    protected function assertPackageValid(
        string $name,
        string $version,
        string $channel,
        ?string $sha256,
        ?string $token,
        ?string $apiKey,
        string $localVersion = '',
        bool $sha256Optional = false,
        bool $allowOffline = false,
    ): bool {
        // ⚠️ **sha256 必须有**（唯一例外：命令行装**本地目录** —— 那儿没有包文件，算不出哈希）；⚠️ **为什么在这里挡**：市场端 `/valid` 收到空 sha256 会**放行**（`no_sha256_given`）—— 那是为「本地目录」留的口子；若别的场景（文件丢了 / 哈希算不出）也落到那条路，就会**静默降级成「不做完整性校验」**。这里先自己拦一道。
        if (! $sha256Optional && ($sha256 === null || $sha256 === '')) {
            throw new AddonInstallException(
                __('linkadmin-engine::lifecycle.The package integrity credential is missing (cannot be verified) — refusing to install', [
                    'name' => $name,
                    'version' => $version,
                ]),
                'validate',
            );
        }

        $verdict = $this->client->valid($name, $version, $channel, $sha256, $token, $apiKey, $localVersion);

        if ($verdict['ok']) {
            return true;
        }

        // ⚠️ **离线豁免** —— 市场**不可达**（不是市场拒绝）时**放行**用户自带的包（本地 ZIP / 本地目录；市场发的包仍 fail-closed —— 市场都连不上了，装它没有意义），但要说清「没做校验」：**完整性 / 权限 / 授权区间这三维这次没校验**（市场恢复后应重装一次）。
        if ($allowOffline && ($verdict['reason'] ?? '') === 'market_unreachable') {
            Log::warning('[market] 市场不可达 → 离线放行本地包（本次未做完整性/权限校验）：'.$name.'@'.$version);

            return false;
        }

        // ⚠️ **「这个渠道要凭据」= 身份问题，不是合规问题** —— 抛 MarketException(401, fromEnvelope=true) → 框架那层据此弹「请先登录插件市场」（`auth_expired`），而不是甩一句「安装失败」；⚠️ 命令行那条路**走不到这里**（命令自己就硬性要求带 API Key）。
        if (($verdict['reason'] ?? '') === 'credential_required') {
            throw new MarketException($this->marketRejectMessage($name, $verdict), $verdict, 401, true);
        }

        throw new AddonInstallException($this->marketRejectMessage($name, $verdict), 'market', $verdict);
    }

    /**
     * 算一个包的 sha256 —— **给市场端比对用**（市场端拿它跟库里登记的值比）；⚠️ 路径不是文件（装本地文件夹）→ null（市场端那一层不比）。
     */
    protected function packageSha256(?string $path): ?string
    {
        if ($path === null || $path === '' || ! is_file($path)) {
            return null;
        }

        $hash = hash_file('sha256', $path);

        return is_string($hash) ? strtolower($hash) : null;
    }

    /** 缓存里的包 → staging（**消费掉**缓存：改名过去，不留副本）。 */
    protected function useCachedPackage(string $name, string $version, ?string $token, ?string $apiKey, string $stagingZip, string $action, string $channel = self::CHANNEL_ADMIN): void
    {
        $cached = $this->cachedPackage($name, $version, $token, $apiKey, $action, $channel);

        $this->ensureDir(dirname($stagingZip));
        if (! @rename($cached, $stagingZip) && ! @copy($cached, $stagingZip)) {
            throw new MarketException(__('linkadmin-engine::lifecycle.Download failed: cannot write :path', [
                'path' => $stagingZip,
            ]), null, 0);
        }
        $this->forgetCachedPackage($cached);
    }

    /** 删掉一个缓存条目（ZIP + 哈希记录）。 */
    protected function forgetCachedPackage(string $zip): void
    {
        if (str_ends_with($zip, '.zip')) {
            @unlink(substr($zip, 0, -4).'.sha256');
        }
        if (is_file($zip)) {
            @unlink($zip);
        }
    }

    /** 顺手清掉过期的缓存条目（只在写新缓存前跑一次，不常驻）。 */
    protected function sweepExpiredPackages(string $dir): void
    {
        foreach ((array) glob($dir.'/*.{zip,sha256,part}', GLOB_BRACE) as $file) {
            if (is_file($file) && (time() - (int) filemtime($file)) > self::PACKAGE_CACHE_TTL) {
                @unlink($file);
            }
        }
    }

    /**
     * 取包 —— **按有没有凭据分流到两个市场端点**：有凭据（token / apiKey）→ `/download`（免费 / 已购 / 已授权）；无凭据 → `/free-download`（**只有免费插件**）。⚠️ 分流是为让两个端点语义单一（免密口只给免费包，带凭据口才判授权；混在一起 → 匿名调用方能一路试）；⚠️ **免密取包只剩安装向导一条路** —— 命令行装 / 升级插件**必须带 API Key**（免密 = 免「身份」，不是免「权限」）。
     * @throws AddonInstallException|MarketException
     */
    protected function fetchPackage(string $name, string $version, ?string $token, ?string $apiKey, string $channel = self::CHANNEL_ADMIN): array
    {
        // ⚠️ **有凭据一律走 `/download`** —— 免费 / 已购 / 已授权都能取（CLI 带 --apiKey 也走这条）。
        if ($this->hasCredential($token, $apiKey)) {
            return $this->client->download($name, $version, $token, $apiKey, $channel);
        }

        // ⚠️ **免密取包（`/free-download`）只允许安装向导（wizard）** —— 首次安装还没登录市场账号，向导要先把「装系统的必需品」拉下来；⚠️ 命令行（cli / upgrade）与后台（admin）**必须带凭据** → 401 提示登录 / 提示带 API Key。
        if ($channel !== self::CHANNEL_WIZARD) {
            throw new MarketException(
                __('linkadmin-engine::lifecycle.Sign in to the marketplace first (password-free package download is only available for the installation wizard)', [
                    'name' => $name,
                    'version' => $version,
                ]),
                null,
                401,
            );
        }

        return $this->client->freeDownload($name, $version, $channel);
    }

    /**
     * 有没有带凭据（token 会话 / apiKey 机器凭据）—— ⚠️ **uid 不算凭据**（市场端只认 token / apiKey）；这里**只看有没有**，不校验 —— 校验在市场端；本地分流只为选对端点。
     */
    protected function hasCredential(?string $token, ?string $apiKey): bool
    {
        return ($token !== null && trim($token) !== '')
            || ($apiKey !== null && trim($apiKey) !== '');
    }

    /**
     * 下载插件包到 `$stagingZip`。
     *
     * @return string 市场给的 sha256（**非空** —— 缺它的包市场端已经不放行）
     */
    protected function downloadPackage(
        string $name,
        string $version,
        ?string $token,
        string $stagingZip,
        string $action,
        ?string $apiKey = null,
        string $channel = self::CHANNEL_ADMIN,
    ): string {
        try {
            $dl = $this->fetchPackage($name, $version, $token, $apiKey, $channel);
            $packageUrl = (string) ($dl['url'] ?? '');
            if ($packageUrl === '') {
                throw new AddonInstallException(__('linkadmin-engine::lifecycle.Plugin :label@:version did not return a package link from the remote server', [
                    'label' => $this->label($name),
                    'version' => $version,
                ]), 'market', $dl);
            }
            // ⚠️ **完整性校验**：sha256 **必须有**且必须比对（缺了直接拒装）
            $sha256 = (string) ($dl['sha256'] ?? '');
            $this->downloadFromUrl($packageUrl, $stagingZip, $sha256);

            return strtolower(trim($sha256));
        } catch (MarketException $e) {
            $this->logFailure($action, $name, 'download', $e);
            throw $e;
        }
    }

    /**
     * 直接 HTTP GET 拉 ZIP bytes 落盘到 stagingPath。⚠️ **完整性校验**：市场返回了 `sha256` 就**必须**比对 —— 供应链缺口（包从下载到落地全程零校验）在此收口。
     * @param  string  $expectedSha256  市场返回的期望哈希（空串 = 市场没给）
     */
    protected function downloadFromUrl(string $url, string $stagingPath, string $expectedSha256 = ''): void
    {
        $dir = dirname($stagingPath);
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new MarketException(__('linkadmin-engine::lifecycle.Download failed: cannot create the directory :path', [
                'path' => $dir,
            ]));
        }
        try {
            $resp = Http::timeout(60)
                ->connectTimeout(10)
                ->withHeaders(['Accept' => '*/*'])
                ->get($url);
        } catch (Throwable $e) {
            throw new MarketException(__('linkadmin-engine::lifecycle.Download failed (:url): :message', [
                'url' => $url,
                'message' => $e->getMessage(),
            ]), null, 0);
        }
        if (! $resp->successful()) {
            throw new MarketException(__('linkadmin-engine::lifecycle.Download failed (:url): HTTP :status', [
                'url' => $url,
                'status' => $resp->status(),
            ]), $resp->body(), $resp->status());
        }
        if (@file_put_contents($stagingPath, $resp->body()) === false) {
            throw new MarketException(__('linkadmin-engine::lifecycle.Download failed: cannot write :path', [
                'path' => $stagingPath,
            ]));
        }

        // ⚠️ **sha256 完整性校验**（2026-11-26 安全修复）—— 2026-12-09 起**没有 sha256 直接拒装**：市场端也不再下发缺 sha256 的包（存量行必须由发布方重新发布补齐）。
        $expected = strtolower(trim($expectedSha256));
        if ($expected === '') {
            @unlink($stagingPath);

            throw new MarketException(__('linkadmin-engine::lifecycle.Download failed: the remote server did not provide a sha256 checksum; refusing to install an unverifiable plugin package'));
        }

        $actual = hash_file('sha256', $stagingPath);
        if (! is_string($actual) || ! hash_equals($expected, strtolower($actual))) {
            // ⚠️ **坏包不许留在盘上** —— 后面 installStagedZip 会直接解压它
            @unlink($stagingPath);

            throw new MarketException(
                __('linkadmin-engine::lifecycle.Download failed: the plugin package integrity check did not pass (expected sha256=:expected, actual=:actual)', [
                    'expected' => $expected,
                    'actual' => is_string($actual)
                        ? strtolower($actual)
                        : __('linkadmin-engine::lifecycle.Cannot be read'),
                ])
            );
        }
    }

    /** 在安装链上压入插件名执行回调（用于发现依赖循环），返回后必定弹栈。 */
    protected function withInstallStack(string $name, callable $fn): mixed
    {
        $this->installStack[] = $name;
        try {
            return $fn();
        } finally {
            array_pop($this->installStack);
        }
    }

    /** 插件的**展示名**（addon.json 的 title）—— 面向用户的提示一律用它，不是别名。 */
    protected function label(string $name): string
    {
        return $this->checker()->label($name);
    }

    /** 依赖检查器（宿主契约的应用侧实现由框架提供）。 */
    protected function checker(): AddonDependencyChecker
    {
        return app(AddonDependencyChecker::class);
    }

    /** 已安装插件的版本（读磁盘上的 addon.json；读不到 → 空串）。 */
    protected function installedVersion(string $name): string
    {
        $path = $this->manager->path($name);

        if (! is_dir($path)) {
            return '';
        }

        try {
            return AddonManifest::fromPath($path)->version;
        } catch (Throwable $e) {
            return '';
        }
    }

    /** 插件的 StudlyCase 名 —— 种子命名空间 `Addons\<Studly>\Database\Seeders\X` 用它。 */
    protected function studlyNameOf(string $addonDir, string $fallback): string
    {
        try {
            return AddonManifest::fromPath($addonDir)->studlyName;
        } catch (Throwable $e) {
            return AddonManifest::toStudly($fallback);
        }
    }

    /** 升级失败时把旧版本恢复回去，并清掉 staging 的 ZIP。 */
    protected function rollbackTo(string $addonDir, string $backupDir, string $stagingZip): void
    {
        $this->removeDirectorySafely($addonDir);
        File::copyDirectory($backupDir, $addonDir);
        $this->cleanupStagingZip($stagingZip);
    }

    protected function stagingZipPath(string $name, string $version): string
    {
        // ⚠️ **每次调用都是新路径**（带秒级时间戳）—— staging 在**共享数据根**下时（多部署共用），固定名会互相踩：同一个 zip 被两个进程同时写 → 解压报「zip 损坏」；更糟的是解压目录同名 → **后一个进程会把前一个正在解压的目录删掉**（解压前有 `deleteDirectory`）→ 前一个进程把**残缺目录**拷进 `addons/<插件名>/` → 线上插件源码被写坏。
        return storage_path(self::STAGING_DIR.'/'.$name.'-'.$version.'-'.time().'.zip');
    }

    protected function stagingExtractPath(string $name, string $version): string
    {
        return storage_path(self::STAGING_DIR.'/'.$name.'-'.$version.'-'.time());
    }

    protected function stagingBackupPath(string $name, string $version): string
    {
        return storage_path(self::BACKUP_DIR.'/'.$name.'/'.$version.'-'.date('Ymd-His'));
    }

    protected function ensureDir(string $dir): void
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException(__('linkadmin-engine::lifecycle.Cannot create the directory: :path', [
                'path' => $dir,
            ]));
        }
    }

    protected function cleanupStagingZip(string $zipPath): void
    {
        if (is_file($zipPath)) {
            @unlink($zipPath);
        }
    }

    /**
     * Composer autoload 重建 —— **按需**：只有 classmap 里还留着该插件的条目时才跑。⚠️ 自带 `composer.json` 的插件走 `composer require` / `composer remove`。
     * @param  string  $name  插件名（kebab-case）
     * @return bool 是否重建成功
     */
    protected function composerDumpAutoloadQuiet(string $name): bool
    {
        if (! AddonPackageIo::classmapHasAddon($name)) {
            return false;   // classmap 里没有它的条目 → 无需重建
        }

        $ok = AddonPackageIo::runComposer(['dump-autoload', '--no-interaction'], timeout: 300);
        if ($ok === null) {
            Log::warning(
                '[autoload] 找不到 composer 可执行文件 —— 跳过 classmap 重建'
                .'（新插件的类由运行时兜底自动加载器接管，不影响使用）'
            );

            return false;
        }

        return $ok;   // 跑失败 / 抛异常由 AddonPackageIo 记日志
    }

    /**
     * 失败进操作日志（审计）。
     *
     * @param  string|null  $backupDir  失败前做的备份目录 —— 中途失败时它是**唯一**的人工恢复源，路径必须留痕
     */
    protected function logFailure(string $action, string $name, string $stage, Throwable $e, ?string $backupDir = null): void
    {
        try {
            $this->host->operationLogger()?->record(
                $action,
                'addons',
                ['label' => $name, 'stage' => $stage] + ($backupDir !== null ? ['backup' => $backupDir] : []),
                false,
                $e->getMessage(),
            );
        } catch (Throwable $inner) {
            // 写日志失败也不抛
            Log::warning('operation log failed', [
                'action' => $action,
                'name' => $name,
                'error' => $inner->getMessage(),
            ]);
        }
    }
}
