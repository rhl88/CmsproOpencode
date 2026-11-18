# CmsPro-OpenCode 转发代理-使用指南

> 版本：2.1.2 | 更新日期：2026-10-21
> 应用版本：1.4.2 | 应用 ID：cmspro.opencode

---

## 一、环境要求

| 项目 | 要求 |
|------|------|
| 系统 | CmsPro v5.0.0+ |
| PHP | >= 8.3 |
| PHP 扩展 | cURL（流式透传基于 `curl_multi` + `CURLOPT_WRITEFUNCTION` 回调） |
| 数据库 | MySQL（`app_cmspro_opencode_*` 业务表） |
| 网络 | 可访问 OpenCode 上游 `https://opencode.ai/inference/v1`（Zen 通道） |
| 依赖应用 | 无（以下均为可选） |

可选依赖：

| 可选应用 | 用途 | 缺失时表现 |
|----------|------|-----------|
| `cmspro.localservice`（本地服务） | Go 通道（AI 透传扩展）依赖其 Go 服务 | 「转发通道」开关置灰，无法切换到 Go |
| `cmspro.proxypool`（代理池管理） | 「关联代理池管理」从此应用同步可用代理 | 「关联代理池管理」开关不可开启 |
| `cmspro.taskmgr`（任务管理） | 将保活命令注册为可视化定时任务 | 定时任务卡片不展示，仍由 Laravel 调度器执行 |

---

## 二、安装

### 2.1 安装步骤

1. 将应用目录放置于 `app/Apps/CmsproOpencode/`。
2. 在 CmsPro 后台「应用管理」中安装本应用。
3. 安装过程自动完成：
   - 执行全部数据库迁移（9 个迁移文件）；
   - 写入 25 项默认配置（通过 `SettingService` 写入，敏感字段自动加密）。

### 2.2 安装后检查

- 后台出现「OpenCode 转发」菜单（含控制面板 / 账号管理 / 代理IP池 / 模型管理 / 配置管理 / 调用日志 共 6 个子菜单）。
- 对外 API `/api/opencode/v1/*` 可访问。

> 卸载应用会回滚业务数据表并清空缓存，账号、模型、日志等数据全部删除，请提前备份。

---

## 三、功能验证

### 3.1 后台验证

| 验证项 | 操作 | 预期结果 |
|--------|------|----------|
| 控制面板 | OpenCode 转发 → 控制面板 | 展示今日/累计调用统计、账号状态、模型统计、最近日志，并展示对外 API 的 Base URL |
| 账号管理 | OpenCode 转发 → 账号管理 | 账号增删改查（OpenCode 使用长期有效的静态 API Key，无 OAuth 授权流程）、优先级设置、单测/批量测活、占用出口展示 |
| 代理 IP 池 | OpenCode 转发 → 代理IP池 | 代理服务器增删改查（http/https/socks4/socks4a/socks5/socks5h，用户名/密码认证）、订阅链接批量导入、连通性测试（单测/批量，返回出口 IP）、可用性巡检（探测到上游的真实链路，不可用即自动禁用）、占用状态展示 |
| 模型管理 | OpenCode 转发 → 模型管理 | 模型列表、「刷新模型」从上游拉取可用模型、别名（`model_name`）编辑、启用/停用、图片能力开关；模型名称右侧「对话图标」可弹出对话测试窗（走真实生产链路验证模型可用性，流式输出） |
| 配置管理 | OpenCode 转发 → 配置管理 | 25 项运行时配置管理、转发通道切换、Go 通道接入地址展示与一键复制、保活任务注册到任务管理 |
| 调用日志 | OpenCode 转发 → 调用日志 | 调用记录查询（按状态/模型/账号/日期筛选）、详情、清空 |

**账号编辑态 API Key 明文回显**：账号管理 → 编辑，表单中 **API Key 以明文回显**（便于核对与直接修改，留空则保持不变）；**列表页**出于防肩窥考虑仍以脱敏形式展示（前 6 位 + 星号 + 后 4 位）。

### 3.2 对外 API 验证

对外 OpenAI 兼容 API（完整路径 `/api/opencode/v1/*`，前缀由 `proxy_prefix` 配置决定）：

| 验证项 | 接口 | 预期结果 |
|--------|------|----------|
| 对话补全 | `POST /api/opencode/v1/chat/completions` | 返回 OpenAI 兼容响应（支持流式/非流式） |
| 模型列表 | `GET /api/opencode/v1/models` | 返回模型列表 |
| 根路径 | `GET /api/opencode/v1/` | 兼容根路径访问，返回模型列表 |

**鉴权**：请求头携带 `Authorization: Bearer {proxy_api_key}`。`proxy_api_key` 留空则不鉴权；配置后缺失或错误返回 401。

### 3.3 客户端对接验证

第三方客户端（Trae、Cursor、Cline 等）配置 OpenAI 兼容提供商：

- **Base URL**：`http://your-site.com/api/opencode/v1`
- **API Key**：后台配置的代理 API 密钥（留空则不鉴权，可填任意值）
- **模型**：模型列表中展示的模型名或别名

```bash
curl -X POST http://your-site.com/api/opencode/v1/chat/completions \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -d '{
    "model": "glm-5.3-flash-free",
    "messages": [{"role": "user", "content": "你好"}],
    "stream": true
  }'
```

调用成功后，「调用日志」会新增一条 `success` 记录。

### 3.4 Go 通道（AI 透传扩展）

本地并行多个 AI 对话时，PHP 直转会让长 SSE 流占满 php-cgi 进程池。可切换到 Go 通道：SSE 流由「本地服务」应用（`cmspro.localservice`）的 Go 服务承接（goroutine 不占 PHP 进程），鉴权、选号、出口调度、日志、账号维护仍由本应用 PHP 侧完成，功能与 PHP 通道完全一致。

**开启步骤**：

1. 前往应用市场安装并启用「本地服务」应用（`cmspro.localservice`），并确认其 Go 服务已启动（在线）。
2. 进入本应用「配置管理」，将「转发通道」开关切换为 Go 并保存（本地服务未安装/未启用时开关禁用并提示引导安装）。
3. 在「Go 通道接入」卡片点击「一键复制」，将客户端（Trae/Cline/Cursor 等）的代理地址替换为复制的 Go 端点，例如：

```
http://127.0.0.1:9501/open/llm/opencode/api/opencode/v1/chat/completions
```

4. 客户端 API Key 与 PHP 通道相同（`proxy_api_key`），无需更改；验证方式同 3.2 节（地址换为 Go 端点）。

**切回 PHP 通道**：将客户端地址改回 `http://your-site.com/api/opencode/v1`，并将「转发通道」开关切回 PHP 即可，两者互不影响。切换仅为客户端接入地址与配置开关的变更，无需重启服务。

### 3.5 定时任务

| 命令 | 频率 | 说明 |
|------|------|------|
| `opencode:keepalive` | 每 6 小时 | 校验所有启用账号的 API Key 可用性（被吊销则置「鉴权失败」），并恢复已到期的「账号+模型」额度耗尽记录 |
| `opencode:proxy-check` | 每 5 分钟 | 巡检代理出口到 OpenCode 上游的真实链路，自动禁用故障出口、恢复已恢复的出口 |
| `opencode:proxypool-sync` | 每 10 分钟 | 从代理池管理（`cmspro.proxypool`）同步可用代理到本应用代理 IP 池（需开启「关联代理池管理」） |

上述命令由 Laravel 调度器自动执行，也可手动运行（`php artisan opencode:keepalive` 等），或交由任务管理应用（`cmspro.taskmgr`）可视化调度（配置管理页「注册保活任务」）。

---

## 四、卸载验证

1. 在 CmsPro 后台「应用管理」卸载本应用。
2. 卸载过程自动回滚全部 `app_cmspro_opencode_*` 业务表并清空缓存。
3. 卸载后检查：
   - 后台「OpenCode 转发」菜单消失；
   - 对外 API `/api/opencode/v1/*` 不可访问。

> **注意**：卸载会删除全部账号、模型、日志等数据，请提前备份。

---

## 五、目录结构

```
app/Apps/CmsproOpencode/
├── Assets/css/style.css             # 样式资源
├── Config/opencode.php              # 应用配置（25 项 .env 默认值）
├── Console/Commands/                # OpencodeKeepalive / OpencodeProxyCheck / OpencodeProxypoolSync
├── Controllers/
│   ├── Admin/                       # 后台管理控制器（Index/Account/Model/ProxyIp/Setting/Log）
│   └── Proxy/                       # 对外接口控制器（ProxyController/InternalController）
├── Migrations/                      # 数据库迁移文件（9 个）
├── Models/                          # Account/OpencodeModel/AccountQuota/ProxyIp/OpencodeLog/Setting
├── Routes/                          # web.php（后台）/ proxy.php（对外 + Go 回调）
├── Services/                        # 业务服务层（11 个业务服务 + 2 个遗留服务）
├── Views/Admin/                     # Blade 模板
├── Tests/                           # 应用级测试（Feature/）
├── Hooks.php                        # 钩子注册点（预留）
├── Install.php                      # 安装/卸载/升级
├── ServiceProvider.php              # 服务提供者
└── manifest.json                    # 应用清单
```

---

## 六、常见问题

### 6.1 客户端调用返回 401？

确认已配置代理 API 密钥，并在请求头携带正确的 `Authorization: Bearer {key}`。若配置留空则不鉴权。

### 6.2 报 `OpenCode's free tier can only be used from within OpenCode`？

该提示表示请求未通过上游免费层的 CLI 特征校验。本应用已复刻必需特征（`User-Agent: opencode/{client_version}`、`x-opencode-session` 的 `ses_`+12位小写hex+14位Base62 形状、`stream:true` 且 `tools` 含 `read`），正常情况下不会出现。若仍报错，请依次确认：① 配置管理 `ticket_enabled` 已开启；② `client_version` 非空；③ `api_base` 为 `https://opencode.ai/inference/v1`。免费模型调用与账号是否订阅 OpenCode Go 无关。

### 6.3 客户端能连上但无输出？

可能命中上游对同一出口 IP 的频率限制。开启「启用代理 IP 池调度」，为账号分配不同出口；再执行 `opencode:proxy-check` 排查故障出口。

此外，上游免费模型接口有**账号维度**的频率限制：同一账号对同一模型的两次成功请求需间隔 `model_request_interval` 分钟（默认 2，可在「配置管理」调整，`0`=不限制）。不足间隔的账号在选号时自动跳过、轮换到下一个账号，因此单账号对单模型的连续高频请求会自动分散（多账号场景收益最明显）；不同模型互不影响。若提示「所有 OpenCode 账号对此模型均不可用（…请求间隔未到…）」，说明所有账号对该模型的近期请求均在间隔内，可等待间隔后重试、增加账号数量或调小该间隔值。

### 6.4 提示「账号额度耗尽」？

账号额度耗尽后自动切换到其他账号（最大重试次数 `max_account_retries` 可配置），全部耗尽后返回错误。额度耗尽按「账号 + 模型」维度记录，在 `auto_recover_hours`（默认 24 小时）后由 `opencode:keepalive` 自动恢复调度。

### 6.5 模型列表为空？

需在「模型管理」中点击「刷新模型」，从上游拉取模型列表并启用需要的模型。

### 6.6 编辑账号时看不到 API Key？

已支持编辑态明文回显（v1.3.0）。打开「账号管理 → 编辑」即可看到明文 API Key，可直接查看或修改，留空则保持不变；列表页仍为脱敏展示（防肩窥）。

### 6.7 提示「请求并发已满（代理 IP 池耗尽且本地 IP 会话占用中）」？

代理 IP 池无空闲出口且本地直连槽位被占用时返回 429。可在「代理IP池」中增加代理数量，或等待本地会话释放后重试。若不需要代理池，可在「配置管理」中关闭「启用代理 IP 池调度」开关（请求直接直连本地 IP）。

### 6.8 代理 IP 显示「已占用」但对应账号未在请求？

出口占用槽在账号请求成功后会续期（60 分钟 TTL）。若账号因额度耗尽/鉴权失败被标记，其占用的出口会自动释放回池。也可在「代理IP池」中禁用/删除被占用的代理强制释放。

### 6.9 Go 通道开关灰色无法开启 / 开启后客户端不通？

- **开关灰色**：本地服务应用（`cmspro.localservice`）未安装或未启用。请先前往应用市场安装并启用，开关会自动恢复可用。
- **开启后客户端不通**：① 确认 Go 服务已启动（「Go 通道接入」卡片显示「在线」，离线时到「本地服务」应用内启动）；② 确认客户端地址已替换为复制的 Go 端点（`http://127.0.0.1:9501/open/llm/opencode/api/opencode/v1/chat/completions`），而非原 PHP 端点；③ API Key 与 PHP 通道相同，无需额外配置。
- **排查**：`curl http://127.0.0.1:9501/open/llm/ping` 返回 `{"code":0,...}` 即透传处理器正常；仍不通时检查调用日志是否有新记录（有记录说明 Go 决策回调链路正常，问题在选号/上游）。

### 6.10 保活任务未运行？

保活任务（`opencode:keepalive`）每 6 小时校验启用账号的 API Key 可用性并恢复到期的额度耗尽记录。需确保 Laravel 调度器正常运行；或在「配置管理」中一键注册到任务管理应用（`cmspro.taskmgr`）。

---

## 七、版本历史

| 版本 | 日期 | 变更内容 |
|------|------|----------|
| 2.1.2 | 2026-10-21 | 随应用 1.4.2：新增请求间隔限频——同一账号对同一模型的两次成功请求需间隔 `model_request_interval` 分钟（默认 2，配置管理可调，`0`=不限制），不足间隔的账号在选号时跳过并轮换到下一个账号；补充「客户端能连上但无输出」问答的账号维度限频说明与「间隔未到」提示处置 |
| 2.1.1 | 2026-10-20 | 随应用 1.4.1：上游端点改回 Zen 通道（`https://opencode.ai/inference/v1`，对话与模型列表共用，免费模型可用）；订正「免费层风控」问答——免费层准入实为 CLI 请求特征校验，可复刻通过，无需账号订阅 OpenCode Go |
| 2.1.0 | 2026-10-20 | 随应用 1.4.0：上游端点更新为 GO 通道（`https://opencode.ai/inference/go/v1`）；订正「免费层风控」相关问答——当版误判免费层已对非官方客户端关闭、无法绕过（该结论已在 2.1.1 推翻） |
| 2.0.0 | 2026-10-20 | 随应用 1.3.0 全面重写：补多账号架构、代理 IP 池、模型管理、调用日志、Go 通道、定时任务、账号编辑 API Key 明文回显等章节；移除已废弃的 Zen API、模型别名、单通道等旧描述 |
| 1.1.0 | 2026-09-18 | 模型别名管理「新增别名」改为「刷新模型」，支持从上游 Zen API 实时拉取免费模型列表 |
| 1.0.0 | 2026-08-13 | 初始版本（对应应用 v1.1.1，Zen API 直连方案） |