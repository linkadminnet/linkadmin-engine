<?php

namespace LinkAdmin\AddonEngine\Market;

use LinkAdmin\AddonEngine\Engine\AddonDependencyChecker;
use LinkAdmin\AddonEngine\Engine\AddonRequires;
use LinkAdmin\AddonEngine\Engine\VersionConstraint;

/**
 * 依赖「安装前提示」的合成器 —— 合成一份**可直接渲染**的依赖清单；安装期依赖不再阻断（见 {@see AddonLifecycleService}）。
 */
final class AddonDependencyInspector
{
    public function __construct(
        private readonly AddonMarketClient $client,
        private readonly AddonDependencyChecker $checker,
    ) {}

    /**
     * ⚠️ **传入已有的 client 实例**（别新建）：client 在构造时快照「外层请求的 host:port」。
     */
    public static function make(?AddonMarketClient $client = null): self
    {
        return new self(
            $client ?? AddonMarketClient::make(),
            app(AddonDependencyChecker::class),
        );
    }

    /**
     * @param  array<string,string>  $requires  「插件名 => 版本约束」（空约束 = 不限版本）
     * @return array{has_dependencies:bool, requires:array<string,string>, dependencies:array<int,array<string,mixed>>}
     */
    public function inspect(array $requires, ?string $token = null): array
    {
        $entries = [];

        $this->collect($requires, $token, $entries, [], true);

        return [
            'has_dependencies' => $entries !== [],
            'requires' => $requires,
            'dependencies' => array_values($entries),
        ];
    }

    /**
     * 递归展开依赖闭包（直接依赖 + 传递依赖）。
     *
     * @param  array<string,string>  $requires
     * @param  array<string,array<string,mixed>>  $entries
     * @param  string[]  $stack  当前展开链（防循环）
     */
    private function collect(
        array $requires,
        ?string $token,
        array &$entries,
        array $stack,
        bool $direct,
    ): void {
        foreach ($requires as $depName => $constraint) {
            $depName = (string) $depName;
            $constraint = (string) $constraint;

            if ($depName === '' || ! AddonRequires::isValidName($depName)) {
                continue;
            }

            if (isset($entries[$depName])) {
                // 传递依赖又被直接依赖到 → 升格成直接依赖
                if ($direct) {
                    $entries[$depName]['is_direct'] = true;
                }

                continue;
            }

            if (in_array($depName, $stack, true)) {
                continue;   // 循环依赖 —— 交给兼容性检查报错，这里不炸
            }

            [$entry, $transitive] = $this->entry($depName, $constraint, $token);

            $entry['is_direct'] = $direct;
            $entries[$depName] = $entry;

            if ($transitive !== []) {
                $stack[] = $depName;
                $this->collect($transitive, $token, $entries, $stack, false);
            }
        }
    }

    /**
     * @return array{0: array<string,mixed>, 1: array<string,string>} [条目, 该依赖的传递依赖声明]
     */
    private function entry(string $depName, string $constraint, ?string $token): array
    {
        $local = $this->checker->describe($depName, $constraint);

        $entry = [
            'name' => $depName,
            'constraint' => $constraint,
            'title' => $this->checker->displayNameOf($depName),
            'installed_version' => $local['version'],
            'enabled' => $local['enabled'],
            'price' => 0.0,
            'owned' => false,
            'latest_version' => '',
            'target_version' => '',
            'state' => $local['state'],
            'installable' => false,
            'checked' => false,
            'reason' => null,
            'is_direct' => true,
        ];

        // ① 已就绪（已装 + 已启用 + 版本满足）→ 不用装；⚠️ **仍要展开传递依赖** —— 否则「依赖的依赖」缺失会被静默隐藏。
        if ($local['state'] === 'enabled' && $local['version_ok']) {
            $entry['state'] = 'satisfied';

            return [$entry, $this->checker->requiresOf($depName)];
        }

        // ② 已装未启用 + 版本满足 → 只需启用（**不查市场**：本地已有）
        if ($local['state'] === 'installed_disabled' && $local['version_ok']) {
            $entry['installable'] = true;
            $entry['checked'] = true;
            $entry['reason'] = '已安装，勾选后将一并启用';

            return [$entry, $this->checker->requiresOf($depName)];
        }

        // ③ 约束写法不认识 → fail closed（不可装，但给出可读原因）
        if ($constraint !== '') {
            $unsupported = VersionConstraint::unsupportedReason($constraint);
            if ($unsupported !== null) {
                $entry['state'] = 'unresolvable';
                $entry['reason'] = "版本约束无法解析: {$unsupported}";

                return [$entry, []];
            }
        }

        // ④ 市场信息
        try {
            $info = $this->client->info($depName, $token);
        } catch (\Throwable $e) {
            $entry['state'] = 'market_unavailable';
            $entry['reason'] = '市场查询失败：'.mb_substr($e->getMessage(), 0, 80);

            return [$entry, []];
        }

        if (! is_array($info) || $info === []) {
            $entry['state'] = 'not_in_market';
            $entry['reason'] = '市场里没有这个插件';

            return [$entry, []];
        }

        $entry['title'] = (string) ($info['title'] ?? '') ?: $this->checker->displayNameOf($depName);
        $entry['price'] = (float) ($info['price'] ?? 0);
        $entry['latest_version'] = (string) ($info['version'] ?? '');

        // ⑤ 购买校验 —— 付费未购 → 不可勾选；⚠️ 权限判定复用 `/info` 响应的 `owned`（服务端 `resolveAccess()` 算的「有没有使用权」），与 `/download` `/valid` 的闸门**同一套口径**；⚠️ **必须排在选版本之前** —— 否则未购依赖会误报成「市场里没有满足约束的版本」。
        if ($entry['price'] > 0) {
            $entry['owned'] = (bool) ($info['owned'] ?? false);
            if (! $entry['owned']) {
                $entry['state'] = 'paid_not_owned';
                $entry['reason'] = '需先购买（¥'.number_format($entry['price'], 2).'）';

                return [$entry, []];
            }
        } else {
            $entry['owned'] = true;
        }

        // ⑥ 挑一个满足约束的版本
        [$target, $transitive] = $this->pickVersion($info, $constraint);
        $entry['target_version'] = $target;

        if ($target === '') {
            $entry['state'] = 'unresolvable';
            $entry['reason'] = $constraint === ''
                ? '市场里没有可安装的版本'
                : "市场里没有满足约束 {$constraint} 的版本";

            return [$entry, []];
        }

        $entry['installable'] = true;
        $entry['checked'] = true;

        return [$entry, $transitive];
    }

    /**
     * 从市场返回的 `versions[]` 里挑一个**能用在我这儿**的版本。⚠️ 判据 = 第一个「`allowed` 不为 false 且满足约束」的版本（`versions[]` 按入库 id 倒序 ⇒ 新的在前）；`allowed` 折了平台版本 / 权限 / 授权区间 / 升级来源四件事 → **false 的版本装了也装不上**；**显示侧与安装侧共用这一条** ⇒ 弹窗显示的版本 = 实际装的版本。
     * @param  array<string,mixed>  $info  `/info` 的 data（整行目录数据）
     * @return string 空串 = 没有可用版本
     */
    public static function pickUsableVersion(array $info, string $constraint): string
    {
        $versions = is_array($info['versions'] ?? null) ? $info['versions'] : [];

        // 兜底：市场没给 versions[] → 用顶层 version
        if ($versions === []) {
            $v = (string) ($info['version'] ?? '');
            if ($v === '') {
                return '';
            }
            if ($constraint !== '' && ! VersionConstraint::satisfies($constraint, $v)) {
                return '';
            }

            return $v;
        }

        foreach ($versions as $row) {
            $v = is_array($row) ? (string) ($row['version'] ?? '') : (string) $row;
            if ($v === '') {
                continue;
            }
            // ⚠️ `allowed=false` = 这版用在我这儿（没权限 / 不兼容 / 授权区间外）→ 不选
            if (is_array($row) && array_key_exists('allowed', $row) && ! $row['allowed']) {
                continue;
            }
            if ($constraint !== '' && ! VersionConstraint::satisfies($constraint, $v)) {
                continue;
            }

            return $v;
        }

        return '';
    }

    /**
     * @param  array<string,mixed>  $info
     * @return array{0:string, 1:array<string,string>} [版本号, 该版本的传递依赖声明]
     */
    private function pickVersion(array $info, string $constraint): array
    {
        $versions = is_array($info['versions'] ?? null) ? $info['versions'] : [];

        // ⚠️ 选版本的判据只有一份 —— 与安装侧（`AddonLifecycleService`）共用 → 显示 = 实际。
        $picked = self::pickUsableVersion($info, $constraint);
        if ($picked === '') {
            return ['', []];
        }

        foreach ($versions as $row) {
            if (! is_array($row) || (string) ($row['version'] ?? '') !== $picked) {
                continue;
            }
            $transitive = [];
            $raw = $row['requires'] ?? null;
            // ⚠️ 市场返回的 `requires` 必须是「插件名 => 约束」映射 —— 形状不对（列表 / 非数组）就当「没有传递依赖」，否则依赖名会变成 0/1。
            if (is_array($raw) && $raw !== [] && ! array_is_list($raw)) {
                $transitive = $raw;
            }

            return [$picked, $transitive];
        }

        return [$picked, []];
    }
}
