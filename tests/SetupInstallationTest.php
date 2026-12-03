<?php

namespace RSL\LaravelCognito\Tests;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Console\Kernel;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\RoleSetupLink;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class SetupInstallationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->useStoragePath($this->directory.'/storage');
        // Laravel disables console lifecycle events during tests by default.
        $this->app->make(Kernel::class)->rerouteSymfonyCommandEvents();
    }

    private function token(): string
    {
        $url = trim(file_get_contents(app(RoleSetupLink::class)->privateLinkPath()));
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        return $query['setup_token'];
    }

    private function discover(): void
    {
        $this->artisan('package:discover')->doesntExpectOutputToContain('setup_token=')->assertSuccessful();
    }

    public function test_package_discovery_generates_a_private_usable_link_without_running_setup(): void
    {
        $this->discover();
        $path = app(RoleSetupLink::class)->privateLinkPath();
        $this->assertSame(0600, fileperms($path) & 0777);
        $token = $this->token();
        $state = file_get_contents(storage_path('app/cognito/setup-link.json'));
        $this->assertStringNotContainsString($token, $state);
        $this->assertFileDoesNotExist(database_path('seeders/RoleSeeder.php'));
        $this->assertFileDoesNotExist(app(RoleSetup::class)->path());
        $this->assertGuest();
        $this->get('/cognito/role-setup?setup_token='.$token)->assertRedirect('/cognito/role-setup');
        $this->assertFileDoesNotExist($path);
        $this->get('/cognito/role-setup')->assertOk();
    }

    public function test_repeated_discovery_does_not_rotate_links_or_reopen_completed_setup(): void
    {
        $this->discover();
        $token = $this->token();
        $this->discover();
        $this->assertSame($token, $this->token());
        $this->get('/cognito/role-setup?setup_token='.$token)->assertRedirect();
        $this->discover();
        $this->get('/cognito/role-setup')->assertOk();
        $this->post('/cognito/role-setup', ['mappings' => []])->assertOk();
        $this->discover();
        $this->assertFileDoesNotExist(app(RoleSetupLink::class)->privateLinkPath());
        $this->assertFileDoesNotExist(storage_path('app/cognito/setup-link.json'));
        $this->get('/cognito/role-setup')->assertForbidden();
    }

    public function test_an_updated_release_rotates_the_link_without_modifying_the_saved_mapping(): void
    {
        app(RoleSetup::class)->save(['student' => ['learner']]);
        $saved = file_get_contents(app(RoleSetup::class)->path());
        app(RoleSetupLink::class)->ensureForVersion('previous-release');
        $old = $this->token();
        $this->get('/cognito/role-setup?setup_token='.$old)->assertRedirect();
        $this->discover();
        $current = $this->token();
        $this->assertNotSame($old, $current);
        $this->assertSame($saved, file_get_contents(app(RoleSetup::class)->path()));
        $this->get('/cognito/role-setup')->assertForbidden();
        $this->get('/cognito/role-setup?setup_token='.$old)->assertForbidden();
        $this->get('/cognito/role-setup?setup_token='.$current)->assertRedirect();
        $this->travel(31)->minutes();
        $this->get('/cognito/signed-out')->assertOk();
        $this->assertNotSame($current, $this->token());
        $this->assertSame($saved, file_get_contents(app(RoleSetup::class)->path()));
    }

    public function test_expired_private_links_are_renewed_by_discovery_of_the_same_release(): void
    {
        $this->discover();
        $token = $this->token();
        $this->travel(30)->minutes();
        $this->discover();
        $replacement = $this->token();
        $this->assertNotSame($token, $replacement);
        $this->get('/cognito/role-setup?setup_token='.$token)->assertForbidden();
        $this->get('/cognito/role-setup?setup_token='.$replacement)->assertRedirect();
    }

    public function test_a_guest_web_request_renews_expired_links_privately_until_mapping_is_saved(): void
    {
        $this->discover();
        $old = $this->token();
        $this->travel(30)->minutes();
        $response = $this->get('/cognito/role-setup');
        $response->assertForbidden();
        $renewed = $this->token();
        $this->assertNotSame($old, $renewed);
        $response->assertDontSee($renewed);
        $this->assertSame(0600, fileperms(app(RoleSetupLink::class)->privateLinkPath()) & 0777);
        $this->travel(30)->minutes();
        $this->get('/cognito/signed-out')->assertOk();
        $latest = $this->token();
        $this->assertNotSame($renewed, $latest);
        $this->get('/cognito/role-setup?setup_token='.$latest)->assertRedirect();
        $this->get('/cognito/role-setup')->assertOk();
        $this->assertFileDoesNotExist(app(RoleSetupLink::class)->privateLinkPath());
        $this->travel(29)->minutes();
        $this->get('/cognito/role-setup')->assertOk();
        $this->assertFileDoesNotExist(app(RoleSetupLink::class)->privateLinkPath());
        $this->travel(1)->minutes();
        $this->get('/cognito/role-setup')->assertForbidden();
        $final = $this->token();
        $this->get('/cognito/role-setup?setup_token='.$final)->assertRedirect();
        $this->post('/cognito/role-setup', ['mappings' => []])->assertOk();
        $this->travel(31)->minutes();
        $this->get('/cognito/signed-out')->assertOk();
        $this->discover();
        $this->assertFileDoesNotExist(app(RoleSetupLink::class)->privateLinkPath());
        $this->get('/cognito/role-setup')->assertForbidden();
    }

    public function test_mapping_saved_before_cleanup_prevents_automatic_renewal(): void
    {
        $this->discover();
        app(RoleSetup::class)->save([]);
        $this->travel(31)->minutes();
        $this->get('/cognito/signed-out')->assertOk();
        $this->discover();
        $this->assertFileDoesNotExist(app(RoleSetupLink::class)->privateLinkPath());
        $this->assertFileDoesNotExist(storage_path('app/cognito/setup-link.json'));
    }

    public function test_failed_discovery_and_unrelated_commands_do_not_generate_a_link(): void
    {
        $this->artisan('list')->assertSuccessful();
        $output = new BufferedOutput;
        event(new CommandFinished('package:discover', new ArrayInput([]), $output, 1));
        $this->assertSame('', $output->fetch());
        $this->assertFileDoesNotExist(app(RoleSetupLink::class)->privateLinkPath());
    }

    public function test_discovery_does_not_generate_links_when_setup_routes_are_disabled(): void
    {
        config(['cognito.routes.enabled' => false]);
        $this->discover();
        $this->assertFileDoesNotExist(app(RoleSetupLink::class)->privateLinkPath());
    }
}
