<?php
declare(strict_types=1);

/**
 * Only the initial connection is eligible for recovery. A query, transaction
 * or mutation must never be executed from this helper or replayed after failure.
 */

/** Backoff base delays (µs) before each retry; jitter adds up to 50% of each. */
const BRVTAL_DB_CONNECT_RETRY_DELAYS_US = [100000, 250000, 600000];

/**
 * @return array{0:string,1:int}|null SQLSTATE and driver code, never the message.
 */
function brvtal_db_connect_failure_codes(Throwable $error): ?array
{
    if (!$error instanceof PDOException || !is_array($error->errorInfo)) {
        return null;
    }
    $sqlState = $error->errorInfo[0] ?? null;
    $rawDriverCode = $error->errorInfo[1] ?? null;
    if (!is_string($sqlState)
        || (!is_int($rawDriverCode) && !(is_string($rawDriverCode) && ctype_digit($rawDriverCode)))) {
        return null;
    }
    return [$sqlState, (int)$rawDriverCode];
}

function brvtal_db_transient_connect_failure(Throwable $error): bool
{
    $codes = brvtal_db_connect_failure_codes($error);
    if ($codes === null) {
        return false;
    }
    [$sqlState, $driverCode] = $codes;

    // Only recognized MySQL/MariaDB connection or saturation failures.
    // 1226 is the per-account MAX_USER_CONNECTIONS limit used by shared hosting
    // (#2327); 1040/1203 are server/user saturation; 2002/2003/2006/2013 network.
    // Invalid credentials, unknown failures and SQL/query errors are never retried.
    return in_array($sqlState, ['HY000', '08001', '08004', '08S01'], true)
        && in_array($driverCode, [1040, 1203, 1226, 2002, 2003, 2006, 2013], true);
}

/**
 * @template T
 * @param callable():T $connect Connection establishment ONLY; no SQL.
 * @param null|callable(int):void $wait Safe test injection of microsecond delay.
 * @param null|callable(int):int $jitter Safe test injection: extra µs in [0, max].
 * @return T
 */
function brvtal_db_connect_with_recovery(callable $connect, ?callable $wait = null, ?callable $jitter = null): mixed
{
    $attempt = 0;
    while (true) {
        try {
            return $connect();
        } catch (Throwable $error) {
            if (!brvtal_db_transient_connect_failure($error)
                || $attempt >= count(BRVTAL_DB_CONNECT_RETRY_DELAYS_US)) {
                throw $error;
            }
            // Bounded, jittered backoff so parallel admin requests that hit the
            // per-account connection limit do not retry in lockstep.
            $base = BRVTAL_DB_CONNECT_RETRY_DELAYS_US[$attempt];
            $maxJitter = intdiv($base, 2);
            $extra = $jitter === null ? random_int(0, $maxJitter) : $jitter($maxJitter);
            $delay = $base + max(0, min($maxJitter, (int)$extra));
            $attempt++;
            if (function_exists('brvtal_log')) {
                [$sqlState, $driverCode] = brvtal_db_connect_failure_codes($error) ?? ['', 0];
                brvtal_log('DB_CONNECT_RETRY', 'Transient DB connection failure; bounded recovery', [
                    'phase' => 'connect',
                    'code' => 'DB_CONNECT_RETRY',
                    'attempt' => $attempt,
                    'sqlstate' => $sqlState,
                    'driver_code' => $driverCode,
                ]);
            }
            if ($wait === null) {
                usleep($delay);
            } else {
                $wait($delay);
            }
        }
    }
}
