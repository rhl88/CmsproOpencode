<?php

namespace App\Apps\CmsproOpencode\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * OpenCode 模型缓存
 *
 * 命名为 OpencodeModel 以避免与 Illuminate\Database\Eloquent\Model 冲突。
 * 取代原 model_aliases 别名表：
 * - model_id   请求上游的真实模型标识（如 glm-5.3-flash-free）
 * - model_name 对客户端暴露的调用名/别名
 */
class OpencodeModel extends Model
{
    protected $table = 'app_cmspro_opencode_models';

    const CREATED_AT = 'create_time';
    const UPDATED_AT = 'update_time';

    protected $fillable = [
        'model_id',
        'model_name',
        'provider',
        'context_length',
        'max_output_tokens',
        'supports_image',
        'is_active',
        'sort',
    ];

    protected $casts = [
        'context_length'    => 'integer',
        'max_output_tokens' => 'integer',
        'supports_image'    => 'integer',
        'is_active'         => 'integer',
        'sort'              => 'integer',
        'create_time'       => 'datetime:Y-m-d H:i:s',
        'update_time'       => 'datetime:Y-m-d H:i:s',
    ];

    protected function serializeDate(\DateTimeInterface $date): string
    {
        return $date->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s');
    }

    /**
     * 转换为 OpenAI 兼容的模型对象格式
     *
     * 对外暴露 model_name（别名）作为 id，客户端调用 /v1/models 看到的是别名，
     * 调用 /v1/chat/completions 时填此别名即可。
     */
    public function toOpenAiObject(): array
    {
        return [
            'id'       => $this->model_name ?: $this->model_id,
            'object'   => 'model',
            'created'  => $this->create_time ? strtotime($this->create_time) : time(),
            'owned_by' => $this->provider ?? 'opencode',
        ];
    }
}