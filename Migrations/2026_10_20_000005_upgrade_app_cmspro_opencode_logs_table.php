<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 调用日志表升级：对齐多账号 / 双通道架构
 *
 * 1) 列名对齐（沿用 Clineproxy 命名，便于双通道日志结构统一）：
 *    tokens_input      → prompt_tokens
 *    tokens_output     → completion_tokens
 *    elapsed_ms        → duration_ms
 *    ip                → client_ip
 * 2) 新增列：
 *    account_id   使用的账号ID（多账号选号留痕）
 *    stream       是否流式（1=是 0=否）
 *    total_tokens 总 tokens
 *    proxy_ip     实际使用的出口代理端点（直连为 NULL）
 *    error_kind   错误分类（Go 通道回调透传）
 *    attempt      尝试轮次（1=首轮，>1=换号重试的中间尝试）
 *
 * 全部操作以 hasColumn 守卫，保证重复执行幂等（不影响已升级的环境）。
 */
return new class extends Migration
{
    /** 旧列名 => 新列名 */
    protected const RENAME_MAP = [
        'tokens_input'  => 'prompt_tokens',
        'tokens_output' => 'completion_tokens',
        'elapsed_ms'    => 'duration_ms',
        'ip'            => 'client_ip',
    ];

    public function up(): void
    {
        if (!Schema::hasTable('app_cmspro_opencode_logs')) {
            return;
        }

        $table = 'app_cmspro_opencode_logs';

        // 1) 列重命名（幂等：仅当旧列存在且新列不存在时执行）
        foreach (self::RENAME_MAP as $old => $new) {
            if (Schema::hasColumn($table, $old) && !Schema::hasColumn($table, $new)) {
                Schema::table($table, function (Blueprint $blueprint) use ($old, $new) {
                    $blueprint->renameColumn($old, $new);
                });
            }
        }

        // 2) 新增列（幂等：逐列判断）
        Schema::table($table, function (Blueprint $blueprint) use ($table) {
            if (!Schema::hasColumn($table, 'account_id')) {
                $blueprint->unsignedBigInteger('account_id')->nullable()->after('id')
                    ->comment('使用的 OpenCode 账号ID');
            }
            if (!Schema::hasColumn($table, 'stream')) {
                $blueprint->unsignedTinyInteger('stream')->default(1)->after('model')
                    ->comment('是否流式：1=是 0=否');
            }
            if (!Schema::hasColumn($table, 'total_tokens')) {
                $blueprint->unsignedInteger('total_tokens')->nullable()->after('completion_tokens')
                    ->comment('总 tokens');
            }
            if (!Schema::hasColumn($table, 'proxy_ip')) {
                $blueprint->string('proxy_ip', 255)->nullable()->after('client_ip')
                    ->comment('使用的代理端点（protocol://host:port），直连为 NULL');
            }
            if (!Schema::hasColumn($table, 'error_kind')) {
                $blueprint->string('error_kind', 20)->nullable()->after('error_message')
                    ->comment('错误分类：client/connect/timeout/upstream/rate_limit/auth/quota');
            }
            if (!Schema::hasColumn($table, 'attempt')) {
                $blueprint->unsignedTinyInteger('attempt')->nullable()->after('error_kind')
                    ->comment('尝试轮次：1=首轮，>1=换号重试的中间尝试');
            }
        });

        // 3) 账号维度索引（配合账号筛选/统计）
        // 索引名加应用前缀：SQLite 的索引名是库级全局唯一，避免与其它表同名冲突
        $driver = Schema::getConnection()->getDriverName();
        if ($driver !== 'sqlite') {
            $indexes = collect(DB::select("SHOW INDEX FROM {$table}"))->pluck('Key_name')->all();
            if (!in_array('idx_opencode_logs_account_id', $indexes, true)) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->index('account_id', 'idx_opencode_logs_account_id');
                });
            }
        } else {
            if (!Schema::hasIndex($table, 'idx_opencode_logs_account_id')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->index('account_id', 'idx_opencode_logs_account_id');
                });
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('app_cmspro_opencode_logs')) {
            return;
        }

        $table = 'app_cmspro_opencode_logs';

        Schema::table($table, function (Blueprint $blueprint) use ($table) {
            foreach (['account_id', 'stream', 'total_tokens', 'proxy_ip', 'error_kind', 'attempt'] as $column) {
                if (Schema::hasColumn($table, $column)) {
                    $blueprint->dropColumn($column);
                }
            }
        });

        // 反向重命名（幂等）
        foreach (self::RENAME_MAP as $old => $new) {
            if (Schema::hasColumn($table, $new) && !Schema::hasColumn($table, $old)) {
                Schema::table($table, function (Blueprint $blueprint) use ($old, $new) {
                    $blueprint->renameColumn($new, $old);
                });
            }
        }
    }
};