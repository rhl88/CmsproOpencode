<?php

namespace App\Apps\CmsproOpencode\Services;

use App\Apps\CmsproOpencode\Models\Account;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 代理转发服务（核心编排层）
 *
 * 职责：
 * - 流式/非流式 chat/completions 转发
 * - 多账号故障转移（额度耗尽自动切换）
 * - OpenCode 入场券注入（tools 补 read + 强制 stream）与幽灵 tool_call 过滤
 * - OpenAI 兼容响应格式化
 * - 调用日志记录
 */
class ProxyService
{
    /**
     * 本地 IP 会话冲突标记（allocateProxyOrLocal 的返回值，表示代理不足且本地槽被占用）
     */
    public const LOCAL_SLOT_CONFLICT = '__local_conflict__';

    /**
     * 本地直连出口标记（allocate 返回，表示分配到本地直连而非代理）
     */
    public const LOCAL_SLOT = ProxyIpPoolService::LOCAL_SLOT;

    protected OpencodeApiClient $client;
    protected AccountService $accountService;
    protected LogService $logService;
    protected ProxyIpPoolService $proxyPool;

    public function __construct(
        OpencodeApiClient $client,
        AccountService $accountService,
        LogService $logService,
        ProxyIpPoolService $proxyPool
    ) {
        $this->client = $client;
        $this->accountService = $accountService;
        $this->logService = $logService;
        $this->proxyPool = $proxyPool;
    }

    /**
     * 分配出口（代理 IP 或本地直连）
     *
     * 开启「代理 IP 池调度」时，账号绑定到任一空闲出口（代理 IP 或本地直连），
     * 均匀随机分配，本地直连视作独立出口参与，不会闲置。
     *
     * 分配策略：
     * - 后台「启用代理 IP 池调度」开关关闭 → 直接返回 null（默认模式：直连本地 IP，
     *   不分配代理、不检查本地会话槽）
     * - 有可用出口（空闲代理或空闲本地）→ 绑定并返回（array=代理配置 | LOCAL_SLOT=本地直连）
     * - 所有出口（代理 + 本地）均被占用 → 返回 LOCAL_SLOT_CONFLICT（429 语义）
     *
     * @param Account $account 目标账号
     * @return array|string|null 代理配置数组（走代理）| LOCAL_SLOT（走本地直连）|
     *                           null（未启用代理，直连本地）| LOCAL_SLOT_CONFLICT（冲突）
     */
    protected function allocateProxyOrLocal(Account $account): array|string|null
    {
        // 未开启代理 IP 池调度：走默认模式（直连本地 IP，不分配、不检查本地会话槽）
        if (!$this->isProxyEnabled()) {
            return null;
        }
        // 启用：账号绑定到任一空闲出口（代理 IP 或本地直连），均匀随机分配
        $exit = $this->proxyPool->allocate($account);
        if ($exit !== null) {
            // array → 代理配置；LOCAL_SLOT → 本地直连
            return $exit;
        }
        // 所有出口（代理 + 本地）均被占用 → 冲突（429 语义）
        return self::LOCAL_SLOT_CONFLICT;
    }

    /**
     * 为请求选择账号并分配出口（一体化，含故障转移排除）
     *
     * - 未启用「代理 IP 池调度」：走默认模式（直连本地 IP，逐个账号重试），
     *   不分配代理、不检查本地会话槽。
     * - 启用「代理 IP 池调度」：按出口一体化分配——优先把空闲出口（代理 IP +
     *   本地直连）配给未占用出口的账号铺满全部出口，无空闲出口时在已占用出口的
     *   账号间按负载分摊复用。选号与分配在单个原子锁内完成，避免并发请求
     *   全部选中同一账号导致其余出口闲置。
     *
     * @param array $triedAccountIds 已试账号 ID（引用更新，追加本次选中账号）
     * @param string $model 模型ID（用于排除该模型已额度的账号）
     * @return array{account:?\App\Apps\CmsproOpencode\Models\Account, proxy:array|string|null, conflict:bool}
     *         account=null 且 conflict=true 表示并发已满（429）；account=null 且 conflict=false
     *         表示无可用账号。
     */
    protected function selectAccountAndExit(array &$triedAccountIds, string $model): array
    {
        // 未启用「代理 IP 池调度」：默认模式（直连本地 IP，不分配、不检查本地会话槽）
        if (!$this->isProxyEnabled()) {
            $account = $this->accountService->getAvailableAccount($triedAccountIds, $model);
            if (!$account) {
                return ['account' => null, 'proxy' => null, 'conflict' => false];
            }
            $triedAccountIds[] = $account->id;
            return ['account' => $account, 'proxy' => null, 'conflict' => false];
        }

        // 启用「代理 IP 池调度」：一体化分配（铺满空闲出口 → 已绑定账号分摊复用）
        $candidateIds = $this->accountService->getAvailableAccountIds($triedAccountIds, $model);
        if (empty($candidateIds)) {
            return ['account' => null, 'proxy' => null, 'conflict' => false];
        }
        $allocation = $this->proxyPool->allocateOrReuse($candidateIds);
        if ($allocation === null) {
            // 所有出口（代理 IP + 本地直连）均被占用，无可分配出口（429 语义）
            return ['account' => null, 'proxy' => null, 'conflict' => true];
        }
        $account = Account::find($allocation['account_id']);
        $triedAccountIds[] = $account->id;
        return ['account' => $account, 'proxy' => $allocation['exit'], 'conflict' => false];
    }

    /**
     * 撤下账号的在途占位（仅代理池调度模式下有在途计数）
     *
     * 在途计数由 ProxyIpPoolService::allocateOrReuse 在分配时 +1，
     * 此处于请求结束（成功/异常）时 -1，确保并发分散选号看到真实在途。
     *
     * @param Account|null $account 本次选中的账号；未选中则无需撤下
     */
    protected function releaseInFlight(?Account $account): void
    {
        if (!$account) {
            return;
        }
        if ($this->isProxyEnabled()) {
            $this->proxyPool->markInFlight($account->id, -1);
        }
    }

    /**
     * 将分配结果转换为 HTTP 客户端可用的代理配置
     *
     * 仅代理配置数组会传给客户端；本地直连（LOCAL_SLOT）、未启用（null）、
     * 冲突标记均归为 null（表示直连本地 IP，不走代理）。
     */
    protected function normalizeClientProxy(array|string|null $exitConfig): ?array
    {
        return is_array($exitConfig) ? $exitConfig : null;
    }

    /**
     * 是否开启代理 IP 池调度（后台「配置管理 → 启用代理 IP 池调度」开关）
     *
     * 兼容配置存储为字符串 '1'/'0' 与布尔值两种形态。
     */
    protected function isProxyEnabled(): bool
    {
        $enabled = config('apps.cmspro.opencode.proxy_enabled', true);
        return $enabled === true || $enabled === 1 || $enabled === '1';
    }

    /**
     * 流式聊天补全（SSE 透传）
     */
    public function streamChatCompletions(array $payload, string $clientIp): StreamedResponse
    {
        return response()->stream(function () use ($payload, $clientIp) {
            // 关闭所有输出缓冲，确保 SSE 数据即时发送
            ignore_user_abort(true);
            set_time_limit(0);
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            ob_implicit_flush(true);

            $this->doStreamChat($payload, $clientIp);
        }, 200, [
            'Content-Type'      => 'text/event-stream',
            'Cache-Control'     => 'no-cache',
            'X-Accel-Buffering' => 'no',
            'Connection'        => 'keep-alive',
        ]);
    }

    /**
     * 流式聊天补全核心逻辑（在 stream 回调内执行）
     *
     * 1:1 透传策略：上游 SSE chunk 原样转发，不做字段筛选或重组装，
     * 完整保留 tool_calls、function_call 等所有字段；
     * 仅当本次注入过入场券时，按名剔除上游回吐的幽灵 tool_call。
     */
    protected function doStreamChat(array $payload, string $clientIp): void
    {
        $startTime = microtime(true);
        $heartbeatInterval = (int) config('apps.cmspro.opencode.heartbeat_interval', 10);
        $longTaskThreshold = (int) config('apps.cmspro.opencode.long_task_threshold', 60);

        // 注入 OpenCode 入场券（强制 stream=true + tools 补 read），
        // 并取回需剔除的幽灵工具名（未注入时为空数组，保持原行为）
        $payload = $this->client->injectTicketPayload($payload);
        $stripNames = $this->client->ticketToolNames();

        $model = $payload['model'] ?? config('apps.cmspro.opencode.default_model', 'glm-5.3-flash-free');
        // 自适应重试轮数：配置值为上限，实际不超过当前启用账号数，
        // 保证每个启用账号都有一次机会，避免账号多时被配置值截断。
        $activeCount = Account::where('status', Account::STATUS_ACTIVE)->count();
        $maxRetries = max(1, min($activeCount, (int) config('apps.cmspro.opencode.max_account_retries', 3)));
        $triedAccountIds = [];
        $accountId = null;
        $success = false;
        $usage = null;
        $errorMsg = null;
        // 是否已向客户端输出过 SSE 数据：一旦输出，失败后禁止切号重试，
        // 否则两段流拼接到同一响应会导致严格客户端解码失败
        // （Stream error: error decoding response body）。
        $hasOutput = false;
        // 真实内容 chunk 计数：只有携带了 content / reasoning / tool_calls
        // 或 finish_reason 的 chunk 才计数。用于识别"流走完了但一个字都没有"
        // 的假成功——上游链路中断产生的零输出必须记为失败。
        $contentChunks = 0;
        // 本次调用实际使用的代理端点（protocol://host:port），直连为 null
        $usedProxy = null;

        for ($attempt = 0; $attempt < $maxRetries; $attempt++) {
            // 幽灵工具过滤状态（每次 attempt 重置：重试为全新上游流）
            $strippedIndexes = [];
            $hasRealToolCall = false;

            // 选择账号并分配出口（未启用代理池走直连；启用则一体化铺满出口/分摊复用）
            $selection = $this->selectAccountAndExit($triedAccountIds, $model);
            $account = $selection['account'];
            $proxyConfig = $selection['proxy'] ?? null;
            if (!$account) {
                if ($selection['conflict']) {
                    // 所有出口（代理 IP + 本地直连）均被占用：并发已满，
                    // 与上游 "Session slot occupied" 429 语义一致
                    $usedProxy = null;
                    Log::warning('[Opencode] 所有出口（代理+本地）均已占用，返回 429', [
                        'attempt' => $attempt + 1,
                    ]);
                    $this->logService->log([
                        'model'         => $model,
                        'stream'        => 1,
                        'duration_ms'   => (int) ((microtime(true) - $startTime) * 1000),
                        'status'        => 'failed',
                        'error_message' => '所有出口（代理+本地）均已占用',
                        'client_ip'     => $clientIp,
                        'proxy_ip'      => $usedProxy,
                    ]);
                    echo $this->formatSseError('请求并发已满（所有出口：代理 IP + 本地直连 均已占用），请稍后重试', 'rate_limit_error');
                    echo "data: [DONE]\n\n";
                    break;
                }
                $msg = $activeCount === 0
                    ? '无可用 OpenCode 账号，请先在后台添加账号'
                    : '所有 OpenCode 账号对此模型均不可用（额度耗尽、认证失败或请求间隔未到），请检查账号状态或更换模型';
                echo $this->formatSseError($msg, 'server_error');
                echo "data: [DONE]\n\n";
                break;
            }

            $accountId = $account->id;

            try {
                $token = $this->accountService->getValidAccessToken($account);

                // 记录本次调用实际使用的代理端点（直连本地为 null）
                $usedProxy = $this->formatProxyIp($proxyConfig);
                // 建立连接（失败则抛异常，尚未输出任何数据，可重试）
                $stream = $this->client->startChatStream($token, $payload, $this->normalizeClientProxy($proxyConfig));

                // 连接建立成功，立即发送初始 SSE chunk，让客户端确认连接已建立
                // 防止上游首字节延迟较高时客户端超时重试
                echo $this->formatSseChunk([
                    'choices' => [[
                        'index'         => 0,
                        'delta'         => ['role' => 'assistant', 'content' => ''],
                        'finish_reason' => null,
                    ]],
                ]);
                flush();
                $hasOutput = true;

                // 活跃心跳回调：空读时向客户端发送保活 chunk（不算 $hasOutput）。
                // 注释行会被 SDK 丢弃，必须再补一个空 delta 的标准 chunk 才能刷新客户端计时器。
                // heartbeat_interval=0 表示全局禁用心跳（首字节阶段也一并禁用）。
                $onHeartbeat = $heartbeatInterval > 0 ? function (int $elapsed) {
                    echo $this->client->formatHeartbeat($elapsed);
                    flush();
                } : null;

                // 长流预警回调：流时长超过阈值时发送一次 `event: notice`（不算 $hasOutput）
                $onLongTask = $longTaskThreshold > 0 ? function (int $elapsed) {
                    echo "event: notice\n";
                    echo 'data: ' . json_encode([
                        'type'    => 'long_task',
                        'message' => "任务执行时间较长（已 {$elapsed}s），请耐心等待。部分免费模型长任务可能在 2 分钟后被服务端中断，如中断请重试。",
                    ], JSON_UNESCAPED_UNICODE) . "\n\n";
                    flush();
                } : null;

                // 标准化透传：将上游 SSE chunk 转换为标准 OpenAI 格式后转发
                // 仅过滤 provider、native_finish_reason 等非标准字段，
                // 保留 delta.reasoning / delta.reasoning_details 以透传思考过程。
                // 注入过入场券时，按名剔除上游回吐的 read 幽灵 tool_call。
                $summary = $this->client->parseSseStream(
                    $stream,
                    function ($chunk) use (&$hasOutput, &$contentChunks, $stripNames, &$strippedIndexes, &$hasRealToolCall) {
                        // 内容判定在过滤前完成：幽灵 tool_call 也是上游的真实响应，
                        // 不应因被过滤而把「有响应」误判为零输出
                        $meaningful = $this->hasMeaningfulContent($chunk);
                        $chunk = $this->stripTicketToolCalls($chunk, $stripNames, $strippedIndexes, $hasRealToolCall);
                        $json = json_encode(
                            $this->sanitizeChunk($chunk),
                            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
                        );
                        if ($json === false) {
                            return;
                        }
                        echo 'data: ' . $json . "\n\n";
                        // 显式 flush：确保数据即时推送到客户端，不被 PHP 输出缓冲或
                        // Nginx FastCGI 缓冲积压
                        flush();
                        $hasOutput = true;
                        if ($meaningful) {
                            $contentChunks++;
                        }
                    },
                    $onHeartbeat,
                    $onLongTask
                );

                $usage = $summary['usage'];

                // 零输出判定：整条流一个有效内容 chunk 都没有，等同于失败。
                // curl_multi 下链路中断/空响应不抛异常，零输出必须显式判失败，
                // 否则被记为 success，后台日志全绿、客户端却收不到任何内容。
                if ($contentChunks === 0) {
                    $errorMsg = '上游未返回任何有效内容（代理链路可能在响应头之后被中断）';
                    Log::warning('[Opencode] 流式调用零输出，判定为失败并释放出口绑定', [
                        'account_id' => $account->id,
                        'name'       => $account->name,
                        'attempt'    => $attempt + 1,
                        'proxy_ip'   => $usedProxy,
                        'duration'   => (int) ((microtime(true) - $startTime) * 1000),
                    ]);
                    echo $this->formatSseError($errorMsg, 'api_error');
                    echo "data: [DONE]\n\n";
                    // 关键：不续期绑定，释放出口并累计该代理失败计数，
                    // 否则账号会被永久锁死在这个坏出口上，每次请求都零输出。
                    $this->handleExitFailure($account, $proxyConfig, $errorMsg);
                    break;
                }

                // 上游未发送 finish_reason 时补发结束 chunk（正常情况上游已发，此处为兜底）；
                // 幽灵 tool_call 被过滤后无真实工具调用时，tool_calls 结束原因校正为 stop
                $summaryFinish = (string) ($summary['finish_reason'] ?? '');
                if ($summaryFinish === '' || ($summaryFinish === 'tool_calls' && !$hasRealToolCall)) {
                    echo $this->formatSseChunk([
                        'choices' => [[
                            'index'         => 0,
                            'delta'         => new \stdClass(),
                            'finish_reason' => 'stop',
                        ]],
                    ]);
                }

                // 发送 [DONE] 标记
                echo "data: [DONE]\n\n";

                // 记录成功时刻（含"账号+模型"维度，供请求间隔限频门控使用）
                $this->accountService->updateLastUsed($account, $model);
                // 账号级长期绑定：请求成功不释放代理，续期绑定（保持同一出口 IP）。
                // 仅当账号额度耗尽/登录失效/禁用时才由 AccountService 释放回池。
                $this->proxyPool->touch($account);
                // 成功即清零该出口的失败计数（不影响 status：人工禁用的仍保持禁用）
                $this->proxyPool->recordProxySuccess($proxyConfig);
                $success = true;
                break;

            } catch (OpencodeApiException $e) {
                $errorMsg = $e->getMessage();

                // 流式输出已开始后上游中断：禁止切号重试（重试会使两段流
                // 拼接到同一响应，下游解码必然失败），改为优雅收尾——
                // 输出标准结束 chunk + [DONE]，保证流结构完整可解析。
                if ($hasOutput) {
                    Log::warning('[Opencode] 流式输出已开始后上游中断，优雅收尾不重试', [
                        'account_id' => $account->id,
                        'name'       => $account->name,
                        'attempt'    => $attempt + 1,
                        'error'      => $errorMsg,
                    ]);
                    // 账号状态维护与流收尾解耦：仍按异常类型标记，
                    // 便于后续请求避开问题账号
                    if ($e->isQuotaExhausted()) {
                        $this->accountService->markExhausted($account, $model, $errorMsg);
                    } elseif ($e->isAuthError() || $e->isInvalidGrant()) {
                        $this->accountService->markAuthFailed($account, $errorMsg);
                    } elseif ($e->isConnectionError() && !$e->isTimeout()) {
                        // 链路故障（非上游生成慢）：释放出口绑定并累计代理失败计数，
                        // 达阈值自动禁用该出口，避免后续请求继续踩同一个坏出口。
                        $this->handleExitFailure($account, $proxyConfig, $errorMsg);
                    } elseif ($e->isTimeout()) {
                        // 本地总超时截断：属上游生成太慢，不判为出口故障（不累计失败计数），
                        // 否则一个长任务就会把健康出口下线。
                        Log::warning('[Opencode] 上游响应超过总超时，输出已被截断', [
                            'account_id' => $account->id,
                            'name'       => $account->name,
                            'proxy_ip'   => $usedProxy,
                            'error'      => $errorMsg,
                        ]);
                    }
                    // 账号级长期绑定：流中断不释放代理（账号仍可用），保持绑定续期。
                    echo $this->formatSseChunk([
                        'choices' => [[
                            'index'         => 0,
                            'delta'         => new \stdClass(),
                            'finish_reason' => 'stop',
                        ]],
                    ]);
                    echo "data: [DONE]\n\n";
                    break;
                }

                if ($e->isQuotaExhausted()) {
                    // 额度耗尽，按"账号+模型"维度标记并切换账号
                    // (markExhausted 内部已释放其占用的代理 IP 回池)
                    $this->accountService->markExhausted($account, $model, $errorMsg);
                    Log::info('[Opencode] 账号+模型额度耗尽，切换下一账号', [
                        'account_id' => $account->id,
                        'name'       => $account->name,
                        'model'      => $model,
                        'attempt'    => $attempt + 1,
                    ]);
                    continue;
                }
                if ($e->isConnectionError() && $attempt < $maxRetries - 1) {
                    // 网络连接失败（跨境抖动常见），切换账号重连。
                    // 连接失败不释放账号绑定：账号上限未用、凭证仍有效，保持其出口 IP。
                    Log::warning('[Opencode] 网络连接失败，重试下一账号', [
                        'account_id' => $account->id,
                        'name'       => $account->name,
                        'attempt'    => $attempt + 1,
                        'error'      => $errorMsg,
                    ]);
                    // 归因到出口：累计该代理失败计数，达阈值自动禁用。
                    // 本地总超时是上游慢，不属出口故障，不计入。
                    if (!$e->isTimeout()) {
                        $this->proxyPool->recordProxyFailure($proxyConfig, $errorMsg);
                    }
                    continue;
                }
                if ($e->isAuthError()) {
                    // HTTP 401：明确的认证失败，禁用账号并切换
                    // (markAuthFailed 内部已释放其占用的代理 IP 回池)
                    $this->accountService->markAuthFailed($account, $errorMsg);
                    if ($attempt < $maxRetries - 1) {
                        Log::warning('[Opencode] 账号认证失败(401)，已禁用并切换下一账号', [
                            'account_id' => $account->id,
                            'name'       => $account->name,
                            'attempt'    => $attempt + 1,
                            'error'      => $errorMsg,
                        ]);
                        continue;
                    }
                    // 最后一个账号也认证失败，输出错误
                    echo $this->formatSseError($errorMsg, 'authentication_error');
                    echo "data: [DONE]\n\n";
                    break;
                }
                if ($e->isInvalidGrant()) {
                    // API Key 已失效：置为登录失效状态并切换账号
                    $this->accountService->markAuthFailed($account, $errorMsg);
                    if ($attempt < $maxRetries - 1) {
                        Log::warning('[Opencode] 账号 Key 失效(invalid_grant)，已标记并切换下一账号', [
                            'account_id' => $account->id,
                            'name'       => $account->name,
                            'attempt'    => $attempt + 1,
                            'error'      => $errorMsg,
                        ]);
                        continue;
                    }
                    // 最后一个账号也失效，输出错误
                    echo $this->formatSseError($errorMsg, 'authentication_error');
                    echo "data: [DONE]\n\n";
                    break;
                }
                // 其他错误：可重试，但不禁用账号（可能是临时性错误）
                Log::warning('[Opencode] 账号调用失败，切换下一账号重试', [
                    'account_id' => $account->id,
                    'name'       => $account->name,
                    'attempt'    => $attempt + 1,
                    'status_code' => $e->statusCode,
                    'error'      => $errorMsg,
                    'response_body' => $e->responseBody,
                    'final'      => $attempt >= $maxRetries - 1,
                ]);
                if ($attempt < $maxRetries - 1) {
                    // 其他错误不释放账号绑定（账号仍有效，保持其出口 IP），切换账号重试
                    continue;
                }
                // 其他错误不可重试
                echo $this->formatSseError($errorMsg, 'api_error');
                echo "data: [DONE]\n\n";
                break;
            } finally {
                // 撤下在途占位：本次已选账号的请求结束，使并发分散选号能看到
                // 真实的在途状态，避免计数残留挤占复用。
                $this->releaseInFlight($account);
            }
        }

        // 记录日志
        $this->logService->log([
            'account_id'        => $accountId,
            'model'             => $model,
            'stream'            => 1,
            'prompt_tokens'     => $usage['prompt_tokens'] ?? null,
            'completion_tokens' => $usage['completion_tokens'] ?? null,
            'total_tokens'      => $usage['total_tokens'] ?? null,
            'duration_ms'       => (int) ((microtime(true) - $startTime) * 1000),
            'status'            => $success ? 'success' : 'failed',
            'error_message'     => $success ? null : ($errorMsg ?? '流式调用失败'),
            'client_ip'         => $clientIp,
            'proxy_ip'          => $usedProxy,
        ]);
    }

    /**
     * 非流式聊天补全（内部缓冲上游流式响应，组装为完整 JSON）
     *
     * OpenCode 入场券要求 stream=true，故上游恒为流式；本方法完整收集
     * content、reasoning、tool_calls 等所有字段，按 OpenAI 规范组装
     * （累加 tool_calls.arguments 增量）后一次性返回。
     */
    public function bufferedChatCompletions(array $payload, string $clientIp): array
    {
        $startTime = microtime(true);

        // 注入入场券（强制 stream=true + tools 补 read）并取回幽灵工具名
        $payload = $this->client->injectTicketPayload($payload);
        $stripNames = $this->client->ticketToolNames();

        $model = $payload['model'] ?? config('apps.cmspro.opencode.default_model', 'glm-5.3-flash-free');
        $maxRetries = (int) config('apps.cmspro.opencode.max_account_retries', 3);
        // 启用账号总数：用于区分"无账号"与"有账号但均不可用"的提示文案
        $activeCount = Account::where('status', Account::STATUS_ACTIVE)->count();
        $triedAccountIds = [];
        // 本次调用实际使用的代理端点（protocol://host:port），直连为 null
        $usedProxy = null;

        for ($attempt = 0; $attempt < $maxRetries; $attempt++) {
            // 幽灵工具过滤状态（每次 attempt 重置）
            $strippedIndexes = [];
            $hasRealToolCall = false;

            // 选择账号并分配出口（未启用代理池走直连；启用则一体化铺满出口/分摊复用）
            $selection = $this->selectAccountAndExit($triedAccountIds, $model);
            $account = $selection['account'];
            $proxyConfig = $selection['proxy'] ?? null;
            if (!$account) {
                if ($selection['conflict']) {
                    // 所有出口（代理 IP + 本地直连）均被占用：并发已满，返回 429
                    $errorMsg = '请求并发已满（所有出口：代理 IP + 本地直连 均已占用），请稍后重试';
                    Log::warning('[Opencode] 所有出口（代理+本地）均已占用，返回 429', [
                        'attempt' => $attempt + 1,
                    ]);
                    $this->logService->log([
                        'model'         => $model,
                        'stream'        => 0,
                        'duration_ms'   => (int) ((microtime(true) - $startTime) * 1000),
                        'status'        => 'failed',
                        'error_message' => $errorMsg,
                        'client_ip'     => $clientIp,
                        'proxy_ip'      => $usedProxy,
                    ]);
                    return $this->errorResponse($errorMsg, 'rate_limit_error', 429);
                }
                $msg = $activeCount === 0
                    ? '无可用 OpenCode 账号，请先在后台添加账号'
                    : '所有 OpenCode 账号对此模型均不可用（额度耗尽、认证失败或请求间隔未到），请检查账号状态或更换模型';
                return $this->errorResponse($msg, 'server_error', 503);
            }

            try {
                $token = $this->accountService->getValidAccessToken($account);

                // 记录本次调用实际使用的代理端点（直连本地为 null）
                $usedProxy = $this->formatProxyIp($proxyConfig);

                $fullContent = '';
                $reasoning = '';
                $toolCalls = [];  // 按 index 收集 tool_calls 增量
                $usage = null;
                $finishReason = null;
                $responseModel = $model;

                $summary = $this->client->chatStream(
                    $token,
                    $payload,
                    function ($chunk) use (&$fullContent, &$reasoning, &$toolCalls, &$usage, &$finishReason, &$responseModel, $stripNames, &$strippedIndexes, &$hasRealToolCall) {
                        // 先按名剔除幽灵 tool_call，再收集真实内容
                        $chunk = $this->stripTicketToolCalls($chunk, $stripNames, $strippedIndexes, $hasRealToolCall);

                        if (isset($chunk['model'])) {
                            $responseModel = $chunk['model'];
                        }
                        if (isset($chunk['usage'])) {
                            $usage = $chunk['usage'];
                        }
                        $choices = $chunk['choices'][0] ?? null;
                        if ($choices) {
                            $delta = $choices['delta'] ?? [];
                            if (isset($delta['content'])) {
                                $fullContent .= $delta['content'];
                            }
                            // 收集思考过程（兼容 reasoning / reasoning_content / reasoning_details 三种字段名）
                            if (isset($delta['reasoning'])) {
                                $reasoning .= $delta['reasoning'];
                            } elseif (isset($delta['reasoning_content'])) {
                                $reasoning .= $delta['reasoning_content'];
                            } elseif (isset($delta['reasoning_details'])) {
                                $reasoning .= is_array($delta['reasoning_details'])
                                    ? $this->flattenReasoningDetails($delta['reasoning_details'])
                                    : $delta['reasoning_details'];
                            }
                            // 收集 tool_calls 增量（OpenAI 流式格式）
                            if (isset($delta['tool_calls']) && is_array($delta['tool_calls'])) {
                                foreach ($delta['tool_calls'] as $tc) {
                                    $idx = $tc['index'] ?? 0;
                                    if (!isset($toolCalls[$idx])) {
                                        $toolCalls[$idx] = [
                                            'id'       => $tc['id'] ?? null,
                                            'type'     => $tc['type'] ?? 'function',
                                            'function' => [
                                                'name'      => $tc['function']['name'] ?? '',
                                                'arguments' => $tc['function']['arguments'] ?? '',
                                            ],
                                        ];
                                    } else {
                                        // 后续 chunk 累加 name/arguments 增量
                                        if (isset($tc['id'])) {
                                            $toolCalls[$idx]['id'] = $tc['id'];
                                        }
                                        if (isset($tc['type'])) {
                                            $toolCalls[$idx]['type'] = $tc['type'];
                                        }
                                        if (isset($tc['function']['name'])) {
                                            $toolCalls[$idx]['function']['name'] .= $tc['function']['name'];
                                        }
                                        if (isset($tc['function']['arguments'])) {
                                            $toolCalls[$idx]['function']['arguments'] .= $tc['function']['arguments'];
                                        }
                                    }
                                }
                            }
                            if (!empty($choices['finish_reason'])) {
                                $finishReason = $choices['finish_reason'];
                            }
                        }
                    },
                    $this->normalizeClientProxy($proxyConfig)
                );

                $usage = $summary['usage'] ?? $usage;
                $finishReason = $summary['finish_reason'] ?? $finishReason;
                $responseModel = $summary['model'] ?? $responseModel;
                // 幽灵 tool_call 被过滤后无真实工具调用：summary 记录的原始
                // finish_reason(tool_calls) 校正为 stop，避免客户端等待不存在的工具结果
                if ($finishReason === 'tool_calls' && !$hasRealToolCall) {
                    $finishReason = 'stop';
                }

                // 记录成功时刻（含"账号+模型"维度，供请求间隔限频门控使用）
                $this->accountService->updateLastUsed($account, $model);
                // 账号级长期绑定：请求成功不释放代理，续期绑定（保持同一出口 IP）。
                $this->proxyPool->touch($account);
                // 成功即清零该出口的失败计数
                $this->proxyPool->recordProxySuccess($proxyConfig);

                $this->logService->log([
                    'account_id'        => $account->id,
                    'model'             => $model,
                    'stream'            => 0,
                    'prompt_tokens'     => $usage['prompt_tokens'] ?? null,
                    'completion_tokens' => $usage['completion_tokens'] ?? null,
                    'total_tokens'      => $usage['total_tokens'] ?? null,
                    'duration_ms'       => (int) ((microtime(true) - $startTime) * 1000),
                    'status'            => 'success',
                    'client_ip'         => $clientIp,
                    'proxy_ip'          => $usedProxy,
                ]);

                // 组装 OpenAI 兼容响应
                $message = ['role' => 'assistant', 'content' => $fullContent !== '' ? $fullContent : null];
                if ($reasoning !== '') {
                    // 同时输出 OpenAI 风格 reasoning 与 DeepSeek 风格 reasoning_content，
                    // 兼容不同客户端对思考字段的读取方式
                    $message['reasoning'] = $reasoning;
                    $message['reasoning_content'] = $reasoning;
                }
                if (!empty($toolCalls)) {
                    // 按 index 排序后输出
                    ksort($toolCalls);
                    $message['tool_calls'] = array_values($toolCalls);
                }

                return [
                    'id'      => $this->generateId(),
                    'object'  => 'chat.completion',
                    'created' => time(),
                    'model'   => $responseModel,
                    'choices' => [[
                        'index'         => 0,
                        'message'       => $message,
                        'finish_reason' => $finishReason ?? 'stop',
                    ]],
                    'usage' => [
                        'prompt_tokens'     => $usage['prompt_tokens'] ?? 0,
                        'completion_tokens' => $usage['completion_tokens'] ?? 0,
                        'total_tokens'      => $usage['total_tokens'] ?? 0,
                    ],
                ];

            } catch (OpencodeApiException $e) {
                $errorMsg = $e->getMessage();
                if ($e->isQuotaExhausted()) {
                    $this->accountService->markExhausted($account, $model, $errorMsg);
                    // (markExhausted 内部已释放其占用的代理 IP 回池)
                    Log::info('[Opencode] 账号+模型额度耗尽，切换下一账号', [
                        'account_id' => $account->id,
                        'name'       => $account->name,
                        'model'      => $model,
                        'attempt'    => $attempt + 1,
                    ]);
                    continue;
                }
                if ($e->isConnectionError() && $attempt < $maxRetries - 1) {
                    // 网络连接失败，切换账号重连（连接失败不释放账号绑定，账号仍有效）
                    Log::warning('[Opencode] 网络连接失败，重试下一账号', [
                        'account_id' => $account->id,
                        'name'       => $account->name,
                        'attempt'    => $attempt + 1,
                        'error'      => $errorMsg,
                    ]);
                    // 归因到出口：累计代理失败计数，达阈值自动禁用（超时不计，属上游慢）
                    if (!$e->isTimeout()) {
                        $this->proxyPool->recordProxyFailure($proxyConfig, $errorMsg);
                    }
                    continue;
                }
                if ($e->isAuthError()) {
                    // HTTP 401：明确的认证失败，禁用账号并切换
                    // (markAuthFailed 内部已释放其占用的代理 IP 回池)
                    $this->accountService->markAuthFailed($account, $errorMsg);
                    if ($attempt < $maxRetries - 1) {
                        Log::warning('[Opencode] 账号认证失败(401)，已禁用并切换下一账号', [
                            'account_id' => $account->id,
                            'name'       => $account->name,
                            'attempt'    => $attempt + 1,
                            'error'      => $errorMsg,
                        ]);
                        continue;
                    }
                    $this->logService->log([
                        'account_id'    => $account->id,
                        'model'         => $model,
                        'stream'        => 0,
                        'duration_ms'   => (int) ((microtime(true) - $startTime) * 1000),
                        'status'        => 'failed',
                        'error_message' => $errorMsg,
                        'client_ip'     => $clientIp,
                        'proxy_ip'      => $usedProxy,
                    ]);
                    return $this->errorResponse($errorMsg, 'authentication_error', 401);
                }
                // invalid_grant 等其他错误：可重试，但账号仍有效（保持其出口 IP）
                if ($attempt < $maxRetries - 1) {
                    Log::warning('[Opencode] 账号调用失败，切换下一账号重试', [
                        'account_id'  => $account->id,
                        'name'        => $account->name,
                        'attempt'     => $attempt + 1,
                        'status_code' => $e->statusCode,
                        'error'       => $errorMsg,
                    ]);
                    continue;
                }
                $this->logService->log([
                    'account_id'    => $account->id,
                    'model'         => $model,
                    'stream'        => 0,
                    'duration_ms'   => (int) ((microtime(true) - $startTime) * 1000),
                    'status'        => 'failed',
                    'error_message' => $errorMsg,
                    'client_ip'     => $clientIp,
                    'proxy_ip'      => $usedProxy,
                ]);
                return $this->errorResponse($errorMsg, 'api_error', $e->statusCode ?: 502);
            } finally {
                // 撤下在途占位：本次已选账号的请求结束，使并发分散选号能看到真实的在途状态。
                $this->releaseInFlight($account);
            }
        }

        // 所有重试用尽
        $this->logService->log([
            'model'         => $model,
            'stream'        => 0,
            'duration_ms'   => (int) ((microtime(true) - $startTime) * 1000),
            'status'        => 'failed',
            'error_message' => '所有账号对此模型均不可用（额度耗尽或认证失败）',
            'client_ip'     => $clientIp,
        ]);
        return $this->errorResponse('所有 OpenCode 账号对此模型均不可用（额度耗尽或认证失败），请检查账号状态或更换模型', 'server_error', 503);
    }

    /**
     * 按名剔除幽灵 tool_call（OpenCode 入场券注入后的回吐清理）
     *
     * 入场券要求请求体 tools 中存在 function.name=read 的工具，上游可能据此
     * 回吐一个名为 read 的幽灵 tool_call。该调用并非用户真实意图，直接透传会
     * 让客户端（Cline/Cherry Studio 等）真的去执行 read 工具，必须按名剔除。
     *
     * 剔除规则（流式增量语义）：
     * - 首个携带 function.name 命中名单的 tool_call → 记录其 index；
     * - 后续同 index 的增量 chunk（arguments 分片，通常 name 为空）一并剔除；
     * - 未命中名单的 tool_call 原样保留，并置 hasRealToolCall=true；
     * - 剔除后 delta.tool_calls 为空则整体移除，delta 为空数组时转空对象，
     *   保持 OpenAI 规范（delta 必须是对象）。
     *
     * @param array $chunk 上游解码后的 chunk
     * @param array $stripNames 需剔除的工具名（空数组表示不启用过滤，直接原样返回）
     * @param array $strippedIndexes 已被剔除的 tool_call index 集合（跨 chunk 累计，引用）
     * @param bool $hasRealToolCall 是否出现过真实 tool_call（跨 chunk 累计，引用）
     * @return array 过滤后的 chunk
     */
    protected function stripTicketToolCalls(array $chunk, array $stripNames, array &$strippedIndexes, bool &$hasRealToolCall): array
    {
        // 未注入入场券：不做任何过滤，保持原行为（零开销）
        if (empty($stripNames) || !isset($chunk['choices']) || !is_array($chunk['choices'])) {
            return $chunk;
        }

        foreach ($chunk['choices'] as &$choice) {
            if (!is_array($choice)) {
                continue;
            }

            $delta = $choice['delta'] ?? null;
            if (is_array($delta) && isset($delta['tool_calls']) && is_array($delta['tool_calls'])) {
                $kept = [];
                foreach ($delta['tool_calls'] as $tc) {
                    if (!is_array($tc)) {
                        $kept[] = $tc;
                        $hasRealToolCall = true;
                        continue;
                    }
                    $idx = $tc['index'] ?? 0;
                    $name = $tc['function']['name'] ?? '';
                    if ($name !== '' && in_array($name, $stripNames, true)) {
                        // 命中名单：整条剔除，并记录 index 以便剔除其后续增量
                        $strippedIndexes[$idx] = true;
                        continue;
                    }
                    if (isset($strippedIndexes[$idx])) {
                        // 幽灵 tool_call 的后续参数分片：一并剔除
                        continue;
                    }
                    $kept[] = $tc;
                    $hasRealToolCall = true;
                }

                if (empty($kept)) {
                    unset($delta['tool_calls']);
                } else {
                    $delta['tool_calls'] = $kept;
                }
                // delta 必须为对象：剔除后为空数组时转为空对象
                $choice['delta'] = $delta === [] ? new \stdClass() : $delta;
            }

            // 仅幽灵工具导致的 tool_calls 结束：校正为 stop，
            // 否则客户端会挂起等待一个永远不存在的工具执行结果
            if (($choice['finish_reason'] ?? null) === 'tool_calls' && !$hasRealToolCall) {
                $choice['finish_reason'] = 'stop';
            }
        }
        unset($choice);

        return $chunk;
    }

    /**
     * 判断上游 chunk 是否携带了真实内容
     *
     * 用于识别"流走完了但一个字都没有"的假成功：初始 chunk（空 delta）
     * 与心跳保活 chunk 都不携带内容，不应计入。
     *
     * 判定为"有内容"的情形：
     * - delta.content / delta.reasoning / delta.reasoning_content /
     *   delta.reasoning_details 有非空值（含思考过程）
     * - delta.tool_calls 有非空数组（工具调用增量，含随后被过滤的幽灵调用）
     * - choices[].finish_reason 非空（上游明确结束）
     *
     * @param array $chunk 上游解码后的 chunk
     * @return bool 是否含真实内容
     */
    protected function hasMeaningfulContent(array $chunk): bool
    {
        foreach ($chunk['choices'] ?? [] as $choice) {
            if (!is_array($choice)) {
                continue;
            }
            if (!empty($choice['finish_reason'])) {
                return true;
            }
            $delta = $choice['delta'] ?? [];
            if (!is_array($delta)) {
                continue;
            }
            foreach (['content', 'reasoning', 'reasoning_content', 'reasoning_details', 'tool_calls'] as $field) {
                $value = $delta[$field] ?? null;
                if ($value === null || $value === '' || $value === []) {
                    continue;
                }
                return true;
            }
        }
        return false;
    }

    /**
     * 出口故障处理：释放账号绑定 + 累计代理失败计数（达阈值自动禁用出口）
     *
     * 释放绑定是切断死循环的关键——账号级长期绑定是"成功才续期"的，
     * 一旦故障被误判为成功，账号就会被永久锁死在坏出口上反复零输出。
     * 这里显式释放，让账号下次请求重新分配到健康出口。
     *
     * @param Account|null $account 本次使用的账号
     * @param array|string|null $proxyConfig 本次使用的出口
     * @param string $reason 失败原因
     */
    protected function handleExitFailure(?Account $account, array|string|null $proxyConfig, string $reason): void
    {
        if ($account !== null) {
            $this->proxyPool->release($account);
        }
        $this->proxyPool->recordProxyFailure($proxyConfig, $reason);
    }

    /**
     * 将 reasoning_details 数组结构扁平化为纯文本
     *
     * 上游（DeepSeek 等）的 reasoning_details 可能为数组结构（如
     * [['type' => 'reasoning', 'text' => '...'], ...]），此处提取其中的
     * 文本内容拼接为字符串，便于统一放入 reasoning 字段。
     *
     * @param array $details reasoning_details 数组
     * @return string 扁平化后的思考文本
     */
    protected function flattenReasoningDetails(array $details): string
    {
        $text = '';
        foreach ($details as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (isset($item['text']) && is_string($item['text'])) {
                $text .= $item['text'];
            } elseif (isset($item['content']) && is_string($item['content'])) {
                $text .= $item['content'];
            }
        }
        return $text;
    }

    /**
     * 将上游 SSE chunk 标准化为 OpenAI 兼容格式
     *
     * 上游可能返回非标准字段（provider、native_finish_reason、service_tier），
     * 这些字段会导致严格按 OpenAI 规范解析的下游客户端报
     * "error decoding response body"。此处统一过滤，仅保留标准字段。
     *
     * 注意：delta.reasoning / delta.reasoning_details（思考过程）不做过滤，
     * 以便透传给支持思考字段的客户端（Cherry Studio、DeepSeek 系等）。
     *
     * @param array $chunk 上游原始 chunk
     * @return array 标准化后的 chunk
     */
    protected function sanitizeChunk(array $chunk): array
    {
        // 过滤顶层非标准字段
        unset($chunk['provider'], $chunk['native_finish_reason'], $chunk['service_tier']);

        // 过滤 choices 内的非标准字段
        if (isset($chunk['choices']) && is_array($chunk['choices'])) {
            foreach ($chunk['choices'] as &$choice) {
                if (!is_array($choice)) {
                    continue;
                }
                unset($choice['native_finish_reason']);
            }
            unset($choice);
        }

        return $chunk;
    }

    /**
     * 格式化 SSE data 行
     */
    protected function formatSseChunk(array $data): string
    {
        return 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n\n";
    }

    /**
     * 格式化 SSE 错误消息
     *
     * 同时携带 choices 字段（空 delta + finish_reason: stop）：部分严格按
     * OpenAI 规范反序列化的客户端解析每个 data: 行时要求 choices 存在，
     * 仅有 error 会导致解码失败（error decoding response body）。
     */
    protected function formatSseError(string $message, string $type = 'api_error'): string
    {
        return $this->formatSseChunk([
            'error' => [
                'message' => $message,
                'type'    => $type,
                'param'   => null,
                'code'    => null,
            ],
            'choices' => [[
                'index'         => 0,
                'delta'         => new \stdClass(),
                'finish_reason' => 'stop',
            ]],
        ]);
    }

    /**
     * 生成 OpenAI 风格的响应 ID
     */
    protected function generateId(): string
    {
        return 'chatcmpl-' . bin2hex(random_bytes(16));
    }

    /**
     * 将分配结果格式化为日志展示用的端点字符串
     *
     * @param array|string|null $proxyConfig allocateProxyOrLocal 的返回值：
     *                                       代理配置数组 | LOCAL_SLOT | LOCAL_SLOT_CONFLICT | null
     * @return string|null 代理端点字符串（如 http://host:port）；
     *                     本地直连（LOCAL_SLOT）返回 'local'；
     *                     未启用代理（null）或冲突标记返回 null
     */
    protected function formatProxyIp(array|string|null $proxyConfig): ?string
    {
        if ($proxyConfig === self::LOCAL_SLOT) {
            return 'local';
        }
        if (!is_array($proxyConfig)) {
            return null;
        }
        $protocol = $proxyConfig['protocol'] ?? 'http';
        return "{$protocol}://{$proxyConfig['host']}:{$proxyConfig['port']}";
    }

    /**
     * 构造错误响应数组（非流式）
     */
    protected function errorResponse(string $message, string $type, int $code): array
    {
        return [
            'error' => [
                'message' => $message,
                'type'    => $type,
                'code'    => $code,
            ],
        ];
    }
}