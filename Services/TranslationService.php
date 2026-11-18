<?php

namespace App\Apps\CmsproOpencode\Services;

use Illuminate\Support\Facades\Log;

class TranslationService
{
    protected const ZEN_API_URL = 'https://opencode.ai/zen/v1';

    public const ZEN_API_MODELS = [
        'deepseek-v4-flash-free',
        'mimo-v2.5-free',
        'nemotron-3-ultra-free',
        'north-mini-code-free',
        'big-pickle',
    ];

    /**
     * 模型 ID → 官方名称映射
     * 来源：https://opencode.ai/docs/zen 端点表「模型 / 模型 ID」对应关系
     * 上游 /models 接口仅返回 id/object/created/owned_by，无名称字段，
     * 未收录的模型由 prettifyModelId() 自动美化兜底
     */
    protected const ZEN_MODEL_NAMES = [
        // OpenAI GPT 系列
        'gpt-6-astra' => 'GPT 6 Astra',
        'gpt-5.6-sol' => 'GPT 5.6 Sol',
        'gpt-5.6-terra' => 'GPT 5.6 Terra',
        'gpt-5.6-luna' => 'GPT 5.6 Luna',
        'gpt-5.5' => 'GPT 5.5',
        'gpt-5.5-pro' => 'GPT 5.5 Pro',
        'gpt-5.4' => 'GPT 5.4',
        'gpt-5.4-pro' => 'GPT 5.4 Pro',
        'gpt-5.4-mini' => 'GPT 5.4 Mini',
        'gpt-5.4-nano' => 'GPT 5.4 Nano',
        'gpt-5.3-codex' => 'GPT 5.3 Codex',
        'gpt-5.3-codex-spark' => 'GPT 5.3 Codex Spark',
        'gpt-5.2' => 'GPT 5.2',
        'gpt-5.2-codex' => 'GPT 5.2 Codex',
        'gpt-5.1' => 'GPT 5.1',
        'gpt-5.1-codex' => 'GPT 5.1 Codex',
        'gpt-5.1-codex-max' => 'GPT 5.1 Codex Max',
        'gpt-5.1-codex-mini' => 'GPT 5.1 Codex Mini',
        'gpt-5' => 'GPT 5',
        'gpt-5-codex' => 'GPT 5 Codex',
        'gpt-5-nano' => 'GPT 5 Nano',
        // Anthropic Claude 系列
        'claude-fable-5-1' => 'Claude Fable 5.1',
        'claude-fable-5' => 'Claude Fable 5',
        'claude-opus-5' => 'Claude Opus 5',
        'claude-opus-4-8' => 'Claude Opus 4.8',
        'claude-opus-4-7' => 'Claude Opus 4.7',
        'claude-opus-4-6' => 'Claude Opus 4.6',
        'claude-opus-4-5' => 'Claude Opus 4.5',
        'claude-sonnet-5' => 'Claude Sonnet 5',
        'claude-sonnet-4-6' => 'Claude Sonnet 4.6',
        'claude-sonnet-4-5' => 'Claude Sonnet 4.5',
        'claude-haiku-4-5' => 'Claude Haiku 4.5',
        // Google Gemini 系列
        'gemini-3.8-flash' => 'Gemini 3.8 Flash',
        'gemini-3.7-flash' => 'Gemini 3.7 Flash',
        'gemini-3.6-flash' => 'Gemini 3.6 Flash',
        'gemini-3.5-flash' => 'Gemini 3.5 Flash',
        'gemini-3.5-flash-lite' => 'Gemini 3.5 Flash Lite',
        'gemini-3.1-pro' => 'Gemini 3.1 Pro',
        'gemini-3-flash' => 'Gemini 3 Flash',
        // xAI Grok 系列
        'grok-4.6' => 'Grok 4.6',
        'grok-4.5' => 'Grok 4.5',
        'grok-build-0.1' => 'Grok Build 0.1',
        // Muse 系列
        'muse-spark-1.3' => 'Muse Spark 1.3',
        'muse-spark-1.2' => 'Muse Spark 1.2',
        // Qwen 系列
        'qwen3.7-max' => 'Qwen3.7 Max',
        'qwen3.7-plus' => 'Qwen3.7 Plus',
        'qwen3.6-plus' => 'Qwen3.6 Plus',
        'qwen3.5-plus' => 'Qwen3.5 Plus',
        // DeepSeek 系列
        'deepseek-v4-pro' => 'DeepSeek V4 Pro',
        'deepseek-v4-flash' => 'DeepSeek V4 Flash',
        'deepseek-v4-flash-vision-exp' => 'DeepSeek V4 Flash Vision Exp',
        // MiniMax 系列
        'minimax-m3' => 'MiniMax M3',
        'minimax-m2.7' => 'MiniMax M2.7',
        'minimax-m2.5' => 'MiniMax M2.5',
        // GLM 系列
        'glm-5.3-flash' => 'GLM 5.3 Flash',
        'glm-5.3' => 'GLM 5.3',
        'glm-5.2' => 'GLM 5.2',
        'glm-5.1' => 'GLM 5.1',
        'glm-5' => 'GLM 5',
        // Kimi 系列
        'kimi-k2.5' => 'Kimi K2.5',
        'kimi-k2.6' => 'Kimi K2.6',
        'kimi-k2.7-code' => 'Kimi K2.7 Code',
        'kimi-k3' => 'Kimi K3',
        // 其他
        'big-pickle' => 'Big Pickle',
        'union-alpha' => 'Union Alpha Free',
        'mimo-v2.5-free' => 'MiMo-V2.5 Free',
        'ling-3.0-flash-fin-free' => 'Ling 3.0 Flash Fin Free',
        'nemotron-3-ultra-free' => 'Nemotron 3 Ultra Free',
        'nemotron-3.5-lightning-free' => 'Nemotron 3.5 Lightning Free',
        'muse-spark-1.3-contributor-free' => 'Muse Spark 1.3 Contributor Free',
    ];

    /**
     * 免费模型 ID 清单（隐身/免费模型，无 -free 后缀但实际免费）
     * 来源：https://opencode.ai/docs/zen 定价表「Free」条目
     */
    protected const ZEN_FREE_MODELS = [
        'big-pickle',
        'union-alpha',
    ];

    protected LogService $logService;

    public function __construct()
    {
        $this->logService = new LogService();
    }

    /**
     * 非流式调用：原样转发上游响应
     * 返回格式：['error' => [...]] 表示错误，其他为正常响应
     */
    public function chatCompletions(array $openAIParams): array
    {
        $model = $openAIParams['model'] ?? '';
        $startTime = microtime(true);

        $result = $this->callZenApi($openAIParams);
        $elapsedMs = (int) round((microtime(true) - $startTime) * 1000);
        $ip = request()->ip() ?? '';

        // callZenApi 返回 null 表示网络/解析异常
        if ($result === null) {
            $this->logService->recordError($model, 'Zen API 返回空', $elapsedMs, $ip);
            return $this->buildErrorResponse("模型 '{$model}' 请求失败，请稍后重试", 'model_unavailable');
        }

        // 上游返回了错误（非 200 状态码），透传错误信息
        if (isset($result['_provider_error'])) {
            $httpCode = $result['_provider_error']['http_code'];
            $errorMsg = $result['_provider_error']['message'];
            unset($result['_provider_error']);
            $this->logService->recordError($model, "HTTP {$httpCode}: {$errorMsg}", $elapsedMs, $ip);
            return $result;
        }

        $tokens = $result['usage'] ?? [];
        $this->logService->recordSuccess(
            $model,
            $tokens['prompt_tokens'] ?? 0,
            $tokens['completion_tokens'] ?? 0,
            $elapsedMs,
            $ip
        );
        return $result;
    }

    /**
     * 流式调用：原样透传上游 SSE 数据
     */
    public function streamZenApi(array $openAIParams): void
    {
        $model = $openAIParams['model'] ?? '';
        $startTime = microtime(true);
        $payload = $this->buildZenPayload($openAIParams, true);

        // 流式模式下从 SSE 中解析 usage（不影响透传）
        $tokensInput = 0;
        $tokensOutput = 0;
        $buffer = '';              // SSE 消息累积缓冲区（解决 chunk 边界分割问题）
        $parsedCount = 0;          // 成功解析的 SSE 消息数
        // --- 诊断追踪：上游 SSE 格式合规性 ---
        $lastSseKeys = [];         // 最后一条 SSE 消息的字段名
        $lastSseHasUsage = false;  // 最后一条 SSE 消息是否包含 usage
        $lastSseRawJson = '';      // 最后一条 SSE 消息的原始 JSON（诊断用）
        $lastDeltaType = 'unknown'; // 最后一条 SSE 中 delta 的类型：object/array/absent
        $lastFinishReason = null;   // 最后一条 SSE 中 finish_reason 的值
        $hasFinalChunk = false;     // 是否收到过带 finish_reason 的最终 chunk
        $finalChunkRawJson = '';    // 最终 chunk（带 finish_reason）的原始 JSON
        $rawResponseBody = '';      // 上游完整响应体（非 200 时记录错误信息用）
        // --- 诊断追踪结束 ---

        $ch = curl_init(self::ZEN_API_URL . '/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_TIMEOUT => 120,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_WRITEFUNCTION => function ($handle, string $data) use (&$tokensInput, &$tokensOutput, &$buffer, &$parsedCount, &$lastSseKeys, &$lastSseHasUsage, &$lastSseRawJson, &$lastDeltaType, &$lastFinishReason, &$hasFinalChunk, &$finalChunkRawJson, &$rawResponseBody): int {
                // 原样透传上游 SSE 数据（保留 reasoning_content，让客户端原样传回）
                echo $data;
                flush();

                // 累积完整响应体（非 SSE 错误诊断用，最多保留 2KB）
                if (strlen($rawResponseBody) < 2048) {
                    $rawResponseBody .= $data;
                }

                // 累积到 buffer，按 SSE 协议（双换行）解析完整消息
                $buffer .= $data;
                while (($pos = strpos($buffer, "\n\n")) !== false) {
                    $message = substr($buffer, 0, $pos);
                    $buffer = substr($buffer, $pos + 2);

                    foreach (explode("\n", $message) as $line) {
                        $line = rtrim($line, "\r");
                        // 兼容 "data:" 和 "data: " 两种前缀格式
                        if (!str_starts_with($line, 'data:')) {
                            continue;
                        }
                        $jsonStr = ltrim(substr($line, 5));
                        if ($jsonStr === '' || $jsonStr === '[DONE]') {
                            continue;
                        }
                        $decoded = json_decode($jsonStr, true);
                        if (!is_array($decoded)) {
                            continue;
                        }
                        $parsedCount++;
                        $lastSseKeys = array_keys($decoded);
                        $lastSseRawJson = $jsonStr;
                        $lastSseHasUsage = isset($decoded['usage']);
                        if ($lastSseHasUsage) {
                            $tokensInput = $decoded['usage']['prompt_tokens'] ?? 0;
                            $tokensOutput = $decoded['usage']['completion_tokens'] ?? 0;
                        }
                        // 诊断：检查 choices[0].delta 的类型和 finish_reason
                        if (isset($decoded['choices'][0])) {
                            $choice = $decoded['choices'][0];
                            // delta 类型诊断
                            if (isset($choice['delta'])) {
                                $lastDeltaType = is_array($choice['delta']) && empty($choice['delta'])
                                    ? 'empty_array'
                                    : (is_array($choice['delta']) ? 'array' : gettype($choice['delta']));
                            } else {
                                $lastDeltaType = 'absent';
                            }
                            // finish_reason 追踪
                            if (array_key_exists('finish_reason', $choice)) {
                                $lastFinishReason = $choice['finish_reason'];
                                if ($choice['finish_reason'] !== null) {
                                    $hasFinalChunk = true;
                                    $finalChunkRawJson = $jsonStr;
                                }
                            }
                        }
                    }
                }

                return strlen($data);
            },
        ]);

        curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        $elapsedMs = (int) round((microtime(true) - $startTime) * 1000);
        $ip = $openAIParams['_ip'] ?? request()->ip() ?? '';

        // 诊断日志：仅当 debug_enabled 开启时记录，避免正常运行时写入大量日志
        if (config('apps.cmspro.opencode.debug_enabled', false)) {
            Log::info('[Opencode] 流式诊断', [
                'model' => $model,
                'elapsed_ms' => $elapsedMs,
                'http_code' => $httpCode,
                'curl_error' => $curlError,
                'tokens_input' => $tokensInput,
                'tokens_output' => $tokensOutput,
                'parsed_sse_count' => $parsedCount,
                'last_sse_has_usage' => $lastSseHasUsage,
                'last_sse_keys' => $lastSseKeys,
                'last_delta_type' => $lastDeltaType,
                'last_finish_reason' => $lastFinishReason,
                'has_final_chunk' => $hasFinalChunk,
                'last_sse_raw' => mb_substr($lastSseRawJson, 0, 500),
                'final_chunk_raw' => $hasFinalChunk ? mb_substr($finalChunkRawJson, 0, 500) : '',
                'upstream_raw' => $httpCode !== 200 ? mb_substr($rawResponseBody, 0, 2000) : '',
            ]);
        }

        if ($httpCode === 200) {
            $this->logService->recordSuccess($model, $tokensInput, $tokensOutput, $elapsedMs, $ip);
        } else {
            $this->logService->recordError($model, "HTTP {$httpCode}", $elapsedMs, $ip);
        }
    }

    /**
     * 构建上游请求参数
     * 转发标准 OpenAI 参数（含 tools/tool_choice），让上游按规范处理
     *
     * thinking 策略（参考 CmsproDeveco 实现，使客户端能显示思考过程）：
     *   - 客户端未传 thinking 参数 → 默认强制开启（['type' => 'enabled']），
     *     使上游返回 reasoning_content 字段供支持思考模型的客户端展示
     *   - 客户端显式传 thinking 参数 → 透传客户端配置，尊重调用方意图
     */
    protected function buildZenPayload(array $openAIParams, bool $stream): array
    {
        $payload = [
            'model' => $openAIParams['model'] ?? 'deepseek-v4-flash-free',
            'messages' => $openAIParams['messages'] ?? [],
            'stream' => $stream,
            // 默认强制开启思考模式，使上游返回 reasoning_content
            // 若客户端显式传入 thinking 参数，则下方循环会覆盖此默认值
            'thinking' => ['type' => 'enabled'],
        ];
        foreach (['temperature', 'max_tokens', 'top_p', 'tools', 'tool_choice', 'stream_options', 'thinking'] as $key) {
            if (isset($openAIParams[$key])) {
                $payload[$key] = $openAIParams[$key];
            }
        }
        // Stream options 确保上游返回 usage 统计
        if ($stream && !isset($payload['stream_options'])) {
            $payload['stream_options'] = ['include_usage' => true];
        }

        return $payload;
    }

    /**
     * 非流式调用上游 API，原样返回响应
     */
    protected function callZenApi(array $openAIParams): ?array
    {
        $payload = $this->buildZenPayload($openAIParams, false);

        try {
            $ch = curl_init(self::ZEN_API_URL . '/chat/completions');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 120,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload),
                CURLOPT_SSL_VERIFYPEER => false,
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($curlError) {
                Log::error('[Opencode] Zen API curl error', ['error' => $curlError]);
                return null;
            }
            if ($httpCode !== 200) {
                Log::warning('[Opencode] Zen API HTTP error', ['http_code' => $httpCode, 'response' => substr($response, 0, 500)]);
                // 透传上游错误信息
                $errorBody = json_decode($response, true);
                $errorMsg = $errorBody['error']['message'] ?? "HTTP {$httpCode}";
                return [
                    'error' => [
                        'message' => 'Error from provider: ' . $errorMsg,
                        'code' => $httpCode,
                        'type' => 'provider_error',
                    ],
                    '_provider_error' => [
                        'http_code' => $httpCode,
                        'message' => $errorMsg,
                    ],
                ];
            }

            $data = json_decode($response, true);
            if (!$data || !isset($data['choices'][0]['message'])) {
                Log::error('[Opencode] Zen API unexpected response', ['response' => substr($response, 0, 500)]);
                return null;
            }

            return $data;

        } catch (\Throwable $e) {
            Log::error('[Opencode] Zen API exception', ['error' => $e->getMessage()]);
            return null;
        }
    }

    protected function buildErrorResponse(string $message, string $type = 'proxy_error'): array
    {
        return [
            'error' => [
                'message' => $message,
                'type' => $type,
                'code' => 502,
            ],
        ];
    }

    public function listModels(): array
    {
        return [
            'object' => 'list',
            'data' => array_map(fn ($id) => [
                'id' => $id,
                'object' => 'model',
                'created' => time(),
                'owned_by' => 'opencode',
            ], self::ZEN_API_MODELS),
        ];
    }

    /**
     * 从上游 Zen API 实时拉取模型列表
     * 上游仅返回模型 ID，名称取内置映射、类型按免费清单判定
     * 返回格式：['success' => bool, 'models' => [['id' => string, 'name' => string, 'type' => string], ...], 'message' => string]
     */
    public function fetchUpstreamModels(): array
    {
        try {
            $ch = curl_init(self::ZEN_API_URL . '/models');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
                CURLOPT_SSL_VERIFYPEER => false,
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($curlError) {
                Log::error('[Opencode] 拉取上游模型列表 curl error', ['error' => $curlError]);
                return ['success' => false, 'models' => [], 'message' => '网络请求失败：' . $curlError];
            }
            if ($httpCode !== 200) {
                Log::warning('[Opencode] 拉取上游模型列表 HTTP error', ['http_code' => $httpCode]);
                return ['success' => false, 'models' => [], 'message' => "上游返回 HTTP {$httpCode}"];
            }

            $data = json_decode($response, true);
            $ids = array_column($data['data'] ?? [], 'id');
            $ids = array_values(array_filter(array_map('strval', $ids)));

            if (empty($ids)) {
                return ['success' => false, 'models' => [], 'message' => '上游响应格式异常，未解析到模型'];
            }

            $models = array_map(fn (string $id): array => [
                'id' => $id,
                'name' => self::ZEN_MODEL_NAMES[$id] ?? $this->prettifyModelId($id),
                'type' => $this->isFreeModel($id) ? '免费' : '付费',
            ], $ids);

            return ['success' => true, 'models' => $models, 'message' => '获取成功'];
        } catch (\Throwable $e) {
            Log::error('[Opencode] 拉取上游模型列表 exception', ['error' => $e->getMessage()]);
            return ['success' => false, 'models' => [], 'message' => '获取失败：' . $e->getMessage()];
        }
    }

    /**
     * 未收录模型的 ID 美化兜底：gpt-5.5-pro → Gpt 5.5 Pro
     */
    protected function prettifyModelId(string $id): string
    {
        return implode(' ', array_map('ucfirst', explode('-', $id)));
    }

    /**
     * 免费模型判定：-free 后缀或已知免费清单
     */
    protected function isFreeModel(string $id): bool
    {
        return str_ends_with($id, '-free') || in_array($id, self::ZEN_FREE_MODELS, true);
    }
}
