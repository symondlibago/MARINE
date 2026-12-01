<?php

namespace App\Providers;

use App\Models\PersonalAccessToken;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The Vessel Provision Inventory module keeps its migrations in their own
        // folder; the migrator only globs the top level, so register it here.
        $this->loadMigrationsFrom(database_path('migrations/inventory'));

        // Access tokens are read from the identity connection, not from
        // whichever book is open — the book is resolved FROM the token, so the
        // token has to be readable before any book is chosen. See
        // App\Models\PersonalAccessToken for why this one matters most.
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // Create a symbolic link from "public/storage" to "storage/app/public"
        if (!file_exists(public_path('storage'))) {
            app('files')->link(
                storage_path('app/public'), public_path('storage')
            );
        }

        // All outgoing mail replies go to the sales inbox, regardless of which
        // SMTP account or staff member sent it.
        if ($replyTo = config('mail.reply_to.address')) {
            Mail::alwaysReplyTo($replyTo, config('mail.reply_to.name'));
        }
    }
}
