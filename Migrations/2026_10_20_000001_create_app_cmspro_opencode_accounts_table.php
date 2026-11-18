<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * OpenCode 账号表
 *
 * 一个账号对应一个 OpenCode API Key（oc_sk_ 前缀的静态密钥）。
 * 与 Cline 不同，OpenCode 使用长期有效的静态 Key，没有 OAuth 刷新流程，
 * 因此不存储 access_token / token_expires_at，凭证本身即 api_key。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_cmspro_opencode_accounts')) {
            return;
        }

        Schema::create('app_cmspro_opencode_accounts', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('主键ID');
            $table->string('name', 100)->comment('账号备注名');
            $table->text('api_key')->comment('OpenCode API Key（oc_sk_ 前缀）');
            $table->unsignedTinyInteger('status')->default(1)->comment('状态：1=启用 2=额度耗尽 0=禁用 3=鉴权失败');
            $table->dateTime('exhausted_at')->nullable()->comment('额度耗尽时间（用于自动恢复）');
            $table->dateTime('last_used_at')->nullable()->comment('最后使用时间');
            $table->unsignedInteger('call_count')->default(0)->comment('累计调用次数（轮询依据）');
            $table->unsignedTinyInteger('priority')->default(0)->comment('优先级：值越大越优先，默认0');
            $table->dateTime('auth_time')->nullable()->comment('最近授权时间（Key 更新时刻）');
            $table->string('last_proxy_ip', 64)->nullable()->comment('上次使用的代理IP（恢复时优先分配）');
            $table->timestamp('create_time')->nullable()->useCurrent()->comment('创建时间');
            $table->timestamp('update_time')->nullable()->useCurrentOnUpdate()->comment('更新时间');

            $table->index('status', 'idx_opencode_accounts_status');
            $table->index('exhausted_at', 'idx_opencode_accounts_exhausted_at');
        });

        $driver = Schema::getConnection()->getDriverName();
        if ($driver !== 'sqlite') {
            DB::statement("ALTER TABLE app_cmspro_opencode_accounts COMMENT 'OpenCode 账号表'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_cmspro_opencode_accounts');
    }
};