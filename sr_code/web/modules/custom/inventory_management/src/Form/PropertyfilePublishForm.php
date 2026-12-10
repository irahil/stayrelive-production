<?php

namespace Drupal\inventory_management\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\node\Entity\Node;
use Drupal\property_process\PropertyCsvImporter;
use Drupal\propertyfile\PropertyfileInterface;
use Drupal\propertyfile\PropertyfileSummary;

/**
 * Publishes or unpublishes every property and room a CSV file imported.
 */
class PropertyfilePublishForm extends ConfirmFormBase {

  /**
   * Nodes saved per batch request.
   */
  const NODES_PER_BATCH = 50;

  /**
   * The Propertyfile whose nodes are being changed.
   *
   * @var \Drupal\propertyfile\PropertyfileInterface
   */
  protected $propertyfile;

  /**
   * Either "publish" or "unpublish".
   *
   * @var string
   */
  protected $op;

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'inventory_propertyfile_publish_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, PropertyfileInterface $propertyfile = NULL, $op = 'publish') {
    $this->propertyfile = $propertyfile;
    $this->op = $op;

    $nids = PropertyCsvImporter::importedNids($propertyfile);
    if (!$nids['property_nids']) {
      $form['empty'] = [
        '#markup' => $this->t('This file has no imported properties to @op.', ['@op' => $op]),
      ];
      $form['back'] = [
        '#type' => 'link',
        '#title' => $this->t('Back to file list'),
        '#url' => $this->getCancelUrl(),
      ];
      return $form;
    }

    $form = parent::buildForm($form, $form_state);
    $form['#attached']['library'][] = 'propertyfile/summary';
    $publish = $op === 'publish';
    if (!$publish) {
      $form['actions']['submit']['#button_type'] = 'danger';
    }

    $all_nids = array_merge($nids['property_nids'], $nids['room_nids']);
    $to_change = $this->countToChange($all_nids, $publish);
    $stats = [
      [$this->t('Properties'), count($nids['property_nids']), NULL],
      [$this->t('Rooms'), count($nids['room_nids']), NULL],
      [$publish ? $this->t('Will go live') : $this->t('Will be taken offline'), $to_change, $to_change ? ($publish ? 'success' : 'warning') : NULL],
      [$publish ? $this->t('Already live') : $this->t('Already offline'), count($all_nids) - $to_change, NULL],
    ];
    $form['stats'] = ['#type' => 'container', '#attributes' => ['class' => ['pf-stats']], '#weight' => -20];
    foreach ($stats as $i => [$label, $value, $tone]) {
      $form['stats'][$i] = [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#attributes' => ['class' => array_filter(['pf-stat', $tone ? "pf-stat--$tone" : NULL])],
        'value' => ['#markup' => '<span class="pf-stat__value">' . $value . '</span>'],
        'label' => ['#markup' => '<span class="pf-stat__label">' . $label . '</span>'],
      ];
    }

    if ($to_change === 0) {
      $form['nothing'] = [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#value' => $publish
          ? $this->t('Everything from this file is already live, so there is nothing to publish.')
          : $this->t('Everything from this file is already offline, so there is nothing to unpublish.'),
        '#attributes' => ['class' => ['pf-notice', 'pf-notice--success']],
        '#weight' => -15,
      ];
      $form['actions']['submit']['#access'] = FALSE;
      $form['actions']['cancel']['#title'] = $this->t('Back to file');
    }

    $properties = PropertyfileSummary::properties($nids['property_nids'], $nids['room_nids']);
    $rows = [];
    foreach ($properties as $property) {
      $badge = match ($property['published']) {
        TRUE => '<span class="pf-badge pf-badge--success">' . $this->t('Live') . '</span>',
        FALSE => '<span class="pf-badge pf-badge--neutral">' . $this->t('Draft') . '</span>',
        default => '',
      };
      $rows[] = [
        isset($property['url'])
          ? ['data' => ['#type' => 'link', '#title' => $property['title'], '#url' => Url::fromUserInput($property['url']), '#attributes' => ['target' => '_blank']]]
          : $property['title'],
        $property['rooms'],
        ['data' => ['#markup' => $badge]],
      ];
    }
    $form['properties'] = [
      '#type' => 'details',
      '#title' => $this->t('Properties in this file (@count)', ['@count' => count($nids['property_nids'])]),
      '#open' => count($nids['property_nids']) <= 10,
      '#weight' => -10,
      'table' => [
        '#type' => 'table',
        '#header' => [$this->t('Property'), $this->t('Rooms'), $this->t('Current status')],
        '#rows' => $rows,
      ],
    ];
    if (count($nids['property_nids']) > count($properties)) {
      $form['properties']['more'] = [
        '#markup' => '<p class="pf-more">' . $this->t('…and @count more.', ['@count' => count($nids['property_nids']) - count($properties)]) . '</p>',
      ];
    }

    return $form;
  }

  /**
   * Counts the nodes whose published status would change.
   */
  protected function countToChange(array $nids, bool $publish): int {
    if (!$nids) {
      return 0;
    }
    return (int) \Drupal::database()->select('node_field_data', 'n')
      ->condition('n.nid', $nids, 'IN')
      ->condition('n.status', $publish ? 1 : 0, '<>')
      ->countQuery()->execute()->fetchField();
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->op === 'publish'
      ? $this->t('Publish all properties from %label?', ['%label' => $this->propertyfile->label()])
      : $this->t('Unpublish all properties from %label?', ['%label' => $this->propertyfile->label()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->op === 'publish'
      ? $this->t('Every property and room this file imported will be visible on the website and in search. Rooms are published before their property, so a property never goes live without its rooms.')
      : $this->t('Every property and room this file imported will be hidden from the website and search, including any that were already live before this file updated them. Nothing is deleted; you can publish them again later.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->op === 'publish' ? $this->t('Publish') : $this->t('Unpublish');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    return Url::fromRoute('inventory_management.file_list');
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $nids = PropertyCsvImporter::importedNids($this->propertyfile);
    // Rooms first, so a property never goes live before its rooms.
    $all_nids = array_merge($nids['room_nids'], $nids['property_nids']);
    $publish = $this->op === 'publish';

    $operations = [];
    foreach (array_chunk($all_nids, static::NODES_PER_BATCH) as $chunk) {
      $operations[] = [[static::class, 'batchSetStatus'], [$chunk, $publish, count($all_nids)]];
    }

    batch_set([
      'title' => $publish ? $this->t('Publishing properties') : $this->t('Unpublishing properties'),
      'progress_message' => $this->t('Completed @current of @total steps.'),
      'operations' => $operations,
      'finished' => [static::class, 'batchFinished'],
    ]);
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

  /**
   * Batch operation: sets the published status of a chunk of nodes.
   */
  public static function batchSetStatus(array $nids, bool $publish, int $total, &$context): void {
    $context['results'] += ['changed' => 0, 'missing' => 0, 'publish' => $publish];

    $nodes = Node::loadMultiple($nids);
    foreach ($nodes as $node) {
      if ($node->isPublished() !== $publish) {
        // setPublished() takes no argument; it always publishes.
        $publish ? $node->setPublished() : $node->setUnpublished();
        $node->save();
        $context['results']['changed']++;
      }
    }
    // Nodes deleted since the import.
    $context['results']['missing'] += count($nids) - count($nodes);
  }

  /**
   * Batch finished callback.
   */
  public static function batchFinished($success, $results, $operations): void {
    $messenger = \Drupal::messenger();
    if (!$success) {
      $messenger->addError(t('Stopped part-way because of an error. Run it again to finish the rest.'));
      return;
    }

    $messenger->addStatus(!empty($results['publish'])
      ? t('@count properties and rooms published.', ['@count' => $results['changed'] ?? 0])
      : t('@count properties and rooms unpublished.', ['@count' => $results['changed'] ?? 0]));
    if (!empty($results['missing'])) {
      $messenger->addWarning(t('@count were skipped because they have been deleted since the import.', ['@count' => $results['missing']]));
    }
  }

}
