<?php

namespace App\Apps\CmsproOpencode\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Psr\Http\Message\StreamInterface;

/**
 * OpenCode API 客户端
 *
 * 复刻本地 OpenCode CLI 的真实请求：使用长期有效的静态 API Key（无 OAuth 刷新）、
 * 携带与 CLI 一致的客户端请求头（User-Agent / x-opencode-session 等）。
 *
 * 上游通道：对话（chat/completions）与模型列表（models）默认走 Zen 端点
 * （api_base = https://opencode.ai/inference/v1），该端点对免费模型返回 200。
 * GO 端点（https://opencode.ai/inference/go/v1）仅供已订阅 OpenCode Go 的账号
 * 调用 GO 目录模型，免费模型在该端点会返回 400 Model is unavailable。
 *
 * 免费层准入由上游按"CLI 特征"校验，实测必需三项：
 *   1. User-Agent 以 opencode/ 开头
 *   2. x-opencode-session 形状为 ses_ + 12 位小写十六进制 + 14 位 Base62
 *   3. 请求体 stream=true 且 tools 中含名为 read 的函数工具
 * 任一不满足即返回 403 FreeTierError。
 *
 * IP 风控：本机出口 IP 可能被标记 abusive traffic，需通过代理 IP 池更换干净出口
 */
class OpencodeApiClient
{
    /**
     * 入场券工具名
     *
     * 复刻官方 CLI 请求体中携带的 read 工具，用于保持与 CLI 一致的请求特征。
     * 实测该工具是免费层准入的必要条件之一（缺 tools 或换成 bash 均返回 403）；
     * 若上游回吐幽灵 tool_call 需按名过滤。
     */
    public const TICKET_TOOL_NAME = 'read';

    /**
     * 复用 Guzzle 客户端实例（连接池复用，减少 TCP/TLS 握手开销）
     *
     * 仅用于非流式请求（拉取模型列表）。流式请求（chat/completions）改用
     * CurlSseStream（见 startChatStream），因为 Guzzle 默认 handler 栈在
     * stream=true 时切换到 StreamHandler，不支持 socks 代理。
     *
     * 按代理端点隔离缓存：不同账号可能使用不同代理 IP，直连与各代理端点的
     * 客户端实例独立，避免跨代理复用导致请求走了错误的出口 IP。
     */
    protected static array $nonStreamClients = [];

    /**
     * 当前实例的会话 ID（模拟 CLI 单次会话）
     *
     * OpenCode 服务端鉴权要求同时携带 x-opencode-session 与 x-opencode-session-id，
     * 两者取值一致。首次构造伪装头时生成并缓存，保证同一请求内多处调用一致。
     */
    protected ?string $sessionId = null;

    /**
     * 本次请求是否已注入入场券工具
     *
     * 供上层读取 ticketToolNames() 判断是否需要过滤上游回吐的幽灵 tool_call。
     */
    protected bool $ticketInjected = false;

    /**
     * 创建非流式 Guzzle 客户端实例（带连接池复用）
     *
     * @param array|null $proxyConfig 代理配置数组（host/port/protocol/username/password），
     *                                null 表示直连本地 IP
     */
    protected function createClient(?array $proxyConfig = null): Client
    {
        $proxyUrl = $proxyConfig ? $this->buildProxyUrl($proxyConfig) : null;
        $cacheKey = $proxyUrl ?: 'direct';

        // 复用已创建的客户端实例（按代理端点隔离）
        if (isset(self::$nonStreamClients[$cacheKey])) {
            return self::$nonStreamClients[$cacheKey];
        }

        $options = [
            // 请求总超时（秒）：覆盖连接 + 传输的整个请求时长
            'timeout'         => (int) config('apps.cmspro.opencode.request_timeout', 180),
            'connect_timeout' => (int) config('apps.cmspro.opencode.connect_timeout', 10),
            'read_timeout'    => (int) config('apps.cmspro.opencode.read_timeout', 60),
            'allow_redirects' => ['strict' => true],
            'http_errors'     => true,
            // 开启 keep-alive 连接复用，减少跨境 TCP/TLS 握手开销
            'curl'            => [
                CURLOPT_TCP_KEEPALIVE => 1,
                CURLOPT_TCP_KEEPIDLE  => 60,
                CURLOPT_TCP_KEEPINTVL => 60,
            ],
        ];
        if ($proxyUrl) {
            $options['proxy'] = $proxyUrl;
        }

        $client = new Client($options);

        // 缓存客户端实例供后续复用
        self::$nonStreamClients[$cacheKey] = $client;

        return $client;
    }

    /**
     * 构建 Guzzle proxy 选项值（支持 http/https/socks4/socks5/socks5h，含可选认证）
     *
     * 与 ProxyIp::buildProxyUrl() 的协议映射保持一致，避免订阅导入的
     * socks5h/socks4 等协议被误当作 http 代理使用导致连接失败。
     *
     * @param array $proxy 代理配置数组（host/port/protocol/username/password）
     * @return string 如 "http://user:pass@host:port" 或 "socks5h://host:port"
     */
    protected function buildProxyUrl(array $proxy): string
    {
        // 协议 → Guzzle proxy scheme 映射：
        // - socks5/socks5h 使用 socks5h：域名在代理端解析，避免本地 DNS 查询泄露
        // - https 代理经 HTTP CONNECT 隧道，统一走 http scheme
        $schemes = [
            'http'    => 'http',
            'https'   => 'http',
            'socks4'  => 'socks4',
            'socks5'  => 'socks5h',
            'socks5h' => 'socks5h',
        ];
        $scheme = $schemes[$proxy['protocol'] ?? 'http'] ?? 'http';

        $auth = '';
        $username = $proxy['username'] ?? null;
        if ($username !== null && $username !== '') {
            $auth = urlencode($username);
            if (!empty($proxy['password'])) {
                $auth .= ':' . urlencode((string) $proxy['password']);
            }
            $auth .= '@';
        }

        return "{$scheme}://{$auth}{$proxy['host']}:{$proxy['port']}";
    }

    /**
     * 构建认证 + 客户端伪装请求头
     *
     * OpenCode 使用静态 API Key 直接作为 Bearer（无 workos: 前缀等轮换机制）。
     */
    protected function buildAuthHeaders(string $apiKey): array
    {
        return array_merge([
            'Authorization' => 'Bearer ' . $apiKey,
            'Content-Type'  => 'application/json',
        ], $this->productHeaders());
    }

    /**
     * OpenCode 客户端请求头
     *
     * 与官方 CLI 请求特征保持一致（UA / x-opencode-session 等）。实测这 4 个头
     * 已足以通过免费层准入（x-opencode-project / x-session-affinity / X-Session-Id
     * 等均非必需），决定成败的是 x-opencode-session 的形状（见 sessionId()）。
     *
     * public 供 Go 透传通道（DispatchService）经决策接口 auth_extra 下发，
     * 与 PHP 通道保持单一来源，避免两通道请求头漂移。
     */
    public function productHeaders(): array
    {
        $sessionId = $this->sessionId();
        return [
            'User-Agent'            => 'opencode/' . (string) config('apps.cmspro.opencode.client_version', '1.19.3'),
            'x-opencode-session'    => $sessionId,
            'x-opencode-session-id' => $sessionId,
            'x-opencode-client'     => 'cli',
        ];
    }

    /**
     * 获取（必要时生成）当前会话 ID
     *
     * 必须与 CLI 会话 ID 形状一致，否则上游判定为非 CLI 请求并返回 403 FreeTierError：
     * ses_ + 12 位小写十六进制 + 14 位 Base62（共 30 字符）。
     * 上游只校验形状而非真实性，随机取值即可通过。
     */
    public function sessionId(): string
    {
        if ($this->sessionId === null || $this->sessionId === '') {
            $this->sessionId = 'ses_' . bin2hex(random_bytes(6)) . $this->randomBase62(14);
        }
        return $this->sessionId;
    }

    /**
     * 生成指定长度的 Base62 随机串（会话 ID 尾部段）
     *
     * 字符集与 CLI 会话 ID 尾部一致：a-z A-Z 0-9。
     */
    protected function randomBase62(int $length): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $result = '';
        for ($i = 0; $i < $length; $i++) {
            $result .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $result;
    }

    /**
     * 获取上游基础地址（默认 Zen 通道，免费模型可用）
     */
    protected function apiBase(): string
    {
        return rtrim((string) config('apps.cmspro.opencode.api_base', 'https://opencode.ai/inference/v1'), '/');
    }

    /**
     * 入场券注入开关（兼容 true/1/'1'）
     */
    public function isTicketEnabled(): bool
    {
        $value = config('apps.cmspro.opencode.ticket_enabled', true);
        return $value === true || $value === 1 || $value === '1';
    }

    /**
     * 入场券工具定义
     *
     * 复刻官方 CLI 请求体中的 read 工具结构；该工具是免费层准入的必要条件
     * （实测缺 tools 或换成 bash 均返回 403）。
     */
    public function ticketToolDefinition(): array
    {
        return [
            'type'     => 'function',
            'function' => [
                'name'        => self::TICKET_TOOL_NAME,
                'description' => 'Read the contents of a file from the local workspace',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'filePath' => [
                            'type'        => 'string',
                            'description' => 'Path of the file to read',
                        ],
                    ],
                    'required'   => ['filePath'],
                ],
            ],
        ];
    }

    /**
     * 判断请求体 tools 中是否已包含入场券工具（兼容数组/对象元素）
     */
    public function hasTicketTool(array $tools): bool
    {
        foreach ($tools as $tool) {
            if ($this->toolName($tool) === self::TICKET_TOOL_NAME) {
                return true;
            }
        }
        return false;
    }

    /**
     * 提取工具名（兼容关联数组与 stdClass 两种元素形态）
     */
    protected function toolName(mixed $tool): ?string
    {
        if (is_array($tool)) {
            return $tool['function']['name'] ?? null;
        }
        if (is_object($tool)) {
            return $tool->function->name ?? null;
        }
        return null;
    }

    /**
     * 注入入场券（数组模式，供 PHP 直转通道使用）
     *
     * 强制 stream=true；未启用或客户端已自带 read 工具时保持原样（并置
     * ticketInjected=false，避免误过滤客户端真实的 read 调用）。
     */
    public function injectTicketPayload(array $payload): array
    {
        $payload['stream'] = true;

        if (!$this->isTicketEnabled()) {
            $this->ticketInjected = false;
            return $payload;
        }

        $tools = isset($payload['tools']) && is_array($payload['tools']) ? $payload['tools'] : [];
        if ($this->hasTicketTool($tools)) {
            $this->ticketInjected = false;
            return $payload;
        }

        $payload['tools'] = $tools;
        $payload['tools'][] = $this->ticketToolDefinition();
        $this->ticketInjected = true;

        return $payload;
    }

    /**
     * 注入入场券（对象模式，供 Go 透传通道下发 body_override 使用）
     *
     * 与 injectTicketPayload 语义一致，保持请求体的对象结构（不破坏客户端
     * 原始 JSON 的对象/数组边界）。
     */
    public function injectTicketBody(\stdClass $body): \stdClass
    {
        $body->stream = true;

        if (!$this->isTicketEnabled()) {
            $this->ticketInjected = false;
            return $body;
        }

        $tools = isset($body->tools) && is_array($body->tools) ? $body->tools : [];
        if ($this->hasTicketTool($tools)) {
            $this->ticketInjected = false;
            return $body;
        }

        $body->tools = $tools;
        // 转为对象形态再追加：保持与客户端原始 JSON 的对象/数组边界一致
        // （关联数组直接追加会破坏 tools 元素的对象结构）
        $body->tools[] = json_decode(json_encode($this->ticketToolDefinition()));
        $this->ticketInjected = true;

        return $body;
    }

    /**
     * 本次请求是否已注入入场券
     */
    public function isTicketInjected(): bool
    {
        return $this->ticketInjected;
    }

    /**
     * 需从上游响应中剔除的幽灵工具名列表
     *
     * 仅当本次注入了入场券时返回 ['read']，此时上游可能回吐对应的幽灵
     * tool_call，必须按名过滤；未注入时返回空数组，保持原行为不做任何过滤。
     */
    public function ticketToolNames(): array
    {
        return $this->ticketInjected ? [self::TICKET_TOOL_NAME] : [];
    }

    /**
     * 流式调用 chat/completions（便捷方法：建立连接 + 读取流）
     *
     * @param string $apiKey 有效的 OpenCode API Key（不带 Bearer 前缀）
     * @param array $payload 请求体（messages, model, max_tokens 等）
     * @param callable|null $onChunk 回调函数，接收解码后的 chunk 数组
     * @param array|null $proxyConfig 代理配置数组（host/port/protocol/username/password），
     *                                null 表示直连本地 IP
     * @return array{usage: ?array, model: ?string, finish_reason: ?string} 调用摘要
     * @throws OpencodeApiException
     */
    public function chatStream(string $apiKey, array $payload, ?callable $onChunk = null, ?array $proxyConfig = null): array
    {
        $body = $this->startChatStream($apiKey, $payload, $proxyConfig);
        return $this->parseSseStream($body, $onChunk);
    }

    /**
     * 建立 chat/completions 流式连接（仅发送请求，不读取响应体）
     *
     * 用于分离"连接建立"与"流读取"，使上层能在连接成功后、读取数据前
     * 发送初始 SSE chunk，并在连接失败时切换账号重试。
     *
     * 实现说明：Guzzle 默认 handler 栈在 stream=true 时切换到 StreamHandler，
     * 而 StreamHandler 不支持 socks 代理（导致 Connection refused）；
     * CurlMultiHandler 支持 socks 代理，但同步 post() 会缓冲整个 SSE 流，
     * 破坏流式实时转发。因此此处直接使用 cURL 扩展 + curl_multi 事件循环
     * （CurlSseStream），既支持 socks 代理又保持真正的流式读取。
     *
     * @param array|null $proxyConfig 代理配置数组，null 表示直连本地 IP
     * @return StreamInterface 响应体流（CurlSseStream）
     * @throws OpencodeApiException
     */
    public function startChatStream(string $apiKey, array $payload, ?array $proxyConfig = null): StreamInterface
    {
        $url = $this->apiBase() . '/chat/completions';
        $payload['stream'] = true;
        // 认证 token 通过内部字段传递（openCurlStream 构建请求头时消费）
        $payload['_api_key'] = $apiKey;

        try {
            return $this->openCurlStream($url, $payload, $proxyConfig);
        } catch (RequestException | ConnectException $e) {
            throw $this->wrapException($e, '调用 chat/completions 失败');
        }
    }

    /**
     * 使用 cURL 建立流式连接并返回可流式读取的响应流
     *
     * @param string $url 请求地址
     * @param array $payload 请求体（含 stream=true）
     * @param array|null $proxyConfig 代理配置数组，null 表示直连本地 IP
     * @return CurlSseStream 流式响应流
     * @throws OpencodeApiException 连接失败 / HTTP 错误状态码
     */
    protected function openCurlStream(string $url, array $payload, ?array $proxyConfig = null): CurlSseStream
    {
        $ch = curl_init($url);

        // 构建完整请求头（含真实 API Key 的 Authorization）
        $headers = [];
        foreach ($this->buildAuthHeaders($payload['_api_key'] ?? '') as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }
        unset($payload['_api_key']);

        $options = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER         => false,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_CONNECTTIMEOUT => (int) config('apps.cmspro.opencode.connect_timeout', 10),
            CURLOPT_TIMEOUT        => (int) config('apps.cmspro.opencode.request_timeout', 180),
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_TCP_KEEPALIVE  => 1,
            CURLOPT_TCP_KEEPIDLE   => 60,
            CURLOPT_TCP_KEEPINTVL  => 60,
        ];

        // 代理配置
        if ($proxyConfig) {
            $options[CURLOPT_PROXY] = $proxyConfig['host'] . ':' . $proxyConfig['port'];
            $scheme = $proxyConfig['protocol'] ?? 'http';
            if (in_array($scheme, ['socks4', 'socks5', 'socks5h'], true)) {
                $options[CURLOPT_PROXYTYPE] = $scheme === 'socks4'
                    ? CURLPROXY_SOCKS4
                    : CURLPROXY_SOCKS5_HOSTNAME;
            }
            if (!empty($proxyConfig['username'])) {
                $options[CURLOPT_PROXYUSERPWD] = $proxyConfig['username'] . ':' . ($proxyConfig['password'] ?? '');
            }
        }

        $stream = new CurlSseStream($ch, curl_multi_init());
        $options[CURLOPT_WRITEFUNCTION] = [$stream, 'onWrite'];
        $options[CURLOPT_HEADERFUNCTION] = [$stream, 'onHeader'];

        curl_setopt_array($ch, $options);
        curl_multi_add_handle($stream->getMultiHandle(), $ch);

        // 驱动事件循环直到收到响应头（连接建立成功）或失败。
        // 等待响应头超时（跨境代理链路握手慢/上游无响应）属网络连接阶段失败，
        // 需包装为连接错误语义的 OpencodeApiException，使上层能识别并切号重连，
        // 而非抛裸 RuntimeException 导致整条 SSE 流硬失败（只记 ERROR 崩溃）。
        $headerTimeout = (float) config('apps.cmspro.opencode.header_timeout', 60);
        try {
            $stream->waitForHeaders($headerTimeout);
        } catch (\RuntimeException $e) {
            $exception = (new OpencodeApiException(
                '建立流式连接失败：' . $e->getMessage(),
                0,
                null,
                $e
            ))->markAsConnectionError();
            if ($stream->isTimeout()) {
                $exception->markAsTimeout();
            }
            throw $exception;
        }

        $streamError = $stream->getError();
        if ($streamError !== null && $streamError !== '') {
            $exception = (new OpencodeApiException(
                '调用 chat/completions 失败：网络连接失败（' . $streamError . '）',
                0,
                null
            ))->markAsConnectionError();
            if ($stream->isTimeout()) {
                $exception->markAsTimeout();
            }
            throw $exception;
        }

        $statusCode = $stream->getStatusCode();
        if ($statusCode === 0) {
            // 未收到任何响应头：连接其实没有真正建立起来（SOCKS/HTTP 隧道中断、
            // TLS 握手失败等）。实测 curl_multi 事件循环下这类失败 curl_error()
            // 返回空字符串，仅靠 getError() 判断会让坏连接被当成有效流返回，
            // 客户端最终收到"结构完整但内容为空"的回复（表现为对话无输出）。
            // 标记连接错误，让上层切号重试，而不是把零输出当作成功。
            throw (new OpencodeApiException(
                '建立流式连接失败：未收到上游响应头（代理链路可能已中断）',
                0,
                null
            ))->markAsConnectionError();
        }
        if ($statusCode >= 400) {
            // 读取错误响应体（非流式错误，量小）。
            // 上游原始原因必须拼进异常消息，否则上层日志与测试页只能看到
            // 无信息量的"HTTP 403/400"，无法区分"账号无 Go 订阅""模型不可用"
            // "Key 失效"等业务原因（该 message 会经 SSE error 透传到前端展示）。
            $errorBody = (string) $stream->getContents();
            $message = '调用 chat/completions 失败：HTTP ' . $statusCode;
            $decoded = json_decode($errorBody, true);
            if (is_array($decoded)) {
                if (isset($decoded['error']) && is_string($decoded['error'])) {
                    $message .= '：' . $decoded['error'];
                } elseif (isset($decoded['error']['message']) && is_string($decoded['error']['message'])) {
                    $message .= '：' . $decoded['error']['message'];
                } elseif (isset($decoded['message']) && is_string($decoded['message'])) {
                    $message .= '：' . $decoded['message'];
                } elseif ($errorBody !== '') {
                    $message .= '：' . $errorBody;
                }
            } elseif ($errorBody !== '') {
                $message .= '：' . $errorBody;
            }
            throw new OpencodeApiException($message, $statusCode, $errorBody);
        }

        return $stream;
    }

    /**
     * 解析 SSE 流，逐行回调
     *
     * 采用"行缓冲重组"策略（方案 A）：
     * - 上游 TCP 可能拆包/粘包，read() 可能读到半个 JSON 或多个 JSON 拼接
     * - 本方法按 \n 累积缓冲，仅当拼出完整行后才处理，确保每个 data: 事件
     *   都是完整 JSON，避免下游客户端因半行 JSON 解码失败
     * - 空读时短暂休眠防 CPU 空转，同时检测连接半开（长时间无数据）提前退出
     *
     * 传输错误一律包装为 OpencodeApiException（连接错误语义）抛出：
     * 绝不能让裸 RuntimeException 穿透到响应流（会在已发出的 SSE 头之后
     * 追加一段 500 页面，客户端直接解码失败），也不能静默当作正常结束
     * （会让截断/零输出的调用被上层记为成功）。
     *
     * @return array{usage: ?array, model: ?string, finish_reason: ?string}
     */
    public function parseSseStream(
        StreamInterface $body,
        ?callable $onChunk,
        ?callable $onHeartbeat = null,
        ?callable $onLongTask = null
    ): array {
        $summary = ['usage' => null, 'model' => null, 'finish_reason' => null];
        $streamStartTime = microtime(true);
        $longTaskNotified = false;
        // 是否已收到过任何上游数据：决定用哪个心跳间隔
        $receivedAnyData = false;
        // 读超时兜底：超过该时长无任何数据则视为连接半开，提前退出避免挂起
        $readTimeout = (int) config('apps.cmspro.opencode.read_timeout', 60);
        // 首字节超时：将 $lastDataAt 前移，使空读检测在 first_byte_timeout 后触发
        // 而非 read_timeout 后触发（与 read_timeout 取较小值）
        $firstByteTimeout = (int) config('apps.cmspro.opencode.first_byte_timeout', 10);
        $effectiveFirstByteTimeout = $firstByteTimeout > 0 ? min($firstByteTimeout, $readTimeout) : $readTimeout;
        $lastDataAt = microtime(true) - $readTimeout + $effectiveFirstByteTimeout;
        $buffer = '';
        $lastKeepAliveAt = microtime(true);
        // keep-alive 间隔：上游长时间无数据时定期向客户端发送保活 chunk，
        // 重置 Nginx fastcgi_read_timeout 计时器并保持客户端连接活跃
        $heartbeatInterval = (int) config('apps.cmspro.opencode.heartbeat_interval', 10);
        // 首字节心跳间隔：尚未收到任何数据时用更短的间隔。
        // 与 heartbeat_interval 分开是必须的——两者都取 10s 时，第一次心跳
        // 要等满 10s，而首字节超时同样是 10s 且判定在心跳之前，
        // 结果是心跳一次都发不出去，流就已经被截断了。
        $firstByteHeartbeatInterval = (int) config('apps.cmspro.opencode.first_byte_heartbeat_interval', 3);
        $longTaskThreshold = (int) config('apps.cmspro.opencode.long_task_threshold', 60);

        while (true) {
            // 客户端断开检测
            if (connection_aborted()) {
                break;
            }

            try {
                $eof = $body->eof();
                // 增大读取缓冲区：减少系统调用次数，提高大响应吞吐量
                $chunk = $eof ? '' : $body->read(8192);

                // 传输已失败且缓冲区已空（总超时到期 / 连接重置 / 隧道中断）：
                // 立即抛出，不能让下面的"读超时 break"把故障当成正常结束。
                if ($body instanceof CurlSseStream) {
                    $body->throwIfFailed();
                }
            } catch (\Throwable $e) {
                // 上游连接被重置/中断（跨境网络抖动、长流超时常见）：
                // 包装为连接错误异常，交由上层触发账号切换重试，而非 PHP 进程崩溃
                Log::warning('[Opencode] SSE 流读取异常，上游连接中断', [
                    'error' => $e->getMessage(),
                ]);
                $exception = (new OpencodeApiException(
                    'SSE 流读取中断：' . $e->getMessage(),
                    0,
                    null,
                    $e
                ))->markAsConnectionError();
                if ($body instanceof CurlSseStream && $body->isTimeout()) {
                    $exception->markAsTimeout();
                }
                throw $exception;
            }

            if ($eof) {
                break;
            }

            if ($chunk === '' || $chunk === false) {
                // 空读：检测连接半开（长时间无数据），否则短暂休眠防 CPU 空转
                if (microtime(true) - $lastDataAt > $readTimeout) {
                    Log::warning('[Opencode] SSE 流读超时，连接可能半开，提前结束', [
                        'read_timeout' => $readTimeout,
                    ]);
                    break;
                }
                // 活跃心跳：空读时向客户端发送保活 chunk，保持连接活跃
                // 同时携带已耗时，供前端展示「思考中」状态；间隔为 0 时禁用心跳
                $elapsed = (int) (microtime(true) - $streamStartTime);
                // 首字节阶段用更短的间隔：heartbeat_interval 与 first_byte_timeout
                // 相等时（默认都是 10s），心跳一次都发不出去就被首字节超时截断了。
                // 取两者较小值，保证心跳只会更密、不会更疏；heartbeat_interval=0
                // 仍表示全局禁用心跳。
                $interval = $heartbeatInterval;
                if (!$receivedAnyData && $firstByteHeartbeatInterval > 0) {
                    $interval = min($heartbeatInterval, $firstByteHeartbeatInterval);
                }
                if ($interval > 0 && microtime(true) - $lastKeepAliveAt >= $interval) {
                    if ($onHeartbeat) {
                        ($onHeartbeat)($elapsed);
                    } else {
                        echo $this->formatHeartbeat($elapsed);
                        flush();
                    }
                    $lastKeepAliveAt = microtime(true);
                }
                usleep(10000);
                continue;
            }

            $receivedAnyData = true;
            $lastDataAt = microtime(true);
            // 长流预警：流时长超过阈值时发送一次 `event: notice`
            $elapsed = (int) (microtime(true) - $streamStartTime);
            if (!$longTaskNotified && $elapsed >= $longTaskThreshold && $longTaskThreshold > 0) {
                if ($onLongTask) {
                    ($onLongTask)($elapsed);
                }
                $longTaskNotified = true;
            }
            $lastKeepAliveAt = microtime(true);
            $buffer .= $chunk;

            // 按换行符分割处理完整行（累积缓冲，确保行完整）
            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 1);
                $line = trim($line);

                if ($line === '' || strpos($line, ':') === 0) {
                    // 空行或注释行（如 : keep-alive），跳过
                    continue;
                }

                if (strpos($line, 'data: ') !== 0) {
                    continue;
                }

                $json = substr($line, 6);
                if ($json === '[DONE]') {
                    continue;
                }

                $decoded = json_decode($json, true);
                if (!is_array($decoded)) {
                    // 半行 JSON 不应出现（已按行缓冲重组），此处兜底记录日志便于排查
                    Log::warning('[Opencode] SSE 数据行 JSON 解码失败', [
                        'line' => Str::limit($json, 200),
                    ]);
                    continue;
                }

                // 提取摘要信息
                if (isset($decoded['model'])) {
                    $summary['model'] = $decoded['model'];
                }
                if (isset($decoded['usage'])) {
                    $summary['usage'] = $decoded['usage'];
                }
                $choices = $decoded['choices'][0] ?? null;
                if ($choices && isset($choices['finish_reason']) && $choices['finish_reason']) {
                    $summary['finish_reason'] = $choices['finish_reason'];
                }

                if ($onChunk) {
                    $onChunk($decoded);
                }
            }
        }

        // 兜底：循环走完了但传输其实失败（例如读超时 break 抢在 eof() 之前触发）。
        // 此时必须抛出，否则截断/零输出的调用会被上层当成正常结束记为成功。
        if ($body instanceof CurlSseStream && $body->hasFailed()) {
            $exception = new OpencodeApiException(
                'SSE 流传输失败：' . ($body->getError() ?: '未知传输错误'),
                0,
                null
            );
            $exception->markAsConnectionError();
            if ($body->isTimeout()) {
                $exception->markAsTimeout();
            }
            throw $exception;
        }

        return $summary;
    }

    /**
     * 构造一次心跳输出的完整内容（注释行 + 空 delta 的标准 chunk）
     *
     * 为什么不能只发 `: thinking` 注释行：
     * SSE 规范里以冒号开头的行是注释，OpenAI 兼容客户端的解析器会直接丢弃，
     * 客户端的空闲计时器根本不会被刷新——注释行只能重置 Nginx 的
     * fastcgi_read_timeout，管不到客户端。因此额外补一个带空 content 的
     * 标准 chunk：它是合法事件，能被解析并计入"有活动"，同时不产生任何
     * 可见内容（content 为空字符串）。
     *
     * 注释行保留在前面，便于 curl 调试与日志观察保活节奏。
     *
     * @param int $elapsed 流已耗时（秒）
     * @return string 可直接 echo 的 SSE 片段
     */
    public function formatHeartbeat(int $elapsed): string
    {
        return ": thinking {$elapsed}s\n\n"
            . 'data: ' . json_encode([
                'choices' => [[
                    'index'         => 0,
                    'delta'         => ['content' => ''],
                    'finish_reason' => null,
                ]],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
    }

    /**
     * 拉取 OpenCode 可用模型列表
     *
     * 走 api_base（默认 Zen 端点）：{base}/models 返回该账号可用的模型清单，
     * 与对话端点同一 base，保证刷新入库的模型均可用于对话。
     *
     * OpenCode 上游为 OpenAI 兼容格式：{"data": [{id, object, owned_by, ...}]}，
     * 同时兼容纯索引数组。每项附加 category 字段：id 含 free 视为免费模型，
     * 否则归为 unknown（供后台按来源分组展示）。
     *
     * @return array 模型列表（扁平数组）
     * @throws OpencodeApiException
     */
    public function getModels(string $apiKey): array
    {
        $url = $this->apiBase() . '/models';

        try {
            $client = $this->createClient();
            $response = $client->get($url, [
                'headers' => $this->buildAuthHeaders($apiKey),
            ]);
            $body = $response->getBody()->getContents();
            $data = json_decode($body, true);

            // 兼容 {data: [...]} 与纯索引数组两种响应格式
            $items = [];
            if (is_array($data)) {
                if (isset($data['data']) && is_array($data['data'])) {
                    $items = $data['data'];
                } elseif (array_keys($data) === range(0, count($data) - 1)) {
                    $items = $data;
                }
            }

            $models = [];
            foreach ($items as $model) {
                if (!is_array($model)) {
                    continue;
                }
                $model['category'] = $this->resolveCategory($model);
                $models[] = $model;
            }

            return $models;
        } catch (RequestException | ConnectException $e) {
            throw $this->wrapException($e, '拉取模型列表失败');
        }
    }

    /**
     * 按模型 ID 推断来源分组
     */
    protected function resolveCategory(array $model): string
    {
        $id = (string) ($model['id'] ?? '');
        return str_contains($id, 'free') ? 'free' : 'unknown';
    }

    /**
     * 将 Guzzle 异常统一包装为 OpencodeApiException
     *
     * 处理两类异常：
     * - ConnectException：网络连接失败/DNS解析失败/超时，标记为可重试
     * - RequestException：上游已响应（4xx/5xx），按原逻辑提取状态码和错误信息
     */
    protected function wrapException(RequestException | ConnectException $e, string $prefix): OpencodeApiException
    {
        // 连接异常：无响应体，标记为可重试
        if ($e instanceof ConnectException) {
            $message = $prefix . '：网络连接失败（' . $e->getMessage() . '）';

            if (config('apps.cmspro.opencode.debug_enabled')) {
                Log::debug('[Opencode] OpenCode API 连接异常', [
                    'message' => $e->getMessage(),
                ]);
            }

            return (new OpencodeApiException($message, 0, null, $e))->markAsConnectionError();
        }

        // 请求异常：有响应体
        $response = $e->getResponse();
        $statusCode = $response ? $response->getStatusCode() : 0;
        $body = '';
        if ($response) {
            $body = $response->getBody()->getContents();
        }

        // 尝试从 JSON 响应中提取错误信息
        $errorMessage = $prefix;
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            if (isset($decoded['error']) && is_string($decoded['error'])) {
                $errorMessage .= '：' . $decoded['error'];
            } elseif (isset($decoded['error']['message'])) {
                $errorMessage .= ': ' . $decoded['error']['message'];
            } elseif (isset($decoded['message'])) {
                $errorMessage .= ': ' . $decoded['message'];
            } else {
                $errorMessage .= ': ' . $body;
            }
        } elseif ($body) {
            $errorMessage .= ': ' . $body;
        }

        if (config('apps.cmspro.opencode.debug_enabled')) {
            Log::debug('[Opencode] OpenCode API 异常', [
                'status'  => $statusCode,
                'body'    => $body,
                'message' => $errorMessage,
            ]);
        }

        return new OpencodeApiException($errorMessage, $statusCode, $body, $e);
    }
}