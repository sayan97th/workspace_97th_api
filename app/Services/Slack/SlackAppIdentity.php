<?php

namespace App\Services\Slack;

use App\Models\SlackInstallation;
use Illuminate\Support\Facades\Cache;

/**
 * How Slack itself names one of the site's apps, read from a workspace the app is installed
 * in. Slack keeps two names: the app name (app profile, install screen) and the bot name, which
 * is the sender of every message. Both are copied from the manifest when the app is created and
 * never follow a later rename of the product on their own, see {@see SlackAppProvisioner::renameApp()}.
 *
 * The answer is cached for a few minutes, it costs three Slack calls.
 */
class SlackAppIdentity
{
    private const CACHE_SECONDS = 600;

    public function __construct(
        private readonly SlackClient $client,
        private readonly SlackAppCredentials $credentials,
    ) {}

    /**
     * @return array{
     *     app_key: string,
     *     app_id: string|null,
     *     expected_name: string,
     *     workspace_name: string|null,
     *     app_name: string|null,
     *     bot_name: string|null,
     *     bot_username: string|null,
     *     state: 'up_to_date'|'outdated'|'not_installed'|'unknown',
     *     can_rename: bool,
     *     error: string|null,
     *     checked_at: string,
     * }
     */
    public function inspect(string $app_key, bool $fresh = false): array
    {
        $app_id = $this->credentials->appIdFor($app_key);
        $installation = $this->installationFor($app_id);

        $base = [
            'app_key' => $app_key,
            'app_id' => $app_id,
            'expected_name' => $this->credentials->slackNameFor($app_key),
            'workspace_name' => $installation?->team_name,
            'app_name' => null,
            'bot_name' => null,
            'bot_username' => null,
            'state' => 'not_installed',
            // Renaming goes through Slack's app id, an app typed in by hand may not have one yet.
            'can_rename' => $app_id !== null,
            'error' => null,
            'checked_at' => now()->toIso8601String(),
        ];

        if (! $installation) {
            return $base;
        }

        $cache_key = $this->cacheKey($installation);

        if ($fresh) {
            Cache::forget($cache_key);
        }

        $names = Cache::get($cache_key);

        if (! is_array($names)) {
            try {
                $names = $this->readNames($installation);
            } catch (SlackException $exception) {
                return [...$base, 'state' => 'unknown', 'error' => SlackErrorMessage::describe($exception)];
            }

            Cache::put($cache_key, $names, self::CACHE_SECONDS);
        }

        return [
            ...$base,
            ...$names,
            'state' => $this->isUpToDate($names, $app_key) ? 'up_to_date' : 'outdated',
        ];
    }

    /**
     * Drops every cached answer for `$app_id`, after a rename.
     */
    public function forget(?string $app_id): void
    {
        SlackInstallation::query()
            ->when($app_id !== null, fn ($query) => $query->where('app_id', $app_id))
            ->get()
            ->each(fn (SlackInstallation $installation) => Cache::forget($this->cacheKey($installation)));
    }

    /**
     * @param  array{app_name: string|null, bot_name: string|null, bot_username: string|null}  $names
     */
    private function isUpToDate(array $names, string $app_key): bool
    {
        $expected = mb_strtolower($this->credentials->manifestAppName($app_key));
        $bot_names = array_map('mb_strtolower', $this->credentials->botDisplayNames($app_key));

        return mb_strtolower((string) $names['app_name']) === $expected
            && in_array(mb_strtolower((string) $names['bot_name']), $bot_names, true);
    }

    /**
     * @return array{app_name: string|null, bot_name: string|null, bot_username: string|null}
     */
    private function readNames(SlackInstallation $installation): array
    {
        $identity = $this->client->authTest($installation->bot_token);
        $bot_user_id = is_string($identity['user_id'] ?? null) ? $identity['user_id'] : $installation->bot_user_id;
        $bot_id = is_string($identity['bot_id'] ?? null) ? $identity['bot_id'] : null;

        $bot = $bot_id ? ($this->client->botInfo($installation->bot_token, $bot_id)['bot'] ?? []) : [];
        $user = $bot_user_id ? ($this->client->userInfo($installation->bot_token, $bot_user_id)['user'] ?? []) : [];
        $profile = is_array($user['profile'] ?? null) ? $user['profile'] : [];

        $bot_name = $profile['display_name'] ?? null;
        $bot_name = is_string($bot_name) && $bot_name !== '' ? $bot_name : ($user['real_name'] ?? $profile['real_name'] ?? null);

        return [
            'app_name' => is_string($bot['name'] ?? null) ? $bot['name'] : null,
            'bot_name' => is_string($bot_name) ? $bot_name : null,
            'bot_username' => is_string($user['name'] ?? null) ? $user['name'] : (is_string($identity['user'] ?? null) ? $identity['user'] : null),
        ];
    }

    /**
     * The active workspace when it runs this app, else the newest workspace installed with it.
     */
    private function installationFor(?string $app_id): ?SlackInstallation
    {
        if ($app_id === null) {
            return null;
        }

        return SlackInstallation::query()
            ->where('app_id', $app_id)
            ->orderByDesc('is_active')
            ->latest('id')
            ->first();
    }

    private function cacheKey(SlackInstallation $installation): string
    {
        return "slack:app_identity:{$installation->id}";
    }
}
