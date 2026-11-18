<?php

namespace App\Apps\CmsproOpencode;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class Install
{
    public function install(): void
    {
        $this->runMigrations();
        $this->seedDefaultConfigs();
    }

    public function uninstall(): void
    {
        $this->rollbackMigrations();
        Cache::flush();
    }

    public function upgrade(string $fromVersion, string $toVersion): void
    {
        $this->runMigrations();
        $this->seedDefaultConfigs();
    }

    protected function runMigrations(): void
    {
        $migrationsPath = __DIR__ . '/Migrations';
        $migrationFiles = glob($migrationsPath . '/*.php');

        foreach ($migrationFiles as $file) {
            $migrationName = pathinfo($file, PATHINFO_FILENAME);

            if (DB::table('migrations')->where('migration', $migrationName)->exists()) {
                continue;
            }

            $migration = require $file;
            if (method_exists($migration, 'up')) {
                try {
                    $migration->up();
                    DB::table('migrations')->insert([
                        'migration' => $migrationName,
                        'batch' => DB::table('migrations')->max('batch') + 1,
                    ]);
                } catch (\Throwable $e) {
                    Log::error('OpenCode 应用迁移执行失败', [
                        'app' => 'cmspro.opencode',
                        'file' => basename($file),
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    protected function rollbackMigrations(): void
    {
        $migrationsPath = __DIR__ . '/Migrations';
        $migrationFiles = glob($migrationsPath . '/*.php');

        foreach (array_reverse($migrationFiles) as $file) {
            $migrationName = pathinfo($file, PATHINFO_FILENAME);

            if (!DB::table('migrations')->where('migration', $migrationName)->exists()) {
                continue;
            }

            $migration = require $file;
            if (method_exists($migration, 'down')) {
                try {
                    $migration->down();
                    DB::table('migrations')->where('migration', $migrationName)->delete();
                } catch (\Throwable $e) {
                    Log::error('OpenCode 应用迁移回滚失败', [
                        'app' => 'cmspro.opencode',
                        'file' => basename($file),
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    /**
     * 写入默认配置项（仅在不存在时创建，保留用户已设值）
     *
     * 注意：敏感字段（proxy_api_key）必须通过 SettingService::set() 写入，
     * 以确保加密存储；直接 DB::table()->insert() 会绕过加密导致读取时解密失败。
     */
    protected function seedDefaultConfigs(): void
    {
        if (!DB::getSchemaBuilder()->hasTable('app_cmspro_opencode_settings')) {
            return;
        }

        $defaults = [
            'proxy_prefix'        => ['value' => config('apps.cmspro.opencode.proxy_prefix', 'api/opencode/v1'), 'description' => '对外 API 路由前缀（含应用命名空间与版本号，固定无需修改）'],
            'forward_channel'     => ['value' => config('apps.cmspro.opencode.forward_channel', 'php'), 'description' => '转发通道（php=PHP 进程直转；go=本地服务 AI 透传扩展）'],
            'proxy_api_key'       => ['value' => config('apps.cmspro.opencode.proxy_api_key', ''), 'description' => '代理 API 密钥（留空则不鉴权）'],
            'api_base'            => ['value' => config('apps.cmspro.opencode.api_base', 'https://opencode.ai/inference/v1'), 'description' => '上游端点基础地址（默认 Zen 通道，对话与模型列表共用；免费模型可用）'],
            'default_model'       => ['value' => config('apps.cmspro.opencode.default_model', 'glm-5.3-flash-free'), 'description' => '默认模型（客户端未指定时使用）'],
            'client_version'      => ['value' => config('apps.cmspro.opencode.client_version', '1.19.3'), 'description' => '客户端版本（User-Agent: opencode/{version}）'],
            'ticket_enabled'      => ['value' => config('apps.cmspro.opencode.ticket_enabled', true) ? '1' : '0', 'description' => '复刻官方 CLI 请求特征（强制 stream=true 并补齐 read 工具）'],
            'request_timeout'     => ['value' => config('apps.cmspro.opencode.request_timeout', 180), 'description' => '请求总超时（秒，覆盖连接+传输，防止慢速流占用 worker）'],
            'read_timeout'        => ['value' => config('apps.cmspro.opencode.read_timeout', 60), 'description' => '单次读取超时（秒，同时作为 SSE 流空闲超时）'],
            'connect_timeout'     => ['value' => config('apps.cmspro.opencode.connect_timeout', 10), 'description' => '连接超时（秒）'],
            'header_timeout'      => ['value' => config('apps.cmspro.opencode.header_timeout', 60), 'description' => '响应头超时（秒，等待上游返回响应头的最长时间）'],
            'auto_recover_hours'  => ['value' => config('apps.cmspro.opencode.auto_recover_hours', 24), 'description' => '额度耗尽后自动恢复小时数'],
            'max_account_retries' => ['value' => config('apps.cmspro.opencode.max_account_retries', 3), 'description' => '账号切换最大重试次数'],
            'model_request_interval' => ['value' => config('apps.cmspro.opencode.model_request_interval', 2), 'description' => '同账号同模型请求最小间隔（分钟），不足则轮换账号，0=不限制'],
            'log_enabled'         => ['value' => config('apps.cmspro.opencode.log_enabled', true) ? '1' : '0', 'description' => '启用调用日志'],
            'proxy_enabled'       => ['value' => config('apps.cmspro.opencode.proxy_enabled', true) ? '1' : '0', 'description' => '启用代理 IP 池调度'],
            'proxypool_enabled'   => ['value' => config('apps.cmspro.opencode.proxypool_enabled', true) ? '1' : '0', 'description' => '关联代理池管理'],
            'proxy_health_check_enabled' => ['value' => config('apps.cmspro.opencode.proxy_health_check_enabled', true) ? '1' : '0', 'description' => '启用代理可用性自动检测'],
            'proxy_fail_threshold'       => ['value' => config('apps.cmspro.opencode.proxy_fail_threshold', 3), 'description' => '代理连续失败阈值（次），达阈值自动禁用，0=不自动禁用'],
            'proxy_check_timeout'        => ['value' => config('apps.cmspro.opencode.proxy_check_timeout', 8), 'description' => '代理健康检查超时（秒）'],
            'proxy_check_target'         => ['value' => config('apps.cmspro.opencode.proxy_check_target', ''), 'description' => '代理健康检查目标 URL（留空则用 OpenCode API 地址）'],
            'debug_enabled'       => ['value' => config('apps.cmspro.opencode.debug_enabled', false) ? '1' : '0', 'description' => '启用调试日志'],
            'heartbeat_interval'  => ['value' => config('apps.cmspro.opencode.heartbeat_interval', 10), 'description' => '活跃心跳间隔（秒），0=禁用心跳'],
            'first_byte_heartbeat_interval' => ['value' => config('apps.cmspro.opencode.first_byte_heartbeat_interval', 3), 'description' => '首字节心跳间隔（秒），需小于首字节超时，0=跟随心跳间隔'],
            'first_byte_timeout'  => ['value' => config('apps.cmspro.opencode.first_byte_timeout', 10), 'description' => '首字节超时（秒），0=禁用'],
            'long_task_threshold' => ['value' => config('apps.cmspro.opencode.long_task_threshold', 60), 'description' => '长流预警阈值（秒），0=禁用预警'],
        ];

        $settingService = new Services\SettingService();

        foreach ($defaults as $code => $item) {
            // 仅在不存在时创建，保留用户已设值
            if (DB::table('app_cmspro_opencode_settings')->where('key', $code)->exists()) {
                continue;
            }
            // 通过 SettingService 写入，自动处理敏感字段加密
            $settingService->set($code, $item['value'], $item['description']);
        }
    }
}