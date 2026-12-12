<?php

declare(strict_types=1);

namespace Drupal\liquid_leads\Config;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryOverrideInterface;
use Drupal\Core\Config\StorageInterface;

/**
 * Routes mail sent by liquid_leads through the liquid_leads_html plugin.
 *
 * Done as a config override, not by editing system.mail, so the routing
 * cannot be lost by a config import or export and no other site mail changes.
 */
class MailInterfaceOverride implements ConfigFactoryOverrideInterface {

  /**
   * {@inheritdoc}
   */
  public function loadOverrides($names) {
    if (in_array('system.mail', $names, TRUE)) {
      return ['system.mail' => ['interface' => ['liquid_leads' => 'liquid_leads_html']]];
    }
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheSuffix() {
    return 'liquid_leads';
  }

  /**
   * {@inheritdoc}
   */
  public function createConfigObject($name, $collection = StorageInterface::DEFAULT_COLLECTION) {
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheableMetadata($name) {
    return new CacheableMetadata();
  }

}
