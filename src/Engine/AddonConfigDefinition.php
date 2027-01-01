<?php

namespace LinkAdmin\AddonEngine\Engine;

use Illuminate\Support\Facades\Log;
use LinkAdmin\AddonEngine\Exceptions\AddonConfigCastException;

/**
 * 插件配置定义 —— 解析 `addons/<name>/config.php`（自研字段清单）。
 * ⚠️ 本类只产出「schema + 默认值」；装上后值以 `sys_addon_config` 表为准，本文件退化成「有哪些字段、什么类型」的权威来源。
 */
final class AddonConfigDefinition
{
    /**
     * 控件类型白名单 —— 页面按 `admin::addon._partials.inputs.<type>` 找渲染 partial。⚠️ 没有同名 partial 的类型降级渲染（开关类落 `switch`，其余落 `string`）；2026-12-31 起删掉了 10 个零声明的 partial。
     */
    public const TYPES = [
        'string', 'text', 'textInput', 'number', 'integer', 'password', 'email',
        'bool', 'switch', 'radio', 'checkbox', 'select', 'selects',
        'date', 'datetime', 'time', 'rangeTime',
        'image', 'images', 'file', 'files', 'list',
        'json', 'notice',
        // 证书 / 密钥文件：textarea 存**文件内容**（不是 URL）—— 证书类不能放 public 目录（公网可下载），且 SDK 读的是内容 / 绝对路径。
        'certfile',
    ];

    /** 类型 → 值的 PHP 语义（决定 cast 与归一化）。 */
    public const BOOL_TYPES = ['bool', 'switch'];

    public const INT_TYPES = ['integer'];

    public const FLOAT_TYPES = ['number'];

    /** 真值 / 假值的字符串写法 —— 表里存的是字符串，而 PHP 里 `'0'` 是真值（`(bool) '0'` === true）→ 必须显式认。 */
    public const TRUTHY = ['1', 'true', 'yes', 'on'];

    public const FALSY = ['0', 'false', 'no', 'off'];

    /**
     * 字段没写 `group` 时的缺省分组。⚠️ 不能用空串 —— 宿主存储会把空串转成 NULL，而 `group` 列是 NOT NULL。
     */
    public const DEFAULT_GROUP = 'default';

    /**
     * 多值类型 —— 值在表里是 JSON 文本，读出来必须是数组。⚠️ 漏了哪个，业务代码就会拿到 JSON 字符串 → `in_array($x, $cfg['mimes'])` 抛 TypeError。
     */
    public const ARRAY_TYPES = ['json', 'selects', 'checkbox', 'checkboxs', 'images', 'files'];

    /** @var array<int, array<string, mixed>> 归一化后的字段列表 */
    private array $fields;

    /** @var array<string, string> group key => 分组标题 */
    private array $groups;

    /** @var array<string, string> 字段名 => 类型 */
    private array $types;

    /** 本插件**自带配置页**（插件管理里不再显示配置入口）。 */
    private bool $standalone;

    /** ★ **关联配置**（config.php 顶层 `related`）—— 别的插件的配置入口，做成按钮放在本页右上角。 */
    private array $related;

    /**
     * @param  array<int, array<string, mixed>>  $fields
     * @param  array<string, string>  $groups
     * @param  array<int, array<string, mixed>>  $related
     */
    private function __construct(array $fields, array $groups, bool $standalone = false, array $related = [])
    {
        $this->fields = $fields;
        $this->groups = $groups;
        $this->standalone = $standalone;
        $this->related = $related;
        $this->types = [];
        foreach ($fields as $f) {
            // ⚠️ **有效类型 = 声明的 `cast` ?? 字段的 `type`** —— 字段可以显式声明「这个值按什么类型存/取」（如控件是 text、值却是整数）。
            $this->types[(string) $f['name']] = (string) ($f['cast'] ?: $f['type']);
        }
    }

    /** 配置文件路径 —— `addons/<name>/config.php`。 */
    public static function filePath(string $addonPath): string
    {
        return rtrim($addonPath, '/').'/config.php';
    }

    /**
     * 进程内 memo —— 同一路径只解析一次。⚠️ 实例是不可变的（private 属性 + 无 setter）→ 共享安全；配置文件在进程内不变。
     *
     * @var array<string, self>
     */
    private static array $parsed = [];

    /** 解析配置文件（不存在 / 报错 → 空定义，不阻断安装）。 */
    public static function parse(string $addonPath): self
    {
        if (isset(self::$parsed[$addonPath])) {
            return self::$parsed[$addonPath];
        }

        $file = self::filePath($addonPath);
        $raw = [];

        if (is_file($file)) {
            try {
                $entries = require $file;
                if (is_array($entries)) {
                    $raw = $entries;
                }
            } catch (\Throwable $e) {
                // ⚠️ 必须记日志 —— 静默降级成「没有配置」是最毒的一种失败：配置文件里一处 warning 就会让整个插件的字段清单归零 → overlay 全部失效，而后台页面看着一切正常。
                Log::warning(
                    '[addon-config] 解析 '.$file.' 失败，该插件的配置定义按「空」处理: '.$e->getMessage()
                );
                $raw = [];
            }
        }

        // ⚠️ `standalone` 是**顶层开关**，不是配置字段 —— 先摘出来，别让它被当成一个字段播种进表。
        $standalone = false;
        if (array_key_exists('standalone', $raw)) {
            $standalone = (bool) $raw['standalone'];
            unset($raw['standalone']);
        }

        // ⚠️ **`related` 同样是顶层键**（不是字段）—— 不摘出来会被当成「一个名叫 related 的字段」播种进表（老标量格式分支：key => value → 一条字段）⇒ 配置页多出一个没用的输入框。
        $related = self::normalizeRelated($raw['related'] ?? []);
        unset($raw['related']);

        $groups = [];
        $list = [];

        if (array_key_exists('fields', $raw)) {
            $list = is_array($raw['fields']) ? array_values($raw['fields']) : [];
            $groups = self::normalizeGroups($raw['groups'] ?? []);
        } elseif (array_is_list($raw)) {
            $list = $raw;   // 纯 list → fields
        } else {
            // 旧标量格式：key => value
            foreach ($raw as $key => $value) {
                $list[] = ['name' => (string) $key, 'value' => $value];
            }
        }

        $fields = [];
        foreach ($list as $item) {
            $field = self::normalizeField($item);
            if ($field !== null) {
                $fields[] = $field;
            }
        }

        return self::$parsed[$addonPath] = new self($fields, $groups, $standalone, $related);
    }

    /**
     * ★ **关联配置** —— 别的插件的配置入口，做成按钮放在本页右上角。
     *
     * @return array<int, array<string, mixed>>
     */
    public function related(): array
    {
        return $this->related;
    }

    /**
     * 选项来源的归一化 —— **静态 / URL 两选一**。⚠️ **动态候选项（DB / 接口 / 任何来源）不走这里** —— 走宿主的「变量机制」：插件在 `config.php` 里写 `addon_config_var('x')`，值由插件监听 `AddonConfigVarsResolving` 提供，**渲染配置页时**才求值。
     * type=url 的键：url（接口地址）· dataPart（响应里候选项那一层，默认 `data`）· fields（候选项的字段名 ['val' => 'id', 'title' => 'name']）· searchParam（默认 `q`）· hasSearch（默认 true）· minSearchLength（默认 0）· query（额外的 query 串）。
     */
    private static function normalizeSource(mixed $item): array
    {
        $item = is_array($item) ? $item : [];

        $raw = $item['source'] ?? [];

        if (! is_array($raw) || array_is_list($raw)) {
            // 没声明 source → 静态（用字段自己的 content）
            return ['type' => 'static'];
        }

        $type = (string) ($raw['type'] ?? 'static');

        // ⚠️ **不猜来源** —— 只认 static / url；不认识的记一条日志并按静态处理（动态候选项走 addon_config_var()，不是 source 的一种）。
        if (! in_array($type, ['static', 'url'], true)) {
            Log::warning(
                '[addon-config] 不认识的 source.type：「'.$type.'」—— 已知：static / url（动态候选项走 addon_config_var()）'
            );

            $type = 'static';
        }

        if ($type === 'url') {
            $url = trim((string) ($raw['url'] ?? ''));

            if ($url === '') {
                return ['type' => 'static'];
            }

            $fields = (array) ($raw['fields'] ?? []);

            return [
                'type' => 'url',
                'url'  => $url,
                // ⚠️ **响应里候选项那一层** —— preline 的 apiDataPart 只取**一层**（不是路径）。
                'dataPart' => trim((string) ($raw['dataPart'] ?? 'data')),
                // ⚠️ **候选项的字段名** —— preline 的 apiFieldsMap：val = 取值列，title = 显示列。
                'fields' => [
                    'val'   => trim((string) ($fields['val'] ?? 'id')),
                    'title' => trim((string) ($fields['title'] ?? 'name')),
                ],
                'searchParam' => trim((string) ($raw['searchParam'] ?? 'q')),
                'hasSearch' => (bool) ($raw['hasSearch'] ?? true),
                'minSearchLength' => max(0, (int) ($raw['minSearchLength'] ?? 0)),
                'query' => trim((string) ($raw['query'] ?? '')),
            ];
        }

        return ['type' => 'static'];
    }

    /**
     * `related` 的归一化 —— **只认这几个键**（插件塞别的进来一律丢掉）。形状（列表里每一项）：`addon` 目标插件名（必填）· `label` 按钮文案（缺了用插件名）· `icon` 图标类（`ti ti-xxx`）· `target` = `custom`（该插件**自己**的配置页）| `default`（框架的插件配置页）。
     */
    private static function normalizeRelated(mixed $raw): array
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            return [];
        }

        $related = [];

        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $addon = trim((string) ($entry['addon'] ?? ''));
            if ($addon === '') {
                continue;
            }

            $target = (string) ($entry['target'] ?? 'default');
            $target = in_array($target, ['custom', 'default'], true) ? $target : 'default';

            $related[] = [
                'addon'  => $addon,
                'label'  => trim((string) ($entry['label'] ?? '')) ?: $addon,
                'icon'   => trim((string) ($entry['icon'] ?? '')),
                'target' => $target,
                // ⚠️ **直接写路由名** —— 目标插件**没有配置页**时用（例：模型注册表是一张表不是一个配置页）；路由没注册 → 宿主不给按钮（点不动的按钮比没有更糟）。
                'route'  => trim((string) ($entry['route'] ?? '')),
            ];
        }

        return $related;
    }

    /** @return array<int, array<string, mixed>> */
    public function fields(): array
    {
        return $this->fields;
    }

    /** @return array<string, string> */
    public function groups(): array
    {
        return $this->groups;
    }

    /** @return array<string, string> 字段名 => 类型 */
    public function types(): array
    {
        return $this->types;
    }

    public function isEmpty(): bool
    {
        return $this->fields === [];
    }

    /**
     * 本插件自带配置页 —— `config.php` 顶层 `standalone => true`。⚠️ 语义：插件自己在菜单里提供配置入口（路由指向框架的公共配置 controller），框架的「插件管理」里不再显示该插件的配置入口 —— 一个插件只留一个配置入口。
     */
    public function standalone(): bool
    {
        return $this->standalone;
    }

    /**
     * 字段名 → 默认值（已按类型归一化，可直接当运行时值用）。
     *
     * @return array<string, mixed>
     */
    public function values(): array
    {
        $out = [];
        foreach ($this->fields as $f) {
            $out[(string) $f['name']] = self::castValue($f['value'], (string) $f['type']);
        }

        return $out;
    }

    /**
     * 按类型把表里的原始字符串还原成 PHP 值。
     * ⚠️ **转不了就返回原值**（不兜底成 0 / false / []）—— 兜底会把「填错」和「填 0」混成同一个结果（静默）；更要紧的是**空串不能变成 0** —— 那样就分不清「没填（该走默认值）」和「填了 0」（校验在**写库前**就做了，字段的 `rule`；这里的兜底只会掩盖问题）。
     */
    public static function castValue(mixed $value, string $type, string $key = '', bool $throw = false): mixed
    {
        if ($value === null) {
            return null;
        }

        // ⚠️ **空串是合法值，不是转换失败** —— 转成 0 就分不清「没填」和「填了 0」了
        if ($value === '') {
            return '';
        }

        if (in_array($type, self::BOOL_TYPES, true)) {
            if (is_bool($value)) {
                return $value;
            }
            if (is_array($value)) {
                return $value !== [];
            }
            $str = strtolower(trim((string) $value));

            if (in_array($str, self::TRUTHY, true)) {
                return true;
            }
            if (in_array($str, self::FALSY, true)) {
                return false;
            }

            // ⚠️ 既不是 true 也不是 false → 转不了
            if ($throw) {
                throw self::castFailed($value, $type, $key);
            }

            return $value;
        }

        if (in_array($type, self::INT_TYPES, true)) {
            if (! is_numeric($value)) {
                if ($throw) {
                    throw self::castFailed($value, $type, $key);
                }

                return $value;   // ⚠️ 宽松：保留原值（不兜底成 0）
            }

            return (int) $value;
        }

        if (in_array($type, self::FLOAT_TYPES, true)) {
            if (! is_numeric($value)) {
                if ($throw) {
                    throw self::castFailed($value, $type, $key);
                }

                return $value;   // ⚠️ 宽松：保留原值（不兜底成 0.0）
            }
            // ⚠️ 保留 int / float 的区别 —— `'300'` → 300(int)、`'0.20'` → 0.2(float)；一律转 float 会让 `config('addons.x.count')` 从 int 变 float（下游 `===` 会挂）。
            $str = (string) $value;

            return (str_contains($str, '.') || str_contains(strtolower($str), 'e'))
                ? (float) $str
                : (int) $str;
        }

        if (in_array($type, self::ARRAY_TYPES, true)) {
            if (is_array($value)) {
                return $value;
            }
            $decoded = json_decode((string) $value, true);

            // ⚠️ 解不出来 → 分不清「解不出来」和「合法的空数组」
            if (! is_array($decoded)) {
                if ($throw) {
                    throw self::castFailed($value, $type, $key);
                }

                return $value;   // ⚠️ 宽松：保留原值（不兜底成 []）
            }

            return $decoded;
        }

        if (is_array($value)) {
            return $value;   // 非数组型却给了数组 → 原样保留（不丢数据）
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return (string) $value;
    }

    /** 转换失败 → 抛异常（不兜底成 0 / false / []）。 */
    private static function castFailed(mixed $value, string $type, string $key): AddonConfigCastException
    {
        return new AddonConfigCastException(
            sprintf(
                '配置值无法转换为「%s」类型：%s%s',
                $type,
                var_export($value, true),
                $key !== '' ? '（键：'.$key.'）' : ''
            ),
            $key,
            $type,
            $value
        );
    }

    /**
     * 归一化一个字段定义。
     *
     * @return array<string, mixed>|null null = 无效（缺 name）
     */
    private static function normalizeField(mixed $item): ?array
    {
        if (! is_array($item)) {
            return null;
        }

        $name = trim((string) ($item['name'] ?? ''));
        if ($name === '') {
            return null;
        }

        $value = $item['value'] ?? null;
        // ⚠️ **不猜类型** —— `type` 必须写、且得在词表里；「按默认值猜」会把「声明写错」悄悄改成另一个类型（控件与取值都对不上，且零报错）。
        $type = (string) ($item['type'] ?? '');

        $content = $item['content'] ?? $item['options'] ?? [];
        if (! is_array($content)) {
            $content = [];
        }

        $rule = $item['rule'] ?? '';
        if (is_array($rule)) {
            $rule = implode('|', array_map('strval', $rule));
        }

        // ⚠️ `group` 不能是空串 —— 宿主的配置存储会把空串转成 NULL，而 `sys_addon_config.group` 是 NOT NULL 列 → 播种直接失败；字段没写 group 时用缺省分组。
        $group = trim((string) ($item['group'] ?? ''));

        return [
            'name' => $name,
            'title' => (string) ($item['title'] ?? $name),
            'type' => $type,
            // ⚠️ **`cast` = 值的存储/读取类型**（可显式声明）；没声明就用 `type`；两者都要是引擎词表里的类型名（`integer` / `number` / `switch` / `json` / `selects` / …）。
            'cast' => (string) ($item['cast'] ?? ''),
            'value' => $value,
            'group' => $group !== '' ? $group : self::DEFAULT_GROUP,
            'rule' => (string) $rule,
            'tip' => (string) ($item['tip'] ?? $item['hint'] ?? ''),
            'description' => (string) ($item['description'] ?? ''),
            'content' => $content,
            'sort' => (int) ($item['sort'] ?? 0),
            // ⚠️ **落盘标志**（local / private / internal）必须原样带出 —— 归一化时丢掉 = 插件声明了也白声明。
            'local' => (bool) ($item['local'] ?? false),
            'private' => (bool) ($item['private'] ?? false),
            'internal' => (bool) ($item['internal'] ?? false),
            // ⚠️ **占位提示**与**条件显示**也必须原样带出 —— 丢 = 插件声明了也白声明。
            'placeholder' => (string) ($item['placeholder'] ?? ''),
            // ⚠️ **`related` = 声明式投影**：这个字段要写进 config 的哪个路径（绝对路径，如 `pay.wechat.default.mch_id`）—— 丢了 = 插件的声明白写（投影器读不到目标路径）。
            'related' => $item['related'] ?? null,
            // ⚠️ **字段级按钮** —— 声明在字段里，渲染在控件**右侧**（框架的配置页 partial 负责）；丢了 = 插件声明了也白声明（归一化这一步就把键扔了）。
            'buttons' => self::normalizeButtons($item),
            // ⚠️ **选项来源**（select / selects 专用）—— 静态 / URL 两选一，**动态候选项不走 source**（走宿主的变量机制 addon_config_var()）；丢了 = 下拉只能静态列选项（插件声明了也白声明）。
            'source' => self::normalizeSource($item),
            'visible' => self::normalizeVisible($item),
        ];
    }

    /**
     * 字段级按钮的归一化 —— **一个字段可以有多个按钮**（声明是一个**列表**）。形状（列表里每一项）：`label` 按钮文案（必填，缺了整条丢弃）· `icon` 图标类（`ti ti-xxx`）· `variant` 颜色档（primary / default / danger / success / info / warn）· `action` = `copy`（复制本字段的值）/ `post`（POST 一个 url）· `url` = action=post 时的目标（插件自己的端点）· `confirm` = 二次确认文案 · `confirmTitle` = 确认弹窗的标题（不给就用框架的默认文案）· `notify` = 成功后的提示文案 · `perm` = 需要的权限规则（给了就渲染 data-perm —— 框架按权限把按钮**摘掉**）。
     * ⚠️ **只认这几个键** —— 插件塞别的进来一律丢掉（声明是外部输入，不能直接渲染）。
     */
    private static function normalizeButtons(mixed $item): array
    {
        $item = is_array($item) ? $item : [];

        $raw = $item['buttons'] ?? [];

        if (! is_array($raw)) {
            return [];
        }

        // ⚠️ **只认列表** —— 单个按钮也要写成 `['buttons' => [['label' => …]]]`；map / list 两种形态的判别靠 `array_is_list`（避免「一个按钮」与「多个按钮」两套写法）。
        if (! array_is_list($raw)) {
            return [];
        }

        $buttons = [];

        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $label = trim((string) ($entry['label'] ?? ''));
            if ($label === '') {
                continue;
            }

            $variant = (string) ($entry['variant'] ?? 'default');
            $variant = in_array($variant, ['primary', 'default', 'danger', 'success', 'info', 'warn'], true) ? $variant : 'default';

            $action = (string) ($entry['action'] ?? 'post');
            $action = in_array($action, ['copy', 'post'], true) ? $action : 'post';

            $buttons[] = [
                'label'   => $label,
                'icon'    => trim((string) ($entry['icon'] ?? '')),
                'variant' => $variant,
                'action'  => $action,
                'url'     => trim((string) ($entry['url'] ?? '')),
                'confirm' => trim((string) ($entry['confirm'] ?? '')),
                'confirmTitle' => trim((string) ($entry['confirmTitle'] ?? '')),
                'notify'  => trim((string) ($entry['notify'] ?? '')),
                'perm'    => trim((string) ($entry['perm'] ?? '')),
            ];
        }

        return $buttons;
    }

    /**
     * 条件显示表达式归一化 —— `data-visible` 的表达式串（`字段=值` / `字段=值1,值2`）。⚠️ 只认**表达式串**一种形态 —— 新系统不做旧写法兼容，插件写错格式直接当「无条件显示」。
     */
    private static function normalizeVisible(mixed $item): string
    {
        $item = is_array($item) ? $item : [];

        $expr = $item['visible'] ?? '';
        if (! is_string($expr) && ! is_numeric($expr)) {
            return '';
        }

        return trim((string) $expr);
    }

    /**
     * 归一化分组定义 —— 允许 `['base' => '基础设置']` 或 `[['name'=>'base','title'=>'基础设置']]`。
     *
     * @return array<string, string>
     */
    private static function normalizeGroups(mixed $raw): array
    {
        $out = [];

        if (is_array($raw)) {
            foreach ($raw as $key => $val) {
                if (is_array($val)) {
                    $k = (string) ($val['name'] ?? $val['key'] ?? '');
                    $t = (string) ($val['title'] ?? $val['label'] ?? $k);
                } else {
                    $k = (string) $key;
                    $t = (string) $val;
                }
                if ($k !== '') {
                    $out[$k] = $t !== '' ? $t : $k;
                }
            }
        }

        return $out;
    }
}
