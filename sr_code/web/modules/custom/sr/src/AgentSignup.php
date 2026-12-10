<?php

namespace Drupal\sr;

use Drupal\Core\Form\FormStateInterface;

/**
 * Required fields and validation for the agent sign-up form.
 */
class AgentSignup {

  /**
   * Fields every agent must fill in, keyed by field name.
   */
  const REQUIRED_FIELDS = [
    'field_first_name',
    'field_last_name',
    'field_phone_code',
    'field_phone_number',
    'field_designation',
    'field_agency_name',
    'field_country',
    'field_agency_city',
    'field_agency_address',
    'field_agent_email_address',
    'field_agent_contact_number',
  ];

  /**
   * Agent-only fields, hidden on the guest registration form.
   */
  const AGENT_FIELDS = [
    'field_designation',
    'field_agency_name',
    'field_branch_name',
    'field_country',
    'field_agency_city',
    'field_agency_address',
    'field_agent_email_address',
    'field_agent_contact_number',
    'field_iata_accredited',
    'field_iata_number',
    'field_trade_license',
    'field_iata_status',
  ];

  /**
   * Marks the agent fields required and adds the validation handler.
   */
  public static function alterForm(array &$form, FormStateInterface $form_state): void {
    foreach (static::REQUIRED_FIELDS as $field) {
      if (!isset($form[$field]['widget'])) {
        continue;
      }
      if (isset($form[$field]['widget'][0]['value'])) {
        $form[$field]['widget'][0]['value']['#required'] = TRUE;
      }
      else {
        $form[$field]['widget']['#required'] = TRUE;
      }
    }

    // Country terms are named by code (AE); show the country name instead.
    if (!empty($form['field_country']['widget']['#options'])) {
      $terms = \Drupal::entityTypeManager()->getStorage('taxonomy_term')
        ->loadMultiple(array_filter(array_keys($form['field_country']['widget']['#options']), 'is_numeric'));
      $options = [];
      foreach ($terms as $tid => $term) {
        $name = $term->hasField('field_country_name') ? trim((string) $term->get('field_country_name')->value) : '';
        $options[$tid] = $name !== '' ? $name : $term->label();
      }
      asort($options, SORT_NATURAL | SORT_FLAG_CASE);
      $form['field_country']['widget']['#options'] = ['_none' => t('Select')] + $options;
    }

    if (isset($form['field_designation']['widget']['#options']['_none'])) {
      $form['field_designation']['widget']['#options']['_none'] = t('Select');
    }

    // The IATA number field replaces the free-text IATA status field.
    if (isset($form['field_iata_status'])) {
      $form['field_iata_status']['#access'] = FALSE;
    }

    if (isset($form['field_iata_number']['widget'][0]['value'])) {
      $form['field_iata_number']['widget'][0]['value']['#description'] = t('7 or 8 digits.');
      $form['field_iata_number']['#states'] = [
        'visible' => [':input[name="field_iata_accredited[value]"]' => ['checked' => TRUE]],
      ];
      $form['field_iata_number']['widget'][0]['value']['#states'] = [
        'required' => [':input[name="field_iata_accredited[value]"]' => ['checked' => TRUE]],
      ];
    }
    if (isset($form['field_trade_license']['widget'][0]['value'])) {
      $form['field_trade_license']['widget'][0]['value']['#description'] = t('Required when your agency is not IATA-accredited.');
      $form['field_trade_license']['widget'][0]['value']['#states'] = [
        'required' => [':input[name="field_iata_accredited[value]"]' => ['checked' => FALSE]],
      ];
    }
    if (isset($form['field_agent_contact_number']['widget'][0]['value'])) {
      $form['field_agent_contact_number']['widget'][0]['value']['#title'] = t('Agency phone');
      $form['field_agent_contact_number']['widget'][0]['value']['#description'] = t('Include the country code, for example +971501234567.');
    }
    if (isset($form['field_agent_email_address']['widget'][0]['value'])) {
      $form['field_agent_email_address']['widget'][0]['value']['#title'] = t('Agency email');
    }
    if (isset($form['account']['pass'])) {
      $form['account']['pass']['#description'] = t('At least 8 characters, with both letters and numbers.');
    }

    $form['#attached']['library'][] = 'sr/sr_agent_signup';
    $form['#validate'][] = [static::class, 'validate'];
  }

  /**
   * Validates the agent sign-up rules and normalises the values.
   */
  public static function validate(array &$form, FormStateInterface $form_state): void {
    if (empty($form_state->getValue(['field_is_agent', 'value']))) {
      return;
    }

    foreach (['field_first_name', 'field_last_name', 'field_agency_name', 'field_branch_name', 'field_agency_city', 'field_agency_address'] as $field) {
      $value = $form_state->getValue([$field, 0, 'value']);
      if (is_string($value)) {
        $value = trim(preg_replace('/\s+/u', ' ', $value));
        $form_state->setValue([$field, 0, 'value'], $value);
        if ($value === '' && in_array($field, static::REQUIRED_FIELDS, TRUE)) {
          $form_state->setErrorByName($field . '][0][value', t('@field cannot be only spaces.', ['@field' => $form[$field]['widget'][0]['value']['#title'] ?? $field]));
        }
      }
    }

    static::validatePassword($form_state);

    // Personal phone: country code from the list plus the local number.
    $code = preg_replace('/\D/', '', (string) $form_state->getValue(['field_phone_code', 0, 'value']));
    $number = ltrim(preg_replace('/[\s\-().]/', '', (string) $form_state->getValue(['field_phone_number', 0, 'value'])), '0');
    if ($number !== '' || $code !== '') {
      if (!preg_match('/^\d+$/', $number) || !static::isE164('+' . $code . $number)) {
        $form_state->setErrorByName('field_phone_number][0][value', t('Enter a valid mobile number without the country code, for example 501234567.'));
      }
      else {
        $form_state->setValue(['field_phone_number', 0, 'value'], $number);
      }
    }

    // Agency phone: full international number.
    $agency_phone = preg_replace('/[\s\-().]/', '', (string) $form_state->getValue(['field_agent_contact_number', 0, 'value']));
    if ($agency_phone !== '') {
      if (str_starts_with($agency_phone, '00')) {
        $agency_phone = '+' . substr($agency_phone, 2);
      }
      if (!static::isE164($agency_phone)) {
        $form_state->setErrorByName('field_agent_contact_number][0][value', t('Enter the agency phone with the country code, for example +971501234567.'));
      }
      else {
        $form_state->setValue(['field_agent_contact_number', 0, 'value'], $agency_phone);
      }
    }

    // IATA number, required when the agency is IATA-accredited.
    $accredited = !empty($form_state->getValue(['field_iata_accredited', 'value']));
    $iata = preg_replace('/\s+/', '', (string) $form_state->getValue(['field_iata_number', 0, 'value']));
    if (!$accredited) {
      $iata = '';
    }
    $form_state->setValue(['field_iata_number', 0, 'value'], $iata);
    if ($accredited && $iata === '') {
      $form_state->setErrorByName('field_iata_number][0][value', t('Enter your IATA number.'));
    }
    elseif ($iata !== '' && !preg_match('/^\d{7,8}$/', $iata)) {
      $form_state->setErrorByName('field_iata_number][0][value', t('The IATA number must be 7 or 8 digits.'));
    }
    elseif ($iata !== '' && static::isTaken('field_iata_number', $iata)) {
      $form_state->setErrorByName('field_iata_number][0][value', t('An agency with this IATA number is already registered.'));
    }

    // Trade licence or certificate of incorporation, required without IATA.
    $license = strtoupper(preg_replace('/\s+/', '', (string) $form_state->getValue(['field_trade_license', 0, 'value'])));
    $form_state->setValue(['field_trade_license', 0, 'value'], $license);
    if (!$accredited && $license === '') {
      $form_state->setErrorByName('field_trade_license][0][value', t('Enter your trade licence or certificate of incorporation number.'));
    }
    elseif ($license !== '' && !preg_match('/^[A-Z0-9][A-Z0-9\-\/]{3,29}$/', $license)) {
      $form_state->setErrorByName('field_trade_license][0][value', t('The trade licence number must be 4 to 30 letters, digits, dashes or slashes.'));
    }
    elseif ($license !== '' && static::isTaken('field_trade_license', $license)) {
      $form_state->setErrorByName('field_trade_license][0][value', t('An agency with this trade licence number is already registered.'));
    }
  }

  /**
   * Minimum 8 characters, letters and numbers, not a common password.
   */
  protected static function validatePassword(FormStateInterface $form_state): void {
    $pass = (string) $form_state->getValue('pass');
    if ($pass === '') {
      return;
    }
    if (mb_strlen($pass) < 8 || !preg_match('/\pL/u', $pass) || !preg_match('/\d/', $pass)) {
      $form_state->setErrorByName('pass', t('The password must be at least 8 characters and include both letters and numbers.'));
      return;
    }
    $list = __DIR__ . '/../data/common-passwords.txt';
    $common = is_readable($list) ? file($list, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    if (in_array(mb_strtolower($pass), $common, TRUE)) {
      $form_state->setErrorByName('pass', t('This password is too common. Choose a different password.'));
    }
  }

  /**
   * A plus sign, a country code that does not start with 0, 8 to 15 digits.
   */
  public static function isE164(string $phone): bool {
    return (bool) preg_match('/^\+[1-9]\d{7,14}$/', $phone);
  }

  /**
   * Whether another account already uses this value in the field.
   */
  protected static function isTaken(string $field, string $value): bool {
    return (bool) \Drupal::entityQuery('user')
      ->accessCheck(FALSE)
      ->condition($field, $value)
      ->range(0, 1)
      ->count()
      ->execute();
  }

}
