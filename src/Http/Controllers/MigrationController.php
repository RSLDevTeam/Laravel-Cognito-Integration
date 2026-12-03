<?php

namespace RSL\LaravelCognito\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use RSL\LaravelCognito\Services\LocalUsers;

final class MigrationController
{
    public function __construct(private LocalUsers $users) {}

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate(['username' => 'required|string|max:320', 'password' => 'required|string|max:4096']);
        $user = $this->users->find($data['username']);
        // Exercise the same hasher on an unknown account; never expose the hash or the password.
        $hash = $user?->getAuthPassword() ?: Hash::make(bin2hex(random_bytes(32)));
        try {
            $valid = Hash::check($data['password'], $hash);
        } catch (\RuntimeException) {
            $valid = false;
        }
        if (! $user || ! $valid) {
            return response()->json(['ok' => false, 'error' => 'invalid_credentials'], 401);
        }

        return response()->json(['ok' => true, 'user' => $this->users->migrationFields($user)])->header('Cache-Control', 'no-store');
    }

    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate(['username' => 'required|string|max:320']);
        $user = $this->users->find($data['username']);

        return $user ? response()->json(['ok' => true, 'user' => $this->users->migrationFields($user)])->header('Cache-Control', 'no-store') : response()->json(['ok' => false, 'error' => 'not_found'], 404);
    }
}
