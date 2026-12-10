<?php
namespace Drupal\sr\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\node\Entity\Node;

/**
 * Customer/admin "Cancel Booking" action for a RateGain booking — releases
 * the reservation with RateGain (via SRService::cancelRategainBooking(),
 * the same method sr_paytabs_cron()'s auto-cancel uses) and marks the
 * local booking cancelled.
 */
class BookingCancelForm extends ConfirmFormBase {

  protected $booking;

  public function getFormId() {
    return 'sr_booking_cancel_form';
  }

  /**
   * Route access callback (see sr.routing.yml) — only the booking's owner
   * or an administrator may cancel it; anyone else (including a logged-in
   * user who just happens to know the booking ID) is denied.
   */
  public static function access(AccountInterface $account, $booking_id) {
    $booking = \Drupal::entityTypeManager()->getStorage('booking')->load($booking_id);
    if (!$booking) {
      return AccessResult::forbidden();
    }
    $is_owner = (int) $booking->getOwnerId() === (int) $account->id();
    return AccessResult::allowedIf($is_owner || $account->hasRole('administrator'))
      ->addCacheableDependency($booking);
  }

  public function buildForm(array $form, FormStateInterface $form_state, $booking_id = NULL) {
    $this->booking = \Drupal::entityTypeManager()->getStorage('booking')->load($booking_id);
    if (!$this->booking) {
      throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
    }

    $status = $this->booking->get('field_status')->getString();
    if (in_array($status, ['canceled_booking', 'refunded'], TRUE)) {
      $this->messenger()->addWarning($this->t('This booking is already cancelled.'));
      return new \Symfony\Component\HttpFoundation\RedirectResponse($this->cancelUrl()->toString());
    }

    $form = parent::buildForm($form, $form_state);
    $form['#attributes']['class'][] = 'sr-cancel-form';
    $form['#attached']['library'][] = 'sr/sr_customer_bookings';
    unset($form['description']);

    $extra = $this->booking->get('field_extra')->value ? json_decode($this->booking->get('field_extra')->value, TRUE) : [];
    $commit = $extra['rategain_commit'] ?? [];

    $property = Node::load((int) $this->booking->get('field_property_id')->getString());
    $image_url = '';
    $location = '';
    if ($property) {
      $arr_image = @unserialize($property->get('field_media')->getString(), ['allowed_classes' => FALSE]);
      $image_url = $arr_image[0]['url'] ?? '';
      $country = $property->get('field_location_country_code')->entity;
      $location = implode(', ', array_filter([
        trim($property->get('field_location_town')->value ?? ''),
        $country ? $country->label() : '',
      ]));
    }

    $from_ts = strtotime((string) $this->booking->get('field_from_date')->value);
    $to_ts = strtotime((string) $this->booking->get('field_to_date')->value);
    $adults = (int) $this->booking->get('field_adults')->value;
    $kids = (int) $this->booking->get('field_kids')->value;
    $guests = (string) $this->formatPlural($adults, '1 adult', '@count adults');
    if ($kids > 0) {
      $guests .= ', ' . $this->formatPlural($kids, '1 child', '@count children');
    }

    $currency = '';
    $currency_tid = $this->booking->get('field_currency_code')->getString();
    if ($currency_tid && ($term = \Drupal\taxonomy\Entity\Term::load($currency_tid))) {
      $currency = $term->label();
    }
    $price = trim($currency . ' ' . \Drupal\common_utilities\Utilities\commonUtil::formatCurrency($this->booking->get('field_price')->getString()));

    // What cancelling costs right now, from the cancellation tiers saved
    // when the reservation was committed. A booking that was never
    // committed (an unpaid pay-now booking) costs nothing to cancel.
    $policy_text = '';
    $policies = $commit['hotel']['rooms'][0]['rates'][0]['cancellationPolicies'] ?? [];
    if (!empty($policies)) {
      $policy_text = \Drupal\sr\Rategain::formatSingleRoomCancellation($policies, (float) ($commit['totalNet'] ?? 0), $commit['currency'] ?? 'USD');
    }
    elseif (empty($commit)) {
      $policy_text = (string) $this->t('This booking has not been paid, so there is no cancellation charge.');
    }

    $form['summary'] = [
      '#theme' => 'sr_booking_cancel_summary',
      '#booking_id' => BookingSearchForm::displayId((int) $this->booking->id(), $property),
      '#property_title' => $property ? $property->label() : '',
      '#image_url' => $image_url,
      '#location' => $location,
      '#check_in' => $from_ts ? date('D, j M Y', $from_ts) : '',
      '#check_out' => $to_ts ? date('D, j M Y', $to_ts) : '',
      '#nights' => ($from_ts && $to_ts) ? max(1, (int) round(($to_ts - $from_ts) / 86400)) : 0,
      '#guests' => $guests,
      '#price' => $price,
      '#policy' => $policy_text,
      '#is_free' => empty($commit) || $policy_text === '' || str_starts_with($policy_text, 'Free'),
      '#weight' => -20,
    ];

    $form['reason'] = [
      '#type' => 'select',
      '#title' => $this->t('Why are you cancelling? (optional)'),
      '#options' => $this->reasons(),
      '#empty_option' => $this->t('Select a reason'),
      '#weight' => -10,
    ];

    $form['notice'] = [
      '#markup' => '<p class="sr-cancel-form__notice">' . $this->t('Cancelling cannot be undone. We will email a cancellation confirmation to @email.', [
        '@email' => $this->booking->get('field_email')->value,
      ]) . '</p>',
      '#weight' => -5,
    ];

    $form['actions']['submit']['#attributes']['class'][] = 'sr-btn';
    $form['actions']['submit']['#attributes']['class'][] = 'sr-btn--danger-solid';
    $form['actions']['cancel']['#attributes']['class'][] = 'sr-btn';
    $form['actions']['cancel']['#attributes']['class'][] = 'sr-btn--ghost';
    // Closes the popup instead of following the link when the form is shown
    // in Drupal's dialog (admin RateGain booking page).
    $form['actions']['cancel']['#attributes']['class'][] = 'dialog-cancel';

    return $form;
  }

  protected function reasons(): array {
    return [
      'change_of_plans' => $this->t('My travel plans changed'),
      'found_better' => $this->t('I found a better option'),
      'wrong_details' => $this->t('I booked the wrong dates or details'),
      'personal' => $this->t('Personal reasons'),
      'other' => $this->t('Other'),
    ];
  }

  public function getQuestion() {
    return $this->t('Cancel your booking');
  }

  public function getDescription() {
    return '';
  }

  public function getConfirmText() {
    return $this->t('Cancel booking');
  }

  public function getCancelText() {
    return $this->t('Keep my booking');
  }

  public function getCancelUrl() {
    return $this->cancelUrl();
  }

  protected function cancelUrl(): Url {
    $current_user = \Drupal::currentUser();
    $is_admin = $current_user->hasRole('administrator');
    return $is_admin
      ? Url::fromRoute('sr.rategain_bookings.detail', ['booking_id' => $this->booking->id()])
      : Url::fromRoute('sr.booking.search');
  }

  public function submitForm(array &$form, FormStateInterface $form_state) {
    $current_user = \Drupal::currentUser();
    $is_owner = (int) $this->booking->getOwnerId() === (int) $current_user->id();
    $triggered_by = $is_owner ? 'customer' : 'manual_admin';

    // Only looked up for the admin-on-someone-else's-booking case — the
    // dashboard's "Cancelled By" column reads the booking's own guest name
    // for the 'customer' case instead, so nothing needs storing here for it.
    $actor_name = '';
    if (!$is_owner) {
      $admin_account = \Drupal\user\Entity\User::load($current_user->id());
      $actor_name = ($admin_account && $admin_account->get('field_first_name')->value)
        ? trim($admin_account->get('field_first_name')->value . ' ' . $admin_account->get('field_last_name')->value)
        : $current_user->getDisplayName();
    }

    $result = \Drupal::service('sr.services')->cancelRategainBooking($this->booking, $triggered_by, FALSE, $actor_name);

    $display_id = BookingSearchForm::displayId((int) $this->booking->id(), Node::load((int) $this->booking->get('field_property_id')->getString()));

    if (!empty($result['success'])) {
      $reason = $form_state->getValue('reason');
      if ($reason) {
        $booking = \Drupal::entityTypeManager()->getStorage('booking')->load($this->booking->id());
        $extra = json_decode($booking->get('field_extra')->value ?: '[]', TRUE);
        $extra['cancel_reason'] = $reason;
        $booking->set('field_extra', json_encode($extra));
        $booking->save();
      }
      $this->messenger()->addStatus($this->t('Your booking @id has been cancelled. A confirmation has been sent to @email.', [
        '@id' => $display_id,
        '@email' => $this->booking->get('field_email')->value,
      ]));
    }
    elseif ($current_user->hasRole('administrator')) {
      $this->messenger()->addError($this->t('Booking @id could not be cancelled: @err', [
        '@id'  => $display_id,
        '@err' => $result['error'] ?? 'unknown error',
      ]));
    }
    else {
      $this->messenger()->addError($this->t('We could not cancel booking @id. Please contact our support team and quote this booking number.', [
        '@id' => $display_id,
      ]));
    }

    $form_state->setRedirectUrl($this->cancelUrl());
  }

}
