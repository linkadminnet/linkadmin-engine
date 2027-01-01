<?php

namespace LinkAdmin\AddonEngine\Contracts;

/**
 * 操作日志记录器 —— 记录插件装 / 升 / 卸等变更。⚠️ 契约里没有 `target` 模型参数：引擎记录的是「插件」这种非 Eloquent 资源，传模型反而会把宿主的 Model 基类泄漏进包。
 */
interface AddonOperationLogger
{
    /**
     * @param  string  $action  动作（install / upgrade / uninstall …）
     * @param  string  $resource  资源标识（引擎固定传 `addons`）
     * @param  array  $extra  附加信息（`label` / `version` / `from` / `to` …）
     * @param  bool  $status  true=成功 / false=失败
     * @param  string|null  $error  失败时的错误信息
     */
    public function record(
        string $action,
        string $resource,
        array $extra = [],
        bool $status = true,
        ?string $error = null,
    ): void;
}
