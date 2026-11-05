<?php

declare(strict_types=1);

namespace Laranex\PhpMyanmarPayments\WavePay;

use Laranex\PhpMyanmarPayments\Support\Json;

/**
 * Wave's HMAC-SHA256 hashes: fixed field order, no separator, lowercase hex. Null becomes the string "null", booleans `true` / `false`.
 * The spec's callback example spells the time to live `timeToLiveSeconds` while its field table and hash formula say
 * `timeToLiveInSeconds`, so the callback hash takes `timeToLiveSeconds` when the key is present and
 * `timeToLiveInSeconds` otherwise (one value either way).
 *
 * @internal
 */
final class WavePaySigner
{
    private const CALLBACK_FIELDS = [
        'status',
        'timeToLiveSeconds',
        'merchantId',
        'orderId',
        'amount',
        'backendResultUrl',
        'merchantReferenceId',
        'initiatorMsisdn',
        'transactionId',
        'paymentRequestId',
        'requestTime',
    ];

    public function __construct(private readonly string $secretKey) {}

    public function requestHash(int $timeToLive, string $merchantId, string $orderId, string $amount, string $backendResultUrl, string $merchantReferenceId): string
    {
        return $this->hash([$timeToLive, $merchantId, $orderId, $amount, $backendResultUrl, $merchantReferenceId]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function callbackHash(array $payload): string
    {
        return $this->hash(array_map(fn (string $field): mixed => $payload[self::callbackKey($field, $payload)] ?? null, self::CALLBACK_FIELDS));
    }

    /**
     * The key a callback field is read from: `timeToLiveSeconds` falls back to `timeToLiveInSeconds` when absent.
     *
     * @param  array<array-key, mixed>  $payload
     */
    private static function callbackKey(string $field, array $payload): string
    {
        return $field === 'timeToLiveSeconds' && ! array_key_exists($field, $payload) ? 'timeToLiveInSeconds' : $field;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function verifyCallback(array $payload): bool
    {
        foreach (self::CALLBACK_FIELDS as $field) {
            $key = self::callbackKey($field, $payload);

            if (isset($payload[$key]) && ! is_scalar($payload[$key])) {
                return false;
            }
        }

        return is_string($payload['hashValue'] ?? null) && hash_equals($this->callbackHash($payload), strtolower($payload['hashValue']));
    }

    /**
     * @param  list<mixed>  $values
     */
    private function hash(array $values): string
    {
        return hash_hmac('sha256', implode('', array_map(fn (mixed $value): string => $value === null ? 'null' : Json::scalarString($value), $values)), $this->secretKey);
    }
}
