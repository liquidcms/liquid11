<?php

declare(strict_types=1);

namespace Drupal\liquid_leads\Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\liquid_leads\LeadManager;
use Drupal\liquid_leads\Suppression;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Drush commands for lead outreach.
 */
final class LiquidLeadsCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * CSV header => internal key. Headers are matched case-insensitively.
   */
  protected const COLUMNS = [
    'org name' => 'org',
    'website' => 'website',
    'region' => 'region',
    'version' => 'version',
    'version evidence' => 'evidence',
    'version checked' => 'checked',
    'source' => 'source',
    'contact name' => 'name',
    'title' => 'title',
    'email' => 'email',
    'email source' => 'email_source',
    'email verified' => 'email_verified',
    'consent basis' => 'consent_basis',
    'consent url' => 'consent_url',
    'consent note' => 'consent_note',
    'primary' => 'primary',
    'status' => 'status',
    'campaign' => 'campaign',
  ];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'liquid_leads.lead_manager')]
    protected LeadManager $leadManager,
    #[Autowire(service: 'liquid_leads.suppression')]
    protected Suppression $suppression,
  ) {
    parent::__construct();
  }

  /**
   * Import leads from a CSV file.
   *
   * Rows with the same website become one lead with several contacts. Leads
   * whose website already exists are skipped.
   */
  #[CLI\Command(name: 'liquid-leads:import', aliases: ['lli'])]
  #[CLI\Argument(name: 'file', description: 'Path to the CSV file (inside the container on DDEV).')]
  #[CLI\Option(name: 'dry-run', description: 'Check and report, create nothing.')]
  #[CLI\Usage(name: 'drush liquid-leads:import /var/www/html/web/modules/custom/liquid_leads/sample/leads-sample.csv --dry-run', description: 'Check the sample file.')]
  public function import(string $file, array $options = ['dry-run' => FALSE]): void {
    if (!is_readable($file)) {
      throw new \RuntimeException("Cannot read $file");
    }
    $handle = fopen($file, 'r');
    $header = fgetcsv($handle, escape: '\\');
    if (!$header) {
      throw new \RuntimeException('The file is empty.');
    }
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
    $map = [];
    foreach ($header as $i => $label) {
      $key = self::COLUMNS[mb_strtolower(trim((string) $label))] ?? NULL;
      if ($key) {
        $map[$i] = $key;
      }
    }
    foreach (['org', 'website'] as $required) {
      if (!in_array($required, $map, TRUE)) {
        throw new \RuntimeException("Missing required column for '$required'. Expected headers: " . implode(', ', array_keys(self::COLUMNS)));
      }
    }

    // Group rows by normalized website.
    $groups = [];
    $line = 1;
    while (($row = fgetcsv($handle, escape: '\\')) !== FALSE) {
      $line++;
      if ($row === [NULL] || !array_filter($row, static fn ($v) => trim((string) $v) !== '')) {
        continue;
      }
      $r = ['_line' => $line];
      foreach ($map as $i => $key) {
        $r[$key] = trim((string) ($row[$i] ?? ''));
      }
      $site = $this->normalizeSite($r['website'] ?? '');
      if ($site === '') {
        $this->logger()->warning("Line $line: no website, skipped.");
        continue;
      }
      $groups[$site][] = $r;
    }
    fclose($handle);

    $existing = $this->existingSites();
    $created = $skipped = $errors = 0;
    foreach ($groups as $site => $rows) {
      $first = $rows[0];
      if (isset($existing[$site])) {
        $this->logger()->notice(sprintf('SKIP  %s (%s): lead %d already has this website.', $first['org'], $site, $existing[$site]));
        $skipped++;
        continue;
      }
      try {
        $problems = [];
        $node_values = $this->nodeValues($first, $problems);
        $contacts = [];
        foreach ($rows as $r) {
          if (($r['email'] ?? '') === '' && ($r['name'] ?? '') === '') {
            continue;
          }
          $contacts[] = $this->contactValues($r, $problems);
        }
        $primaries = count(array_filter($contacts, static fn ($c) => $c['field_contact_primary']));
        if ($primaries === 0 && count($contacts) === 1) {
          $contacts[0]['field_contact_primary'] = TRUE;
          $primaries = 1;
        }
        if ($primaries !== 1 && $contacts) {
          $problems[] = "$primaries primary contacts (the queue action needs exactly 1)";
        }
        $msg = sprintf('%s %s (%s): %d contact(s)%s', $options['dry-run'] ? 'WOULD CREATE' : 'CREATE', $first['org'], $site, count($contacts), $problems ? ' — note: ' . implode('; ', $problems) : '');
        if (!$options['dry-run']) {
          $paragraphs = [];
          foreach ($contacts as $c) {
            // Unsaved: entity_reference_revisions saves them with the node and
            // sets their parent fields.
            $paragraphs[] = $this->entityTypeManager->getStorage('paragraph')->create(['type' => 'lead_contact'] + $c);
          }
          $node = $this->entityTypeManager->getStorage('node')->create($node_values + [
            'type' => 'clients',
            'status' => 0,
            'uid' => 1,
            'field_lead_contacts' => $paragraphs,
          ]);
          $node->save();
          $msg .= ' -> node ' . $node->id();
          $existing[$site] = $node->id();
        }
        $this->logger()->success($msg);
        $created++;
      }
      catch (\Throwable $e) {
        $errors++;
        $this->logger()->error(sprintf('ERROR %s (%s): %s', $first['org'], $site, $e->getMessage()));
      }
    }
    $this->logger()->success(sprintf('%s: %d created, %d skipped (website exists), %d errors.', $options['dry-run'] ? 'Dry run' : 'Done', $created, $skipped, $errors));
  }

  /**
   * Show intro emails (queued first) and whether cron would send now.
   */
  #[CLI\Command(name: 'liquid-leads:queue', aliases: ['llq'])]
  #[CLI\Option(name: 'all', description: 'Also list sent and failed emails (latest 50).')]
  #[CLI\Usage(name: 'drush liquid-leads:queue', description: 'Queued emails and send status.')]
  #[CLI\Usage(name: 'drush llq --all', description: 'Recent queued, sent and failed emails.')]
  public function queue(array $options = ['all' => FALSE]): void {
    $storage = $this->entityTypeManager->getStorage('message');
    $query = $storage->getQuery()->accessCheck(FALSE)->exists('field_lead');
    if (!$options['all']) {
      $query->condition('field_delivery_state', 'queued')->sort('created')->sort('mid');
    }
    else {
      $query->sort('created', 'DESC')->sort('mid', 'DESC')->range(0, 50);
    }
    $rows = [];
    foreach ($storage->loadMultiple($query->execute()) as $m) {
      $lead = $m->get('field_lead')->entity;
      $rows[] = [
        $m->id(),
        date('Y-m-d H:i', (int) $m->getCreatedTime()),
        $m->get('field_delivery_state')->value,
        $m->get('field_recipient_email')->value,
        $lead ? $lead->id() . ' ' . $lead->label() : '(deleted)',
        $lead ? $lead->get('field_lead_status')->value : '',
        $m->get('field_sent_time')->value ? $m->get('field_sent_time')->value . ' UTC' : '',
      ];
    }
    if ($rows) {
      $this->io()->table(['mid', 'created', 'state', 'to', 'lead', 'lead status', 'sent'], $rows);
    }
    else {
      $this->io()->writeln($options['all'] ? 'No intro emails yet.' : 'Nothing queued.');
    }

    /** @var \Drupal\liquid_leads\Sender $sender */
    $sender = \Drupal::service('liquid_leads.sender');
    $config = \Drupal::config('liquid_leads.settings');
    $this->io()->writeln(sprintf(
      'Send window open now: %s | sent today: %d of %d | per cron run: %d | SMTP: %s | mailing address: %s | base URL: %s',
      $sender->inWindow() ? 'yes' : 'no',
      $sender->sentToday(),
      (int) $config->get('daily_cap'),
      (int) $config->get('per_run'),
      \Drupal\liquid_leads\Plugin\Mail\LeadsHtmlMailer::dsn() ? 'configured' : 'NOT SET',
      $this->leadManager->mailingAddressLine() !== '' ? 'set' : 'NOT SET',
      $this->leadManager->baseUrl(),
    ));
  }

  /**
   * Cancel queued intro emails: deletes them and puts their leads back to ready.
   */
  #[CLI\Command(name: 'liquid-leads:clear-queue', aliases: ['llq-clear'])]
  #[CLI\Option(name: 'lead', description: 'Only this lead node id.')]
  #[CLI\Usage(name: 'drush llq-clear', description: 'Cancel every queued intro.')]
  #[CLI\Usage(name: 'drush llq-clear --lead=213', description: 'Cancel the queued intro for lead 213.')]
  public function clearQueue(array $options = ['lead' => NULL]): void {
    $storage = $this->entityTypeManager->getStorage('message');
    $query = $storage->getQuery()->accessCheck(FALSE)->condition('field_delivery_state', 'queued');
    if ($options['lead']) {
      $query->condition('field_lead', (int) $options['lead']);
    }
    $messages = $storage->loadMultiple($query->execute());
    if (!$messages) {
      $this->io()->writeln('Nothing queued.');
      return;
    }
    $labels = [];
    foreach ($messages as $m) {
      $lead = $m->get('field_lead')->entity;
      $labels[] = $m->get('field_recipient_email')->value . ($lead ? ' (' . $lead->label() . ')' : '');
    }
    $this->io()->listing($labels);
    if (!$this->io()->confirm(sprintf('Cancel these %d queued intro(s)? Their leads go back to ready.', count($messages)), FALSE)) {
      $this->io()->writeln('Nothing cancelled (answer "yes", or add -y).');
      return;
    }
    // liquid_leads_entity_delete() puts each lead back to ready with a note.
    $storage->delete($messages);
    $this->logger()->success(sprintf('Cancelled %d queued intro(s).', count($messages)));
  }

  /**
   * List the suppression list (addresses and domains never emailed).
   */
  #[CLI\Command(name: 'liquid-leads:suppressed', aliases: ['llsup'])]
  #[CLI\Argument(name: 'search', description: 'Only entries containing this text.')]
  #[CLI\Usage(name: 'drush llsup', description: 'Every suppressed address and domain.')]
  #[CLI\Usage(name: 'drush llsup gmail.com', description: 'Entries containing gmail.com.')]
  public function suppressed(string $search = ''): void {
    $rows = [];
    foreach ($this->suppression->list(0, 0, $search) as $r) {
      $rows[] = [$r->email !== '' ? $r->email : '(whole domain) ' . $r->domain, $r->source, date('Y-m-d H:i', (int) $r->created), $r->lead_nid ?: ''];
    }
    if (!$rows) {
      $this->io()->writeln($search !== '' ? "No entries match \"$search\"." : 'The suppression list is empty.');
      return;
    }
    $this->io()->table(['address / domain', 'source', 'added', 'lead'], $rows);
    $this->io()->writeln(count($rows) . ' entr' . (count($rows) === 1 ? 'y' : 'ies') . '.');
  }

  /**
   * Remove an address (or a bare domain) from the suppression list.
   */
  #[CLI\Command(name: 'liquid-leads:suppressed-remove', aliases: ['llsup-remove'])]
  #[CLI\Argument(name: 'value', description: 'An email address, or a domain to remove a whole-domain entry.')]
  #[CLI\Usage(name: 'drush llsup-remove jane@example.com', description: 'jane@example.com can be emailed again.')]
  public function suppressedRemove(string $value): void {
    $n = $this->suppression->remove($value);
    if ($n) {
      $this->logger()->success("Removed $value from the suppression list. Lead statuses are unchanged.");
    }
    else {
      $this->io()->writeln("$value is not on the suppression list.");
    }
  }

  /**
   * Host without scheme, "www." or trailing slash, lower-cased.
   */
  protected function normalizeSite(string $url): string {
    $url = trim($url);
    if ($url === '') {
      return '';
    }
    if (!preg_match('#^https?://#i', $url)) {
      $url = 'https://' . $url;
    }
    $host = mb_strtolower((string) parse_url($url, PHP_URL_HOST));
    $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');
    return preg_replace('/^www\./', '', $host) . $path;
  }

  /**
   * Map of normalized website => nid for existing leads.
   */
  protected function existingSites(): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $nids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('type', 'clients')
      ->exists('field_lead_website')
      ->execute();
    $out = [];
    foreach ($storage->loadMultiple($nids) as $node) {
      $out[$this->normalizeSite((string) $node->get('field_lead_website')->uri)] = $node->id();
    }
    return $out;
  }

  /**
   * Node field values from the first row of a group.
   */
  protected function nodeValues(array $r, array &$problems): array {
    $website = $r['website'];
    if (!preg_match('#^https?://#i', $website)) {
      $website = 'https://' . $website;
    }
    $values = [
      'title' => $r['org'] !== '' ? $r['org'] : $this->normalizeSite($website),
      'field_lead_website' => ['uri' => $website],
      'field_lead_status' => $this->allowed('field_lead_status', 'node', strtolower($r['status'] ?? '') ?: 'new', $problems) ?? 'new',
    ];
    if (($r['region'] ?? '') !== '') {
      $values['field_lead_region'] = $this->allowed('field_lead_region', 'node', strtoupper($r['region']), $problems);
    }
    if (($r['version'] ?? '') !== '') {
      $values['field_lead_drupal_version'] = $this->allowed('field_lead_drupal_version', 'node', (string) (int) preg_replace('/\D/', '', $r['version']), $problems);
    }
    if (($r['source'] ?? '') !== '') {
      $values['field_lead_source'] = $this->allowed('field_lead_source', 'node', strtolower($r['source']), $problems);
    }
    if (($r['campaign'] ?? '') !== '') {
      $values['field_lead_campaign'] = $this->allowed('field_lead_campaign', 'node', strtolower($r['campaign']), $problems);
    }
    if (($r['evidence'] ?? '') !== '') {
      $values['field_version_evidence'] = $r['evidence'];
    }
    if ($d = $this->date($r['checked'] ?? '')) {
      $values['field_version_checked'] = $d;
    }
    return array_filter($values, static fn ($v) => $v !== NULL);
  }

  /**
   * Paragraph field values for one contact row.
   */
  protected function contactValues(array $r, array &$problems): array {
    $values = [
      'field_contact_name' => $r['name'] ?? '',
      'field_contact_title' => $r['title'] ?? '',
      'field_contact_email' => Suppression::normalize($r['email'] ?? ''),
      'field_email_source' => $r['email_source'] ?? '',
      'field_contact_primary' => in_array(strtolower($r['primary'] ?? ''), ['y', 'yes', '1', 'true', 'x'], TRUE),
      'field_consent_note' => $r['consent_note'] ?? '',
    ];
    if (($r['consent_basis'] ?? '') !== '') {
      $values['field_consent_basis'] = $this->allowed('field_consent_basis', 'paragraph', strtolower($r['consent_basis']), $problems);
    }
    if (($r['consent_url'] ?? '') !== '') {
      $values['field_consent_url'] = ['uri' => $r['consent_url']];
    }
    if ($d = $this->date($r['email_verified'] ?? '')) {
      $values['field_email_verified'] = $d;
    }
    if ($values['field_contact_email'] !== '' && !filter_var($values['field_contact_email'], FILTER_VALIDATE_EMAIL)) {
      $problems[] = "bad email '{$values['field_contact_email']}'";
    }
    return array_filter($values, static fn ($v) => $v !== NULL);
  }

  /**
   * Returns the value if it is an allowed list value; otherwise notes it.
   */
  protected function allowed(string $field, string $entity_type, string $value, array &$problems): ?string {
    $storage = $this->entityTypeManager->getStorage('field_storage_config')->load("$entity_type.$field");
    $allowed = $storage ? array_map('strval', array_keys(options_allowed_values($storage))) : [];
    if (in_array($value, $allowed, TRUE)) {
      return $value;
    }
    $problems[] = "$field '$value' is not an allowed value (ignored)";
    return NULL;
  }

  /**
   * Y-m-d from a date-like string, or NULL.
   */
  protected function date(string $value): ?string {
    $value = trim($value);
    if ($value === '' || !strtotime($value)) {
      return NULL;
    }
    return date('Y-m-d', strtotime($value));
  }

}
