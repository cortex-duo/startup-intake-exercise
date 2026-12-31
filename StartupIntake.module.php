<?php namespace ProcessWire;

require_once __DIR__ . '/intake.php';

/**
 * Checks startup submissions when they are saved, keeps the decision with people,
 * and lets only approved submissions reach the badge checkout.
 *
 * $intake = $modules->get('StartupIntake');
 * $page = $intake->submit([...form values...]);
 */
class StartupIntake extends WireData implements Module
{
    const TEMPLATE = 'submission';
    const DECISIONS = ['approved', 'declined'];

    /** Fields the founder fills in: exercise field name => ProcessWire field name. */
    const INPUT = ['company' => 'title', 'website' => 'si_website', 'contact_email' => 'si_email', 'stage' => 'si_stage', 'pitch' => 'si_pitch'];

    /** Fields only this module may write. */
    const LOCKED = ['si_status', 'si_issues', 'si_host', 'si_company_key', 'si_stage_key', 'si_duplicate_of',
        'si_decided_by', 'si_decided_at', 'si_note', 'si_badge_ref', 'si_badge_at'];

    /** True while this module itself is saving. */
    private bool $internal = false;

    public static function getModuleInfo()
    {
        return [
            'title' => 'Startup Intake',
            'version' => 1,
            'summary' => 'Validates startup submissions, finds duplicates and protects the human decision.',
            'autoload' => true,
            'singular' => true,
            'requires' => ['ProcessWire>=3.0.200', 'PHP>=8.1'],
            'installs' => ['ProcessStartupIntake'],
            'permissions' => ['intake-review' => 'Review startup submissions'],
        ];
    }

    public function init()
    {
        $this->pages->addHookBefore('saveReady', $this, 'hookSaveReady');
        // saveField() skips saveReady, so guard it as well.
        $this->pages->addHookBefore('saveFieldReady', $this, 'hookSaveFieldReady');
    }

    // ---------------------------------------------------------------- intake

    /** Stores a new submission as an unpublished page and returns it with its status. */
    public function submit(array $raw): Page
    {
        $page = new Page($this->templates->get(self::TEMPLATE));
        $page->parent = $this->container();
        $page->name = 's-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $page->addStatus(Page::statusUnpublished);
        return $this->fill($page, $raw);
    }

    /** Adds what a founder sent later, for example a missing stage. Decided submissions stay as they are. */
    public function complete(Page $page, array $raw): Page
    {
        $this->assertSubmission($page);
        return $this->fill($page, $raw);
    }

    private function fill(Page $page, array $raw): Page
    {
        $page->of(false);
        foreach (self::INPUT as $key => $field) {
            if (!isset($raw[$key])) continue;
            $value = is_string($raw[$key]) ? $raw[$key] : '';
            $page->set($field, $key === 'pitch'
                ? $this->sanitizer->textarea($value, ['maxLength' => 5000])
                : $this->sanitizer->text($value));
        }
        // Two people pressing "send" at the same moment must not both count as the first.
        $this->locked(function () use ($page) {
            if ($page->id && $this->isDecided($this->fresh($page))) throw new WireException($this->_('This submission has already been decided.'));
            $page->save();
        });
        return $page;
    }

    public function hookSaveReady(HookEvent $event)
    {
        $page = $event->arguments(0);
        if ($page->template->name !== self::TEMPLATE) return;
        if (!$this->internal) {
            foreach (self::LOCKED as $field) {
                if ($page->isChanged($field)) $this->refuse($field);
            }
        }
        if ($this->isDecided($page)) return;
        // $page may have been loaded before a reviewer decided; never overwrite that decision.
        if ($page->id && $this->isDecided($this->fresh($page))) throw new WireException($this->_('This submission has already been decided.'));
        $this->check($page);
    }

    public function hookSaveFieldReady(HookEvent $event)
    {
        [$page, $field] = [$event->arguments(0), $event->arguments(1)];
        if ($page->template->name === self::TEMPLATE && !$this->internal && in_array($field->name, self::LOCKED, true)) {
            $this->refuse($field->name);
        }
    }

    private function refuse(string $field): void
    {
        throw new WireException(sprintf($this->_('%s can only be changed on the review page.'), $field));
    }

    /** Runs the same rules as the exercise and looks for duplicates among all earlier submissions. */
    private function check(Page $page): void
    {
        $raw = [];
        foreach (self::INPUT as $key => $field) $raw[$key] = (string) $page->getUnformatted($field);
        [$data, $issues] = \structure($raw);

        $page->si_host = (string) \websiteHost($raw['website']);
        $page->si_company_key = \companyKey($data['company']);
        $page->si_stage_key = (string) $data['stage'];
        $page->si_issues = $issues ? json_encode($issues) : '';
        $original = $this->findOriginal($page);
        $page->si_duplicate_of = $original->id ?: '';
        $page->si_status = $original->id ? 'possible_duplicate' : ($issues ? 'needs_information' : 'ready_for_review');
    }

    private function findOriginal(Page $page): Page
    {
        $match = [];
        foreach (['si_host', 'si_company_key'] as $field) {
            $value = (string) $page->get($field);
            if ($value !== '') $match[] = "($field=" . $this->sanitizer->selectorValue($value) . ')';
        }
        if (!$match) return new NullPage();
        $earlier = $page->id ? ", id<$page->id" : '';
        return $this->pages->get('template=' . self::TEMPLATE . ', include=all, status<' . Page::statusTrash
            . "$earlier, sort=id, " . implode(', ', $match));
    }

    public function issues(Page $page): array
    {
        return json_decode((string) $page->getUnformatted('si_issues'), true) ?: [];
    }

    // -------------------------------------------------------------- decision

    public function isDecided(Page $page): bool
    {
        return in_array($page->getUnformatted('si_status'), self::DECISIONS, true);
    }

    /** Records a person's decision. Code without a signed-in reviewer cannot get past the first line. */
    public function decide(Page $page, string $decision, string $note = ''): Page
    {
        if (!$this->user->isLoggedin() || !$this->user->hasPermission('intake-review')) throw new WirePermissionException($this->_('A reviewer must be signed in.'));
        $this->assertSubmission($page);
        if (!in_array($decision, self::DECISIONS, true)) throw new WireException($this->_('Unknown decision.'));

        return $this->locked(function () use ($page, $decision, $note) {
            $page = $this->fresh($page);
            if ($this->isDecided($page)) throw new WireException($this->_('This submission has already been decided.'));
            if ($decision === 'approved' && $this->issues($page)) throw new WireException($this->_('Information is still missing.'));
            $page->setAndSave([
                'si_status' => $decision,
                'si_decided_by' => $this->user->name,
                'si_decided_at' => time(),
                'si_note' => $this->sanitizer->textarea($note),
            ]);
            $this->log->save('startup-intake', "$page->id $decision");
            return $page;
        });
    }

    // -------------------------------------------------------- badge checkout

    /** A link to the separate checkout. Only approved submissions get one. */
    public function checkoutUrl(Page $page, string $checkout, int $days = 14): string
    {
        if ($this->fresh($page)->si_status !== 'approved') throw new WireException($this->_('Only approved submissions can buy a badge.'));
        $until = time() + $days * 86400;
        return $checkout . (str_contains($checkout, '?') ? '&' : '?')
            . http_build_query(['submission' => $page->id, 'until' => $until, 'key' => $this->sign($page->id, $until)]);
    }

    /** The checkout calls this first. Returns the submission, or null if the link is altered, expired or no longer valid. */
    public function fromCheckout(array $query): ?Page
    {
        $id = (int) ($query['submission'] ?? 0);
        $until = (int) ($query['until'] ?? 0);
        $key = is_string($query['key'] ?? null) ? $query['key'] : '';
        if ($until < time() || !hash_equals($this->sign($id, $until), $key)) return null;
        $page = $this->pages->getFresh($id);
        return $page->id && $page->template->name === self::TEMPLATE && $page->si_status === 'approved' ? $page : null;
    }

    /** Call from the payment webhook, after checking the provider's signature. Safe to call twice. */
    public function badgePaid(Page $page, string $reference): bool
    {
        $this->assertSubmission($page);
        return $this->locked(function () use ($page, $reference) {
            $page = $this->fresh($page);
            if ($page->si_status !== 'approved') throw new WireException($this->_('Only approved submissions can buy a badge.'));
            if ($page->si_badge_ref) return false;
            $page->setAndSave(['si_badge_ref' => $this->sanitizer->text($reference), 'si_badge_at' => time()]);
            return true;
        });
    }

    private function sign(int $id, int $until): string
    {
        return hash_hmac('sha256', "$id|$until", (string) $this->modules->getConfig($this, 'secret'));
    }

    // --------------------------------------------------------------- helpers

    public function container(): Page
    {
        return $this->pages->get('/submissions/, include=all');
    }

    private function fresh(Page $page): Page
    {
        $page = $this->pages->getFresh($page->id);
        $page->of(false);
        return $page;
    }

    private function assertSubmission(Page $page): void
    {
        if (!$page->id || $page->template->name !== self::TEMPLATE) throw new WireException($this->_('Not a submission.'));
    }

    /** Runs $work alone: one submission or decision at a time, also across web requests. */
    private function locked(callable $work): mixed
    {
        $db = $this->database;
        $name = 'intake-' . substr(md5($this->config->dbName), 0, 12);
        $query = $db->prepare('SELECT GET_LOCK(:name, 10)');
        $query->execute([':name' => $name]);
        if ((int) $query->fetchColumn() !== 1) throw new WireException($this->_('Please try again in a moment.'));
        $before = $this->internal;
        $this->internal = true;
        try {
            return $work();
        } finally {
            $this->internal = $before;
            $db->prepare('SELECT RELEASE_LOCK(:name)')->execute([':name' => $name]);
        }
    }

    // --------------------------------------------------------------- install

    private function fieldList(): array
    {
        return [
            'si_website' => ['FieldtypeText', 'Website'],
            'si_email' => ['FieldtypeText', 'Contact email'],
            'si_stage' => ['FieldtypeText', 'Development stage, as sent'],
            'si_pitch' => ['FieldtypeTextarea', 'Pitch'],
            'si_status' => ['FieldtypeText', 'Status'],
            'si_issues' => ['FieldtypeTextarea', 'Issues'],
            'si_host' => ['FieldtypeText', 'Website, normalized'],
            'si_company_key' => ['FieldtypeText', 'Company, normalized'],
            'si_stage_key' => ['FieldtypeText', 'Development stage'],
            'si_duplicate_of' => ['FieldtypeInteger', 'Possible duplicate of'],
            'si_decided_by' => ['FieldtypeText', 'Decided by'],
            'si_decided_at' => ['FieldtypeDatetime', 'Decided at'],
            'si_note' => ['FieldtypeTextarea', 'Reviewer note'],
            'si_badge_ref' => ['FieldtypeText', 'Badge payment reference'],
            'si_badge_at' => ['FieldtypeDatetime', 'Badge paid at'],
        ];
    }

    public function ___install()
    {
        if ($this->templates->get(self::TEMPLATE) || $this->pages->get('/submissions/, include=all')->id) {
            throw new WireException('A "submission" template or a /submissions/ page already exists. Nothing was changed.');
        }
        $group = new Fieldgroup();
        $group->name = self::TEMPLATE;
        $group->add($this->fields->get('title'));
        foreach ($this->fieldList() as $name => [$type, $label]) {
            $field = new Field();
            $field->name = $name;
            $field->type = $this->modules->get($type);
            $field->label = $label;
            if (in_array($name, self::LOCKED, true)) $field->collapsed = Inputfield::collapsedNoLocked;
            $field->save();
            $group->add($field);
        }
        $group->save();
        $template = new Template();
        $template->name = self::TEMPLATE;
        $template->fieldgroup = $group;
        $template->noChildren = 1;
        $template->save();

        $parentGroup = new Fieldgroup();
        $parentGroup->name = 'submissions';
        $parentGroup->add($this->fields->get('title'));
        $parentGroup->save();
        $parentTemplate = new Template();
        $parentTemplate->name = 'submissions';
        $parentTemplate->fieldgroup = $parentGroup;
        $parentTemplate->save();
        $parent = new Page($parentTemplate);
        $parent->parent = $this->pages->get('/');
        $parent->name = 'submissions';
        $parent->title = 'Submissions';
        $parent->addStatus(Page::statusHidden);
        $parent->save();

        $this->modules->saveConfig($this, 'secret', bin2hex(random_bytes(32)));
    }

    public function ___uninstall()
    {
        if ($this->pages->count('template=' . self::TEMPLATE . ', include=all')) {
            throw new WireException('There are still submissions. Export and delete them first; uninstalling never deletes them.');
        }
        $parent = $this->container();
        if ($parent->id) $this->pages->delete($parent);
        foreach ([self::TEMPLATE, 'submissions'] as $name) {
            $template = $this->templates->get($name);
            if ($template) $this->templates->delete($template);
            $group = $this->fieldgroups->get($name);
            if ($group) $this->fieldgroups->delete($group);
        }
        foreach (array_keys($this->fieldList()) as $name) {
            $field = $this->fields->get($name);
            if ($field) $this->fields->delete($field);
        }
    }
}
