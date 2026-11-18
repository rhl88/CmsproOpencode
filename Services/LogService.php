<?php

namespace App\Apps\CmsproOpencode\Services;

use App\Apps\CmsproOpencode\Models\OpencodeLog;
use Illuminate\Support\Facades\DB;

/**
 * 调用日志服务
 *
 * 职责：记录调用日志、统计聚合、日志查询
 */
class LogService
{
    /**
     * 记录一条调用日志
     *
     * 日志写入是旁路行为：调用方已在外层判断 log_enabled 开关，
     * 此处不再重复守卫，保持与 Clineproxy 一致的行为。
     */
    public function log(array $data): OpencodeLog
    {
        return OpencodeLog::create([
            'account_id'        => $data['account_id'] ?? null,
            'model'             => $data['model'] ?? '',
            'stream'            => $data['stream'] ?? 1,
            'prompt_tokens'     => $data['prompt_tokens'] ?? null,
            'completion_tokens' => $data['completion_tokens'] ?? null,
            'total_tokens'      => $data['total_tokens'] ?? null,
            'duration_ms'       => $data['duration_ms'] ?? null,
            'status'            => $data['status'] ?? 'success',
            'error_message'     => $data['error_message'] ?? null,
            'error_kind'        => $data['error_kind'] ?? null,
            'attempt'           => $data['attempt'] ?? null,
            'client_ip'         => $data['client_ip'] ?? null,
            'proxy_ip'          => $data['proxy_ip'] ?? null,
        ]);
    }

    /**
     * 获取控制面板统计数据
     */
    public function getStatistics(): array
    {
        $today = now()->format('Y-m-d');

        $todayStats = OpencodeLog::whereDate('create_time', $today)
            ->selectRaw('COUNT(*) as total_calls')
            ->selectRaw("SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) as success_calls")
            ->selectRaw('COALESCE(SUM(total_tokens), 0) as total_tokens')
            ->selectRaw('COALESCE(SUM(prompt_tokens), 0) as prompt_tokens')
            ->selectRaw('COALESCE(SUM(completion_tokens), 0) as completion_tokens')
            ->first();

        $totalStats = OpencodeLog::selectRaw('COUNT(*) as total_calls')
            ->selectRaw('COALESCE(SUM(total_tokens), 0) as total_tokens')
            ->first();

        $successRate = 0;
        if ($todayStats && $todayStats->total_calls > 0) {
            $successRate = round(($todayStats->success_calls / $todayStats->total_calls) * 100, 2);
        }

        return [
            'today_calls'         => $todayStats->total_calls ?? 0,
            'today_success_rate'  => $successRate,
            'today_total_tokens'  => $todayStats->total_tokens ?? 0,
            'today_prompt_tokens' => $todayStats->prompt_tokens ?? 0,
            'today_output_tokens' => $todayStats->completion_tokens ?? 0,
            'total_calls'         => $totalStats->total_calls ?? 0,
            'total_tokens'        => $totalStats->total_tokens ?? 0,
        ];
    }

    /**
     * 获取最近日志（用于控制面板展示）
     *
     * 关联账号表附加 account_name 字段，便于前端展示账号名称。
     */
    public function getRecentLogs(int $limit = 10)
    {
        return OpencodeLog::leftJoin('app_cmspro_opencode_accounts as a', 'app_cmspro_opencode_logs.account_id', '=', 'a.id')
            ->select('app_cmspro_opencode_logs.*')
            ->selectRaw('a.name as account_name')
            ->orderBy('app_cmspro_opencode_logs.id', 'desc')
            ->limit($limit)
            ->get();
    }

    /**
     * 获取按模型分组的调用统计
     */
    public function getModelStats(int $days = 7): array
    {
        $startDate = now()->subDays($days)->format('Y-m-d');

        return OpencodeLog::where('create_time', '>=', $startDate)
            ->select('model', DB::raw('COUNT(*) as call_count'), DB::raw('COALESCE(SUM(total_tokens), 0) as tokens'))
            ->groupBy('model')
            ->orderByDesc('call_count')
            ->get()
            ->toArray();
    }
}