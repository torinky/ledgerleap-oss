# Scoring System

**Audience:** LedgerLeap developers and maintainers
**Last updated:** 2026-11-08

## Purpose

The scoring system computes a composite score for each Ledger by combining activity, freshness, importance, and popularity signals. This score drives the default sort order in search results and ledger lists, surfacing the most relevant records first.

## Scope

- Composite score calculation across activity, freshness, importance, and popularity.
- Artisan commands for scheduled and manual score recalculation.
- Configuration via `config/ledgerleap.php`.
- Database schema, indexing, and query patterns for score-based sorting.
- Livewire integration for default sort order.

Relevance is present in the composite formula with a weight of `0.00` and a value of `0`.

## Prerequisites

- A tenant with `ledgers` rows and the `activity_log` table populated
- Scoring configuration available through `config/ledgerleap.php`
- For command runs, the scheduler or a shell in the application container

## Architecture

```
┌─────────────────────────────────────────────────┐
│           Artisan Command                        │
│     (scoring:calculate — scheduled execution)    │
└─────────────┬───────────────────────────────────┘
              │
              ▼
┌─────────────────────────────────────────────────┐
│         Service Layer                            │
│  ┌──────────────────────────────────────────┐  │
│  │  CompositeScoreCalculator                │  │
│  │  ├─ ActivityScoreService                 │  │
│  │  ├─ FreshnessScoreService                │  │
│  │  ├─ ImportanceScoreService               │  │
│  │  └─ PopularityScoreService               │  │
│  └──────────────────────────────────────────┘  │
└─────────────┬───────────────────────────────────┘
              │
              ▼
┌─────────────────────────────────────────────────┐
│         Data Layer                               │
│  ├─ Ledger Model (activity_score,               │
│  │                 composite_score)              │
│  ├─ ActivityLog (event history)                  │
│  └─ Config (ledgerleap.php)                      │
└─────────────────────────────────────────────────┘
```

## Services

### ActivityScoreService

**Location:** `app/Services/Scoring/ActivityScoreService.php`

Aggregates events from `activity_log` to compute an activity score. The calculation uses configurable time windows with per-window multipliers.

```php
public function calculateForLedger(Ledger $ledger): float
```

Implementation avoids N+1 queries by aggregating directly on the `activity_log` table.

### FreshnessScoreService

**Location:** `app/Services/Scoring/FreshnessScoreService.php`

Computes a freshness score from the elapsed time since the last update. The formula is a pure function with no external dependencies or configuration.

```php
public function calculate(Carbon $updatedAt): float
```

```
$daysSinceUpdate = (int) abs(now()->diffInDays($updatedAt));
$score = max(0, 100 - ($daysSinceUpdate * 2));
```

### ImportanceScoreService

**Location:** `app/Services/Scoring/ImportanceScoreService.php`

Maps workflow status to an importance score. Each workflow state has a fixed score reflecting business priority.

```php
public function calculate(Ledger $ledger): float
```

```php
$score = match ($ledger->status) {
    WorkflowStatus::PENDING_APPROVAL => 100,
    WorkflowStatus::PENDING_INSPECTION => 60,
    WorkflowStatus::DRAFT => 20,
    WorkflowStatus::APPROVED => 10,
    default => 0,
};
```

### PopularityScoreService

**Location:** `app/Services/Scoring/PopularityScoreService.php`

Counts distinct users who viewed the ledger in the last 30 days. The score is 5 points per viewer, capped at 100.

```php
public function calculate(Ledger $ledger): float
```

### CompositeScoreCalculator

**Location:** `app/Services/Scoring/CompositeScoreCalculator.php`

Orchestrates the three scoring services and applies configured weights to produce the final composite score.

```php
public function calculate(Ledger $ledger): array
```

Returns an array with individual scores and the weighted composite:

```php
[
    'composite_score' => 45.0,
    'activity_score' => 30.0,
    'freshness_score' => 80.0,
    'importance_score' => 20.0,
    'popularity_score' => 0.0,
    'relevance_score' => 0.0,
]
```

## Configuration

All scoring parameters live in `config/ledgerleap.php`:

```php
return [
    'scoring' => [
        'activity' => [
            'windows' => [
                ['days' => 7, 'multiplier' => 10],
                ['days' => 30, 'multiplier' => 3],
            ],
        ],
        'weights' => [
            'activity' => 0.40,
            'freshness' => 0.30,
            'importance' => 0.30,
            'relevance' => 0.00,
            'popularity' => 0.00,
        ],
        'batch' => [
            'chunk_size' => 100,
            'schedule' => 'daily',
        ],
        'schedule_frequency' => env('SCORING_SCHEDULE_FREQUENCY', 'daily'),
    ],
];
```

### Schedule frequency

Controlled via `SCORING_SCHEDULE_FREQUENCY` environment variable. Supported values: `everyMinute`, `everyFiveMinutes`, `everyTenMinutes`, `hourly`, `daily`, `weekly`. Defaults to `daily`.

The scheduler is defined in `app/Console/Kernel.php` using a `match` expression on the configured frequency.

## Commands

### scoring:calculate

**Location:** `app/Console/Commands/CalculateScores.php`

Scheduled command that iterates over all tenants, computes scores for every Ledger, and persists them using `saveQuietly()` to avoid recording score updates in the activity log.

```bash
php artisan scoring:calculate
```

Flow:
1. Enumerate all tenants.
2. For each tenant, initialize tenant context.
3. Load all ledgers for the tenant.
4. For each Ledger, compute activity score via `ActivityScoreService` and composite score via `CompositeScoreCalculator`.
5. Persist with `saveQuietly()`.
6. Report progress and log results.

### scoring:reset

**Location:** `app/Console/Commands/ResetScores.php`

Manual command that recalculates scores from the existing activity log. Useful after changing scoring logic or recovering from inconsistencies.

```bash
php artisan scoring:reset [--tenant=ID] [--folder=ID] [--force]
```

Options:
- `--tenant=ID` — limit to a specific tenant.
- `--folder=ID` — limit to a folder and its descendants.
- `--force` — skip the confirmation prompt.

Difference from `scoring:calculate`: both use the same calculation logic, but `scoring:reset` is an explicit full rebuild triggered manually, while `scoring:calculate` is the scheduled incremental path.

## Database Schema

Score columns added via migration:

```php
$table->integer('activity_score')->default(0);
$table->decimal('composite_score', 10, 4)->default(0);
$table->index('composite_score');
```

The `composite_score` index accelerates ORDER BY queries. NULL values are pushed to the end with:

```sql
ORDER BY composite_score = 0, composite_score DESC
```

## Livewire Integration

**Component:** `app/Livewire/Ledger/RecordsTable.php`

The records table defaults to sorting by `composite_score` descending:

```php
public $orderBy = 'composite_score';
public $orderAsc = false;
```

Sort labels are resolved through translation keys in `app/Livewire/Traits/HasSortingLabels.php`:

```php
match ($columnName) {
    'composite_score' => __('ledger.scoring.score'),
    'created_at' => __('common.created_at'),
    'updated_at' => __('common.updated_at'),
    'semantic_score' => __('ledger.semantic_score_sort'),
    default => '',
};
```

## Scoring Calculation

The composite score is a weighted sum of the scoring components. Each component produces a value in the range 0–100. The configured weights (defaulting to 0.40 for activity and 0.30 each for freshness and importance) are applied in `CompositeScoreCalculator`. Popularity and relevance carry weight `0.00` in the default configuration.

**Activity score**: sum of (event count per window × multiplier) across configured time windows. Example: 3 events in the 7-day window at multiplier 10 → 30 points.

**Freshness score**: `max(0, 100 - (days_since_update × 2))`. A Ledger updated today scores 100; one updated 50+ days ago scores 0.

**Importance score**: fixed mapping from workflow status. Pending approvals score highest; approved records score lowest among defined statuses.

**Popularity score**: 5 points per distinct viewer in the last 30 days, capped at 100.

## Edge Cases and Constraints

### Infinite score escalation

If score updates are themselves recorded in the activity log, each `scoring:calculate` run increases the activity score, producing unbounded growth. Mitigation:
- Use `saveQuietly()` in all score-update paths to suppress activity logging.
- The `Ledger` model's `getActivitylogOptions()` should exclude `activity_score` and `composite_score` from triggering activity log entries with `dontLogIfAttributesChangedOnly()`.
- Run `scoring:reset` to rebuild scores from the raw activity log if escalation is detected.

### Tenancy

Score calculations run within tenant context. The `scoring:calculate` command initializes each tenant before querying its Ledgers. The scoring tests use the `RefreshDatabaseWithTenant` trait and call `setUpRefreshDatabaseWithTenant()` in `setUp()`.

### Performance

- `ActivityScoreService::calculateForLedger()` runs two aggregate queries per Ledger over `activity_log`.
- `scoring:calculate` loads all Ledgers of a tenant with `Ledger::all()`. `ActivityScoreService::updateAllLedgers()` supports chunked updates with `chunk_size` (default 100) but is not called by the scheduled command.
- The `composite_score` index ensures ORDER BY queries use index scans.

### Config resolution in tests

A test that needs non-default weights or windows should set them explicitly in `setUp()` with `config([...])`. The default configuration comes from `config/ledgerleap.php`.

## Testing

### Service tests

The services whose scores are pure functions of their input share one unit
test. The two that read from the database have their own feature tests.

- `tests/Unit/Services/Scoring/ScoringServicesTest.php` — freshness, importance and composite calculation
- `tests/Feature/Services/Scoring/ActivityScoreServiceTest.php` — activity score against real activity logs
- `tests/Feature/Services/Scoring/PopularityScoreServiceTest.php` — popularity score

### Command tests

- `tests/Feature/Console/CalculateScoresCommandTest.php` — verifies command execution, multi-tenant behavior, and score correctness.
- `tests/Feature/Console/CalculateScoresScheduleTest.php` — verifies the scheduler registers the command with the correct frequency.

Run scoring-specific tests:

```bash
./vendor/bin/sail test --filter=Score
./vendor/bin/sail test tests/Feature/Console/CalculateScoresCommandTest.php
```

## Troubleshooting

### Scores not updating

Verify the scheduler container is running:

```bash
./vendor/bin/sail ps
./vendor/bin/sail up -d scheduler
```

### Scores differ from expected values in tests

When a test depends on non-default weights or windows, set them explicitly in `setUp()`:

```php
config([
    'ledgerleap.scoring.activity.windows' => [
        ['days' => 7, 'multiplier' => 10],
        ['days' => 30, 'multiplier' => 3],
    ],
    'ledgerleap.scoring.weights' => [
        'activity' => 0.40,
        'freshness' => 0.30,
        'importance' => 0.30,
    ],
]);
```

### Migration failure

If score columns already exist, use `migrate:fresh --seed` in development only.

## Related Documentation

- Implementation: `app/Services/Scoring/ActivityScoreService.php`, `app/Services/Scoring/FreshnessScoreService.php`, `app/Services/Scoring/ImportanceScoreService.php`, `app/Services/Scoring/PopularityScoreService.php`, `app/Services/Scoring/CompositeScoreCalculator.php`
- Commands: `app/Console/Commands/CalculateScores.php`, `app/Console/Commands/ResetScores.php`
- Configuration: `config/ledgerleap.php`
- Scheduler: `app/Console/Kernel.php`
- Livewire: `app/Livewire/Ledger/RecordsTable.php`
- Tests: `tests/Unit/Services/Scoring/`, `tests/Feature/Services/Scoring/`, `tests/Feature/Console/CalculateScoresCommandTest.php`, `tests/Feature/Console/CalculateScoresScheduleTest.php`
- Related docs: `docs/features/scoring-system.md`, `docs/development/MCP_Architecture_and_Flow.md`
