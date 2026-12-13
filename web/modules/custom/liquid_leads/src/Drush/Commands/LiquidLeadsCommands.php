<?php

declare(strict_types=1);

namespace Drupal\liquid_leads\Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\liquid_leads\LeadImporter;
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

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'liquid_leads.lead_manager')]
    protected LeadManager $leadManager,
    #[Autowire(service: 'liquid_leads.suppression')]
    protected Suppression $suppression,
    #[Autowire(service: 'liquid_leads.importer')]
    protected LeadImporter $importer,
  ) {
    parent::__construct();
  }

  /**
   * Import leads from a CSV file.
   *
   * Rows with the same website become one lead with several contacts. Leads
   * whose website already exists are skipped. Status is new or researched
   * only. Same code as the Import leads tab (LeadImporter).
   */
  #[CLI\Command(name: 'liquid-leads:import', aliases: ['lli'])]
  #[CLI\Argument(name: 'file', description: 'Path to the CSV file (inside the container on DDEV).')]
  #[CLI\Option(name: 'dry-run', description: 'Check and report, create nothing.')]
  #[CLI\Usage(name: 'drush liquid-leads:import /var/www/html/web/modules/custom/liquid_leads/sample/leads-sample.csv --dry-run', description: 'Check the sample file.')]
  public function import(string $file, array $options = ['dry-run' => FALSE]): void {
    if (!is_readable($file)) {
      throw new \RuntimeException("Cannot read $file");
    }
    $dry = (bool) $options['dry-run'];
    $result = $this->importer->import((string) file_get_contents($file), $dry);
    foreach ($result['warnings'] as $w) {
      $this->logger()->warning($w);
    }
    foreach ($result['rows'] as $r) {
      $msg = sprintf('%s %s (%s): %d contact(s)%s%s',
        strtoupper($r['action']), $r['org'], $r['site'], $r['contacts'],
        $r['nid'] ? ' -> node ' . $r['nid'] : '',
        $r['notes'] ? ' | ' . implode('; ', $r['notes']) : '');
      $r['action'] === 'error' ? $this->logger()->error($msg) : $this->logger()->success($msg);
    }
    $c = $result['counts'];
    $this->logger()->success(sprintf('%s: %d %s, %d skipped (website exists), %d errors.',
      $dry ? 'Dry run' : 'Done', $c[$dry ? 'would create' : 'create'] ?? 0, $dry ? 'would be created' : 'created', $c['skip'] ?? 0, $c['error'] ?? 0));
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
      '%sSend window open now: %s | sent today: %d of %d | per cron run: %d | SMTP: %s | mailing address: %s | base URL: %s',
      $config->get('sending_enabled') ? '' : "Sending disabled in settings (queued intros are held).\n",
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

}
