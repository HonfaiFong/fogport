<?php

declare(strict_types=1);

namespace app\Modules\Safety\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;

/**
 * 敏感词初筛：归一化 + 内存 DFA 字典树。
 *
 * 归一化：去除零宽字符 → 兼容归一化（有 Normalizer 扩展用 FORM_KC，否则纯 PHP 降级表处理
 * 全半角 FF01–FF5E 与全角空格）→ mb_strtolower。因此 "赌\u{200B}博"、"ＧＵＮ" 与 "gun" 等价。
 * 匹配：字典树构建一次进程内复用；途中跳过词间常见空白与标点干扰符（"赌。博" 同样命中）。
 * 命中统一 400 CONTENT_BLOCKED，文案固定，绝不回显命中词或位置。
 *
 * 本类无状态（词表来自装配期配置），进程内单例复用。
 */
final class SensitiveWordFilter
{
    /** 词间干扰符：常见中英文空白与标点。匹配途中可被跳过，词表内的空白字符不在此列 */
    private const string NOISE = '/[\p{Z}\p{P}\p{S}]/u';

    /** 零宽与方向控制字符（UTF-8 码点级删除） */
    private const string ZERO_WIDTH = '/[\x{200B}-\x{200F}\x{2060}-\x{206F}\x{FEFF}]/u';

    /** @var array 根节点：['c' => [char => node], 'e' => bool] */
    private array $root = [];

    public function __construct(array $words)
    {
        foreach ($words as $word) {
            if (!is_string($word) || $word === '') {
                continue;
            }
            // 先归一化再入树：纯零宽词归一化后为空串，入树会把根节点标记为词尾，
            // 导致任何文本（包括空文本）都命中——必须在入口剔除
            $normalized = self::normalize($word);
            if ($normalized !== '') {
                $this->addWord($normalized);
            }
        }
    }

    /** 组合根入口：config('safety.sensitive_words') 整体覆盖默认词表 */
    public static function fromConfig(mixed $words): self
    {
        return new self(is_array($words) ? $words : []);
    }

    /** 文本是否命中敏感词（已归一化后匹配） */
    public function containsSensitiveWord(string $text): bool
    {
        $chars = mb_str_split(self::normalize($text), 1, 'UTF-8');
        $count = count($chars);

        for ($start = 0; $start < $count; $start++) {
            $node = $this->root;
            $matched = false;
            for ($i = $start; $i < $count; $i++) {
                $char = $chars[$i];
                if (!isset($node['c'][$char])) {
                    // 已匹配前缀时跳过词间干扰符继续尝试；起点处的干扰符直接放弃
                    if ($matched && preg_match(self::NOISE, $char) === 1) {
                        continue;
                    }
                    break;
                }
                $node = $node['c'][$char];
                $matched = true;
                if (!empty($node['e'])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 发言入口在落库前调用；命中抛 400 CONTENT_BLOCKED */
    public function assertTextSafe(string $text): void
    {
        if ($this->containsSensitiveWord($text)) {
            throw new BusinessException(ErrorCode::CONTENT_BLOCKED, '内容包含违规词汇，请修改后重试', 400);
        }
    }

    private function addWord(string $word): void
    {
        $chars = mb_str_split($word, 1, 'UTF-8');
        $node = &$this->root;
        foreach ($chars as $char) {
            if (!isset($node['c'][$char])) {
                $node['c'][$char] = [];
            }
            $node = &$node['c'][$char];
        }
        $node['e'] = true;
        unset($node);
    }

    /**
     * 归一化：兼容归一化（全半角等）→ 去零宽字符 → 小写。
     * 输入不是合法 UTF-8 时 normalizer_normalize 返回 false，此时按原文继续（后面按字节匹配不误伤）。
     */
    private static function normalize(string $text): string
    {
        // intl 扩展可选：缺失时走纯 PHP 降级表，无需 composer 声明 ext-intl
        /** @noinspection PhpComposerExtensionStubsInspection, PhpFullyQualifiedNameUsageInspection 有降级实现，扩展可选。 */
        if (class_exists(\Normalizer::class)) {
            /** @noinspection PhpFullyQualifiedNameUsageInspection 保持可选扩展引用位于存在性检查内。 */
            $normalized = \Normalizer::normalize($text, \Normalizer::FORM_KC);
            $text = $normalized === false ? $text : $normalized;
        } else {
            $text = self::fallbackNormalize($text);
        }

        $text = preg_replace(self::ZERO_WIDTH, '', $text) ?? $text;

        return mb_strtolower($text, 'UTF-8');
    }

    /** 无 intl 扩展时的降级表：全角 ASCII（FF01–FF5E）与全角空格映射为半角 */
    private static function fallbackNormalize(string $text): string
    {
        return preg_replace_callback('/[\x{FF01}-\x{FF5E}\x{3000}]/u', static function (array $match): string {
            $codepoint = mb_ord($match[0], 'UTF-8');

            return $codepoint === 0x3000 ? ' ' : mb_chr($codepoint - 0xFEE0, 'UTF-8');
        }, $text) ?? $text;
    }
}
