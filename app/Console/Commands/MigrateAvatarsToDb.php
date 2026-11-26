<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * One-time migration: read every user's avatar from disk and store it as a
 * base64 data-URI in the avatar_data column so it survives Render redeploys.
 *
 * Run after deploying:
 *   php artisan avatars:migrate-to-db
 */
class MigrateAvatarsToDb extends Command
{
    protected $signature = 'avatars:migrate-to-db';

    protected $description = 'Copy existing on-disk user avatars into the avatar_data DB column (base64)';

    public function handle(): int
    {
        $users = User::whereNotNull('avatar_path')->whereNull('avatar_data')->get();

        if ($users->isEmpty()) {
            $this->info('No avatars to migrate.');

            return self::SUCCESS;
        }

        $this->info("Migrating {$users->count()} avatar(s) to DB…");
        $bar = $this->output->createProgressBar($users->count());
        $bar->start();

        $migrated = 0;
        $missing = 0;

        foreach ($users as $user) {
            $contents = null;

            // Try new location first
            if (Storage::disk('local')->exists($user->avatar_path)) {
                $contents = Storage::disk('local')->get($user->avatar_path);
            }

            // Try private/ prefix (old location)
            if (! $contents) {
                $private = 'private/'.$user->avatar_path;
                if (Storage::disk('local')->exists($private)) {
                    $contents = Storage::disk('local')->get($private);
                }
            }

            if ($contents) {
                $ext = strtolower(pathinfo($user->avatar_path, PATHINFO_EXTENSION)) ?: 'jpg';
                $mime = match ($ext) {
                    'png' => 'image/png',
                    'gif' => 'image/gif',
                    'webp' => 'image/webp',
                    default => 'image/jpeg',
                };
                $user->update(['avatar_data' => "data:{$mime};base64,".base64_encode($contents)]);
                $migrated++;
            } else {
                $missing++;
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
        $this->info("Done. Migrated: {$migrated}, missing on disk: {$missing}.");

        return self::SUCCESS;
    }
}
