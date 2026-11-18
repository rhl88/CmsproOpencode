<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * OpenCode 模型表
 *
 * 替代原有的 app_cmspro_opencode_model_aliases（别名表）：
 * - model_id   ← 原别名表 model_name（真实请求上游的模型标识）
 * - model_name ← 原别名表 display_name（对外展示/调用的别名，保留原有别名语义）
 *
 * 迁移完成后旧表保留（不删除），便于回滚与人工核对。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('app_cmspro_opencode_models')) {
            Schema::create('app_cmspro_opencode_models', function (Blueprint $table) {
                $table->bigIncrements('id')->comment('主键ID');
                $table->string('model_id', 100)->comment('模型标识（请求上游的真实模型名）');
                $table->string('model_name', 100)->comment('模型显示名（对客户端暴露的别名）');
                $table->string('provider', 50)->nullable()->comment('模型提供方/分组');
                $table->unsignedInteger('context_length')->nullable()->comment('上下文长度');
                $table->unsignedInteger('max_output_tokens')->nullable()->comment('最大输出 tokens');
                $table->unsignedTinyInteger('supports_image')->default(0)->comment('是否支持图片输入：1=是 0=否');
                $table->unsignedTinyInteger('is_active')->default(1)->comment('是否启用：1=是 0=否');
                $table->unsignedInteger('sort')->default(0)->comment('排序权重');
                $table->timestamp('create_time')->nullable()->useCurrent()->comment('创建时间');
                $table->timestamp('update_time')->nullable()->useCurrentOnUpdate()->comment('更新时间');

                $table->unique('model_id', 'uk_opencode_models_model_id');
                $table->index('is_active', 'idx_opencode_models_is_active');
            });

            $driver = Schema::getConnection()->getDriverName();
            if ($driver !== 'sqlite') {
                DB::statement("ALTER TABLE app_cmspro_opencode_models COMMENT 'OpenCode 模型缓存表'");
            }
        }

        $this->migrateAliases();
    }

    /**
     * 把旧别名表数据迁移到新模型表（幂等：已存在的 model_id 跳过）
     */
    protected function migrateAliases(): void
    {
        if (!Schema::hasTable('app_cmspro_opencode_model_aliases')) {
            return;
        }

        $aliases = DB::table('app_cmspro_opencode_model_aliases')->orderBy('id')->get();
        if ($aliases->isEmpty()) {
            return;
        }

        foreach ($aliases as $alias) {
            $modelId = trim((string) $alias->model_name);
            if ($modelId === '') {
                continue;
            }

            if (DB::table('app_cmspro_opencode_models')->where('model_id', $modelId)->exists()) {
                continue;
            }

            DB::table('app_cmspro_opencode_models')->insert([
                'model_id'     => $modelId,
                'model_name'   => (string) $alias->display_name,
                'provider'     => null,
                'is_active'    => (int) $alias->status,
                'sort'         => (int) $alias->sort_order,
                'supports_image' => 0,
                'create_time'  => $alias->create_time,
                'update_time'  => $alias->update_time,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_cmspro_opencode_models');
    }
};