<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cognito_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            // Case-sensitive issuer/subject comparison is required. These are canonical Cognito issuer + UUID sub.
            $table->string('issuer', 191);
            $table->string('subject', 64);
            $table->timestamps();
            $table->unique(['issuer', 'subject']);
            // Multiple identities per user are allowed; an identity can belong to exactly one user.
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cognito_identities');
    }
};
