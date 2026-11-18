<?php

namespace App\Apps\CmsproOpencode\Controllers\Admin;

use App\Apps\CmsproOpencode\Models\Account;
use App\Apps\CmsproOpencode\Models\AccountQuota;
use App\Apps\CmsproOpencode\Models\OpencodeLog;
use App\Apps\CmsproOpencode\Models\OpencodeModel;
use App\Apps\CmsproOpencode\Services\AccountService;
use App\Apps\CmsproOpencode\Services\ProxyIpPoolService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * 账号管理控制器
 *
 * OpenCode 使用长期有效的静态 API Key（oc_sk_ 前缀）作为账号凭证，
 * 不存在 OAuth 授权码换取流程，因此无授权链接生成与回调解析端点。
 */
class AccountController extends Controller
{
    protected AccountService $accountService;

    protected ProxyIpPoolService $proxyPool;

    public function __construct()
    {
        $this->accountService = app(AccountService::class);
        $this->proxyPool = app(ProxyIpPoolService::class);
    }

    /**
     * 账号列表页
     */
    public function index()
    {
        return view('cmspro.opencode::Admin.accounts.index');
    }

    /**
     * 账号列表数据（AJAX）
     */
    public function list(Request $request): JsonResponse
    {
        $page = (int) $request->get('page', 1);
        $perPage = (int) min($request->get('per_page', 20), 100);
        $keyword = trim((string) $request->get('keyword', ''));

        $query = Account::query();
        if ($keyword !== '') {
            $query->where('name', 'like', "%{$keyword}%");
        }

        $total = $query->count();
        $items = $query->orderBy('status', 'asc')
            ->orderBy('call_count', 'asc')
            ->orderBy('id', 'asc')
            ->forPage($page, $perPage)
            ->get();

        // 隐藏敏感字段
        $items->makeHidden(['api_key']);

        // 附加"账号+模型"维度额度耗尽记录（按账号批量查询，避免 N+1）
        $accountIds = $items->pluck('id')->toArray();
        $quotasGrouped = [];
        $modelIdNameMap = [];
        if (!empty($accountIds)) {
            $quotas = AccountQuota::whereIn('account_id', $accountIds)
                ->orderBy('exhausted_at', 'desc')
                ->get();
            $modelIds = $quotas->pluck('model_id')->unique()->toArray();
            if (!empty($modelIds)) {
                $modelIdNameMap = OpencodeModel::whereIn('model_id', $modelIds)
                    ->pluck('model_name', 'model_id')
                    ->toArray();
            }

            // 按"账号+模型"聚合调用日志：总 tokens、调用数（用于耗尽详情展示）
            $logStats = [];
            if (!empty($modelIds)) {
                $logStats = OpencodeLog::whereIn('account_id', $accountIds)
                    ->whereIn('model', $modelIds)
                    ->where('status', 'success')
                    ->groupBy('account_id', 'model')
                    ->selectRaw('account_id, model, SUM(total_tokens) as total_tokens, COUNT(*) as call_count')
                    ->get()
                    ->keyBy(fn ($row) => $row->account_id . '|' . $row->model)
                    ->toArray();
            }

            foreach ($quotas as $q) {
                $stat = $logStats[$q->account_id . '|' . $q->model_id] ?? null;
                $quotasGrouped[$q->account_id][] = [
                    'model_id'     => $q->model_id,
                    'model_name'   => $modelIdNameMap[$q->model_id] ?? $q->model_id,
                    // 显式格式化为标准时间，避免 Carbon 对象在 JSON 中序列化为 ISO 8601
                    'exhausted_at' => $q->exhausted_at?->format('Y-m-d H:i:s'),
                    // 该账号+模型的历史调用统计（仅统计成功调用）
                    'total_tokens' => $stat ? (int) $stat['total_tokens'] : 0,
                    'call_count'   => $stat ? (int) $stat['call_count'] : 0,
                ];
            }
        }

        $items->transform(function ($item) use ($quotasGrouped) {
            $item->quotas = $quotasGrouped[$item->id] ?? [];
            // 附加 API Key 脱敏预览（前6后4，中间打码），便于核对凭证
            $item->api_key_preview = $this->maskToken($item->api_key);
            // 附加当前占用的代理 IP（host:port，或"直连本地"；未占用则为空）
            $boundKey = $this->proxyPool->getBoundProxyKey((int) $item->id);
            $item->bound_proxy = $boundKey === ProxyIpPoolService::LOCAL_SLOT
                ? '直连本地'
                : ($boundKey ?: null);
            return $item;
        });

        return response()->json([
            'items'      => $items,
            'pagination' => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $total,
                'total_pages' => (int) ceil($total / $perPage),
            ],
        ]);
    }

    /**
     * 新增账号表单页
     */
    public function create()
    {
        return view('cmspro.opencode::Admin.accounts.form', ['account' => null]);
    }

    /**
     * 保存新增账号
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name'    => 'required|string|max:100',
            'api_key' => 'required|string|max:500',
            'status'  => 'nullable|integer|in:0,1',
        ]);

        Account::create([
            'name'      => $validated['name'],
            'api_key'   => trim($validated['api_key']),
            'status'    => $validated['status'] ?? Account::STATUS_ACTIVE,
            'auth_time' => now()->format('Y-m-d H:i:s'),
        ]);

        return response()->json(['success' => true, 'message' => '账号已添加']);
    }

    /**
     * 编辑账号表单页
     */
    public function edit(int $id)
    {
        $account = Account::findOrFail($id);
        return view('cmspro.opencode::Admin.accounts.form', compact('account'));
    }

    /**
     * 更新账号
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $account = Account::findOrFail($id);

        $validated = $request->validate([
            'name'    => 'required|string|max:100',
            'api_key' => 'nullable|string|max:500',
            'status'  => 'nullable|integer|in:0,1,2,3',
        ]);

        $updateData = ['name' => $validated['name']];
        if (!empty($validated['api_key']) && trim($validated['api_key']) !== $account->api_key) {
            // API Key 变更时记录配置时间，并清空额度耗尽标记（新凭证重新开始）
            $updateData['api_key'] = trim($validated['api_key']);
            $updateData['auth_time'] = now()->format('Y-m-d H:i:s');
            $updateData['exhausted_at'] = null;
            if ((int) $account->status === Account::STATUS_EXHAUSTED) {
                $updateData['status'] = Account::STATUS_ACTIVE;
            }
        }
        if (isset($validated['status'])) {
            // 手动切换状态时清空额度耗尽标记
            $updateData['status'] = $validated['status'];
            if ((int) $validated['status'] === Account::STATUS_ACTIVE) {
                $updateData['exhausted_at'] = null;
            }
            // 禁用账号时释放其占用的代理 IP / 本地槽（IP 不浪费）
            if ((int) $validated['status'] === Account::STATUS_DISABLED) {
                $this->proxyPool->release($account);
            }
        }

        $account->update($updateData);

        return response()->json(['success' => true, 'message' => '账号已更新']);
    }

    /**
     * 删除账号
     */
    public function destroy(int $id): JsonResponse
    {
        $account = Account::findOrFail($id);

        // 释放账号占用的代理 IP / 本地槽（IP 不浪费）
        $this->proxyPool->release($account);

        $account->delete();

        return response()->json(['success' => true, 'message' => '账号已删除']);
    }

    /**
     * 测试账号连通性
     */
    public function test(int $id): JsonResponse
    {
        $account = Account::findOrFail($id);
        $result = $this->accountService->testAccount($account);

        return response()->json($result, $result['success'] ? 200 : 400);
    }

    /**
     * 轮询测试全部账号连通性
     *
     * 逐个测试所有非禁用账号（跳过 STATUS_DISABLED），返回每个账号的
     * 测试结果，供前端展示。测试过程中会同步更新账号状态（Key 失效/恢复启用）。
     */
    public function testAll(): JsonResponse
    {
        $accounts = Account::where('status', '!=', Account::STATUS_DISABLED)
            ->orderBy('id', 'asc')
            ->get();

        $results = [];
        foreach ($accounts as $account) {
            $result = $this->accountService->testAccount($account);
            $results[] = [
                'id'      => $account->id,
                'name'    => $account->name,
                'status'  => (int) $account->status,
                'success' => $result['success'],
                'message' => $result['message'],
            ];
        }

        $successCount = count(array_filter($results, fn ($r) => $r['success']));

        return response()->json([
            'code'    => 0,
            'success' => true,
            'message' => "测试完成：{$successCount}/" . count($results) . " 个账号连通",
            'data'    => $results,
        ]);
    }

    /**
     * 设置账号优先级
     *
     * 设为优先：priority=1，下次请求优先使用该账号
     * 取消优先：priority=0，恢复按 call_count 轮询
     *
     * 同一时刻可有多个账号为优先状态，按 priority DESC, call_count ASC 排序。
     */
    public function setPriority(Request $request, int $id): JsonResponse
    {
        $account = Account::findOrFail($id);

        $priority = (int) $request->json('priority', 0);
        $priority = $priority > 0 ? 1 : 0; // 仅 0 或 1

        $account->update(['priority' => $priority]);

        $msg = $priority === 1 ? '已设为优先使用，下次请求将优先选择该账号' : '已取消优先，恢复轮询选择';
        return response()->json([
            'code'    => 0,
            'success' => true,
            'message' => $msg,
        ]);
    }

    /**
     * 脱敏 token：保留前6后4字符，中间用 * 打码
     */
    protected function maskToken(?string $token): string
    {
        if (!$token) {
            return '';
        }
        $len = strlen($token);
        if ($len <= 10) {
            return str_repeat('*', $len);
        }
        return substr($token, 0, 6) . str_repeat('*', $len - 10) . substr($token, -4);
    }
}