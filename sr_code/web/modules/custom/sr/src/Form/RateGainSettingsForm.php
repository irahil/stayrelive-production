<?php

namespace Drupal\sr\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

class RateGainSettingsForm extends ConfigFormBase {

  protected function getEditableConfigNames() {
    return ['sr.settings'];
  }

  public function getFormId() {
    return 'sr_rategain_settings_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config('sr.settings');

    $form['credentials'] = [
      '#type'  => 'fieldset',
      '#title' => $this->t('RateGain SmartDistribution Credentials'),
    ];

    $has_key = !empty($config->get('rategain_api_key'));
    $form['credentials']['rategain_api_key'] = [
      '#type'          => 'password',
      '#title'         => $this->t('API Key'),
      '#description'   => $has_key
        ? $this->t('Leave blank to keep the existing key.')
        : $this->t('Required. Provided by RateGain.'),
      '#required'      => !$has_key,
      '#attributes'    => [
        'autocomplete' => 'off',
        'placeholder'  => $has_key ? $this->t('Saved — enter new value to change') : '',
      ],
    ];

    $has_secret = !empty($config->get('rategain_api_secret'));
    $form['credentials']['rategain_api_secret'] = [
      '#type'          => 'password',
      '#title'         => $this->t('API Secret'),
      '#description'   => $has_secret
        ? $this->t('Leave blank to keep the existing secret.')
        : $this->t('Required. Provided by RateGain. Keep this secret.'),
      '#required'      => !$has_secret,
      '#attributes'    => [
        'autocomplete' => 'off',
        'placeholder'  => $has_secret ? $this->t('Saved — enter new value to change') : '',
      ],
    ];

    $form['credentials']['rategain_demand_code'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Demand code'),
      '#default_value' => $config->get('rategain_demand_code') ?? \Drupal\sr\Rategain::DEFAULT_DEMAND_CODE,
      '#size'          => 10,
      '#description'   => $this->t('Added to the end of every SmartDistribution URL, for example @url. RateGain assigned StayRelive the code STRB.', [
        '@url' => \Drupal\sr\Rategain::endpoint('properties/availability/search'),
      ]),
    ];

    return parent::buildForm($form, $form_state);
  }

  public function submitForm(array &$form, FormStateInterface $form_state) {
    $config = $this->config('sr.settings');

    $new_key = trim($form_state->getValue('rategain_api_key') ?? '');
    if (!empty($new_key)) {
      $config->set('rategain_api_key', $new_key);
    }

    $new_secret = trim($form_state->getValue('rategain_api_secret') ?? '');
    if (!empty($new_secret)) {
      $config->set('rategain_api_secret', $new_secret);
    }

    $config->set('rategain_demand_code', strtolower(trim($form_state->getValue('rategain_demand_code') ?? '')));

    $config->save();
    parent::submitForm($form, $form_state);
  }

}
