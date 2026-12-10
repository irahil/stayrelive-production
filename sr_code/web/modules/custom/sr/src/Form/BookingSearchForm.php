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
use Drupal\Core\Datetime\DrupalDateTime;


class BookingSearchForm extends FormBase {

  var $var_content_type = "booking_search";

  public function getFormId() {
    return 'booking_search';
  }

  public function buildForm(array $form, FormStateInterface $form_state) {
    $flag_is_admin = false;
    $current_user = \Drupal::currentUser();
    $current_roles = $current_user->getRoles();
    $current_uid = $current_user->id();

    if (in_array('sr_admin', $current_roles) || in_array('administrator', $current_roles)) {
      $flag_is_admin = true;
    }

    // $current_user = \Drupal\user\Entity\User::load(\Drupal::currentUser()->id());

    //$arr_country_list = commonUtil::get_term_list('country', 'country');
    $arr_currency_list = commonUtil::get_term_list('currency');

    $arr_status_list = self::statusLabels();

    $form_param = array('status' => '', 'uid' => '');

    foreach ($form_param as $key_param => $val_param) {
      $query_value = \Drupal::request()->query->get($key_param);
      if ($query_value != '') {
        $form_param[$key_param] = urldecode(trim($query_value));
      }
    }

    $form['filter'] = array(
      '#type' => 'fieldset',
      '#title' => $this
        ->t('Filter'),
      '#attributes' => array(
          'class' => array('SectionContainer'),
      )
    );

    $form['filter']['status'] = [
      '#type' => 'select',
      '#title' => $this->t('Status'),
      '#options' => array_merge( array('' => 'All'), $arr_status_list),
      '#default_value' => $form_param['status'],
    ];

    $form['filter']['actions'] = [
      '#type' => 'actions',
    ];

    $form['filter']['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Search'),
      '#weight' => 110,
    ];

    // Search
    $search_perm['query'] = [
      'status' => array_keys($arr_status_list),
    ];
    foreach ($form_param as $key_param => $val_param) {
      // The status filter is no longer shown: the count tiles group the
      // bookings instead, so a leftover ?status= in the address is ignored.
      if ($key_param !== 'status' && $form_param[$key_param] != '') {
        $search_perm['query'][$key_param] = $form_param[$key_param];
      }
    }

    unset($form['filter']);
    if ($flag_is_admin == false) {
      $search_perm['query']['uid'] = $current_uid;
    }

    $customer_bookings = [];
    // Load every booking; the tabs page through them 10 at a time.
    $list_item_per_page = 0;
    $arr_result = SrController::searchBooking($search_perm, $list_item_per_page);
    $form['search_result'] = array(
      '#type' => 'fieldset',
      '#title' => $this
        ->t('Booking list'),
      '#attributes' => array(
          'class' => array('SectionContainer'),
      )
    );

//    $this->t('Source'),
/*
$form['search_result']['result'][$key_result]['property_source'] = array(
  '#title_display' => 'invisible',
  '#markup' => $property_source,
);
*/

    if (is_array($arr_result['search_result']) && count($arr_result['search_result']) > 0) {
      $form['search_result']['result'] = array(
        '#type' => 'table',
        '#header' => array(
          $this->t('Booking ID'),
          $this->t('Property'),
          $this->t('Details'),
          $this->t('Date'),
          $this->t('Booked On'),
          $this->t('Price'),
          $this->t('Status'),
          $this->t('Additional Information'),
        ),
        '#attributes' => array(
          'class' => array(
            'tbl-booking',
          ),
        ),
      );

      foreach ($arr_result['search_result'] as $key_result => $val_result) {
        $property_link = "NA";
        $property_source = "NA";
        $property_reference_id = "NA";
        $no_of_rooms = "NA";
        $booking_id = $val_result['id'];
        $country_name = '';
        $city_name = '';
        $image_url = '';
        $property_url = '';
        $property_title = '';
        $pay_url = '';
        $cancel_url = '';
        $booking_url = '';
        $from_ts = strtotime((string) ($val_result['field_from_date'] ?? ''));
        $to_ts = strtotime((string) ($val_result['field_to_date'] ?? ''));

        $property = NULL;
        if (!empty($val_result['field_property_id'])) {
          $property = Node::load($val_result['field_property_id']);
        }
        if ($property instanceof \Drupal\node\NodeInterface) {
          $country_term = $property->get('field_location_country_code')->entity;
          if ($country_term instanceof \Drupal\taxonomy\TermInterface) {
            $country_name = $country_term->label();
          }
          $city_name = trim($property->get('field_location_town')->value ?? '');
        }
        $custom_id = self::displayId((int) $booking_id, $property);
        
        $form['search_result']['result'][$key_result]['id'] = array(
          '#title_display' => 'invisible',
          '#markup' => $custom_id,
        );
        if ($val_result['field_property_id'] > 0) {
          $property = Node::load($val_result['field_property_id']);
          if (empty($property)) { 
            continue;
          }
          $property_alias = \Drupal::service('path_alias.manager')->getAliasByPath('/node/'.$val_result['field_property_id']);
          $property_alias = commonUtil::my_generate_url($property_alias);
          $property_link = "<a href='".$property_alias."'>".$property->title->value."</a>";
          $property_url = $property_alias;
          $property_title = $property->title->value;
          $arr_image = @unserialize($property->get('field_media')->getString(), ['allowed_classes' => FALSE]);
          $image_url = $arr_image[0]['url'] ?? '';
          $property_reference_id = $property->get('field_reference_id')->getString();
          $property_source = $property->get('field_property_source')->getString();
          $no_of_rooms = $property->get('field_total_bedrooms')->getString();
        }

        // field_total_bedrooms above is a whole-apartment concept (doesn't
        // apply to RateGain hotel room types — see BookingForm.php's own
        // comment on why it's left empty for them). For RateGain bookings,
        // show how many rooms the guest actually reserved instead: RateGain's
        // own confirmed room list if the reservation was committed, else
        // what was sent in the commit request, both stashed on field_extra
        // by BookingForm::submitForm()/SRService::confirmRategainBooking().
        if ($property_source === 'rategain') {
          $no_of_rooms = 'NA';
          if (!empty($val_result['field_extra'])) {
            $rg_extra = json_decode($val_result['field_extra'], TRUE);
            $rg_rooms = $rg_extra['rategain_commit']['hotel']['rooms']
              ?? $rg_extra['rategain_commit_request']['room_selection']
              ?? null;
            if (is_array($rg_rooms) && count($rg_rooms) > 0) {
              $no_of_rooms = count($rg_rooms);
            }
          }
        }

        $booking_status_raw  = $val_result['field_status'] ?? '';
        $booking_status_link = $arr_status_list[$booking_status_raw] ?? ucwords(str_replace('_', ' ', $booking_status_raw));

        $property_info = $property_link;
        if ($flag_is_admin == true) {
          $booking_url = Url::fromRoute('sr.booking.edit', [
            'booking_id' => $val_result['id'],
          ], ['absolute' => TRUE])->toString();

          $booking_status_link = commonUtil::my_generate_hyperlink($booking_status_link, $booking_url);
          $property_info = $property_link . "(".$property_source.")";
        }

        // Show "Pay Now" whenever the viewer owns this booking, whether or
        // not they're also an admin — admins viewing bookings that belong
        // to other users don't get it (PayTabsController rejects those
        // anyway since it checks booking ownership).
        $booking_owner_uid = $flag_is_admin
          ? \Drupal::entityTypeManager()->getStorage('booking')->load($val_result['id'])?->getOwnerId()
          : $current_uid;

        if ($booking_owner_uid == $current_uid && in_array($booking_status_raw, ['payment_pending', 'reserved_unpaid'], TRUE)) {
          $pay_url = Url::fromRoute('sr_paytabs.initiate', [
            'booking_id' => $val_result['id'],
          ], ['absolute' => TRUE])->toString();

          $booking_status_link .= '<br>' . commonUtil::my_generate_hyperlink('Pay Now', $pay_url);
        }

        // "Cancel Booking" — the owner (any status short of already
        // cancelled/refunded) or an admin viewing any RateGain booking
        // (BookingCancelForm::access() re-checks this server-side too, so
        // this is purely a "don't show a link that would just get denied"
        // convenience, not the actual access control).
        if ($property_source === 'rategain'
          && !in_array($booking_status_raw, ['canceled_booking', 'refunded'], TRUE)
          && ($booking_owner_uid == $current_uid || $flag_is_admin)
        ) {
          $cancel_url = Url::fromRoute('sr.booking.cancel', [
            'booking_id' => $val_result['id'],
          ], ['absolute' => TRUE])->toString();

          // A plain onclick confirm() here, ahead of BookingCancelForm's own
          // confirmation page (which additionally shows the cancellation
          // policy/penalty) — this is just the "did you mean to click that"
          // catch, not a replacement for the fuller confirm step.
          $booking_status_link .= '<br><a href="' . $cancel_url . '" onclick="return confirm(\'Do you want to proceed?\');">' . $this->t('Cancel Booking') . '</a>';
        }

        $form['search_result']['result'][$key_result]['property'] = array(
          '#title_display' => 'invisible',
          '#markup' => $property_info,
        );
        $is_admin = in_array('administrator', $current_user->getRoles());

        // RateGain's own booking confirmation number — only present once
        // Rategain::commitReservation() has actually succeeded (see
        // BookingForm::submitForm() and SRService::confirmRategainBooking()),
        // so this stays blank until the room is genuinely held with them.
        $rategain_confirmation_number = '';
        if ($property_source === 'rategain' && !empty($val_result['field_extra'])) {
          $extra = json_decode($val_result['field_extra'], TRUE);
          $rategain_confirmation_number = $extra['rategain_commit']['confirmationNumber'] ?? '';
        }

        $details =
        '<strong>Name: </strong>' . $val_result["field_name"] . '<br>' .
        '<strong>Ref Id: </strong>SR' . $property_reference_id . '<br>' .
        '<strong>Email: </strong>' . $val_result["field_email"] . '<br>' .
        '<strong>Phone: </strong>' . $val_result["field_phone_number"] . '<br>' .
        '<strong>No. of Adults: </strong>' . $val_result["field_adults"] . '<br>' .
        '<strong>No. of kids: </strong>' . $val_result["field_kids"] . '<br>' .
        '<strong>No. of room: </strong>' . $no_of_rooms ;
        if ($rategain_confirmation_number !== '') {
          $details .= '<br><strong>Confirmation No: </strong>' . $rategain_confirmation_number;
        }
        if ($is_admin) {
          $details .= '<br><strong>Supplier: </strong>' . $property_source;
        }

        $form['search_result']['result'][$key_result]['details'] = array(
          '#title_display' => 'invisible',
          '#markup' => $details,
        );

        $val_result['field_from_date'] = new DrupalDateTime($val_result['field_from_date']);
        $val_result['field_from_date'] = date('d-m-y', strtotime($val_result['field_from_date']));

        $val_result['field_to_date'] = new DrupalDateTime($val_result['field_to_date']);
        $val_result['field_to_date'] = date('d-m-y', strtotime($val_result['field_to_date']));

        $date = '<strong>From: </strong>' . $val_result['field_from_date'] . '<br>' .
                '<strong>To: </strong>' . $val_result['field_to_date'];

        $form['search_result']['result'][$key_result]['date'] = array(
          '#title_display' => 'invisible',
          '#markup' => $date,
        );

        // When the booking itself was made, not the stay dates above — the
        // 'created' base field, now pulled in by the booking_list view.
        $booked_on = !empty($val_result['created']) ? date('d-m-y h:i A', (int) $val_result['created']) : 'NA';
        $form['search_result']['result'][$key_result]['booked_on'] = array(
          '#title_display' => 'invisible',
          '#markup' => $booked_on,
        );

        $selected_currency = (isset($arr_currency_list[$val_result['field_currency_code']])) ? $arr_currency_list[$val_result['field_currency_code']] : 'NA'."";

        $val_result['field_price'] = ($val_result['field_price'] != '') ? commonUtil::formatCurrency($val_result['field_price']) : '';

        $form['search_result']['result'][$key_result]['price'] = array(
          '#title_display' => 'invisible',
          '#markup' => $selected_currency . " ".$val_result['field_price']."",
        );
        $form['search_result']['result'][$key_result]['status'] = array(
          '#title_display' => 'invisible',
          '#markup' => "".$booking_status_link."",
        );

        $form['search_result']['result'][$key_result]['remark'] = array(
          '#title_display' => 'invisible',
          '#markup' => "".$val_result['field_remarks']."",
        );

        $customer_bookings[] = $this->buildCustomerBooking($val_result, [
            'custom_id' => $custom_id,
            'property_title' => $property_title,
            'property_url' => $property_url,
            'image_url' => $image_url,
            'location' => implode(', ', array_filter([$city_name, $country_name])),
            'from_ts' => $from_ts,
            'to_ts' => $to_ts,
            'booked_on' => (int) ($val_result['created'] ?? 0),
            'price' => trim($selected_currency . ' ' . $val_result['field_price']),
            'no_of_rooms' => $no_of_rooms,
            'status' => $booking_status_raw,
            'status_label' => $arr_status_list[$booking_status_raw] ?? ucwords(str_replace('_', ' ', $booking_status_raw)),
            'confirmation_no' => $rategain_confirmation_number,
            'ref_id' => $property_reference_id !== 'NA' ? 'SR' . $property_reference_id : '',
            'pay_url' => $pay_url,
            'cancel_url' => $cancel_url,
            'edit_url' => $booking_url,
            'supplier' => $flag_is_admin ? $property_source : '',
          ]);

        $required_fields[] = [
          'booking_id' => $custom_id,
          'property' => $property_link,
          'ref_id' => 'SR'.$property_reference_id,
          'property_source' => $property_source,
          'adults' => $val_result['field_adults'],
          'kids' => $val_result['field_kids'],
          'no_of_rooms' => $no_of_rooms,
          'name' => $val_result['field_name'],
          'email' => $val_result['field_email'],
          'phone' => $val_result['field_phone_number'],
          'from_date' => $val_result['field_from_date'],
          'to_date' => $val_result['field_to_date'],
          'booked_on' => $booked_on,
          'price' => $selected_currency . " " . $val_result['field_price'],
          'status' => $arr_status_list[$val_result['field_status']] ?? ucwords(str_replace('_', ' ', $val_result['field_status'] ?? '')),
          'additional_info' => $val_result['field_remarks'],
          'confirmation_no' => $rategain_confirmation_number,
        ];
      }
      
      \Drupal::service('tempstore.private')->get('booking_data')->set('search_results', $required_fields);

      if (in_array('administrator', $current_user->getRoles())) {
        $form['search_result']['footer'] = [
          '#type' => 'container',
          '#attributes' => ['class' => ['table-footer']],
          'export_button' => [
            '#type' => 'link',
            '#title' => $this->t('Export CSV'),
            '#url' => Url::fromRoute('sr.export_csv'),
            '#attributes' => ['class' => ['button']],
          ],
        ];
      }
      if (isset($arr_result['search_pager'])) {
        $form['search_result']['pager'] = [
          '#type' => 'item',
          '#markup' => $arr_result['search_pager'],
        ];
      }
    }
    else {
      $form['search_result']['no_result'] = [
        '#type' => 'item',
        '#title' => t('Result'),
        '#markup' => t('Sorry, no booking found!'),
      ];
    }

    // One card per booking with Upcoming / Past / Cancelled tabs, the layout
    // booking platforms use for "My bookings". The table above is still
    // built because its loop collects the CSV export rows.
    $export_footer = $form['search_result']['footer'] ?? NULL;
    $form['search_result'] = [
      '#theme' => 'sr_customer_bookings',
      '#bookings' => $customer_bookings,
      '#counts' => array_count_values(array_column($customer_bookings, 'tab')) + ['upcoming' => 0, 'past' => 0, 'cancelled' => 0],
      '#search_url' => Url::fromRoute('<front>')->toString(),
      '#is_admin' => $flag_is_admin,
      '#attached' => ['library' => ['sr/sr_customer_bookings']],
      '#cache' => ['max-age' => 0],
    ];
    if ($export_footer) {
      $form['export'] = $export_footer;
    }

    $form['#theme'] = 'sr_booking_search_form';

    return $form;
  }

  /**
   * Guest-facing booking number: "SR" + country and town initials + ID.
   */
  public static function displayId(int $booking_id, $property = NULL): string {
    $country_code = '';
    $city_code = '';
    if ($property instanceof \Drupal\node\NodeInterface) {
      $country_term = $property->get('field_location_country_code')->entity;
      if ($country_term instanceof \Drupal\taxonomy\TermInterface) {
        $country_code = strtoupper(substr($country_term->label(), 0, 2));
      }
      $city = strtoupper($property->get('field_location_town')->value ?? '');
      $city_code = substr(preg_replace('/[^A-Z]/', '', $city), 0, 2);
    }
    return 'SR' . $country_code . $city_code . str_pad($booking_id, 2, '0', STR_PAD_LEFT);
  }

  /**
   * Shapes one booking row into the values the customer booking card shows.
   */
  protected function buildCustomerBooking(array $row, array $info): array {
    $status = $info['status'];
    $from_ts = $info['from_ts'] ?: NULL;
    $to_ts = $info['to_ts'] ?: NULL;
    $tab = self::bookingTab($status, $to_ts);
    $tone = self::statusTone($status);

    $adults = (int) ($row['field_adults'] ?? 0);
    $kids = (int) ($row['field_kids'] ?? 0);
    $guests = $adults . ' ' . ($adults === 1 ? $this->t('adult') : $this->t('adults'));
    if ($kids > 0) {
      $guests .= ', ' . $kids . ' ' . ($kids === 1 ? $this->t('child') : $this->t('children'));
    }

    $rooms = is_numeric($info['no_of_rooms']) ? (int) $info['no_of_rooms'] : 0;
    $nights = ($from_ts && $to_ts) ? max(1, (int) round(($to_ts - $from_ts) / 86400)) : 0;

    $extra = !empty($row['field_extra']) ? json_decode($row['field_extra'], TRUE) : [];
    $commit = $extra['rategain_commit'] ?? [];
    $policy = '';
    $policies = $commit['hotel']['rooms'][0]['rates'][0]['cancellationPolicies'] ?? [];
    if (!empty($policies)) {
      $policy = \Drupal\sr\Rategain::formatSingleRoomCancellation($policies, (float) ($commit['totalNet'] ?? 0), $commit['currency'] ?? 'USD');
    }

    $free_cancel_until = '';
    if ($tab === 'upcoming' && $extra) {
      $deadline = (int) ($extra['rategain_free_cancel_until'] ?? 0);
      if (!$deadline) {
        $rooms = $commit['hotel']['rooms'] ?? $extra['rategain_precheck']['rooms'] ?? [];
        $deadline = $rooms ? (int) \Drupal\sr\Rategain::roomsFreeCancellationDeadline($rooms) : 0;
      }
      if ($deadline > \Drupal::time()->getRequestTime()) {
        $free_cancel_until = date('D, j M Y', $deadline);
      }
    }

    return [
      'id' => $info['custom_id'],
      'tab' => $tab,
      'tone' => $tone,
      'status_label' => $status === 'payment_failed' ? $this->t('Payment failed') : $info['status_label'],
      'property_title' => $info['property_title'] ?: $this->t('Property no longer available'),
      'property_url' => $info['property_url'],
      'image_url' => $info['image_url'],
      'location' => $info['location'],
      'check_in' => $from_ts ? date('D, j M Y', $from_ts) : '',
      'check_out' => $to_ts ? date('D, j M Y', $to_ts) : '',
      'nights' => $nights,
      'guests' => $guests,
      'rooms' => $rooms,
      'price' => $info['price'],
      'booked_on' => $info['booked_on'] ? date('j M Y, g:i A', $info['booked_on']) : '',
      'guest_name' => $row['field_name'] ?? '',
      'email' => $row['field_email'] ?? '',
      'phone' => $row['field_phone_number'] ?? '',
      'ref_id' => $info['ref_id'],
      'confirmation_no' => $info['confirmation_no'],
      'remarks' => $row['field_remarks'] ?? '',
      'free_cancel_until' => $free_cancel_until,
      'pay_url' => $tab === 'upcoming' ? $info['pay_url'] : '',
      'cancel_url' => $tab === 'upcoming' ? $info['cancel_url'] : '',
      'edit_url' => $info['edit_url'],
      'nid' => (int) $row['id'],
      'policy' => $policy,
      'supplier' => $info['supplier'],
    ];
  }

  /**
   * Booking status labels, keyed by field_status value.
   */
  public static function statusLabels(): array {
    return [
      'pending_booking'      => 'Pending Booking',
      'confirmed'            => 'Confirmed Booking',
      'canceled_booking'     => 'Canceled Booking',
      'payment_pending'      => 'Payment Pending',
      'payment_initiated'    => 'Payment Initiated',
      'payment_confirmed'    => 'Confirmed (Paid)',
      'payment_failed'       => 'Payment Failed',
      'payment_bank_pending' => 'Payment Under Review',
      'refunded'             => 'Refunded',
      'reserved_unpaid'      => 'Reserved (Payment Deferred)',
    ];
  }

  /**
   * Which "My bookings" group a booking belongs to: upcoming, past or
   * cancelled.
   */
  public static function bookingTab(string $status, ?int $to_ts): string {
    if (in_array($status, ['canceled_booking', 'refunded', 'payment_failed'], TRUE)) {
      return 'cancelled';
    }
    if ($to_ts && $to_ts < strtotime('today')) {
      return 'past';
    }
    return 'upcoming';
  }

  /**
   * Colour of the status badge for a booking status.
   */
  public static function statusTone(string $status): string {
    if (in_array($status, ['confirmed', 'payment_confirmed'], TRUE)) {
      return 'confirmed';
    }
    if (in_array($status, ['canceled_booking', 'payment_failed'], TRUE)) {
      return 'cancelled';
    }
    if ($status === 'refunded') {
      return 'neutral';
    }
    return 'pending';
  }

  public function validateForm(array &$form, FormStateInterface $form_state) {

  }

  public function submitForm(array &$form, FormStateInterface $form_state) {
    $url = Url::fromRoute('sr.booking.search', [
      'status' => urlencode($form_state->getValue('status')),
    ], ['absolute' => TRUE])->toString();

    commonUtil::my_goto($url);
  }
}
