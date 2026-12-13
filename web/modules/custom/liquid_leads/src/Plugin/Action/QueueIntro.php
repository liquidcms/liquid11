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
 * Queues one intro email per selected lead, after checking it.
 *
 * Works from core's node bulk form and from Views Bulk Operations.
 */
#[Action(
  id: 'liquid_leads_queue_intro',
  label: new TranslatableMarkup('Queue intro email'),
  type: 'node',
)]
class QueueIntro extends ActionBase implements ContainerFactoryPluginInterface {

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
  public function executeMultiple(array $entities) {
    $queued = [];
    $refused = [];
    foreach ($entities as $entity) {
      if (!$entity instanceof NodeInterface) {
        continue;
      }
      $errors = $this->leadManager->validateForQueue($entity);
      if ($errors && $this->leadManager->primaryIsSuppressed($entity)
        && $this->leadManager->markSuppressed($entity, 'queue refused, address is on the suppression list')) {
        $errors[] = (string) $this->t('lead set to unsubscribed');
      }
      if ($errors) {
        $refused[] = $entity->label() . ': ' . implode('; ', $errors);
        continue;
      }
      $message = $this->leadManager->queue($entity, (int) $this->currentUser->id());
      $cc = $message->hasField('field_cc_emails') ? count($message->get('field_cc_emails')) : 0;
      $queued[] = $entity->label() . ($cc ? ' (+' . $cc . ' CC)' : '');
    }
    if ($queued) {
      $this->messenger()->addStatus($this->formatPlural(count($queued), 'Queued 1 intro: @list.', 'Queued @count intros: @list.', ['@list' => implode(', ', $queued)]));
    }
    foreach ($refused as $line) {
      $this->messenger()->addWarning($this->t('Not queued: @line', ['@line' => $line]));
    }

  }

  /**
   * {@inheritdoc}
   */
  public function execute($entity = NULL) {
    if ($entity) {
      $this->executeMultiple([$entity]);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function access($object, ?AccountInterface $account = NULL, $return_as_object = FALSE) {
    $result = AccessResult::allowedIfHasPermission($account ?? $this->currentUser, 'administer liquid leads');
    return $return_as_object ? $result : $result->isAllowed();
  }

}
