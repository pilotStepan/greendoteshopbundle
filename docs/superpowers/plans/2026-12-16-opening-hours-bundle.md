# Opening Hours: Bundle Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Store opening hours per category and render the right hours for any day through a Twig function and a short code.

**Architecture:** Pure PHP classes in `src/OpeningHours` calculate the hours. Doctrine entities store them, a provider turns
entities into the pure classes, and the Twig function and short code both use the provider.

**Tech Stack:** PHP 8.2, Symfony 7.1+, Doctrine ORM 3, Gedmo Translatable, Twig, PHPUnit 10, MariaDB 10.5.

**Spec:** `docs/superpowers/specs/2026-12-16-opening-hours-design.md`

**Plan 1 of 3.** Next: the CMS plan (`simple-ws/docs/superpowers/plans/2026-12-16-opening-hours-cms.md`), then Proklima
(`proklima/docs/superpowers/plans/2026-12-16-opening-hours-proklima.md`).

## Global Constraints

- `Category` gets no new property, no inverse relation and no API change.
- No dependency on the CMS, and no shared package. The CMS has its own copy of the calculation.
- Weekdays are 1 (Monday) to 7 (Sunday). Times are `HH:MM` strings in the pure classes.
- Timezone parameter `greendot_eshop.opening_hours.timezone`, default `Europe/Prague`.
- No PHP calendar extension (`easter_date()`, `easter_days()`).
- PHPStan level 6 with no new errors and no baseline additions: `composer phpstan`.
- Migrations are hand-written, safe to run twice, not transactional. See `docs/migrations.md`.
- Commit only if the user has asked for commits in this session. Commit messages end with the session's attribution line.

## Review Focus

1. A short code with the id of an inactive category: renders nothing. (Task 4)
2. A note containing HTML, such as `<b>` or `&`: shown as text, never as markup. (Task 4)
3. A moved inventory: the old date is not announced as "Inventura" when a one-time exception wins that day. (Task 1)
4. A visitor just after midnight in Prague while the server runs in UTC: gets the new day. (Task 3)
5. A category with only a future version: renders nothing until that version starts. (Task 3)

## Files

| File | Responsibility |
|---|---|
| `src/OpeningHours/*.php` | Value objects, repeat rules, calculator, validator |
| `src/Entity/Project/OpeningHours{Version,Interval,Exception}.php` | Storage |
| `src/Repository/Project/OpeningHours{Version,Exception}Repository.php` | Loading for one category |
| `src/Migrations/Version20261216120000.php` | Schema |
| `src/Service/OpeningHours/OpeningHoursProvider.php`, `OpeningHoursView.php` | Entities to view |
| `src/Twig/OpeningHoursExtension.php`, `src/Service/ShortCodes/OpeningHours.php` | Output |
| `templates/opening_hours/default.html.twig` | Skeleton markup |
| `tests/OpeningHours/cases.json` | Test cases, copied unchanged into the CMS |

---

### Task 1: Calculation

**Files:**
- Create: `src/OpeningHours/{RepeatType,TimeRange,Day,Schedule,RepeatRule,ExceptionRule,ResolvedDay,Announcement,EasterDate,OpeningHoursCalculator,DayValidator}.php`
- Create: `tests/OpeningHours/cases.json`, `tests/OpeningHours/OpeningHoursCasesTest.php`, `tests/OpeningHours/OpeningHoursCalculatorTest.php`, `tests/OpeningHours/DayValidatorTest.php`
- Modify: `phpunit.xml` (add `tests/OpeningHours` to the Unit suite)

**Interfaces (Produces),** namespace `Greendot\EshopBundle\OpeningHours`, all classes `final readonly` where they hold data:

```php
enum RepeatType: string { Once='once'; FixedDate='fixed_date'; WeekdayInMonth='weekday_in_month'; Easter='easter'; }

TimeRange(string $from, string $to, bool $closed = false, ?string $note = null)
Day(array $ranges = [], ?string $note = null)          // list<TimeRange>; isClosed(): bool = no open range
Schedule(\DateTimeImmutable $validFrom, array $weekdays, ?string $note = null)  // array<int, Day>
    ->weekday(int $weekday): Day                       // empty Day when missing
RepeatRule(RepeatType $type, \DateTimeImmutable $startDate, ?int $everyMonths = null,
    ?int $weekOrdinal = null, ?int $weekday = null, ?int $easterOffset = null)
    ->startsBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): array    // list<\DateTimeImmutable>, inclusive, ascending
ExceptionRule(int $id, string $name, RepeatRule $rule, int $lengthDays, Day $day)
    ->covers(\DateTimeImmutable $date): bool
ResolvedDay(\DateTimeImmutable $date, array $ranges, bool $closed, ?string $note, ?int $exceptionId)
Announcement(int $exceptionId, string $name, \DateTimeImmutable $from, \DateTimeImmutable $to, Day $day)
EasterDate::sunday(int $year): \DateTimeImmutable

OpeningHoursCalculator(array $schedules, array $exceptions)
    ->scheduleOn(\DateTimeImmutable $date): ?Schedule
    ->nextSchedule(\DateTimeImmutable $date): ?Schedule
    ->day(\DateTimeImmutable $date): ?ResolvedDay
    ->announcements(\DateTimeImmutable $from, int $days): array                // list<Announcement>
    ->isOpenAt(\DateTimeImmutable $moment): bool

DayValidator::errors(Day $day): array                  // list<string>: 'invalid_time' | 'ends_before_start' | 'overlap'
```

Dates are compared as `Y-m-d`, so the time and timezone of a passed date do not matter. `ResolvedDay::$note` is the
exception's name when an exception wins, otherwise the weekday's note.

- [ ] **Step 1: Write `tests/OpeningHours/cases.json`**

`schedules` and `exceptions` are named, each case picks some. Ranges are `[from, to, closed]`. An expected day is a list of
ranges, `[]` for closed, or `null` for no hours.

```json
{
  "schedules": {
    "old": {"validFrom": "2026-01-01", "weekdays": {"1": [["08:00","16:00",false]], "5": [["08:00","14:00",false]]}},
    "new": {"validFrom": "2027-01-01", "weekdays": {"1": [["07:30","10:00",false],["10:30","16:00",false]], "5": [["08:00","12:00",false]]}}
  },
  "exceptions": {
    "outage": {"id": 1, "type": "once", "start": "2026-12-21", "length": 1, "ranges": []},
    "christmas": {"id": 2, "type": "fixed_date", "start": "2026-12-24", "everyMonths": 12, "length": 9, "ranges": []},
    "openChristmasMonday": {"id": 3, "type": "once", "start": "2026-12-28", "length": 1, "ranges": [["09:00","11:00",false]]},
    "inventory": {"id": 4, "type": "weekday_in_month", "start": "2027-03-01", "everyMonths": 3, "weekOrdinal": -1, "weekday": 5, "length": 1, "ranges": [["06:00","13:30",true],["13:30","16:00",false]]},
    "firstMonday": {"id": 5, "type": "weekday_in_month", "start": "2027-01-01", "everyMonths": 1, "weekOrdinal": 1, "weekday": 1, "length": 1, "ranges": []},
    "goodFriday": {"id": 6, "type": "easter", "start": "2026-01-01", "easterOffset": -2, "length": 1, "ranges": []},
    "monthEnd": {"id": 7, "type": "fixed_date", "start": "2027-01-31", "everyMonths": 1, "length": 1, "ranges": []},
    "leapDay": {"id": 8, "type": "fixed_date", "start": "2024-02-29", "everyMonths": 12, "length": 1, "ranges": []},
    "newYearsDay": {"id": 9, "type": "fixed_date", "start": "2026-01-01", "everyMonths": 12, "length": 1, "ranges": [["10:00","12:00",false]]},
    "newYearsDayNewer": {"id": 10, "type": "fixed_date", "start": "2026-01-01", "everyMonths": 12, "length": 1, "ranges": [["13:00","14:00",false]]}
  },
  "days": [
    {"name": "usual day", "schedules": ["old"], "exceptions": [], "date": "2026-12-14", "expected": [["08:00","16:00",false]]},
    {"name": "weekday without rows", "schedules": ["old"], "exceptions": [], "date": "2026-12-15", "expected": []},
    {"name": "before the first version", "schedules": ["old"], "exceptions": ["outage"], "date": "2025-12-31", "expected": null},
    {"name": "last day of the old version", "schedules": ["old","new"], "exceptions": [], "date": "2026-12-28", "expected": [["08:00","16:00",false]]},
    {"name": "new version starts", "schedules": ["old","new"], "exceptions": [], "date": "2027-01-01", "expected": [["08:00","12:00",false]]},
    {"name": "new version with lunch gap", "schedules": ["old","new"], "exceptions": [], "date": "2027-01-04", "expected": [["07:30","10:00",false],["10:30","16:00",false]]},
    {"name": "one-time outage", "schedules": ["old"], "exceptions": ["outage"], "date": "2026-12-21", "expected": []},
    {"name": "outage does not repeat", "schedules": ["old"], "exceptions": ["outage"], "date": "2026-12-28", "expected": [["08:00","16:00",false]]},
    {"name": "closure wins on the day a version starts", "schedules": ["old","new"], "exceptions": ["christmas"], "date": "2027-01-01", "expected": []},
    {"name": "christmas is over", "schedules": ["old","new"], "exceptions": ["christmas"], "date": "2027-01-04", "expected": [["07:30","10:00",false],["10:30","16:00",false]]},
    {"name": "christmas next year", "schedules": ["new"], "exceptions": ["christmas"], "date": "2027-12-24", "expected": []},
    {"name": "once beats repeating", "schedules": ["old"], "exceptions": ["christmas","openChristmasMonday"], "date": "2026-12-28", "expected": [["09:00","11:00",false]]},
    {"name": "shorter repeating wins", "schedules": ["new"], "exceptions": ["christmas","newYearsDay"], "date": "2027-01-01", "expected": [["10:00","12:00",false]]},
    {"name": "newer wins a tie", "schedules": ["new"], "exceptions": ["newYearsDay","newYearsDayNewer"], "date": "2027-01-01", "expected": [["13:00","14:00",false]]},
    {"name": "quarterly last friday", "schedules": ["new"], "exceptions": ["inventory"], "date": "2027-03-26", "expected": [["06:00","13:30",true],["13:30","16:00",false]]},
    {"name": "first monday", "schedules": ["new"], "exceptions": ["firstMonday"], "date": "2027-02-01", "expected": []},
    {"name": "good friday", "schedules": ["new"], "exceptions": ["goodFriday"], "date": "2027-03-26", "expected": []}
  ],
  "starts": [
    {"exception": "inventory", "from": "2027-01-01", "to": "2027-12-31", "expected": ["2027-03-26","2027-06-25","2027-09-24","2027-12-31"]},
    {"exception": "goodFriday", "from": "2026-01-01", "to": "2028-12-31", "expected": ["2026-04-03","2027-03-26","2028-04-14"]},
    {"exception": "monthEnd", "from": "2027-01-01", "to": "2027-04-30", "expected": ["2027-01-31","2027-02-28","2027-03-31","2027-04-30"]},
    {"exception": "leapDay", "from": "2024-01-01", "to": "2028-12-31", "expected": ["2024-02-29","2025-02-28","2026-02-28","2027-02-28","2028-02-29"]},
    {"exception": "christmas", "from": "2025-01-01", "to": "2027-12-31", "expected": ["2026-12-24","2027-12-24"]}
  ],
  "easter": {"2000": "2000-04-23", "2024": "2024-03-31", "2026": "2026-04-05", "2027": "2027-03-28", "2038": "2038-04-25", "2285": "2285-03-22"},
  "validation": [
    {"ranges": [["08:00","12:00",false],["12:00","12:30",true],["12:30","16:00",false]], "expected": []},
    {"ranges": [["07:30","10:00",false],["10:00","11:30",true],["10:30","16:00",false]], "expected": ["overlap"]},
    {"ranges": [["12:00","12:00",false]], "expected": ["ends_before_start"]},
    {"ranges": [["8:00","25:00",false]], "expected": ["invalid_time"]}
  ]
}
```

- [ ] **Step 2: Write `OpeningHoursCasesTest`**

Four data-provider tests, one per JSON section, with the case name as the data set key: `testDay`, `testStarts`,
`testEasterSunday`, `testValidation`. `testDay` compares `ResolvedDay::$ranges` as `[from, to, closed]` lists, and asserts
`closed === true` when `expected` has no open range.

- [ ] **Step 3: Write `OpeningHoursCalculatorTest`** for what the JSON does not cover

```php
public function testAnnouncementGroupsDaysAndKeepsTheRealStart(): void
// christmas, asked on 2026-12-28 for 30 days: one announcement, from 2026-12-24, to 2027-01-01
public function testMovedInventoryIsNotAnnouncedOnTheOldDate(): void
// inventory + once on 2027-03-26 with normal hours + once on 2027-04-02 named 'Inventura':
// announcements(2027-03-20, 30) contain no entry with the inventory rule's id
public function testExceptionNameIsTheNoteOfTheDay(): void
public function testWeekdayNoteIsKept(): void
public function testClosedRangeDoesNotCountAsOpen(): void
// 06:00-12:00 open, 12:00-12:30 closed, 12:30-16:00 open on a Monday:
// isOpenAt 11:59 true, 12:00 false, 12:30 true, 16:00 false
public function testNextSchedule(): void
// old + new: on 2026-11-10 returns the 2027-01-01 schedule, on 2027-01-01 returns null
```

- [ ] **Step 4: Run and see it fail**

Run: `composer test -- tests/OpeningHours`. Expected: errors, classes not found.

- [ ] **Step 5: Implement the classes**

- `EasterDate::sunday`, anonymous Gregorian algorithm:

```php
$a = $year % 19; $b = intdiv($year, 100); $c = $year % 100;
$e = $b % 4; $g = intdiv(8 * $b + 13, 25);
$h = (19 * $a + $b - intdiv($b, 4) - $g + 15) % 30;
$l = (32 + 2 * $e + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
$m = intdiv($a + 11 * $h + 19 * $l, 433);
$month = intdiv($h + $l - 7 * $m + 90, 25);
$day = ($h + $l - 7 * $m + 33 * $month + 19) % 32;
```

- `startsBetween`: walk months from the month of `startDate` in steps of `everyMonths`, build each date from year and month
  (never `modify('+1 month')`, which skips short months), clamp the day to the month's length, drop dates before `startDate`.
- `covers`: true when `startsBetween(date - (lengthDays - 1), date)` is not empty.
- `day`: order matching exceptions by once first, then `lengthDays` ascending, then `id` descending.
- `announcements`: resolve each day in the window and group consecutive days won by the same exception. Extend the first and
  last group outside the window while the same exception still wins, at most 366 days each way.
- `DayValidator`: `invalid_time` unless the value matches `^([01]\d|2[0-3]):[0-5]\d$`. Each error is reported once.

- [ ] **Step 6: Run** `composer test -- tests/OpeningHours` (PASS) and `composer phpstan` (no new errors).
- [ ] **Step 7: Commit** `feat: opening hours calculation`

---

### Task 2: Storage

**Files:**
- Create: the three entities, two repositories and the migration listed above
- Modify: `src/Entity/Project/CategoryType.php` (new field after `controllerName`)
- Create: `tests/App/Factory/CategoryFactory.php`
- Test: `tests/Functional/Repository/OpeningHoursRepositoryTest.php`, existing `BundleMigrationsTest`

**Interfaces (Produces):**

- `OpeningHoursVersion`: `category` (ManyToOne `Category`, DB `ON DELETE CASCADE`), `validFrom` (`DATE_IMMUTABLE`), `note`
  (translatable), `intervals` (OneToMany, cascade persist/remove, orphanRemoval)
- `OpeningHoursInterval`: `version`, `exception` (nullable ManyToOne, DB cascade), `weekday`, `startsAt`, `endsAt`
  (`TIME_IMMUTABLE`, nullable), `isClosed`, `note` (translatable)
- `OpeningHoursException`: `name` (translatable), `repeatType` (`enumType: RepeatType::class`), `startDate`, `lengthDays`,
  `everyMonths`, `weekOrdinal`, `weekday`, `easterOffset`, `intervals`, `categories` (ManyToMany, no inverse side, join table
  `opening_hours_exception_category`, columns `exception_id` and `category_id`)
- Getters and fluent setters for all. Translatable entities follow `UploadGroup`: `implements Translatable`,
  `#[Gedmo\Translatable]`, a `#[Gedmo\Locale]` property.
- `OpeningHoursVersionRepository::findForCategory(int $categoryId): array`, intervals fetch-joined, by `validFrom`
- `OpeningHoursExceptionRepository::findForCategory(int $categoryId): array`, intervals fetch-joined, by `id`
- `CategoryType::getHasOpeningHours(): bool`, `setHasOpeningHours(bool): self`, no serializer group
- No `#[ApiResource]` on the new entities.

- [ ] **Step 1: Write the failing repository test**

```php
public function testLoadsOnlyTheHoursOfTheCategory(): void          // two categories, each with its own version
public function testSharedExceptionIsFoundForEachOfItsCategories(): void
public function testDeletingACategoryKeepsTheExceptionForTheOthers(): void
// DELETE FROM p_category through DBAL: its version and intervals are gone, the exception is still found for the other category
public function testNotesAreLoadedInTheRequestedLocale(): void
// write an 'en' note with TranslationRepository::translate(), clear the manager, set the listener to 'en', note is English
```

- [ ] **Step 2: Run** `composer test -- tests/Functional/Repository/OpeningHoursRepositoryTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement the entities, repositories and `CategoryType` field**
- [ ] **Step 4: Write `Version20261216120000`**, `isTransactional()` returns `false`

```sql
CREATE TABLE IF NOT EXISTS opening_hours_version (
  id INT AUTO_INCREMENT NOT NULL, category_id INT NOT NULL, valid_from DATE NOT NULL, note VARCHAR(255) DEFAULT NULL,
  UNIQUE INDEX uniq_opening_hours_version (category_id, valid_from), PRIMARY KEY (id),
  CONSTRAINT fk_opening_hours_version_category FOREIGN KEY (category_id) REFERENCES p_category (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS opening_hours_exception (
  id INT AUTO_INCREMENT NOT NULL, name VARCHAR(255) NOT NULL, repeat_type VARCHAR(32) NOT NULL, start_date DATE NOT NULL,
  length_days SMALLINT NOT NULL, every_months SMALLINT DEFAULT NULL, week_ordinal SMALLINT DEFAULT NULL,
  weekday SMALLINT DEFAULT NULL, easter_offset SMALLINT DEFAULT NULL, PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS opening_hours_interval (
  id INT AUTO_INCREMENT NOT NULL, version_id INT DEFAULT NULL, exception_id INT DEFAULT NULL, weekday SMALLINT DEFAULT NULL,
  starts_at TIME DEFAULT NULL, ends_at TIME DEFAULT NULL, is_closed TINYINT(1) DEFAULT 0 NOT NULL, note VARCHAR(255) DEFAULT NULL,
  INDEX idx_opening_hours_interval_version (version_id), INDEX idx_opening_hours_interval_exception (exception_id), PRIMARY KEY (id),
  CONSTRAINT fk_opening_hours_interval_version FOREIGN KEY (version_id) REFERENCES opening_hours_version (id) ON DELETE CASCADE,
  CONSTRAINT fk_opening_hours_interval_exception FOREIGN KEY (exception_id) REFERENCES opening_hours_exception (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS opening_hours_exception_category (
  exception_id INT NOT NULL, category_id INT NOT NULL,
  INDEX idx_opening_hours_exception_category (category_id), PRIMARY KEY (exception_id, category_id),
  CONSTRAINT fk_opening_hours_exc_cat_exception FOREIGN KEY (exception_id) REFERENCES opening_hours_exception (id) ON DELETE CASCADE,
  CONSTRAINT fk_opening_hours_exc_cat_category FOREIGN KEY (category_id) REFERENCES p_category (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB;

ALTER TABLE category_type ADD COLUMN IF NOT EXISTS has_opening_hours TINYINT(1) DEFAULT 0 NOT NULL;
```

`down()` drops the column and the tables, children first, with `IF EXISTS`. Name the unique constraint in the mapping
`uniq_opening_hours_version` too.

- [ ] **Step 5: Run** the repository test and `composer test -- tests/Functional/Migrations`. Expected: PASS.
- [ ] **Step 6: Run** `composer phpstan`, then commit `feat: opening hours storage`

---

### Task 3: Provider and Twig function

**Files:**
- Create: `src/Service/OpeningHours/OpeningHoursProvider.php`, `src/Service/OpeningHours/OpeningHoursView.php`, `src/Twig/OpeningHoursExtension.php`
- Modify: `src/GreendotEshopBundle.php` (config node `opening_hours.timezone`, parameter), `tests/App/config/api/services.yaml` (the same parameter)
- Test: `tests/Functional/Service/OpeningHoursProviderTest.php`

**Interfaces:**
- Consumes: Task 1 classes, Task 2 repositories.
- Produces:

```php
OpeningHoursProvider::forCategory(Category $category, ?\DateTimeImmutable $now = null): ?OpeningHoursView
OpeningHoursView:
    usualWeek(): array                  // array<int, Day>, always keys 1..7, of the version valid today
    usualNote(): ?string
    today(): ResolvedDay
    days(int $count): array             // list<ResolvedDay>, starting today
    isOpenNow(): bool
    upcoming(int $days = 30): array     // list<Announcement>
    planned(): ?Schedule                // next version
Twig: opening_hours(category): ?OpeningHoursView
```

`$now` defaults to the current time and is converted to the configured timezone before the date is taken. An interval row
without times becomes the `Day` note. Ranges are ordered by start.

- [ ] **Step 1: Write the failing tests**

```php
public function testReturnsNullWithoutHours(): void
public function testReturnsNullWhileTheOnlyVersionIsInTheFuture(): void
public function testUsesPragueDateWhenTheServerRunsInUtc(): void
// now = 2026-12-31 23:30 UTC, version from 2027-01-01: today()->date is 2027-01-01 and the view is not null
public function testPlannedReturnsTheNextVersion(): void
public function testRowWithoutTimesBecomesTheDayNote(): void
public function testUsualWeekAlwaysHasSevenDays(): void
```

- [ ] **Step 2: Run** `composer test -- tests/Functional/Service/OpeningHoursProviderTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.** The extension follows `src/Twig/UploadSectionsExtension.php`.
- [ ] **Step 4: Run** that test and `composer test -- tests/Service/GreendotEshopBundleConfigurationTest.php`. Expected: PASS.
- [ ] **Step 5: Run** `composer phpstan`, then commit `feat: opening_hours twig function`

---

### Task 4: Short code, skeleton template, docs

**Files:**
- Create: `src/Service/ShortCodes/OpeningHours.php`, `templates/opening_hours/default.html.twig`, `docs/opening-hours.md`
- Modify: `tests/App/config/api/services.yaml` (exclude the short code next to `WithdrawalForm.php`, that kernel has no Twig), `docs/index.md`, `CLAUDE.md` (one bullet under "Cross-cutting subsystems")
- Test: `tests/Service/ShortCodes/OpeningHoursShortCodeTest.php`

**Interfaces:**
- Consumes: `OpeningHoursProvider::forCategory`, `CategoryRepository::find`.
- Produces: regex `/@@OPENING-HOURS(?::(\d+))?@@/`, field `Category::html`. `ShortCodeBase` decodes the captured id, so it
  arrives as `$data[0]`. The template gets `category` and `hours` (`OpeningHoursView`).

- [ ] **Step 1: Write the failing tests** with a real Twig environment (`FilesystemLoader`, namespace `GreendotEshop`) and a stubbed provider

```php
public function testReplacesTheShortCodeWithTheCurrentCategory(): void
public function testUsesTheCategoryFromTheId(): void                    // @@OPENING-HOURS:45@@
public function testRendersNothingForUnknownOrInactiveCategory(): void  // text around the short code is kept
public function testRendersNothingWithoutHours(): void
public function testNotesAreEscaped(): void                             // '<b>směna</b>' gives '&lt;b&gt;'
public function testClosedRangeAndClosedDayAreMarked(): void
```

- [ ] **Step 2: Run** `composer test -- tests/Service/ShortCodes`. Expected: FAIL.
- [ ] **Step 3: Implement the short code and template**

The template is plain HTML without styling: a `<dl class="opening-hours">` with a `<dt>` per weekday and a `<dd>` per range
(`opening-hours__range`, plus `opening-hours__range--closed`), notes in `<small class="opening-hours__note">`, then
`hours.upcoming(30)` as a list with name, dates and ranges, then `hours.usualNote`. Texts use `|trans`: `Po`, `Út`, `St`,
`Čt`, `Pá`, `So`, `Ne`, `Zavřeno`.

- [ ] **Step 4: Write `docs/opening-hours.md`:** Twig function, short code, override path
  `templates/bundles/GreendotEshopBundle/opening_hours/default.html.twig`, timezone option, overlap rules, the note that the
  CMS has its own calculation, and that `tests/OpeningHours/cases.json` must be copied there whenever it changes.
- [ ] **Step 5: Run everything:** `composer test`, `composer phpstan`, `composer validate --strict`. Expected: all pass.
- [ ] **Step 6: Commit** `feat: opening hours short code`

## Release

Tag a new minor version. On every project database run:
`php bin/console doctrine:migrations:execute --up 'Greendot\EshopBundle\Migrations\Version20261216120000'`.
Tagging and production databases need the user's go-ahead.
