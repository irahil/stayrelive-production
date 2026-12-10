<?php

declare(strict_types=1);

namespace Drupal\propertyfile;

use Drupal\Core\Url;

/**
 * Builds the import summary shown on a propertyfile's page.
 */
final class PropertyfileSummary {

  /**
   * Imported properties listed on the page; the rest are counted.
   */
  const PROPERTIES_SHOWN = 50;

  /**
   * Label and badge tone for each file_status.
   */
  const STATUSES = [
    'uploaded' => ['Waiting to import', 'info'],
    'processing' => ['Importing', 'progress'],
    'completed' => ['Completed', 'success'],
    'completed with error' => ['Completed with problems', 'warning'],
    'error' => ['Failed', 'error'],
  ];

  /**
   * Returns the render array for a propertyfile's summary.
   */
  public static function build(PropertyfileInterface $entity): array {
    $file_status = (string) $entity->get('file_status')->value;
    [$status_label, $tone] = self::STATUSES[$file_status] ?? [$file_status !== '' ? ucfirst($file_status) : 'Not set', 'neutral'];

    $info = json_decode((string) $entity->get('info')->value, TRUE);
    $property_nids = array_map('intval', $info['property_nids'] ?? []);
    $room_nids = array_map('intval', $info['room_nids'] ?? []);

    // Skipped rows and warnings are stored one per line; warnings are prefixed.
    $errors = $warnings = [];
    foreach (preg_split('/\R/', (string) $entity->get('error')->value, -1, PREG_SPLIT_NO_EMPTY) as $line) {
      if (str_starts_with($line, 'Warning: ')) {
        $warnings[] = substr($line, strlen('Warning: '));
      }
      else {
        $errors[] = $line;
      }
    }

    $file = $entity->get('file')->entity;
    $date_formatter = \Drupal::service('date.formatter');
    $owner = $entity->getOwner();

    return [
      '#theme' => 'propertyfile_summary',
      '#label' => $entity->label(),
      '#status_label' => $status_label,
      '#tone' => $tone,
      '#notice' => self::notice($file_status, (bool) $entity->get('status')->value),
      '#actions' => self::actions($entity, $file_status, (bool) $property_nids, $file ? $file->createFileUrl(FALSE) : NULL),
      '#stats' => [
        ['label' => t('Properties'), 'value' => count($property_nids)],
        ['label' => t('Rooms'), 'value' => count($room_nids)],
        ['label' => t('Live on site'), 'value' => self::publishedCount(array_merge($property_nids, $room_nids))],
        ['label' => t('Rows skipped'), 'value' => count($errors), 'tone' => $errors ? 'error' : NULL],
        ['label' => t('Warnings'), 'value' => count($warnings), 'tone' => $warnings ? 'warning' : NULL],
      ],
      '#details' => [
        ['label' => t('File'), 'value' => $file ? $file->getFilename() . ' (' . format_size($file->getSize()) . ')' : t('No file attached')],
        ['label' => t('Vendor'), 'value' => self::vendorLabel((int) $entity->get('vendor_id')->value)],
        ['label' => t('Uploaded by'), 'value' => $owner && !$owner->isAnonymous() ? $owner->getDisplayName() : t('Unknown')],
        ['label' => t('Uploaded on'), 'value' => $date_formatter->format((int) $entity->get('created')->value, 'medium')],
        ['label' => t('Last updated'), 'value' => $date_formatter->format((int) $entity->get('changed')->value, 'medium')],
        ['label' => t('Enabled'), 'value' => $entity->get('status')->value ? t('Yes') : t('No – the import skips this file')],
      ],
      '#errors' => $errors,
      '#warnings' => $warnings,
      '#properties' => self::properties($property_nids, $room_nids),
      '#properties_more' => max(0, count($property_nids) - self::PROPERTIES_SHOWN),
      '#imported' => in_array($file_status, ['completed', 'completed with error'], TRUE),
      '#attached' => ['library' => ['propertyfile/summary']],
      '#cache' => ['tags' => $entity->getCacheTags(), 'max-age' => 0],
    ];
  }

  /**
   * Explains what is happening, for statuses that need it.
   */
  protected static function notice(string $file_status, bool $enabled): ?string {
    if (!$enabled) {
      return (string) t('This file is disabled, so it will not be imported. Edit it and tick Enabled to import it.');
    }
    return match ($file_status) {
      'uploaded' => (string) t('This file has not been imported yet. Click Import now to import it.'),
      'processing' => (string) t('This file is being imported. If the import was interrupted (for example the browser tab was closed), click Re-import.'),
      'error' => (string) t('Nothing was imported. Fix the problem below and click Re-import, or upload a corrected file.'),
      default => NULL,
    };
  }

  /**
   * Builds the action buttons, leaving out any the user can't use.
   */
  protected static function actions(PropertyfileInterface $entity, string $file_status, bool $has_nodes, ?string $file_url): array {
    $here = ['query' => ['destination' => $entity->toUrl()->toString()]];
    $buttons = [];

    $routes = \Drupal::service('router.route_provider');
    $route_exists = fn($name) => count($routes->getRoutesByNames([$name])) > 0;

    if ($route_exists('inventory_management.propertyfile_import') && $entity->get('status')->value) {
      $buttons['import'] = [
        Url::fromRoute('inventory_management.propertyfile_import', ['propertyfile' => $entity->id()], $here),
        $file_status === 'uploaded' ? t('Import now') : t('Re-import'),
        $file_status === 'uploaded' ? 'primary' : NULL,
      ];
    }
    if ($has_nodes && $route_exists('inventory_management.propertyfile_publish')) {
      foreach (['publish' => [t('Publish all'), 'primary'], 'unpublish' => [t('Unpublish all'), NULL]] as $op => [$title, $style]) {
        $buttons[$op] = [
          Url::fromRoute('inventory_management.propertyfile_publish', ['propertyfile' => $entity->id(), 'op' => $op], $here),
          $title,
          $style,
        ];
      }
    }
    if ($file_url) {
      $buttons['download'] = [Url::fromUri($file_url), t('Download CSV'), NULL];
    }
    $buttons['edit'] = [$entity->toUrl('edit-form'), t('Edit'), NULL];
    $buttons['delete'] = [$entity->toUrl('delete-form'), t('Delete'), 'danger'];

    $links = [];
    foreach ($buttons as $key => [$url, $title, $style]) {
      if ($url->isExternal() || $url->access()) {
        $links[$key] = [
          '#type' => 'link',
          '#title' => $title,
          '#url' => $url,
          '#attributes' => ['class' => array_filter(['button', 'button--small', $style ? "button--$style" : NULL])],
        ];
      }
    }
    return $links;
  }

  /**
   * Counts how many of the nodes are published.
   */
  protected static function publishedCount(array $nids): int {
    if (!$nids) {
      return 0;
    }
    return (int) \Drupal::database()->select('node_field_data', 'n')
      ->condition('n.nid', $nids, 'IN')
      ->condition('n.status', 1)
      ->countQuery()->execute()->fetchField();
  }

  /**
   * Lists the first imported properties with their room counts.
   */
  public static function properties(array $property_nids, array $room_nids): array {
    $shown = array_slice($property_nids, 0, self::PROPERTIES_SHOWN);
    if (!$shown) {
      return [];
    }
    $db = \Drupal::database();

    $rooms = [];
    if ($room_nids) {
      $query = $db->select('node__field_parent_id', 'p')
        ->condition('p.entity_id', $room_nids, 'IN')
        ->condition('p.field_parent_id_target_id', $shown, 'IN');
      $query->addField('p', 'field_parent_id_target_id', 'parent');
      $query->addExpression('COUNT(*)', 'rooms');
      $query->groupBy('p.field_parent_id_target_id');
      $rooms = $query->execute()->fetchAllKeyed();
    }

    $nodes = $db->select('node_field_data', 'n')
      ->fields('n', ['nid', 'title', 'status'])
      ->condition('n.nid', $shown, 'IN')
      ->execute()->fetchAllAssoc('nid');

    $rows = [];
    foreach ($shown as $nid) {
      if (!isset($nodes[$nid])) {
        $rows[] = ['title' => t('Deleted property (node @nid)', ['@nid' => $nid]), 'rooms' => 0, 'published' => NULL];
        continue;
      }
      $rows[] = [
        'title' => $nodes[$nid]->title,
        'url' => Url::fromRoute('entity.node.canonical', ['node' => $nid])->toString(),
        'edit_url' => Url::fromRoute('entity.node.edit_form', ['node' => $nid])->toString(),
        'rooms' => (int) ($rooms[$nid] ?? 0),
        'published' => (bool) $nodes[$nid]->status,
      ];
    }
    return $rows;
  }

  /**
   * Returns "Name (ID n)", or a note when the vendor doesn't exist.
   */
  protected static function vendorLabel(int $vendor_id): string {
    if ($vendor_id <= 0) {
      return (string) t('Not set');
    }
    $vendor = \Drupal::entityTypeManager()->hasDefinition('propertyvendor')
      ? \Drupal::entityTypeManager()->getStorage('propertyvendor')->load($vendor_id)
      : NULL;
    return $vendor
      ? $vendor->get('name')->value . ' (ID ' . $vendor_id . ')'
      : (string) t('ID @id – no vendor with this ID, so properties are tagged "stayrelive"', ['@id' => $vendor_id]);
  }

}
