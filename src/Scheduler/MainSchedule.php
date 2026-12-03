<?php

declare(strict_types=1);

namespace App\Scheduler;

use App\Message\PurgeStaleData;
use App\Message\ReleaseOrphanReservations;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Run with: php bin/console messenger:consume scheduler_main async.
 */
#[AsSchedule('main')]
final class MainSchedule implements ScheduleProviderInterface
{
    public function __construct(private readonly CacheInterface $cache)
    {
    }

    public function getSchedule(): Schedule
    {
        return (new Schedule())
            ->add(RecurringMessage::every('1 minute', new ReleaseOrphanReservations()))
            ->add(RecurringMessage::cron('30 3 * * *', new PurgeStaleData(), new \DateTimeZone('UTC')))
            ->stateful($this->cache)
            ->processOnlyLastMissedRun(true);
    }
}
