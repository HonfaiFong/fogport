<?php

declare(strict_types=1);

namespace tests\Unit\Command;

use app\command\SeasSeedCommand;
use app\Modules\Can\Model\Sea;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\TestCase;

/**
 * 情绪之海种子的冲突规划矩阵：新增 / 幂等跳过 / 内容漂移冲突 / id-slug 交叉冲突。
 */
final class SeasSeedPlanTest extends TestCase
{
    private function existing(int $id, string $slug, string $name = '现有海'): Sea
    {
        $sea = new Sea();
        $sea->id = $id;
        $sea->slug = $slug;
        $sea->name = $name;
        $sea->warning_banner = null;
        $sea->allow_real_only = false;
        $sea->sort_order = 10;

        return $sea;
    }

    private function row(int $id, string $slug, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'slug' => $slug,
            'name' => '现有海',
            'warning_banner' => null,
            'allow_real_only' => false,
            'sort_order' => 10,
        ], $overrides);
    }

    public function testUnknownRowsArePlannedForInsert(): void
    {
        $plan = SeasSeedCommand::plan(new Collection(), [
            $this->row(9001, 'dev-a'),
            $this->row(9002, 'dev-b', ['sort_order' => 20]),
        ]);

        self::assertCount(2, $plan['toInsert']);
        self::assertSame([], $plan['skipped']);
        self::assertSame([], $plan['conflicts']);
        self::assertSame(9002, $plan['toInsert'][1]['id']);
        self::assertSame(20, $plan['toInsert'][1]['sort_order']);
    }

    public function testIdenticalRowsAreSkippedForRepeatability(): void
    {
        $plan = SeasSeedCommand::plan(
            new Collection([$this->existing(9001, 'dev-a')]),
            [$this->row(9001, 'dev-a')],
        );

        self::assertSame([], $plan['toInsert']);
        self::assertStringContainsString('9001', $plan['skipped'][0] ?? '');
        self::assertSame([], $plan['conflicts']);
    }

    public function testContentDriftOnSameIdIsAConflictWithoutOverwrite(): void
    {
        $plan = SeasSeedCommand::plan(
            new Collection([$this->existing(9001, 'dev-a')]),
            [$this->row(9001, 'dev-a', ['name' => '改名后的海'])],
        );

        self::assertSame([], $plan['toInsert']);
        self::assertSame([], $plan['skipped']);
        self::assertCount(1, $plan['conflicts']);
        self::assertStringContainsString('不覆盖', $plan['conflicts'][0]);
    }

    public function testSlugBoundToAnotherIdIsAConflict(): void
    {
        $plan = SeasSeedCommand::plan(
            new Collection([$this->existing(9001, 'dev-a')]),
            [$this->row(9002, 'dev-a')],
        );

        self::assertSame([], $plan['toInsert']);
        self::assertCount(1, $plan['conflicts']);
        self::assertStringContainsString('id/slug 对应关系冲突', $plan['conflicts'][0]);
    }

    public function testIdBoundToAnotherSlugIsAConflict(): void
    {
        $plan = SeasSeedCommand::plan(
            new Collection([$this->existing(9001, 'dev-a')]),
            [$this->row(9001, 'dev-renamed')],
        );

        self::assertCount(1, $plan['conflicts']);
        self::assertStringContainsString('不覆盖', $plan['conflicts'][0]);
    }

    public function testInvalidIdsAreRejected(): void
    {
        $plan = SeasSeedCommand::plan(new Collection(), [
            ['id' => '9001', 'slug' => 'dev-a', 'name' => 'x'],
            ['id' => 0, 'slug' => 'dev-b', 'name' => 'x'],
            ['id' => 32768, 'slug' => 'dev-c', 'name' => 'x'],
            ['id' => 9004, 'slug' => '', 'name' => 'x'],
        ]);

        self::assertSame([], $plan['toInsert']);
        self::assertCount(4, $plan['conflicts']);
    }

    public function testBooleanBannerDriftCountsAsConflictButEqualBooleansSkip(): void
    {
        $plan = SeasSeedCommand::plan(
            new Collection([$this->existing(9001, 'dev-a')]),
            [$this->row(9001, 'dev-a', ['allow_real_only' => true])],
        );

        self::assertCount(1, $plan['conflicts']);
    }

    /** 缺省字段先归一化再比较：首次按默认值插入后，同一配置二次运行必须跳过而不是假报冲突 */
    public function testOmittedFieldsNormalizeBeforeComparisonSoRepeatRunsSkip(): void
    {
        // 省略 name / warning_banner / allow_real_only / sort_order：首次规划为按默认值插入
        $first = SeasSeedCommand::plan(new Collection(), [['id' => 9001, 'slug' => 'dev-a']]);
        self::assertSame([], $first['conflicts']);
        self::assertSame([
            'id' => 9001,
            'slug' => 'dev-a',
            'name' => '',
            'warning_banner' => null,
            'allow_real_only' => false,
            'sort_order' => 0,
        ], $first['toInsert'][0], '缺省字段按默认值归一化后写入');

        // 既有行正是首次写入的归一化结果：同一配置二次运行必须跳过（可重复）
        $existing = $this->existing(9001, 'dev-a', '');
        $existing->sort_order = 0;
        $second = SeasSeedCommand::plan(new Collection([$existing]), [['id' => 9001, 'slug' => 'dev-a']]);
        self::assertSame([], $second['conflicts'], '同一配置不得因缺省字段假报冲突');
        self::assertSame([], $second['toInsert']);
        self::assertCount(1, $second['skipped']);
    }
}
