# clockwork-perf

Claude Code plugin for measuring before/after performance on any Laravel
app that has [itsgoingd/clockwork](https://underground.works/clockwork/)
installed and enabled — purely over HTTP, no docker exec / SSH / filesystem
access to the target app required.

## Skills

- **perf-measure** — hits a "before" and "after" route N times each, reads
  the Clockwork metadata Clockwork exposes at `GET {baseUrl}/__clockwork/{id}`,
  and writes a Japanese Markdown report (概要 / 検出したもの / 改善の詳細)
  covering query/command-count reduction, response-time change, and
  N+1-style duplicate access-pattern detection (repeated per-row DB queries,
  repeated single-key cache reads instead of a batched query).

See [skills/perf-measure/SKILL.md](skills/perf-measure/SKILL.md) for usage
details, the config file format for multi-scenario runs, and known
limitations (response-time noise, Cache-facade Redis commands not being
visible to Clockwork, etc).

## Requirements on the target app

- `itsgoingd/clockwork` installed and enabled (`CLOCKWORK_ENABLE=true`, or a
  local/debug environment where it defaults on)
- Reachable over HTTP from wherever this plugin's script runs

## Local development

```bash
claude --plugin-dir /path/to/clockwork-perf-plugin
```

The bundled script (`skills/perf-measure/scripts/perf-measure.php`) is plain
PHP with no dependencies beyond core PHP (uses curl if the extension is
loaded, otherwise falls back to a stream-context HTTP client). Run it
directly to test without Claude Code:

```bash
php skills/perf-measure/scripts/perf-measure.php \
  --base-url=http://localhost:8080 \
  --title="..." --metric=database \
  --before-label="改善前" --before-path=/products \
  --after-label="改善後" --after-path=/products-optimized
```
