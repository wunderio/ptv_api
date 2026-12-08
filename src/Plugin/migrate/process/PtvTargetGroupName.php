<?php

namespace Drupal\ptv_api\Plugin\migrate\process;

use Drupal\migrate\Attribute\MigrateProcess;

/**
 * Converts PTV target group codes to target group names.
 *
 * Target groups without a name in the requested language are left out.
 *
 * Available configuration keys:
 * - langcode: (optional) Language of the names. Defaults to 'fi'.
 *
 * Example usage with configuration:
 * @code
 * process:
 *   field_target_groups:
 *     -
 *       plugin: ptv_target_group_name
 *       source: targetGroups
 *       langcode: fi
 *     -
 *       plugin: entity_generate
 *       entity_type: taxonomy_term
 *       bundle: target_groups
 * @endcode
 */
#[MigrateProcess(
  id: 'ptv_target_group_name',
  handle_multiples: TRUE,
)]
class PtvTargetGroupName extends PtvOntologyTermName {

  /**
   * {@inheritdoc}
   */
  protected function lookup(array $values): array {
    return $this->ptvClient->getTargetGroups($values);
  }

}
