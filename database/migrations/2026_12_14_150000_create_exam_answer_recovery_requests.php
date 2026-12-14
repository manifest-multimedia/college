<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('exam_answer_recovery_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('exam_session_id');
            $table->foreign('exam_session_id')->references('id')->on('exam_sessions')->restrictOnDelete();
            $table->unsignedBigInteger('student_id');
            $table->string('fingerprint', 64);
            $table->json('answers');
            $table->timestamp('received_at');
            $table->unique(['exam_session_id', 'fingerprint'], 'exam_recovery_session_fingerprint');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_answer_recovery_requests');
    }
};
