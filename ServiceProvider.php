<?php

namespace App\Apps\CmsproOpencode;

use App\Services\HookManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;

class ServiceProvider extends BaseServiceProvider
{
    public function register(): void
    {
        // 先加载配置文件作为默认值
        $this->mergeConfigFrom(
            base_path('app/Apps/CmsproOpencode/Config/opencode.php'),
            'apps.cmspro.opencode'
        );

        // 注册 Artisan 命令（供任务管理应用调度或手动执行）
        $this->commands([
            \App\Apps\CmsproOpencode\Console\Commands\OpencodeKeepalive::class,
            \App\Apps\CmsproOpencode\Console\Commands\OpencodeProxyCheck::class,
            \App\Apps\CmsproOpencode\Console\Commands\OpencodeProxypoolSync::class,
        ]);
    }

    public function boot(): void
    {
        // 从数据库覆盖配置（优先级高于 .env）
        $this->overrideConfigFromDatabase();

        $this->registerRoutes();
        $this->loadViews();
        $this->registerHooks();
        $this->registerSchedule();
    }

    /**
     * 从数据库 settings 表覆盖运行时配置
     */
    protected function overrideConfigFromDatabase(): void
    {
        try {
            // 仅当表存在时才读取，避免安装前报错
            if (!Schema::hasTable('app_cmspro_opencode_settings')) {
                return;
            }

            $settingService = new Services\SettingService();
            $dbSettings = $settingService->getAll();

            foreach ($dbSettings as $key => $value) {
                if ($value !== null && $value !== '') {
                    config(['apps.cmspro.opencode.' . $key => $value]);
                }
            }
        } catch (\Throwable $e) {
            // 数据库不可用时静默回退到配置文件
        }
    }

    protected function registerRoutes(): void
    {
        // 后台管理路由
        Route::prefix('admin/cmspro/opencode')
            ->namespace('App\Apps\CmsproOpencode\Controllers\Admin')
            ->middleware(['web', 'auth:admin'])
            ->group(base_path('app/Apps/CmsproOpencode/Routes/web.php'));

        // 对外 OpenAI 兼容 API 路由（外部工具直接调用）
        Route::prefix('/')
            ->namespace('App\Apps\CmsproOpencode\Controllers\Proxy')
            ->group(base_path('app/Apps/CmsproOpencode/Routes/proxy.php'));
    }

    protected function loadViews(): void
    {
        $this->loadViewsFrom(
            base_path('app/Apps/CmsproOpencode/Views'),
            'cmspro.opencode'
        );
    }

    protected function registerHooks(): void
    {
        $manifest = json_decode(
            file_get_contents(base_path('app/Apps/CmsproOpencode/manifest.json')),
            true
        );

        if (isset($manifest['hooks'])) {
            $hooksClass = "App\\Apps\\CmsproOpencode\\{$manifest['hooks']}";
            if (class_exists($hooksClass)) {
                $instance = new $hooksClass;
                $instance->register(app(HookManager::class));
            }
        }
    }

    /**
     * 注册定时任务
     *
     * OpenCode 使用长期有效的静态 API Key，不存在 refreshToken 闲置失效问题，
     * 保活任务改为定时校验所有启用账号的 API Key 可用性，并恢复已到期的
     * 「账号+模型」额度耗尽记录（滚动窗口恢复后自动重新参与调度）。
     *
     * 保活逻辑已抽为 Artisan 命令 opencode:keepalive，此处通过 Scheduler 调度；
     * 同时该命令也可被任务管理应用（cmspro.taskmgr）调度。
     */
    protected function registerSchedule(): void
    {
        $this->app->booted(function () {
            try {
                $schedule = $this->app->make(Schedule::class);

                $schedule->command('opencode:keepalive')
                    ->everySixHours()
                    ->name('opencode:keepalive')
                    ->withoutOverlapping(60);

                // 代理出口巡检：代理节点会静默断链（隧道能建、到上游 TLS 失败），
                // 若不巡检，故障出口会持续被调用，表现为"对话无输出却记为成功"。
                $schedule->command('opencode:proxy-check')
                    ->everyFiveMinutes()
                    ->name('opencode:proxy-check')
                    ->withoutOverlapping(120);

                // 代理池（cmspro.proxypool）同步：仅在设置页开启「关联代理池管理」后
                // 命令内部才执行；命令自带开关判定，未开启时直接跳过
                $schedule->command('opencode:proxypool-sync')
                    ->everyTenMinutes()
                    ->name('opencode:proxypool-sync')
                    ->withoutOverlapping(30);
            } catch (\Throwable $e) {
                // 应用未安装或数据库不可用时静默处理
            }
        });
    }
}