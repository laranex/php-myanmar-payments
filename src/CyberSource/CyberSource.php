<?php

declare(strict_types=1);

namespace Laranex\PhpMyanmarPayments\CyberSource;

use Laranex\PhpMyanmarPayments\Contracts\PaymentGateway;
use Laranex\PhpMyanmarPayments\Enums\PaymentStatus;
use Laranex\PhpMyanmarPayments\Exceptions\ConfigurationException;
use Laranex\PhpMyanmarPayments\Exceptions\SignatureVerificationException;
use Laranex\PhpMyanmarPayments\Http\CallbackRequest;
use Laranex\PhpMyanmarPayments\Results\FormPayment;
use Laranex\PhpMyanmarPayments\Results\PaymentCallback;
use Laranex\PhpMyanmarPayments\Support\Json;

/**
 * CyberSource Secure Acceptance Hosted Checkout for card payments.
 */
class CyberSource implements PaymentGateway
{
    private const SIGNED_FIELDS = [
        'access_key', 'profile_id', 'transaction_uuid', 'signed_field_names', 'signed_date_time', 'locale',
        'transaction_type', 'reference_number', 'amount', 'currency',
        'override_custom_receipt_page', 'override_backoffice_post_url', 'override_custom_cancel_page',
    ];

    /**
     * Optional override URLs, left out of the fields and `signed_field_names` when unset.
     */
    private const OPTIONAL_FIELDS = ['override_custom_receipt_page', 'override_custom_cancel_page'];

    private const STATUSES = [
        'ACCEPT' => PaymentStatus::Successful,
        'REVIEW' => PaymentStatus::Pending,
        'DECLINE' => PaymentStatus::Failed,
        'ERROR' => PaymentStatus::Failed,
        'CANCEL' => PaymentStatus::Canceled,
    ];

    public readonly CyberSourceConfig $config;

    /**
     * @param  CyberSourceConfig|array<string, mixed>  $config  A config object or a `CyberSourceConfig::fromArray()` array.
     *
     * @throws ConfigurationException When a credential is missing.
     */
    public function __construct(CyberSourceConfig|array $config)
    {
        $this->config = $config instanceof CyberSourceConfig ? $config : CyberSourceConfig::fromArray($config);
    }

    /**
     * A gateway configured from the `CYBER_SOURCE_*` environment variables.
     *
     * @param  array<array-key, mixed>|null  $env  Variables to read; defaults to `getenv()` merged with `$_ENV`.
     *
     * @throws ConfigurationException When a credential is missing.
     */
    public static function fromEnv(?array $env = null): self
    {
        return new self(CyberSourceConfig::fromEnv($env));
    }

    /**
     * Start a Secure Acceptance Hosted Checkout payment: sign the payment fields. No network call is made; the
     * customer's browser must POST the returned form to CyberSource's `/pay` page.
     *
     * `override_custom_receipt_page` (`returnUrl`) and `override_custom_cancel_page` (`cancelUrl`) are sent and
     * signed only when set (not null or empty); unset ones are left out, so the Secure Acceptance profile's own
     * pages apply. `override_backoffice_post_url` (`callbackUrl`) is always sent.
     */
    public function hostedCheckout(CyberSourcePaymentData $data): FormPayment
    {
        $fields = [
            'access_key' => $this->config->accessKey,
            'profile_id' => $this->config->profileId,
            'transaction_uuid' => bin2hex(random_bytes(16)),
            'signed_field_names' => '',
            'signed_date_time' => gmdate('Y-m-d\TH:i:s\Z'),
            'locale' => $data->locale,
            'transaction_type' => $data->transactionType->value,
            'reference_number' => $data->orderId,
            'amount' => $data->amount->toString(),
            'currency' => $data->currency,
            'override_custom_receipt_page' => (string) $data->returnUrl,
            'override_backoffice_post_url' => $data->callbackUrl,
            'override_custom_cancel_page' => (string) $data->cancelUrl,
        ];

        $fields = array_filter($fields, fn (string $value, string $name): bool => $value !== '' || ! in_array($name, self::OPTIONAL_FIELDS, true), ARRAY_FILTER_USE_BOTH);

        $fields['signed_field_names'] = implode(',', array_values(array_intersect(self::SIGNED_FIELDS, array_keys($fields))));

        $fields['signature'] = (string) $this->sign($fields);

        return new FormPayment(
            orderId: $data->orderId,
            action: "{$this->config->baseUrl}/pay",
            fields: $fields,
        );
    }

    /**
     * Verify CyberSource's result post. The same check works for the browser post to your receipt page.
     *
     * `decision` and `req_reference_number` must be signed, and only fields listed in `signed_field_names` are
     * read, so unsigned extra fields (e.g. a re-posted checkout form with `decision=ACCEPT` added) can't change the result.
     * The signed string is `name=value` pairs joined with ",", so `signed_field_names` must list itself, with no empty,
     * repeated or "=" holding names, and `decision` must be one CyberSource documents; a signed value holding
     * ",decision=ACCEPT" can't be re-split into a different field list. A bad field list or signature fails with
     * "CyberSource callback signature verification failed."; a signed post without a signed `decision` and
     * `req_reference_number`, or with an unknown decision, fails with "CyberSource callback is malformed.".
     *
     * @throws SignatureVerificationException
     */
    public function handleCallback(CallbackRequest $request): PaymentCallback
    {
        $payload = $request->input();
        $expected = $this->strictFieldNames($payload) ? $this->sign($payload) : null;

        if ($expected === null || ! is_string($payload['signature'] ?? null) || ! hash_equals($expected, $payload['signature'])) {
            throw new SignatureVerificationException('CyberSource callback signature verification failed.', $payload);
        }

        $signed = array_intersect_key($payload, array_flip($this->signedFieldNames($payload)));

        $decision = strtoupper(trim(Json::scalarString($signed['decision'] ?? null)));

        if (! isset($signed['decision'], $signed['req_reference_number']) || ! array_key_exists($decision, self::STATUSES)) {
            throw new SignatureVerificationException('CyberSource callback is malformed.', $payload);
        }

        return new PaymentCallback(
            orderId: Json::scalarString($signed['req_reference_number']),
            status: PaymentStatus::resolve(self::STATUSES, $decision),
            gatewayStatus: $decision,
            gatewayReference: Json::scalar($signed['transaction_id'] ?? null),
            amount: $this->amount($signed),
            raw: $signed + ['signature' => $payload['signature']],
        );
    }

    /**
     * Sign the fields listed in `signed_field_names`. Returns null when a listed field is missing.
     *
     * @param  array<string, mixed>  $fields
     */
    private function sign(array $fields): ?string
    {
        $names = $this->signedFieldNames($fields);

        if ($names === []) {
            return null;
        }

        $pairs = [];

        foreach ($names as $name) {
            if (! array_key_exists($name, $fields) || ! is_scalar($fields[$name])) {
                return null;
            }

            $pairs[] = $name.'='.Json::scalarString($fields[$name]);
        }

        return base64_encode(hash_hmac('sha256', implode(',', $pairs), $this->config->secretKey, true));
    }

    /**
     * `auth_amount`, falling back to `req_amount` when it is missing or empty.
     *
     * @param  array<array-key, mixed>  $fields
     */
    private function amount(array $fields): ?string
    {
        foreach (['auth_amount', 'req_amount'] as $field) {
            $amount = Json::scalarString($fields[$field] ?? null);

            if ($amount !== '') {
                return $amount;
            }
        }

        return null;
    }

    /**
     * `signed_field_names` lists itself, once, and every name is unique, non-empty and free of "=".
     *
     * @param  array<array-key, mixed>  $fields
     */
    private function strictFieldNames(array $fields): bool
    {
        $names = $fields['signed_field_names'] ?? null;

        if (! is_string($names)) {
            return false;
        }

        $list = explode(',', $names);

        return in_array('signed_field_names', $list, true)
            && count(array_unique($list)) === count($list)
            && array_filter($list, fn (string $name): bool => $name === '' || str_contains($name, '=')) === [];
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @return list<string>
     */
    private function signedFieldNames(array $fields): array
    {
        $names = $fields['signed_field_names'] ?? null;

        return is_string($names) ? array_values(array_filter(explode(',', $names), fn (string $name): bool => $name !== '')) : [];
    }
}
