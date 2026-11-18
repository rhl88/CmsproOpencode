<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 上游端点切换到 GO 通道
 *
 * 背景：OpenCode 官方已于 2026-09-23 对非官方客户端关闭免费层（无法通过请求头
 * 或客户端伪装绕过）；原 api_base 指向的 `.../inference/openai/v1` 又不提供
 * /models（请求返回 404 空体），导致账号测试与模型刷新双双失败。实测 GO 通道
 * `.../inference/go/v1` 同时提供 /models 与 /chat/completions，且其模型清单与
 * 对话目录一致，故对话与模型列表统一走 GO 通道。
 *
 * 处理：
 * 1. 存量 api_base：仅当其仍等于旧默认值时才切换为 GO 通道（用户自定地址不动）
 * 2. 清理中间设计残留的 models_base 行（该键为过渡版本产物，已废弃；
 *    幂等：不存在则跳过）
 *
 * 注意：Config/opencode.php 的默认值会在此后被 ServiceProvider 从数据库覆盖，
 * 故已安装实例必须靠本迁移修正存量值，仅改配置文件默认值不生效。
 *
 * 幂等：重复执行安全；down() 回退 api_base（models_base 为被废弃数据，
 * 不回补）。
 */
return new class extends Migration
{
    /** 设置表名 */
    protected const TABLE = 'app_cmspro_opencode_settings';

    /** 旧上游地址（历史上游端点） */
    protected const OLD_API_BASE = 'https://opencode.ai/inference/openai/v1';

    /** 新上游地址（GO 通道，对话与模型列表共用） */
    protected const NEW_API_BASE = 'https://opencode.ai/inference/go/v1';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        $now = date('Y-m-d H:i:s');

        // 1. 存量上游地址：仅当仍为旧默认值时切换为 GO 通道
        DB::table(self::TABLE)
            ->where('key', 'api_base')
            ->where('value', self::OLD_API_BASE)
            ->update([
                'value'       => self::NEW_API_BASE,
                'description' => '上游端点基础地址（GO 通道，对话与模型列表共用；对话需账号已订阅 OpenCode Go）',
                'update_time' => $now,
            ]);

        // 2. 清理过渡版本遗留的 models_base 行（已废弃，避免在设置页出现孤立项）
        DB::table(self::TABLE)->where('key', 'models_base')->delete();
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        // 回退上游地址（仅当仍为本迁移写入的 GO 通道值）
        DB::table(self::TABLE)
            ->where('key', 'api_base')
            ->where('value', self::NEW_API_BASE)
            ->update([
                'value'       => self::OLD_API_BASE,
                'description' => 'OpenCode 上游 API 基础地址',
                'update_time' => date('Y-m-d H:i:s'),
            ]);
    }
};