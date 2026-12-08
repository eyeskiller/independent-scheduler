<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('scheduler_runs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('run_id', 120)->unique();
            $table->string('task_id', 120)->index();
            $table->string('job_class', 255);
            $table->string('node_id', 100)->index();
            $table->string('scheduled_slot', 32)->index();
            $table->timestampTz('started_at')->index();
            $table->timestampTz('finished_at')->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            $table->string('status', 40)->index();
            $table->boolean('lock_acquired')->default(false);
            $table->string('error_class', 255)->nullable();
            $table->text('error_message')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['task_id', 'scheduled_slot']);
            $table->index(['node_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduler_runs');
    }
};
