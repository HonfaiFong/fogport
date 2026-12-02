<?php

declare(strict_types=1);

namespace tests\Unit\Safety;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Safety\Service\SensitiveWordFilter;
use PHPUnit\Framework\TestCase;

/**
 * 敏感词初筛：零宽去除、全半角归一化、词间干扰符跳过、出站零泄露。
 * 不联网、不依赖 intl 扩展（两条归一化路径都必须给出相同语义）。
 */
final class SensitiveWordFilterTest extends TestCase
{
    public function testPlainWordAndHiddenByZeroWidthAreBothDetected(): void
    {
        $filter = new SensitiveWordFilter(['赌博', '代开发票']);

        $this->assertTrue($filter->containsSensitiveWord('他在赌博'));
        // 零宽字符拆词与词间标点干扰都被跳过
        $this->assertTrue($filter->containsSensitiveWord("他在赌\u{200B}博"));
        $this->assertTrue($filter->containsSensitiveWord('他在赌。博！'));
        $this->assertTrue($filter->containsSensitiveWord('办证 代 开 发 票 请联系'));
        $this->assertFalse($filter->containsSensitiveWord('今天天气不错，适合散步'));
        $this->assertFalse($filter->containsSensitiveWord('赌了再博是两个字面'));
    }

    public function testFullWidthAsciiIsNormalizedToLowerCase(): void
    {
        $filter = new SensitiveWordFilter(['gun']);

        // 全角 ＧＵＮ 经归一化后与 gun 等价（NFKC 与降级表两条路径语义一致）
        $this->assertTrue($filter->containsSensitiveWord('ＧＵＮ'));
        $this->assertTrue($filter->containsSensitiveWord('Gun'));
        $this->assertTrue($filter->containsSensitiveWord('Ｇｕｎ'));
    }

    public function testMatchingIsCaseAndNoiseInsensitiveAcrossStartPositions(): void
    {
        $filter = new SensitiveWordFilter(['博彩']);

        $this->assertTrue($filter->containsSensitiveWord('网络博彩平台'));
        $this->assertTrue($filter->containsSensitiveWord('网络、博——彩，平台'));
        $this->assertFalse($filter->containsSensitiveWord('博士采了我的花'));
    }

    /** 纯零宽词归一化后为空串：入树会污染根节点词尾标记，让任何文本都命中 */
    public function testPureZeroWidthWordDoesNotPoisonTheTrie(): void
    {
        $filter = new SensitiveWordFilter(["\u{200B}\u{FEFF}\u{200D}", '赌博']);

        $this->assertFalse($filter->containsSensitiveWord('完全干净的内容'), '空词不得让所有文本命中');
        $this->assertFalse($filter->containsSensitiveWord(''));
        $this->assertTrue($filter->containsSensitiveWord('含赌博内容'), '其余正常词不受空词影响');
        $this->assertTrue($filter->containsSensitiveWord("赌\u{200B}博"));
    }

    public function testEmptyWordListNeverBlocks(): void
    {
        $filter = new SensitiveWordFilter([]);

        $this->assertFalse($filter->containsSensitiveWord('赌博'));
        $filter->assertTextSafe('赌博');
        $this->addToAssertionCount(1);
    }

    public function testAssertTextSafeThrowsFixedMessageWithoutEchoingTheWord(): void
    {
        $filter = new SensitiveWordFilter(['违禁词示例']);

        try {
            $filter->assertTextSafe('这段话里有违禁词示例');
            $this->fail('命中敏感词必须抛出 BusinessException');
        } catch (BusinessException $e) {
            $this->assertSame(ErrorCode::CONTENT_BLOCKED, $e->getCode());
            $this->assertSame(400, $e->getHttpStatus());
            $this->assertSame('内容包含违规词汇，请修改后重试', $e->getMessage());
            $this->assertStringNotContainsString('违禁词示例', $e->getMessage(), '出站文案绝不回显命中词');
        }
    }

    public function testNonUtf8BytesDoNotCrashTheFilter(): void
    {
        $filter = new SensitiveWordFilter(['赌博']);

        // 非法 UTF-8 字节序列：mb_strsplit 以替换字符继续，不得抛异常；坏字节后的合法敏感词仍然命中
        $this->assertTrue($filter->containsSensitiveWord("坏字节\xff\xfe赌博"));
        $this->assertTrue($filter->containsSensitiveWord("\xff赌博\xfe"));
    }
}
