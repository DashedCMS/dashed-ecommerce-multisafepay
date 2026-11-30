<?php

use Dashed\DashedCore\Classes\Sites;
use Illuminate\Support\Facades\Http;
use Dashed\DashedEcommerceCore\Models\Order;
use Dashed\DashedEcommerceCore\Models\OrderPayment;
use Dashed\DashedEcommerceCore\Models\PaymentMethod;
use Dashed\DashedEcommerceMultiSafePay\Classes\MultiSafePay;

/*
 * Draait vanuit de root van de monorepo (RefreshDatabase, ec-core-modellen).
 * Geen echte API-aanroepen: alles gaat via Http::fake().
 */

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

function mspBetaling(float $amount = 19.99, ?Order $order = null): OrderPayment
{
    $order ??= Order::create([
        'email' => 'klant@example.com',
        'first_name' => 'Jan',
        'last_name' => 'Jansen',
        'street' => 'Dorpsstraat',
        'house_nr' => '12',
        'zip_code' => '1234AB',
        'city' => 'Utrecht',
        'country' => 'Nederland',
        'status' => 'pending',
        'total' => $amount,
    ]);

    $paymentMethod = PaymentMethod::firstOrCreate(['psp' => 'multisafepay', 'psp_id' => 'IDEAL'], [
        'site_id' => Sites::getActive(),
        'name' => ['nl' => 'iDEAL'],
        'type' => 'online',
        'active' => 1,
        'available_from_amount' => 0,
    ]);

    $orderPayment = new OrderPayment();
    $orderPayment->order_id = $order->id;
    $orderPayment->payment_method_id = $paymentMethod->id;
    $orderPayment->psp = 'multisafepay';
    $orderPayment->amount = $amount;
    $orderPayment->status = 'pending';
    $orderPayment->save();

    return $orderPayment->fresh();
}

function mspFakeStart(): void
{
    Http::fake([
        'api.multisafepay.com/v1/json/orders?*' => function ($request) {
            return Http::response([
                'success' => true,
                'data' => [
                    'order_id' => $request->data()['order_id'],
                    'payment_url' => 'https://pay.multisafepay.test/x',
                ],
            ]);
        },
    ]);
}

function mspFakeStatus(?string $status, int $httpStatus = 200): void
{
    Http::fake([
        'api.multisafepay.com/v1/json/orders/*' => $status === null
            ? Http::response(['success' => false, 'error_code' => 1006, 'error_info' => 'Invalid API key'], $httpStatus)
            : Http::response(['success' => true, 'data' => ['status' => $status]], $httpStatus),
    ]);
}

it('stuurt het bedrag als geheel aantal centen', function () {
    mspFakeStart();

    $orderPayment = mspBetaling(19.99);

    MultiSafePay::startTransaction($orderPayment);

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/v1/json/orders')
            && $request->data()['amount'] === 1999;
    });

    expect($orderPayment->refresh()->psp_request['data']['amount'])->toBe(1999);
});

it('geeft elke betaalpoging van dezelfde bestelling een eigen order_id bij MultiSafePay', function () {
    mspFakeStart();

    $eerste = mspBetaling(19.99);
    $tweede = mspBetaling(19.99, $eerste->order);

    MultiSafePay::startTransaction($eerste);
    MultiSafePay::startTransaction($tweede);

    $eerste->refresh();
    $tweede->refresh();

    expect($eerste->psp_id)->not->toBe($tweede->psp_id)
        ->and($tweede->psp_id)->toBe($tweede->hash);

    // De exchange zoekt op psp_id of hash; de webhook van de tweede poging
    // moet dus bij de tweede betaling uitkomen, niet bij de eerste.
    expect(OrderPayment::where('psp_id', $tweede->psp_id)->orWhere('hash', $tweede->psp_id)->first()->id)
        ->toBe($tweede->id);
});

it('zet een betaalde betaling niet terug naar pending als de statusaanvraag mislukt', function () {
    mspFakeStatus(null, 401);

    $orderPayment = mspBetaling();
    $orderPayment->psp_id = 'MSP-1';

    expect(fn () => MultiSafePay::getOrderStatus($orderPayment))->toThrow(RuntimeException::class);
});

it('vertaalt de eindstatussen van MultiSafePay', function (string $mspStatus, string $verwacht) {
    mspFakeStatus($mspStatus);

    $orderPayment = mspBetaling();
    $orderPayment->psp_id = 'MSP-1';

    expect(MultiSafePay::getOrderStatus($orderPayment))->toBe($verwacht);
})->with([
    'completed' => ['completed', 'paid'],
    'shipped (achteraf betalen, verzonden)' => ['shipped', 'paid'],
    'refunded' => ['refunded', 'refunded'],
    'partial_refunded' => ['partial_refunded', 'refunded'],
    'cancelled' => ['cancelled', 'cancelled'],
    'void' => ['void', 'cancelled'],
    'expired' => ['expired', 'cancelled'],
    'declined' => ['declined', 'cancelled'],
    'initialized' => ['initialized', 'pending'],
    'uncleared' => ['uncleared', 'pending'],
]);
