<?php
/**
 * perf-measure: before/after performance comparison for any app running
 * itsgoingd/clockwork (Laravel), driven purely over HTTP.
 *
 * For each scenario, hits a "before" and "after" route N times (plus a
 * warm-up request), reads the Clockwork metadata Clockwork itself exposes
 * at GET {baseUrl}/__clockwork/{id} (id comes from the X-Clockwork-Id
 * response header Clockwork sets on every instrumented request), and
 * writes a before/after Markdown report: 概要 / 検出したもの / 改善の詳細.
 *
 * No docker/SSH/filesystem access to the target app is required — only
 * network reachability to its base URL with Clockwork enabled.
 *
 * Two modes, auto-selected by which flags/keys are present:
 *
 *   - Evaluate mode (one route): measure a single route on its own — op
 *     count, response time, and any N+1-style duplicate patterns detected
 *     in that one route. No "after" route required.
 *   - Compare mode (before/after): the original behavior — measure two
 *     routes and report the delta between them.
 *
 * Usage:
 *   php perf-measure.php --scenarios=scenarios.json [--requests=5] [--output=performance-report.md]
 *
 *   # Evaluate mode: single route
 *   php perf-measure.php --base-url=http://localhost:8080 --title="..." --metric=database \
 *       --label="対象" --path=/products
 *
 *   # Compare mode: before/after
 *   php perf-measure.php --base-url=http://localhost:8080 --title="..." --metric=database \
 *       --before-label="改善前" --before-path=/products \
 *       --after-label="改善後" --after-path=/products-optimized
 *
 * scenarios.json shape (mix evaluate- and compare-mode scenarios freely):
 *   {
 *     "baseUrl": "http://localhost:8080",
 *     "requests": 5,
 *     "output": "performance-report.md",
 *     "scenarios": [
 *       {
 *         "title": "DBクエリ: 商品一覧 (N+1)",
 *         "metric": "database",
 *         "before": {"label": "改善前", "path": "/products"},
 *         "after":  {"label": "改善後", "path": "/products-optimized"}
 *       },
 *       {
 *         "title": "商品一覧の現状評価",
 *         "metric": "database",
 *         "route": {"label": "対象", "path": "/products"}
 *       }
 *     ]
 *   }
 */

error_reporting(E_ALL & ~E_DEPRECATED);

$metricLabels = [
    'database' => ['op_label' => 'クエリ数', 'op_duration_label' => 'DB処理時間'],
    'redis' => ['op_label' => 'Redisコマンド数', 'op_duration_label' => 'Redis処理時間'],
];

function parseArgs(array $argv): array
{
    $args = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (preg_match('/^--([^=]+)=(.*)$/', $arg, $m)) {
            $args[$m[1]] = $m[2];
        } elseif (preg_match('/^--([^=]+)$/', $arg, $m)) {
            $args[$m[1]] = true;
        }
    }

    return $args;
}

function buildConfig(array $args): array
{
    if (isset($args['scenarios'])) {
        $path = $args['scenarios'];
        if (! is_file($path)) {
            fwrite(STDERR, "scenarios file not found: {$path}\n");
            exit(1);
        }
        $config = json_decode(file_get_contents($path), true);
        if ($config === null) {
            fwrite(STDERR, "failed to parse JSON in {$path}: ".json_last_error_msg()."\n");
            exit(1);
        }
        $config['requests'] = (int) ($args['requests'] ?? $config['requests'] ?? 5);
        $config['output'] = $args['output'] ?? $config['output'] ?? 'performance-report.md';

        return $config;
    }

    if (! isset($args['base-url'])) {
        fwrite(STDERR, "missing --base-url (or pass --scenarios=<file.json> instead)\n");
        exit(1);
    }

    // Inline single-scenario shorthand: evaluate mode (--path only) or
    // compare mode (--before-path/--after-path), whichever flags are given.
    if (isset($args['path'])) {
        $scenario = [
            'title' => $args['title'] ?? 'Evaluation',
            'metric' => $args['metric'] ?? 'database',
            'route' => ['label' => $args['label'] ?? '対象', 'path' => $args['path']],
        ];
    } elseif (isset($args['before-path']) && isset($args['after-path'])) {
        $scenario = [
            'title' => $args['title'] ?? 'Comparison',
            'metric' => $args['metric'] ?? 'database',
            'before' => ['label' => $args['before-label'] ?? '改善前', 'path' => $args['before-path']],
            'after' => ['label' => $args['after-label'] ?? '改善後', 'path' => $args['after-path']],
        ];
    } else {
        fwrite(STDERR, "missing --path (evaluate mode) or --before-path/--after-path (compare mode), or pass --scenarios=<file.json> instead\n");
        exit(1);
    }

    return [
        'baseUrl' => $args['base-url'],
        'requests' => (int) ($args['requests'] ?? 5),
        'output' => $args['output'] ?? 'performance-report.md',
        'scenarios' => [$scenario],
    ];
}

/**
 * GET a URL and return [statusCode, headers (lowercased keys), body].
 * Uses curl when available, falls back to a stream context otherwise, so
 * this script has zero hard extension dependencies beyond core PHP.
 */
function httpGet(string $url): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $response = curl_exec($ch);
        if ($response === false) {
            curl_close($ch);

            return [0, [], ''];
        }
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $rawHeaders = substr($response, 0, $headerSize);
        $body = substr($response, $headerSize);

        return [$status, parseHeaders($rawHeaders), $body];
    }

    $context = stream_context_create(['http' => ['timeout' => 60, 'ignore_errors' => true]]);
    $body = @file_get_contents($url, false, $context);
    $status = 0;
    $headers = [];
    if (isset($http_response_header)) {
        foreach ($http_response_header as $i => $line) {
            if ($i === 0 && preg_match('#HTTP/\S+\s+(\d+)#', $line, $m)) {
                $status = (int) $m[1];
            } elseif (strpos($line, ':') !== false) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))] = trim($v);
            }
        }
    }

    return [$status, $headers, $body === false ? '' : $body];
}

function parseHeaders(string $raw): array
{
    $headers = [];
    foreach (explode("\r\n", $raw) as $line) {
        if (strpos($line, ':') !== false) {
            [$k, $v] = explode(':', $line, 2);
            $headers[strtolower(trim($k))] = trim($v);
        }
    }

    return $headers;
}

/**
 * @return array{op_count:int, duration_ms:float, op_duration_ms:float, memory_bytes:int, models_retrieved:array, raw_ops:array}|null
 */
function fetchOnce(string $url, string $metric): ?array
{
    [$status, $headers] = httpGet($url);
    $clockworkId = $headers['x-clockwork-id'] ?? null;

    if (! $clockworkId) {
        fwrite(STDERR, "  no X-Clockwork-Id header from {$url} (status {$status}) — is Clockwork enabled there?\n");

        return null;
    }

    $base = preg_replace('#(^https?://[^/]+).*#', '$1', $url);
    // Clockwork writes its metadata during the post-response "terminate"
    // phase, which can lag slightly behind the client receiving the
    // response, so retry briefly before giving up.
    for ($attempt = 0; $attempt < 20; $attempt++) {
        [$metaStatus, , $metaBody] = httpGet("{$base}/__clockwork/{$clockworkId}");
        if ($metaStatus === 200 && $metaBody !== '') {
            $data = json_decode($metaBody, true);
            if (is_array($data)) {
                break;
            }
        }
        usleep(50_000);
    }
    if (! isset($data) || ! is_array($data)) {
        fwrite(STDERR, "  could not fetch Clockwork metadata for id {$clockworkId}\n");

        return null;
    }

    if ($metric === 'redis') {
        $rawOps = $data['redisCommands'] ?? [];
        $opDuration = array_sum(array_column($rawOps, 'duration'));
    } else {
        $rawOps = $data['databaseQueries'] ?? [];
        $opDuration = (float) ($data['databaseDuration'] ?? 0);
    }

    return [
        'op_count' => count($rawOps),
        'duration_ms' => (float) ($data['responseDuration'] ?? 0),
        'op_duration_ms' => (float) $opDuration,
        'memory_bytes' => (int) ($data['memoryUsage'] ?? 0),
        'models_retrieved' => $data['modelsRetrieved'] ?? [],
        'raw_ops' => $rawOps,
    ];
}

function summarizeSamples(array $route, array $samples, string $metric): array
{
    $opCounts = array_column($samples, 'op_count');
    $durations = array_column($samples, 'duration_ms');
    $opDurations = array_column($samples, 'op_duration_ms');
    $memories = array_column($samples, 'memory_bytes');

    return [
        'label' => $route['label'],
        'path' => $route['path'],
        'op_count_avg' => round(array_sum($opCounts) / count($opCounts), 1),
        'op_count_min' => min($opCounts),
        'op_count_max' => max($opCounts),
        'duration_avg' => round(array_sum($durations) / count($durations), 1),
        'duration_min' => round(min($durations), 1),
        'duration_max' => round(max($durations), 1),
        'op_duration_avg' => round(array_sum($opDurations) / count($opDurations), 1),
        'memory_avg_kb' => round(array_sum($memories) / count($memories) / 1024, 1),
        'duplicate_groups' => findDuplicateGroups($samples[0]['raw_ops'], $metric),
        'models_retrieved' => $samples[0]['models_retrieved'],
    ];
}

/**
 * Group operations (DB queries or Redis commands) from one request by a
 * normalized pattern + call site. A pattern repeated many times from the
 * same application call site is the signature of an N+1-style access
 * pattern (repeated single-row queries, repeated single-key cache reads).
 *
 * @return array<int, array{pattern:string, call_site:string, count:int}>
 */
function findDuplicateGroups(array $rawOps, string $metric, int $threshold = 3): array
{
    $groups = [];

    foreach ($rawOps as $op) {
        $pattern = normalizeText(opText($op, $metric));
        $callSite = applicationCallSite($op['trace'] ?? []);
        $key = $pattern.'|'.$callSite;

        $groups[$key]['pattern'] ??= $pattern;
        $groups[$key]['call_site'] ??= $callSite;
        $groups[$key]['count'] = ($groups[$key]['count'] ?? 0) + 1;
    }

    $groups = array_filter($groups, fn ($g) => $g['count'] >= $threshold);
    usort($groups, fn ($a, $b) => $b['count'] <=> $a['count']);

    return array_slice(array_values($groups), 0, 5);
}

/** Turn one DB query or Redis command record into a single line of text to normalize. */
function opText(array $op, string $metric): string
{
    if ($metric === 'redis') {
        // Clockwork's Serializer tags arrays with a "__type__" meta key for
        // its JS viewer; strip it before turning params into text.
        $rawParams = $op['parameters'] ?? [];
        unset($rawParams['__type__']);
        $params = array_map(fn ($p) => is_scalar($p) ? $p : json_encode($p), $rawParams);

        return strtoupper($op['command'] ?? '').' '.implode(' ', $params);
    }

    return $op['query'] ?? '';
}

/** Replace literal values so structurally identical operations collapse to one pattern. */
function normalizeText(string $text): string
{
    $text = preg_replace("/'[^']*'/", '?', $text);
    $text = preg_replace('/\b\d+\b/', '?', $text);

    return trim(preg_replace('/\s+/', ' ', $text));
}

/** First non-vendor frame in the trace, i.e. the line in *application* code that issued the operation. */
function applicationCallSite(array $trace): string
{
    foreach ($trace as $frame) {
        if (empty($frame['isVendor']) && ! empty($frame['file'])) {
            $file = preg_replace('#^.*/app/#', 'app/', $frame['file']);

            return "{$file}:{$frame['line']}";
        }
    }

    return 'unknown';
}

/** Signed Japanese change label, e.g. "99.4% 削減" or "10% 増加" — never a negative percentage. */
function pctLabel(float $from, float $to): string
{
    if ($from <= 0) {
        return '0% 削減';
    }
    $change = round((1 - $to / $from) * 100, 1);

    return $change >= 0 ? "{$change}% 削減" : abs($change).'% 増加';
}

function shortClassName(string $fqcn): string
{
    $parts = explode('\\', $fqcn);

    return end($parts);
}

/** Append a single-route (evaluate mode) section to $lines in place. */
function writeEvaluateSection(array &$lines, array $scenario, array $labels): void
{
    $route = $scenario['route'];

    $lines[] = '### 概要';
    $lines[] = '';
    $lines[] = "- 対象: `{$route['path']}`";
    $lines[] = "- {$labels['op_label']}: 平均 {$route['op_count_avg']}(min {$route['op_count_min']} / max {$route['op_count_max']})";
    $lines[] = "- 応答時間: 平均 {$route['duration_avg']}ms(min {$route['duration_min']} / max {$route['duration_max']})";
    $lines[] = "- {$labels['op_duration_label']}: {$route['op_duration_avg']}ms";
    $lines[] = "- メモリ使用量: {$route['memory_avg_kb']}KB";
    $lines[] = '';

    $lines[] = '### 検出したもの';
    $lines[] = '';
    $lines[] = '**同一パターンの繰り返し**';
    $lines[] = '';
    if (empty($route['duplicate_groups'])) {
        $lines[] = '(同一パターンが閾値以上繰り返された箇所はありませんでした。ただし1サンプルのみの判定のため、問題なしの確証ではありません)';
        $lines[] = '';
    } else {
        $lines[] = '| 実行回数 | パターン | 呼び出し元 |';
        $lines[] = '|---:|---|---|';
        foreach ($route['duplicate_groups'] as $group) {
            $pattern = str_replace('|', '\\|', $group['pattern']);
            $lines[] = "| {$group['count']} | `{$pattern}` | {$group['call_site']} |";
        }
        $lines[] = '';
    }

    if ($scenario['metric'] === 'database' && ! empty($route['models_retrieved'])) {
        $lines[] = '**モデル取得回数**';
        $lines[] = '';
        $lines[] = '| モデル | 取得回数 |';
        $lines[] = '|---|---:|';
        foreach ($route['models_retrieved'] as $model => $count) {
            $lines[] = '| '.shortClassName($model)." | {$count} |";
        }
        $lines[] = '';
    }

    $share = $route['duration_avg'] > 0 ? round($route['op_duration_avg'] / $route['duration_avg'] * 100, 1) : 0;
    $lines[] = "**{$labels['op_duration_label']}が応答時間全体に占める割合**";
    $lines[] = '';
    $lines[] = "- {$labels['op_duration_label']} {$route['op_duration_avg']}ms / 応答時間 {$route['duration_avg']}ms ({$share}%)";
    $lines[] = '';
}

function writeReport(array $scenarioSummaries, int $requestCount, string $outputPath, array $metricLabels): void
{
    $lines = [];
    $lines[] = '# Clockwork 性能比較レポート';
    $lines[] = '';
    $lines[] = '生成日時: '.date('Y-m-d H:i:s T');
    $lines[] = 'サンプル数: 各ルート '.$requestCount.'回(ウォームアップ1回を除く)';
    $lines[] = '';

    foreach ($scenarioSummaries as $scenario) {
        $labels = $metricLabels[$scenario['metric']] ?? $metricLabels['database'];

        $lines[] = "## シナリオ: {$scenario['title']}";
        $lines[] = '';

        if ($scenario['mode'] === 'evaluate') {
            writeEvaluateSection($lines, $scenario, $labels);

            continue;
        }

        [$before, $after] = [$scenario['before'], $scenario['after']];

        $lines[] = '### 概要';
        $lines[] = '';
        $lines[] = "- 対象: `{$before['path']}`(改善前) と `{$after['path']}`(改善後)";
        $lines[] = "- {$labels['op_label']}: {$before['op_count_avg']} → {$after['op_count_avg']} (".pctLabel($before['op_count_avg'], $after['op_count_avg']).')';
        $lines[] = "- 応答時間: {$before['duration_avg']}ms → {$after['duration_avg']}ms (".pctLabel($before['duration_avg'], $after['duration_avg']).')';
        $lines[] = "- {$labels['op_duration_label']}: {$before['op_duration_avg']}ms → {$after['op_duration_avg']}ms (".pctLabel($before['op_duration_avg'], $after['op_duration_avg']).')';
        $lines[] = "- メモリ使用量: {$before['memory_avg_kb']}KB → {$after['memory_avg_kb']}KB (".pctLabel($before['memory_avg_kb'], $after['memory_avg_kb']).')';
        $lines[] = '';

        $lines[] = '### 検出したもの';
        $lines[] = '';
        $lines[] = '**同一パターンの繰り返し**';
        $lines[] = '';
        if (empty($before['duplicate_groups']) && empty($after['duplicate_groups'])) {
            $lines[] = '(同一パターンが閾値以上繰り返されたルートはありませんでした)';
            $lines[] = '';
        }
        foreach ([$before, $after] as $side) {
            if (empty($side['duplicate_groups'])) {
                continue;
            }
            $lines[] = "**{$side['label']} ({$side['path']})**";
            $lines[] = '';
            $lines[] = '| 実行回数 | パターン | 呼び出し元 |';
            $lines[] = '|---:|---|---|';
            foreach ($side['duplicate_groups'] as $group) {
                $pattern = str_replace('|', '\\|', $group['pattern']);
                $lines[] = "| {$group['count']} | `{$pattern}` | {$group['call_site']} |";
            }
            $lines[] = '';
        }

        if ($scenario['metric'] === 'database') {
            $lines[] = '**モデル取得回数**';
            $lines[] = '';
            $lines[] = '| モデル | '.$before['label'].' | '.$after['label'].' |';
            $lines[] = '|---|---:|---:|';
            $models = array_unique(array_merge(array_keys($before['models_retrieved']), array_keys($after['models_retrieved'])));
            foreach ($models as $model) {
                $beforeCount = $before['models_retrieved'][$model] ?? 0;
                $afterCount = $after['models_retrieved'][$model] ?? 0;
                $lines[] = "| ".shortClassName($model)." | {$beforeCount} | {$afterCount} |";
            }
            $lines[] = '';
        }

        $lines[] = "**{$labels['op_duration_label']}が応答時間全体に占める割合**";
        $lines[] = '';
        foreach ([$before, $after] as $side) {
            $share = $side['duration_avg'] > 0 ? round($side['op_duration_avg'] / $side['duration_avg'] * 100, 1) : 0;
            $lines[] = "- {$side['label']}: {$labels['op_duration_label']} {$side['op_duration_avg']}ms / 応答時間 {$side['duration_avg']}ms ({$share}%)";
        }
        $lines[] = '';
        $lines[] = $scenario['metric'] === 'database'
            ? '> この割合が低いほど、クエリ自体よりも「クエリの往復回数(ネットワーク/PHPオーバーヘッド)」がボトルネックであることを示唆します。'
            : '> ローカル/低遅延環境ではキャッシュサーバーへの1回あたりの往復時間が短いため差は小さめに出ますが、実際のネットワーク越しのRedis/Memcachedではラウンドトリップのコストが支配的になり、この差はより大きくなります。';
        $lines[] = '';

        $lines[] = '### 改善の詳細';
        $lines[] = '';
        $lines[] = "| ルート | 平均{$labels['op_label']} | {$labels['op_label']} min/max | 平均応答時間(ms) | 応答時間 min/max(ms) | 平均{$labels['op_duration_label']}(ms) | 平均メモリ(KB) |";
        $lines[] = '|---|---:|---:|---:|---:|---:|---:|';
        foreach ([$before, $after] as $side) {
            $lines[] = "| {$side['label']} ({$side['path']}) | {$side['op_count_avg']} | {$side['op_count_min']} / {$side['op_count_max']} | {$side['duration_avg']} | {$side['duration_min']} / {$side['duration_max']} | {$side['op_duration_avg']} | {$side['memory_avg_kb']} |";
        }
        $lines[] = '';
    }

    $lines[] = '> 応答時間は環境(ディスクI/O・DBキャッシュ/Redis接続のウォーム状態)の影響を受けやすいため、'
        .'操作回数(クエリ数・コマンド数)の変化がより安定した比較指標です。';
    $lines[] = '';

    $dir = dirname($outputPath);
    if ($dir !== '' && $dir !== '.' && ! is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    file_put_contents($outputPath, implode("\n", $lines)."\n");
}

function main(): int
{
    global $metricLabels;

    $args = parseArgs($GLOBALS['argv']);
    $config = buildConfig($args);
    $baseUrl = rtrim($config['baseUrl'], '/');
    $requestCount = max(1, (int) $config['requests']);

    $scenarioSummaries = [];

    foreach ($config['scenarios'] as $scenario) {
        echo "=== {$scenario['title']} ===\n";

        $isEvaluate = isset($scenario['route']);
        $sideKeys = $isEvaluate ? ['route'] : ['before', 'after'];

        $sides = [];
        foreach ($sideKeys as $side) {
            $route = $scenario[$side];
            $url = $baseUrl.$route['path'];
            echo "Measuring {$route['label']} ({$route['path']}) ...\n";

            // Warm-up request: primes opcache / view cache / connections so
            // timed runs aren't dominated by one-time cold-start cost.
            fetchOnce($url, $scenario['metric']);

            $samples = [];
            for ($i = 0; $i < $requestCount; $i++) {
                $sample = fetchOnce($url, $scenario['metric']);
                if ($sample === null) {
                    echo "  request #{$i} failed or had no Clockwork data, skipping\n";

                    continue;
                }
                $samples[] = $sample;
                echo "  #{$i}: {$sample['op_count']} ops, ".number_format($sample['duration_ms'], 1)." ms\n";
            }

            if (empty($samples)) {
                fwrite(STDERR, "No successful samples for {$route['path']}, aborting.\n");

                return 1;
            }

            $sides[$side] = summarizeSamples($route, $samples, $scenario['metric']);
        }

        $reportSide = $isEvaluate ? $sides['route'] : $sides['before'];
        if (! empty($reportSide['duplicate_groups'])) {
            echo "  {$reportSide['label']}: possible N+1 patterns detected —\n";
            foreach ($reportSide['duplicate_groups'] as $group) {
                echo "    x{$group['count']}  {$group['pattern']}  ({$group['call_site']})\n";
            }
        }

        $scenarioSummaries[] = $isEvaluate
            ? ['title' => $scenario['title'], 'metric' => $scenario['metric'], 'mode' => 'evaluate', 'route' => $sides['route']]
            : ['title' => $scenario['title'], 'metric' => $scenario['metric'], 'mode' => 'compare', 'before' => $sides['before'], 'after' => $sides['after']];
    }

    writeReport($scenarioSummaries, $requestCount, $config['output'], $metricLabels);
    echo "Report written to {$config['output']}\n";

    return 0;
}

exit(main());
