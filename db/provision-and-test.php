<?php

/**
 * ACTS v3 - DB provisioning + integration tests.
 *
 * Run from the HOST, not the sandbox (see Z:\mariadb-sandbox-guide.md):
 *   1. Start the server and leave its window open:  mariadb-host-start.bat
 *   2. php\php.exe ACTSv3\db\provision-and-test.php      (from the sandbox root)
 *
 * Results go to stdout AND to tmp\db-test-results.txt, which the chat
 * session reads back. Exit code: 0 all passed, 1 failures, 2 fatal.
 *
 * What it does:
 *   1. Provisioning      - recreates acts_v3 from schema.sql; all tables exist
 *   2. Slot invariant    - deposits lock slots FIFO; waitlist; refund promotes
 *   3. Voucher with cap  - scope checks, capped redemption, liability ledger
 *   4. Discount codes    - sibling / multi-week / manual-approval conditions
 *   5. Invariants        - ledger sums to zero; liability == outstanding;
 *                          stored slots match the canonical assignment
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Acts\Application\DiscountConditionEvaluator;
use Acts\Domain\DiscountCalculator;
use Acts\Domain\Registration;
use Acts\Domain\RegistrationStatus;
use Acts\Domain\SlotAllocator;
use Acts\Domain\StatusCalculator;
use Acts\Domain\VoucherApplier;

const DSN     = 'mysql:host=127.0.0.1;port=3306;charset=utf8mb4';
const DB_USER = 'root';
const DB_PASS = '';
const DB_NAME = 'acts_v3';

/* ---------------------------------------------------------------- harness */

$failures = 0;
$checks   = 0;
$buffer   = fopen('php://memory', 'w+');

function line(string $s): void
{
    global $buffer;
    fwrite($buffer, $s . "\n");
    echo $s . PHP_EOL;
}

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    if (!$ok) {
        $failures++;
    }
    line(sprintf('  [%s] %s%s', $ok ? 'PASS' : 'FAIL', $name, $detail === '' ? '' : " -- $detail"));
}

/** DECIMAL string (or number) -> integer cents */
function cents($v): int
{
    return (int) round(((float) $v) * 100);
}

/** integer cents -> DECIMAL(10,2) literal */
function money(int $cents): string
{
    return sprintf('%.2F', $cents / 100);
}

function finish(string $fatalNote = ''): never
{
    global $buffer, $checks, $failures;
    line('');
    if ($fatalNote !== '') {
        line("RESULT: FATAL -- $fatalNote");
    } else {
        line(sprintf(
            'RESULT: %d checks, %d failed -> %s',
            $checks,
            $failures,
            $failures === 0 ? 'ALL PASSED' : 'FAILURES PRESENT',
        ));
    }

    $resultFile = __DIR__ . '/../../tmp/db-test-results.txt';
    @mkdir(dirname($resultFile), 0777, true);
    rewind($buffer);
    file_put_contents($resultFile, stream_get_contents($buffer));
    line("Results written to $resultFile");

    exit($fatalNote !== '' ? 2 : ($failures === 0 ? 0 : 1));
}

/* ------------------------------------------------------------- connect */

line('ACTS v3 DB provisioning + integration tests');
line('Started: ' . date('c') . ' | PHP ' . PHP_VERSION);

try {
    $pdo = new PDO(DSN, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (PDOException $e) {
    finish('cannot connect to MariaDB at 127.0.0.1:3306 (' . $e->getMessage() . '). Is mariadb-host-start.bat running with its window left open?');
}

line('Server: ' . $pdo->query('SELECT VERSION()')->fetchColumn());

/* ------------------------------------------------------------- helpers */

function insertProfile(PDO $pdo, string $first, string $last): int
{
    $pdo->prepare('INSERT INTO profiles (first_name, last_name) VALUES (?, ?)')
        ->execute([$first, $last]);
    return (int) $pdo->lastInsertId();
}

function insertEvent(PDO $pdo, string $name, int $depositCents): int
{
    $pdo->prepare('INSERT INTO events (name, deposit_default) VALUES (?, ?)')
        ->execute([$name, money($depositCents)]);
    return (int) $pdo->lastInsertId();
}

function insertOccurrence(PDO $pdo, int $eventId, string $name, int $priceCents, int $capacity): int
{
    $pdo->prepare(
        'INSERT INTO occurrences (event_id, name, start_date, end_date, price, capacity)
         VALUES (?, ?, "2027-06-01", "2027-06-07", ?, ?)'
    )->execute([$eventId, $name, money($priceCents), $capacity]);
    return (int) $pdo->lastInsertId();
}

function insertRegistration(PDO $pdo, int $profileId, int $occurrenceId, int $owedCents): int
{
    $pdo->prepare(
        'INSERT INTO registrations (profile_id, occurrence_id, status, amount_owed, amount_paid)
         VALUES (?, ?, "unpaid", ?, 0)'
    )->execute([$profileId, $occurrenceId, money($owedCents)]);
    return (int) $pdo->lastInsertId();
}

function insertInvoice(PDO $pdo, int $registrationId, int $dueCents): int
{
    $pdo->prepare('INSERT INTO invoices (registration_id, amount_due, amount_paid) VALUES (?, ?, 0)')
        ->execute([$registrationId, money($dueCents)]);
    return (int) $pdo->lastInsertId();
}

function effectiveDepositCents(PDO $pdo, int $occurrenceId): int
{
    $st = $pdo->prepare(
        'SELECT COALESCE(o.deposit_override, e.deposit_default)
           FROM occurrences o JOIN events e ON e.id = o.event_id
          WHERE o.id = ?'
    );
    $st->execute([$occurrenceId]);
    return cents($st->fetchColumn());
}

function fetchRegistrations(PDO $pdo, int $occurrenceId): array
{
    $st = $pdo->prepare(
        'SELECT id, profile_id, occurrence_id, status, amount_owed, amount_paid,
                deposit_paid_at, slot_number
           FROM registrations
          WHERE occurrence_id = ?'
    );
    $st->execute([$occurrenceId]);

    return array_map(static fn (array $row): Registration => new Registration(
        id: (int) $row['id'],
        profileId: (int) $row['profile_id'],
        occurrenceId: (int) $row['occurrence_id'],
        status: RegistrationStatus::from($row['status']),
        amountOwedCents: cents($row['amount_owed']),
        amountPaidCents: cents($row['amount_paid']),
        depositPaidAt: $row['deposit_paid_at'] === null ? null : new DateTimeImmutable($row['deposit_paid_at']),
        slotNumber: $row['slot_number'] === null ? null : (int) $row['slot_number'],
    ), $st->fetchAll());
}

/**
 * Canonical rebalance (docs/slot-waitlist-payments.md section 2): compute the
 * slot assignment from the domain rule and write only what changed.
 * Returns registration id => slot number for holders.
 */
function rebalanceOccurrence(PDO $pdo, int $occurrenceId): array
{
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT capacity FROM occurrences WHERE id = ? FOR UPDATE');
        $lock->execute([$occurrenceId]);
        $capacity = (int) $lock->fetchColumn();

        $slots = (new SlotAllocator())->allocate($capacity, fetchRegistrations($pdo, $occurrenceId));

        $update = $pdo->prepare('UPDATE registrations SET slot_number = ? WHERE id = ?');
        foreach (fetchRegistrations($pdo, $occurrenceId) as $r) {
            $wanted = $slots[$r->id] ?? null;
            if ($wanted !== $r->slotNumber) {
                $update->execute([$wanted, $r->id]);
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return $slots;
}

/**
 * Record a payment (+cents) or refund (-cents) against a registration:
 * payments row (signed amount; metadata only), invoice update, status
 * recompute preserving the FIFO deposit timestamp, status history, ledger.
 */
function recordMoney(
    PDO $pdo,
    int $registrationId,
    int $deltaCents,
    string $method,
    ?int $invoiceId,
    string $gatewayTxId,
    array $ledgerEntries, // list of [type, regId, invId, vouId, cents, memo]
    ?string $atIso = null,
): void {
    $now = ($atIso !== null ? new DateTimeImmutable($atIso) : new DateTimeImmutable())
        ->format('Y-m-d H:i:s');

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM registrations WHERE id = ? FOR UPDATE');
        $st->execute([$registrationId]);
        $reg = $st->fetch();

        $paid = cents($reg['amount_paid']) + $deltaCents;
        if ($paid < 0) {
            throw new RuntimeException("over-refund on registration {$registrationId}");
        }

        $deposit   = effectiveDepositCents($pdo, (int) $reg['occurrence_id']);
        $calc      = new StatusCalculator();
        $newStatus = $calc->calculate($paid, $deposit, cents($reg['amount_owed']));

        $depositPaidAt = $reg['deposit_paid_at'];
        if ($calc->isSlotQualified($paid, $deposit)) {
            $depositPaidAt ??= $now; // keep the FIRST qualification time (FIFO key)
        } else {
            $depositPaidAt = null;   // lost qualification (refund below deposit)
        }

        $pdo->prepare('UPDATE registrations SET amount_paid = ?, status = ?, deposit_paid_at = ? WHERE id = ?')
            ->execute([money($paid), $newStatus->value, $depositPaidAt, $registrationId]);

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
            )->execute([money($deltaCents), money($deltaCents), $invoiceId]);
        }

        $pdo->prepare(
            'INSERT INTO payments (profile_id, invoice_id, amount, method, gateway_name, gateway_tx_id)
             VALUES (?, ?, ?, ?, "test_gateway", ?)'
        )->execute([(int) $reg['profile_id'], $invoiceId, money($deltaCents), $method, $gatewayTxId]);

        postLedger($pdo, $ledgerEntries);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function postLedger(PDO $pdo, array $entries): void
{
    $insert = $pdo->prepare(
        'INSERT INTO ledger_entries (entry_type, registration_id, invoice_id, voucher_id, amount, memo)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    foreach ($entries as [$type, $regId, $invId, $vouId, $cents, $memo]) {
        $insert->execute([$type, $regId, $invId, $vouId, money($cents), $memo]);
    }
}

function slotsOf(PDO $pdo, int $occurrenceId): array
{
    $st = $pdo->prepare('SELECT id, slot_number FROM registrations WHERE occurrence_id = ?');
    $st->execute([$occurrenceId]);
    $slots = [];
    foreach ($st->fetchAll() as $row) {
        if ($row['slot_number'] !== null) {
            $slots[(int) $row['id']] = (int) $row['slot_number'];
        }
    }
    ksort($slots);
    return $slots;
}

function statusOf(PDO $pdo, int $registrationId): string
{
    $st = $pdo->prepare('SELECT status FROM registrations WHERE id = ?');
    $st->execute([$registrationId]);
    return (string) $st->fetchColumn();
}

function owedOf(PDO $pdo, int $registrationId): int
{
    $st = $pdo->prepare('SELECT amount_owed FROM registrations WHERE id = ?');
    $st->execute([$registrationId]);
    return cents($st->fetchColumn());
}

/* ------------------------------------------------------------------ run */

try {
    /* --------------------------------------------- 1. provisioning */
    line('1. Provisioning');

    $pdo->exec('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
    $pdo->exec('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $pdo->exec('USE `' . DB_NAME . '`');

    $sql = file_get_contents(__DIR__ . '/schema.sql');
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
    check('schema.sql loads without errors', true);
    check(
        'all ' . count($expectedTables) . ' expected tables exist',
        count(array_diff($expectedTables, $tables)) === 0,
        'missing: ' . implode(', ', array_diff($expectedTables, $tables)),
    );

    /* ------------------------- 2. slot invariant (event E1, occurrence O1) */
    line('2. Slot invariant - deposits lock slots FIFO; waitlist; refund promotes');

    $e1 = insertEvent($pdo, 'Summer Camp 2027', 10_000); // deposit default $100
    $o1 = insertOccurrence($pdo, $e1, 'Week 1', 50_000, 2); // price $500, capacity 2
    $o2 = insertOccurrence($pdo, $e1, 'Week 2', 50_000, 3);

    $alice = insertProfile($pdo, 'Alice', 'Anderson');
    $bob   = insertProfile($pdo, 'Bob', 'Brown');
    $carol = insertProfile($pdo, 'Carol', 'Clark');

    $rA = insertRegistration($pdo, $alice, $o1, 50_000);
    $rB = insertRegistration($pdo, $bob, $o1, 50_000);
    $rC = insertRegistration($pdo, $carol, $o1, 50_000);

    $t   = new DateTimeImmutable('2026-12-01T10:00:00');
    $at1 = $t->format('Y-m-d H:i:s');
    $at2 = (clone $t)->add(new DateInterval('PT1S'))->format('Y-m-d H:i:s');
    $at3 = (clone $t)->add(new DateInterval('PT2S'))->format('Y-m-d H:i:s');

    recordMoney($pdo, $rA, 10_000, 'cc', null, 'TX-1', [
        ['cash', $rA, null, null, 10_000, 'deposit'],
        ['receivable', $rA, null, null, -10_000, 'deposit'],
    ], $at1);
    rebalanceOccurrence($pdo, $o1);
    check('first deposit locks slot 1', slotsOf($pdo, $o1) === [$rA => 1]);
    check('status is deposit_paid', statusOf($pdo, $rA) === 'deposit_paid');

    recordMoney($pdo, $rB, 10_000, 'cc', null, 'TX-2', [
        ['cash', $rB, null, null, 10_000, 'deposit'],
        ['receivable', $rB, null, null, -10_000, 'deposit'],
    ], $at2);
    rebalanceOccurrence($pdo, $o1);
    check('second deposit locks slot 2', slotsOf($pdo, $o1) === [$rA => 1, $rB => 2]);

    recordMoney($pdo, $rC, 10_000, 'cc', null, 'TX-3', [
        ['cash', $rC, null, null, 10_000, 'deposit'],
        ['receivable', $rC, null, null, -10_000, 'deposit'],
    ], $at3);
    rebalanceOccurrence($pdo, $o1);
    check('third deposit waitlists (capacity full)', slotsOf($pdo, $o1) === [$rA => 1, $rB => 2]);

    // Refund is the exact accounting reversal of the payment.
    recordMoney($pdo, $rA, -10_000, 'cc', null, 'TX-4-refund', [
        ['receivable', $rA, null, null, 10_000, 'deposit refunded'],
        ['cash', $rA, null, null, -10_000, 'deposit refunded'],
    ], $at3);
    rebalanceOccurrence($pdo, $o1);
    check(
        'refund below deposit releases slot; waiters promoted in canonical order',
        slotsOf($pdo, $o1) === [$rB => 1, $rC => 2],
    );
    check('refunded registration back to unpaid', statusOf($pdo, $rA) === 'unpaid');

    $st = $pdo->prepare('SELECT COUNT(*) FROM registration_status_history WHERE registration_id = ?');
    $st->execute([$rA]);
    check('status history recorded both transitions', (int) $st->fetchColumn() === 2);

    /* ------------------------- 3. voucher with per-registration cap (O3) */
    line('3. Voucher - scope, capped redemption, liability ledger');

    $e2 = insertEvent($pdo, 'Winter Retreat', 5_000); // deposit default $50
    $o3 = insertOccurrence($pdo, $e2, 'Retreat Week', 40_000, 5);

    $dave = insertProfile($pdo, 'Dave', 'Diaz');
    $rD   = insertRegistration($pdo, $dave, $o3, 40_000);
    $i1   = insertInvoice($pdo, $rD, 40_000);

    // Voucher purchased with CC: liability until redemption or expiration.
    $pdo->prepare(
        'INSERT INTO vouchers (code, face_value, balance, max_per_registration, event_id, all_occurrences, status)
         VALUES ("GIFT500", 500.00, 500.00, 150.00, ?, 1, "active")'
    )->execute([$e2]);
    $v = (int) $pdo->lastInsertId();
    postLedger($pdo, [
        ['cash', null, null, $v, 50_000, 'voucher purchase'],
        ['voucher_liability', null, null, $v, -50_000, 'voucher purchase'],
    ]);

    $applier = new VoucherApplier();
    check(
        'voucher applicable to an occurrence of its event',
        $applier->isApplicableToOccurrence('active', null, $e2, true, [], $e2, $o3, date('c')) === true,
    );
    check(
        'voucher NOT applicable to another event',
        // Voucher GIFT500 is scoped to $e2; target occurrence $o1 belongs to $e1.
        $applier->isApplicableToOccurrence('active', null, $e2, true, [], $e1, $o1, date('c')) === false,
    );

    $applied = $applier->computeAppliedAmount(50_000, 40_000, 15_000);
    check('per-registration cap binds (min of balance, remaining, cap)', $applied === 15_000, "applied=" . money($applied));

    $pdo->beginTransaction();
    $pdo->prepare('UPDATE vouchers SET balance = balance - ? WHERE id = ?')->execute([money($applied), $v]);
    $pdo->prepare('INSERT INTO voucher_invoices (voucher_id, invoice_id, amount_applied) VALUES (?, ?, ?)')
        ->execute([$v, $i1, money($applied)]);
    $pdo->commit();

    recordMoney($pdo, $rD, $applied, 'voucher', $i1, 'VCH-1', [
        ['voucher_liability', $rD, $i1, $v, $applied, 'voucher redemption'],
        ['receivable', $rD, $i1, null, -$applied, 'voucher redemption'],
    ]);
    rebalanceOccurrence($pdo, $o3);
    check(
        'voucher credit counts toward the deposit (slot locked)',
        slotsOf($pdo, $o3) === [$rD => 1] && statusOf($pdo, $rD) === 'deposit_paid',
    );
    check('voucher balance reduced to 350.00', cents($pdo->query("SELECT balance FROM vouchers WHERE id = $v")->fetchColumn()) === 35_000);

    // Remainder by CC: the uncovered amount stays payable by the registrant.
    recordMoney($pdo, $rD, 25_000, 'cc', $i1, 'TX-5', [
        ['cash', $rD, $i1, null, 25_000, 'balance'],
        ['receivable', $rD, $i1, null, -25_000, 'balance'],
    ]);
    check('registration fully_paid after remainder', statusOf($pdo, $rD) === 'fully_paid');

    $inv = $pdo->query("SELECT status, amount_paid FROM invoices WHERE id = $i1")->fetch();
    check('invoice settled (400.00 / 400.00)', $inv['status'] === 'paid' && cents($inv['amount_paid']) === 40_000);

    /* ------------------------- 4. discount codes and conditions */
    line('4. Discount codes - sibling, multi-week, manual approval');

    $eval     = new DiscountConditionEvaluator($pdo);
    $discCalc = new DiscountCalculator();

    // D1: SIB10 - 10% for siblings of a registered camper (event E2).
    $pdo->prepare(
        'INSERT INTO discounts (code, name, discount_type, discount_value, event_id, all_occurrences)
         VALUES ("SIB10", "Sibling 10%", "percent", 10, ?, 1)'
    )->execute([$e2]);
    $d1 = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO discount_conditions (discount_id, condition_type) VALUES (?, "sibling_registration")')
        ->execute([$d1]);

    $marge  = insertProfile($pdo, 'Marge', 'Miller');
    $sue    = insertProfile($pdo, 'Sue', 'Miller');
    $sal    = insertProfile($pdo, 'Sal', 'Miller');
    $ursula = insertProfile($pdo, 'Ursula', 'Unrelated');

    $pdo->prepare('INSERT INTO profile_links (master_profile_id, slave_profile_id) VALUES (?, ?)')
        ->execute([$marge, $sue]);
    $pdo->prepare('INSERT INTO profile_links (master_profile_id, slave_profile_id) VALUES (?, ?)')
        ->execute([$marge, $sal]);

    insertRegistration($pdo, $sue, $o3, 40_000); // Sue registered for O3

    check('sibling condition TRUE for sibling of a registered camper', $eval->siblingRegistration($sal, $o3) === true);
    check('sibling condition FALSE for unlinked profile', $eval->siblingRegistration($ursula, $o3) === false);

    $rSal = insertRegistration($pdo, $sal, $o3, 40_000);
    $newOwed = $discCalc->owedCents(40_000, [['type' => 'percent', 'value' => 10]]);
    check('10% of a 400.00 base -> owed 360.00', $newOwed === 36_000);

    $pdo->prepare(
        'INSERT INTO registration_discounts (registration_id, discount_id, status, applied_amount)
         VALUES (?, ?, "applied", ?)'
    )->execute([$rSal, $d1, money(4_000)]);
    $pdo->prepare('UPDATE registrations SET amount_owed = ? WHERE id = ?')->execute([money($newOwed), $rSal]);
    $pdo->prepare('UPDATE discounts SET uses = uses + 1 WHERE id = ?')->execute([$d1]);
    postLedger($pdo, [
        ['discount', $rSal, null, null, 4_000, 'SIB10 applied'],
        ['receivable', $rSal, null, null, -4_000, 'SIB10 applied'],
    ]);
    check('amount_owed reduced by the discount', owedOf($pdo, $rSal) === 36_000);

    // D2: TWO5 - $50 multi-week (event E1): needs another occurrence registration.
    $pdo->prepare(
        'INSERT INTO discounts (code, name, discount_type, discount_value, event_id, all_occurrences)
         VALUES ("TWO5", "Multi-week $50", "amount", 50, ?, 1)'
    )->execute([$e1]);
    $d2 = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO discount_conditions (discount_id, condition_type) VALUES (?, "other_occurrence_registration")')
        ->execute([$d2]);

    // Alice is already registered for O1; register her for O2.
    $rA2 = insertRegistration($pdo, $alice, $o2, 50_000);
    check('multi-week TRUE when another occurrence of the same event is registered', $eval->otherOccurrenceRegistration($alice, $o2) === true);
    check('multi-week FALSE for a single-occurrence profile', $eval->otherOccurrenceRegistration($dave, $o3) === false);

    $newOwedA2 = $discCalc->owedCents(50_000, [['type' => 'amount', 'value' => 5_000]]);
    $pdo->prepare(
        'INSERT INTO registration_discounts (registration_id, discount_id, status, applied_amount)
         VALUES (?, ?, "applied", ?)'
    )->execute([$rA2, $d2, money(5_000)]);
    $pdo->prepare('UPDATE registrations SET amount_owed = ? WHERE id = ?')->execute([money($newOwedA2), $rA2]);
    $pdo->prepare('UPDATE discounts SET uses = uses + 1 WHERE id = ?')->execute([$d2]);
    postLedger($pdo, [
        ['discount', $rA2, null, null, 5_000, 'TWO5 applied'],
        ['receivable', $rA2, null, null, -5_000, 'TWO5 applied'],
    ]);
    check('multi-week discount reduces owed to 450.00', owedOf($pdo, $rA2) === 45_000);

    // D3: ADMIN25 - 25% requiring manual registrar approval (event E1).
    $pdo->prepare(
        'INSERT INTO discounts (code, name, discount_type, discount_value, event_id, all_occurrences)
         VALUES ("ADMIN25", "Registrar 25%", "percent", 25, ?, 1)'
    )->execute([$e1]);
    $d3 = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO discount_conditions (discount_id, condition_type) VALUES (?, "manual_approval")')
        ->execute([$d3]);

    $rB2 = insertRegistration($pdo, $bob, $o2, 50_000);
    $pdo->prepare(
        'INSERT INTO registration_discounts (registration_id, discount_id, status)
         VALUES (?, ?, "pending_approval")'
    )->execute([$rB2, $d3]);
    check('pending approval does NOT reduce owed yet', owedOf($pdo, $rB2) === 50_000);

    // Registrar account (Marge) approves.
    $pdo->prepare('INSERT INTO accounts (profile_id, username, password_hash) VALUES (?, "marge", "test-hash")')
        ->execute([$marge]);
    $acct = (int) $pdo->lastInsertId();

    $newOwedB2 = $discCalc->owedCents(50_000, [['type' => 'percent', 'value' => 25]]);
    $pdo->prepare(
        'UPDATE registration_discounts
            SET status = "applied", approved_by_account_id = ?, approved_at = NOW(), applied_amount = ?
          WHERE registration_id = ? AND discount_id = ?'
    )->execute([$acct, money(12_500), $rB2, $d3]);
    $pdo->prepare('UPDATE registrations SET amount_owed = ? WHERE id = ?')->execute([money($newOwedB2), $rB2]);
    $pdo->prepare('UPDATE discounts SET uses = uses + 1 WHERE id = ?')->execute([$d3]);
    postLedger($pdo, [
        ['discount', $rB2, null, null, 12_500, 'ADMIN25 approved'],
        ['receivable', $rB2, null, null, -12_500, 'ADMIN25 approved'],
    ]);
    check('approval reduces owed to 375.00', owedOf($pdo, $rB2) === 37_500);

    /* ------------------------- 5. global invariants */
    line('5. Global invariants');

    $sum = cents($pdo->query('SELECT COALESCE(SUM(amount), 0) FROM ledger_entries')->fetchColumn());
    check('ledger sums to zero (every event balanced)', $sum === 0, 'sum=' . money($sum));

    $liabilityNet   = cents($pdo->query("SELECT COALESCE(SUM(amount), 0) FROM ledger_entries WHERE entry_type = 'voucher_liability'")->fetchColumn());
    $activeBalances = cents($pdo->query("SELECT COALESCE(SUM(balance), 0) FROM vouchers WHERE status = 'active'")->fetchColumn());
    check(
        'voucher liability net equals negative of outstanding balances',
        $liabilityNet === -$activeBalances,
        "net=" . money($liabilityNet) . ' outstanding=' . money($activeBalances),
    );

    $canonicalOk = true;
    $detail      = '';
    foreach ($pdo->query('SELECT id, capacity FROM occurrences')->fetchAll() as $occ) {
        $expected = (new SlotAllocator())->allocate((int) $occ['capacity'], fetchRegistrations($pdo, (int) $occ['id']));
        $actual   = slotsOf($pdo, (int) $occ['id']);
        if ($expected !== $actual) {
            $canonicalOk = false;
            $detail      = "occurrence {$occ['id']}: expected " . json_encode($expected) . ' got ' . json_encode($actual);
            break;
        }
    }
    check('stored slot numbers match the canonical assignment on every occurrence', $canonicalOk, $detail);

    $badInvoices = (int) $pdo->query(
        "SELECT COUNT(*) FROM invoices i
           JOIN registrations r ON r.id = i.registration_id
          WHERE r.status = 'fully_paid' AND (i.status <> 'paid' OR i.amount_paid < i.amount_due)"
    )->fetchColumn();
    check('every fully-paid registration has a settled invoice', $badInvoices === 0);

    finish();
} catch (Throwable $e) {
    line('[FATAL] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    finish('unhandled exception (see [FATAL] line above)');
}
