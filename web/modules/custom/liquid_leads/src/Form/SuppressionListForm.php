<?php

declare(strict_types=1);

namespace Drupal\liquid_leads\Form;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Pager\PagerManagerInterface;
use Drupal\Core\Url;
use Drupal\liquid_leads\Suppression;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shows the suppression list, with add and remove.
 */
class SuppressionListForm extends FormBase {

  protected const PER_PAGE = 50;

  protected const SOURCE_LABELS = [
    'link' => 'Unsubscribe link',
    'list_header' => 'Email app unsubscribe button',
    'manual' => 'Added by you',
    'bounce' => 'Bounce',
  ];

  public function __construct(
    protected Suppression $suppression,
    protected DateFormatterInterface $dateFormatter,
    protected PagerManagerInterface $pagerManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('liquid_leads.suppression'),
      $container->get('date.formatter'),
      $container->get('pager.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'liquid_leads_suppression_list';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $search = trim((string) $this->getRequest()->query->get('search', ''));

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Addresses and domains that are never emailed, whatever lead they appear on. Entries come from the unsubscribe link, the email app\'s unsubscribe button, or "Mark lead unsubscribed". Removing an entry does not change any lead\'s status.') . '</p>',
    ];

    $form['add'] = [
      '#type' => 'details',
      '#title' => $this->t('Add an address or domain'),
      '#open' => FALSE,
    ];
    $form['add']['value'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Email address or domain'),
      '#description' => $this->t('An address (jane@example.com) blocks that address. A bare domain (example.com) blocks everyone at that domain.'),
    ];
    $form['add']['submit_add'] = [
      '#type' => 'submit',
      '#value' => $this->t('Add to list'),
      '#submit' => ['::addSubmit'],
      '#validate' => ['::addValidate'],
      '#limit_validation_errors' => [['value']],
    ];

    $form['filter'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['form--inline', 'clearfix']],
    ];
    $form['filter']['search'] = [
      '#type' => 'search',
      '#title' => $this->t('Search'),
      '#default_value' => $search,
      '#size' => 30,
    ];
    $form['filter']['submit_search'] = [
      '#type' => 'submit',
      '#value' => $this->t('Filter'),
      '#submit' => ['::searchSubmit'],
      '#limit_validation_errors' => [['search']],
    ];

    $total = $this->suppression->count($search);
    $page = $this->pagerManager->createPager($total, self::PER_PAGE)->getCurrentPage();
    $options = [];
    foreach ($this->suppression->list(self::PER_PAGE, $page * self::PER_PAGE, $search) as $row) {
      $lead = '';
      if ($row->lead_nid) {
        $lead = [
          'data' => [
            '#type' => 'link',
            '#title' => $this->t('Lead @nid', ['@nid' => $row->lead_nid]),
            '#url' => Url::fromRoute('entity.node.canonical', ['node' => $row->lead_nid]),
          ],
        ];
      }
      $options[$row->id] = [
        'entry' => $row->email !== '' ? $row->email : $this->t('Whole domain: @d', ['@d' => $row->domain]),
        'source' => $this->t(self::SOURCE_LABELS[$row->source] ?? $row->source),
        'created' => $this->dateFormatter->format((int) $row->created, 'short'),
        'lead' => $lead,
      ];
    }
    $form['entries'] = [
      '#type' => 'tableselect',
      '#header' => [
        'entry' => $this->t('Address / domain'),
        'source' => $this->t('How it was added'),
        'created' => $this->t('Date'),
        'lead' => $this->t('Lead'),
      ],
      '#options' => $options,
      '#empty' => $search !== '' ? $this->t('No entries match "@s".', ['@s' => $search]) : $this->t('The suppression list is empty.'),
      '#caption' => $this->formatPlural($total, '1 entry', '@count entries'),
    ];
    $form['pager'] = ['#type' => 'pager'];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['remove'] = [
      '#type' => 'submit',
      '#value' => $this->t('Remove selected'),
      '#button_type' => 'danger',
      '#access' => (bool) $options,
      '#limit_validation_errors' => [['entries']],
    ];
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  /**
   * Validates the add field.
   */
  public function addValidate(array &$form, FormStateInterface $form_state): void {
    $value = Suppression::normalize((string) $form_state->getValue('value'));
    if ($value === '') {
      $form_state->setErrorByName('value', $this->t('Enter an address or a domain.'));
    }
    elseif (str_contains($value, '@') ? !filter_var($value, FILTER_VALIDATE_EMAIL) : !preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $value)) {
      $form_state->setErrorByName('value', $this->t('"@v" is not a valid address or domain.', ['@v' => $value]));
    }
  }

  /**
   * Adds an entry.
   */
  public function addSubmit(array &$form, FormStateInterface $form_state): void {
    $value = Suppression::normalize((string) $form_state->getValue('value'));
    $added = str_contains($value, '@') ? $this->suppression->add($value, 'manual') : $this->suppression->addDomain($value, 'manual');
    $added
      ? $this->messenger()->addStatus($this->t('Added @v to the suppression list.', ['@v' => $value]))
      : $this->messenger()->addWarning($this->t('@v is already on the list.', ['@v' => $value]));
  }

  /**
   * Applies the search filter.
   */
  public function searchSubmit(array &$form, FormStateInterface $form_state): void {
    $search = trim((string) $form_state->getValue('search'));
    $form_state->setRedirect('liquid_leads.suppression', [], $search !== '' ? ['query' => ['search' => $search]] : []);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    if ($form_state->getTriggeringElement()['#parents'] === ['remove'] && !array_filter((array) $form_state->getValue('entries'))) {
      $form_state->setErrorByName('entries', $this->t('Select at least one entry to remove.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $ids = array_keys(array_filter((array) $form_state->getValue('entries')));
    $n = $this->suppression->removeIds($ids);
    $this->messenger()->addStatus($this->formatPlural($n, 'Removed 1 entry. That address can be emailed again.', 'Removed @count entries. Those addresses can be emailed again.'));
    $this->logger('liquid_leads')->notice('Removed @n suppression entries (ids @ids).', ['@n' => $n, '@ids' => implode(',', $ids)]);
  }

}
