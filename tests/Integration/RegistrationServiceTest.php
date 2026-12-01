<?php

declare(strict_types=1);

namespace Acts\Tests\Integration;

use Acts\Application\RegistrationService;
use Acts\Persistence\SlotRepository;
use Acts\Tests\Integration\Support\SchemaLoader;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for RegistrationService (application layer):
 * register -> issue invoice -> pay / redeem voucher / refund, with status
 * recompute and slot rebalance in one transaction.
 *
 * Conventions under test (confirmed with owner 2026-12-01, handover loose ends):
 * - every registration gets its single open invoice at registration time;
 * - refunds are stored as payments rows with NEGATIVE amount (signed);
 * - a refund's ledger posting is the exact reversal of the payment
 *   (receivable +X, cash -X); there is no 'refund' ledger entry type.
 *
 * Provisions its own fresh acts_v3 database in setUpBeforeClass (same naive
 * loader as CampSeasonFlowTest), so it runs independently of class order and
 * all fixture names carry an RSV- prefix to stay unique.
 */
final class RegistrationServiceTest extends TestCase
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

    private static function money(int $cents): string
    {
        return sprintf('%.2F', $cents / 100);
    }

    private function service(): RegistrationService
    {
        return new RegistrationService(self::$pdo);
    }

    private function insertProfile(string $first, string $last): int
    {
        self::$pdo->prepare('INSERT INTO profiles (first_name, last_name) VALUES (?, ?)')
            ->execute([$first, $last]);
        return (int) self::$pdo->lastInsertId();
    }

    private function insertEvent(string $name, int $depositCents): int
    {
        self::$pdo->prepare('INSERT INTO events (name, deposit_default) VALUES (?, ?)')
            ->execute([$name, self::money($depositCents)]);
        return (int) self::$pdo->lastInsertId();
    }

    private function insertOccurrence(int $eventId, string $name, int $priceCents, int $capacity): int
    {
        self::$pdo->prepare(
            'INSERT INTO occurrences (event_id, name, start_date, end_date, price, capacity)
             VALUES (?, ?, "2027-06-01", "2027-06-07", ?, ?)'
        )->execute([$eventId, $name, self::money($priceCents), $capacity]);
        return (int) self::$pdo->lastInsertId();
    }

    /** Voucher purchase fixture (a VoucherService owns this in a later milestone). */
    private function insertVoucher(string $code, int $balanceCents, ?int $capCents, int $eventId): int
    {
        self::$pdo->prepare(
            'INSERT INTO vouchers (code, face_value, balance, max_per_registration, event_id, all_occurrences, status)
             VALUES (?, ?, ?, ?, ?, 1, "active")'
        )->execute([$code, self::money($balanceCents), self::money($balanceCents), $capCents === null ? null : self::money($capCents), $eventId]);
        $v = (int) self::$pdo->lastInsertId();

        // Liability until redemption or expiration: cash in, liability booked.
        $ins = self::$pdo->prepare('INSERT INTO ledger_entries (entry_type, voucher_id, amount, memo) VALUES (?, ?, ?, ?)');
        $ins->execute(['cash', $v, self::money($balanceCents), 'voucher purchase']);
        $ins->execute(['voucher_liability', $v, self::money(-$balanceCents), 'voucher purchase']);

        return $v;
    }

    private function registrationRow(int $registrationId): array
    {
        $st = self::$pdo->prepare('SELECT * FROM registrations WHERE id = ?');
        $st->execute([$registrationId]);
        return $st->fetch();
    }

    /** @return list<array<string, mixed>> */
    private function invoiceRows(int $registrationId): array
    {
        $st = self::$pdo->prepare('SELECT * FROM invoices WHERE registration_id = ? ORDER BY id');
        $st->execute([$registrationId]);
        return $st->fetchAll();
    }

    private function paymentByTx(string $gatewayTxId): array
    {
        $st = self::$pdo->prepare('SELECT * FROM payments WHERE gateway_tx_id = ?');
        $st->execute([$gatewayTxId]);
        return $st->fetch();
    }

    /** Ledger entries of one registration, in posting order: [type, cents]. */
    private function ledgerEntriesFor(int $registrationId): array
    {
        $st = self::$pdo->prepare('SELECT entry_type, amount FROM ledger_entries WHERE registration_id = ? ORDER BY id');
        $st->execute([$registrationId]);
        return array_map(
            static fn (array $row): array => ['type' => $row['entry_type'], 'cents' => self::cents($row['amount'])],
            $st->fetchAll(),
        );
    }

    /** @return list<array<string, mixed>> */
    private function historyRows(int $registrationId): array
    {
        $st = self::$pdo->prepare('SELECT * FROM registration_status_history WHERE registration_id = ? ORDER BY id');
        $st->execute([$registrationId]);
        return $st->fetchAll();
    }

    /* --------------------------------------------------------- tests */

    public function test01_RegisterCreatesUnpaidRegistrationAndOpenInvoice(): void
    {
        $this->requireDb();
        $svc = $this->service();

        $e = $this->insertEvent('RSV Spring 2027', 10_000); // deposit default $100
        $o = $this->insertOccurrence($e, 'RSV Alpha Week', 50_000, 2);
        $p = $this->insertProfile('Rsv', 'Alpha');

        $r = $svc->register($p, $o);

        $row = $this->registrationRow($r);
        $this->assertSame('unpaid', $row['status']);
        $this->assertSame(50_000, self::cents($row['amount_owed']));
        $this->assertSame(0, self::cents($row['amount_paid']));
        $this->assertNull($row['deposit_paid_at']);
        $this->assertNull($row['slot_number']);

        $invoices = $this->invoiceRows($r);
        $this->assertCount(1, $invoices, 'register issues exactly one invoice');
        $this->assertSame('open', $invoices[0]['status']);
        $this->assertSame(50_000, self::cents($invoices[0]['amount_due']));
        $this->assertSame(0, self::cents($invoices[0]['amount_paid']));

        $this->expectException(\RuntimeException::class);
        $svc->register($p, $o); // one registration per (profile, occurrence)
    }

    public function test02_PaymentBelowDepositIsPartial(): void
    {
        $this->requireDb();
        $svc = $this->service();

        $e = $this->insertEvent('RSV Summer 2027', 10_000);
        $o = $this->insertOccurrence($e, 'RSV Beta Week', 50_000, 3);
        $p = $this->insertProfile('Rsv', 'Beta');
        $r = $svc->register($p, $o);

        $svc->pay($r, 4_000, 'cc', 'RSV-TX-P1');

        $row = $this->registrationRow($r);
        $this->assertSame('partial', $row['status']);
        $this->assertSame(4_000, self::cents($row['amount_paid']));

        $inv = $this->invoiceRows($r)[0];
        $this->assertSame('open', $inv['status']);
        $this->assertSame(4_000, self::cents($inv['amount_paid']));

        // payments row: metadata only, positive amount, anchored to the invoice.
        $pay = $this->paymentByTx('RSV-TX-P1');
        $this->assertSame(4_000, self::cents($pay['amount']));
        $this->assertSame('cc', $pay['method']);
        $this->assertSame((string) $inv['id'], (string) $pay['invoice_id']);

        // Ledger: exactly the two balanced entries of docs section 7.
        $this->assertSame(
            [['type' => 'cash', 'cents' => 4_000], ['type' => 'receivable', 'cents' => -4_000]],
            $this->ledgerEntriesFor($r),
        );

        // Status history: one transition, reason 'payment'.
        $hist = $this->historyRows($r);
        $this->assertCount(1, $hist);
        $this->assertSame('unpaid', $hist[0]['from_status']);
        $this->assertSame('partial', $hist[0]['to_status']);
        $this->assertSame('payment', $hist[0]['reason']);

        $this->expectException(\InvalidArgumentException::class);
        $svc->pay($r, 0, 'cc', 'RSV-TX-ZERO');
    }

    public function test03_DepositQualifiesAndKeepsFirstQualificationTime(): void
    {
        $this->requireDb();
        $svc = $this->service();

        $e = $this->insertEvent('RSV Autumn 2027', 10_000);
        $o = $this->insertOccurrence($e, 'RSV Gamma Week', 50_000, 2);
        $p = $this->insertProfile('Rsv', 'Gamma');
        $r = $svc->register($p, $o);

        $t1 = new \DateTimeImmutable('2026-12-01T09:00:00');
        $t2 = $t1->add(new \DateInterval('PT30S'));

        $svc->pay($r, 10_000, 'cc', 'RSV-TX-D1', null, $t1);
        $row = $this->registrationRow($r);
        $this->assertSame('deposit_paid', $row['status']);
        $this->assertSame($t1->format('Y-m-d H:i:s'), (string) $row['deposit_paid_at']);

        // Slot assigned inside the service's own transaction: no manual rebalance call here.
        $this->assertSame([$r => 1], (new SlotRepository(self::$pdo))->slots($o));

        $svc->pay($r, 5_000, 'cc', 'RSV-TX-D2', null, $t2);
        $row = $this->registrationRow($r);
        $this->assertSame('deposit_paid', $row['status'], 'still below the 500.00 owed');
        $this->assertSame(
            $t1->format('Y-m-d H:i:s'),
            (string) $row['deposit_paid_at'],
            'FIFO key keeps the FIRST qualification time',
        );
    }

    public function test04_FullPaymentSettlesInvoice(): void
    {
        $this->requireDb();
        $svc = $this->service();

        $e = $this->insertEvent('RSV Peak 2027', 10_000);
        $o = $this->insertOccurrence($e, 'RSV Delta Week', 50_000, 4);
        $p = $this->insertProfile('Rsv', 'Delta');
        $r = $svc->register($p, $o);

        $svc->pay($r, 50_000, 'cc', 'RSV-TX-FULL');

        $row = $this->registrationRow($r);
        $this->assertSame('fully_paid', $row['status']);
        $this->assertNotNull($row['deposit_paid_at']);

        $inv = $this->invoiceRows($r)[0];
        $this->assertSame('paid', $inv['status']);
        $this->assertSame(50_000, self::cents($inv['amount_paid']));
    }

    public function test05_RefundReversesPaymentInvoiceAndLedger(): void
    {
        $this->requireDb();
        $svc = $this->service();

        $e = $this->insertEvent('RSV Frost 2027', 10_000);
        $o = $this->insertOccurrence($e, 'RSV Epsilon Week', 50_000, 2);
        $p = $this->insertProfile('Rsv', 'Epsilon');
        $r = $svc->register($p, $o);

        $t = new \DateTimeImmutable('2026-12-01T09:00:00');
        $svc->pay($r, 10_000, 'cc', 'RSV-TX-R1', null, $t);
        $this->assertSame('deposit_paid', $this->registrationRow($r)['status']);

        $svc->refund($r, 10_000, 'cc', 'RSV-TX-R1-REF');

        $row = $this->registrationRow($r);
        $this->assertSame('unpaid', $row['status'], 'refunded registration back to unpaid');
        $this->assertSame(0, self::cents($row['amount_paid']));
        $this->assertNull($row['deposit_paid_at'], 'lost slot qualification');

        // Refunds are stored as payments rows with a NEGATIVE amount (signed convention).
        $ref = $this->paymentByTx('RSV-TX-R1-REF');
        $this->assertSame(-10_000, self::cents($ref['amount']));

        // Ledger: payment entries followed by their exact reversal.
        $this->assertSame([
            ['type' => 'cash', 'cents' => 10_000],
            ['type' => 'receivable', 'cents' => -10_000],
            ['type' => 'receivable', 'cents' => 10_000],
            ['type' => 'cash', 'cents' => -10_000],
        ], $this->ledgerEntriesFor($r));

        $inv = $this->invoiceRows($r)[0];
        $this->assertSame('open', $inv['status'], 'invoice reopened by the refund');
        $this->assertSame(0, self::cents($inv['amount_paid']));
    }

    public function test06_RefundReleasesSlotAndPromotesWaiter(): void
    {
        $this->requireDb();
        $svc = $this->service();
        $repo = new SlotRepository(self::$pdo);

        $e = $this->insertEvent('RSV Summit 2027', 10_000);
        $o = $this->insertOccurrence($e, 'RSV Solo Week', 50_000, 1); // capacity 1
        $ra = $svc->register($this->insertProfile('Rsv', 'Zeta'), $o);
        $rb = $svc->register($this->insertProfile('Rsv', 'Eta'), $o);

        $t1 = new \DateTimeImmutable('2026-12-01T09:00:00');
        $t2 = $t1->add(new \DateInterval('PT1S'));

        $svc->pay($ra, 10_000, 'cc', 'RSV-TX-S1', null, $t1);
        $this->assertSame([$ra => 1], $repo->slots($o));

        $svc->pay($rb, 10_000, 'cc', 'RSV-TX-S2', null, $t2);
        $this->assertSame([$ra => 1], $repo->slots($o), 'second deposit waitlists (capacity full)');

        $svc->refund($ra, 10_000, 'cc', 'RSV-TX-S1-REF');
        $this->assertSame([$rb => 1], $repo->slots($o), 'waiter promoted in the same rebalance');
        $this->assertSame(
            $t2->format('Y-m-d H:i:s'),
            (string) $this->registrationRow($rb)['deposit_paid_at'],
            'promoted waiter keeps its own qualification time',
        );
    }

    public function test07_OverRefundIsRejectedAtomically(): void
    {
        $this->requireDb();
        $svc = $this->service();

        $e = $this->insertEvent('RSV Ridge 2027', 10_000);
        $o = $this->insertOccurrence($e, 'RSV Theta Week', 50_000, 2);
        $p = $this->insertProfile('Rsv', 'Theta');
        $r = $svc->register($p, $o);

        $svc->pay($r, 5_000, 'cc', 'RSV-TX-O1');

        $thrown = false;
        try {
            $svc->refund($r, 6_000, 'cc', 'RSV-TX-O1-REF'); // more than the 5_000 paid
        } catch (\RuntimeException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'over-refund must be rejected');

        // Nothing persisted: state is exactly as after the 5_000 payment.
        $row = $this->registrationRow($r);
        $this->assertSame('partial', $row['status']);
        $this->assertSame(5_000, self::cents($row['amount_paid']));

        $inv = $this->invoiceRows($r)[0];
        $this->assertSame('open', $inv['status']);
        $this->assertSame(5_000, self::cents($inv['amount_paid']));

        $st = self::$pdo->prepare('SELECT COUNT(*) FROM payments WHERE gateway_tx_id = ?');
        $st->execute(['RSV-TX-O1-REF']);
        $this->assertSame(0, (int) $st->fetchColumn(), 'no refund payment row persisted');

        $this->assertSame(
            [['type' => 'cash', 'cents' => 5_000], ['type' => 'receivable', 'cents' => -5_000]],
            $this->ledgerEntriesFor($r),
            'no ledger entries from the rejected refund',
        );
    }

    public function test08_VoucherRedemptionAppliesCapAndPostsLiability(): void
    {
        $this->requireDb();
        $svc = $this->service();
        $repo = new SlotRepository(self::$pdo);

        $e = $this->insertEvent('RSV Winter 2027', 5_000); // deposit default $50
        $o = $this->insertOccurrence($e, 'RSV Retreat A', 40_000, 5);
        $p = $this->insertProfile('Rsv', 'Iota');
        $r = $svc->register($p, $o);

        // $500 voucher, per-registration cap $150, scoped to this event.
        $v = $this->insertVoucher('RSV-GIFT-A', 50_000, 15_000, $e);

        $svc->redeemVoucher($r, $v, 'RSV-VCH-1');

        // Cap binds: min(balance 50_000, invoice remaining 40_000, cap 15_000) = 15_000.
        $row = $this->registrationRow($r);
        $this->assertSame('deposit_paid', $row['status'], 'voucher credit counts toward the deposit');
        $this->assertSame(15_000, self::cents($row['amount_paid']));
        $this->assertSame([$r => 1], $repo->slots($o));

        $st = self::$pdo->prepare('SELECT balance, status, redeemed_at FROM vouchers WHERE id = ?');
        $st->execute([$v]);
        $vou = $st->fetch();
        $this->assertSame(35_000, self::cents($vou['balance']), 'voucher balance reduced to 350.00');
        $this->assertSame('active', $vou['status']);
        $this->assertNull($vou['redeemed_at']);

        $st = self::$pdo->prepare('SELECT invoice_id, amount_applied FROM voucher_invoices WHERE voucher_id = ?');
        $st->execute([$v]);
        $vi = $st->fetch();
        $this->assertSame((string) $this->invoiceRows($r)[0]['id'], (string) $vi['invoice_id']);
        $this->assertSame(15_000, self::cents($vi['amount_applied']));

        // Payment row: method voucher, positive amount, anchored to the invoice.
        $pay = $this->paymentByTx('RSV-VCH-1');
        $this->assertSame('voucher', $pay['method']);
        $this->assertSame(15_000, self::cents($pay['amount']));

        // Ledger: liability released, receivable reduced.
        $this->assertSame([
            ['type' => 'voucher_liability', 'cents' => 15_000],
            ['type' => 'receivable', 'cents' => -15_000],
        ], $this->ledgerEntriesFor($r));

        $st = self::$pdo->prepare('SELECT voucher_id FROM ledger_entries WHERE entry_type = "voucher_liability" AND registration_id = ?');
        $st->execute([$r]);
        $this->assertSame((string) $v, (string) $st->fetchColumn(), 'liability entry references the voucher');

        $inv = $this->invoiceRows($r)[0];
        $this->assertSame('open', $inv['status']);
        $this->assertSame(15_000, self::cents($inv['amount_paid']), 'remainder stays payable by the registrant');
    }

    public function test09_FullVoucherBalanceRedeemsIt(): void
    {
        $this->requireDb();
        $svc = $this->service();
        $repo = new SlotRepository(self::$pdo);

        $e = $this->insertEvent('RSV Polar 2027', 5_000);
        $o = $this->insertOccurrence($e, 'RSV Retreat B', 40_000, 5);
        $p = $this->insertProfile('Rsv', 'Kappa');
        $r = $svc->register($p, $o);

        // $30 voucher, no per-registration cap: whole balance applies.
        $v = $this->insertVoucher('RSV-GIFT-B', 3_000, null, $e);

        $svc->redeemVoucher($r, $v, 'RSV-VCH-2');

        $st = self::$pdo->prepare('SELECT balance, status, redeemed_at FROM vouchers WHERE id = ?');
        $st->execute([$v]);
        $vou = $st->fetch();
        $this->assertSame(0, self::cents($vou['balance']));
        $this->assertSame('redeemed', $vou['status'], 'balance hit zero -> redeemed');
        $this->assertNotNull($vou['redeemed_at']);

        // 3_000 paid < 5_000 deposit: partial, no slot.
        $row = $this->registrationRow($r);
        $this->assertSame('partial', $row['status']);
        $this->assertSame([], $repo->slots($o));
    }

    public function test10_VoucherOutOfScopeIsRejectedAtomically(): void
    {
        $this->requireDb();
        $svc = $this->service();

        $e1 = $this->insertEvent('RSV Scope A', 5_000);
        $o1 = $this->insertOccurrence($e1, 'RSV Scope Occ A', 40_000, 3);
        $e2 = $this->insertEvent('RSV Scope B', 5_000);

        $p = $this->insertProfile('Rsv', 'Lambda');
        $r = $svc->register($p, $o1);

        // Voucher scoped to event E2; the registration is in E1.
        $v = $this->insertVoucher('RSV-GIFT-C', 20_000, null, $e2);

        $thrown = false;
        try {
            $svc->redeemVoucher($r, $v, 'RSV-VCH-3');
        } catch (\RuntimeException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'out-of-scope voucher must be rejected');

        // Nothing changed anywhere.
        $row = $this->registrationRow($r);
        $this->assertSame('unpaid', $row['status']);
        $this->assertSame(0, self::cents($row['amount_paid']));

        $inv = $this->invoiceRows($r)[0];
        $this->assertSame('open', $inv['status']);
        $this->assertSame(0, self::cents($inv['amount_paid']));

        $st = self::$pdo->prepare('SELECT balance FROM vouchers WHERE id = ?');
        $st->execute([$v]);
        $this->assertSame(20_000, self::cents($st->fetchColumn()), 'voucher balance untouched');

        $st = self::$pdo->prepare('SELECT COUNT(*) FROM payments WHERE gateway_tx_id = ?');
        $st->execute(['RSV-VCH-3']);
        $this->assertSame(0, (int) $st->fetchColumn(), 'no payment row persisted');

        $this->assertSame([], $this->ledgerEntriesFor($r), 'no ledger entries posted');
    }
}
