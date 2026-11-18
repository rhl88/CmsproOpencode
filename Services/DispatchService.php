<?php

namespace App\Apps\CmsproOpencode\Services;

use App\Apps\CmsproOpencode\Models\Account;
use App\Http\Responses\ApiResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Go 透传决策服务（AI 通用透传处理器 CmsPro 侧对接层）
 *
 * 职责：
 * - dispatch：本机 Go 透传处理器收到客户端请求后调用本接口完成决策——
 *   鉴权、选号、出口分配、入场券注入，返回上游地址/凭证/伪装头/出口代理/流控策略
 * - logCallback：Go 流转发结束后回调本接口，落调用日志并按结果维护账号/出口状态
 *
 * 继承 ProxyService 以复用 PHP 通道的既有编排逻辑：
 * selectAccountAndExit（选号+出口一体化分配）、releaseInFlight（撤在途占位）、
 * handleExitFailure（出口故障处理）、formatProxyIp（出口端点格式化）
 *
 * 与 PHP 通道的关系：决策/日志逻辑同源，仅 SSE 转发由 Go 承接
 * （goroutine 流式转发，不占用 php-cgi worker，解决长流填满进程池问题）
 */
class DispatchService extends ProxyService
{
    /**
     * dispatch 租约缓存 key 前缀与 TTL
     *
     * 租约在 log-callback 时被 pull 消费（原子，天然防重放/防重复回调）；
     * Go 崩溃未回调时租约自动过期，防止出口槽被永久占用
     */
    protected const CACHE_PREFIX = 'opencode:dispatch:';
    protected const CACHE_TTL = 900; // 15 分钟

    protected ModelService $modelService;

    public function __construct(
        OpencodeApiClient $client,
        AccountService $accountService,
        LogService $logService,
        ProxyIpPoolService $proxyPool,
        ModelService $modelService
    ) {
        parent::__construct($client, $accountService, $logService, $proxyPool);
        $this->modelService = $modelService;
    }

    /**
     * 决策：为 Go 透传请求分配账号与出口
     *
     * @param string $rawBody Go 决策请求原始 body（JSON）：保留原始字节供
     *                        客户端请求体对象模式保真解码（见下方 body 改写段）
     * @param string $authHeader 客户端原样透传的 Authorization 头（PHP 侧统一鉴权）
     * @param string $path Go 解析出的转发路径（如 api/opencode/v1/chat/completions）
     * @return array ApiResponse 结构（code=0 时 data 含决策结果）
     */
    public function dispatch(string $rawBody, string $authHeader, string $path): array
    {
        // 调度字段（关联模式解码；body 的改写另行对象模式保真处理）
        $payload = json_decode($rawBody, true) ?: [];

        // 1. API 密钥鉴权（客户端凭证原样透传，与 PHP 通道同一密钥、同一开关语义）
        $authError = $this->authenticate($authHeader);
        if ($authError !== null) {
            return $authError;
        }

        // 管理类端点本地短路：models 由 CmsPro 侧直接返回本地启用的模型列表
        // （与 PHP 通道 GET /api/opencode/v1/models 行为一致），不选号、不建租约、不发日志回调
        if ($this->isModelsPath($path)) {
            return ApiResponse::success([
                'local_response' => [
                    'status' => 200,
                    'body'   => [
                        'object' => 'list',
                        'data'   => $this->modelService->getModelListForOpenAi(),
                    ],
                ],
            ]);
        }

        // 2. 解析决策参数
        $clientModel = (string) ($payload['model'] ?? '');
        $model = $clientModel !== ''
            ? $clientModel
            : config('apps.cmspro.opencode.default_model', 'glm-5.3-flash-free');
        $triedAccountIds = array_map('intval', (array) ($payload['tried_account_ids'] ?? []));
        $clientIp = (string) ($payload['client_ip'] ?? '');

        // 模型别名解析（与 PHP 通道 ProxyController 行为对齐）：
        // 客户端可传别名（如 glm-flash-loc），须映射为上游真实 model_id，
        // 否则上游可能 400 invalid model
        $model = $this->modelService->resolveModelWithCapability($model)['model_id'];

        // 客户端原始请求体改写（Go 决策请求随 body 上送原始请求体）：
        // 解析后的真实 model_id 回写 body，并按需注入入场券（tools 补 read + 强制 stream），
        // 改写结果经 body_override 下发，Go 整体替换原始请求体转发上游；
        // body 缺失或非 JSON 对象时跳过改写。
        // 对象模式（stdClass）解码保真嵌套空对象——关联数组模式会把
        // tools[].function.parameters:{} 等空对象变形为空数组，严格上游
        // （JSON Schema 校验）直接 400
        $bodyOverride = null;
        $decoded = json_decode($rawBody);
        $bodyObj = is_object($decoded) ? ($decoded->body ?? null) : null;
        if ($bodyObj instanceof \stdClass) {
            $bodyObj->model = $model;
            $bodyOverride = $this->client->injectTicketBody($bodyObj);
        }

        // 幽灵 tool_call 过滤名单：仅当本次实际注入入场券时下发（上游可能回吐
        // 对应的 read 工具调用，须由 Go 按名剔除）；未改写时下发空数组语义
        // （不下发字段），保持 Go 侧原行为零开销
        $stripNames = $bodyOverride !== null ? $this->client->ticketToolNames() : [];

        // 3. 选号 + 出口一体化分配（复用 PHP 通道逻辑，含故障转移排除）
        $selection = $this->selectAccountAndExit($triedAccountIds, $model);
        $account = $selection['account'];
        $proxyConfig = $selection['proxy'] ?? null;
        if (!$account) {
            if ($selection['conflict']) {
                Log::warning('[Opencode][Go通道] 所有出口（代理+本地）均已占用，返回 429');
                return ApiResponse::error(429, '请求并发已满（所有出口：代理 IP + 本地直连 均已占用），请稍后重试');
            }
            $msg = empty($triedAccountIds)
                ? '无可用 OpenCode 账号，请先在后台添加账号'
                : '所有 OpenCode 账号对此模型均不可用（额度耗尽、认证失败或请求间隔未到），请检查账号状态或更换模型';
            return ApiResponse::error(503, $msg);
        }

        // 4. 获取有效凭证（OpenCode 为长期有效静态 API Key，直接取用）
        try {
            $token = $this->accountService->getValidAccessToken($account);
        } catch (OpencodeApiException $e) {
            // 凭证不可用：撤在途占位后返回错误（Go 以错误 chunk 透出客户端）
            $this->releaseInFlight($account);
            return ApiResponse::error(502, $e->getMessage());
        }

        // 5. 生成 dispatch 租约（缓存出口原始形态，回调时用于账号/出口维护）
        $dispatchId = 'dp-' . bin2hex(random_bytes(16));
        Cache::put(self::CACHE_PREFIX . $dispatchId, [
            'account_id' => $account->id,
            'model'      => $model,
            'stream'     => (int) ($payload['stream'] ?? 0),
            'client_ip'  => $clientIp,
            'proxy'      => $proxyConfig, // 出口原始形态（数组/LOCAL_SLOT/null）
            'start_time' => microtime(true),
        ], self::CACHE_TTL);

        Log::info('[Opencode][Go通道] 决策完成', [
            'dispatch_id' => $dispatchId,
            'account_id'  => $account->id,
            'model'       => $model,
            'proxy_ip'    => $this->formatProxyIp($proxyConfig),
        ]);

        $data = [
            'dispatch_id'  => $dispatchId,
            'upstream_url' => $this->buildUpstreamUrl($path),
            // 凭证 + 客户端请求头（与 PHP 通道 buildHeaders 同源）：
            // 上游按 CLI 特征校验免费层准入，故必须携带 UA 前缀与会话 ID 形状正确的头部，
            // 缺失或形状不符会被上游拒绝（如 400 MissingSessionID / 403 FreeTierError）
            'auth_header'  => 'Bearer ' . $token,
            'auth_extra'   => (object) $this->client->productHeaders(),
            'proxy'        => $this->toRelayProxy($proxyConfig),
            'account_id'   => $account->id,
            'proxy_ip'     => $this->formatProxyIp($proxyConfig),
            'retry_policy' => $this->buildRetryPolicy(),
        ];
        // 改写后的请求体仅在实际改写时下发（不下发 null——Go 侧 RawMessage
        // 收到 "null" 字面量会误判非空并转发坏 body）
        if ($bodyOverride !== null) {
            $data['body_override'] = $bodyOverride;
        }
        // 幽灵工具名过滤名单仅非空时下发（缺省即 Go 原行为：不做任何过滤）
        if (!empty($stripNames)) {
            $data['strip_tool_names'] = $stripNames;
        }

        return ApiResponse::success($data);
    }

    /**
     * 日志回调：Go 流结束后落日志并维护账号/出口状态
     *
     * @param array $payload 请求体：dispatch_id/status/error_kind/stream/model/
     *                       account_id/proxy_ip/prompt_tokens/completion_tokens/
     *                       total_tokens/error_message
     * @return array ApiResponse 结构
     */
    public function logCallback(array $payload): array
    {
        $dispatchId = (string) ($payload['dispatch_id'] ?? '');
        if ($dispatchId === '') {
            return ApiResponse::error(400, '缺少 dispatch_id');
        }

        // pull 原子消费租约：重复回调/伪造 dispatch_id 均无法命中
        $record = Cache::pull(self::CACHE_PREFIX . $dispatchId);
        if ($record === null) {
            return ApiResponse::error(404, 'dispatch 记录不存在或已过期');
        }

        $status = (string) ($payload['status'] ?? 'failed');
        $account = Account::find($record['account_id']);
        $proxyConfig = $record['proxy'];
        $errorMsg = (string) ($payload['error_message'] ?? '');
        $errorKind = (string) ($payload['error_kind'] ?? '');

        // 落调用日志（字段与 PHP 通道一致）；
        // status 保留 Go 侧三值语义（success/failed/interrupted），
        // interrupted 为客户端正常断开，落库即区分，避免日志页"假失败"干扰排查
        $this->logService->log([
            'account_id'        => $record['account_id'],
            'model'             => $record['model'],
            'stream'            => $record['stream'],
            'prompt_tokens'     => $payload['prompt_tokens'] ?? null,
            'completion_tokens' => $payload['completion_tokens'] ?? null,
            'total_tokens'      => $payload['total_tokens'] ?? null,
            'duration_ms'       => (int) ((microtime(true) - $record['start_time']) * 1000),
            'status'            => in_array($status, ['success', 'interrupted'], true) ? $status : 'failed',
            'error_message'     => $status === 'success' ? null : ($errorMsg !== '' ? $errorMsg : '流式调用失败'),
            'error_kind'        => $errorKind !== '' ? $errorKind : null,
            'attempt'           => isset($payload['attempt']) ? (int) $payload['attempt'] : null,
            'client_ip'         => $record['client_ip'],
            'proxy_ip'          => $payload['proxy_ip'] ?? $this->formatProxyIp($proxyConfig),
        ]);

        // 按结果维护账号/出口状态（语义对齐 PHP 通道 doStreamChat）
        if ($status === 'success') {
            if ($account) {
                // 记录成功时刻（含"账号+模型"维度，供请求间隔限频门控使用）
                $this->accountService->updateLastUsed($account, (string) $record['model']);
                // 账号级长期绑定：成功续期绑定（保持同一出口 IP）
                $this->proxyPool->touch($account);
            }
            // 成功即清零该出口的失败计数
            $this->proxyPool->recordProxySuccess($proxyConfig);
        } elseif ($status === 'interrupted') {
            // 客户端中断：账号仍有效，保持绑定续期（与 PHP 通道流中断语义一致）
            if ($account) {
                $this->proxyPool->touch($account);
            }
        } else {
            $this->handleRelayFailure($account, $proxyConfig, $errorKind, $errorMsg, (string) $record['model']);
        }

        return ApiResponse::success();
    }

    /**
     * Go 通道失败结果维护：按错误归类映射到账号/出口状态操作
     *
     * 归类（Go 侧 statusErrKind / streamForward 赋值）：
     * - auth：上游 401/403 → 额度关键词命中则标记额度耗尽，否则标记登录失效
     * - rate_limit：上游 429 → 额度关键词命中则标记额度耗尽，否则仅记录（暂时性限流不锁账号）
     * - connect：上游连接失败 → 链路故障，释放出口绑定并累计出口失败计数
     * - timeout / upstream / client：仅记录日志，不维护账号状态
     *   （timeout 为上游生成慢/半开，与 PHP 通道 isTimeout 语义一致不计出口失败）
     */
    protected function handleRelayFailure(?Account $account, array|string|null $proxyConfig,
        string $errorKind, string $errorMsg, string $model): void
    {
        if (!$account) {
            return;
        }

        if (($errorKind === 'auth' || $errorKind === 'rate_limit') && $this->isQuotaMessage($errorMsg)) {
            // 额度耗尽：按"账号+模型"维度标记（内部已释放其占用的出口回池）
            $this->accountService->markExhausted($account, $model, $errorMsg);
            Log::info('[Opencode][Go通道] 账号+模型额度耗尽，已标记', [
                'account_id' => $account->id,
                'model'      => $model,
                'error_kind' => $errorKind,
            ]);
            return;
        }
        if ($errorKind === 'auth') {
            // 明确认证失败：禁用账号（内部已释放其占用的出口回池）
            $this->accountService->markAuthFailed($account, $errorMsg);
            Log::warning('[Opencode][Go通道] 账号认证失败，已禁用', [
                'account_id' => $account->id,
                'error'      => $errorMsg,
            ]);
            return;
        }
        if ($errorKind === 'connect') {
            // 链路故障：释放出口绑定并累计出口失败计数（达阈值自动禁用出口）
            Log::warning('[Opencode][Go通道] 上游连接失败，释放出口绑定', [
                'account_id' => $account->id,
                'error'      => $errorMsg,
            ]);
            $this->handleExitFailure($account, $proxyConfig, $errorMsg);
        }
    }

    /**
     * 额度耗尽消息判定（与 OpencodeApiException::isQuotaExhausted 关键词一致）
     */
    protected function isQuotaMessage(string $message): bool
    {
        $body = strtolower($message);
        foreach (['quota', 'exhausted', 'limit', 'insufficient', 'usage limit', 'rate limit', 'credit'] as $keyword) {
            if (str_contains($body, $keyword)) {
                return true;
            }
        }
        return false;
    }

    /**
     * API 密钥鉴权（Go 透传客户端 Authorization 原样透传至此校验）
     *
     * 未配置 proxy_api_key 时跳过（与 PHP 通道 ProxyController::authenticate 语义一致）
     *
     * @return array|null null=鉴权通过；非 null 为 ApiResponse 错误结构
     */
    protected function authenticate(string $authHeader): ?array
    {
        $proxyApiKey = config('apps.cmspro.opencode.proxy_api_key', '');
        if (empty($proxyApiKey)) {
            return null;
        }
        $token = str_starts_with($authHeader, 'Bearer ') ? substr($authHeader, 7) : $authHeader;
        if (!$token || $token !== $proxyApiKey) {
            return ApiResponse::error(401, '无效的 API 密钥');
        }
        return null;
    }

    /**
     * 判定是否 models 管理类端点（剥离对外版本前缀后比较）
     */
    protected function isModelsPath(string $path): bool
    {
        $path = ltrim($path, '/');
        $prefix = (string) config('apps.cmspro.opencode.proxy_prefix', 'api/opencode/v1');
        if ($prefix !== '' && str_starts_with($path, $prefix . '/')) {
            $path = substr($path, strlen($prefix) + 1);
        }
        return $path === 'models';
    }

    /**
     * 构造上游地址：剥离对外版本前缀后拼接 api_base
     *
     * Go 透传路径 = /open/llm/opencode/{proxy_prefix}/{path}，解析出的 path 携带
     * 完整对外前缀（如 api/opencode/v1/chat/completions），而 api_base 已含
     * 通道版本段（如 /inference/v1），需剥离前缀避免重复拼接
     */
    protected function buildUpstreamUrl(string $path): string
    {
        $base = rtrim((string) config('apps.cmspro.opencode.api_base', 'https://opencode.ai/inference/v1'), '/');
        $path = ltrim($path, '/');
        $prefix = (string) config('apps.cmspro.opencode.proxy_prefix', 'api/opencode/v1');
        if ($prefix !== '' && str_starts_with($path, $prefix . '/')) {
            $path = substr($path, strlen($prefix) + 1);
        }
        return $base . '/' . $path;
    }

    /**
     * 将出口原始形态转换为 Go 透传处理器的 ProxyConfig 结构
     *
     * 代理配置数组 → {type,host,port,username,password}；
     * 本地直连（LOCAL_SLOT）、未启用（null）、冲突标记 → null（Go 直连）
     */
    protected function toRelayProxy(array|string|null $proxyConfig): ?array
    {
        if (!is_array($proxyConfig)) {
            return null;
        }
        return [
            'type'     => (string) ($proxyConfig['protocol'] ?? 'http'),
            'host'     => (string) ($proxyConfig['host'] ?? ''),
            'port'     => (int) ($proxyConfig['port'] ?? 0),
            'username' => (string) ($proxyConfig['username'] ?? ''),
            'password' => (string) ($proxyConfig['password'] ?? ''),
        ];
    }

    /**
     * 从应用配置构造 Go 流控/重试策略（秒 → 毫秒）
     *
     * header_timeout_ms 语义为「等待上游响应头超时」（对齐 PHP 通道
     * OpencodeApiClient 的 header_timeout，覆盖大上下文 Prefill 的完整耗时）；
     * first_byte_timeout_ms 语义为「响应头之后首个数据字节前的空读上限」
     * （与 read_timeout_ms 取较小值，对齐 PHP 通道 read_timeout 检测语义）
     */
    protected function buildRetryPolicy(): array
    {
        return [
            'max_retries'             => (int) config('apps.cmspro.opencode.max_account_retries', 3),
            'header_timeout_ms'       => (int) config('apps.cmspro.opencode.header_timeout', 60) * 1000,
            'first_byte_timeout_ms'   => (int) config('apps.cmspro.opencode.first_byte_timeout', 10) * 1000,
            'read_timeout_ms'         => (int) config('apps.cmspro.opencode.read_timeout', 60) * 1000,
            'heartbeat_interval_ms'   => (int) config('apps.cmspro.opencode.heartbeat_interval', 10) * 1000,
            'first_byte_heartbeat_ms' => (int) config('apps.cmspro.opencode.first_byte_heartbeat_interval', 3) * 1000,
            'long_task_threshold_ms'  => (int) config('apps.cmspro.opencode.long_task_threshold', 60) * 1000,
        ];
    }
}