<?php

declare(strict_types=1);

namespace Laranex\PhpMyanmarPayments\AyaPay;

use Laranex\PhpMyanmarPayments\Amount;
use Laranex\PhpMyanmarPayments\Exceptions\InvalidPaymentDataException;
use Laranex\PhpMyanmarPayments\Support\Validator;

/**
 * An AYA Payment Gateway order.
 */
final class AyaPayPaymentData
{
    /**
     * Amount in whole kyat.
     */
    public readonly Amount $amount;

    private readonly bool $negativeAmount;

    /**
     * AYA joins the signed values with ":", so `orderId`, `description` and `userRefs` must not contain ":".
     *
     * @param  string  $orderId  Your unique order id (`merchOrderId`), 6 to 40 characters.
     * @param  Amount|int  $amount  Amount in whole kyat, e.g. `Amount::kyat(1000)`. AYA's documentation shows no decimal amounts.
     * @param  string  $channel  The channel key from `AyaPay::services()`, e.g. `aya_pay`, `kbz_pay`, `visa`.
     * @param  AyaPayMethod  $method  How the customer pays through that channel.
     * @param  string|null  $returnUrl  Where AYA sends the customer afterwards. Defaults to the URL registered with AYA.
     * @param  string|null  $description  Shown to the customer.
     * @param  list<string>  $userRefs  Up to five of your own reference values, echoed back in the callback.
     *
     * @throws InvalidPaymentDataException With every invalid field, a negative `$amount` included.
     */
    public function __construct(
        public readonly string $orderId,
        Amount|int $amount,
        public readonly string $channel,
        public readonly AyaPayMethod $method,
        public readonly ?string $returnUrl = null,
        public readonly ?string $description = null,
        public readonly array $userRefs = [],
    ) {
        $this->negativeAmount = is_int($amount) && $amount < 0;
        $this->amount = $this->negativeAmount ? Amount::kyat(0) : Amount::from($amount);

        $this->validate();
    }

    /**
     * Check the data against the gateway's documented rules again. The constructor already does.
     *
     * @throws InvalidPaymentDataException
     */
    public function validate(): void
    {
        (new Validator)
            ->required('orderId', $this->orderId)
            ->length('orderId', $this->orderId, 6, 40)
            ->negative('amount', $this->negativeAmount)
            ->amount('AYA Payment Gateway', $this->amount, maxDecimals: 0, undocumentedDecimals: true)
            ->required('channel', $this->channel)
            ->url('returnUrl', $this->returnUrl)
            ->when(! array_is_list($this->userRefs) || array_filter($this->userRefs, fn (mixed $ref): bool => ! is_string($ref)) !== [], 'userRefs', 'The userRefs field must be a list of strings.')
            ->when(count($this->userRefs) > 5, 'userRefs', 'The userRefs field must not have more than 5 items.')
            ->when(str_contains($this->orderId, ':'), 'orderId', 'The orderId field must not contain ":".')
            ->when(str_contains((string) $this->description, ':'), 'description', 'The description field must not contain ":".')
            ->when(array_filter($this->userRefs, fn (mixed $ref): bool => is_string($ref) && str_contains($ref, ':')) !== [], 'userRefs', 'The userRefs field must not contain ":".')
            ->validate();
    }
}
