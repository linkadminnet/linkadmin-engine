<?php

namespace LinkAdmin\AddonEngine\Service;

/**
 * 屏蔽表 —— 「把这个功能**关掉**」。⚠️ **与 {@see Deny} 是两个语义**：`Mask` 关功能（404 / 不显示），`Deny` 收权限（非超管 403，超管仍能进）。
 */
final class Mask
{
    /** @var array<string, array<string, array{id: string, reason: ?string, source: ?string}>> target => id => 遮罩 */
    private array $masks = [];

    /**
     * @param  string|null  $source  来源标记（插件名 / 'framework'），仅供自省展示
     */
    public function add(MaskTarget $target, string $id, ?string $reason = null, ?string $source = null): void
    {
        if ($id === '') {
            return;
        }

        $this->masks[$target->value][$id] = [
            'id' => $id,
            'reason' => $reason,
            'source' => $source,
        ];
    }

    public function isMasked(MaskTarget $target, string $id): bool
    {
        if ($id === '') {
            return false;
        }

        return isset($this->masks[$target->value][$id]);
    }

    /** @return array<string, array{id: string, reason: ?string, source: ?string}> */
    public function masksFor(MaskTarget $target): array
    {
        return $this->masks[$target->value] ?? [];
    }

    /** @return array<string, array<string, array{id: string, reason: ?string, source: ?string}>> */
    public function all(): array
    {
        return $this->masks;
    }

    public function count(): int
    {
        $n = 0;
        foreach ($this->masks as $list) {
            $n += count($list);
        }

        return $n;
    }
}
