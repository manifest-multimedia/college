<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('authcentral_identity_reviews',function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('external_id')->index();
            $table->string('issuer',100);
            $table->string('access_fingerprint',64);
            $table->string('status',20)->default('pending')->index();
            $table->timestamp('expires_at');
            $table->unsignedBigInteger('reviewer_id')->nullable();
            $table->text('reason')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('authcentral_identity_reviews');
    }
};
