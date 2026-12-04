<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use RSL\LaravelCognito\Services\LocalUsers;

return new class extends Migration
{
    public function up(): void
    {
        $user = app(LocalUsers::class)->model();
        $keyType = config('cognito.provisioning.user_key_type');

        Schema::create(config('cognito.provisioning.identity_table', 'cognito_identities'), function (Blueprint $table) use ($user, $keyType) {
            $table->id();
            $userId = match ($keyType) {
                null => $table->foreignIdFor($user, 'user_id'),
                'bigint' => $table->foreignId('user_id'),
                'uuid' => $table->foreignUuid('user_id'),
                'ulid' => $table->foreignUlid('user_id'),
                default => throw new InvalidArgumentException('cognito.provisioning.user_key_type must be bigint, uuid or ulid.'),
            };
            $userId->constrained($user->getTable(), $user->getKeyName())->restrictOnDelete();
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
        Schema::dropIfExists(config('cognito.provisioning.identity_table', 'cognito_identities'));
    }
};
