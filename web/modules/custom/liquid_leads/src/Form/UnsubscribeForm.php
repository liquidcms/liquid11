<?php

declare(strict_types=1);

namespace Drupal\liquid_leads\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\liquid_leads\LeadManager;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shows the address and an Unsubscribe button.
 *
 * A button, not a plain GET, so link scanners cannot unsubscribe anyone.
 */
class UnsubscribeForm extends FormBase {

  public function __construct(protected LeadManager $leadManager) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get('liquid_leads.lead_manager'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'liquid_leads_unsubscribe';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $lead = NULL, string $email = '') {
    $form_state->set('lead', $lead);
    $form_state->set('email', $email);
    $form['#cache']['max-age'] = 0;
    $scope = $lead instanceof NodeInterface ? $this->leadManager->unsubscribeScope($lead, $email) : [$email];
    $form['intro'] = [
      '#markup' => count($scope) > 1
        ? '<p>' . $this->t('Stop all emails from LiquidCMS to <strong>@email</strong>?', ['@email' => $email]) . '</p><p>' . $this->t('Our email was sent to several people at your organization, so this also stops emails to: @others.', ['@others' => implode(', ', array_diff($scope, [$email]))]) . '</p>'
        : '<p>' . $this->t('Stop all emails from LiquidCMS to <strong>@email</strong>?', ['@email' => $email]) . '</p>',
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Unsubscribe'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $lead = $form_state->get('lead');
    $email = $form_state->get('email');
    if ($lead instanceof NodeInterface && $email) {
      $this->leadManager->unsubscribe($lead, [$email], 'link');
    }
    $form_state->setRedirectUrl(Url::fromRoute('liquid_leads.unsubscribe_done'));
  }

}
