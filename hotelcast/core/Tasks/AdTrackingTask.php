<?php
declare(strict_types=1);

/** 2.10.9 Ad tracking: every 15 minutes, retry plan payments that could not reach GA4 / Meta (core/AdTracking.php). */
final class AdTrackingTask implements Task
{
    public function interval(): int
    {
        return 900;
    }

    public function run(): array
    {
        return ['sent' => AdTracking::retry(50)];
    }
}
