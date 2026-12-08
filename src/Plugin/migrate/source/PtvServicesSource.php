<?php

namespace Drupal\ptv_api\Plugin\migrate\source;

use Drupal\migrate\Attribute\MigrateSource;
use Drupal\migrate\Row;

/**
 * Basic custom migrate source plugin.
 */
#[MigrateSource(
  id: 'ptv_services_source'
)]
class PtvServicesSource extends PtvSourceBase {

  /**
   * {@inheritdoc}
   */
  public function initializeIterator() {
    $rows = $this->ptvClient->serviceSearch($this->params);

    $rows = $this->injectLangcodeToArray($rows);

    // Return an \Iterator over your source data.
    return new \ArrayIterator($rows);
  }

  /**
   * {@inheritdoc}
   *
   * Adds the service's general description as the "generalDescription"
   * source property, in the migrated language when one is set. Use e.g.
   * generalDescription/backgroundDescription in the process pipeline.
   */
  public function prepareRow(Row $row): bool {
    $content_id = $row->getSourceProperty('generalDescriptionContentId');
    if ($content_id) {
      $language_versions = $this->ptvClient->getGeneralDescription($content_id)['languageVersions'] ?? [];
      $row->setSourceProperty('generalDescription', $this->langcode ? ($language_versions[$this->langcode] ?? NULL) : $language_versions);
    }
    return parent::prepareRow($row);
  }

  /**
   * {@inheritdoc}
   */
  public function __toString() {
    return 'PTV API Services Source';
  }

}
