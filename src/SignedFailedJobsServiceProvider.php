<?php

declare(strict_types=1);

namespace Afiqiqmal\SignedFailedJobs;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Support\ServiceProvider;

final class SignedFailedJobsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PayloadSigner::class, fn (Application $app): PayloadSigner => new PayloadSigner([$app['config']['app.key'], ...array_values((array) $app['config']['app.previous_keys'])]));

        // Only Laravel's own provider is replaced: one that extends it may store jobs in another way.
        $this->app->extend('queue.failer', fn (object $failer, Application $app): object => $failer::class === DatabaseUuidFailedJobProvider::class
            ? new SignedFailedJobProvider($app['db'], $app['config']['queue.failed.database'], $app['config']['queue.failed.table'], $app->make(PayloadSigner::class), $app['log'])
            : $failer);
    }

    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishesMigrations([__DIR__ . '/../database/migrations' => database_path('migrations')], 'signed-failed-jobs-migrations');
        $this->commands([SignFailedJobsCommand::class]);

        AboutCommand::add('Signed Failed Jobs', fn (): array => ['Signing' => $this->app->make('queue.failer') instanceof SignedFailedJobProvider ? 'ON' : 'OFF (queue.failed.driver is not database-uuids)']);
    }
}
