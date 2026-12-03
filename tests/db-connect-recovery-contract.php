<?php
declare(strict_types=1);

// #2327: behavioral contract for the bounded PDO connect recovery. No real
// database, credentials or SQL; connection attempts are simulated closures.

require_once __DIR__ . '/../config/db_connect_recovery.php';

function db_recovery_contract_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException("DB CONNECT RECOVERY CONTRACT FAILED: {$message}");
    }
}

function db_recovery_contract_error(string $state, int $code): PDOException
{
    $error = new PDOException('private message', 0);
    $error->errorInfo = [$state, $code, 'private detail'];
    return $error;
}

/** @return array{0:mixed,1:int,2:list<int>} */
function db_recovery_contract_run(PDOException $error, int $failures, ?callable $jitter = null): array
{
    $tries = 0;
    $waits = [];
    $result = null;
    try {
        $result = brvtal_db_connect_with_recovery(
            static function () use (&$tries, $error, $failures): string {
                $tries++;
                if ($tries <= $failures) {
                    throw $error;
                }
                return 'ready';
            },
            static function (int $delay) use (&$waits): void { $waits[] = $delay; },
            $jitter ?? static fn(int $max): int => 0
        );
    } catch (PDOException) {
        $result = 'failed';
    }
    return [$result, $tries, $waits];
}

// Shared hosting rejects bursts with HY000/1226 (max_user_connections).
[$result, $tries, $waits] = db_recovery_contract_run(db_recovery_contract_error('HY000', 1226), 2);
db_recovery_contract_assert($result === 'ready' && $tries === 3 && $waits === [100000, 250000],
    'per-account connection limit 1226 must be recovered with backoff');

foreach ([1040, 1203, 2002, 2003, 2006, 2013] as $code) {
    [$result, $tries] = db_recovery_contract_run(db_recovery_contract_error('HY000', $code), 1);
    db_recovery_contract_assert($result === 'ready' && $tries === 2, "transient code {$code} is recovered");
}

[$result, $tries, $waits] = db_recovery_contract_run(db_recovery_contract_error('HY000', 1226), 99);
db_recovery_contract_assert($result === 'failed' && $tries === 4 && $waits === [100000, 250000, 600000],
    'recovery is bounded to three retries');

[, , $waits] = db_recovery_contract_run(db_recovery_contract_error('HY000', 1226), 99,
    static fn(int $max): int => $max * 10);
db_recovery_contract_assert($waits === [150000, 375000, 900000] && array_sum($waits) <= 1500000,
    'jitter is clamped to half of each base delay');

foreach ([['28000', 1045], ['HY000', 1045], ['42000', 1064], ['HY000', 0], ['08S01', 9999]] as [$state, $code]) {
    [$result, $tries, $waits] = db_recovery_contract_run(db_recovery_contract_error($state, $code), 1);
    db_recovery_contract_assert($result === 'failed' && $tries === 1 && $waits === [],
        "non-transient {$state}/{$code} is never retried");
}

$source = (string)file_get_contents(__DIR__ . '/../config/db_connect_recovery.php');
db_recovery_contract_assert(!str_contains($source, 'errorInfo[2]') && !str_contains($source, 'getMessage()'),
    'recovery never reads or logs driver messages');

echo "BRVTAL DB connect recovery contract tests passed.\n";
