<?php

declare(strict_types=1);

namespace app\command;

use app\Modules\Can\Model\Sea;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * 情绪之海种子命令（幂等可重复，只插入不覆盖）。
 *
 * 用途：新部署初始化板块。仓库没有正式海文案与固定 ID（运营配置数据，见
 * docs/specs/04-can.md），默认文件是带开发标识的本地样例；生产把核准的运营配置
 * 另存为同结构 PHP 文件后用 --file 导入。
 *
 * 冲突语义（针对「初始化不能覆盖现有海」的约束）：
 * - 行不存在 → 插入；
 * - id 与 slug 均存在且五个字段完全一致 → 跳过（可重复执行）；
 * - id 存在但 slug 或内容不一致、slug 存在但 id 不同 → 视为冲突，整体报错退出，
 *   不插入任何行，也绝不改写现有数据。
 */
#[AsCommand('seas:seed', '初始化情绪之海板块（幂等；与现有 id/slug 冲突时报错且不写入）')]
final class SeasSeedCommand extends Command
{
    private const array FIELDS = ['slug', 'name', 'warning_banner', 'allow_real_only', 'sort_order'];

    protected function configure(): void
    {
        $this->addOption(
            'file',
            null,
            InputOption::VALUE_REQUIRED,
            '种子文件（返回海数组的 PHP 文件），默认为本仓库开发样例',
            base_path('database/seeds/dev_seas.php'),
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = (string) $input->getOption('file');
        if (!is_file($file)) {
            $output->writeln("<error>种子文件不存在：$file</error>");

            return Command::FAILURE;
        }
        $rows = require $file;
        if (!is_array($rows) || $rows === []) {
            $output->writeln('<error>种子文件必须返回非空的海数组</error>');

            return Command::FAILURE;
        }

        $existing = Sea::query()->orderBy('id')->get(['id', ...self::FIELDS]);
        $plan = self::plan($existing, $rows);

        foreach ($plan['conflicts'] as $conflict) {
            $output->writeln("<error>$conflict</error>");
        }
        foreach ($plan['skipped'] as $skipped) {
            $output->writeln("<comment>{$skipped}（与现有配置一致，跳过）</comment>");
        }
        if ($plan['conflicts'] !== []) {
            $output->writeln('<error>存在与现有海的冲突，未插入任何数据；请核对正式配置或更换 id/slug</error>');

            return Command::FAILURE;
        }

        if ($plan['toInsert'] !== []) {
            // 量级为个位数运营配置行，逐行 create 走模型 casts；整体一个事务保证「要么全插入要么全不插」
            /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
            DB::transaction(static function () use ($plan): void {
                foreach ($plan['toInsert'] as $row) {
                    Sea::query()->create($row);
                }
            });
            foreach ($plan['toInsert'] as $row) {
                $output->writeln("<info>已插入海 {$row['id']} {$row['slug']} {$row['name']}</info>");
            }
        }

        if ($plan['toInsert'] === [] && $plan['skipped'] !== []) {
            $output->writeln('<info>全部板块已存在且一致，无需变更</info>');
        }
        $output->writeln('<comment>池为空属正常：发布后自动投影；整池丢失用 can:rebuild-pool 从 PG 重建</comment>');

        return Command::SUCCESS;
    }

    /**
     * 纯函数，便于单元测试：对照现有海规划本轮动作。
     *
     * @param Collection<int, Sea> $existing 现有 seas 行（含 id 与全部种子字段）
     * @param array<int, array<string, mixed>> $rows 种子行
     * @return array{toInsert: list<array<string, mixed>>, skipped: list<string>, conflicts: list<string>}
     */
    public static function plan(Collection $existing, array $rows): array
    {
        $byId = $existing->keyBy('id');
        $bySlug = $existing->keyBy('slug');

        $toInsert = [];
        $skipped = [];
        $conflicts = [];

        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            $slug = $row['slug'] ?? null;
            $label = "海 " . ($id ?? '?') . "($slug)";

            if (!is_int($id) || $id < 1 || $id > 32767 || !is_string($slug) || $slug === '') {
                $conflicts[] = "$label 的 id/slug 非法（id 须为 SMALLINT 正整数，slug 须非空）";
                continue;
            }

            // 先归一化再做比较与插入：两侧用同一份数据，缺省字段的默认值在两次运行间稳定
            // （否则「首次按默认值插入、二次按原始缺失值比较」会假报冲突）
            $normalized = self::normalize($row);
            $existingById = $byId->get($id);
            $existingBySlug = $bySlug->get($slug);

            if ($existingById === null && $existingBySlug === null) {
                $toInsert[] = $normalized;
                continue;
            }
            if ($existingById !== null && $existingBySlug !== null) {
                if (self::sameRow($existingById, $normalized)) {
                    $skipped[] = "$label";
                    continue;
                }
                $conflicts[] = "$label 与现有海字段不一致（同一 id/slug 已存在且内容不同），不覆盖";
                continue;
            }
            // id 与 slug 各自命中不同的现有海，或只有一侧存在：一律冲突
            $conflicts[] = "$label 与现有海的 id/slug 对应关系冲突，不覆盖";
        }

        return ['toInsert' => $toInsert, 'skipped' => $skipped, 'conflicts' => $conflicts];
    }

    /** 与既有行逐字段比较（bool 归一，banner null 等价）。$row 必须已经 normalize */
    private static function sameRow(Sea $existing, array $row): bool
    {
        foreach (self::FIELDS as $field) {
            $left = $existing->{$field};
            $right = $row[$field] ?? null;
            if (is_bool($left) || is_bool($right)) {
                if ((bool) $left !== (bool) $right) {
                    return false;
                }
                continue;
            }
            if ($left !== $right) {
                return false;
            }
        }

        return true;
    }

    /** 补齐默认值并裁剪为白名单字段 */
    private static function normalize(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'slug' => (string) $row['slug'],
            'name' => (string) ($row['name'] ?? ''),
            'warning_banner' => $row['warning_banner'] ?? null,
            'allow_real_only' => (bool) ($row['allow_real_only'] ?? false),
            'sort_order' => (int) ($row['sort_order'] ?? 0),
        ];
    }
}
