<?php

declare(strict_types=1);

namespace Afiqiqmal\SignedFailedJobs\Tests;

use Afiqiqmal\SignedFailedJobs\PayloadSigner;
use Afiqiqmal\SignedFailedJobs\SignedFailedJobProvider;
use Afiqiqmal\SignedFailedJobs\SignedFailedJobsServiceProvider;
use Afiqiqmal\SignedFailedJobs\Tests\Fixtures\FailingJob;
use Afiqiqmal\SignedFailedJobs\Tests\Fixtures\Gadget;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Failed\DatabaseFailedJobProvider;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class SignedFailedJobsTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [SignedFailedJobsServiceProvider::class];
    }

    /**
     * SQLite in memory, or the server that TEST_DB_CONNECTION names.
     */
    protected function defineEnvironment($app): void
    {
        $driver = getenv('TEST_DB_CONNECTION') ?: 'sqlite';
        $app['config']->set('database.default', $driver);
        $app['config']->set("database.connections.{$driver}", $driver === 'sqlite' ? ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''] : [
            'driver' => $driver, 'host' => '127.0.0.1', 'port' => getenv('TEST_DB_PORT'), 'database' => getenv('TEST_DB_DATABASE'), 'username' => getenv('TEST_DB_USERNAME'),
            'password' => getenv('TEST_DB_PASSWORD') ?: '', 'charset' => $driver === 'mysql' ? 'utf8mb4' : 'utf8', 'prefix' => '',
        ]);
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
        $app['config']->set('queue.failed', ['driver' => 'database-uuids', 'database' => $driver, 'table' => 'failed_jobs']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Gadget::$woken = false;
        FailingJob::$fails = true;
        FailingJob::$done = 0;

        Schema::dropIfExists('jobs');
        Schema::dropIfExists('failed_jobs');
        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        Schema::create('failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->string('connection');
            $table->string('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
        $this->migration()->up();
    }

    private function migration(): Migration
    {
        return require __DIR__ . '/../database/migrations/2025_01_01_000000_add_payload_mac_to_failed_jobs_table.php';
    }

    private function plant(object $command = new Gadget, ?string $mac = null): string
    {
        $uuid = (string) Str::uuid();
        $payload = ['uuid' => $uuid, 'displayName' => $command::class, 'job' => 'Illuminate\Queue\CallQueuedHandler@call', 'data' => ['commandName' => $command::class, 'command' => serialize($command)]];
        DB::table('failed_jobs')->insert(['uuid' => $uuid, 'connection' => 'database', 'queue' => 'default', 'payload' => json_encode($payload), 'exception' => 'x', 'payload_mac' => $mac, 'failed_at' => now()]);

        return $uuid;
    }

    /**
     * A job that failed in a real worker.
     */
    private function failedJob(): string
    {
        dispatch(new FailingJob);
        Artisan::call('queue:work', ['--once' => true]);

        return DB::table('failed_jobs')->orderByDesc('id')->value('uuid');
    }

    private function refresh(string $key, array $previous = []): void
    {
        config(['app.key' => $key, 'app.previous_keys' => $previous]);
        $this->app->forgetInstance('queue.failer');
    }

    public function test_a_job_that_fails_in_a_worker_is_signed_and_can_be_retried(): void
    {
        $uuid = $this->failedJob();
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', DB::table('failed_jobs')->value('payload_mac'));

        FailingJob::$fails = false;
        Artisan::call('queue:retry', ['id' => [$uuid]]);
        Artisan::call('queue:work', ['--once' => true]);

        self::assertSame(1, FailingJob::$done);
        self::assertSame(0, DB::table('failed_jobs')->count());
    }

    /**
     * The attack is real: without the package Laravel unserializes the planted row.
     */
    public function test_laravel_alone_unserializes_a_planted_job(): void
    {
        $this->app->instance('queue.failer', new DatabaseUuidFailedJobProvider($this->app['db'], config('queue.failed.database'), 'failed_jobs'));
        $uuid = $this->plant();

        try {
            Artisan::call('queue:retry', ['id' => [$uuid]]);
        } catch (RuntimeException) {
        }

        self::assertTrue(Gadget::$woken);
    }

    #[DataProvider('signatures')]
    public function test_a_planted_job_is_refused(?string $mac): void
    {
        Log::spy();
        $uuid = $this->plant(mac: $mac);

        Artisan::call('queue:retry', ['id' => [$uuid]]);
        self::assertStringContainsString('Unable to find failed job', Artisan::output());
        Artisan::call('queue:retry', ['id' => ['all']]);

        self::assertFalse(Gadget::$woken);
        self::assertSame([1, 0], [DB::table('failed_jobs')->count(), DB::table('jobs')->count()]);
    }

    public static function signatures(): array
    {
        return ['none' => [null], 'empty' => [''], 'made up' => [str_repeat('a', 64)]];
    }

    #[DataProvider('changes')]
    public function test_a_signed_job_that_was_changed_is_refused(string $column, string $value): void
    {
        $uuid = $this->failedJob();
        DB::table('failed_jobs')->update([$column => $value]);

        self::assertNull($this->app['queue.failer']->find($column === 'uuid' ? $value : $uuid));
    }

    public static function changes(): array
    {
        return [['payload', '{}'], ['queue', 'high'], ['connection', 'sync'], ['uuid', 'another']];
    }

    public function test_a_signature_does_not_fit_another_job(): void
    {
        $this->failedJob();
        $uuid = $this->plant(mac: DB::table('failed_jobs')->value('payload_mac'));

        self::assertNull($this->app['queue.failer']->find($uuid));
    }

    public function test_the_listing_hides_a_payload_that_does_not_verify(): void
    {
        $this->failedJob();
        $this->plant();

        Artisan::call('queue:failed');
        $output = Artisan::output();

        self::assertStringContainsString(SignedFailedJobProvider::REFUSED, $output);
        self::assertStringContainsString('FailingJob', $output);
        self::assertStringNotContainsString('Gadget', $output);
        self::assertObjectNotHasProperty('payload_mac', $this->app['queue.failer']->all()[0]);
    }

    public function test_a_job_signed_with_a_previous_key_still_verifies(): void
    {
        $uuid = $this->failedJob();
        $old = config('app.key');
        $new = 'base64:' . base64_encode(random_bytes(32));

        $this->refresh($new);
        self::assertNull($this->app['queue.failer']->find($uuid));

        $this->refresh($new, [$old]);
        self::assertNotNull($this->app['queue.failer']->find($uuid));
    }

    public function test_a_job_is_kept_unsigned_while_the_migration_has_not_run(): void
    {
        $this->migration()->down();
        Log::spy();

        $uuid = $this->failedJob();

        self::assertNotNull($uuid);
        self::assertNull($this->app['queue.failer']->find($uuid));
        Log::shouldHaveReceived('error')->withArgs(fn (mixed $message): bool => is_string($message) && str_contains($message, 'without a signature'))->once();

        $this->artisan('queue:sign-failed', ['--all' => true])->expectsOutputToContain('column is missing')->assertFailed()->run();
        $this->migration()->up();
        $this->artisan('queue:sign-failed', ['--all' => true, '--force' => true])->assertSuccessful()->run();
        self::assertNotNull($this->app['queue.failer']->find($uuid));
    }

    public function test_another_database_error_is_not_hidden(): void
    {
        $payload = json_encode(['uuid' => 'same']);
        $this->app['queue.failer']->log('database', 'default', $payload, new RuntimeException('x'));

        $this->expectException(QueryException::class);
        $this->app['queue.failer']->log('database', 'default', $payload, new RuntimeException('x'));
    }

    public function test_the_command_signs_after_a_confirmation(): void
    {
        $uuid = $this->plant(new FailingJob);

        $this->artisan('queue:sign-failed', ['id' => [$uuid]])->expectsConfirmation('Sign 1 failed job(s)?', 'no')->assertFailed()->run();
        self::assertNull($this->app['queue.failer']->find($uuid));

        $this->artisan('queue:sign-failed', ['id' => [$uuid]])->expectsConfirmation('Sign 1 failed job(s)?', 'yes')->assertSuccessful()->run();
        self::assertNotNull($this->app['queue.failer']->find($uuid));

        $this->artisan('queue:sign-failed', ['id' => [$uuid]])->expectsOutputToContain('Nothing to sign')->assertSuccessful()->run();
    }

    public function test_all_leaves_a_wrong_signature_alone(): void
    {
        $unsigned = $this->plant(new FailingJob);
        $wrong = $this->plant(new Gadget, str_repeat('a', 64));

        $this->artisan('queue:sign-failed', ['--all' => true, '--force' => true])->assertSuccessful()->run();

        self::assertNotNull($this->app['queue.failer']->find($unsigned));
        self::assertNull($this->app['queue.failer']->find($wrong));
        self::assertFalse(Gadget::$woken);
    }

    public function test_the_command_needs_to_know_which_jobs(): void
    {
        $this->artisan('queue:sign-failed')->assertExitCode(2)->run();
        $this->artisan('queue:sign-failed', ['id' => ['x'], '--all' => true])->assertExitCode(2)->run();
        $this->artisan('queue:sign-failed', ['id' => ['x']])->expectsOutputToContain('No failed job')->assertFailed()->run();
    }

    public function test_the_command_does_not_let_a_row_control_the_terminal(): void
    {
        $uuid = $this->plant(new FailingJob);
        DB::table('failed_jobs')->update(['queue' => "\e[2Jevil<error>x</error>"]);

        Artisan::call('queue:sign-failed', ['id' => [$uuid], '--force' => true]);
        $output = Artisan::output();

        self::assertStringNotContainsString("\e[2J", $output);
        self::assertStringContainsString('?[2Jevil<error>x</error>', $output);
    }

    public function test_another_driver_is_left_alone(): void
    {
        config(['queue.failed.driver' => 'database']);
        $this->app->forgetInstance('queue.failer');

        self::assertInstanceOf(DatabaseFailedJobProvider::class, $this->app['queue.failer']);
        $this->artisan('queue:sign-failed', ['--all' => true])->expectsOutputToContain('not signed')->assertFailed()->run();
    }

    public function test_a_missing_or_broken_key_is_refused(): void
    {
        foreach ([[], [''], [null], ['base64:***']] as $keys) {
            try {
                new PayloadSigner($keys);
                self::fail('The key was accepted.');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('key', strtolower($error->getMessage()));
            }
        }
    }

    public function test_the_migration_can_be_published(): void
    {
        self::assertCount(1, ServiceProvider::pathsToPublish(SignedFailedJobsServiceProvider::class, 'signed-failed-jobs-migrations'));
    }
}
