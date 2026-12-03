<?php

declare(strict_types=1);

namespace app\support;

/**
 * illuminate env() 的字符串哨兵转换规则（与 Illuminate\Support\Env 同源）：
 * 'null' → null、'true' → true、'false' → false、'empty' → ''，其余原样返回。
 *
 * 抽出为独立纯函数的原因：phinx.php（独立 CLI 进程）与业务侧 illuminate env()
 * 必须用同一套读值规则，否则 'null' 这类值会让「迁移连的库」与应用连的库分叉
 * （一侧字符串 'null'、一侧 NULL）。本类无任何框架依赖，两个入口共用。
 */
final class EnvValue
{
    /** @return mixed 转换后的值（null / bool / string） */
    public static function convert(mixed $raw): mixed
    {
        if ($raw === null) {
            return null;
        }
        if ($raw === 'null') {
            return null;
        }
        if ($raw === 'true') {
            return true;
        }
        if ($raw === 'false') {
            return false;
        }
        if ($raw === 'empty') {
            return '';
        }

        return $raw;
    }
}
