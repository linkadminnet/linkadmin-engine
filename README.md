# linkadmin/linkadmin-engine

> **LinkAdmin 的插件引擎** —— 独立 composer 包（vendor 包）。
> 负责插件的**发现 · 装载 · 生命周期（装 / 升 / 卸 / 启停）· 市场对接**；
> 宿主能力（规则表 · 菜单缓存 · 配置存储 · 编辑器注册表 · 操作日志）由框架提供。

⚠️ **本包不独立使用** —— 它是 [LinkAdmin](https://linkadmin.cn) 框架的**硬依赖**，
脱离框架单独装没有意义。

---

## 安装

```bash
composer require linkadmin/linkadmin-engine
```

> 框架仓（`linkadmin/linkadmin`）已把它列为硬依赖（`"linkadmin/linkadmin-engine": "1.0.0"`）——
> 用框架装站点时**不用手动 require**，跟着框架的 `composer install` 走即可。
>
> 本地开发时框架仓用 path repo 挂载本仓工作副本（软链 → 改本仓源码立即生效），
> 引擎工作副本放在框架仓的**同级目录**即可被 path repo 命中。

---

## 其它说明

插件机制、宿主契约（5 个接口）、Artisan 命令、装载流程、多语言、配置投影、种子分类……
**全部去 LinkAdmin 看** —— 本包只是它的实现，不重复文档：

| 去哪看 | 地址 |
| --- | --- |
| 官网文档 | <https://linkadmin.cn/docs> |
| 框架仓 | <https://github.com/linkadminnet/linkadmin> |
| 本包仓库 | <https://github.com/linkadminnet/linkadmin-engine> |

---

## 版权

🔐 遵循 **Apache 2.0**（见 [`LICENSE`](./LICENSE)）。
