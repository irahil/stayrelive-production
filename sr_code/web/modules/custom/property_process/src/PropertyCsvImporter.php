<?php

namespace Drupal\property_process;

use Drupal\common_utilities\Utilities\commonUtil;

/**
 * Imports a Propertyfile's CSV into property and room nodes.
 *
 * Shared by the upload form (Batch API, runs right after upload) and the
 * `drush property:import` command, so both import a file the same way.
 */
class PropertyCsvImporter {

  /**
   * Properties (CSV row groups) imported per batch request.
   */
  const GROUPS_PER_BATCH = 10;

  /**
   * CSV columns that describe the property. All are required.
   */
  const PROPERTY_COLUMNS = [
    'Property type',
    'Property name',
    'Town City',
    'Property Description',
    'Address',
    'Country',
    'Latitude',
    'Longitude',
    'Street Name',
  ];

  /**
   * CSV columns that describe the room. All are required.
   */
  const ROOM_COLUMNS = [
    'Total Bedrooms',
    'Price',
    'Currency Code',
    'Room Description',
  ];

  /**
   * Optional property columns that name a taxonomy term: column => [field, vocabulary].
   */
  const PROPERTY_TERM_COLUMNS = [
    'Category' => ['field_category', 'property_category'],
    'Transaction Type' => ['field_transaction_type', 'transaction_'],
    'Rental Term' => ['field_rental_term', 'rental_term'],
    'Availability Status' => ['field_status', 'availability_status'],
    'Furnishing Status' => ['field_furnishing_status', 'furnished_status'],
  ];

  /**
   * Optional CSV columns. They may be blank or left out of the header; a
   * value that can't be used is ignored with a warning.
   */
  const OPTIONAL_COLUMNS = [
    // Property.
    'Category',
    'Town',
    'Property Number',
    'Postal Code',
    'Transaction Type',
    'Rental Term',
    'Availability Status',
    'Furnishing Status',
    'Bills Included',
    'Property Images',
    // Room.
    'Total Bathrooms',
    'Total Living Rooms',
    'Pricing Frequency',
    'Deposit',
    'Available From',
    'Amenities',
    'Room Images',
  ];

  /**
   * Returns an empty results array for one file's import.
   */
  public static function newResults(): array {
    return [
      'fatal' => NULL,
      'errors' => [],
      'warnings' => [],
      'properties_inserted' => 0,
      'properties_updated' => 0,
      'rooms_inserted' => 0,
      'rooms_updated' => 0,
      // Nodes this import created or updated, for publishing them later.
      'property_nids' => [],
      'room_nids' => [],
    ];
  }

  /**
   * Marks a Propertyfile as "processing" so no other run imports it too.
   *
   * @return bool
   *   TRUE if this run now owns the file, FALSE if it is not "uploaded" any
   *   more (already imported, or another run is importing it right now).
   */
  public static function claim($entity): bool {
    $lock = \Drupal::lock();
    $lock_name = 'propertyfile_import:' . $entity->id();
    if (!$lock->acquire($lock_name)) {
      return FALSE;
    }

    // Re-read from the database: another run may have claimed it already.
    $fresh = \Drupal::entityTypeManager()->getStorage('propertyfile')->loadUnchanged($entity->id());
    $claimed = $fresh && $fresh->get('file_status')->value === 'uploaded';
    if ($claimed) {
      $fresh->set('file_status', 'processing');
      $fresh->save();
    }

    $lock->release($lock_name);
    return $claimed;
  }

  /**
   * Reads a Propertyfile's CSV, validates every row and groups rows by property.
   *
   * Nothing is saved here. Rows with problems are left out and reported with
   * the reason, so importGroup() only receives data that can be imported.
   *
   * @return array
   *   - fatal: message if the whole file can't be imported, else NULL.
   *   - errors: rows (or rooms) that were skipped, with the reason.
   *   - warnings: rows imported with something ignored, with the reason.
   *   - vendor_name: the vendor's name, stored on every node.
   *   - groups: property data + its rooms, keyed by property reference id.
   */
  public static function readFile($entity): array {
    $parsed = ['fatal' => NULL, 'errors' => [], 'warnings' => [], 'vendor_name' => '', 'groups' => []];

    $id = $entity->id();
    $file = $entity->get('file')->entity;
    $vendor_id = $entity->get('vendor_id')->value;

    if (empty($vendor_id) || $vendor_id <= 0) {
      $parsed['fatal'] = "Vendor ID is not set for entity ID: " . $id;
      return $parsed;
    }

    if (!$file) {
      $parsed['fatal'] = "No file attached for entity ID: " . $id;
      return $parsed;
    }

    $file_path = \Drupal::service('file_system')->realpath($file->getFileUri());
    if (!$file_path || !file_exists($file_path)) {
      $parsed['fatal'] = "File not found: " . $file->getFileUri();
      return $parsed;
    }

    if (($handle = fopen($file_path, 'r')) === FALSE) {
      $parsed['fatal'] = "Cannot open file: " . $file_path;
      return $parsed;
    }

    // Read the header row.
    $header = fgetcsv($handle);
    if (!$header || !array_filter($header)) {
      fclose($handle);
      $parsed['fatal'] = "The CSV file is empty or has no header row.";
      return $parsed;
    }
    // Excel saves "CSV UTF-8" with a byte order mark before the first column
    // name, which would otherwise make that column look missing.
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
    $header = array_map('trim', $header);

    $missing = array_diff(array_merge(static::PROPERTY_COLUMNS, static::ROOM_COLUMNS), $header);
    if ($missing) {
      fclose($handle);
      $parsed['fatal'] = "The CSV header is missing these columns: " . implode(', ', $missing)
        . ". Column names must match the sample CSV exactly.";
      return $parsed;
    }

    // Usually a misspelt optional column, which would otherwise be ignored silently.
    $unknown = array_diff(array_filter($header), static::PROPERTY_COLUMNS, static::ROOM_COLUMNS, static::OPTIONAL_COLUMNS);
    if ($unknown) {
      $parsed['warnings'][] = "Header: these columns are not recognised and were ignored – " . implode(', ', $unknown)
        . ". Column names must match the sample CSV exactly.";
    }
    $blank_optional = array_fill_keys(static::OPTIONAL_COLUMNS, '');

    $vendor_name = commonUtil::getVendorNameById($vendor_id);
    $parsed['vendor_name'] = $vendor_name;

    $row_index = 0;
    $node_content = [];
    // Which row first used each bedroom count, per property.
    $seen_bedrooms = [];

    while (($row = fgetcsv($handle)) !== FALSE) {
      $row_index++;

      // Skip empty rows.
      if (empty(array_filter($row))) {
        continue;
      }

      // Ensure row and header have same number of columns.
      if (count($header) !== count($row)) {
        $parsed['errors'][] = "Row $row_index: skipped – it has " . count($row) . " columns but the header has " . count($header)
          . ". Check for a missing comma or a value containing a comma that is not in double quotes.";
        continue;
      }

      // Map row values to column names.
      $row_data = array_map('trim', array_combine($header, $row)) + $blank_optional;
      $label = "Row $row_index" . ($row_data['Property name'] !== '' ? " (" . $row_data['Property name'] . ")" : '');

      $property_problems = static::emptyColumns($row_data, static::PROPERTY_COLUMNS);
      $room_problems = static::emptyColumns($row_data, static::ROOM_COLUMNS);

      // Property lookups and checks.
      $property_type_id = NULL;
      if ($row_data['Property type'] !== '') {
        $property_type_id = commonUtil::getTermIdByName($row_data['Property type'], 'property_type');
        if (!$property_type_id) {
          $property_problems[] = "Property type '" . $row_data['Property type'] . "' not found";
        }
      }

      // Look the city up without creating it, so a typo can't add a fake city.
      $town_city_id = NULL;
      if ($row_data['Town City'] !== '') {
        $town_city_id = commonUtil::getTermIdByName($row_data['Town City'], 'town_city');
        if (!$town_city_id) {
          $property_problems[] = "Town City '" . $row_data['Town City'] . "' not found";
        }
      }

      $country_id = NULL;
      if ($row_data['Country'] !== '') {
        $country_code = commonUtil::getCountryIso2Code($row_data['Country']);
        $country_id = $country_code ? commonUtil::getTermIdByName($country_code, 'country') : NULL;
        if (!$country_id) {
          $property_problems[] = "Country '" . $row_data['Country'] . "' not recognised (use the full English name, e.g. United Arab Emirates)";
        }
      }

      foreach (['Latitude' => 90, 'Longitude' => 180] as $column => $limit) {
        $value = $row_data[$column];
        if ($value !== '' && (!is_numeric($value) || abs((float) $value) > $limit)) {
          $property_problems[] = "$column '$value' is not a valid number between -$limit and $limit";
        }
      }

      if ($property_problems) {
        $parsed['errors'][] = "$label: skipped – " . implode('; ', array_merge($property_problems, $room_problems)) . ".";
        continue;
      }

      // Room lookups and checks.
      $bedrooms = $row_data['Total Bedrooms'];
      if ($bedrooms !== '' && !static::isAllowedValue('field_total_bedrooms', $bedrooms)) {
        $room_problems[] = "Total Bedrooms '$bedrooms' must be one of " . implode(', ', array_keys(static::allowedValues('field_total_bedrooms')));
      }

      $price = $row_data['Price'];
      if ($price !== '' && (!is_numeric($price) || $price < 0)) {
        $room_problems[] = "Price '$price' is not a valid amount";
      }

      $currency_id = NULL;
      if ($row_data['Currency Code'] !== '') {
        $currency_id = commonUtil::getTermIdByName($row_data['Currency Code'], 'currency');
        if (!$currency_id) {
          $room_problems[] = "Currency Code '" . $row_data['Currency Code'] . "' not found";
        }
      }

      $property_reference_id = commonUtil::generate_property_id($row_data['Property name'], $row_data['Latitude'], $row_data['Longitude']);

      // Rooms are matched on bedroom count, so a second room with the same
      // count in one file would overwrite the first.
      if (!$room_problems && isset($seen_bedrooms[$property_reference_id][$bedrooms])) {
        $room_problems[] = "row " . $seen_bedrooms[$property_reference_id][$bedrooms]
          . " already has a $bedrooms bedroom room for this property";
      }

      $arr_property_data = [];
      $arr_property_data['row_index'] = $row_index;
      $arr_property_data['field_property_source'] = $vendor_name;
      $arr_property_data['field_property_type'] = $property_type_id;
      $arr_property_data['title'] = $row_data['Property name'];
      $arr_property_data['field_town_city'] = $town_city_id;
      $arr_property_data['field_description'] = $row_data['Property Description'];
      $arr_property_data['field_display_address'] = $row_data['Address'];
      $arr_property_data['field_location_country_code'] = $country_id;
      $arr_property_data['field_location_coords_latitude'] = $row_data['Latitude'];
      $arr_property_data['field_location_coords_longitude'] = $row_data['Longitude'];
      $arr_property_data['field_street_name'] = $row_data['Street Name'];
      $arr_property_data['field_reference_id'] = $property_reference_id;
      $arr_property_data['field_available_from'] = date('Y-m-d', time());

      // Optional property columns.
      $property_warnings = [];
      foreach (static::PROPERTY_TERM_COLUMNS as $column => [$field, $vocabulary]) {
        if ($row_data[$column] !== '') {
          $term_id = static::termId($row_data[$column], $vocabulary);
          if ($term_id) {
            $arr_property_data[$field] = $term_id;
          }
          else {
            $property_warnings[] = "$column '" . $row_data[$column] . "' not found";
          }
        }
      }
      $arr_property_data['field_location_town'] = $row_data['Town'];
      $arr_property_data['field_property_number'] = $row_data['Property Number'];
      if ($row_data['Postal Code'] !== '') {
        if (ctype_digit($row_data['Postal Code'])) {
          $arr_property_data['field_location_postal_code'] = $row_data['Postal Code'];
        }
        else {
          $property_warnings[] = "Postal Code '" . $row_data['Postal Code'] . "' must be digits only";
        }
      }
      if ($row_data['Bills Included'] !== '') {
        $bills = static::listValues('field_bills_included', $row_data['Bills Included'], $unknown_bills);
        if ($bills) {
          $arr_property_data['field_bills_included'] = $bills;
        }
        if ($unknown_bills) {
          $property_warnings[] = "Bills Included '" . implode(', ', $unknown_bills) . "' not recognised (use "
            . implode(', ', static::allowedValues('field_bills_included')) . ")";
        }
      }
      if ($row_data['Property Images'] !== '') {
        $arr_property_data['field_media'] = static::media($row_data['Property Images'], $bad_urls);
        if ($bad_urls) {
          $property_warnings[] = "Property Images: not valid image URLs – " . implode(', ', $bad_urls);
        }
      }
      if ($property_warnings) {
        $parsed['warnings'][] = "$label: ignored – " . implode('; ', $property_warnings) . ".";
      }

      // The property is imported even if this row's room is skipped.
      $node_content[$property_reference_id]['property_data'] = $arr_property_data;
      $node_content[$property_reference_id] += ['room_data' => []];

      if ($room_problems) {
        $parsed['errors'][] = "$label: room skipped – " . implode('; ', $room_problems) . ".";
        continue;
      }
      $seen_bedrooms[$property_reference_id][$bedrooms] = $row_index;

      $arr_amenities_term_ids = [];
      $unknown_amenities = [];
      foreach (array_map('trim', explode(',', $row_data['Amenities'] ?? '')) as $amenities_term_name) {
        if ($amenities_term_name !== '') {
          $term_id = commonUtil::getTermIdByName($amenities_term_name, 'amenities');
          if ($term_id) {
            $arr_amenities_term_ids[] = ['target_id' => $term_id];
          }
          else {
            $unknown_amenities[] = $amenities_term_name;
          }
        }
      }
      $room_warnings = [];
      if ($unknown_amenities) {
        $room_warnings[] = "unknown amenities " . implode(', ', $unknown_amenities);
      }

      // Optional room columns.
      $optional_room_data = [];
      foreach (['Total Bathrooms' => 'field_total_bathrooms', 'Total Living Rooms' => 'field_total_living_rooms'] as $column => $field) {
        if ($row_data[$column] !== '') {
          if (static::isAllowedValue($field, $row_data[$column])) {
            $optional_room_data[$field] = $row_data[$column];
          }
          else {
            $room_warnings[] = "$column '" . $row_data[$column] . "' must be one of " . implode(', ', array_keys(static::allowedValues($field)));
          }
        }
      }
      if ($row_data['Pricing Frequency'] !== '') {
        $term_id = static::termId($row_data['Pricing Frequency'], 'pricing_frequency');
        if ($term_id) {
          $optional_room_data['field_pricing_frequency'] = $term_id;
        }
        else {
          $room_warnings[] = "Pricing Frequency '" . $row_data['Pricing Frequency'] . "' not found";
        }
      }
      if ($row_data['Deposit'] !== '') {
        if (ctype_digit($row_data['Deposit'])) {
          $optional_room_data['field_deposit'] = $row_data['Deposit'];
        }
        else {
          $room_warnings[] = "Deposit '" . $row_data['Deposit'] . "' must be a whole number";
        }
      }
      $available_from = date('Y-m-d', time());
      if ($row_data['Available From'] !== '') {
        $date = \DateTime::createFromFormat('!Y-m-d', $row_data['Available From']);
        if ($date && $date->format('Y-m-d') === $row_data['Available From']) {
          $available_from = $row_data['Available From'];
        }
        else {
          $room_warnings[] = "Available From '" . $row_data['Available From'] . "' must be a date like 2026-12-31 (today used)";
        }
      }
      if ($row_data['Room Images'] !== '') {
        $optional_room_data['field_media'] = static::media($row_data['Room Images'], $bad_urls);
        if ($bad_urls) {
          $room_warnings[] = "Room Images: not valid image URLs – " . implode(', ', $bad_urls);
        }
      }
      if ($room_warnings) {
        $parsed['warnings'][] = "$label: room imported, but ignored – " . implode('; ', $room_warnings) . ".";
      }

      // Room data
      $arr_room_data = [];
      $arr_room_data['room_row_index'] = $row_index;
      $arr_room_data['title'] = $bedrooms . " bedroom, " . $row_data['Property name'];
      $arr_room_data['field_price'] = $price;
      $arr_room_data['field_has_price'] = $price > 0 ? 1 : 0;
      $arr_room_data['field_total_bedrooms'] = $bedrooms;
      $arr_room_data['field_currency_code'] = $currency_id;
      $arr_room_data['field_available_from'] = $available_from;
      $arr_room_data['field_room_description'] = $row_data['Room Description'];
      $arr_room_data['field_amenities'] = $arr_amenities_term_ids;

      $node_content[$property_reference_id]['room_data'][] = $arr_room_data + $optional_room_data;
    }
    fclose($handle);

    if (!$node_content && !$parsed['errors']) {
      $parsed['fatal'] = "The CSV has a header row but no property rows.";
    }

    $parsed['groups'] = $node_content;
    return $parsed;
  }

  /**
   * Returns "<column> is empty" for each of $columns that is blank in the row.
   */
  protected static function emptyColumns(array $row_data, array $columns): array {
    $problems = [];
    foreach ($columns as $column) {
      if (($row_data[$column] ?? '') === '') {
        $problems[] = "$column is empty";
      }
    }
    return $problems;
  }

  /**
   * Looks a term up by name, also trying spaces as underscores ("per night"
   * finds "per_night"), as many of these vocabularies use machine-style names.
   */
  protected static function termId(string $name, string $vocabulary): ?int {
    return commonUtil::getTermIdByName($name, $vocabulary)
      ?? commonUtil::getTermIdByName(str_replace(' ', '_', $name), $vocabulary);
  }

  /**
   * Returns a list field's allowed values (key => label) on property nodes.
   */
  protected static function allowedValues(string $field): array {
    static $cache = [];
    if (!isset($cache[$field])) {
      $definitions = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions('node');
      $cache[$field] = $definitions[$field]->getSetting('allowed_values') ?? [];
    }
    return $cache[$field];
  }

  /**
   * Whether $value is one of a list field's allowed keys.
   */
  protected static function isAllowedValue(string $field, string $value): bool {
    return array_key_exists($value, static::allowedValues($field));
  }

  /**
   * Turns a comma-separated cell into list field items.
   *
   * Each name may be the allowed key or its label, in any case.
   *
   * @param array|null $unknown
   *   Set to the names that matched nothing.
   */
  protected static function listValues(string $field, string $cell, ?array &$unknown): array {
    $lookup = [];
    foreach (static::allowedValues($field) as $key => $label) {
      $lookup[mb_strtolower((string) $key)] = $key;
      $lookup[mb_strtolower((string) $label)] = $key;
    }

    $items = [];
    $unknown = [];
    foreach (array_filter(array_map('trim', explode(',', $cell)), 'strlen') as $name) {
      if (isset($lookup[mb_strtolower($name)])) {
        $items[$lookup[mb_strtolower($name)]] = ['value' => $lookup[mb_strtolower($name)]];
      }
      else {
        $unknown[] = $name;
      }
    }
    return array_values($items);
  }

  /**
   * Turns a comma-separated list of image URLs into a field_media value.
   *
   * Uses the serialized format the rest of the site reads (see
   * PropertyDetailsForm).
   *
   * @param array|null $bad
   *   Set to the entries that are not http(s) URLs.
   *
   * @return string
   *   The serialized list, or '' if no URL was valid.
   */
  protected static function media(string $cell, ?array &$bad): string {
    $media = [];
    $bad = [];
    foreach (array_filter(array_map('trim', explode(',', $cell)), 'strlen') as $url) {
      if (filter_var($url, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $url)) {
        $media[] = ['type' => 'image', 'url' => $url];
      }
      else {
        $bad[] = $url;
      }
    }
    return $media ? serialize($media) : '';
  }

  /**
   * Creates or updates one property and its rooms.
   *
   * @param array $content
   *   One entry of readFile()'s groups (already validated).
   * @param string $vendor_name
   *   The vendor's name.
   * @param array $results
   *   Results array (see newResults()), updated in place.
   */
  public static function importGroup(array $content, string $vendor_name, array &$results): void {
    $logger = \Drupal::logger('property_process');
    unset($content['property_data']['row_index']);

    $obj_property_import = new propertyImport();
    $result = $obj_property_import->createProperty($content['property_data']);

    if ($result[1]) {
      $results['properties_inserted']++;
      $logger->notice('Inserted Property Node ID: @nid Property ID: @ref', ['@nid' => $result[0], '@ref' => $result[2]]);
    }
    else {
      $results['properties_updated']++;
      $logger->notice('Updated Property Node ID: @nid Property ID: @ref', ['@nid' => $result[0], '@ref' => $result[2]]);
    }
    $parent_id = $result[0];
    $results['property_nids'][] = $parent_id;

    foreach ($content['room_data'] as $room) {
      unset($room['room_row_index']);
      $room['field_parent_id'] = $parent_id;
      $room['field_property_source'] = $vendor_name;

      $result = $obj_property_import->createRoom($room);
      $results['room_nids'][] = $result[0];

      if ($result[1]) {
        $results['rooms_inserted']++;
        $logger->notice('Inserted Room Node ID: @nid Property ID: @ref', ['@nid' => $result[0], '@ref' => $result[2]]);
      }
      else {
        $results['rooms_updated']++;
        $logger->notice('Updated Room Node ID: @nid Property ID: @ref', ['@nid' => $result[0], '@ref' => $result[2]]);
      }
    }
  }

  /**
   * Writes the import outcome onto the Propertyfile.
   *
   * @return string
   *   The final file_status.
   */
  public static function finish($entity, array $results): string {
    if ($results['fatal']) {
      $file_status = 'error';
      $error = $results['fatal'];
    }
    else {
      $file_status = $results['errors'] ? 'completed with error' : 'completed';
      $warnings = array_map(fn($w) => "Warning: $w", $results['warnings']);
      $error = implode("\n", array_merge($results['errors'], $warnings));
    }

    $entity->set('file_status', $file_status);
    $entity->set('error', trim($error));
    $entity->set('info', json_encode([
      'property_nids' => array_values(array_unique($results['property_nids'])),
      'room_nids' => array_values(array_unique($results['room_nids'])),
    ]));
    $entity->save();

    \Drupal::logger('property_process')->notice('Entity ID: @id File status updated to "@status"', [
      '@id' => $entity->id(),
      '@status' => $file_status,
    ]);

    return $file_status;
  }

  /**
   * Returns the node IDs a Propertyfile's import created or updated.
   *
   * @return array
   *   ['property_nids' => int[], 'room_nids' => int[]], empty lists if the
   *   file has not been imported (or was imported before IDs were recorded).
   */
  public static function importedNids($entity): array {
    $info = json_decode((string) $entity->get('info')->value, TRUE);
    return [
      'property_nids' => $info['property_nids'] ?? [],
      'room_nids' => $info['room_nids'] ?? [],
    ];
  }

  /**
   * Imports a whole Propertyfile in one go (used by Drush).
   *
   * @return array|null
   *   The results, or NULL if the file was not "uploaded" any more.
   */
  public static function importFile($entity): ?array {
    if (!static::claim($entity)) {
      return NULL;
    }

    $results = static::newResults();
    $parsed = static::readFile($entity);
    $results['fatal'] = $parsed['fatal'];
    $results['errors'] = $parsed['errors'];
    $results['warnings'] = $parsed['warnings'];

    if (!$parsed['fatal']) {
      foreach ($parsed['groups'] as $content) {
        static::importGroup($content, $parsed['vendor_name'], $results);
      }
    }

    $results['file_status'] = static::finish($entity, $results);
    return $results;
  }

  /**
   * Builds the batch that imports a Propertyfile right after upload.
   */
  public static function batch($propertyfile_id): array {
    return [
      'title' => t('Importing properties'),
      'init_message' => t('Reading the CSV file…'),
      // The single operation reports its own progress via $context['message'].
      'progress_message' => '',
      'error_message' => t('The import stopped because of an error.'),
      'operations' => [
        [[static::class, 'batchImport'], [$propertyfile_id]],
      ],
      'finished' => [static::class, 'batchFinished'],
    ];
  }

  /**
   * Batch operation: imports GROUPS_PER_BATCH properties per request.
   */
  public static function batchImport($propertyfile_id, &$context): void {
    $entity = \Drupal::entityTypeManager()->getStorage('propertyfile')->load($propertyfile_id);

    // First request: claim the file and read the CSV.
    if (!isset($context['sandbox']['groups'])) {
      $context['results'] = static::newResults();
      $context['results']['propertyfile_id'] = $propertyfile_id;

      if (!$entity || !static::claim($entity)) {
        $context['results']['not_claimed'] = TRUE;
        $context['finished'] = 1;
        return;
      }

      $parsed = static::readFile($entity);
      $context['results']['fatal'] = $parsed['fatal'];
      $context['results']['errors'] = $parsed['errors'];
      $context['results']['warnings'] = $parsed['warnings'];
      $context['sandbox']['groups'] = array_values($parsed['groups']);
      $context['sandbox']['vendor_name'] = $parsed['vendor_name'];
      $context['sandbox']['position'] = 0;

      if ($parsed['fatal'] || !$parsed['groups']) {
        $context['finished'] = 1;
        return;
      }
    }

    $total = count($context['sandbox']['groups']);
    $slice = array_slice($context['sandbox']['groups'], $context['sandbox']['position'], static::GROUPS_PER_BATCH);
    foreach ($slice as $content) {
      static::importGroup($content, $context['sandbox']['vendor_name'], $context['results']);
      $context['sandbox']['position']++;
    }

    $context['message'] = t('Imported @done of @total properties.', [
      '@done' => $context['sandbox']['position'],
      '@total' => $total,
    ]);
    $context['finished'] = $context['sandbox']['position'] / $total;
  }

  /**
   * Batch finished callback: saves the outcome and tells the admin.
   */
  public static function batchFinished($success, $results, $operations): void {
    $messenger = \Drupal::messenger();

    if (!empty($results['not_claimed'])) {
      $messenger->addWarning(t('This file was not imported: it is already being imported or has already been imported.'));
      return;
    }

    $entity = !empty($results['propertyfile_id'])
      ? \Drupal::entityTypeManager()->getStorage('propertyfile')->load($results['propertyfile_id'])
      : NULL;
    if (!$entity) {
      $messenger->addError(t('The import stopped before it started.'));
      return;
    }

    if (!$success) {
      // A PHP error ended the batch early; don't leave the file "processing".
      $results['fatal'] = 'The import stopped part-way because of an error. Rows imported before that were saved. Set File Status back to "uploaded" to import it again.';
    }

    $file_status = static::finish($entity, $results);

    if ($file_status === 'error') {
      $messenger->addError(t('Import failed: @error', ['@error' => $results['fatal']]));
      return;
    }

    $messenger->addStatus(t('Import finished: @pi properties added, @pu updated; @ri rooms added, @ru updated.', [
      '@pi' => $results['properties_inserted'],
      '@pu' => $results['properties_updated'],
      '@ri' => $results['rooms_inserted'],
      '@ru' => $results['rooms_updated'],
    ]));
    $problems = array_merge($results['errors'], array_map(fn($w) => "Warning: $w", $results['warnings']));
    foreach (array_slice($problems, 0, 10) as $problem) {
      $messenger->addWarning($problem);
    }
    if (count($problems) > 10) {
      $messenger->addWarning(t('…and @count more. The Error column in the file list has the full list.', [
        '@count' => count($problems) - 10,
      ]));
    }
  }

}
