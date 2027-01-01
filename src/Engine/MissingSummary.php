<?php

namespace LinkAdmin\AddonEngine\Engine;

/**
 * 缺依赖 / 缺能力清单 → 单行紧凑串（「展示名（状态）」用「、」连接）。⚠️ 必须单行 —— 后台 toast 是 `el.textContent = String(msg)`，换行符会被浏览器折成空格，多行 = 一长串读不下去的话。
 * @see AddonDependencyChecker::summarizeMissing() / AddonAbilityChecker::summarizeMissing()
 */
final class MissingSummary
{
    /**
     * @param  array<string,string>  $missing  「名 => 原因」映射（{@see AddonDependencyChecker::missing()} 的返回值）
     */
    public static function summarize(array $missing): string
    {
        if ($missing === []) {
            return '';
        }

        return implode('、', array_values($missing));
    }
}
