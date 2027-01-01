<?php

namespace LinkAdmin\AddonEngine\Exceptions;

use RuntimeException;

/**
 * 规则 / 依赖声明**格式不对**异常。
 * ⚠️ 与「运行期失败」区分开：格式错是**包本身的问题**（旧写法 / 手滑），不能被「同步失败不阻塞安装」那类兜底吞掉 —— 吞掉 = 插件装上了但**菜单静默消失**。
 */
class AddonRuleFormatException extends RuntimeException {}
