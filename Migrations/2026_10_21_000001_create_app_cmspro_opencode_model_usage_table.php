<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 账号-模型最近成功请求记录表
 *
 * 免费模型接口有频率限制，需按"账号+模型"维度限制请求间隔（默认 2 分钟）：
 * - 同一账号对同一模型，两次成功请求之间需间隔 model_request_interval 分钟；
 * - 不足间隔的账号在选号时跳过，请求轮换到下一个账号，避免单账号单模型高频命中上游限流；
 * - 不同模型互不影响：A 账号的 glm-5.3-flash-free 冷却中，不影响其使用其他模型。
 *
 * 与 account_quota（额度耗尽）表分开：本表只记录"最近成功请求时刻"，永久保留、
 * 不随恢复删除，仅用于按时间计算冷却判定。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_cmspro_opencode_model_usage')) {
            return;
        }

        Schema::create('app_cmspro_opencode_model_usage', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('主键ID');
            $table->unsignedBigInteger('account_id')->comment('账号ID');
            $table->string('model_id', 100)->comment('模型ID（真实标识，如 glm-5.3-flash-free）');
            $table->dateTime('last_success_at')->comment('最近一次成功请求时刻');
            $table->timestamp('create_time')->nullable()->useCurrent()->comment('创建时间');
            $table->timestamp('update_time')->nullable()->useCurrentOnUpdate()->comment('更新时间');

            // 同一账号+模型只能有一条记录（updateOrCreate 依赖此约束）
            $table->unique(['account_id', 'model_id'], 'uk_opencode_model_usage_account_model');
            $table->index('last_success_at', 'idx_opencode_model_usage_last_success_at');
        });

        $driver = Schema::getConnection()->getDriverName();
        if ($driver !== 'sqlite') {
            DB::statement("ALTER TABLE app_cmspro_opencode_model_usage COMMENT '账号-模型最近成功请求记录（按账号+模型维度限频）'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_cmspro_opencode_model_usage');
    }
};