<?php

namespace LinkAdmin\AddonEngine\Engine;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use LinkAdmin\AddonEngine\Contracts\AddonConfigStore;
use LinkAdmin\AddonEngine\Contracts\AddonEditorRegistrar;
use LinkAdmin\AddonEngine\Contracts\AddonMenuCache;
use LinkAdmin\AddonEngine\Contracts\AddonOperationLogger;
use LinkAdmin\AddonEngine\Contracts\AddonRuleInspector;
use LinkAdmin\AddonEngine\Contracts\AddonRuleRegistrar;
use LinkAdmin\AddonEngine\Contracts\AreaRegistrar;
use Throwable;

/**
 * 宿主契约解析器 —— 引擎访问宿主能力的唯一入口。每个 accessor 返回 **null = 宿主没提供该能力**，调用方按「跳过这一步」处理。
 */
final class HostContracts
{
    public function __construct(
        protected readonly Container $app,
    ) {}

    /**
     * 端注册器 —— 插件的自定义端要写进宿主的端注册表（框架据此决定规则落哪张表、语言分区、路径判端）。⚠️ 宿主没提供 → 插件的自定义端**只有路由**，没有端语义（降级）。
     */
    public function areaRegistrar(): ?AreaRegistrar
    {
        return $this->resolve(AreaRegistrar::class);
    }

    /** 规则同步器（菜单 + 权限 → 规则表）。 */
    public function ruleRegistrar(): ?AddonRuleRegistrar
    {
        return $this->resolve(AddonRuleRegistrar::class);
    }

    /**
     * 规则**只读**查询口 —— 引擎体检（`ext:doctor`）问它「库里有哪些规则名」。⚠️ 宿主没提供 → doctor 跳过「规则名存在性」那两项检查（不猜、不报错）。
     */
    public function ruleInspector(): ?AddonRuleInspector
    {
        return $this->resolve(AddonRuleInspector::class);
    }

    /** 菜单派生缓存清理器。 */
    public function menuCache(): ?AddonMenuCache
    {
        return $this->resolve(AddonMenuCache::class);
    }

    /** 插件配置存储（DB overlay）。 */
    public function configStore(): ?AddonConfigStore
    {
        return $this->resolve(AddonConfigStore::class);
    }

    public function editorRegistrar(): ?AddonEditorRegistrar
    {
        return $this->resolve(AddonEditorRegistrar::class);
    }

    public function operationLogger(): ?AddonOperationLogger
    {
        return $this->resolve(AddonOperationLogger::class);
    }

    /**
     * 解析契约绑定；宿主没绑定 → 返回 null（调用方跳过该步）。⚠️ 走 `bound()` 而不是 `make()` 的 try/catch —— 区分「没绑定」与「解析失败」。
     */
    protected function resolve(string $interface): ?object
    {
        if (! $this->app->bound($interface)) {
            return null;
        }

        try {
            return $this->app->make($interface);
        } catch (Throwable $e) {
            Log::warning("[addon-host] 解析宿主契约 {$interface} 失败 → 按「宿主没提供」处理：".$e->getMessage());

            return null;
        }
    }
}
