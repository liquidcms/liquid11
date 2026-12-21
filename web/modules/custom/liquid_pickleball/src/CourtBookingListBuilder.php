<?php

declare(strict_types=1);

namespace Drupal\liquid_pickleball;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;

/**
 * Admin list of every member's requests, newest dates first.
 */
class CourtBookingListBuilder extends EntityListBuilder {

  /**
   * {@inheritdoc}
   */
  protected $limit = 100;

  /**
   * {@inheritdoc}
   */
  protected function getEntityIds(): array {
    $query = $this->getStorage()->getQuery()
      ->accessCheck(TRUE)
      ->sort('booking_date', 'DESC')
      ->sort('start_time', 'ASC')
      ->sort('id', 'DESC');
    $query->pager($this->limit);
    return $query->execute();
  }

  /**
   * {@inheritdoc}
   */
  public function buildHeader(): array {
    return [
      'date' => $this->t('Date'),
      'time' => $this->t('Time'),
      'courts' => $this->t('Courts'),
      'member' => $this->t('Member'),
      'status' => $this->t('Status'),
    ] + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity): array {
    /** @var \Drupal\liquid_pickleball\Entity\CourtBooking $entity */
    return [
      'date' => $entity->formatDate(),
      'time' => $entity->formatTimeRange(),
      'courts' => $entity->formatCourts(),
      'member' => $entity->getOwner()?->getDisplayName() ?? '',
      'status' => $entity::STATUSES[$entity->getStatus()] ?? $entity->getStatus(),
    ] + parent::buildRow($entity);
  }

}
