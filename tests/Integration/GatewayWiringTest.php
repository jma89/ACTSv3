<?php

declare(strict_types=1);

namespace Acts\Tests\Integration;

use Acts\Application\RegistrationService;
use Acts\Payment\FlowType;
use Acts\Payment\PaymentIntent;
use Acts\Payment\PaymentResult;
use Acts\Payment\RefundResult;
use Acts\Persistence\EventRepository;
use Acts\Persistence\OccurrenceRepository;
use Acts\Persistence\ProfileRepository;
use Acts\Tests\Integration\Support\FakePaymentGateway;
use Acts\Tests\Integration\Support\SchemaLoader;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for the gateway wiring inside RegistrationService:
 * - initiatePayment() builds the PaymentIntent from the registration's open
 *   invoice (remaining balance) and profile (names/email prefill only);
 * - settleGatewayPayment() records a VERIFIED gateway payment with the
 *   docs-section-3 idempotency (UNIQUE(gateway_name, gateway_tx_id)): the
 *   second arrival of the same gateway tx is a no-op;
 * - refundViaGateway() guards first (ownership + over-refund), then moves
 *   the money through the gateway, then records the signed refund row with
 *   the refund's OWN gateway tx id.
 *
 * A FakePaymentGateway stands in for a real processor (no network, no
 * money); the gateway contract itself is unit-tested in tests/Payment and
 * live-verified by the probes. Provisions its own fresh acts_v3 database;
 * fixture names carry a GW- prefix to stay unique.
 */
final class GatewayWiringTest extends TestCase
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
     * Event + occurrence + profile + registration with an open invoice.
     *
     * @return array{0: RegistrationService, 1: FakePaymentGateway, 2: int, 3: int} service, gateway, registrationId, invoiceId
     */
    private function registered(string $tag, int $priceCents = 50_000, int $depositCents = 10_000): array
    {
        $e   = (new EventRepository(self::$pdo))->create("GW Event {$tag}", $depositCents);
        $o   = (new OccurrenceRepository(self::$pdo))->create($e, "GW Week {$tag}", $priceCents, 4, '2027-06-01', '2027-06-07');
        $p   = (new ProfileRepository(self::$pdo))->create('Gw', $tag);
        $gw  = new FakePaymentGateway();
        $svc = new RegistrationService(self::$pdo, $gw);
        $r   = $svc->register($p, $o);

        $st = self::$pdo->prepare("SELECT id FROM invoices WHERE registration_id = ? AND status <> 'void'");
        $st->execute([$r]);

        return [$svc, $gw, $r, (int) $st->fetchColumn()];
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, array $params = []): array
    {
        $st = self::$pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }

    /* --------------------------------------------------------- tests */

    public function test01_InitiatePaymentBuildsIntentFromOpenInvoice(): void
    {
        $this->requireDb();
        [$svc, $gw, $r, $invoiceId] = $this->registered('Alpha');

        $result = $svc->initiatePayment($r, 'https://camp.test/pay/return', 'https://camp.test/pay/cancel');

        $this->assertSame('https://fake.gateway.test/pay', $result->target);
        $this->assertSame(['token' => 'FAKE-TOKEN'], $result->fields);

        $this->assertCount(1, $gw->calls);
        $this->assertSame(FlowType::Redirect, $gw->calls[0]['flow']);
        $intent = $gw->calls[0]['intent'];
        $this->assertInstanceOf(PaymentIntent::class, $intent);
        $this->assertSame(50_000, $intent->amountCents, 'remaining balance of the open invoice');
        $this->assertSame((string) $invoiceId, $intent->invoiceNumber);
        $this->assertSame('https://camp.test/pay/return', $intent->returnUrl);
        $this->assertSame('https://camp.test/pay/cancel', $intent->cancelUrl);
        $this->assertSame('Gw', $intent->customer['firstName'], 'profile prefill, names only');
        $this->assertSame('Alpha', $intent->customer['lastName']);
        $this->assertArrayNotHasKey('email', $intent->customer, 'no email on the profile -> none sent');

        // After a partial payment the next initiation charges only the remainder.
        $svc->pay($r, 20_000, 'cc', 'GW-TX-PARTIAL');
        $svc->initiatePayment($r, 'https://camp.test/pay/return');
        $this->assertCount(2, $gw->calls);
        $this->assertSame(30_000, $gw->calls[1]['intent']->amountCents);
    }

    public function test02_InitiateGuardsSettledInvoiceAndMissingGateway(): void
    {
        $this->requireDb();
        [$svc, $gw, $r] = $this->registered('Beta');

        $svc->pay($r, 50_000, 'cc', 'GW-TX-B1');
        $thrown = '';
        try {
            $svc->initiatePayment($r, 'https://camp.test/return');
        } catch (\RuntimeException $e) {
            $thrown = $e->getMessage();
        }
        $this->assertStringContainsString('settled', $thrown, 'a settled invoice cannot be initiated');

        $noGw = new RegistrationService(self::$pdo);
        [$svc2, $gw2, $r2] = $this->registered('Beta2');
        $thrown = '';
        try {
            $noGw->initiatePayment($r2, 'https://camp.test/return');
        } catch (\RuntimeException $e) {
            $thrown = $e->getMessage();
        }
        $this->assertStringContainsString('gateway', $thrown, 'initiation without a configured gateway is rejected');
        $this->assertCount(0, $gw2->calls);
    }

    public function test03_SettleRecordsVerifiedPayment(): void
    {
        $this->requireDb();
        [$svc, $gw, $r] = $this->registered('Gamma');

        $svc->settleGatewayPayment($r, new PaymentResult(true, 'GW-TX-1', 50_000, '1111'));

        $reg = $this->rows('SELECT status, amount_paid FROM registrations WHERE id = ?', [$r])[0];
        $this->assertSame('fully_paid', $reg['status']);
        $this->assertSame(50_000, self::cents($reg['amount_paid']));

        $inv = $this->rows('SELECT status, amount_paid FROM invoices WHERE registration_id = ?', [$r])[0];
        $this->assertSame('paid', $inv['status']);

        $pay = $this->rows('SELECT * FROM payments WHERE gateway_tx_id = ?', ['GW-TX-1'])[0];
        $this->assertSame('cc', $pay['method']);
        $this->assertSame('fake_gateway', $pay['gateway_name']);
        $this->assertSame(50_000, self::cents($pay['amount']));
        $this->assertSame('1111', $pay['card_last4'], 'last4 stored as returned by the gateway');

        // Ledger: exactly the two balanced entries of docs section 7.
        $this->assertSame(
            [['type' => 'cash', 'cents' => 50_000], ['type' => 'receivable', 'cents' => -50_000]],
            $this->ledgerFor($r),
        );

        $hist = $this->rows('SELECT reason FROM registration_status_history WHERE registration_id = ?', [$r]);
        $this->assertSame(['payment'], array_column($hist, 'reason'));
    }

    public function test04_SettleIsIdempotentOnGatewayTxId(): void
    {
        $this->requireDb();
        [$svc, $gw, $r] = $this->registered('Delta');

        $result = new PaymentResult(true, 'GW-TX-2', 10_000);
        $svc->settleGatewayPayment($r, $result);
        $svc->settleGatewayPayment($r, $result); // return URL and webhook may both arrive

        $this->assertSame(1, (int) $this->rows('SELECT COUNT(*) AS c FROM payments WHERE gateway_tx_id = ?', ['GW-TX-2'])[0]['c'], 'one payment row');
        $this->assertCount(2, $this->ledgerFor($r), 'one balanced ledger pair');
        $reg = $this->rows('SELECT status, amount_paid FROM registrations WHERE id = ?', [$r])[0];
        $this->assertSame('deposit_paid', $reg['status']);
        $this->assertSame(10_000, self::cents($reg['amount_paid']), 'deposit counted once');
    }

    public function test05_SettleRejectsUnverifiedOrNonPositive(): void
    {
        $this->requireDb();
        [$svc, $gw, $r] = $this->registered('Epsilon');

        $thrown = false;
        try {
            $svc->settleGatewayPayment($r, new PaymentResult(false, 'GW-TX-3', 50_000));
        } catch (\RuntimeException $e) {
            $thrown = str_contains($e->getMessage(), 'non-approved');
        }
        $this->assertTrue($thrown, 'a non-approved result is never settled (docs section 3: verify before trusting)');

        $thrown = false;
        try {
            $svc->settleGatewayPayment($r, new PaymentResult(true, 'GW-TX-4', 0));
        } catch (\InvalidArgumentException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'a zero amount is rejected');

        $this->assertSame(0, (int) $this->rows('SELECT COUNT(*) AS c FROM payments WHERE invoice_id IN (SELECT id FROM invoices WHERE registration_id = ?)', [$r])[0]['c'], 'nothing recorded');
        $this->assertCount(0, $this->ledgerFor($r));
    }

    public function test06_RefundViaGatewayCallsGatewayThenRecords(): void
    {
        $this->requireDb();
        [$svc, $gw, $r] = $this->registered('Zeta');
        $svc->settleGatewayPayment($r, new PaymentResult(true, 'GW-TX-R1', 50_000));
        $gw->refundResult = new RefundResult(true, 'FAKE-REFUND-TX-Z1', 'fake refund');

        $svc->refundViaGateway($r, 50_000, 'GW-TX-R1');

        $refundCall = null;
        foreach ($gw->calls as $c) {
            if ($c['method'] === 'refund') {
                $refundCall = $c;
            }
        }
        $this->assertNotNull($refundCall, 'the gateway moved the money');
        $this->assertSame('GW-TX-R1', $refundCall['gatewayTxId']);
        $this->assertSame('500.00', $refundCall['amount'], 'dollars at the gateway boundary');

        // Signed DB row, anchored to the refund's OWN gateway tx id.
        $pay = $this->rows('SELECT * FROM payments WHERE gateway_tx_id = ?', ['FAKE-REFUND-TX-Z1'])[0];
        $this->assertSame(-50_000, self::cents($pay['amount']), 'signed negative amount');
        $this->assertSame('cc', $pay['method']);
        $this->assertSame('fake_gateway', $pay['gateway_name']);

        $reg = $this->rows('SELECT status, amount_paid FROM registrations WHERE id = ?', [$r])[0];
        $this->assertSame('unpaid', $reg['status']);
        $this->assertSame(0, self::cents($reg['amount_paid']));

        // Ledger: the exact reversal of the payment (docs section 7).
        $this->assertSame(
            [
                ['type' => 'cash', 'cents' => 50_000],
                ['type' => 'receivable', 'cents' => -50_000],
                ['type' => 'receivable', 'cents' => 50_000],
                ['type' => 'cash', 'cents' => -50_000],
            ],
            $this->ledgerFor($r),
        );

        // Partial refund on a second registration: the remainder stays deposit_paid.
        [$svc2, $gw2, $r2] = $this->registered('Zeta2');
        $svc2->settleGatewayPayment($r2, new PaymentResult(true, 'GW-TX-R2', 50_000));
        $gw2->refundResult = new RefundResult(true, 'FAKE-REFUND-TX-Z2', 'fake refund');

        $svc2->refundViaGateway($r2, 20_000, 'GW-TX-R2');

        $reg2 = $this->rows('SELECT status, amount_paid FROM registrations WHERE id = ?', [$r2])[0];
        $this->assertSame('deposit_paid', $reg2['status']);
        $this->assertSame(30_000, self::cents($reg2['amount_paid']));
        $this->assertSame(-20_000, self::cents($this->rows('SELECT amount FROM payments WHERE gateway_tx_id = ?', ['FAKE-REFUND-TX-Z2'])[0]['amount']));
    }

    public function test07_RefundViaGatewayFailureRecordsNothing(): void
    {
        $this->requireDb();
        [$svc, $gw, $r] = $this->registered('Eta');
        $svc->settleGatewayPayment($r, new PaymentResult(true, 'GW-TX-F1', 50_000));

        $gw->refundThrows = new \RuntimeException('gateway is down');

        $thrown = false;
        try {
            $svc->refundViaGateway($r, 50_000, 'GW-TX-F1');
        } catch (\RuntimeException $e) {
            $thrown = str_contains($e->getMessage(), 'gateway is down');
        }
        $this->assertTrue($thrown, 'a failed gateway refund throws');

        // Nothing recorded: state is exactly as after the settlement.
        $reg = $this->rows('SELECT status, amount_paid FROM registrations WHERE id = ?', [$r])[0];
        $this->assertSame('fully_paid', $reg['status']);
        $this->assertSame(0, (int) $this->rows('SELECT COUNT(*) AS c FROM payments WHERE invoice_id IN (SELECT id FROM invoices WHERE registration_id = ?) AND amount < 0', [$r])[0]['c'], 'no refund row');
        $this->assertCount(2, $this->ledgerFor($r), 'ledger untouched');
    }

    public function test08_RefundViaGatewayGuardsBeforeMovingMoney(): void
    {
        $this->requireDb();
        [$svc, $gw, $r] = $this->registered('Theta');
        $svc->settleGatewayPayment($r, new PaymentResult(true, 'GW-TX-T1', 50_000));

        // Unknown tx id: rejected before the gateway is touched.
        $thrown = false;
        try {
            $svc->refundViaGateway($r, 10_000, 'GW-TX-NOPE');
        } catch (\RuntimeException $e) {
            $thrown = str_contains($e->getMessage(), 'GW-TX-NOPE');
        }
        $this->assertTrue($thrown, 'an unknown gateway tx id is rejected');

        // Over-refund: rejected BEFORE the gateway call - a successful gateway
        // refund followed by a rejected DB record would strand an unrecorded refund.
        $thrown = false;
        try {
            $svc->refundViaGateway($r, 60_000, 'GW-TX-T1');
        } catch (\RuntimeException $e) {
            $thrown = str_contains($e->getMessage(), 'over-refund');
        }
        $this->assertTrue($thrown, 'an over-refund is rejected');

        $refundCalls = array_filter($gw->calls, static fn (array $c): bool => ($c['method'] ?? '') === 'refund');
        $this->assertCount(0, $refundCalls, 'neither guard reached the gateway');

        $reg = $this->rows('SELECT status, amount_paid FROM registrations WHERE id = ?', [$r])[0];
        $this->assertSame('fully_paid', $reg['status']);
        $this->assertSame(50_000, self::cents($reg['amount_paid']));
    }

    /** Ledger entries of one registration, in posting order: [type, cents]. */
    private function ledgerFor(int $registrationId): array
    {
        return array_map(
            static fn (array $row): array => ['type' => $row['entry_type'], 'cents' => self::cents($row['amount'])],
            $this->rows('SELECT entry_type, amount FROM ledger_entries WHERE registration_id = ? ORDER BY id', [$registrationId]),
        );
    }
}