<?php

declare(strict_types=1);

namespace Drupal\liquid_timesheets\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * POST /api/timesheet/tek/mark: the weekly timesheet automation marks the TEK
 * entries it has just submitted as imported + client invoiced.
 *
 * Deliberately narrow: only timesheets whose project's client is TEK Systems,
 * only in the given date range, only those two flags. The invoice number is
 * not touched (TEK has "Don't advance invoice number" ticked anyway).
 *
 * Body (JSON) or query string: {"min": "YYYY-MM-DD", "max": "YYYY-MM-DD"}.
 */
class TekMarkController extends ControllerBase {

  /**
   * The client node title the automation works for (same as the API view).
   */
  public const CLIENT_TITLE = 'TEK Systems';

  /**
   * Marks the client's timesheets in the date range; returns what changed.
   */
  public function mark(Request $request): JsonResponse {
    $input = json_decode((string) $request->getContent(), TRUE);
    if (!is_array($input)) {
      $input = [];
    }
    $min = (string) ($input['min'] ?? $request->query->get('min', ''));
    $max = (string) ($input['max'] ?? $request->query->get('max', ''));
    foreach ([$min, $max] as $d) {
      if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4))) {
        return new JsonResponse(['error' => 'min and max must be dates as YYYY-MM-DD'], 400);
      }
    }
    if ($min > $max) {
      return new JsonResponse(['error' => 'min is after max'], 400);
    }

    $storage = $this->entityTypeManager()->getStorage('timesheet');
    $ids = $storage->getQuery()
      // Access is the route's permission; the bot can't otherwise edit timesheets.
      ->accessCheck(FALSE)
      ->condition('work_date', [$min, $max], 'BETWEEN')
      ->condition('project.entity.client.entity.title', self::CLIENT_TITLE)
      ->execute();

    $updated = [];
    $already = [];
    foreach ($storage->loadMultiple($ids) as $timesheet) {
      if ($timesheet->get('imported')->value && $timesheet->get('client_invoiced')->value) {
        $already[] = (int) $timesheet->id();
        continue;
      }
      $timesheet->set('imported', TRUE)->set('client_invoiced', TRUE)->save();
      $updated[] = (int) $timesheet->id();
    }

    return new JsonResponse([
      'min' => $min,
      'max' => $max,
      'updated' => $updated,
      'already' => $already,
    ]);
  }

}
