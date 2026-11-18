<?php

return [
    /*
    |--------------------------------------------------------------------------
    | OpenCode 转发代理配置
    |--------------------------------------------------------------------------
    */

    // 对外代理 API 前缀（OpenAI 兼容端点路由前缀）
    'proxy_prefix' => env('OPENCODE_PROXY_PREFIX', 'api/opencode/v1'),

    // 转发通道：php=PHP 进程直转（默认）；go=本地服务 AI 透传扩展（CmsproLocalservice Go 服务
    // 承接 SSE 双向转发，goroutine 不占 php-cgi worker）。开启 go 需安装 cmspro.localservice，
    // 且客户端接入地址手动切换为 Go 透传端点（设置页展示）
    'forward_channel' => env('OPENCODE_FORWARD_CHANNEL', 'php'),

    // 对外代理 API 密钥（用于第三方客户端鉴权）
    'proxy_api_key' => env('OPENCODE_PROXY_API_KEY', ''),

    // OpenCode 上游端点基础地址（默认 Zen 通道 /inference/v1，免费模型可用）
    // 免费层准入由上游按 CLI 特征校验，实测必需三项：UA 以 opencode/ 开头、
    // x-opencode-session 形状为 ses_+12位小写hex+14位Base62、stream=true 且 tools 含 read。
    // 对话与模型列表共用同一 base。若账号已订阅 OpenCode Go 且需调用 GO 目录模型，
    // 可改为 https://opencode.ai/inference/go/v1（免费模型在该端点会返回 400）。
    'api_base' => env('OPENCODE_API_BASE', 'https://opencode.ai/inference/v1'),

    // 默认模型
    'default_model' => env('OPENCODE_DEFAULT_MODEL', 'glm-5.3-flash-free'),

    // OpenCode 客户端版本号（User-Agent: opencode/{version}）
    // 与官方 CLI 请求特征保持一致；UA 前缀与 x-opencode-session 形状均为免费层准入必需项
    'client_version' => env('OPENCODE_CLIENT_VERSION', '1.19.3'),

    // 入场券注入开关：复刻官方 CLI 请求特征（强制 stream=true 并补齐 tools 含 function.name=read）。
    // 该特征是上游免费层准入的必要条件（缺 tools 或换成 bash 均返回 403）；
    // 关闭后不再自动补齐（仅用于排查上游契约变化）
    'ticket_enabled' => env('OPENCODE_TICKET_ENABLED', true),

    // 请求总超时（秒）：覆盖连接 + 传输的整个请求时长，防止慢速流无限期占用 PHP-FPM worker
    'request_timeout' => env('OPENCODE_REQUEST_TIMEOUT', 180),
    // 单次读取超时（秒）：同时作为 SSE 流空闲超时（上游长时间无数据判定连接半开）
    'read_timeout' => env('OPENCODE_READ_TIMEOUT', 60),
    // 连接超时（秒）
    'connect_timeout' => env('OPENCODE_CONNECT_TIMEOUT', 10),
    // 响应头超时（秒）：等待上游返回 HTTP 响应头的最长时间，超时视为网络连接失败
    'header_timeout' => env('OPENCODE_HEADER_TIMEOUT', 60),

    // 额度耗尽后自动恢复小时数
    'auto_recover_hours' => env('OPENCODE_AUTO_RECOVER_HOURS', 24),

    // 账号切换最大重试次数
    'max_account_retries' => env('OPENCODE_MAX_ACCOUNT_RETRIES', 3),

    // 同账号同模型请求最小间隔（分钟）：免费模型接口有频率限制，同一账号对同一模型
    // 两次成功请求需间隔该时长，不足间隔的账号在选号时跳过、轮换到下一个账号。
    // 按"账号+模型"维度独立计算，不同模型互不影响。0=不限制
    'model_request_interval' => env('OPENCODE_MODEL_REQUEST_INTERVAL', 2),

    // 是否启用调用日志
    'log_enabled' => env('OPENCODE_LOG_ENABLED', true),

    // 是否启用代理 IP 池调度（关闭则走默认模式：直接直连本地 IP，不分配代理、不检查本地会话槽）
    'proxy_enabled' => env('OPENCODE_PROXY_ENABLED', true),

    // 关联代理池管理（cmspro.proxypool）：开启后按启用账号数从代理池同步可用代理
    // 到本应用代理 IP 池（只增不删），保存开关时立即同步一次，此后每 10 分钟自动补齐
    'proxypool_enabled' => env('OPENCODE_PROXYPOOL_ENABLED', true),

    // 代理可用性自动检测：开启后，代理连续失败达阈值自动禁用该出口，
    // 并由 opencode:proxy-check 定时复检，链路恢复后自动重新启用
    'proxy_health_check_enabled' => env('OPENCODE_PROXY_HEALTH_CHECK', true),
    // 代理连续失败次数阈值：达到该值自动禁用该出口（0=仅记录计数，不自动禁用）
    'proxy_fail_threshold' => env('OPENCODE_PROXY_FAIL_THRESHOLD', 3),
    // 代理健康检查超时（秒）：主动探测上游链路的最长等待时间
    'proxy_check_timeout' => env('OPENCODE_PROXY_CHECK_TIMEOUT', 8),
    // 代理健康检查目标（留空则回退到 api_base）：必须反映真实转发链路，
    // 仅探测 IP 回显服务会漏判"隧道能通但到不了上游"的故障
    'proxy_check_target' => env('OPENCODE_PROXY_CHECK_TARGET', ''),

    // 是否启用调试日志（记录上游 SSE 格式、usage、错误响应等）
    'debug_enabled' => env('OPENCODE_DEBUG_ENABLED', false),
    // 活跃心跳间隔（秒）：空读超过该间隔向客户端发送保活 chunk，保持连接活跃，0=禁用心跳
    'heartbeat_interval' => env('OPENCODE_HEARTBEAT_INTERVAL', 10),
    // 首字节心跳间隔（秒）：尚未收到任何上游数据时的心跳间隔，独立于 heartbeat_interval。
    // 必须明显小于 first_byte_timeout，否则首字节超时先触发，心跳一次都发不出去
    'first_byte_heartbeat_interval' => env('OPENCODE_FIRST_BYTE_HEARTBEAT', 3),
    // 首字节超时（秒）：上游建立连接后超过该时长无数据则判定超时，0=禁用
    'first_byte_timeout' => env('OPENCODE_FIRST_BYTE_TIMEOUT', 10),
    // 长流预警阈值（秒）：流时长超过该值输出一次 `event: notice`，0=禁用
    'long_task_threshold' => env('OPENCODE_LONG_TASK_THRESHOLD', 60),
];