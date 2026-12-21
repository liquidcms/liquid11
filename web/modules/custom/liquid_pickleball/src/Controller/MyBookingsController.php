<?php

declare(strict_types=1);

namespace Drupal\liquid_pickleball\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\liquid_pickleball\BookingWindow;
use Drupal\liquid_pickleball\Entity\CourtBooking;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * /pickleball: the signed-in member's court booking requests.
 */
class MyBookingsController extends ControllerBase {

  protected BookingWindow $window;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $instance = parent::create($container);
    $instance->window = $container->get('liquid_pickleball.window');
    return $instance;
  }

  public function page(): array {
    $uid = (int) $this->currentUser()->id();
    $today = $this->window->today();
    $config = $this->config('liquid_pickleball.settings');

    $build['intro'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Pre-book courts here and the booker grabs them the moment RA opens booking: @time, @days days before the date. You can change or cancel a request until just before then.', [
        '@time' => (new \DateTimeImmutable('2000-01-01 ' . $config->get('open_time')))->format('g:i A'),
        '@days' => (int) $config->get('open_days_before'),
      ]),
    ];

    $add = Url::fromRoute('entity.court_booking.add_form');
    if ($add->access()) {
      $build['add'] = [
        '#type' => 'link',
        '#title' => $this->t('Request courts'),
        '#url' => $add,
        '#attributes' => ['class' => ['button', 'button--primary', 'btn', 'btn-primary']],
        '#prefix' => '<p>',
        '#suffix' => '</p>',
      ];
    }

    $build['upcoming_heading'] = [
      '#type' => 'html_tag',
      '#tag' => 'h2',
      '#value' => $this->t('Upcoming'),
      '#attributes' => ['class' => ['pickleball-bookings-heading']],
    ];
    $build['upcoming'] = [
      '#type' => 'table',
      '#attributes' => ['class' => ['pickleball-bookings']],
      '#header' => $this->header(),
      '#rows' => $this->rows($this->load($uid, $today, '>=', 'ASC')),
      '#empty' => $this->t('No upcoming court bookings.'),
    ];

    $past = $this->load($uid, $today, '<', 'DESC', 20);
    if ($past) {
      $build['past'] = [
        '#type' => 'details',
        '#title' => $this->t('Past'),
        'table' => [
          '#type' => 'table',
          '#attributes' => ['class' => ['pickleball-bookings']],
          '#header' => $this->header(FALSE),
          '#rows' => $this->rows($past, FALSE),
        ],
      ];
    }

    // Edit links and the date range depend on the clock.
    $build['#attached']['library'][] = 'liquid_pickleball/bookings';
    $build['#cache'] = ['max-age' => 0, 'contexts' => ['user']];
    return $build;
  }

  /**
   * @return \Drupal\liquid_pickleball\Entity\CourtBooking[]
   */
  protected function load(int $uid, string $today, string $op, string $dir, ?int $limit = NULL): array {
    $storage = $this->entityTypeManager()->getStorage('court_booking');
    $query = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('uid', $uid)
      ->condition('booking_date', $today, $op)
      ->sort('booking_date', $dir)
      ->sort('start_time', 'ASC');
    if ($limit) {
      $query->range(0, $limit);
    }
    return $storage->loadMultiple($query->execute());
  }

  protected function header(bool $upcoming = TRUE): array {
    $header = [
      $this->t('Date'),
      $this->t('Time'),
      $this->t('Courts'),
      $this->t('Status'),
    ];
    if ($upcoming) {
      $header[] = $this->t('Booker tries');
      $header[] = $this->t('Operations');
    }
    return $header;
  }

  /**
   * @param \Drupal\liquid_pickleball\Entity\CourtBooking[] $bookings
   */
  protected function rows(array $bookings, bool $upcoming = TRUE): array {
    $rows = [];
    foreach ($bookings as $booking) {
      $status = CourtBooking::STATUSES[$booking->getStatus()] ?? $booking->getStatus();
      $result = trim((string) $booking->get('result')->value);
      $row = [
        $booking->formatDate(),
        $booking->formatTimeRange(),
        $booking->formatCourts(),
        $result !== '' ? $status . ': ' . $result : $status,
      ];
      if ($upcoming) {
        $links = [];
        if ($booking->access('update')) {
          $links['edit'] = ['title' => $this->t('Change'), 'url' => $booking->toUrl('edit-form')];
        }
        if ($booking->access('delete')) {
          $links['delete'] = ['title' => $this->t('Cancel'), 'url' => $booking->toUrl('delete-form')];
        }
        $row[] = $booking->getStatus() === 'requested'
          ? $this->window->runFor($booking->getDate())->format('D, M j, g:i A')
          : '';
        $row[] = $links
          ? ['data' => ['#type' => 'operations', '#links' => $links]]
          : $this->t('Locked');
      }
      $rows[] = $row;
    }
    return $rows;
  }

}
