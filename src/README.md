# Application README (src)

This folder is the real application root. It contains both:
- Laravel backend code
- React frontend source integrated through Vite

## Folder Overview

```
src/
├── app/                        # Laravel application code
├── routes/                     # API and web routes
├── database/                   # Migrations and seeders
├── resources/views/            # Blade entry points
├── frontend/                   # React pages/components/styles/services
├── public/build/               # Built frontend assets (production)
├── artisan
├── composer.json
├── package.json
└── vite.config.ts
```

## Prerequisites

- PHP 8.1+
- PHP extensions required by Composer, including ZIP, GD, XML and mbstring
- Composer
- Node.js 20+
- npm
- SQLite or another Laravel-supported database

## Setup

1. Install dependencies

```bash
composer install
npm install
```

2. Configure environment

```bash
copy .env.example .env
php artisan key:generate
php artisan migrate
```

On macOS/Linux, use `cp .env.example .env`.

3. Run development servers

```bash
php artisan serve
npm run dev
```

Default local URLs:
- Laravel: `http://localhost:8000`
- Vite: `http://localhost:5173`

## Terminology

Each deployment can configure singular and plural labels for people and
reservable items in both languages through the eight `TERMINOLOGY_*` variables
in `.env.example`. The defaults are member/unit and člen/jednotka. For example:

```dotenv
TERMINOLOGY_CS_MEMBER_SINGULAR="Pěstitel"
TERMINOLOGY_CS_MEMBER_PLURAL="Pěstitelé"
TERMINOLOGY_CS_UNIT_SINGULAR="Záhonek"
TERMINOLOGY_CS_UNIT_PLURAL="Záhonky"
TERMINOLOGY_EN_MEMBER_SINGULAR="Grower"
TERMINOLOGY_EN_MEMBER_PLURAL="Growers"
TERMINOLOGY_EN_UNIT_SINGULAR="Bed"
TERMINOLOGY_EN_UNIT_PLURAL="Beds"
```

Provide nominative singular and plural forms as words or phrases containing
letters, spaces, apostrophes or hyphens; include the desired capitalization.
Invalid or missing terms produce a configuration error. Update the Laravel
configuration cache after changing environment settings if caching is enabled,
then reload the application. This affects labels and help, not stored data or
API names.

## Frontend Workflow

- React source is under `frontend/`.
- Use `npm run dev` for live watch and HMR.
- Avoid `npm run build` during routine local development unless you explicitly need production output.

## API Documentation

Generate Scribe docs:

```bash
php artisan scribe:generate --no-interaction --force
```

## Testing

Backend tests:

```bash
php vendor/bin/phpunit
```

From the repository root, VS Code's Testing view discovers these tests using
the recommended PHPUnit & Pest Test Explorer extension. Install the recommended
extension in the VS Code installation you use and run individual tests from
the Testing view. The test configuration uses an in-memory SQLite database and
an isolated array cache.

## Authentication

Token-based auth is used for API requests.

Authorization header format:

```
Authorization: Bearer {token}
```

## Management access

Roles combine: users may be administrators, content managers, community
managers, pricing managers, and owners of individual locations or seasons at
the same time. Users without these roles have no management access. Deactivated
users cannot use management endpoints.

- Administrators manage user flags and verification and can view locations and seasons.
- Content managers create, edit and delete locations and seasons, assign their
  owners, and view users.
- Community managers manage members.
- Pricing managers manage pricing rules.
- Location owners can edit their locations, units and layouts, but cannot change
  owners or delete locations.
- Season owners can edit their seasons, manage enrollments and allocations,
  but cannot change owners or delete seasons.
- Owners can also view users, members, locations and seasons they do not own.

Administrators and pricing managers can manage pricing rules. Location layout
images remain public as before. User accounts are created through self-registration.
The user register indicates whether each user has a member record. It supports
search, role, status and membership filters, and pagination with
10 to 100 users per page. Pagination is applied to the filtered results.
The members table offers search by name, email or phone, a category filter
(including members without a category), and the same pagination controls.
Member and location-unit screens support XLSX export and printing. Member
exports and printouts include all rows matching the current filters, not just
the current page. Community managers can import members; location owners can
import units for their locations. Download the empty template to see the
required column names. Files are limited to 5 MB and 5,000 data rows; keep
phone numbers and unit codes as text to preserve leading zeroes. Preview
proposed changes before applying them. Duplicate, invalid and deactivated
account rows are skipped; existing records are matched case-insensitively by
email or by unit code within the location. Unchanged rows are omitted from
the preview and are not updated. A changed file or record requires
a fresh preview. New member accounts are unverified and receive separate
verification and password-setup emails; consent is not granted by the import.
If email delivery fails, the import reports the affected addresses and users
can request the missing emails again. In local or log-mail mode the messages
are logged rather than delivered.
Administrators and pricing managers can search and paginate the payments table,
filter it by linked allocation status or unlinked payments, and open a payment
to see all of its transaction fields. Only actual settlements are shown as
links; an unlinked payment may still have a possible variable-symbol match.
Linked allocations show their member, season, location, unit, current status
and amount applied from that payment.

Authenticated users can edit their own display name and create or update their
own member details from the dashboard. Member categories remain
community-manager-controlled because they affect pricing.

Privacy consent is optional during registration. Users who have not consented
see a reminder on their home page and can continue using the application. The
user record stores the acceptance time, statement language and version. If the
statement changes, versioning and any need to request consent again must be
handled explicitly. The statement and legal basis should be reviewed by the
person responsible for privacy.

Members can view open seasons and enroll themselves from the home page.
Self-enrollment snapshots the member's current category; an existing enrollment
is retained without changing its category. The self-service API does not expose
other members' enrollment records.
Members see their non-cancelled allocations in open or reserved seasons by
default. They can also show cancelled allocations and read-only allocations in
closed seasons. They can cancel their own pending or confirmed allocations in
open or reserved seasons; cancellation is final and paid allocations cannot be
cancelled by the member.
An enrolled member can select one available unit in an open season and create an
allocation at the applicable rule price. Zero-price allocations are confirmed
immediately; other allocations start pending. An existing active allocation
blocks self-service allocation for that season; cancelled allocations do not.
Season owners may still assign additional units through management.
Enrolled members can view the map and active assignee names for their open and
reserved seasons, both during selection and afterward. Cancelled allocations
and payment details are not shown on the map. A list remains available when the
layout image is unavailable or cannot be used.
Members and season owners can switch a non-cancelled allocation to a free,
enrolled unit in the same location during an open or reserved season. The
destination uses its current pricing rule; the allocation and variable symbol
stay the same. When the price changes, it becomes confirmed if free or fully
covered by recorded settlements, and otherwise pending. A pending result starts
a new expiry period. Excess payments become unallocated rather than being
refunded automatically. If the price is unchanged, an already confirmed or
paid status is preserved. Manual paid status does not create a settlement.
Members can also propose exchanging two occupied units in the same location and
season. The other member reviews the proposal and both members' destination
prices and recorded payments on the map, then accepts or rejects it; the
proposer can withdraw a pending request. Acceptance applies the current pricing
and payment rules separately to both allocations in one transaction. Changes to
either allocation, its settlements or the applicable prices invalidate the
proposal. Season owners can view pending requests from the season page and
remove them manually after they are more than one week old. Requests never
expire automatically.
The season dashboard's allocation layout shows each enrolled location's units,
their availability, active assignees and cancellation counts. Cancelled
allocations do not make a unit unavailable. Season owners can select an enrolled
unit to create an allocation or edit its active allocation.
After enrollment the member proceeds to unit selection, and after allocation
to payment details, or allocation details when no payment is required. Both
views provide a way back to the overview.
New allocations use a ten-digit variable symbol: `1`, the season's two-digit
code, the location's two-digit code, and a five-digit sequence per code pair.
Codes are unique within seasons and within locations. Existing seasons and
locations need codes set in their editors before new allocations can be made;
existing symbols remain unchanged when codes change. The sequence avoids
symbols already in use and does not reuse generated sequence numbers.
Members can view payment details for non-cancelled allocations in open or reserved seasons. The payment
view generates a Czech QR Platba code locally from the location's payment IBAN,
the outstanding amount in CZK and the variable symbol when valid. Location owners and content
managers can set or clear a Czech account number (including its optional prefix),
bank code, and IBAN when editing a location. The editor calculates the IBAN for
matching details but allows a separate IBAN to be entered. Members can see the
stored domestic account for manual payments; if it differs from the IBAN, the
payment view warns them and does not display a QR code. If the IBAN is missing,
the payment view explains that a QR code cannot be shown.

The `payments` table can store Fio XML transaction fields from `TransactionList`.
The existing `external_id`, `paid_at`, `amount`, `variable_symbol`,
`counterparty_account`, `counterparty_name` and `message` columns correspond to
Fio columns 22, 0, 1, 5, 2, 10 and 16 respectively. `paid_at_offset` retains
the date's optional timezone offset; `currency` is column 14. The other fields
are `counterparty_bank_code` (3), `counterparty_bank_name` (12),
`constant_symbol` (4), `specific_symbol` (6), `user_identification` (7),
`transaction_type` (8), `executed_by` (9), `details` (18), `comment` (25),
`counterparty_bic` (26), `instruction_id` (17) and `payer_reference` (27).
Symbols and identifiers are strings to retain leading zeroes. The signed amount
supports 18 integer digits and six decimal places. New columns are nullable to
preserve existing and manual payments; an importer must validate Fio's required
fields, including currency. Administrators and pricing managers can upload Fio
bank transaction CSV exports (UTF-8, semicolon-separated, up to 5 MB and 10,000
transactions). Valid rows are imported without settlement. Identical existing
bank transactions are skipped; invalid rows and conflicting transaction IDs are
reported and left unchanged. Currency, transaction type, transaction ID, date
and amount are required. The import preserves leading zeroes in symbols.
Administrators and pricing managers can
settle positive CZK payments against allocations with the same numeric variable
symbol. Ambiguous symbols and cancelled allocations are skipped. Settlements
apply at most the outstanding amount, leaving any excess available; amounts
smaller than one cent remain unused. Pending allocations become confirmed only
when fully covered, while paid allocations are never downgraded. Allocations
with settlements cannot be deleted.

Season owners may configure a manual expiry deadline in days. After that many
elapsed 24-hour periods, they can preview and cancel pending allocations without
settlements from the season dashboard; partially paid, confirmed and paid
allocations are retained. Nothing expires automatically. Expiry is blocked
globally until settlement has examined every imported bank payment, including
payments imported before this feature was installed. An examined payment need
not be matched; review settlement results for unmatched or ambiguous payments.

For local development only (`APP_ENV=local`), administrators and pricing managers
can download an example Fio-compatible CSV from `GET /api/payments/example-csv`:

```powershell
$token = Read-Host "Sanctum bearer token"
Invoke-WebRequest -Uri "http://127.0.0.1:8000/api/payments/example-csv" `
    -Headers @{ Authorization = "Bearer $token" } -OutFile "example-payments.csv"
```

The file contains up to 10 random allocations, including paid and cancelled
allocations when available. Amounts are based on the allocation's total price,
not its remaining balance: when at least three eligible allocations exist,
the file includes full, partial and overpaid examples. Allocations need a
numeric variable symbol and a price of at least 0.02 CZK; if none qualify, the
endpoint returns HTTP 422. Generating the file does not change the database.
The transactions and their IDs are fictional and marked `SAMPLE ONLY`. IDs
are checked against current payments, but can collide with real bank IDs later.
Import and settle samples only in a disposable local database: importing them
creates bank payments, and settling them can change allocation balances and
statuses. Never mix them with real banking data.

Season owners can adjust an enrolled member's or unit's category for that season
without changing its general category. The adjusted category is used for new
allocations; existing allocation amounts are not recalculated.

Season owners manage allocations from the Members and Units enrollment tabs.
New allocations use a price from the matching pricing rule and start confirmed
when that price is zero, or pending otherwise;
their price, status and variable symbol can then be edited in the allocation drawer.
The drawer can preview the current matching rule price for an allocation and copy
it into the amount field; the stored amount changes only when the edit is saved.
Cancelled allocations remain visible, and pending or cancelled allocations without
settlements can be deleted.
Additional allocations can be started from an existing allocation's drawer.
The season dashboard counts distinct enrolled members and units with non-cancelled
allocations, summarizes active amounts by season category, and shows amounts by
status separately. Cancelled allocations do not contribute to active totals.
Season owners can bulk-remove pending and cancelled allocations without settlements or recalculate
pending amounts; allocations recalculated to zero are confirmed, and allocations
without a matching rule are skipped and reported.
They can copy active allocations from another season when both
member and unit are enrolled and the unit is free. Copies start confirmed if
their destination price is zero, or pending otherwise, with a new variable
symbol and destination pricing; missing prices and ineligible or occupied units
are skipped and reported.
