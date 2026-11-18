<?php

namespace App\Apps\CmsproOpencode\Console\Commands;

use App\Apps\CmsproOpencode\Models\ProxyIp;
use App\Apps\CmsproOpencode\Services\ProxyIpPoolService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * 代理出口可用性巡检命令
 *
 * 背景：代理节点会静默断链——SOCKS/HTTP 隧道还能建立，但到上游的 TLS
 * 握手失败。此时 curl_multi 下 curl_error() 返回空字符串，判错逻辑全部
 * 漏过，请求被当成"成功的空流"返回，客户端表现为对话无输出，而调用日志
 * 却是一片绿。本命令主动探测到真实上游的链路，把故障出口踢出调度。
 *
 * 行为：
 * - 探测失败 → 立即禁用该出口并释放其账号绑定（账号下次重新分配出口）
 * - 探测成功且该出口是此前自动禁用的 → 自动重新启用
 * - 用户手动停用的代理（auto_disabled=0）不会被自动拉起
 *
 * 探测目标默认取 api_base（真实转发链路），不能用 IP 回显服务——
 * 出口 IP 探测通过不代表到上游的链路可用。
 */
class OpencodeProxyCheck extends Command
{
    /**
     * 命令签名
     *
     * @var string
     */
    protected $signature = 'opencode:proxy-check';

    /**
     * 命令描述
     *
     * @var string
     */
    protected $description = '巡检代理出口到 OpenCode 上游的链路可用性，自动禁用故障出口、自动恢复已恢复的出口';

    /**
     * 执行命令
     */
    public function handle(): int
    {
        try {
            $pool = app(ProxyIpPoolService::class);

            if (ProxyIp::count() === 0) {
                $this->info('代理池为空，无需巡检');
                return self::SUCCESS;
            }

            $result = $pool->checkAllProxies();

            $this->info(sprintf(
                '巡检完成：共 %d 个出口，禁用 %d 个，恢复 %d 个',
                $result['checked'],
                $result['disabled'],
                $result['recovered']
            ));

            foreach ($result['details'] as $detail) {
                $flag = $detail['success'] ? '<info>正常</info>' : '<error>故障</error>';
                $this->line(sprintf(
                    '  [%s] %s:%d（%s）%s',
                    $flag,
                    $detail['host'],
                    $detail['port'],
                    $detail['protocol'],
                    $detail['message']
                ));
            }

            Log::info('[Opencode] 代理出口巡检完成', [
                'checked'   => $result['checked'],
                'disabled'  => $result['disabled'],
                'recovered' => $result['recovered'],
            ]);

            // 有出口被禁用视为异常退出，便于任务管理应用（cmspro.taskmgr）标记告警
            return $result['disabled'] > 0 ? self::FAILURE : self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('[Opencode] 代理出口巡检异常', ['error' => $e->getMessage()]);
            $this->error('巡检异常：' . $e->getMessage());
            return self::FAILURE;
        }
    }
}