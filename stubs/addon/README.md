# 插件骨架模板

`php artisan addon:init <name> --template=<tpl>` 的模板来源。

## 目录结构

```
stubs/addon/
├── README.md            # 本文件（不参与生成）
├── _base/               # 层 —— 所有模板的公共部分
├── _admin/              # 层 —— 后台端
├── _web/                # 层 —— 前台端
├── _api/                # 层 —— 对外接口端
├── blank/               # 模板（= _base）
├── admin/               # 模板（= _base + _admin）
├── web/                 # 模板（= _base + _admin + _web）
├── api/                 # 模板（= _base + _admin + _api）
├── multi/               # 模板（= _base + _admin + _web + _api）
├── custom-guard/        # 模板（= _base + 自建端）
├── sdk/                 # 模板（= _base + 契约层）
├── capability-editor/   # 模板（= _base + 声明式能力）
├── capability-storage/  # 模板
├── capability-sms/      # 模板
├── spa-vue3/            # 模板（= _base + _admin + _web + _api + frontend/）
└── spa-uniapp/          # 模板（= _base + _admin + _web + _api + uniapp/）
```

**以 `_` 开头的目录是「层」**，不是可选模板 —— 它们由模板通过 `template.json` 的 `extends` 组合进来。

## 三条规则

1. **只有 `.stub` 结尾的文件会被复制**（复制时去掉后缀）。
   模板目录里的 `README.md` / `template.json` 是模板自身的说明，不进产物。
2. **同名文件由靠后的层覆盖靠前的层** —— 层序 = `extends` 列出的层 → 模板自身。
   所以 `custom-guard/` 放一个自己的 `Providers/...ServiceProvider.php.stub` 就能覆盖 `_base` 的版本。
3. **路径里也可以用占位符** —— `public/admin/mods/{{ addon }}.js.stub` 会被渲染成 `public/admin/mods/my-plugin.js`。

## 占位符

| 占位符 | 示例 | 说明 |
|---|---|---|
| `{{ addon }}` | `my-plugin` | 插件标识（kebab-case） |
| `{{ addon_studly }}` | `MyPlugin` | 类名片段 / 命名空间段 |
| `{{ addon_snake }}` | `my_plugin` | 表名 / 目录名 / provider 名 |
| `{{ addon_camel }}` | `myPlugin` | 方法名片段 |
| `{{ addon_namespace }}` | `Addons\MyPlugin` | PHP 命名空间 |
| `{{ addon_title }}` | `我的插件` | 中文标题 |
| `{{ addon_description }}` | — | 描述 |
| `{{ addon_author }}` | — | 作者 |
| `{{ addon_version }}` | `0.1.0` | 版本号 |
| `{{ addon_table }}` | `my_plugin_items` | 数据表名 |
| `{{ addon_area }}` | `portal` | 自定义端标识 |
| `{{ addon_area_studly }}` | `Portal` | 自定义端目录名 / 命名空间段 |
| `{{ addon_guard }}` | `my_plugin_portal` | 自定义 guard 名 |
| `{{ addon_env_prefix }}` | `MY_PLUGIN_PORTAL` | 端开关的 env 前缀（**带端**，custom-guard 用） |
| `{{ addon_env }}` | `MY_PLUGIN` | env 前缀（**不带端**，sdk / capability 这类没有端的模板用） |
| `{{ addon_timestamp }}` | `2026_12_29_111416` | 迁移文件名用的时间戳 |
| `{{ addon_date }}` | `2026_12_29` | 日期 |

**未知占位符会直接抛异常** —— 产物里留着 `{{ foo }}` 等于埋雷，宁可生成失败。

## 加一个新模板

1. 建目录 `stubs/addon/<tpl>/`
2. 写 `template.json`：

   ```json
   {
       "title": "后台管理插件",
       "summary": "只有后台管理界面：列表 / 新增 / 编辑 / 删除",
       "extends": ["_base", "_admin"]
   }
   ```

3. 放 `addon.json.stub`（**必须**）与各业务文件（后缀 `.stub`）
4. `php artisan addon:init <name> --template=<tpl> --dry-run` 看产物清单

## 写模板时的硬约束

- **不产出依附型插件** —— 装上就自成一体，不依附任何其它插件在场。
  `addon.json` 的 `requires` 恒为 `{}`（自检会查这一项）。
- **路由文件按 area 名** —— 框架三端是 `Admin/Routes/admin.php` / `Web/Routes/web.php` / `Api/Routes/api.php`；
  文件名不对 = 这一端的路由一条都不会注册。
- **规则名逐字等于路由名** —— `rbac.php` 里的规则名必须以 `<area>.addon.<插件名>` 开头（自检会查）。
- **迁移文件名全仓唯一** —— 台账按文件名记账，重名只有一个会执行（自检会查）。
- **不手抄 `routes` 段** —— `addon.json` 的 `routes` 段只做 prefix / middleware 覆盖，
  `name_prefix` 必须是 `<area>.addon.<插件名>.`（自检会查）。
- **注释只描述场景** —— 不写「参考某某插件」，也不提其它插件的名字。
