---
name: perf-measure
description: Measure Laravel app performance over HTTP via itsgoingd/clockwork (no docker exec, SSH, or filesystem access needed), in either of two modes — evaluate a single route on its own, or compare a before/after pair. Detects N+1-style duplicate database-query or Redis-cache-access patterns (repeated per-row queries, repeated single-key cache reads instead of a batched query) and writes a Japanese Markdown report. Use this whenever the user wants to check how a route currently performs, verify a performance fix actually helped, compare a slow route against an optimized one, quantify an N+1 fix, benchmark a caching change, or generate a performance report for a Laravel/Clockwork app — even if they don't say "Clockwork" explicitly, e.g. "how does this route perform", "did my eager-loading fix actually help", "compare these two endpoints", "how much faster is this now", "prove this query optimization worked".
---

# perf-measure

Measures Laravel routes on an app that has
[itsgoingd/clockwork](https://underground.works/clockwork/) installed and
`CLOCKWORK_ENABLE=true` (or running in a local/debug environment where
Clockwork defaults to enabled). Clockwork exposes a public HTTP endpoint,
`GET {baseUrl}/__clockwork/{id}`, that returns a JSON blob describing one
instrumented request — its `id` comes from the `X-Clockwork-Id` response
header Clockwork sets on every request it captures. This skill drives that
endpoint directly, so **the only requirement on the target app is that it's
reachable over HTTP with Clockwork enabled** — no access to its filesystem,
container, or source is needed.

## Two modes

- **Evaluate mode** — measure one route on its own: op count, response
  time, memory, and any N+1-style duplicate patterns detected in it. Use
  this when there's no "after" route yet — e.g. checking how a route
  currently performs, or getting a baseline before making a fix.
- **Compare mode** — measure a "before" route against an "after" route and
  report the delta. Use this once a fix exists (a second route, a feature
  flag, or the same route after the fix has been deployed) to quantify the
  improvement.

A natural flow is evaluate mode first (baseline + find the N+1 culprit),
then fix the code, then compare mode (old behavior vs. new) once there's
something to compare against. But jump straight to whichever mode fits what
the user is asking for.

## When this does and doesn't apply

Before running this, confirm (or have the user confirm):

1. The target app has `itsgoingd/clockwork` installed and Clockwork is
   actually recording requests. A quick check: `curl -sD - <baseUrl>/<any-route> -o /dev/null` and look for an `X-Clockwork-Id` header. No header means Clockwork isn't enabled there (or the URL doesn't hit a Laravel-routed request) — nothing here will work until that's fixed, and that's an app-config problem, not something this skill can route around.
2. For compare mode, you have two concrete routes — a "before" and an
   "after". If the user only describes one route or a vague area of the app
   ("the product page is slow") and wants a comparison, help them find or
   construct the "after" URL first (e.g. a feature-flagged/optimized
   variant, or a second route the app already exposes) rather than guessing.
   If no "after" exists yet, use evaluate mode instead.

## Running it

The logic lives in a bundled PHP script — run it with Bash rather than
re-implementing the HTTP loop, JSON parsing, or duplicate-pattern detection
by hand. It has zero dependencies beyond PHP itself (it uses curl if the
extension is loaded, otherwise falls back to PHP's built-in stream wrapper),
so any machine with a `php` binary can run it — including via `docker compose
exec <app-service> php ...` if PHP isn't on the host but is inside the
target app's container (that's just a way to reach a `php` binary; the
script still talks to the app over plain HTTP, it does not need to run
*inside* that container specifically).

**Single scenario, evaluate mode (shorthand flags, one route):**

```bash
php "${CLAUDE_PLUGIN_ROOT}/skills/perf-measure/scripts/perf-measure.php" \
  --base-url=http://localhost:8080 \
  --title="商品一覧 現状評価" \
  --metric=database \
  --label="対象" --path=/products \
  --requests=5 \
  --output=performance-report.md
```

**Single scenario, compare mode (shorthand flags, before/after):**

```bash
php "${CLAUDE_PLUGIN_ROOT}/skills/perf-measure/scripts/perf-measure.php" \
  --base-url=http://localhost:8080 \
  --title="商品一覧 (N+1)" \
  --metric=database \
  --before-label="改善前" --before-path=/products \
  --after-label="改善後" --after-path=/products-optimized \
  --requests=5 \
  --output=performance-report.md
```

**Multiple scenarios (config file)** — write a JSON file when the user wants
more than one scenario in a single report. Evaluate-mode scenarios (a
`route` key) and compare-mode scenarios (`before`/`after` keys) can be mixed
freely:

```json
{
  "baseUrl": "http://localhost:8080",
  "requests": 5,
  "output": "performance-report.md",
  "scenarios": [
    {
      "title": "DBクエリ: 商品一覧 (N+1)",
      "metric": "database",
      "before": {"label": "改善前", "path": "/products"},
      "after":  {"label": "改善後", "path": "/products-optimized"}
    },
    {
      "title": "Redisキャッシュ: 人気度スコア",
      "metric": "redis",
      "before": {"label": "改善前 (個別GET)", "path": "/products/popularity-slow"},
      "after":  {"label": "改善後 (MGET)", "path": "/products/popularity-fast"}
    },
    {
      "title": "注文一覧の現状評価",
      "metric": "database",
      "route": {"label": "対象", "path": "/orders"}
    }
  ]
}
```

```bash
php "${CLAUDE_PLUGIN_ROOT}/skills/perf-measure/scripts/perf-measure.php" --scenarios=scenarios.json
```

### `metric` values

- `database` — inspects each request's `databaseQueries` array. Use this for
  N+1 queries, missing eager-loading, per-row aggregate queries, etc.
- `redis` — inspects each request's `redisCommands` array. Use this for
  cache-access patterns: many individual `GET`s instead of one `MGET`, etc.
  Note Clockwork does **not** record commands issued through Laravel's
  `Cache::store('redis')` facade (they're filtered out to avoid double-
  counting with its separate cache-event tracking) — this metric only sees
  commands issued via the `Redis` facade / raw connection directly. If the
  app uses `Cache::` for everything, duplicate detection for it will come up
  empty even if the pattern exists; say so rather than reporting a false
  "no issues found".

If a scenario's anti-pattern doesn't fit either dimension (e.g. duplicate
HTTP calls to an external API, redundant queue jobs), don't force it into
`database` or `redis` — tell the user this skill doesn't cover that pattern
yet rather than reporting misleading numbers.

## Reading the output

The script prints per-request progress and a summary to stdout as it runs,
then writes the full report to the `--output` path (default
`./performance-report.md` in the current working directory). Report it back
to the user with the key numbers rather than just saying "done, check the
file" — that's the part they actually asked for. For compare mode that's
the op-count reduction and response-time change; for evaluate mode it's the
op count / response time themselves plus any duplicate patterns found.

If a route returns no `X-Clockwork-Id`, the script prints why and skips it;
surface that reason to the user instead of silently retrying — it usually
means Clockwork isn't enabled for that environment/route, or the URL is
wrong (redirects, 404s, non-Laravel middleware short-circuiting before
Clockwork attaches).

## Known limitations to disclose

- **Response-time noise**: wall-clock `responseDuration` is sensitive to
  disk I/O, DB/cache warm state, and general machine load — mention that
  the op-count reduction (query count, command count) is the more stable
  signal, especially when the response-time numbers look noisy or the
  before/after gap is small.
- **Local/low-latency environments understate cache-fragmentation cost**:
  on loopback or same-host Docker networking, per-round-trip latency to
  Redis/Memcached is sub-millisecond, so "300 GETs vs 1 MGET" may show a
  large *count* reduction but only a modest *time* reduction. Over a real
  network this gap is much larger — say so rather than implying the fix
  didn't matter.
- **Duplicate-pattern detection uses one representative sample** (not
  averaged across runs) and a fixed default threshold of 3 repeats. If
  nothing is flagged, that means nothing repeated ≥3 times in that one
  sample — not that the route is definitely optimal. Mention this if the
  user seems to be treating an empty "検出したもの" section as a full clean
  bill of health.
