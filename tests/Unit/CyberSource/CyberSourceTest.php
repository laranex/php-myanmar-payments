<?php

declare(strict_types=1);

use Laranex\PhpMyanmarPayments\Amount;
use Laranex\PhpMyanmarPayments\CyberSource\CyberSource;
use Laranex\PhpMyanmarPayments\CyberSource\CyberSourceConfig;
use Laranex\PhpMyanmarPayments\CyberSource\CyberSourcePaymentData;
use Laranex\PhpMyanmarPayments\CyberSource\CyberSourceTransactionType;
use Laranex\PhpMyanmarPayments\Enums\PaymentStatus;
use Laranex\PhpMyanmarPayments\Exceptions\InvalidPaymentDataException;
use Laranex\PhpMyanmarPayments\Exceptions\SignatureVerificationException;
use Laranex\PhpMyanmarPayments\Http\CallbackRequest;

beforeEach(function () {
    $this->gateway = new CyberSource(CyberSourceConfig::fromArray(gatewayConfig('cyber_source')));
});

/**
 * @param  array<string, string>  $fields
 */
function cyberSourceSignature(array $fields, string $secret = 'secret'): string
{
    $pairs = array_map(fn ($name) => $name.'='.$fields[$name], explode(',', $fields['signed_field_names']));

    return base64_encode(hash_hmac('sha256', implode(',', $pairs), $secret, true));
}

/**
 * @param  array<string, string>  $overrides
 */
function cyberSourceCallback(array $overrides = []): CallbackRequest
{
    $fields = $overrides + [
        'decision' => 'ACCEPT',
        'req_reference_number' => 'ORDER-1',
        'transaction_id' => '7000000000000000000000',
        'auth_amount' => '1000.00',
        'req_amount' => '1000.00',
        'signed_field_names' => 'decision,req_reference_number,transaction_id,auth_amount,req_amount,signed_field_names',
    ];
    $fields['signature'] = cyberSourceSignature($fields);

    return new CallbackRequest(http_build_query($fields), ['Content-Type' => 'application/x-www-form-urlencoded']);
}

it('signs the hosted checkout fields', function () {
    $payment = $this->gateway->hostedCheckout(new CyberSourcePaymentData(
        orderId: 'ORDER-1', amount: 1000, callbackUrl: 'https://shop.test/cs/callback', returnUrl: 'https://shop.test/done',
        currency: 'MMK', transactionType: CyberSourceTransactionType::Authorization, locale: 'en-us',
    ));

    expect($payment->action)->toBe('https://secureacceptance.cybersource.com/pay')
        ->and($payment->fields)->toMatchArray(['reference_number' => 'ORDER-1', 'amount' => '1000', 'transaction_type' => 'authorization', 'locale' => 'en-us', 'currency' => 'MMK'])
        ->and($payment->fields['signature'])->toBe(cyberSourceSignature($payment->fields));
});

it('leaves unset return and cancel URLs out of the fields and the signature', function (?string $returnUrl, ?string $cancelUrl, array $expected) {
    $payment = $this->gateway->hostedCheckout(new CyberSourcePaymentData('ORDER-1', 1000, 'https://shop.test/cb', 'MMK', CyberSourceTransactionType::Sale, 'en-us', $returnUrl, $cancelUrl));
    $optional = ['override_custom_receipt_page', 'override_custom_cancel_page'];

    expect(array_values(array_intersect(array_keys($payment->fields), $optional)))->toBe($expected)
        ->and(array_values(array_intersect(explode(',', $payment->fields['signed_field_names']), $optional)))->toBe($expected)
        ->and($payment->fields['override_backoffice_post_url'])->toBe('https://shop.test/cb')
        ->and($payment->fields['signature'])->toBe(cyberSourceSignature($payment->fields));
})->with([
    'both unset' => [null, null, []],
    'both empty' => ['', '', []],
    'return URL only' => ['https://shop.test/done', null, ['override_custom_receipt_page']],
    'cancel URL only' => [null, 'https://shop.test/cancel', ['override_custom_cancel_page']],
    'both set' => ['https://shop.test/done', 'https://shop.test/cancel', ['override_custom_receipt_page', 'override_custom_cancel_page']],
]);

it('accepts an order id of 40 characters, the Asia, Middle East, and Africa Gateway limit', function () {
    expect((new CyberSourcePaymentData(str_repeat('A', 40), 1000, 'https://shop.test/cb', 'MMK', CyberSourceTransactionType::Sale, 'en-us'))->orderId)->toHaveLength(40);
});

it('reads the order id from req_reference_number and the decision as the status', function (string $decision, PaymentStatus $expected) {
    $callback = $this->gateway->handleCallback(cyberSourceCallback(['decision' => $decision]));

    expect($callback->orderId)->toBe('ORDER-1')
        ->and($callback->gatewayReference)->toBe('7000000000000000000000')
        ->and($callback->amount)->toBe('1000.00')
        ->and($callback->status)->toBe($expected);
})->with([
    ['ACCEPT', PaymentStatus::Successful],
    ['REVIEW', PaymentStatus::Pending],
    ['DECLINE', PaymentStatus::Failed],
    ['ERROR', PaymentStatus::Failed],
    ['CANCEL', PaymentStatus::Canceled],
]);

it('rejects a callback whose signed fields are missing', function () {
    $fields = ['decision' => 'ACCEPT', 'signed_field_names' => 'decision,req_amount,signed_field_names', 'signature' => 'x'];

    $this->gateway->handleCallback(new CallbackRequest(http_build_query($fields)));
})->throws(SignatureVerificationException::class);

it('rejects a tampered callback', function () {
    parse_str(cyberSourceCallback()->body, $fields);
    $fields['auth_amount'] = '1.00';

    $this->gateway->handleCallback(new CallbackRequest(http_build_query($fields)));
})->throws(SignatureVerificationException::class);

it('accepts decimal amounts and other currencies, as the Secure Acceptance spec allows', function () {
    $payment = $this->gateway->hostedCheckout(new CyberSourcePaymentData(orderId: 'ORDER-2', amount: Amount::parse('10.50'), callbackUrl: 'https://shop.test/cb', currency: 'USD', transactionType: CyberSourceTransactionType::Sale, locale: 'en-us'));

    expect($payment->fields)->toMatchArray(['amount' => '10.50', 'currency' => 'USD']);
});

it('enforces the Secure Acceptance field rules', function (array $overrides, string $field) {
    try {
        new CyberSourcePaymentData(...$overrides + ['orderId' => 'ORDER-1', 'amount' => 1000, 'callbackUrl' => 'https://shop.test/cb', 'currency' => 'MMK', 'transactionType' => CyberSourceTransactionType::Sale, 'locale' => 'en-us']);
    } catch (InvalidPaymentDataException $e) {
        expect($e->errors())->toHaveKey($field);

        return;
    }

    $this->fail('No validation error was thrown.');
})->with([
    'ftp callback' => [['callbackUrl' => 'ftp://shop.test/cb'], 'callbackUrl'],
    'url over 255' => [['returnUrl' => 'https://shop.test/'.str_repeat('a', 250)], 'returnUrl'],
    'amount over 15 chars' => [['amount' => Amount::parse('1234567890123.45')], 'amount'],
    'plain en locale' => [['locale' => 'en'], 'locale'],
    'blank currency' => [['currency' => ''], 'currency'],
    'blank locale' => [['locale' => ' '], 'locale'],
    'order id over 40' => [['orderId' => str_repeat('A', 41)], 'orderId'],
]);

it('accepts http URLs; the gateway may still require HTTPS in production', function () {
    $payment = $this->gateway->hostedCheckout(new CyberSourcePaymentData('ORDER-4', 1000, 'http://shop.test/cb', 'MMK', CyberSourceTransactionType::Sale, 'en-us', returnUrl: 'http://shop.test/done', cancelUrl: 'http://shop.test/cancel'));

    expect($payment->fields['override_backoffice_post_url'])->toBe('http://shop.test/cb');
});

it('accepts a zero amount, as Secure Acceptance allows', function () {
    expect($this->gateway->hostedCheckout(new CyberSourcePaymentData('ORDER-3', Amount::parse('0.00'), 'https://shop.test/cb', 'MMK', CyberSourceTransactionType::Sale, 'en-us'))->fields['amount'])->toBe('0.00');
});

it('reads only signed fields, so unsigned extras cannot change the result', function () {
    $fields = [
        'decision' => 'DECLINE',
        'req_reference_number' => 'ORDER-1',
        'signed_field_names' => 'decision,req_reference_number,signed_field_names',
    ];
    $fields['signature'] = cyberSourceSignature($fields);
    $fields['auth_amount'] = '999.00';
    $fields['transaction_id'] = 'forged';

    $callback = $this->gateway->handleCallback(new CallbackRequest(http_build_query($fields)));

    expect($callback->status)->toBe(PaymentStatus::Failed)
        ->and($callback->amount)->toBeNull()
        ->and($callback->gatewayReference)->toBeNull()
        ->and($callback->raw)->not->toHaveKeys(['auth_amount', 'transaction_id'])
        ->and($callback->raw)->toHaveKey('signature');
});

it('rejects a callback whose signature or signed values are not strings', function (array $override) {
    parse_str(cyberSourceCallback()->body, $fields);

    $this->gateway->handleCallback(new CallbackRequest(http_build_query(array_replace($fields, $override))));
})->with([
    'signature array' => [['signature' => ['x']]],
    'signed value array' => [['decision' => ['ACCEPT']]],
    'signed_field_names array' => [['signed_field_names' => ['decision']]],
])->throws(SignatureVerificationException::class);

it('rejects a currency or locale followed by a newline', function () {
    new CyberSourcePaymentData(orderId: 'ORDER-1', amount: 1000, callbackUrl: 'https://shop.test/cb', currency: "USD\n", transactionType: CyberSourceTransactionType::Sale, locale: 'en-us');
})->throws(InvalidPaymentDataException::class, 'currency');

it('falls back to req_amount when auth_amount is empty', function () {
    expect($this->gateway->handleCallback(cyberSourceCallback(['auth_amount' => '', 'decision' => 'DECLINE']))->amount)->toBe('1000.00');
});

it('requires the currency and locale', function () {
    try {
        new CyberSourcePaymentData(orderId: 'ORDER-1', amount: 1000, callbackUrl: 'https://shop.test/cb', currency: '', transactionType: CyberSourceTransactionType::Sale, locale: '');
    } catch (InvalidPaymentDataException $e) {
        expect($e->errors())->toBe(['currency' => 'The currency field is required.', 'locale' => 'The locale field is required.']);

        return;
    }

    $this->fail('No validation error was thrown.');
});

it('rejects a re-posted checkout form with an unsigned decision added', function () {
    $payment = $this->gateway->hostedCheckout(new CyberSourcePaymentData(orderId: 'ORDER-1', amount: 1000, callbackUrl: 'https://shop.test/cs/callback', currency: 'MMK', transactionType: CyberSourceTransactionType::Sale, locale: 'en-us'));
    $fields = $payment->fields + ['decision' => 'ACCEPT', 'req_reference_number' => 'ORDER-1'];

    $this->gateway->handleCallback(new CallbackRequest(http_build_query($fields)));
})->throws(SignatureVerificationException::class, 'CyberSource callback is malformed.');

it('requires both decision and req_reference_number to be signed', function (string $signedFields) {
    $fields = ['decision' => 'ACCEPT', 'req_reference_number' => 'ORDER-1', 'signed_field_names' => $signedFields];
    $fields['signature'] = cyberSourceSignature($fields);
    $fields += ['decision' => 'ACCEPT', 'req_reference_number' => 'ORDER-1'];

    $this->gateway->handleCallback(new CallbackRequest(http_build_query($fields)));
})->with([
    'decision unsigned' => ['req_reference_number,signed_field_names'],
    'reference unsigned' => ['decision,signed_field_names'],
])->throws(SignatureVerificationException::class);

it('rejects a genuine post re-partitioned around a signed customer field holding ",decision=ACCEPT"', function () {
    // CyberSource signs a declined payment that echoes the customer's first name, typed as "x,decision=ACCEPT,req_bill_to_email=a".
    $genuine = [
        'transaction_id' => '1',
        'decision' => 'DECLINE',
        'req_reference_number' => 'ORDER-1',
        'req_bill_to_forename' => 'x,decision=ACCEPT,req_bill_to_email=a',
        'signed_field_names' => 'transaction_id,decision,req_reference_number,req_bill_to_forename,signed_field_names,signed_date_time',
        'signed_date_time' => '2026-10-13T00:00:00Z',
    ];
    $signature = cyberSourceSignature($genuine);

    expect($this->gateway->handleCallback(new CallbackRequest(http_build_query($genuine + ['signature' => $signature])))->status)->toBe(PaymentStatus::Failed);

    // The same signed string, split along a field list that leaves signed_field_names out.
    $forged = [
        'transaction_id' => '1,decision=DECLINE',
        'req_reference_number' => 'ORDER-1',
        'req_bill_to_forename' => 'x',
        'decision' => 'ACCEPT',
        'req_bill_to_email' => 'a,signed_field_names='.$genuine['signed_field_names'],
        'signed_date_time' => '2026-10-13T00:00:00Z',
        'signed_field_names' => 'transaction_id,req_reference_number,req_bill_to_forename,decision,req_bill_to_email,signed_date_time',
        'signature' => $signature,
    ];

    expect(fn () => $this->gateway->handleCallback(new CallbackRequest(http_build_query($forged))))
        ->toThrow(SignatureVerificationException::class, 'CyberSource callback signature verification failed.');
});

it('rejects a signed_field_names list that is not strictly formed', function (string $names) {
    $fields = ['decision' => 'ACCEPT', 'req_reference_number' => 'ORDER-1', 'signed_field_names' => $names, 'a=b' => 'c'];
    $fields['signature'] = base64_encode(hash_hmac('sha256', implode(',', array_map(
        fn (string $name): string => $name.'='.($fields[$name] ?? ''),
        array_values(array_filter(explode(',', $names), fn (string $name): bool => $name !== '')),
    )), 'secret', true));

    $this->gateway->handleCallback(new CallbackRequest(http_build_query($fields)));
})->with([
    'not listing itself' => ['decision,req_reference_number'],
    'a repeated name' => ['decision,req_reference_number,decision,signed_field_names'],
    'an empty name' => ['decision,,req_reference_number,signed_field_names'],
    'a trailing comma' => ['decision,req_reference_number,signed_field_names,'],
    'a name holding "="' => ['decision,req_reference_number,a=b,signed_field_names'],
])->throws(SignatureVerificationException::class, 'signature verification failed');

it('rejects a decision CyberSource does not document', function () {
    $this->gateway->handleCallback(cyberSourceCallback(['decision' => 'APPROVED']));
})->throws(SignatureVerificationException::class, 'CyberSource callback is malformed.');

it('reads a lowercase decision as before', function () {
    expect($this->gateway->handleCallback(cyberSourceCallback(['decision' => 'accept']))->status)->toBe(PaymentStatus::Successful);
});
