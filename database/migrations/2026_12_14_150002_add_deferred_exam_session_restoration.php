<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_sessions', function (Blueprint $table) {
            $table->dateTime('resume_deadline_at')->nullable();
            $table->integer('resume_base_extra_minutes')->nullable();
        });

        Schema::create('exam_session_resume_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('exam_session_id');
            $table->foreign('exam_session_id')->references('id')->on('exam_sessions')->restrictOnDelete();
            $table->unsignedBigInteger('requested_by');
            $table->unsignedSmallInteger('minutes');
            $table->text('reason');
            $table->dateTime('requested_at');
            $table->dateTime('activated_at')->nullable();
            $table->dateTime('deadline_at')->nullable();
            $table->dateTime('previous_completed_at')->nullable();
            $table->integer('previous_score')->nullable();
            $table->integer('previous_extra_time_minutes');
            $table->index(['exam_session_id', 'activated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_session_resume_requests');
        Schema::table('exam_sessions', function (Blueprint $table) {
            $table->dropColumn(['resume_deadline_at', 'resume_base_extra_minutes']);
        });
    }
};
