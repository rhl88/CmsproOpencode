# CmsPro-OpenCode 转发代理-扩展指南

> 版本：2.1.2 | 更新日期：2026-10-21
> 应用版本：1.4.2 | 应用 ID：cmspro.opencode

---

## 一、概述

本文档面向 CmsPro 应用开发者，说明如何在自定义应用中调用 **OpenCode 转发代理（CmsproOpencode）** 应用的 Service 层、模型与钩子点，实现账号管理、模型查询、转发调用、日志查询、配置读取等扩展功能。

**核心原则**：扩展接口通过 Service 层内部调用，不暴露额外 HTTP 端点，防止模拟提交攻击。

---

## 二、前置检查

调用扩展接口前，建议先检查 OpenCode 转发代理应用是否已安装并启用：

```php
use App\Models\AppModel;

$opencodeApp = AppModel::where('app_id', 'cmspro.opencode')->first();
if (!$opencodeApp || $opencodeApp->status !== 1) {
    // OpenCode 转发代理未安装或未启用，降级处理
    return;
}
```

---

## 三、Service 层调用

### 3.1 OpencodeApiClient — 上游 HTTP 客户端

```php
use App\Apps\CmsproOpencode\Services\OpencodeApiClient;
```

职责：构造 OpenCode CLI 伪装头、注入「入场券」工具、发起流式/非流式请求、解析 SSE、拉取模型列表。

#### 公开常量

| 常量 | 说明 |
|------|------|
| `TICKET_TOOL_NAME` | 入场券工具名，固定 `read`（官方 CLI 请求特征中的 `tools[].function.name`；是上游免费层准入的必要条件之一） |

#### 公开方法

| 方法 | 说明 |
|------|------|
| `productHeaders(): array` | 返回伪装请求头（`User-Agent: opencode/{client_version}`、`x-opencode-session`、`x-opencode-session-id`、`x-opencode-client: cli`） |
| `sessionId(): string` | 生成会话 ID（形状必须为 `ses_` + 12 位小写十六进制 + 14 位 Base62，共 30 字符；形状错误上游会判定为非 CLI 请求并返回 403） |
| `isTicketEnabled(): bool` | 入场券注入是否启用（读 `ticket_enabled`） |
| `ticketToolDefinition(): array` | 入场券工具定义（`{type:function, function:{name:"read", parameters:{}}}`） |
| `hasTicketTool(array $tools): bool` | 请求体 `tools` 是否已含 `read` |
| `injectTicketPayload(array $payload): array` | 数组模式注入：强制 `stream=true` 并补齐 `read` 工具 |
| `injectTicketBody(\stdClass $body): \stdClass` | 对象模式注入（Go 通道 `body_override` 用，保真 `parameters:{}` 空对象） |
| `isTicketInjected(): bool` | 上一次注入是否实际生效 |
| `ticketToolNames(): array` | 需从响应中剔除的幽灵工具名（生效时返回 `['read']`，否则 `[]`） |
| `chatStream(string $apiKey, array $payload, ?callable $onChunk = null, ?array $proxyConfig = null): array` | 流式对话（阻塞聚合），返回 `['usage'=>..., 'model'=>..., 'finish_reason'=>...]` |
| `startChatStream(string $apiKey, array $payload, ?array $proxyConfig = null): StreamInterface` | 发起流式请求，返回可读流（`CurlSseStream`） |
| `parseSseStream(StreamInterface $body, ?callable $onChunk, ?callable $onHeartbeat = null, ?callable $onLongTask = null): array` | 解析上游 SSE，逐 chunk 回调，支持心跳与长流预警回调 |
| `formatHeartbeat(int $elapsed): string` | 生成心跳 SSE（`:\ thinking` 注释行 + 空 delta 标准 chunk） |
| `getModels(string $apiKey): array` | 拉取上游模型列表（兼容 `{data:[...]}` 与纯数组，每项附加 `category: free/unknown`） |

#### 调用示例

```php
use App\Apps\CmsproOpencode\Services\OpencodeApiClient;

$client = app(OpencodeApiClient::class);

// 拉取上游模型
$models = $client->getModels('oc_sk_xxx');

// 流式对话（逐 chunk 回调）
$result = $client->chatStream('oc_sk_xxx', [
    'model'    => 'glm-5.3-flash-free',
    'messages' => [['role' => 'user', 'content' => '你好']],
    'stream'   => true,
], function (array $chunk) {
    // 处理标准化的 SSE chunk
});

// 伪装头（如需自行发起上游请求）
$headers = $client->productHeaders();
```

### 3.2 AccountService — 账号服务

```php
use App\Apps\CmsproOpencode\Services\AccountService;
```

职责：多账号选号（轮询 + 优先级）、API Key 获取、额度耗尽/鉴权失败标记与自动恢复、请求间隔限频、测活。OpenCode 使用长期静态 Key，无 OAuth 刷新。

#### 公开方法

| 方法 | 说明 |
|------|------|
| `getAvailableAccount(array $excludeIds = [], ?string $modelId = null): ?Account` | 选号：未绑定出口优先 → 今日活跃度 → `priority` DESC → `call_count` ASC → `id` ASC（`lockForUpdate`）。传 `$modelId` 时额外排除该模型额度耗尽与处于请求冷却期的账号 |
| `getAvailableAccountIds(array $excludeIds = [], ?string $modelId = null): array` | 返回可用账号 ID 列表（`priority` DESC → `call_count` ASC → `id` ASC）；排除项同上 |
| `getValidAccessToken(Account $account): string` | 返回账号凭证（即 `api_key`）；为空则抛 `OpencodeApiException('账号未配置 API Key', 401)` |
| `markExhausted(Account $account, string $modelId, ?string $reason = null): void` | 标记「账号+模型」额度耗尽并释放出口；恢复时刻解析上游文案（`in 3h 20m` 等），否则 `now + auto_recover_hours` |
| `markAuthFailed(Account $account, ?string $reason = null): void` | 标记账号鉴权失败（`STATUS_AUTH_FAILED`）并释放出口 |
| `markAuthRecovered(Account $account): void` | 将账号恢复为启用（`STATUS_ACTIVE`） |
| `autoRecover(): int` | 删除已到期的额度耗尽记录，返回恢复条数 |
| `getCoolingAccountIds(string $modelId): array`（protected） | 返回指定模型下处于请求冷却期的账号 ID 列表：最近成功请求距今不足 `model_request_interval` 分钟（`interval <= 0` 时返回空数组，即不限制） |
| `updateLastUsed(Account $account, ?string $modelId = null): void` | 更新 `last_used_at` 并将 `call_count` + 1；传 `$modelId` 时同时写入「账号+模型」维度最近成功请求时刻（`model_usage` 表），供请求间隔限频门控 |
| `testAccount(Account $account): array` | 测活（调 `getModels`）；401 标记鉴权失败，成功且原为失败则恢复，返回 `['success'=>bool,'message'=>string,'model_count'=>?int]` |
| `getStatusStatistics(): array` | 账号状态统计（`active`/`exhausted`/`disabled`/`total`） |

#### 调用示例

```php
use App\Apps\CmsproOpencode\Services\AccountService;

$accountService = app(AccountService::class);

// 选一个未试过的可用账号
$account = $accountService->getAvailableAccount([1, 2], 'glm-5.3-flash-free');
if ($account) {
    $apiKey = $accountService->getValidAccessToken($account);
}

// 统计
$stats = $accountService->getStatusStatistics();
```

### 3.3 ModelService — 模型服务

```php
use App\Apps\CmsproOpencode\Services\ModelService;
```

职责：模型缓存（`app_cmspro_opencode_models`）、别名解析（`model_name` → `model_id`）、图片能力查询、统计。

#### 公开方法

| 方法 | 说明 |
|------|------|
| `getActiveModels()` | 获取启用模型（`is_active=1`，按 `sort` ASC、`id` ASC） |
| `getModelListForOpenAi(): array` | 生成 OpenAI 兼容模型列表（对外 `/v1/models` 返回体） |
| `refreshModels(): array` | 从上游拉取模型并 `updateOrCreate`（保留用户已编辑的 `model_name`），返回 `['success'=>bool,'count'=>int,'message'=>string]` |
| `toggleActive(int $id): bool` | 启用/停用模型 |
| `resolveModel(string $model): string` | 别名（`model_name`）→ 上游真实 `model_id`（未命中返回原值） |
| `resolveModelWithCapability(string $model): array` | 解析模型并返回能力：`['model_id'=>string,'supports_image'=>int,'found'=>bool]` |
| `getStatistics(): array` | 模型统计（`total`/`active`） |

#### 调用示例

```php
use App\Apps\CmsproOpencode\Services\ModelService;

$modelService = app(ModelService::class);

// 解析客户端传入的别名
$resolved = $modelService->resolveModelWithCapability('my-alias');
$modelId = $resolved['model_id'];       // 上游真实模型标识
$supportsImage = $resolved['supports_image'];

// 刷新模型
$result = $modelService->refreshModels();
```

### 3.4 ProxyService — 转发基类

```php
use App\Apps\CmsproOpencode\Services\ProxyService;
```

职责：PHP 直转通道的核心编排——出口分配、流式/非流式对话转发、故障判定与无感换号、SSE 标准化组装。`DispatchService` 继承本类。

#### 公开方法

| 方法 | 说明 |
|------|------|
| `streamChatCompletions(array $payload, string $clientIp): StreamedResponse` | 流式对话入口，返回 `text/event-stream` 响应（200，`X-Accel-Buffering: no`） |
| `bufferedChatCompletions(array $payload, string $clientIp): array` | 非流式对话：内部强制流式再聚合成 OpenAI 响应（网关强制流式） |

#### 调用示例

```php
use App\Apps\CmsproOpencode\Services\ProxyService;

$proxyService = app(ProxyService::class);

// 非流式对话（自动选号、出口分配、故障转移、写调用日志）
$response = $proxyService->bufferedChatCompletions([
    'model'    => 'glm-5.3-flash-free',
    'messages' => [['role' => 'user', 'content' => '你好']],
], '192.168.1.8');

// 流式对话（返回 StreamedResponse，由路由层直接 return）
$streamed = $proxyService->streamChatCompletions([
    'model'    => 'glm-5.3-flash-free',
    'messages' => [['role' => 'user', 'content' => '你好']],
    'stream'   => true,
], '192.168.1.8');
```

### 3.5 DispatchService — Go 通道决策服务

```php
use App\Apps\CmsproOpencode\Services\DispatchService;
```

职责：Go 通道的**控制面**服务（继承 `ProxyService`）。Go 转发前调用 `dispatch()` 完成鉴权→选号→取凭证→写租约→组装决策载荷；流结束后 `logCallback()` 落日志并维护账号/出口状态。

#### 公开常量

| 常量 | 说明 |
|------|------|
| `CACHE_PREFIX` | 租约缓存前缀 `opencode:dispatch:` |
| `CACHE_TTL` | 租约 TTL（秒），默认 900 |

#### 公开方法

| 方法 | 说明 |
|------|------|
| `dispatch(string $rawBody, string $authHeader, string $path): array` | 决策：鉴权 → models 端点本地短路（返回 `local_response`）→ 解析 `model`/`tried_account_ids`/`client_ip` → 别名与能力解析 → 入场券注入（`body_override`）→ 选号与出口 → 写租约 → 返回决策载荷 |
| `logCallback(array $payload): array` | 回调：`Cache::pull` 原子消费租约（取不到返回 404）→ 落日志 → `success` 更新账号（以真实 model_id 记录「账号+模型」最近成功请求时刻，供请求间隔限频门控）/续期出口；`interrupted` 续期；`failed` 走失败归因 |

#### 调用示例

```php
use App\Apps\CmsproOpencode\Services\DispatchService;

$dispatchService = app(DispatchService::class);

// 决策（由 InternalController 调用，rawBody 为客户端原始请求体原文）
$decision = $dispatchService->dispatch(
    $rawBody,
    $request->header('Authorization', ''),
    'api/opencode/v1/chat/completions'
);

// 回调
$dispatchService->logCallback($payload);
```

### 3.6 ProxyIpPoolService — 代理 IP 池运行态

```php
use App\Apps\CmsproOpencode\Services\ProxyIpPoolService;
```

职责：出口分配/复用/释放、槽位占用（Cache 运行态）、健康巡检、批量导入与测活。资源单位为「出口」（代理 IP / 本地直连槽位 `LOCAL_SLOT`），每个出口同时只承载 1 个账号。

#### 公开常量

| 常量 | 说明 |
|------|------|
| `LOCAL_SLOT` | 本地直连槽位标识 `__local__` |
| `KEY_POOL` / `KEY_ACCOUNT` / `KEY_INFLIGHT` | 出口占用 / 账号绑定 / 在途计数的缓存键前缀 |
| `INFLIGHT_TTL` / `SLOT_TTL` / `LOCK_TTL` | 在途 TTL(600) / 槽位 TTL(3600) / 分配锁 TTL(10) |

#### 公开方法

| 方法 | 说明 |
|------|------|
| `allocate(Account $account): array\|string\|null` | 为账号分配出口（数组=代理配置，`LOCAL_SLOT`=本地直连，`null`=无可用） |
| `allocateOrReuse(array $candidateAccountIds): ?array` | 一体化原子分配，返回 `['account_id'=>int,'exit'=>array\|string]` |
| `markInFlight(int $accountId, int $delta): void` | 增减账号在途请求计数 |
| `getInFlightCount(int $accountId): int` | 获取账号在途请求数 |
| `acquireLocal(Account $account): bool` | 占用本地直连槽位 |
| `release(Account $account): void` | 释放账号占用的出口 |
| `touch(Account $account): void` | 续期账号出口占用 |
| `releaseByProxy(ProxyIp $proxyIp): void` / `releaseById(int $accountId): void` | 按代理/账号强制释放 |
| `getBoundProxyKey(int $accountId): ?string` | 查询账号已绑定的出口键 |
| `getOccupiedAccountIds(): array` | 查询所有已占用出口的账号 ID |
| `getPoolStatus(): array` | 后台展示用池状态（占用/空闲/归属账号/`fail_count`/`last_error`/`auto_disabled`/`last_check_at`） |
| `importFromSubscription(string $url): array` | 订阅链接批量导入（纯文本/base64/单行多格式，加密协议跳过、同 `host:port` 去重），返回 `['total','imported','skipped','duplicated']` |
| `checkProxyHealth(ProxyIp $ip): array` | 探测出口到上游链路（目标取 `proxy_check_target`，否则 `api_base`），返回 `['success','message','status_code']` |
| `recordProxyFailure(array\|string\|null $exit, string $reason): void` | 记录出口失败（达阈值自动禁用） |
| `recordProxySuccess(array\|string\|null $exit): void` | 记录出口成功（清零失败计数） |
| `disableProxy(ProxyIp $ip, string $reason): void` | 禁用出口并释放其账号绑定 |
| `checkAllProxies(): array` | 全量巡检，返回 `['checked','disabled','recovered','details']` |
| `testProxy(ProxyIp $ip): array` | 手动测活（IP 回显服务国内优先/境外兜底），返回 `['success','message','exit_ip']` |

#### 调用示例

```php
use App\Apps\CmsproOpencode\Services\ProxyIpPoolService;

$pool = app(ProxyIpPoolService::class);

// 批量导入订阅
$result = $pool->importFromSubscription('https://example.com/sub');

// 全量巡检（自动禁用故障出口、恢复已恢复出口）
$check = $pool->checkAllProxies();

// 查看池状态
$status = $pool->getPoolStatus();
```

### 3.7 ProxypoolSyncService — 关联代理池同步

```php
use App\Apps\CmsproOpencode\Services\ProxypoolSyncService;
```

职责：与「代理池管理」应用（`cmspro.proxypool`）集成，按其统一 Service 层取可用代理，按启用账号数补齐到本应用代理 IP 池（只增不删）。

#### 公开常量

| 常量 | 说明 |
|------|------|
| `SYNC_REMARK` | 同步来源标记，写入 `proxy_ips.remark`（值 `代理池同步`） |

#### 公开方法

| 方法 | 说明 |
|------|------|
| `isEnabled(): bool` | 关联开关是否开启（读 `proxypool_enabled`） |
| `isProxypoolAvailable(): bool` | 代理池应用是否可用（类可加载 + 已安装） |
| `sync(): array` | 执行同步，返回 `['enabled','target','pool_fetched','added','existing']`；未开启直接返回；未安装抛 `RuntimeException` |

#### 调用示例

```php
use App\Apps\CmsproOpencode\Services\ProxypoolSyncService;

$sync = app(ProxypoolSyncService::class);

if ($sync->isEnabled() && $sync->isProxypoolAvailable()) {
    $result = $sync->sync();
    // ['target'=>3, 'pool_fetched'=>3, 'added'=>2, 'existing'=>1]
}
```

### 3.8 LogService — 调用日志服务

```php
use App\Apps\CmsproOpencode\Services\LogService;
```

职责：调用日志落库与统计。

#### 公开方法

| 方法 | 说明 |
|------|------|
| `log(array $data): OpencodeLog` | 写入一条调用日志（`account_id`/`model`/`stream`/`prompt_tokens`/`completion_tokens`/`total_tokens`/`duration_ms`/`status`/`error_message`/`error_kind`/`attempt`/`client_ip`/`proxy_ip`） |
| `getStatistics(): array` | 统计（今日调用/成功率/tokens、累计调用/tokens） |
| `getRecentLogs(int $limit = 10)` | 最近日志（左联账号表取 `account_name`） |
| `getModelStats(int $days = 7): array` | 按模型维度统计 |

#### 调用示例

```php
use App\Apps\CmsproOpencode\Services\LogService;

$logService = app(LogService::class);

$stats = $logService->getStatistics();
$logs = $logService->getRecentLogs(20);
$modelStats = $logService->getModelStats(7);
```

### 3.9 SettingService — 配置服务

```php
use App\Apps\CmsproOpencode\Services\SettingService;
```

职责：运行配置读写，敏感字段自动加解密，并提供建议值与补充说明元数据。

#### 公开常量

| 常量 | 说明 |
|------|------|
| `ENCRYPTED_KEYS` | 需要加密存储的配置键：`['proxy_api_key']`（**仅值非空时加密**；值为空串时原样存空串且不标记 `encrypted`，避免读取时对空串解密报错） |
| `SUGGEST_VALUES` | 各配置项的建议值（后台表单展示用） |
| `NOTES` | 各配置项的补充说明（后台表单展示用） |

#### 公开方法

| 方法 | 说明 |
|------|------|
| `get(string $key, mixed $default = null): mixed` | 读取配置（敏感字段自动解密；值为空串时不解密直接返回） |
| `set(string $key, mixed $value, ?string $description = null): void` | 写入配置（敏感字段在值非空时自动加密，空值原样存空串且不标记加密；`description` 为 `null` 时不覆盖原有说明） |
| `getAll(): array` | 批量读取全部配置（自动解密） |
| `getAllWithMeta(): array` | 返回带元数据的配置列表 `[{id,code,value,description,encrypted,suggest,note}]` |
| `migrateFromEnv(): void` | 从 `.env` 迁移配置到数据库 |

#### 调用示例

```php
use App\Apps\CmsproOpencode\Services\SettingService;

$settingService = app(SettingService::class);

$logEnabled = $settingService->get('log_enabled', false);
$settingService->set('proxy_api_key', 'sk-xxx'); // 非空值自动加密存储
$settingService->set('proxy_api_key', '');       // 留空：存空串且不加密（不触发解密报错）
```

### 3.10 OpencodeApiException — 上游异常分类

```php
use App\Apps\CmsproOpencode\Services\OpencodeApiException;
```

携带 HTTP 状态码与响应体，供上层分级处理（是否换号、是否标失败）。

#### 公开属性与方法

| 成员 | 说明 |
|------|------|
| `$statusCode` | HTTP 状态码（`readonly`） |
| `$responseBody` | 上游响应体（`readonly`） |
| `markAsConnectionError()` / `isConnectionError(): bool` | 标记/判断网络连接异常（可重试换号） |
| `markAsTimeout()` / `isTimeout(): bool` | 标记/判断本地总超时截断 |
| `isQuotaExhausted(): bool` | 是否额度/限流耗尽（403/429 + 关键词判定） |
| `isAuthError(): bool` | 是否鉴权失败（HTTP 401） |
| `isInvalidGrant(): bool` | 是否 `invalid_grant`（400 + 关键词） |
| `isServerError(): bool` | 是否可重试的服务端错误（>= 500） |
| `isRetryable(): bool` | 是否可重试（连接异常 / 服务端错误 / 鉴权失败 / 额度耗尽） |

### 3.11 CurlSseStream — cURL 流式实现

```php
use App\Apps\CmsproOpencode\Services\CurlSseStream;
```

基于 cURL `curl_multi` 的 PSR-7 `StreamInterface` 实现，支持 socks/http 代理且保持真正的流式读取（Guzzle 默认 StreamHandler 不支持 socks 代理，同步 post 会缓冲整个 SSE 流）。

#### 关键方法

| 方法 | 说明 |
|------|------|
| `waitForHeaders(float $timeout = 30.0): void` | 驱动事件循环直至收到响应头（连接建立）；超时抛 `RuntimeException` |
| `read($length): string` | 流式读取；空闲超过阈值返回空串（供上层触发心跳/超时检测） |
| `eof(): bool` / `throwIfFailed(): void` | 结束判定 / 失败即抛（避免空流被误记为成功） |
| `hasFailed(): bool` / `isTimeout(): bool` / `getCurlErrno(): ?int` | 传输失败 / 总超时 / cURL 错误码判定 |
| `getStatusCode(): int` / `isDone(): bool` / `getError(): ?string` | 状态码 / 完成 / 错误描述 |

> 注意：该类仅实现读接口，`write()`/`seek()`/`rewind()` 会抛异常。

---

## 四、钩子扩展点

OpenCode 转发代理应用在 `manifest.json` 中声明了 `hooks: "Hooks"`，`Hooks.php` 的 `register()` 方法当前为**预留钩子注册点**（未注册任何实际钩子）。如需扩展，可在 `Hooks::register()` 中通过 `HookManager` 注册 Action/Filter 钩子。

---

## 五、辅助函数

OpenCode 转发代理应用**未提供全局辅助函数**（无 `helpers.php`）。

---

## 六、模型引用

### 6.1 Account — 账号

```php
use App\Apps\CmsproOpencode\Models\Account;
```

对应表 `app_cmspro_opencode_accounts`。状态常量：`STATUS_DISABLED=0` / `STATUS_ACTIVE=1` / `STATUS_EXHAUSTED=2` / `STATUS_AUTH_FAILED=3`。

字段：`name`、`api_key`（`oc_sk_` 前缀，`$hidden`）、`status`、`exhausted_at`、`last_used_at`、`call_count`、`priority`、`auth_time`、`last_proxy_ip`、`create_time`、`update_time`。

方法：`isAvailable(): bool`、`needsRecover(int $autoRecoverHours): bool`。

### 6.2 OpencodeModel — 模型缓存

```php
use App\Apps\CmsproOpencode\Models\OpencodeModel;
```

对应表 `app_cmspro_opencode_models`。字段：`model_id`（上游真实标识）、`model_name`（对外别名）、`provider`、`context_length`、`max_output_tokens`、`supports_image`、`is_active`、`sort`、`create_time`、`update_time`。

方法：`toOpenAiObject(): array`（转为 OpenAI 兼容模型对象，`id` 取 `model_name`）。

### 6.3 AccountQuota / ModelUsage — 账号-模型记录

**额度耗尽记录**：

```php
use App\Apps\CmsproOpencode\Models\AccountQuota;
```

对应表 `app_cmspro_opencode_account_quota`（唯一键 `uk_opencode_quota_account_model`）。字段：`account_id`、`model_id`、`exhausted_at`（可恢复时刻，行存在即耗尽中）、`create_time`、`update_time`（`$timestamps = false`）。

**最近成功请求记录**（请求间隔限频依据）：

```php
use App\Apps\CmsproOpencode\Models\ModelUsage;
```

对应表 `app_cmspro_opencode_model_usage`（唯一键 `uk_opencode_model_usage_account_model`）。字段：`account_id`、`model_id`、`last_success_at`、`create_time`、`update_time`（`$timestamps = false`）。与额度耗尽表不同：本表记录**永久保留**、不随恢复删除，仅用于按时间计算冷却判定；由 `AccountService::updateLastUsed($account, $modelId)` 在每次成功请求后 `updateOrCreate` 写入。

### 6.4 ProxyIp — 代理 IP

```php
use App\Apps\CmsproOpencode\Models\ProxyIp;
```

对应表 `app_cmspro_opencode_proxy_ips`。状态常量：`STATUS_DISABLED=0` / `STATUS_ACTIVE=1`。字段：`host`、`port`、`protocol`、`username`、`password`（加密存取，`$hidden`）、`status`、`remark`、`fail_count`、`last_check_at`、`last_error`、`auto_disabled`、`create_time`、`update_time`。

方法：`buildProxyUrl(): string`（生成 Guzzle proxy 值）、作用域 `scopeEnabled()`。

### 6.5 OpencodeLog — 调用日志

```php
use App\Apps\CmsproOpencode\Models\OpencodeLog;
```

对应表 `app_cmspro_opencode_logs`。`status` 值域：`success` / `failed` / `interrupted`。字段：`account_id`、`model`、`stream`、`prompt_tokens`、`completion_tokens`、`total_tokens`、`duration_ms`、`status`、`error_message`、`error_kind`、`attempt`、`client_ip`、`proxy_ip`、`create_time`。无更新时间（`UPDATED_AT = null`）。

### 6.6 Setting — 配置

```php
use App\Apps\CmsproOpencode\Models\Setting;
```

对应表 `app_cmspro_opencode_settings`。字段：`key`、`value`、`encrypted`（是否加密）、`description`、`create_time`、`update_time`。

### 6.7 历史遗留模型（无业务调用点，保留不删）

| 模型 | 表 | 说明 |
|------|----|------|
| `ModelAlias` | `app_cmspro_opencode_model_aliases` | 旧「模型别名」方案，功能已被 `OpencodeModel`（`model_name` 别名）取代，数据已迁移 |

---

## 七、注意事项

1. **配置优先级**：数据库 `app_cmspro_opencode_settings` 表配置优先于 `.env` 与 `Config/opencode.php`（ServiceProvider `overrideConfigFromDatabase()` 覆盖）。
2. **敏感字段**：`proxy_api_key`（`SettingService::ENCRYPTED_KEYS`）与 `ProxyIp.password` 均为加密存储，读取时自动解密，禁止明文输出到日志或响应。注意：敏感项**值为空串时不加密**（原样存空串且 `encrypted=0`），读取侧对空串跳过解密——否则对空串执行 `Crypt::decryptString('')` 会抛 `The payload is invalid.` 并刷屏错误日志（读取侧已对历史 `encrypted=1` 空值数据做兼容）。
3. **日期格式**：各模型 `serializeDate()` 统一强制输出北京时间 `Y-m-d H:i:s`，禁止 ISO 8601。
4. **日志开关**：`log_enabled` 控制调用日志落库；`LogService::log()` 为旁路行为，不重复守卫开关。
5. **流式透传**：`ProxyService::streamChatCompletions()` 返回 `StreamedResponse`，须由路由层直接 `return`，扩展调用时注意输出缓冲（已设置 `X-Accel-Buffering: no`）。
6. **Go 通道契约**：`DispatchService` 为 Go 侧决策/回调的唯一入口，相关字段契约见应用文档「4.2 Go 透传内部契约」；`strip_tool_names` 为可选字段，缺省即原行为（向后兼容）。
7. **租约安全**：Go 通道租约写入 `Cache`（TTL 900s），回调 `Cache::pull` 原子消费，天然防重放与重复落库；Go 崩溃未回调时租约自动过期兜底。
8. **代理健康判定**：代理可用性必须以真实转发链路（`api_base`）探测，不能用 IP 回显服务（出口 IP 通不代表到上游链路可用）。
9. **历史遗留服务**：`TranslationService`（Zen API 直连）与 `ModelAliasService`（旧别名方案）已无业务调用点，仅为兼容保留，**不应在新代码中引用**。

---

## 八、版本与更新日志

| 版本 | 日期 | 变更内容 |
|------|------|----------|
| 2.1.2 | 2026-10-21 | 随应用 1.4.2：新增 `ModelUsage` 模型（表 `app_cmspro_opencode_model_usage`，记录「账号+模型」最近成功请求时刻）；`AccountService` 新增 `getCoolingAccountIds()` 门控与配置项 `model_request_interval`（默认 2 分钟，0=不限制），`updateLastUsed()` 签名扩展为 `updateLastUsed(Account $account, ?string $modelId = null)`；`getAvailableAccount`/`getAvailableAccountIds` 选号时排除冷却账号 |
| 2.1.1 | 2026-10-20 | 随应用 1.4.1：上游端点改回 Zen 通道（`api_base` → `https://opencode.ai/inference/v1`，模型列表与对话共用，免费模型可用）；`sessionId()` 会话 ID 形状订正为 `ses_`+12位小写hex+14位Base62；订正入场券注入相关注释——三项 CLI 特征（UA 前缀 / 会话 ID 形状 / `stream`+`read` 工具）是上游免费层准入的必要条件，可复刻通过 |
| 2.1.0 | 2026-10-20 | 随应用 1.4.0：上游端点收敛为 GO 单通道（`api_base` → `https://opencode.ai/inference/go/v1`，模型列表与对话共用）；移除 `models_base` 配置；当版误判入场券注入特征不解除上游免费层限制（该结论已在 2.1.1 推翻） |
| 2.0.0 | 2026-10-20 | 随应用 1.3.0 全面重写：补 `OpencodeApiClient`/`AccountService`/`ModelService`/`ProxyService`/`DispatchService`/`ProxyIpPoolService`/`ProxypoolSyncService`/`LogService`/`SettingService`/`OpencodeApiException`/`CurlSseStream` 方法表与示例；模型引用更新为 `Account`/`OpencodeModel`/`AccountQuota`/`ProxyIp`/`OpencodeLog`/`Setting`；标注 `TranslationService`/`ModelAliasService`/`ModelAlias` 为历史遗留 |
| 1.1.0 | 2026-09-18 | TranslationService 新增 `fetchUpstreamModels()`，支持实时拉取上游免费模型列表 |
| 1.0.0 | 2026-08-13 | 初始版本（对应应用 v1.1.1，Zen API 直连方案） |