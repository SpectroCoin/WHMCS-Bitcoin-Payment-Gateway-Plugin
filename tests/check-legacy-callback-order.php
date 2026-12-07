<?php

/**
 * Invariant tests for the form-encoded (legacy) callback.
 *
 * Both callback formats are treated as notifications. The JSON callback reads
 * the order back with GET /merchants/orders/{id}; the form-encoded one carries
 * no order uuid, so the order is looked up by its orderId among this shop's own
 * project orders, and the shop acts only on what the API reports for it.
 *
 * The signature still has to verify, but it only shows the payload was produced
 * by SpectroCoin. Which order it describes, and what state that order is in,
 * comes from the API read with this shop's credentials.
 *
 * Standalone by design: CI runs it without Composer dependencies or a
 * WHMCS bootstrap.
 *
 * Run:  php tests/check-legacy-callback-order.php
 */

define('WHMCS', true);
require_once __DIR__ . '/../spectrocoin/lib/SCMerchantClient/Config.php';
require_once __DIR__ . '/../spectrocoin/lib/SCMerchantClient/Utils.php';
require_once __DIR__ . '/../spectrocoin/lib/SCMerchantClient/Http/OldOrderCallback.php';

use SpectroCoin\SCMerchantClient\Http\OldOrderCallback;

const OWN_PROJECT   = '7f6c3c84-1b7e-4c55-9b7e-2a4f0c1d9e01';
const OTHER_PROJECT = '0d3e9a51-6a0b-4f1e-8c62-5b9a7e4c2f10';

class TestRunner
{
    private $failures = [];
    private $passed = 0;
    private $failed = 0;

    public function assertTrue($cond, $message)
    {
        if (!$cond) { $this->failures[] = $message; }
    }

    public function assertSame($expected, $actual, $message)
    {
        if ($expected !== $actual) {
            $this->failures[] = $message . ' (expected ' . var_export($expected, true)
                . ', got ' . var_export($actual, true) . ')';
        }
    }

    public function run($name, callable $test)
    {
        $this->failures = [];
        try { $test($this); }
        catch (\Throwable $e) { $this->failures[] = 'threw ' . get_class($e) . ': ' . $e->getMessage(); }
        if (empty($this->failures)) { $this->passed++; echo "  PASS  {$name}\n"; }
        else {
            $this->failed++;
            echo "  FAIL  {$name}\n";
            foreach ($this->failures as $f) { echo "          {$f}\n"; }
        }
    }

    public function summary()
    {
        echo "\n{$this->passed} passed, {$this->failed} failed\n";
        return $this->failed === 0 ? 0 : 1;
    }
}

/**
 * A callback as it is left once the constructor has accepted it. Built without
 * the constructor, whose signature check needs SpectroCoin's certificate.
 */
function callback(array $overrides = [])
{
    $fields = array_merge([
        'orderId' => '42-a1b2c3',
        'payCurrency' => 'BTC',
        'payAmount' => '0.0015',
        'receiveCurrency' => 'EUR',
        'receiveAmount' => '100.0',
        'receivedAmount' => '0.0015',
        'orderRequestId' => '987654',
        'status' => '3',
    ], $overrides);

    $class = new ReflectionClass(OldOrderCallback::class);
    $cb = $class->newInstanceWithoutConstructor();
    foreach ($fields as $name => $value) {
        $class->getProperty($name)->setValue($cb, $value);
    }
    return $cb;
}

/** An order as GET /merchants/orders returns it (MerchantOrderDTO). */
function apiOrder(array $overrides = []): array
{
    return array_merge([
        'id' => 'c0ffee00-0000-4000-8000-000000000042',
        'merchantProjectId' => OWN_PROJECT,
        'orderId' => '42-a1b2c3',
        'status' => 'PAID',
        'payCurrencyCode' => 'BTC',
        'payAmount' => 0.0015,
        'receiveCurrencyCode' => 'EUR',
        'receiveAmount' => 100.0,
    ], $overrides);
}

$callbackSource = file_get_contents(__DIR__ . '/../callback/spectrocoin.php');
$clientSource   = file_get_contents(__DIR__ . '/../spectrocoin/lib/SCMerchantClient/SCMerchantClient.php');

/** The body of the form-encoded branch of the callback handler. */
function legacyBranch(string $source): string
{
    $start = strpos($source, 'new OldOrderCallback($cb)');
    $end = $start === false ? false : strpos($source, '// Normalize into your enum', $start);
    return ($start === false || $end === false) ? '' : substr($source, $start, $end - $start);
}

$t = new TestRunner();
echo "SpectroCoin WHMCS — form-encoded callback order lookup\n\n";

$t->run('the callback can select its order from an API order list', function ($t) {
    $t->assertTrue(method_exists(OldOrderCallback::class, 'selectOwnOrder'),
        'selectOwnOrder() must exist on the form-encoded callback');
});

$t->run('the matching order in this project is selected', function ($t) {
    $order = callback()->selectOwnOrder([apiOrder()], OWN_PROJECT);
    $t->assertSame('c0ffee00-0000-4000-8000-000000000042', $order['id'] ?? null, 'the own-project order must be returned');
});

$t->run('no order in this project means no match', function ($t) {
    $t->assertSame(null, callback()->selectOwnOrder([], OWN_PROJECT), 'an empty list must not match');
});

$t->run('an order reported for another project is never selected', function ($t) {
    $orders = [apiOrder(['merchantProjectId' => OTHER_PROJECT])];
    $t->assertSame(null, callback()->selectOwnOrder($orders, OWN_PROJECT),
        'an order belonging to a different project must not match');
    $orders = [apiOrder(['merchantProjectId' => null])];
    $t->assertSame(null, callback()->selectOwnOrder($orders, OWN_PROJECT),
        'an order with no project must not match');
});

$t->run('orderId must match exactly, not by substring', function ($t) {
    // The list endpoint searches by substring, so near misses come back too.
    foreach (['42-a1b2c3x', '142-a1b2c3', '42-A1B2C3', '42', ''] as $near) {
        $orders = [apiOrder(['orderId' => $near])];
        $t->assertSame(null, callback()->selectOwnOrder($orders, OWN_PROJECT),
            "orderId '{$near}' must not match '42-a1b2c3'");
    }
});

$t->run('the API state is used, not the state in the callback', function ($t) {
    // Status 3 (PAID) in the callback, while this project's order is NEW.
    $order = callback(['status' => '3'])->selectOwnOrder([apiOrder(['status' => 'NEW'])], OWN_PROJECT);
    $t->assertSame('NEW', $order['status'] ?? null, 'the order state must come from the API');
});

$t->run('several orders with one orderId are narrowed by the payment', function ($t) {
    $orders = [
        apiOrder(['id' => 'first', 'payCurrencyCode' => 'ETH', 'payAmount' => 0.04, 'status' => 'EXPIRED']),
        apiOrder(['id' => 'second', 'status' => 'PAID']),
    ];
    $order = callback()->selectOwnOrder($orders, OWN_PROJECT);
    $t->assertSame('second', $order['id'] ?? null, 'the order paid in the callback currency and amount must be chosen');
});

$t->run('an ambiguous match selects nothing', function ($t) {
    $orders = [apiOrder(['id' => 'first']), apiOrder(['id' => 'second'])];
    $t->assertSame(null, callback()->selectOwnOrder($orders, OWN_PROJECT),
        'two indistinguishable orders must not be guessed between');
});

$t->run('malformed list entries are ignored', function ($t) {
    $orders = ['junk', null, 42, ['orderId' => '42-a1b2c3'], apiOrder()];
    $order = callback()->selectOwnOrder($orders, OWN_PROJECT);
    $t->assertSame('c0ffee00-0000-4000-8000-000000000042', $order['id'] ?? null, 'only well-formed own-project orders count');
});

$t->run('the client looks orders up in its own project', function ($t) use ($clientSource) {
    $t->assertTrue(strpos($clientSource, 'function findOrdersByOrderId(') !== false,
        'findOrdersByOrderId() must exist on the merchant client');
    $t->assertTrue(strpos($clientSource, "'/merchants/orders'") !== false,
        'the lookup must use GET /merchants/orders');
    $t->assertTrue(strpos($clientSource, "'merchantProjectId' => \$this->project_id") !== false,
        'the lookup must be scoped to the configured project');
});

$t->run('the form-encoded branch acts on the looked-up order', function ($t) use ($callbackSource) {
    $branch = legacyBranch($callbackSource);
    $t->assertTrue($branch !== '', 'the form-encoded branch must be locatable');
    $t->assertTrue(strpos($branch, 'findOrdersByOrderId(') !== false,
        'the form-encoded branch must look the order up through the API');
    $t->assertTrue(strpos($branch, 'selectOwnOrder(') !== false,
        'the form-encoded branch must select the order from this project');
    foreach (['getStatus()', 'getReceiveAmount()', 'getReceiveCurrency()'] as $field) {
        $t->assertTrue(strpos($branch, $field) === false,
            "the form-encoded branch must not take {$field} from the callback");
    }
});

/** The cancellation case of the status switch. */
function cancellationCase(string $source): string
{
    $start = strpos($source, 'case OrderStatus::FAILED:');
    $end = $start === false ? false : strpos($source, 'default:', $start);
    return ($start === false || $end === false) ? '' : substr($source, $start, $end - $start);
}

$t->run('a cancellation only closes an unpaid invoice of this gateway', function ($t) use ($callbackSource) {
    $case = cancellationCase($callbackSource);
    $t->assertTrue($case !== '', 'the cancellation case must be locatable');
    $update = strpos($case, "update_query('tblinvoices'");
    $t->assertTrue($update !== false, 'a cancellation must still close the invoice');
    $before = $update === false ? '' : substr($case, 0, $update);
    $t->assertTrue(strpos($before, 'checkCbInvoiceID(') !== false,
        'the invoice must be checked before it is closed');
    $t->assertTrue(strpos($before, "'Unpaid'") !== false,
        'only an Unpaid invoice may be closed');
    $t->assertTrue(strpos($before, 'paymentmethod') !== false,
        'only an invoice raised for this gateway may be closed');
});

exit($t->summary());
