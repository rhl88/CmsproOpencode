<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_cmspro_opencode_settings')) {
            return;
        }

        Schema::create('app_cmspro_opencode_settings', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('主键ID');
            $table->string('key', 100)->comment('配置键名');
            $table->text('value')->nullable()->comment('配置值（敏感字段加密存储）');
            $table->unsignedTinyInteger('encrypted')->default(0)->comment('是否加密 0=明文 1=加密');
            $table->string('description', 255)->nullable()->comment('配置描述');
            $table->timestamp('create_time')->nullable()->useCurrent()->comment('创建时间');
            $table->timestamp('update_time')->nullable()->useCurrentOnUpdate()->comment('更新时间');

            $table->unique('key', 'uk_opencode_settings_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_cmspro_opencode_settings');
    }
};
