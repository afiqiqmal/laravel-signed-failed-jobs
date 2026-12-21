<?php

declare(strict_types=1);

namespace Afiqiqmal\SignedFailedJobs;

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Support\Facades\Date;
use Psr\Log\LoggerInterface;
use stdClass;

/**
 * Laravel's `database-uuids` failed job provider, which signs what it stores and gives back only what verifies. An unsigned or
 * changed payload therefore never reaches `queue:retry`, which would unserialize it.
 */
final class SignedFailedJobProvider extends DatabaseUuidFailedJobProvider
{
    /** What `queue:failed` shows for a payload that does not verify. */
    public const REFUSED = 'refused: signature missing or wrong';

    public function __construct(ConnectionResolverInterface $resolver, ?string $database, string $table, private readonly PayloadSigner $signer, private readonly LoggerInterface $logger)
    {
        parent::__construct($resolver, $database, $table);
    }

    /**
     * @param string $connection
     * @param string $queue
     * @param string $payload
     * @param \Throwable $exception
     * @return string|null
     */
    public function log($connection, $queue, $payload, $exception)
    {
        $uuid = json_decode($payload, true)['uuid'];

        try {
            $this->getTable()->insert([
                'uuid' => $uuid,
                'connection' => $connection,
                'queue' => $queue,
                'payload' => $payload,
                'payload_mac' => $this->signer->sign($uuid, (string) $connection, (string) $queue, $payload),
                'exception' => (string) mb_convert_encoding((string) $exception, 'UTF-8'),
                'failed_at' => Date::now(),
            ]);
        } catch (QueryException $error) {
            if ($this->hasSignatures()) {
                throw $error;
            }

            // Between a deployment and its migration a failed job must not be lost. It is kept unsigned.
            $this->logger->error('A failed job was stored without a signature: the payload_mac column is missing. Run the migration of laravel-signed-failed-jobs.', ['uuid' => $uuid]);

            return parent::log($connection, $queue, $payload, $exception);
        }

        return $uuid;
    }

    /**
     * Every failed job, for a listing. A payload that does not verify is not in it.
     *
     * @return list<object>
     */
    public function all()
    {
        return array_map(function (object $record): object {
            if (! $record instanceof stdClass || ! $this->signer->verifies($record)) {
                $record->payload = (string) json_encode(['job' => self::REFUSED]);
            }

            unset($record->payload_mac);

            return $record;
        }, parent::all());
    }

    /**
     * @param mixed $id
     * @return object|null null also when the signature is missing or wrong
     */
    public function find($id)
    {
        $record = parent::find($id);

        if ($record === null) {
            return null;
        }

        if (! $record instanceof stdClass || ! $this->signer->verifies($record)) {
            $this->logger->warning('A failed job was refused: its signature is missing or wrong.', ['uuid' => $id]);

            return null;
        }

        unset($record->payload_mac);

        return $record;
    }

    /**
     * Public here because Laravel 11 has it protected.
     *
     * @return \Illuminate\Database\Query\Builder
     */
    public function getTable()
    {
        return parent::getTable();
    }

    public function hasSignatures(): bool
    {
        return $this->resolver->connection($this->database)->getSchemaBuilder()->hasColumn($this->table, 'payload_mac');
    }
}
