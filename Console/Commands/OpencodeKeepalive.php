<?php

namespace App\Apps\CmsproOpencode\Console\Commands;

use App\Apps\CmsproOpencode\Models\Account;
use App\Apps\CmsproOpencode\Services\AccountService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * OpenCode 代理账号定时保活命令
 *
 * 目的：OpenCode 使用长期有效的静态 API Key（无 OAuth refreshToken），
 * 不存在令牌闲置失效问题；本命令承担两件事：
 * 1. 定时校验所有启用账号的 API Key 可用性——API Key 被上游吊销时
 *    及时将账号置为「登录失效」，避免调度时反复命中无效账号；
 * 2. 恢复已到期的「账号+模型」额度耗尽记录——上游滚动窗口恢复后，
 *    该账号+模型组合自动重新参与调度。
 *
 * 该命令可被任务管理应用（cmspro.taskmgr）调度，也可手动执行。
 */
class OpencodeKeepalive extends Command
{
    /**
     * 命令签名
     *
     * @var string
     */
    protected $signature = 'opencode:keepalive';

    /**
     * 命令描述
     *
     * @var string
     */
    protected $description = '校验 OpenCode 代理所有启用账号的 API Key 可用性，并恢复已到期的额度耗尽状态';

    /**
     * 执行命令
     */
    public function handle(): int
    {
        try {
            $service = app(AccountService::class);

            // 先恢复已到期的额度耗尽记录，使恢复后的账号+模型组合可参与后续调度
            $recovered = $service->autoRecover();
            if ($recovered > 0) {
                $this->info("已恢复 {$recovered} 条到期的额度耗尽记录");
            }

            $accounts = Account::where('status', Account::STATUS_ACTIVE)->get();

            if ($accounts->isEmpty()) {
                $this->info('没有启用状态的账号，无需保活');
                return self::SUCCESS;
            }

            $success = 0;
            $failed = 0;

            foreach ($accounts as $account) {
                $result = $service->testAccount($account);

                if ($result['success']) {
                    $success++;
                    continue;
                }

                $failed++;
                Log::warning('[Opencode] 定时保活校验失败', [
                    'account_id' => $account->id,
                    'name'       => $account->name,
                    'error'      => $result['message'],
                ]);
                $this->warn("账号 {$account->name} 校验失败：{$result['message']}");
            }

            $this->info("保活完成：共 {$accounts->count()} 个账号，成功 {$success} 个，失败 {$failed} 个");

            Log::info('[Opencode] 定时保活完成', [
                'total'     => $accounts->count(),
                'success'   => $success,
                'failed'    => $failed,
                'recovered' => $recovered,
            ]);

            return $failed > 0 ? self::FAILURE : self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('[Opencode] 定时保活异常', [
                'error' => $e->getMessage(),
            ]);
            $this->error('保活异常：' . $e->getMessage());
            return self::FAILURE;
        }
    }
}