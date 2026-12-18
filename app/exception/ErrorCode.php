<?php

namespace app\exception;

/**
 * 统一业务错误码。
 *
 * 约定：0 表示成功；错误码按模块分段，便于定位与前端分流。
 * 段位划分：1xxxx 通用 / 2xxxx Identity / 3xxxx Safety / 4xxxx Can / 5xxxx Chat / 6xxxx Notification
 */
final class ErrorCode
{
    public const int SUCCESS = 0;

    // ===== 通用 1xxxx =====
    public const int INVALID_PARAM = 10001;
    public const int UNAUTHORIZED = 10002;
    public const int FORBIDDEN = 10003;
    public const int NOT_FOUND = 10004;
    public const int RATE_LIMITED = 10005;
    public const int INTERNAL_ERROR = 10006;

    // ===== Identity 2xxxx =====
    // 20001 / 20002 原为短信验证码错误，手机号登录已下线，编号保留不复用
    public const int TOKEN_EXPIRED = 20003;
    public const int TOKEN_REVOKED = 20004;
    public const int ACCOUNT_BANNED = 20005;
    public const int PERSONA_NOT_FOUND = 20006;
    public const int PERSONA_LIMIT_EXCEEDED = 20007;
    public const int SOCIAL_CHALLENGE_INVALID = 20008;
    public const int SOCIAL_TICKET_INVALID = 20009;
    public const int SOCIAL_PROVIDER_UNAVAILABLE = 20010;
    public const int SOCIAL_UPSTREAM_ERROR = 20011;
    public const int SOCIAL_IDENTITY_CONFLICT = 20012;
    public const int TERMS_VERSION_MISMATCH = 20013;
    public const int SOCIAL_CREDENTIAL_REJECTED = 20014;

    // ===== Safety 3xxxx =====
    public const int CONTENT_BLOCKED = 30001;
    public const int ALREADY_BLOCKED = 30002;
    public const int CANNOT_BLOCK_SELF = 30003;
    public const int REPORT_DUPLICATED = 30004;

    // ===== Can 4xxxx =====
    public const int CAN_NOT_FOUND = 40001;
    public const int CAN_DELETED = 40002;
    public const int COMMENT_NOT_ALLOWED = 40003;
    public const int MEDIA_TYPE_INVALID = 40004;
    public const int MEDIA_SIZE_EXCEEDED = 40005;
    /** 同罐已有发言身份，再次发言的模式 / 分身与首条不一致（409） */
    public const int CAN_IDENTITY_LOCKED = 40006;
    /** 引用目标（同罐评论）不存在或对当前用户不可见（404） */
    public const int COMMENT_NOT_FOUND = 40007;

    // ===== Chat 5xxxx =====
    public const int CONVERSATION_NOT_FOUND = 50001;
    public const int CONVERSATION_CLOSED = 50002;
    public const int SEQ_CONFLICT = 50003;
    // 50004 原为建连票据错误，编号保留。
    public const int FLASH_QUEUE_EMPTY = 50005;
    /** 重复建聊时所选初始身份与会话既有成员身份不一致（409） */
    public const int CONVERSATION_IDENTITY_LOCKED = 50006;
    /** 消息不可撤回：非本人消息、类型不属于 TEXT / IMAGE（409） */
    public const int MESSAGE_RECALL_NOT_ALLOWED = 50007;
    /** 消息已超过服务端创建时间起的撤回窗口（409） */
    public const int MESSAGE_RECALL_EXPIRED = 50008;
    /** 撤回写开关关闭（chat.recall_enabled=false）：拒绝新撤回，本人已撤回重试幂等不受影响（409） */
    public const int MESSAGE_RECALL_DISABLED = 50009;

    // ===== Notification 6xxxx =====
    public const int MEDIA_UNAVAILABLE = 51001;

    public const int PUSH_TOKEN_INVALID = 60001;
}