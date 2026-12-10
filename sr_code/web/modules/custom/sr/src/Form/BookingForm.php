<?php
namespace Drupal\sr\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\node\Entity\Node;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\user\Entity\User;
use Drupal\Core\Entity\EntityInterface;
use Drupal\views\Views;
use Drupal\common_utilities\Utilities\commonUtil;
use Drupal\sr\Controller\SrController;
use Drupal\sr\Rategain;
use Drupal\booking\Entity\Booking;
use Symfony\Component\HttpFoundation;
use Drupal\Core\Datetime\DrupalDateTime;


class BookingForm extends FormBase {
  /**
   * RateGain reserve-now-pay-later window, measured against the rate's
   * free-cancellation deadline (Rategain::freeCancellationDeadline()).
   *
   * A rate whose free cancellation ends more than
   * RATEGAIN_RESERVE_MIN_LEAD_DAYS away is reserved without payment; any
   * other rate (non-refundable, fee already applies, no dated deadline, or
   * deadline too close) must be paid at booking time. An unpaid reservation
   * is auto-cancelled by sr_paytabs_cron() RATEGAIN_UNPAID_CANCEL_LEAD_DAYS
   * before the deadline, so StayRelive never owes a cancellation fee on it.
   */
  const RATEGAIN_RESERVE_MIN_LEAD_DAYS = 5;
  const RATEGAIN_UNPAID_CANCEL_LEAD_DAYS = 2;

  /**
   * Temporary kill switch for RateGain bookings while the production API
   * cutover (destination sync, live pricing/precheck) is still being
   * verified — flip to FALSE once confirmed safe to take real bookings.
   * Administrators can still book while this is TRUE.
   */
  const RATEGAIN_BOOKING_DISABLED = FALSE;

  /**
   * Whether RateGain booking is blocked for the current user.
   */
  /**
   * Whether a RateGain rate can be reserved now and paid later.
   */
  public static function rategainCanReserve(?int $free_cancel_until): bool {
    return $free_cancel_until !== null
      && $free_cancel_until - \Drupal::time()->getRequestTime() > self::RATEGAIN_RESERVE_MIN_LEAD_DAYS * 86400;
  }

  protected function isRategainBookingDisabled() {
    return self::RATEGAIN_BOOKING_DISABLED
      && !in_array('administrator', \Drupal::currentUser()->getRoles(), TRUE);
  }

  var $arr_request_param = array(
    'country_code' => '', 'pid' => '',
    'price_min' => '', 'price_max' => '',
    'bathroom' => '', 'bedroom' => '',
    'date_range' => '', 'town_city' => '',
    'adult' => '', 'kid' => '', 'child_age' => '',
    'amenities' => '', 'sort' => '',
    'rg_price' => '', 'rg_currency' => '', 'rg_cancellation' => '',
    'rg_room_selection' => '', 'rg_tax' => '', 'rg_fee' => '', 'rg_free_cancel_until' => '',
    'rg_room_name' => '',
  );

  public function getFormId() {
    return 'booking';
  }

  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['error'] = array(
      '#title_display' => 'invisible',
      '#markup' => "Sorry, something went wrong. Please try again later.",
      '#prefix' => '<div class="form-error">',
      '#suffix' => '</div>',
    );

    $pid = \Drupal::request()->query->get('pid');
    if ($pid <= 0) {
      return $form;
    }

    # Load from node id
    $node = Node::load($pid);
    if ($node == NULL || !$node->isPublished()) {
      return $form;
    }

    unset($form['error']);

    $property_source = $node->get('field_property_source')->getString();

    // Read by sr-booking-form.html.twig to hide the bedrooms/bathrooms line
    // — RateGain properties are hotel room types, not the whole-apartment
    // rentals field_total_bedrooms/field_total_bathrooms describe, so those
    // fields are typically empty for them and the line renders as a bare
    // "Bedrooms & Bathroom" with no numbers.
    $form['#property_source'] = $property_source;

    $current_user = \Drupal\user\Entity\User::load(\Drupal::currentUser()->id());

    $name = '';
    $email = '';
    $phone_number = '';
    if ($current_user) {
      $name = $current_user->get('field_first_name')->value . " " . $current_user->get('field_last_name')->value;
      $email = $current_user->get('mail')->value;
      $phone_number = $current_user->get('field_phone_number')->value;
      $phone_code = $current_user->get('field_phone_code')->value;
    }

    $form_param = array();

    foreach ($this->arr_request_param as $key_param => $val_param) {
      $query_value = \Drupal::request()->query->get($key_param);
      if ($query_value != '') {
        $form_param[$key_param] = urldecode(trim($query_value));
      } else {
        $form_param[$key_param] = '';
      }
    }

    $arr_block_param = \Drupal::service('sr.services')->generatePriceInfo($pid, $form_param);
    $arr_price_breakdown = $arr_block_param;
    $arr_block_param['final_price'] = ($arr_block_param['final_price'] != '') ? commonUtil::formatCurrency($arr_block_param['final_price']) : '';
    $arr_block_param['price'] = commonUtil::formatCurrency($arr_price_breakdown['price'] ?? 0);
    $arr_block_param['price_for_days'] = commonUtil::formatCurrency($arr_price_breakdown['price_for_days'] ?? 0);
    // tax/fee show their exact API amount (2dp), not rounded up like the
    // room rate/total — only final_price above rounds after adding them in.
    $arr_block_param['tax'] = ($arr_price_breakdown['tax'] ?? 0) > 0 ? number_format($arr_price_breakdown['tax'], 2) : 0;
    $arr_block_param['fee'] = ($arr_price_breakdown['fee'] ?? 0) > 0 ? number_format($arr_price_breakdown['fee'], 2) : 0;
    $arr_block_param['deposit'] = commonUtil::formatCurrency($arr_price_breakdown['deposit'] ?? 0);

    $form['#attached']['library'][] = 'sr/sr_lib';
    $form['#attached']['library'][] = 'sr/sr_occupants';
    $form['#attached']['library'][] = 'sr/sr_autocomplete_lib';
    $form['#attached']['library'][] = 'sr/sr_booking_terms_modal';
    $form['#attached']['library'][] = 'sr/sr_booking_form';

    $form['property_id'] = [
      '#type' => 'hidden',
      '#attributes' => array(
        'readonly' => 'readonly',
      ),
      '#default_value' => $form_param['pid'],
      '#required' => TRUE,
    ];

    $form['booking'] = array(
      '#type' => 'fieldset',
      '#title' => $this
        ->t('Booking Information'),
      '#attributes' => array(
          'class' => array('SectionContainer'),
      )
    );

    $form['booking']['name'] = array(
      '#type' => 'textfield',
      '#title' => $this->t('Name'),
      '#required' => TRUE,
      '#default_value' => $name,
      '#attributes' => array(
        'placeholder' => array('e.g. Alex Johnson'),
      )
    );

    $form['booking']['email'] = array(
      '#type' => 'email',
      '#title' => $this->t('Email'),
      '#required' => TRUE,
      '#default_value' => $email,
      '#attributes' => array(
        'placeholder' => array('e.g. alex@example.com'),
      )
    );

    $form['booking']['phone_code'] = array(
      '#type' => 'select',
      '#required' => TRUE,
      '#title' => $this->t('Country Code'),
      '#options' => array('' => 'Select') + commonUtil::fn_get_phone_code(),
      '#default_value' => $phone_code,
    );

    $form['booking']['phone_number'] = array(
      '#type' => 'number',
      '#title' => $this->t('Phone Number'),
      '#required' => TRUE,
      '#default_value' => $phone_number,
      '#attributes' => array(
        'placeholder' => array('e.g. 9876543210'),
      )
    );

    $form_param['date_range'] = (isset($form_param['date_range'])) ? $form_param['date_range'] : '';
    list($from_date, $to_date) = \Drupal::service('sr.services')->convertDateRange($form_param['date_range']);
    $form_param['date_range'] = $from_date . ' to ' .$to_date;

    $form['booking']['date_range'] = [
      '#type' => 'hidden',
      '#title' => $this->t('Date Range'),
      '#date_date_format' => 'Y-m-d',
      '#default_value' => $form_param['date_range'],
    ];

    // Carry the RateGain room's selected rate through to submitForm(), so the
    // saved booking price matches the room the guest picked rather than the
    // property's static field_price.
    $form['booking']['rg_price'] = [
      '#type' => 'hidden',
      '#default_value' => $form_param['rg_price'],
    ];

    $form['booking']['rg_currency'] = [
      '#type' => 'hidden',
      '#default_value' => $form_param['rg_currency'],
    ];

    // Per-night tax quoted alongside rg_price (see Rategain::buildRoomRateList())
    // — carried through to submitForm() so generatePriceInfo() can fold it
    // into the actual amount charged, not just the property page's display total.
    $form['booking']['rg_tax'] = [
      '#type' => 'hidden',
      '#default_value' => $form_param['rg_tax'],
    ];

    // Per-night fee quoted alongside rg_price (see Rategain::buildRoomRateList())
    // — same reasoning as rg_tax above, carried through so the fee is charged
    // at checkout instead of silently dropped like before this was wired in.
    $form['booking']['rg_fee'] = [
      '#type' => 'hidden',
      '#default_value' => $form_param['rg_fee'],
    ];

    // Carries the rate/room key(s) picked on the property page through to
    // PreCheckReservation in validateForm() — one JSON-encoded entry per
    // room needed (see Rategain::buildRoomRateList() / APIPriceForm.php).
    $form['booking']['rg_room_selection'] = [
      '#type' => 'hidden',
      '#default_value' => $form_param['rg_room_selection'],
    ];

    if ($property_source === 'rategain') {
      // RateGain's Guest object requires an address for PreCheckReservation
      // (and later CommitReservation) — nothing else in this booking flow
      // collects one today, so it's gathered here, only for rategain
      // properties.
      $form['booking']['address_line1'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Address'),
        '#required' => TRUE,
        '#attributes' => ['placeholder' => 'e.g. 123 Main Street'],
      ];

      $form['booking']['address_city'] = [
        '#type' => 'textfield',
        '#title' => $this->t('City'),
        '#required' => TRUE,
        '#attributes' => ['placeholder' => 'e.g. Dubai'],
      ];

      $form['booking']['address_state_code'] = [
        '#type' => 'textfield',
        '#title' => $this->t('State/Province'),
        '#required' => TRUE,
        '#attributes' => ['placeholder' => 'e.g. Dubai'],
      ];

      // Keyed by two-letter country code, the format RateGain's Guest
      // object expects.
      $form['booking']['address_country_code'] = [
        '#type' => 'select',
        '#title' => $this->t('Country'),
        '#required' => TRUE,
        '#options' => \Drupal::service('country_manager')->getList(),
        '#default_value' => 'AE',
      ];

      $form['booking']['address_postal_code'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Postal Code'),
        '#required' => TRUE,
        '#attributes' => ['placeholder' => 'e.g. 12345'],
      ];
    }

    $form['booking']['adults'] = array(
      '#type' => 'select',
      '#title' => $this->t('Adults'),
      '#options' => [
        1 => '1',
        2 => '2',
        3 => '3',
        4 => '4',
        5 => '5',
      ],
      '#default_value' => $form_param['adult'],
      '#required' => TRUE,
      // Read-only for RateGain: the price and the room quoted on the property
      // page were priced for this guest count. Form API ignores submitted input for
      // #disabled elements, so editing the HTML cannot change it either.
      '#disabled' => $property_source === 'rategain',
    );

    $form['booking']['kids'] = array(
      '#type' => 'select',
      '#title' => $this->t('Kids'),
      '#options' => [
        0 => '0',
        1 => '1',
        2 => '2',
        3 => '3',
        4 => '4',
        5 => '5',
      ],
      '#default_value' => $form_param['kid'],
      '#required' => TRUE,
      '#disabled' => $property_source === 'rategain',
    );

    $form['booking']['remarks'] = array(
      '#type' => 'textarea',
      '#title' => $this->t('Additional Information <span class="form-optional">(Optional)</span>'),
      '#maxlength' => 500,
      '#attributes' => [
        'placeholder' => $this->t('e.g. Special requests, arrival time, etc.'),
        'maxlength' => 500,
        'class' => ['sr-char-count'],
      ],
    );

    // Gate the submit button behind an explicit agreement — the T&C
    // content itself lives as static markup in sr-booking-form.html.twig
    // (opened in a modal), not here, since it doesn't vary per booking.
    // Plain-text title (Drupal escapes '#title' by default); the clickable
    // "Terms & Conditions" trigger is a separate element rendered right
    // after it in the template instead of embedded HTML inside the title.
    $form['booking']['terms_agree'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('I have read and agree to the Terms & Conditions'),
      '#required' => TRUE,
      '#weight' => 108,
      // '#id', not an id attribute: the label's "for" follows '#id', so
      // clicking the label text ticks the box.
      '#id' => 'sr-terms-agree-checkbox',
    ];

    // Markup::create() bypasses Drupal's default Xss::filter() on '#markup',
    // which strips <button> (not in its default allowed-tag list) — safe
    // here since the string is entirely static/developer-authored, no user
    // input.
    $form['booking']['terms_link'] = [
      '#weight' => 108,
      '#markup' => \Drupal\Core\Render\Markup::create('<button type="button" id="sr-terms-link" class="terms-link">' . $this->t('View Terms') . '</button>'),
    ];

    $form['booking']['actions'] = [
      '#type' => 'actions',
    ];

    $submit_label = $this->t('Continue Booking');
    if ($property_source === 'rategain') {
      // Label only: submitForm() decides from the PreCheck-confirmed
      // policies, so an edited URL can't turn a pay-now rate into a reserve.
      $free_cancel_until = is_numeric($form_param['rg_free_cancel_until']) ? (int) $form_param['rg_free_cancel_until'] : null;
      $submit_label = self::rategainCanReserve($free_cancel_until)
        ? $this->t('Reserve Booking')
        : $this->t('Proceed to Payment');
    }

    $booking_disabled = ($property_source === 'rategain' && $this->isRategainBookingDisabled());

    $form['booking']['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $submit_label,
      '#weight' => 110,
      '#disabled' => $booking_disabled,
      '#attributes' => ['id' => 'sr-booking-submit-btn'],
    ];

    // Same due date sr_paytabs_cron() cancels an unpaid reservation at
    // (Rategain::unpaidReservationDueTime()).
    if ($property_source === 'rategain' && self::rategainCanReserve($free_cancel_until)) {
      $pay_by = $free_cancel_until - self::RATEGAIN_UNPAID_CANCEL_LEAD_DAYS * 86400;
      $form['booking']['actions']['pay_later_notice'] = [
        '#weight' => 111,
        '#markup' => '<p class="booking-pay-later-notice">' . $this->t('No prepayment needed. Pay by @date.', [
          '@date' => \Drupal::service('date.formatter')->format($pay_by, 'custom', 'j F Y'),
        ]) . '</p>',
      ];
    }

    if ($booking_disabled) {
      $form['booking']['actions']['disabled_notice'] = [
        '#weight' => 109,
        '#markup' => '<p class="booking-disabled-notice">' . $this->t('Online booking for this property is temporarily unavailable. Please check back shortly.') . '</p>',
      ];
    }

    $arr_image = unserialize($node->get('field_media')->getString());
    if(isset($arr_image[0]['url'])) {
      $image = "<img src='".$arr_image[0]['url']."' width='200' hight='200'/>";
    }

    $form['booking']['price_markup']['currency'] = ['#markup' => $arr_block_param['currency_code']];
    $form['booking']['price_markup']['price'] = ['#markup' => $arr_block_param['price']];
    $form['booking']['price_markup']['price_for_days'] = ['#markup' => $arr_block_param['price_for_days']];
    $form['booking']['price_markup']['tax'] = ['#markup' => $arr_block_param['tax']];
    $form['booking']['price_markup']['fee'] = ['#markup' => $arr_block_param['fee']];
    $form['booking']['price_markup']['deposit'] = ['#markup' => $arr_block_param['deposit']];
    $form['booking']['price_markup']['final_price'] = ['#markup' => $arr_block_param['final_price']];
    $form['booking']['price_markup']['days'] = ['#markup' => $arr_block_param['days']];

    $form['booking']['dates_markup']['from'] = ['#markup' => date("jS F y", strtotime($from_date))];
    $form['booking']['dates_markup']['to'] = ['#markup' => date("jS F y", strtotime($to_date))];
    $form['booking']['dates_markup']['range'] = ['#markup' => date('j M Y', strtotime($from_date)) . ' to ' . date('j M Y', strtotime($to_date))];

    $form['booking']['occupants_markup']['adults'] = ['#markup' => $form_param['adult']];
    $form['booking']['occupants_markup']['kids'] = ['#markup' => $form_param['kid']];

    // A RateGain party larger than one room books several rooms in one go
    // (see Rategain::groupRatesIntoOffers()); show the guest how they split.
    $selected_rooms = json_decode($form_param['rg_room_selection'] ?? '', TRUE);
    $selected_rooms = is_array($selected_rooms) ? $selected_rooms : [];
    $form['booking']['occupants_markup']['rooms'] = [
      '#markup' => count($selected_rooms) > 1
        ? count($selected_rooms) . ' rooms (' . Rategain::roomOccupancyLabel($selected_rooms) . ')'
        : '',
    ];

    $kid_count = (int) $form_param['kid'];
    $child_ages = $kid_count > 0 ? Rategain::parseChildAges($form_param['child_age'], $kid_count) : [];
    $child_age_note = !empty($child_ages) ? ' (age' . (count($child_ages) > 1 ? 's' : '') . ' ' . implode(', ', $child_ages) . ')' : '';
    $form['booking']['occupants_markup']['child_age'] = [
      '#markup' => $child_age_note,
    ];

    // Separate render element (not a re-print of occupants_markup.child_age
    // above — Drupal marks a render array '#printed' after its first Twig
    // output, so the same array can't be echoed a second time) shown right
    // next to the Kids Count select itself.
    $form['booking']['kids_age_markup'] = [
      '#markup' => $child_age_note,
    ];

    // Only rategain rooms carry a cancellation policy through rg_cancellation
    // (set on the property page's room card) — last chance to see it before
    // paying.
    $form['booking']['cancellation_markup'] = [
      '#markup' => !empty($form_param['rg_cancellation']) ? htmlspecialchars($form_param['rg_cancellation']) : '',
    ];

    $form['property_summary']['name'] = ['#plain_text' => $node->getTitle()];
    $form['property_summary']['room_name'] = ['#plain_text' => $form_param['rg_room_name']];
    $form['property_summary']['address'] = ['#markup' => $node->get('field_display_address')->getString()];
    $form['property_summary']['image'] = ['#markup' => $image];
    $form['property_summary']['url'] = ['#markup' => $node->toUrl()->toString()];
    $form['property_summary']['bedrooms'] = ['#markup' => $node->get('field_total_bedrooms')->getString()];
    $form['property_summary']['bathrooms'] = ['#markup' => $node->get('field_total_bathrooms')->getString()];

/*
    $block = \Drupal\block\Entity\Block::load('srdesign_srpropertypriceblock');
    if (!$block) {
      // Since in PROD the block machine name is different.
      $block = \Drupal\block\Entity\Block::load('srdesign_srpropertypriceblockbasic');
    }

    if ($block) {
      $plugin = $block->getPlugin();
      $build = $plugin->build();
      $build['#weight'] = 4;
      $form['price_block'] = $build;
    }
*/
    $form['#theme'] = 'sr_booking_form';

    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state) {
    $email = $form_state->getValue('email');
    if ($email !== '' && !\Drupal::service('email.validator')->isValid($email)) {
      $form_state->setErrorByName('email', t('The email address %mail is not valid.', ['%mail' => $email,]));
    }

    if (!filter_var($form_state->getValue('phone_number'), FILTER_SANITIZE_NUMBER_INT)) {
      $form_state->setErrorByName('phone_number', t('The Phone number %phone is not valid.', ['%phone' => $form_state->getValue('phone_number'),]));
    }

    $occupancy_error = Rategain::occupancyError((int) $form_state->getValue('adults'), (int) $form_state->getValue('kids'));
    if ($occupancy_error) {
      $form_state->setErrorByName('kids', $occupancy_error);
    }

    $property_node = Node::load($form_state->getValue('property_id'));
    if (!$property_node || $property_node->get('field_property_source')->getString() !== 'rategain') {
      return;
    }

    // Belt-and-suspenders for the disabled submit button above — a direct
    // POST could otherwise bypass the '#disabled' UI state.
    if ($this->isRategainBookingDisabled()) {
      $form_state->setErrorByName('', $this->t('Online booking for this property is temporarily unavailable. Please check back shortly.'));
      return;
    }

    $room_selection = json_decode($form_state->getValue('rg_room_selection') ?? '', TRUE);
    if (empty($room_selection)) {
      // No rate key carried through (e.g. an older link) — nothing to
      // re-validate against, so let it through as before rather than block
      // a booking PreCheck simply can't run for.
      return;
    }

    $extra_info = $property_node->get('field_extra_info')->value
      ? unserialize($property_node->get('field_extra_info')->value)
      : [];

    list($checkin, $checkout) = \Drupal::service('sr.services')->convertDateRange($form_state->getValue('date_range'));

    // Prefer the account's own first/last name fields over splitting the
    // free-text 'name' field the guest can edit — more reliable for
    // multi-word names, and only falls back when there's no logged-in user.
    $current_user = \Drupal\user\Entity\User::load(\Drupal::currentUser()->id());
    if ($current_user && $current_user->get('field_first_name')->value) {
      $first_name = $current_user->get('field_first_name')->value;
      $last_name = $current_user->get('field_last_name')->value;
    }
    else {
      $name_parts = explode(' ', trim($form_state->getValue('name')), 2);
      $first_name = $name_parts[0] ?? '';
      $last_name = $name_parts[1] ?? '';
    }

    $precheck_params = [
      'property_id'    => $extra_info['property_id'] ?? '',
      'property_code'  => $extra_info['property_code'] ?? '',
      'brand_code'     => $extra_info['brand_code'] ?? '',
      'checkin'        => $checkin,
      'checkout'       => $checkout,
      'country_code'   => $extra_info['country_code'] ?? 'US',
      'currency'       => $form_state->getValue('rg_currency') ?: 'USD',
      'room_selection' => $room_selection,
      'guest'          => [
        'first_name'   => $first_name,
        'last_name'    => $last_name,
        'email'        => $form_state->getValue('email'),
        'phone'        => $form_state->getValue('phone_code') . $form_state->getValue('phone_number'),
        'line1'        => $form_state->getValue('address_line1'),
        'city'         => $form_state->getValue('address_city'),
        'state_code'   => $form_state->getValue('address_state_code'),
        'country_code' => $form_state->getValue('address_country_code'),
        'postal_code'  => $form_state->getValue('address_postal_code'),
      ],
    ];

    $result = Rategain::preCheckReservation($precheck_params);
    if (empty($result['success'])) {
      $form_state->setErrorByName('', $result['error'] ?? $this->t('This rate is no longer available. Please choose another room.'));
      return;
    }

    // Reused by submitForm() so the guest is charged the just-reconfirmed
    // price and PreCheck isn't called a second time for the same submission.
    $form_state->set('rg_precheck_response', $result['response']);

    // Reused by submitForm() to build the CommitReservation payload without
    // re-loading the property node / recomputing the guest name logic above.
    $form_state->set('rg_commit_context', [
      'property_id'   => $precheck_params['property_id'],
      'property_code' => $precheck_params['property_code'],
      'brand_code'    => $precheck_params['brand_code'],
      'country_code'  => $precheck_params['country_code'],
      'currency'      => $precheck_params['currency'],
      'guest'         => $precheck_params['guest'],
    ]);
  }

  public function submitForm(array &$form, FormStateInterface $form_state) {
    $arr_field_param = array(
      'name' => '',
      'email' => '',
      'phone_code' => '',
      'phone_number' => '',
      'date_range' => '',
      'adults' => '',
      'kids' => '',
      'remarks' => '',
      'ip' => '',
      'property_id' => '',
    );

    // Get currency id
    $currency_name = \Drupal::service('currency_layer_integration.services')->CFgetUserSessionCurrency();
    if ($currency_name != '') {
      $terms = \Drupal::entityTypeManager()
      ->getStorage('taxonomy_term')
      ->loadByProperties([
              'vid' => 'currency',
              'name' => $currency_name,
          ]);
      foreach ($terms as $term) {
        $currency_code_id = $term->id();
      }
    }
    $arr_booking_data = array();
    $arr_booking_data['status'] = true;
    $arr_booking_data['field_status'] = 'payment_pending';
    $arr_booking_data['type'] = 'booking';
    $arr_booking_data['uid'] = \Drupal::currentUser()->id();
    $arr_booking_data['field_currency_code'] = $currency_code_id;
    $arr_booking_data['field_ip'] = \Drupal::request()->getClientIp();

    foreach ($arr_field_param as $key_param => $val_param) {
      if ($form_state->getValue($key_param) != NULL) {
        if ($key_param == 'date_range') {
          $date_range = trim($form_state->getValue($key_param));
          list($from_date, $to_date) = \Drupal::service('sr.services')->convertDateRange($date_range);
          $from_date = new DrupalDateTime($from_date);
          $to_date = new DrupalDateTime($to_date);
          $arr_booking_data['field_from_date'] = date('Y-m-d\TH:i:s', strtotime($from_date));
          $arr_booking_data['field_to_date'] = date('Y-m-d\TH:i:s', strtotime($to_date));
        } else {
          $arr_booking_data['field_'.$key_param] = trim($form_state->getValue($key_param));
        }
      }
    }

    // If validateForm() re-confirmed this rate via PreCheckReservation, use
    // its price instead of the possibly-stale one carried from the room
    // list — the guest is charged what was *just* reconfirmed, not what
    // was quoted whenever they first viewed the room.
    $rg_price = $form_state->getValue('rg_price');
    $precheck_response = $form_state->get('rg_precheck_response');
    if ($precheck_response) {
      $nights = max(1, (int) round((strtotime($arr_booking_data['field_to_date']) - strtotime($arr_booking_data['field_from_date'])) / 86400));
      $confirmed_total = 0.0;
      foreach ($precheck_response['rooms'] ?? [] as $room) {
        foreach ($room['rates'] ?? [] as $rate) {
          if (is_numeric($rate['totalPrice'] ?? null)) {
            $confirmed_total += (float) $rate['totalPrice'];
          }
        }
      }
      if ($confirmed_total > 0) {
        $rg_price = $confirmed_total / $nights;
      }
    }

    // The guest count in the URL can still be edited, so a RateGain booking
    // records the occupancy that was actually sent to the hotel.
    $room_selection = json_decode($form_state->getValue('rg_room_selection') ?? '', TRUE);
    if ($precheck_response && !empty($room_selection)) {
      $arr_booking_data['field_adults'] = array_sum(array_map(fn($room) => (int) ($room['adults'] ?? 1), $room_selection));
      $arr_booking_data['field_kids'] = array_sum(array_map(fn($room) => (int) ($room['children'] ?? 0), $room_selection));
    }

    $arr_param = [
      'date_range' => $date_range,
      'adult' => $arr_booking_data['field_adults'],
      'kid' => $arr_booking_data['field_kids'],
      'pid' => $arr_booking_data['field_property_id'],
      'rg_price' => $rg_price,
      'rg_currency' => $form_state->getValue('rg_currency'),
      // PreCheckReservation's response isn't re-parsed for a fresh tax figure
      // (its rate entries aren't confirmed to carry the same 'taxes' shape
      // the search/details response does) — the tax quoted when the guest
      // picked this room is reused as-is, same as rg_cancellation already is.
      'rg_tax' => $form_state->getValue('rg_tax'),
      // Same caveat as rg_tax above: PreCheckReservation's response isn't
      // re-parsed for a fresh fee figure, so the fee quoted when the guest
      // picked this room is reused as-is.
      'rg_fee' => $form_state->getValue('rg_fee'),
    ];
    $arr_block_param = \Drupal::service('sr.services')->generatePriceInfo($arr_booking_data['field_property_id'], $arr_param);

    $arr_booking_data['field_price'] = $arr_block_param['final_price'];

    $property_node = Node::load($arr_booking_data['field_property_id']);
    $property_source = $property_node ? $property_node->get('field_property_source')->getString() : '';

    if ($property_source === 'rategain') {
      // Stashed on the Booking entity for CommitReservation — field_extra
      // is an otherwise-unused string_long column, so no new field-storage
      // config is needed to hold this.
      $field_extra = [];
      if ($precheck_response) {
        $field_extra['rategain_precheck'] = $precheck_response;
      }

      $commit_context = $form_state->get('rg_commit_context') ?: [];
      $commit_request = null;
      if ($precheck_response && $commit_context) {
        // PreCheck can return childrenAges empty, so keep the ages the
        // guest searched with for the same room.
        $confirmed_rooms = Rategain::confirmedRoomSelection($precheck_response);
        foreach ($confirmed_rooms as $index => $room) {
          if (empty($room['child_ages'])) {
            $confirmed_rooms[$index]['child_ages'] = $room_selection[$index]['child_ages'] ?? [];
          }
        }
        $commit_request = $commit_context + [
          'checkin'        => substr($arr_booking_data['field_from_date'], 0, 10),
          'checkout'       => substr($arr_booking_data['field_to_date'], 0, 10),
          'room_selection' => $confirmed_rooms,
          // Spec: BookingRate must equal the precheck-confirmed totalNet —
          // omitting this left it defaulting to 0, which RateGain silently
          // no-ops on (200 OK, empty body) rather than rejecting outright.
          'booking_rate'   => (float) ($precheck_response['totalNet'] ?? 0),
        ];
        if (isset($precheck_response['sellingRate'])) {
          $commit_request['selling_rate'] = (float) $precheck_response['sellingRate'];
        }
        $field_extra['rategain_commit_request'] = $commit_request;
      }

      $free_cancel_until = $precheck_response
        ? Rategain::roomsFreeCancellationDeadline($precheck_response['rooms'] ?? [])
        : null;

      if ($commit_request && self::rategainCanReserve($free_cancel_until)) {
        $field_extra['rategain_free_cancel_until'] = $free_cancel_until;

        // Free cancellation ends far enough out: commit the reservation with
        // RateGain right away — ResStatus 1 (Confirmed). RateGain's live account
        // silently no-ops ResStatus 9 (Pending/no-guarantee) commits — it
        // returns HTTP 200 with an empty body instead of a real error or
        // confirmation — so every RateGain booking is sent as Confirmed,
        // even though StayRelive hasn't collected payment from the guest
        // yet for this reserve-now-pay-later path. sr_paytabs_cron() will
        // auto-cancel the local booking (and release the room via
        // CancelReservation) if it's still unpaid once it gets within
        // RATEGAIN_UNPAID_CANCEL_LEAD_DAYS of the free-cancellation deadline.

        // No local booking ID exists yet at this point (it's created
        // below only once RateGain confirms the hold) — RateGain
        // requires a non-empty DemandBookingId regardless, so a
        // synthetic one is generated here and carried through to the
        // Booking entity for traceability.
        $demand_booking_id = 'SR-' . \Drupal::service('uuid')->generate();
        $commit_result = Rategain::commitReservation($commit_request + [
          'res_status'        => 1,
          'demand_booking_id' => $demand_booking_id,
        ]);
        if (empty($commit_result['success'])) {
          \Drupal::messenger()->addError($commit_result['error'] ?? $this->t('This room could not be reserved. Please try again.'));
          return;
        }
        $field_extra['rategain_commit'] = $commit_result['response'];
        $field_extra['rategain_demand_booking_id'] = $demand_booking_id;

        $arr_booking_data['field_status'] = 'reserved_unpaid';
        $arr_booking_data['field_extra'] = json_encode($field_extra);
        $booking_entity = Booking::create($arr_booking_data);
        $booking_entity->save();
        $booking_id = $booking_entity->id();

        \Drupal::service('sr.services')->emailBooking($booking_id);
        $url = Url::fromRoute('sr.booking.search', [], ['absolute' => TRUE])->toString();
        commonUtil::my_goto($url);
        return;
      }

      // No free-cancellation window to hold an unpaid reservation in:
      // payment is mandatory before the booking is confirmed. CommitReservation happens after payment succeeds (see
      // SRService::confirmRategainBooking()), not here — RateGain isn't
      // asked to hold the room until StayRelive has actually collected
      // payment for it.
      $arr_booking_data['field_status'] = 'payment_pending';
      $arr_booking_data['field_extra'] = json_encode($field_extra);
      $booking_entity = Booking::create($arr_booking_data);
      $booking_entity->save();
      $booking_id = $booking_entity->id();

      $url = Url::fromRoute('sr_paytabs.initiate', ['booking_id' => $booking_id], ['absolute' => TRUE])->toString();
      commonUtil::my_goto($url);
    }
    elseif ($property_source === 'plumguide') {
      $arr_booking_data['field_status'] = 'payment_pending';
      $booking_entity = Booking::create($arr_booking_data);
      $booking_entity->save();
      $booking_id = $booking_entity->id();

      $url = Url::fromRoute('sr_paytabs.initiate', ['booking_id' => $booking_id], ['absolute' => TRUE])->toString();
      commonUtil::my_goto($url);
    }
    else {
      $arr_booking_data['field_status'] = 'pending_booking';
      $booking_entity = Booking::create($arr_booking_data);
      $booking_entity->save();
      $booking_id = $booking_entity->id();

      \Drupal::service('sr.services')->emailBooking($booking_id);
      $url = Url::fromRoute('sr.booking.search', [], ['absolute' => TRUE])->toString();
      commonUtil::my_goto($url);
    }
  }

}
