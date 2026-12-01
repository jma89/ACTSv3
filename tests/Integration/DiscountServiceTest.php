<?php

declare(strict_types=1);

namespace Acts\Tests\Integration;

use Acts\Application\DiscountService;
use Acts\Application\RegistrationService;
use Acts\Persistence\AccountRepository;
use Acts\Persistence\DiscountRepository;
use Acts\Persistence\EventRepository;
use Acts\Persistence\OccurrenceRepository;
use Acts\Persistence\ProfileRepository;
use Acts\Tests\Integration\Support\SchemaLoader;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for DiscountService (application layer):
 * apply / approve / reject / remove with scope + limit checks, condition
 * evaluation (all AND-ed), owed recompute against the undiscounted base,
 * invoice adjustment, status recompute, rebalance and balanced ledger posting
 * (docs/slot-waitlist-payments.md, sections 5-7).
 *
 * Provisions its own fresh acts_v3 database in setUpBeforeClass; fixture
 * names carry a DST- prefix to stay unique.
 */
final class DiscountServiceTest extends TestCase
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

    private function service(): DiscountService
    {
        return new DiscountService(self::$pdo);
    }

    private function regService(): RegistrationService
    {
        return new RegistrationService(self::$pdo);
    }

    private function insertProfile(string $first, string $last): int
    {
        return (new ProfileRepository(self::$pdo))->create($first, $last);
    }

    private function insertEvent(string $name, int $depositCents): int
    {
        return (new EventRepository(self::$pdo))->create($name, $depositCents);
    }

    private function insertOccurrence(int $eventId, string $name, int $priceCents, int $capacity): int
    {
        return (new OccurrenceRepository(self::$pdo))->create($eventId, $name, $priceCents, $capacity, '2027-06-01', '2027-06-07');
    }

    /**
     * @param int $value percent (1-100) for 'percent', cents for 'amount'
     */
    private function insertDiscount(
        string $code,
        string $type,
        int $value,
        ?int $eventId,
        int $allOccurrences = 1,
        ?int $maxUses = null,
        bool $active = true,
        ?string $startDate = null,
        ?string $endDate = null,
    ): int {
        return (new DiscountRepository(self::$pdo))
            ->create($code, $code, $type, $value, $eventId, $allOccurrences === 1, $maxUses, $active, $startDate, $endDate);
    }

    private function addCondition(int $discountId, string $type, ?array $params = null): void
    {
        (new DiscountRepository(self::$pdo))->addCondition($discountId, $type, $params);
    }

    private function linkSlave(int $masterId, int $slaveId): void
    {
        (new ProfileRepository(self::$pdo))->linkSlave($masterId, $slaveId);
    }

    private function makeAccount(int $profileId): int
    {
        return (new AccountRepository(self::$pdo))->create($profileId, 'dst-' . $profileId, 'test-hash');
    }

    /* -------------------------------------------------------- queries */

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

    /** @return list<array<string, mixed>> */
    private function discountRows(int $registrationId, int $discountId): array
    {
        $st = self::$pdo->prepare('SELECT * FROM registration_discounts WHERE registration_id = ? AND discount_id = ? ORDER BY id');
        $st->execute([$registrationId, $discountId]);
        return $st->fetchAll();
    }

    private function usesOf(int $discountId): int
    {
        $st = self::$pdo->prepare('SELECT uses FROM discounts WHERE id = ?');
        $st->execute([$discountId]);
        return (int) $st->fetchColumn();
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

    public function test01_ApplyImmediateWhenConditionsMet(): void
    {
        $this->requireDb();
        $disc = $this->service();
        $regSvc = $this->regService();

        $e = $this->insertEvent('DST Spring 2027', 10_000);
        $o = $this->insertOccurrence($e, 'DST Alpha Week', 40_000, 5);

        $master = $this->insertProfile('Dst', 'Master');
        $a = $this->insertProfile('Dst', 'SibA');
        $b = $this->insertProfile('Dst', 'SibB');
        $this->linkSlave($master, $a);
        $this->linkSlave($master, $b);

        $regSvc->register($a, $o); // sibling A registered for the occurrence
        $rb = $regSvc->register($b, $o);

        $d = $this->insertDiscount('DST-SIB10', 'percent', 10, $e);
        $this->addCondition($d, 'sibling_registration');

        $disc->apply($rb, $d);

        $rows = $this->discountRows($rb, $d);
        $this->assertCount(1, $rows);
        $this->assertSame('applied', $rows[0]['status']);
        $this->assertSame(4_000, self::cents($rows[0]['applied_amount']), 'snapshot = 10% of the 400.00 base');

        $this->assertSame(36_000, self::cents($this->registrationRow($rb)['amount_owed']));

        $inv = $this->invoiceRows($rb)[0];
        $this->assertSame('open', $inv['status']);
        $this->assertSame(36_000, self::cents($inv['amount_due']), 'invoice due tracks the recomputed owed');

        $this->assertSame(1, $this->usesOf($d));
        $this->assertSame(
            [['type' => 'discount', 'cents' => 4_000], ['type' => 'receivable', 'cents' => -4_000]],
            $this->ledgerEntriesFor($rb),
        );

        // Unpaid -> unpaid is not a transition: no status history row.
        $this->assertSame([], $this->historyRows($rb));
    }

    public function test02_ConditionFailureBlocksApplication(): void
    {
        $this->requireDb();
        $disc = $this->service();
        $regSvc = $this->regService();

        $e = $this->insertEvent('DST Summer 2027', 10_000);
        $o = $this->insertOccurrence($e, 'DST Beta Week', 40_000, 5);

        $master = $this->insertProfile('Dst', 'MasterB');
        $a = $this->insertProfile('Dst', 'SibB1');
        $stranger = $this->insertProfile('Dst', 'Stranger');
        $this->linkSlave($master, $a);

        $regSvc->register($a, $o);
        $rs = $regSvc->register($stranger, $o); // unlinked profile

        $d = $this->insertDiscount('DST-SIB10B', 'percent', 10, $e);
        $this->addCondition($d, 'sibling_registration');

        $thrown = false;
        try {
            $disc->apply($rs, $d);
        } catch (\RuntimeException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'unmet condition must block the application');

        // Nothing persisted anywhere.
        $this->assertSame([], $this->discountRows($rs, $d));
        $this->assertSame(0, $this->usesOf($d));
        $this->assertSame(40_000, self::cents($this->registrationRow($rs)['amount_owed']));
        $this->assertSame(40_000, self::cents($this->invoiceRows($rs)[0]['amount_due']));
        $this->assertSame([], $this->ledgerEntriesFor($rs));
    }

    public function test03_ManualApprovalGatesTheDiscount(): void
    {
        $this->requireDb();
        $disc = $this->service();
        $regSvc = $this->regService();

        $e = $this->insertEvent('DST Autumn 2027', 10_000);
        $o = $this->insertOccurrence($e, 'DST Gamma Week', 50_000, 3);
        $p = $this->insertProfile('Dst', 'Gamma');
        $r = $regSvc->register($p, $o);

        $d = $this->insertDiscount('DST-ADMIN25', 'percent', 25, $e);
        $this->addCondition($d, 'manual_approval');

        $disc->apply($r, $d);

        // Pending: no financial effect yet.
        $rows = $this->discountRows($r, $d);
        $this->assertCount(1, $rows);
        $this->assertSame('pending_approval', $rows[0]['status']);
        $this->assertSame(50_000, self::cents($this->registrationRow($r)['amount_owed']), 'pending approval does NOT reduce owed yet');
        $this->assertSame(0, $this->usesOf($d));
        $this->assertSame([], $this->ledgerEntriesFor($r));

        $acct = $this->makeAccount($p);
        $disc->approve($r, $d, $acct);

        $row = $this->discountRows($r, $d)[0];
        $this->assertSame('applied', $row['status']);
        $this->assertSame((string) $acct, (string) $row['approved_by_account_id']);
        $this->assertNotNull($row['approved_at']);
        $this->assertSame(12_500, self::cents($row['applied_amount']));

        $this->assertSame(37_500, self::cents($this->registrationRow($r)['amount_owed']));
        $this->assertSame(37_500, self::cents($this->invoiceRows($r)[0]['amount_due']));
        $this->assertSame(1, $this->usesOf($d));
        $this->assertSame(
            [['type' => 'discount', 'cents' => 12_500], ['type' => 'receivable', 'cents' => -12_500]],
            $this->ledgerEntriesFor($r),
        );
    }

    public function test04_RejectLeavesNoFinancialTrace(): void
    {
        $this->requireDb();
        $disc = $this->service();
        $regSvc = $this->regService();

        $e = $this->insertEvent('DST Frost 2027', 10_000);
        $o = $this->insertOccurrence($e, 'DST Delta Week', 50_000, 3);
        $p = $this->insertProfile('Dst', 'Delta');
        $r = $regSvc->register($p, $o);

        $d = $this->insertDiscount('DST-ADMIN25B', 'percent', 25, $e);
        $this->addCondition($d, 'manual_approval');

        $disc->apply($r, $d);
        $acct = $this->makeAccount($p);
        $disc->reject($r, $d, $acct);

        $row = $this->discountRows($r, $d)[0];
        $this->assertSame('rejected', $row['status']);

        // No financial effect at all.
        $this->assertSame(50_000, self::cents($this->registrationRow($r)['amount_owed']));
        $this->assertSame(50_000, self::cents($this->invoiceRows($r)[0]['amount_due']));
        $this->assertSame(0, $this->usesOf($d), 'a rejected discount does not consume a use');
        $this->assertSame([], $this->ledgerEntriesFor($r));
    }

    public function test05_ScopeAndLimitsEnforced(): void
    {
        $this->requireDb();
        $disc = $this->service();
        $regSvc = $this->regService();

        $e1 = $this->insertEvent('DST Scope A', 5_000);
        $o1 = $this->insertOccurrence($e1, 'DST Scope Occ A', 40_000, 3);
        $e2 = $this->insertEvent('DST Scope B', 5_000);

        $p1 = $this->insertProfile('Dst', 'ScopeP1');
        $r1 = $regSvc->register($p1, $o1);

        // (a) wrong event scope
        $dCross = $this->insertDiscount('DST-CROSS', 'percent', 10, $e2);
        $thrown = false;
        try {
            $disc->apply($r1, $dCross);
        } catch (\RuntimeException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'discount scoped to another event must be rejected');

        // (b) inactive discount
        $dOff = $this->insertDiscount('DST-OFF', 'percent', 10, $e1, 1, null, false);
        $thrown = false;
        try {
            $disc->apply($r1, $dOff);
        } catch (\RuntimeException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'inactive discount must be rejected');

        // (c) max_uses exhausted after the first application
        $dMax = $this->insertDiscount('DST-MAXED', 'amount', 5_000, $e1, 1, 1);
        $p2 = $this->insertProfile('Dst', 'ScopeP2');
        $r2 = $regSvc->register($p2, $o1);
        $disc->apply($r1, $dMax);
        $this->assertSame(1, $this->usesOf($dMax));
        $thrown = false;
        try {
            $disc->apply($r2, $dMax);
        } catch (\RuntimeException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'max_uses exhausted must be rejected');

        // (d) expired date window
        $dExp = $this->insertDiscount('DST-EXPIRED', 'amount', 5_000, $e1, 1, null, true, null, '2026-11-30');
        $thrown = false;
        try {
            $disc->apply($r2, $dExp);
        } catch (\RuntimeException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'expired discount must be rejected');

        // Only the max_uses one actually applied.
        $this->assertSame(35_000, self::cents($this->registrationRow($r1)['amount_owed']));
        $this->assertSame(40_000, self::cents($this->registrationRow($r2)['amount_owed']));
    }

    public function test06_MultiWeekCondition(): void
    {
        $this->requireDb();
        $disc = $this->service();
        $regSvc = $this->regService();

        $e = $this->insertEvent('DST Multi 2027', 10_000);
        $o1 = $this->insertOccurrence($e, 'DST Week 1', 50_000, 3);
        $o2 = $this->insertOccurrence($e, 'DST Week 2', 50_000, 3);

        $p = $this->insertProfile('Dst', 'Multi');
        $r1 = $regSvc->register($p, $o1);

        $d = $this->insertDiscount('DST-TWO5', 'amount', 5_000, $e);
        $this->addCondition($d, 'other_occurrence_registration');

        // Only one occurrence registered yet: condition fails.
        $thrown = false;
        try {
            $disc->apply($r1, $d);
        } catch (\RuntimeException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'multi-week must fail with a single occurrence');

        // Second week registered: condition now holds.
        $regSvc->register($p, $o2);
        $disc->apply($r1, $d);
        $this->assertSame(45_000, self::cents($this->registrationRow($r1)['amount_owed']));
        $this->assertSame(1, $this->usesOf($d));
    }

    public function test07_TwoDiscountsRecomputeAgainstUndiscountedBase(): void
    {
        $this->requireDb();
        $disc = $this->service();
        $regSvc = $this->regService();

        $e = $this->insertEvent('DST Stack 2027', 5_000);
        $o = $this->insertOccurrence($e, 'DST Stack Week', 40_000, 3);
        $p = $this->insertProfile('Dst', 'Stack');
        $r = $regSvc->register($p, $o);

        $d1 = $this->insertDiscount('DST-P10', 'percent', 10, $e);
        $d2 = $this->insertDiscount('DST-P25', 'percent', 25, $e);

        $disc->apply($r, $d1);
        $this->assertSame(36_000, self::cents($this->registrationRow($r)['amount_owed']));

        // Base-anchored: 400.00 - (10% + 25% of 400.00) = 260.00 - NOT 270.00
        // (which stacking the percentages on the already-reduced amount would give).
        $disc->apply($r, $d2);
        $this->assertSame(26_000, self::cents($this->registrationRow($r)['amount_owed']));

        $this->assertSame(4_000, self::cents($this->discountRows($r, $d1)[0]['applied_amount']));
        $this->assertSame(10_000, self::cents($this->discountRows($r, $d2)[0]['applied_amount']), 'snapshot against the UNDISCOUNTED base');

        $this->assertSame(
            [
                ['type' => 'discount', 'cents' => 4_000],
                ['type' => 'receivable', 'cents' => -4_000],
                ['type' => 'discount', 'cents' => 10_000],
                ['type' => 'receivable', 'cents' => -10_000],
            ],
            $this->ledgerEntriesFor($r),
        );
    }

    public function test08_ApprovalCanFlipStatusAndInvoice(): void
    {
        $this->requireDb();
        $disc = $this->service();
        $regSvc = $this->regService();

        $e = $this->insertEvent('DST Flip 2027', 10_000); // deposit $100
        $o = $this->insertOccurrence($e, 'DST Flip Week', 50_000, 2);
        $p = $this->insertProfile('Dst', 'Flip');
        $r = $regSvc->register($p, $o);

        // 400.00 paid: deposit-qualified but below the 500.00 owed.
        $regSvc->pay($r, 40_000, 'cc', 'DST-TX-1');
        $this->assertSame('deposit_paid', $this->registrationRow($r)['status']);

        $d = $this->insertDiscount('DST-FLIP25', 'percent', 25, $e);
        $this->addCondition($d, 'manual_approval');

        $disc->apply($r, $d);
        $this->assertSame('deposit_paid', $this->registrationRow($r)['status'], 'pending approval changes nothing');

        $acct = $this->makeAccount($p);
        $disc->approve($r, $d, $acct);

        // Owed drops to 375.00 <= 400.00 paid: deposit_paid -> fully_paid.
        $row = $this->registrationRow($r);
        $this->assertSame('fully_paid', $row['status']);
        $hist = $this->historyRows($r);
        $this->assertCount(2, $hist); // payment + discount_applied
        $this->assertSame('deposit_paid', $hist[1]['from_status']);
        $this->assertSame('fully_paid', $hist[1]['to_status']);
        $this->assertSame('discount_applied', $hist[1]['reason']);

        $inv = $this->invoiceRows($r)[0];
        $this->assertSame(37_500, self::cents($inv['amount_due']));
        $this->assertSame(40_000, self::cents($inv['amount_paid']));
        $this->assertSame('paid', $inv['status'], 'paid >= reduced due settles the invoice');
    }

    public function test09_RemovalReversesTheDiscount(): void
    {
        $this->requireDb();
        $disc = $this->service();
        $regSvc = $this->regService();

        $e = $this->insertEvent('DST Remove 2027', 5_000);
        $o = $this->insertOccurrence($e, 'DST Remove Week', 40_000, 3);
        $p = $this->insertProfile('Dst', 'Remove');
        $r = $regSvc->register($p, $o);

        $d = $this->insertDiscount('DST-FLAT50', 'amount', 5_000, $e);
        $disc->apply($r, $d);
        $this->assertSame(35_000, self::cents($this->registrationRow($r)['amount_owed']));

        $disc->remove($r, $d);

        // Back to the undiscounted state; ledger nets to zero.
        $this->assertSame([], $this->discountRows($r, $d));
        $this->assertSame(40_000, self::cents($this->registrationRow($r)['amount_owed']));
        $this->assertSame(40_000, self::cents($this->invoiceRows($r)[0]['amount_due']));
        $this->assertSame(0, $this->usesOf($d), 'removal decrements uses');
        $this->assertSame(
            [
                ['type' => 'discount', 'cents' => 5_000],
                ['type' => 'receivable', 'cents' => -5_000],
                ['type' => 'receivable', 'cents' => 5_000],
                ['type' => 'discount', 'cents' => -5_000],
            ],
            $this->ledgerEntriesFor($r),
        );

        // Only APPLIED rows can be removed; a pending one cannot.
        $dM = $this->insertDiscount('DST-PEND', 'percent', 10, $e);
        $this->addCondition($dM, 'manual_approval');
        $disc->apply($r, $dM);
        $thrown = false;
        try {
            $disc->remove($r, $dM);
        } catch (\RuntimeException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'a pending row cannot be removed');

        // Once approved (applied) it can be removed - but not twice.
        $acct = $this->makeAccount($p);
        $disc->approve($r, $dM, $acct);
        $disc->remove($r, $dM);
        $thrown = false;
        try {
            $disc->remove($r, $dM);
        } catch (\RuntimeException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'double removal must be rejected');
    }

    public function test10_DuplicateApplicationRejected(): void
    {
        $this->requireDb();
        $disc = $this->service();
        $regSvc = $this->regService();

        $e = $this->insertEvent('DST Dup 2027', 5_000);
        $o = $this->insertOccurrence($e, 'DST Dup Week', 40_000, 3);
        $p = $this->insertProfile('Dst', 'Dup');
        $r = $regSvc->register($p, $o);

        $d = $this->insertDiscount('DST-DUP50', 'amount', 5_000, $e);
        $disc->apply($r, $d);

        $thrown = false;
        try {
            $disc->apply($r, $d);
        } catch (\RuntimeException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'a discount applies at most once per registration');

        $this->assertCount(1, $this->discountRows($r, $d));
        $this->assertSame(1, $this->usesOf($d), 'no double use');
        $this->assertSame(35_000, self::cents($this->registrationRow($r)['amount_owed']));
    }

    public function test11_SiblingConditionEventScope(): void
    {
        $this->requireDb();
        $disc = $this->service();
        $regSvc = $this->regService();

        $e  = $this->insertEvent('DST ScopeEvt 2027', 10_000);
        $o1 = $this->insertOccurrence($e, 'DST SE Week 1', 40_000, 5);
        $o2 = $this->insertOccurrence($e, 'DST SE Week 2', 40_000, 5);

        $master = $this->insertProfile('Dst', 'SEMaster');
        $a      = $this->insertProfile('Dst', 'SESibA');
        $b      = $this->insertProfile('Dst', 'SESibB');
        $this->linkSlave($master, $a);
        $this->linkSlave($master, $b);

        $regSvc->register($a, $o1); // sibling A registered for week 1 only
        $rb = $regSvc->register($b, $o2);

        // Occurrence-scoped (default): the sibling's registration is on a
        // DIFFERENT occurrence of the event -> condition fails.
        $dOcc = $this->insertDiscount('DST-SE-OCC', 'percent', 10, $e);
        $this->addCondition($dOcc, 'sibling_registration');
        $thrown = false;
        try {
            $disc->apply($rb, $dOcc);
        } catch (\RuntimeException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'occurrence-scoped sibling check fails across weeks');

        // Event-scoped (params {"scope":"event"}, round-tripped as JSON through
        // discount_conditions): any occurrence of the event counts.
        $dEvt = $this->insertDiscount('DST-SE-EVT', 'percent', 10, $e);
        $this->addCondition($dEvt, 'sibling_registration', ['scope' => 'event']);
        $disc->apply($rb, $dEvt);

        $this->assertSame(36_000, self::cents($this->registrationRow($rb)['amount_owed']));
        $this->assertSame('applied', $this->discountRows($rb, $dEvt)[0]['status']);
        $this->assertSame(1, $this->usesOf($dEvt));
    }
}
