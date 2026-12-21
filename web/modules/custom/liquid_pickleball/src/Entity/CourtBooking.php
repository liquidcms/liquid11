<?php

declare(strict_types=1);

namespace Drupal\liquid_pickleball\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Routing\DefaultHtmlRouteProvider;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItem;
use Drupal\liquid_pickleball\CourtBookingAccessControlHandler;
use Drupal\liquid_pickleball\CourtBookingListBuilder;
use Drupal\liquid_pickleball\Form\CourtBookingDeleteForm;
use Drupal\liquid_pickleball\Form\CourtBookingForm;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;
use Drupal\views\EntityViewsData;

/**
 * A member's request for RA Centre courts on one date and time.
 *
 * There is no page for a booking (no canonical link): members see theirs on
 * /pickleball and edit them from there.
 */
#[ContentEntityType(
  id: 'court_booking',
  label: new TranslatableMarkup('Court booking'),
  label_collection: new TranslatableMarkup('Court bookings'),
  label_singular: new TranslatableMarkup('court booking'),
  label_plural: new TranslatableMarkup('court bookings'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'label' => 'title',
    'owner' => 'uid',
  ],
  handlers: [
    'list_builder' => CourtBookingListBuilder::class,
    'views_data' => EntityViewsData::class,
    'access' => CourtBookingAccessControlHandler::class,
    'form' => [
      'default' => CourtBookingForm::class,
      'add' => CourtBookingForm::class,
      'edit' => CourtBookingForm::class,
      'delete' => CourtBookingDeleteForm::class,
    ],
    'route_provider' => [
      'html' => DefaultHtmlRouteProvider::class,
    ],
  ],
  links: [
    'add-form' => '/pickleball/booking/add',
    'edit-form' => '/pickleball/booking/{court_booking}/edit',
    'delete-form' => '/pickleball/booking/{court_booking}/delete',
    'collection' => '/admin/content/court-bookings',
  ],
  admin_permission: 'administer court bookings',
  base_table: 'court_booking',
  label_count: [
    'singular' => '@count court booking',
    'plural' => '@count court bookings',
  ],
)]
class CourtBooking extends ContentEntityBase implements EntityOwnerInterface {

  use EntityChangedTrait;
  use EntityOwnerTrait;

  /**
   * Request states. The booker moves a request on from 'requested'.
   */
  public const STATUSES = [
    'requested' => 'Requested',
    'booking' => 'Booking now',
    'booked' => 'Booked',
    'partial' => 'Partly booked',
    'failed' => 'Not booked',
    'cancelled' => 'Cancelled',
  ];

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields += static::ownerBaseFieldDefinitions($entity_type);

    $fields['uid']
      ->setLabel(t('Member'))
      ->setDescription(t('Who the courts are for.'))
      ->setDisplayOptions('form', [
        'type' => 'entity_reference_autocomplete',
        'weight' => 20,
      ])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Generated on save (see preSave()).
    $fields['title'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Title'))
      ->setSetting('max_length', 255);

    $fields['booking_date'] = BaseFieldDefinition::create('datetime')
      ->setLabel(t('Date'))
      ->setRequired(TRUE)
      ->setSetting('datetime_type', DateTimeItem::DATETIME_TYPE_DATE)
      ->setDisplayOptions('form', [
        'type' => 'datetime_default',
        'weight' => -10,
      ])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // 'HH:MM', Ottawa time. Options come from the settings page.
    $fields['start_time'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Time'))
      ->setRequired(TRUE)
      ->setSetting('allowed_values_function', 'liquid_pickleball_start_time_options')
      // Most bookings are 1-3 PM.
      ->setDefaultValue('13:00')
      ->setDisplayOptions('form', [
        'type' => 'options_select',
        'weight' => -8,
      ])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Always 2 for now; kept as a field so the booker never has to assume.
    $fields['hours'] = BaseFieldDefinition::create('integer')
      ->setLabel(t('Hours'))
      ->setRequired(TRUE)
      ->setDefaultValue(2)
      ->setSetting('min', 1)
      ->setSetting('max', 4)
      ->setDisplayOptions('form', [
        'type' => 'number',
        'weight' => 22,
      ])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    $fields['courts'] = BaseFieldDefinition::create('list_integer')
      ->setLabel(t('Courts'))
      ->setRequired(TRUE)
      ->setDefaultValue(2)
      ->setSetting('allowed_values', [1 => '1', 2 => '2', 3 => '3', 4 => '4'])
      ->setDisplayOptions('form', [
        'type' => 'options_select',
        'weight' => -6,
      ])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // Court 7 sits between 1-3 and 4-6 and is less liked; the booker skips
    // it unless this is ticked.
    $fields['allow_court_7'] = BaseFieldDefinition::create('boolean')
      ->setLabel(t('Allow court 7'))
      ->setDescription(t('Court 7 is the less preferred court. Leave unticked to never book it.'))
      ->setDefaultValue(FALSE)
      ->setDisplayOptions('form', [
        'type' => 'boolean_checkbox',
        'weight' => -4,
        'settings' => ['display_label' => TRUE],
      ])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    $fields['status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Status'))
      ->setRequired(TRUE)
      ->setDefaultValue('requested')
      ->setSetting('allowed_values', self::STATUSES)
      ->setDisplayOptions('form', [
        'type' => 'options_select',
        'weight' => 24,
      ])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // What the booker did, e.g. "Courts 3 and 4, order 12345".
    $fields['result'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Booking result'))
      ->setDisplayOptions('form', [
        'type' => 'string_textarea',
        'weight' => 26,
        'settings' => ['rows' => 3],
      ])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(t('Created'));

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(t('Changed'));

    return $fields;
  }

  /**
   * The date as Y-m-d, or '' if unset.
   */
  public function getDate(): string {
    return (string) $this->get('booking_date')->value;
  }

  /**
   * Start as 'HH:MM'.
   */
  public function getStartTime(): string {
    return (string) $this->get('start_time')->value;
  }

  public function getHours(): int {
    return (int) ($this->get('hours')->value ?: 2);
  }

  public function getCourts(): int {
    return (int) $this->get('courts')->value;
  }

  public function allowsCourt7(): bool {
    return (bool) $this->get('allow_court_7')->value;
  }

  /**
   * "2" or "2 (court 7 OK)", for lists.
   */
  public function formatCourts(): string {
    return $this->getCourts() . ($this->allowsCourt7() ? ' (court 7 OK)' : '');
  }

  public function getStatus(): string {
    return (string) $this->get('status')->value;
  }

  /**
   * "Sat, Dec 26, 2026".
   */
  public function formatDate(): string {
    $date = $this->getDate();
    return $date ? (new \DateTimeImmutable($date))->format('D, M j, Y') : '';
  }

  /**
   * "10:00 AM – 12:00 PM".
   */
  public function formatTimeRange(): string {
    return liquid_pickleball_format_time_range($this->getStartTime(), $this->getHours());
  }

  /**
   * {@inheritdoc}
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);
    $courts = $this->getCourts();
    $label = sprintf('%s, %s, %d %s', $this->formatDate(), $this->formatTimeRange(), $courts, $courts === 1 ? 'court' : 'courts');
    $this->set('title', mb_substr($label, 0, 255));
  }

}
