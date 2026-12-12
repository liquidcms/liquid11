<?php

declare(strict_types=1);

namespace Drupal\liquid_leads\Plugin\Action;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Action\ActionBase;
use Drupal\Core\Action\Attribute\Action;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Cancels a lead's queued intro: deletes the queued Message, lead -> ready.
 */
#[Action(
  id: 'liquid_leads_cancel_intro',
  label: new TranslatableMarkup('Cancel queued intro'),
  type: 'node',
)]
class CancelIntro extends ActionBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static($configuration, $plugin_id, $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('current_user'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function execute($entity = NULL) {
    if (!$entity instanceof NodeInterface) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage('message');
    $mids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('field_lead', $entity->id())
      ->condition('field_delivery_state', 'queued')
      ->execute();
    if (!$mids) {
      // Status says queued but no message is waiting: just reset it.
      if ($entity->get('field_lead_status')->value === 'queued') {
        \Drupal::service('liquid_leads.lead_manager')->requeueable($entity, 'cancelled (no queued message found)');
        $this->messenger()->addStatus($this->t('@title had no queued email; status reset to ready.', ['@title' => $entity->label()]));
      }
      else {
        $this->messenger()->addWarning($this->t('@title has no queued email.', ['@title' => $entity->label()]));
      }
      return;
    }
    // liquid_leads_entity_delete() puts the lead back to ready with a note.
    $storage->delete($storage->loadMultiple($mids));
    $this->messenger()->addStatus($this->t('Cancelled the queued intro for @title; it is back to ready.', ['@title' => $entity->label()]));
  }

  /**
   * {@inheritdoc}
   */
  public function access($object, ?AccountInterface $account = NULL, $return_as_object = FALSE) {
    $result = AccessResult::allowedIfHasPermission($account ?? $this->currentUser, 'administer liquid leads');
    return $return_as_object ? $result : $result->isAllowed();
  }

}
