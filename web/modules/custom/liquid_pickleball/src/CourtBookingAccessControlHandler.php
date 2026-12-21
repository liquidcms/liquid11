<?php

declare(strict_types=1);

namespace Drupal\liquid_pickleball;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Own/any permissions. Members can change or delete their own request only
 * while it is waiting and before the lock ahead of the booker run that will
 * handle it; "any" permissions ignore both.
 */
class CourtBookingAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    $verb = match ($operation) {
      'view' => 'view',
      'update' => 'edit',
      'delete' => 'delete',
      default => NULL,
    };
    if (!$verb) {
      return AccessResult::neutral();
    }
    $any = AccessResult::allowedIfHasPermission($account, "$verb any court bookings");
    if ($any->isAllowed()) {
      return $any;
    }

    /** @var \Drupal\liquid_pickleball\Entity\CourtBooking $entity */
    $is_owner = (int) $entity->getOwnerId() === (int) $account->id();
    $result = AccessResult::allowedIf($is_owner && $account->hasPermission("$verb own court bookings"))
      ->cachePerPermissions()
      ->cachePerUser()
      ->addCacheableDependency($entity);

    if ($verb !== 'view' && $result->isAllowed()) {
      /** @var \Drupal\liquid_pickleball\BookingWindow $window */
      $window = \Drupal::service('liquid_pickleball.window');
      $date = $entity->getDate();
      $time = $entity->getStartTime();
      $open = $date !== '' && $time !== '' && $entity->getStatus() === 'requested'
        && $window->now() < $window->locksAt($date)
        && $window->isBookable($date, $time);
      $result = AccessResult::allowedIf($open)
        ->andIf($result)
        // Access flips at the lock.
        ->setCacheMaxAge($open ? $window->secondsUntilLock($date) : 0);
    }
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::allowedIfHasPermission($account, 'create court bookings');
  }

}
