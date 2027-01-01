<?php

namespace LinkAdmin\AddonEngine\Service;

/**
 * 权限收回表 —— 「这条规则谁都不给」。
 * ⚠️ **与 {@see Mask} 是两个语义，别混用**：`Deny` 收权限（非超管 403，超管仍能进），`Mask` 关功能（404 / 不显示）。
 */
final class Deny
{
    /** @var array<string, array{id: string, reason: ?string, source: ?string}> 规则名 => 记录 */
    private array $denied = [];

    /**
     * @param  string  $ruleName  规则名（`admin.addon.center.forum.view`）
     */
    public function permission(string $ruleName, ?string $reason = null, ?string $source = null): void
    {
        if ($ruleName === '') {
            return;
        }

        $this->denied[$ruleName] = [
            'id' => $ruleName,
            'reason' => $reason,
            'source' => $source,
        ];
    }

    public function isDenied(string $ruleName): bool
    {
        return $ruleName !== '' && isset($this->denied[$ruleName]);
    }

    /** @return array<string, array{id: string, reason: ?string, source: ?string}> */
    public function all(): array
    {
        return $this->denied;
    }

    public function count(): int
    {
        return count($this->denied);
    }
}
