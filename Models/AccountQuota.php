<?php

namespace App\Apps\CmsproOpencode\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 账号-模型额度耗尽记录
 *
 * 按"账号+模型"维度记录额度耗尽状态。
 * 同一账号的不同模型独立计算：A 账号的 glm-5.3-flash-free 耗尽
 * 不影响 A 账号使用 deepseek-v4.1-flash-free。
 */
class AccountQuota extends Model
{
    protected $table = 'app_cmspro_opencode_account_quota';

    public $timestamps = false;

    protected $fillable = [
        'account_id',
        'model_id',
        'exhausted_at',
    ];

    protected $casts = [
        'account_id'   => 'integer',
        'exhausted_at' => 'datetime:Y-m-d H:i:s',
        'create_time'  => 'datetime:Y-m-d H:i:s',
        'update_time'  => 'datetime:Y-m-d H:i:s',
    ];
}