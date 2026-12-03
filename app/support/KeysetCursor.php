<?php

declare(strict_types=1);

namespace app\support;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use JsonException;
use Ramsey\Uuid\Uuid;

/**
 * keyset 分页游标：base64url(JSON{t, id, s?}) 的纯技术封装。
 *
 * t 是游标行的 created_at（ISO，微秒，保证与 timestamptz 列值精确对齐）；
 * id 是同列 keyset 的次级排序键（UUID）；s 是可选的查询域绑定（海 ID / can:{canId}）。
 *
 * 两种合约：
 * - 严格模式（Can 新游标）：decode 传入非 null $expectedScope —— payload 必须携带 s 且与查询域一致，
 *   跨域复用 / 缺域一律 400；
 * - 旧合约（Safety /blocks 既有游标）：decode 不传 $expectedScope —— 不携带 s 的历史游标照常解析，
 *   保证既有客户端游标不失效（encode 不传 scope 即不写 s）。
 *
 * 解码做六层防御：base64url / JSON 形状 / 严格 ISO-8601 形状 + 真实日历日期
 * （DateTimeImmutable 会把 2 月 31 日归一化成 3 月 3 日，日期部分必须逐字符一致）/
 * ISO 偏移合法性（|偏移| ≤ 14:00——PHP 接受 ±23:59 而 PostgreSQL 拒绝大偏移）/
 * 换算后 UTC 年份 ≥ 1（PHP 接受 year 0，PG 报 out of range；0001-01-01 带正偏移逆推也会落回 UTC 年 0）。
 * 非法输入一律 400；返回值统一换算成 UTC 微秒 ISO：传给 SQL 的永远是 PG 必然接受的等价时间点。
 */
final class KeysetCursor
{
    /** 时间的严格形状：ISO-8601 带偏移（Z 或 ±HH:MM），微秒可选；偏移单独捕获供合法性校验 */
    private const string TIME_PATTERN = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|([+-]\d{2}:\d{2}))\z/';

    /** PostgreSQL 可接受的最大时区偏移（绝对值），超出直接 400 */
    private const int MAX_OFFSET_MINUTES = 14 * 60;

    private const string DEFAULT_ERROR = '分页游标无效';

    /** 由游标行的 UTC 微秒 ISO 时间、主键 id 与可选查询域编码（scope 为 null 时不写 s，Safety 旧合约） @throws JsonException */
    public static function encode(string $timeIsoUtc, string $id, ?string $scope = null): string
    {
        $payload = $scope === null
            ? json_encode(['t' => $timeIsoUtc, 'id' => $id], JSON_THROW_ON_ERROR)
            : json_encode(['t' => $timeIsoUtc, 'id' => $id, 's' => $scope], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
    }

    /**
     * 解码为 [created_at（UTC 微秒 ISO）, id]。
     *
     * @param string|null $expectedScope 非空 = 严格模式（必须携带匹配的 s）；null = 旧合约（s 可选，不校验）
     * @return array{0: string, 1: string}
     * @throws BusinessException 非法输入或域不匹配时 400（不区分具体原因，且绝不 500）
     */
    public static function decode(string $cursor, ?string $expectedScope = null, string $errorMessage = self::DEFAULT_ERROR): array
    {
        $payload = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($payload === false) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, $errorMessage, 400);
        }
        try {
            $data = json_decode($payload, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, $errorMessage, 400);
        }
        // JSON 标量（'"hello"' / 123 / null 等）先挡在取下标之前，避免 TypeError 变 500
        if (!is_array($data)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, $errorMessage, 400);
        }
        $time = $data['t'] ?? null;
        $id = $data['id'] ?? null;
        $scope = $data['s'] ?? null;
        if (!is_string($time) || !is_string($id) || strlen($id) !== 36 || !Uuid::isValid($id)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, $errorMessage, 400);
        }
        // 域绑定：严格模式必须携带且一致；旧合约不要求 s
        if ($expectedScope !== null && (!is_string($scope) || $scope !== $expectedScope)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, $errorMessage, 400);
        }
        // strtotime 会放行 "now" / "+1 day" 等相对时间，传给 PostgreSQL 的 timestamptz 比较会 500：
        // 先按严格 ISO-8601（带偏移，微秒可选）校验形状，再让 DateTimeImmutable 复核
        if (preg_match(self::TIME_PATTERN, $time, $match) !== 1) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, $errorMessage, 400);
        }
        // ISO 偏移合法性：PHP 接受 ±23:59，PG 拒绝；绝对值超过 14:00 一律 400，Z（UTC）天然合法
        $offset = ($match[1] ?? 'Z') === 'Z' ? '+00:00' : $match[1];
        if (preg_match('/\A([+-])(\d{2}):(\d{2})\z/', $offset, $offsetMatch) !== 1) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, $errorMessage, 400);
        }
        if ((int) $offsetMatch[2] * 60 + (int) $offsetMatch[3] > self::MAX_OFFSET_MINUTES) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, $errorMessage, 400);
        }
        try {
            $moment = new DateTimeImmutable($time);
        } catch (Exception) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, $errorMessage, 400);
        }
        // 假日期（2 月 31 日等）会被 DateTimeImmutable 静默归一化成真实日期：日期部分必须逐字符一致
        if ($moment->format('Y-m-d') !== substr($time, 0, 10)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, $errorMessage, 400);
        }

        // 统一换算 UTC 再传 SQL：等价时间点，PG 必然接受，杜绝大偏移透传。
        // PHP 接受 0000-01-01（PG 对 year 0 报 out of range），且合法输入 0001-01-01T00:00:00+01:00
        // 逆推也会落回 UTC 年 0——必须在换算后的 UTC 值上检查年份 >= 1，而不是只看输入字符串。
        $utc = $moment->setTimezone(new DateTimeZone('UTC'));
        if ((int) $utc->format('Y') < 1) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, $errorMessage, 400);
        }

        return [$utc->format('Y-m-d\TH:i:s.uP'), $id];
    }
}
