<?php

namespace LinkAdmin\AddonEngine\Engine;

/**
 * 插件**能力依赖**检查器 —— addon.json 的 `ability_requires` 段：需要的能力没人提供 / 提供方版本不满足，就装不了、也启不了。
 * ⚠️ 与 {@see AddonDependencyChecker}（`requires` 硬依赖）不同：`ability_requires` 只说「需要哪种能力」，由运行时决定谁提供；**只认已启用的提供方**（装了没启用的插件提供不了任何能力）。
 */
final class AddonAbilityChecker
{
    /** 能力没人提供。 */
    public const STATE_NOT_PROVIDED = 'not_provided';

    /** 能力有人提供（版本是否满足另看 `version_ok`）。 */
    public const STATE_PROVIDED = 'provided';

    /** 能力有人提供但版本不满足约束。 */
    public const STATE_VERSION_MISMATCH = 'version_mismatch';

    /**
     * @param  AddonManager  $manager  插件清单来源（磁盘上的 addon.json）
     * @param  (callable(string):string)|null  $labelResolver  能力标识 → 展示名（宿主提供；null = 用标识本身）⚠️ 能力名是机器标识（`sms`），展示名由宿主给（引擎保持零业务）。
     */
    public function __construct(
        private readonly AddonManager $manager,
        private $labelResolver = null,
    ) {}

    /** 本次请求内算好的「已启用插件提供的能力」（带缓存）。 */
    private ?array $providedCache = null;

    /**
     * ⚠️ 多个提供方 → 取**最高版本**（能力向后兼容，低版本提供方不拖后腿）。
     *
     * @return array<string, array{version: string, providers: array<int,string>}>
     */
    public function provided(): array
    {
        // ⚠️ **一次请求内只算一次** —— describe() / missing() 逐个能力查，不缓存的话每个能力都重跑一遍「扫盘 + 查库」。
        if ($this->providedCache !== null) {
            return $this->providedCache;
        }

        $out = [];

        foreach ($this->enabledManifests() as $manifest) {
            foreach ($manifest->abilities as $ability => $version) {
                $ability = (string) $ability;

                if (! AddonAbilities::isValidName($ability)) {
                    continue;
                }

                $version = (string) $version;

                if (! isset($out[$ability])) {
                    $out[$ability] = ['version' => $version, 'providers' => [$manifest->name]];

                    continue;
                }

                $out[$ability]['providers'][] = $manifest->name;

                if ($this->isHigher($version, (string) $out[$ability]['version'])) {
                    $out[$ability]['version'] = $version;
                }
            }
        }

        return $this->providedCache = $out;
    }

    /**
     * 谁**依赖这个插件提供的能力** —— 已启用、且 `ability_requires` 指向本插件所声明能力的插件。
     * ⚠️ 与 {@see AddonDependencyChecker::dependents()} 同款的**反向保护**：停用 / 卸载提供方 → 消费方还在跑，但它的能力没了 → 必须拦住（除非 --force）。
     *
     * @return array<int,string> 依赖方插件名
     */
    public function dependents(string $providerAddon): array
    {
        $abilities = $this->abilitiesOf($providerAddon);

        if ($abilities === []) {
            return [];
        }

        $enabled = $this->enabledAddonNames();
        $out = [];

        foreach ($this->manager->all() as $manifest) {
            if ($manifest->name === $providerAddon) {
                continue;
            }

            if (! in_array($manifest->name, $enabled, true)) {
                continue;
            }

            foreach (array_keys($manifest->abilityRequires) as $ability) {
                if (in_array((string) $ability, $abilities, true)) {
                    $out[] = $manifest->name;

                    break;
                }
            }
        }

        return $out;
    }

    /** 某个插件声明提供的能力名（**只认它自己声明的**，不看是否已启用）。 */
    public function abilitiesOf(string $addonName): array
    {
        $manifest = $this->manager->all()->first(fn (AddonManifest $m) => $m->name === $addonName);

        if ($manifest === null) {
            return [];
        }

        return array_values(array_filter(
            array_map('strval', array_keys($manifest->abilities)),
            fn (string $a) => $a !== '' && AddonAbilities::isValidName($a),
        ));
    }

    /** 某个能力当前可用的版本（没人提供 → null）。 */
    public function versionOf(string $ability): ?string
    {
        return $this->provided()[$ability]['version'] ?? null;
    }

    /** 某个能力是不是有人提供（且已启用）。 */
    public function has(string $ability): bool
    {
        return array_key_exists($ability, $this->provided());
    }

    /**
     * 某个能力是不是**满足约束**。⚠️ 没人提供 → 不满足（fail closed）；提供方写「不限版本」（`*` / 空串）→ **满足任何约束**（否则空版本会被当成「未知 → fail closed」）。
     */
    public function satisfies(string $ability, string $constraint): bool
    {
        $version = $this->versionOf($ability);

        if ($version === null) {
            return false;
        }

        if ($version === '') {
            return true;   // 提供方声明「不限版本」
        }

        return VersionConstraint::satisfies($constraint, $version);
    }

    /**
     * 某个能力的状态快照 —— 供「安装前提示」用。
     *
     * @param  string  $constraint  版本约束（空串 = 不限版本）
     * @return array{name: string, constraint: string, label: string, provided: bool, version: string,
     *     providers: array<int,string>, version_ok: bool, state: string, reason: string|null}
     */
    public function describe(string $ability, string $constraint = ''): array
    {
        $provided = $this->provided();
        $entry = $provided[$ability] ?? null;

        $version = (string) ($entry['version'] ?? '');
        $providers = array_values((array) ($entry['providers'] ?? []));

        $state = $entry === null ? self::STATE_NOT_PROVIDED : self::STATE_PROVIDED;
        $reason = null;
        $versionOk = true;

        if ($entry === null) {
            $reason = __('linkadmin-engine::lifecycle.Capability :label（not provided by any enabled plugin）', [
                'label' => $this->labelOf($ability),
            ]);
        } elseif ($constraint !== '' && $version !== '') {
            $unsupported = VersionConstraint::unsupportedReason($constraint);

            if ($unsupported !== null) {
                $versionOk = false;
                $state = self::STATE_VERSION_MISMATCH;
                $reason = __('linkadmin-engine::lifecycle.Capability :label（version constraint cannot be parsed: :reason）', [
                    'label' => $this->labelOf($ability),
                    'reason' => $unsupported,
                ]);
            } elseif (! VersionConstraint::satisfies($constraint, $version)) {
                $versionOk = false;
                $state = self::STATE_VERSION_MISMATCH;
                $reason = __('linkadmin-engine::lifecycle.Capability :label（version not satisfied: requires :constraint, current :version）', [
                    'label' => $this->labelOf($ability),
                    'constraint' => $constraint,
                    'version' => $version,
                ]);
            }
        }

        return [
            'name' => $ability,
            'constraint' => $constraint,
            'label' => $this->labelOf($ability),
            'provided' => $entry !== null,
            'version' => $version,
            'providers' => $providers,
            'version_ok' => $versionOk,
            'state' => $state,
            'reason' => $reason,
        ];
    }

    /**
     * 未满足的能力依赖 → 「能力名 => 原因」映射（供 CLI 提示 / HTTP 返回体）。
     *
     * @param  array<string,string>  $abilityRequires  「能力名 => 版本约束」
     * @return array<string,string>
     */
    public function missing(array $abilityRequires): array
    {
        $out = [];

        foreach ($abilityRequires as $ability => $constraint) {
            $ability = (string) $ability;

            if (! AddonAbilities::isValidName($ability)) {
                $out[$ability] = __('linkadmin-engine::lifecycle.Capability name :name is invalid (only letters / digits / - _ . are allowed)', [
                    'name' => $ability,
                ]);

                continue;
            }

            $d = $this->describe($ability, (string) $constraint);

            if ($d['state'] === self::STATE_PROVIDED && $d['version_ok']) {
                continue;
            }

            $out[$ability] = (string) $d['reason'];
        }

        return $out;
    }

    /** 缺能力清单 → 单行紧凑串（「展示名（状态）」用「、」连接）。 */
    public function summarizeMissing(array $missing): string
    {
        return MissingSummary::summarize($missing);
    }

    /** 能力标识 → 展示名 —— 宿主没给解析器 → 用标识本身。 */
    public function labelOf(string $ability): string
    {
        if ($this->labelResolver !== null) {
            try {
                $label = (string) ($this->labelResolver)($ability);
            } catch (\Throwable $e) {
                $label = '';
            }

            if ($label !== '') {
                return $label;
            }
        }

        return $ability;
    }

    /**
     * 已启用插件的清单（能力提供方）。⚠️ 判据 = `sys_addon.status = 1`（已启用）**或** addon.json 标 `system: true`（恒装载）。
     *
     * @return array<int,AddonManifest>
     */
    protected function enabledManifests(): array
    {
        $enabled = $this->enabledAddonNames();

        $out = [];

        foreach ($this->manager->all() as $manifest) {
            if (! in_array($manifest->name, $enabled, true) && ! $manifest->system) {
                continue;
            }

            $out[] = $manifest;
        }

        return $out;
    }

    /**
     * 能力声明的**写法问题**（能力名非法 / 版本解析不了）—— 供 boot 期告警用。
     * ⚠️ 与 {@see AddonDependencyChecker::versionUnsatisfied()} 同款：**只告警不阻断**，但**必须告警** —— 否则消费方只会看到「没人提供这个能力」，提示语指向错误的方向。
     *
     * @return array<int,string>
     */
    public function declarationProblems(AddonManifest $manifest): array
    {
        $out = [];

        foreach (AddonAbilities::invalidReasons($manifest->abilities, $manifest->abilityRequires) as $reason) {
            $out[] = $reason;
        }

        return $out;
    }

    /**
     * 已启用插件的名清单（`sys_addon.status = 1`）—— 委派给 {@see AddonManager::enabledNames()}（带缓存 + 「表还没迁移静默返空 / 其余失败 `Log::error` 留痕」的统一口径）。
     *
     * @return array<int,string>
     */
    protected function enabledAddonNames(): array
    {
        return $this->manager->enabledNames();
    }

    /** 版本 a 是否比 b 高（任一为空 → false）。 */
    protected function isHigher(string $a, string $b): bool
    {
        if ($a === '') {
            return false;
        }

        if ($b === '') {
            return true;
        }

        return version_compare($a, $b, '>');
    }
}
