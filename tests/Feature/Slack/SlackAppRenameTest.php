<?php

use App\Models\SlackAppSetting;
use App\Models\SlackInstallation;
use App\Models\User;
use App\Services\Slack\SlackService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    SlackAppSetting::query()->delete();

    config([
        'app.name' => 'Blueprint',
        'services.slack.app_name' => null,
        'services.slack.app_id' => 'A0ENVAPP',
        'services.slack.client_id' => '900.901',
        'services.slack.client_secret' => 'environmentsecret01',
        'services.slack.signing_secret' => 'f00df00df00df00df00df00df00df00d',
    ]);

    $this->installation = SlackInstallation::create([
        'team_id' => 'T97',
        'team_name' => '97th Floor',
        'app_id' => 'A0ENVAPP',
        'bot_user_id' => 'UBOT97',
        'bot_token' => 'xoxb-t97',
        'scopes' => implode(',', SlackService::BOT_SCOPES),
    ]);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super_admin');
});

/**
 * Fakes Slack with the app named `$app_name` and the bot `$bot_name`, the names change once
 * `apps.manifest.update` succeeds. `$rejected_bot_names` are refused like an invalid manifest.
 *
 * @param  list<string>  $rejected_bot_names
 */
function fakeSlackAppNames(string $app_name, string $bot_name, array $rejected_bot_names = []): void
{
    $state = (object) ['app_name' => $app_name, 'bot_name' => $bot_name];

    Http::fake(function (Request $request) use ($state, $rejected_bot_names) {
        $method = str_replace('https://slack.com/api/', '', strtok($request->url(), '?'));

        return match ($method) {
            'auth.test' => Http::response(['ok' => true, 'user_id' => 'UBOT97', 'bot_id' => 'B97', 'user' => 'workspace_97th']),
            'bots.info' => Http::response(['ok' => true, 'bot' => ['id' => 'B97', 'name' => $state->app_name]]),
            'users.info' => Http::response(['ok' => true, 'user' => [
                'id' => 'UBOT97', 'name' => 'workspace_97th', 'real_name' => $state->bot_name,
                'profile' => ['display_name' => '', 'real_name' => $state->bot_name],
            ]]),
            'apps.manifest.export' => Http::response(['ok' => true, 'manifest' => [
                'display_information' => ['name' => $state->app_name, 'description' => 'Old description', 'background_color' => '#123456'],
                'features' => ['bot_user' => ['display_name' => $state->bot_name, 'always_online' => true], 'app_home' => ['messages_tab_enabled' => true]],
                'oauth_config' => ['redirect_urls' => ['https://api.example.com/api/integrations/slack/callback'], 'scopes' => ['bot' => ['chat:write', 'users:read']]],
                'settings' => ['socket_mode_enabled' => false],
            ]]),
            'apps.manifest.update' => (function () use ($request, $state, $rejected_bot_names) {
                $manifest = json_decode($request['manifest'], true);
                $requested_bot_name = $manifest['features']['bot_user']['display_name'];

                if (in_array($requested_bot_name, $rejected_bot_names, true)) {
                    return Http::response(['ok' => false, 'error' => 'invalid_manifest', 'errors' => [
                        ['message' => 'Must only contain lowercase letters', 'pointer' => '/features/bot_user/display_name'],
                    ]]);
                }

                $state->app_name = $manifest['display_information']['name'];
                $state->bot_name = $requested_bot_name;

                return Http::response(['ok' => true, 'app_id' => 'A0ENVAPP', 'permissions_updated' => false]);
            })(),
            default => Http::response(['ok' => false, 'error' => 'unknown_method'], 404),
        };
    });
}

test('the identity check shows the old bot name slack still uses', function () {
    fakeSlackAppNames('Blueprint', 'Workspace 97th');

    $this->actingAs($this->admin, 'api')->getJson('/api/integrations/slack/app/environment/identity')
        ->assertOk()
        ->assertJsonPath('expected_name', 'Blueprint')
        ->assertJsonPath('app_id', 'A0ENVAPP')
        ->assertJsonPath('workspace_name', '97th Floor')
        ->assertJsonPath('app_name', 'Blueprint')
        ->assertJsonPath('bot_name', 'Workspace 97th')
        ->assertJsonPath('bot_username', 'workspace_97th')
        ->assertJsonPath('state', 'outdated')
        ->assertJsonPath('can_rename', true);
});

test('renaming gives the app and its bot the product name and keeps the rest of the manifest', function () {
    fakeSlackAppNames('Workspace 97th', 'Workspace 97th');

    $this->actingAs($this->admin, 'api')
        ->postJson('/api/integrations/slack/app/environment/rename', ['configuration_token' => 'xoxe.xoxp-1-renametoken'])
        ->assertOk()
        ->assertJsonPath('message', 'Slack now shows the app as Blueprint.')
        ->assertJsonPath('identity.state', 'up_to_date')
        ->assertJsonPath('identity.bot_name', 'Blueprint');

    Http::assertSent(function (Request $request) {
        if (! str_ends_with($request->url(), 'apps.manifest.update')) {
            return false;
        }

        $manifest = json_decode($request['manifest'], true);

        return $request['app_id'] === 'A0ENVAPP'
            && $request->hasHeader('Authorization', 'Bearer xoxe.xoxp-1-renametoken')
            && $manifest['display_information']['name'] === 'Blueprint'
            && $manifest['display_information']['description'] === 'Notifications and automation messages from Blueprint.'
            && $manifest['display_information']['background_color'] === '#123456'
            && $manifest['features']['bot_user'] === ['display_name' => 'Blueprint', 'always_online' => true]
            && $manifest['features']['app_home'] === ['messages_tab_enabled' => true]
            && $manifest['oauth_config']['scopes']['bot'] === ['chat:write', 'users:read'];
    });

    $this->assertDatabaseHas('audit_logs', ['event' => 'slack.app_renamed', 'user_id' => $this->admin->id]);
    expect(json_encode(DB::table('audit_logs')->get()))->not->toContain('renametoken');
});

test('a bot name slack refuses falls back to the lowercase one', function () {
    fakeSlackAppNames('Workspace 97th', 'Workspace 97th', rejected_bot_names: ['Blueprint']);

    $this->actingAs($this->admin, 'api')
        ->postJson('/api/integrations/slack/app/environment/rename', ['configuration_token' => 'xoxe.xoxp-1-x'])
        ->assertOk()
        ->assertJsonPath('identity.bot_name', 'blueprint')
        ->assertJsonPath('identity.state', 'up_to_date');
});

test('a token of someone who is not a collaborator of the app is explained', function () {
    Http::fake(['slack.com/api/apps.manifest.export' => Http::response(['ok' => false, 'error' => 'no_permission'])]);

    $this->actingAs($this->admin, 'api')
        ->postJson('/api/integrations/slack/app/environment/rename', ['configuration_token' => 'xoxe.xoxp-1-x'])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'That configuration token cannot change this app. Generate it with a Slack account that is a collaborator of the app.');

    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), 'apps.manifest.update'));
});

test('an app without a slack app id cannot be renamed', function () {
    Http::fake();
    $saved_app = SlackAppSetting::create(['label' => 'Typed by hand', 'client_id' => '1.2', 'client_secret' => 'secret']);

    $this->actingAs($this->admin, 'api')->getJson("/api/integrations/slack/app/{$saved_app->id}/identity")
        ->assertOk()
        ->assertJsonPath('state', 'not_installed')
        ->assertJsonPath('can_rename', false);

    $this->actingAs($this->admin, 'api')
        ->postJson("/api/integrations/slack/app/{$saved_app->id}/rename", ['configuration_token' => 'xoxe.xoxp-1-x'])
        ->assertUnprocessable();

    Http::assertNothingSent();
});

test('only administrators reach the name check and the rename, unknown apps are a 404', function () {
    Http::fake();
    $member = User::factory()->create();
    $member->assignRole('client');

    $this->actingAs($member, 'api')->getJson('/api/integrations/slack/app/environment/identity')->assertForbidden();
    $this->actingAs($member, 'api')->postJson('/api/integrations/slack/app/environment/rename', ['configuration_token' => 'xoxe.xoxp-1-x'])->assertForbidden();
    $this->actingAs($this->admin, 'api')->getJson('/api/integrations/slack/app/999/identity')->assertNotFound();

    Http::assertNothingSent();
});

test('the environment app is named after the product unless slack app name is set', function () {
    Http::fake();

    $this->actingAs($this->admin, 'api')->getJson('/api/integrations/slack/app')
        ->assertOk()
        ->assertJsonPath('app_name', 'Blueprint')
        ->assertJsonPath('manifest.display_information.name', 'Blueprint')
        ->assertJsonPath('manifest.features.bot_user.display_name', 'Blueprint');
});

test('the console command checks and renames the app', function () {
    fakeSlackAppNames('Blueprint', 'Workspace 97th');

    $this->artisan('slack:rename-app', ['--check' => true])->assertFailed();

    putenv('SLACK_CONFIGURATION_TOKEN=xoxe.xoxp-1-console');

    try {
        $this->artisan('slack:rename-app', ['--no-interaction' => true])
            ->expectsOutputToContain('Renamed in Slack: app Blueprint, bot Blueprint.')
            ->assertSuccessful();
    } finally {
        putenv('SLACK_CONFIGURATION_TOKEN');
    }

    $this->artisan('slack:rename-app', ['--check' => true])->assertSuccessful();
});

test('the environment app is renamed to slack app name even while app name is still the old one', function () {
    config(['app.name' => 'Workspace 97th', 'services.slack.app_name' => 'Blueprint']);
    fakeSlackAppNames('Blueprint', 'Workspace 97th');

    $this->actingAs($this->admin, 'api')->getJson('/api/integrations/slack/app/environment/identity')
        ->assertJsonPath('expected_name', 'Blueprint')
        ->assertJsonPath('state', 'outdated');

    $this->actingAs($this->admin, 'api')
        ->postJson('/api/integrations/slack/app/environment/rename', ['configuration_token' => 'xoxe.xoxp-1-x'])
        ->assertOk()
        ->assertJsonPath('identity.bot_name', 'Blueprint')
        ->assertJsonPath('identity.state', 'up_to_date');
});
