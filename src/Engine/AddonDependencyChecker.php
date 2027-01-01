<?php

namespace LinkAdmin\AddonEngine\Engine;

use Illuminate\Support\Facades\DB;

/**
 * 插件硬依赖检查器 —— addon.json 的 requires 段：依赖插件没装 / 没启用 / 版本不满足，依赖方就装不了、也启不了。⚠️ 依赖的版本约束语义与 platform 段完全一致（同一个 VersionConstraint）。
 */
final class AddonDependencyChecker
{
    /** 依赖状态：磁盘上都没有 ⇒ 确实没装。 */
    public const STATE_NOT_INSTALLED = 'not_installed';

    /** 依赖状态：装了但没启用（行缺失 / 软删 / status≠1）。 */
    public const STATE_INSTALLED_DISABLED = 'installed_disabled';

    public const STATE_ENABLED = 'enabled';

    /** 依赖状态：已装已启用但版本不满足约束。 */
    public const STATE_VERSION_MISMATCH = 'version_mismatch';

    public function __construct(
        private readonly AddonManager $manager,
    ) {}

    /**
     * 本地 manifest 声明的依赖（插件名 => 约束）—— 不在磁盘上 → 空数组。⚠️ 给「依赖闭包」用：某个依赖已就绪时仍要展开它的传递依赖 —— 否则「依赖的依赖」缺失会被静默隐藏。
     */
    public function requiresOf(string $name): array
    {
        $manifest = $this->manifestOf($name);

        return $manifest?->requires ?? [];
    }

    public function displayNameOf(string $name): string
    {
        $manifest = $this->manifestOf($name);

        return $manifest?->displayName() ?: $name;
    }

    /**
     * 面向用户的插件称呼 —— 只给展示名（addon.json 的 title）；⚠️ 别名（pay / wechat-mp / center）是开发者视角的内部标识，用户在后台看不懂 → 提示语里不出现别名。
     */
    public function label(string $name): string
    {
        return $this->displayNameOf($name);
    }

    /**
     * 某个依赖的本地状态快照 —— 供「安装前提示」用（哪个能装 / 哪个要买 / 哪个已就绪）；{@see missing()} 给的是「缺了哪些依赖」的结论。
     * @param  string  $constraint  版本约束（空串 = 不限版本）
     * @return array{name: string, constraint: string, on_disk: bool, installed: bool, enabled: bool,
     *     version: string, version_ok: bool, state: string, reason: string|null}
     */
    public function describe(string $name, string $constraint = ''): array
    {
        return $this->describeWith($this->addonRow($name), $name, $constraint);
    }

    /** {@see describe()} 的内核 —— sys_addon 行由调用方给（unsatisfied() 一次取全表，循环内不再逐个查库）。 */
    protected function describeWith(?object $row, string $name, string $constraint): array
    {
        $manifest = $this->manifestOf($name);

        $onDisk = $manifest !== null;
        // ⚠️ 「已装」= 磁盘上有（addons/<name>/addon.json 在）—— 不只看 sys_addon 的行：该行可能根本不存在或已被删，只看行会把磁盘上明明在的依赖判成 not_installed。
        $installed = $row !== null || $onDisk;
        $enabled = $row !== null && (int) $row->status === 1;
        $version = $manifest?->version ?? '';

        $state = match (true) {
            ! $onDisk => self::STATE_NOT_INSTALLED,
            ! $enabled => self::STATE_INSTALLED_DISABLED,
            default => self::STATE_ENABLED,
        };

        // 版本约束只在本地已装时判 —— 没装的话「装哪个版本」由市场侧选。
        $versionOk = true;
        $reason = null;

        if ($onDisk && $constraint !== '') {
            $unsupported = VersionConstraint::unsupportedReason($constraint);
            if ($unsupported !== null) {
                $versionOk = false;
                $reason = __('linkadmin-engine::lifecycle.Version constraint cannot be parsed: :reason', [
                    'reason' => $unsupported,
                ]);
            } elseif (! VersionConstraint::satisfies($constraint, $version)) {
                $versionOk = false;
                $reason = __('linkadmin-engine::lifecycle.Version not satisfied: requires :constraint, current :version', [
                    'constraint' => $constraint,
                    'version' => $version,
                ]);
            }
        }

        if (! $versionOk) {
            $state = self::STATE_VERSION_MISMATCH;
        }

        return [
            'name' => $name,
            'constraint' => $constraint,
            'on_disk' => $onDisk,
            'installed' => $installed,
            'enabled' => $enabled,
            'version' => $version,
            'version_ok' => $versionOk,
            'state' => $state,
            'reason' => $reason,
        ];
    }

    /**
     * 未满足的依赖 → 插件名 => 原因映射（供 CLI 提示 / HTTP 返回体）；⚠️ 这是唯一的「依赖满不满足」入口。
     * @param  array<string,string>  $requires
     * @return array<string,string>
     */
    public function missing(array $requires, bool $requireEnabled = true): array
    {
        $out = [];

        foreach ($requires as $depName => $constraint) {
            $depName = (string) $depName;

            if (! AddonRequires::isValidName($depName)) {
                $out[$depName] = __('linkadmin-engine::lifecycle.Dependency name :name is invalid (only letters / digits / - _ . / are allowed)', [
                    'name' => $depName,
                ]);
            }
        }

        foreach ($this->unsatisfied($requires, $requireEnabled) as $depName => $d) {
            $out[$depName] = $this->missingReason($d);
        }

        return $out;
    }

    /**
     * @param  array<string,string>  $missing  {@see missing()} 的返回值
     */
    public function summarizeMissing(array $missing): string
    {
        return MissingSummary::summarize($missing);
    }

    /**
     * 缺依赖的处理命令（插件名 => 命令）—— CLI 细节行（-v）用；⚠️ 只给 CLI：后台界面里插件有按钮可点。
     * @param  array<string,string>  $requires
     * @return array<string,string>
     */
    public function missingCommands(array $requires, bool $requireEnabled = true): array
    {
        $out = [];

        foreach ($this->unsatisfied($requires, $requireEnabled) as $depName => $d) {
            $out[$depName] = match ($d['state']) {
                self::STATE_NOT_INSTALLED => "php artisan addon:install {$depName}",
                self::STATE_INSTALLED_DISABLED => "php artisan addon:enable {$depName}",
                self::STATE_VERSION_MISMATCH => __('linkadmin-engine::lifecycle.Please upgrade the plugin :name first', [
                    'name' => $depName,
                ]),
                default => '',
            };
        }

        return $out;
    }

    /**
     * 未满足的依赖（只含合法依赖名）—— 插件名 => describe() 结果；missing() 与 missingCommands() 的判定口径必须一致，所以共用这一份。
     * @param  array<string,string>  $requires
     * @return array<string,array<string,mixed>>
     */
    protected function unsatisfied(array $requires, bool $requireEnabled): array
    {
        $out = [];
        $rows = null;   // 懒取：没有合法依赖名就一条查询都不打

        foreach ($requires as $depName => $constraint) {
            $depName = (string) $depName;
            $constraint = (string) $constraint;

            if (! AddonRequires::isValidName($depName)) {
                continue;
            }

            $rows ??= $this->addonRows();
            $d = $this->describeWith($rows[$depName] ?? null, $depName, $constraint);

            if ($d['state'] === self::STATE_ENABLED && $d['version_ok']) {
                continue;
            }

            // install 只要求「已安装」，enable 才要求「已启用」
            if (! $requireEnabled && $d['state'] === self::STATE_INSTALLED_DISABLED) {
                continue;
            }

            $out[$depName] = $d;
        }

        return $out;
    }

    /**
     * 缺失依赖的紧凑原因（CLI / 前端直接显示）；⚠️ 全角「（）」不能改成半角 —— 框架 BaseController::humanizePluginNames() 靠「别名 + 全角左括号」把别名换成展示名，改半角会让替换静默失效。
     */
    protected function missingReason(array $d): string
    {
        $label = $this->label($d['name']);

        return match ($d['state']) {
            self::STATE_NOT_INSTALLED => __('linkadmin-engine::lifecycle.Plugin :label（not installed）', [
                'label' => $label,
            ]),
            self::STATE_INSTALLED_DISABLED => __('linkadmin-engine::lifecycle.Plugin :label（not enabled）', [
                'label' => $label,
            ]),
            self::STATE_VERSION_MISMATCH => __('linkadmin-engine::lifecycle.Plugin :label（:reason）', [
                'label' => $label,
                'reason' => $d['reason'],
            ]),
            default => __('linkadmin-engine::lifecycle.Plugin :label（not satisfied）', [
                'label' => $label,
            ]),
        };
    }

    /**
     * 只查版本约束（不查装没装 / 启没启用）—— 供 boot 期告警用；⚠️ 零 DB 查询：比对的版本取自磁盘上的 addons/<name>/addon.json（manifest 缓存里就有）。
     * @param  array<string,string>  $requires  「插件名 => 版本约束」
     * @return string[] 不满足的原因（空数组 = 全部满足）
     */
    public function versionUnsatisfied(array $requires): array
    {
        $reasons = AddonRequires::invalidReasons($requires);

        foreach ($requires as $depName => $versionConstraint) {
            $depName = (string) $depName;
            $versionConstraint = (string) $versionConstraint;

            if (! AddonRequires::isValidName($depName) || $versionConstraint === '') {
                continue;
            }

            // ⚠️ 约束写法不认识 → invalidReasons() 已经报过一次了，别再报一遍
            if (VersionConstraint::unsupportedReason($versionConstraint) !== null) {
                continue;
            }

            $manifest = $this->manifestOf($depName);
            if ($manifest === null) {
                $reasons[] = __('linkadmin-engine::lifecycle.Plugin :label（does not exist）', [
                    'label' => $this->label($depName),
                ]);

                continue;
            }

            $reason = $this->versionReason($depName, $versionConstraint, $manifest->version);
            if ($reason !== null) {
                $reasons[] = $reason;
            }
        }

        return $reasons;
    }

    /**
     * 版本约束比对 —— 返回原因（null = 满足）；⚠️ 约束写法不认识 → 判不满足（fail closed），并给出可读原因。
     */
    protected function versionReason(string $depName, string $versionConstraint, string $installedVersion): ?string
    {
        if ($versionConstraint === '') {
            return null;
        }

        $unsupported = VersionConstraint::unsupportedReason($versionConstraint);
        if ($unsupported !== null) {
            return __('linkadmin-engine::lifecycle.Plugin :label（version constraint cannot be parsed: :reason）', [
                'label' => $this->label($depName),
                'reason' => $unsupported,
            ]);
        }

        if (! VersionConstraint::satisfies($versionConstraint, $installedVersion)) {
            return __('linkadmin-engine::lifecycle.Plugin :label（version not satisfied: requires :constraint, current :version）', [
                'label' => $this->label($depName),
                'constraint' => $versionConstraint,
                'version' => $installedVersion,
            ]);
        }

        return null;
    }

    /**
     * 谁硬依赖 $addonName —— 只算已启用的（sys_addon.status = 1）。⚠️ status 现在是二值（0=停用 / 1=启用）——「已装未启用」与「已停用」都是 0，库里分不开 → 统一按「没在跑 ⇒ 不构成阻碍」处理（与 {@see AddonAbilityChecker::dependents()} 同口径）。
     */
    public function dependents(string $addonName): array
    {
        $names = [];
        $rows = $this->addonRows();

        foreach ($this->manager->all() as $manifest) {
            if ($manifest->name === $addonName) {
                continue;
            }

            if (! array_key_exists($addonName, $manifest->requires)) {
                continue;
            }

            $row = $rows[$manifest->name] ?? null;
            if ($row !== null && (int) $row->status === 1) {
                $names[] = $manifest->name;
            }
        }

        return $names;
    }

    protected function manifestOf(string $name): ?AddonManifest
    {
        return $this->manager->all()->first(fn (AddonManifest $m) => $m->name === $name);
    }

    /** `sys_addon` 行（未迁移 / 查不到 → null）。 */
    protected function addonRow(string $name): ?object
    {
        try {
            return DB::table('sys_addon')->where('name', $name)->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * sys_addon 全表（插件名 => 行）—— 循环里要查多个插件时用它，别逐个 addonRow()。⚠️ 与 {@see addonRow()} 同口径：表还没迁移（全新安装期）→ 空数组，不抛。
     */
    protected function addonRows(): array
    {
        try {
            return DB::table('sys_addon')->get()->keyBy('name')->all();
        } catch (\Throwable $e) {
            return [];
        }
    }
}
