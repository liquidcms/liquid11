<?php

declare(strict_types=1);

namespace Drupal\liquid_pickleball\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Booking window and the start times members can pick.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'liquid_pickleball_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['liquid_pickleball.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('liquid_pickleball.settings');

    $form['open_days_before'] = [
      '#type' => 'number',
      '#title' => $this->t('Booking opens this many days before the date'),
      '#min' => 0,
      '#default_value' => $config->get('open_days_before'),
      '#required' => TRUE,
    ];
    $form['open_time'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Booking opens, and the booker runs, at (HH:MM, Ottawa time)'),
      '#size' => 6,
      '#default_value' => $config->get('open_time'),
      '#required' => TRUE,
    ];
    $form['max_days_ahead'] = [
      '#type' => 'number',
      '#title' => $this->t('Pre-booking limit (days ahead)'),
      '#description' => $this->t('How far ahead members can request courts.'),
      '#min' => 1,
      '#default_value' => $config->get('max_days_ahead'),
      '#required' => TRUE,
    ];
    $form['lock_minutes'] = [
      '#type' => 'number',
      '#title' => $this->t('Lock requests this many minutes before the booker runs'),
      '#description' => $this->t('Gives the booker a stable list to work from.'),
      '#min' => 0,
      '#default_value' => $config->get('lock_minutes'),
      '#required' => TRUE,
    ];
    $form['start_times'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Start times offered'),
      '#description' => $this->t('One per line, 24-hour HH:MM.'),
      '#rows' => 8,
      '#default_value' => implode("\n", $config->get('start_times') ?? []),
      '#required' => TRUE,
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim((string) $form_state->getValue('open_time')))) {
      $form_state->setErrorByName('open_time', $this->t('Use HH:MM, like 09:00.'));
    }
    foreach ($this->parseTimes((string) $form_state->getValue('start_times')) as $time) {
      if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
        $form_state->setErrorByName('start_times', $this->t('%time is not HH:MM.', ['%time' => $time]));
        break;
      }
    }
    parent::validateForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $times = $this->parseTimes((string) $form_state->getValue('start_times'));
    sort($times);
    $this->config('liquid_pickleball.settings')
      ->set('open_days_before', (int) $form_state->getValue('open_days_before'))
      ->set('open_time', trim((string) $form_state->getValue('open_time')))
      ->set('max_days_ahead', (int) $form_state->getValue('max_days_ahead'))
      ->set('lock_minutes', (int) $form_state->getValue('lock_minutes'))
      ->set('start_times', array_values(array_unique($times)))
      ->save();
    parent::submitForm($form, $form_state);
  }

  /**
   * Splits the textarea into trimmed, zero-padded times.
   */
  protected function parseTimes(string $text): array {
    $times = [];
    foreach (preg_split('/\R/', $text) as $line) {
      $line = trim($line);
      if ($line === '') {
        continue;
      }
      $times[] = preg_match('/^\d:\d{2}$/', $line) ? "0$line" : $line;
    }
    return $times;
  }

}
