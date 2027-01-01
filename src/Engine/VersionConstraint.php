<?php

namespace LinkAdmin\AddonEngine\Engine;

/**
 * 版本约束比较（Composer 语义子集）。⚠️ 必须与市场端（`MarketplaceService`）用同一套比较 —— 两边口径不同就会出现「市场说可装、框架说不兼容」。
 */
final class VersionConstraint
{
    /** version_compare 支持的比较运算符。 */
    private const OPERATORS = ['<', 'lt', '<=', 'le', '>', 'gt', '>=', 'ge', '=', '==', 'eq', '!=', '<>', 'ne'];

    /**
     * 约束串解析结果的 memo —— 同一串在一次请求里会被解析 2~3 遍（satisfies() 内部先查 unsupportedReason()）。⚠️ key = trim 后的原始串；值里的 reason 是已拼好的字符串（用的是归一化后的串），命中时别重拼。
     *
     * @var array<string, array{reason: ?string, pairs: array<int, array{0:string, 1:string}>}>
     */
    private static array $parsed = [];

    /**
     * 判断 $version 是否满足 $constraint。
     *
     * @param  string  $constraint  约束串（空 = 不约束）
     * @param  string  $version  实际版本（空 = 判**不满足** —— 宁可拦住也不放行）
     */
    public static function satisfies(string $constraint, string $version): bool
    {
        $constraint = trim($constraint);

        if ($constraint === '') {
            return true;   // 没声明 → 不约束
        }

        $version = self::normalize($version);
        if ($version === '') {
            return false;  // 版本未知 → 判不达标（阻断优先于放行）
        }

        // 归一化 + 切分 + 逐 token 解析都并进 parse()（带 memo，同一串只解析一次）
        $parsed = self::parse($constraint);

        if ($parsed['reason'] !== null) {
            return false;  // 写法不认识 → 判不达标
        }

        foreach ($parsed['pairs'] as [$op, $target]) {
            if (! version_compare($version, $target, $op)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 判断**系统版本**是否满足约束（插件声明的 `platform.system` 下限）。⚠️ 与 satisfies() 只差一条：系统版本自身的预发布段不计（`1.0.0-beta` 按 `1.0.0` 算）；约束串自己点了预发布段（`>=1.0.0-beta`）→ 按完整串精确比（Composer 语义）。
     */
    public static function satisfiesSystemVersion(string $constraint, string $systemVersion): bool
    {
        $constraint = trim($constraint);

        if ($constraint === '') {
            return true;   // 没声明 → 不约束
        }

        $version = self::normalize($systemVersion);
        if ($version === '') {
            return false;  // 版本未知 → 判不满足（阻断优先于放行）
        }

        if (self::constraintHasPrerelease($constraint)) {
            return self::satisfies($constraint, $version);
        }

        return self::satisfies($constraint, self::releaseOf($version));
    }

    /**
     * 这个约束写法是不是**不受支持**（无法解析）—— 给调用方一条能直接展示给用户的原因，而不是只丢一个 false。
     *
     * @return string|null 不受支持的原因（null = 写法 OK）
     */
    public static function unsupportedReason(string $constraint): ?string
    {
        return self::parse($constraint)['reason'];
    }

    /**
     * 解析约束串 → 「不受支持的原因 + 全部 (运算符, 目标版本) 对」（结果按原始串 memo）。⚠️ 归一化（吃掉运算符后面的空格）必须先于 tokenize —— 否则 ">= 3.0" 会被切成 ">" 和 "3.0" 两个 token。
     *
     * @return array{reason: ?string, pairs: array<int, array{0:string, 1:string}>}
     */
    private static function parse(string $raw): array
    {
        $key = trim($raw);

        if (isset(self::$parsed[$key])) {
            return self::$parsed[$key];
        }

        // 约束串正常只有几十种；万一哪天有入口喂进用户输入的串，无界数组会成内存泄漏点。
        if (count(self::$parsed) > 256) {
            self::$parsed = [];
        }

        $constraint = self::normalizeSpacing($key);
        $reason = null;
        $pairs = [];

        if (str_contains($constraint, '||')) {
            $reason = "约束 '{$constraint}' 用了 || 或运算，本引擎只支持「与」（&& / 空格 / 逗号）";
        }

        foreach (self::tokenize($constraint) as $token) {
            $parsed = self::parseToken($token);

            if ($parsed === null) {
                $reason ??= "约束 '{$constraint}' 里的 '{$token}' 写法无法解析";

                continue;
            }

            foreach ($parsed as $pair) {
                $pairs[] = $pair;
            }
        }

        return self::$parsed[$key] = ['reason' => $reason, 'pairs' => $pairs];
    }

    /** 吃掉运算符后面的空格（">= 3.0" → ">=3.0"）。 */
    private static function normalizeSpacing(string $constraint): string
    {
        return preg_replace('/([<>=!~^])\s+/', '$1', trim($constraint)) ?? $constraint;
    }

    /**
     * 切分约束串 —— 分隔符 = `&&` / 逗号 / 空白（都是「与」）。
     *
     * @return array<int,string>
     */
    private static function tokenize(string $constraint): array
    {
        $parts = preg_split('/\s*(?:&&|,)\s*|\s+/', trim($constraint)) ?: [];

        return array_values(array_filter($parts, static fn ($p) => $p !== ''));
    }

    /**
     * 解析单个约束 token。
     *
     * @return array<int, array{0:string, 1:string}>|null null = 写法不认识
     */
    private static function parseToken(string $token): ?array
    {
        // `*` —— 任意版本（Composer 语义；`requires` 对象形态里「不限版本」的规范写法）
        if ($token === '*') {
            return [['>=', '0.0.0']];
        }

        // ^x.y.z —— 只允许同 major 内升级（0.x 特殊处理）
        if (preg_match('/^\^(.+)$/', $token, $m)) {
            $v = self::normalize($m[1]);

            return [
                ['>=', $v],
                // 上界只看**发布段** —— 预发布段不参与 major/minor 的推算
                ['<', self::caretUpper(self::releaseOf($v))],
            ];
        }

        // ~x.y.z —— 只允许同 minor 内升级
        if (preg_match('/^~(.+)$/', $token, $m)) {
            $raw = trim($m[1]);
            $v = self::normalize($raw);

            // ⚠️ 上界要看原始写法有几段 —— normalize() 会补齐到 3 段，补齐后 `~3` 和 `~3.0.0` 就分不出来了。
            $majorOnly = ! str_contains($raw, '.');

            return [
                ['>=', $v],
                ['<', self::tildeUpper(self::releaseOf($v), $majorOnly)],
            ];
        }

        if (preg_match('/^([<>=!]{1,2})(.+)$/', $token, $m)) {
            $op = $m[1];
            if (! in_array($op, self::OPERATORS, true)) {
                return null;   // 未知运算符（如 '=>'）
            }

            return [[$op, self::normalize($m[2])]];
        }

        // ⚠️ 裸版本 = 最低版本；先归一化再判是不是版本 —— 否则 `v3.41.0`（带 v 前缀的裸版本）会因首字符不是数字被判成「写法不认识」→ fail closed 误拦。
        $bare = self::normalize($token);
        if (! preg_match('/^\d/', $bare)) {
            return null;       // 根本不是版本
        }

        return [['>=', $bare]];
    }

    /** `^v` 的上界（0.x 单独处理）。 */
    private static function caretUpper(string $v): string
    {
        $parts = explode('.', $v);
        $major = (int) ($parts[0] ?? 0);
        $minor = (int) ($parts[1] ?? 0);
        $patch = (int) ($parts[2] ?? 0);

        if ($major > 0) {
            return ($major + 1).'.0.0';
        }
        if ($minor > 0) {
            return '0.'.($minor + 1).'.0';
        }

        return '0.0.'.($patch + 1);
    }

    /**
     * `~v` 的上界。
     *
     * @param  bool  $majorOnly  原始写法只有一段（`~3`）→ 上界是下一个 major；两段及以上（`~3.41` / `~3.41.0`）→ 上界是下一个 minor
     */
    private static function tildeUpper(string $v, bool $majorOnly): string
    {
        $parts = explode('.', $v);
        $major = (int) ($parts[0] ?? 0);
        $minor = (int) ($parts[1] ?? 0);

        if ($majorOnly) {
            return ($major + 1).'.0.0';
        }

        return $major.'.'.($minor + 1).'.0';
    }

    /**
     * 去掉 `v` 前缀 + 拆出预发布段 + 补齐缺失段（`3.41` → `3.41.0`）。⚠️ 预发布段原样保留 —— 按 `.` 拆开再补齐/截断会把 `1.0-beta` 变 `1.0-beta.0`、`1.0.0-beta.1` 截成 `1.0.0-beta` → 预发布版本判错。
     */
    private static function normalize(string $version): string
    {
        $version = trim($version);
        $version = ltrim($version, 'vV');

        if ($version === '') {
            return '';
        }

        // 剥 build metadata：'+build.123' 之后全砍（**必须在拆 '-' 之前** —— build 段里也可能带 '-'，先剥 '+' 才不会把 build 的一部分当成预发布段）
        if (($plus = strpos($version, '+')) !== false) {
            $version = substr($version, 0, $plus);
        }

        // 拆「发布段 + 预发布段」—— 预发布段**不参与**补齐/截断
        $prerelease = '';
        if (($dash = strpos($version, '-')) !== false) {
            $prerelease = substr($version, $dash);
            $version = substr($version, 0, $dash);
        }

        $parts = explode('.', $version);
        while (count($parts) < 3) {
            $parts[] = '0';
        }

        return implode('.', array_slice($parts, 0, 3)).$prerelease;
    }

    /** 取「发布段」（去掉预发布段）—— 上界计算只看发布段。 */
    private static function releaseOf(string $version): string
    {
        $dash = strpos($version, '-');

        return $dash === false ? $version : substr($version, 0, $dash);
    }

    /** 约束串里有没有点预发布段（`>=1.0.0-beta` / `^1.0.0-rc.1` …）。 */
    private static function constraintHasPrerelease(string $constraint): bool
    {
        foreach (self::parse($constraint)['pairs'] as [, $target]) {
            if (str_contains($target, '-')) {
                return true;
            }
        }

        return false;
    }
}
