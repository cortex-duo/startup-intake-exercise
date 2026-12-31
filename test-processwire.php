<?php namespace ProcessWire;

/**
 * Runs the module inside a real ProcessWire site. Use a test site: it adds and removes submissions.
 * php test-processwire.php /path/to/processwire
 */
if (PHP_SAPI !== 'cli') exit;
$root = rtrim($argv[1] ?? '', '/');
if (!is_file("$root/index.php")) exit("Usage: php test-processwire.php /path/to/processwire\n");
require "$root/index.php";
$wire = wire();
$pages = $wire->pages;
$intake = $wire->modules->get('StartupIntake');
if ($pages->count('template=submission, include=all')) exit("This site already has submissions. Use an empty test site.\n");
$admin = $wire->users->get($wire->config->superUserPageID);
$guest = $wire->users->getGuestUser();
$failed = 0;
$made = [];

function check(string $what, bool $ok): void { global $failed; echo $ok ? 'ok    ' : 'FAIL  ', $what, "\n"; if (!$ok) $failed++; }
function refused(callable $work): bool { try { $work(); return false; } catch (WireException $e) { return true; } }
$again = function (Page $p) use ($pages) { $p = $pages->getFresh($p->id); $p->of(false); return $p; };

$wire->users->setCurrentUser($guest);
$raw = json_decode(file_get_contents(__DIR__ . '/submissions.json'), true);
[$first, $second, $third] = $made = array_map(fn($r) => $intake->submit($r), $raw);

check('complete submission is ready for review', $again($first)->si_status === 'ready_for_review');
check('missing stage asks for information', $again($second)->si_status === 'needs_information');
check('duplicate points at the first submission', $again($third)->si_status === 'possible_duplicate' && (int) $again($third)->si_duplicate_of === $first->id);
check('submissions are not public', $first->isUnpublished() && !$first->viewable($guest));

$intake->complete($second, ['stage' => 'Prototype']);
check('it moves on once the stage is sent', $again($second)->si_status === 'ready_for_review');
$intake->complete($first, ['pitch' => 'A new pitch']);
check('editing the first does not make it a duplicate of a later one', $again($first)->si_status === 'ready_for_review');

$odd = $made[] = $intake->submit(['company' => '<b>X</b>", id>0, (title=', 'website' => ['x'], 'contact_email' => 'a@b', 'stage' => "' OR 1", 'pitch' => '<script>x</script>Hi']);
check('hostile input is stored as plain text', $again($odd)->si_status === 'needs_information' && !str_contains($again($odd)->si_pitch, '<script'));
$empty = $made[] = $intake->submit([]);
$empty2 = $made[] = $intake->submit([]);
check('two empty forms are not duplicates of each other', $again($empty2)->si_status === 'needs_information');

check('nobody signed in: no decision', refused(fn() => $intake->decide($first, 'approved')));
check('no checkout before a decision', refused(fn() => $intake->checkoutUrl($first, 'https://checkout.example/badge')));
check('no badge before a decision', refused(fn() => $intake->badgePaid($first, 'pay_0')));
check('other code cannot save an approval', refused(function () use ($first, $again) { $p = $again($first); $p->si_status = 'approved'; $p->save(); }));
check('nor through a single field', refused(function () use ($first, $again) { $p = $again($first); $p->si_status = 'approved'; $p->save('si_status'); }));
check('nor through setAndSave', refused(fn() => $again($first)->setAndSave('si_status', 'approved')));
check('status is unchanged after those attempts', $again($first)->si_status === 'ready_for_review');

$wire->users->setCurrentUser($admin);
check('missing information cannot be approved', refused(fn() => $intake->decide($empty, 'approved')));
$stale = $again($first);
$stale->si_status; // Fields load on first use, so read it while it is still undecided.
$intake->decide($first, 'approved', 'Strong team');
$p = $again($first);
check('approval records who and when', $p->si_status === 'approved' && $p->si_decided_by === $admin->name && $p->getUnformatted('si_decided_at') > time() - 60);
check('a decision is final', refused(fn() => $intake->decide($first, 'declined')));
$intake->decide($third, 'declined');
check('a declined startup gets no checkout', refused(fn() => $intake->checkoutUrl($third, 'https://checkout.example/badge')));
$wire->users->setCurrentUser($guest);
check('a founder cannot change a decided submission', refused(fn() => $intake->complete($first, ['company' => 'Other'])));

check('an outdated copy cannot overwrite a decision', refused(function () use ($stale) { $stale->si_pitch = 'late edit'; $stale->save(); }) && $again($first)->si_status === 'approved');

parse_str(parse_url($intake->checkoutUrl($first, 'https://checkout.example/badge'), PHP_URL_QUERY), $query);
check('checkout link opens the right submission', $intake->fromCheckout($query)?->id === $first->id);
check('changed submission number is refused', $intake->fromCheckout(['submission' => $second->id] + $query) === null);
check('changed end date is refused', $intake->fromCheckout(['until' => $query['until'] + 1] + $query) === null);
parse_str(parse_url($intake->checkoutUrl($first, 'https://checkout.example/badge', -1), PHP_URL_QUERY), $old);
check('expired link is refused', $intake->fromCheckout($old) === null);
check('empty query is refused', $intake->fromCheckout([]) === null);
check('payment is recorded once', $intake->badgePaid($first, 'pay_1') === true && $intake->badgePaid($first, 'pay_2') === false && $again($first)->si_badge_ref === 'pay_1');
check('payment does not change the decision', $again($first)->si_status === 'approved');
check('uninstalling is refused while submissions exist', refused(fn() => $intake->___uninstall()));

// Six people send the same startup at the same moment.
$code = 'namespace ProcessWire; require $argv[1] . "/index.php"; wire()->modules->get("StartupIntake")->submit(["company" => "Gleichzeitig AG", "website" => "gleichzeitig.example", "contact_email" => "a@gleichzeitig.example", "stage" => "idea", "pitch" => "Same time"]);';
$running = [];
for ($i = 0; $i < 6; $i++) $running[] = proc_open([PHP_BINARY, '-r', $code, $root], [], $pipes);
foreach ($running as $process) proc_close($process);
$same = $pages->find('template=submission, si_host=gleichzeitig.example, include=all, sort=id')->getArray();
$made = array_merge($made, $same);
$statuses = array_map(fn($p) => $p->si_status, $same);
check('six at once: one original, five duplicates', count($same) === 6 && $statuses[0] === 'ready_for_review' && count(array_keys($statuses, 'possible_duplicate')) === 5);

$wire->users->setCurrentUser($admin);
foreach (array_reverse($made) as $page) $pages->delete($page);
echo $failed ? "\n$failed failed\n" : "\nAll checks passed\n";
exit($failed ? 1 : 0);
