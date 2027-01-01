<?php

namespace LinkAdmin\AddonEngine\Engine;

/**
 * 插件声明的「运行环境约束」（addon.json 的 platform 段）。⚠️ 没声明 = 不约束；约束只影响安装 / 升级，已装插件在 boot 时不阻断（否则一次框架升级就能让存量站点不可用）。
 */
final class AddonPlatform
{
    public const KEYS = ['system', 'php', 'laravel'];

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,string> key => 约束串（只含认识的键）
     */
    public static function parse(array $data): array
    {
        $section = (isset($data['platform']) && is_array($data['platform'])) ? $data['platform'] : [];

        $out = [];

        // system（系统版本）—— 只认 platform.system（新系统不做旧名兼容）
        $out['system'] = self::clean($section['system'] ?? null);

        foreach (self::KEYS as $key) {
            if ($key === 'system') {
                continue;
            }
            $out[$key] = self::clean($section[$key] ?? null);
        }

        return array_filter($out, static fn ($v) => $v !== '');
    }

    /**
     * addon.json 缺失 / 损坏 / 无 platform 段 → 空数组（= 不约束）。
     * @return array<string,string>
     */
    public static function fromPath(string $addonPath): array
    {
        $file = $addonPath.'/addon.json';
        if (! is_file($file)) {
            return [];
        }

        $raw = @file_get_contents($file);
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $data = json_decode($raw, true);
        if (! is_array($data)) {
            return [];
        }

        return self::parse($data);
    }

    /** 归一化单个约束值：非字符串 / 空串 → ''（= 不约束）。 */
    private static function clean(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        return trim($value);
    }
}
