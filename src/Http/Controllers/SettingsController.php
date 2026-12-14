<?php

namespace RSL\LaravelCognito\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\SafeRedirect;
use RSL\LaravelCognito\Services\Settings;
use RSL\LaravelCognito\Services\WebsiteSettings;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class SettingsController
{
    private function authorize(Request $request): void
    {
        abort_unless(WebsiteSettings::canManage($request), 403);
    }

    public function show(Request $request, WebsiteSettings $settings, RoleSetup $roles): mixed
    {
        $this->authorize($request);

        $user = $request->user(config('cognito.guard'));
        $canManageRoles = $roles->supportsBrowserRoles() && $roles->canManage($user);

        return response()->view('cognito::settings', [
            'fields' => $settings->fields(), 'values' => $settings->values(), 'pending' => $settings->pending(),
            'roleChoices' => $canManageRoles ? $roles->choices($user) : null,
        ])
            ->withHeaders(['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function update(Request $request, WebsiteSettings $settings, RoleSetup $roles): mixed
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
            $roles->synchronized(function () use ($request, $settings, $secret, $clear): void {
                $this->authorize($request);
                $settings->save($request->only(array_keys($settings->fields())), $secret, (bool) $clear);
            });
        } catch (ValidationException $exception) {
            return redirect()->route(config('cognito.routes.name_prefix').'settings')
                ->withErrors($exception->errors())->withInput(array_filter(
                    $request->only(array_keys($settings->fields())),
                    fn ($value, $key) => is_scalar($value) || $value === null || ($settings->fields()[$key][1] === 'list' && is_array($value) && count(array_filter($value, 'is_string')) === count($value)),
                    ARRAY_FILTER_USE_BOTH
                ))
                ->withHeaders(['Cache-Control' => 'private, no-store']);
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (\Throwable) {
            // File/parser exceptions can contain environment values. Never expose them.
            return redirect()->route(config('cognito.routes.name_prefix').'settings')
                ->withErrors(['settings' => 'Settings could not be saved. Ask your administrator to check that the application environment file, configuration cache and setup storage are writable, then try again.'])
                ->withHeaders(['Cache-Control' => 'private, no-store']);
        }

        return redirect('/')->with('status', 'Cognito setup confirmed. Settings saved to .env. Restart long-running workers to apply changes.')
            ->withHeaders(['Cache-Control' => 'private, no-store']);
    }

    public function returnToApplication(Request $request, Settings $settings, RoleSetup $roles, SafeRedirect $redirects): mixed
    {
        abort_unless(WebsiteSettings::canManage($request)
            || ($roles->supportsBrowserRoles() && $roles->canManage($request->user($settings->get('guard')))), 403);

        $destination = $redirects->local($settings->get('fallback'));

        return redirect($destination)
            ->with(WebsiteSettings::RETURN_PATH_FLASH, parse_url($destination, PHP_URL_PATH))
            ->withHeaders(['Cache-Control' => 'private, no-store']);
    }
}
