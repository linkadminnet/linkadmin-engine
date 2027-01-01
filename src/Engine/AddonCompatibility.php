<?php

namespace LinkAdmin\AddonEngine\Engine;

/**
 * 插件 ↔ 当前系统的兼容性校验。⚠️ 原因片段走 `__()`（跟随站点语言）—— 它们会被异常消息原样带进后台界面。
 */
final class AddonCompatibility
{
    /**
     * 完整检查（插件目录 + 平台约束）。
     *
     * @param  string  $addonPath  插件目录（含 addon.json / composer.json）
     * @param  array<string,string>|null  $platform  平台约束；null = 从 addon.json 读
     * @param  string|null  $systemVersion  当前系统版本；null = `system_version()`
     * @return string[] 不达标的原因（空数组 = 兼容）
     */
    public static function check(
        string $addonPath,
        ?array $platform = null,
        ?string $systemVersion = null,
    ): array {
        $platform ??= AddonPlatform::fromPath($addonPath);

        return self::checkPlatform($platform, $systemVersion);
    }

    /**
     * 只查平台约束（不知道插件目录时用 —— 比如已经 peek 到 addon.json 内容）。⚠️ 系统版本那一维走 `satisfiesSystemVersion()` —— 系统版本带预发布段时只看发布段。
     *
     * @param  array<string,string>  $platform
     * @param  string|null  $systemVersion  当前系统版本；null = `system_version()`
     * @return string[]
     */
    public static function checkPlatform(array $platform, ?string $systemVersion = null): array
    {
        $reasons = [];

        $need = trim((string) ($platform['system'] ?? ''));
        if ($need !== '') {
            $unsupported = VersionConstraint::unsupportedReason($need);
            if ($unsupported !== null) {
                $reasons[] = $unsupported;
            } else {
                $cur = trim((string) ($systemVersion ?? self::currentSystemVersion()));
                if ($cur !== '' && ! VersionConstraint::satisfiesSystemVersion($need, $cur)) {
                    $reasons[] = __('linkadmin-engine::lifecycle.Requires system version :required, the current version is :current', [
                        'required' => $need,
                        'current' => $cur,
                    ]);
                }
            }
        }

        $needPhp = trim((string) ($platform['php'] ?? ''));
        if ($needPhp !== '') {
            $unsupported = VersionConstraint::unsupportedReason($needPhp);
            if ($unsupported !== null) {
                $reasons[] = $unsupported;
            } elseif (! VersionConstraint::satisfies($needPhp, PHP_VERSION)) {
                $reasons[] = __('linkadmin-engine::lifecycle.Requires PHP :required, the current PHP version is :current', [
                    'required' => $needPhp,
                    'current' => PHP_VERSION,
                ]);
            }
        }

        $needLaravel = trim((string) ($platform['laravel'] ?? ''));
        if ($needLaravel !== '') {
            $unsupported = VersionConstraint::unsupportedReason($needLaravel);
            if ($unsupported !== null) {
                $reasons[] = $unsupported;
            } else {
                $curLaravel = self::currentLaravelVersion();
                if ($curLaravel !== '' && ! VersionConstraint::satisfies($needLaravel, $curLaravel)) {
                    $reasons[] = __('linkadmin-engine::lifecycle.Requires Laravel :required, the current Laravel version is :current', [
                        'required' => $needLaravel,
                        'current' => $curLaravel,
                    ]);
                }
            }
        }

        return $reasons;
    }

    /**
     * **升级来源版本**的兼容性判定 —— 「目标版本兼容哪些旧版本」这一维。
     * ⚠️ 与 {@see checkPlatform()} 是两件事：那一维问「这套系统装得动它吗」，这一维问「它装得动**当前那个版本**吗」—— 后者只在**升级**时才有意义。
     *
     * @param  string|null  $constraint  约束串（null / '' = 不约束）
     * @param  string  $installedVersion  本站**已装**版本（空串 = 读不到）
     */
    public static function upgradeSourceSatisfied(?string $constraint, string $installedVersion): bool
    {
        $constraint = trim((string) $constraint);

        // 不声明 = 不约束
        if ($constraint === '') {
            return true;
        }

        // ⚠️ 写法不认识 → 判不满足（fail closed）—— 与其它约束维度同口径
        if (VersionConstraint::unsupportedReason($constraint) !== null) {
            return false;
        }

        // ⚠️ 读不到已装版本 → 不阻断（读不到 ≠ 不兼容）
        if (trim($installedVersion) === '') {
            return true;
        }

        return VersionConstraint::satisfies($constraint, $installedVersion);
    }

    /**
     * 把多条原因拼成一句话（给异常 / toast 用）。⚠️ 分隔符是中文标点「；」—— 本方法是 public 契约，改它会连带改掉调用方的期望；英文语境交给调用方塞进 `:reasons` 占位符去翻译。
     *
     * @param  string[]  $reasons
     */
    public static function summary(array $reasons): string
    {
        return implode('；', $reasons);
    }

    /** 当前系统版本。 */
    public static function currentSystemVersion(): string
    {
        return (string) system_version();
    }

    /** 当前 Laravel 版本（拿不到 → 空串 = 跳过该维度）。 */
    protected static function currentLaravelVersion(): string
    {
        try {
            return (string) app()->version();
        } catch (\Throwable $e) {
            return '';
        }
    }
}
