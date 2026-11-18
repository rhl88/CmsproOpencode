<?php

namespace App\Apps\CmsproOpencode\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * OpenCode 代理调用日志
 *
 * status 值域：success | failed | interrupted
 * （interrupted = 客户端正常断开，不算失败，避免日志页大量"假失败"）
 */
class OpencodeLog extends Model
{
    protected $table = 'app_cmspro_opencode_logs';

    // 日志表仅有 create_time，无 update_time
    const CREATED_AT = 'create_time';
    const UPDATED_AT = null;

    protected $fillable = [
        'account_id',
        'model',
        'stream',
        'prompt_tokens',
        'completion_tokens',
        'total_tokens',
        'duration_ms',
        'status',
        'error_message',
        'error_kind',
        'attempt',
        'client_ip',
        'proxy_ip',
    ];

    protected $casts = [
        'account_id'        => 'integer',
        'stream'            => 'integer',
        'prompt_tokens'     => 'integer',
        'completion_tokens' => 'integer',
        'total_tokens'      => 'integer',
        'duration_ms'       => 'integer',
        'attempt'           => 'integer',
        'create_time'       => 'datetime:Y-m-d H:i:s',
    ];

    /**
     * 序列化日期时强制输出北京时间
     */
    protected function serializeDate(\DateTimeInterface $date): string
    {
        return $date->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s');
    }
}