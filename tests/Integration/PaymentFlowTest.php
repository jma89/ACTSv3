<?php

declare(strict_types=1);

namespace Acts\Tests\Integration;

use Acts\Application\RegistrationService;
use Acts\Payment\FlowType;
use Acts\Payment\InitiationResult;
use Acts\Payment\PaymentGateway;
use Acts\Payment\PaymentIntent;
use Acts\Payment\PaymentResult;
use Acts\Payment\RefundResult;
use Acts\Payment\ServerRequest;
use Acts\Persistence\EventRepository;
use Acts\Persistence\InvoiceRepository;
use Acts\Persistence\OccurrenceRepository;
use Acts\Persistence\ProfileRepository;
use Acts\Persistence\SystemPropertyRepository;
use Acts\Tests\Integration\Support\FakePaymentGateway;
use Acts\Tests\Integration\Support\SchemaLoader;
use Acts\Web\PaymentFlowController;
use Acts\Web\WebhookStatus;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for the payment HTTP layer (Acts\Web):
 * - SystemPropertyRepository round-trip (the negotiation keys);
 * - startPayment(): flow negotiation via system_properties + our tracking
 *   reference embedded in the processor's continue/cancel URLs;
 * - misconfiguration guards (missing/mismatched gateway, unsupported flow,
 *   ServerPost preference failing loudly before anything moves);
 * - handleWebhook(): the settle channel - approved results map invoice
 *   number -> registration and settle through the standard idempotent core;
 *   declines/ignores record nothing;
 * - handleReturn(): the stateless return page reads CURRENT state (never
 *   processor params - recorded 2026-12-10: the redirect return URL carries
 *   none).
 *
 * FakePaymentGateway stands in for the processor (no network, no money); the
 * gateway contract itself is unit-tested in tests/Payment and live-verified
 * by the probes. Provisions its own fresh acts_v3 database; fixture names
 * carry a PF- prefix to stay unique.
 */
final class PaymentFlowTest extends TestCase
{
    private const DSN = 'mysql:host=127.0.0.1;port=3306;charset=utf8mb4';

    private static ?PDO $pdo = null;

    public static function setUpBeforeClass(): void
    {
        try {
            self::$pdo = new PDO(self::DSN, 'root', '', [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (\PDOException) {
            self::$pdo = null; // every test will skip
        }

        if (self::$pdo !== null) {
            SchemaLoader::provision(self::$pdo, __DIR__ . '/../../db/schema.sql');
        }
    }

    protected function requireDb(): void
    {
        if (self::$pdo === null) {
            $this->markTestSkipped(
                'MariaDB not reachable at 127.0.0.1:3306 - expected inside the sandbox; '
                . 'on the host start mariadb-host-start.bat first',
            );
        }
    }

    /* ------------------------------------------------------- fixtures */

    private static function cents($v): int
    {
        return (int) round(((float) $v) * 100);
    }

    /**
     * Event + occurrence + profile + registration with an open invoice, wired
     * into a PaymentFlowController over a FakePaymentGateway.
     *
     * @return array{0: PaymentFlowController, 1: RegistrationService, 2: PaymentGateway, 3: int, 4: int, 5: SystemPropertyRepository}
     */
    private function flow(string $tag, int $priceCents = 50_000, int $depositCents = 10_000, ?PaymentGateway $gatewayOverride = null): array
    {
        $e  = (new EventRepository(self::$pdo))->create("PF Event {$tag}", $depositCents);
        $o  = (new OccurrenceRepository(self::$pdo))->create($e, "PF Week {$tag}", $priceCents, 4, '2027-06-01', '2027-06-07');
        $p  = (new ProfileRepository(self::$pdo))->create('Pf', $tag);
        $gw = $gatewayOverride ?? new FakePaymentGateway();
        $svc = new RegistrationService(self::$pdo, $gw);
        $r   = $svc->register($p, $o);

        $invoices = new InvoiceRepository(self::$pdo);
        $invoiceId = $invoices->openInvoiceIdFor($r);
        $this->assertNotNull($invoiceId, 'register() issues the invoice (docs section 4 item 11)');

        // Isolation (host-caught at 1c7601e): system_properties is GLOBAL
        // configuration and the class shares one provisioned database - every
        // fixture starts clean so no test sees a previous test's keys.
        self::$pdo->exec('DELETE FROM system_properties');
        $props = new SystemPropertyRepository(self::$pdo);
        $ctrl  = new PaymentFlowController($svc, $gw, $props, $invoices);

        return [$ctrl, $svc, $gw, $r, (int) $invoiceId, $props];
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, array $params = []): array
    {
        $st = self::$pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }

    /** Ledger entries of one registration, in posting order: [type, cents]. */
    private function ledgerFor(int $registrationId): array
    {
        return array_map(
            static fn (array $row): array => ['type' => $row['entry_type'], 'cents' => self::cents($row['amount'])],
            $this->rows('SELECT entry_type, amount FROM ledger_entries WHERE registration_id = ? ORDER BY id', [$registrationId]),
        );
    }

    /* --------------------------------------------------------- tests */

    public function test01_SystemPropertyRoundTrip(): void
    {
        $this->requireDb();
        self::$pdo->exec('DELETE FROM system_properties'); // order-independence (see flow())
        $props = new SystemPropertyRepository(self::$pdo);

        $this->assertNull($props->get('payment_gateway'), 'absent key reads as null');

        $props->set('payment_gateway', 'authorize_net');
        $this->assertSame('authorize_net', $props->get('payment_gateway'));

        $props->set('payment_gateway', 'fake_gateway');
        $this->assertSame('fake_gateway', $props->get('payment_gateway'), 'set() upserts on the unique key');

        $props->set('payment_flow', null);
        $this->assertNull($props->get('payment_flow'), 'NULL values read back as null (no preference)');

        $c = (int) $this->rows("SELECT COUNT(*) AS c FROM system_properties WHERE prop_key = 'payment_gateway'")[0]['c'];
        $this->assertSame(1, $c, 'one row per key');
    }

    public function test02_StartPaymentNegotiatesAndEmbedsTrackingRefs(): void
    {
        $this->requireDb();
        [$ctrl, $svc, $gw, $r, $invoiceId, $props] = $this->flow('Alpha');
        $props->set('payment_gateway', 'fake_gateway'); // no payment_flow -> the gateway's primary

        $init = $ctrl->startPayment($r, 'https://camp.test/return', 'https://camp.test/cancel');

        $this->assertSame(FlowType::Redirect, $init->flow);
        $this->assertSame('https://fake.gateway.test/pay', $init->target);
        $this->assertSame(['token' => 'FAKE-TOKEN'], $init->fields);

        $this->assertCount(1, $gw->calls);
        $intent = $gw->calls[0]['intent'];
        $this->assertInstanceOf(PaymentIntent::class, $intent);
        $this->assertSame(50_000, $intent->amountCents);
        $this->assertSame(
            "https://camp.test/return?inv={$invoiceId}",
            $intent->returnUrl,
            'our own tracking reference is embedded in the continue URL',
        );
        $this->assertSame(
            "https://camp.test/cancel?inv={$invoiceId}&cancelled=1",
            $intent->cancelUrl,
            'the cancel URL carries the marker too',
        );
    }

    public function test03_StartPaymentGuardsMisconfiguration(): void
    {
        $this->requireDb();

        // No gateway configured in system_properties at all.
        [$ctrl, $svc, $gw, $r] = $this->flow('Beta');
        $thrown = '';
        try {
            $ctrl->startPayment($r, 'https://camp.test/return');
        } catch (\RuntimeException $e) {
            $thrown = $e->getMessage();
        }
        $this->assertStringContainsString('no payment gateway configured', $thrown);
        $this->assertCount(0, $gw->calls);

        // Configured name != the wired gateway (composition mismatch).
        [$ctrl2, $svc2, $gw2, $r2, , $props2] = $this->flow('Beta2');
        $props2->set('payment_gateway', 'authorize_net');
        $thrown = '';
        try {
            $ctrl2->startPayment($r2, 'https://camp.test/return');
        } catch (\RuntimeException $e) {
            $thrown = $e->getMessage();
        }
        $this->assertStringContainsString('composition mismatch', $thrown);
        $this->assertCount(0, $gw2->calls);

        // A preference the wired gateway does not support.
        [$ctrl3, $svc3, $gw3, $r3, , $props3] = $this->flow('Beta3');
        $props3->set('payment_gateway', 'fake_gateway');
        $props3->set('payment_flow', 'server_post');
        $thrown = '';
        try {
            $ctrl3->startPayment($r3, 'https://camp.test/return');
        } catch (\RuntimeException $e) {
            $thrown = $e->getMessage();
        }
        $this->assertStringContainsString('not supported', $thrown);
        $this->assertCount(0, $gw3->calls);

        // A gateway that DOES support ServerPost: negotiation succeeds, but
        // the end-to-end initiate path is Redirect-only -> loud, before the
        // processor is touched.
        $bothFlows = new class implements PaymentGateway {
            public function name(): string
            {
                return 'fake_gateway';
            }
            public function supportedFlows(): array
            {
                return [FlowType::Redirect, FlowType::ServerPost];
            }
            public function initiate(PaymentIntent $intent, FlowType $flow): InitiationResult
            {
                throw new \LogicException('must not be reached');
            }
            public function handleResponse(ServerRequest $req): PaymentResult
            {
                throw new \LogicException('must not be reached');
            }
            public function handleWebhook(ServerRequest $req): ?PaymentResult
            {
                throw new \LogicException('must not be reached');
            }
            public function refund(string $gatewayTxId, string $amount): RefundResult
            {
                throw new \LogicException('must not be reached');
            }
        };
        [$ctrl4, $svc4, , $r4, , $props4] = $this->flow('Beta4', gatewayOverride: $bothFlows);
        $props4->set('payment_gateway', 'fake_gateway');
        $props4->set('payment_flow', 'server_post');
        $thrown = '';
        try {
            $ctrl4->startPayment($r4, 'https://camp.test/return');
        } catch (\RuntimeException $e) {
            $thrown = $e->getMessage();
        }
        $this->assertStringContainsString('not implemented end-to-end', $thrown);
    }

    public function test04_WebhookSettlesViaInvoiceMappingAndIsIdempotent(): void
    {
        $this->requireDb();
        [$ctrl, $svc, $gw, $r, $invoiceId, $props] = $this->flow('Gamma');
        $props->set('payment_gateway', 'fake_gateway');

        // What the real gateway returns for a verified approved notification:
        // the recorded details shape carries order.invoiceNumber.
        $gw->webhookResult = new PaymentResult(true, 'PF-TX-1', 50_000, '1111', 'Approval', (string) $invoiceId);

        $outcome = $ctrl->handleWebhook(new ServerRequest());

        $this->assertSame(WebhookStatus::Settled, $outcome->status);
        $this->assertSame(200, $outcome->httpStatus());

        $pay = $this->rows('SELECT * FROM payments WHERE gateway_tx_id = ?', ['PF-TX-1'])[0];
        $this->assertSame('fake_gateway', $pay['gateway_name']);
        $this->assertSame(50_000, self::cents($pay['amount']));
        $this->assertSame('1111', $pay['card_last4'], 'last4 stored as returned by the gateway');

        $inv = $this->rows('SELECT status FROM invoices WHERE id = ?', [$invoiceId])[0];
        $this->assertSame('paid', $inv['status']);
        $reg = $this->rows('SELECT status FROM registrations WHERE id = ?', [$r])[0];
        $this->assertSame('fully_paid', $reg['status']);
        $this->assertSame(
            [['type' => 'cash', 'cents' => 50_000], ['type' => 'receivable', 'cents' => -50_000]],
            $this->ledgerFor($r),
            'the docs section 7 pair - zero-sum preserved',
        );

        // Redelivery of the same notification: the gateway tx id makes it a
        // no-op (docs section 3: return URL and webhook may both arrive).
        $outcome2 = $ctrl->handleWebhook(new ServerRequest());
        $this->assertSame(WebhookStatus::Settled, $outcome2->status);
        $this->assertSame(1, (int) $this->rows('SELECT COUNT(*) AS c FROM payments WHERE gateway_tx_id = ?', ['PF-TX-1'])[0]['c']);
        $this->assertCount(2, $this->ledgerFor($r), 'one balanced pair only');
    }

    public function test05_WebhookDeclinedRecordsNothing(): void
    {
        $this->requireDb();
        [$ctrl, $svc, $gw, $r, , $props] = $this->flow('Delta');
        $props->set('payment_gateway', 'fake_gateway');
        $gw->webhookResult = new PaymentResult(false, 'PF-TX-2', 0, null, 'webhook net.authorize.payment.authcapture.created: responseCode 3');

        $outcome = $ctrl->handleWebhook(new ServerRequest());

        $this->assertSame(WebhookStatus::Declined, $outcome->status);
        $this->assertSame(200, $outcome->httpStatus(), 'ACKed - a decline will not change on retry');
        $this->assertStringContainsString('responseCode 3', $outcome->reason);
        // Scoped to THIS registration's invoice (host-caught at 1c7601e: a
        // gateway_name-scoped count also sees test04's settlement - the class
        // shares one database).
        $this->assertSame(
            0,
            (int) $this->rows('SELECT COUNT(*) AS c FROM payments WHERE invoice_id IN (SELECT id FROM invoices WHERE registration_id = ?)', [$r])[0]['c'],
        );
        $this->assertCount(0, $this->ledgerFor($r));
    }

    public function test06_WebhookIgnoredWhenNotApplicableOrUnmappable(): void
    {
        $this->requireDb();
        [$ctrl, $svc, $gw, $r, , $props] = $this->flow('Epsilon');
        $props->set('payment_gateway', 'fake_gateway');

        // Not applicable / unverifiable (the gateway's null per the contract).
        $gw->webhookResult = null;
        $outcome = $ctrl->handleWebhook(new ServerRequest());
        $this->assertSame(WebhookStatus::Ignored, $outcome->status);
        $this->assertSame(200, $outcome->httpStatus());

        // Approved, but no invoice reference to map.
        $gw->webhookResult = new PaymentResult(true, 'PF-TX-3', 50_000);
        $outcome = $ctrl->handleWebhook(new ServerRequest());
        $this->assertSame(WebhookStatus::Ignored, $outcome->status);
        $this->assertStringContainsString('no invoice reference', $outcome->reason);

        // Approved with an unknown invoice number.
        $gw->webhookResult = new PaymentResult(true, 'PF-TX-4', 50_000, '1111', 'Approval', '999999');
        $outcome = $ctrl->handleWebhook(new ServerRequest());
        $this->assertSame(WebhookStatus::Ignored, $outcome->status);
        $this->assertStringContainsString('not found', $outcome->reason);

        // Scoped to THIS registration's invoice (see test05's note).
        $this->assertSame(
            0,
            (int) $this->rows('SELECT COUNT(*) AS c FROM payments WHERE invoice_id IN (SELECT id FROM invoices WHERE registration_id = ?)', [$r])[0]['c'],
        );
        $this->assertCount(0, $this->ledgerFor($r));
    }

    public function test07_ReturnPageShowsCurrentState(): void
    {
        $this->requireDb();
        [$ctrl, $svc, $gw, $r, $invoiceId] = $this->flow('Zeta');

        // Before settlement: "confirming" is the honest state (settlement is
        // out-of-band via the webhook - the return URL carries no data).
        $page = $ctrl->handleReturn(new ServerRequest(query: ['inv' => (string) $invoiceId]));
        $this->assertSame('confirming', $page['state']);
        $this->assertSame(50_000, $page['amountDueCents']);
        $this->assertSame(0, $page['amountPaidCents']);
        $this->assertSame('unpaid', $page['registrationStatus']);
        $this->assertStringContainsString('Zeta', $page['occurrenceName']);
        $this->assertSame('Pf Zeta', $page['customerName']);

        // The cancel marker we embed on the cancel URL.
        $page = $ctrl->handleReturn(new ServerRequest(query: ['inv' => (string) $invoiceId, 'cancelled' => '1']));
        $this->assertSame('cancelled', $page['state']);

        // After a verified settlement the SAME page reads fully_paid - it
        // reflects CURRENT state, never processor params.
        $svc->settleGatewayPayment($r, new PaymentResult(true, 'PF-TX-5', 50_000));
        $page = $ctrl->handleReturn(new ServerRequest(query: ['inv' => (string) $invoiceId]));
        $this->assertSame('paid', $page['state']);
        $this->assertSame('fully_paid', $page['registrationStatus']);
        $this->assertSame(50_000, $page['amountPaidCents']);

        // Garbage in -> "unknown", never an error page.
        $this->assertSame('unknown', $ctrl->handleReturn(new ServerRequest(query: ['inv' => '999999']))['state']);
        $this->assertSame('unknown', $ctrl->handleReturn(new ServerRequest())['state']);
        $this->assertSame('unknown', $ctrl->handleReturn(new ServerRequest(query: ['inv' => 'abc']))['state']);
    }
}
