<?php

namespace LinkAdmin\AddonEngine\Service;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;

/**
 * 服务实现注册表 —— 「谁提供某个实现」的唯一裁决点。⚠️ **同 priority 时后注册者胜**，但**必须告警** —— 静默覆盖会让行为随插件加载顺序漂移。
 */
final class AddonService
{
    /** @var array<string, array{impl: string|callable, describe: ?string}> key => 默认实现 */
    private array $defaults = [];

    /** @var array<string, array<int, array{impl: string|callable, priority: int, describe: ?string, source: string, seq: int}>> */
    private array $providers = [];

    /** @var array<string, array<int, array{wrapper: callable, priority: int, seq: int}>> */
    private array $interceptors = [];

    /** @var array<string, array<int, ServiceConflict>> */
    private array $conflicts = [];

    /** @var array<string, true> 已记过的冲突对（winner.seq => loser.seq），防重复告警 */
    private array $seenConflicts = [];

    /** @var array<string, array<int, string>> 被重复 define 的 key → 后来者的实现描述 */
    private array $duplicates = [];

    /** @var array<int, array{key: string, impl: string, reason: string, source: ?string}> 被拒绝的扩展 */
    private array $rejected = [];

    private int $seq = 0;

    public function __construct(private readonly Container $app) {}

    // ─────────────────────────── 定义 ───────────────────────────

    /**
     * 声明某个 key 的**默认实现**（拥有该行为的一方调用）。⚠️ 重复 define → **不抛异常**（fail-open：市场插件写坏了不该让整站起不来）：保留**第一个**、记 error 日志、记进重复清单 → `ext:doctor` 会报出来。
     */
    public function define(string $key, string|callable $implementation, ?string $describe = null): void
    {
        if (isset($this->defaults[$key])) {
            $label = is_string($implementation) ? $implementation : '(closure)';
            $this->duplicates[$key][] = $label;

            Log::error("[ext-service] 服务 [{$key}] 的默认实现被重复定义 → 保留第一个（后来者：{$label}）");

            return;
        }

        $this->defaults[$key] = ['impl' => $implementation, 'describe' => $describe];

        // ⚠️ **立即绑容器**（不等 bindAll）—— 否则 bindAll 之前 resolve 这个 key 会 BindingResolutionException。
        $this->bindToContainer($key);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function duplicateDefines(): array
    {
        return $this->duplicates;
    }

    /**
     * @param  string  $impl  实现描述（类名 / '(callable)'）
     * @param  string  $reason  中文原因
     */
    private function reject(string $key, string $impl, string $reason, ?string $source): void
    {
        $this->rejected[] = ['key' => $key, 'impl' => $impl, 'reason' => $reason, 'source' => $source];

        Log::error("[ext-service] 服务 [{$key}] 的扩展被拒绝：{$reason}（{$impl}，来源：".($source ?? 'unknown').'）');
    }

    /**
     * @return array<int, array{key: string, impl: string, reason: string, source: ?string}>
     */
    public function rejected(): array
    {
        return $this->rejected;
    }

    // ─────────────────────────── 提供 ───────────────────────────

    /**
     * @param  string  $source  来源标记（插件名 / 'framework'），仅供自省展示
     */
    public function provide(
        string $key,
        string|callable $implementation,
        int $priority = 0,
        ?string $describe = null,
        ?string $source = null,
    ): void {
        // ⚠️ **注册时校验**（不等到解析时才发现）：类名必须真实存在，key 是接口时实现必须实现它；校验失败 → 跳过该条 + 记 error + 记进 rejected 清单（fail-open，但绝不静默）。
        if (is_string($implementation)) {
            if (! class_exists($implementation)) {
                $this->reject($key, $implementation, '实现类不存在', $source);

                return;
            }

            if (interface_exists($key) && ! is_a($implementation, $key, true)) {
                $this->reject($key, $implementation, '未实现接口 '.$key, $source);

                return;
            }
        } elseif (! $implementation instanceof \Closure) {
            $this->reject($key, '(callable)', '只支持「类名」或「Closure」', $source);

            return;
        }

        $this->providers[$key][] = [
            'impl' => $implementation,
            'priority' => $priority,
            'describe' => $describe,
            'source' => $source ?? 'unknown',
            'seq' => ++$this->seq,
        ];

        // ⚠️ **必须重新绑容器**，不只是 forgetInstance —— key 若从未 define() 过，容器里根本没有这个绑定，只 forgetInstance 的话 provide 完全无效。
        $this->bindToContainer($key);

        $this->detectConflict($key);
    }

    // ─────────────────────────── 拦截 ───────────────────────────

    /**
     * 包裹当前生效的实现（加日志 / 缓存 / 审计 / 多租户过滤）。⚠️ 包装顺序：priority **升序**（小的先包 → 大的在外层）→ 高 priority 最后看到结果。
     */
    public function intercept(string $key, callable $wrapper, int $priority = 0): void
    {
        $this->interceptors[$key][] = [
            'wrapper' => $wrapper,
            'priority' => $priority,
            'seq' => ++$this->seq,
        ];
    }

    // ─────────────────────────── 取 ───────────────────────────

    /**
     * 取当前生效的实现；key 是类 / 接口 → 返回实例（与 `app($key)` 同一个，容器单例）。
     */
    public function get(string $key): mixed
    {
        if ($this->isClassKey($key)) {
            // 容器已由 bindAll() 重绑 → 与 app($key) 同一个实例
            return $this->app->bound($key)
                ? $this->app->make($key)
                : $this->resolveInstance($key);
        }

        return $this->applyInterceptors($key, $this->rawValue($key));
    }

    // ─────────────────────────── 容器接线 ───────────────────────────

    /**
     * 把裁决结果绑进容器（**幂等**，可重复调用）。⚠️ 只处理「类 / 接口」形态的 key；点号字符串形态不进容器（消费方自己 `get()`）。
     */
    public function bindAll(): void
    {
        foreach ($this->keys() as $key) {
            if (! $this->isClassKey($key)) {
                continue;
            }

            // ⚠️ 清掉 boot 期被 resolve 的实例 —— 否则「先 resolve 后 provide」替换不生效
            $this->app->forgetInstance($key);

            $this->app->singleton($key, fn (): mixed => $this->resolveInstance($key));
        }
    }

    /**
     * 把某个 key 绑进容器（类 / 接口形态才绑；点号字符串形态由消费方自己 `get()`）。⚠️ 绑的是**闭包** → 容器真正解析时才裁决 → 之后的 provide 能自动生效。
     */
    private function bindToContainer(string $key): void
    {
        if (! $this->isClassKey($key)) {
            return;
        }

        $this->app->forgetInstance($key);
        $this->app->singleton($key, fn (): mixed => $this->resolveInstance($key));
    }

    // ─────────────────────────── 自省 ───────────────────────────

    /** @return array<int, string> */
    public function keys(): array
    {
        return array_values(array_unique(array_merge(array_keys($this->defaults), array_keys($this->providers))));
    }

    public function has(string $key): bool
    {
        return isset($this->defaults[$key]) || ! empty($this->providers[$key]);
    }

    /**
     * 该 key 的全部候选 —— **胜者排第一**（`ext:list` 直接取 [0] 就是当前生效的实现）。⚠️ 默认实现排在**最后**（除非它就是胜者）—— 它只是兜底，不是候选。
     *
     * @return array<int, array>
     */
    public function candidates(string $key): array
    {
        $winnerSeq = $this->winnerSeq($key);
        $out = [];

        foreach ($this->sortedCandidates($key) as $c) {
            $out[] = $c + ['winner' => $c['seq'] === $winnerSeq];
        }

        if (isset($this->defaults[$key])) {
            $default = [
                'impl' => $this->defaults[$key]['impl'],
                'priority' => null,          // null = 默认实现（不参与 priority 竞争）
                'describe' => $this->defaults[$key]['describe'],
                'source' => 'default',
                'seq' => 0,
                'winner' => $winnerSeq === 0,
            ];

            if ($winnerSeq === 0) {
                array_unshift($out, $default);
            } else {
                $out[] = $default;
            }
        }

        return $out;
    }

    /** @return array<int, ServiceConflict> */
    public function conflicts(string $key): array
    {
        return $this->conflicts[$key] ?? [];
    }

    /** @return array<int, ServiceConflict> */
    public function allConflicts(): array
    {
        $out = [];
        foreach ($this->conflicts as $list) {
            foreach ($list as $c) {
                $out[] = $c;
            }
        }

        return $out;
    }

    /** @return array<int, array{wrapper: callable, priority: int, seq: int}> */
    public function interceptors(string $key): array
    {
        return $this->sortedInterceptors($key);
    }

    /** 该 key 当前由谁提供（自省展示用；不实例化）。 */
    public function winnerSource(string $key): string
    {
        return $this->winnerSeq($key) === 0 ? 'default' : ($this->winnerEntry($key)['source'] ?? 'unknown');
    }

    // ─────────────────────────── 内部 ───────────────────────────

    /** 当前胜出的候选（无 provide → null，走默认实现）。 */
    private function winnerEntry(string $key): ?array
    {
        $sorted = $this->sortedCandidates($key);

        return $sorted[0] ?? null;
    }

    private function winnerSeq(string $key): int
    {
        return $this->winnerEntry($key)['seq'] ?? 0;
    }

    /**
     * 候选排序：**priority 降序 → 注册序号降序**（同 priority 时后注册者在前 = 胜）。⚠️ 用数组比较而不是 `?:` —— `?:` 在比较结果为 0 时会串到下一个表达式（经典坑）。
     */
    private function sortedCandidates(string $key): array
    {
        $list = $this->providers[$key] ?? [];
        if (count($list) < 2) {
            return $list;
        }

        usort($list, fn (array $a, array $b): int => [$b['priority'], $b['seq']] <=> [$a['priority'], $a['seq']]);

        return $list;
    }

    /** 拦截器排序：**priority 升序 → 注册序号升序**（小的先包 = 在内层）。 */
    private function sortedInterceptors(string $key): array
    {
        $list = $this->interceptors[$key] ?? [];
        if (count($list) < 2) {
            return $list;
        }

        usort($list, fn (array $a, array $b): int => [$a['priority'], $a['seq']] <=> [$b['priority'], $b['seq']]);

        return $list;
    }

    /** 未加工的实现值：类名 → 类名字符串；闭包 → 调用结果；其它 → 原值。 */
    private function rawValue(string $key): mixed
    {
        $impl = $this->winnerEntry($key)['impl'] ?? $this->defaults[$key]['impl'] ?? null;

        if ($impl === null) {
            throw ServiceNotDefinedException::forKey($key);
        }

        return $impl instanceof \Closure ? $impl($this->app) : $impl;
    }

    /** 实例化 + 套拦截器（类形态 key 用）。 */
    private function resolveInstance(string $key): mixed
    {
        $impl = $this->rawValue($key);

        $instance = (is_string($impl) && class_exists($impl)) ? $this->app->make($impl) : $impl;

        return $this->applyInterceptors($key, $instance);
    }

    private function applyInterceptors(string $key, mixed $value): mixed
    {
        foreach ($this->sortedInterceptors($key) as $i) {
            $value = ($i['wrapper'])($value);
        }

        return $value;
    }

    /** key 是不是「类 / 接口」形态（决定走不走容器）。 */
    private function isClassKey(string $key): bool
    {
        return class_exists($key) || interface_exists($key);
    }

    /**
     * 冲突检测：与当前胜出者**同 priority** 的其它候选 → 记冲突 + 告警。
     */
    private function detectConflict(string $key): void
    {
        $sorted = $this->sortedCandidates($key);
        if (count($sorted) < 2) {
            return;
        }

        $winner = $sorted[0];

        foreach ($sorted as $i => $candidate) {
            if ($i === 0 || $candidate['priority'] !== $winner['priority']) {
                continue;
            }

            $pair = $winner['seq'].':'.$candidate['seq'];
            if (isset($this->seenConflicts[$key.':'.$pair])) {
                continue;
            }
            $this->seenConflicts[$key.':'.$pair] = true;

            $conflict = new ServiceConflict($key, $winner, $candidate);
            $this->conflicts[$key][] = $conflict;

            Log::warning(
                "[ext-service] 服务 [{$key}] 冲突：{$winner['source']}(priority={$winner['priority']}) "
                ."与 {$candidate['source']}(priority={$candidate['priority']}) 同优先级 "
                .'→ 后注册者胜（顺序取决于插件加载顺序，请显式设置 priority）'
            );
        }
    }
}
