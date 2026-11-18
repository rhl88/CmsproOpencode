<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_cmspro_opencode_model_aliases')) {
            return;
        }

        Schema::create('app_cmspro_opencode_model_aliases', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('主键ID');
            $table->string('model_name', 100)->comment('实际请求的模型名');
            $table->string('display_name', 100)->comment('对外显示的别名');
            $table->unsignedInteger('sort_order')->default(0)->comment('排序权重');
            $table->unsignedTinyInteger('status')->default(1)->comment('状态 1=启用 0=禁用');
            $table->timestamp('create_time')->nullable()->useCurrent()->comment('创建时间');
            $table->timestamp('update_time')->nullable()->useCurrentOnUpdate()->comment('更新时间');

            $table->unique('display_name', 'uk_opencode_aliases_display_name');
            $table->index('model_name', 'idx_opencode_aliases_model_name');
            $table->index('status', 'idx_opencode_aliases_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_cmspro_opencode_model_aliases');
    }
};
