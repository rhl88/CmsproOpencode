<?php

use Illuminate\Support\Facades\Route;

// 对外 OpenAI 兼容 API（第三方客户端直接调用）
// 完整路径 = proxy_prefix（默认 api/opencode/v1，已含应用命名空间 + 版本号）
// 例：/api/opencode/v1/chat/completions
Route::prefix(config('apps.cmspro.opencode.proxy_prefix', 'api/opencode/v1'))->group(function () {
    Route::post('chat/completions', 'ProxyController@chatCompletions');
    Route::get('models', 'ProxyController@listModels');
    // 兼容根路径访问
    Route::get('/', 'ProxyController@listModels');
});

// Go 透传内部接口（CmsproLocalservice AI 透传处理器专用，本机 9501 调用）
// 固定路径与 Go 侧契约 /api/{app}/internal/{action} 对齐，不随 proxy_prefix 变动：
// 决策：Go 转发前调用，完成鉴权/选号/出口分配/入场券注入；
// 回调：流结束后落日志并维护账号/出口状态
Route::post('api/opencode/internal/dispatch', 'InternalController@dispatch');
Route::post('api/opencode/internal/log-callback', 'InternalController@logCallback');