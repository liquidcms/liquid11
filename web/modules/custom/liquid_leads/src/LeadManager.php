<?php

declare(strict_types=1);

namespace Drupal\liquid_leads;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\message\MessageInterface;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;
use Psr\Log\LoggerInterface;

/**
 * Lead rules: primary contact, template lookup, queue checks, unsubscribe.
 */
class LeadManager {

  use StringTranslationTrait;

  /**
   * Lead statuses from which an intro may be queued.
   *
   * Only "ready": "researched" means the data was collected but not yet
   * reviewed, and "ready" is the deliberate human sign-off before any email.
   */
  public const QUEUEABLE_STATUSES = ['ready'];

  /**
   * Lead statuses a queued intro may still be sent from.
   *
   * "ready" is accepted too, for intros queued before the "queued" status
   * existed.
   */
  public const SENDABLE_STATUSES = ['queued', 'ready'];

  /**
   * Most contacts copied (CC) on one intro.
   */
  public const MAX_CC = 3;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected Suppression $suppression,
    protected TimeInterface $time,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Whether a node is a lead (a clients node with a lead status).
   */
  public function isLead(mixed $node): bool {
    return $node instanceof NodeInterface
      && $node->bundle() === 'clients'
      && $node->hasField('field_lead_status')
      && !$node->get('field_lead_status')->isEmpty();
  }

  /**
   * Returns all contact paragraphs of a lead.
   *
   * @return \Drupal\paragraphs\ParagraphInterface[]
   */
  public function getContacts(NodeInterface $lead): array {
    if (!$lead->hasField('field_lead_contacts')) {
      return [];
    }
    return array_values(array_filter($lead->get('field_lead_contacts')->referencedEntities()));
  }

  /**
   * Returns the contacts flagged primary.
   *
   * @return \Drupal\paragraphs\ParagraphInterface[]
   */
  public function getPrimaryContacts(NodeInterface $lead): array {
    return array_values(array_filter($this->getContacts($lead), static fn (ParagraphInterface $p) => (bool) $p->get('field_contact_primary')->value));
  }

  /**
   * Returns the single primary contact, or NULL if there is not exactly one.
   */
  public function getPrimaryContact(NodeInterface $lead): ?ParagraphInterface {
    $primary = $this->getPrimaryContacts($lead);
    return count($primary) === 1 ? reset($primary) : NULL;
  }

  /**
   * First word of a contact's name, or "there".
   */
  public function firstName(?ParagraphInterface $contact): string {
    $name = $contact ? trim((string) $contact->get('field_contact_name')->value) : '';
    if ($name === '') {
      return 'there';
    }
    return preg_split('/\s+/u', $name)[0];
  }

  /**
   * The template machine name this lead would use, existing or not.
   */
  public function templateName(NodeInterface $lead): ?string {
    $campaign = $lead->hasField('field_lead_campaign') ? $lead->get('field_lead_campaign')->value : NULL;
    if ($campaign) {
      return 'lead_intro_' . $campaign;
    }
    $version = $lead->hasField('field_lead_drupal_version') ? $lead->get('field_lead_drupal_version')->value : NULL;
    if ($version !== NULL && $version !== '' && (int) $version > 0) {
      return 'lead_intro_d' . (int) $version;
    }
    return NULL;
  }

  /**
   * The template machine name if that template exists, otherwise NULL.
   */
  public function findTemplate(NodeInterface $lead): ?string {
    $name = $this->templateName($lead);
    if ($name && $this->entityTypeManager->getStorage('message_template')->load($name)) {
      return $name;
    }
    return NULL;
  }

  /**
   * Whether the lead already has an intro that is queued or sent.
   */
  public function hasIntro(NodeInterface $lead, ?int $exclude_mid = NULL): bool {
    if ($lead->hasField('field_intro_sent') && !$lead->get('field_intro_sent')->isEmpty()) {
      return TRUE;
    }
    $query = $this->entityTypeManager->getStorage('message')->getQuery()
      ->accessCheck(FALSE)
      ->condition('field_lead', $lead->id())
      ->condition('field_delivery_state', ['queued', 'sent'], 'IN');
    if ($exclude_mid) {
      $query->condition('mid', $exclude_mid, '<>');
    }
    return (bool) $query->count()->execute();
  }

  /**
   * Whether another intro (not $mid) was actually sent for this lead.
   */
  public function hasIntroSent(NodeInterface $lead, int $mid): bool {
    if ($lead->hasField('field_intro_sent') && !$lead->get('field_intro_sent')->isEmpty()) {
      return TRUE;
    }
    return (bool) $this->entityTypeManager->getStorage('message')->getQuery()
      ->accessCheck(FALSE)
      ->condition('field_lead', $lead->id())
      ->condition('field_delivery_state', 'sent')
      ->condition('mid', $mid, '<>')
      ->count()
      ->execute();
  }

  /**
   * Checks a lead before queueing. Returns a list of problems (empty = OK).
   *
   * @return string[]
   */
  public function validateForQueue(NodeInterface $lead): array {
    $errors = [];
    if (!$this->isLead($lead)) {
      return [(string) $this->t('not a lead (no lead status)')];
    }
    $status = $lead->get('field_lead_status')->value;
    if (!in_array($status, self::QUEUEABLE_STATUSES, TRUE)) {
      $errors[] = (string) $this->t('status is "@s", must be "ready"', ['@s' => $status]);
    }
    if ($lead->get('field_lead_website')->isEmpty()) {
      $errors[] = (string) $this->t('no website (the template uses it)');
    }
    $primary = $this->getPrimaryContacts($lead);
    $contact = NULL;
    if (count($primary) !== 1) {
      $errors[] = (string) $this->t('needs exactly one primary contact (has @n)', ['@n' => count($primary)]);
    }
    else {
      $contact = reset($primary);
      $email = trim((string) $contact->get('field_contact_email')->value);
      if ($email === '') {
        $errors[] = (string) $this->t('primary contact has no email');
      }
      elseif ($this->suppression->isSuppressed($email)) {
        $errors[] = (string) $this->t('@e is on the suppression list', ['@e' => $email]);
      }
      $region = (string) $lead->get('field_lead_region')->value;
      if (str_starts_with($region, 'CA-') && ($why = $this->canadianConsentProblem($contact))) {
        $errors[] = (string) $this->t('Canadian lead (@r): primary contact @why', ['@r' => $region, '@why' => $why]);
      }
    }
    if ($this->hasIntro($lead)) {
      $errors[] = (string) $this->t('an intro has already been sent or queued');
    }
    if (!$this->findTemplate($lead)) {
      $name = $this->templateName($lead);
      $errors[] = $name
        ? (string) $this->t('no message template "@t" exists', ['@t' => $name])
        : (string) $this->t('no campaign and no Drupal version, so no template can be chosen');
    }
    if (trim((string) $this->configFactory->get('liquid_leads.settings')->get('mailing_address')) === '') {
      $errors[] = (string) $this->t('the mailing address setting is empty');
    }
    return $errors;
  }

  /**
   * Creates the queued intro Message for a lead that passed validation.
   */
  /**
   * Contacts to CC on the intro: "CC on intro" ticked, not the primary, a
   * valid unsuppressed address, and (Canadian leads) a consent basis.
   *
   * @param array $skipped
   *   Receives "email: reason" for ticked contacts left out.
   *
   * @return \Drupal\paragraphs\ParagraphInterface[]
   *   Keyed by normalized email, at most MAX_CC.
   */
  public function ccContacts(NodeInterface $lead, array &$skipped = []): array {
    $primary = $this->getPrimaryContact($lead);
    $primary_email = $primary ? Suppression::normalize((string) $primary->get('field_contact_email')->value) : '';
    $canadian = str_starts_with((string) $lead->get('field_lead_region')->value, 'CA-');
    $out = [];
    foreach ($this->getContacts($lead) as $contact) {
      if (!$contact->hasField('field_contact_cc') || !$contact->get('field_contact_cc')->value || $contact->get('field_contact_primary')->value) {
        continue;
      }
      $email = Suppression::normalize((string) $contact->get('field_contact_email')->value);
      $label = $email !== '' ? $email : trim((string) $contact->get('field_contact_name')->value);
      $why = match (TRUE) {
        $email === '' => 'no email',
        !filter_var($email, FILTER_VALIDATE_EMAIL) => 'not a valid email',
        $email === $primary_email || isset($out[$email]) => 'duplicate address',
        $this->suppression->isSuppressed($email) => 'on the suppression list',
        $canadian && ($c = $this->canadianConsentProblem($contact)) !== NULL => "Canadian lead: $c",
        count($out) >= self::MAX_CC => 'more than ' . self::MAX_CC . ' CCs',
        default => NULL,
      };
      if ($why) {
        $skipped[] = "$label: $why";
        continue;
      }
      $out[$email] = $contact;
    }
    return $out;
  }

  /**
   * Why a Canadian contact may not be emailed under CASL, or NULL if OK.
   */
  public function canadianConsentProblem(ParagraphInterface $contact): ?string {
    $basis = (string) $contact->get('field_consent_basis')->value;
    if ($basis === '') {
      return 'has no consent basis';
    }
    if ($basis === 'unpublished_risk_accepted' && !$this->configFactory->get('liquid_leads.settings')->get('allow_ca_unpublished')) {
      return 'consent basis is "not published" and that is switched off in Lead outreach settings';
    }
    return NULL;
  }

  /**
   * Every address a message went (or goes) to: To plus CC.
   */
  public function messageRecipients(MessageInterface $message): array {
    $out = [];
    if ($message->hasField('field_recipient_email')) {
      $out[] = Suppression::normalize((string) $message->get('field_recipient_email')->value);
    }
    if ($message->hasField('field_cc_emails')) {
      foreach ($message->get('field_cc_emails') as $item) {
        $out[] = Suppression::normalize((string) $item->value);
      }
    }
    return array_values(array_unique(array_filter($out)));
  }

  /**
   * Addresses an unsubscribe by $email on this lead suppresses: $email plus
   * everyone on any intro of this lead that $email received. We cannot tell
   * which recipient of a shared (CC) email clicked, so all are suppressed.
   */
  public function unsubscribeScope(NodeInterface $lead, string $email): array {
    $email = Suppression::normalize($email);
    $out = [$email];
    $storage = $this->entityTypeManager->getStorage('message');
    $mids = $storage->getQuery()->accessCheck(FALSE)->condition('field_lead', $lead->id())->execute();
    foreach ($storage->loadMultiple($mids) as $message) {
      $recipients = $this->messageRecipients($message);
      if (in_array($email, $recipients, TRUE)) {
        $out = array_merge($out, $recipients);
      }
    }
    return array_values(array_unique($out));
  }

  public function queue(NodeInterface $lead, int $uid): MessageInterface {
    $contact = $this->getPrimaryContact($lead);
    /** @var \Drupal\message\MessageInterface $message */
    $message = $this->entityTypeManager->getStorage('message')->create([
      'template' => $this->findTemplate($lead),
      'uid' => $uid,
    ]);
    $message->set('field_lead', $lead->id());
    $message->set('field_recipient_email', Suppression::normalize((string) $contact->get('field_contact_email')->value));
    $skipped = [];
    $cc = $this->ccContacts($lead, $skipped);
    if ($message->hasField('field_cc_emails')) {
      $message->set('field_cc_emails', array_keys($cc));
    }
    elseif ($cc) {
      $skipped[] = 'template "' . $message->bundle() . '" has no CC field, nobody copied';
    }
    $message->set('field_delivery_state', 'queued');
    $message->save();
    $lead->set('field_lead_status', 'queued');
    if ($skipped) {
      $this->addNote($lead, 'not CC\'d on intro: ' . implode('; ', $skipped));
    }
    $lead->save();
    $this->logger->info('Queued intro @mid for lead @nid (@title).', ['@mid' => $message->id(), '@nid' => $lead->id(), '@title' => $lead->label()]);
    return $message;
  }

  /**
   * Queues every "ready" lead that passes the checks (auto-queue setting).
   *
   * @return int
   *   Number queued.
   */
  public function autoQueue(): int {
    if (!$this->configFactory->get('liquid_leads.settings')->get('auto_queue')) {
      return 0;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $nids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'clients')
      ->condition('field_lead_status', self::QUEUEABLE_STATUSES, 'IN')
      ->notExists('field_intro_sent')
      ->sort('nid')
      ->execute();
    $count = 0;
    foreach ($storage->loadMultiple($nids) as $lead) {
      // Already queued and waiting for the send window: nothing to do.
      if ($this->hasIntro($lead)) {
        continue;
      }
      if ($this->primaryIsSuppressed($lead)) {
        $this->markSuppressed($lead, 'auto-queue found its address on the suppression list');
        continue;
      }
      $errors = $this->validateForQueue($lead);
      if ($errors) {
        // Logged once per cron run while the lead stays ready; fix or change
        // its status to stop the warning.
        $this->logger->warning('Auto-queue skipped lead @nid (@title): @why.', ['@nid' => $lead->id(), '@title' => $lead->label(), '@why' => implode('; ', $errors)]);
        continue;
      }
      $this->queue($lead, 0);
      $count++;
    }
    return $count;
  }

  /**
   * Puts a lead whose intro did not go out back to "ready".
   *
   * Only if it is still "queued": an unsubscribe (or any manual status
   * change) wins. The reason is appended to the lead's notes.
   */
  public function requeueable(NodeInterface $lead, string $why): void {
    if ($lead->get('field_lead_status')->value !== 'queued') {
      return;
    }
    $lead->set('field_lead_status', 'ready');
    $this->addNote($lead, 'intro not sent: ' . $why);
    $lead->save();
  }

  /**
   * Statuses a suppressed lead is moved to "unsubscribed" from.
   *
   * Later statuses (sent, replied, won, lost, bounced) are left alone.
   */
  public const SUPPRESSIBLE_STATUSES = ['new', 'researched', 'ready', 'queued'];

  /**
   * Whether the lead's primary contact address is suppressed.
   */
  public function primaryIsSuppressed(NodeInterface $lead): bool {
    $contact = $this->getPrimaryContact($lead);
    return $contact && $this->suppression->isSuppressed((string) $contact->get('field_contact_email')->value);
  }

  /**
   * Sets a lead whose address is suppressed to "unsubscribed", with a note.
   *
   * @return bool
   *   TRUE if the status changed.
   */
  public function markSuppressed(NodeInterface $lead, string $why): bool {
    if (!in_array($lead->get('field_lead_status')->value, self::SUPPRESSIBLE_STATUSES, TRUE)) {
      return FALSE;
    }
    $lead->set('field_lead_status', 'unsubscribed');
    $this->addNote($lead, 'set to unsubscribed: ' . $why);
    $lead->save();
    $this->logger->notice('Lead @nid (@title) set to unsubscribed: @why.', ['@nid' => $lead->id(), '@title' => $lead->label(), '@why' => $why]);
    return TRUE;
  }

  /**
   * Appends a dated line to the lead's notes (does not save).
   */
  public function addNote(NodeInterface $lead, string $text): void {
    if (!$lead->hasField('field_lead_notes')) {
      return;
    }
    $line = date('Y-m-d H:i', $this->time->getCurrentTime()) . ' ' . $text;
    $notes = trim((string) $lead->get('field_lead_notes')->value);
    $lead->set('field_lead_notes', [
      'value' => $notes === '' ? $line : $notes . "\n" . $line,
      'format' => $lead->get('field_lead_notes')->format ?: 'plain_text',
    ]);
  }

  /**
   * The HMAC token for a lead + address.
   */
  public function unsubscribeToken(int|string $nid, string $email): string {
    return Crypt::hmacBase64($nid . ':' . Suppression::normalize($email), Settings::getHashSalt() . 'liquid_leads_unsubscribe');
  }

  /**
   * The base URL used for links in outgoing mail (no trailing slash).
   */
  public function baseUrl(): string {
    $base = trim((string) $this->configFactory->get('liquid_leads.settings')->get('base_url'));
    if ($base === '') {
      $base = \Drupal::request()->getSchemeAndHttpHost() . \Drupal::request()->getBasePath();
    }
    return rtrim($base, '/');
  }

  /**
   * Whether baseUrl() is usable for mail (not drush's http://default).
   */
  public function baseUrlIsUsable(): bool {
    $host = parse_url($this->baseUrl(), PHP_URL_HOST);
    return $host && $host !== 'default' && $host !== 'localhost';
  }

  /**
   * The absolute unsubscribe URL for a lead + address.
   */
  public function unsubscribeUrl(int|string $nid, string $email): string {
    $path = Url::fromRoute('liquid_leads.unsubscribe', [
      'lead' => $nid,
      'token' => $this->unsubscribeToken($nid, $email),
    ])->toString();
    // Strip any base path the current request adds; baseUrl() carries it.
    $base_path = \Drupal::request()->getBasePath();
    if ($base_path && str_starts_with($path, $base_path)) {
      $path = substr($path, strlen($base_path));
    }
    return $this->baseUrl() . $path;
  }

  /**
   * Finds which of the lead's addresses a token was made for.
   */
  public function emailForToken(NodeInterface $lead, string $token): ?string {
    $candidates = [];
    foreach ($this->getContacts($lead) as $contact) {
      $candidates[] = (string) $contact->get('field_contact_email')->value;
    }
    $mids = $this->entityTypeManager->getStorage('message')->getQuery()
      ->accessCheck(FALSE)
      ->condition('field_lead', $lead->id())
      ->execute();
    foreach ($this->entityTypeManager->getStorage('message')->loadMultiple($mids) as $message) {
      $candidates = array_merge($candidates, $this->messageRecipients($message));
    }
    foreach (array_unique(array_filter(array_map([Suppression::class, 'normalize'], $candidates))) as $email) {
      if (hash_equals($this->unsubscribeToken($lead->id(), $email), $token)) {
        return $email;
      }
    }
    return NULL;
  }

  /**
   * Unsubscribes: suppresses the address(es), marks the lead, cancels queue.
   *
   * @param string[] $emails
   *   Addresses to suppress.
   */
  public function unsubscribe(NodeInterface $lead, array $emails, string $source): void {
    $all = [];
    foreach ($emails as $email) {
      $all = array_merge($all, $this->unsubscribeScope($lead, $email));
    }
    foreach (array_unique($all) as $email) {
      if ($this->suppression->add($email, $source, (int) $lead->id())) {
        $this->logger->notice('Suppressed @email (source: @source, lead @nid).', ['@email' => $email, '@source' => $source, '@nid' => $lead->id()]);
      }
    }
    if ($lead->hasField('field_lead_status') && $lead->get('field_lead_status')->value !== 'unsubscribed') {
      $lead->set('field_lead_status', 'unsubscribed');
      $lead->save();
    }
    // Any intro still waiting to go out is cancelled.
    $storage = $this->entityTypeManager->getStorage('message');
    $mids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('field_lead', $lead->id())
      ->condition('field_delivery_state', 'queued')
      ->execute();
    foreach ($storage->loadMultiple($mids) as $message) {
      $message->set('field_delivery_state', 'failed');
      $message->save();
      $this->logger->notice('Cancelled queued intro @mid: lead @nid unsubscribed.', ['@mid' => $message->id(), '@nid' => $lead->id()]);
    }
  }

  /**
   * The mailing address as one line.
   */
  public function mailingAddressLine(): string {
    $address = trim((string) $this->configFactory->get('liquid_leads.settings')->get('mailing_address'));
    return preg_replace('/\s*[\r\n]+\s*/', ', ', $address);
  }

}
