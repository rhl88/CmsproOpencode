<?php

namespace App\Apps\CmsproOpencode\Services;

use App\Apps\CmsproOpencode\Models\Account;
use App\Apps\CmsproOpencode\Models\AccountQuota;
use App\Apps\CmsproOpencode\Models\ModelUsage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * OpenCode 账号管理服务
 *
 * 职责：选号（轮询）、API Key 获取、额度耗尽切换、自动恢复、请求间隔限频
 *
 * 与 Cline 不同，OpenCode 使用长期有效的静态 API Key，无 OAuth 刷新，
 * 因此不存在 token 缓存与刷新逻辑。
 *
 * 额度耗尽按"账号+模型"维度管理：
 * - A 账号的 glm-5.3-flash-free 耗尽 → A 账号仍可使用其他模型
 * - 耗尽记录存于 account_quota 表，不修改账号本身 status
 * - 账号 status 仅用于：启用(1)/禁用(0)/登录失效(3)
 *
 * 请求间隔限频同样按"账号+模型"维度管理：
 * - 上游免费模型接口有频率限制，同一账号对同一模型两次成功请求需间隔
 *   model_request_interval 分钟（默认 2，0=不限制）
 * - 最近成功请求记录存于 model_usage 表，不足间隔的账号在选号时跳过，
 *   请求轮换到下一个账号
 */
class AccountService
{
    protected OpencodeApiClient $client;
    protected ProxyIpPoolService $proxyPool;

    public function __construct(OpencodeApiClient $client, ?ProxyIpPoolService $proxyPool = null)
    {
        $this->client = $client;
        $this->proxyPool = $proxyPool ?? app(ProxyIpPoolService::class);
    }

    /**
     * 获取一个可用账号
     *
     * 排序规则：未绑定出口优先 → 今日活跃度优先 → priority DESC → call_count ASC → id ASC
     * - 未绑定出口的账号优先（优先把空闲出口=代理 IP+本地直连铺满，账号均匀分布）
     * - 今天未使用过的账号优先（保持账号轮流活跃，防闲置风控）
     * - priority 高的优先（用户手动指定优先使用的账号）
     * - 同优先级下按 call_count 升序轮询（负载均衡）
     *
     * 为何"未绑定出口优先"：账号级长期绑定下，若已绑定账号被置顶，其会一直复用同一
     * 出口并被反复选中，导致其余账号及其空闲出口永远轮不到、并发载量上不去。改为
     * 未绑定优先后，并发请求会先分散到不同账号去占用不同出口，把代理池载量铺满；
     * 仅当所有账号都已绑定出口时才复用已绑定账号，属正常并发复用。
     *
     * 调用前会自动触发额度耗尽记录的恢复检查
     *
     * @param array $excludeIds 需排除的账号 ID（用于故障转移时跳过已试账号）
     * @param string|null $modelId 真实模型ID（用于排除该模型额度耗尽或处于请求冷却期的账号）
     */
    public function getAvailableAccount(array $excludeIds = [], ?string $modelId = null): ?Account
    {
        $this->autoRecover();

        $query = Account::where('status', Account::STATUS_ACTIVE);
        if (!empty($excludeIds)) {
            $query->whereNotIn('id', $excludeIds);
        }

        // 排除该 model 已额度耗尽的账号（按"账号+模型"维度）
        if ($modelId) {
            $exhaustedAccountIds = AccountQuota::where('model_id', $modelId)
                ->pluck('account_id')
                ->toArray();
            if (!empty($exhaustedAccountIds)) {
                $query->whereNotIn('id', $exhaustedAccountIds);
            }

            // 排除该 model 处于请求冷却期的账号（按"账号+模型"维度的请求间隔限频）
            $coolingAccountIds = $this->getCoolingAccountIds($modelId);
            if (!empty($coolingAccountIds)) {
                $query->whereNotIn('id', $coolingAccountIds);
            }
        }

        // 今日活跃度优先：今天（当天 0 点起）尚未使用过的账号排在前面，
        // 保证请求量少时也能让每个账号轮流活跃，防止账号长期闲置被风控/回收。
        // 判定基于 last_used_at 实时计算，每天零点后自动生效，无需手动维护。
        $todayStart = now()->startOfDay()->format('Y-m-d H:i:s');

        // 未绑定出口的账号优先：当前占用代理 IP（或本地槽）的账号视为"已绑定"，
        // 排到后面，让空闲账号优先去占用空闲出口，把载量铺满。
        $occupiedIds = $this->proxyPool->getOccupiedAccountIds();
        // 空集合时用 0 占位，避免 IN () 语法错误（0 恒不存在，全部账号排前面）
        $occupiedSql = empty($occupiedIds) ? [0] : $occupiedIds;

        return $query
            ->orderByRaw('CASE WHEN id IN (' . implode(',', $occupiedSql) . ') THEN 1 ELSE 0 END')
            // 今天未使用过的账号优先（last_used_at 为空视为从未使用，等同未活跃）
            ->orderByRaw("CASE WHEN last_used_at IS NULL OR last_used_at < ? THEN 0 ELSE 1 END", [$todayStart])
            ->orderBy('priority', 'desc')
            ->orderBy('call_count', 'asc')
            ->orderBy('id', 'asc')
            ->lockForUpdate()
            ->first();
    }

    /**
     * 获取所有可用候选账号 ID（供"按出口调度"的一体化分配使用）
     *
     * 与 getAvailableAccount 共用过滤条件（autoRecover、启用状态、故障转移排除、
     * 模型额度耗尽排除），但返回整个可用集合而非单个账号，让 ProxyIpPoolService
     * 在单个锁内完成"铺满空闲出口 → 已绑定账号分摊"的分配，避免并发请求
     * 在选号阶段看到相同占用状态而全部选中同一账号。
     *
     * 返回按 priority DESC → call_count ASC → id ASC 排序，供分配时优先占用出口/均匀分摊。
     *
     * @param array $excludeIds 需排除的账号 ID（用于故障转移时跳过已试账号）
     * @param string|null $modelId 真实模型ID（用于排除该模型额度耗尽或处于请求冷却期的账号）
     * @return int[] 候选账号 ID 列表
     */
    public function getAvailableAccountIds(array $excludeIds = [], ?string $modelId = null): array
    {
        $this->autoRecover();

        $query = Account::where('status', Account::STATUS_ACTIVE);
        if (!empty($excludeIds)) {
            $query->whereNotIn('id', $excludeIds);
        }

        // 排除该 model 已额度耗尽的账号（按"账号+模型"维度）
        if ($modelId) {
            $exhaustedAccountIds = AccountQuota::where('model_id', $modelId)
                ->pluck('account_id')
                ->toArray();
            if (!empty($exhaustedAccountIds)) {
                $query->whereNotIn('id', $exhaustedAccountIds);
            }

            // 排除该 model 处于请求冷却期的账号（按"账号+模型"维度的请求间隔限频）
            $coolingAccountIds = $this->getCoolingAccountIds($modelId);
            if (!empty($coolingAccountIds)) {
                $query->whereNotIn('id', $coolingAccountIds);
            }
        }

        return $query
            ->orderBy('priority', 'desc')
            ->orderBy('call_count', 'asc')
            ->orderBy('id', 'asc')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * 获取账号的 API Key
     *
     * OpenCode 使用长期有效的静态 API Key（oc_sk_ 前缀），凭证即 api_key，
     * 无需刷新或缓存。
     *
     * @throws OpencodeApiException
     */
    public function getValidAccessToken(Account $account): string
    {
        $apiKey = (string) $account->api_key;
        if ($apiKey === '') {
            throw new OpencodeApiException('账号未配置 API Key', 401);
        }
        return $apiKey;
    }

    /**
     * 标记账号+模型额度耗尽
     *
     * 按"账号+模型"维度记录，不影响该账号使用其他模型。
     * 记录存入 account_quota 表，exhausted_at 记录"可恢复时刻"。
     *
     * 恢复时间的计算（贴合上游滚动窗口机制）：
     * - 若上游错误信息包含 "Try again in Xh Ym"（如 429 限流提示），
     *   则按该时长精确定位恢复时刻，到期即可复用；
     * - 否则回退为 now + auto_recover_hours（默认 24 小时）。
     *
     * @param Account $account 账号
     * @param string $modelId 真实模型ID（如 glm-5.3-flash-free）
     * @param string|null $reason 错误原因
     */
    public function markExhausted(Account $account, string $modelId, ?string $reason = null): void
    {
        $recoverAt = $this->parseRecoverAt($reason);

        AccountQuota::updateOrCreate(
            ['account_id' => $account->id, 'model_id' => $modelId],
            ['exhausted_at' => $recoverAt->format('Y-m-d H:i:s')]
        );

        // 账号+模型耗尽：同步释放其占用的代理 IP 回池（IP 不浪费）
        $this->proxyPool->release($account);

        Log::warning('[Opencode] 账号+模型额度耗尽', [
            'account_id' => $account->id,
            'name'       => $account->name,
            'model_id'   => $modelId,
            'recover_at' => $recoverAt->format('Y-m-d H:i:s'),
            'reason'     => $reason,
        ]);
    }

    /**
     * 从上游错误信息解析额度恢复时刻
     *
     * 上游 429 限流响应通常包含 "Try again in Xh Ym" 或 "Try again in Xm"，
     * 代表滚动窗口下距离额度恢复的剩余时间。解析成功则返回精确时刻，
     * 否则回退为 now + auto_recover_hours。
     */
    protected function parseRecoverAt(?string $reason): \DateTimeImmutable
    {
        if ($reason) {
            // "in 3h 20m" / "in 2h"（h 为必填小时缩写）
            if (preg_match('/in\s+(\d+)\s*h(?:\s*(\d+)\s*m)?/i', $reason, $m)) {
                $hours = (int) $m[1];
                $minutes = isset($m[2]) ? (int) $m[2] : 0;
                if ($hours > 0 || $minutes > 0) {
                    return (new \DateTimeImmutable())->modify("+{$hours} hours +{$minutes} minutes");
                }
            }
            // "in 45m"（裸分钟缩写）
            if (preg_match('/in\s+(\d+)\s*m/i', $reason, $m)) {
                $minutes = (int) $m[1];
                if ($minutes > 0) {
                    return (new \DateTimeImmutable())->modify("+{$minutes} minutes");
                }
            }
            // "in 200 minutes" / "in 3 hours"（完整单词）
            if (preg_match('/in\s+(\d+)\s+(minutes?|hours?)/i', $reason, $m)) {
                $amount = (int) $m[1];
                if ($amount > 0) {
                    $unit = strtolower($m[2]) === 'minutes' || strtolower($m[2]) === 'minute' ? 'minutes' : 'hours';
                    return (new \DateTimeImmutable())->modify("+{$amount} {$unit}");
                }
            }
        }

        $hours = (int) config('apps.cmspro.opencode.auto_recover_hours', 24);
        return (new \DateTimeImmutable())->modify("+{$hours} hours");
    }

    /**
     * 标记账号登录失效（API Key 无效）
     *
     * 上游返回 401 时调用，将账号置为 STATUS_AUTH_FAILED（登录失效）状态，
     * 等待用户更新 API Key 后恢复。
     *
     * 与手动禁用（STATUS_DISABLED）区分：登录失效的账号在后台展示
     * "重新授权"入口，便于用户一键恢复。
     */
    public function markAuthFailed(Account $account, ?string $reason = null): void
    {
        $account->update([
            'status' => Account::STATUS_AUTH_FAILED,
        ]);

        // 账号不可用：同步释放其占用的代理 IP 回池（IP 不浪费）
        $this->proxyPool->release($account);

        Log::warning('[Opencode] 账号登录失效（API Key 无效），需重新配置', [
            'account_id' => $account->id,
            'name'       => $account->name,
            'reason'     => $reason,
        ]);
    }

    /**
     * 恢复账号为启用状态（重新配置 API Key 或测试验证通过后调用）
     */
    public function markAuthRecovered(Account $account): void
    {
        $account->update([
            'status' => Account::STATUS_ACTIVE,
        ]);

        Log::info('[Opencode] 账号重新授权成功，恢复启用', [
            'account_id' => $account->id,
            'name'       => $account->name,
        ]);
    }

    /**
     * 自动恢复额度耗尽的账号+模型记录（到达恢复时刻即删除）
     *
     * exhausted_at 记录的是"可恢复时刻"（可能来自上游 Try again 精确时间，
     * 或回退的 now + auto_recover_hours）。到达该时刻即删除记录，
     * 使该账号+模型组合恢复可用。
     */
    public function autoRecover(): int
    {
        $count = AccountQuota::where('exhausted_at', '<=', now()->format('Y-m-d H:i:s'))->delete();

        if ($count > 0) {
            Log::info('[Opencode] 自动恢复账号+模型额度', ['count' => $count]);
        }

        return $count;
    }

    /**
     * 获取指定模型下处于请求冷却期的账号 ID 集合
     *
     * 免费模型接口有频率限制：同一账号对同一模型两次成功请求需间隔
     * model_request_interval 分钟（默认 2）。最近成功请求距今不足该间隔的账号
     * 进入冷却，选号时跳过，请求轮换到下一个账号。
     *
     * @param string $modelId 真实模型ID
     * @return int[] 冷却中的账号 ID 列表（interval <= 0 时返回空数组，即不限制）
     */
    protected function getCoolingAccountIds(string $modelId): array
    {
        $interval = (int) config('apps.cmspro.opencode.model_request_interval', 2);
        if ($interval <= 0) {
            return [];
        }

        $threshold = now()->subMinutes($interval)->format('Y-m-d H:i:s');

        return ModelUsage::where('model_id', $modelId)
            ->where('last_success_at', '>', $threshold)
            ->pluck('account_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * 更新账号最后使用时间和调用次数
     *
     * 传入 $modelId 时，同时记录"账号+模型"维度的最近成功请求时刻，
     * 供选号时的请求间隔（限频）门控使用。
     *
     * @param Account $account 账号
     * @param string|null $modelId 真实模型ID（为空则不记录模型维度时间戳）
     */
    public function updateLastUsed(Account $account, ?string $modelId = null): void
    {
        Account::where('id', $account->id)->update([
            'last_used_at' => now()->format('Y-m-d H:i:s'),
            'call_count'   => DB::raw('call_count + 1'),
        ]);

        if ($modelId) {
            ModelUsage::updateOrCreate(
                ['account_id' => $account->id, 'model_id' => $modelId],
                ['last_success_at' => now()->format('Y-m-d H:i:s')]
            );
        }
    }

    /**
     * 测试账号连通性（使用 API Key 拉取模型列表验证有效性）
     *
     * 测试失败时若为 API Key 无效（401），同步将账号置为"登录失效"状态
     * ——手动测试等价于验证 API Key 有效性。
     *
     * @return array{success: bool, message: string, model_count?: int}
     */
    public function testAccount(Account $account): array
    {
        try {
            $apiKey = $this->getValidAccessToken($account);
            $models = $this->client->getModels($apiKey);

            // 测试成功且账号当前为"登录失效"，恢复为启用（重新配置验证通过）
            if ((int) $account->status === Account::STATUS_AUTH_FAILED) {
                $this->markAuthRecovered($account);
            }

            return [
                'success'     => true,
                'message'     => '账号连通性测试成功，可用模型 ' . count($models) . ' 个',
                'model_count' => count($models),
            ];
        } catch (OpencodeApiException $e) {
            // API Key 无效（401）：标记为登录失效
            if ($e->isAuthError()) {
                $this->markAuthFailed($account, $e->getMessage());
            }
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => '测试失败：' . $e->getMessage(),
            ];
        }
    }

    /**
     * 获取账号状态统计（用于控制面板）
     *
     * 注意：额度耗尽按"账号+模型"维度记录在 account_quota 表，
     * 此处的 exhausted 统计的是"至少有一个模型耗尽"的账号数。
     */
    public function getStatusStatistics(): array
    {
        $exhaustedAccountIds = AccountQuota::distinct()->pluck('account_id')->toArray();

        return [
            'active'    => Account::where('status', Account::STATUS_ACTIVE)->count(),
            'exhausted' => Account::whereIn('id', $exhaustedAccountIds)->where('status', Account::STATUS_ACTIVE)->count(),
            'disabled'  => Account::where('status', Account::STATUS_DISABLED)->count(),
            'total'     => Account::count(),
        ];
    }
}