<?php

namespace App\Apps\CmsproOpencode\Controllers\Admin;

use App\Apps\CmsproOpencode\Services\ProxypoolSyncService;
use App\Apps\CmsproOpencode\Services\SettingService;
use App\Models\AppModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;

class SettingController extends Controller
{
    /**
     * 可保存配置键白名单（与 Config/opencode.php 键集合一致）
     *
     * 防止通过配置保存接口写入任意 code 值（S8 规范：禁止 $request->all() 直接接收）。
     */
    protected const ALLOWED_KEYS = [
        'proxy_prefix',
        'forward_channel',
        'proxy_api_key',
        'api_base',
        'default_model',
        'client_version',
        'ticket_enabled',
        'request_timeout',
        'read_timeout',
        'connect_timeout',
        'header_timeout',
        'auto_recover_hours',
        'max_account_retries',
        'model_request_interval',
        'log_enabled',
        'proxy_enabled',
        'proxypool_enabled',
        'proxy_health_check_enabled',
        'proxy_fail_threshold',
        'proxy_check_timeout',
        'proxy_check_target',
        'debug_enabled',
        'heartbeat_interval',
        'first_byte_heartbeat_interval',
        'first_byte_timeout',
        'long_task_threshold',
    ];

    protected SettingService $settingService;

    public function __construct()
    {
        $this->settingService = app(SettingService::class);
    }

    /**
     * 配置管理页
     */
    public function index()
    {
        $settings = $this->orderSettings($this->settingService->getAllWithMeta());
        $proxyPrefix = config('apps.cmspro.opencode.proxy_prefix', 'api/opencode/v1');
        // 任务管理应用（cmspro.taskmgr）是否已安装，用于控制定时任务卡片的渲染
        $taskmgrInstalled = $this->isTaskmgrInstalled();
        // 代理池管理应用（cmspro.proxypool）是否已安装，用于控制「关联代理池管理」开关的可用性
        $proxypoolInstalled = app(ProxypoolSyncService::class)->isProxypoolAvailable();

        // 本地服务应用（cmspro.localservice）状态：控制「转发通道」开关可用性与 Go 接入地址展示
        $localserviceInstalled = $this->isLocalserviceAvailable();
        $localserviceRunning = false;
        $goRelayUrl = null;
        if ($localserviceInstalled) {
            $manager = app(\App\Apps\CmsproLocalservice\Services\ServiceManager::class);
            $localserviceRunning = $manager->isRunning();
            $goRelayUrl = $manager->relayBaseUrl() . '/open/llm/opencode/' . trim($proxyPrefix, '/') . '/chat/completions';
        }

        return view('cmspro.opencode::Admin.setting', compact(
            'settings', 'proxyPrefix', 'taskmgrInstalled', 'proxypoolInstalled',
            'localserviceInstalled', 'localserviceRunning', 'goRelayUrl'
        ));
    }

    /**
     * 调整配置展示顺序：将「关联代理池管理」紧随「启用代理 IP 池调度」之后
     *
     * 配置行按 id 排序落库（新配置追加在末尾），此处仅调整展示顺序，不改存储。
     */
    protected function orderSettings(array $settings): array
    {
        $pool = null;
        foreach ($settings as $i => $item) {
            if ($item['code'] === 'proxypool_enabled') {
                $pool = $item;
                unset($settings[$i]);
                break;
            }
        }

        if ($pool === null) {
            return $settings;
        }

        $ordered = [];
        foreach ($settings as $item) {
            $ordered[] = $item;
            if ($item['code'] === 'proxy_enabled') {
                $ordered[] = $pool;
            }
        }

        return $ordered;
    }

    /**
     * 检查任务管理应用（cmspro.taskmgr）是否已安装
     */
    protected function isTaskmgrInstalled(): bool
    {
        return AppModel::where('app_id', 'cmspro.taskmgr')
            ->installed()
            ->exists();
    }

    /**
     * 检查本地服务应用（cmspro.localservice）是否可用（Go 通道依赖）
     *
     * 与 ProxypoolSyncService::isProxypoolAvailable 同口径：先查类可加载，再查应用安装状态。
     */
    protected function isLocalserviceAvailable(): bool
    {
        if (! class_exists(\App\Apps\CmsproLocalservice\Services\ServiceManager::class)) {
            return false;
        }

        return AppModel::where('app_id', 'cmspro.localservice')
            ->installed()
            ->exists();
    }

    /**
     * 保存配置
     */
    public function save(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'settings'             => 'required|array',
            'settings.*.code'      => 'required|string|max:150',
            'settings.*.value'     => 'nullable|string',
        ]);

        $syncService = app(\App\Apps\CmsproOpencode\Services\ProxypoolSyncService::class);
        $proxypoolTurnedOn = false;

        foreach ($validated['settings'] as $item) {
            if ($item['code'] === 'proxypool_enabled' && ($item['value'] ?? '') === '1') {
                $proxypoolTurnedOn = true;

                // 开启前校验代理池管理应用可用，避免开启后同步永远失败
                if (! $syncService->isProxypoolAvailable()) {
                    return response()->json([
                        'code'    => 1,
                        'message' => '代理池管理应用（cmspro.proxypool）未安装或未启用，请先安装后再开启关联',
                    ], 400);
                }
            }

            // 开启 Go 通道前校验本地服务应用可用，避免切换后透传端点不存在
            if ($item['code'] === 'forward_channel'
                && in_array($item['value'] ?? '', ['1', 'go'], true)
                && ! $this->isLocalserviceAvailable()) {
                return response()->json([
                    'code'    => 1,
                    'message' => '本地服务应用（cmspro.localservice）未安装或未启用，无法开启 Go 通道；请先在「应用」中安装并启用后再操作',
                ], 400);
            }
        }

        foreach ($validated['settings'] as $item) {
            $code = $item['code'];

            // 白名单校验：拒绝未知配置键，防止写入任意 code（S8 规范）
            if (!in_array($code, self::ALLOWED_KEYS, true)) {
                return response()->json([
                    'code'    => 1,
                    'message' => "配置键 {$code} 不在允许列表中",
                ], 400);
            }

            $value = $item['value'] ?? '';

            // forward_channel 由 switch 开关提交（'1'/'0'），归一化为通道值 go/php
            if ($code === 'forward_channel') {
                $value = in_array($value, ['1', 'go'], true) ? 'go' : 'php';
            }

            $this->settingService->set($code, $value);

            // 同步更新运行时 config
            config(['apps.cmspro.opencode.' . $code => $value]);
        }

        // 开启「关联代理池管理」后立即同步一次（定时任务此后每 10 分钟自动补齐）
        if ($proxypoolTurnedOn) {
            try {
                $result = $syncService->sync();

                return response()->json([
                    'code'    => 0,
                    'message' => sprintf(
                        '配置已保存，代理池同步完成：目标 %d（启用账号数），取到 %d，新增 %d，已存在 %d',
                        $result['target'],
                        $result['pool_fetched'],
                        $result['added'],
                        $result['existing']
                    ),
                ]);
            } catch (\Throwable $e) {
                Log::warning('[Opencode] 保存配置后代理池同步失败', ['error' => $e->getMessage()]);

                return response()->json([
                    'code'    => 0,
                    'message' => '配置已保存，但代理池同步失败：' . $e->getMessage(),
                ]);
            }
        }

        return response()->json(['code' => 0, 'message' => '配置已保存']);
    }

    /**
     * 保活任务在任务管理中的固定名称
     */
    protected function keepAliveTaskName(): string
    {
        return 'OpenCode 代理账号保活';
    }

    /**
     * 查询保活任务在任务管理中的注册状态
     */
    public function taskStatus(): JsonResponse
    {
        try {
            $task = $this->findKeepAliveTask();

            return response()->json([
                'code'    => 0,
                'message' => 'success',
                'data'    => [
                    'registered' => $task !== null,
                    'task'       => $task ? [
                        'id'             => $task->id,
                        'name'           => $task->name,
                        'status'         => $task->status,
                        'cron_expression' => $task->cron_expression,
                        'next_run_at'    => $task->next_run_at ? $task->next_run_at->format('Y-m-d H:i:s') : null,
                        'last_run_at'    => $task->last_run_at ? $task->last_run_at->format('Y-m-d H:i:s') : null,
                    ] : null,
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code'    => 1,
                'message' => '查询任务状态失败：' . $e->getMessage(),
            ]);
        }
    }

    /**
     * 一键注册保活任务到任务管理应用
     */
    public function registerTask(): JsonResponse
    {
        try {
            // 检查任务管理应用是否可用
            if (!class_exists(\App\Apps\CmsproTaskmgr\Services\TaskService::class)) {
                return response()->json([
                    'code'    => 1,
                    'message' => '任务管理应用（cmspro.taskmgr）未安装或未启用，无法注册定时任务',
                ]);
            }

            $taskService = app(\App\Apps\CmsproTaskmgr\Services\TaskService::class);
            $name = $this->keepAliveTaskName();

            // 已存在则直接返回，避免重复创建
            $existing = $this->findKeepAliveTask();
            if ($existing) {
                return response()->json([
                    'code'    => 0,
                    'message' => '保活任务已注册，无需重复创建',
                    'data'    => ['task_id' => $existing->id],
                ]);
            }

            $task = $taskService->createTask([
                'name'               => $name,
                'type'               => \App\Apps\CmsproTaskmgr\Models\Task::TYPE_ARTISAN,
                'command'            => 'opencode:keepalive',
                'cron_expression'    => '0 */6 * * *', // 每 6 小时
                'status'             => \App\Apps\CmsproTaskmgr\Models\Task::STATUS_ENABLED,
                'without_overlapping' => 1,
                'timeout'            => 600,
                'description'        => '校验 OpenCode 代理所有启用账号的 API Key 可用性，并自动恢复已到期的额度耗尽状态（每 6 小时执行一次）',
            ]);

            Log::info('[Opencode] 保活任务已注册到任务管理', [
                'task_id' => $task->id,
                'name'    => $name,
            ]);

            return response()->json([
                'code'    => 0,
                'message' => '保活任务注册成功',
                'data'    => ['task_id' => $task->id],
            ]);
        } catch (\Throwable $e) {
            Log::error('[Opencode] 注册保活任务失败', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'code'    => 1,
                'message' => '注册保活任务失败：' . $e->getMessage(),
            ]);
        }
    }

    /**
     * 查找已注册的保活任务
     */
    protected function findKeepAliveTask()
    {
        try {
            return \App\Apps\CmsproTaskmgr\Models\Task::where('name', $this->keepAliveTaskName())
                ->where('command', 'opencode:keepalive')
                ->first();
        } catch (\Throwable $e) {
            return null;
        }
    }
}