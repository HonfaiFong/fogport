<?php

declare(strict_types=1);

namespace app\Modules\Safety\Service;

use app\exception\BusinessException;
use InvalidArgumentException;
use app\exception\ErrorCode;
use app\Modules\Safety\Contract\ReportModerationHandlerInterface;
use app\Modules\Safety\Contract\TargetResolverInterface;
use app\Modules\Safety\DTO\ResolvedTarget;

/**
 * 载体（拉黑 / 举报目标）解析器与处置器注册表。
 *
 * 拉黑载体严格限制为 CAN / COMMENT / CONVERSATION：USER 类型公开主页不存在拉黑入口，
 * 在这里与入口校验双重拒绝。Can / Chat 模块在各自的组合根注册实现；
 * 未注册的载体按「目标不存在」404 处理，不区分未注册与已删除。
 *
 * 本类无状态（注册发生在进程启动 / 装配期），进程内单例复用。
 */
final class TargetRegistry
{
    /** 只允许的拉黑 / 举报载体；绝对禁止 USER */
    public const array ALLOWED_TYPES = ['CAN', 'COMMENT', 'CONVERSATION'];

    /** @var array<string, TargetResolverInterface> */
    private array $resolvers = [];

    /** @var array<string, ReportModerationHandlerInterface> */
    private array $handlers = [];

    /**
     * @throws InvalidArgumentException 载体类型不在白名单内（含 USER）
     */
    public function registerResolver(string $targetType, TargetResolverInterface $resolver): void
    {
        self::assertAllowed($targetType);
        $this->resolvers[$targetType] = $resolver;
    }

    /**
     * @throws InvalidArgumentException 载体类型不在白名单内（含 USER）
     */
    public function registerHandler(string $targetType, ReportModerationHandlerInterface $handler): void
    {
        self::assertAllowed($targetType);
        $this->handlers[$targetType] = $handler;
    }

    /**
     * 反查载体：未注册或解析不到一律 404；载体类型不在白名单（含 USER）400。
     *
     * @throws BusinessException
     */
    public function resolve(string $targetType, string $targetId, string $actorUserId): ResolvedTarget
    {
        if (!in_array($targetType, self::ALLOWED_TYPES, true)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '目标载体类型无效', 400);
        }
        $resolver = $this->resolvers[$targetType]
            ?? throw new BusinessException(ErrorCode::NOT_FOUND, '目标不存在', 404);

        return $resolver->resolve($targetId, $actorUserId)
            ?? throw new BusinessException(ErrorCode::NOT_FOUND, '目标不存在', 404);
    }

    /** 载体的自动处置器；未注册或不在白名单时返回 null */
    public function handler(string $targetType): ?ReportModerationHandlerInterface
    {
        if (!in_array($targetType, self::ALLOWED_TYPES, true)) {
            return null;
        }

        return $this->handlers[$targetType] ?? null;
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function assertAllowed(string $targetType): void
    {
        if (!in_array($targetType, self::ALLOWED_TYPES, true)) {
            // 注意用花括号包住插值：全角括号属于 PHP 标识符字符，不加会吞掉后面的文字当变量名
            throw new InvalidArgumentException("不支持的载体类型：{$targetType}（只允许 " . implode('/', self::ALLOWED_TYPES) . '）');
        }
    }
}
