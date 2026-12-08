<?php

namespace App\Console\Commands\Slack;

use App\Services\Slack\SlackAppCredentials;
use App\Services\Slack\SlackAppIdentity;
use App\Services\Slack\SlackAppProvisioner;
use App\Services\Slack\SlackErrorMessage;
use App\Services\Slack\SlackException;
use App\Support\AuditLogger;
use Illuminate\Console\Command;

// php artisan slack:rename-app --check
// php artisan slack:rename-app                 (asks for the configuration token)
// SLACK_CONFIGURATION_TOKEN=xoxe.xoxp-... php artisan slack:rename-app --no-interaction
class RenameSlackAppCommand extends Command
{
    protected $signature = 'slack:rename-app
        {--app=environment : "environment" or the id of a saved Slack app}
        {--check : Only show how Slack names the app and its bot, change nothing}';

    protected $description = 'Give a Slack app and its bot their name inside Slack (SLACK_APP_NAME for the .env app, else APP_NAME)';

    public function handle(SlackAppCredentials $credentials, SlackAppIdentity $identity, SlackAppProvisioner $provisioner): int
    {
        $app_key = (string) $this->option('app');

        if ($credentials->nameFor($app_key) === null) {
            $this->error("Unknown Slack app \"{$app_key}\". Use \"environment\" or the id of a saved app.");

            return self::FAILURE;
        }

        $before = $identity->inspect($app_key, fresh: true);
        $this->showIdentity('Slack names it', $before);

        if ($this->option('check')) {
            return $before['state'] === 'outdated' ? self::FAILURE : self::SUCCESS;
        }

        if ($before['state'] === 'up_to_date') {
            $this->info("Slack already shows {$before['expected_name']}. Nothing to do.");

            return self::SUCCESS;
        }

        // Read from the process environment only, so the token never lands in .env or the shell history of a flag.
        $configuration_token = (string) (getenv('SLACK_CONFIGURATION_TOKEN') ?: '');

        if ($configuration_token === '' && $this->input->isInteractive()) {
            $this->line('Generate a token at https://api.slack.com/apps > Your App Configuration Tokens, with a collaborator of the app.');
            $configuration_token = (string) $this->secret('Configuration access token (xoxe.xoxp-...)');
        }

        if (! str_starts_with(trim($configuration_token), 'xoxe.xoxp-')) {
            $this->error('A configuration access token starting with xoxe.xoxp- is required.');

            return self::FAILURE;
        }

        try {
            $result = $provisioner->renameApp(trim($configuration_token), $app_key);
        } catch (SlackException $exception) {
            $this->error(SlackErrorMessage::describe($exception).($exception->details ? ' '.implode('; ', $exception->details) : ''));

            return self::FAILURE;
        }

        AuditLogger::log('slack.app_renamed', "Renamed the Slack app to {$result['app_name']} from the console.", null, [
            'app' => $app_key,
            'app_id' => $result['app_id'],
            'previous_app_name' => $result['previous_app_name'],
            'previous_bot_name' => $result['previous_bot_name'],
            'bot_name' => $result['bot_name'],
        ]);

        $this->info("Renamed in Slack: app {$result['app_name']}, bot {$result['bot_name']}.");
        $this->showIdentity('Slack now names it', $identity->inspect($app_key, fresh: true));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $identity
     */
    private function showIdentity(string $title, array $identity): void
    {
        $this->newLine();
        $this->line("<options=bold>{$title}</>");
        $this->table(['', 'Value'], [
            ['Expected', $identity['expected_name']],
            ['App id', $identity['app_id'] ?? '-'],
            ['Workspace', $identity['workspace_name'] ?? '-'],
            ['App name', $identity['app_name'] ?? '-'],
            ['Bot name', $identity['bot_name'] ?? '-'],
            ['Bot username', $identity['bot_username'] ? '@'.$identity['bot_username'] : '-'],
            ['State', $identity['state'].($identity['error'] ? " ({$identity['error']})" : '')],
        ]);
    }
}
