<?php

namespace App\Apps\CmsproOpencode\Services;

use RuntimeException;

/**
 * OpenCode API 调用异常
 *
 * 携带 HTTP 状态码与响应体，便于上层分级处理
 */
class OpencodeApiException extends RuntimeException
{
    /**
     * 是否为网络连接异常（ConnectException 包装）
     *
     * 用于区分"连接失败/DNS解析失败/超时"与"上游返回错误"，
     * 连接异常应触发自动重试（切换账号重连），而非直接报错。
     */
    protected bool $connectionError = false;

    /**
     * 是否为本地总超时（CURLOPT_TIMEOUT）到期
     *
     * 与连接错误区分：连接错误说明出口/链路有问题，可归因到代理并触发
     * 故障计数；超时截断是上游生成太慢，不应把出口判为故障代理，
     * 但必须让客户端感知"内容被截断"，而不是当作一次完整回复。
     */
    protected bool $timeout = false;

    public function __construct(
        string $message,
        public readonly int $statusCode = 0,
        public readonly ?string $responseBody = null,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $statusCode, $previous);
    }

    /**
     * 标记为网络连接异常
     */
    public function markAsConnectionError(): self
    {
        $this->connectionError = true;
        return $this;
    }

    /**
     * 是否为网络连接异常（可重试切换账号）
     */
    public function isConnectionError(): bool
    {
        return $this->connectionError;
    }

    /**
     * 标记为本地总超时（请求超时截断）
     */
    public function markAsTimeout(): self
    {
        $this->timeout = true;
        return $this;
    }

    /**
     * 是否为本地总超时导致的截断
     */
    public function isTimeout(): bool
    {
        return $this->timeout;
    }

    /**
     * 是否为额度耗尽错误（需要切换账号）
     */
    public function isQuotaExhausted(): bool
    {
        if (!in_array($this->statusCode, [403, 429], true)) {
            return false;
        }
        $body = strtolower($this->responseBody ?? '');
        $keywords = ['quota', 'exhausted', 'limit', 'insufficient', 'usage limit', 'rate limit', 'credit'];
        foreach ($keywords as $keyword) {
            if (str_contains($body, $keyword)) {
                return true;
            }
        }
        // 403 且包含 "only available via" 也是额度/权限限制
        if ($this->statusCode === 403 && str_contains($body, 'only available via')) {
            return true;
        }
        return false;
    }

    /**
     * 是否为认证错误（HTTP 401）
     *
     * 仅当上游明确返回 401 状态码时才判定为认证失败，触发账号禁用。
     * 注意：invalid_grant 不再视为认证失败 —— OpenCode API 在限流、服务端
     * 抖动等临时性错误时也可能返回 invalid_grant，但 refreshToken 实际
     * 并未失效，误禁用会导致可用账号被下线。
     */
    public function isAuthError(): bool
    {
        return $this->statusCode === 401;
    }

    /**
     * 是否为 refreshToken 失效错误（invalid_grant）
     *
     * OpenCode 的 token 刷新接口在 refreshToken 已失效/被轮换时返回 HTTP 400
     * 且响应体包含 invalid_grant。与 401 认证错误不同，此类错误表明账号的
     * refreshToken 已彻底失效，需将账号置为"登录失效"状态等待重新授权，
     * 而不是简单禁用（方便后台区分展示并提供"重新授权"入口）。
     */
    public function isInvalidGrant(): bool
    {
        if ($this->statusCode !== 400) {
            return false;
        }
        return str_contains(strtolower($this->responseBody ?? ''), 'invalid_grant');
    }

    /**
     * 是否为可重试的服务端错误
     */
    public function isServerError(): bool
    {
        return $this->statusCode >= 500;
    }

    /**
     * 是否为可重试错误（连接异常 / 服务端错误 / 认证失败 / 额度耗尽）
     */
    public function isRetryable(): bool
    {
        return $this->connectionError || $this->isServerError() || $this->isAuthError() || $this->isQuotaExhausted();
    }
}