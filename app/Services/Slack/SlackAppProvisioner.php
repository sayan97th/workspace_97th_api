<?php

namespace App\Services\Slack;

use App\Models\SlackAppSetting;
use App\Models\User;

/**
 * Creates and renames the account's Slack apps, so the owner never copies a manifest or three
 * credentials by hand. Slack only allows both with an app configuration token, which the owner
 * generates once at api.slack.com/apps. The token is used for the call and never stored.
 *
 * Public distribution, needed to add the app to more than one workspace, cannot be switched on
 * through Slack's API, so the result links to that page of the new app.
 */
class SlackAppProvisioner
{
    public function __construct(
        private readonly SlackClient $client,
        private readonly SlackAppCredentials $credentials,
        private readonly SlackAppIdentity $identity,
    ) {}

    /**
     * @throws SlackException
     */
    public function createApp(string $configuration_token, ?string $label, User $actor): SlackAppSetting
    {
        $payload = $this->withBotNameFallback(
            $this->credentials->manifest(),
            $this->credentials->botDisplayNames(),
            fn (array $manifest) => $this->client->createAppFromManifest($configuration_token, $manifest),
        )['payload'];

        $app_id = $payload['app_id'] ?? null;
        $client_id = $payload['credentials']['client_id'] ?? null;
        $client_secret = $payload['credentials']['client_secret'] ?? null;
        $signing_secret = $payload['credentials']['signing_secret'] ?? null;

        if (! is_string($app_id) || ! is_string($client_id) || ! is_string($client_secret)) {
            throw new SlackException('invalid_response', 'Slack did not return the new app credentials.');
        }

        return $this->credentials->storeCreatedApp($app_id, $client_id, $client_secret, is_string($signing_secret) ? $signing_secret : null, $label, $actor);
    }

    /**
     * Gives an existing app its name in Slack ({@see SlackAppCredentials::slackNameFor()}): the app name, its description and the bot
     * name every message is sent with. Everything else in the app's manifest (scopes, URLs,
     * events) is read back from Slack and sent unchanged, so no workspace has to reinstall.
     *
     * @return array{app_id: string, app_name: string, bot_name: string, previous_app_name: string|null, previous_bot_name: string|null}
     *
     * @throws SlackException
     */
    public function renameApp(string $configuration_token, string $app_key): array
    {
        $app_id = $this->credentials->appIdFor($app_key);

        if ($app_id === null) {
            throw new SlackException('app_id_missing', 'This Slack app has no app id yet. Install it into a workspace once, or set SLACK_APP_ID for the app in the API .env file.');
        }

        $manifest = $this->client->exportAppManifest($configuration_token, $app_id)['manifest'] ?? null;

        if (! is_array($manifest)) {
            throw new SlackException('invalid_response', 'Slack did not return the app settings.');
        }

        $previous_app_name = $manifest['display_information']['name'] ?? null;
        $previous_bot_name = $manifest['features']['bot_user']['display_name'] ?? null;

        $manifest['display_information'] = [
            ...(is_array($manifest['display_information'] ?? null) ? $manifest['display_information'] : []),
            'name' => $this->credentials->manifestAppName($app_key),
            'description' => $this->credentials->manifestDescription($app_key),
        ];

        $result = $this->withBotNameFallback(
            $manifest,
            $this->credentials->botDisplayNames($app_key),
            fn (array $next_manifest) => $this->client->updateAppManifest($configuration_token, $app_id, $next_manifest),
        );

        $this->identity->forget($app_id);

        return [
            'app_id' => $app_id,
            'app_name' => $this->credentials->manifestAppName($app_key),
            'bot_name' => $result['bot_name'],
            'previous_app_name' => is_string($previous_app_name) ? $previous_app_name : null,
            'previous_bot_name' => is_string($previous_bot_name) ? $previous_bot_name : null,
        ];
    }

    /**
     * Sends `$manifest` with the readable bot name, and once more with the lowercase one when
     * Slack rejects the bot name itself. Any other error is thrown as is.
     *
     * @param  array<string, mixed>  $manifest
     * @param  list<string>  $bot_names
     * @param  callable(array<string, mixed>): array<string, mixed>  $send
     * @return array{payload: array<string, mixed>, bot_name: string}
     *
     * @throws SlackException
     */
    private function withBotNameFallback(array $manifest, array $bot_names, callable $send): array
    {
        $features = is_array($manifest['features'] ?? null) ? $manifest['features'] : [];
        $bot_user = is_array($features['bot_user'] ?? null) ? $features['bot_user'] : ['always_online' => true];

        foreach ($bot_names as $index => $bot_name) {
            $manifest['features'] = [...$features, 'bot_user' => [...$bot_user, 'display_name' => $bot_name]];

            try {
                return ['payload' => $send($manifest), 'bot_name' => $bot_name];
            } catch (SlackException $exception) {
                $is_last = $index === count($bot_names) - 1;

                if ($is_last || ! $this->isBotNameRejected($exception)) {
                    throw $exception;
                }
            }
        }

        throw new SlackException('invalid_manifest');
    }

    private function isBotNameRejected(SlackException $exception): bool
    {
        if ($exception->error_code !== 'invalid_manifest') {
            return false;
        }

        foreach ($exception->details as $detail) {
            if (str_contains($detail, 'bot_user') || str_contains(mb_strtolower($detail), 'display name')) {
                return true;
            }
        }

        return false;
    }
}
