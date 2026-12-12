<?php

declare(strict_types=1);

namespace Drupal\liquid_leads\Plugin\Mail;

use Drupal\Core\Mail\Attribute\Mail;
use Drupal\Core\Mail\Plugin\Mail\SymfonyMailer;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Utility\Error;
use Drupal\liquid_leads\HtmlToText;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Email;

/**
 * HTML + plain-text mail through Symfony Mailer, for lead outreach only.
 *
 * Core's experimental symfony_mailer plugin sends plain text only. This
 * subclass keeps the HTML body, adds a plain-text alternative part, and takes
 * its transport DSN from settings.php so the outreach mailbox is separate from
 * the site's normal mail. It is used only for mail sent by liquid_leads (see
 * MailInterfaceOverride); all other site mail is unchanged.
 */
#[Mail(
  id: 'liquid_leads_html',
  label: new TranslatableMarkup('Liquid Leads HTML mailer (Symfony)'),
)]
class LeadsHtmlMailer extends SymfonyMailer {

  /**
   * Headers that Symfony sets itself or that this plugin handles separately.
   */
  protected const LEADS_SKIP_HEADERS = ['content-type', 'content-transfer-encoding', 'mime-version', 'message-id', 'x-mailer'];

  /**
   * Returns the transport DSN, or NULL when none is configured.
   *
   * Order: $settings['liquid_leads_mailer_dsn'], then the
   * LIQUID_LEADS_MAILER_DSN environment variable, then Mailpit on DDEV.
   */
  public static function dsn(): ?string {
    $dsn = Settings::get('liquid_leads_mailer_dsn') ?: getenv('LIQUID_LEADS_MAILER_DSN');
    if (!$dsn && getenv('IS_DDEV_PROJECT') === 'true') {
      $dsn = 'smtp://127.0.0.1:1025';
    }
    return $dsn ?: NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function format(array $message) {
    $html = implode("\n", array_map('strval', (array) $message['body']));
    $message['liquid_leads_html'] = $html;
    $message['body'] = $message['params']['text'] ?? HtmlToText::convert($html);
    return $message;
  }

  /**
   * {@inheritdoc}
   */
  public function mail(array $message) {
    try {
      $email = new Email();
      $headers = $email->getHeaders();
      foreach ($message['headers'] as $name => $value) {
        $lname = strtolower($name);
        if (in_array($lname, self::LEADS_SKIP_HEADERS, TRUE) || $value === NULL || $value === '') {
          continue;
        }
        if (in_array($lname, self::MAILBOX_LIST_HEADERS, TRUE)) {
          $value = array_map(trim(...), str_getcsv($value, escape: '\\'));
        }
        $headers->addHeader($name, $value);
      }
      if (!empty($message['headers']['Message-ID'])) {
        $headers->addIdHeader('Message-ID', trim($message['headers']['Message-ID'], '<> '));
      }
      $recipients = array_map(trim(...), str_getcsv($message['to'], escape: '\\'));
      $email
        ->to(...$recipients)
        ->subject($message['subject'])
        ->text($message['body'])
        ->html($message['liquid_leads_html'] ?? nl2br(htmlspecialchars($message['body'])));

      $this->getMailer()->send($email);
      return TRUE;
    }
    catch (\Throwable $e) {
      Error::logException($this->logger, $e);
      return FALSE;
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function getMailer(): MailerInterface {
    if (!isset($this->mailer)) {
      $dsn = static::dsn();
      if (!$dsn) {
        throw new \RuntimeException('No SMTP transport for lead outreach: set $settings[\'liquid_leads_mailer_dsn\'] in settings.php.');
      }
      $this->mailer = new Mailer(Transport::fromDsn($dsn));
    }
    return $this->mailer;
  }

}
