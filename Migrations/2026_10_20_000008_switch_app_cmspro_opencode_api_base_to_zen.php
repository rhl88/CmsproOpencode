<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 上游端点从 GO 通道切回 Zen 通道
 *
 * 背景：前次迁移（..._000007）把 api_base 切到 GO 通道 `.../inference/go/v1`，
 * 但实测确证：
 * - 免费模型只在 Zen 端点 `.../inference/v1` 返回 200；GO 端点对免费模型返回
 *   400 `Model is unavailable`（该端点仅服务已订阅 OpenCode Go 的账号）；
 * - 免费层准入并非"已关闭"，而是按 CLI 特征校验（UA 前缀 + `ses_`+12位hex+
 *   14位Base62 形状的会话 ID + stream=true 且 tools 含 read）；
 * - 现网账号未订阅 OpenCode Go。
 * 故对话与模型列表统一改回 Zen 端点。
 *
 * 处理：存量 api_base 仅当其仍等于上一版默认值（GO 通道）时才切换为 Zen 通道，
 * 用户自定地址保持不变。
 *
 * 注意：Config/opencode.php 的默认值会在此后被 ServiceProvider 从数据库覆盖，
 * 故已安装实例必须靠本迁移修正存量值，仅改配置文件默认值不生效。
 *
 * 幂等：重复执行安全；down() 回退为 GO 通道值。
 */
return new class extends Migration
{
    /** 设置表名 */
    protected const TABLE = 'app_cmspro_opencode_settings';

    /** 旧上游地址（GO 通道，上一版默认值） */
    protected const OLD_API_BASE = 'https://opencode.ai/inference/go/v1';

    /** 新上游地址（Zen 通道，对话与模型列表共用；免费模型可用） */
    protected const NEW_API_BASE = 'https://opencode.ai/inference/v1';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        // 存量上游地址：仅当仍为上一版默认值时切换为 Zen 通道
        DB::table(self::TABLE)
            ->where('key', 'api_base')
            ->where('value', self::OLD_API_BASE)
            ->update([
                'value'       => self::NEW_API_BASE,
                'description' => '上游端点基础地址（默认 Zen 通道，对话与模型列表共用；免费模型可用）',
                'update_time' => date('Y-m-d H:i:s'),
            ]);
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        // 回退上游地址（仅当仍为本迁移写入的 Zen 通道值）
        DB::table(self::TABLE)
            ->where('key', 'api_base')
            ->where('value', self::NEW_API_BASE)
            ->update([
                'value'       => self::OLD_API_BASE,
                'description' => '上游端点基础地址（GO 通道，对话与模型列表共用；对话需账号已订阅 OpenCode Go）',
                'update_time' => date('Y-m-d H:i:s'),
            ]);
    }
};