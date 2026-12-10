<?php
namespace Drupal\sr;

use Drupal\Core\Session\AccountInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Utils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\node\Entity\Node;
use Drupal\common_utilities\Utilities\commonUtil;

class Rategain {
  // Occupancy limits for every property source, enforced by the search and
  // booking forms and by the room split below.
  const MAX_CHILDREN_PER_ROOM = 3;
  const MAX_CHILD_AGE = 12;

  /**
   * Error message when the guest count breaks the occupancy limits, else NULL.
   * Pass $ages to also require an age of 12 or under for every child.
   */
  public static function occupancyError(int $adults, int $children, ?array $ages = NULL) {
    if ($children > max(1, $adults) * static::MAX_CHILDREN_PER_ROOM) {
      return t('Each room allows up to @max children and needs at least 1 adult. Add an adult or remove a child.', ['@max' => static::MAX_CHILDREN_PER_ROOM]);
    }
    if ($ages === NULL) {
      return NULL;
    }
    if (count(array_filter($ages, fn($age) => $age !== '' && $age !== NULL)) < $children) {
      return t('Please select an age for each child.');
    }
    foreach ($ages as $age) {
      if ($age !== '' && ((int) $age < 0 || (int) $age > static::MAX_CHILD_AGE)) {
        return t('Children must be @max years old or younger.', ['@max' => static::MAX_CHILD_AGE]);
      }
    }
    return NULL;
  }

  public static function splitOccupants(int $adults, int $children): array {
    $adults   = max(1, $adults);
    $children = max(0, $children);

    $rooms = (int) max(ceil($adults / 2), $children > 0 ? ceil($children / static::MAX_CHILDREN_PER_ROOM) : 1, 1);
    $rooms = max(1, min($rooms, $adults));

    $result = array_fill(0, $rooms, ['adults' => 0, 'children' => 0]);
    for ($i = 0; $i < $adults; $i++) {
      $result[$i % $rooms]['adults']++;
    }
    for ($i = 0; $i < $children; $i++) {
      $result[$i % $rooms]['children']++;
    }
    return $result;
  }

  public static function splitOccupantsWithAges(int $adults, int $children, array $ages): array {
    $split = static::splitOccupants($adults, $children);
    $room_count = count($split);

    $ages_by_room = array_fill(0, $room_count, []);
    for ($i = 0; $i < $children; $i++) {
      $ages_by_room[$i % $room_count][] = $ages[$i] ?? 5;
    }

    foreach ($split as $room_index => $occupant_split) {
      $split[$room_index]['ages'] = $ages_by_room[$room_index];
    }
    return $split;
  }

  public static function parseChildAges($raw, int $count): array {
    $parts = array_filter(array_map('trim', explode(',', (string) $raw)), fn($v) => $v !== '');
    $ages = array_slice(array_map('intval', $parts), 0, $count);
    $ages = array_map(fn($age) => max(0, min($age, static::MAX_CHILD_AGE)), $ages);
    while (count($ages) < $count) {
      $ages[] = 5;
    }
    return $ages;
  }

  public static function filterableAccommodationTypes(): array {
    return [
      'Aparthotel',
      'Apartment',
      'Guest house',
      'Residence',
      'Rural house',
      'Vacation home or villa',
    ];
  }

  const API_BASE = 'https://smartdistribution.rategain.com/api/smartdistribution/';

  // RateGain's demand partner code for StayRelive. From 30 November 2026
  // RateGain only accepts URLs that end in this code.
  const DEFAULT_DEMAND_CODE = 'strb';

  /**
   * Full URL for a SmartDistribution operation, e.g. 'properties/availability/search'.
   *
   * The sr.settings 'rategain_demand_code' setting overrides the code; an
   * empty string there sends requests to the old URLs without a code.
   */
  public static function endpoint(string $operation): string {
    $code = \Drupal::config('sr.settings')->get('rategain_demand_code') ?? static::DEFAULT_DEMAND_CODE;
    $code = strtolower(trim((string) $code));
    return static::API_BASE . trim($operation, '/') . ($code !== '' ? '/' . $code : '');
  }

  /**
   * Guzzle client that logs each RateGain call's operation, HTTP status and
   * duration to the 'sr_rategain' log channel.
   */
  public static function client(array $options = []): Client {
    $stack = \GuzzleHttp\HandlerStack::create();
    $stack->push(function (callable $handler) {
      return function (\Psr\Http\Message\RequestInterface $request, array $options) use ($handler) {
        $start = microtime(TRUE);
        $path = $request->getUri()->getPath();
        $operation = preg_replace('#^/api/smartdistribution/#i', '', $path);
        $log = function ($level, $status, $error = '') use ($start, $operation, $path) {
          \Drupal::logger('sr_rategain')->log($level, 'RateGain @op: HTTP @status in @ms ms (@path)@error', [
            '@op'     => $operation,
            '@status' => $status,
            '@ms'     => (int) round((microtime(TRUE) - $start) * 1000),
            '@path'   => $path,
            '@error'  => $error !== '' ? ': ' . mb_substr($error, 0, 500) : '',
          ]);
        };
        return $handler($request, $options)->then(
          function ($response) use ($log) {
            $log($response->getStatusCode() < 400 ? 'info' : 'error', $response->getStatusCode());
            return $response;
          },
          function ($reason) use ($log) {
            $status = ($reason instanceof \GuzzleHttp\Exception\RequestException && $reason->hasResponse())
              ? $reason->getResponse()->getStatusCode()
              : 'none';
            $log('error', $status, $reason instanceof \Throwable ? $reason->getMessage() : (string) $reason);
            return \GuzzleHttp\Promise\Create::rejectionFor($reason);
          }
        );
      };
    }, 'sr_rategain_timing');
    // RateGain recommends compressed responses; availability pages are
    // several megabytes uncompressed.
    return new Client(['handler' => $stack] + $options + ['decode_content' => 'gzip']);
  }

  public static function fetchDestinations() {
    try {
      $config  = \Drupal::config('sr.settings');
      $client  = static::client(['timeout' => 120, 'connect_timeout' => 30,]);
      $request = new \GuzzleHttp\Psr7\Request(
        'GET',
        static::endpoint('getdestinations'),
        [
          'ApiKey'       => $config->get('rategain_api_key')    ?? '',
          'ApiSecret'    => $config->get('rategain_api_secret') ?? '',
          'Content-Type' => 'application/json',
        ]
      );

      $response = $client->sendAsync($request)->wait();
      $raw      = $response->getBody()->getContents();
      $data     = json_decode($raw, TRUE);
      return $data['body'] ?? [];
    }
    catch (\Exception $e) {
      \Drupal::logger('sr')->error('RateGain API error: ' . $e->getMessage());
      return [];
    }
  }

  /**
   * Echo token for a RateGain request. RateGain requires one on every call
   * and rejects tokens longer than 36 characters.
   */
  public static function echoToken(string $prefix, $seed): string {
    return substr($prefix . '_' . md5(is_string($seed) ? $seed : serialize($seed)), 0, 36);
  }

  /**
   * AvailabilitySearch 'rooms' for the split splitOccupantsWithAges() made.
   */
  public static function availabilityRooms(array $occupancy): array {
    $rooms = [];
    foreach (array_values($occupancy) as $index => $room) {
      $rooms[] = [
        'id'           => $index + 1,
        'roomCount'    => 1,
        'adults'       => (int) $room['adults'],
        'childrenAges' => array_map('intval', array_values($room['ages'] ?? [])),
      ];
    }
    return $rooms;
  }

  /**
   * Calls AvailabilitySearch for a destination, or for a list of property
   * IDs sent 100 per request, and reads every page up to $max_pages.
   *
   * @param array $criteria
   *   checkIn, checkOut, currency, rooms and either destinationCode or
   *   nothing else when $property_ids is given.
   *
   * @return array|null
   *   Properties keyed by property ID, or NULL when every request failed.
   */
  public static function availabilitySearch(array $criteria, array $property_ids = [], int $max_pages = 20): ?array {
    $config  = \Drupal::config('sr.settings');
    $client  = static::client(['timeout' => 60, 'connect_timeout' => 20]);
    $headers = [
      'ApiKey'       => $config->get('rategain_api_key')    ?? '',
      'ApiSecret'    => $config->get('rategain_api_secret') ?? '',
      'Content-Type' => 'application/json',
    ];
    $request_page = function (array $body, int $page) use ($client, $headers) {
      return $client->postAsync(static::endpoint('properties/availability/search'), [
        'headers' => $headers,
        'body'    => json_encode(['echoToken' => static::echoToken('avail', [$body, $page])] + $body + ['page' => $page]),
      ]);
    };

    $bodies = [$criteria];
    if ($property_ids) {
      unset($criteria['destinationCode']);
      $bodies = array_map(
        fn($chunk) => $criteria + ['propertyIds' => array_values($chunk)],
        array_chunk(array_values(array_unique($property_ids)), 100)
      );
    }

    $properties = [];
    $succeeded  = 0;
    $collect = function (array $results) use (&$properties, &$succeeded) {
      $decoded = [];
      foreach ($results as $key => $result) {
        if ($result['state'] !== 'fulfilled') {
          continue;
        }
        $data = json_decode((string) $result['value']->getBody(), TRUE);
        if (!is_array($data)) {
          continue;
        }
        $succeeded++;
        foreach ($data['body'] ?? [] as $property) {
          if (!empty($property['propertyId'])) {
            $properties[$property['propertyId']] = $property;
          }
        }
        $decoded[$key] = $data;
      }
      return $decoded;
    };

    $first_pages = [];
    foreach ($bodies as $i => $body) {
      $first_pages[$i] = $request_page($body, 1);
    }
    $more_pages = [];
    foreach ($collect(Utils::settle($first_pages)->wait()) as $i => $data) {
      $pages = min((int) ($data['totalPages'] ?? 1), $max_pages);
      for ($page = 2; $page <= $pages; $page++) {
        $more_pages[$i . '_' . $page] = $request_page($bodies[$i], $page);
      }
    }
    if ($more_pages) {
      $collect(Utils::settle($more_pages)->wait());
    }

    if ($config->get('rategain_api_debug') ?? TRUE) {
      \Drupal::logger('sr')->notice('RateGain availability search: @ids property IDs, @requests requests OK, @count available properties.', [
        '@ids'      => count($property_ids),
        '@requests' => $succeeded,
        '@count'    => count($properties),
      ]);
    }
    return $succeeded ? $properties : NULL;
  }

  /**
   * Cheapest price to book the property for every requested room: for each
   * room, the cheapest rate priced for that room's guests, added together.
   * NULL when one of the rooms has no rate.
   */
  public static function cheapestStayPrice(array $property, array $rooms): ?float {
    $total = 0.0;
    foreach ($rooms as $room) {
      $children = count($room['childrenAges'] ?? []);
      $cheapest = NULL;
      foreach ($property['rooms'] ?? [] as $property_room) {
        foreach ($property_room['rates'] ?? [] as $rate) {
          $price = $rate['pricing']['totalPrice'] ?? NULL;
          if (!is_numeric($price)
            || (int) ($rate['occupancy']['adults'] ?? $room['adults']) !== (int) $room['adults']
            || (int) ($rate['occupancy']['children'] ?? $children) !== $children) {
            continue;
          }
          $cheapest = $cheapest === NULL ? (float) $price : min($cheapest, (float) $price);
        }
      }
      if ($cheapest === NULL) {
        return NULL;
      }
      $total += $cheapest;
    }
    return $total;
  }

  /**
   * One search result row per available property, in the shape the search
   * page reads: propertyId, propertyCode, brandCode, propertyName,
   * countryCode, accTypeDesc and price (the whole stay, every room).
   */
  public static function searchResultRows(array $properties, array $rooms): array {
    $rows = [];
    foreach ($properties as $property) {
      $price = static::cheapestStayPrice($property, $rooms);
      if ($price === NULL) {
        continue;
      }
      $rows[] = [
        'propertyId'   => $property['propertyId'],
        'propertyCode' => $property['propertyCode'] ?? '',
        'brandCode'    => $property['brandCode'] ?? '',
        'propertyName' => $property['propertyName'] ?? '',
        'countryCode'  => $property['location']['countryCode'] ?? '',
        'accTypeDesc'  => $property['accommodationTypes'] ?? '',
        'starRating'   => $property['starRating'] ?? NULL,
        'price'        => $price,
      ];
    }
    return $rows;
  }

  /**
   * Available properties for a destination, from AvailabilitySearch.
   *
   * @param array $payload
   *   destinationCode, checkIn, checkOut, currency and rooms.
   */
  public static function searchProperties(array $payload): array {
    $properties = static::availabilitySearch($payload);
    if ($properties === NULL) {
      return [];
    }
    return ['status' => TRUE, 'body' => static::searchResultRows($properties, $payload['rooms'] ?? [])];
  }

  public static function contentSearchPropertyIds(string $dest_code, string $country_code, array $types): array {
    if ($dest_code === '' || empty($types)) {
      return [];
    }

    sort($types);
    $cache_key = 'rategain_content_ids_' . md5($dest_code . '|' . $country_code . '|' . implode(',', $types));
    $cache     = \Drupal::cache('data');
    // The facility names are cached next to the IDs (see contentFacilities());
    // refetch when an older ID cache has no facilities beside it.
    if (($cached = $cache->get($cache_key)) && $cache->get($cache_key . '_facilities') && $cache->get($cache_key . '_summary')) {
      return $cached->data;
    }

    $config  = \Drupal::config('sr.settings');
    $client  = static::client(['timeout' => 60, 'connect_timeout' => 20]);
    $headers = [
      'ApiKey'       => $config->get('rategain_api_key')    ?? '',
      'ApiSecret'    => $config->get('rategain_api_secret') ?? '',
      'Content-Type' => 'application/json',
    ];
    $request_page = function (int $page) use ($client, $headers, $dest_code, $country_code, $types) {
      return $client->postAsync(static::endpoint('properties/content/search'), [
        'headers' => $headers,
        'body'    => json_encode([
          'echoToken'          => static::echoToken('content', [$dest_code, $types, $page]),
          'destinationCode'    => $dest_code,
          'countryCode'        => $country_code,
          'accommodationTypes' => array_values($types),
          'page'               => $page,
        ]),
      ]);
    };

    try {
      $first = json_decode((string) $request_page(1)->wait()->getBody(), TRUE);
    }
    catch (\Exception $e) {
      \Drupal::logger('sr')->error('RateGain content search error: @msg', ['@msg' => $e->getMessage()]);
      return [];
    }

    $facilities = [];
    $summaries  = [];
    $collect_facilities = function (array $properties) use (&$facilities, &$summaries) {
      foreach ($properties as $property) {
        if (!empty($property['propertyId'])) {
          $image = $property['images'][0] ?? '';
          $summaries[$property['propertyId']] = [
            'image'     => is_array($image) ? ($image['url'] ?? '') : (string) $image,
            'latitude'  => $property['address']['geo']['latitude'] ?? '',
            'longitude' => $property['address']['geo']['longitude'] ?? '',
          ];
        }
        $names = [];
        foreach (array_merge($property['facilities'] ?? [], $property['amenities'] ?? []) as $group) {
          foreach ($group['items'] ?? [] as $item) {
            $names[] = trim((string) ($item['name'] ?? ''));
          }
        }
        if (!empty($property['propertyId'])) {
          $facilities[$property['propertyId']] = array_values(array_unique(array_filter($names)));
        }
      }
    };

    $ids         = array_column($first['body']['body'] ?? [], 'propertyId');
    $collect_facilities($first['body']['body'] ?? []);
    $total_pages = min((int) ($first['body']['totalPages'] ?? 1), 20);
    $complete    = TRUE;

    if ($total_pages > 1) {
      $promises = [];
      for ($page = 2; $page <= $total_pages; $page++) {
        $promises[$page] = $request_page($page);
      }
      foreach (Utils::settle($promises)->wait() as $result) {
        if ($result['state'] !== 'fulfilled') {
          $complete = FALSE;
          continue;
        }
        $page_data = json_decode((string) $result['value']->getBody(), TRUE);
        $ids = array_merge($ids, array_column($page_data['body']['body'] ?? [], 'propertyId'));
        $collect_facilities($page_data['body']['body'] ?? []);
      }
    }

    $ids = array_values(array_unique(array_filter($ids)));
    if ($ids) {
      $expire = time() + ($complete ? 86400 : 600);
      $cache->set($cache_key, $ids, $expire);
      $cache->set($cache_key . '_facilities', $facilities, $expire);
      $cache->set($cache_key . '_summary', $summaries, $expire);
    }
    return $ids;
  }

  /**
   * Facility names per property ID, from the content search that
   * contentSearchPropertyIds() ran for the same destination and types.
   */
  public static function contentFacilities(string $dest_code, string $country_code, array $types): array {
    sort($types);
    $cache_key = 'rategain_content_ids_' . md5($dest_code . '|' . $country_code . '|' . implode(',', $types)) . '_facilities';
    $cached = \Drupal::cache('data')->get($cache_key);
    return $cached ? $cached->data : [];
  }

  /**
   * First image and coordinates per property ID, from the same content
   * search as contentFacilities().
   */
  public static function contentSummaries(string $dest_code, string $country_code, array $types): array {
    sort($types);
    $cache_key = 'rategain_content_ids_' . md5($dest_code . '|' . $country_code . '|' . implode(',', $types)) . '_summary';
    $cached = \Drupal::cache('data')->get($cache_key);
    return $cached ? $cached->data : [];
  }

  /**
   * Keywords that match a RateGain facility name to one of our amenity
   * terms. RateGain's names are free text, so only clear matches count.
   */
  const AMENITY_KEYWORDS = [
    'Air conditioning' => '/air.?condition/i',
    'Swimming Pool' => '/\bpool\b/i',
    'Hair dryer' => '/hair.?dryer/i',
    'Iron' => '/\biron(ing)?\b/i',
    'Washing machine' => '/washing machine|\bwasher\b/i',
    'Dishwasher' => '/dishwasher/i',
    'Microwave' => '/microwave/i',
    'Oven' => '/\boven\b/i',
    'Toaster' => '/toaster/i',
    'Toiletries' => '/toiletries/i',
    'Fitness' => '/fitness|\bgym\b/i',
    'Gym Access' => '/\bgym\b/i',
    'Guaranteed parking' => '/parking|car park|garage/i',
    'Cleaning' => '/housekeeping|cleaning/i',
    'Capsule coffee machine' => '/capsule|nespresso/i',
    'Filter coffee machine' => '/coffee (machine|maker)/i',
    'Flatscreen TV' => '/flat.?screen|\blcd\b|\bled tv|plasma|smart tv/i',
  ];

  /**
   * Amenity term IDs that a RateGain property's facility names match.
   *
   * @param string[] $facility_names
   * @param array $amenity_terms
   *   Term ID => name for the amenities vocabulary.
   */
  public static function matchAmenityTerms(array $facility_names, array $amenity_terms): array {
    $matched = [];
    $text = implode(' | ', $facility_names);
    foreach ($amenity_terms as $tid => $name) {
      $pattern = static::AMENITY_KEYWORDS[$name] ?? NULL;
      if ($pattern && preg_match($pattern, $text)) {
        $matched[] = (int) $tid;
      }
    }
    return $matched;
  }

  /**
   * Available properties from a list of property IDs, from
   * AvailabilitySearch. Same payload as searchProperties().
   */
  public static function searchPropertiesByIds(array $payload, array $property_ids): array {
    $properties = static::availabilitySearch($payload, $property_ids);
    if ($properties === NULL) {
      return [];
    }
    return ['status' => TRUE, 'body' => static::searchResultRows($properties, $payload['rooms'] ?? [])];
  }

  /**
   * ContentSearch results for up to 50 property IDs per request, keyed by
   * property ID.
   */
  public static function contentByPropertyIds(array $property_ids): array {
    $config  = \Drupal::config('sr.settings');
    $client  = static::client(['timeout' => 60, 'connect_timeout' => 20]);
    $headers = [
      'ApiKey'       => $config->get('rategain_api_key')    ?? '',
      'ApiSecret'    => $config->get('rategain_api_secret') ?? '',
      'Content-Type' => 'application/json',
    ];
    $promises = [];
    foreach (array_chunk(array_values(array_unique(array_filter($property_ids))), 50) as $i => $chunk) {
      $promises[$i] = $client->postAsync(static::endpoint('properties/content/search'), [
        'headers' => $headers,
        'body'    => json_encode([
          'echoToken'   => static::echoToken('content', $chunk),
          'propertyIds' => $chunk,
          'page'        => 1,
        ]),
      ]);
    }
    $content = [];
    foreach (Utils::settle($promises)->wait() as $result) {
      if ($result['state'] !== 'fulfilled') {
        continue;
      }
      $data = json_decode((string) $result['value']->getBody(), TRUE);
      foreach ($data['body']['body'] ?? [] as $property) {
        if (!empty($property['propertyId'])) {
          $content[$property['propertyId']] = $property;
        }
      }
    }
    return $content;
  }

  /**
   * An AvailabilitySearch rate in the field names the room list, price form
   * and booking code read (the names the GetProducts API used).
   */
  public static function productRate(array $rate): array {
    $occupancy = $rate['occupancy'] ?? [];
    $inventory = $rate['inventory'] ?? [];
    $comments  = array_filter(array_map(fn($c) => trim((string) ($c['comment'] ?? '')), $rate['comments'] ?? []));
    return [
      'rateKey'        => $rate['rateKey'] ?? '',
      'rateCode'       => $rate['rateCode'] ?? '',
      'rateName'       => $rate['rateName'] ?? '',
      'rateType'       => $rate['rateType'] ?? '',
      'status'         => $rate['status'] ?? '',
      'isMandatory'    => $rate['isMandatory'] ?? NULL,
      'packaging'      => $rate['packaging'] ?? NULL,
      'totalPrice'     => $rate['pricing']['totalPrice'] ?? NULL,
      'sellingRate'    => $rate['pricing']['sellingPrice'] ?? NULL,
      'nativeCurrency' => $rate['pricing']['currency'] ?? '',
      'paymentType'    => $rate['policies']['paymentType'] ?? '',
      'boardCode'      => $rate['board']['code'] ?? '',
      'boardName'      => $rate['board']['name'] ?? '',
      'rooms'          => (int) ($occupancy['rooms'] ?? 1),
      'adults'         => (int) ($occupancy['adults'] ?? 1),
      'children'       => (int) ($occupancy['children'] ?? 0),
      'childrenAges'   => implode(',', $occupancy['childrenAges'] ?? []),
      'cancellationPolicies' => array_map(
        fn($tier) => ['toDate' => $tier['to'] ?? NULL] + $tier,
        $rate['policies']['cancellation'] ?? []
      ),
      'taxes' => [
        'allIncluded' => $rate['taxesAndFees']['allIncluded'] ?? FALSE,
        'taxes'       => $rate['taxesAndFees']['taxes'] ?? [],
      ],
      // Fees come in the property's currency only, so that amount is also
      // the amount charged to the guest.
      'fees' => array_map(
        fn($fee) => $fee + ['clientAmount' => $fee['amount'] ?? NULL, 'clientCurrency' => $fee['currency'] ?? NULL],
        $rate['taxesAndFees']['fees'] ?? []
      ),
      'offers' => array_map(
        fn($offer) => ['type' => ucfirst(strtolower((string) ($offer['type'] ?? '')))] + $offer,
        $rate['offers'] ?? []
      ),
      'allotment'         => $inventory['allotment'] ?? NULL,
      'allocationDetails' => ($inventory['allocationDetails'] ?? '') !== '' ? $inventory['allocationDetails'] : NULL,
      'rateCommentsId'    => $rate['comments'][0]['id'] ?? '',
      'rateComments'      => implode(' ', $comments),
    ];
  }

  /**
   * One property's rooms and rates (AvailabilitySearch) with its static
   * content (ContentSearch), in the shape the GetProducts API returned.
   */
  public static function productsBody(array $property, array $content): array {
    $content_rooms = [];
    foreach ($content['rooms'] ?? [] as $room) {
      $content_rooms[$room['roomCode'] ?? ''] = $room;
    }

    $products = [];
    foreach ($property['rooms'] ?? [] as $room) {
      $static = $content_rooms[$room['roomCode'] ?? ''] ?? [];
      $products[] = [
        'roomCode'       => $room['roomCode'] ?? '',
        'name'           => $room['roomName'] ?? ($static['roomName'] ?? ''),
        'nativeCurrency' => $room['currency'] ?? '',
        'images'         => array_values($static['images'] ?? []),
        'roomFacilities' => array_values($static['facilities'] ?? []),
        'rate'           => array_map([static::class, 'productRate'], $room['rates'] ?? []),
      ];
    }

    $address = $content['address'] ?? [];
    return [
      'propertyId'      => $property['propertyId'] ?? $content['propertyId'] ?? '',
      'propertyCode'    => $property['propertyCode'] ?? '',
      'brandCode'       => $property['brandCode'] ?? '',
      'propertyName'    => $content['propertyName'] ?? $property['propertyName'] ?? '',
      'description'     => $content['description']['propertyDescription'] ?? '',
      'images'          => array_values(array_filter(array_map(
        fn($image) => is_array($image) ? ($image['url'] ?? '') : (string) $image,
        $content['images'] ?? []
      ))),
      'starRating'      => $content['classification']['starRating'] ?? $property['starRating'] ?? NULL,
      'address'         => $address['addressLine'] ?? '',
      'destinationName' => $address['destinationName'] ?? '',
      'postalCode'      => $address['postalCode'] ?? '',
      'latitude'        => $address['geo']['latitude'] ?? '',
      'longitude'       => $address['geo']['longitude'] ?? '',
      'products'        => $products,
    ];
  }

  /**
   * Rooms, rates and static content for one property, from
   * AvailabilitySearch and ContentSearch.
   *
   * 'raw' keeps the shape the GetProducts API returned, so statusCode is
   * 200 only when the property's content was found.
   */
  public static function fetchPropertyDetails($query) {
    try {
      $config      = \Drupal::config('sr.settings');
      $property_id = (string) ($query['property_id'] ?? '');
      if ($property_id === '') {
        return [];
      }

      $adults_count   = max(1, (int) ($query['adult'] ?? 2));
      $children_count = (int) ($query['kid'] ?? 0);
      $child_ages     = static::parseChildAges($query['child_age'] ?? '', $children_count);

      $criteria = [
        'checkIn'  => !empty($query['checkin']) ? $query['checkin'] : date('Y-m-d', strtotime('+1 week')),
        'checkOut' => !empty($query['checkout']) ? $query['checkout'] : date('Y-m-d', strtotime('+1 week +2 days')),
        'currency' => $query['currency'] ?? 'USD',
        'rooms'    => static::availabilityRooms(static::splitOccupantsWithAges($adults_count, $children_count, $child_ages)),
      ];

      $properties = static::availabilitySearch($criteria, [$property_id], 5);
      $content    = static::contentByPropertyIds([$property_id])[$property_id] ?? [];
      if ($properties === NULL && !$content) {
        return [];
      }

      $data = [
        'status'     => TRUE,
        'statusCode' => $content ? 200 : 404,
        'body'       => static::productsBody($properties[$property_id] ?? [], $content),
      ];

      if ($config->get('rategain_api_debug') ?? TRUE) {
        \Drupal::logger('sr')->debug('RateGain property details for @id: @rooms rooms with rates, content @content.', [
          '@id'      => $property_id,
          '@rooms'   => count($data['body']['products']),
          '@content' => $content ? 'found' : 'missing',
        ]);
      }

      return [
        'raw'      => $data,
        'property' => $data['body'],
        'status'   => 200,
      ];
    }
    catch (\Exception $e) {
      \Drupal::logger('sr')->error('RateGain error: @msg', ['@msg' => $e->getMessage()]);
      return [];
    }
  }

  public static function buildRoomRateList(array $query, array $base_booking_param): array {
    $property_details = static::fetchPropertyDetails($query);

    if (empty($property_details['raw']['body']['products']) || !is_array($property_details['raw']['body']['products'])) {
      return [];
    }

    $body = $property_details['raw']['body'];
    $property_images = !empty($body['images']) && is_array($body['images']) ? array_values($body['images']) : [];
    $star_rating = $body['starRating'] ?? null;
    $property_address = $body['address'] ?? '';
    $rooms = [];

    $checkin_ts = strtotime($query['checkin'] ?? '');
    $checkout_ts = strtotime($query['checkout'] ?? '');
    $nights = ($checkin_ts !== false && $checkout_ts !== false)
      ? max(1, (int) round(($checkout_ts - $checkin_ts) / 86400))
      : 1;

    // Same split fetchPropertyDetails() sent to RateGain: every rate it
    // returns prices ONE of these rooms, so an offer is one rate per room.
    $children_count = (int) ($query['kid'] ?? 0);
    $occupancy = static::splitOccupantsWithAges(
      max(1, (int) ($query['adult'] ?? 2)),
      $children_count,
      static::parseChildAges($query['child_age'] ?? '', $children_count)
    );

    foreach ($body['products'] as $product) {
      $native_currency = !empty($product['nativeCurrency']) ? $product['nativeCurrency'] : 'USD';
      $entries = [];

      foreach ($product['rate'] ?? [] as $rate) {
        if (!is_numeric($rate['totalPrice'] ?? null)) {
          continue;
        }
        $total_price = (float) $rate['totalPrice'];
        $price = $total_price / $nights;

        $tax_sum = static::sumChargeClientAmounts($rate['taxes']['taxes'] ?? []);
        $tax_per_night = $tax_sum['total'] / $nights;
        $tax_currency = $tax_sum['currency'] ?? $native_currency;

        $fee_sum = static::isPayAtPropertyFee($rate['rateComments'] ?? '')
          ? ['total' => 0.0, 'currency' => null]
          : static::sumChargeClientAmounts($rate['fees'] ?? []);
        $fee_per_night = $fee_sum['total'] / $nights;
        $fee_currency = $fee_sum['currency'] ?? $native_currency;

        $conv = \Drupal::service('currency_layer_integration.services')->CFConvertUserCurrency($native_currency, $price);
        $user_currency = (!empty($conv['to'])) ? $conv['to'] : $native_currency;
        $price_in_user_curr = (!empty($conv['value']) && $conv['value'] > 0) ? (float) $conv['value'] : $price;

        $tax_conv = $tax_per_night > 0
          ? \Drupal::service('currency_layer_integration.services')->CFConvertUserCurrency($tax_currency, $tax_per_night)
          : null;
        $tax_in_user_curr = (!empty($tax_conv['value'] ?? null) && $tax_conv['value'] > 0) ? (float) $tax_conv['value'] : $tax_per_night;

        $fee_conv = $fee_per_night > 0
          ? \Drupal::service('currency_layer_integration.services')->CFConvertUserCurrency($fee_currency, $fee_per_night)
          : null;
        $fee_in_user_curr = (!empty($fee_conv['value'] ?? null) && $fee_conv['value'] > 0) ? (float) $fee_conv['value'] : $fee_per_night;

        $commissioned_room_price = (float) \Drupal::service('sr.services')->calculateCommission('rategain', $price_in_user_curr);

        $discount_amount = static::sumOfferDiscount($rate['offers'] ?? []);
        $pre_discount_display = null;
        if ($discount_amount > 0) {
          $pre_discount_price = ($total_price + $discount_amount) / $nights;
          $conv_pre = \Drupal::service('currency_layer_integration.services')->CFConvertUserCurrency($native_currency, $pre_discount_price);
          $pre_discount_in_user_curr = (!empty($conv_pre['value']) && $conv_pre['value'] > 0) ? (float) $conv_pre['value'] : $pre_discount_price;
          $pre_discount_display = (float) \Drupal::service('sr.services')->calculateCommission('rategain', $pre_discount_in_user_curr) + $tax_in_user_curr + $fee_in_user_curr;
        }

        $entries[] = [
          'rate'          => $rate,
          'total_price'   => $total_price,
          'price'         => $price,
          'tax'           => $tax_per_night,
          'fee'           => $fee_per_night,
          'user_currency' => $user_currency,
          'room_user'     => $commissioned_room_price,
          'tax_user'      => $tax_in_user_curr,
          'fee_user'      => $fee_in_user_curr,
          'pre_discount_user' => $pre_discount_display,
        ];
      }

      $rates = [];
      foreach (static::groupRatesIntoOffers($entries, $occupancy) as $offer) {
        $room_count = count($offer);
        $first_rate = $offer[0]['rate'];
        $sum = fn(string $key) => array_sum(array_column($offer, $key));

        $display_price = ceil($sum('room_user') + $sum('tax_user') + $sum('fee_user'));
        $pre_discount_display_price = null;
        $savings_display = null;
        if (array_filter(array_column($offer, 'pre_discount_user'))) {
          $pre_discount_display_price = ceil(array_sum(array_map(
            fn($e) => $e['pre_discount_user'] ?? ($e['room_user'] + $e['tax_user'] + $e['fee_user']),
            $offer
          )));
          $savings_display = max(0, $pre_discount_display_price - $display_price);
        }

        $policies = static::sumCancellationPolicies(array_map(fn($e) => $e['rate']['cancellationPolicies'] ?? [], $offer));
        $needs_confirmation = (bool) array_filter($offer, fn($e) => ($e['rate']['rateType'] ?? '') !== 'BOOKABLE');
        $allotments = array_filter(array_map(fn($e) => $e['rate']['allotment'] ?? null, $offer), 'is_numeric');

        $room_selection = [];
        foreach ($offer as $index => $e) {
          $rate = $e['rate'];
          $room_selection[] = [
            'room_type_code'    => $product['roomCode'] ?? '',
            'rate_key'          => $rate['rateKey'] ?? '',
            'allocation_details' => $rate['allocationDetails'] ?? null,
            'adults'            => $rate['adults'] ?? 1,
            'children'          => $rate['children'] ?? 0,
            'child_ages'        => $occupancy[$index]['ages'] ?? [],
            'board_name'        => $rate['boardName'] ?? '',
            'room_rate'         => $e['price'],
          ];
        }

        $row_booking_param = $base_booking_param;
        $row_booking_param['rg_price'] = $sum('price');
        $row_booking_param['rg_currency'] = $native_currency;
        $row_booking_param['rg_tax'] = $sum('tax');
        $row_booking_param['rg_fee'] = $sum('fee');
        $row_booking_param['rg_cancellation'] = static::formatSingleRoomCancellation($policies, $sum('total_price'), $native_currency);
        $row_booking_param['rg_free_cancel_until'] = (string) (static::freeCancellationDeadline($policies) ?? '');
        $row_booking_param['rg_comments'] = trim($first_rate['rateComments'] ?? '');
        $row_booking_param['rg_room_name'] = $product['name'] ?? '';
        $row_booking_param['rg_room_selection'] = json_encode($room_selection);

        $rates[] = [
          'board_code'   => $first_rate['boardCode'] ?? '',
          'board_name'   => $first_rate['boardName'] ?? '',
          'rate_code'    => $first_rate['rateCode'] ?? '',
          'price'        => $display_price,
          'price_formatted' => number_format($display_price, 0),
          'pre_discount_price_formatted' => $pre_discount_display_price !== null ? number_format($pre_discount_display_price, 0) : null,
          'savings_formatted' => $savings_display !== null ? number_format($savings_display, 0) : null,
          'currency'     => $offer[0]['user_currency'],
          'has_tax'      => $sum('tax_user') > 0,
          'has_fee'      => $sum('fee_user') > 0,
          'price_room_formatted' => number_format($sum('room_user'), 2),
          'price_tax_formatted'  => $sum('tax_user') > 0 ? number_format($sum('tax_user'), 2) : null,
          'price_fee_formatted'  => $sum('fee_user') > 0 ? number_format($sum('fee_user'), 2) : null,
          'allotment'    => $allotments ? min($allotments) : null,
          'room_count'   => $room_count,
          'rooms_label'  => $room_count > 1 ? static::roomOccupancyLabel($room_selection) : '',
          'cancellation' => $row_booking_param['rg_cancellation'],
          'comments'     => trim($first_rate['rateComments'] ?? ''),
          'needs_confirmation' => $needs_confirmation,
          'link'         => \Drupal\Core\Url::fromRoute('sr.booking', array_map('urlencode', $row_booking_param), ['absolute' => TRUE])->toString(),
        ];
      }

      if (!empty($rates)) {
        $room_images = !empty($product['images']) ? array_values($product['images']) : $property_images;

        $rooms[] = [
          'name'        => $product['name'] ?? 'N/A',
          'room_code'   => $product['roomCode'] ?? '',
          'images'      => $room_images,
          'star_rating' => $star_rating,
          'address'     => $property_address,
          'facilities'  => $product['roomFacilities'] ?? [],
          'rates'       => $rates,
        ];
      }
    }

    return $rooms;
  }

  /**
   * Combines RateGain's per-room rates into bookable offers, one rate per
   * room in $occupancy (see splitOccupantsWithAges()).
   *
   * Only rates with the same rate code, board, rate type and cancellation
   * dates are combined, so one booking never mixes e.g. a Room Only room
   * with a Breakfast room. Each rate is used once; leftover rates that
   * cannot fill every room, or offers the hotel has too few rooms left
   * for, are dropped.
   */
  public static function groupRatesIntoOffers(array $entries, array $occupancy): array {
    $room_count = count($occupancy);
    if ($room_count <= 1) {
      return array_map(fn($entry) => [$entry], $entries);
    }

    $groups = [];
    foreach ($entries as $entry) {
      $rate = $entry['rate'];
      $key = implode('|', [
        $rate['rateCode'] ?? '',
        $rate['boardCode'] ?? '',
        $rate['rateType'] ?? '',
        json_encode(array_column($rate['cancellationPolicies'] ?? [], 'from')),
      ]);
      $groups[$key][] = $entry;
    }

    $offers = [];
    foreach ($groups as $group) {
      usort($group, fn($a, $b) => $a['price'] <=> $b['price']);
      while (TRUE) {
        $offer = [];
        $used = [];
        foreach ($occupancy as $index => $room) {
          foreach ($group as $position => $entry) {
            if (isset($used[$position])) {
              continue;
            }
            $rate = $entry['rate'];
            if ((int) ($rate['adults'] ?? $room['adults']) === $room['adults']
              && (int) ($rate['children'] ?? $room['children']) === $room['children']) {
              $offer[$index] = $entry;
              $used[$position] = TRUE;
              break;
            }
          }
          if (!isset($offer[$index])) {
            break 2;
          }
        }
        $group = array_values(array_diff_key($group, $used));

        $allotments = array_filter(array_map(fn($e) => $e['rate']['allotment'] ?? null, $offer), 'is_numeric');
        if ($allotments && min($allotments) < $room_count) {
          continue;
        }
        $offers[] = $offer;
      }
    }

    usort($offers, fn($a, $b) => array_sum(array_column($a, 'price')) <=> array_sum(array_column($b, 'price')));
    return $offers;
  }

  /**
   * Adds up the cancellation tiers of several rooms booked together, tier
   * by tier on the same 'from' date, so the fee shown covers every room.
   */
  public static function sumCancellationPolicies(array $room_policies): array {
    $combined = [];
    foreach ($room_policies as $policies) {
      foreach ($policies as $tier) {
        $key = ($tier['from'] ?? '') . '|' . ($tier['toDate'] ?? '');
        if (!isset($combined[$key])) {
          $combined[$key] = $tier;
          $combined[$key]['amount'] = 0.0;
        }
        $combined[$key]['amount'] += (float) ($tier['amount'] ?? 0);
      }
    }
    return array_values($combined);
  }

  /**
   * Guest-facing room split, e.g. "Room 1: 2 adults · Room 2: 2 adults, 1 child".
   */
  public static function roomOccupancyLabel(array $room_selection): string {
    $parts = [];
    foreach (array_values($room_selection) as $index => $room) {
      $adults = (int) ($room['adults'] ?? 1);
      $children = (int) ($room['children'] ?? 0);
      $label = 'Room ' . ($index + 1) . ': ' . $adults . ' ' . ($adults === 1 ? 'adult' : 'adults');
      if ($children > 0) {
        $label .= ', ' . $children . ' ' . ($children === 1 ? 'child' : 'children');
      }
      $parts[] = $label;
    }
    return implode(' · ', $parts);
  }

  /**
   * RateGain 'Children' entries for one room: each child's own age when the
   * room carries them (child_ages), else the single child_age, else 5.
   */
  private static function roomChildren(array $room): array {
    $count = (int) ($room['children'] ?? 0);
    $ages = array_values($room['child_ages'] ?? []);
    $children = [];
    for ($i = 0; $i < $count; $i++) {
      $children[] = [
        'type' => 'Child',
        'age'  => (int) ($ages[$i] ?? $room['child_age'] ?? 5),
      ];
    }
    return $children;
  }

  public static function preCheckReservation(array $params): array {
    try {
      $config = \Drupal::config('sr.settings');
      $guest = $params['guest'] ?? [];

      $guest_entry = [
        'FirstName'   => $guest['first_name'] ?? '',
        'LastName'    => $guest['last_name'] ?? '',
        'Primary'     => TRUE,
        'Email'       => $guest['email'] ?? '',
        'EmailType'   => 1,
        'ProfileType' => 1,
        'Phone'       => $guest['phone'] ?? '',
        'Line1'       => $guest['line1'] ?? '',
        'City'        => $guest['city'] ?? '',
        'StateCode'   => $guest['state_code'] ?? '',
        'CountryCode' => $guest['country_code'] ?? '',
        'PostalCode'  => $guest['postal_code'] ?? '',
      ];

      $room_selection = [];
      foreach ($params['room_selection'] ?? [] as $room) {
        $entry = [
          'RoomTypeCode'      => $room['room_type_code'] ?? '',
          'NumberOfRooms'     => 1,
          'NumberOfAdults'    => (int) ($room['adults'] ?? 1),
          'NumberOfChild'     => (int) ($room['children'] ?? 0),
          'RoomSelectionKey'  => $room['rate_key'] ?? '',
          'RoomRate'          => $room['room_rate'] ?? 0,
          'BoardName'         => $room['board_name'] ?? '',
          'Guest'             => [$guest_entry],
        ];
        if (!empty($room['allocation_details'])) {
          $entry['allocationDetails'] = $room['allocation_details'];
        }
        if ((int) ($room['children'] ?? 0) > 0) {
          $entry['Children'] = static::roomChildren($room);
        }
        $room_selection[] = $entry;
      }

      $payload = [
        'BookReservation' => [
          'ResStatus'      => 1,
          'propertyID'     => $params['property_id'] ?? '',
          'PropertyCode'   => $params['property_code'] ?? '',
          'BrandCode'      => $params['brand_code'] ?? '',
          'checkin'        => $params['checkin'] ?? '',
          'checkout'       => $params['checkout'] ?? '',
          'EchoToken'      => static::echoToken('precheck', $params),
          'CountryCode'    => $params['country_code'] ?? '',
          'Currency'       => $params['currency'] ?? 'USD',
          'RoomSelection'  => $room_selection,
        ],
      ];

      $body    = json_encode($payload);
      $request = new \GuzzleHttp\Psr7\Request(
        'POST',
        static::endpoint('precheckreservation'),
        [
          'ApiKey'       => $config->get('rategain_api_key')    ?? '',
          'ApiSecret'    => $config->get('rategain_api_secret') ?? '',
          'Content-Type' => 'application/json',
          'Accept'       => 'application/json, text/plain, */*',
        ],
        $body
      );

      $client   = static::client(['timeout' => 60, 'connect_timeout' => 20]);
      $response = $client->send($request);
      $data     = json_decode($response->getBody()->getContents(), TRUE);

      if (json_last_error() !== JSON_ERROR_NONE || empty($data['status'])) {
        \Drupal::logger('sr')->error('RateGain PreCheckReservation rejected: @r', ['@r' => json_encode($data)]);
        return ['success' => FALSE, 'response' => null, 'error' => $data['description'] ?? 'Rate could not be validated.'];
      }

      $precheck = $data['body']['preCheckResponse'] ?? null;
      if (empty($precheck['rooms'])) {
        return ['success' => FALSE, 'response' => $precheck, 'error' => 'This rate is no longer available.'];
      }

      $has_valid_rate = FALSE;
      foreach ($precheck['rooms'] as $room) {
        if (!empty($room['status']) && $room['status'] !== 'CONFIRMED') {
          continue;
        }
        foreach ($room['rates'] ?? [] as $rate) {
          if (!empty($rate['status']) && $rate['status'] !== 'Available') {
            continue;
          }
          if (is_numeric($rate['totalPrice'] ?? null)) {
            $has_valid_rate = TRUE;
          }
        }
      }

      if (!$has_valid_rate) {
        return ['success' => FALSE, 'response' => $precheck, 'error' => 'This rate is no longer available.'];
      }

      return ['success' => TRUE, 'response' => $precheck, 'error' => null];
    }
    catch (\GuzzleHttp\Exception\RequestException $e) {
      $body = $e->hasResponse() ? $e->getResponse()->getBody()->getContents() : $e->getMessage();
      \Drupal::logger('sr')->error('RateGain PreCheckReservation error: @msg', ['@msg' => $body]);
      return ['success' => FALSE, 'response' => null, 'error' => 'This rate could not be re-confirmed. Please choose another room.'];
    }
    catch (\Exception $e) {
      \Drupal::logger('sr')->error('RateGain PreCheckReservation error: @msg', ['@msg' => $e->getMessage()]);
      return ['success' => FALSE, 'response' => null, 'error' => 'This rate could not be re-confirmed. Please choose another room.'];
    }
  }

  public static function confirmedRoomSelection(array $precheck_response): array {
    $rooms = [];
    foreach ($precheck_response['rooms'] ?? [] as $room) {
      if (!empty($room['status']) && $room['status'] !== 'CONFIRMED') {
        continue;
      }
      foreach ($room['rates'] ?? [] as $rate) {
        if (!empty($rate['status']) && $rate['status'] !== 'Available') {
          continue;
        }
        if (!is_numeric($rate['totalPrice'] ?? null)) {
          continue;
        }
        $child_ages = explode(',', (string) ($rate['childrenAges'] ?? ''));
        $rooms[] = [
          'room_type_code'     => $room['RoomCode'] ?? '',
          'rate_key'           => $rate['rateKey'] ?? '',
          'allocation_details' => $rate['allocationDetails'] ?? '',
          'adults'             => (int) ($rate['adults'] ?? 1),
          'children'           => (int) ($rate['children'] ?? 0),
          'child_age'          => (int) ($child_ages[0] ?? 5),
          'child_ages'         => array_map('intval', array_filter(array_map('trim', $child_ages), 'is_numeric')),
          'board_name'         => $rate['boardName'] ?? '',
          'room_rate'          => (float) $rate['totalPrice'],
        ];
      }
    }
    return $rooms;
  }

  public static function commitReservation(array $params): array {
    try {
      $config = \Drupal::config('sr.settings');
      $guest = $params['guest'] ?? [];

      $guest_entry = [
        'FirstName'   => $guest['first_name'] ?? '',
        'LastName'    => $guest['last_name'] ?? '',
        'Primary'     => TRUE,
        'Email'       => $guest['email'] ?? '',
        'EmailType'   => 1,
        'ProfileType' => 1,
        'Phone'       => $guest['phone'] ?? '',
        'Line1'       => $guest['line1'] ?? '',
        'City'        => $guest['city'] ?? '',
        'StateCode'   => $guest['state_code'] ?? '',
        'CountryCode' => $guest['country_code'] ?? '',
        'PostalCode'  => $guest['postal_code'] ?? '',
      ];

      $room_selection = [];
      foreach ($params['room_selection'] ?? [] as $room) {
        $entry = [
          'RoomTypeCode'      => $room['room_type_code'] ?? '',
          'NumberOfRooms'     => 1,
          'NumberOfAdults'    => (int) ($room['adults'] ?? 1),
          'NumberOfChild'     => (int) ($room['children'] ?? 0),
          'RoomSelectionKey'  => $room['rate_key'] ?? '',
          'RoomRate'          => $room['room_rate'] ?? 0,
          'BoardName'         => $room['board_name'] ?? '',
          'Guest'             => [$guest_entry],
        ];
        if (!empty($room['allocation_details'])) {
          $entry['allocationDetails'] = $room['allocation_details'];
        }
        if ((int) ($room['children'] ?? 0) > 0) {
          $entry['Children'] = static::roomChildren($room);
        }
        if (!empty($room['comment'])) {
          $entry['Comment'] = $room['comment'];
        }
        if (!empty($room['special_request'])) {
          $entry['SpecialRequest'] = $room['special_request'];
        }
        $room_selection[] = $entry;
      }

      $timestamp = gmdate('Y-m-d\TH:i:s.v\Z');

      $book_reservation = [
        'ResStatus'        => $params['res_status'] ?? 1,
        'DemandBookingId'  => $params['demand_booking_id'] ?? '',
        'TimeStamp'        => $timestamp,
        'ReservationDate'  => $timestamp,
        'propertyID'       => $params['property_id'] ?? '',
        'PropertyCode'     => $params['property_code'] ?? '',
        'BrandCode'        => $params['brand_code'] ?? '',
        'checkin'          => $params['checkin'] ?? '',
        'checkout'         => $params['checkout'] ?? '',
        'EchoToken'        => static::echoToken('commit', $params),
        'CountryCode'      => $params['country_code'] ?? '',
        'Currency'         => $params['currency'] ?? 'USD',
        'BookingRate'      => $params['booking_rate'] ?? 0,
        'RoomSelection'    => $room_selection,
      ];
      if (isset($params['selling_rate'])) {
        $book_reservation['SellingRate'] = $params['selling_rate'];
      }

      $payload = ['BookReservation' => $book_reservation];

      $body    = json_encode($payload);
      \Drupal::logger('sr')->debug('RateGain CommitReservation request: @r', ['@r' => $body]);
      $request = new \GuzzleHttp\Psr7\Request(
        'POST',
        static::endpoint('commitreservation'),
        [
          'ApiKey'       => $config->get('rategain_api_key')    ?? '',
          'ApiSecret'    => $config->get('rategain_api_secret') ?? '',
          'Content-Type' => 'application/json',
          'Accept'       => 'application/json, text/plain, */*',
        ],
        $body
      );

      $client   = static::client(['timeout' => 60, 'connect_timeout' => 20]);
      $response = $client->send($request);
      $raw_body = $response->getBody()->getContents();
      $data     = json_decode($raw_body, TRUE);

      \Drupal::logger('sr')->debug('RateGain CommitReservation response: @r', ['@r' => $raw_body]);

      if (json_last_error() !== JSON_ERROR_NONE || empty($data['status'])) {
        \Drupal::logger('sr')->error('RateGain CommitReservation rejected: @r', ['@r' => json_encode($data)]);
        return ['success' => FALSE, 'response' => null, 'error' => $data['description'] ?? 'This reservation could not be confirmed.'];
      }

      $booking = $data['body']['booking'] ?? null;

      if (empty($booking['confirmationNumber'])) {
        \Drupal::logger('sr')->error('RateGain CommitReservation returned no confirmationNumber: @r', ['@r' => json_encode($data)]);
        return ['success' => FALSE, 'response' => null, 'error' => 'This reservation could not be confirmed.'];
      }

      return ['success' => TRUE, 'response' => $booking, 'error' => null];
    }
    catch (\GuzzleHttp\Exception\RequestException $e) {
      $body = $e->hasResponse() ? $e->getResponse()->getBody()->getContents() : $e->getMessage();
      \Drupal::logger('sr')->error('RateGain CommitReservation error: @msg', ['@msg' => $body]);
      return ['success' => FALSE, 'response' => null, 'error' => 'This reservation could not be confirmed.'];
    }
    catch (\Exception $e) {
      \Drupal::logger('sr')->error('RateGain CommitReservation error: @msg', ['@msg' => $e->getMessage()]);
      return ['success' => FALSE, 'response' => null, 'error' => 'This reservation could not be confirmed.'];
    }
  }

  public static function cancelReservation(array $params): array {
    try {
      $config = \Drupal::config('sr.settings');

      $payload = [
        'ConfirmationNumber' => $params['confirmation_number'] ?? '',
        'ReservationId'      => $params['reservation_id'] ?? '',
        'EchoToken'          => static::echoToken('cancel', $params),
        'PropertyId'         => $params['property_id'] ?? '',
        'PropertyCode'       => $params['property_code'] ?? '',
        'BrandCode'          => $params['brand_code'] ?? '',
        'TimeStamp'          => gmdate('Y-m-d\TH:i:s.v\Z'),
      ];
      if (!empty($params['demand_cancel_id'])) {
        $payload['DemandCancelId'] = $params['demand_cancel_id'];
      }

      $body    = json_encode($payload);
      $request = new \GuzzleHttp\Psr7\Request(
        'POST',
        static::endpoint('cancelreservation'),
        [
          'ApiKey'       => $config->get('rategain_api_key')    ?? '',
          'ApiSecret'    => $config->get('rategain_api_secret') ?? '',
          'Content-Type' => 'application/json',
          'Accept'       => 'application/json, text/plain, */*',
        ],
        $body
      );

      $client   = static::client(['timeout' => 60, 'connect_timeout' => 20]);
      $response = $client->send($request);
      $data     = json_decode($response->getBody()->getContents(), TRUE);

      if (json_last_error() !== JSON_ERROR_NONE || empty($data['status'])) {
        \Drupal::logger('sr')->error('RateGain CancelReservation rejected: @r', ['@r' => json_encode($data)]);
        return ['success' => FALSE, 'response' => null, 'error' => $data['description'] ?? 'This reservation could not be cancelled.'];
      }

      return ['success' => TRUE, 'response' => $data['body'] ?? null, 'error' => null];
    }
    catch (\GuzzleHttp\Exception\RequestException $e) {
      $body = $e->hasResponse() ? $e->getResponse()->getBody()->getContents() : $e->getMessage();
      \Drupal::logger('sr')->error('RateGain CancelReservation error: @msg', ['@msg' => $body]);
      return ['success' => FALSE, 'response' => null, 'error' => 'This reservation could not be cancelled.'];
    }
    catch (\Exception $e) {
      \Drupal::logger('sr')->error('RateGain CancelReservation error: @msg', ['@msg' => $e->getMessage()]);
      return ['success' => FALSE, 'response' => null, 'error' => 'This reservation could not be cancelled.'];
    }
  }

  private static function sumOfferDiscount(array $offers): float {
    $total = 0.0;
    foreach ($offers as $offer) {
      if (($offer['type'] ?? '') === 'Amount' && is_numeric($offer['value'] ?? null)) {
        $total += abs((float) $offer['value']);
      }
    }
    return $total;
  }

  private static function sumChargeClientAmounts(array $charges): array {
    $total = 0.0;
    $currency = null;
    foreach ($charges as $charge) {
      if (empty($charge['included']) && is_numeric($charge['clientAmount'] ?? null)) {
        $total += (float) $charge['clientAmount'];
        $currency = $currency ?? ($charge['clientCurrency'] ?? null);
      }
    }
    return ['total' => $total, 'currency' => $currency];
  }

  private static function isPayAtPropertyFee(string $rate_comments): bool {
    if ($rate_comments === '') {
      return FALSE;
    }
    $comments = strtolower($rate_comments);
    return str_contains($comments, 'payable at the property')
      || str_contains($comments, 'collected at the property');
  }

  /**
   * When cancelling a rate starts to cost money, as a Unix timestamp.
   *
   * NULL when a fee already applies now (a charged tier with no 'from'), or
   * when no charged tier exists at all, so there is no dated free window to
   * hold an unpaid reservation inside.
   */
  public static function freeCancellationDeadline(array $policies): ?int {
    $deadline = null;
    foreach ($policies as $tier) {
      if ((float) ($tier['amount'] ?? 0) < 0.01) {
        continue;
      }
      $from = !empty($tier['from']) ? strtotime($tier['from']) : FALSE;
      if ($from === FALSE) {
        return null;
      }
      $deadline = $deadline === null ? $from : min($deadline, $from);
    }
    return $deadline;
  }

  /**
   * Earliest free-cancellation deadline across every rate of a PreCheck or
   * CommitReservation 'rooms' list; NULL if any rate has none.
   */
  public static function roomsFreeCancellationDeadline(array $rooms): ?int {
    $deadline = null;
    foreach ($rooms as $room) {
      foreach ($room['rates'] ?? [] as $rate) {
        $rate_deadline = static::freeCancellationDeadline($rate['cancellationPolicies'] ?? []);
        if ($rate_deadline === null) {
          return null;
        }
        $deadline = $deadline === null ? $rate_deadline : min($deadline, $rate_deadline);
      }
    }
    return $deadline;
  }

  /**
   * When an unpaid (reserved_unpaid) RateGain booking must be paid by,
   * after which sr_paytabs_cron() auto-cancels it.
   *
   * That is RATEGAIN_UNPAID_CANCEL_LEAD_DAYS before free cancellation ends.
   * Bookings reserved under the old fixed rule (no deadline stored on
   * field_extra) keep the 30-days-before-arrival date their emails already
   * quoted, moved earlier only if their stored RateGain policies need it.
   */
  public static function unpaidReservationDueTime($booking): ?int {
    $extra = json_decode($booking->get('field_extra')->value ?? '', TRUE) ?: [];

    $lead = \Drupal\sr\Form\BookingForm::RATEGAIN_UNPAID_CANCEL_LEAD_DAYS * 86400;
    if (!empty($extra['rategain_free_cancel_until'])) {
      return (int) $extra['rategain_free_cancel_until'] - $lead;
    }

    $due_times = [];
    $from_date = $booking->get('field_from_date')->value;
    if (!empty($from_date)) {
      $due_times[] = strtotime($from_date) - (30 * 86400);
    }
    $rooms = $extra['rategain_commit']['hotel']['rooms'] ?? $extra['rategain_precheck']['rooms'] ?? [];
    $deadline = $rooms ? static::roomsFreeCancellationDeadline($rooms) : null;
    if ($deadline !== null) {
      $due_times[] = $deadline - $lead;
    }
    return $due_times ? min($due_times) : null;
  }

  public static function formatSingleRoomCancellation(array $policies, float $total_price, string $native_currency = 'USD'): string {
    if (empty($policies)) {
      return '';
    }

    usort($policies, function ($a, $b) {
      $from_a = !empty($a['from']) ? strtotime($a['from']) : -PHP_INT_MAX;
      $from_b = !empty($b['from']) ? strtotime($b['from']) : -PHP_INT_MAX;
      return $from_a <=> $from_b;
    });

    $now = \Drupal::time()->getRequestTime();
    $current_tier = null;
    $next_tier = null;

    foreach ($policies as $tier) {
      $from = !empty($tier['from']) ? strtotime($tier['from']) : null;
      $to   = !empty($tier['toDate']) ? strtotime($tier['toDate']) : null;

      if (($from === null || $from <= $now) && ($to === null || $to >= $now)) {
        $current_tier = $tier;
      }
      elseif ($from !== null && $from > $now && $next_tier === null) {
        $next_tier = $tier;
      }
    }

    if ($current_tier === null) {
      $free_until = static::formatLocalDate($policies[0]['from'] ?? null);
      return $free_until !== '' ? "Free cancellation until {$free_until}" : 'Free cancellation';
    }

    $current_amount = (float) ($current_tier['amount'] ?? 0);

    if ($current_amount < 0.01) {
      $free_until = static::formatLocalDate($next_tier['from'] ?? $current_tier['toDate'] ?? null);
      return $free_until !== '' ? "Free cancellation until {$free_until}" : 'Free cancellation';
    }

    $is_full_penalty = $total_price > 0 && abs($current_amount - $total_price) < 0.01;

    if ($is_full_penalty && $next_tier === null) {
      return 'Non-refundable';
    }

    $conv_curr = \Drupal::service('currency_layer_integration.services')->CFConvertUserCurrency($native_currency, $current_amount);
    $curr_amount_val = (!empty($conv_curr['value']) && $conv_curr['value'] > 0) ? $conv_curr['value'] : $current_amount;
    $user_curr = (!empty($conv_curr['to'])) ? $conv_curr['to'] : $native_currency;
    $curr_prefix = ($user_curr === 'USD') ? '$' : ($user_curr . ' ');

    if ($next_tier !== null) {
      $next_amount = (float) ($next_tier['amount'] ?? 0);
      $conv_next = \Drupal::service('currency_layer_integration.services')->CFConvertUserCurrency($native_currency, $next_amount);
      $next_amount_val = (!empty($conv_next['value']) && $conv_next['value'] > 0) ? $conv_next['value'] : $next_amount;
      return 'Cancel now for a ' . $curr_prefix . number_format(ceil($curr_amount_val), 0)
        . ' fee — increases to ' . $curr_prefix . number_format(ceil($next_amount_val), 0)
        . ' after ' . static::formatLocalDate($next_tier['from']);
    }

    return 'Cancel now for a ' . $curr_prefix . number_format(ceil($curr_amount_val), 0) . ' fee';
  }

  private static function formatLocalDate(?string $iso_date): string {
    if (empty($iso_date)) {
      return '';
    }
    try {
      return (new \DateTime($iso_date))->format('M j');
    }
    catch (\Exception $e) {
      return '';
    }
  }

}
