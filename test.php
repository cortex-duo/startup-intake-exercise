<?php
declare(strict_types=1);
require __DIR__ . '/intake.php';

$failed = 0;
function check(string $what, mixed $actual, mixed $expected): void
{
    global $failed;
    $ok = $actual === $expected;
    $failed += $ok ? 0 : 1;
    echo ($ok ? 'ok    ' : 'FAIL  '), $what, $ok ? '' : ' got ' . json_encode($actual), "\n";
}

$r = processSubmissions(json_decode(file_get_contents(__DIR__ . '/submissions.json'), true));
check('complete submission is ready for review', $r[0]['status'], 'ready_for_review');
check('stage is stored in one spelling', $r[0]['data']['stage'], 'mvp');
check('missing stage needs information', $r[1]['status'], 'needs_information');
check('the missing field is named', $r[1]['issues'], [['field' => 'stage', 'problem' => 'missing']]);
check('duplicate points to the first submission', [$r[2]['status'], $r[2]['duplicate_of']], ['possible_duplicate', 'S-001']);
check('duplicate says what matched', $r[2]['matched_on'], ['website', 'company']);
check('nothing is dropped', count($r), 3);

check('an unknown stage is not guessed', structure(['stage' => 'soon'])[0]['stage'], null);
check('websites are compared by host', websiteHost('HTTP://WWW.Example.ch/en?x=1'), 'example.ch');
check('a bad website is caught', websiteHost('not a site'), null);
check('empty companies do not match each other',
    array_column(processSubmissions([['id' => 'A', 'submitted_at' => '2026-01-01'], ['id' => 'B', 'submitted_at' => '2026-01-02']]), 'status'),
    ['needs_information', 'needs_information']);
exit($failed ? 1 : 0);
