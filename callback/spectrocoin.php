<?php
declare(strict_types=1);

include '../../../init.php';
include '../../../includes/functions.php';
include '../../../includes/gatewayfunctions.php';
include '../../../includes/invoicefunctions.php';

use GuzzleHttp\Exception\RequestException;
use SpectroCoin\SCMerchantClient\SCMerchantClient;
use SpectroCoin\SCMerchantClient\Enum\OrderStatus;
use SpectroCoin\SCMerchantClient\Http\OldOrderCallback;

require __DIR__ . '/../spectrocoin/vendor/autoload.php';

if (!defined("WHMCS")) {
    die('Access denied.');
}

$gatewayModuleName = basename(__FILE__, '.php');
$GATEWAY = getGatewayVariables($gatewayModuleName);
if (!$GATEWAY["type"]) {
    logAndExit('SpectroCoin module not activated', 500);
}

/**
 * Centralized error logger + HTTP exit
 */
function logAndExit(string $message, int $httpCode): void
{
    global $gatewayModuleName;
    logTransaction($gatewayModuleName, $message, 'Error');
    http_response_code($httpCode);
    exit($message);
}

// Only allow POST callbacks
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    logAndExit('Invalid request method.', 405);
}

try {
    $rawStatus      = null;
    $invoiceId      = null;
    $orderRequestId = null;

    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($contentType, 'application/json') !== false) {
        // --- New JSON callback ---
        $body = file_get_contents('php://input') ?: '';
        if ($body === '') {
            logAndExit('Empty JSON callback payload', 400);
        }
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data) || empty($data['id']) || empty($data['merchantApiId'])) {
            logAndExit('Invalid JSON callback payload', 400);
        }

        // Fetch latest status from SpectroCoin API
        $scClient  = new SCMerchantClient(
            $GATEWAY['projectId'],
            $GATEWAY['clientId'],
            $GATEWAY['clientSecret']
        );
        $orderData = $scClient->getOrderById($data['id']);
        if (!is_array($orderData) || empty($orderData['orderId']) || !isset($orderData['status'])) {
            throw new \InvalidArgumentException('Malformed order data from SpectroCoin API');
        }

        $invoiceId      = (int) explode('-', $orderData['orderId'], 2)[0];
        $rawStatus      = $orderData['status'];
        $orderRequestId = $orderData['merchantPreOrderId'] ?? $data['id'];
        // MerchantOrderDTO reports the settlement side as
        // receiveAmount / receiveCurrencyCode.
        $receiveAmount   = $orderData['receiveAmount'] ?? null;
        $receiveCurrency = $orderData['receiveCurrencyCode'] ?? null;

    } else {
        // --- Legacy form-encoded callback ---
        $expected = [
            'userId','merchantApiId','merchantId','apiId','orderId','payCurrency',
            'payAmount','receiveCurrency','receiveAmount','receivedAmount',
            'description','orderRequestId','status','sign'
        ];
        $cb = [];
        foreach ($expected as $key) {
            if (isset($_POST[$key])) {
                $cb[$key] = $_POST[$key];
            }
        }
        if (empty($cb)) {
            logAndExit('No data received in callback', 400);
        }

        $oldCb          = new OldOrderCallback($cb);

        // Like the JSON callback, this is a notification: the order is read
        // back from this project and acted on as the API reports it.
        $scClient = new SCMerchantClient(
            $GATEWAY['projectId'],
            $GATEWAY['clientId'],
            $GATEWAY['clientSecret']
        );
        $orders = $scClient->findOrdersByOrderId($oldCb->getOrderId());
        if (!is_array($orders)) {
            logAndExit('Order lookup failed: ' . $orders->getMessage(), 500);
        }
        $orderData = $oldCb->selectOwnOrder($orders, (string) $GATEWAY['projectId']);
        if ($orderData === null || !isset($orderData['status'])) {
            logAndExit('Order not found in this project', 400);
        }

        $invoiceId      = (int) explode('-', $orderData['orderId'], 2)[0];
        $rawStatus      = $orderData['status'];
        $orderRequestId = $oldCb->getOrderRequestId();
        $receiveAmount   = $orderData['receiveAmount'] ?? null;
        $receiveCurrency = $orderData['receiveCurrencyCode'] ?? null;
    }

    // Normalize into your enum
    $statusEnum = OrderStatus::normalize($rawStatus);

    if ($statusEnum->isInformational()) {
        logTransaction(
            $gatewayModuleName,
            "Invoice {$invoiceId} reported {$statusEnum->value}; no status change applied.",
            'Status Update'
        );
        http_response_code(200);
        echo '*ok*';
        exit;
    }

    switch ($statusEnum) {
        case OrderStatus::NEW:
        case OrderStatus::PENDING:
            logTransaction(
                $gatewayModuleName,
                "Invoice {$invoiceId} status is {$statusEnum->value}.",
                'Status Update'
            );
            break;

        case OrderStatus::PAID:
            $invoiceId = checkCbInvoiceID($invoiceId, $GATEWAY["name"]);
            $transId   = 'SC' . $orderRequestId;
            checkCbTransID($transId);

            $res    = select_query('tblinvoices', 'total', ['id' => $invoiceId]);
            $invoiceRow = mysql_fetch_array($res);
            $amount = (float)$invoiceRow['total'];

            // The order was created with receiveAmount / receiveCurrencyCode taken
            // from the invoice total, so they must still match. A missing field
            // means an unexpected payload shape rather than a mismatch, so it is
            // logged and the comparison is skipped.
            if ($receiveCurrency === null || $receiveAmount === null) {
                logTransaction(
                    $gatewayModuleName,
                    "No settlement amount to compare for invoice {$invoiceId}.",
                    'Status Update'
                );
            } else {
                $currencyRes = full_query(
                    "SELECT tblcurrencies.code FROM tblinvoices
                     JOIN tblclients ON tblinvoices.userid = tblclients.id
                     JOIN tblcurrencies ON tblclients.currency = tblcurrencies.id
                     WHERE tblinvoices.id = " . (int) $invoiceId
                );
                $currencyRow  = mysql_fetch_assoc($currencyRes);
                $invoiceCurrency = $currencyRow['code'] ?? null;

                if ($invoiceCurrency !== null
                    && strtoupper((string) $receiveCurrency) !== strtoupper((string) $invoiceCurrency)) {
                    logAndExit('Currency does not match the invoice.', 400);
                }
                // Reported for now rather than rejected: it is not yet confirmed
                // whether the settled amount is gross or net of fees, and
                // rejecting a legitimate settlement would leave the invoice
                // unpaid. Promote to a rejection once confirmed.
                if ((float) $receiveAmount + 0.00000001 < $amount) {
                    logTransaction(
                        $gatewayModuleName,
                        "Amount {$receiveAmount} does not cover invoice {$invoiceId} total {$amount}.",
                        'Status Update'
                    );
                }
            }

            addInvoicePayment(
                $invoiceId,
                $transId,
                $amount,
                0.0,
                $gatewayModuleName
            );
            logTransaction(
                $gatewayModuleName,
                "Payment successful for Invoice {$invoiceId}, TransID {$transId}, Amount {$amount}",
                'Payment Success'
            );
            break;

        case OrderStatus::FAILED:
        case OrderStatus::CANCELLED:
        case OrderStatus::REJECTED:
        case OrderStatus::INVALID_PAYMENT:
        case OrderStatus::EXPIRED:
            $invoiceId = checkCbInvoiceID($invoiceId, $GATEWAY["name"]);
            $res = select_query('tblinvoices', 'status,paymentmethod', ['id' => $invoiceId]);
            $invoiceRow = mysql_fetch_array($res);

            // One payment attempt ending does not settle the invoice: it may
            // have been paid since, by a later attempt or another gateway, so
            // only an invoice still Unpaid and raised for this gateway is closed.
            if (($invoiceRow['status'] ?? null) !== 'Unpaid'
                || ($invoiceRow['paymentmethod'] ?? null) !== $gatewayModuleName) {
                logTransaction(
                    $gatewayModuleName,
                    "Invoice {$invoiceId} reported {$statusEnum->value}; left unchanged.",
                    'Status Update'
                );
                break;
            }

            logTransaction(
                $gatewayModuleName,
                "Invoice {$invoiceId} status is {$statusEnum->value}.",
                'Status Update'
            );
            update_query('tblinvoices', ['status' => 'Cancelled'], ['id' => $invoiceId]);
            break;

        default:
            // Should never happen because normalize() throws on unknown
            logAndExit("Unhandled status: {$statusEnum->value}", 500);
    }

    http_response_code(200);
    echo '*ok*';
    exit;

} catch (\JsonException | \InvalidArgumentException $e) {
    // Known issues (parsing, unknown status, malformed data)
    logAndExit('Error processing callback: ' . $e->getMessage(), 400);

} catch (\Throwable $e) {
    // Catch everything else (autoload failures, fatal errors, etc)
    logAndExit('SpectroCoin Callback Exception: ' . $e->getMessage(), 500);
}
