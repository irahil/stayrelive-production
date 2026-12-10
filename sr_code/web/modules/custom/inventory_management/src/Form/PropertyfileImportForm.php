<?php

namespace Drupal\inventory_management\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\property_process\PropertyCsvImporter;
use Drupal\propertyfile\PropertyfileInterface;

/**
 * Imports (or re-imports) a propertyfile's CSV, with a progress bar.
 */
class PropertyfileImportForm extends ConfirmFormBase {

  /**
   * The Propertyfile being imported.
   *
   * @var \Drupal\propertyfile\PropertyfileInterface
   */
  protected $propertyfile;

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'inventory_propertyfile_import_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, PropertyfileInterface $propertyfile = NULL) {
    $this->propertyfile = $propertyfile;

    if (!$propertyfile->get('status')->value) {
      $form['disabled'] = [
        '#markup' => $this->t('This file is disabled. Edit it and tick Enabled before importing it.'),
      ];
      $form['back'] = [
        '#type' => 'link',
        '#title' => $this->t('Back'),
        '#url' => $this->getCancelUrl(),
      ];
      return $form;
    }

    return parent::buildForm($form, $form_state);
  }

  /**
   * Whether the file has never been imported.
   */
  protected function isFirstImport(): bool {
    return $this->propertyfile->get('file_status')->value === 'uploaded';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->isFirstImport()
      ? $this->t('Import %label now?', ['%label' => $this->propertyfile->label()])
      : $this->t('Re-import %label?', ['%label' => $this->propertyfile->label()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    $description = $this->t('Properties already on the site are matched by name and coordinates and updated, so nothing is duplicated. New properties and rooms are saved unpublished.');
    if ($this->propertyfile->get('file_status')->value === 'processing') {
      $description = $this->t('This file is marked as importing. Only continue if that import was interrupted, for example by closing the browser tab.') . ' ' . $description;
    }
    return $description;
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->isFirstImport() ? $this->t('Import now') : $this->t('Re-import');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    return $this->propertyfile->toUrl();
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    // The importer only takes files that are waiting to be imported.
    $this->propertyfile->set('file_status', 'uploaded');
    $this->propertyfile->set('error', '');
    $this->propertyfile->save();

    batch_set(PropertyCsvImporter::batch($this->propertyfile->id()));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
