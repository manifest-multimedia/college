<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('exam_submission_receipts', function (Blueprint $table) {
            $table->id();
            $table->uuid('reference')->unique();
            $table->unsignedInteger('exam_session_id');
            $table->foreign('exam_session_id')->references('id')->on('exam_sessions')->cascadeOnDelete();
            $table->timestamp('submitted_at');
            $table->boolean('automatic');
            $table->unsignedBigInteger('answer_revision');
            $table->unsignedInteger('assigned_count');
            $table->unsignedInteger('saved_count');
            $table->unsignedInteger('score_at_submission');
            $table->unsignedInteger('invalid_response_count')->default(0);
            $table->json('saved_answers');
            $table->string('saved_hash', 64);
            $table->timestamp('browser_confirmed_at')->nullable();
            $table->index(['exam_session_id', 'submitted_at'], 'exam_submission_session_time');
        });
        Schema::create('exam_submission_discrepancies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('receipt_id')->constrained('exam_submission_receipts')->cascadeOnDelete();
            $table->string('client_hash', 64);
            $table->unsignedInteger('client_answered_count');
            $table->unsignedInteger('different_count');
            $table->json('different_answers');
            $table->timestamp('received_at');
            $table->unique(['receipt_id', 'client_hash'], 'exam_submission_discrepancy_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_submission_discrepancies');
        Schema::dropIfExists('exam_submission_receipts');
    }
};
