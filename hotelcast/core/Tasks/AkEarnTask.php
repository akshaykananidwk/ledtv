<?php
declare(strict_types=1);

/**
 * 2.10.5 AK Earn: every 15 minutes, retry events that could not reach https://earn.akdwk.in (network, 5xx, 429).
 * Queued events are kept 7 days (core/AkEarn.php).
 */
final class AkEarnTask implements Task
{
    public function interval(): int
    {
        return 900;
    }

    public function run(): array
    {
        if (!AkEarn::enabled() || !AkEarn::queue()) {
            return ['sent' => 0];
        }
        return ['sent' => AkEarn::flushQueue(100), 'left' => count(AkEarn::queue())];
    }
}
