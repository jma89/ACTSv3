<?php

declare(strict_types=1);

namespace Acts\Tests\Integration\Support;

use PDO;

/**
 * Naive schema loader shared by the integration test classes.
 *
 * Strips "--" comments and splits on ";" - adequate for the reference DDL in
 * db/schema.sql (no string literal contains either). Production provisioning
 * will move to doctrine/migrations generated from that file (handover, known
 * loose ends); this stays test-only.
 *
 * Drops and recreates the database, so every class starts from a clean schema
 * and runs are repeatable regardless of class order.
 */
final class SchemaLoader
{
    public const DATABASE = 'acts_v3';

    public static function provision(PDO $pdo, string $schemaPath): void
    {
        $pdo->exec('DROP DATABASE IF EXISTS `' . self::DATABASE . '`');
        $pdo->exec('CREATE DATABASE `' . self::DATABASE . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $pdo->exec('USE `' . self::DATABASE . '`');

        $sql = file_get_contents($schemaPath);
        if ($sql === false) {
            throw new \RuntimeException("cannot read schema file: {$schemaPath}");
        }

        $cleaned = preg_replace('/--.*$/m', '', $sql); // no string literal in the DDL contains "--"
        foreach (array_filter(array_map('trim', explode(';', $cleaned))) as $statement) {
            $pdo->exec($statement);
        }
    }
}
