# Opening hours

Opening hours belong to a category (a showroom, a branch, anything). `Category` itself knows nothing about them. They are
edited in the CMS, on categories whose type has `category_type.has_opening_hours` on.

## Printing them

In the HTML of a category, where the CMS editor can move it around:

- `@@OPENING-HOURS@@`: hours of the current category
- `@@OPENING-HOURS:45@@`: hours of category 45

The page template must print the HTML through `category|short_code_replace('html').html`. `replaced_content` from
`GeneralPageController` is the raw HTML and leaves short codes as text.

In a template:

```twig
{% set hours = opening_hours(category) %}
{% if hours %}
    {{ hours.isOpenNow ? 'Otevřeno' : 'Zavřeno' }}
    {% include '@GreendotEshop/opening_hours/default.html.twig' %}
{% endif %}
```

`opening_hours()` returns null when the category has no hours valid today. Otherwise it returns `OpeningHoursView`:

| Call | Returns |
|---|---|
| `usualWeek` | usual hours without exceptions, weekday 1 (Monday) to 7 => `Day` |
| `usualNote` | note for the whole set of hours |
| `today`, `days(7)` | final hours of the date, after exceptions (`ResolvedDay`) |
| `isOpenNow` | bool |
| `upcoming(30)` | exceptions within that many days (`Announcement`) |
| `planned` | the next planned change of the usual hours (`Schedule`) or null |

## Design

The bundle's template is a skeleton without styling. Override it in
`templates/bundles/GreendotEshopBundle/opening_hours/default.html.twig`. It gets `category` and `hours`.
A range can be closed (`range.closed`, e.g. a lunch break with a note). Ranges, days, exceptions and the whole set can
have a note, so leave room for them.

## Which hours apply

1. The latest version of the usual hours that has already started. Before the first one there are no hours at all.
2. An exception replaces the whole day. A one-time exception beats a repeating one, then the shorter one wins, then the
   newer one.

"Today" and "open now" use this timezone, not the server's:

```yaml
greendot_eshop:
    opening_hours:
        timezone: Europe/Prague # default
```

## Changing the rules

The calculation is in `src/OpeningHours`. The CMS has its own implementation for its validation and preview. Cover a change
with a case in `tests/OpeningHours/cases.json`, change both, and copy the file into the CMS unchanged.
