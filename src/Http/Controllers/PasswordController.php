<?php

namespace RSL\LaravelCognito\Http\Controllers;

use Illuminate\Http\Request;
use RSL\LaravelCognito\Exceptions\CognitoException;
use RSL\LaravelCognito\Services\PasswordManager;
use RSL\LaravelCognito\Services\Settings;

final class PasswordController
{
    public function show(): mixed
    {
        return response()->view('cognito::password')->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, PasswordManager $passwords, Settings $settings): mixed
    {
        $data = $request->validate(['password' => ['required', 'string', 'confirmed', 'max:256', 'regex:/^\S+$/u']]);
        try {
            $passwords->set($request->user($settings->get('guard')), $data['password']);
        } catch (CognitoException $e) {
            $message = match ($e->reason) {
                'validation_conflict' => 'Choose a password that meets your organisation’s password and password-history policy.',
                'throttled' => 'Too many attempts. Please wait before trying again.',
                'legacy_ownership_required', 'identity_collision', 'ambiguous_identity', 'password_action_denied', 'linked_identity_missing' => 'This account needs an administrator’s help before its Cognito password can be changed.',
                'remote_success_audit_failed' => 'The password may have changed. Contact an administrator before trying again.',
                default => 'The password could not be changed. Please try again later or contact an administrator.',
            };

            return $request->expectsJson() ? response()->json(['error' => $message], 422) : back()->withErrors(['password' => $message]);
        }
        $request->session()->forget('cognito.recent_at');
        $request->session()->forget('auth.password_confirmed_at');

        return $request->expectsJson() ? response()->json(['status' => 'password_changed']) : back()->with('status', 'Your Cognito password has been changed.');
    }
}
