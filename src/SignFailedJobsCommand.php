<?php

declare(strict_types=1);

namespace Afiqiqmal\SignedFailedJobs;

use Illuminate\Console\Command;
use stdClass;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Signs failed jobs from before the package was installed, or whose key is gone, once a person has looked at them.
 */
final class SignFailedJobsCommand extends Command
{
    protected $signature = 'queue:sign-failed
                            {id?* : The uuid of each failed job to sign}
                            {--all : Every failed job without a signature; one with a wrong signature is signed by its uuid only}
                            {--force : Do not ask for confirmation}';

    protected $description = 'Sign failed jobs you trust, so that queue:retry accepts them';

    public function handle(PayloadSigner $signer): int
    {
        $failer = $this->laravel->make('queue.failer');

        if (! $failer instanceof SignedFailedJobProvider) {
            $this->components->error('Failed jobs are not signed: set the driver of queue.failed to database-uuids.');

            return self::FAILURE;
        }

        if (! $failer->hasSignatures()) {
            $this->components->error('The payload_mac column is missing. Publish and run the migration first.');

            return self::FAILURE;
        }

        $ids = array_values(array_unique((array) $this->argument('id')));

        if (($ids === []) === ! $this->option('all')) {
            $this->components->error('Give the uuid of each failed job, or --all.');

            return self::INVALID;
        }

        $records = $failer->getTable()
            ->when($ids === [], fn ($query) => $query->whereNull('payload_mac'), fn ($query) => $query->whereIn('uuid', $ids))
            ->orderBy('id')
            ->get(['uuid', 'connection', 'queue', 'payload', 'payload_mac', 'failed_at']);
        $missing = array_diff($ids, $records->pluck('uuid')->all());

        if ($missing !== []) {
            $this->components->error('No failed job has this uuid: ' . implode(', ', $missing));

            return self::FAILURE;
        }

        $records = $records->reject(fn (stdClass $record): bool => $signer->verifies($record));

        if ($records->isEmpty()) {
            $this->components->info('Nothing to sign.');

            return self::SUCCESS;
        }

        $this->table(['UUID', 'Connection', 'Queue', 'Class', 'Failed at', 'Signature'], $records->map(fn (stdClass $record): array => [
            self::plain($record->uuid),
            self::plain($record->connection),
            self::plain($record->queue),
            self::plain(self::className($record->payload)),
            self::plain($record->failed_at),
            $record->payload_mac === null ? 'missing' : 'WRONG',
        ])->all());
        $this->components->warn('Sign only jobs you know. The class above is what the row says of itself: retrying a signed job unserializes its payload.');

        if (! $this->option('force') && ! $this->components->confirm("Sign {$records->count()} failed job(s)?")) {
            $this->components->info('Nothing was signed.');

            return self::FAILURE;
        }

        foreach ($records as $record) {
            // The signature is of the row as shown. If it changed since, it will not verify.
            $failer->getTable()->where('uuid', $record->uuid)->update([
                'payload_mac' => $signer->sign((string) $record->uuid, (string) $record->connection, (string) $record->queue, (string) $record->payload),
            ]);
        }

        $this->components->info("Signed {$records->count()} failed job(s).");

        return self::SUCCESS;
    }

    private static function className(string $payload): string
    {
        $payload = json_decode($payload, true);
        $name = $payload['data']['commandName'] ?? $payload['job'] ?? null;

        return is_string($name) ? $name : 'unknown';
    }

    /**
     * The rows are not trusted yet: nothing in them may control the terminal.
     */
    private static function plain(mixed $value): string
    {
        return OutputFormatter::escape((string) preg_replace('/[^\x20-\x7E]/', '?', mb_substr((string) $value, 0, 120)));
    }
}
