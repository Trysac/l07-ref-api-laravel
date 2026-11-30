# Coverage — L07 Aforo API (v1.0.1, 2026-11-30)

- Driver: pcov 1.0.12 (`php_pcov-1.0.12-8.4-nts-vs17-x64.zip` from downloads.php.net, `php_pcov.dll`
  SHA-256 `eac0841f87a7c5d0feb0b290a4084a22b0554d3a2bfebdd032123268a4e07693`), kept at
  `~/.toolchains/php-ext/php_pcov.dll` and loaded per run with `-d extension=` (`scripts/checks.py`); the
  global `php.ini` is not edited.
- Command: `python scripts/checks.py pest` (Pest 99/99, 368 assertions, Clover report in `reports/clover.xml`).
- Result: **lines 46.4 %** overall, **app/Domain 96.6 %**. Gate (SPEC §10): lines ≥ 46 %, Domain ≥ 90 %.
- Scope: Pest only. The operations are exercised end to end by the conformance suite (fast 273/273, full
  379/379) against `aforo:serve`, which this number does not count. Raising Pest coverage to 85 % is T13.

## By folder (statements covered / total)

```
app/Application/Aforo.php                        44/  111  39.6
app/Application/Errors                            3/    6  50.0
app/Application/Metrics.php                       4/    4 100.0
app/Application/Model                            11/   13  84.6
app/Application/Operations                      108/  641  16.8
app/Application/Ports                             0/    0 100.0
app/Application/Request                          23/   30  76.7
app/Application/SeedLoader.php                   55/   55 100.0
app/Application/Store.php                        11/   11 100.0
app/Application/Views.php                        16/   91  17.6
app/Domain/Csv.php                               13/   13 100.0
app/Domain/Etag.php                               1/    1 100.0
app/Domain/FeedEvent.php                          1/    1 100.0
app/Domain/I18n.php                              25/   25 100.0
app/Domain/Ical.php                              47/   47 100.0
app/Domain/JsonPatch.php                         23/   23 100.0
app/Domain/Rules.php                             28/   28 100.0
app/Domain/Time.php                              22/   24  91.7
app/Domain/Timezones.php                         11/   15  73.3
app/Http/Api                                    150/  177  84.7
app/Http/Controllers                              1/    1 100.0
app/Http/RateLimit                               23/   23 100.0
app/Http/Server                                   0/  120   0.0
app/Infrastructure/Contract                     150/  194  77.3
app/Infrastructure/Ids                           12/   12 100.0
app/Infrastructure/Persistence                   10/   38  26.3
app/Infrastructure/Runtime                       61/   72  84.7
app/Infrastructure/Security                      68/   80  85.0
app/Infrastructure/Time                           6/    8  75.0
app/Infrastructure/Webhooks                       0/  134   0.0
app/Models/User.php                               0/    4   0.0
app/Providers/AppServiceProvider.php              2/    2 100.0
```
