<?php

namespace Drupal\sr\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Symfony\Component\HttpFoundation\Response;

class RategainBookingsController extends ControllerBase {

  /**
   * Admin dashboard listing every RateGain-sourced booking with its guest
   * details plus the RateGain commit/reservation data stashed on
   * field_extra (see BookingForm::submitForm() and
   * SRService::confirmRategainBooking()).
   */
  public function rategainBookingsDashboard() {
    $filters = $this->currentFilters();
    $bookings = $this->buildQuery($filters)
      ->extend(PagerSelectExtender::class)
      ->limit(50)
      ->execute()
      ->fetchAll();

    foreach ($bookings as $booking) {
      $this->attachRategainData($booking);
    }

    return [
      '#theme'    => 'sr_rategain_bookings_dashboard',
      '#bookings' => $bookings,
      '#filters'  => $filters,
      '#pager'    => ['#type' => 'pager'],
      '#attached' => ['library' => ['sr/sr_lib']],
    ];
  }

  /**
   * Per-booking detail view — the full RateGain API trail for one order:
   * the precheck call, the commit request/response, and (if the booking
   * was cancelled) the cancellation request/response. All of this already
   * lives on field_extra (see BookingForm::submitForm(),
   * SRService::confirmRategainBooking(), sr_paytabs_cron()) but the
   * dashboard table only ever surfaced a few summary fields from it.
   */
  public function bookingDetail($booking_id) {
    $booking = \Drupal::entityTypeManager()->getStorage('booking')->load($booking_id);
    if (!$booking) {
      throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
    }

    $property_node = \Drupal\node\Entity\Node::load($booking->get('field_property_id')->getString());
    $extra = $booking->get('field_extra')->value ? json_decode($booking->get('field_extra')->value, TRUE) : [];

    return [
      '#theme'    => 'sr_rategain_booking_detail',
      '#booking'  => [
        'id'             => $booking->id(),
        'status'         => $booking->get('field_status')->getString(),
        'guest_name'     => $booking->get('field_name')->getString(),
        'guest_email'    => $booking->get('field_email')->getString(),
        'guest_phone'    => $booking->get('field_phone_number')->getString(),
        'property_title' => $property_node ? $property_node->getTitle() : '',
        'from_date'      => $booking->get('field_from_date')->getString(),
        'to_date'        => $booking->get('field_to_date')->getString(),
        'price'          => $booking->get('field_price')->getString(),
        'created'        => $booking->get('created')->value ?? null,
      ],
      '#precheck'          => $extra['rategain_precheck'] ?? null,
      '#commit_request'    => $extra['rategain_commit_request'] ?? null,
      '#commit_response'   => $extra['rategain_commit'] ?? null,
      '#demand_booking_id' => $extra['rategain_demand_booking_id'] ?? null,
      '#cancel'            => $extra['rategain_cancel'] ?? null,
      '#attached'          => ['library' => ['sr/sr_lib', 'core/drupal.dialog.ajax']],
    ];
  }

  /**
   * Exports the same (filtered, unpaginated) listing as CSV.
   */
  public function exportCsv() {
    $filters = $this->currentFilters();
    $bookings = $this->buildQuery($filters)
      ->execute()
      ->fetchAll();

    $header = [
      'Booking ID', 'Booked On', 'Guest Name', 'Guest Email', 'Guest Phone', 'Property',
      'From Date', 'To Date', 'Price', 'Booking Status', 'Cancelled By',
      'RateGain Confirmation No.', 'Reservation ID', 'RateGain Status',
    ];

    $csv = fopen('php://temp', 'r+');
    fputcsv($csv, $header);
    foreach ($bookings as $booking) {
      $this->attachRategainData($booking);
      fputcsv($csv, [
        $booking->id,
        $booking->created ? date('Y-m-d H:i:s', (int) $booking->created) : '',
        $booking->guest_name,
        $booking->guest_email,
        $booking->guest_phone,
        $booking->property_title,
        $booking->from_date,
        $booking->to_date,
        $booking->price,
        $booking->status,
        $booking->rg_cancelled_by,
        $booking->rg_confirmation_no,
        $booking->rg_reservation_id,
        $booking->rg_status,
      ]);
    }
    rewind($csv);
    $csv_data = stream_get_contents($csv);
    fclose($csv);

    $response = new Response($csv_data);
    $response->headers->set('Content-Type', 'text/csv');
    $response->headers->set('Content-Disposition', 'attachment; filename="RateGain_bookings_' . date('Y-m-d_H-i-s') . '.csv"');
    return $response;
  }

  /**
   * Filter values shared by the dashboard and its CSV export.
   */
  private function currentFilters(): array {
    $request = \Drupal::request();
    return [
      'status' => $request->query->get('status', ''),
      'from'   => $request->query->get('from', ''),
      'to'     => $request->query->get('to', ''),
    ];
  }

  /**
   * Booking-listing query, filtered but not yet paginated/ordered.
   */
  private function buildQuery(array $filters) {
    $query = \Drupal::database()->select('booking', 'b');
    $query->fields('b', ['id', 'created']);
    $query->leftJoin('booking__field_name',         'fn', 'fn.entity_id = b.id AND fn.deleted = 0');
    $query->leftJoin('booking__field_email',        'fe', 'fe.entity_id = b.id AND fe.deleted = 0');
    $query->leftJoin('booking__field_phone_number', 'fph','fph.entity_id = b.id AND fph.deleted = 0');
    $query->leftJoin('booking__field_property_id',  'fp', 'fp.entity_id = b.id AND fp.deleted = 0');
    $query->leftJoin('booking__field_from_date',    'ffd','ffd.entity_id = b.id AND ffd.deleted = 0');
    $query->leftJoin('booking__field_to_date',      'ftd','ftd.entity_id = b.id AND ftd.deleted = 0');
    $query->leftJoin('booking__field_status',       'fs', 'fs.entity_id = b.id AND fs.deleted = 0');
    $query->leftJoin('booking__field_price',        'fpr','fpr.entity_id = b.id AND fpr.deleted = 0');
    $query->leftJoin('booking__field_extra',        'fex','fex.entity_id = b.id AND fex.deleted = 0');
    $query->innerJoin('node__field_property_source','ps', 'ps.entity_id = fp.field_property_id_target_id AND ps.deleted = 0 AND ps.field_property_source_value = :src', [':src' => 'rategain']);
    $query->leftJoin('node_field_data',             'n',  'n.nid = fp.field_property_id_target_id');

    $query->addField('fn',  'field_name_value',          'guest_name');
    $query->addField('fe',  'field_email_value',         'guest_email');
    $query->addField('fph', 'field_phone_number_value',  'guest_phone');
    $query->addField('n',   'title',                     'property_title');
    $query->addField('ffd', 'field_from_date_value',     'from_date');
    $query->addField('ftd', 'field_to_date_value',       'to_date');
    $query->addField('fs',  'field_status_value',        'status');
    $query->addField('fpr', 'field_price_value',         'price');
    $query->addField('fex', 'field_extra_value',         'extra');

    if (!empty($filters['status'])) {
      $query->condition('fs.field_status_value', $filters['status']);
    }
    if (!empty($filters['from'])) {
      $query->condition('b.created', strtotime($filters['from']), '>=');
    }
    if (!empty($filters['to'])) {
      $query->condition('b.created', strtotime($filters['to'] . ' 23:59:59'), '<=');
    }

    $query->orderBy('b.id', 'DESC');
    return $query;
  }

  /**
   * Decodes field_extra and attaches the RateGain commit fields the
   * dashboard/export both display.
   */
  private function attachRategainData($booking): void {
    $extra = $booking->extra ? json_decode($booking->extra, TRUE) : [];
    $commit = $extra['rategain_commit'] ?? [];
    $booking->rg_demand_booking_id = $extra['rategain_demand_booking_id'] ?? ($extra['rategain_commit_request']['demand_booking_id'] ?? '');
    $booking->rg_confirmation_no   = $commit['confirmationNumber'] ?? '';
    $booking->rg_reservation_id    = $commit['reservationId'] ?? '';
    $booking->rg_status            = $commit['status'] ?? '';
    $booking->rg_cancelled_by      = static::cancelledByLabel($extra['rategain_cancel'] ?? [], $booking->guest_name ?? '');
  }

  /**
   * Maps SRService::cancelRategainBooking()'s free-text $triggered_by
   * ('customer', 'manual_admin', 'cron_auto_cancel' — see BookingCancelForm
   * and sr_paytabs_cron()) to what the dashboard's "Cancelled By" column
   * shows, with a name alongside where one's available: the booking's own
   * guest name for 'customer', or the admin's name BookingCancelForm stored
   * as 'triggered_by_name' for 'manual_admin'.
   */
  private static function cancelledByLabel(array $cancel, string $guest_name): string {
    $triggered_by = $cancel['triggered_by'] ?? '';
    return match ($triggered_by) {
      'customer'         => 'Guest' . ($guest_name !== '' ? " ({$guest_name})" : ''),
      'manual_admin'     => 'Admin' . (!empty($cancel['triggered_by_name']) ? " ({$cancel['triggered_by_name']})" : ''),
      'cron_auto_cancel' => 'System (unpaid, auto-cancelled)',
      default            => '',
    };
  }

}
