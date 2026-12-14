<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('exam_answer_recovery_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('exam_answer_recovery_requests')->restrictOnDelete();
            $table->unsignedBigInteger('reviewer_id');
            $table->string('decision', 16);
            $table->text('reason');
            $table->json('approved_answers');
            $table->integer('previous_score')->nullable();
            $table->integer('new_score')->nullable();
            $table->timestamp('decided_at');
            $table->unique('request_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_answer_recovery_decisions');
    }
};
