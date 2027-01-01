<?php

namespace LinkAdmin\AddonEngine\Contracts;

/**
 * 宿主规则体系的只读查询口 —— 引擎体检（`ext:doctor`）用。⚠️ 引擎包不认 `App\` 命名空间 → 这两个问题只能由宿主回答；宿主没提供本契约 → 引擎跳过这两项检查。
 */
interface AddonRuleInspector
{
    /**
     * 库里全部规则名（宿主所有规则表的 `name` union）—— 核对「被遮罩 / 被收回的规则名」在库里到底存不存在。
     *
     * @return array<int, string>
     */
    public function ruleNames(): array;

    /**
     * 是不是宿主框架的核心菜单规则（关掉它 → 侧栏那一支会空掉）。⚠️ 判据由宿主定（命名规范是宿主的事）—— 引擎不自己抄一份正则。
     */
    public function isFrameworkMenuRule(string $ruleName): bool;
}
