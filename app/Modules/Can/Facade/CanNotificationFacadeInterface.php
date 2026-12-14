<?php

declare(strict_types=1);

namespace app\Modules\Can\Facade;

/** Can 对 Notification 提供的只读批量门面：校验收件人可见的通知跳转目标。 */
interface CanNotificationFacadeInterface
{
    /**
     * 批量裁决当前收件人可见的通知跳转目标（零 N+1）。
     *
     * 校验罐头可见性、评论同罐且正常、引用归属与有效性、相关作者及共鸣者双向拉黑；
     * 不可见或已失效条目对应值为 null，保留输入键。
     *
     * @param string $viewerId 通知收件人 UUID
     * @param array<string, CanNotificationQuery> $queries 以通知 ID 为键的查询集合
     * @return array<string, CanNotificationTarget|null>
     */
    public function resolveNotificationTargetsBatch(string $viewerId, array $queries): array;
}
