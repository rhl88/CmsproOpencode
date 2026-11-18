<?php

namespace App\Apps\CmsproOpencode\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * 代理 IP 池模型
 *
 * 对应表 app_cmspro_opencode_proxy_ips，存储代理服务器配置。
 * 占用状态存储在 Cache 运行态（ProxyIpPoolService 管理），不持久化。
 */
class ProxyIp extends Model
{
    protected $table = 'app_cmspro_opencode_proxy_ips';

    const CREATED_AT = 'create_time';
    const UPDATED_AT = 'update_time';

    // 状态常量
    public const STATUS_DISABLED = 0;
    public const STATUS_ACTIVE   = 1;

    protected $fillable = [
        'host',
        'port',
        'protocol',
        'username',
        'password',
        'status',
        'remark',
        'fail_count',
        'last_check_at',
        'last_error',
        'auto_disabled',
    ];

    protected $casts = [
        'port'          => 'integer',
        'status'        => 'integer',
        'fail_count'    => 'integer',
        'auto_disabled' => 'integer',
        'create_time'   => 'datetime:Y-m-d H:i:s',
        'update_time'   => 'datetime:Y-m-d H:i:s',
        'last_check_at' => 'datetime:Y-m-d H:i:s',
    ];

    protected $hidden = [
        'password',
    ];

    protected function serializeDate(\DateTimeInterface $date): string
    {
        return $date->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s');
    }

    /**
     * 构建 Guzzle proxy 选项值
     *
     * @return string 如 "http://user:pass@host:port" 或 "socks5h://host:port"
     */
    public function buildProxyUrl(): string
    {
        // 协议 → Guzzle proxy scheme 映射：
        // - socks5/socks5h 使用 socks5h：域名在代理端解析，避免本地 DNS 查询泄露
        // - https 代理经 HTTP CONNECT 隧道，统一走 http scheme
        $schemes = [
            'http'    => 'http',
            'https'   => 'http',
            'socks4'  => 'socks4',
            'socks5'  => 'socks5h',
            'socks5h' => 'socks5h',
        ];
        $scheme = $schemes[$this->protocol] ?? 'http';

        $auth = '';
        if ($this->username && $this->password) {
            $auth = urlencode($this->username) . ':' . urlencode($this->password) . '@';
        } elseif ($this->username) {
            $auth = urlencode($this->username) . '@';
        }

        return "{$scheme}://{$auth}{$this->host}:{$this->port}";
    }

    /**
     * 密码加密存储、解密读取
     *
     * 解密失败（历史明文数据或异常密文）时兜底返回原始值，避免单条脏数据
     * 导致整个代理池调度链路抛异常、影响所有对话。
     */
    protected function password(): Attribute
    {
        return Attribute::make(
            get: function (?string $value) {
                if (!$value) {
                    return null;
                }
                try {
                    return Crypt::decryptString($value);
                } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
                    return $value;
                }
            },
            set: fn (?string $value) => $value ? Crypt::encryptString($value) : null,
        );
    }

    /**
     * 是否启用
     */
    public function scopeEnabled($query)
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }
}