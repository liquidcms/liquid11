<?php

declare(strict_types=1);

namespace Drupal\liquid_leads\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\liquid_leads\LeadImporter;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Paste CSV, preview, import. Same code as drush liquid-leads:import.
 */
class ImportLeadsForm extends FormBase {

  protected const LABELS = [
    'would create' => 'Would create',
    'create' => 'Created',
    'skip' => 'Skipped',
    'error' => 'Error',
  ];

  public function __construct(protected LeadImporter $importer) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get('liquid_leads.importer'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'liquid_leads_import';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['help'] = [
      '#markup' => '<p>' . $this->t('Paste CSV with a header line. Required columns: <em>org name</em>, <em>website</em>. Optional: @cols. Rows with the same website become one lead with several contacts; a website that is already a lead is skipped. Leads are created unpublished with status <em>new</em> (or <em>researched</em> if the CSV says so), never ready, so you review each one before queueing.', [
        '@cols' => implode(', ', array_slice(array_keys(LeadImporter::COLUMNS), 2)),
      ]) . '</p>',
    ];
    $form['csv'] = [
      '#type' => 'textarea',
      '#title' => $this->t('CSV'),
      '#rows' => 12,
      '#required' => TRUE,
      '#attributes' => ['style' => 'font-family: monospace; font-size: 0.85em;'],
      '#default_value' => $form_state->getValue('csv', ''),
    ];

    if ($result = $form_state->get('result')) {
      $form['result'] = $this->resultTable($result, (bool) $form_state->get('dry_run'));
      $form['result']['#weight'] = -10;
    }

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['preview'] = [
      '#type' => 'submit',
      '#value' => $this->t('Preview'),
      '#submit' => ['::previewSubmit'],
    ];
    $form['actions']['import'] = [
      '#type' => 'submit',
      '#value' => $this->t('Import'),
      '#button_type' => 'primary',
      // Only after a preview of exactly this text.
      '#access' => $result && $form_state->get('dry_run') && $form_state->get('previewed') === md5((string) $form_state->getValue('csv')),
    ];
    return $form;
  }

  /**
   * Builds the per-lead result table.
   */
  protected function resultTable(array $result, bool $dry_run): array {
    $rows = [];
    foreach ($result['rows'] as $r) {
      $lead = $r['nid'] ? [
        'data' => [
          '#type' => 'link',
          '#title' => $this->t('Lead @n', ['@n' => $r['nid']]),
          '#url' => Url::fromRoute('entity.node.edit_form', ['node' => $r['nid']]),
        ],
      ] : '';
      $notes = $r['notes'] ? ['data' => ['#theme' => 'item_list', '#items' => $r['notes']]] : '';
      $warn = $r['action'] === 'error' || array_filter($r['notes'], static fn ($n) => str_starts_with($n, 'SUPPRESSED'));
      $rows[] = [
        'data' => [
          $this->t(self::LABELS[$r['action']] ?? $r['action']),
          $r['org'],
          $r['site'],
          $r['contacts'],
          $lead,
          $notes,
        ],
        'class' => [$warn ? 'color-error' : ($r['action'] === 'skip' ? 'color-warning' : '')],
      ];
    }
    $c = $result['counts'];
    $summary = $dry_run
      ? $this->t('Preview: @a would be created, @s skipped, @e errors. Nothing has been saved yet.', ['@a' => $c['would create'] ?? 0, '@s' => $c['skip'] ?? 0, '@e' => $c['error'] ?? 0])
      : $this->t('Imported: @a created, @s skipped, @e errors.', ['@a' => $c['create'] ?? 0, '@s' => $c['skip'] ?? 0, '@e' => $c['error'] ?? 0]);
    return [
      '#type' => 'container',
      'summary' => ['#markup' => '<h3>' . $summary . '</h3>'],
      'warnings' => $result['warnings'] ? ['#theme' => 'item_list', '#items' => $result['warnings'], '#title' => $this->t('File notes')] : [],
      'table' => [
        '#type' => 'table',
        '#header' => [$this->t('Result'), $this->t('Org'), $this->t('Website'), $this->t('Contacts'), $this->t('Lead'), $this->t('Notes')],
        '#rows' => $rows,
        '#empty' => $this->t('No rows with a website found.'),
      ],
    ];
  }

  /**
   * Runs the importer, catching header errors.
   */
  protected function run(FormStateInterface $form_state, bool $dry_run): void {
    try {
      $form_state->set('result', $this->importer->import((string) $form_state->getValue('csv'), $dry_run));
      $form_state->set('dry_run', $dry_run);
    }
    catch (\InvalidArgumentException $e) {
      $form_state->set('result', NULL);
      $this->messenger()->addError($e->getMessage());
    }
    $form_state->setRebuild();
  }

  /**
   * Preview (dry run).
   */
  public function previewSubmit(array &$form, FormStateInterface $form_state): void {
    $this->run($form_state, TRUE);
    $form_state->set('previewed', md5((string) $form_state->getValue('csv')));
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    if ($form_state->get('previewed') !== md5((string) $form_state->getValue('csv'))) {
      $this->messenger()->addWarning($this->t('The CSV changed since the preview. Preview it again.'));
      $form_state->setRebuild();
      return;
    }
    $this->run($form_state, FALSE);
    $form_state->set('previewed', NULL);
    $c = $form_state->get('result')['counts'] ?? [];
    $this->messenger()->addStatus($this->t('Imported @n lead(s). They are on the Leads tab with status new.', ['@n' => $c['create'] ?? 0]));
  }

}
