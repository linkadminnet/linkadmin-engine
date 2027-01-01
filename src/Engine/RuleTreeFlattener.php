<?php

namespace LinkAdmin\AddonEngine\Engine;

/**
 * 规则树拍平器 —— 把「嵌套树」拍成「父在前的平铺节点列表」。
 */
final class RuleTreeFlattener
{
    /** 规则嵌套最大深度 —— 防御手滑写出无限递归。 */
    public const MAX_DEPTH = 10;

    /**
     * 把嵌套树拍平成平铺节点列表（**父在前、子随后**）。
     *
     * @param  array<int,array<string,mixed>>  $items  树（每项一个节点，`children` 挂子节点）
     * @param  array<string,mixed>  $opts  default_guard / name_filter / on_skip / on_conflict
     * @return array<int,array<string,mixed>>
     */
    public static function flatten(array $items, array $opts = []): array
    {
        $defaultGuard = (string) ($opts['default_guard'] ?? 'admin');
        $nameFilter = $opts['name_filter'] ?? null;
        $onSkip = $opts['on_skip'] ?? null;
        $onConflict = $opts['on_conflict'] ?? null;

        $out = [];

        $walk = function (array $items, ?string $parentName, ?string $parentGuard, int $depth) use (&$walk, $nameFilter, $onSkip, $onConflict, &$out): void {
            if ($depth > self::MAX_DEPTH) {
                if ($onSkip !== null) {
                    $onSkip((string) $parentName, 'depth', ['depth' => self::MAX_DEPTH]);
                }

                return;
            }

            foreach (array_values($items) as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $name = trim((string) ($item['name'] ?? ''));
                if ($name === '') {
                    if ($onSkip !== null) {
                        $onSkip('', 'missing_name', ['item' => $item]);
                    }

                    continue;
                }

                // ⚠️ 归属判定交给调用方 —— 插件侧判「是不是本插件的规则」，框架侧判「是不是本 guard 的规则」。
                if ($nameFilter !== null && ! $nameFilter($name)) {
                    if ($onSkip !== null) {
                        $onSkip($name, 'filtered', []);
                    }

                    continue;
                }

                $node = self::normalizeNode($item, $name);

                // 嵌套关系比显式 parent 更具体 —— 冲突时以嵌套为准。
                if ($parentName !== null) {
                    if ($node['parent'] !== null && $node['parent'] !== $parentName) {
                        if ($onConflict !== null) {
                            $onConflict($name, (string) $node['parent'], $parentName);
                        }
                    }
                    $node['parent'] = $parentName;
                }

                // guard 没显式写 → 继承父节点；顶层没写 → 用 default_guard。
                if (! isset($item['guard']) || trim((string) $item['guard']) === '') {
                    $node['guard'] = $parentGuard ?? $node['guard'];
                }

                $out[] = $node;

                $children = $item['children'] ?? null;
                if (is_array($children) && $children !== []) {
                    $walk($children, $name, $node['guard'], $depth + 1);
                }
            }
        };

        $walk($items, null, null, 1);

        return $out;
    }

    /**
     * 归一化单个规则节点 → 固定形状。⚠️ `expand` 只在源数据显式声明时才带上这个键 —— 键不存在 = 没声明 = 下游不写这一列。
     *
     * @param  array<string,mixed>  $item
     * @return array<string,mixed>
     */
    public static function normalizeNode(array $item, string $name): array
    {
        $routeName = $item['menu_route'] ?? null;
        $url = $item['menu_url'] ?? null;

        $parent = trim((string) ($item['parent'] ?? ''));

        $node = [
            'name' => $name,
            'title' => (string) ($item['title'] ?? ''),
            'note' => (string) ($item['note'] ?? ''),
            'condition' => (string) ($item['condition'] ?? ''),
            'guard' => (string) ($item['guard'] ?? 'admin'),
            'is_menu' => (bool) ($item['is_menu'] ?? false),
            // 隐藏菜单：保留路由 / 图标，但不进侧栏（旧格式的 `is_menu => 0`）
            'hidden' => (bool) ($item['hidden'] ?? false),
            'menu_icon' => $item['menu_icon'] ?? null,
            // ⚠️ 未声明 = null（不是 0）—— 没声明 → 排序值 = 建行 id（后台拖动排序不被 sync 冲掉）；声明了 → 位置由插件说了算（负数 = 排在框架菜单之前）。
            'sort' => array_key_exists('sort', $item) ? (int) $item['sort'] : null,
            // ⚠️ 未声明 = null（不是 0）—— 框架侧默认权重 1000（系统菜单），插件侧是 0，各写各的默认值。
            'weight' => array_key_exists('weight', $item) ? (int) $item['weight'] : null,
            'menu_route' => $routeName,
            'menu_url' => $url,
            'parent' => $parent !== '' ? $parent : null,
            'title_i18n' => $item['title_i18n'] ?? null,
        ];

        if (array_key_exists('expand', $item)) {
            $node['expand'] = (bool) $item['expand'];
        }

        return $node;
    }
}
