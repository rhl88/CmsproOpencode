<?php

namespace App\Apps\CmsproOpencode\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 账号-模型最近成功请求记录
 *
 * 按"账号+模型"维度记录最近一次成功请求时刻，用于请求间隔（限频）门控：
 * 同一账号对同一模型，两次成功请求之间需间隔 model_request_interval 分钟，
 * 不足间隔的账号在选号时跳过，请求轮换到下一个账号。
 *
 * 同一账号的不同模型独立计算：A 账号的 glm-5.3-flash-free 冷却中，
 * 不影响 A 账号使用 deepseek-v4.1-flash-free。
 */
class ModelUsage extends Model
{
    protected $table = 'app_cmspro_opencode_model_usage';

    public $timestamps = false;

    protected $fillable = [
        'account_id',
        'model_id',
        'last_success_at',
    ];

    protected $casts = [
        'account_id'      => 'integer',
        'last_success_at' => 'datetime:Y-m-d H:i:s',
        'create_time'     => 'datetime:Y-m-d H:i:s',
        'update_time'     => 'datetime:Y-m-d H:i:s',
    ];
}