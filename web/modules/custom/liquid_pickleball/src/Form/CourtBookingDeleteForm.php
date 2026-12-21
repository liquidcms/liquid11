<?php

declare(strict_types=1);

namespace Drupal\liquid_pickleball\Form;

use Drupal\Core\Entity\ContentEntityDeleteForm;
use Drupal\Core\Url;

/**
 * Deletes a request and goes back to the member's bookings page.
 */
class CourtBookingDeleteForm extends ContentEntityDeleteForm {

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Cancel the court booking request for %label?', ['%label' => $this->entity->label()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Cancel request');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return $this->backUrl();
  }

  /**
   * {@inheritdoc}
   */
  protected function getRedirectUrl(): Url {
    return $this->backUrl();
  }

  /**
   * {@inheritdoc}
   */
  protected function getDeletionMessage() {
    return $this->t('Court booking request %label cancelled.', ['%label' => $this->entity->label()]);
  }

  protected function backUrl(): Url {
    $own = (int) $this->entity->getOwnerId() === (int) $this->currentUser()->id();
    return ($own || !$this->currentUser()->hasPermission('administer court bookings'))
      ? Url::fromRoute('liquid_pickleball.my_bookings')
      : Url::fromRoute('entity.court_booking.collection');
  }

}
