<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('authcentral_issuer', 100)->nullable();
        });
        Schema::create('authcentral_identity_binding_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('external_id');
            $table->string('issuer', 100);
            $table->string('method', 80);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('authcentral_identity_binding_logs');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('authcentral_issuer'));
    }
};
