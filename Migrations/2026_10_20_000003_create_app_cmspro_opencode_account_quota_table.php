<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 账号-模型额度耗尽记录表
 *
 * 额度耗尽按"账号+模型"两个维度记录：
 * - A 账号的 glm-5.3-flash-free 耗尽，A 账号仍可使用其他免费模型
 * - 同一账号不同模型独立计算
 *
 * 恢复方式：超过 auto_recover_hours 小时后自动删除记录
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_cmspro_opencode_account_quota')) {
            return;
        }

        Schema::create('app_cmspro_opencode_account_quota', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('主键ID');
            $table->unsignedBigInteger('account_id')->comment('账号ID');
            $table->string('model_id', 100)->comment('模型ID（真实标识，如 glm-5.3-flash-free）');
            $table->dateTime('exhausted_at')->comment('额度耗尽时间');
            $table->timestamp('create_time')->nullable()->useCurrent()->comment('创建时间');
            $table->timestamp('update_time')->nullable()->useCurrentOnUpdate()->comment('更新时间');

            // 同一账号+模型只能有一条记录（updateOrCreate 依赖此约束）
            $table->unique(['account_id', 'model_id'], 'uk_opencode_quota_account_model');
            $table->index('exhausted_at', 'idx_opencode_quota_exhausted_at');
        });

        $driver = Schema::getConnection()->getDriverName();
        if ($driver !== 'sqlite') {
            DB::statement("ALTER TABLE app_cmspro_opencode_account_quota COMMENT '账号-模型额度耗尽记录（按账号+模型维度）'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_cmspro_opencode_account_quota');
    }
};