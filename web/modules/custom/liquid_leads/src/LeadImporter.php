<?php

declare(strict_types=1);

namespace Drupal\liquid_leads;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Imports leads from CSV text. Used by drush liquid-leads:import and the
 * Import leads tab.
 *
 * Rows with the same website (host without www, plus path) become one lead
 * with several contacts. A lead whose website already exists is skipped.
 * Imported leads are never ready/queued/sent: a status other than "new" or
 * "researched" is replaced by "new", so every lead is reviewed before queueing.
 */
class LeadImporter {

  /**
   * CSV header => internal key. Headers are matched case-insensitively.
   */
  public const COLUMNS = [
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
    'cc' => 'cc',
    'status' => 'status',
    'campaign' => 'campaign',
    'notes' => 'notes',
  ];

  /**
   * Statuses a CSV may set.
   */
  public const IMPORT_STATUSES = ['new', 'researched'];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected Suppression $suppression,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Imports (or previews) CSV text.
   *
   * @return array
   *   'rows': list of results, each with action (create, would create, skip,
   *   error), org, site, contacts, nid, notes (string[]);
   *   'warnings': file-level notes; 'counts': per action.
   *
   * @throws \InvalidArgumentException
   *   When the CSV has no header or lacks the org name / website columns.
   */
  public function import(string $csv, bool $dry_run = TRUE): array {
    [$groups, $warnings] = $this->parse($csv);
    $existing = $this->existingSites();
    $known_emails = $this->existingEmails($groups);
    $seen_emails = [];
    $rows = [];

    foreach ($groups as $site => $group) {
      $first = $group[0];
      $result = ['org' => $first['org'] ?? '', 'site' => $site, 'contacts' => 0, 'nid' => NULL, 'notes' => []];
      if (isset($existing[$site])) {
        $rows[] = ['action' => 'skip', 'nid' => $existing[$site], 'notes' => ["website already on lead {$existing[$site]}"]] + $result;
        continue;
      }
      try {
        $notes = [];
        $node_values = $this->nodeValues($first, $notes);
        $contacts = [];
        foreach ($group as $r) {
          if (($r['email'] ?? '') === '' && ($r['name'] ?? '') === '') {
            continue;
          }
          $c = $this->contactValues($r, $notes);
          $email = $c['field_contact_email'];
          if ($email !== '') {
            if ($this->suppression->isSuppressed($email)) {
              $notes[] = "SUPPRESSED: $email is on the suppression list (it cannot be emailed)";
            }
            if (isset($known_emails[$email])) {
              $notes[] = "$email is already a contact on lead {$known_emails[$email]}";
            }
            if (isset($seen_emails[$email]) && $seen_emails[$email] !== $site) {
              $notes[] = "$email also appears for {$seen_emails[$email]} in this CSV";
            }
            $seen_emails[$email] ??= $site;
          }
          $contacts[] = $c;
        }
        $primaries = count(array_filter($contacts, static fn ($c) => $c['field_contact_primary']));
        if ($primaries === 0 && count($contacts) === 1) {
          $contacts[0]['field_contact_primary'] = TRUE;
          $primaries = 1;
        }
        if ($primaries !== 1 && $contacts) {
          $notes[] = "$primaries primary contacts (queueing needs exactly 1)";
        }
        if (!$contacts) {
          $notes[] = 'no contacts';
        }
        $result['contacts'] = count($contacts);
        $result['notes'] = $notes;
        if ($dry_run) {
          $rows[] = ['action' => 'would create'] + $result;
          continue;
        }
        $paragraphs = [];
        foreach ($contacts as $c) {
          // Unsaved: entity_reference_revisions saves them with the node.
          $paragraphs[] = $this->entityTypeManager->getStorage('paragraph')->create(['type' => 'lead_contact'] + $c);
        }
        $node = $this->entityTypeManager->getStorage('node')->create($node_values + [
          'type' => 'clients',
          'status' => 0,
          'uid' => 1,
          'field_lead_contacts' => $paragraphs,
        ]);
        $node->save();
        $existing[$site] = $node->id();
        $rows[] = ['action' => 'create', 'nid' => $node->id()] + $result;
      }
      catch (\Throwable $e) {
        $rows[] = ['action' => 'error', 'notes' => [$e->getMessage()]] + $result;
      }
    }

    $counts = array_count_values(array_column($rows, 'action'));
    if (!$dry_run) {
      $this->logger->notice('Lead import: @c created, @s skipped, @e errors.', [
        '@c' => $counts['create'] ?? 0,
        '@s' => $counts['skip'] ?? 0,
        '@e' => $counts['error'] ?? 0,
      ]);
    }
    return ['rows' => $rows, 'warnings' => $warnings, 'counts' => $counts];
  }

  /**
   * Parses CSV text into rows grouped by normalized website.
   *
   * @return array
   *   [groups, warnings].
   */
  public function parse(string $csv): array {
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
    $handle = fopen('php://temp', 'r+');
    fwrite($handle, $csv);
    rewind($handle);
    $header = fgetcsv($handle, escape: '\\');
    if (!$header || $header === [NULL]) {
      fclose($handle);
      throw new \InvalidArgumentException('The CSV is empty.');
    }
    $map = [];
    foreach ($header as $i => $label) {
      $key = self::COLUMNS[mb_strtolower(trim((string) $label))] ?? NULL;
      if ($key) {
        $map[$i] = $key;
      }
    }
    foreach (['org' => 'org name', 'website' => 'website'] as $key => $label) {
      if (!in_array($key, $map, TRUE)) {
        fclose($handle);
        throw new \InvalidArgumentException("Missing the '$label' column. The first line must be the header: " . implode(', ', array_keys(self::COLUMNS)));
      }
    }
    $groups = [];
    $warnings = [];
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
      $site = static::normalizeSite($r['website'] ?? '');
      if ($site === '') {
        $warnings[] = "Line $line: no website, skipped.";
        continue;
      }
      $groups[$site][] = $r;
    }
    fclose($handle);
    return [$groups, $warnings];
  }

  /**
   * Host without www plus path, lowercased: the duplicate key.
   */
  public static function normalizeSite(string $url): string {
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
   * Normalized websites of all existing leads (for the gathering script).
   */
  public function knownSites(): array {
    return array_keys($this->existingSites());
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
      $out[static::normalizeSite((string) $node->get('field_lead_website')->uri)] = $node->id();
    }
    return $out;
  }

  /**
   * Map of email => lead nid for CSV addresses already on a lead contact.
   */
  protected function existingEmails(array $groups): array {
    $emails = [];
    foreach ($groups as $group) {
      foreach ($group as $r) {
        if (($e = Suppression::normalize($r['email'] ?? '')) !== '') {
          $emails[$e] = TRUE;
        }
      }
    }
    if (!$emails) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('paragraph');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('type', 'lead_contact')
      ->condition('field_contact_email', array_keys($emails), 'IN')
      ->execute();
    $out = [];
    foreach ($storage->loadMultiple($ids) as $p) {
      if ($p->get('parent_type')->value === 'node' && $p->get('parent_id')->value) {
        $out[Suppression::normalize((string) $p->get('field_contact_email')->value)] = (int) $p->get('parent_id')->value;
      }
    }
    return $out;
  }

  /**
   * Node field values from the first row of a group.
   */
  protected function nodeValues(array $r, array &$notes): array {
    $website = $r['website'];
    if (!preg_match('#^https?://#i', $website)) {
      $website = 'https://' . $website;
    }
    $status = strtolower($r['status'] ?? '') ?: 'new';
    if (!in_array($status, self::IMPORT_STATUSES, TRUE)) {
      $notes[] = "status '$status' not allowed on import, set to new";
      $status = 'new';
    }
    $values = [
      'title' => $r['org'] !== '' ? $r['org'] : static::normalizeSite($website),
      'field_lead_website' => ['uri' => $website],
      'field_lead_status' => $status,
    ];
    if (($r['region'] ?? '') !== '') {
      $values['field_lead_region'] = $this->allowed('field_lead_region', 'node', strtoupper($r['region']), $notes);
    }
    if (($r['version'] ?? '') !== '') {
      $values['field_lead_drupal_version'] = $this->allowed('field_lead_drupal_version', 'node', (string) (int) preg_replace('/\D/', '', $r['version']), $notes);
    }
    if (($r['source'] ?? '') !== '') {
      $values['field_lead_source'] = $this->allowed('field_lead_source', 'node', strtolower($r['source']), $notes);
    }
    if (($r['campaign'] ?? '') !== '') {
      $values['field_lead_campaign'] = $this->allowed('field_lead_campaign', 'node', strtolower($r['campaign']), $notes);
    }
    if (($r['evidence'] ?? '') !== '') {
      $values['field_version_evidence'] = $r['evidence'];
    }
    if ($d = $this->date($r['checked'] ?? '')) {
      $values['field_version_checked'] = $d;
    }
    if (($r['notes'] ?? '') !== '') {
      $values['field_lead_notes'] = ['value' => $r['notes'], 'format' => 'plain_text'];
    }
    return array_filter($values, static fn ($v) => $v !== NULL);
  }

  /**
   * Paragraph field values for one contact row.
   */
  protected function contactValues(array $r, array &$notes): array {
    $values = [
      'field_contact_name' => $r['name'] ?? '',
      'field_contact_title' => $r['title'] ?? '',
      'field_contact_email' => Suppression::normalize($r['email'] ?? ''),
      'field_email_source' => $r['email_source'] ?? '',
      'field_contact_primary' => in_array(strtolower($r['primary'] ?? ''), ['y', 'yes', '1', 'true', 'x'], TRUE),
      'field_contact_cc' => in_array(strtolower($r['cc'] ?? ''), ['y', 'yes', '1', 'true', 'x'], TRUE),
      'field_consent_note' => $r['consent_note'] ?? '',
    ];
    if (($r['consent_basis'] ?? '') !== '') {
      $values['field_consent_basis'] = $this->allowed('field_consent_basis', 'paragraph', strtolower($r['consent_basis']), $notes);
    }
    if (($r['consent_url'] ?? '') !== '') {
      $values['field_consent_url'] = ['uri' => $r['consent_url']];
    }
    if ($d = $this->date($r['email_verified'] ?? '')) {
      $values['field_email_verified'] = $d;
    }
    if ($values['field_contact_email'] !== '' && !filter_var($values['field_contact_email'], FILTER_VALIDATE_EMAIL)) {
      $notes[] = "bad email '{$values['field_contact_email']}'";
    }
    return array_filter($values, static fn ($v) => $v !== NULL);
  }

  /**
   * Returns the value if it is an allowed list value; otherwise notes it.
   */
  protected function allowed(string $field, string $entity_type, string $value, array &$notes): ?string {
    $storage = $this->entityTypeManager->getStorage('field_storage_config')->load("$entity_type.$field");
    $allowed = $storage ? array_map('strval', array_keys(options_allowed_values($storage))) : [];
    if (in_array($value, $allowed, TRUE)) {
      return $value;
    }
    $notes[] = "$field '$value' is not an allowed value (ignored)";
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
