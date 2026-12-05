<?php

declare(strict_types=1);

namespace Acts\Tests\Payment;

use Acts\Payment\AuthorizeNetGateway;
use Acts\Payment\FlowType;
use Acts\Payment\PaymentIntent;
use Acts\Payment\ServerRequest;
use Acts\Tests\Payment\Support\FakeAuthorizeNetApi;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for AuthorizeNetGateway (Accept Hosted, Redirect flow) - all
 * offline via the injected transport seam and recorded fixtures.
 *
 * Recorded fixture provenance:
 * - Response envelope shapes: Authorize.net API docs (getHostedPaymentPage /
 *   getTransactionDetails JSON examples).
 * - transHashSHA2 algorithm + message format "^login^transId^amount^":
 *   Authorize.net "Transaction hash upgrade guide" (HMAC-SHA512 over the
 *   message keyed by the hex Signature Key, uppercase hex output).
 * - Hash values below were computed with an INDEPENDENT implementation
 *   (Python hmac/hashlib) at fixture-recording time; the RFC 4231 vector
 *   additionally pins PHP's hash_hmac path itself.
 */
final class AuthorizeNetGatewayTest extends TestCase
{
    /** Even-length hex Signature Key used by the recorded vectors. */
    private const SIG_KEY = '00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';

    /** HMAC-SHA512 of "^ANet123^20987654321^9.99^" (the upgrade guide's example message) under SIG_KEY. */
    private const VENDOR_FORMAT_HASH = '979854A69629480FA518ECF10D6CECF88736BB18E3DC02B869F3C7408921CF69002DA468889AC581D3BCBDDE107E719A5C6B0FD1A9011D2AC538BBD1C53EF4EA';

    /** HMAC-SHA512 of "^acts_sandbox_login^8392017465^400.00^" under SIG_KEY. */
    private const TX_400_HASH = '951351BFCA973DAAC2AFFE5BA223448BF759A80DC8A64E446045401440371EF9209F21C49FF477E3A7D48F37C938B46859D2660A9AF7C335C858BD2998006C7A';

    /** RFC 4231 test case 2 (HMAC-SHA-512, key = 0x0b x 20, data = "Hi There"). */
    private const RFC4231_TC2 = '87aa7cdea5ef619d4ff0b4241a1d6cb02379f4e2ce4ec2787ad0b30545e17cdedaa833b7d6b8a702038b274eaea3f4e4be9d914eeb61f1702e696c203a126854';

    private const LOGIN = 'acts_sandbox_login';

    /** Recorded getHostedPaymentPage response - FLAT shape, exactly as the
     *  live API returns it (verified 2026-12-04), BOM aside. */
    private const TOKEN_RESPONSE = [
        'messages' => ['resultCode' => 'Ok', 'message' => [['code' => 'I00001', 'text' => 'Successful.']]],
        'token' => 'RECORDED-FORM-TOKEN',
    ];

    /** @return array{0: AuthorizeNetGateway, 1: FakeAuthorizeNetApi} */
    private function gateway(array $apiResponses, string $login = self::LOGIN, bool $sandbox = true): array
    {
        $fake = new FakeAuthorizeNetApi($apiResponses);
        $gateway = new AuthorizeNetGateway($login, 'recorded-txn-key', self::SIG_KEY, $sandbox, $fake->handler());
        return [$gateway, $fake];
    }

    private function intent(): PaymentIntent
    {
        return new PaymentIntent(
            amountCents: 123_45,
            orderDescription: 'Camp Week 1 - Alice Anderson',
            invoiceNumber: 'INV-9',
            returnUrl: 'https://camp.example/pay/return',
            cancelUrl: 'https://camp.example/pay/cancel',
            customer: ['firstName' => 'Alice', 'lastName' => 'Anderson', 'email' => 'alice@example.com'],
        );
    }

    /* ------------------------------------------------------ contract */

    public function testNameAndSupportedFlows(): void
    {
        [$gateway] = $this->gateway([]);

        $this->assertSame('authorize_net', $gateway->name());
        $this->assertSame([FlowType::Redirect], $gateway->supportedFlows(), 'Accept Hosted first; SIM/ServerPost is a follow-up');
    }

    /* ------------------------------------------------------ initiate */

    public function testInitiateBuildsHostedPaymentPageRequestAndReturnsFormTarget(): void
    {
        [$gateway, $fake] = $this->gateway([self::TOKEN_RESPONSE]);

        $result = $gateway->initiate($this->intent(), FlowType::Redirect);

        $this->assertSame(FlowType::Redirect, $result->flow);
        $this->assertSame('https://test.authorize.net/payment/payment', $result->target);
        $this->assertSame(['token' => 'RECORDED-FORM-TOKEN'], $result->fields);

        // The API call: sandbox endpoint, full documented request shape.
        $this->assertCount(1, $fake->calls);
        $call = $fake->calls[0];
        $this->assertSame('https://apitest.authorize.net/xml/v1/request.api', $call['endpoint']);
        $req = $call['request'];

        // The API demands a single root property (live-verified requirement).
        $this->assertSame(['getHostedPaymentPageRequest'], array_keys($req));
        $root = $req['getHostedPaymentPageRequest'];

        $this->assertSame(self::LOGIN, $root['merchantAuthentication']['name']);
        $this->assertSame('recorded-txn-key', $root['merchantAuthentication']['transactionKey']);
        $this->assertSame('authCaptureTransaction', $root['transactionRequest']['transactionType']);
        $this->assertSame('123.45', $root['transactionRequest']['amount'], 'cents -> 2-decimal dollars at the gateway boundary');
        $this->assertSame('INV-9', $root['transactionRequest']['order']['invoiceNumber']);
        $this->assertSame('Alice', $root['transactionRequest']['billTo']['firstName']);
        $this->assertSame('alice@example.com', $root['transactionRequest']['customer']['email']);

        $settings = $root['hostedPaymentSettings']['setting'];
        $return = null;
        foreach ($settings as $s) {
            if ($s['settingName'] === 'hostedPaymentReturnOptions') {
                $return = json_decode($s['settingValue'], true);
            }
        }
        $this->assertNotNull($return, 'return options setting present');
        $this->assertSame('https://camp.example/pay/return', $return['url']);
        $this->assertFalse($return['showReceipt'], 'we render our own result page from the verified response');

        // Card data never enters our process: nothing card-shaped in the payload.
        $json = json_encode($req);
        foreach (['cardNumber', 'cardCode', 'bankAccount'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, (string) $json, "payload must not contain {$forbidden}");
        }
    }

    public function testInitiateToleratesBomPrefixedResponses(): void
    {
        // Authorize.net's JSON responses carry a UTF-8 BOM (live-verified).
        $fake = new FakeAuthorizeNetApi([]);
        $fake->queueRaw("\xEF\xBB\xBF" . json_encode(self::TOKEN_RESPONSE));
        $gateway = new AuthorizeNetGateway(self::LOGIN, 'recorded-txn-key', self::SIG_KEY, true, $fake->handler());

        $result = $gateway->initiate($this->intent(), FlowType::Redirect);

        $this->assertSame('RECORDED-FORM-TOKEN', $result->fields['token']);
    }

    public function testInitiateUsesProductionEndpointsWhenConfigured(): void
    {
        [$gateway, $fake] = $this->gateway([self::TOKEN_RESPONSE], sandbox: false);

        $result = $gateway->initiate($this->intent(), FlowType::Redirect);

        $this->assertSame('https://accept.authorize.net/payment/payment', $result->target);
        $this->assertSame('https://api.authorize.net/xml/v1/request.api', $fake->calls[0]['endpoint']);
    }

    public function testInitiateRejectsUnsupportedFlow(): void
    {
        [$gateway] = $this->gateway([]);

        $this->expectException(\InvalidArgumentException::class);
        $gateway->initiate($this->intent(), FlowType::ServerPost);
    }

    public function testInitiateRejectsNonPositiveAmount(): void
    {
        [$gateway] = $this->gateway([]);

        $this->expectException(\InvalidArgumentException::class);
        $gateway->initiate(new PaymentIntent(0, 'x', 'INV-0', 'https://camp.example/return'), FlowType::Redirect);
    }

    public function testInitiateThrowsWhenApiReportsError(): void
    {
        [$gateway] = $this->gateway([
            // Flat error shape, exactly as the live API returns it.
            ['messages' => ['resultCode' => 'Error', 'message' => [['code' => 'E00010', 'text' => 'Invalid API Login ID.']]]],
        ]);

        try {
            $gateway->initiate($this->intent(), FlowType::Redirect);
            $this->fail('expected the API error to be thrown');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Invalid API Login ID', $e->getMessage());
        }
    }

    /* ------------------------------------------- transHashSHA2 verify */

    public function testVerifyTransHashAcceptsRecordedVendorFormatFixture(): void
    {
        [$gateway] = $this->gateway([], login: 'ANet123');

        // The upgrade guide's exact example message: ^ANet123^20987654321^9.99^
        $this->assertTrue($gateway->verifyTransHash('20987654321', '9.99', self::VENDOR_FORMAT_HASH));
        // Authorize.net emits uppercase hex; comparison must be case-insensitive.
        $this->assertTrue($gateway->verifyTransHash('20987654321', '9.99', strtolower(self::VENDOR_FORMAT_HASH)));
    }

    public function testVerifyTransHashRejectsTamperedAmount(): void
    {
        [$gateway] = $this->gateway([]);

        $this->assertFalse(
            $gateway->verifyTransHash('8392017465', '400.01', self::TX_400_HASH),
            'a one-cent change to the amount must fail verification',
        );
    }

    public function testVerifyTransHashRejectsWrongKey(): void
    {
        $fake = new FakeAuthorizeNetApi([]);
        $gateway = new AuthorizeNetGateway(self::LOGIN, 'k', str_repeat('cd', 32), true, $fake->handler());

        $this->assertFalse($gateway->verifyTransHash('8392017465', '400.00', self::TX_400_HASH));
    }

    public function testHmacSha512PathMatchesRfc4231Vector(): void
    {
        // Independent anchor for the hash_hmac path verifyTransHash() relies on.
        $this->assertSame(
            self::RFC4231_TC2,
            hash_hmac('sha512', 'Hi There', hex2bin(str_repeat('0b', 20))),
        );
    }

    public function testVerifyTransHashRejectsOddLengthSignatureKey(): void
    {
        $fake = new FakeAuthorizeNetApi([]);
        $gateway = new AuthorizeNetGateway(self::LOGIN, 'k', 'abc', true, $fake->handler());

        $this->expectException(\InvalidArgumentException::class);
        $gateway->verifyTransHash('1', '9.99', 'X');
    }

    public function testVerifyTransHashRefusesWithoutSignatureKey(): void
    {
        $fake = new FakeAuthorizeNetApi([]);
        $gateway = new AuthorizeNetGateway(self::LOGIN, 'k', '', true, $fake->handler());

        $this->expectException(\RuntimeException::class);
        $gateway->verifyTransHash('1', '9.99', 'X');
    }

    /* ------------------------------------------------ handleResponse */

    public function testHandleResponseVerifiesAndMapsApprovedTransaction(): void
    {
        [$gateway, $fake] = $this->gateway([
            [
                'messages' => ['resultCode' => 'Ok'],
                'transaction' => [
                    'id' => '8392017465',
                    'amount' => '400.00',
                    'resultCode' => 'Ok',
                    'payment' => ['maskedPan' => 'XXXX-XXXX-XXXX-1111'],
                    'transHashSHA2' => self::TX_400_HASH,
                ],
            ],
        ]);

        $result = $gateway->handleResponse(new ServerRequest(query: ['transactionId' => '8392017465']));

        $this->assertTrue($result->approved);
        $this->assertSame('8392017465', $result->gatewayTxId);
        $this->assertSame(40_000, $result->amountCents);
        $this->assertSame('1111', $result->cardLast4, 'metadata only - masked PAN last4 as returned');

        // Verification path: the gateway fetched the transaction by id -
        // live-verified shape (merchantAuthentication + transId; the docs'
        // refTransactionId is rejected by the schema with E00003).
        $this->assertCount(1, $fake->calls);
        $gtd = $fake->calls[0]['request']['getTransactionDetailsRequest'];
        $this->assertSame(['merchantAuthentication', 'transId'], array_keys($gtd));
        $this->assertSame(self::LOGIN, $gtd['merchantAuthentication']['name']);
        $this->assertSame('8392017465', $gtd['transId']);
    }

    public function testHandleResponseMapsDeclinedTransaction(): void
    {
        [$gateway] = $this->gateway([
            [
                'messages' => ['resultCode' => 'Ok'],
                'transaction' => [
                    'id' => '8392017465',
                    'amount' => '400.00',
                    'resultCode' => 'declined',
                    'transHashSHA2' => self::TX_400_HASH, // hash covers login^id^amount, not the outcome
                ],
            ],
        ]);

        $result = $gateway->handleResponse(new ServerRequest(query: ['transactionId' => '8392017465']));

        $this->assertFalse($result->approved);
        $this->assertSame('8392017465', $result->gatewayTxId);
        $this->assertNull($result->cardLast4, 'no card metadata for a declined transaction');
    }

    public function testHandleResponseRejectsWhenHashDoesNotVerify(): void
    {
        // Response claims 400.01 but carries the hash of 400.00: never trusted.
        [$gateway] = $this->gateway([
            [
                'messages' => ['resultCode' => 'Ok'],
                'transaction' => [
                    'id' => '8392017465',
                    'amount' => '400.01',
                    'resultCode' => 'Ok',
                    'transHashSHA2' => self::TX_400_HASH,
                ],
            ],
        ]);

        $result = $gateway->handleResponse(new ServerRequest(query: ['transactionId' => '8392017465']));

        $this->assertFalse($result->approved, 'hash mismatch must yield a non-approved result');
        $this->assertStringContainsString('verification failed', $result->reason);
    }

    public function testHandleResponseApiErrorThrows(): void
    {
        // EXACTLY the response the live probe recorded for an unknown id
        // (2026-12-04): a structured API error, never a silent result.
        [$gateway] = $this->gateway([
            ['messages' => ['resultCode' => 'Error', 'message' => [['code' => 'E00040', 'text' => 'The record cannot be found.']]]],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('record cannot be found');
        $gateway->handleResponse(new ServerRequest(query: ['transactionId' => '999999999999']));
    }

    public function testHandleResponseWithoutTransactionIdIsRejected(): void
    {
        [$gateway, $fake] = $this->gateway([]);

        $result = $gateway->handleResponse(new ServerRequest());

        $this->assertFalse($result->approved);
        $this->assertStringContainsString('no transaction id', $result->reason);
        $this->assertCount(0, $fake->calls, 'nothing is fetched (or trusted) without a transaction id');
    }

    /* ------------------------------------------------- other methods */

    /* --------------------------------------------------------- refund */

    public function testRefundBuildsRefundTransactionRequest(): void
    {
        [$gateway, $fake] = $this->gateway([
            // Flat success fixture. The success-path shape is per the API docs
            // and awaits live verification with a real transaction (browser
            // round-trip) - the error path below IS live-verified by the probe.
            ['messages' => ['resultCode' => 'Ok'], 'transaction' => ['id' => '99887766', 'responseCode' => 1]],
        ]);

        $result = $gateway->refund('8392017465', '400.00');

        $this->assertTrue($result->success);
        $this->assertSame('99887766', $result->gatewayTxId, "the refund's own transaction id");

        $req = $fake->calls[0]['request'];
        $this->assertSame(['createTransactionRequest'], array_keys($req), 'single root property');
        $root = $req['createTransactionRequest'];
        $this->assertSame(self::LOGIN, $root['merchantAuthentication']['name']);
        $this->assertSame('refundTransaction', $root['transactionRequest']['transactionType']);
        // Live-verified XSD quirk (2026-12-04): amount must precede refTransId.
        $this->assertSame(['transactionType', 'amount', 'refTransId'], array_keys($root['transactionRequest']));
        $this->assertSame('8392017465', $root['transactionRequest']['refTransId']);
        $this->assertSame('400.00', $root['transactionRequest']['amount']);
    }

    public function testRefundApiErrorThrows(): void
    {
        // EXACTLY the response the live probe recorded for a nonexistent
        // original transaction (2026-12-04): a structured API error, never
        // a silent success.
        [$gateway] = $this->gateway([
            ['messages' => ['resultCode' => 'Error', 'message' => [['code' => 'E00027', 'text' => 'The transaction was unsuccessful.']]]],
        ]);

        try {
            $gateway->refund('999999999999', '1.00');
            $this->fail('expected the API error to be thrown');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('unsuccessful', $e->getMessage());
        }
    }

    public function testRefundRejectsInvalidInput(): void
    {
        [$gateway, $fake] = $this->gateway([]);

        foreach ([['', '400.00'], ['8392017465', '0.00'], ['8392017465', '-5.00'], ['8392017465', 'abc'], ['8392017465', '10']] as [$txId, $amount]) {
            try {
                $gateway->refund($txId, $amount);
                $this->fail("expected InvalidArgumentException for tx='{$txId}' amount='{$amount}'");
            } catch (\InvalidArgumentException) {
                // expected
            }
        }
        $this->assertCount(0, $fake->calls, 'invalid input never reaches the API');
    }

    public function testHandleWebhookIsNotApplicable(): void
    {
        [$gateway] = $this->gateway([]);

        $this->assertNull($gateway->handleWebhook(new ServerRequest()));
    }
}