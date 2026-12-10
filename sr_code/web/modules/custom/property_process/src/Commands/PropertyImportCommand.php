<?php

namespace Drupal\property_process\Commands;
use Drupal\property_process\PropertyCsvImporter;
use Drush\Commands\DrushCommands;

class PropertyImportCommand extends DrushCommands {

  /**
   * Command description here.
   *
   * @param $message
   *   Argument description.
   * @param array $options
   *   An associative array of options whose values come from cli, aliases, config, etc.
   * @option status
   *   status : Site status
   * @usage expteche_drush_command:message Welcome to exptechestatus
   *   Usage description
   *
   * @command expteche_drush_command:message
   * @aliases exp_message
   */
  public function print($message = 'Default message', $options = ['custom' => false]) {
    if ($options['custom']) {
      $this->logger()->log('notice',dt('Implementing Custom code'));
      # code
      return true;
    }
    return $this->logger()->log('success',dt('Message: @msg',['@msg'=>$message]));
  }

  /**
   * Command description here.
   *
   * @usage property_drush_command:import Import property
   *   Usage description
   *
   * @command property:import
   * @aliases property:imp
   */

  public function importProperty() {
    echo "Importing Property\n";

    $storage = \Drupal::entityTypeManager()->getStorage('propertyfile');
    $entities = $storage->loadByProperties(['status' => TRUE, 'file_status' => 'uploaded']);

    if (empty($entities)) {
      \Drupal::logger('property_process')->notice('No property file to process.');
      return;
    }

    foreach ($entities as $entity) {
      $id = $entity->id();
      echo "ID: $id | Label: " . $entity->label() . "\n";

      $results = PropertyCsvImporter::importFile($entity);
      if ($results === NULL) {
        $this->logger()->log('notice', "Entity ID: $id is already being imported, skipping.");
        continue;
      }

      if ($results['fatal']) {
        $this->logger()->log('error', $results['fatal']);
      }
      foreach ($results['errors'] as $error) {
        $this->logger()->log('error', $error);
      }
      foreach ($results['warnings'] as $warning) {
        $this->logger()->log('warning', $warning);
      }
      $this->logger()->log('notice', sprintf(
        'Entity ID: %s File status "%s": %d properties added, %d updated; %d rooms added, %d updated.',
        $id, $results['file_status'],
        $results['properties_inserted'], $results['properties_updated'],
        $results['rooms_inserted'], $results['rooms_updated']
      ));
    }
  }
}
