<?php
namespace Drupal\sr\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Component\Utility\Unicode;
use Drupal\node\Entity\Node;
use Drupal\common_utilities\Utilities\commonUtil;
use Drupal\sr\Rategain;
use Drupal\views\Views;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\Response;
use Drupal\sr_mapping\Processing\Importer;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\JsonResponse;

class SrController extends ControllerBase {
  var $arr_request_param = array(
    'town_city' => '',
    'price_min' => '', 'price_max' => '',
    'bathroom' => '', 'bedroom' => '',
    'date_range' => '',
    'adult' => '', 'kid' => '', 'child_age' => '',
    'amenities' => '', 'sort' => '',
    'property_type' => '',
  );

  public function main() {
    return array(
      '#markup' => ''
    );
  }

  public static function bookingConfirmationAccess(\Drupal\Core\Session\AccountInterface $account, $booking_id) {
    $booking = \Drupal::entityTypeManager()->getStorage('booking')->load($booking_id);
    if (!$booking) {
      return \Drupal\Core\Access\AccessResult::forbidden();
    }
    $is_owner = (int) $booking->getOwnerId() === (int) $account->id();
    return \Drupal\Core\Access\AccessResult::allowedIf($is_owner || $account->hasRole('administrator'))
      ->addCacheableDependency($booking);
  }

  public function BookingConfirmation($booking_id) {
    $booking = \Drupal::entityTypeManager()->getStorage('booking')->load($booking_id);
    if (!$booking) {
      throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
    }

    $property_node = Node::load($booking->get('field_property_id')->getString());
    $extra = $booking->get('field_extra')->value ? json_decode($booking->get('field_extra')->value, TRUE) : [];

    return [
      '#theme'   => 'sr_booking_confirmation',
      '#booking' => [
        'id'                 => $booking->id(),
        'status'             => $booking->get('field_status')->getString(),
        'guest_name'         => $booking->get('field_name')->getString(),
        'property_title'     => $property_node ? $property_node->getTitle() : '',
        'from_date'          => $booking->get('field_from_date')->getString(),
        'to_date'            => $booking->get('field_to_date')->getString(),
        'price'              => $booking->get('field_price')->getString(),
        'currency'           => ($currency_term = \Drupal\taxonomy\Entity\Term::load($booking->get('field_currency_code')->getString())) ? $currency_term->label() : '',
        'rg_confirmation_no' => $extra['rategain_commit']['confirmationNumber'] ?? '',
      ],
      '#booking_search_url' => Url::fromRoute('sr.booking.search')->toString(),
    ];
  }

  public function townCityAutocomplete() {
    $search_value = trim((string) \Drupal::request()->query->get('q', ''));
    $matches = [];

    if (mb_strlen($search_value) >= 2) {
      $tids = static::getMatchingTownCityTermIds($search_value, 15, 'all');
      if ($tids) {
        $terms = \Drupal::entityTypeManager()->getStorage('taxonomy_term')->loadMultiple($tids);
        foreach ($terms as $term) {
          $matches[] = $term->label();
        }
      }
    }

    return new JsonResponse($matches);
  }

public static function searchProperty($arg_data, $item_per_page = 5) {
  $config = \Drupal::config('sr.settings');
  foreach ($arg_data['query'] as $key_query => $val_query) {
    if ($val_query == '0' && !in_array($key_query, ['adult', 'kid'], TRUE)) {
      $arg_data['query'][$key_query] = '';
    }
  }
  $current_page = \Drupal::request()->query->getInt('page', 0);

  $price_min = (float) ($arg_data['query']['price']['min'] ?? $arg_data['query']['price[min]'] ?? 0);
  $price_max = (float) ($arg_data['query']['price']['max'] ?? $arg_data['query']['price[max]'] ?? 0);
  $selected_amenities = array_values(array_filter(array_map('intval', (array) ($arg_data['query']['amenities'] ?? []))));

  // Every source is fetched without the price and amenity filters; those are
  // applied below to the nightly price the guest sees, so the filter panel can
  // offer the price range and amenities of the whole result set.
  $base_query = $arg_data['query'];
  unset($base_query['amenities'], $base_query['price'], $base_query['price[min]'], $base_query['price[max]'], $base_query['sort_by'], $base_query['sort_order']);

  $cache_key = 'property_search_v2_' . md5(serialize($base_query));
  $cache     = \Drupal::cache('data');

  $get_cache_content    = $config->get('get_cache_content')    ?? TRUE;

  if ($get_cache_content == TRUE && $cached = $cache->get($cache_key)) {
    $all_results = $cached->data;
  }
  else {
    $drupal_results = static::getDrupalResults($base_query);

    $api_results = static::getRateGainResults($base_query);

    $selected_property_types = array_filter((array) ($base_query['property_type'] ?? []));
    if (empty($selected_property_types)) {
      $selected_property_types = Rategain::filterableAccommodationTypes();
    }

    $log_dest = $arg_data['query']['town_city'] ?? '(unknown)';
    $log_dest = is_array($log_dest) ? implode(', ', $log_dest) : $log_dest;

    $types_before_filter = [];
    foreach ($api_results as $item) {
      $t = $item['field_property_type'] ?? '(empty)';
      $types_before_filter[$t] = ($types_before_filter[$t] ?? 0) + 1;
    }
    \Drupal::logger('sr')->notice('RateGain property-type filter — destination: @dest | total before filter: @total | allowed types: @allowed | types found: @found', [
      '@dest'    => $log_dest,
      '@total'   => count($api_results),
      '@allowed' => implode(', ', $selected_property_types),
      '@found'   => json_encode($types_before_filter),
    ]);

    if (!empty($selected_property_types)) {
      $api_results = array_values(array_filter($api_results, function ($item) use ($selected_property_types) {
        return in_array($item['field_property_type'] ?? '', $selected_property_types, TRUE);
      }));
    }

    \Drupal::logger('sr')->notice('RateGain property-type filter — destination: @dest | total after filter: @total', [
      '@dest'  => $log_dest,
      '@total' => count($api_results),
    ]);
    $all_results = array_merge($drupal_results, $api_results);

    $cache->set($cache_key, $all_results, time() + 300);
  }

  // Nightly price in the guest's currency, commission included: the same
  // figure the result card shows (see PropertySearchForm::buildForm()).
  $booking_days = static::bookingDays($base_query['date_range'] ?? '');
  foreach ($all_results as &$row) {
    $row['_display_price'] = static::displayNightlyPrice($row, $booking_days);
  }
  unset($row);

  $facets = static::searchFacets($all_results);

  $all_results = array_values(array_filter($all_results, function ($row) use ($selected_amenities, $price_min, $price_max) {
    if ($selected_amenities && array_diff($selected_amenities, $row['_amenity_ids'] ?? [])) {
      return FALSE;
    }
    if ($price_min > 0 || $price_max > 0) {
      $price = $row['_display_price'];
      if ($price === NULL || ($price_min > 0 && $price < floor($price_min)) || ($price_max > 0 && $price > ceil($price_max))) {
        return FALSE;
      }
    }
    return TRUE;
  }));

  // Results with a price first, cheapest (or dearest) first; "On Request" last.
  $sort_order = strtoupper($arg_data['query']['sort_order'] ?? 'ASC');
  usort($all_results, function ($a, $b) use ($sort_order) {
    if ($a['_display_price'] === NULL || $b['_display_price'] === NULL) {
      return ($a['_display_price'] === NULL) <=> ($b['_display_price'] === NULL);
    }
    return $sort_order === 'DESC'
      ? $b['_display_price'] <=> $a['_display_price']
      : $a['_display_price'] <=> $b['_display_price'];
  });

  $total_rows    = count($all_results);
  $offset        = $current_page * $item_per_page;
  $search_result = array_slice($all_results, $offset, $item_per_page);

  foreach ($search_result as &$row) {
    if (empty($row['link']) && !empty($row['nid'])) {
      $row['link'] = Url::fromRoute('entity.node.canonical', ['node' => $row['nid']])->toString();
    }
  }
  unset($row);

  $pager = '';
  if (!empty($search_result)) {
    \Drupal::service('pager.manager')->createPager($total_rows, $item_per_page);
    $pager_render = ['#type' => 'pager', '#quantity' => 5];
    $pager = \Drupal::service('renderer')->render($pager_render);
  }

  return [
    'search_result' => $search_result,
    'search_pager'  => $pager,
    'facets'        => $facets,
  ];
}

/**
 * Nights between the two dates of a "Y-m-d to Y-m-d" range, or 0.
 */
public static function bookingDays(string $date_range): int {
  $dates = explode(' to ', $date_range);
  $from = strtotime($dates[0] ?? '');
  $to = strtotime($dates[1] ?? '');
  return ($from && $to && $to > $from) ? (int) round(($to - $from) / 86400) : 0;
}

/**
 * Nightly price of one search result in the guest's currency, commission
 * included, or NULL when the property has no price ("On Request").
 */
public static function displayNightlyPrice(array $row, int $booking_days): ?float {
  static $currency_codes = [];
  $tid = (int) ($row['field_currency_code'] ?? 0);
  $price = (float) ($row['field_price'] ?? 0);
  if ($tid <= 0 || $price <= 0) {
    return NULL;
  }
  if (!isset($currency_codes[$tid])) {
    $term = \Drupal::entityTypeManager()->getStorage('taxonomy_term')->load($tid);
    $currency_codes[$tid] = $term ? $term->label() : '';
  }
  if ($currency_codes[$tid] === '') {
    return NULL;
  }

  // Spacest and Blueground store a monthly rent.
  $source = $row['field_property_source'] ?? '';
  if ($source === 'spacest' && $booking_days > 0) {
    $price = $price / 31;
  }
  if ($source === 'blueground' && $booking_days > 0) {
    $price = $price / 30;
  }

  $converted = \Drupal::service('currency_layer_integration.services')->CFConvertUserCurrency($currency_codes[$tid], $price);
  if (!is_numeric($converted['value']) || $converted['value'] <= 0) {
    return NULL;
  }
  return round((float) \Drupal::service('sr.services')->calculateCommission($source, $converted['value']), 2);
}

/**
 * Amenities (term ID => number of properties) and the nightly price range
 * across a full, unfiltered result set, for the search filter panel.
 */
public static function searchFacets(array $results): array {
  $amenities = [];
  $prices = [];
  foreach ($results as $row) {
    foreach (array_unique($row['_amenity_ids'] ?? []) as $tid) {
      $amenities[$tid] = ($amenities[$tid] ?? 0) + 1;
    }
    if ($row['_display_price'] !== NULL) {
      $prices[] = $row['_display_price'];
    }
  }
  arsort($amenities);
  return [
    'amenities' => $amenities,
    'price_min' => $prices ? (int) floor(min($prices)) : NULL,
    'price_max' => $prices ? (int) ceil(max($prices)) : NULL,
    'currency'  => \Drupal::service('currency_layer_integration.services')->CFgetUserSessionCurrency(),
  ];
}

protected static function getDrupalResults(array $query): array {
  if (empty($query['town_city'])) {
    return [];
  }

  $view = Views::getView('property_view');
  $view->setDisplay('default');
  $view->get_total_rows = TRUE;

  $exposed_input = $query;
  unset($exposed_input['town_city']);
  $view->setExposedInput($exposed_input);
  $view->preExecute();

  if (!empty($view->filter['field_town_city_target_id'])) {
    $view->filter['field_town_city_target_id']->value = array_values($query['town_city_api'] ?? $query['town_city'] ?? []);
  }

  $view->setItemsPerPage(500);
  $view->setCurrentPage(0);
  $view->execute();

  $results = [];
  foreach ($view->result as $rid => $row) {
    $entity = $row->_entity;
    $item   = [];

    $item['nid'] = $entity->id();
    foreach ($view->field as $fid => $field) {
      if ($fid == 'field_media') {
        $arr_images = unserialize($field->getValue($row));
        $item[$fid] = $arr_images[0]['url'] ?? '';
      }
      else {
        $item[$fid] = $field->getValue($row);
      }
    }

    $item['_source'] = 'drupal';
    $item['_amenity_ids'] = $entity->hasField('field_amenities')
      ? array_map('intval', array_column($entity->get('field_amenities')->getValue(), 'target_id'))
      : [];

    $results[] = $item;
  }

  return $results;
}

protected static function getRateGainResults(array $query): array {
  $date_range = explode(' to ', $query['date_range'] ?? '');

  $query['checkin']  = $date_range[0] ?? '';
  $query['checkout'] = $date_range[1] ?? '';

  if (empty($query['town_city_api']) || empty($query['checkin']) || empty($query['checkout'])) {
    return [];
  }

  $term_storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
  $dest_code    = '';
  $country_code = '';
  foreach ($query['town_city_api'] as $tid) {
    $term = $term_storage->load($tid);
    if (!$term) {
      continue;
    }
    $candidate_dest_code    = $term->get('field_dest_code')->value    ?? '';
    $candidate_country_code = $term->get('field_country_code')->value ?? '';
    if (!empty($candidate_dest_code) && !empty($candidate_country_code)) {
      $dest_code    = $candidate_dest_code;
      $country_code = $candidate_country_code;
      break;
    }
  }

  if ($dest_code === '' || $country_code === '') {
    return [];
  }

  $adults_count   = max(1, (int) ($query['adult'] ?? 2));
  $children_count = (int) ($query['kid'] ?? 0);
  $child_ages     = Rategain::parseChildAges($query['child_age'] ?? '', $children_count);

  $payload = [
    'destinationCode' => $dest_code,
    'checkIn'         => $query['checkin'],
    'checkOut'        => $query['checkout'],
    'currency'        => 'USD',
    'rooms'           => Rategain::availabilityRooms(Rategain::splitOccupantsWithAges($adults_count, $children_count, $child_ages)),
  ];

  $property_types = array_filter((array) ($query['property_type'] ?? []));
  if (empty($property_types)) {
    $property_types = Rategain::filterableAccommodationTypes();
  }

  $rategain_cache_key = 'rategain_availability_' . md5(serialize([$payload, $country_code, $property_types]));
  $rategain_cache      = \Drupal::cache('data');
  $rategain_cached     = $rategain_cache->get($rategain_cache_key);

  if ($rategain_cached) {
    $data = $rategain_cached->data;
  }
  else {
    $property_ids = Rategain::contentSearchPropertyIds($dest_code, $country_code, $property_types);
    $data = $property_ids
      ? Rategain::searchPropertiesByIds($payload, $property_ids)
      : Rategain::searchProperties($payload);
    if (!empty($data) && is_array($data)) {
      $rategain_cache->set($rategain_cache_key, $data, time() + 120);
    }
  }

  if (empty($data['body']) || !is_array($data['body'])) {
    return [];
  }

  $response_data = [];

  $checkin_ts = strtotime($query['checkin']);
  $checkout_ts = strtotime($query['checkout']);
  $nights = ($checkin_ts !== false && $checkout_ts !== false)
    ? max(1, (int) round(($checkout_ts - $checkin_ts) / 86400))
    : 1;

  $link_query = [];
  foreach (['town_city', 'price_min', 'price_max', 'bathroom', 'bedroom', 'date_range', 'adult', 'kid', 'child_age', 'amenities', 'sort', 'property_type'] as $link_param) {
    if (isset($query[$link_param]) && $query[$link_param] !== '') {
      $link_query[$link_param] = is_array($query[$link_param]) ? implode(',', $query[$link_param]) : $query[$link_param];
    }
  }

  $original_town_city = \Drupal::request()->query->all()['town_city'] ?? '';
  if (!is_array($original_town_city) && $original_town_city !== '') {
    $link_query['town_city'] = $original_town_city;
  }

  $facilities = Rategain::contentFacilities($dest_code, $country_code, $property_types);
  $summaries  = Rategain::contentSummaries($dest_code, $country_code, $property_types);
  $amenity_terms = commonUtil::get_term_list('amenities');

  foreach ($data['body'] as $i => $item) {
    $price = (float) ($item['price'] ?? 0) / $nights;
    $summary = $summaries[$item['propertyId'] ?? ''] ?? [];

    $response_data[] = [
      'link'                            => Url::fromRoute('sr.property_details', [
                                            'property_source' => 'rg',
                                            'property_id'     => urldecode($item['propertyId'] ?? ''),
                                            'property_code'     => urldecode($item['propertyCode'] ?? ''),
                                            'brand_code'     => urldecode($item['brandCode'] ?? ''),
                                            'country_code'   => urldecode($item['countryCode'] ?? ''),
                                          ], ['query' => $link_query])->toString(),
      'nid'                             => time() * 1000 + $i,
      'title'                           => $item['propertyName'] ?? '',
      'field_location_coords_latitude'  => $summary['latitude'] ?? '',
      'field_location_coords_longitude' => $summary['longitude'] ?? '',
      'field_media'                     => $summary['image'] ?? '',
      'field_price'                     => $price,
      'field_currency_code'             => commonUtil::getTermIdByName('USD', 'currency'),
      'field_property_source'           => 'rategain',
      'field_property_type'             => $item['accTypeDesc'] ?? '',
      'property_id'                     => $item['propertyId'] ?? '',
      '_source'                         => 'rategain',
      '_amenity_ids'                    => Rategain::matchAmenityTerms($facilities[$item['propertyId'] ?? ''] ?? [], $amenity_terms),
    ];
  }

  $config = \Drupal::config('sr.settings');

  $rategain_api_debug    = $config->get('rategain_api_debug')    ?? TRUE;

  if ($rategain_api_debug) {
      \Drupal::logger('sr')->notice('RateGain : COUNT : @count - PAYLOAD : @payload - QUERY : @search', [
        '@count' => count($response_data),
        '@payload' => json_encode($payload),
        '@search' => json_encode($query),
      ]);
  }
  return $response_data;
}

  public function propertyDetails($property_source, $property_id, $property_code, $brand_code, $country_code) {
    if ($property_source === 'rg' and !empty($property_id) and !empty($property_code)) {
      $query = array();

      $query['property_id'] = $property_id;
      $query['property_code'] = $property_code;
      $query['brand_code'] = $brand_code;
      $query['country_code'] = $country_code;

      $arr_query_string = [];

      foreach ($this->arr_request_param as $key_param => $val_param) {
        $query_value = \Drupal::request()->query->all()[$key_param] ?? '';
        if (is_array($query_value)) {
          $query_value = implode(',', $query_value);
        }
        if ($query_value != '') {
          $arr_query_string[$key_param] = urldecode(trim($query_value));
        } else {
          $arr_query_string[$key_param] = '';
        }
      }

      $existing_nodes = \Drupal::entityTypeManager()
        ->getStorage('node')
        ->loadByProperties([
          'type' => 'property',
          'field_property_source' => 'rategain',
          'field_parent_id' => '',
          'field_reference_id' => $property_id . "_" . $property_code,
        ]);
      if (!empty($existing_nodes)) {
        $node = reset($existing_nodes);

      } else {
        $query = array_merge($query, $arr_query_string);
        $date_range = explode(' to ', $query['date_range'] ?? '');

        $query['checkin']  = $date_range[0] ?? '';
        $query['checkout'] = $date_range[1] ?? '';
        unset($query['date_range']);

        $property_details = Rategain::fetchPropertyDetails($query);
        if ($property_details) {
          if ($property_details['raw']['statusCode'] == '200') {
            $property_details = $property_details['raw']['body'] ?? [];
            $arr_images = [];
            if (!empty($property_details['images']) && is_array($property_details['images'])) {
              foreach ($property_details['images'] as $image) {
                $arr_images[] = [
                  'url' => $image,
                  'type' => 'image',
                ];
              }
            }
            $arr_description = [
              [
                'heading' => $property_details['propertyName'] ?? '',
                'text' => $property_details['description'] ?? '',
              ]
            ];

            $starting_price = 0;
            if (!empty($property_details['products']) && is_array($property_details['products'])) {
              foreach ($property_details['products'] as $product) {
                $product_price = (float) ($product['rate'][0]['totalPrice'] ?? 0);
                if ($product_price > 0 && ($starting_price == 0 || $product_price < $starting_price)) {
                  $starting_price = $product_price;
                }
              }
            }

            $arr_node = [
              'type' => 'property',
              'title' => $property_details['propertyName'] ?? '',
              'field_reference_id' => $property_id."_".$property_code,
              'field_price' => $starting_price,
              'field_currency_code' => commonUtil::getTermIdByName('USD', 'currency'),
              'field_parent_id' => '',
              'field_property_source' => 'rategain',
              'field_media' => serialize($arr_images),
              'field_town_city' => commonUtil::getTermIdByName($property_details['destinationName'] ?? '', 'town_city'),
              'field_location_postal_code' => $property_details['postalCode'] ?? '',
              'field_location_country_code' => commonUtil::getTermIdByName($country_code, 'country'),
              'field_location_coords_latitude' => $property_details['latitude'] ?? '',
              'field_location_coords_longitude' => $property_details['longitude'] ?? '',
              'field_display_address' => $property_details['address'] ?? '',
              'field_description' => $arr_description,
              'field_extra_info' => serialize([
                'property_id' => $property_id,
                'property_code' => $property_code,
                'brand_code' => $brand_code,
                'country_code' => $country_code,
              ]),
            ];

            $node_id = Importer::createProperty($arr_node);
            $node = Node::load($node_id);
          }
        }
      }

      if (isset($node) && $node) {
        $url = $node->toUrl();
        $url->setOption('query', $arr_query_string);
        return new RedirectResponse($url->toString());
      } else {
        return array(
          '#markup' => 'Sorry, could not process your request.'
        );
      }
    } else {
      return array(
        '#markup' => 'Sorry, could not process your request.'
      );
    }
  }

  public static function getMatchingTownCityTermIds($search_value, $limit = 10, $filter_codes = 'all')
  {
    if (empty($search_value)) {
      return [];
    }

    $search_value = strtolower(trim($search_value));

    $query = \Drupal::entityQuery('taxonomy_term')
      ->accessCheck(FALSE)
      ->condition('vid', 'town_city')
      ->condition('name', '%' . $search_value . '%', 'LIKE')
      ->range(0, $limit);

    if ($filter_codes === 'with') {
      $query->condition('field_dest_code', '', '!=');
      $query->condition('field_country_code', '', '!=');
    }
    elseif ($filter_codes === 'without') {
      $dest_code_condition = $query->orConditionGroup()
        ->condition('field_dest_code', NULL, 'IS NULL')
        ->condition('field_dest_code', '', '=');

      $country_code_condition = $query->orConditionGroup()
        ->condition('field_country_code', NULL, 'IS NULL')
        ->condition('field_country_code', '', '=');

      $query->condition($dest_code_condition);
      $query->condition($country_code_condition);
    }

    return $query->execute();
  }

  public static function searchBooking($arg_data, $item_per_page = 5) {
    $view = Views::getView('booking_list');
    $view->setDisplay('default');
    $view->get_total_rows = TRUE;

    if (is_array($arg_data['query']) && count($arg_data['query']) > 0) {
      foreach ($arg_data['query'] as $key_query => $val_query) {
        if ($val_query == '0') {
          $arg_data['query'][$key_query] = '';
        }
      }
    }
    $view->setExposedInput($arg_data['query']);
    $view->preExecute();
    $view->setItemsPerPage($item_per_page);
    $view->execute();
    $rows = $view->total_rows;

    $search_result = array();
    foreach ($view->result as $rid => $row) {
      foreach ($view->field as $fid => $field ) {
        $search_result[$rid][$fid] = $field->getValue($row);
      }
    }
    $pager = '';
    if($search_result) {
      $arr_pager = $view->pager->render(array());
      $pager = \Drupal::service('renderer')->render($arr_pager);
    }

    return array('search_result' => $search_result, 'search_pager' => $pager);
  }

  public function exportCsv() {
    $tempstore = \Drupal::service('tempstore.private')->get('booking_data');
    $data = $tempstore->get('search_results');
    if (empty($data)) {
      return new Response('No data available in the session.', 400);
    }

    $header = [
      'Booking ID',
      'Property',
      'Ref. ID',
      'Property Source',
      'No. of Adults',
      'No. of kids',
      'No. of Rooms',
      'Name',
      'Email',
      'Phone',
      'From Date',
      'To Date',
      'Booked On',
      'Price',
      'Status',
      'Additional Information',
      'RateGain Confirmation No.',
    ];

    $rows = [];
    foreach ($data as $key => $row_data) {
      if (is_numeric($key) && is_array($row_data)) {
        $row = [
          $row_data['booking_id'] ?? '',
          strip_tags($row_data['property'] ?? ''),
          $row_data['ref_id'] ?? '',
          $row_data['property_source'] ?? '',
          $row_data['adults'] ?? '',
          $row_data['kids'] ?? '',
          $row_data['no_of_rooms'] ?? '',
          $row_data['name'] ?? '',
          $row_data['email'] ?? '',
          $row_data['phone'] ?? '',
          $row_data['from_date'] ?? '',
          $row_data['to_date'] ?? '',
          $row_data['booked_on'] ?? '',
          $row_data['price'] ?? '',
          $row_data['status'] ?? '',
          $row_data['additional_info'] ?? '',
          $row_data['confirmation_no'] ?? '',
        ];
        $rows[] = $row;
      }
    }

    if (empty($rows)) {
      return new Response('No data available to export.', 400);
    }

    $csv_content = fopen('php://temp', 'r+');
    fputcsv($csv_content, $header);
    foreach ($rows as $row) {
      fputcsv($csv_content, $row);
    }

    rewind($csv_content);
    $csv_data = stream_get_contents($csv_content);
    fclose($csv_content);

    $timestamp = date('Y-m-d_H-i-s');
    $filename = 'Booking_records_' . $timestamp . '.csv';

    $response = new Response($csv_data);
    $response->headers->set('Content-Type', 'text/csv');
    $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
    return $response;
  }

}
