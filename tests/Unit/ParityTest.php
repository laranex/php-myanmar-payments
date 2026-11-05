<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use Laranex\PhpMyanmarPayments\Amount;
use Laranex\PhpMyanmarPayments\AyaPay\AyaPay;
use Laranex\PhpMyanmarPayments\AyaPay\AyaPayConfig;
use Laranex\PhpMyanmarPayments\AyaPay\AyaPayMethod;
use Laranex\PhpMyanmarPayments\AyaPay\AyaPayPaymentData;
use Laranex\PhpMyanmarPayments\AyaPay\AyaPayService;
use Laranex\PhpMyanmarPayments\Contracts\PaymentGateway;
use Laranex\PhpMyanmarPayments\CyberSource\CyberSource;
use Laranex\PhpMyanmarPayments\CyberSource\CyberSourceConfig;
use Laranex\PhpMyanmarPayments\CyberSource\CyberSourcePaymentData;
use Laranex\PhpMyanmarPayments\CyberSource\CyberSourceTransactionType;
use Laranex\PhpMyanmarPayments\Exceptions\ApiException;
use Laranex\PhpMyanmarPayments\Exceptions\ConfigurationException;
use Laranex\PhpMyanmarPayments\Exceptions\InvalidPaymentDataException;
use Laranex\PhpMyanmarPayments\Exceptions\SignatureVerificationException;
use Laranex\PhpMyanmarPayments\Http\CallbackRequest;
use Laranex\PhpMyanmarPayments\KbzPay\KbzPay;
use Laranex\PhpMyanmarPayments\KbzPay\KbzPayConfig;
use Laranex\PhpMyanmarPayments\KbzPay\KbzPayPaymentData;
use Laranex\PhpMyanmarPayments\Results\FormPayment;
use Laranex\PhpMyanmarPayments\Results\MiniAppPayment;
use Laranex\PhpMyanmarPayments\Results\PaymentCallback;
use Laranex\PhpMyanmarPayments\Results\QrPayment;
use Laranex\PhpMyanmarPayments\Support\ArrayCache;
use Laranex\PhpMyanmarPayments\Support\Validator;
use Laranex\PhpMyanmarPayments\WavePay\WavePay;
use Laranex\PhpMyanmarPayments\WavePay\WavePayConfig;
use Laranex\PhpMyanmarPayments\WavePay\WavePayItem;
use Laranex\PhpMyanmarPayments\WavePay\WavePayPaymentData;
use Laranex\PhpMyanmarPayments\WavePayMiniApp\WavePayMiniApp;
use Laranex\PhpMyanmarPayments\WavePayMiniApp\WavePayMiniAppConfig;
use Laranex\PhpMyanmarPayments\WavePayMiniApp\WavePayMiniAppItem;
use Laranex\PhpMyanmarPayments\WavePayMiniApp\WavePayMiniAppPaymentData;
use Laranex\PhpMyanmarPayments\YomaMmqr\YomaMmqr;
use Laranex\PhpMyanmarPayments\YomaMmqr\YomaMmqrConfig;
use Laranex\PhpMyanmarPayments\YomaMmqr\YomaMmqrPaymentData;
use Psr\SimpleCache\CacheInterface;

/*
 * tests/Fixtures/parity/vectors.json is shared byte for byte with go-, node- and python-myanmar-payments:
 * every SDK must give the same answer for every case.
 */

/**
 * @return array<string, mixed>
 */
function parity(): array
{
    return testVector('parity/vectors.json');
}

function parityGateway(string $gateway): PaymentGateway
{
    $secrets = parity()['secrets'];

    return match ($gateway) {
        'kbz_pay' => new KbzPay(gatewayConfig('kbz_pay', ['app_key' => $secrets['kbz_pay_app_key']]), mockHttp()),
        'wave_pay' => new WavePay(gatewayConfig('wave_pay', ['merchant_id' => 'merchant', 'secret_key' => $secrets['wave_pay_secret_key']]), mockHttp()),
        'aya_pay' => new AyaPay(gatewayConfig('aya_pay', ['app_secret' => $secrets['aya_pay_app_secret']]), mockHttp()),
        'yoma_mmqr' => new YomaMmqr(gatewayConfig('yoma_mmqr', ['webhook_hashkey' => $secrets['yoma_mmqr_webhook_hashkey'], 'webhook_secret' => $secrets['yoma_mmqr_webhook_secret']]), mockHttp()),
        'cyber_source' => new CyberSource(gatewayConfig('cyber_source', ['secret_key' => $secrets['cyber_source_secret_key']])),
    };
}

/**
 * Verify a callback case. Wave Pay Mini App also takes the callback URL the payment was signed with.
 *
 * @param  array<string, mixed>  $case
 */
function parityHandleCallback(string $gateway, array $case): PaymentCallback
{
    $request = new CallbackRequest($case['body'], ['Content-Type' => $case['content_type'], ...($case['headers'] ?? [])]);

    if ($gateway === 'wave_pay_mini_app') {
        $secrets = parity()['secrets'];
        $miniApp = new WavePayMiniApp(gatewayConfig('wave_pay_mini_app', ['secret_key' => $secrets['wave_pay_mini_app_secret_key'], 'mini_app_id' => $secrets['wave_pay_mini_app_mini_app_id']]), mockHttp());

        return $miniApp->handleCallback($request, $case['callback_url']);
    }

    return parityGateway($gateway)->handleCallback($request);
}

/**
 * @return array<string, array{string, array<string, mixed>}>
 */
function parityCallbacks(): array
{
    $cases = [];

    foreach (parity()['callbacks'] as $gateway => $list) {
        foreach ($list as $case) {
            $cases["{$gateway}: {$case['name']}"] = [$gateway, $case];
        }
    }

    return $cases;
}

it('verifies every shared callback vector', function (string $gateway, array $case) {
    $expected = $case['expected'];

    if (! $expected['valid']) {
        expect(fn () => parityHandleCallback($gateway, $case))
            ->toThrow(fn (SignatureVerificationException $e) => expect($e->getMessage())->toBe($expected['message']));

        return;
    }

    $callback = parityHandleCallback($gateway, $case);

    expect($callback->orderId)->toBe($expected['order_id'])
        ->and($callback->status->value)->toBe($expected['status'])
        ->and($callback->gatewayStatus)->toBe($expected['gateway_status'])
        ->and($callback->gatewayReference)->toBe($expected['gateway_reference'] ?? null)
        ->and($callback->amount)->toBe($expected['amount'] ?? null);

    if (array_key_exists('merchant_reference_id', $expected)) {
        expect($callback->raw['merchantRefId'] ?? null)->toBe($expected['merchant_reference_id']);
    }
})->with(parityCallbacks());

it('parses amounts like every other SDK', function () {
    foreach (parity()['amount_parse'] as $case) {
        if ($case['value'] === null) {
            expect(fn () => Amount::parse($case['input']))->toThrow(InvalidPaymentDataException::class);
        } else {
            expect(Amount::parse($case['input'])->toString())->toBe($case['value']);
        }
    }

    $error = parity()['amount_parse_error'];

    try {
        Amount::parse($error['input']);
    } catch (InvalidPaymentDataException $e) {
        expect($e->errors())->toBe($error['errors']);
    }
});

it('compares amounts like every other SDK', function () {
    foreach (parity()['amount_equals'] as $case) {
        expect(Amount::parse($case['amount'])->equals($case['other']))->toBe($case['equal'], json_encode($case) ?: '');
    }
});

/**
 * @param  array<string, mixed>  $env
 */
function parityConfig(string $gateway, array $env): KbzPayConfig|WavePayConfig|WavePayMiniAppConfig|AyaPayConfig|YomaMmqrConfig|CyberSourceConfig
{
    return match ($gateway) {
        'kbz_pay' => KbzPayConfig::fromEnv($env),
        'wave_pay' => WavePayConfig::fromEnv($env),
        'wave_pay_mini_app' => WavePayMiniAppConfig::fromEnv($env),
        'aya_pay' => AyaPayConfig::fromEnv($env),
        'yoma_mmqr' => YomaMmqrConfig::fromEnv($env),
        'cyber_source' => CyberSourceConfig::fromEnv($env),
    };
}

/**
 * @return array<string, string>
 */
function parityUrls(KbzPayConfig|WavePayConfig|WavePayMiniAppConfig|AyaPayConfig|YomaMmqrConfig|CyberSourceConfig $config): array
{
    return match (true) {
        $config instanceof KbzPayConfig => ['api_url' => $config->apiUrl, 'pwa_url' => $config->pwaUrl],
        $config instanceof WavePayConfig => ['base_url' => $config->baseUrl, 'base_redirect_url' => $config->baseRedirectUrl],
        default => ['base_url' => $config->baseUrl],
    };
}

it('reads the production and UAT URLs like every other SDK', function () {
    $vector = parity()['config'];

    foreach ($vector['urls'] as $gateway => $urls) {
        expect(parityUrls(parityConfig($gateway, $vector['env'])))->toBe($urls, $gateway)
            ->and(parityUrls(parityConfig($gateway, $vector['uat']['env'] + $vector['env'])))->toBe($vector['uat']['urls'][$gateway], $gateway);
    }

    $wave = WavePayConfig::fromEnv($vector['env']);
    $seconds = $vector['seconds'];

    expect($wave->timeToLiveSeconds)->toBe($seconds['time_to_live_in_seconds'])
        ->and([$wave->timeoutSeconds, KbzPayConfig::fromEnv($vector['env'])->timeoutSeconds, AyaPayConfig::fromEnv($vector['env'])->timeoutSeconds, YomaMmqrConfig::fromEnv($vector['env'])->timeoutSeconds, WavePayMiniAppConfig::fromEnv($vector['env'])->timeoutSeconds])
        ->toBe(array_fill(0, 5, $seconds['timeout_in_seconds']));
});

it('defaults the HTTP timeout to 30 seconds like every other SDK', function () {
    $vector = parity()['config'];
    $default = $vector['default_timeout'];

    foreach ($default['values'] as $value) {
        $env = $vector['env'];

        if ($value === null) {
            unset($env[$default['variable']]);
        } else {
            $env[$default['variable']] = $value;
        }

        expect([KbzPayConfig::fromEnv($env)->timeoutSeconds, WavePayConfig::fromEnv($env)->timeoutSeconds, AyaPayConfig::fromEnv($env)->timeoutSeconds, YomaMmqrConfig::fromEnv($env)->timeoutSeconds, WavePayMiniAppConfig::fromEnv($env)->timeoutSeconds])
            ->toBe(array_fill(0, 5, $default['timeout_in_seconds']), (string) json_encode($value));
    }
});

it('requires every setting like every other SDK', function () {
    $vector = parity()['config'];

    foreach ($vector['errors'] as $case) {
        $env = $vector['env'];

        if ($case['value'] === null) {
            unset($env[$case['variable']]);
        } else {
            $env[$case['variable']] = $case['value'];
        }

        try {
            parityConfig($case['gateway'], $env);
            test()->fail('Expected a ConfigurationException for '.json_encode($case));
        } catch (ConfigurationException $e) {
            expect([$e->gateway, $e->key, $e->getMessage()])->toBe([$case['gateway'], $case['key'], $case['message']], (string) json_encode($case));
        }
    }

    $invalid = parity()['messages']['configuration_invalid'];

    expect(ConfigurationException::invalid($invalid['gateway'], $invalid['key'])->getMessage())->toBe($invalid['message']);
});

it('caches the Yoma MMQR token under the shared key', function () {
    $vector = parity()['yoma_mmqr_token_cache_key'];
    $cache = new ArrayCache;
    $http = mockHttp(jsonResponse(['access_token' => 'token-1', 'expires_in' => 28800]), jsonResponse(['refLabel' => 'R1', 'paymentStatus' => 'PENDING']));

    (new YomaMmqr(gatewayConfig('yoma_mmqr', ['client_id' => $vector['client_id'], 'base_url' => $vector['base_url']]), $http, $cache))->status('R1');

    expect($cache->get($vector['key']))->toBe('token-1');
});

it('renders the same auto-submitting form page as every other SDK', function () {
    $vector = parity()['form_html'];
    $fields = [];

    foreach ($vector['fields'] as [$name, $value]) {
        $fields[$name] = $value;
    }

    expect((new FormPayment($vector['order_id'], $vector['action'], $fields, $vector['enctype']))->toHtml())->toBe($vector['html']);
});

/**
 * @param  array<string, mixed>  $data
 */
function parityCyberSourceData(array $data): CyberSourcePaymentData
{
    return new CyberSourcePaymentData(
        orderId: $data['order_id'],
        amount: Amount::parse($data['amount']),
        callbackUrl: $data['callback_url'],
        currency: $data['currency'],
        transactionType: CyberSourceTransactionType::from($data['transaction_type']),
        locale: $data['locale'],
        returnUrl: $data['return_url'] ?? null,
        cancelUrl: $data['cancel_url'] ?? null,
    );
}

it('signs the same CyberSource Hosted Checkout form as every other SDK', function () {
    $vector = parity()['cyber_source_hosted_checkout'];
    $gateway = new CyberSource(CyberSourceConfig::fromArray($vector['config']));

    foreach ($vector['cases'] as $case) {
        $payment = $gateway->hostedCheckout(parityCyberSourceData([...$vector['data'], ...$case['data']]));
        $fields = $payment->fields;
        $pairs = array_map(fn (string $name): string => $name.'='.$fields[$name], explode(',', $case['signed_field_names']));

        expect($payment->action)->toBe($vector['action'], $case['name'])
            ->and($payment->orderId)->toBe($vector['data']['order_id'], $case['name'])
            ->and(array_keys($fields))->toBe(array_column($case['fields'], 0), $case['name'])
            ->and($fields['signed_field_names'])->toBe($case['signed_field_names'], $case['name'])
            ->and($fields['transaction_uuid'])->toMatch('/'.$vector['patterns']['transaction_uuid'].'/')
            ->and($fields['signed_date_time'])->toMatch('/'.$vector['patterns']['signed_date_time'].'/')
            ->and($fields['signature'])->toBe(base64_encode(hash_hmac('sha256', implode(',', $pairs), $vector['config']['secret_key'], true)), $case['name']);

        foreach ($case['fields'] as [$name, $value]) {
            if ($value !== null) {
                expect($fields[$name])->toBe($value, "{$case['name']}: {$name}");
            }
        }
    }

    foreach ($vector['order_id_limits'] as $case) {
        $build = fn (): CyberSourcePaymentData => parityCyberSourceData([...$vector['data'], 'order_id' => $case['value']]);

        if ($case['error'] === null) {
            expect($build()->orderId)->toBe($case['value']);
        } else {
            expect(parityErrors($build))->toBe(['orderId' => $case['error']]);
        }
    }
});

it('uses the same messages as every other SDK', function () {
    $messages = parity()['messages'];

    $errors = function (Closure $build): array {
        try {
            $build();
        } catch (InvalidPaymentDataException $e) {
            return $e->errors();
        }

        return [];
    };

    expect((new InvalidPaymentDataException($messages['invalid_payment_data']['errors']))->getMessage())->toBe($messages['invalid_payment_data']['message']);

    try {
        KbzPayConfig::fromArray([]);
    } catch (ConfigurationException $e) {
        expect($e->getMessage())->toBe($messages['configuration']['message'])
            ->and($e->gateway)->toBe($messages['configuration']['gateway'])
            ->and($e->key)->toBe($messages['configuration']['key']);
    }

    expect($errors(fn () => new WavePayPaymentData('1', 'https://shop.test/cb', 'https://shop.test/done', 'x', [new WavePayItem('A', 10)], Amount::parse('10.5')))['amount'])->toBe($messages['whole_amounts_only'])
        ->and($errors(fn () => new AyaPayPaymentData('ORDER123', Amount::parse('10.5'), 'aya_pay', AyaPayMethod::Qr))['amount'])->toBe($messages['aya_whole_amounts_only'])
        ->and($errors(fn () => new KbzPayPaymentData('ORDER_1', Amount::parse('1.505'), 'https://shop.test/cb'))['amount'])->toBe($messages['kbz_decimals'])
        ->and($errors(fn () => new KbzPayPaymentData('ORDER_1', 1000, 'https://shop.test/cb', timeToLiveMinutes: 0))['timeToLiveMinutes'])->toBe($messages['kbz_time_to_live_range']);
});

it('applies per-payment Wave Pay overrides like every other SDK', function () {
    $vector = parity()['wave_pay_request_overrides'];
    $config = $vector['config'];
    $data = $vector['data'];

    $build = fn (?string $merchantName, ?int $timeToLiveSeconds): WavePayPaymentData => new WavePayPaymentData(
        orderId: $data['order_id'],
        callbackUrl: $data['callback_url'],
        returnUrl: $data['return_url'],
        description: $data['description'],
        items: array_map(fn (array $item): WavePayItem => new WavePayItem($item[0], $item[1]), $data['items']),
        merchantReferenceId: $data['merchant_reference_id'],
        merchantName: $merchantName,
        timeToLiveSeconds: $timeToLiveSeconds,
    );

    foreach ($vector['cases'] as $case) {
        $http = mockHttp(jsonResponse(['message' => 'success', 'transaction_id' => 'T1']));
        $gateway = new WavePay(WavePayConfig::fromArray(gatewayConfig('wave_pay', $config)), $http);

        $gateway->initiate($build($case['merchant_name'], $case['time_to_live_in_seconds']));

        expect(requestJson($http->getLastRequest()))->toMatchArray($case['expected']);
    }

    foreach ($vector['invalid'] as $case) {
        $fields = ['merchant_name' => 'merchantName', 'time_to_live_in_seconds' => 'timeToLiveSeconds'];

        expect(fn () => $build($case['merchant_name'], $case['time_to_live_in_seconds']))
            ->toThrow(fn (InvalidPaymentDataException $e) => expect(array_keys($e->errors()))->toBe([$fields[$case['setting']]]));
    }
});

/**
 * @param  array<string, mixed>  $data
 * @param  array<string, mixed>  $overrides
 */
function parityWavePayData(array $data, array $overrides = []): WavePayPaymentData
{
    return new WavePayPaymentData(...[
        'orderId' => $data['order_id'],
        'callbackUrl' => $data['callback_url'],
        'returnUrl' => $data['return_url'],
        'description' => $data['description'],
        'items' => array_map(fn (array $item): WavePayItem => new WavePayItem($item[0], $item[1]), $data['items']),
        'merchantReferenceId' => $data['merchant_reference_id'],
        'additionalField3' => $data['additional_field_3'] ?? null,
        'additionalField4' => $data['additional_field_4'] ?? null,
        'additionalField5' => $data['additional_field_5'] ?? null,
        ...$overrides,
    ]);
}

it('sends the same Wave Pay JSON request as every other SDK', function () {
    $vector = parity()['wave_pay_request'];
    $expected = $vector['expected'];

    foreach ($vector['cases'] as $case) {
        $http = mockHttp(jsonResponse($vector['response']['body'], $vector['response']['status']));

        $payment = (new WavePay(WavePayConfig::fromArray($vector['config']), $http))->initiate(parityWavePayData($case['data']));

        $request = $http->getLastRequest();

        expect($request->getMethod())->toBe($expected['method'], $case['name'])
            ->and((string) $request->getUri())->toBe($expected['url'], $case['name'])
            ->and(array_map(fn (string $name): string => $request->getHeaderLine($name), array_combine(array_keys($expected['headers']), array_keys($expected['headers']))))->toBe($expected['headers'], $case['name'])
            ->and(requestJson($request))->toBe($case['expected_body'], $case['name'])
            ->and($payment->url)->toBe($expected['redirect_url'], $case['name'])
            ->and($payment->gatewayReference)->toBe($expected['gateway_reference'], $case['name']);
    }
});

it('enforces the same Wave Pay field limits as every other SDK', function () {
    $vector = parity()['wave_pay_limits'];

    foreach ($vector['valid'] as $case) {
        expect(parityWavePayData($vector['data'], [$case['field'] => $case['value']])->{$case['field']})->toBe($case['value']);
    }

    foreach ($vector['invalid'] as $case) {
        expect(fn () => parityWavePayData($vector['data'], [$case['field'] => $case['value']]))
            ->toThrow(fn (InvalidPaymentDataException $e) => expect($e->errors())->toBe([$case['field'] => $case['error']]));
    }
});

it('counts characters, not bytes, for every length limit like every other SDK', function () {
    $vector = parity()['character_limits'];

    $build = function (string $gateway, string $field, string $value) use ($vector): object {
        $data = $vector['data'][$gateway];

        return match ($gateway) {
            'yoma_mmqr' => new YomaMmqrPaymentData(...['orderId' => $data['order_id'], 'amount' => $data['amount'], 'description' => $data['description'], $field => $value]),
            'aya_pay' => new AyaPayPaymentData(...['orderId' => $data['order_id'], 'amount' => $data['amount'], 'channel' => $data['channel'], 'method' => AyaPayMethod::from($data['method']), $field => $value]),
            'cyber_source' => new CyberSourcePaymentData(...['orderId' => $data['order_id'], 'amount' => Amount::parse($data['amount']), 'callbackUrl' => $data['callback_url'], 'currency' => $data['currency'], 'transactionType' => CyberSourceTransactionType::from($data['transaction_type']), 'locale' => $data['locale'], $field => $value]),
        };
    };

    foreach ($vector['cases'] as $case) {
        if ($case['error'] === null) {
            expect($build($case['gateway'], $case['field'], $case['value'])->{$case['field']})->toBe($case['value']);
        } else {
            expect(parityErrors(fn () => $build($case['gateway'], $case['field'], $case['value'])))->toBe([$case['field'] => $case['error']], "{$case['gateway']} {$case['field']}");
        }
    }
});

it('takes KBZ Pay\'s time to live from the payment over the configuration like every other SDK', function () {
    $vector = parity()['kbz_pay_time_to_live'];
    $env = parity()['config']['env'];

    foreach ($vector['cases'] as $case) {
        $http = mockHttp(jsonResponse(['Response' => ['result' => 'SUCCESS', 'code' => '0', 'msg' => 'success', 'prepay_id' => 'PREPAY123', 'qrCode' => 'qr']]));
        $config = KbzPayConfig::fromEnv([$vector['variable'] => $case['config']] + $env);

        $payment = (new KbzPay($config, $http))->qr(new KbzPayPaymentData('ORDER_1', 1000, 'https://shop.test/cb', timeToLiveMinutes: $case['payment']));

        expect(requestJson($http->getLastRequest())['Request']['biz_content']['timeout_express'] ?? null)->toBe($case['timeout_express'], (string) json_encode($case))
            ->and($payment->expiresAt)->not->toBeNull();
    }
});

/**
 * The errors a payment data constructor throws, in the order they were found.
 *
 * @return array<string, string>
 */
function parityErrors(Closure $build): array
{
    try {
        $build();
    } catch (InvalidPaymentDataException $e) {
        return $e->errors();
    }

    return [];
}

/**
 * @param  array<string, mixed>  $error
 */
function parityApiError(Closure $call, array $error, string $name): void
{
    try {
        $call();
        test()->fail("Expected an ApiException for {$name}");
    } catch (ApiException $e) {
        expect([$e->getMessage(), $e->gatewayCode, $e->gatewayMessage])->toBe([$error['message'], $error['gateway_code'], $error['gateway_message']], $name);
    }
}

it('validates URLs like every other SDK', function () {
    $vector = parity()['url_validation'];

    foreach ($vector['cases'] as $case) {
        $errors = parityErrors(fn () => (new Validator)->url($vector['field'], $case['url'])->validate());

        expect($errors)->toBe($case['valid'] ? [] : [$vector['field'] => $vector['message']], (string) json_encode($case['url']));
    }
});

it('escapes query values like every other SDK', function () {
    foreach (parity()['query_escape']['cases'] as $case) {
        $kbz = mockHttp(jsonResponse(['Response' => ['result' => 'SUCCESS', 'code' => '0', 'prepay_id' => 'P1', 'qrCode' => 'qr']]));
        (new KbzPay(KbzPayConfig::fromEnv(parity()['config']['env']), $kbz))->qr(new KbzPayPaymentData('ORDER_1', 1000, 'https://shop.test/cb', callbackInfo: $case['input']));

        $wave = mockHttp(jsonResponse(['message' => 'success', 'transaction_id' => $case['input']]));
        $payment = (new WavePay(WavePayConfig::fromEnv(parity()['config']['env']), $wave))->initiate(parityWavePayData(parity()['wave_pay_limits']['data']));

        expect(requestJson($kbz->getLastRequest())['Request']['biz_content']['callback_info'])->toBe($case['escaped'])
            ->and($payment->url)->toEndWith('/authenticate?transaction_id='.$case['escaped']);
    }
});

it('trims only ASCII whitespace like every other SDK', function () {
    $vector = parity()['ascii_trim'];

    foreach ($vector['env'] as $case) {
        $env = ['KBZ_PAY_APP_ID' => $case['value']] + parity()['config']['env'];

        if ($case['app_id'] === null) {
            expect(fn () => KbzPayConfig::fromEnv($env))->toThrow(ConfigurationException::class, $case['message']);
        } else {
            expect(KbzPayConfig::fromEnv($env)->appId)->toBe($case['app_id']);
        }
    }

    foreach ($vector['kbz_pay_order_id'] as $case) {
        expect(parityErrors(fn () => new KbzPayPaymentData($case['order_id'], 1000, 'https://shop.test/cb')))->toBe($case['errors']);
    }
});

it('accepts integer string settings like every other SDK', function () {
    $vector = parity()['config_setting_types'];

    foreach ($vector['cases'] as $case) {
        $config = [$vector['key'] => $case['value']] + $vector['config'];

        if ($case['result'] === null) {
            expect(fn () => CyberSourceConfig::fromArray($config))->toThrow(ConfigurationException::class, $vector['message']);
        } else {
            expect(CyberSourceConfig::fromArray($config)->profileId)->toBe($case['result']);
        }
    }
});

it('caps whole-number settings at 2147483647 like every other SDK', function () {
    foreach (parity()['config_integer_limits']['cases'] as $case) {
        $env = [$case['variable'] => $case['value']] + parity()['config']['env'];

        if (isset($case['seconds'])) {
            $config = parityConfig($case['gateway'], $env);
            $seconds = $case['variable'] === 'WAVE_PAY_TIME_TO_LIVE_IN_SECONDS' && $config instanceof WavePayConfig ? $config->timeToLiveSeconds : ($config instanceof KbzPayConfig ? $config->timeoutSeconds : null);

            expect($seconds)->toBe($case['seconds'], (string) json_encode($case));

            continue;
        }

        expect(fn () => parityConfig($case['gateway'], $env))
            ->toThrow(fn (ConfigurationException $e) => expect([$e->gateway, $e->key, $e->getMessage()])->toBe([$case['gateway'], $case['key'], $case['message']]));
    }
});

it('reports the first configuration error in the same order as every other SDK', function () {
    foreach (parity()['config_validation_order']['cases'] as $case) {
        $env = parity()['config']['env'];

        foreach ($case['env'] as $variable => $value) {
            if ($value === null) {
                unset($env[$variable]);
            } else {
                $env[$variable] = $value;
            }
        }

        expect(fn () => parityConfig($case['gateway'], $env))
            ->toThrow(fn (ConfigurationException $e) => expect([$e->key, $e->getMessage()])->toBe([$case['key'], $case['message']]));
    }
});

it('collects negative amounts with the other errors like every other SDK', function () {
    foreach (parity()['negative_amounts']['cases'] as $case) {
        $data = $case['data'];

        $build = match ($case['gateway']) {
            'kbz_pay' => fn () => new KbzPayPaymentData($data['order_id'], $data['amount'], $data['callback_url']),
            'wave_pay' => fn () => parityWavePayData($data, array_key_exists('amount', $data) ? ['amount' => $data['amount']] : []),
            'wave_pay_mini_app' => fn () => parityMiniAppData($data),
            'aya_pay' => fn () => new AyaPayPaymentData($data['order_id'], $data['amount'], $data['channel'], AyaPayMethod::from($data['method'])),
            'yoma_mmqr' => fn () => new YomaMmqrPaymentData($data['order_id'], $data['amount'], $data['description']),
            'cyber_source' => fn () => new CyberSourcePaymentData($data['order_id'], $data['amount'], $data['callback_url'], $data['currency'], CyberSourceTransactionType::from($data['transaction_type']), $data['locale']),
        };

        expect(parityErrors($build))->toBe($case['errors'], (string) json_encode($case));
    }
});

function parityAmount(int|string|null $amount): Amount|int|null
{
    return is_string($amount) ? Amount::parse($amount) : $amount;
}

it('validates Wave Pay payments in the same order as every other SDK', function () {
    $vector = parity()['wave_pay_validation'];

    foreach ($vector['cases'] as $case) {
        $data = $case['data'] + $vector['data'];
        $data['items'] = array_map(fn (array $item): array => [$item[0], parityAmount($item[1])], $data['items']);
        $overrides = array_filter([
            'amount' => parityAmount($data['amount'] ?? null),
            'merchantName' => $data['merchant_name'] ?? null,
            'timeToLiveSeconds' => $data['time_to_live_in_seconds'] ?? null,
        ], fn (mixed $value): bool => $value !== null);

        expect(parityErrors(fn () => parityWavePayData($data, $overrides)))->toBe($case['errors'], $case['name']);
    }
});

it('sends exact Wave Pay amounts like every other SDK', function () {
    $vector = parity()['wave_pay_exact_amount'];
    $http = mockHttp(jsonResponse(['message' => 'success', 'transaction_id' => 'T1']));
    $data = $vector['data'];
    $data['items'] = array_map(fn (array $item): array => [$item[0], Amount::parse($item[1])], $data['items']);

    (new WavePay(WavePayConfig::fromArray($vector['config']), $http))->initiate(parityWavePayData($data));

    $body = (string) $http->getLastRequest()->getBody();
    $json = json_decode($body, true, flags: JSON_BIGINT_AS_STRING);

    expect($body)->toContain('"amount":'.$vector['expected']['amount_json'].',')
        ->and($json['items'])->toBe($vector['expected']['items'])
        ->and($json['hash'])->toBe($vector['expected']['hash']);
});

it('reports Wave Pay request failures like every other SDK', function () {
    foreach (parity()['wave_pay_errors']['cases'] as $case) {
        $http = mockHttp(new Response($case['status'], ['Content-Type' => 'application/json'], $case['body']));
        $gateway = new WavePay(WavePayConfig::fromArray(parity()['wave_pay_request']['config']), $http);

        parityApiError(fn () => $gateway->initiate(parityWavePayData(parity()['wave_pay_limits']['data'])), [
            'message' => "Wave Pay payment request failed with HTTP {$case['status']}: {$case['gateway_message']}",
            'gateway_code' => $case['gateway_code'],
            'gateway_message' => $case['gateway_message'],
        ], $case['body']);
    }
});

it('reads AYA Pay services like every other SDK', function () {
    foreach (parity()['aya_pay_services']['cases'] as $case) {
        $http = mockHttp(new Response($case['status'] ?? 200, ['Content-Type' => 'application/json'], $case['body']));
        $gateway = new AyaPay(AyaPayConfig::fromEnv(parity()['config']['env']), $http);

        if (isset($case['error'])) {
            parityApiError(fn () => $gateway->services(), $case['error'], $case['name']);

            continue;
        }

        expect(array_map(fn (AyaPayService $service): array => [
            'name' => $service->name,
            'key' => $service->key,
            'image_url' => $service->imageUrl,
            'methods' => array_map(fn (AyaPayMethod $method): string => $method->value, $service->methods),
            'unknown_methods' => $service->unknownMethods,
        ], $gateway->services()))->toBe($case['services'], $case['name']);
    }
});

it('requires AYA Pay\'s tranId only for a successful payment in callbacks, redirects and enquiries like every other SDK', function () {
    $secret = parity()['secrets']['aya_pay_app_secret'];

    foreach (parity()['aya_pay_tran_id']['cases'] as $case) {
        $signed = ['payload' => $case['payload'], 'checkSum' => $case['check_sum']];
        $gateway = fn (Response ...$responses): AyaPay => new AyaPay(gatewayConfig('aya_pay', ['app_secret' => $secret]), mockHttp(...$responses));
        $paths = [
            'callback' => fn () => $gateway()->handleCallback(new CallbackRequest((string) json_encode($signed), ['Content-Type' => 'application/json'])),
            'redirect' => fn () => $gateway()->verifyRedirect(new CallbackRequest(query: $signed)),
            'enquiry response' => fn () => $gateway(jsonResponse(['status' => '00', 'message' => 'success', 'data' => $signed]))->status('ORDER_1'),
        ];

        foreach ($paths as $context => $call) {
            if (! $case['expected']['valid']) {
                expect($call)->toThrow(SignatureVerificationException::class, "AYA Pay {$context} payload is malformed.");

                continue;
            }

            $result = $call();

            expect([$result->orderId, $result->status->value, $result->gatewayStatus, $result->gatewayReference, $result->amount])
                ->toBe(['ORDER_1', $case['expected']['status'], $case['expected']['gateway_status'], $case['expected']['gateway_reference'] ?? null, '1000'], "{$case['name']} ({$context})");
        }
    }
});

it('reads Yoma MMQR responses like every other SDK', function () {
    foreach (parity()['yoma_mmqr_responses']['cases'] as $case) {
        $http = mockHttp(...array_map(fn (array $response): Response => new Response($response['status'], ['Content-Type' => 'application/json'], $response['body']), $case['responses']));
        $gateway = new YomaMmqr(YomaMmqrConfig::fromEnv(parity()['config']['env']), $http);
        $call = fn () => $case['call'] === 'status' ? $gateway->status($case['argument']) : $gateway->renewQr($case['argument']);

        if (isset($case['error'])) {
            parityApiError($call, $case['error'], $case['name']);

            continue;
        }

        $result = $call();

        expect($result instanceof QrPayment
            ? ['qr_image' => $result->qrImage, 'reference' => $result->reference]
            : ['status' => $result->status->value, 'gateway_status' => $result->gatewayStatus, 'gateway_reference' => $result->gatewayReference])
            ->toBe($case['result'], $case['name']);
    }
});

it('reads KBZ Pay responses like every other SDK', function () {
    foreach (parity()['kbz_pay_responses']['cases'] as $case) {
        $http = mockHttp(new Response(200, ['Content-Type' => 'application/json'], $case['body']));
        $gateway = new KbzPay(KbzPayConfig::fromEnv(parity()['config']['env']), $http);
        $call = fn () => $case['call'] === 'status' ? $gateway->status('ORDER_1') : $gateway->qr(new KbzPayPaymentData('ORDER_1', 1000, 'https://shop.test/cb'));

        if (isset($case['error'])) {
            parityApiError($call, $case['error'], $case['name']);

            continue;
        }

        $result = $call();

        expect($result instanceof QrPayment
            ? ['qr_string' => $result->qrString, 'reference' => $result->reference]
            : ['order_id' => $result->orderId, 'status' => $result->status->value, 'gateway_status' => $result->gatewayStatus, 'gateway_reference' => $result->gatewayReference, 'amount' => $result->amount])
            ->toBe($case['result'], $case['name']);
    }
});

/**
 * @param  array<string, mixed>  $data  snake_case fields; an item is [name, amount] where a string amount is parsed.
 */
function parityMiniAppData(array $data): WavePayMiniAppPaymentData
{
    return new WavePayMiniAppPaymentData(
        orderId: $data['order_id'],
        callbackUrl: $data['callback_url'],
        items: array_map(fn (array $item): WavePayMiniAppItem => new WavePayMiniAppItem($item[0], parityAmount($item[1]) ?? 0), $data['items']),
        amount: parityAmount($data['amount'] ?? null),
        merchantReferenceId: $data['merchant_reference_id'] ?? null,
    );
}

/**
 * A PSR-16 cache that records the TTL of the last value it was given.
 */
function parityTtlCache(): CacheInterface
{
    return new class implements CacheInterface
    {
        public mixed $ttl = null;

        /**
         * @var array<string, mixed>
         */
        public array $values = [];

        public function get(string $key, mixed $default = null): mixed
        {
            return $this->values[$key] ?? $default;
        }

        public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
        {
            $this->values[$key] = $value;
            $this->ttl = $ttl;

            return true;
        }

        public function delete(string $key): bool
        {
            unset($this->values[$key]);

            return true;
        }

        public function clear(): bool
        {
            $this->values = [];

            return true;
        }

        public function getMultiple(iterable $keys, mixed $default = null): iterable
        {
            return [];
        }

        public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
        {
            return true;
        }

        public function deleteMultiple(iterable $keys): bool
        {
            return true;
        }

        public function has(string $key): bool
        {
            return isset($this->values[$key]);
        }
    };
}

it('requests and caches the Wave Pay Mini App access token like every other SDK', function () {
    $vector = parity()['wave_pay_mini_app_token'];
    $expected = $vector['expected'];
    $cache = parityTtlCache();
    $http = mockHttp(new Response($vector['response']['status'], ['Content-Type' => 'application/json'], $vector['response']['body']), new Response(200, [], '{"access_token":"token-2"}'));
    $gateway = new WavePayMiniApp(WavePayMiniAppConfig::fromArray($vector['config']), $http, $cache);

    expect($gateway->accessToken())->toBe($expected['token'])
        ->and($gateway->accessToken())->toBe($expected['token']);

    $request = $http->getLastRequest();

    expect($http->getRequests())->toHaveCount(1)
        ->and($request->getMethod())->toBe($expected['method'])
        ->and((string) $request->getUri())->toBe($expected['url'])
        ->and(array_map(fn (string $name): string => $request->getHeaderLine($name), array_combine(array_keys($expected['headers']), array_keys($expected['headers']))))->toBe($expected['headers'])
        ->and((string) $request->getBody())->toBe($expected['body'])
        ->and(requestForm($request))->toBe($expected['form'])
        ->and($cache->get($expected['cache_key']))->toBe($expected['token'])
        ->and($cache->ttl)->toBe($expected['ttl']);

    $gateway->forgetToken();

    expect($cache->get($expected['cache_key']))->toBeNull()
        ->and($gateway->accessToken())->toBe('token-2');

    foreach ($vector['tokens'] as $case) {
        $cache = parityTtlCache();
        $http = mockHttp(new Response($case['status'] ?? 200, ['Content-Type' => 'application/json'], $case['body']));

        expect((new WavePayMiniApp(WavePayMiniAppConfig::fromArray($vector['config']), $http, $cache))->accessToken())->toBe($case['token'], $case['body'])
            ->and($cache->ttl)->toBe($case['ttl'], $case['body']);
    }

    foreach ($vector['errors'] as $case) {
        $gateway = new WavePayMiniApp(WavePayMiniAppConfig::fromArray($vector['config']), mockHttp(new Response($case['status'], ['Content-Type' => 'application/json'], $case['body'])));

        parityApiError(fn () => $gateway->accessToken(), $case, $case['body']);
    }
});

it('signs the same Wave Pay Mini App payment payload as every other SDK', function () {
    $vector = parity()['wave_pay_mini_app_payment'];
    $gateway = new WavePayMiniApp(WavePayMiniAppConfig::fromArray($vector['config']), mockHttp());

    foreach ($vector['cases'] as $case) {
        $payment = $gateway->payment(parityMiniAppData($case['data']));

        expect($payment)->toBeInstanceOf(MiniAppPayment::class)
            ->and($payment->hashValue)->toBe(hash_hmac('sha256', $case['hash_input'], $vector['config']['secret_key']), $case['name'])
            ->and($payment->toArray())->toBe($case['payload'], $case['name'])
            ->and($payment->toJson())->toBe($case['json'], $case['name'])
            ->and(json_encode($payment, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))->toBe($case['json'], $case['name']);
    }

    $exact = $vector['exact_amount'];
    $payment = $gateway->payment(parityMiniAppData($exact['data']));

    expect($payment->amount->toString())->toBe($exact['amount_json'])
        ->and($payment->hashValue)->toBe($exact['hash'])
        ->and(hash_hmac('sha256', $exact['hash_input'], $vector['config']['secret_key']))->toBe($exact['hash'])
        ->and($payment->toJson())->toBe($exact['json']);

    $generated = $vector['generated_reference'];

    foreach ($generated['values'] as $value) {
        $payment = $gateway->payment(parityMiniAppData(['merchant_reference_id' => $value] + $generated['data']));

        expect($payment->merchantReferenceId)->toMatch('/'.$generated['pattern'].'/');
    }
});

it('validates Wave Pay Mini App payments in the same order as every other SDK', function () {
    $vector = parity()['wave_pay_mini_app_validation'];

    foreach ($vector['cases'] as $case) {
        expect(parityErrors(fn () => parityMiniAppData($case['data'] + $vector['data'])))->toBe($case['errors'], $case['name']);
    }
});
