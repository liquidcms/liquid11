<?php

declare(strict_types=1);

namespace Drupal\liquid_pickleball\Form;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\liquid_pickleball\BookingWindow;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Add/edit a court booking request.
 *
 * Members see date, time and courts. Admins also see member, hours, status
 * and result, and are not held to the booking window.
 */
class CourtBookingForm extends ContentEntityForm {

  protected BookingWindow $window;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $instance = parent::create($container);
    $instance->window = $container->get('liquid_pickleball.window');
    return $instance;
  }

  protected function isAdmin(): bool {
    return $this->currentUser()->hasPermission('administer court bookings');
  }

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    $admin = $this->isAdmin();

    foreach (['uid', 'hours', 'status', 'result'] as $name) {
      if (isset($form[$name])) {
        $form[$name]['#access'] = $admin;
      }
    }

    $min = $this->window->earliestDate();
    $max = $this->window->latestDate();
    $element = &$form['booking_date']['widget'][0]['value'];
    if (!$admin) {
      // The browser's date picker greys out days outside the window.
      $element['#attributes']['min'] = $min;
      $element['#attributes']['max'] = $max;
    }
    $config = $this->config('liquid_pickleball.settings');
    $form['booking_date']['widget'][0]['#description'] = $this->t('You can pre-book @min to @max. RA opens each day at @time, @days days before, and the booker books it then.', [
      '@time' => (new \DateTimeImmutable('2000-01-01 ' . $config->get('open_time')))->format('g:i A'),
      '@days' => (int) $config->get('open_days_before'),
      '@min' => (new \DateTimeImmutable($min))->format('D, M j'),
      '@max' => (new \DateTimeImmutable($max))->format('D, M j'),
    ]);

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): EntityInterface {
    /** @var \Drupal\liquid_pickleball\Entity\CourtBooking $entity */
    $entity = parent::validateForm($form, $form_state);
    $date = $entity->getDate();
    if ($date === '' || $form_state->hasAnyErrors()) {
      return $entity;
    }

    if (!$this->isAdmin()) {
      if ($date < $this->window->earliestDate() || $date > $this->window->latestDate()) {
        $form_state->setErrorByName('booking_date', $this->t('Pick a date from @min to @max.', [
          '@min' => (new \DateTimeImmutable($this->window->earliestDate()))->format('D, M j'),
          '@max' => (new \DateTimeImmutable($this->window->latestDate()))->format('D, M j'),
        ]));
        return $entity;
      }
      if (!$this->window->isBookable($date, $entity->getStartTime())) {
        $form_state->setErrorByName('start_time', $this->t('The booker next runs @run, after this time starts. Pick a later time or day.', [
          '@run' => $this->window->runFor($date)->format('D, M j \\a\\t g:i A'),
        ]));
        return $entity;
      }
    }

    // One member can't hold two requests that overlap in time.
    $start = $this->minutes($entity->getStartTime());
    $end = $start + 60 * $entity->getHours();
    $storage = $this->entityTypeManager->getStorage('court_booking');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', $entity->getOwnerId())
      ->condition('booking_date', $date)
      ->condition('status', ['failed', 'cancelled'], 'NOT IN');
    if (!$entity->isNew()) {
      $query->condition('id', $entity->id(), '<>');
    }
    /** @var \Drupal\liquid_pickleball\Entity\CourtBooking $other */
    foreach ($storage->loadMultiple($query->execute()) as $other) {
      $other_start = $this->minutes($other->getStartTime());
      $other_end = $other_start + 60 * $other->getHours();
      if ($start < $other_end && $other_start < $end) {
        $form_state->setErrorByName('start_time', $this->t('This overlaps your other booking on @date (@time).', [
          '@date' => $other->formatDate(),
          '@time' => $other->formatTimeRange(),
        ]));
        break;
      }
    }
    return $entity;
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $status = parent::save($form, $form_state);
    /** @var \Drupal\liquid_pickleball\Entity\CourtBooking $entity */
    $entity = $this->entity;
    $this->messenger()->addStatus($this->t('Court booking @action: %label. The booker will try for it on @run.', [
      '@action' => $status === SAVED_NEW ? $this->t('requested') : $this->t('updated'),
      '%label' => $entity->label(),
      '@run' => $this->window->runFor($entity->getDate())->format('D, M j \\a\\t g:i A'),
    ]));
    $form_state->setRedirect('liquid_pickleball.my_bookings');
    return $status;
  }

  /**
   * 'HH:MM' to minutes after midnight.
   */
  protected function minutes(string $time): int {
    [$h, $m] = array_map('intval', explode(':', $time . ':0'));
    return $h * 60 + $m;
  }

}
