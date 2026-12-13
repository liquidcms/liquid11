<?php

declare(strict_types=1);

namespace Drupal\liquid_leads\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Site\Settings;
use Drupal\liquid_leads\LeadImporter;
use Drupal\liquid_leads\Suppression;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Key-protected API for the lead-gathering script.
 *
 * Auth: header "X-Leads-Key" must equal $settings['liquid_leads_api_key']
 * (or the LIQUID_LEADS_API_KEY environment variable). No cookies or sessions
 * are used, so there is no CSRF exposure. Endpoints answer 403 when no key is
 * configured.
 */
class LeadsApiController implements ContainerInjectionInterface {

  protected const MAX_BYTES = 2 * 1024 * 1024;
  protected const MAX_ROWS = 2000;
  protected const BAD_KEY_LIMIT = 10;
  protected const IMPORT_LIMIT = 60;

  public function __construct(
    protected LeadImporter $importer,
    protected Suppression $suppression,
    protected ConfigFactoryInterface $configFactory,
    protected FloodInterface $flood,
    protected LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('liquid_leads.importer'),
      $container->get('liquid_leads.suppression'),
      $container->get('config.factory'),
      $container->get('flood'),
      $container->get('logger.channel.liquid_leads'),
    );
  }

  /**
   * The configured key, or ''.
   */
  public static function apiKey(): string {
    return (string) (Settings::get('liquid_leads_api_key') ?: getenv('LIQUID_LEADS_API_KEY') ?: '');
  }

  /**
   * NULL when the request is authorized, otherwise the error response.
   */
  protected function deny(Request $request): ?JsonResponse {
    $ip = (string) $request->getClientIp();
    if (!$this->flood->isAllowed('liquid_leads_api_bad_key', self::BAD_KEY_LIMIT, 3600, $ip)) {
      return $this->json(['error' => 'Too many failed attempts; try again later.'], 429);
    }
    $expected = static::apiKey();
    $given = (string) $request->headers->get('X-Leads-Key', '');
    if ($expected === '' || $given === '' || !hash_equals($expected, $given)) {
      $this->flood->register('liquid_leads_api_bad_key', 3600, $ip);
      $this->logger->warning('Leads API: refused request from @ip (missing or wrong key).', ['@ip' => $ip]);
      return $this->json(['error' => $expected === '' ? 'API not configured.' : 'Forbidden.'], 403);
    }
    return NULL;
  }

  /**
   * GET /api/leads/status.
   */
  public function status(Request $request): JsonResponse {
    if ($denied = $this->deny($request)) {
      return $denied;
    }
    $config = $this->configFactory->get('liquid_leads.settings');
    $emails = $domains = [];
    foreach ($this->suppression->list() as $row) {
      if ($row->email !== '') {
        $emails[] = $row->email;
      }
      else {
        $domains[] = $row->domain;
      }
    }
    return $this->json([
      'gathering_enabled' => (bool) $config->get('gathering_enabled'),
      'sending_enabled' => (bool) $config->get('sending_enabled'),
      'known_sites' => $this->importer->knownSites(),
      'suppressed_emails' => $emails,
      'suppressed_domains' => $domains,
      'columns' => array_keys(LeadImporter::COLUMNS),
    ]);
  }

  /**
   * POST /api/leads/import[?dry_run=1].
   *
   * Body: CSV text (header line + rows), or JSON {"csv": "...", "dry_run":
   * bool} or {"rows": [{"org name": ..., "website": ...}, ...], "dry_run":
   * bool}.
   */
  public function import(Request $request): JsonResponse {
    if ($denied = $this->deny($request)) {
      return $denied;
    }
    if (!$this->configFactory->get('liquid_leads.settings')->get('gathering_enabled')) {
      return $this->json(['error' => 'Lead gathering is disabled in Lead outreach settings.'], 409);
    }
    $ip = (string) $request->getClientIp();
    if (!$this->flood->isAllowed('liquid_leads_api_import', self::IMPORT_LIMIT, 3600, $ip)) {
      return $this->json(['error' => 'Too many imports this hour.'], 429);
    }
    $this->flood->register('liquid_leads_api_import', 3600, $ip);

    $body = (string) $request->getContent();
    if (strlen($body) > self::MAX_BYTES) {
      return $this->json(['error' => 'Body too large (max 2 MB).'], 413);
    }
    $dry_run = $request->query->getBoolean('dry_run');
    $csv = $body;
    if (str_contains((string) $request->headers->get('Content-Type'), 'json')) {
      $data = json_decode($body, TRUE);
      if (!is_array($data)) {
        return $this->json(['error' => 'Invalid JSON.'], 400);
      }
      $dry_run = $dry_run || !empty($data['dry_run']);
      $csv = isset($data['rows']) && is_array($data['rows']) ? $this->rowsToCsv($data['rows']) : (string) ($data['csv'] ?? '');
    }
    if (substr_count($csv, "\n") > self::MAX_ROWS) {
      return $this->json(['error' => 'Too many rows (max ' . self::MAX_ROWS . ').'], 413);
    }
    try {
      $result = $this->importer->import($csv, $dry_run);
    }
    catch (\InvalidArgumentException $e) {
      return $this->json(['error' => $e->getMessage()], 400);
    }
    if (!$dry_run) {
      $c = $result['counts'];
      $this->logger->notice('Leads API import from @ip: @n created, @s skipped, @e errors.', [
        '@ip' => $ip, '@n' => $c['create'] ?? 0, '@s' => $c['skip'] ?? 0, '@e' => $c['error'] ?? 0,
      ]);
    }
    return $this->json(['dry_run' => $dry_run] + $result);
  }

  /**
   * Turns a list of associative rows into CSV text.
   */
  protected function rowsToCsv(array $rows): string {
    $headers = [];
    foreach ($rows as $row) {
      if (is_array($row)) {
        $headers += array_fill_keys(array_keys($row), TRUE);
      }
    }
    $fh = fopen('php://temp', 'r+');
    fputcsv($fh, array_keys($headers), escape: '\\');
    foreach ($rows as $row) {
      if (is_array($row)) {
        fputcsv($fh, array_map(static fn ($h) => is_scalar($row[$h] ?? '') ? (string) ($row[$h] ?? '') : '', array_keys($headers)), escape: '\\');
      }
    }
    rewind($fh);
    $csv = stream_get_contents($fh);
    fclose($fh);
    return $csv;
  }

  /**
   * JSON response that is never cached.
   */
  protected function json(array $data, int $status = 200): JsonResponse {
    $response = new JsonResponse($data, $status);
    $response->setPrivate();
    $response->headers->set('Cache-Control', 'no-store');
    return $response;
  }

}
