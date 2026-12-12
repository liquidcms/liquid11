<?php

declare(strict_types=1);

namespace Drupal\liquid_leads\Plugin\Action;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Action\ActionBase;
use Drupal\Core\Action\Attribute\Action;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\liquid_leads\LeadManager;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Manual unsubscribe: suppresses every contact address of the lead.
 *
 * Use it when someone replies "no thanks" or asks to be removed by email.
 */
#[Action(
  id: 'liquid_leads_mark_unsubscribed',
  label: new TranslatableMarkup('Mark lead unsubscribed'),
  type: 'node',
)]
class MarkUnsubscribed extends ActionBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected LeadManager $leadManager,
    protected AccountInterface $currentUser,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static($configuration, $plugin_id, $plugin_definition,
      $container->get('liquid_leads.lead_manager'),
      $container->get('current_user'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function execute($entity = NULL) {
    if (!$entity instanceof NodeInterface || $entity->bundle() !== 'clients') {
      return;
    }
    $emails = [];
    foreach ($this->leadManager->getContacts($entity) as $contact) {
      $emails[] = (string) $contact->get('field_contact_email')->value;
    }
    $this->leadManager->unsubscribe($entity, array_filter($emails), 'manual');
    $this->messenger()->addStatus($this->t('@title marked unsubscribed; @n address(es) suppressed.', ['@title' => $entity->label(), '@n' => count(array_filter($emails))]));
  }

  /**
   * {@inheritdoc}
   */
  public function access($object, ?AccountInterface $account = NULL, $return_as_object = FALSE) {
    $result = AccessResult::allowedIfHasPermission($account ?? $this->currentUser, 'administer liquid leads');
    return $return_as_object ? $result : $result->isAllowed();
  }

}
