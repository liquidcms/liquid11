<?php

declare(strict_types=1);

namespace Drupal\liquid_leads\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\liquid_leads\Plugin\Mail\LeadsHtmlMailer;

/**
 * Lead outreach settings. SMTP credentials live in settings.php, not here.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'liquid_leads_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return ['liquid_leads.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config('liquid_leads.settings');

    $form['switches'] = ['#type' => 'details', '#title' => $this->t('On / off'), '#open' => TRUE];
    $form['switches']['sending_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Sending enabled'),
      '#description' => $this->t('Master switch for sending. When off, cron sends nothing; you can still review and queue leads, and they wait in the queue until this is turned on. Sending then follows the window, days and caps below.'),
      '#default_value' => (bool) $config->get('sending_enabled'),
    ];
    $form['switches']['gathering_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Lead gathering enabled'),
      '#description' => $this->t('When off, the lead-gathering script stops and the import API (/api/leads/import) refuses new leads. The Import leads tab and drush import still work.'),
      '#default_value' => (bool) $config->get('gathering_enabled'),
    ];
    $form['switches']['auto_queue'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Automatic queueing'),
      '#description' => $this->t('When on, each cron run queues every lead with status "ready" that passes the queue checks, so setting a lead to ready is your only review. When off, queue leads yourself with the "Queue intro email" action on the Leads page. Independent of Sending enabled.'),
      '#default_value' => (bool) $config->get('auto_queue'),
    ];

    $form['sender'] = ['#type' => 'details', '#title' => $this->t('Sender'), '#open' => TRUE];
    $form['sender']['from_address'] = [
      '#type' => 'email',
      '#title' => $this->t('From address'),
      '#required' => TRUE,
      '#default_value' => $config->get('from_address'),
      '#description' => $this->t('Must be the mailbox the SMTP account sends as.'),
    ];
    $form['sender']['from_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('From name'),
      '#default_value' => $config->get('from_name'),
    ];
    $form['sender']['reply_to'] = [
      '#type' => 'email',
      '#title' => $this->t('Reply-To'),
      '#default_value' => $config->get('reply_to'),
    ];
    $form['sender']['bcc'] = [
      '#type' => 'email',
      '#title' => $this->t('BCC'),
      '#default_value' => $config->get('bcc'),
      '#description' => $this->t('A copy of every intro goes here.'),
    ];
    $form['sender']['mailing_address'] = [
      '#type' => 'textarea',
      '#rows' => 2,
      '#title' => $this->t('Mailing address'),
      '#default_value' => $config->get('mailing_address'),
      '#description' => $this->t('Postal address shown in every email (CASL / CAN-SPAM). Nothing is queued or sent while this is empty. Token: [liquid_leads:mailing-address].'),
    ];
    $form['sender']['base_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Public base URL'),
      '#default_value' => $config->get('base_url'),
      '#description' => $this->t('Used for the unsubscribe link and logo in emails, because cron has no browser request to take it from. Example: https://www.liquidcms.ca'),
    ];

    $form['schedule'] = ['#type' => 'details', '#title' => $this->t('Sending'), '#open' => TRUE];
    $form['schedule']['daily_cap'] = [
      '#type' => 'number',
      '#min' => 0,
      '#title' => $this->t('Daily cap'),
      '#default_value' => $config->get('daily_cap'),
    ];
    $form['schedule']['per_run'] = [
      '#type' => 'number',
      '#min' => 1,
      '#title' => $this->t('Maximum per cron run'),
      '#default_value' => $config->get('per_run'),
      '#description' => $this->t('Spreads the day\'s emails over several cron runs. With hourly cron and 1 per run, 5 emails go out over 5 hours.'),
    ];
    $form['schedule']['window_start'] = [
      '#type' => 'textfield',
      '#size' => 6,
      '#title' => $this->t('Window start (HH:MM)'),
      '#default_value' => $config->get('window_start'),
    ];
    $form['schedule']['window_end'] = [
      '#type' => 'textfield',
      '#size' => 6,
      '#title' => $this->t('Window end (HH:MM)'),
      '#default_value' => $config->get('window_end'),
    ];
    $form['schedule']['timezone'] = [
      '#type' => 'select',
      '#title' => $this->t('Time zone'),
      '#options' => array_combine(\DateTimeZone::listIdentifiers(), \DateTimeZone::listIdentifiers()),
      '#default_value' => $config->get('timezone'),
    ];
    $form['schedule']['send_days'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Send days'),
      '#options' => [
        1 => $this->t('Monday'),
        2 => $this->t('Tuesday'),
        3 => $this->t('Wednesday'),
        4 => $this->t('Thursday'),
        5 => $this->t('Friday'),
        6 => $this->t('Saturday'),
        7 => $this->t('Sunday'),
      ],
      '#default_value' => array_map('intval', (array) $config->get('send_days')),
    ];
    $form['schedule']['allow_ca_unpublished'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Allow Canadian contacts without published consent'),
      '#description' => $this->t('CASL: a Canadian (CA-*) contact normally needs a consent basis such as "Conspicuously published". When this is on, a contact whose basis is "Not published (Apollo; risk accepted)" may also be emailed (as primary or CC). When off, those contacts are refused. Contacts with no consent basis at all are always refused.'),
      '#default_value' => (bool) $config->get('allow_ca_unpublished'),
    ];
    $form['schedule']['suppress_domain'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Suppress the whole domain'),
      '#description' => $this->t('When on, an unsubscribe from one address blocks every address at that domain.'),
      '#default_value' => $config->get('suppress_domain'),
    ];


    $dsn = LeadsHtmlMailer::dsn();
    $form['transport'] = [
      '#type' => 'item',
      '#title' => $this->t('SMTP transport'),
      '#markup' => $dsn
        ? $this->t('Configured in settings.php (@scheme://@host).', ['@scheme' => parse_url($dsn, PHP_URL_SCHEME), '@host' => parse_url($dsn, PHP_URL_HOST)])
        : $this->t('Not configured. Add $settings[\'liquid_leads_mailer_dsn\'] to settings.php (see the module README).'),
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    foreach (['window_start', 'window_end'] as $key) {
      if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$|^24:00$/', (string) $form_state->getValue($key))) {
        $form_state->setErrorByName($key, $this->t('Use HH:MM, for example 09:00.'));
      }
    }
    if ($form_state->getValue('window_start') >= $form_state->getValue('window_end')) {
      $form_state->setErrorByName('window_end', $this->t('The window must end after it starts.'));
    }
    parent::validateForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $values = $form_state->getValues();
    $this->config('liquid_leads.settings')
      ->set('from_address', trim($values['from_address']))
      ->set('from_name', trim($values['from_name']))
      ->set('reply_to', trim($values['reply_to']))
      ->set('bcc', trim($values['bcc']))
      ->set('mailing_address', trim($values['mailing_address']))
      ->set('base_url', rtrim(trim($values['base_url']), '/'))
      ->set('daily_cap', (int) $values['daily_cap'])
      ->set('per_run', max(1, (int) $values['per_run']))
      ->set('window_start', $values['window_start'])
      ->set('window_end', $values['window_end'])
      ->set('timezone', $values['timezone'])
      ->set('send_days', array_values(array_map('intval', array_filter($values['send_days']))))
      ->set('suppress_domain', (bool) $values['suppress_domain'])
      ->set('allow_ca_unpublished', (bool) $values['allow_ca_unpublished'])
      ->set('auto_queue', (bool) $values['auto_queue'])
      ->set('sending_enabled', (bool) $values['sending_enabled'])
      ->set('gathering_enabled', (bool) $values['gathering_enabled'])
      ->save();
    parent::submitForm($form, $form_state);
  }

}
