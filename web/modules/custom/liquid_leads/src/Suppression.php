<?php

declare(strict_types=1);

namespace Drupal\liquid_leads;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;

/**
 * The suppression list: addresses and domains that are never emailed.
 *
 * Entries are never purged. An entry with an empty email is a domain-level
 * entry and always blocks the whole domain. When the "suppress whole domain"
 * setting is on, any suppressed address also blocks its domain.
 */
class Suppression {

  public const TABLE = 'liquid_leads_suppression';

  public const SOURCES = ['link', 'list_header', 'manual', 'bounce'];

  public function __construct(
    protected Connection $database,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
  ) {}

  /**
   * Normalizes an address.
   */
  public static function normalize(string $email): string {
    return mb_strtolower(trim($email));
  }

  /**
   * Returns the domain part of an address.
   */
  public static function domainOf(string $email): string {
    $email = static::normalize($email);
    $at = strrpos($email, '@');
    return $at === FALSE ? '' : substr($email, $at + 1);
  }

  /**
   * Whether an address must not be emailed.
   */
  public function isSuppressed(string $email): bool {
    $email = static::normalize($email);
    if ($email === '') {
      return FALSE;
    }
    $domain = static::domainOf($email);
    $query = $this->database->select(self::TABLE, 's')->fields('s', ['id'])->range(0, 1);
    $or = $query->orConditionGroup()->condition('s.email', $email);
    if ($domain !== '') {
      // Domain-only entries always apply.
      $or->condition($query->andConditionGroup()->condition('s.email', '')->condition('s.domain', $domain));
      if ($this->configFactory->get('liquid_leads.settings')->get('suppress_domain')) {
        $or->condition('s.domain', $domain);
      }
    }
    $query->condition($or);
    return (bool) $query->execute()->fetchField();
  }

  /**
   * Adds an address to the list (no-op if it is already there).
   *
   * @return bool
   *   TRUE if a new row was written.
   */
  public function add(string $email, string $source = 'manual', ?int $lead_nid = NULL): bool {
    $email = static::normalize($email);
    if ($email === '') {
      return FALSE;
    }
    $exists = $this->database->select(self::TABLE, 's')
      ->fields('s', ['id'])
      ->condition('email', $email)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if ($exists) {
      return FALSE;
    }
    $this->database->insert(self::TABLE)->fields([
      'email' => $email,
      'domain' => static::domainOf($email),
      'created' => $this->time->getRequestTime(),
      'source' => in_array($source, self::SOURCES, TRUE) ? $source : 'manual',
      'lead_nid' => $lead_nid,
    ])->execute();
    return TRUE;
  }

  /**
   * Adds a whole domain to the list.
   */
  public function addDomain(string $domain, string $source = 'manual'): bool {
    $domain = mb_strtolower(trim($domain));
    if ($domain === '') {
      return FALSE;
    }
    $exists = $this->database->select(self::TABLE, 's')
      ->fields('s', ['id'])
      ->condition('email', '')
      ->condition('domain', $domain)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if ($exists) {
      return FALSE;
    }
    $this->database->insert(self::TABLE)->fields([
      'email' => '',
      'domain' => $domain,
      'created' => $this->time->getRequestTime(),
      'source' => in_array($source, self::SOURCES, TRUE) ? $source : 'manual',
    ])->execute();
    return TRUE;
  }

}
