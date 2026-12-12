<?php

declare(strict_types=1);

namespace Drupal\liquid_leads\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\liquid_leads\Form\UnsubscribeForm;
use Drupal\liquid_leads\LeadManager;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Unsubscribe page, RFC 8058 one-click endpoint and confirmation page.
 */
class UnsubscribeController extends ControllerBase {

  public function __construct(protected LeadManager $leadManager) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get('liquid_leads.lead_manager'));
  }

  /**
   * GET: a confirm form. POST with List-Unsubscribe=One-Click: unsubscribe.
   */
  public function page(string $lead, string $token, Request $request): array|Response {
    $node = $this->entityTypeManager()->getStorage('node')->load($lead);
    $email = $node instanceof NodeInterface ? $this->leadManager->emailForToken($node, $token) : NULL;

    // RFC 8058 one-click: mail providers POST "List-Unsubscribe=One-Click".
    if ($request->isMethod('POST') && $request->request->get('List-Unsubscribe') === 'One-Click') {
      if (!$email) {
        return new Response('Invalid unsubscribe link.', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
      }
      $this->leadManager->unsubscribe($node, [$email], 'list_header');
      return new Response('Unsubscribed.', 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    if (!$email) {
      return [
        '#markup' => '<p>' . $this->t('Sorry, this unsubscribe link is not valid or has expired. To stop emails from LiquidCMS, just reply to the email and say so, or write to peter@liquidcms.ca, and we will remove you.') . '</p>',
        '#cache' => ['max-age' => 0],
      ];
    }
    return $this->formBuilder()->getForm(UnsubscribeForm::class, $node, $email);
  }

  /**
   * Confirmation page.
   */
  public function done(): array {
    return [
      '#markup' => '<p>' . $this->t('You have been unsubscribed. LiquidCMS will not email you again. Sorry for the bother.') . '</p>',
      '#cache' => ['max-age' => 0],
    ];
  }

}
