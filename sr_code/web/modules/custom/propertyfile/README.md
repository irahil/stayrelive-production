# Propertyfile: bulk property import from CSV

A **Propertyfile** is one CSV upload of properties from a vendor. Admins upload
the CSV, a Drush command picks it up, and each row becomes (or updates) a
property node and its room node. The Propertyfile entity keeps a record of the
upload: who sent it, which vendor it came from, and how the import went.

Admin listing: **Content → Propertyfiles** (`/admin/content/propertyfile`)

## How it works

```
Admin uploads CSV                    Drush command (run by cron/by hand)
/inventory-management/property/upload        drush property:import
        │                                            │
        ▼                                            ▼
 CSV is moved to                          loads every Propertyfile with
 private://property_upload/{vendor_id}/   status = Enabled AND
 Propertyfile is created with             file_status = "uploaded"
 file_status = "uploaded"                            │
                                                     ▼
                                          reads the CSV row by row →
                                          creates or updates property + room
                                          nodes → writes file_status and error
```

The feature is spread over three modules:

| Module | What it does |
|---|---|
| `propertyfile` | Defines the entity, the admin listing and the add/edit/delete forms |
| `inventory_management` | Upload form (`CsvUploadForm`) and the front-end file list (`PropertyFileController`) |
| `property_process` | The `property:import` Drush command (`PropertyImportCommand`) and node creation (`propertyImport`) |

## Uploading a file

1. Go to `/inventory-management/property/upload`. You need the
   `administrator` or `site_admin` role. The route lets any logged-in user in,
   but the form checks the role itself.
2. Choose the CSV file (`.csv` only, 25 MB max) and the **Vendor**.
3. Click **Upload and Save**.

The file is moved to `private://property_upload/{vendor_id}/`. If a file with
the same name already exists there, it is renamed. A Propertyfile is created
with the label `File <timestamp>` and `file_status = uploaded`. You are then
sent to the file list at `/inventory-management/property/file/list`, which
shows each upload with a download link, who uploaded it, when, its status and
its error text.

The import starts straight away, with a progress bar, and ends on the file's
page. **+ Add propertyfile** on the admin listing (`/propertyfile/add`) works
the same way: pick the file and vendor, save, and it imports. That form keeps
the file under `private://YYYY-MM/` instead of the vendor folder.

## The file's page

`/propertyfile/{id}` (admin theme) is the import summary: status badge,
counts of properties, rooms, live nodes, skipped rows and warnings, the upload
details, every problem with its row number, and the imported properties with
their room counts. Its buttons:

- **Import now** / **Re-import**: sets the file back to `uploaded` and runs the
  import again (`inventory_management.propertyfile_import`). Use it after an
  interrupted import (status stuck on `processing`) or a failed one.
- **Publish all** / **Unpublish all**: every property and room the file imported.
- **Download CSV**, **Edit**, **Delete**.

## Running the import

```bash
drush property:import      # alias: drush property:imp
```

The command processes every Propertyfile where **Status = Enabled** and
**file_status = `uploaded`**. Nothing in this repo schedules it, so it must
run from the server's crontab (or by hand).

## CSV format

The first row must be a header. Column names are matched exactly (case and
spacing count); column order does not matter. `property_import_sample.csv`
has every column filled in. Each row is one room; rows for the same property
repeat the property columns.

### Required columns

A row is skipped if a required property column is empty or invalid. If only a
required room column is wrong, the property is still imported and that room
is skipped. A missing required column fails the whole file.

| Column | Level | Maps to | Notes |
|---|---|---|---|
| `Property name` | Property | `title` | Part of the property's identity (see below) |
| `Latitude` | Property | `field_location_coords_latitude` | -90 to 90. Part of the property's identity |
| `Longitude` | Property | `field_location_coords_longitude` | -180 to 180. Part of the property's identity |
| `Property type` | Property | `field_property_type` | Term name in `property_type` |
| `Town City` | Property | `field_town_city` | Term name in `town_city` (never created) |
| `Country` | Property | `field_location_country_code` | Full English name, e.g. `United Arab Emirates` |
| `Property Description` | Property | `field_description` | Stored as a paragraph |
| `Address` | Property | `field_display_address` | |
| `Street Name` | Property | `field_street_name` | |
| `Total Bedrooms` | Room | `field_total_bedrooms` | 0–5. Identifies the room within the property |
| `Price` | Room | `field_price` | `field_has_price` is 1 when above 0 |
| `Currency Code` | Room | `field_currency_code` | Term name in `currency`, e.g. `AED` |
| `Room Description` | Room | `field_description` | Stored as a paragraph |

### Optional columns

These may be blank or left out of the header. A value that can't be used is
ignored and listed as a warning; the row is still imported. A blank cell
leaves the field as it is on an existing node.

| Column | Level | Maps to | Accepted values |
|---|---|---|---|
| `Category` | Property | `field_category` | Term name in `property_category` |
| `Property Number` | Property | `field_property_number` | Text |
| `Town` | Property | `field_location_town` | Text (area or district) |
| `Postal Code` | Property | `field_location_postal_code` | Digits only (the field is an integer) |
| `Transaction Type` | Property | `field_transaction_type` | Term name in `transaction_`, e.g. `rent` |
| `Rental Term` | Property | `field_rental_term` | Term name in `rental_term`, e.g. `short_term` |
| `Availability Status` | Property | `field_status` | Term name in `availability_status`, e.g. `available` |
| `Furnishing Status` | Property | `field_furnishing_status` | Term name in `furnished_status`, e.g. `furnished` |
| `Bills Included` | Property | `field_bills_included` | Comma-separated: Electricity, Gas, Water, Satellite Cable TV, Internet |
| `Property Images` | Property | `field_media` | Comma-separated `http(s)` image URLs |
| `Total Bathrooms` | Room | `field_total_bathrooms` | 1–4 |
| `Total Living Rooms` | Room | `field_total_living_rooms` | 0–3 |
| `Pricing Frequency` | Room | `field_pricing_frequency` | Term name in `pricing_frequency`, e.g. `per_night` |
| `Deposit` | Room | `field_deposit` | Whole number |
| `Available From` | Room | `field_available_from` | `YYYY-MM-DD`; today if blank |
| `Amenities` | Room | `field_amenities` | Comma-separated term names in `amenities` |
| `Room Images` | Room | `field_media` | Comma-separated `http(s)` image URLs |

For term columns, a space also matches an underscore (`per night` finds
`per_night`). Unknown header columns are reported as a warning, which catches
misspelt optional columns.

The importer also sets these fields itself:

- `field_property_source`: the vendor's name (property and rooms)
- `field_reference_id`: the property's identity hash
- `field_parent_id`: on rooms, the property node
- `field_available_from` on the property: the date of the import

`body` and `field_extra_info` are not imported; `field_extra_info` holds
vendor API data for other integrations.

Rows with a different number of columns from the header, and rows that are
completely empty, are skipped.

### How rows become nodes

- **Property identity**: `field_reference_id = sha256("{Property name}|{Latitude}|{Longitude}")`.
  If a property node with that ID already exists, it is updated. If not, a new
  one is created. Changing a property's name or coordinates in a later file
  therefore creates a **new** property instead of updating the old one.
- **Several rows can describe one property.** Rows with the same name and
  coordinates are grouped together, and each row adds one room.
- **Room identity**: parent property + `Total Bedrooms`. Room nodes are also of
  node type `property` and are linked to their property through
  `field_parent_id`. If two rows for the same property have the same bedroom
  count, the second row overwrites the first.

## File status values

| `file_status` | Meaning |
|---|---|
| `uploaded` | Waiting to be processed. The next `drush property:import` run will pick it up. |
| `completed` | Processed with no skipped rows. |
| `completed with error` | Processed, but some rows, properties or rooms were skipped. The **Error** field lists them with row numbers and the empty fields. |
| `error` | The whole file failed: no vendor ID, no file attached, file missing on disk, CSV has no header, or the file could not be opened. The reason is in **Error**. |

The **Status** column on the admin listing (Enabled/Disabled) is a different
thing from `file_status`. If you set it to Disabled, the import skips that file.

### Re-processing a file

Click **Re-import** on the file's page, or edit it, set **File Status** to
`Uploaded`, and save. Rows that were already imported are updated in place
(see *Property identity* above), so they are not duplicated.

## Entity reference

Entity type `propertyfile`, base table `propertyfile`, admin permission
`administer propertyfile`.

| Field | Type | Notes |
|---|---|---|
| `id`, `uuid` | | |
| `label` | string | Set to `File <Y-m-d\TH:i:s>` on upload |
| `status` | boolean | Enabled/Disabled. Disabled files are skipped by the import. |
| `uid` | user reference | Uploader |
| `created`, `changed` | timestamps | |
| `file` | file | `private://` scheme, `csv` only |
| `vendor_id` | integer | ID of the Propertyvendor entity |
| `file_status` | string | See the table above |
| `error` | text_long | Import errors and skipped rows |
| `info` | text_long | Not currently written by anything |

Routes: `/admin/content/propertyfile` (collection),
`/propertyfile/{id}` (view), `/propertyfile/{id}/edit`, `/propertyfile/{id}/delete`.

If a user account is cancelled, that user's Propertyfiles are unpublished or
reassigned to anonymous, depending on the cancel method. If the account is
deleted, its Propertyfiles are deleted too (`propertyfile.module`).

## Known issues

- **Column-count errors are lost.** When a row has the wrong number of
  columns, `logError()` sets `file_status = error`. But when the file finishes,
  `file_status` and `error` are overwritten with the final result, so the file
  can end up `completed` with no record of the skipped row. The message only
  appears in the Drush output.
- **The `propertyfile_list` view is not in config sync.** The front-end file
  list (`files::searchPropertyFile()`) depends on it. On a fresh environment
  that view has to be created or exported, or the page will break.
- `CsvUploadForm` passes an `uploaded_date` value that has no matching field on
  the entity, so it is silently dropped. Use `created` instead.
- The `administer propertyfile` permission is declared in both
  `propertyfile.permissions.yml` and `vendor_management.permissions.yml`.
- `propertyfile.info.yml` still has the scaffold placeholders (`@todo`) for
  description and package.
