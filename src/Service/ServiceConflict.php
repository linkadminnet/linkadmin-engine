<?php

namespace LinkAdmin\AddonEngine\Service;

/**
 * 服务冲突记录 —— 两个候选同 priority，谁赢由注册顺序决定。⚠️ 存在即说明「**这个服务的行为依赖插件加载顺序**」→ 必须显式设置 priority 消除歧义。
 */
final readonly class ServiceConflict
{
    public function __construct(
        public string $key,
        public array $winner,   // {impl, priority, describe, source, seq}
        public array $loser,    // 同上
    ) {}

    public function priority(): int
    {
        return (int) $this->winner['priority'];
    }

    public function winnerSource(): string
    {
        return (string) ($this->winner['source'] ?? 'unknown');
    }

    public function loserSource(): string
    {
        return (string) ($this->loser['source'] ?? 'unknown');
    }

    public function describe(): string
    {
        return sprintf(
            '%s 冲突：%s(p=%d) vs %s(p=%d) → 后注册者胜',
            $this->key,
            $this->winnerSource(),
            $this->priority(),
            $this->loserSource(),
            (int) $this->loser['priority'],
        );
    }
}
