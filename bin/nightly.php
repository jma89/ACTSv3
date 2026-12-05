<?php

declare(strict_types=1);

/**
 * ACTS v3 nightly jobs (docs/slot-waitlist-payments.md, sections 2 + 4):
 *
 *   1. Voucher expiration - active vouchers past expires_at flip to 'expired'
 *      and post the liability → revenue movement
 *      (`voucher_liability +B / revenue -B`) - VoucherService::expireOverdue().
 *   2. Slot-rebalance sweep over every occurrence -
 *      SlotRepository::rebalanceAll(): heals out-of-band drift (manual edits,
 *      failed transactions); a no-op when state is correct.
 *
 * Thin wiring only - all logic lives in tested application/persistence code
 * (tests/Integration/NightlyJobsTest.php). Run where MariaDB is reachable
 * (the host), e.g. from the sandbox root:  php\php.exe ACTSv3\bin\nightly.php
 *
 * DB connection: ACTS_DB_HOST / ACTS_DB_USER / ACTS_DB_PASSWORD env vars
 * (defaults 127.0.0.1 / root / empty, matching the test harness; switch to a
 * dedicated app user when provisioning creates one).
 */

require __DIR__ . '/../vendor/autoload.php';

use Acts\Application\VoucherService;
use Acts\Persistence\SlotRepository;

$host = getenv('ACTS_DB_HOST') ?: '127.0.0.1';
$user = getenv('ACTS_DB_USER') ?: 'root';
$pass = (string) (getenv('ACTS_DB_PASSWORD') ?: '');

try {
    $pdo = new PDO("mysql:host={$host};port=3306;dbname=acts_v3;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (PDOException $e) {
    fwrite(STDERR, 'nightly: cannot connect to MariaDB: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

try {
    $expired = (new VoucherService($pdo))->expireOverdue();
    $swept   = (new SlotRepository($pdo))->rebalanceAll();
} catch (Throwable $e) {
    fwrite(STDERR, 'nightly: job failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

printf('nightly: expired %d voucher(s); rebalanced %d occurrence(s)%s', $expired, count($swept), PHP_EOL);
exit(0);
