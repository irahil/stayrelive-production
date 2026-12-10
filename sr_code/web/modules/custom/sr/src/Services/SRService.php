<?php
namespace Drupal\sr\Services;

use Drupal\Core\Session\AccountInterface;
use GuzzleHttp\Client;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\node\Entity\Node;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\user\Entity\User;
use Drupal\common_utilities\Utilities\commonUtil;
use Drupal\sr\Rategain;

/**
 * Class CustomService
 * @package Drupal\sr\Services
 */
class SRService {

  protected $currentUser;

  var $api_param = array();

  /**
   * CustomService constructor.
   * @param AccountInterface $currentUser
   */
  public function __construct(AccountInterface $currentUser) {
    $this->currentUser = $currentUser;
  }

  public function generatePriceInfo($nid = 0, $param = array()) {
    $price_info = array();
    if ($nid > 0) {
      $node = \Drupal::entityTypeManager()->getStorage('node')->load($nid);
      $field_deposit = $node->get('field_deposit')->getString();
      $field_property_source = $node->get('field_property_source')->getString();

      // RateGain rooms aren't separate Drupal nodes, so the room the guest
      // actually selected on the property page is passed through as
      // rg_price/rg_currency instead of relying on the node's static
      // field_price. Only applies to rategain nodes with that override present;
      // every other source keeps reading price straight off the node as before.
      $is_rategain_room_quote = $field_property_source == 'rategain' && isset($param['rg_price']) && is_numeric($param['rg_price']) && $param['rg_price'] > 0;
      if ($is_rategain_room_quote) {
        $field_price = (float) $param['rg_price'];
        $field_currency_code = !empty($param['rg_currency']) ? $param['rg_currency'] : 'USD';
      } else {
        $field_price = $node->get('field_price')->getString();
        $currency_code_tid = $node->get('field_currency_code')->getString();
        $term = \Drupal::entityTypeManager()->getStorage('taxonomy_term')->load($currency_code_tid);
        $field_currency_code = $term ? $term->label() : 'USD';
      }

      // Since spacest price is of 30 days. so getting per night price.
      if ($field_property_source == 'spacest' && $field_price > 0) {
        $field_price = ($field_price/31);
      }
      // Blueground advertisedPrice is a monthly rent.
      if ($field_property_source == 'blueground' && $field_price > 0) {
        $field_price = ($field_price/30);
      }

      // Convert currency price
      $result = \Drupal::service('currency_layer_integration.services')->CFConvertUserCurrency($field_currency_code, $field_price);
      // Convert currency deposit
      $result_deposit = \Drupal::service('currency_layer_integration.services')->CFConvertUserCurrency($field_currency_code, $field_deposit);

      // Set Dates
      list($from_date, $to_date) = $this->convertDateRange($param['date_range']);

      $from_date = new DrupalDateTime($from_date);
      $to_date = new DrupalDateTime($to_date);

      $booking_days = $to_date->diff($from_date)->format("%a");

      // Calculate commission
      $calculated_price = \Drupal::service('sr.services')->calculateCommission($field_property_source, $result['value']);

      $price_info['price'] = ceil((float)$calculated_price);
      $price_info['currency_code'] = $result['to'];
      $price_info['deposit'] = ceil((float)$result_deposit['value']);
      $price_info['days'] = $booking_days;
      $price_info['checkin_date'] = $from_date;
      $price_info['checkout_date'] = $to_date;
      // RateGain quotes tax separately from the room rate (see
      // Rategain::buildRoomRateList()) — rg_tax carries that raw per-night
      // amount through from the room the guest picked so the amount actually
      // charged here matches the tax-inclusive total already shown on the
      // property page, instead of silently dropping it at checkout. No
      // commission is applied to it: commission is the agency's margin on
      // the room rate, not on a pass-through government tax. Every other
      // property source has no tax data plumbed in at all, so this stays 0
      // for them exactly as before.
      $price_info['tax'] = 0;
      if ($is_rategain_room_quote && isset($param['rg_tax']) && is_numeric($param['rg_tax']) && $param['rg_tax'] > 0) {
        $tax_conv = \Drupal::service('currency_layer_integration.services')->CFConvertUserCurrency($field_currency_code, (float) $param['rg_tax']);
        $tax_per_night = (!empty($tax_conv['value']) && $tax_conv['value'] > 0) ? (float) $tax_conv['value'] : (float) $param['rg_tax'];
        // Not ceil()'d like price/fee/final_price — shown as-is (to 2dp) on
        // the guest details page per its own line item, not rounded to a
        // whole currency unit.
        $price_info['tax'] = round($tax_per_night * $price_info['days'], 2);
      }
      // rg_fee carries RateGain's mandatory property-level charge (resort/
      // service/cleaning fee, as opposed to a government tax) through the
      // same way rg_tax does — see Rategain::buildRoomRateList().
      $price_info['fee'] = 0;
      if ($is_rategain_room_quote && isset($param['rg_fee']) && is_numeric($param['rg_fee']) && $param['rg_fee'] > 0) {
        $fee_conv = \Drupal::service('currency_layer_integration.services')->CFConvertUserCurrency($field_currency_code, (float) $param['rg_fee']);
        $fee_per_night = (!empty($fee_conv['value']) && $fee_conv['value'] > 0) ? (float) $fee_conv['value'] : (float) $param['rg_fee'];
        // Not ceil()'d — same reasoning as 'tax' above.
        $price_info['fee'] = round($fee_per_night * $price_info['days'], 2);
      }
      $price_info['price_for_days'] = $price_info['price'] * $price_info['days'];
      $price_info['final_price'] = ceil((float)($price_info['price'] * $price_info['days'] + $price_info['deposit'] + $price_info['tax'] + $price_info['fee']));

      $price_info['booking_url'] =  Url::fromRoute('sr.booking', array_map('urlencode', $param)
       , ['absolute' => TRUE])->toString();
    }
    return $price_info;
  }

  /**
   * Cancels a RateGain booking — releases the room with RateGain (if one
   * was ever actually held, i.e. commitReservation() succeeded), marks the
   * local booking cancelled, logs the cancel request/response on
   * field_extra (same place as sr_paytabs_cron()'s auto-cancel and
   * RategainBookingsController's detail view read it from), and sends the
   * guest the standard cancellation email.
   *
   * Shared by the customer/admin "Cancel Booking" action (BookingCancelForm)
   * and sr_paytabs_cron()'s payment-due auto-cancel, so both paths log
   * identically and a fix to one applies to both.
   *
   * @param \Drupal\booking\Entity\Booking $booking
   * @param string $triggered_by
   *   Free-text provenance stored alongside the log — e.g. 'customer',
   *   'manual_admin', 'cron_auto_cancel'.
   * @param bool $force_cancel_on_failure
   *   When TRUE, the local booking is still marked cancelled even if
   *   RateGain's CancelReservation call fails (the failure is logged for
   *   manual follow-up rather than surfaced to whoever triggered this).
   *   Used by the cron auto-cancel path, which is stopping an unpaid
   *   reservation's payment-due countdown and can't just leave it dangling.
   *   A customer/admin actively cancelling should NOT set this — they're
   *   watching for the result, so a RateGain failure should be reported as
   *   a failure, not silently swallowed.
   * @param string $actor_name
   *   Display name of whoever triggered this, when $triggered_by is
   *   'manual_admin' — shown on the admin dashboard's "Cancelled By" column
   *   (BookingCancelForm::submitForm() looks this up before calling in).
   *   Left blank for 'customer' (the dashboard reads the booking's own
   *   guest name for that case) and 'cron_auto_cancel' (no human actor).
   *
   * @return array{success: bool, error: ?string}
   */
  public function cancelRategainBooking($booking, string $triggered_by, bool $force_cancel_on_failure = FALSE, string $actor_name = ''): array {
    $field_extra = $booking->get('field_extra')->value
      ? json_decode($booking->get('field_extra')->value, TRUE)
      : [];

    $reservation_id = $field_extra['rategain_commit']['reservationId'] ?? '';
    if (empty($reservation_id)) {
      // Never actually committed with RateGain (e.g. cancelled before
      // commit, or a pay-now booking that never got that far) — nothing to
      // release there, just mark it cancelled locally. Still logs
      // rategain_cancel/triggered_by (no RateGain call was made, so
      // 'response'/'error' stay null) so the admin dashboard's "Cancelled
      // By" column has something to read regardless of which path a
      // booking's cancellation took.
      $field_extra['rategain_cancel'] = [
        'success'            => TRUE,
        'response'           => null,
        'error'              => null,
        'triggered_by'       => $triggered_by,
        'triggered_by_name'  => $actor_name,
        'timestamp'          => time(),
      ];
      $booking->set('field_extra', json_encode($field_extra));
      $booking->set('field_status', 'canceled_booking');
      $booking->save();
      \Drupal::service('sr.services')->emailBooking($booking->id());
      return ['success' => TRUE, 'error' => NULL];
    }

    $property_node = \Drupal\node\Entity\Node::load($booking->get('field_property_id')->getString());
    $extra_info = ($property_node && $property_node->get('field_extra_info')->value)
      ? unserialize($property_node->get('field_extra_info')->value)
      : [];

    $cancel_result = \Drupal\sr\Rategain::cancelReservation([
      'confirmation_number' => $field_extra['rategain_commit']['confirmationNumber'] ?? '',
      'reservation_id'      => $reservation_id,
      'property_id'         => $extra_info['property_id'] ?? '',
      'property_code'       => $extra_info['property_code'] ?? '',
      'brand_code'          => $extra_info['brand_code'] ?? '',
      'demand_cancel_id'    => $triggered_by . '_' . $booking->id(),
    ]);

    $field_extra['rategain_cancel'] = [
      'success'           => (bool) ($cancel_result['success'] ?? FALSE),
      'response'          => $cancel_result['response'] ?? null,
      'error'             => $cancel_result['error'] ?? null,
      'triggered_by'      => $triggered_by,
      'triggered_by_name' => $actor_name,
      'timestamp'         => time(),
    ];
    $booking->set('field_extra', json_encode($field_extra));

    if (empty($cancel_result['success'])) {
      \Drupal::logger('sr')->error('RateGain CancelReservation failed for booking @id (@by): @err', [
        '@id'  => $booking->id(),
        '@by'  => $triggered_by,
        '@err' => $cancel_result['error'] ?? 'unknown error',
      ]);
      $booking->save();

      if (!$force_cancel_on_failure) {
        // The room may still be held with RateGain, so it isn't safe to
        // tell whoever triggered this that it's cancelled.
        return ['success' => FALSE, 'error' => $cancel_result['error'] ?? 'This reservation could not be cancelled.'];
      }

      $booking->set('field_status', 'canceled_booking');
      $booking->save();
      \Drupal::service('sr.services')->emailBooking($booking->id());
      return ['success' => FALSE, 'error' => $cancel_result['error'] ?? 'This reservation could not be cancelled.'];
    }

    $booking->set('field_status', 'canceled_booking');
    $booking->save();
    \Drupal::service('sr.services')->emailBooking($booking->id());

    return ['success' => TRUE, 'error' => NULL];
  }

  public function generateGoogleMapsParam($arr_location) {

    $str_location = 'var markers = [';
    foreach ($arr_location as $location_info) {
      $str_location.= "
      {
        'title': '". str_replace("'", " ", trim($location_info['title'])) ."',
        'lat': '".$location_info['lat']."',
        'lng': '".$location_info['lng']."',
        'link': '".$location_info['link']."',
        'id': '".$location_info['id']."',
        'image': '".addslashes($location_info['image'] ?? '')."',
        'price': '".addslashes($location_info['price'] ?? 'On Request')."',
        'bedrooms': '".($location_info['bedrooms'] ?? '')."',
        'bathrooms': '".($location_info['bathrooms'] ?? '')."'
      },";
    }
    $str_location = rtrim($str_location, ",");
    $str_location.= '];';

    $str_script = $str_location;
    $str_key = "AIzaSyBd7hoeq3JClkyQ2MQ33_jqPbzRhuB1WiA";

    return array('gm_param_value' => $str_script, 'gm_key' => $str_key);

  }

  public function validateSearchParam($form_param) {
    $flag = true;
    // Set occupants
    if ($form_param['adult'] < 1 || $form_param['adult'] > 20) {
      $form_param['adult'] = 1;
      $flag = false;
    }
    if ($form_param['kid'] < 0 || $form_param['kid'] >= 10) {
      $form_param['kid'] = 0;
      $flag = false;
    }
    if ($form_param['kid'] > $form_param['adult'] * Rategain::MAX_CHILDREN_PER_ROOM) {
      $form_param['kid'] = $form_param['adult'] * Rategain::MAX_CHILDREN_PER_ROOM;
      $flag = false;
    }
    // Date
    $days = "30";
    if ($form_param['date_range'] == '') {
      $from_date = date("Y-m-d");
      $to_date = date('Y-m-d', strtotime($from_date . ' +'.$days.' day'));
      $form_param['date_range'] = $from_date . " to " . $to_date;
      $flag = false;
    } else {
      list($from_date, $to_date) = explode(" to ", $form_param['date_range']);
      // If date in is a invalid date then set empty
      if (!$this->_dateValidate($from_date) || !$this->_dateValidate($to_date)) {
        $from_date = date("Y-m-d");
        $to_date = date('Y-m-d', strtotime($from_date . ' +'.$days.' day'));
        $form_param['date_range'] = $from_date . " to " . $to_date;
        $flag = false;
      }
    }

    // Set default City
    if ($form_param['town_city'] == '') {
      $form_param['town_city'] = "London";
    }

    // Sort
    if ($form_param['sort'] != 'lh_price' || $form_param['sort'] != 'hl_price') {
      $form_param['sort'] = "lh_price";
    }

    return array($flag, $form_param);
  }

  private function _dateValidate($pDate) {
    if (empty($pDate)) {
      return false;
    }
    $chDate = date('Y-m-d', strtotime($pDate));

    if ($chDate != '1970-01-01') {
      return true;
    } else {
      return false;
    }
  }

  public function convertDateRange($date_range) {
    $days = "30";
    $from_date = '';
    $to_date = '';

    if (!empty($date_range)) {
      list($from_date, $to_date) = explode(" to ", $date_range);
      // If date in is a invalid date then set empty
      if (!$this->_dateValidate($from_date) || !$this->_dateValidate($to_date)) {
        $from_date = '';
        $to_date = '';
      }
    }
    $from_date = ($from_date == '') ? date("Y-m-d") : $from_date;
    $to_date = ($to_date == '') ? date('Y-m-d', strtotime($from_date . ' +'.$days.' day')) : $to_date;
    return array($from_date, $to_date);
  }

  function getCityNameByLatitudeLongitude($latlong) {
    $APIKEY = "AIzaSyBd7hoeq3JClkyQ2MQ33_jqPbzRhuB1WiA";
    $arr_return_address = array();
    $googleMapsUrl = "https://maps.googleapis.com/maps/api/geocode/json?latlng=" . $latlong . "&language=ar&key=" . $APIKEY;

    $state_lat_long = \Drupal::state()->get($latlong);
    if ($state_lat_long != '') {
      $arr_return_address = unserialize($state_lat_long);

    } else {
      \Drupal::logger('sr_mapping')->notice('WONT CALL GOOGLE for '.$latlong);
      return array();
      $response = file_get_contents($googleMapsUrl);

      $response = json_decode($response, true);
      $results = $response["results"];
      $addressComponents = $results[0]["address_components"];

      foreach ($addressComponents as $component) {
        $types = $component["types"];
        if (in_array("locality", $types) && in_array("political", $types)) {
            $arr_return_address['google_city'] = $component["long_name"];
        } else if (in_array("country", $types) && in_array("political", $types)) {
            $arr_return_address['google_country_code'] = $component["short_name"];
        } else if (in_array("postal_code", $types)) {
          $arr_return_address['google_postcode'] = $component["long_name"];
        } else if (in_array("street_number", $types)) {
          $arr_return_address['google_street_number'] = $component["long_name"];
        } else if (in_array("route", $types)) {
          $arr_return_address['google_street_name'] = $component["long_name"];
        }
      }
      \Drupal::state()->set($latlong, serialize($arr_return_address));
    }
    return $arr_return_address;
  }

  /**
   * Loads a booking + its property and builds the shared variable set every
   * booking email template renders from (dates, price, guest counts, etc.),
   * plus 'payment_due_date' for the RateGain reserve-now-pay-later flow —
   * used by both emailBooking() (status-triggered emails) and
   * emailBookingReminder() (cron-triggered, not a status change).
   *
   * @return array|false
   *   ['booking' => $node_booking, 'property' => $node_property,
   *   'content' => $arr_content] or FALSE if either entity can't be
   *   loaded / the property isn't published.
   */
  private function buildBookingEmailContent($booking_id) {
    if ($booking_id <= 0) {
      return false;
    }

    $node_booking = \Drupal::entityTypeManager()->getStorage('booking')->load($booking_id);
    if ($node_booking == NULL) {
      return false;
    }

    $property_id = $node_booking->get('field_property_id')->getString();
    $node_property = Node::load($property_id);
    if ($node_property == NULL || !$node_property->isPublished()) {
      return false;
    }

    $booking_status = $node_booking->get('field_status')->getString();
    $booking_id = $node_booking->id();
    $property_title = $node_property->getTitle();

    // Calculate Dates
    $from_date_raw = $node_booking->get('field_from_date')->getString();
    $from_date = date("jS F y", strtotime($from_date_raw));
    $to_date = date("jS F y", strtotime($node_booking->get('field_to_date')->getString()));

    // RateGain's reserve-now-pay-later deadline, after which
    // sr_paytabs_cron() auto-cancels the reservation. Computed here (not
    // just in BookingForm) so both the initial "reserved" email and the
    // later reminder email quote the same deadline.
    $payment_due_date = '';
    $due_ts = \Drupal\sr\Rategain::unpaidReservationDueTime($node_booking);
    if ($due_ts !== null) {
      $payment_due_date = date("jS F y", $due_ts);
    }

    // Fetch and calculate price.
    $final_price = $node_booking->get('field_price')->getString();
    $final_price = ($final_price != '') ? commonUtil::formatCurrency($final_price) : '';

    // Fetch currency
    $arr_currency_list = commonUtil::get_term_list('currency');
    $currency_code = $node_booking->get('field_currency_code')->getString();
    $selected_currency = (isset($arr_currency_list[$currency_code])) ? $arr_currency_list[$currency_code] : 'NA';

    $arr_content = [
      'username' => $node_booking->get('field_name')->getString(),
      'property_url' => $node_property->toUrl('canonical', ['absolute' => TRUE])->toString(),
      'booking_url' => Url::fromRoute('sr.booking', [], ['absolute' => TRUE])->toString(),
      'from_date' => $from_date,
      'to_date' => $to_date,
      'email' => $node_booking->get('field_email')->getString(),
      'currency_code' => $selected_currency,
      'price' => $final_price,
      'status' => ucwords(str_replace(" ", "_", $booking_status)),
      'property_title' => $property_title,
      'booking_id' => $booking_id,
      'town_city' => $property_id,
      'adults' => $node_booking->get('field_adults')->getString(),
      'kids' => $node_booking->get('field_kids')->getString(),
      'additional_information' => $node_booking->get('field_remarks')->getString(),
      'phone_number' => $node_booking->get('field_phone_number')->getString(),
      'payment_due_date' => $payment_due_date,
      'property_source' => $node_property->get('field_property_source')->getString(),
    ];

    // RateGain voucher data — only present once commitReservation() has
    // actually succeeded (BookingForm::submitForm() / confirmRategainBooking()),
    // so the caller can tell a genuine confirmed reservation apart from a
    // booking still awaiting commit.
    $extra = $node_booking->get('field_extra')->value
      ? json_decode($node_booking->get('field_extra')->value, TRUE)
      : [];
    $commit = $extra['rategain_commit'] ?? [];
    if (!empty($commit['confirmationNumber'])) {
      $hotel = $commit['hotel'] ?? [];
      $rate = $hotel['rooms'][0]['rates'][0] ?? [];
      $arr_content['rg_confirmation_number'] = $commit['confirmationNumber'];
      $arr_content['rg_reservation_id']      = $commit['reservationId'] ?? '';
      $arr_content['rg_hotel_name']          = $hotel['hotelName'] ?? $property_title;
      $arr_content['rg_hotel_address']       = trim(($hotel['address'] ?? '') . ($hotel['city'] ?? '' ? ', ' . $hotel['city'] : ''));
      $arr_content['rg_hotel_phone']         = $hotel['phone'] ?? '';
      $arr_content['rg_hotel_country']       = $hotel['countryName'] ?? '';
      $arr_content['rg_total']               = $commit['totalNet'] ?? $final_price;
      $arr_content['rg_currency']            = $commit['currency'] ?? $selected_currency;
      $arr_content['rg_guest_count']         = (int) $arr_content['adults'] + (int) $arr_content['kids'];
      $arr_content['rg_cancellation']        = !empty($rate['cancellationPolicies'])
        ? \Drupal\sr\Rategain::formatSingleRoomCancellation($rate['cancellationPolicies'], (float) $arr_content['rg_total'], $arr_content['rg_currency'])
        : '';
    }

    return ['booking' => $node_booking, 'property' => $node_property, 'content' => $arr_content];
  }

  public function emailBooking($booking_id, $email_type = null)
  {
    $loaded = $this->buildBookingEmailContent($booking_id);
    if ($loaded === false) {
      return false;
    }

    $node_property = $loaded['property'];
    $arr_content = $loaded['content'];
    $booking_id = $arr_content['booking_id'];
    $property_title = $arr_content['property_title'];

    \Drupal::logger('booking-data')->warning('<pre><code>' . print_r($arr_content['status'], TRUE) . '</code></pre>');

    // A real RateGain confirmation number means commitReservation() has
    // actually succeeded — send the guest the richer voucher (hotel
    // details, confirmation number, cancellation policy) instead of the
    // generic confirmation email. Internal (book@stayrelive.com) emails
    // stay on the plain templates regardless.
    $guest_template = !empty($arr_content['rg_confirmation_number'])
      ? 'emails/sr-email-booking-voucher'
      : 'emails/sr-email-booking-confirmation';

      switch ($arr_content['status']) {

        case 'Pending_booking':

          $user_params = [
            'module' => 'sr',
            'key' => 'booking',
            'to' => $arr_content['email'],
            'subject' => "Your Booking Request for {$property_title} [#{$booking_id}]",
            'message' => $this->bookingEmailBody($arr_content, 'emails/sr-email-booking-request-user'),
          ];
          $this->sendEmail($user_params);

          $internal_params = [
            'module' => 'sr',
            'key' => 'booking',
            'to' => 'book@stayrelive.com',
            'subject' => "New Booking Request Received [#{$booking_id}] - Action Required",
            'message' => $this->bookingEmailBody($arr_content, 'emails/sr-email-booking-request-internal'),
          ];
          $this->sendEmail($internal_params);

        break;

        case 'Confirmed':

          $confirmation_params = [
            'module' => 'sr',
            'key' => 'booking_confirm',
            'to' => $arr_content['email'],
            'subject' => "Booking Confirmed : " . $node_property->getTitle(),
            'message' => $this->bookingEmailBody($arr_content, $guest_template),
          ];
          $this->sendEmail($confirmation_params);

        break;

        case 'Canceled_booking':

          $canceled_params = [
            'module' => 'sr',
            'key' => 'dlp_alert',
            'to' => $arr_content['email'],
            'subject' => "Booking Canceled : " . $node_property->getTitle(),
            'message' => $this->bookingEmailBody($arr_content, 'emails/sr-email-booking-canceled'),
          ];
          $this->sendEmail($canceled_params);

        break;

        case 'Payment_confirmed':

          $payment_user_params = [
            'module' => 'sr',
            'key' => 'booking_confirm',
            'to' => $arr_content['email'],
            'subject' => "Booking Confirmed & Payment Received : " . $node_property->getTitle() . " [#{$booking_id}]",
            'message' => $this->bookingEmailBody($arr_content, $guest_template),
          ];
          $this->sendEmail($payment_user_params);

          $payment_internal_params = [
            'module' => 'sr',
            'key' => 'booking',
            'to' => 'book@stayrelive.com',
            'subject' => "Payment Received - Booking #{$booking_id} Confirmed",
            'message' => $this->bookingEmailBody($arr_content, 'emails/sr-email-booking-request-internal'),
          ];
          $this->sendEmail($payment_internal_params);

        break;

        case 'Payment_failed':

          $failed_params = [
            'module' => 'sr',
            'key' => 'booking',
            'to' => $arr_content['email'],
            'subject' => "Payment Failed for Booking #{$booking_id} - " . $node_property->getTitle(),
            'message' => $this->bookingEmailBody($arr_content, 'emails/sr-email-booking-canceled'),
          ];
          $this->sendEmail($failed_params);

        break;

        case 'Payment_bank_pending':

          $bank_pending_params = [
            'module' => 'sr',
            'key' => 'booking',
            'to' => $arr_content['email'],
            'subject' => "Payment Under Review for Booking #{$booking_id} - " . $node_property->getTitle(),
            'message' => $this->bookingEmailBody($arr_content, 'emails/sr-email-booking-request-user'),
          ];
          $this->sendEmail($bank_pending_params);

          $bank_pending_internal = [
            'module' => 'sr',
            'key' => 'booking',
            'to' => 'book@stayrelive.com',
            'subject' => "Payment Pending Bank Review - Booking #{$booking_id}",
            'message' => $this->bookingEmailBody($arr_content, 'emails/sr-email-booking-request-internal'),
          ];
          $this->sendEmail($bank_pending_internal);

        break;

        case 'Refunded':

          $refund_user_params = [
            'module' => 'sr',
            'key' => 'booking',
            'to' => $arr_content['email'],
            'subject' => "Refund Processed for Booking #{$booking_id} - " . $node_property->getTitle(),
            'message' => $this->bookingEmailBody($arr_content, 'emails/sr-email-booking-canceled'),
          ];
          $this->sendEmail($refund_user_params);

          $refund_internal_params = [
            'module' => 'sr',
            'key' => 'booking',
            'to' => 'book@stayrelive.com',
            'subject' => "Refund Processed - Booking #{$booking_id}",
            'message' => $this->bookingEmailBody($arr_content, 'emails/sr-email-booking-request-internal'),
          ];
          $this->sendEmail($refund_internal_params);

        break;

        case 'Reserved_unpaid':

          $reserved_params = [
            'module' => 'sr',
            'key' => 'booking_confirm',
            'to' => $arr_content['email'],
            'subject' => "Booking Reserved : " . $property_title . " [#{$booking_id}]",
            'message' => $this->bookingEmailBody($arr_content, !empty($arr_content['rg_confirmation_number']) ? 'emails/sr-email-booking-voucher' : 'emails/sr-email-booking-reserved'),
          ];
          $this->sendEmail($reserved_params);

          $reserved_internal_params = [
            'module' => 'sr',
            'key' => 'booking',
            'to' => 'book@stayrelive.com',
            'subject' => "New Reservation (Payment Pending) - Booking #{$booking_id}",
            'message' => $this->bookingEmailBody($arr_content, 'emails/sr-email-booking-request-internal'),
          ];
          $this->sendEmail($reserved_internal_params);

        break;

        default:

          \Drupal::logger('BOOKING SWITCH DEBUG')
            ->error('Default hit with status: ' . $arr_content['status']);

        break;
      }
  }

  /**
   * Commits a RateGain booking with RateGain once StayRelive has actually
   * collected payment for it — called from PayTabsController right after a
   * booking's field_status is set to 'payment_confirmed'. No-op for
   * non-RateGain bookings, and idempotent (safe to call more than once for
   * the same booking, since PayTabsController has multiple
   * payment-confirmed call sites).
   *
   * @return boolean
   *   TRUE if RateGain confirmed the reservation (or it was already
   *   confirmed), FALSE if the commit failed and needs manual follow-up.
   */
  public function confirmRategainBooking($booking_id) {
    $booking = \Drupal::entityTypeManager()->getStorage('booking')->load($booking_id);
    if ($booking == NULL) {
      return false;
    }

    $property_id = $booking->get('field_property_id')->getString();
    $property_node = Node::load($property_id);
    if ($property_node == NULL || $property_node->get('field_property_source')->getString() !== 'rategain') {
      return true;
    }

    $field_extra = $booking->get('field_extra')->value
      ? json_decode($booking->get('field_extra')->value, TRUE)
      : [];

    // Already committed (this method was already called for this booking
    // from another payment-confirmed call site) — nothing further to do.
    if (!empty($field_extra['rategain_commit']['reservationId'])) {
      return true;
    }

    $commit_request = $field_extra['rategain_commit_request'] ?? null;
    if (empty($commit_request)) {
      \Drupal::logger('sr')->error('RateGain commit skipped for booking @id: no rategain_commit_request stashed on field_extra.', ['@id' => $booking_id]);
      return false;
    }

    $commit_result = \Drupal\sr\Rategain::commitReservation($commit_request + [
      'res_status'        => 1,
      'demand_booking_id' => (string) $booking_id,
    ]);

    if (empty($commit_result['success'])) {
      \Drupal::logger('sr')->error('RateGain commit failed after payment for booking @id: @err', [
        '@id'  => $booking_id,
        '@err' => $commit_result['error'] ?? 'unknown error',
      ]);
      $log = $booking->get('field_log')->value ?? '';
      $log .= ($log ? "\n" : '') . '[' . date('Y-m-d H:i:s') . '] RateGain commit failed after payment: '
        . ($commit_result['error'] ?? 'unknown error') . ' — needs manual reservation.';
      $booking->set('field_log', $log);
      $booking->save();
      return false;
    }

    $field_extra['rategain_commit'] = $commit_result['response'];
    $booking->set('field_extra', json_encode($field_extra));
    $booking->save();
    return true;
  }

  /**
   * Sends the "payment due soon" reminder for a RateGain reserved-unpaid
   * booking — triggered by sr_paytabs_cron()'s deferred-booking sweep, not
   * by a field_status change, so it doesn't go through emailBooking()'s
   * status switch.
   *
   * @return boolean
   */
  public function emailBookingReminder($booking_id) {
    $loaded = $this->buildBookingEmailContent($booking_id);
    if ($loaded === false) {
      return false;
    }

    $arr_content = $loaded['content'];
    $arr_content['payment_url'] = Url::fromRoute('sr_paytabs.initiate', ['booking_id' => $booking_id], ['absolute' => TRUE])->toString();

    $reminder_params = [
      'module' => 'sr',
      'key' => 'booking',
      'to' => $arr_content['email'],
      'subject' => "Payment Due Soon - Booking #{$booking_id} - " . $arr_content['property_title'],
      'message' => $this->bookingEmailBody($arr_content, 'emails/sr-email-booking-reminder'),
    ];
    $this->sendEmail($reminder_params);

    return true;
  }

    /**
   * Send Reminder
   *
   * @return boolean
   */
  public function sendEmail($arr_param) {
    $params['subject'] = $arr_param['subject'];
    $params['message'] = $arr_param['message'];
    if (!isset($params['Cc'])) {
      $params['Cc'] = 'book@stayrelive.com';
    }
    $langcode = \Drupal::currentUser()->getPreferredLangcode();
    $mailManager = \Drupal::service('plugin.manager.mail');
    $result = $mailManager->mail($arr_param['module'], $arr_param['key'], $arr_param['to'], $langcode,
        $params, NULL, true);

    if ($result['result'] !== true) {
        return false;;
    } else {
        return true;
    }
  }


  private function bookingEmailBody(array $arr_content, string $template) {
    try {
      // Use Drupal's Twig service (with theme caching & namespacing)
      $twig = \Drupal::service('twig');

      // Assuming template is in: templates/emails/sr-email-booking-request-user.html.twig
      // and your hook_theme() defines it as 'sr_email_booking_request_user'
      return $twig->render("@sr/{$template}.html.twig", $arr_content);
    } catch (\Exception $e) {
      \Drupal::logger('sr')->error('Twig rendering failed: @msg', ['@msg' => $e->getMessage()]);
      return '';
    }
  }





  public function convertDate($from_date, $to_date) {
    echo $from_date . " - " . $to_date;
    $format = "";
    $from_date = date_parse_from_format ($format, $from_date);

    echo "<br>";
    echo $from_date . " - " . $to_date;

    $from_date = new DrupalDateTime($from_date);
    $to_date = new DrupalDateTime($to_date);

    exit;

    $from_date = date("Y-m-d");
    $to_date = date('Y-m-d', strtotime($from_date . ' +30 day'));
    if (empty($date_range)) {
      $date_range = $from_date . " to " . $to_date;
    } else {
      list($from_date, $to_date) = explode(" to ", $date_range);
    }
    $from_date = ($from_date == '') ? date("Y-m-d") : $from_date;
    $to_date = ($to_date == '') ? date('Y-m-d', strtotime($from_date . ' +1 day')) : $to_date;
    return array($from_date, $to_date);
  }


  /**
   * Commession
   *
   * @return boolean
   */
  public function calculateCommission($source, $price) {
    if ($source != '' && $price != '' && $price >= 0) {

        // Check if the logged-in user is an agent
        $current_user = \Drupal::currentUser();
        $is_agent = 0;

        if ($current_user->isAuthenticated()) {
            $user = \Drupal\user\Entity\User::load($current_user->id());
            if ($user && $user->hasField('field_is_agent')) {
                $is_agent = $user->get('field_is_agent')->value;
            }
        }

        // Determine the commission key based on the user's agent status
        if ($is_agent == 1) {
            // Apply agent-specific commission
            $key_name = $source . '_agent_percentage';
        } else {
            // Apply rest of the world commission
            $key_name = $source . '_percentage';
        }

        // Fetch the commission percentage from the configuration
        $value_percentage = \Drupal::config('commission.settings')->get($key_name);
        $value_percentage = $value_percentage ?: 0;

        // Apply the commission to the price
        $price = ($price * (1 + ($value_percentage / 100)));
    }
    return $price;
  }

  public function getPlumGuideAPI($arr_property, $property_id) {
    $data = array();
    $token = $this->authPlumGuideAPI($arr_property);

    $headers = [
      'Accept' => 'application/json',
      'Authorization' => $token
    ];
    //$property_id = '1143578';
    $endpoint = $arr_property['endpoint_getlisting']. $property_id;

    try {
      $result = \Drupal::httpClient()->get($endpoint, [
        'headers' => $headers,
      ]);

      if ($result->getStatusCode() == 200) {
        $data = json_decode($result->getBody());
      }
      else {
        \Drupal::logger('sr')->error('authPlumGuideAPI : Token did not get 200 response');
      }
    } catch (\GuzzleHttp\Exception\ConnectException $e) {
      // This is will catch all connection timeouts
      // Handle accordinly
    } catch (\GuzzleHttp\Exception\ClientException $e) {
      // This will catch all 400 level errors.
      \Drupal::logger('sr')->error('authPlumGuideAPI : Caught exception: '. $e->getMessage());
    }

    return $data;


  }

  public function authPlumGuideAPI($arr_property) {
    // Get the key value collection
    $kv_store = \Drupal::service('keyvalue.expirable')->get('sr_plumguide');

    // Get the value or null
    $token = $kv_store->get('token', null);

    if (isset($token) && $token != null) {
      return $token;
    }

    $headers = [
      'accept' => 'application/json',
      'Content-Type' => 'application/json',
    ];
    $body = '{
      "clientId": "'.$arr_property['clientId'].'",
      "clientSecret": "'.$arr_property['clientSecret'].'"
    }';
    $endpoint = $arr_property['endpoint_authenticate'];

    try {
      $result = \Drupal::httpClient()->post($endpoint, [
        'body' => $body,
        'headers' => $headers,
      ]);

      if ($result->getStatusCode() == 200) {
        $data = json_decode($result->getBody());
        $token = $data->token;
        $expiresIn = $data->expiresIn;
        // If no value, set the value
        if ($token != '') {
          $kv_store->setWithExpire('token', $token, $expiresIn);
        } else {
          \Drupal::logger('sr_mapping')->error('authPlumGuideAPI : Token empty');
        }
      }
      else {
        \Drupal::logger('sr_mapping')->error('authPlumGuideAPI : Token to get 200 response');
      }
    } catch (Exception $e) {
      \Drupal::logger('sr_mapping')->error('authPlumGuideAPI : Caught exception: ',  $e->getMessage());
    }
    return $token;
  }


  public function getRHPrice($arr_param) {
    $url = 'https://api.worldota.net/api/b2b/v3/search/serp/hotels/';
    $username = "7556";
    $password = "331c5926-5964-423a-aba2-38288ebb74a5";
    $headers = [
      'Content-Type' => 'application/json',
      'Authorization' => 'Basic ' . base64_encode($username.":".$password),
    ];
    $arr_hid = [$arr_param['hid']];
    $arr_hid = array_map('intval', $arr_hid);

    $body = json_encode([
      'checkin' => $arr_param['checkin'],
      'checkout' => $arr_param['checkout'],
      'language' => 'en',
      'guests' => [
        ['adults' => 1, 'children' => []],
      ],
      'hids' => $arr_hid,
      'currency' => 'EUR',
    ]);

    try {
      $response = \Drupal::httpClient()->post($url, [
        'headers' => $headers,
        'body' => $body,
        'verify' => false, // Disable SSL verification.
      ]);

      // Decode and return the response.
      return json_decode($response->getBody()->getContents(), TRUE);
    }
    catch (RequestException $e) {
      // Log the error and rethrow the exception.
      \Drupal::logger('sr')->error('API request failed: @message', ['@message' => $e->getMessage()]);
      throw new \Exception('Failed to fetch data from the external API.');
    }
  }
}
