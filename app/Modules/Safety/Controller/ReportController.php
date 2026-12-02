<?php

namespace app\Modules\Safety\Controller;

use app\Modules\Safety\Service\ReportService;
use app\support\ApiResponse;
use JsonException;
use app\support\Http\Validator;
use support\Request;
use support\Response;

/**
 * 举报：需要登录态，report 场景按用户限流。
 * 响应只返回 {id, target_type, target_id, status}，不暴露累计权重。
 */
final class ReportController
{
    private const array TARGET_TYPE = ['required', 'string', 'in:CAN,COMMENT,CONVERSATION'];

    private const array TARGET_ID = ['required', 'string', 'uuid36'];

    private const array REASON = ['required', 'string', 'in:YP,HARASSMENT,AD,PORN'];

    public function __construct(private readonly ReportService $reports)
    {
    }

    /**
     * POST /v1/reports
     *
     * @throws JsonException
     */
    public function store(Request $request): Response
    {
        $data = Validator::validateJson($request, [
            'target_type' => self::TARGET_TYPE,
            'target_id' => self::TARGET_ID,
            'reason' => self::REASON,
        ]);

        $report = $this->reports->submit($request->requireIdentity()['user_id'], $data['target_type'], $data['target_id'], $data['reason']);

        return ApiResponse::ok($request, $report, 201);
    }
}
