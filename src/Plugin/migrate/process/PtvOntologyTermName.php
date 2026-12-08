<?php

namespace Drupal\ptv_api\Plugin\migrate\process;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;
use Drupal\ptv_api\Service\PtvClient;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Converts PTV ontology term URIs to term names.
 *
 * Terms without a name in the requested language are left out.
 *
 * Available configuration keys:
 * - langcode: (optional) Language of the names. Defaults to 'fi'.
 *
 * Example usage with configuration:
 * @code
 * process:
 *   field_tags:
 *     -
 *       plugin: ptv_ontology_term_name
 *       source: ontologyTerms
 *       langcode: fi
 *     -
 *       plugin: entity_generate
 *       entity_type: taxonomy_term
 *       bundle: tags
 * @endcode
 */
#[MigrateProcess(
  id: 'ptv_ontology_term_name',
  handle_multiples: TRUE,
)]
class PtvOntologyTermName extends ProcessPluginBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs a PtvOntologyTermName plugin.
   *
   * @param array $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\ptv_api\Service\PtvClient $ptvClient
   *   The PTV client service.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected readonly PtvClient $ptvClient,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('ptv_api.client'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    if (empty($value)) {
      return [];
    }

    $langcode = $this->configuration['langcode'] ?? 'fi';
    $names = [];
    foreach ($this->lookup((array) $value) as $term) {
      if (!empty($term['name'][$langcode])) {
        $names[] = $term['name'][$langcode];
      }
    }

    return $names;
  }

  /**
   * Fetches the PTV items for the given values.
   *
   * @param string[] $values
   *   Values to look up.
   *
   * @return array
   *   PTV items, each with a 'name' array keyed by langcode.
   */
  protected function lookup(array $values): array {
    return $this->ptvClient->getOntologyTerms($values);
  }

  /**
   * {@inheritdoc}
   */
  public function multiple() {
    return TRUE;
  }

}
