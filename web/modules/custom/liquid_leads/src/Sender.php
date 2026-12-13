<?php

declare(strict_types=1);

namespace Drupal\liquid_leads;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ThemeExtensionList;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItemInterface;
use Drupal\liquid_leads\Plugin\Mail\LeadsHtmlMailer;
use Drupal\message\MessageInterface;
use Drupal\node\NodeInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends queued intro Messages from cron, inside the window and under the cap.
 */
class Sender {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected LeadManager $leadManager,
    protected Suppression $suppression,
    protected MailManagerInterface $mailManager,
    protected TimeInterface $time,
    protected LoggerInterface $logger,
    protected ThemeExtensionList $themeList,
  ) {}

  /**
   * The current time in the send time zone.
   */
  protected function now(): \DateTimeImmutable {
    $tz = $this->configFactory->get('liquid_leads.settings')->get('timezone') ?: 'America/Toronto';
    return (new \DateTimeImmutable('@' . $this->time->getCurrentTime()))->setTimezone(new \DateTimeZone($tz));
  }

  /**
   * Whether now is inside the send window.
   */
  public function inWindow(): bool {
    $config = $this->configFactory->get('liquid_leads.settings');
    $now = $this->now();
    $days = array_map('intval', (array) $config->get('send_days'));
    if (!in_array((int) $now->format('N'), $days, TRUE)) {
      return FALSE;
    }
    $hm = $now->format('H:i');
    return $hm >= ($config->get('window_start') ?: '09:00') && $hm < ($config->get('window_end') ?: '16:00');
  }

  /**
   * Number of intros sent since local midnight.
   */
  public function sentToday(): int {
    $midnight = $this->now()->setTime(0, 0)->setTimezone(new \DateTimeZone('UTC'));
    return (int) $this->entityTypeManager->getStorage('message')->getQuery()
      ->accessCheck(FALSE)
      ->condition('field_delivery_state', 'sent')
      ->condition('field_sent_time', $midnight->format(DateTimeItemInterface::DATETIME_STORAGE_FORMAT), '>=')
      ->count()
      ->execute();
  }

  /**
   * Sends what is due. Called from hook_cron().
   *
   * @return array
   *   Summary: sent, failed, skipped (reason) counts.
   */
  public function run(): array {
    $summary = ['sent' => 0, 'failed' => 0, 'reason' => NULL];
    $config = $this->configFactory->get('liquid_leads.settings');
    $storage = $this->entityTypeManager->getStorage('message');

    $queued = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('field_delivery_state', 'queued')
      ->sort('created')
      ->sort('mid')
      ->execute();
    if (!$queued) {
      $summary['reason'] = 'nothing queued';
      return $summary;
    }
    if (!$config->get('sending_enabled')) {
      $summary['reason'] = 'sending disabled in settings';
      return $summary;
    }
    if (!$this->inWindow()) {
      $summary['reason'] = 'outside the send window';
      return $summary;
    }
    if (!LeadsHtmlMailer::dsn()) {
      $this->logger->error('Intros are queued but no SMTP transport is set: add $settings[\'liquid_leads_mailer_dsn\'] to settings.php.');
      $summary['reason'] = 'no SMTP transport';
      return $summary;
    }
    if ($this->leadManager->mailingAddressLine() === '') {
      $this->logger->error('Intros are queued but the mailing address setting is empty; nothing sent.');
      $summary['reason'] = 'no mailing address';
      return $summary;
    }
    if (!$this->leadManager->baseUrlIsUsable()) {
      $this->logger->error('Intros are queued but there is no public base URL for links (got @url). Set it on the Lead outreach settings page.', ['@url' => $this->leadManager->baseUrl()]);
      $summary['reason'] = 'no base URL';
      return $summary;
    }
    $allowed = min((int) $config->get('daily_cap') - $this->sentToday(), max(1, (int) $config->get('per_run')));
    if ($allowed <= 0) {
      $summary['reason'] = 'daily cap reached';
      return $summary;
    }

    $attempts = 0;
    foreach ($queued as $mid) {
      if ($attempts >= $allowed) {
        break;
      }
      $message = $storage->load($mid);
      if (!$message instanceof MessageInterface) {
        continue;
      }
      $result = $this->send($message);
      if ($result === NULL) {
        // Refused by a pre-send check; does not use up an attempt.
        $summary['failed']++;
        continue;
      }
      $attempts++;
      $summary[$result ? 'sent' : 'failed']++;
    }
    return $summary;
  }

  /**
   * Sends one queued Message.
   *
   * @return bool|null
   *   TRUE sent, FALSE transport failure, NULL refused by a pre-send check.
   */
  public function send(MessageInterface $message): ?bool {
    $lead = $message->get('field_lead')->entity;
    $email = Suppression::normalize((string) $message->get('field_recipient_email')->value);
    $problem = NULL;
    if (!$lead instanceof NodeInterface) {
      $problem = 'the lead no longer exists';
    }
    elseif ($email === '') {
      $problem = 'no recipient address';
    }
    elseif ($this->suppression->isSuppressed($email)) {
      // An opt-out wins: the lead is unsubscribed, not put back to ready.
      $this->fail($message, "$email is suppressed", 'unsubscribed');
      return NULL;
    }
    elseif (!in_array($lead->get('field_lead_status')->value, LeadManager::SENDABLE_STATUSES, TRUE)) {
      $problem = 'lead status is now "' . $lead->get('field_lead_status')->value . '"';
    }
    elseif ($this->leadManager->hasIntroSent($lead, (int) $message->id())) {
      $problem = 'another intro was already sent to this organization';
    }
    if ($problem) {
      $this->fail($message, $problem);
      return NULL;
    }

    $parts = $message->getText();
    $subject = trim(html_entity_decode(strip_tags((string) ($parts[0] ?? '')), ENT_QUOTES | ENT_HTML5));
    $body = (string) ($parts[1] ?? '');
    if ($subject === '' || trim(strip_tags($body)) === '') {
      $this->fail($message, 'the template has no subject or body');
      return NULL;
    }
    // Tokens left unreplaced mean the email would look broken.
    if (preg_match('/\[[a-z_-]+:[^\]\s]+\]/', $subject . $body, $m)) {
      $this->fail($message, "unreplaced token $m[0]");
      return NULL;
    }

    // CCs: drop any address suppressed since queueing.
    $cc = [];
    if ($message->hasField('field_cc_emails')) {
      foreach ($message->get('field_cc_emails') as $item) {
        $cc_email = Suppression::normalize((string) $item->value);
        if ($cc_email === '' || $cc_email === $email) {
          continue;
        }
        if ($this->suppression->isSuppressed($cc_email)) {
          $this->logger->notice('Intro @mid: not copying @cc, it is suppressed.', ['@mid' => $message->id(), '@cc' => $cc_email]);
          continue;
        }
        $cc[] = $cc_email;
      }
    }

    $config = $this->configFactory->get('liquid_leads.settings');
    $unsubscribe_url = $this->leadManager->unsubscribeUrl($lead->id(), $email);
    $body = $this->linkify($body, $unsubscribe_url);
    $html = $this->wrap($body, $unsubscribe_url);
    $text = HtmlToText::convert($body . $this->footerHtml($body, $unsubscribe_url));

    $from_domain = Suppression::domainOf((string) $config->get('from_address')) ?: 'liquidcms.ca';
    $message_id = sprintf('%s.%s@%s', date('YmdHis', $this->time->getCurrentTime()), bin2hex(random_bytes(8)), $from_domain);

    $params = [
      'subject' => $subject,
      'html' => $html,
      'text' => $text,
      'unsubscribe_url' => $unsubscribe_url,
      'message_id' => $message_id,
      'lead_nid' => $lead->id(),
      'mid' => $message->id(),
      'cc' => $cc,
    ];
    $result = $this->mailManager->mail('liquid_leads', 'intro', $email, 'en', $params, NULL, TRUE);
    if (empty($result['result'])) {
      $this->fail($message, 'the mail transport refused it (see the mail log entry)');
      return FALSE;
    }

    $message->set('field_delivery_state', 'sent');
    $message->set('field_sent_time', gmdate(DateTimeItemInterface::DATETIME_STORAGE_FORMAT, $this->time->getCurrentTime()));
    $message->set('field_mail_message_id', '<' . $message_id . '>');
    if ($message->hasField('field_cc_emails')) {
      // Record who was actually copied.
      $message->set('field_cc_emails', $cc);
    }
    $message->save();

    $lead->set('field_intro_sent', $this->now()->format(DateTimeItemInterface::DATE_STORAGE_FORMAT));
    $lead->set('field_lead_status', 'sent');
    $lead->save();

    $this->logger->notice('Sent intro @mid to @email@cc for lead @nid (@title).', ['@mid' => $message->id(), '@email' => $email, '@cc' => $cc ? ' (CC ' . implode(', ', $cc) . ')' : '', '@nid' => $lead->id(), '@title' => $lead->label()]);
    return TRUE;
  }

  /**
   * Marks a Message failed and logs why.
   */
  protected function fail(MessageInterface $message, string $why, ?string $lead_status = NULL): void {
    $message->set('field_delivery_state', 'failed');
    $message->save();
    $this->logger->warning('Intro @mid not sent: @why.', ['@mid' => $message->id(), '@why' => $why]);
    $lead = $message->get('field_lead')->entity;
    if (!$lead instanceof NodeInterface) {
      return;
    }
    if ($lead_status === 'unsubscribed') {
      $this->leadManager->markSuppressed($lead, 'intro not sent: ' . $why);
      return;
    }
    $this->leadManager->requeueable($lead, $why);
  }

  /**
   * Turns the bare unsubscribe URL in the body into a link.
   */
  protected function linkify(string $body, string $url): string {
    $escaped = Html::escape($url);
    if (str_contains($body, 'href="' . $escaped . '"')) {
      return $body;
    }
    return str_replace($escaped, '<a href="' . $escaped . '">' . $escaped . '</a>', $body);
  }

  /**
   * Footer lines the body does not already contain.
   */
  protected function footerHtml(string $body, string $unsubscribe_url): string {
    $lines = [];
    $address = $this->leadManager->mailingAddressLine();
    if (!str_contains(html_entity_decode($body, ENT_QUOTES | ENT_HTML5), $address)) {
      $lines[] = 'LiquidCMS Inc. · ' . Html::escape($address);
    }
    if (!str_contains($body, Html::escape($unsubscribe_url))) {
      $lines[] = 'Prefer not to hear from us? <a href="' . Html::escape($unsubscribe_url) . '">Unsubscribe</a>.';
    }
    return $lines ? '<p>' . implode('<br>', $lines) . '</p>' : '';
  }

  /**
   * Absolute URL of the site theme's logo.
   */
  public function logoUrl(): string {
    $theme = $this->configFactory->get('system.theme')->get('default');
    $path = $this->themeList->getPath($theme);
    $file = file_exists(DRUPAL_ROOT . '/' . $path . '/logo.svg') && !file_exists(DRUPAL_ROOT . '/' . $path . '/logo.png') ? 'logo.svg' : 'logo.png';
    return $this->leadManager->baseUrl() . '/' . $path . '/' . $file;
  }

  /**
   * The branded HTML document: logo, body, footer. No tracking.
   */
  public function wrap(string $body, string $unsubscribe_url): string {
    $logo = Html::escape($this->logoUrl());
    $site = Html::escape($this->leadManager->baseUrl());
    $footer = $this->footerHtml($body, $unsubscribe_url);
    $footer_row = $footer ? '<tr><td style="padding:16px 32px 24px;border-top:1px solid #e5e5e5;font-size:12px;line-height:1.5;color:#777;">' . $footer . '</td></tr>' : '';
    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>LiquidCMS</title>
</head>
<body style="margin:0;padding:0;background:#f4f4f4;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f4f4f4;">
<tr><td align="center" style="padding:24px 12px;">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:4px;">
<tr><td style="padding:24px 32px 8px;"><a href="{$site}"><img src="{$logo}" alt="LiquidCMS" width="180" style="display:block;border:0;width:180px;max-width:100%;height:auto;"></a></td></tr>
<tr><td style="padding:8px 32px 24px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.6;color:#222;">
{$body}
</td></tr>
{$footer_row}
</table>
</td></tr>
</table>
</body>
</html>
HTML;
  }

}
