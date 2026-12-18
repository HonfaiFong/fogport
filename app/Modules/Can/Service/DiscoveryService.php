<?php

declare(strict_types=1);

namespace app\Modules\Can\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Can\Enum\DiscoveryMode;
use app\Modules\Can\Model\Can;
use app\Modules\Can\Model\Sea;
use app\Modules\Can\Presenter\CanPresenter;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use app\support\KeysetCursor;
use InvalidArgumentException;
use JsonException;

/**
 * 跨海发现流（M8）：允许海的他人公开罐头聚合，模式 latest（最新）与 unanswered（暂无评论）。
 *
 * 契约要点：
 * - 默认聚合所有海，跨海卡片携带预警。
 */
final readonly class DiscoveryService
{
    /** @var list<int>|null 运营配置的跨海白名单（严格 SMALLINT 正整数列表，去重） */
    private ?array $allowedSeaIds;

    /**
     * @param mixed $allowedSeaIds 运营配置的跨海白名单原始值（config('can.discovery.allowed_sea_ids')）；
     *                             构造函数是解析校验的唯一入口——无论容器装配还是直接实例化，
     *                             都在此完成严格校验与去重，装配层不做二次解析
     */
    public function __construct(
        private IdentityFacadeInterface $identity,
        private SafetyFacadeInterface $safety,
        mixed $allowedSeaIds,
    ) {
        $this->allowedSeaIds = $allowedSeaIds === '*' ? null : self::parseAllowedSeaIds($allowedSeaIds);
    }

    /**
     * 严格解析并校验跨海发现白名单配置：只接受 1..32767 整数列表，拒绝隐式类型转换
     * （避免 true / "1,2" / "9001oops" / 1.9 / 嵌套数组等误配置静默开放错误板块）。
     *
     * @return list<int>
     */
    public static function parseAllowedSeaIds(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new InvalidArgumentException('can.discovery.allowed_sea_ids 必须是整数列表');
        }
        foreach ($raw as $id) {
            if (!is_int($id) || $id < 1 || $id > 32767) {
                throw new InvalidArgumentException('发现流海 ID 必须是 1 至 32767 的整数');
            }
        }

        return array_values(array_unique($raw));
    }

    /**
     * @return array{items: list<array>, next_cursor: ?string}
     *
     * @throws BusinessException sea_id 未开放 404 / 游标非法或跨域、跨模式、跨账号 400
     * @throws JsonException 游标编码失败（理论不可达，created_at 恒为合法时间）
     */
    public function listCans(string $viewerId, DiscoveryMode $mode, ?int $seaId, int $limit = 20, ?string $cursor = null): array
    {
        $viewerId = strtolower($viewerId);

        // 游标先于聚合范围校验：空白名单 / 生效集为空时损坏或跨域游标同样 400，且免查 seas 与拉黑集合
        $scope = self::cursorScope($mode, $seaId, $viewerId);
        $cursorBounds = $cursor !== null ? KeysetCursor::decode($cursor, $scope) : null;

        $seas = Sea::query()
            ->when($this->allowedSeaIds !== null, fn ($q) => $q->whereIn('id', $this->allowedSeaIds))
            ->when($seaId !== null, fn ($q) => $q->whereKey($seaId))
            ->pluck('warning_banner', 'id')->all();
        $allowed = array_keys($seas);
        if ($seaId !== null) {
            // 未知海 / 未开放海统一 404，不区分原因（防枚举）
            if (!in_array($seaId, $allowed, true)) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '情绪海不存在', 404);
            }
            $seaIds = [$seaId];
        } else {
            $seaIds = $allowed;
        }
        // 空白名单不聚合：直接空页（发现入口由客户端按配置隐藏）
        if ($seaIds === []) {
            return ['items' => [], 'next_cursor' => null];
        }

        $blockedPeers = $this->safety->getMutuallyBlockedUserIds($viewerId);
        $query = Can::query()
            ->whereIn('sea_id', $seaIds)
            ->where('visibility', Can::VISIBILITY_PUBLIC)
            // 排除本人全部罐头（本人暗隐藏不是 PUBLIC，显式排除可同时杜绝本人公开罐回流）
            ->where('author_user_id', '!=', $viewerId);
        if ($blockedPeers !== []) {
            $query->whereNotIn('author_user_id', $blockedPeers);
        }
        // 暂无评论：最新集合内允许评论且暂无 NORMAL 评论（reply_count 含作者自评，折叠后重新归零）
        if ($mode === DiscoveryMode::Unanswered) {
            $query->where('allow_comment', true)->where('reply_count', 0);
        }
        if ($cursorBounds !== null) {
            // 双列降序 keyset：先用 time <= since 命中索引范围，再精确切分同微秒记录
            [$since, $sinceId] = $cursorBounds;
            $query->where('created_at', '<=', $since)
                ->where(static function ($q) use ($since, $sinceId): void {
                    $q->where('created_at', '<', $since)
                        ->orWhere('id', '<', $sinceId);
                });
        }

        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        /** @var list<Can> $page */
        $page = $rows->take($limit)->all();
        $last = $page !== [] ? $page[array_key_last($page)] : null;

        $items = CanPresenter::renderMany($page, $this->identity, $viewerId);
        foreach ($items as $i => $item) {
            $items[$i]['warning_banner'] = $seas[$item['sea_id']];
        }

        return [
            'items' => $items,
            'next_cursor' => $hasMore && $last !== null
                ? KeysetCursor::encode($last->created_at->utc()->format('Y-m-d\TH:i:s.uP'), $last->id, $scope)
                : null,
        ];
    }

    /** 发现游标查询域：绑定模式、海范围与账号摘要（沿用 sha256 前 16 位口径，不带明文账号） */
    private static function cursorScope(DiscoveryMode $mode, ?int $seaId, string $viewerId): string
    {
        $seaScope = $seaId === null ? 'all' : 'sea:' . $seaId;

        return 'discovery:v2:' . $mode->value . ':' . $seaScope . ':' . substr(hash('sha256', $viewerId), 0, 16);
    }
}
