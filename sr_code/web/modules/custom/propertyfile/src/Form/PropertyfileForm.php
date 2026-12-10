<?php

declare(strict_types=1);

namespace Drupal\propertyfile\Form;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\property_process\PropertyCsvImporter;

/**
 * Form controller for the propertyfile entity edit forms.
 */
final class PropertyfileForm extends ContentEntityForm {

  /**
   * File statuses an admin can pick when editing.
   */
  const FILE_STATUSES = [
    'uploaded' => 'Uploaded – import when saved',
    'processing' => 'Processing',
    'completed' => 'Completed',
    'completed with error' => 'Completed with error',
    'error' => 'Error',
  ];

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    $is_new = $this->entity->isNew();

    if (isset($form['label']['widget'][0]['value'])) {
      $form['label']['widget'][0]['value']['#description'] = $this->t('Optional. Defaults to "File" and the upload date.');
    }

    if (isset($form['file'])) {
      $form['file']['widget'][0]['#required'] = TRUE;
      $sample_csv_path = \Drupal::service('extension.list.module')->getPath('propertyfile') . '/property_import_sample.csv';
      $form['file']['sample_csv'] = [
        '#type' => 'link',
        '#title' => $this->t('Download sample CSV'),
        '#url' => Url::fromUri('base:' . $sample_csv_path),
        '#attributes' => ['download' => 'property_import_sample.csv'],
        '#prefix' => '<div class="form-item">',
        '#suffix' => '</div>',
        '#weight' => 100,
      ];
    }

    // Pick the vendor by name instead of typing its ID.
    $vendor_options = $this->vendorOptions();
    if ($vendor_options && isset($form['vendor_id']['widget'][0]['value'])) {
      $element = &$form['vendor_id']['widget'][0]['value'];
      $element['#type'] = 'select';
      $element['#title'] = $this->t('Vendor');
      $element['#description'] = $this->t('Properties in the file are tagged with this vendor.');
      $element['#options'] = $vendor_options;
      $element['#empty_option'] = $this->t('- Select a vendor -');
      $element['#required'] = TRUE;
      unset($element['#min'], $element['#max'], $element['#step'], $element['#placeholder']);
    }

    // Filled in by the import, shown on the file's page instead.
    $form['error']['#access'] = FALSE;
    $form['info']['#access'] = FALSE;

    if ($is_new) {
      // New files are always waiting to be imported.
      $form['file_status']['#access'] = FALSE;
    }
    elseif (isset($form['file_status']['widget'][0]['value'])) {
      $element = &$form['file_status']['widget'][0]['value'];
      $current = (string) $this->entity->get('file_status')->value;
      $element['#type'] = 'select';
      $element['#options'] = array_map(fn($label) => $this->t($label), self::FILE_STATUSES)
        + ($current !== '' ? [$current => $current] : []);
      $element['#description'] = $this->t('Choose "Uploaded" to import the file again when you save.');
      unset($element['#size'], $element['#maxlength']);
    }

    return $form;
  }

  /**
   * Returns enabled vendors (id => name), plus the file's current vendor.
   */
  protected function vendorOptions(): array {
    if (!$this->entityTypeManager->hasDefinition('propertyvendor')) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('propertyvendor');
    $options = [];
    foreach ($storage->loadByProperties(['status' => 1]) as $vendor) {
      $options[$vendor->id()] = $vendor->get('name')->value;
    }
    natcasesort($options);

    // Keep an existing value selectable even if that vendor is disabled or gone.
    $current = (int) $this->entity->get('vendor_id')->value;
    if ($current > 0 && !isset($options[$current])) {
      $vendor = $storage->load($current);
      $options[$current] = $vendor
        ? $this->t('@name (disabled)', ['@name' => $vendor->get('name')->value])
        : $this->t('ID @id (vendor not found)', ['@id' => $current]);
    }
    return $options;
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state): int {
    if (trim((string) $this->entity->label()) === '') {
      $this->entity->set('label', 'File ' . date('Y-m-d\TH:i:s'));
    }
    if ($this->entity->isNew()) {
      $this->entity->set('file_status', 'uploaded');
    }

    $result = parent::save($form, $form_state);

    $message_args = ['%label' => $this->entity->toLink()->toString()];
    $logger_args = [
      '%label' => $this->entity->label(),
      'link' => $this->entity->toLink($this->t('View'))->toString(),
    ];

    switch ($result) {
      case SAVED_NEW:
        $this->messenger()->addStatus($this->t('New propertyfile %label has been created.', $message_args));
        $this->logger('propertyfile')->notice('New propertyfile %label has been created.', $logger_args);
        break;

      case SAVED_UPDATED:
        $this->messenger()->addStatus($this->t('The propertyfile %label has been updated.', $message_args));
        $this->logger('propertyfile')->notice('The propertyfile %label has been updated.', $logger_args);
        break;

      default:
        throw new \LogicException('Could not save the entity.');
    }

    // Import straight away, with a progress bar, like the upload page does.
    // The batch returns to the file's page when it finishes.
    if ($this->entity->get('file_status')->value === 'uploaded'
      && $this->entity->get('status')->value
      && class_exists(PropertyCsvImporter::class)) {
      batch_set(PropertyCsvImporter::batch($this->entity->id()));
    }

    $form_state->setRedirectUrl($this->entity->toUrl());

    return $result;
  }

}
