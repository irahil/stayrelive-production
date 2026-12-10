<?php

namespace Drupal\sr\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Corporate housing long-stay questionnaire: public page, save endpoint,
 * email notifications and admin listing.
 *
 * Each submission is saved in the sr_long_stay_enquiry table, then two emails
 * go out: the full answers to the team (TEAM_EMAIL) and a confirmation to the
 * enquirer. Each email's result is stored on the row so the admin list can
 * show which ones failed.
 */
class QuestionnaireController extends ControllerBase {

  const TABLE = 'sr_long_stay_enquiry';
  const TEAM_EMAIL = 'book@stayrelive.com';
  const FLOOD_EVENT = 'sr.long_stay_enquiry';
  const FLOOD_LIMIT = 10;

  /**
   * Answer keys in form order, with the question each one belongs to.
   */
  const FIELDS = [
    'company_name' => 'Company Name',
    'enquirer_name' => 'Name of Enquirer',
    'enquirer_email' => 'Email',
    'enquirer_phone' => 'Phone',
    'preferred_location_address' => 'Location',
    'area_city_country' => 'Area, City & Country',
    'area_city_google_maps_url' => 'Google Maps Link',
    'max_distance' => 'Maximum Acceptable Distance (km)',
    'move_in_date' => 'Move In Date',
    'duration' => 'Duration of the Stay',
    'num_guests' => 'Number of Pax (Guests)',
    'accommodation_type' => 'Type of Accommodation Preferred',
    'occupancy_type' => 'Occupancy Type',
    'property_type' => 'Preferred Property Type',
    'specific_property_preferences' => 'Specific Property Preferences',
    'apartment_config' => 'Apartment Configuration',
    'budget_currency' => 'Budget Currency',
    'budget_currency_other' => 'Other Currency',
    'budget_monthly' => 'Budget Per Month',
    'budget_notes' => 'Other Budget Notes',
    'food_preference' => 'Catering Needs',
    'decision_timeline' => 'Confirmation Window',
    'additional_request' => 'Special Requests',
  ];

  /**
   * Questions from the first version of the form. Enquiries saved before
   * 14 November 2026 still show these answers.
   */
  const LEGACY_FIELDS = [
    'area_city' => 'Area & City',
    'office_location' => 'Office Location',
    'budget' => 'Budget Per Night in INR',
  ];

  const REQUIRED = [
    'company_name', 'enquirer_name', 'enquirer_email', 'enquirer_phone',
    'preferred_location_address', 'area_city_country', 'max_distance',
    'move_in_date', 'duration', 'accommodation_type', 'property_type',
    'apartment_config', 'budget_currency', 'budget_monthly',
    'decision_timeline',
  ];

  const CURRENCIES = ['INR', 'USD', 'AED', 'SAR', 'GBP', 'EUR', 'AUD', 'CAD', 'SGD', 'JPY', 'Others'];

  const LONG_TEXT = ['specific_property_preferences', 'budget_notes', 'additional_request'];

  /**
   * Answers repeated back to the enquirer in their confirmation email.
   */
  const CUSTOMER_SUMMARY = [
    'company_name', 'area_city_country', 'move_in_date', 'duration',
    'accommodation_type', 'apartment_config', 'budget_monthly', 'budget',
  ];

  const RECIPIENTS = ['team', 'customer'];

  public function longStay() {
    return [
      '#theme' => 'sr_long_stay_questionnaire',
      '#save_url' => Url::fromRoute('sr.long_stay_questionnaire.submit')->toString(),
      '#attached' => ['library' => ['sr/sr_long_stay_questionnaire']],
    ];
  }

  /**
   * Saves one submission and sends both emails. Called by
   * sr_long_stay_questionnaire.js.
   */
  public function submit(Request $request) {
    $flood = \Drupal::flood();
    if (!$flood->isAllowed(self::FLOOD_EVENT, self::FLOOD_LIMIT, 3600)) {
      return new JsonResponse(['ok' => FALSE, 'error' => 'Too many submissions. Please try again later.'], 429);
    }

    $answers = [];
    foreach (array_keys(self::FIELDS) as $key) {
      $value = trim((string) $request->request->get($key, ''));
      $limit = in_array($key, self::LONG_TEXT, TRUE) ? 5000 : ($key === 'area_city_google_maps_url' ? 2000 : 500);
      $answers[$key] = mb_substr($value, 0, $limit);
    }
    if ($answers['budget_currency'] !== 'Others') {
      $answers['budget_currency_other'] = '';
    }

    $required = self::REQUIRED;
    if ($answers['budget_currency'] === 'Others') {
      $required[] = 'budget_currency_other';
    }
    $missing = array_filter($required, fn($key) => $answers[$key] === '');
    $url = $answers['area_city_google_maps_url'];
    if ($missing
      || !filter_var($answers['enquirer_email'], FILTER_VALIDATE_EMAIL)
      || !in_array($answers['budget_currency'], self::CURRENCIES, TRUE)
      || !is_numeric($answers['max_distance']) || $answers['max_distance'] < 0 || $answers['max_distance'] > 1000
      || ($url !== '' && !preg_match('#^https?://#i', $url))
      || ($url !== '' && !filter_var($url, FILTER_VALIDATE_URL))) {
      return new JsonResponse(['ok' => FALSE, 'error' => 'Required answers are missing or invalid.'], 400);
    }

    $flood->register(self::FLOOD_EVENT, 3600);
    $id = \Drupal::database()->insert(self::TABLE)->fields([
      'created' => \Drupal::time()->getRequestTime(),
      'company_name' => mb_substr($answers['company_name'], 0, 255),
      'enquirer_name' => mb_substr($answers['enquirer_name'], 0, 255),
      'email' => mb_substr($answers['enquirer_email'], 0, 255),
      'phone' => mb_substr($answers['enquirer_phone'], 0, 32),
      'area_city' => mb_substr($answers['area_city_country'], 0, 255),
      'move_in_date' => mb_substr($answers['move_in_date'], 0, 10),
      'answers' => json_encode($answers, JSON_UNESCAPED_UNICODE),
      'ip' => (string) $request->getClientIp(),
    ])->execute();

    $this->getLogger('sr')->notice('Long-stay enquiry @id saved from @company.', [
      '@id' => $id,
      '@company' => $answers['company_name'],
    ]);

    // The enquiry is already saved; a failed email shows on the admin list
    // and never fails the guest's submission.
    $row = $this->loadRow($id);
    foreach (self::RECIPIENTS as $recipient) {
      $this->sendEmail($row, $recipient);
    }

    return new JsonResponse(['ok' => TRUE, 'id' => (int) $id]);
  }

  /**
   * Admin list of submissions, newest first, with each email's status.
   */
  public function adminList() {
    $db = \Drupal::database();
    $rows = $db->select(self::TABLE, 'e')
      ->fields('e')
      ->orderBy('created', 'DESC')
      ->extend(PagerSelectExtender::class)
      ->limit(50)
      ->execute()
      ->fetchAll();

    $table_rows = [];
    foreach ($rows as $row) {
      $answers = json_decode($row->answers ?? '', TRUE) ?: [];
      $table_rows[] = [
        $row->id,
        $this->formatTime($row->created, 'd M Y H:i'),
        $row->company_name,
        $row->enquirer_name,
        $row->email,
        $row->phone,
        $row->area_city,
        $this->formatDate($row->move_in_date),
        $answers['duration'] ?? '',
        $this->budgetText($answers),
        ['data' => $this->statusBadge($row->team_mail_status)],
        ['data' => $this->statusBadge($row->customer_mail_status)],
        [
          'data' => [
            '#type' => 'link',
            '#title' => $this->t('View'),
            '#url' => Url::fromRoute('sr.long_stay_enquiries.detail', ['enquiry_id' => $row->id]),
          ],
        ],
      ];
    }

    $total = (int) $db->query('SELECT COUNT(*) FROM {' . self::TABLE . '}')->fetchField();
    $counts = [];
    foreach (self::RECIPIENTS as $recipient) {
      $counts[$recipient] = $db->query('SELECT ' . $recipient . '_mail_status AS s, COUNT(*) AS c FROM {' . self::TABLE . '} GROUP BY ' . $recipient . '_mail_status')->fetchAllKeyed();
    }

    return [
      'summary' => [
        '#type' => 'table',
        '#caption' => $this->t('Email reconciliation'),
        '#header' => ['Email', 'Enquiries', 'Sent', 'Failed', 'Not sent yet'],
        '#rows' => [
          ['Team notification (' . self::TEAM_EMAIL . ')', $total, $counts['team']['sent'] ?? 0, $counts['team']['failed'] ?? 0, $counts['team']['pending'] ?? 0],
          ['Enquirer confirmation', $total, $counts['customer']['sent'] ?? 0, $counts['customer']['failed'] ?? 0, $counts['customer']['pending'] ?? 0],
        ],
      ],
      'export' => [
        '#type' => 'link',
        '#title' => $this->t('Export CSV'),
        '#url' => Url::fromRoute('sr.long_stay_enquiries.export'),
        '#attributes' => ['class' => ['button']],
      ],
      'table' => [
        '#type' => 'table',
        '#header' => ['ID', 'Submitted', 'Company', 'Enquirer', 'Email', 'Phone', 'Area, City & Country', 'Move In', 'Duration', 'Budget', 'Team email', 'Enquirer email', ''],
        '#rows' => $table_rows,
        '#empty' => $this->t('No long-stay enquiries yet.'),
      ],
      'pager' => ['#type' => 'pager'],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Admin view of every answer in one submission, with email status.
   */
  public function adminDetail($enquiry_id) {
    $row = $this->loadRow($enquiry_id);
    if (!$row) {
      throw new NotFoundHttpException();
    }

    $answers = json_decode($row->answers ?? '', TRUE) ?: [];
    $table_rows = [
      ['Submitted', $this->formatTime($row->created, 'd M Y H:i')],
    ];
    foreach ($this->answerRows($answers) as $answer) {
      $table_rows[] = [$answer['label'], $answer['value']];
    }
    $table_rows[] = ['IP address', $row->ip];

    $email_rows = [];
    foreach (self::RECIPIENTS as $recipient) {
      $status = $row->{$recipient . '_mail_status'};
      $sent = (int) $row->{$recipient . '_mail_sent'};
      $email_rows[] = [
        $recipient === 'team' ? 'Team notification (' . self::TEAM_EMAIL . ')' : 'Enquirer confirmation (' . $row->email . ')',
        ['data' => $this->statusBadge($status)],
        $sent ? $this->formatTime($sent, 'd M Y H:i') : '',
      ];
    }

    return [
      'back' => [
        '#type' => 'link',
        '#title' => $this->t('Back to all enquiries'),
        '#url' => Url::fromRoute('sr.long_stay_enquiries'),
      ],
      'emails' => [
        '#type' => 'table',
        '#caption' => $this->t('Emails'),
        '#header' => ['Email', 'Status', 'Last attempt'],
        '#rows' => $email_rows,
      ],
      'table' => [
        '#type' => 'table',
        '#caption' => $this->t('Answers'),
        '#header' => ['Question', 'Answer'],
        '#rows' => $table_rows,
      ],
      '#title' => $this->t('Long-stay enquiry #@id: @company', ['@id' => $row->id, '@company' => $row->company_name]),
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Exports every submission as CSV, one column per question.
   */
  public function adminExport() {
    $rows = \Drupal::database()->select(self::TABLE, 'e')
      ->fields('e')
      ->orderBy('created', 'DESC')
      ->execute()
      ->fetchAll();

    $handle = fopen('php://temp', 'r+');
    $columns = self::FIELDS + self::LEGACY_FIELDS;
    fputcsv($handle, array_merge(['ID', 'Submitted'], array_values($columns), ['Team email', 'Enquirer email']));
    foreach ($rows as $row) {
      $answers = json_decode($row->answers ?? '', TRUE) ?: [];
      $line = [$row->id, $this->formatTime($row->created, 'Y-m-d H:i')];
      foreach (array_keys($columns) as $key) {
        $line[] = $answers[$key] ?? '';
      }
      $line[] = $row->team_mail_status;
      $line[] = $row->customer_mail_status;
      fputcsv($handle, $line);
    }
    rewind($handle);
    $csv = stream_get_contents($handle);
    fclose($handle);

    $response = new Response($csv);
    $response->headers->set('Content-Type', 'text/csv; charset=utf-8');
    $response->headers->set('Content-Disposition', 'attachment; filename="long-stay-enquiries-' . date('Y-m-d') . '.csv"');
    return $response;
  }

  /**
   * Sends the team or enquirer email for one enquiry and records the result.
   */
  private function sendEmail(object $row, string $recipient): bool {
    $answers = json_decode($row->answers ?? '', TRUE) ?: [];
    $vars = [
      'enquiry_id' => $row->id,
      'enquirer_name' => $row->enquirer_name,
      'submitted' => $this->formatTime($row->created, 'd M Y H:i'),
    ];

    if ($recipient === 'team') {
      $to = self::TEAM_EMAIL;
      $subject = 'New Long Stay Enquiry #' . $row->id . ' - ' . $row->company_name;
      $template = 'sr-email-long-stay-team';
      $vars['rows'] = $this->answerRows($answers);
      $vars['admin_url'] = Url::fromRoute('sr.long_stay_enquiries.detail', ['enquiry_id' => $row->id], ['absolute' => TRUE])->toString();
      $reply_to = $row->email;
    }
    else {
      $to = $row->email;
      $subject = 'Your Long Stay Requirement Has Been Received (#' . $row->id . ')';
      $template = 'sr-email-long-stay-customer';
      $vars['summary'] = array_values(array_filter(
        $this->answerRows($answers),
        fn($answer) => in_array($answer['key'], self::CUSTOMER_SUMMARY, TRUE)
      ));
      $reply_to = self::TEAM_EMAIL;
    }

    $ok = FALSE;
    try {
      $body = \Drupal::service('twig')->render('@sr/emails/' . $template . '.html.twig', $vars);
      $result = \Drupal::service('plugin.manager.mail')->mail('sr', 'long_stay_enquiry', $to, 'en', [
        'subject' => $subject,
        'message' => $body,
        'reply_to' => $reply_to,
      ], NULL, TRUE);
      $ok = !empty($result['result']);
    }
    catch (\Throwable $e) {
      $this->getLogger('sr')->error('Long-stay enquiry @id: @recipient email failed: @msg', [
        '@id' => $row->id,
        '@recipient' => $recipient,
        '@msg' => $e->getMessage(),
      ]);
    }

    \Drupal::database()->update(self::TABLE)
      ->fields([
        $recipient . '_mail_status' => $ok ? 'sent' : 'failed',
        $recipient . '_mail_sent' => \Drupal::time()->getCurrentTime(),
      ])
      ->condition('id', $row->id)
      ->execute();

    return $ok;
  }

  private function loadRow($id) {
    return \Drupal::database()->select(self::TABLE, 'e')
      ->fields('e')
      ->condition('id', $id)
      ->execute()
      ->fetchObject();
  }

  /**
   * Every question with its answer, in form order. The currency is shown
   * with the monthly budget, and first-version questions only when answered.
   */
  private function answerRows(array $answers): array {
    $rows = [];
    foreach (self::FIELDS + self::LEGACY_FIELDS as $key => $label) {
      if (in_array($key, ['budget_currency', 'budget_currency_other'], TRUE)) {
        continue;
      }
      $value = $answers[$key] ?? '';
      if (isset(self::LEGACY_FIELDS[$key]) && $value === '') {
        continue;
      }
      if ($key === 'move_in_date') {
        $value = $this->formatDate($value);
      }
      if ($key === 'budget_monthly' && $value !== '') {
        $value = $this->budgetText($answers);
      }
      $rows[] = ['key' => $key, 'label' => $label, 'value' => $value !== '' ? $value : 'Not provided'];
    }
    return $rows;
  }

  /**
   * Monthly budget with its currency, e.g. "USD 2000 to 2500", or the
   * nightly range chosen on the first version of the form.
   */
  private function budgetText(array $answers): string {
    $monthly = $answers['budget_monthly'] ?? '';
    if ($monthly === '') {
      return $answers['budget'] ?? '';
    }
    $currency = ($answers['budget_currency'] ?? '') === 'Others' ? ($answers['budget_currency_other'] ?? '') : ($answers['budget_currency'] ?? '');
    return trim($currency . ' ' . $monthly);
  }

  private function statusBadge(string $status): array {
    $labels = ['sent' => 'Sent', 'failed' => 'Failed', 'pending' => 'Not sent yet'];
    $colors = ['sent' => '#0a7d3b', 'failed' => '#d6293e', 'pending' => '#85878a'];
    return [
      '#markup' => '<strong style="color:' . ($colors[$status] ?? '#85878a') . '">' . ($labels[$status] ?? $status) . '</strong>',
    ];
  }

  private function formatTime(int $timestamp, string $format): string {
    return \Drupal::service('date.formatter')->format($timestamp, 'custom', $format);
  }

  private function formatDate(string $ymd): string {
    $ts = $ymd !== '' ? strtotime($ymd) : FALSE;
    return $ts ? date('d M Y', $ts) : $ymd;
  }

}
