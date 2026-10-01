<?php
// ============================================================
//  Documate — throttling for the expensive actions
// ============================================================
//  Exporting a log, backing up the database or running the archive
//  cleanup each read a lot and write a file. Clicking them over and
//  over — by accident or on purpose — is the cheapest way to tie this
//  server in knots, so each one is capped per signed-in user.
//
//  The count lives in the session: it is per user, costs no query, and
//  is gone when they sign out. It is a guard against hammering, not a
//  security boundary, and the actions behind it already require a login.
// ============================================================

/**
 * Record one use of $action and say whether it is allowed.
 *
 * @param int $limit   how many uses are allowed inside the window
 * @param int $seconds how long the window is
 * @return array{ok:bool, retry_after:int}
 */
function rateLimitHit(string $action, int $limit = 5, int $seconds = 60): array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return ['ok' => true, 'retry_after' => 0];   // no session, nothing to count
    }

    $now = time();
    $bucket = $_SESSION['rate_limit'][$action] ?? [];
    // Drop the uses that have aged out of the window.
    $bucket = array_values(array_filter($bucket, static fn($at) => $at > $now - $seconds));

    if (count($bucket) >= $limit) {
        $_SESSION['rate_limit'][$action] = $bucket;
        return ['ok' => false, 'retry_after' => max(1, ($bucket[0] + $seconds) - $now)];
    }

    $bucket[] = $now;
    $_SESSION['rate_limit'][$action] = $bucket;
    return ['ok' => true, 'retry_after' => 0];
}

/** "in 30 seconds" / "in a minute", for the message shown to the user. */
function rateLimitWait(int $seconds): string
{
    if ($seconds >= 60) {
        $minutes = (int) ceil($seconds / 60);
        return $minutes === 1 ? 'in a minute' : "in $minutes minutes";
    }
    return 'in ' . max(1, $seconds) . ' seconds';
}
