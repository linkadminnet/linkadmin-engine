<?php

namespace LinkAdmin\AddonEngine\Engine;

use LinkAdmin\AddonEngine\Exceptions\AddonRuleFormatException;

/**
 * addon.json 的 requires 段解析 —— 硬依赖清单（插件名 → 版本约束）。⚠️ 版本约束的比较语义与 platform 段完全一致（同一个 {@see VersionConstraint}）。
 */
final class AddonRequires
{
    /** 依赖名允许的字符（kebab-case / 下划线 / 点 / 斜杠 —— 斜杠是给 composer 包名留的）。 */
    private const NAME_PATTERN = '/^[a-z0-9][a-z0-9._\/-]*$/i';

    public const ANY_VERSION = '*';

    /**
     * 归一化 addon.json 的 requires 段 → 插件名 => 版本约束（约束空串 = 不限版本）。⚠️ 只有对象写法（{"pay": "^1.0"}）—— 旧的字符串数组（["pay"]）不再支持。
     * @param  mixed  $raw  addon.json 的原始 `requires` 段
     * @return array<string,string>
     */
    public static function parse(mixed $raw): array
    {
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        // ⚠️ 旧写法（字符串数组）直接报错 —— 落到下面会被当成「键是 0/1 的 map」，依赖名校验必然失败（0 不是合法插件名）→ 依赖检查形同虚设。
        if (array_is_list($raw)) {
            throw new AddonRuleFormatException('`requires` 段必须写成对象 map（"插件名": "版本约束"），不支持旧的字符串数组');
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

    /**
     * @param  array<string,string>  $requires
     * @return array<int,string>
     */
    public static function toStrings(array $requires): array
    {
        $out = [];

        foreach ($requires as $name => $constraint) {
            $out[] = ($constraint === '' || $constraint === self::ANY_VERSION)
                ? $name
                : $name.' '.$constraint;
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
     * @param  array<string,string>  $requires
     * @return string[] 每条一个原因（空数组 = 全部合法）
     */
    public static function invalidReasons(array $requires): array
    {
        $reasons = [];

        foreach ($requires as $name => $constraint) {
            if (! self::isValidName((string) $name)) {
                $reasons[] = "依赖名 '{$name}' 非法（只允许字母 / 数字 / `-` `_` `.` `/`）";

                continue;
            }

            if ($constraint === '') {
                continue;
            }

            $unsupported = VersionConstraint::unsupportedReason($constraint);
            if ($unsupported !== null) {
                $reasons[] = "依赖插件 {$name} 的版本约束无法解析: {$unsupported}";
            }
        }

        return $reasons;
    }

    public static function isValidName(string $name): bool
    {
        return (bool) preg_match(self::NAME_PATTERN, $name);
    }
}
