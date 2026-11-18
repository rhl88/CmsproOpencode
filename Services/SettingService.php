<?php

namespace App\Apps\CmsproOpencode\Services;

use App\Apps\CmsproOpencode\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

class SettingService
{
    /**
     * 需要加密存储的配置键
     */
    protected const ENCRYPTED_KEYS = ['proxy_api_key'];

    /**
     * 获取配置值（自动解密）
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $setting = Setting::where('key', $key)->first();
        if (!$setting) {
            return $default;
        }

        $value = $setting->value;
        // 空串无需解密：敏感项留空时不加密存储，对空串解密会抛「The payload is invalid.」
        if ($setting->encrypted && $value !== null && $value !== '') {
            try {
                $value = Crypt::decryptString($value);
            } catch (\Throwable $e) {
                Log::error('[Opencode] 配置解密失败', ['key' => $key, 'error' => $e->getMessage()]);
                return $default;
            }
        }

        return $value;
    }

    /**
     * 设置配置值（敏感字段自动加密）
     *
     * 敏感字段仅在值非空时加密存储；值为空串时原样存空串且不标记加密，
     * 避免读取时对空串解密抛「The payload is invalid.」。
     *
     * 注意：$description 为 null 时不覆盖已存在的 description，
     * 避免后台保存配置时把中文说明清空。
     */
    public function set(string $key, mixed $value, ?string $description = null): void
    {
        $isEncrypted = in_array($key, self::ENCRYPTED_KEYS, true) && $value !== null && $value !== '';
        $storeValue = $value;

        if ($isEncrypted) {
            try {
                $storeValue = Crypt::encryptString((string) $value);
            } catch (\Throwable $e) {
                Log::error('[Opencode] 配置加密失败', ['key' => $key, 'error' => $e->getMessage()]);
                return;
            }
        }

        $data = [
            'value' => $storeValue,
            'encrypted' => $isEncrypted,
        ];
        // 仅当显式传入 description 时才更新，避免覆盖已有中文说明
        if ($description !== null) {
            $data['description'] = $description;
        }

        Setting::updateOrCreate(['key' => $key], $data);
    }

    /**
     * 批量获取所有配置（自动解密）
     */
    public function getAll(): array
    {
        $settings = Setting::all();
        $result = [];

        foreach ($settings as $setting) {
            $value = $setting->value;
            if ($setting->encrypted && $value !== null && $value !== '') {
                try {
                    $value = Crypt::decryptString($value);
                } catch (\Throwable $e) {
                    Log::error('[Opencode] 配置解密失败', ['key' => $setting->key, 'error' => $e->getMessage()]);
                    continue;
                }
            }
            $result[$setting->key] = $value;
        }

        return $result;
    }

    /**
     * 各配置项的建议值（后台「配置键」旁展示，帮助用户合理设置）
     */
    protected const SUGGEST_VALUES = [
        'request_timeout'     => '180（长任务上限，过大易占用 worker）',
        'read_timeout'        => '60（上游空闲超时检测）',
        'connect_timeout'     => '10（跨境网络建议 10-20）',
        'heartbeat_interval'  => '10（0=禁用心跳）',
        'first_byte_timeout'  => '10（0=禁用）',
        'long_task_threshold' => '60（0=禁用预警）',
        'max_account_retries' => '3（不超过启用账号数）',
        'model_request_interval' => '2（同账号同模型最小间隔，0=不限制）',
        'auto_recover_hours'  => '24（额度耗尽后自动恢复）',
        'proxy_fail_threshold'          => '3（连续失败 3 次自动禁用出口）',
        'proxy_check_timeout'           => '8（秒，跨境链路可放宽到 15）',
        'proxy_check_target'            => '留空则用 OpenCode API 地址（推荐）',
        'first_byte_heartbeat_interval' => '3（必须小于首字节超时）',
        'client_version'                => '1.19.3（须与本地 OpenCode CLI 版本一致）',
    ];

    /**
     * 各配置项的补充说明（后台「配置键」旁展示，区别于建议值）
     *
     * 用于描述开关/配置的行为语义，如代理开关关闭后的具体表现。
     */
    protected const NOTES = [
        'forward_channel' => 'PHP=本地进程直转（默认）；Go=本地服务 AI 透传扩展承接 SSE 流（需安装 cmspro.localservice，并在下方「Go 通道接入」复制新地址给客户端）',
        'api_base' => '上游端点（默认 Zen 通道 /inference/v1），对话与模型列表共用。免费层准入需复刻 CLI 特征（UA 前缀 + ses_ 形状会话 ID + stream 且含 read 工具）；若账号已订阅 OpenCode Go 需调用 GO 目录模型，可改为 /inference/go/v1',
        'proxy_enabled' => '关闭则直连本地 IP，不分配代理，不检查本地会话槽（默认模式）',
        'proxypool_enabled' => '开启后按启用账号数从代理池管理（cmspro.proxypool）同步可用代理到代理 IP 池（只增不删），保存即同步一次，此后每 10 分钟自动补齐',
        'proxy_health_check_enabled' => '开启后代理连续失败达阈值自动禁用，巡检任务每 5 分钟复检并自动恢复已通链路',
        'proxy_fail_threshold' => '仅统计"链路类"失败（连接重置/隧道中断/零输出），上游慢导致的超时不计入',
        'proxy_check_target' => '必须用真实转发链路地址；IP 回显站点能通过不代表到上游可用',
        'heartbeat_interval' => '向客户端发送保活 chunk（注释行 + 空 delta），仅注释行会被 SDK 丢弃',
        'first_byte_heartbeat_interval' => '收到首字节之前的心跳间隔，与心跳间隔取较小值；等于首字节超时时心跳发不出去',
        'ticket_enabled' => '复刻官方 CLI 请求特征（强制 stream=true 并补齐 tools 含 function.name=read）；该特征是上游免费层准入的必要条件（关闭仅用于排查上游契约变化）',
        'client_version' => '与官方 CLI 版本保持一致（User-Agent: opencode/{version}）；UA 前缀与 x-opencode-session 形状均为免费层准入必需项',
        'model_request_interval' => '同一账号对同一模型的两次成功请求最小间隔（分钟）；不足间隔的账号在选号时跳过，请求轮换到下一个账号。用于缓解上游免费模型的频率限制，按"账号+模型"维度独立计算，不同模型互不影响',
    ];

    /**
     * 批量获取所有配置（含元信息，供后台配置页渲染）
     *
     * 返回结构以 key 作为配置标识（对外统一字段名 code，与后台视图约定一致）：
     * [{id, code, value, description, encrypted, suggest, note}, ...]
     */
    public function getAllWithMeta(): array
    {
        return Setting::orderBy('id')->get()->map(function (Setting $setting) {
            $value = $setting->value;
            if ($setting->encrypted && $value !== null && $value !== '') {
                try {
                    $value = Crypt::decryptString($value);
                } catch (\Throwable $e) {
                    $value = '***解密失败***';
                }
            }

            return [
                'id'          => $setting->id,
                'code'        => $setting->key,
                'value'       => $value,
                'description' => $setting->description,
                'encrypted'   => (bool) $setting->encrypted,
                'suggest'     => self::SUGGEST_VALUES[$setting->key] ?? null,
                'note'        => self::NOTES[$setting->key] ?? null,
            ];
        })->toArray();
    }

    /**
     * 从 .env 迁移配置到数据库（首次安装时调用）
     */
    public function migrateFromEnv(): void
    {
        $mappings = [
            'proxy_prefix' => config('apps.cmspro.opencode.proxy_prefix'),
            'proxy_api_key' => config('apps.cmspro.opencode.proxy_api_key'),
            'log_enabled' => config('apps.cmspro.opencode.log_enabled'),
            'debug_enabled' => config('apps.cmspro.opencode.debug_enabled'),
        ];

        foreach ($mappings as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            // 仅在数据库中不存在该配置时才迁移
            if (!Setting::where('key', $key)->exists()) {
                $this->set($key, $value);
            }
        }
    }
}
