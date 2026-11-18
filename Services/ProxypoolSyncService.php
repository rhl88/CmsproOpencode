<?php

namespace App\Apps\CmsproOpencode\Services;

use App\Apps\CmsproOpencode\Models\Account;
use App\Apps\CmsproOpencode\Models\ProxyIp;
use App\Models\AppModel;
use Illuminate\Support\Facades\Log;

/**
 * 代理池（cmspro.proxypool）关联同步服务
 *
 * 将「IP代理池」应用作为统一代理来源接入本应用：
 * - 提供方统一出口是 proxypool 的 ProxyPoolService::take()（其扩展指南明确
 *   其他应用必须走该 Service，禁止直接查询代理表）；本服务是消费方集成。
 * - 同步语义「只增不删」：按启用账号数（N）从 proxypool 取 N 条可用代理，
 *   proxy_ips 表中不存在的 host:port 新增入库（remark=代理池同步）；
 *   已存在（含手动添加、占用中）的记录不做任何修改；
 *   同步进来的代理后续可用性由本应用健康检查（checkAllProxies）负责禁用/恢复。
 *
 * 触发方式：设置页开启开关保存时立即同步一次 + opencode:proxypool-sync
 * 命令每 10 分钟定时补齐（账号增减 / 代理淘汰后自动跟上）。
 */
class ProxypoolSyncService
{
    /**
     * 同步来源标记（写入 proxy_ips.remark）
     */
    public const SYNC_REMARK = '代理池同步';

    /**
     * 关联开关是否已开启（配置管理「关联代理池管理」）
     */
    public function isEnabled(): bool
    {
        $value = config('apps.cmspro.opencode.proxypool_enabled', false);

        return in_array($value, [true, 1, '1'], true);
    }

    /**
     * 代理池管理应用（cmspro.proxypool）是否可用
     *
     * 双重判定：应用已安装（AppModel）且 Service 类可加载（软依赖，未安装不报错）
     */
    public function isProxypoolAvailable(): bool
    {
        if (! class_exists(\App\Apps\CmsproProxypool\Services\ProxyPoolService::class)) {
            return false;
        }

        return AppModel::where('app_id', 'cmspro.proxypool')->installed()->exists();
    }

    /**
     * 执行一次同步：按启用账号数从 proxypool 补齐可用代理到 proxy_ips 表
     *
     * @return array{enabled:bool,target:int,pool_fetched:int,added:int,existing:int}
     * @throws \RuntimeException 代理池应用未安装时抛出
     */
    public function sync(): array
    {
        $result = ['enabled' => false, 'target' => 0, 'pool_fetched' => 0, 'added' => 0, 'existing' => 0];

        if (! $this->isEnabled()) {
            return $result;
        }

        $result['enabled'] = true;

        if (! $this->isProxypoolAvailable()) {
            throw new \RuntimeException('代理池管理应用（cmspro.proxypool）未安装或未启用');
        }

        // 目标数量 = 启用账号数：一个账号配一个独立出口 IP
        $target = Account::where('status', Account::STATUS_ACTIVE)->count();
        $result['target'] = $target;

        if ($target <= 0) {
            return $result;
        }

        $nodes = $this->fetchAvailableFromProxypool($target);
        $result['pool_fetched'] = count($nodes);

        foreach ($nodes as $node) {
            $exists = ProxyIp::where('host', $node['host'])
                ->where('port', $node['port'])
                ->exists();

            if ($exists) {
                $result['existing']++;
                continue;
            }

            ProxyIp::create([
                'host' => $node['host'],
                'port' => $node['port'],
                'protocol' => $node['protocol'],
                'status' => ProxyIp::STATUS_ACTIVE,
                'remark' => self::SYNC_REMARK,
            ]);

            $result['added']++;
        }

        if ($result['added'] > 0) {
            Log::info('[Opencode] 代理池同步完成', $result);
        }

        return $result;
    }

    /**
     * 从 proxypool 统一 Service 层取 N 条可用代理（低延迟优先）
     *
     * @return array<int,array{host:string,port:int,protocol:string}>
     */
    protected function fetchAvailableFromProxypool(int $limit): array
    {
        $pool = app(\App\Apps\CmsproProxypool\Services\ProxyPoolService::class);

        $nodes = [];
        foreach ($pool->take($limit) as $proxy) {
            $nodes[] = [
                'host' => $proxy->ip,
                'port' => (int) $proxy->port,
                'protocol' => $this->mapProtocol((string) $proxy->protocol),
            ];
        }

        return $nodes;
    }

    /**
     * 协议映射：proxypool 的 http/https/socks5 本应用均支持，
     * 未知值兜底为 http
     */
    protected function mapProtocol(string $protocol): string
    {
        $protocol = strtolower($protocol);

        return in_array($protocol, ['http', 'https', 'socks5'], true) ? $protocol : 'http';
    }
}