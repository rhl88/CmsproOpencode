<?php

namespace App\Apps\CmsproOpencode\Console\Commands;

use App\Apps\CmsproOpencode\Services\ProxypoolSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * 关联代理池管理（cmspro.proxypool）同步命令
 *
 * 按启用账号数从 proxypool 取可用代理，补齐到本应用代理 IP 池（只增不删）。
 * 由 Scheduler 每 10 分钟调度（仅在设置页开启「关联代理池管理」后生效），
 * 也可手动执行：php artisan opencode:proxypool-sync
 */
class OpencodeProxypoolSync extends Command
{
    protected $signature = 'opencode:proxypool-sync';

    protected $description = '按启用账号数从代理池管理（cmspro.proxypool）同步可用代理到代理 IP 池';

    public function handle(ProxypoolSyncService $sync): int
    {
        if (! $sync->isEnabled()) {
            $this->info('未开启「关联代理池管理」，跳过同步');

            return self::SUCCESS;
        }

        try {
            $result = $sync->sync();
        } catch (\Throwable $e) {
            Log::warning('[Opencode] 代理池同步失败', ['error' => $e->getMessage()]);
            $this->error('同步失败：' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            '同步完成：目标 %d（启用账号数），取到 %d，新增 %d，已存在跳过 %d',
            $result['target'],
            $result['pool_fetched'],
            $result['added'],
            $result['existing']
        ));

        return self::SUCCESS;
    }
}