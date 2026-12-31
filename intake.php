<?php
declare(strict_types=1);

/**
 * Validates and structures startup submissions.
 *
 *   php intake.php submissions.json > result.json
 *
 * Nothing is rejected or deleted here. Each submission gets a status that tells a person what to do next.
 */

const STAGES = ['idea', 'prototype', 'mvp', 'first_customers', 'scaling'];
const REQUIRED = ['company', 'website', 'contact_email', 'stage', 'pitch'];

/** "https://www.Example.ch/en" and "example.ch" are the same website. */
function websiteHost(string $url): ?string
{
    $url = trim($url);
    if ($url === '') return null;
    if (!preg_match('~^https?://~i', $url)) $url = 'https://' . $url;
    $host = parse_url($url, PHP_URL_HOST);
    if (!is_string($host) || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || !str_contains($host, '.')) {
        return null;
    }
    return preg_replace('~^www\.~', '', strtolower($host));
}

/** "Alpenspore GmbH" and "AlpenSpore" are the same name. */
function companyKey(string $name): string
{
    $name = preg_replace('~\b(ag|gmbh|sa|sàrl|sarl|sagl|ltd|inc)\b\.?~iu', '', $name);
    return preg_replace('~[^\p{L}\p{N}]+~u', '', mb_strtolower($name));
}

/** Returns the cleaned fields and a list of problems a founder can fix. */
function structure(array $raw): array
{
    $data = [];
    foreach (REQUIRED as $field) {
        $data[$field] = is_string($raw[$field] ?? null) ? trim($raw[$field]) : '';
    }
    $issues = [];
    foreach (REQUIRED as $field) {
        if ($data[$field] === '') $issues[] = ['field' => $field, 'problem' => 'missing'];
    }

    $host = websiteHost($data['website']);
    if ($data['website'] !== '' && $host === null) $issues[] = ['field' => 'website', 'problem' => 'invalid'];
    $data['website'] = $host === null ? null : "https://$host";

    $data['contact_email'] = strtolower($data['contact_email']);
    if ($data['contact_email'] !== '' && !filter_var($data['contact_email'], FILTER_VALIDATE_EMAIL)) {
        $issues[] = ['field' => 'contact_email', 'problem' => 'invalid'];
    }

    // A stage is never guessed from the pitch: an unknown value goes back to the founder.
    $stage = preg_replace('~[\s-]+~', '_', strtolower($data['stage']));
    if ($stage !== '' && !in_array($stage, STAGES, true)) $issues[] = ['field' => 'stage', 'problem' => 'unknown'];
    $data['stage'] = in_array($stage, STAGES, true) ? $stage : null;

    return [$data, $issues];
}

function processSubmissions(array $submissions): array
{
    usort($submissions, fn($a, $b) => strtotime($a['submitted_at'] ?? '') <=> strtotime($b['submitted_at'] ?? ''));

    $seen = ['website' => [], 'company' => []];
    $result = [];
    foreach ($submissions as $raw) {
        [$data, $issues] = structure($raw);
        $keys = array_filter([
            'website' => $data['website'],
            'company' => companyKey($data['company']),
        ]);

        $original = null;
        $matchedOn = [];
        foreach ($keys as $type => $key) {
            if (isset($seen[$type][$key])) {
                $original ??= $seen[$type][$key];
                $matchedOn[] = $type;
            } else {
                $seen[$type][$key] = $raw['id'];
            }
        }

        $result[] = [
            'id' => $raw['id'],
            'submitted_at' => $raw['submitted_at'],
            'status' => $original ? 'possible_duplicate' : ($issues ? 'needs_information' : 'ready_for_review'),
            'duplicate_of' => $original,
            'matched_on' => $matchedOn,
            'issues' => $issues,
            'data' => $data,
        ];
    }
    return $result;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $file = $argv[1] ?? '';
    $input = is_file($file) ? json_decode(file_get_contents($file), true) : null;
    if (!is_array($input)) {
        fwrite(STDERR, "Usage: php intake.php submissions.json\n");
        exit(1);
    }
    echo json_encode(processSubmissions($input), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
}
