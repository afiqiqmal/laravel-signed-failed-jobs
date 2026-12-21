<?php

declare(strict_types=1);

namespace Afiqiqmal\SignedFailedJobs;

use RuntimeException;
use SensitiveParameter;
use stdClass;

/**
 * Signs a failed job's uuid, connection, queue and payload with a key derived from APP_KEY, which the database never holds.
 */
final class PayloadSigner
{
    private const KEY_LABEL = 'laravel-signed-failed-jobs/v1';

    /** @var non-empty-list<string> the current key first */
    private readonly array $keys;

    /**
     * @param array<array-key, mixed> $appKeys APP_KEY first, then the previous keys; each may start with `base64:`
     */
    public function __construct(#[SensitiveParameter] array $appKeys)
    {
        $keys = [];

        foreach ($appKeys as $appKey) {
            if (! is_string($appKey) || $appKey === '') {
                continue;
            }

            $secret = str_starts_with($appKey, 'base64:') ? base64_decode(substr($appKey, 7), true) : $appKey;

            if ($secret === false || $secret === '') {
                throw new RuntimeException('An application key is not valid base64.');
            }

            $keys[] = hash_hkdf('sha256', $secret, 32, self::KEY_LABEL);
        }

        $this->keys = $keys ?: throw new RuntimeException('Signing failed jobs needs APP_KEY.');
    }

    public function sign(string $uuid, string $connection, string $queue, string $payload): string
    {
        return $this->mac($this->keys[0], [$uuid, $connection, $queue, $payload]);
    }

    /**
     * @param stdClass $record a row of the failed jobs table, or one whose uuid Laravel has moved to its id
     */
    public function verifies(stdClass $record): bool
    {
        $mac = $record->payload_mac ?? null;

        if (! is_string($mac)) {
            return false;
        }

        $fields = [(string) ($record->uuid ?? $record->id), (string) $record->connection, (string) $record->queue, (string) $record->payload];

        foreach ($this->keys as $key) {
            if (hash_equals($this->mac($key, $fields), $mac)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Each field is hashed by itself first, so no text can move from one to the next, whatever bytes it holds.
     *
     * @param list<string> $fields
     */
    private function mac(string $key, array $fields): string
    {
        return hash_hmac('sha256', implode('', array_map(fn (string $field): string => hash('sha256', $field), $fields)), $key);
    }
}
