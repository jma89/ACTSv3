<?php

declare(strict_types=1);

namespace Acts\Tests\Integration;

use Acts\Domain\DiscountCalculator;
use Acts\Domain\SlotAllocator;
use Acts\Domain\StatusCalculator;
use Acts\Domain\VoucherApplier;
use Acts\Persistence\SlotRepository;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end flow tests against a real MariaDB on 127.0.0.1:3306 (root, no
 * password). Skips automatically when the server is unreachable - which is
 * always the case inside the sandbox (see Z:\mariadb-sandbox-guide.md).
 *
 * On the host: start mariadb-host-start.bat, then run run-db-tests.bat.
 * test01 drops and recreates the acts_v3 database, so runs are repeatable.
 *
 * Methods run in name order (test01..test05). No in-memory state is shared
 * between methods: every id is re-derived from the database by unique
 * names/codes, so the database itself is the source of truth.
 */
final class CampSeasonFlowTest extends TestCase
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

    /** Look up an id by a unique column value (the DB is the shared state). */
    private function id(string $table, string $column, string $value): int
    {
        $st = self::$pdo->prepare("SELECT id FROM `$table` WHERE `$column` = ?");
        $st->execute([$value]);
        return (int) $st->fetchColumn();
    }

    private function registrationId(int $profileId, int $occurrenceId): int
    {
        $st = self::$pdo->prepare('SELECT id FROM registrations WHERE profile_id = ? AND occurrence_id = ?');
        $st->execute([$profileId, $occurrenceId]);
        return (int) $st->fetchColumn();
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

    private function insertRegistration(int $profileId, int $occurrenceId, int $owedCents): int
    {
        self::$pdo->prepare(
            'INSERT INTO registrations (profile_id, occurrence_id, status, amount_owed, amount_paid)
             VALUES (?, ?, "unpaid", ?, 0)'
        )->execute([$profileId, $occurrenceId, self::money($owedCents)]);
        return (int) self::$pdo->lastInsertId();
    }

    private function insertInvoice(int $registrationId, int $dueCents): int
    {
        self::$pdo->prepare('INSERT INTO invoices (registration_id, amount_due, amount_paid) VALUES (?, ?, 0)')
            ->execute([$registrationId, self::money($dueCents)]);
        return (int) self::$pdo->lastInsertId();
    }

    private function effectiveDepositCents(int $occurrenceId): int
    {
        $st = self::$pdo->prepare(
            'SELECT COALESCE(o.deposit_override, e.deposit_default)
               FROM occurrences o JOIN events e ON e.id = o.event_id
              WHERE o.id = ?'
        );
        $st->execute([$occurrenceId]);
        return self::cents($st->fetchColumn());
    }

    /**
     * Record a payment (+cents) or refund (-cents): payments row (signed,
     * metadata only), invoice update, status recompute preserving the FIFO
     * deposit timestamp, status history, ledger entries. One transaction.
     */
    private function recordMoney(
        int $registrationId,
        int $deltaCents,
        string $method,
        ?int $invoiceId,
        string $gatewayTxId,
        array $ledgerEntries, // list of [type, regId, invId, vouId, cents, memo]
        ?string $atIso = null,
    ): void {
        $pdo = self::$pdo;
        $now = ($atIso !== null ? new \DateTimeImmutable($atIso) : new \DateTimeImmutable())
            ->format('Y-m-d H:i:s');

        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare('SELECT * FROM registrations WHERE id = ? FOR UPDATE');
            $st->execute([$registrationId]);
            $reg = $st->fetch();

            $paid = self::cents($reg['amount_paid']) + $deltaCents;
            if ($paid < 0) {
                throw new \RuntimeException("over-refund on registration {$registrationId}");
            }

            $deposit   = $this->effectiveDepositCents((int) $reg['occurrence_id']);
            $calc      = new StatusCalculator();
            $newStatus = $calc->calculate($paid, $deposit, self::cents($reg['amount_owed']));

            $depositPaidAt = $reg['deposit_paid_at'];
            if ($calc->isSlotQualified($paid, $deposit)) {
                $depositPaidAt ??= $now; // keep the FIRST qualification time (FIFO key)
            } else {
                $depositPaidAt = null;   // lost qualification (refund below deposit)
            }

            $pdo->prepare('UPDATE registrations SET amount_paid = ?, status = ?, deposit_paid_at = ? WHERE id = ?')
                ->execute([self::money($paid), $newStatus->value, $depositPaidAt, $registrationId]);

            $pdo->prepare(
                'INSERT INTO registration_status_history (registration_id, from_status, to_status, reason)
                 VALUES (?, ?, ?, ?)'
            )->execute([$registrationId, $reg['status'], $newStatus->value, $deltaCents > 0 ? 'payment' : 'refund']);

            if ($invoiceId !== null) {
                $pdo->prepare(
                    'UPDATE invoices
                        SET amount_paid = amount_paid + ?,
                            status      = IF(amount_paid + ? >= amount_due, "paid", "open")
                      WHERE id = ?'
                )->execute([self::money($deltaCents), self::money($deltaCents), $invoiceId]);
            }

            $pdo->prepare(
                'INSERT INTO payments (profile_id, invoice_id, amount, method, gateway_name, gateway_tx_id)
                 VALUES (?, ?, ?, ?, "test_gateway", ?)'
            )->execute([(int) $reg['profile_id'], $invoiceId, self::money($deltaCents), $method, $gatewayTxId]);

            $this->postLedger($ledgerEntries);

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    private function postLedger(array $entries): void
    {
        $insert = self::$pdo->prepare(
            'INSERT INTO ledger_entries (entry_type, registration_id, invoice_id, voucher_id, amount, memo)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($entries as [$type, $regId, $invId, $vouId, $cents, $memo]) {
            $insert->execute([$type, $regId, $invId, $vouId, self::money($cents), $memo]);
        }
    }

    private function statusOf(int $registrationId): string
    {
        $st = self::$pdo->prepare('SELECT status FROM registrations WHERE id = ?');
        $st->execute([$registrationId]);
        return (string) $st->fetchColumn();
    }

    private function owedOf(int $registrationId): int
    {
        $st = self::$pdo->prepare('SELECT amount_owed FROM registrations WHERE id = ?');
        $st->execute([$registrationId]);
        return self::cents($st->fetchColumn());
    }

    /* --------------------------------------------------------- tests */

    public function test01_Provisioning(): void
    {
        $this->requireDb();
        $pdo = self::$pdo;

        $pdo->exec('DROP DATABASE IF EXISTS `acts_v3`');
        $pdo->exec('CREATE DATABASE `acts_v3` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $pdo->exec('USE `acts_v3`');

        $sql = file_get_contents(__DIR__ . '/../../db/schema.sql');
        $cleaned = preg_replace('/--.*$/m', '', $sql); // no string literal in the DDL contains "--"
        foreach (array_filter(array_map('trim', explode(';', $cleaned))) as $statement) {
            $pdo->exec($statement);
        }

        $expectedTables = [
            'profiles', 'involvements', 'profile_involvements', 'profile_links',
            'permissions', 'permission_templates', 'template_permission_rules', 'accounts',
            'events', 'occurrences', 'registrations', 'registration_status_history',
            'options', 'option_attributes', 'option_varieties', 'option_selections',
            'invoices', 'donations', 'payments', 'vouchers', 'voucher_occurrences',
            'voucher_invoices', 'discounts', 'discount_occurrences', 'discount_conditions',
            'registration_discounts', 'ledger_entries', 'messages', 'emails', 'system_properties',
        ];
        $tables = array_map('strval', $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));

        $this->assertSame(
            0,
            count(array_diff($expectedTables, $tables)),
            'missing tables: ' . implode(', ', array_diff($expectedTables, $tables)),
        );
    }

    public function test02_SlotInvariant(): void
    {
        $this->requireDb();
        $repo = new SlotRepository(self::$pdo);

        $e1 = $this->insertEvent('Summer Camp 2027', 10_000); // deposit default $100
        $o1 = $this->insertOccurrence($e1, 'Week 1', 50_000, 2); // price $500, capacity 2
        $this->insertOccurrence($e1, 'Week 2', 50_000, 3);

        $alice = $this->insertProfile('Alice', 'Anderson');
        $bob   = $this->insertProfile('Bob', 'Brown');
        $carol = $this->insertProfile('Carol', 'Clark');

        $rA = $this->insertRegistration($alice, $o1, 50_000);
        $rB = $this->insertRegistration($bob, $o1, 50_000);
        $rC = $this->insertRegistration($carol, $o1, 50_000);

        $t   = new \DateTimeImmutable('2026-12-01T10:00:00');
        $at1 = $t->format('Y-m-d H:i:s');
        $at2 = (clone $t)->add(new \DateInterval('PT1S'))->format('Y-m-d H:i:s');
        $at3 = (clone $t)->add(new \DateInterval('PT2S'))->format('Y-m-d H:i:s');

        $this->recordMoney($rA, 10_000, 'cc', null, 'TX-1', [
            ['cash', $rA, null, null, 10_000, 'deposit'],
            ['receivable', $rA, null, null, -10_000, 'deposit'],
        ], $at1);
        $repo->rebalance($o1);
        $this->assertSame([$rA => 1], $repo->slots($o1), 'first deposit locks slot 1');
        $this->assertSame('deposit_paid', $this->statusOf($rA));

        $this->recordMoney($rB, 10_000, 'cc', null, 'TX-2', [
            ['cash', $rB, null, null, 10_000, 'deposit'],
            ['receivable', $rB, null, null, -10_000, 'deposit'],
        ], $at2);
        $repo->rebalance($o1);
        $this->assertSame([$rA => 1, $rB => 2], $repo->slots($o1), 'second deposit locks slot 2');

        $this->recordMoney($rC, 10_000, 'cc', null, 'TX-3', [
            ['cash', $rC, null, null, 10_000, 'deposit'],
            ['receivable', $rC, null, null, -10_000, 'deposit'],
        ], $at3);
        $repo->rebalance($o1);
        $this->assertSame([$rA => 1, $rB => 2], $repo->slots($o1), 'third deposit waitlists (capacity full)');

        // A refund is the exact accounting reversal of the payment.
        $this->recordMoney($rA, -10_000, 'cc', null, 'TX-4-refund', [
            ['receivable', $rA, null, null, 10_000, 'deposit refunded'],
            ['cash', $rA, null, null, -10_000, 'deposit refunded'],
        ], $at3);
        $repo->rebalance($o1);
        $this->assertSame(
            [$rB => 1, $rC => 2],
            $repo->slots($o1),
            'refund below deposit releases slot; waiters promoted in canonical order',
        );
        $this->assertSame('unpaid', $this->statusOf($rA), 'refunded registration back to unpaid');

        $st = self::$pdo->prepare('SELECT COUNT(*) FROM registration_status_history WHERE registration_id = ?');
        $st->execute([$rA]);
        $this->assertSame(2, (int) $st->fetchColumn(), 'status history recorded both transitions');
    }

    public function test03_VoucherFlow(): void
    {
        $this->requireDb();
        $repo = new SlotRepository(self::$pdo);

        $e2 = $this->insertEvent('Winter Retreat', 5_000); // deposit default $50
        $o3 = $this->insertOccurrence($e2, 'Retreat Week', 40_000, 5);

        $dave = $this->insertProfile('Dave', 'Diaz');
        $rD   = $this->insertRegistration($dave, $o3, 40_000);
        $i1   = $this->insertInvoice($rD, 40_000);

        // Voucher purchased with CC: liability until redemption or expiration.
        self::$pdo->prepare(
            'INSERT INTO vouchers (code, face_value, balance, max_per_registration, event_id, all_occurrences, status)
             VALUES ("GIFT500", 500.00, 500.00, 150.00, ?, 1, "active")'
        )->execute([$e2]);
        $v = (int) self::$pdo->lastInsertId();
        $this->postLedger([
            ['cash', null, null, $v, 50_000, 'voucher purchase'],
            ['voucher_liability', null, null, $v, -50_000, 'voucher purchase'],
        ]);

        $e1 = $this->id('events', 'name', 'Summer Camp 2027');
        $o1 = $this->id('occurrences', 'name', 'Week 1');
        $applier = new VoucherApplier();
        $this->assertTrue(
            $applier->isApplicableToOccurrence('active', null, $e2, true, [], $e2, $o3, date('c')),
            'voucher applicable to an occurrence of its event',
        );
        $this->assertFalse(
            $applier->isApplicableToOccurrence('active', null, $e2, true, [], $e1, $o1, date('c')),
            'voucher NOT applicable to another event (scoped to E2, target in E1)',
        );

        $applied = $applier->computeAppliedAmount(50_000, 40_000, 15_000);
        $this->assertSame(15_000, $applied, 'per-registration cap binds (min of balance, remaining, cap)');

        self::$pdo->beginTransaction();
        self::$pdo->prepare('UPDATE vouchers SET balance = balance - ? WHERE id = ?')
            ->execute([self::money($applied), $v]);
        self::$pdo->prepare('INSERT INTO voucher_invoices (voucher_id, invoice_id, amount_applied) VALUES (?, ?, ?)')
            ->execute([$v, $i1, self::money($applied)]);
        self::$pdo->commit();

        $this->recordMoney($rD, $applied, 'voucher', $i1, 'VCH-1', [
            ['voucher_liability', $rD, $i1, $v, $applied, 'voucher redemption'],
            ['receivable', $rD, $i1, null, -$applied, 'voucher redemption'],
        ]);
        $repo->rebalance($o3);
        $this->assertSame([$rD => 1], $repo->slots($o3), 'voucher credit counts toward the deposit');
        $this->assertSame('deposit_paid', $this->statusOf($rD));

        $st = self::$pdo->prepare('SELECT balance FROM vouchers WHERE id = ?');
        $st->execute([$v]);
        $this->assertSame(35_000, self::cents($st->fetchColumn()), 'voucher balance reduced to 350.00');

        // Remainder by CC: the uncovered amount stays payable by the registrant.
        $this->recordMoney($rD, 25_000, 'cc', $i1, 'TX-5', [
            ['cash', $rD, $i1, null, 25_000, 'balance'],
            ['receivable', $rD, $i1, null, -25_000, 'balance'],
        ]);
        $this->assertSame('fully_paid', $this->statusOf($rD), 'registration fully_paid after remainder');

        $inv = self::$pdo->query("SELECT status, amount_paid FROM invoices WHERE id = $i1")
            ->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('paid', $inv['status']);
        $this->assertSame(40_000, self::cents($inv['amount_paid']), 'invoice settled (400.00 / 400.00)');
    }

    public function test04_DiscountConditions(): void
    {
        $this->requireDb();

        $e1 = $this->id('events', 'name', 'Summer Camp 2027');
        $e2 = $this->id('events', 'name', 'Winter Retreat');
        $o1 = $this->id('occurrences', 'name', 'Week 1');
        $o2 = $this->id('occurrences', 'name', 'Week 2');
        $o3 = $this->id('occurrences', 'name', 'Retreat Week');

        $alice = $this->id('profiles', 'first_name', 'Alice'); // registered for O1 in test02
        $bob   = $this->id('profiles', 'first_name', 'Bob');
        $dave  = $this->id('profiles', 'first_name', 'Dave');

        // D1: SIB10 - 10% for siblings of a registered camper (event E2).
        self::$pdo->prepare(
            'INSERT INTO discounts (code, name, discount_type, discount_value, event_id, all_occurrences)
             VALUES ("SIB10", "Sibling 10%", "percent", 10, ?, 1)'
        )->execute([$e2]);
        $d1 = (int) self::$pdo->lastInsertId();
        self::$pdo->prepare('INSERT INTO discount_conditions (discount_id, condition_type) VALUES (?, "sibling_registration")')
            ->execute([$d1]);

        $marge  = $this->insertProfile('Marge', 'Miller');
        $sue    = $this->insertProfile('Sue', 'Miller');
        $sal    = $this->insertProfile('Sal', 'Miller');
        $ursula = $this->insertProfile('Ursula', 'Unrelated');

        self::$pdo->prepare('INSERT INTO profile_links (master_profile_id, slave_profile_id) VALUES (?, ?)')
            ->execute([$marge, $sue]);
        self::$pdo->prepare('INSERT INTO profile_links (master_profile_id, slave_profile_id) VALUES (?, ?)')
            ->execute([$marge, $sal]);

        $this->insertRegistration($sue, $o3, 40_000); // Sue registered for O3

        $eval = new \Acts\Application\DiscountConditionEvaluator(self::$pdo);
        $this->assertTrue($eval->siblingRegistration($sal, $o3), 'sibling condition TRUE for sibling of a registered camper');
        $this->assertFalse($eval->siblingRegistration($ursula, $o3), 'sibling condition FALSE for unlinked profile');

        $rSal = $this->insertRegistration($sal, $o3, 40_000);
        $discCalc = new DiscountCalculator();
        $newOwed = $discCalc->owedCents(40_000, [['type' => 'percent', 'value' => 10]]);
        $this->assertSame(36_000, $newOwed, '10% of a 400.00 base -> owed 360.00');

        self::$pdo->prepare(
            'INSERT INTO registration_discounts (registration_id, discount_id, status, applied_amount)
             VALUES (?, ?, "applied", ?)'
        )->execute([$rSal, $d1, self::money(4_000)]);
        self::$pdo->prepare('UPDATE registrations SET amount_owed = ? WHERE id = ?')
            ->execute([self::money($newOwed), $rSal]);
        self::$pdo->prepare('UPDATE discounts SET uses = uses + 1 WHERE id = ?')->execute([$d1]);
        $this->postLedger([
            ['discount', $rSal, null, null, 4_000, 'SIB10 applied'],
            ['receivable', $rSal, null, null, -4_000, 'SIB10 applied'],
        ]);
        $this->assertSame(36_000, $this->owedOf($rSal), 'amount_owed reduced by the discount');

        // D2: TWO5 - $50 multi-week (event E1): needs another occurrence registration.
        self::$pdo->prepare(
            'INSERT INTO discounts (code, name, discount_type, discount_value, event_id, all_occurrences)
             VALUES ("TWO5", "Multi-week $50", "amount", 50, ?, 1)'
        )->execute([$e1]);
        $d2 = (int) self::$pdo->lastInsertId();
        self::$pdo->prepare('INSERT INTO discount_conditions (discount_id, condition_type) VALUES (?, "other_occurrence_registration")')
            ->execute([$d2]);

        // Alice is already registered for O1; register her for O2.
        $rA2 = $this->insertRegistration($alice, $o2, 50_000);
        $this->assertTrue(
            $eval->otherOccurrenceRegistration($alice, $o2),
            'multi-week TRUE when another occurrence of the same event is registered',
        );
        $this->assertFalse($eval->otherOccurrenceRegistration($dave, $o3), 'multi-week FALSE for a single-occurrence profile');

        $newOwedA2 = $discCalc->owedCents(50_000, [['type' => 'amount', 'value' => 5_000]]);
        self::$pdo->prepare(
            'INSERT INTO registration_discounts (registration_id, discount_id, status, applied_amount)
             VALUES (?, ?, "applied", ?)'
        )->execute([$rA2, $d2, self::money(5_000)]);
        self::$pdo->prepare('UPDATE registrations SET amount_owed = ? WHERE id = ?')
            ->execute([self::money($newOwedA2), $rA2]);
        self::$pdo->prepare('UPDATE discounts SET uses = uses + 1 WHERE id = ?')->execute([$d2]);
        $this->postLedger([
            ['discount', $rA2, null, null, 5_000, 'TWO5 applied'],
            ['receivable', $rA2, null, null, -5_000, 'TWO5 applied'],
        ]);
        $this->assertSame(45_000, $this->owedOf($rA2), 'multi-week discount reduces owed to 450.00');

        // D3: ADMIN25 - 25% requiring manual registrar approval (event E1).
        self::$pdo->prepare(
            'INSERT INTO discounts (code, name, discount_type, discount_value, event_id, all_occurrences)
             VALUES ("ADMIN25", "Registrar 25%", "percent", 25, ?, 1)'
        )->execute([$e1]);
        $d3 = (int) self::$pdo->lastInsertId();
        self::$pdo->prepare('INSERT INTO discount_conditions (discount_id, condition_type) VALUES (?, "manual_approval")')
            ->execute([$d3]);

        $rB2 = $this->insertRegistration($bob, $o2, 50_000);
        self::$pdo->prepare(
            'INSERT INTO registration_discounts (registration_id, discount_id, status)
             VALUES (?, ?, "pending_approval")'
        )->execute([$rB2, $d3]);
        $this->assertSame(50_000, $this->owedOf($rB2), 'pending approval does NOT reduce owed yet');

        // Registrar account (Marge) approves.
        self::$pdo->prepare('INSERT INTO accounts (profile_id, username, password_hash) VALUES (?, "marge", "test-hash")')
            ->execute([$marge]);
        $acct = (int) self::$pdo->lastInsertId();

        $newOwedB2 = $discCalc->owedCents(50_000, [['type' => 'percent', 'value' => 25]]);
        self::$pdo->prepare(
            'UPDATE registration_discounts
                SET status = "applied", approved_by_account_id = ?, approved_at = NOW(), applied_amount = ?
              WHERE registration_id = ? AND discount_id = ?'
        )->execute([$acct, self::money(12_500), $rB2, $d3]);
        self::$pdo->prepare('UPDATE registrations SET amount_owed = ? WHERE id = ?')
            ->execute([self::money($newOwedB2), $rB2]);
        self::$pdo->prepare('UPDATE discounts SET uses = uses + 1 WHERE id = ?')->execute([$d3]);
        $this->postLedger([
            ['discount', $rB2, null, null, 12_500, 'ADMIN25 approved'],
            ['receivable', $rB2, null, null, -12_500, 'ADMIN25 approved'],
        ]);
        $this->assertSame(37_500, $this->owedOf($rB2), 'approval reduces owed to 375.00');
    }

    public function test05_GlobalInvariants(): void
    {
        $this->requireDb();
        $pdo = self::$pdo;
        $repo = new SlotRepository($pdo);

        $sum = self::cents($pdo->query('SELECT COALESCE(SUM(amount), 0) FROM ledger_entries')->fetchColumn());
        $this->assertSame(0, $sum, 'ledger sums to zero (every event balanced); sum=' . self::money($sum));

        $liabilityNet = self::cents(
            $pdo->query("SELECT COALESCE(SUM(amount), 0) FROM ledger_entries WHERE entry_type = 'voucher_liability'")
                ->fetchColumn(),
        );
        $activeBalances = self::cents(
            $pdo->query("SELECT COALESCE(SUM(balance), 0) FROM vouchers WHERE status = 'active'")->fetchColumn(),
        );
        $this->assertSame(
            -$activeBalances,
            $liabilityNet,
            sprintf('voucher liability net equals negative of outstanding balances; net=%s outstanding=%s',
                self::money($liabilityNet), self::money($activeBalances)),
        );

        foreach ($pdo->query('SELECT id, capacity FROM occurrences')->fetchAll(PDO::FETCH_ASSOC) as $occ) {
            $expected = (new SlotAllocator())->allocate((int) $occ['capacity'], $repo->fetchRegistrations((int) $occ['id']));
            $actual   = $repo->slots((int) $occ['id']);
            $this->assertSame(
                $expected,
                $actual,
                "stored slot numbers match the canonical assignment (occurrence {$occ['id']})",
            );
        }

        $badInvoices = (int) $pdo->query(
            "SELECT COUNT(*) FROM invoices i
               JOIN registrations r ON r.id = i.registration_id
              WHERE r.status = 'fully_paid' AND (i.status <> 'paid' OR i.amount_paid < i.amount_due)"
        )->fetchColumn();
        $this->assertSame(0, $badInvoices, 'every fully-paid registration has a settled invoice');
    }
}
