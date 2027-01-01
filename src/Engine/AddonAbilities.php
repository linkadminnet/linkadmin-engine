<?php

namespace LinkAdmin\AddonEngine\Engine;

use LinkAdmin\AddonEngine\Exceptions\AddonRuleFormatException;

/**
 * `addon.json` 的**能力声明**解析 —— `abilities`（我提供什么）+ `ability_requires`（我要什么）。
 * ⚠️ `ability_requires` 只说「需要哪种能力」，提供方由运行时决定（短信能力可以是任一短信插件）；版本约束语义与 `platform` / `requires` **完全一致**（同一个 {@see VersionConstraint}）。
 */
final class AddonAbilities
{
    /** 能力标识允许的字符（kebab-case / 下划线 / 点）。 */
    private const NAME_PATTERN = '/^[a-z0-9][a-z0-9._-]*$/i';

    public const ANY_VERSION = '*';

    /**
     * 解析 `abilities` 段 —— **我提供的能力**「能力名 => 版本」。⚠️ 只认对象写法（`{"sms": "1.0"}`）。
     *
     * @param  mixed  $raw  addon.json 的原始 `abilities` 段
     * @return array<string,string>
     */
    public static function parseAbilities(mixed $raw): array
    {
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        if (array_is_list($raw)) {
            throw new AddonRuleFormatException('`abilities` 段必须写成对象 map（"能力名": "版本"），不支持字符串数组');
        }

        $out = [];

        foreach ($raw as $name => $version) {
            $name = trim((string) $name);

            if ($name === '') {
                continue;
            }

            $version = trim((string) $version);

            $out[$name] = $version === '' || $version === self::ANY_VERSION ? '' : $version;
        }

        return $out;
    }

    /**
     * 解析 `ability_requires` 段 —— **我需要的能力**「能力名 => 版本约束」（约束空串 = 不限版本）。⚠️ 只认对象写法（`{"sms": "^1.0"}`）。
     *
     * @param  mixed  $raw  addon.json 的原始 `ability_requires` 段
     * @return array<string,string>
     */
    public static function parseRequires(mixed $raw): array
    {
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        if (array_is_list($raw)) {
            throw new AddonRuleFormatException('`ability_requires` 段必须写成对象 map（"能力名": "版本约束"），不支持字符串数组');
        }

        $out = [];

        foreach ($raw as $name => $constraint) {
            $name = trim((string) $name);

            if ($name === '') {
                continue;
            }

            $out[$name] = self::normalizeConstraint($constraint);
        }

        return $out;
    }

    /** 归一化版本约束值 —— `null` / `""` / `"*"` 一律归到**空串**（= 不限版本）。 */
    public static function normalizeConstraint(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (! is_string($value)) {
            return is_scalar($value) ? trim((string) $value) : '';
        }

        $value = trim($value);

        return $value === self::ANY_VERSION ? '' : $value;
    }

    /**
     * 两段的写法校验 —— 名字非法 / 版本无法解析 → 给出可读原因。
     *
     * @param  array<string,string>  $abilities  我提供的能力「名 => 版本」
     * @param  array<string,string>  $requires  我需要的能力「名 => 约束」
     * @return string[] 每条一个原因（空数组 = 全部合法）
     */
    public static function invalidReasons(array $abilities, array $requires): array
    {
        $reasons = [];

        foreach ($abilities as $name => $version) {
            if (! self::isValidName((string) $name)) {
                $reasons[] = "能力名 '{$name}' 非法（只允许字母 / 数字 / `-` `_` `.`）";

                continue;
            }

            if ($version === '') {
                continue;
            }

            if (self::unsupportedVersionReason((string) $version) !== null) {
                $reasons[] = "能力 {$name} 的版本 '{$version}' 无法解析";
            }
        }

        foreach ($requires as $name => $constraint) {
            if (! self::isValidName((string) $name)) {
                $reasons[] = "依赖的能力名 '{$name}' 非法（只允许字母 / 数字 / `-` `_` `.`）";

                continue;
            }

            if ($constraint === '') {
                continue;
            }

            $unsupported = VersionConstraint::unsupportedReason((string) $constraint);
            if ($unsupported !== null) {
                $reasons[] = "依赖的能力 {$name} 的版本约束无法解析: {$unsupported}";
            }
        }

        return $reasons;
    }

    public static function isValidName(string $name): bool
    {
        return (bool) preg_match(self::NAME_PATTERN, $name);
    }

    /**
     * 我提供的能力版本是否像**版本号**（而不是版本约束）。⚠️ 裸版本（`1.0`）在约束语义里 = `>=1.0` → 一定可解析；而 `^1.0` / `>=1.0` 这类**约束写法**在这里是不合法的（提供方给的是确切版本）。
     */
    public static function unsupportedVersionReason(string $version): ?string
    {
        $version = trim($version);

        if ($version === '') {
            return null;
        }

        if (! preg_match('/^v?\d+(\.\d+)*([-+].*)?$/', $version)) {
            return '不是版本号写法（应为 1.0 / 1.0.2 这类确切版本）';
        }

        return null;
    }
}
