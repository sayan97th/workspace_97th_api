<?php

namespace App\Console\Commands\Organization;

use App\Models\AccountSetting;
use App\Services\Organization\OrganizationFaviconService;
use App\Support\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

// php artisan organization:normalize-favicon
class NormalizeFavicon extends Command
{
    protected $signature = 'organization:normalize-favicon
        {--dry-run : Only report the stored favicon size, change nothing}';

    protected $description = 'Rewrite the stored organization favicon as a centered square PNG so browsers stop stretching it';

    public function handle(OrganizationFaviconService $favicon_service): int
    {
        $settings = AccountSetting::current();
        $old_path = $settings->favicon_path;
        $disk = Storage::disk(config('filesystems.app_disk'));

        if (! $old_path || ! $disk->exists($old_path)) {
            $this->info('No organization favicon is stored, the default app icon is in use. Nothing to do.');

            return self::SUCCESS;
        }

        $extension = strtolower(pathinfo($old_path, PATHINFO_EXTENSION));
        $local_path = tempnam(sys_get_temp_dir(), 'favicon_');
        file_put_contents($local_path, $disk->get($old_path));

        try {
            $size = @getimagesize($local_path);
            $this->line('Stored favicon: '.$old_path.($size ? " ({$size[0]} x {$size[1]} px)" : ''));

            if ($extension === 'ico') {
                $this->info('The favicon is an .ico file, it already holds square frames. Nothing to do.');

                return self::SUCCESS;
            }
            if ($size && $size[0] === $size[1] && $size[0] <= OrganizationFaviconService::MAX_SIDE && $extension === 'png') {
                $this->info('The favicon is already a square PNG. Nothing to do.');

                return self::SUCCESS;
            }
            if ($this->option('dry-run')) {
                $this->warn('Dry run: the favicon would be rewritten as a square PNG.');

                return self::SUCCESS;
            }

            $favicon = $favicon_service->normalizeLocalFile($local_path, $extension);
            $new_path = dirname($old_path).'/'.Str::uuid().'.'.$favicon['extension'];
            $disk->put($new_path, $favicon['contents']);
            $settings->update(['favicon_path' => $new_path]);
            $disk->delete($old_path);

            AuditLogger::log('organization.asset_uploaded', 'Normalized the organization favicon into a square icon.', null, ['asset' => 'favicon']);

            $new_size = getimagesizefromstring($favicon['contents']);
            $this->info("Favicon rewritten as {$new_size[0]} x {$new_size[1]} px PNG: {$new_path}");

            return self::SUCCESS;
        } catch (ValidationException $exception) {
            $this->error(collect($exception->errors())->flatten()->first());

            return self::FAILURE;
        } finally {
            @unlink($local_path);
        }
    }
}
