# CmsPro-OpenCode 转发代理应用文档

> 版本：1.4.2 | 更新日期：2026-10-21
> 适用应用版本：cmspro.opencode >= 1.4.2
> 应用标识：`cmspro.opencode`（目录 `app/Apps/CmsproOpencode/`）

## 一、应用概述

### 1.1 应用用途

将 OpenCode 模型包装为**标准 OpenAI 兼容 API**，供 Trae、Cursor、Cline 等第三方客户端直接对接。应用在后端维护多个 OpenCode API Key 账号，请求到达时自动选号、按官方 CLI 契约构造请求特征、流式转发，并在账号或出口故障时无感换号重试。

### 1.2 业务背景

OpenCode 通过其官方 CLI（Bun 单文件可执行程序 `opencode.exe`）以 `https://opencode.ai/inference/v1`（Zen 通道）为上游提供模型。**免费层按「官方 CLI 请求特征」校验准入**：请求若不具备 CLI 特征，上游返回 403：

```
OpenCode's free tier can only be used from within OpenCode
```

经实测确认：该准入校验**只校验请求形状，与账号订阅状态无关，可以完整复刻通过**。必需的三项特征为：① `User-Agent` 以 `opencode/` 开头；② `x-opencode-session` 形状为 `ses_` + 12 位小写十六进制 + 14 位 Base62（共 30 字符）；③ 请求体 `stream: true` 且 `tools` 含名为 `read` 的函数工具。本应用已完整复刻上述特征，免费模型可直接调用。

本应用的价值定位因此收敛为：

| 能力 | 说明 |
|------|------|
| 多账号聚合 | 多个 API Key 自动轮询、额度耗尽按账号+模型维度隔离、无感故障转移 |
| 协议适配 | 按 Zen 通道契约构造请求（`x-opencode-session` 等必需头），并将上游 SSE 标准化为 OpenAI 兼容格式 |
| 出口管理 | 代理 IP 池调度与健康巡检，规避同一出口 IP 高频调用被限流 |
| 统一治理 | 调用日志、模型白名单、在线配置 |

上游对比（实测）：

| 通道 | 模型列表 | 对话 |
|------|----------|------|
| Zen `https://opencode.ai/inference/v1` | `/models` → 200（账号维度清单） | `/chat/completions` → 200（复刻 CLI 特征后免费模型可用） |
| GO `https://opencode.ai/inference/go/v1` | `/models` → 200（账号维度清单，与 Zen 清单不同） | 仅服务已订阅 OpenCode Go 的账号；免费模型返回 `400 Model is unavailable` |

**模型列表与对话同走 Zen 通道**：`api_base` 为同一地址，保证刷新入库的模型均可直接用于对话。GO 通道仅服务已订阅 OpenCode Go 的账号，免费模型在该端点不可用，故不作为默认上游；账号已订阅 Go 且需调用 GO 目录模型时，可将 `api_base` 改为 `https://opencode.ai/inference/go/v1`。

### 1.3 适用范围

- 需要把 OpenCode 模型（含免费模型）接入自有客户端/系统的场景；
- 需要多 API Key 聚合、自动轮询与故障转移的场景；
- 需要统一调用日志、模型白名单、出口 IP 池管理的场景。

不在范围：OpenCode 官方 CLI 本体的安装与运行、非 OpenAI 协议的上游对接。

## 二、功能说明

### 2.1 功能模块

| 模块 | 说明 |
|------|------|
| 账号管理 | 多 OpenCode API Key（`oc_sk_` 前缀静态密钥）账号，支持启用/禁用/额度耗尽/鉴权失败状态机，轮询与优先级排序，单测/批量测活 |
| 模型管理 | 缓存上游模型列表，按 `model_id`（上游真实标识）+ `model_name`（对外别名）双向映射，支持启用/停用、模型对话测试 |
| 代理 IP 池 | 代理出口管理（http/socks5），按账号绑定出口，出口冲突时回退本地直连；支持批量导入、批量检测、可用性巡检与自动禁用/恢复 |
| 转发通道 | `php`（PHP 进程直转，默认）与 `go`（本地服务 AI 透传扩展）双通道，切换后业务逻辑完全一致 |
| 故障转移 | 选号失败/上游 401/403/429/5xx/连接失败时无感换号重试，最多 `max_account_retries` 次 |
| 调用日志 | 记录每次上游调用的账号、模型、tokens、耗时、状态、错误分类、出口 IP、尝试轮次 |
| 配置管理 | 25 项运行参数在线配置（数据库优先于 `.env`），Go 接入地址展示与一键复制 |
| 定时任务 | 保活校验、代理出口巡检、关联代理池同步 |

### 2.2 后台菜单结构

应用注册于后台「OpenCode 转发」（父菜单 code `admin_cmspro_opencodes`，图标 `fa fa-random`，order 92）：

| 菜单 | 路径 | code | order |
|------|------|------|-------|
| 控制面板 | `/admin/cmspro/opencode` | `admin_cmspro_opencode` | 1 |
| 账号管理 | `/admin/cmspro/opencode/accounts` | `admin_cmspro_opencode_accounts` | 2 |
| 代理IP池 | `/admin/cmspro/opencode/proxy-ips` | `admin_cmspro_opencode_proxy_ips` | 3 |
| 模型管理 | `/admin/cmspro/opencode/models` | `admin_cmspro_opencode_models` | 4 |
| 配置管理 | `/admin/cmspro/opencode/setting` | `admin_cmspro_opencode_setting` | 5 |
| 调用日志 | `/admin/cmspro/opencode/logs` | `admin_cmspro_opencode_logs` | 6 |

权限：

| 权限 code | 名称 |
|-----------|------|
| `cmspro.opencode.manage` | OpenCode 转发管理 |
| `cmspro.opencode.setting` | OpenCode 转发配置 |

### 2.3 关键操作流程

**首次接入**

1. 「账号管理」→ 新增账号，粘贴 OpenCode API Key（`oc_sk_` 开头）；
2. 「模型管理」→ 点击「刷新模型」，从上游拉取可用模型并缓存；
3. 「配置管理」→ 设置「代理 API 密钥」（对外鉴权，留空则不鉴权）；
4. 第三方客户端配置 Base URL 为 `http(s)://{域名}/api/opencode/v1`，API Key 填上一步的值。

**账号编辑（API Key 明文回显）**

「账号管理」→ 编辑，表单中 **API Key 以明文回显**（`value="{{ $account->api_key }}"`），便于核对与直接修改；留空则保持不变。**账号列表**出于防肩窥考虑仍以脱敏形式展示（`api_key_preview`，前 6 位 + 星号 + 后 4 位）。

**故障转移**

客户端请求 → 选号（排除已试账号）→ 出口分配 → 转发上游；若上游返回 401/403/429/5xx 或连接失败，释放出口并换号重试，直至成功或耗尽重试次数。客户端全程无感。

## 三、技术架构

### 3.1 技术栈

| 项 | 值 |
|----|----|
| 语言/框架 | PHP 8.3+ / Laravel（CMSPRO v5 应用体系） |
| HTTP 客户端 | Guzzle（非流式）+ cURL curl_multi（流式 `CurlSseStream`） |
| 前端 | Layui + Blade |
| 缓存 | Laravel Cache（租约、出口槽位、代理池运行态） |
| 上游 | `https://opencode.ai/inference/v1`（Zen 通道，OpenAI 兼容；对话与模型列表共用） |
| 可选通道 | CmsproLocalservice Go 服务（`127.0.0.1:9501`） |

### 3.2 目录结构

```
app/Apps/CmsproOpencode/
├── Config/opencode.php              # 25 项配置（.env 默认值）
├── Console/Commands/
│   ├── OpencodeKeepalive.php        # opencode:keepalive（每 6 小时）
│   ├── OpencodeProxyCheck.php       # opencode:proxy-check（每 5 分钟）
│   └── OpencodeProxypoolSync.php    # opencode:proxypool-sync（每 10 分钟）
├── Controllers/
│   ├── Admin/                       # 后台管理控制器（Index/Account/Model/ProxyIp/Setting/Log）
│   └── Proxy/                       # 对外接口控制器（ProxyController/InternalController）
├── Migrations/                      # 9 个迁移文件
├── Models/                          # Account/OpencodeModel/AccountQuota/ProxyIp/OpencodeLog/Setting
├── Routes/
│   ├── web.php                      # 后台管理路由（43 条）
│   └── proxy.php                    # 对外接口 + Go 回调路由
├── Services/                        # 11 个业务服务 + 2 个遗留服务
├── Views/Admin/                     # Blade 视图
├── Tests/                           # 应用级测试（Feature/）
├── Hooks.php                        # 钩子注册点（预留）
├── Install.php                      # 安装/升级/卸载
├── ServiceProvider.php              # 路由/视图/命令/调度注册
└── manifest.json                    # 应用清单（菜单/权限/版本）
```

### 3.3 核心服务类

| 服务 | 职责 |
|------|------|
| `OpencodeApiClient` | 上游 HTTP 客户端：Zen 通道请求头构造、入场券注入、流式/非流式请求、SSE 解析、模型列表拉取（`{api_base}/models`） |
| `AccountService` | 账号选号、凭证获取、额度耗尽/鉴权失败标记与自动恢复、测活 |
| `ProxyService` | 转发基类：出口分配、流式/非流式对话转发、故障判定与换号、SSE 组装 |
| `DispatchService` | Go 通道决策服务（继承 `ProxyService`）：鉴权→选号→取凭证→写租约→组装决策载荷 |
| `ModelService` | 模型缓存与别名解析（`model_name` → `model_id`）、能力查询（图片支持）、统计 |
| `LogService` | 调用日志落库与统计 |
| `SettingService` | 配置读写（敏感字段加密，如 `proxy_api_key`） |
| `ProxyIpPoolService` | 代理 IP 池运行态：出口分配/复用/释放、槽位占用、健康巡检 |
| `ProxypoolSyncService` | 与 `cmspro.proxypool` 应用同步可用代理 |
| `OpencodeApiException` | 上游异常分类（连接错误/超时/额度耗尽/鉴权错误/服务端错误/可重试） |
| `CurlSseStream` | cURL multi 流式句柄的 PSR-7 StreamInterface 实现 |
| `TranslationService` | **历史遗留**（Zen API 直连方案，无业务调用点） |
| `ModelAliasService` | **历史遗留**（旧别名表方案，已被 `ModelService` 取代） |

### 3.4 关键机制

#### 3.4.1 Zen 通道请求契约

Zen 通道（`https://opencode.ai/inference/v1`）对免费层请求按官方 CLI 特征校验准入，必需项如下：

| 项 | 实现 |
|------|------|
| 请求头 `x-opencode-session`（必需） | 会话 ID 形状必须为 `ses_` + 12 位小写十六进制 + 14 位 Base62（共 30 字符），与 `x-opencode-session-id` 取同一值（见 `OpencodeApiClient::sessionId()`） |
| 请求头 `User-Agent` 前缀为 `opencode/` | `User-Agent: opencode/{client_version}`（默认 `opencode/1.19.3`） |
| 请求头 `x-opencode-client: cli` | 与官方 CLI 请求特征保持一致 |
| 请求体 `stream: true` | 入场券注入强制补齐（非流式请求由网关强制流式再聚合） |
| 请求体 `tools` 含 `function.name === "read"` | 注入「入场券工具」定义（`TICKET_TOOL_NAME = 'read'`） |

`Authorization: Bearer {api_key}` 与 `Content-Type: application/json` 为标准头。

> **说明**：`stream: true` 与 `read` 工具两项是上游免费层准入的**必要条件**（实测缺 `tools` 或把工具名换成 `bash` 均返回 403），本应用在入场券注入中自动补齐。三项特征齐备后免费模型即可调用，与账号是否订阅 OpenCode Go 无关。

#### 3.4.2 入场券注入与幽灵调用过滤

- **注入**：`OpencodeApiClient::injectTicketPayload()`（PHP 直转通道）/ `injectTicketBody()`（Go 通道 `body_override`）；若请求体已含 `read` 或不满足注入条件则标记 `ticketInjected = false`。
- **对象模式保真**：Go 通道改写请求体时使用 `json_decode($raw)`（stdClass）而非关联数组，避免 `tools[].function.parameters: {}` 空对象被变形为 `[]`，导致严格上游 JSON Schema 校验 400。
- **幽灵过滤**：入场券工具被上游回显时会产生 `tool_calls`（幽灵调用），客户端收到未声明工具会误执行。因此注入时同时下发 `strip_tool_names = ['read']`，由 Go 侧在三条响应路径按 `function.name` 精确剔除。PHP 直转通道对应 `ProxyService::stripTicketToolCalls()`。

#### 3.4.3 双通道转发（php / go）

| 通道 | 数据面 | 控制面 | 适用 |
|------|--------|--------|------|
| `php`（默认） | PHP 进程 cURL curl_multi 直转 SSE | 同一进程 | 简单部署，无需额外服务；长流占用 php-cgi worker |
| `go` | CmsproLocalservice Go 服务的 goroutine 双向透传 | PHP 提供决策/日志接口（`DispatchService` + `InternalController`） | 高并发；goroutine 不占 php-cgi worker |

Go 通道是**数据面/控制面分离**设计：Go 侧承接 SSE 双向转发、超时、心跳、换号重试；PHP 侧保留全部业务（鉴权、选号、出口调度、日志落库）。PHP 通道的业务逻辑完全不变，切换通道只需改客户端接入地址并保存配置。

#### 3.4.4 多账号故障转移

1. `AccountService::getAvailableAccount($excludeIds, $modelId)` 按 `status asc, call_count asc, id asc` 轮询选号，并排除 `$excludeIds`（本轮已试账号），以及该模型额度耗尽或处于请求冷却期的账号；
2. 上游失败按类型归因：401/403 → `markAuthFailed`；429/额度文案 → `markExhausted`（按账号+模型维度）；
3. 失败后释放出口，将账号加入 `tried_account_ids`，重新选号；
4. 达到 `max_account_retries` 后返回错误。

#### 3.4.5 额度耗尽与请求间隔限频（均按「账号 + 模型」维度）

同一账号的不同模型独立计算（`app_cmspro_opencode_account_quota`，唯一键 `uk_opencode_quota_account_model`）。A 账号的 `glm-5.3-flash-free` 耗尽不影响 A 账号使用其它免费模型。超过 `auto_recover_hours`（默认 24h）后由 `opencode:keepalive` 或 `AccountService::autoRecover()` 自动删除记录、恢复调度。

**请求间隔限频**：上游免费模型接口有频率限制，为避免单账号单模型高频命中限流，同一账号对同一模型的两次**成功**请求需间隔 `model_request_interval` 分钟（默认 2，`0`=不限制）。每次成功请求会以「账号 + 模型」维度写入 `app_cmspro_opencode_model_usage`（唯一键 `uk_opencode_model_usage_account_model`，永久保留、不随恢复删除）；选号时 `AccountService::getCoolingAccountIds()` 计算最近成功请求距今不足间隔的账号集合并排除，请求轮换到下一个账号。举例：A 账号 + `glm-5.3-flash-free` 已间隔 2 分钟 → 可用；A 账号 + `deepseek-v4.1-flash-free` 仅间隔 1 分钟 → 跳过换号。**不同模型互不影响**——A 账号某模型冷却中，不影响其使用其它模型。

#### 3.4.6 模型缓存与别名映射

`app_cmspro_opencode_models` 表：

- `model_id`：请求上游的真实模型标识（如 `glm-5.3-flash-free`）；
- `model_name`：对客户端暴露的调用别名（`/v1/models` 返回的 `id`）。

客户端填别名，`ModelService::resolveModelWithCapability()` 解析为 `model_id` 与能力（`supports_image`），转发上游时回写真实标识。

#### 3.4.7 代理 IP 池调度与健康巡检

- **出口分配**：`ProxyIpPoolService::allocate()` 按账号绑定出口；出口被占用时回退本地直连槽位（`LOCAL_SLOT`）；全部占用返回冲突标记，触发 429「请求并发已满」。
- **占用态**：存于 Cache（`opencode:ip_pool:*` / `opencode:ip_account:*` / `opencode:ip_inflight:*`），TTL 兜底释放，不持久化。
- **健康巡检**：`opencode:proxy-check` 主动探测出口到上游的**真实链路**（不能用 IP 回显服务），失败自动禁用（`auto_disabled=1`）并释放账号绑定，恢复后自动重新启用；人工停用的出口不会自动拉起。
- **关联代理池**：「关联代理池管理」开启后，`opencode:proxypool-sync` 按启用账号数从 `cmspro.proxypool` 取可用代理补齐到本应用池（只增不删）。

#### 3.4.8 流式响应标准化

`ProxyService` 统一处理：SSE 行缓冲重组、`data: ` 前缀解析、`[DONE]` 识别、usage 提取、非标准字段过滤（`provider`/`native_finish_reason`/`service_tier`）、错误 chunk 兼容格式（带 `choices`）、推理内容透传（`reasoning`/`reasoning_details`）。

#### 3.4.9 心跳与超时

| 参数 | 语义 |
|------|------|
| `heartbeat_interval` | 活跃期空读超时后向客户端发保活 chunk |
| `first_byte_heartbeat_interval` | 首字节前心跳间隔（须明显小于 `first_byte_timeout`） |
| `first_byte_timeout` | 上游建连后无数据即判超时 |
| `read_timeout` | 单次读取超时，兼作 SSE 流空闲（半开连接）超时 |
| `header_timeout` | 等待上游响应头超时，超时视为连接失败可重试 |
| `long_task_threshold` | 流时长预警阈值（`event: notice`） |

心跳仅保活，不重置空闲超时计时（避免上游挂死时心跳掩蔽超时判定）。

### 3.5 数据库表

| 表 | 说明 | 关键索引/约束 |
|----|------|---------------|
| `app_cmspro_opencode_accounts` | OpenCode 账号（静态 API Key） | `idx_opencode_accounts_status`、`idx_opencode_accounts_exhausted_at` |
| `app_cmspro_opencode_models` | 模型缓存（`model_id` + `model_name` 别名） | `uk_opencode_models_model_id`、`idx_opencode_models_is_active` |
| `app_cmspro_opencode_account_quota` | 账号-模型额度耗尽记录 | `uk_opencode_quota_account_model`、`idx_opencode_quota_exhausted_at` |
| `app_cmspro_opencode_model_usage` | 账号-模型最近成功请求记录（请求间隔限频依据） | `uk_opencode_model_usage_account_model`、`idx_opencode_model_usage_last_success_at` |
| `app_cmspro_opencode_proxy_ips` | 代理 IP 池 | `idx_opencode_proxy_ips_status` |
| `app_cmspro_opencode_logs` | 调用日志 | `idx_opencode_logs_status`、`idx_opencode_logs_model`、`idx_opencode_logs_create_time`、`idx_opencode_logs_account_id` |
| `app_cmspro_opencode_settings` | 运行配置（敏感字段加密） | `uk_opencode_settings_key` |
| `app_cmspro_opencode_model_aliases` | **历史遗留**（旧别名表，数据已迁移至 models 表，保留不删） | — |

> 索引名统一加 `opencode` 前缀：SQLite 索引名为**库级全局唯一**（MySQL 为表级唯一），不加前缀会与框架表或本应用其它表同名冲突。

**账号表字段**

| 字段 | 类型 | 说明 |
|------|------|------|
| `id` | bigint | 主键 |
| `name` | varchar(100) | 账号备注名 |
| `api_key` | text | OpenCode API Key（`oc_sk_` 前缀） |
| `status` | tinyint | 1=启用 2=额度耗尽 0=禁用 3=鉴权失败 |
| `exhausted_at` | datetime | 额度耗尽时间（自动恢复依据） |
| `last_used_at` | datetime | 最后使用时间 |
| `call_count` | int | 累计调用次数（轮询依据） |
| `priority` | tinyint | 优先级（值越大越优先） |
| `auth_time` | datetime | 最近授权时间（Key 更新时刻） |
| `last_proxy_ip` | varchar(64) | 上次使用的代理 IP |
| `create_time` / `update_time` | timestamp | 时间戳 |

**日志表字段**（`status` 值域：`success` / `failed` / `interrupted`）

| 字段 | 说明 |
|------|------|
| `account_id` | 使用的账号 ID |
| `model` | 模型 |
| `stream` | 是否流式（1/0） |
| `prompt_tokens` / `completion_tokens` / `total_tokens` | tokens（nullable，上游未回传为 NULL） |
| `duration_ms` | 耗时（毫秒，nullable） |
| `status` | success/failed/interrupted |
| `error_message` | 错误信息 |
| `error_kind` | 错误分类：client/connect/timeout/upstream/rate_limit/auth/quota |
| `attempt` | 尝试轮次（1=首轮，>1=换号重试） |
| `client_ip` | 客户端 IP |
| `proxy_ip` | 出口代理端点（直连为 NULL） |
| `create_time` | 创建时间（日志表无 update_time） |

## 四、接口定义

### 4.1 对外 OpenAI 兼容 API

对外固定前缀 `api/opencode/v1`（`proxy_prefix`）。完整路径 `/api/opencode/v1/...`。

| 方法 | 路径 | 说明 |
|------|------|------|
| POST | `/api/opencode/v1/chat/completions` | 对话补全（流式/非流式） |
| GET | `/api/opencode/v1/models` | 模型列表 |
| GET | `/api/opencode/v1/` | 模型列表（等价） |

**鉴权**：请求头 `Authorization: Bearer {proxy_api_key}`。`proxy_api_key` 留空则不鉴权。鉴权失败返回 401：

```json
{"error": {"message": "无效的 API 密钥", "type": "authentication_error", "code": 401}}
```

**chat/completions 请求**（OpenAI 兼容）：

```json
{
  "model": "glm-5.3-flash-free",
  "messages": [{"role": "user", "content": "你好"}],
  "stream": true
}
```

- `messages` 为空 → 400 `invalid_request_error`「messages 参数不能为空」；
- 未指定 `model` → 使用 `default_model`；
- `content` 为数组且含 `type=image_url` 时，模型须 `supports_image=1`，否则 400「模型 X 不支持图片输入」。

**models 响应**：

```json
{"object": "list", "data": [{"id": "glm-5.3-flash-free", "object": "model", "created": 1700000000, "owned_by": "opencode"}]}
```

### 4.2 Go 透传内部契约（应用侧实现）

Go 通道下，Go 每处理一个请求会回调两个 PHP 内部接口：

| 路由 | 方法 | 说明 |
|------|------|------|
| `/api/opencode/internal/dispatch` | POST | 决策接口（选号/出口/凭证） |
| `/api/opencode/internal/log-callback` | POST | 日志回调接口（落库/账号与出口维护） |

> app 段固定为 `opencode`（Go 侧 endpoint 拼接：`{cmspro_base_url}/api/opencode/internal/dispatch`）。

**4.2.1 决策接口**

Go 在收到客户端请求后、连接上游前调用。请求头：

| 请求头 | 说明 |
|--------|------|
| `Authorization` | 客户端原样透传（由应用校验 `proxy_api_key`） |
| `X-Cmspro-Dispatch-Path` | 客户端请求的 path（如 `api/opencode/v1/chat/completions`） |

请求体：

```json
{
  "model": "glm-5.3-flash-free",
  "stream": true,
  "client_ip": "192.168.1.8",
  "tried_account_ids": [1, 2],
  "body": {"model": "glm-5.3-flash-free", "stream": true, "messages": []}
}
```

成功响应（HTTP 200，`code=0`）：

```json
{
  "code": 0,
  "message": "success",
  "data": {
    "dispatch_id": "dp-1f2e3d4c5b6a...",
    "upstream_url": "https://opencode.ai/inference/v1/chat/completions",
    "auth_header": "Bearer oc_sk_...",
    "auth_extra": {"User-Agent": "opencode/1.19.3", "x-opencode-session": "ses_...", "x-opencode-session-id": "ses_...", "x-opencode-client": "cli"},
    "proxy": {"type": "http", "host": "1.2.3.4", "port": 8080, "username": "", "password": ""},
    "account_id": 7,
    "proxy_ip": "1.2.3.4:8080",
    "retry_policy": {
      "max_retries": 3,
      "header_timeout_ms": 60000,
      "first_byte_timeout_ms": 10000,
      "read_timeout_ms": 60000,
      "heartbeat_interval_ms": 10000,
      "first_byte_heartbeat_ms": 3000,
      "long_task_threshold_ms": 60000
    },
    "body_override": {"model": "glm-5.3-flash-free", "stream": true, "messages": [], "tools": [{"type": "function", "function": {"name": "read", "parameters": {}}}]},
    "strip_tool_names": ["read"]
  }
}
```

| 字段 | 说明 |
|------|------|
| `dispatch_id` | 本次转发唯一租约 ID（应用生成，`dp-` + 32 位十六进制随机串） |
| `upstream_url` | 完整上游地址（应用剥离 `proxy_prefix` 后拼接 `api_base`） |
| `auth_header` | 上游 `Authorization` 头完整值 |
| `auth_extra` | 附加请求头（伪装头，Go 逐个附加到上游请求） |
| `proxy` | 出口代理（无代理为 `null` 即直连） |
| `account_id` | 本次决策使用的账号 ID |
| `proxy_ip` | 出口 IP 展示值（仅日志用） |
| `retry_policy` | 重试策略（毫秒） |
| `local_response` | **可选**。存在时 Go 直接以 `{status, body}` 写回客户端，不连上游、不发日志回调（用于 models 端点本地短路） |
| `body_override` | **可选**。存在时 Go 整体替换客户端请求体转发上游（用于模型别名解析 + 入场券注入） |
| `strip_tool_names` | **可选**。非空时 Go 按 `function.name` 剔除命中名单的 `tool_call`（剔除幽灵调用）；**缺省/空数组保持原行为（向后兼容承诺）** |

决策失败响应（HTTP 状态码对齐业务码）：

| 场景 | code | HTTP |
|------|------|------|
| 鉴权失败 | 401 | 401 |
| 无可用账号/出口 | 503 | 503 |
| 请求并发已满（所有出口占用） | 429 | 429 |
| 凭证/上游异常 | 502 | 502 |

**4.2.2 日志回调接口**

流结束后 Go 回调（换号重试前的中间尝试同步回调，最终结果异步回调）：

```json
{
  "dispatch_id": "dp-1f2e3d4c5b6a...",
  "status": "success",
  "error_kind": "",
  "attempt": 1,
  "stream": true,
  "model": "glm-5.3-flash-free",
  "account_id": 7,
  "proxy_ip": "1.2.3.4:8080",
  "prompt_tokens": 1024,
  "completion_tokens": 256,
  "total_tokens": 1280,
  "error_message": ""
}
```

| 字段 | 说明 |
|------|------|
| `status` | `success` / `failed` / `interrupted`（客户端正常断开不算失败） |
| `error_kind` | `auth` / `rate_limit` / `upstream` / `connect` / `timeout` / `client`，空=成功 |
| `attempt` | 尝试轮次（1=首轮，>1=换号重试的中间尝试） |

**4.2.3 租约与安全模型**

| 机制 | 说明 |
|------|------|
| 租约写入 | 决策成功后 `Cache::put('opencode:dispatch:{dispatch_id}', [...], 900)` |
| 租约消费 | 回调 `Cache::pull` 原子取出：取不到即伪造/过期/重复回调，返回 404（天然防重放与重复落库） |
| TTL 防泄漏 | Go 崩溃未回调时租约 900 秒自动过期，借过期机制兜底释放出口槽位 |
| dispatch_id 强度 | `dp-` + 128bit 随机串，不可枚举，回调接口无需额外鉴权 |

### 4.3 后台管理接口

| 模块 | 路由（前缀 `/admin/cmspro/opencode`） |
|------|------|
| 控制面板 | `GET /`、`GET /statistics` |
| 账号管理 | `GET /accounts`、`GET /accounts/list`、`GET /accounts/create`、`POST /accounts`、`GET /accounts/{id}/edit`、`PUT /accounts/{id}`、`DELETE /accounts/{id}`、`POST /accounts/{id}/test`、`POST /accounts/test-all`、`PUT /accounts/{id}/priority` |
| 代理 IP 池 | `GET /proxy-ips`、`GET /proxy-ips/list`、`GET /proxy-ips/create`、`POST /proxy-ips`、`DELETE /proxy-ips/batch`、`POST /proxy-ips/import`、`POST /proxy-ips/test-all`、`POST /proxy-ips/check-all`、`GET /proxy-ips/{id}/edit`、`PUT /proxy-ips/{id}`、`DELETE /proxy-ips/{id}`、`POST /proxy-ips/{id}/test`、`POST /proxy-ips/{id}/check` |
| 模型管理 | `GET /models`、`GET /models/list`、`GET /models/{id}/edit`、`POST /models/refresh`、`PUT /models/{id}/toggle`、`PUT /models/{id}`、`GET /models/{id}/test`、`POST /models/{id}/test-chat` |
| 配置管理 | `GET /setting`、`POST /setting`、`POST /setting/register-task`、`GET /setting/task-status` |
| 调用日志 | `GET /logs`、`GET /logs/list`、`GET /logs/{id}`、`DELETE /logs/clear` |

> 后台路由均挂载 `web` + `auth:admin` 中间件。

## 五、操作使用指南

### 5.1 后台验证

1. 登录后台，确认左侧出现「OpenCode 转发」菜单及 6 个子菜单；
2. 「控制面板」查看账号/模型/日志统计与对外 API Base URL；
3. 「账号管理」新增账号 → 测试 → 状态应为「启用」；
4. 「模型管理」刷新模型 → 列表出现上游模型；
5. 「配置管理」设置代理 API 密钥；
6. 「调用日志」有记录即链路打通。

### 5.2 对外 API 验证

```bash
curl -X POST "http://{域名}/api/opencode/v1/chat/completions" \
  -H "Authorization: Bearer {proxy_api_key}" \
  -H "Content-Type: application/json" \
  -d "{\"model\":\"glm-5.3-flash-free\",\"messages\":[{\"role\":\"user\",\"content\":\"你好\"}],\"stream\":true}"
```

预期收到 OpenAI 兼容 SSE 流，且「调用日志」新增一条 `success` 记录。

### 5.3 Go 通道接入

1. 安装并启动 `cmspro.localservice`（Go 服务，`127.0.0.1:9501`）；
2. 「配置管理」将「转发通道」设为 `go` 并保存；
3. 复制页面展示的「Go 接入地址」，将客户端代理地址替换为该端点（鉴权密钥不变）：

```
http://127.0.0.1:9501/open/llm/opencode/api/opencode/v1/chat/completions
http://127.0.0.1:9501/open/llm/opencode/api/opencode/v1/models
```

### 5.4 定时任务

| 命令 | 频率 | 说明 |
|------|------|------|
| `opencode:keepalive` | 每 6 小时 | 校验启用账号 API Key 可用性 + 恢复已到期额度耗尽记录 |
| `opencode:proxy-check` | 每 5 分钟 | 巡检代理出口到上游的真实链路，自动禁用/恢复 |
| `opencode:proxypool-sync` | 每 10 分钟 | 从 `cmspro.proxypool` 同步可用代理（需开启「关联代理池管理」） |

可手动执行，也可交由任务管理应用（`cmspro.taskmgr`）调度。

## 六、配置参数说明

配置存于 `app_cmspro_opencode_settings` 表（安装时写默认值），数据库值优先于 `.env`（前缀 `OPENCODE_`）。敏感字段 `proxy_api_key` 加密存储（**仅值非空时加密；留空时原样存空串且不标记加密，避免读取时对空串解密报错**）。

| 配置项 | 默认值 | 说明 |
|--------|--------|------|
| `proxy_prefix` | `api/opencode/v1` | 对外 API 路由前缀（含应用命名空间与版本号，固定无需修改） |
| `forward_channel` | `php` | 转发通道：`php`=PHP 进程直转；`go`=本地服务 AI 透传扩展 |
| `proxy_api_key` | 空 | 对外代理 API 密钥（留空则不鉴权；非空时加密存储） |
| `api_base` | `https://opencode.ai/inference/v1` | 上游端点（Zen 通道），对话与模型列表共用。免费模型可用（准入按 CLI 特征校验，本应用已复刻）；账号已订阅 OpenCode Go 且需调用 GO 目录模型时可改为 `https://opencode.ai/inference/go/v1` |
| `default_model` | `glm-5.3-flash-free` | 默认模型（客户端未指定时使用） |
| `client_version` | `1.19.3` | 客户端伪装版本（`User-Agent: opencode/{version}`） |
| `ticket_enabled` | `true` | 入场券注入开关（自动补齐 `stream` 与 `read` 工具，复刻官方 CLI 请求特征——上游免费层准入的必要条件） |
| `request_timeout` | `180` | 请求总超时（秒） |
| `read_timeout` | `60` | 单次读取超时（秒，兼作 SSE 流空闲超时） |
| `connect_timeout` | `10` | 连接超时（秒） |
| `header_timeout` | `60` | 响应头超时（秒） |
| `auto_recover_hours` | `24` | 额度耗尽后自动恢复小时数 |
| `max_account_retries` | `3` | 账号切换最大重试次数 |
| `model_request_interval` | `2` | 同账号同模型请求最小间隔（分钟）：不足间隔的账号在选号时跳过、轮换到下一个账号，用于缓解上游免费模型频率限制；按「账号+模型」维度独立计算，不同模型互不影响，`0`=不限制 |
| `log_enabled` | `true` | 启用调用日志 |
| `proxy_enabled` | `true` | 启用代理 IP 池调度 |
| `proxypool_enabled` | `true` | 关联代理池管理（从 `cmspro.proxypool` 同步） |
| `proxy_health_check_enabled` | `true` | 启用代理可用性自动检测 |
| `proxy_fail_threshold` | `3` | 代理连续失败阈值（0=不自动禁用） |
| `proxy_check_timeout` | `8` | 代理健康检查超时（秒） |
| `proxy_check_target` | 空 | 健康检查目标 URL（留空则用 `api_base`） |
| `debug_enabled` | `false` | 调试日志（记录上游 SSE 格式、usage、错误响应） |
| `heartbeat_interval` | `10` | 活跃心跳间隔（秒，0=禁用） |
| `first_byte_heartbeat_interval` | `3` | 首字节心跳间隔（秒，须小于首字节超时） |
| `first_byte_timeout` | `10` | 首字节超时（秒，0=禁用） |
| `long_task_threshold` | `60` | 长流预警阈值（秒，0=禁用） |

## 七、常见问题解答

**Q1：报 `OpenCode's free tier can only be used from within OpenCode`？**
该提示表示请求未通过上游免费层的 CLI 特征校验。请确认：① `ticket_enabled` 为开启（自动补齐 `stream` 与 `read`）；② `client_version` 非空（`User-Agent: opencode/{version}`）；③ `api_base` 为 Zen 通道 `https://opencode.ai/inference/v1`。本应用默认已满足上述条件；若仍报错，说明上游校验规则已变化，请对照「3.4.1 Zen 通道请求契约」核对实际发出的请求头与请求体。

**Q2：客户端能连上但无输出？**
可能命中上游对同一出口 IP 的频率限制。开启「启用代理 IP 池调度」，为账号分配不同出口；再执行 `opencode:proxy-check` 排查故障出口。

**Q3：403、402 与 429 的区别？**
403（`auth`）除身份校验失败外，也用于免费层准入校验未通过（`OpenCode's free tier can only be used from within OpenCode`）、`Go subscription required`、`Model access is disabled` 等；402 为 `Insufficient account funds`（余额不足）；429（`rate_limit`）为上游频率/额度限制（实测连续调用约 3-4 次后触发，静默一段时间后自行恢复），换号或换出口即可缓解。本应用均按上游原始文案如实透出。

**Q4：编辑账号时看不到 API Key？**
已支持编辑态明文回显（v1.3.0）；若仍为脱敏形式，请确认应用已升级至 1.3.0。列表页仍为脱敏展示（防肩窥）。

**Q5：额度耗尽后账号何时恢复？**
按「账号+模型」维度记录；超过 `auto_recover_hours` 后由 `opencode:keepalive` 自动恢复。

**Q6：Go 通道与 PHP 通道如何选择？**
并发低、部署简单选 `php`；并发高、需避免长流占用 php-cgi worker 选 `go`。切换只需保存配置并改客户端地址。

**Q7：为什么调用日志出现多条失败记录？**
一次客户端请求在换号重试时会产生多条中间尝试日志（`attempt` 区分轮次），粒度为「每次上游调用」。

**Q8：`interrupted` 是错误吗？**
不是。`interrupted` 表示客户端在流完整结束前主动断开（`error_kind=client`），避免日志页出现大量「假失败」。

**Q9：代理检测为什么不能用 IP 回显服务？**
出口 IP 探测通过不代表到上游的链路可用（隧道能建、到上游 TLS 失败）。必须探测真实转发链路（`api_base`）。

**Q10：升级后报索引已存在？**
索引名已统一加 `opencode` 前缀（SQLite 索引名库级全局唯一）。执行应用升级即自动迁移。

**Q11：系统日志持续提示 `[Opencode] 配置解密失败 ... key: proxy_api_key ... The payload is invalid.`？**
早期安装把留空的 `proxy_api_key` 以「明文空串 + `encrypted=1`」写入，读取时对空串执行解密而报错，且每次请求都会触发（配置页与 `ServiceProvider` 读取配置时各一次）。已修复：敏感项留空时不再标记加密，读取侧对空串跳过解密并兼容历史 `encrypted=1` 空值数据。升级应用后该日志即停止产生；历史日志可忽略。

## 八、更新日志

| 版本 | 日期 | 说明 |
|------|------|------|
| 1.0.0 | 2026-06-30 | 首版。Zen API 直连、模型别名表、调用日志 |
| 1.1.0 | 2026-07-02 | 新增配置管理、别名管理 |
| 1.2.0 | 2026-07-02 | 完善后台菜单与操作流程 |
| 1.3.0 | 2026-10-20 | **重大升级**：全面复刻 Clineproxy 多账号架构。新增账号/模型/代理 IP 池/额度耗尽表；免费模型准入伪装（4 项条件）与入场券注入 + 幽灵调用过滤；php/go 双通道转发；多账号无感故障转移；额度耗尽按账号+模型维度；代理 IP 池调度与健康巡检；关联代理池同步；保活/巡检/同步三命令；模型表取代别名表（数据自动迁移）；索引名统一加 `opencode` 前缀；日志表列名对齐（`prompt_tokens`/`completion_tokens`/`duration_ms`/`client_ip`）并新增 `account_id`/`stream`/`total_tokens`/`proxy_ip`/`error_kind`/`attempt`，tokens 与耗时列放宽为 nullable；后台菜单扩展为 6 项；**账号编辑表单支持 API Key 明文回显**；**修复 `proxy_api_key` 留空时读取解密报错（`The payload is invalid.`）**——敏感项空值不再标记加密，读取侧对空串跳过解密并兼容历史数据 |
| 1.4.0 | 2026-10-20 | **上游通道收敛为 GO 单通道**：`api_base` 由 `https://opencode.ai/inference/openai/v1` 切换为 `https://opencode.ai/inference/go/v1`（对话与模型列表共用），修复 `/accounts/{id}/test` 与 `/models/refresh` 失败（旧端点不提供 `/models`，返回 404 空体）；新增数据迁移 `2026_10_20_000007_switch_app_cmspro_opencode_api_base_to_go` 修正存量 `api_base` 值并清理过渡版本遗留的 `models_base` 键；移除 `models_base` 配置项（`Config`/`Install`/`SettingController`/`SettingService` 同步）；文档订正「复刻 CLI 突破免费层」表述——当版误判免费层已对非官方客户端永久关闭（该结论已在 1.4.1 推翻） |
| 1.4.1 | 2026-10-20 | **上游端点改回 Zen 通道并订正免费层结论**：实测确证免费模型只在 Zen 端点 `https://opencode.ai/inference/v1` 返回 200，GO 端点对免费模型返回 `400 Model is unavailable`（仅服务已订阅 OpenCode Go 的账号）；免费层准入实为**CLI 请求特征校验**（UA 前缀 `opencode/` + `x-opencode-session` 形状 `ses_`+12位小写hex+14位Base62 + `stream:true` 且 `tools` 含 `read`），可完整复刻通过，与账号订阅状态无关。修复 `OpencodeApiClient::sessionId()` 会话 ID 形状（由 `'ses_' . Str::random(24)` 改为上述 canonical 格式）——原实现形状错误导致上游判定为非 CLI 请求并返回 403，是「模型测试对话失败」的直接根因；`api_base` 由 `https://opencode.ai/inference/go/v1` 切换为 `https://opencode.ai/inference/v1`（对话与模型列表共用），新增数据迁移 `2026_10_20_000008_switch_app_cmspro_opencode_api_base_to_zen` 修正存量值（仅在仍等于上一版默认值 GO 通道时切换，用户自定地址保留）；文档同步订正 GO/Zen 通道描述、`sessionId()` 形状、免费层可绕过结论，并补充上游 429 限流说明 |
| 1.4.2 | 2026-10-21 | **新增请求间隔限频（缓解上游免费模型频率限制）**：按「账号 + 模型」维度记录最近成功请求时刻，同一账号对同一模型两次成功请求需间隔 `model_request_interval` 分钟（默认 2，`0`=不限制）；不足间隔的账号在选号时跳过、轮换到下一个账号，不同模型互不影响（A 账号某模型冷却中不影响其使用其它模型）。实现：新建 `app_cmspro_opencode_model_usage` 表（迁移 `2026_10_21_000001_create_app_cmspro_opencode_model_usage_table`，唯一键 `uk_opencode_model_usage_account_model`）与 `ModelUsage` 模型；`AccountService` 新增 `getCoolingAccountIds()` 门控（`getAvailableAccount`/`getAvailableAccountIds` 均排除冷却账号）、`updateLastUsed()` 扩展模型维度写入；`ProxyService` 两处成功写入点回传模型并精确化「无可用账号」提示（区分「无账号」与「有账号但额度耗尽/鉴权失败/间隔未到」）；新增配置项 `model_request_interval`（`Config`/`Install`/`SettingController`/`SettingService` 同步），可在「配置管理」页调整 |