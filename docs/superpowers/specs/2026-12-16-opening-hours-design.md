# Opening hours for categories: design

Date: 2026-12-16
Status: waiting for approval
Touches: `greendot/eshopbundle`, `simple-ws` (CMS), and `proklima` as the first project

Items marked **(call)** were decided while writing this document and have not been discussed yet.

## Why

Showroom opening hours are typed by hand into the HTML of each showroom page. Proklima has 12 showrooms, each with a
Czech and an English version, so one change means editing up to 24 pieces of HTML. One-time changes have to be
remembered twice: once to add them, once to remove them.

The client should enter hours once, ahead of time, and the website should show the right ones on the right day.

## Goals

- Usual hours for every day of the week, with more than one time range per day.
- Planned changes: new usual hours entered in November take over on 1 January without anyone touching the site.
- One-time exceptions (electricity outage on 21 December) that stop applying by themselves.
- Repeating exceptions: Christmas, Easter, quarterly inventory, first Monday of every month.
- One exception can cover several showrooms.
- Public notes on a time range, a whole day or the whole set of hours, in every language of the site.
- Output through a short code or a Twig function. Each project owns the markup and design.
- Usable for any category type on any project, not only showrooms.

## Non-goals

- Hours that run past midnight, and 24-hour opening.
- Reservations. The existing `open_time` and `reserved_time` tables stay as they are.
- Carrier pickup points (`branch_opening_hours`).
- Public API endpoints and schema.org markup. Both can be added later on top of the same calculation.

## Must not happen

- Any change to the `Category` entity, its API output or the way categories are edited today.
- The CMS preview and the website showing different dates.
- A project that does not use the feature noticing it.

## How it works today

- Showroom is category type 13 in Proklima. Its page is `templates/web/pages/showroom-detail.html.twig`, rendered from
  `Category.html`.
- **That template does not replace short codes.** It prints `replaced_content`, which `GeneralPageController` fills with
  the raw `getHtml()`. Other page templates call `short_code_replace` themselves.
- The CMS has its own copies of the entities and writes to project databases directly.
- The CMS and the bundle are independent projects. They share only the database and entity structure, not code.

## Approaches

| Approach | Trade-off |
|---|---|
| **New tables linked to a category (chosen)** | More tables, but hours can be shared, planned and queried. `Category` is untouched. |
| Extend `open_time` | No category link today, and the CMS API client loads the table as one global list. |
| JSON in `Category.additionalData` | Quick, but Christmas would have to be copied into every showroom. |

For repeating, we chose four fixed types over the RRULE calendar standard. RRULE has no Easter rule and offers far more
options than an editor needs.

The CMS and the website both need the calculation. The bundle and the CMS each get their own implementation, because the
two projects stay independent. A shared Composer package was considered and rejected for that reason. To keep the two
from drifting apart, both run the same test cases (see Testing).

## Data

Four new tables and one column, added by a bundle migration that follows `docs/migrations.md`.

**`opening_hours_version`**: one set of usual hours

| Column | Meaning |
|---|---|
| `category_id` | FK to `p_category`, `ON DELETE CASCADE` |
| `valid_from` | date, required; unique together with `category_id` |
| `note` | optional public note for the whole set, e.g. "outside these hours by appointment"; translatable |

**`opening_hours_interval`**: rows of a version or of an exception

| Column | Meaning |
|---|---|
| `version_id`, `exception_id` | FKs, `ON DELETE CASCADE`; exactly one is filled |
| `weekday` | 1 (Monday) to 7 (Sunday) for a version, empty for an exception |
| `starts_at`, `ends_at` | time; both empty means the row is a note for the whole day |
| `is_closed` | the range is shown as closed, e.g. a lunch break or a morning inventory |
| `note` | optional public note, plain text up to 255 characters, translatable |

A day with no open range is closed. A break can be left as a gap between two ranges, or entered as a closed range when it
should be shown with a note.

**`opening_hours_exception`**

| Column | Used by | Meaning |
|---|---|---|
| `name` | all | public text, translatable; also serves as the note for the whole day |
| `repeat_type` | all | `once`, `fixed_date`, `weekday_in_month`, `easter` |
| `start_date` | all | the date for `once`; otherwise no occurrence starts before it |
| `length_days` | all | 1 to 366 |
| `every_months` | `fixed_date`, `weekday_in_month` | 1, 3, 6 or 12, counted from the month of `start_date` |
| `week_ordinal`, `weekday` | `weekday_in_month` | 1 to 4 or -1 for last; weekday 1 to 7 |
| `easter_offset` | `easter` | days from Easter Sunday, e.g. -2 is Good Friday |

Replacement hours are `opening_hours_interval` rows, the same for each day of the exception. No open range means closed all
day. They are rows and not JSON so that their notes can be translated like any other field.

**`opening_hours_exception_category`**: which categories an exception applies to. Both foreign keys cascade.

**`category_type.has_opening_hours`**: boolean, default 0. Turns the CMS tab on for that type.

The new entities point to `Category`, and `Category` has no property pointing back.

## Rules

For a given category and date:

1. Use the version with the latest `valid_from` that is not after the date. If there is none, the category has no
   opening hours and nothing is rendered, even if an exception exists.
2. Find exceptions with an occurrence covering the date. An occurrence starts on the calculated day and lasts
   `length_days`, so ranges crossing New Year need no special handling.
3. If several match, `once` beats repeating, then the shorter one wins, then the newer one (higher id).
4. The winning exception replaces the whole day. Otherwise the version's weekday applies.

Details:

- A `fixed_date` on a day the month does not have uses the last day of that month **(call)**. An inventory on the 31st
  falls on 30 June.
- To skip or move one occurrence of a repeating exception, add a one-time exception with normal hours on the old date
  and another on the new date.
- Ranges must end after they start and must not overlap within a day, open or closed. Touching ranges are allowed.
- A closed range never counts as open. Notes never affect the calculation.
- A day has at most one whole-day note.

Example with notes on every level:

```
Pondělí 1.1.2000                                          usual hours
  06:00-12:00  první směna
  12:00-12:30  zavřeno, polední pauza                     closed range
  12:30-16:00  druhá směna
Úterý 2.1.2000    Inventura                               exception with replacement hours
  06:00-13:30  zavřeno, inventura                         closed range
  13:30-16:00  náhradní směna
Středa 3.1.2000   Plánovaná odstávka elektřiny            exception, closed all day
  zavřeno
```
- "Today" uses a configured timezone, `greendot_eshop.opening_hours.timezone`, default `Europe/Prague` **(call)**. The
  server default cannot be trusted: PHP on the development machine runs in UTC.

## Parts

### Calculation (in both the bundle and the CMS)

Plain PHP classes without framework or database dependencies: the rules above, the validation, and the list of next
occurrences. Easter is calculated in the code, so no server needs the PHP calendar extension. The bundle copy drives the
website, the CMS copy drives validation and the "next dates" preview. A change to the rules must be made in both.

### Bundle

- Entities, repositories, the migration and the calculation.
- A service that loads a category's data and returns a view with: usual hours for the week, hours for today and the next
  N days (each with its ranges, open or closed, and notes), whether it is open now, exceptions in the next N days, and the next planned version.
- Twig function `opening_hours(category)`, returning that view or `null`.
- Short code `@@OPENING-HOURS@@` for the current category and `@@OPENING-HOURS:45@@` for another one, supported in
  `Category.html`. An unknown id or a category without hours renders nothing.
- Template `@GreendotEshop/opening_hours/default.html.twig`: plain semantic HTML without styling, showing the usual hours
  and the exceptions of the next 30 days **(call)**. Projects override it in
  `templates/bundles/GreendotEshopBundle/opening_hours/default.html.twig`.

### CMS

A tab "Otevírací doba" on the category page, shown when the category is saved and its type has `has_opening_hours`. The
type switch is added to the category types dial. The tab saves separately from the category
form. The CMS has its own copies of the new entities, as it does for the others.

```
Usual hours
  Current                        Po-Pá 8:00-16:00                 [edit]
  Planned from 1 Jan 2027        Po-Pá 7:30-10:00, 10:30-16:00    [edit] [delete]
  [+ Plan a change]

Exceptions                                 Next date       Applies to
  Christmas      yearly, 9 days            24 Dec 2026     12 showrooms
  Inventory      last Friday, 3 months     26 Mar 2027     2 showrooms
  [+ Add exception]
```

- Every range has an open/closed switch and an optional note. Each day and each set of hours has an optional note too.
- Saving updates existing rows instead of deleting and recreating them. Translations are stored by row id and would
  otherwise be lost.
- In a language other than the default, only notes and names can be edited, not times **(call)**.
- "Plan a change" copies the current hours including notes and their translations, asks for a date, and can be applied to other categories of the same type.
  Each category gets its own copy. If a category already has a version from that date, the CMS asks before replacing it.
- When planning a change, the CMS lists exceptions with replacement hours that fall after the new date, because those
  hours do not change with the version.
- The exception form shows the next dates, calculated by the CMS backend.
- An exception is shared. The form says how many categories it applies to. Deleting offers "only here" or "everywhere".
- Exceptions can be duplicated. Past one-time exceptions are hidden behind a "show past" link **(call)**.
- The server validates everything the form does.

### Proklima

1. Override the bundle template, starting from the current `contact-time-table` markup. Its grid has three fixed columns,
   a day and two ranges, so it needs new markup and CSS to show notes and any further ranges. Without notes the table
   should look as it does today.
2. Make `showroom-detail.html.twig` replace short codes **before** splitting the content on `splitContent`.
3. Turn on `has_opening_hours` for the Showroom type.
4. Run a one-time command that reads each showroom's hours table from the HTML, creates its first version, and puts
   `@@OPENING-HOURS@@` in place of the table in both the Czech and the English HTML. It has a dry run, can be run twice,
   and skips and reports any page where it does not find exactly one readable table, or where the two languages disagree.

In the local database all 12 showrooms have a table in both languages. Most share the same hours; Praha 5, Plzeň, Český
Brod and Karlovy Vary differ. Production may differ, so the command reads the hours at run time.

## Order of release

1. Release the bundle and run its migration on every project database.
2. Deploy the CMS. It reads the new `category_type` column, so it must not go first.
3. Deploy Proklima with the new bundle and templates, then run the command. In the other order, visitors would see the
   short code as text.

## Testing

- **Calculation, unit tests in both repositories:** each repeat type, Easter in several years, the 31st in short months,
  29 February, a closure across New Year, every overlap rule, a version change on a closed day, closed ranges and
  whole-day notes, overlapping ranges rejected. The cases live in one JSON file of inputs and expected results, copied unchanged into both repositories
  **(call)**, so a difference between the two implementations fails a test.
- **Bundle, functional tests on MariaDB:** repositories, migration run twice, short code with and without an id, nothing
  rendered without hours, deleting a category.
- **CMS:** validation, shared exceptions edited and removed from one category, preview dates, note
  translations kept after editing times and copied when planning a change.
- **Proklima:** command on a copy of the production database; showroom pages compared before and after.

## Left to the builder

Class names, the CMS endpoint structure, form layout details, and how `name` translations are stored, as long as it
follows the way other translatable fields shared by the CMS and the bundle work, such as `upload_group.name`.
