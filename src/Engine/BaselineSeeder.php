<?php

namespace LinkAdmin\AddonEngine\Engine;

/**
 * 基线种子标记接口 —— addon 声明「装完这个 addon 后，表里必须有这些数据」；⚠️ 硬约束：必须 extends `Illuminate\Database\Seeder`（不满足就跳过 + warn）。
 *
 * @see AddonSeedRunner
 */
interface BaselineSeeder {}
