<?php

namespace App\Apps\CmsproOpencode\Controllers\Admin;

use App\Apps\CmsproOpencode\Models\OpencodeModel;
use App\Apps\CmsproOpencode\Services\ModelService;
use App\Apps\CmsproOpencode\Services\ProxyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\Response;

class ModelController extends Controller
{
    protected ModelService $modelService;

    protected ProxyService $proxyService;

    public function __construct()
    {
        $this->modelService = app(ModelService::class);
        $this->proxyService = app(ProxyService::class);
    }

    /**
     * 模型列表页
     */
    public function index()
    {
        return view('cmspro.opencode::Admin.models.index');
    }

    /**
     * 编辑模型表单页
     */
    public function edit(int $id)
    {
        $model = OpencodeModel::findOrFail($id);
        return view('cmspro.opencode::Admin.models.form', compact('model'));
    }

    /**
     * 模型列表数据（AJAX）
     */
    public function list(Request $request): JsonResponse
    {
        $page = (int) $request->get('page', 1);
        $perPage = (int) min($request->get('per_page', 20), 100);
        $keyword = trim((string) $request->get('keyword', ''));

        $query = OpencodeModel::query();
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('model_id', 'like', "%{$keyword}%")
                  ->orWhere('model_name', 'like', "%{$keyword}%");
            });
        }

        $total = $query->count();
        $items = $query->orderBy('sort', 'asc')
            ->orderBy('id', 'asc')
            ->forPage($page, $perPage)
            ->get();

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
     * 从 OpenCode 拉取刷新模型列表
     */
    public function refresh(): JsonResponse
    {
        $result = $this->modelService->refreshModels();
        return response()->json($result, $result['success'] ? 200 : 400);
    }

    /**
     * 切换模型启用状态
     */
    public function toggle(int $id): JsonResponse
    {
        $success = $this->modelService->toggleActive($id);
        if (!$success) {
            return response()->json(['success' => false, 'message' => '模型不存在'], 404);
        }
        return response()->json(['success' => true, 'message' => '状态已切换']);
    }

    /**
     * 更新模型信息
     *
     * model_name 作为对外暴露的别名，需保证全局唯一，否则映射会冲突。
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $model = OpencodeModel::findOrFail($id);

        $validated = $request->validate([
            'model_name'     => 'required|string|max:100',
            'sort'           => 'nullable|integer|min:0',
            'is_active'      => 'nullable|integer|in:0,1',
            'supports_image' => 'nullable|integer|in:0,1',
        ]);

        $modelName = trim($validated['model_name']);
        if ($modelName === '') {
            return response()->json(['success' => false, 'message' => '模型名称不能为空'], 422);
        }

        // 校验别名唯一性（排除自身）
        $exists = OpencodeModel::where('model_name', $modelName)
            ->where('id', '!=', $id)
            ->exists();
        if ($exists) {
            return response()->json(['success' => false, 'message' => '模型名称已存在，请使用其他名称（别名不可重复）'], 422);
        }

        $updateData = ['model_name' => $modelName];
        if (isset($validated['sort'])) {
            $updateData['sort'] = $validated['sort'];
        }
        if (isset($validated['is_active'])) {
            $updateData['is_active'] = $validated['is_active'];
        }
        if (isset($validated['supports_image'])) {
            $updateData['supports_image'] = $validated['supports_image'];
        }

        $model->update($updateData);

        return response()->json(['success' => true, 'message' => '模型已更新']);
    }

    /**
     * 模型对话测试页
     */
    public function test(int $id)
    {
        $model = OpencodeModel::findOrFail($id);
        return view('cmspro.opencode::Admin.models.test', compact('model'));
    }

    /**
     * 模型对话测试（后台管理员自测工具）
     *
     * 复用生产链路（选号、入场券注入、代理出口、故障转移、调用日志全走真实流程）：
     * - stream=true：走 ProxyService::streamChatCompletions，以 SSE 实时推送
     *   思考过程（delta.reasoning*）与正文（delta.content），前端可逐字渲染；
     * - stream 缺省或 false：走 bufferedChatCompletions，一次性返回 OpenAI 兼容完整响应。
     *
     * 入参校验失败时两种模式均返回 JSON 400（尚未开始流式输出）。
     */
    public function testChat(Request $request, int $id): Response
    {
        $model = OpencodeModel::findOrFail($id);
        $messages = $request->input('messages');

        if (!is_array($messages) || $messages === []) {
            return response()->json([
                'error' => ['message' => 'messages 参数不能为空', 'type' => 'invalid_request_error', 'code' => 400],
            ], 400);
        }

        // 对外别名（model_name）解析为真实 model_id，与对外 API 同一逻辑
        $resolved = $this->modelService->resolveModelWithCapability($model->model_name);
        $stream = $request->boolean('stream');

        if ($stream) {
            return $this->proxyService->streamChatCompletions([
                'model'    => $resolved['model_id'],
                'messages' => $messages,
                'stream'   => true,
            ], $request->ip());
        }

        $result = $this->proxyService->bufferedChatCompletions([
            'model'    => $resolved['model_id'],
            'messages' => $messages,
            'stream'   => false,
        ], $request->ip());

        if (isset($result['error'])) {
            $httpCode = $result['error']['code'] ?? 502;
            return response()->json($result, $httpCode);
        }

        return response()->json($result);
    }
}