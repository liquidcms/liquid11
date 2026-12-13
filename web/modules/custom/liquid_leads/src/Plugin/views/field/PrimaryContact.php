<?php

declare(strict_types=1);

namespace Drupal\liquid_leads\Plugin\views\field;

use Drupal\Component\Utility\Html;
use Drupal\Core\Render\Markup;
use Drupal\node\NodeInterface;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;

/**
 * Shows the lead's primary contact: name, then email.
 */
#[ViewsField('liquid_leads_primary_contact')]
class PrimaryContact extends FieldPluginBase {

  /**
   * {@inheritdoc}
   */
  public function query() {
    // Computed from the loaded entity.
  }

  /**
   * {@inheritdoc}
   */
  public function render(ResultRow $values) {
    $node = $this->getEntity($values);
    if (!$node instanceof NodeInterface) {
      return '';
    }
    /** @var \Drupal\liquid_leads\LeadManager $manager */
    $manager = \Drupal::service('liquid_leads.lead_manager');
    $primary = $manager->getPrimaryContacts($node);
    if (!$primary) {
      return Markup::create('<em>' . Html::escape((string) $this->t('none')) . '</em>');
    }
    $out = [];
    foreach ($primary as $contact) {
      $name = trim((string) $contact->get('field_contact_name')->value);
      $email = trim((string) $contact->get('field_contact_email')->value);
      $out[] = Html::escape($name !== '' ? $name : '?') . ($email !== '' ? '<br><small>' . Html::escape($email) . '</small>' : '');
    }
    $html = implode('<hr>', $out);
    if ($cc = $manager->ccContacts($node)) {
      $names = [];
      foreach ($cc as $email => $c) {
        $n = trim((string) $c->get('field_contact_name')->value);
        $names[] = $n !== '' ? $n : $email;
      }
      $html .= '<br><small>' . Html::escape((string) $this->t('CC: @names', ['@names' => implode(', ', $names)])) . '</small>';
    }
    if (count($primary) > 1) {
      $html = '<strong>' . Html::escape((string) $this->t('@n primaries!', ['@n' => count($primary)])) . '</strong><br>' . $html;
    }
    return Markup::create($html);
  }

}
