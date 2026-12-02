<?php

declare(strict_types=1);

namespace tests\Unit\Safety;

use app\Modules\Safety\Model\UserBlock;
use app\Modules\Safety\Presenter\BlockPresenter;
use PHPUnit\Framework\TestCase;

/**
 * 拉黑列表出站白名单：只输出载体类型、脱敏标签与时间。
 * 严禁输出 blocker_user_id / blocked_user_id / source_context 原文或对方昵称（防反推身份）。
 */
final class BlockPresenterTest extends TestCase
{
    public function testRenderExposesOnlyWhitelistedFields(): void
    {
        $block = (new UserBlock())->forceFill([
            'id' => '019a0000-0000-7000-8000-00000000b101',
            'blocker_user_id' => '019a0000-0000-7000-8000-000000000001',
            'blocked_user_id' => '019a0000-0000-7000-8000-000000000002',
            'source_context' => ['source_type' => 'CAN', 'display_label' => '测试CAN载体'],
            'created_at' => '2026-12-02T00:00:00+00:00',
        ]);

        $view = BlockPresenter::render($block);

        $this->assertSame(['id', 'source_type', 'display_label', 'created_at'], array_keys($view));
        $this->assertSame('019a0000-0000-7000-8000-00000000b101', $view['id']);
        $this->assertSame('CAN', $view['source_type']);
        $this->assertSame('测试CAN载体', $view['display_label']);
        $this->assertSame('2026-12-02T00:00:00+00:00', $view['created_at']);

        $encoded = json_encode($view, JSON_UNESCAPED_UNICODE);
        $this->assertIsString($encoded);
        foreach (['blocker_user_id', 'blocked_user_id', '019a0000-0000-7000-8000-000000000001', '019a0000-0000-7000-8000-000000000002'] as $secret) {
            $this->assertStringNotContainsString($secret, $encoded, "出站视图不得携带 $secret");
        }
    }

    public function testMissingContextRendersEmptyStringsInsteadOfLeaking(): void
    {
        $block = (new UserBlock())->forceFill([
            'id' => '019a0000-0000-7000-8000-00000000b102',
            'source_context' => null,
            'created_at' => '2026-12-02T00:00:00+00:00',
        ]);

        $view = BlockPresenter::render($block);

        $this->assertSame('', $view['source_type']);
        $this->assertSame('', $view['display_label']);
    }
}
