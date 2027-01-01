<?php

namespace LinkAdmin\AddonEngine\Engine;

use Illuminate\Support\Facades\Log;
use LinkAdmin\AddonEngine\Exceptions\AddonRuleFormatException;

/**
 * 插件规则定义 —— 解析 addons/<name>/rbac.php（菜单 + 权限合一 + 内置角色 / 内置用户组）。⚠️ 只有一种格式 —— 顶层必须是「端名 → 规则树」的分区格式；旧文件名（menu.php / Str::studly($name).php）与旧平铺格式不再兼容（直接报错）。
 */
final class AddonRulesDefinition
{
    /** 插件内置角色（角色 ≠ 规则树，语义不同 → 单独一个分区声明）。 */
    public const ROLES_KEY = 'builtin_roles';

    /**
     * 插件内置用户组（前台侧授权单元）—— 与框架 config/rbac.php 的 builtin_groups 同构；落 sys_user_group，授权里的规则 ID 指向 sys_user_rule。
     */
    public const GROUPS_KEY = 'builtin_groups';

    /** 规则文件名 —— 统一 `rbac.php`（与框架 `config/rbac.php` 同名同构）。 */
    public static function fileName(): string
    {
        return 'rbac.php';
    }

    /** 规则文件绝对路径 —— `addons/<name>/rbac.php`。 */
    public static function filePath(string $addonPath): string
    {
        return rtrim($addonPath, '/').'/'.self::fileName();
    }

    /**
     * 定位规则文件 —— 只有 rbac.php。
     * @return string|null 绝对路径；文件不存在 → null
     */
    public static function resolveFile(string $addonPath): ?string
    {
        $path = self::filePath($addonPath);

        return is_file($path) ? $path : null;
    }

    /**
     * 载入规则文件的原始数组（null = 文件不存在或解析失败）。
     * @return array<mixed>|null
     */
    protected static function load(string $addonPath, string $addonName): ?array
    {
        $file = self::resolveFile($addonPath);
        if ($file === null) {
            return null;
        }

        try {
            $raw = require $file;
        } catch (\Throwable $e) {
            Log::warning("[addon-rules] {$addonName}: 规则文件解析失败", ['error' => $e->getMessage()]);

            return null;
        }

        return is_array($raw) ? $raw : null;
    }

    /**
     * 是不是分区格式（顶层是「端名 → 规则树」）。
     * @param  array<mixed>  $raw
     */
    public static function isSectioned(array $raw): bool
    {
        // ⚠️ 分区格式 = 顶层有字符串键（admin / web / api / roles / 插件声明的自定义端）—— 顶层全是数字键 = 旧平铺格式（不再支持 → 报错）；不再枚举固定分区名，插件声明第 4 个端时也能识别成分区格式。
        foreach (array_keys($raw) as $key) {
            if (is_string($key)) {
                return true;
            }
        }

        return false;
    }

    /** 规则名是否属于本插件 —— 形态 `<端>.addon.<插件>.<path>`（**第 2 段 = addon，第 3 段 = 插件名**）。 */
    public static function belongsToName(string $name, string $addonName): bool
    {
        $segments = explode('.', $name);

        return count($segments) >= 3
            && $segments[1] === 'addon'
            && $segments[2] === $addonName;
    }

    /**
     * 规则名里的 guard 段 —— <端>.addon.<插件>.<path> 的首段；⚠️ 插件顶级规则只有 3 段（admin.addon.<插件>）→ 首段就是端。
     */
    public static function guardOfName(string $name, string $addonName): ?string
    {
        if (! self::belongsToName($name, $addonName)) {
            return null;
        }

        $segments = explode('.', $name);

        return $segments[0] !== '' ? $segments[0] : null;
    }

    /**
     * 规则文件必须是分区格式（顶层是「端名 → 规则树」）—— 不是就报错。⚠️ 不静默丢规则：格式写错时「本次不导入」看起来像「插件没有规则」。
     * @throws \RuntimeException
     */
    protected static function assertSectioned(array $raw, string $addonName): void
    {
        // ⚠️ 空壳（`return [];`）= 没声明 —— 与「文件不存在」等价，不算格式错。
        if ($raw === [] || self::isSectioned($raw)) {
            return;
        }

        throw new AddonRuleFormatException("[addon-rules] {$addonName}: 规则文件不是分区格式（顶层应为「端名 → 规则树」）");
    }

    /**
     * 解析规则文件 → 归一化的节点列表（拍平的，父在前、子随后）；拍平逻辑在 RuleTreeFlattener（中性内核）。
     * @return array<int, array<string, mixed>>
     * @throws \RuntimeException 规则文件格式不对（不是分区格式）
     */
    public static function parse(string $addonPath, string $addonName): array
    {
        $raw = self::load($addonPath, $addonName);
        if ($raw === null || $raw === []) {
            return [];
        }

        self::assertSectioned($raw, $addonName);

        return self::parseSectioned($raw, $addonName, self::domainsOf($addonPath));
    }

    /**
     * 插件声明的端 → 端所属的域（admin / user）；⚠️ 读的是插件自己的 addon.json（areas 段）—— 不依赖运行期的端注册表。
     * @return array<string, string>
     */
    protected static function domainsOf(string $addonPath): array
    {
        try {
            $manifest = AddonManifest::fromPath($addonPath);
        } catch (\Throwable) {
            return [];
        }

        $domains = [];

        foreach ($manifest->areas as $area => $attrs) {
            $domains[$area] = (string) ($attrs['domain'] ?? 'user');
        }

        return $domains;
    }

    /**
     * 解析分区格式的规则文件（admin / web / api 三棵树）。⚠️ guard 由分区决定 —— 节点里显式写的 guard 一律改回本分区的 guard。
     * @param  array<mixed>  $raw
     * @return array<int, array<string, mixed>>
     */
    protected static function parseSectioned(array $raw, string $addonName, array $domains = []): array
    {
        $out = [];

        // ⚠️ 分区键动态 —— 遍历文件里实际出现的分区（admin / web / api / 插件声明的自定义端），而不是枚举固定三个；分区键 = 端名 = 规则名的首段。
        foreach (array_keys($raw) as $guard) {
            // ⚠️ builtin_roles / builtin_groups 不是端 —— 放过它们，别当成规则分区。
            if (! is_string($guard) || $guard === self::ROLES_KEY || $guard === self::GROUPS_KEY) {
                continue;
            }

            $tree = $raw[$guard] ?? null;
            if (! is_array($tree) || $tree === []) {
                continue;
            }

            $nodes = RuleTreeFlattener::flatten($tree, [
                'default_guard' => $guard,
                // ⚠️ 只导入「属于本插件 **且 guard 与分区一致**」的规则 —— 规则名首段就是 guard，放错分区 = 自相矛盾 → 拦下来，别带着错的 guard 落库。
                'name_filter' => fn (string $name): bool => self::belongsToName($name, $addonName)
                    && self::guardOfName($name, $addonName) === $guard,
                'on_skip' => function (string $name, string $reason, array $context) use ($addonName, $guard): void {
                    match ($reason) {
                        'depth' => Log::warning("[addon-rules] {$addonName}: 规则嵌套超过 ".RuleTreeFlattener::MAX_DEPTH.' 层，跳过', ['parent' => $name]),
                        'missing_name' => Log::warning("[addon-rules] {$addonName}: 规则缺少 name，跳过", ['item' => $context['item'] ?? null]),
                        default => Log::warning("[addon-rules] {$addonName}: 规则 '{$name}' 不属于本插件的 {$guard} 分区（命名空间 '".'<端>.addon.'.$addonName."' + 首段须为 '{$guard}'），跳过"),
                    };
                },
                'on_conflict' => function (string $name, string $declared, string $nested) use ($addonName): void {
                    Log::warning("[addon-rules] {$addonName}: 规则 '{$name}' 的 parent '{$declared}' 与嵌套父级 '{$nested}' 冲突，以嵌套为准");
                },
            ]);

            foreach ($nodes as $i => $node) {
                if (($node['guard'] ?? '') !== $guard) {
                    Log::warning("[addon-rules] {$addonName}: {$guard} 分区的规则 '{$node['name']}' 声明了别的 guard '{$node['guard']}'，已改回 '{$guard}'");
                    $nodes[$i]['guard'] = $guard;
                }

                // ⚠️ **带上端所属的域**（`domain`）—— 宿主据此决定规则落哪张表；必须由**引擎解析时**给出，插件尚未启用时宿主还查不到端注册表。
                if (isset($domains[$guard])) {
                    $nodes[$i]['domain'] = $domains[$guard];
                }
            }

            $out = array_merge($out, $nodes);
        }

        return $out;
    }

    /**
     * 解析插件声明的内置角色（rbac.php 的 builtin_roles 分区）。⚠️ 角色没有 guard 列 —— 授权编码在 rules 里（'*' = 本域全量；数组 = 规则名集合）；parent_id 写的是角色名。
     * @return array<int, array<string, mixed>>
     */
    public static function parseRoles(string $addonPath, string $addonName): array
    {
        $raw = self::load($addonPath, $addonName);
        if ($raw === null || $raw === []) {
            return [];
        }

        self::assertSectioned($raw, $addonName);

        $roles = $raw[self::ROLES_KEY] ?? null;
        if (! is_array($roles) || $roles === []) {
            return [];
        }

        $out = [];

        foreach ($roles as $role) {
            if (! is_array($role)) {
                continue;
            }

            // ⚠️ 声明键跟**表的列名**一致：`alias` = 机器键（唯一）· `name` = 显示名 · `note` = 备注
            $alias = trim((string) ($role['alias'] ?? ''));

            if ($alias === '') {
                Log::warning("[addon-rules] {$addonName}: 内置角色缺少 alias，跳过");

                continue;
            }

            $out[] = [
                'alias' => $alias,
                'name' => (string) ($role['name'] ?? ''),
                'note' => (string) ($role['note'] ?? ''),
                // ⚠️ `parent_id` 是**角色名**（字符串）；给数字也能用（宿主侧按数字处理）
                'parent_id' => (string) ($role['parent_id'] ?? ''),
                'sort' => (int) ($role['sort'] ?? 0),
                // ⚠️ '*' = 本域全量；数组 = 规则名集合（导入时换成 ID）；null = 本次不声明 → 保持库里原样。
                'rules' => self::normalizeRoleRules($role['rules'] ?? null),
            ];
        }

        return $out;
    }

    /**
     * 解析插件声明的内置用户组（rbac.php 的 builtin_groups 分区）。⚠️ 用户组 ≠ 角色 —— 前台侧授权单元：落 sys_user_group、没有上级（不像后台角色有 parent_id 树），rules 里的规则 ID 指向 sys_user_rule。
     * @return array<int, array<string, mixed>>
     */
    public static function parseGroups(string $addonPath, string $addonName): array
    {
        $raw = self::load($addonPath, $addonName);
        if ($raw === null || $raw === []) {
            return [];
        }

        self::assertSectioned($raw, $addonName);

        $groups = $raw[self::GROUPS_KEY] ?? null;
        if (! is_array($groups) || $groups === []) {
            return [];
        }

        $out = [];

        foreach ($groups as $group) {
            if (! is_array($group)) {
                continue;
            }

            $alias = trim((string) ($group['alias'] ?? ''));

            if ($alias === '') {
                Log::warning("[addon-rules] {$addonName}: 内置用户组缺少 alias，跳过");

                continue;
            }

            $out[] = [
                'alias' => $alias,
                'name' => (string) ($group['name'] ?? ''),
                'note' => (string) ($group['note'] ?? ''),
                'sort' => (int) ($group['sort'] ?? 0),
                // ⚠️ 与角色同一套声明语义（'*' / 规则名集合）—— 换算成 ID 时由宿主按前台域解析（web / api 的规则在 sys_user_rule）。
                'rules' => self::normalizeRoleRules($group['rules'] ?? null),
            ];
        }

        return $out;
    }

    /**
     * 归一化内置角色的 `rules` 声明 → `'*'` / 授权混合串 / 规则名数组 / null。
     * @return string|array<int, string>|null
     */
    protected static function normalizeRoleRules(mixed $raw): string|array|null
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if ($raw === '*') {
            // ⚠️ 插件声明的角色不得拿全权 `*` —— 规则名有隔离（belongsToName() 要求 <端>.addon.<插件名>.*），角色这条路没有 ⇒ 插件能静默造出本域超管角色。
            Log::warning('[addon-rules] 插件声明的内置角色不得使用全权授权 `*`，已忽略（请逐条列出该插件自己的规则名）');

            return null;
        }

        if (is_array($raw)) {
            $names = array_values(array_unique(array_filter(
                array_map(fn ($n): string => trim((string) $n), $raw),
                fn (string $n): bool => $n !== ''
            )));

            return $names === [] ? null : $names;
        }

        // 字符串 → **授权串**（`*` / 规则名逗号串）→ 原样交给宿主解析
        $tokens = array_values(array_filter(
            array_map(fn ($n): string => trim((string) $n), explode(',', (string) $raw)),
            fn (string $n): bool => $n !== ''
        ));

        return $tokens === [] ? null : implode(',', $tokens);
    }
}
