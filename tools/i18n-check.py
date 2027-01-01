#!/usr/bin/env python3
"""引擎语言包体检 —— 校验 `linkadmin-engine::` 命名空间的 key 与包是否对齐。
检查项：键缺失 / 两 locale 不对齐 / 占位符集合不一致 / `en` 恒等包被改 / 重复 key / 死译文 —— 这些问题**不产生任何 PHP 报错**（Laravel 查不到就把 key 原样返回），只能靠静态扫描提前发现；用法：python3 tools/i18n-check.py [仓路径]，退出码 0 = 干净。
"""

from __future__ import annotations

import json
import os
import re
import subprocess
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
NS = "linkadmin-engine"

# 代码里的用法：__('linkadmin-engine::group.key')
# ⚠️ key 允许**空格**与**双引号**（本仓用「英文原文当 key」）→ 捕获正则不能用 `[^'"]+`（会在第一个双引号处截断 → 误报「用了但包里没有」）。
USAGE_RE = re.compile(
    r"""(?:\b__|\btrans|\btrans_choice)\s*\(\s*(?:'(?:linkadmin-engine)::((?:[^'\\]|\\.)*)'"""
    r"""|"(?:linkadmin-engine)::((?:[^"\\]|\\.)*)")"""
)
# ⚠️ 占位符名**只认 ASCII 字母数字下划线** —— Laravel 的 makeReplacements() 用 `strtr` 做**精确键匹配**，用 `\w` 会把中文也吃进占位符名 → 误报。
PLACEHOLDER_RE = re.compile(r":([A-Za-z_][A-Za-z0-9_]*)")


def php_require(path: str) -> dict:
    """require 一个 PHP 数组文件 → dict（失败返回 {}）。"""
    if not os.path.isfile(path):
        return {}
    # 路径走环境变量传进 PHP —— 避免引号 / 反斜杠的转义地狱
    out = subprocess.run(
        ["php", "-r", '$a = require getenv("LANG_PACK"); echo json_encode($a, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);'],
        capture_output=True,
        text=True,
        env={**os.environ, "LANG_PACK": path},
    )
    if out.returncode != 0 or not out.stdout.strip():
        return {}
    try:
        data = json.loads(out.stdout)
    except json.JSONDecodeError:
        return {}
    return data if isinstance(data, dict) else {}


def main() -> int:
    engine = os.path.abspath(sys.argv[1]) if len(sys.argv) > 1 else ROOT
    lang = os.path.join(engine, "lang")
    src = os.path.join(engine, "src")

    if not os.path.isdir(lang):
        print(f"FATAL: 找不到语言包目录 {lang}")
        return 2

    # ── 1. 扫代码里用到的 key ──
    used: dict[str, set[str]] = {}
    for root, _dirs, files in os.walk(src):
        for fn in files:
            if not fn.endswith(".php"):
                continue
            with open(os.path.join(root, fn), encoding="utf-8") as fh:
                body = fh.read()
            for match in USAGE_RE.finditer(body):
                # 正则捕到的是「group.key」整段；⚠️ key 本身可能含点（英文原文以句号结尾很常见）→ 必须按**第一个点**切（split('.', 1) 而不是 partition('.')）。
                raw = match.group(1) if match.group(1) is not None else match.group(2)
                group, _, key = raw.partition('.')
                used.setdefault(group, set()).add(key)

    # ── 2. 读各 locale 的包 ──
    locales = sorted(d for d in os.listdir(lang) if os.path.isdir(os.path.join(lang, d)))
    packs: dict[str, dict[str, dict]] = {}
    for loc in locales:
        packs[loc] = {}
        loc_dir = os.path.join(lang, loc)
        for fn in sorted(os.listdir(loc_dir)):
            if fn.endswith(".php"):
                packs[loc][fn[:-4]] = php_require(os.path.join(loc_dir, fn))

    errors: list[str] = []
    warnings: list[str] = []

    # ── 3. 逐组比对 ──
    all_groups = sorted(set(used) | {g for p in packs.values() for g in p})
    for group in all_groups:
        group_used = used.get(group, set())
        zh = packs.get("zh_CN", {}).get(group, {})
        en = packs.get("en", {}).get(group, {})

        for key in sorted(group_used - set(zh)):
            errors.append(f"[used-but-missing] {NS}::{group}.{key} —— 代码里用了，zh_CN 包里没有")
        for key in sorted(group_used - set(en)):
            errors.append(f"[used-but-missing] {NS}::{group}.{key} —— 代码里用了，en 包里没有")
        for key in sorted(set(zh) ^ set(en)):
            side = "zh_CN 多出" if key in zh else "en 多出"
            errors.append(f"[locale-mismatch] {NS}::{group}.{key} —— {side}")
        for key in sorted(set(zh) - group_used):
            warnings.append(f"[unused-key] {NS}::{group}.{key} —— 包里定义了但没人用")
        for key, value in en.items():
            if value != key:
                errors.append(f"[identity-broken] {NS}::{group}.{key} —— en 恒等包的 value ≠ key")
        for key, value in zh.items():
            if not isinstance(key, str) or not isinstance(value, str):
                continue
            if set(PLACEHOLDER_RE.findall(key)) != set(PLACEHOLDER_RE.findall(value)):
                errors.append(
                    f"[placeholder-mismatch] {NS}::{group}.{key} —— 原文占位符 "
                    f"{sorted(set(PLACEHOLDER_RE.findall(key)))} vs 译文 "
                    f"{sorted(set(PLACEHOLDER_RE.findall(value)))}"
                )

    # ── 4. 重复 key（PHP 数组静默覆盖）──
    for loc, groups in packs.items():
        for group in groups:
            path = os.path.join(lang, loc, f"{group}.php")
            with open(path, encoding="utf-8") as fh:
                arrow_count = fh.read().count("=>")
            if arrow_count > len(groups[group]):
                errors.append(
                    f"[duplicate-key] lang/{loc}/{group}.php —— 写了 {arrow_count} 条，"
                    f"但只有 {len(groups[group])} 个 key（重复的会被 PHP 静默覆盖）"
                )

    print(f"引擎语言包体检：{engine}")
    print(f"  locale：{locales or '（无）'}")
    print(f"  代码里用到的分组：{sorted(used) or '（无）'}")
    print(f"  包里的分组：{sorted({g for p in packs.values() for g in p}) or '（无）'}")
    print()
    for w in warnings:
        print(f"⚠ {w}")
    for e in errors:
        print(f"✗ {e}")
    if not errors and not warnings:
        print("✅ 全部对齐")
    elif not errors:
        print(f"\n✅ 无 error（{len(warnings)} 条 warning）")
    else:
        print(f"\n❌ {len(errors)} 个 error，{len(warnings)} 个 warning")
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main())
