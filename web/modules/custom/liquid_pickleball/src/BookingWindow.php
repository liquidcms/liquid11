<?php

declare(strict_types=1);

namespace Drupal\liquid_pickleball;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * When requests can be made, and when the booker will act on them.
 *
 * RA opens booking for a day at a set time a set number of days before
 * (9:00 AM, 3 days prior). The booker runs every day at that same time and
 * books every waiting request whose day is open by then. So a request is
 * handled at the first run that is both after the day opens and far enough
 * from now that the request is in before the lock. Members can pre-book up
 * to a set number of days ahead, and change a request until that lock.
 *
 * All times are Ottawa wall-clock time, whatever the site or user timezone.
 */
class BookingWindow {

  public const TIMEZONE = 'America/Toronto';

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
  ) {}

  /**
   * The timezone the RA Centre runs on.
   */
  public function timezone(): \DateTimeZone {
    return new \DateTimeZone(self::TIMEZONE);
  }

  /**
   * The current time, in Ottawa.
   */
  public function now(): \DateTimeImmutable {
    return (new \DateTimeImmutable('@' . $this->time->getCurrentTime()))
      ->setTimezone($this->timezone());
  }

  /**
   * Today's date (Y-m-d), in Ottawa.
   */
  public function today(): string {
    return $this->now()->format('Y-m-d');
  }

  /**
   * When RA opens booking for a date (Y-m-d).
   */
  public function opensAt(string $date): \DateTimeImmutable {
    $days = (int) $this->config()->get('open_days_before');
    return $this->runOn($date)->modify("-$days days");
  }

  /**
   * When a slot starts: a date (Y-m-d) and time ('HH:MM').
   */
  public function startsAt(string $date, string $time): \DateTimeImmutable {
    return new \DateTimeImmutable("$date $time", $this->timezone());
  }

  /**
   * The next booker run that a request made now would still be in time for.
   */
  public function nextRun(): \DateTimeImmutable {
    $run = $this->runOn($this->today());
    while ($this->lockFor($run) <= $this->now()) {
      $run = $run->modify('+1 day');
    }
    return $run;
  }

  /**
   * The booker run that will handle a waiting request for a date (Y-m-d).
   */
  public function runFor(string $date): \DateTimeImmutable {
    return max($this->opensAt($date), $this->nextRun());
  }

  /**
   * When requests for a date (Y-m-d) stop taking changes.
   */
  public function locksAt(string $date): \DateTimeImmutable {
    return $this->lockFor($this->runFor($date));
  }

  /**
   * Whether a slot can be requested now: the booker gets to it before it
   * starts, and it is within the pre-booking limit.
   */
  public function isBookable(string $date, string $time): bool {
    return $date <= $this->latestDate()
      && $this->runFor($date) < $this->startsAt($date, $time);
  }

  /**
   * Seconds until requests for a date lock (0 once locked).
   */
  public function secondsUntilLock(string $date): int {
    return max(0, $this->locksAt($date)->getTimestamp() - $this->now()->getTimestamp());
  }

  /**
   * The first date (Y-m-d) worth offering: the day of the next run.
   *
   * Slots on that day that start before the run are refused on submit.
   */
  public function earliestDate(): string {
    return $this->nextRun()->format('Y-m-d');
  }

  /**
   * The last date (Y-m-d) members can pre-book.
   */
  public function latestDate(): string {
    $days = (int) $this->config()->get('max_days_ahead');
    return (new \DateTimeImmutable($this->today(), $this->timezone()))
      ->modify("+$days days")
      ->format('Y-m-d');
  }

  /**
   * The booker run time on a date (Y-m-d).
   */
  protected function runOn(string $date): \DateTimeImmutable {
    return new \DateTimeImmutable($date . ' ' . $this->config()->get('open_time'), $this->timezone());
  }

  /**
   * The lock before a run.
   */
  protected function lockFor(\DateTimeImmutable $run): \DateTimeImmutable {
    $minutes = (int) $this->config()->get('lock_minutes');
    return $run->modify("-$minutes minutes");
  }

  protected function config() {
    return $this->configFactory->get('liquid_pickleball.settings');
  }

}
