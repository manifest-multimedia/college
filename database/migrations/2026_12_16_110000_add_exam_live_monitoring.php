<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('exam_sessions', function (Blueprint $table) {
            $table->timestamp('last_answer_sync_at')->nullable();
        });
        Schema::create('exam_live_progress', function (Blueprint $table) {
            $table->unsignedInteger('exam_session_id')->primary();
            $table->foreign('exam_session_id')->references('id')->on('exam_sessions')->cascadeOnDelete();
            $table->string('attempt_hash', 64);
            $table->timestamp('received_at');
            $table->unsignedSmallInteger('answered_count');
            $table->unsignedSmallInteger('pending_count');
            $table->unsignedBigInteger('revision');
            $table->string('sync_status', 16);
            $table->boolean('storage_unavailable');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_live_progress');
        Schema::table('exam_sessions', fn (Blueprint $table) => $table->dropColumn('last_answer_sync_at'));
    }
};
