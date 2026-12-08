<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('scheduler_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('event_id')->unique();
            $table->timestampTz('occurred_at')->index();
            $table->string('node_id', 100)->index();
            $table->string('task_id', 120)->nullable()->index();
            $table->string('run_id', 120)->nullable()->index();
            $table->string('event_type', 80)->index();
            $table->jsonb('metadata')->nullable();
            $table->timestampTz('created_at')->nullable();

            $table->index(['run_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduler_events');
    }
};
