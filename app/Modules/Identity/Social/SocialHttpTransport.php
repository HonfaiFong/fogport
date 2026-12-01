<?php

namespace app\Modules\Identity\Social;

use app\exception\BusinessException;

/**
 * 上游 HTTP 传输：GET 一个固定地址并返回解码后的 JSON 对象。
 *
 * 抽成接口是为了让 Provider 的参数组装与响应解析可以在不联网的情况下被测试；
 * 生产实现见 WorkermanHttpTransport。
 */
interface SocialHttpTransport
{

    /**
     * @param string $url 由 Provider 给出的固定 https 地址
     * @param array $query 以 UTF-8 查询参数编码，可能含 AppSecret / access_token，不得出现在日志里
     * @return array JSON 对象
     * @throws BusinessException 非 2xx、非 JSON 对象、超时或 TLS 校验失败（SOCIAL_UPSTREAM_ERROR）
     */
    public function getJson(string $url, array $query): array;
}
