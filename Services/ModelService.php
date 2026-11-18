<?php

namespace App\Apps\CmsproOpencode\Services;

use App\Apps\CmsproOpencode\Models\OpencodeModel;
use Illuminate\Support\Facades\Log;

/**
 * 模型列表管理服务
 *
 * 职责：模型列表 CRUD、从 OpenCode 拉取刷新、OpenAI 兼容格式输出
 */
class ModelService
{
    protected OpencodeApiClient $client;
    protected AccountService $accountService;

    public function __construct(OpencodeApiClient $client, AccountService $accountService)
    {
        $this->client = $client;
        $this->accountService = $accountService;
    }

    /**
     * 获取所有启用的模型（按 sort 排序）
     */
    public function getActiveModels()
    {
        return OpencodeModel::where('is_active', 1)
            ->orderBy('sort', 'asc')
            ->orderBy('id', 'asc')
            ->get();
    }

    /**
     * 获取 OpenAI 兼容的模型列表
     */
    public function getModelListForOpenAi(): array
    {
        return $this->getActiveModels()
            ->map(fn (OpencodeModel $model) => $model->toOpenAiObject())
            ->toArray();
    }

    /**
     * 从 OpenCode 拉取模型列表并更新本地缓存
     *
     * 保持上游返回顺序（sort 赋予递增索引），因为免费模型的推荐顺序由上游决定。
     *
     * 注意：model_name 作为对外别名可能已被用户在后台编辑过，
     * 已存在的模型不覆盖 model_name，仅更新其他字段。
     *
     * @return array{success: bool, count: int, message: string}
     */
    public function refreshModels(): array
    {
        $account = $this->accountService->getAvailableAccount();
        if (!$account) {
            return ['success' => false, 'count' => 0, 'message' => '无可用 OpenCode 账号，请先在账号管理中添加'];
        }

        try {
            $apiKey = $this->accountService->getValidAccessToken($account);
            $models = $this->client->getModels($apiKey);

            $count = 0;
            $sortIndex = 0;
            foreach ($models as $model) {
                $modelId = $model['id'] ?? $model['model_id'] ?? null;
                if (!$modelId) {
                    continue;
                }

                $existing = OpencodeModel::where('model_id', $modelId)->first();

                // model_name 作为对外别名：已存在模型保留用户编辑值，新模型默认取 model_id 最后一段
                if ($existing && !empty($existing->model_name)) {
                    $modelName = $existing->model_name;
                } else {
                    $apiName = $model['name'] ?? $model['model_name'] ?? null;
                    $modelName = $apiName ?: $this->shortenModelId($modelId);
                }

                $sortIndex++;
                OpencodeModel::updateOrCreate(
                    ['model_id' => $modelId],
                    [
                        'model_name'        => $modelName,
                        'provider'          => $model['owned_by'] ?? $model['provider'] ?? 'opencode',
                        'context_length'    => $model['context_length'] ?? null,
                        'max_output_tokens' => $model['max_output_tokens'] ?? $model['max_tokens'] ?? null,
                        'sort'              => $sortIndex,
                    ]
                );
                $count++;
            }

            Log::info('[Opencode] 模型列表刷新成功', ['count' => $count, 'account_id' => $account->id]);

            return ['success' => true, 'count' => $count, 'message' => "成功刷新 {$count} 个模型"];
        } catch (OpencodeApiException $e) {
            Log::error('[Opencode] 模型列表刷新失败', ['error' => $e->getMessage()]);
            return ['success' => false, 'count' => 0, 'message' => '刷新失败：' . $e->getMessage()];
        }
    }

    /**
     * 将 model_id 缩短为简短别名（取最后一段斜杠后的部分）
     * 例：anthropic/claude-sonnet-4 → claude-sonnet-4
     */
    protected function shortenModelId(string $modelId): string
    {
        $parts = explode('/', $modelId);
        $short = end($parts);
        return $short !== false && $short !== '' ? $short : $modelId;
    }

    /**
     * 切换模型启用状态
     */
    public function toggleActive(int $id): bool
    {
        $model = OpencodeModel::find($id);
        if (!$model) {
            return false;
        }
        $model->update(['is_active' => $model->is_active ? 0 : 1]);
        return true;
    }

    /**
     * 解析模型标识（支持别名映射）
     *
     * 客户端可传简短别名（model_name），后端将其映射为真实 model_id 调用上游。
     * 查找顺序：model_name → model_id → 原样返回。
     */
    public function resolveModel(string $model): string
    {
        $resolved = $this->resolveModelWithCapability($model);
        return $resolved['model_id'];
    }

    /**
     * 解析模型标识并返回能力声明
     *
     * 返回结构：
     * - model_id: 真实模型ID（用于调用上游）
     * - supports_image: 是否支持图片输入（0=否 1=是）
     * - found: 是否在本地数据库中找到（bool）
     *
     * 当模型未入库时，supports_image 默认为 0（不支持图片），
     * 避免将未知的图片请求透传给不支持的上游模型。
     *
     * @return array{model_id: string, supports_image: int, found: bool}
     */
    public function resolveModelWithCapability(string $model): array
    {
        // 1. 按别名（model_name）查找
        $local = OpencodeModel::where('model_name', $model)->first();
        if ($local) {
            return [
                'model_id'       => $local->model_id,
                'supports_image' => (int) $local->supports_image,
                'found'          => true,
            ];
        }

        // 2. 按真实 model_id 查找
        $local = OpencodeModel::where('model_id', $model)->first();
        if ($local) {
            return [
                'model_id'       => $local->model_id,
                'supports_image' => (int) $local->supports_image,
                'found'          => true,
            ];
        }

        // 3. 本地未命中，原样返回（未入库模型默认不支持图片）
        return [
            'model_id'       => $model,
            'supports_image' => 0,
            'found'          => false,
        ];
    }

    /**
     * 获取模型统计
     */
    public function getStatistics(): array
    {
        return [
            'total'  => OpencodeModel::count(),
            'active' => OpencodeModel::where('is_active', 1)->count(),
        ];
    }
}