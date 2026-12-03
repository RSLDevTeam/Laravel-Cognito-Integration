<?php

use Example\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RSL\LaravelCognito\Contracts\AccessPolicy;
use RSL\LaravelCognito\Contracts\UserResolver;
use RSL\LaravelCognito\Data\VerifiedIdentity;
use RSL\LaravelCognito\Services\RoleSetupLink;

// Independent smoke test using this example's own Composer installation and bootstrap.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
Http::preventStrayRequests();
$directory = sys_get_temp_dir().'/cognito-example-smoke-'.bin2hex(random_bytes(8));
mkdir($directory.'/sessions', 0700, true);
config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => ':memory:',
    'session.files' => $directory.'/sessions',
    'cache.stores.file.path' => $directory.'/cache',
    'cache.stores.file.lock_path' => $directory.'/locks',
    'cognito.region' => 'eu-west-2', 'cognito.pool_id' => 'eu-west-2_TEST',
    'cognito.domain' => 'test.auth.eu-west-2.amazoncognito.com', 'cognito.client_id' => 'testclient',
    'cognito.callback_uri' => 'https://app.example.test/cognito/callback',
    'cognito.logout_uri' => 'https://app.example.test/cognito/signed-out',
]);
$assert = function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};
try {
    (require __DIR__.'/../database/migrations/2026_12_01_000000_create_users.php')->up();
    (require __DIR__.'/../database/migrations/2026_12_01_000001_create_cognito_identities.php')->up();
    $home = $kernel->handle(Request::create('/', 'GET'));
    $assert($home->getStatusCode() === 200 && str_contains($home->getContent(), 'Cognito example'), 'Home page did not render');
    $account = $kernel->handle(Request::create('/account', 'GET'));
    if (app(RoleSetupLink::class)->installerPending()) {
        $assert($account->getStatusCode() === 200 && str_contains($account->getContent(), 'Set up Cognito role mapping') && str_contains($account->getContent(), 'Sign in to continue'), 'Pending installer setup did not offer setup and sign-in choices');
    } else {
        $assert($account->getStatusCode() === 302 && parse_url($account->headers->get('Location'), PHP_URL_PATH) === '/cognito/login', 'Account did not automatically redirect to Cognito');
    }
    $landing = $kernel->handle(Request::create('/cognito/signed-out', 'GET'));
    $assert($landing->getStatusCode() === 200, 'Public signed-out page failed');
    $login = $kernel->handle(Request::create('/cognito/login', 'GET'));
    $assert($login->getStatusCode() === 302 && str_starts_with($login->headers->get('Location'), 'https://test.auth.eu-west-2.amazoncognito.com/login?'), 'Login did not start');
    $resolver = $app->make(UserResolver::class);
    $identity = new VerifiedIdentity(['iss' => 'https://cognito-idp.eu-west-2.amazonaws.com/eu-west-2_TEST', 'sub' => 'smoke-subject', 'email' => 'smoke@example.test', 'email_verified' => true]);
    $user = $resolver->resolve($identity);
    $assert($app->make(AccessPolicy::class)->allows($user, $identity), 'Example access policy rejected its user');
    $assert(User::count() === 1, 'Example resolver did not create its user');
    $assert($resolver->resolve($identity)->id === $user->id, 'Example identity was not stable');
    $assert(Http::recorded()->isEmpty(), 'Unexpected HTTP call');
    echo "Example smoke checks passed (own bootstrap, views, routes, SQLite migrations, resolver, policy; no AWS calls).\n";
} finally {
    DB::disconnect();
    (new Filesystem)->deleteDirectory($directory);
}
