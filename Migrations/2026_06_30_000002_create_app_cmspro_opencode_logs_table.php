<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_cmspro_opencode_logs')) {
            return;
        }

        Schema::create('app_cmspro_opencode_logs', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('主键ID');
            $table->string('model', 100)->default('')->comment('模型名称');
            $table->unsignedInteger('tokens_input')->default(0)->comment('输入 Tokens');
            $table->unsignedInteger('tokens_output')->default(0)->comment('输出 Tokens');
            $table->unsignedInteger('elapsed_ms')->default(0)->comment('耗时(毫秒)');
            $table->string('status', 20)->default('success')->comment('状态 success/error');
            $table->text('error_message')->nullable()->comment('错误信息');
            $table->string('ip', 50)->default('')->comment('请求IP');
            $table->timestamp('create_time')->nullable()->comment('创建时间');

            // 索引名加应用前缀：SQLite 的索引名是库级全局唯一（MySQL 为表级唯一），
            // 与框架表或本应用其它表同名会导致 SQLite 下建索引失败
            $table->index('status', 'idx_opencode_logs_status');
            $table->index('model', 'idx_opencode_logs_model');
            $table->index('create_time', 'idx_opencode_logs_create_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_cmspro_opencode_logs');
    }
};
