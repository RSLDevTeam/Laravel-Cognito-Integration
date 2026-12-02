<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cognito_sync_audits', function (Blueprint $table) {
            $table->id();
            $table->string('local_user_id', 191);
            $table->string('action', 64);
            $table->string('username', 128);
            $table->json('attributes');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cognito_sync_audits');
    }
};
