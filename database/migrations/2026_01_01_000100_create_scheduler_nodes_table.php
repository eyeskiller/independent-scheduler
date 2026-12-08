<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('scheduler_nodes', function (Blueprint $table) {
            $table->string('node_id', 100)->primary();
            $table->timestampTz('last_heartbeat_at')->nullable()->index();
            $table->timestampTz('last_scheduler_tick_at')->nullable();
            $table->string('app_version', 50)->nullable();
            $table->string('hostname', 255)->nullable();
            $table->jsonb('meta')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduler_nodes');
    }
};
