<?php

namespace App\Apps\CmsproOpencode\Controllers\Proxy;

use App\Apps\CmsproOpencode\Services\ModelService;
use App\Apps\CmsproOpencode\Services\ProxyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * OpenAI 兼容 API 控制器（对外）
 *
 * 端点：
 * - POST /api/opencode/v1/chat/completions  聊天补全（流式/非流式）
 * - GET  /api/opencode/v1/models            模型列表
 */
class ProxyController extends Controller
{
    protected ProxyService $proxyService;
    protected ModelService $modelService;

    public function __construct()
    {
        $this->proxyService = app(ProxyService::class);
        $this->modelService = app(ModelService::class);
    }

    /**
     * 处理 Chat Completions 请求
     */
    public function chatCompletions(Request $request): mixed
    {
        // 1. API 密钥鉴权
        $authResult = $this->authenticate($request);
        if ($authResult !== null) {
            return $authResult;
        }

        // 2. 解析请求参数
        $json = $request->json()->all();
        $messages = $json['messages'] ?? [];

        if (empty($messages)) {
            return response()->json([
                'error' => ['message' => 'messages 参数不能为空', 'type' => 'invalid_request_error', 'code' => 400],
            ], 400);
        }

        // 3. 填充默认模型
        if (empty($json['model'])) {
            $json['model'] = config('apps.cmspro.opencode.default_model', 'glm-5.3-flash-free');
        }

        // 4. 模型标识解析（含能力声明）
        $resolved = $this->modelService->resolveModelWithCapability($json['model']);
        $json['model'] = $resolved['model_id'];

        // 5. 图片输入能力校验：请求含图片但模型不支持时提前拦截
        $hasImageInput = $this->hasImageContent($messages);
        if ($hasImageInput && $resolved['supports_image'] !== 1) {
            $modelLabel = $resolved['found'] ? $json['model'] : ($json['model'] . '（未入库）');
            return response()->json([
                'error' => [
                    'message' => "模型 {$modelLabel} 不支持图片输入，请选择支持图片的模型或在该模型后台设置中开启图片能力",
                    'type'    => 'invalid_request_error',
                    'code'    => 400,
                ],
            ], 400);
        }

        // 6. 流式 / 非流式分发
        $clientIp = $request->ip();
        if (!empty($json['stream'])) {
            return $this->proxyService->streamChatCompletions($json, $clientIp);
        }

        $result = $this->proxyService->bufferedChatCompletions($json, $clientIp);

        if (isset($result['error'])) {
            $httpCode = $result['error']['code'] ?? 502;
            return response()->json($result, $httpCode);
        }

        return response()->json($result);
    }

    /**
     * 检测 messages 数组中是否包含图片输入
     *
     * OpenAI 多模态格式：content 为数组且包含 type=image_url 的项。
     * 兼容 content 为字符串的纯文本请求（不含图片）。
     */
    protected function hasImageContent(array $messages): bool
    {
        foreach ($messages as $message) {
            $content = $message['content'] ?? null;
            if (!is_array($content)) {
                continue;
            }
            foreach ($content as $item) {
                if (isset($item['type']) && $item['type'] === 'image_url') {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * 获取可用模型列表（OpenAI 兼容格式）
     */
    public function listModels(Request $request): JsonResponse
    {
        $authResult = $this->authenticate($request);
        if ($authResult !== null) {
            return $authResult;
        }

        $models = $this->modelService->getModelListForOpenAi();
        return response()->json([
            'object' => 'list',
            'data'   => $models,
        ]);
    }

    /**
     * API 密钥鉴权
     */
    protected function authenticate(Request $request): ?JsonResponse
    {
        $proxyApiKey = config('apps.cmspro.opencode.proxy_api_key', '');
        if (empty($proxyApiKey)) {
            // 未配置密钥则不鉴权（仅限内网调试使用）
            return null;
        }

        $bearerToken = $request->bearerToken();
        if (!$bearerToken || $bearerToken !== $proxyApiKey) {
            return response()->json([
                'error' => ['message' => '无效的 API 密钥', 'type' => 'authentication_error', 'code' => 401],
            ], 401);
        }

        return null;
    }
}