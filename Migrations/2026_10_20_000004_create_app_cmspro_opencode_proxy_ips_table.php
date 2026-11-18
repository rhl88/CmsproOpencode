<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 创建代理 IP 池表
 *
 * 存储代理服务器配置：IP/host、端口、协议类型、认证信息、启用状态与健康检查字段。
 * 占用状态存储在 Cache（运行态），无需数据库持久化。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_cmspro_opencode_proxy_ips')) {
            return;
        }

        Schema::create('app_cmspro_opencode_proxy_ips', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('主键ID');
            $table->string('host', 255)->comment('代理服务器主机地址（IP或域名）');
            $table->unsignedInteger('port')->comment('代理端口');
            $table->string('protocol', 20)->default('http')->comment('协议类型：http/socks5');
            $table->string('username', 100)->nullable()->comment('认证用户名（可空）');
            $table->string('password', 200)->nullable()->comment('认证密码（可空，加密存储）');
            $table->unsignedTinyInteger('status')->default(1)->comment('状态：1=启用 0=禁用');
            $table->unsignedInteger('fail_count')->default(0)->comment('连续失败次数，达阈值自动禁用');
            $table->timestamp('last_check_at')->nullable()->comment('最近一次健康探测时间');
            $table->string('last_error', 500)->nullable()->comment('最近一次失败原因');
            $table->unsignedTinyInteger('auto_disabled')->default(0)->comment('是否由健康检查自动禁用：1=自动禁用 0=人工操作/正常');
            $table->text('remark')->nullable()->comment('备注说明');
            $table->timestamp('create_time')->nullable()->useCurrent()->comment('创建时间');
            $table->timestamp('update_time')->nullable()->useCurrentOnUpdate()->comment('更新时间');

            $table->index('status', 'idx_opencode_proxy_ips_status');
        });

        $driver = Schema::getConnection()->getDriverName();
        if ($driver !== 'sqlite') {
            DB::statement("ALTER TABLE app_cmspro_opencode_proxy_ips COMMENT '代理 IP 池表'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_cmspro_opencode_proxy_ips');
    }
};