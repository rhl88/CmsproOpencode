# OpenCode 转发代理 应用文档

> 应用ID：`cmspro.opencode` | 文档版本：1.0.0 | 应用版本：1.4.2 | 依赖：PHP ≥ 8.3, CmsPro ≥ 5.0.0

- 官方地址：https://www.cmspro.cn/apps/cmspro.opencode
- 本应用OpenCode 转发代理，基于 CMSPRO 运行，请先安装 [CMSPRO](https://www.cmspro.cn/help/2)

## 1. 应用概述

将 OpenCode 模型包装为标准 OpenAI 兼容 API，支持多账号故障转移、统一走 Zen 通道（对话与模型列表，复刻 CLI 请求特征）、模型列表缓存、流式与非流式响应、代理 IP 池调度与可用性自动检测，供 Trae、Cursor、Cline 客户端等第三方应用直接对接。

## 2. 目录结构

```
CmsproOpencode/
├── Assets/                       # 前端静态资源
├── Config/                       # 默认配置值
├── Console/                      # 命令行命令
├── Controllers/                  # 控制器
├── doc/                          # 应用文档
├── Migrations/                   # 应用表迁移
├── Models/                       # 数据模型
├── Routes/                       # 路由（admin / home / user / 各 API）
├── Services/                     # 业务层
├── Views/                        # 视图
├── .exportignore                 # 应用文件
├── Hooks.php                     # 钩子注册
├── icon.svg                      # 应用图标
├── Install.php                   # 安装/卸载/升级逻辑
├── manifest.json                 # 应用元数据唯一声明源
└── ServiceProvider.php           # 路由/视图等注册
```

## 3. 应用文档

| 文档 | 说明 |
|------|------|
| [CmsPro-OpenCode转发代理-扩展指南.md](doc/CmsPro-OpenCode转发代理-扩展指南.md) | 应用文档 |
| [CmsPro-OpenCode转发代理-使用指南.md](doc/CmsPro-OpenCode转发代理-使用指南.md) | 应用文档 |
| [CmsPro-OpenCode转发代理应用文档.md](doc/CmsPro-OpenCode转发代理应用文档.md) | 应用文档 |