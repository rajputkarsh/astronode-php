<?php

declare(strict_types=1);

/**
 * Generate src/Generated/ - one named method per OpenAPI operation, grouped by
 * tag - from openapi.json. Pure PHP, deterministic. The naming rule is the
 * TypeScript and Python generators' (sdks/python/api-client/gen_operations.py),
 * cased for PHP:
 *
 *   POST /v1/charts/birth          -> $client->charts->birth($body)
 *   POST /v1/dosha/sade-sati       -> $client->doshas->sadeSati($body)
 *   GET  /v1/reports/{id}          -> $client->reports->get(['id' => ...])
 *   GET  /v1/horoscope/daily/{sign} -> $client->horoscope->daily(['sign' => 'Aries'])
 *   GET  /v1/reports/{id}/pdf      -> $client->reports->pdf(['id' => ...])  (a file: raw bytes)
 *
 * Usage:
 *   php bin/generate.php                 write src/Generated from ./openapi.json
 *   php bin/generate.php --sync          first copy ../../specs/api.openapi.json (monorepo only)
 *   php bin/generate.php --check         exit 1 if src/Generated (or, in the monorepo,
 *                                        openapi.json) is stale
 */

const VERBS = ['get', 'post', 'put', 'patch', 'delete'];
const VERB_WORD = ['get' => 'get', 'post' => 'compute', 'put' => 'update', 'patch' => 'patch', 'delete' => 'remove'];

$root = dirname(__DIR__);
$specPath = $root . '/openapi.json';
$monorepoSpec = $root . '/../../specs/api.openapi.json';
$outDir = $root . '/src/Generated';
$args = array_slice($argv, 1);
$check = in_array('--check', $args, true);

if (in_array('--sync', $args, true)) {
    if (!is_file($monorepoSpec)) {
        fwrite(STDERR, "generate: --sync needs ../../specs/api.openapi.json (monorepo checkout)\n");
        exit(1);
    }
    copy($monorepoSpec, $specPath);
}

function snake(string $s): string
{
    $parts = array_values(array_filter(preg_split('/[^A-Za-z0-9]+/', $s) ?: [], static fn ($p) => $p !== ''));
    return implode('_', array_map('strtolower', $parts));
}

function norm(string $s): string
{
    return (string) preg_replace('/s$/', '', (string) preg_replace('/[^a-z0-9]/', '', strtolower($s)));
}

function camel(string $snake): string
{
    $parts = explode('_', $snake);
    return $parts[0] . implode('', array_map('ucfirst', array_slice($parts, 1)));
}

function studly(string $snake): string
{
    return ucfirst(camel($snake));
}

function methodName(string $verb, string $path, string $tag): string
{
    $segs = array_values(array_filter(explode('/', $path), static fn ($s) => $s !== ''));
    if ($segs && $segs[0] === 'v1') {
        array_shift($segs);
    }
    $nameSegs = array_values(array_filter($segs, static fn ($s) => !preg_match('/^\{.*\}$/', $s)));
    if (count($nameSegs) > 1 && norm($nameSegs[0]) === norm($tag)) {
        array_shift($nameSegs);
    }
    $name = snake(implode(' ', $nameSegs));
    if ($name === '' || norm($name) === norm($tag)) {
        $name = VERB_WORD[$verb] ?? $verb;
    }
    return $name;
}

function phpString(string $s): string
{
    return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $s) . "'";
}

/** A success response that is a file (application/pdf), not a JSON envelope. */
function isFile(array $op): bool
{
    foreach (($op['responses'] ?? []) as $status => $r) {
        if (preg_match('/^2\d\d$/', (string) $status) && isset($r['content']['application/json'])) {
            return false;
        }
    }
    return true;
}

function docText(string $s): string
{
    return trim((string) preg_replace('/\s+/', ' ', str_replace('*/', '* /', $s)));
}

$spec = json_decode((string) file_get_contents($specPath), true, 512, JSON_THROW_ON_ERROR);
$groups = [];
$total = 0;
foreach ($spec['paths'] as $path => $item) {
    if ($path === '/v1/openapi.json') {
        continue;
    }
    foreach (VERBS as $verb) {
        $op = $item[$verb] ?? null;
        if (!is_array($op)) {
            continue;
        }
        $total++;
        $tag = $op['tags'][0] ?? 'Default';
        $group = snake($tag);
        $name = methodName($verb, $path, $tag);
        if (isset($groups[$group][$name])) {
            $alt = $name . '_' . $verb;
            $name = !isset($groups[$group][$alt]) ? $alt : $name . '_' . snake($path);
        }
        if (isset($groups[$group][$name])) {
            fwrite(STDERR, "generate: name collision for {$verb} {$path} ({$group}.{$name})\n");
            exit(1);
        }
        $params = array_merge($item['parameters'] ?? [], $op['parameters'] ?? []);
        $groups[$group][$name] = [
            'verb' => strtoupper($verb),
            'path' => $path,
            'tag' => $tag,
            'file' => isFile($op),
            'hasBody' => isset($op['requestBody']['content']['application/json']),
            'pathParams' => array_values(array_map(static fn ($p) => $p['name'], array_filter($params, static fn ($p) => ($p['in'] ?? '') === 'path'))),
            'queryParams' => array_values(array_map(static fn ($p) => $p['name'], array_filter($params, static fn ($p) => ($p['in'] ?? '') === 'query'))),
            'summary' => docText((string) ($op['summary'] ?? '')),
        ];
    }
}
ksort($groups);

$files = [];
$reserved = ['abstract', 'and', 'array', 'as', 'callable', 'class', 'const', 'default', 'echo', 'empty', 'enum', 'eval', 'exit', 'fn', 'function', 'global', 'include', 'list', 'match', 'new', 'null', 'object', 'or', 'parent', 'print', 'readonly', 'require', 'resource', 'self', 'static', 'string', 'int', 'float', 'bool', 'mixed', 'void', 'iterable', 'never', 'true', 'false', 'use', 'var', 'yield', 'interface', 'trait', 'namespace'];
$mapped = 0;
foreach ($groups as $group => $methods) {
    $class = studly($group);
    if (in_array(strtolower($class), $reserved, true) || !preg_match('/^[A-Z][A-Za-z0-9]*$/', $class)) {
        fwrite(STDERR, "generate: group '{$group}' does not make a valid PHP class name\n");
        exit(1);
    }
    ksort($methods);
    $body = [];
    foreach ($methods as $snakeName => $m) {
        $name = camel($snakeName);
        if (!preg_match('/^[a-z][A-Za-z0-9]*$/', $name)) {
            fwrite(STDERR, "generate: '{$snakeName}' does not make a valid PHP method name\n");
            exit(1);
        }
        $doc = ['    /**'];
        if ($m['summary'] !== '') {
            $doc[] = '     * ' . $m['summary'];
            $doc[] = '     *';
        }
        $doc[] = '     * `' . $m['verb'] . ' ' . $m['path'] . '`';
        if ($m['queryParams']) {
            $doc[] = '     * Query parameters (pass as `$options[\'query\']`): ' . implode(', ', array_map(static fn ($q) => '`' . $q . '`', $m['queryParams'])) . '.';
        }
        $doc[] = '     *';
        $hasPath = (bool) $m['pathParams'];
        if ($hasPath) {
            $doc[] = '     * @param array<string,mixed> $params path parameters: ' . implode(', ', array_map(static fn ($p) => '`' . $p . '`', $m['pathParams']));
        }
        if ($m['hasBody']) {
            $doc[] = '     * @param array<string,mixed>|object|null $body request body';
        }
        $doc[] = '     * @param array<string,mixed> $options query, timeout, maxRetries, idempotencyKey, headers';
        $doc[] = $m['file'] ? '     * @return string the raw bytes of the file' : '     * @return mixed the unwrapped `data`';
        $doc[] = '     */';
        $verb = phpString($m['verb']);
        $path = phpString($m['path']);
        // `bytes` returns the raw file; both spellings are read by scripts/check-sdk-parity.mjs.
        $fn = $m['file'] ? 'bytes' : 'data';
        $ret = $m['file'] ? 'string' : 'mixed';
        if ($hasPath && $m['hasBody']) {
            $sig = 'array $params, mixed $body = null, array $options = []';
            $call = "\$this->client->{$fn}({$verb}, {$path}, \$body, \$params, \$options)";
        } elseif ($hasPath) {
            $sig = 'array $params, array $options = []';
            $call = "\$this->client->{$fn}({$verb}, {$path}, null, \$params, \$options)";
        } elseif ($m['hasBody']) {
            $sig = 'mixed $body = null, array $options = []';
            $call = "\$this->client->{$fn}({$verb}, {$path}, \$body, null, \$options)";
        } else {
            $sig = 'array $options = []';
            $call = "\$this->client->{$fn}({$verb}, {$path}, null, null, \$options)";
        }
        $body[] = implode("\n", $doc);
        $body[] = "    public function {$name}({$sig}): {$ret}\n    {\n        return {$call};\n    }\n";
        $mapped++;
    }
    $files["Resources/{$class}.php"] = "<?php\n\n// AUTO-GENERATED by bin/generate.php from openapi.json - DO NOT EDIT.\n\ndeclare(strict_types=1);\n\nnamespace Astronode\\ApiClient\\Generated\\Resources;\n\nuse Astronode\\ApiClient\\Resource;\n\n/** " . docText($methods[array_key_first($methods)]['tag']) . " operations. */\nfinal class {$class} extends Resource\n{\n" . implode("\n", $body) . "}\n";
}

if ($mapped !== $total) {
    fwrite(STDERR, "generate: mapped {$mapped} of {$total} operations\n");
    exit(1);
}

$props = [];
$wires = [];
foreach (array_keys($groups) as $group) {
    $class = studly($group);
    $prop = camel($group);
    $props[] = "    public readonly Resources\\{$class} \${$prop};";
    $wires[] = "        \$this->{$prop} = new Resources\\{$class}(\$this);";
}
$files['GeneratedClient.php'] = "<?php\n\n// AUTO-GENERATED by bin/generate.php from openapi.json - DO NOT EDIT.\n\ndeclare(strict_types=1);\n\nnamespace Astronode\\ApiClient\\Generated;\n\n/**\n * The resource groups of {@see \\Astronode\\ApiClient\\Client}: {$total} operations in " . count($groups) . " groups.\n *\n * @internal\n */\nabstract class GeneratedClient\n{\n" . implode("\n", $props) . "\n\n    protected function wireResources(): void\n    {\n        /** @var \\Astronode\\ApiClient\\Client \$this */\n" . implode("\n", $wires) . "\n    }\n}\n";

$existing = [];
foreach (array_merge(glob($outDir . '/*.php') ?: [], glob($outDir . '/Resources/*.php') ?: []) as $f) {
    $existing[substr($f, strlen($outDir) + 1)] = (string) file_get_contents($f);
}

if ($check) {
    $stale = [];
    foreach ($files as $rel => $content) {
        if (($existing[$rel] ?? null) !== $content) {
            $stale[] = $rel;
        }
    }
    foreach (array_keys($existing) as $rel) {
        if (!isset($files[$rel])) {
            $stale[] = $rel . ' (should not exist)';
        }
    }
    if (is_file($monorepoSpec) && file_get_contents($monorepoSpec) !== file_get_contents($specPath)) {
        $stale[] = 'openapi.json differs from specs/api.openapi.json (run with --sync)';
    }
    if ($stale) {
        fwrite(STDERR, "generate --check: stale:\n  " . implode("\n  ", $stale) . "\nRun: php bin/generate.php --sync\n");
        exit(1);
    }
    echo "generate --check: src/Generated is current ({$total} operations, " . count($groups) . " groups)\n";
    exit(0);
}

@mkdir($outDir . '/Resources', 0777, true);
foreach (array_keys($existing) as $rel) {
    if (!isset($files[$rel])) {
        unlink($outDir . '/' . $rel);
    }
}
foreach ($files as $rel => $content) {
    file_put_contents($outDir . '/' . $rel, $content);
}
echo "generate: {$total} operations in " . count($groups) . " groups -> src/Generated\n";
