<?php

namespace Drupal\ptv_api\Plugin\migrate\process;

use Drupal\migrate\Attribute\MigrateProcess;

/**
 * Converts PTV service class codes to service class names.
 *
 * Service classes without a name in the requested language are left out.
 *
 * Available configuration keys:
 * - langcode: (optional) Language of the names. Defaults to 'fi'.
 *
 * Example usage with configuration:
 * @code
 * process:
 *   field_service_classes:
 *     -
 *       plugin: ptv_service_class_name
 *       source: serviceClasses
 *       langcode: fi
 *     -
 *       plugin: entity_generate
 *       entity_type: taxonomy_term
 *       bundle: service_classes
 * @endcode
 */
#[MigrateProcess(
  id: 'ptv_service_class_name',
  handle_multiples: TRUE,
)]
class PtvServiceClassName extends PtvOntologyTermName {

  /**
   * {@inheritdoc}
   */
  protected function lookup(array $values): array {
    return $this->ptvClient->getServiceClasses($values);
  }

}
