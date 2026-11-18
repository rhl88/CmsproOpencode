<?php

namespace App\Apps\CmsproOpencode\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * OpenCode 账号
 *
 * 与 Cline 不同：OpenCode 使用长期有效的静态 API Key（oc_sk_ 前缀），
 * 无 OAuth 刷新流程，因此不存储 access_token / token_expires_at，
 * 凭证本身即 api_key。
 */
class Account extends Model
{
    protected $table = 'app_cmspro_opencode_accounts';

    const CREATED_AT = 'create_time';
    const UPDATED_AT = 'update_time';

    // 账号状态常量
    public const STATUS_DISABLED    = 0;
    public const STATUS_ACTIVE      = 1;
    public const STATUS_EXHAUSTED   = 2;
    public const STATUS_AUTH_FAILED = 3; // Key 失效，需重新配置

    protected $fillable = [
        'name',
        'api_key',
        'status',
        'exhausted_at',
        'last_used_at',
        'call_count',
        'priority',
        'auth_time',
        'last_proxy_ip',
    ];

    protected $casts = [
        'status'       => 'integer',
        'call_count'   => 'integer',
        'priority'     => 'integer',
        'exhausted_at' => 'datetime:Y-m-d H:i:s',
        'last_used_at' => 'datetime:Y-m-d H:i:s',
        'auth_time'    => 'datetime:Y-m-d H:i:s',
        'create_time'  => 'datetime:Y-m-d H:i:s',
        'update_time'  => 'datetime:Y-m-d H:i:s',
    ];

    protected $hidden = [
        'api_key',
    ];

    protected function serializeDate(\DateTimeInterface $date): string
    {
        return $date->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s');
    }

    /**
     * 账号是否可用
     */
    public function isAvailable(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * 账号是否需要自动恢复（额度耗尽超过 auto_recover_hours 后自动转回启用）
     */
    public function needsRecover(int $autoRecoverHours): bool
    {
        if ($this->status !== self::STATUS_EXHAUSTED || !$this->exhausted_at) {
            return false;
        }
        return $this->exhausted_at->addHours($autoRecoverHours)->isPast();
    }
}