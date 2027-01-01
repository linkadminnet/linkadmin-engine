<?php

namespace LinkAdmin\AddonEngine\Contracts;

use LinkAdmin\AddonEngine\Engine\AddonAbilityChecker;

/**
 * 能力标识 → 展示名 —— 宿主提供（引擎不写死中文称呼表）。⚠️ 能力名是机器标识（`sms`），用户看不懂，宿主须给中文名。
 *
 * @see AddonAbilityChecker
 */
interface AddonAbilityLabelResolver
{
    /** ⚠️ 认不出来时返回空串（调用方回落到标识本身），别抛异常。 */
    public function labelOf(string $ability): string;
}
