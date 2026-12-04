<?php

namespace RSL\LaravelCognito\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RSL\LaravelCognito\Services\WebsiteSettings;

final class SettingsController
{
    private function authorize(Request $request): void
    {
        $user = $request->user(config('cognito.guard'));
        abort_unless($user && Gate::forUser($user)->allows('cognito-manage-settings'), 403);
    }

    public function show(Request $request, WebsiteSettings $settings): mixed
    {
        $this->authorize($request);

        return response()->view('cognito::settings', ['fields' => $settings->fields(), 'values' => $settings->values()])
            ->withHeaders(['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function update(Request $request, WebsiteSettings $settings): mixed
    {
        $this->authorize($request);
        // Never flash credentials, even on validation failures in unrelated fields.
        $secret = $request->input('client_secret');
        $clear = $request->input('clear_client_secret', '0');
        $request->replace($request->except(['client_secret']));
        $request->query->remove('client_secret');
        try {
            if (($secret !== null && ! is_string($secret)) || ! in_array($clear, [true, false, 0, 1, '0', '1'], true)) {
                throw ValidationException::withMessages(['client_secret' => 'Enter a valid client secret option.']);
            }
            $settings->save($request->only(array_keys($settings->fields())), $secret, (bool) $clear);
        } catch (ValidationException $exception) {
            return redirect()->route(config('cognito.routes.name_prefix').'settings')
                ->withErrors($exception->errors())->withInput(array_filter(
                    $request->only(array_keys($settings->fields())),
                    fn ($value, $key) => is_scalar($value) || $value === null || ($settings->fields()[$key][1] === 'list' && is_array($value) && count(array_filter($value, 'is_string')) === count($value)),
                    ARRAY_FILTER_USE_BOTH
                ))
                ->withHeaders(['Cache-Control' => 'private, no-store']);
        }

        return redirect()->route(config('cognito.routes.name_prefix').'settings')->with('status', 'Cognito settings saved. Changes apply to future requests and sign-ins.')
            ->withHeaders(['Cache-Control' => 'private, no-store']);
    }
}
