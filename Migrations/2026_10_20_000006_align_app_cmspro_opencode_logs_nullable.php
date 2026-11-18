<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 调用日志表约束对齐：tokens / 耗时允许为空
 *
 * 背景：日志的 tokens 与耗时由上游 usage 回传，Go 透传通道回调可能只带
 * 其中部分字段，缺失时应落 NULL 表示"未知"。而这三列自建表起即为
 * NOT NULL DEFAULT 0 约束（000005 仅重命名列名，未放宽约束），会导致
 * 回调落库报 NOT NULL constraint failed。
 *
 * 处理：对齐 Clineproxy 日志表结构，改为 nullable（SQLite 与 MySQL 均支持）。
 * 幂等：逐列 hasColumn 判断，重复执行安全；已安装环境可直接升级。
 */
return new class extends Migration
{
    /** 待放宽约束的列 => 注释 */
    protected const NULLABLE_COLUMNS = [
        'prompt_tokens'     => '输入 tokens',
        'completion_tokens' => '输出 tokens',
        'duration_ms'       => '耗时（毫秒）',
    ];

    public function up(): void
    {
        $table = 'app_cmspro_opencode_logs';

        if (!Schema::hasTable($table)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($table) {
            foreach (self::NULLABLE_COLUMNS as $column => $comment) {
                if (Schema::hasColumn($table, $column)) {
                    $blueprint->unsignedInteger($column)->nullable()->comment($comment)->change();
                }
            }
        });
    }

    public function down(): void
    {
        $table = 'app_cmspro_opencode_logs';

        if (!Schema::hasTable($table)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($table) {
            foreach (self::NULLABLE_COLUMNS as $column => $comment) {
                if (Schema::hasColumn($table, $column)) {
                    $blueprint->unsignedInteger($column)->default(0)->comment($comment)->change();
                }
            }
        });
    }
};