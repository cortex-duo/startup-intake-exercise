<?php namespace ProcessWire;

/** The review page in the ProcessWire admin: a list by status and one page per submission. */
class ProcessStartupIntake extends Process
{
    const LABELS = [
        'ready_for_review' => 'Ready for review',
        'possible_duplicate' => 'Possible duplicate',
        'needs_information' => 'Needs information',
        'approved' => 'Approved',
        'declined' => 'Declined',
    ];

    public static function getModuleInfo()
    {
        return [
            'title' => 'Startup Intake Review',
            'version' => 1,
            'summary' => 'Review page for startup submissions.',
            'permission' => 'intake-review',
            'requires' => ['StartupIntake'],
            'page' => ['name' => 'startup-intake', 'title' => 'Submissions'],
        ];
    }

    private function intake(): StartupIntake
    {
        return $this->modules->get('StartupIntake');
    }

    public function ___execute()
    {
        $status = $this->input->get->option('status', array_keys(self::LABELS)) ?: 'ready_for_review';
        $out = '<ul class="uk-tab">';
        foreach (self::LABELS as $key => $label) {
            $count = $this->pages->count("template=submission, si_status=$key, include=unpublished");
            $out .= '<li' . ($key === $status ? ' class="uk-active"' : '') . "><a href=\"./?status=$key\">$label ($count)</a></li>";
        }
        $out .= '</ul>';

        $items = $this->pages->find("template=submission, si_status=$status, include=unpublished, sort=created, sort=id, limit=50");
        if (!$items->count()) return $out . '<p>Nothing here right now.</p>';
        /** @var MarkupAdminDataTable $table */
        $table = $this->modules->get('MarkupAdminDataTable');
        $table->headerRow(['Company', 'Stage', 'Received', 'To check']);
        foreach ($items as $item) {
            $table->row([
                ($item->title ?: 'No company name') => "./view/?id=$item->id",
                $this->words($item->si_stage_key) ?: '–',
                date('j M Y, H:i', $item->created),
                implode(', ', $this->reasons($item)) ?: '–',
            ]);
        }
        $this->input->whitelist('status', $status); // Keeps the tab when paging.
        return $out . $table->render() . $this->modules->get('MarkupPagerNav')->render($items);
    }

    public function ___executeView()
    {
        $page = $this->pages->get('template=submission, include=unpublished, id=' . (int) $this->input->get('id'));
        if (!$page->id) throw new Wire404Exception();
        $this->headline($page->title ?: 'No company name');
        $this->breadcrumb('../', 'Submissions');
        $intake = $this->intake();

        foreach (StartupIntake::DECISIONS as $decision) {
            if (!$this->input->post("submit_$decision")) continue;
            $this->session->CSRF->validate();
            try {
                $intake->decide($page, $decision, (string) $this->input->post('note'));
                $this->message(self::LABELS[$decision]);
            } catch (WireException $error) {
                $this->error($error->getMessage());
            }
            $this->session->redirect("./?id=$page->id");
        }

        $e = $this->sanitizer;
        $rows = [
            'Status' => self::LABELS[$page->si_status] ?? $page->si_status,
            'To check' => implode(', ', $this->reasons($page)),
            'Website' => $page->si_website,
            'Contact email' => $page->si_email,
            'Development stage' => $this->words($page->si_stage_key) ?: $page->si_stage,
            'Pitch' => $page->si_pitch,
        ];
        if ($intake->isDecided($page)) {
            $rows['Decided'] = "$page->si_decided_by, " . date('j M Y, H:i', $page->getUnformatted('si_decided_at'));
            $rows['Note'] = $page->si_note;
            // Payment stays out of sight until the decision is made.
            if ($page->si_status === 'approved') $rows['Badge'] = $page->si_badge_ref ? "Paid, $page->si_badge_ref" : 'Not bought yet';
        }
        $out = '<dl class="uk-description-list">';
        foreach ($rows as $label => $value) {
            if ((string) $value !== '') $out .= "<dt>$label</dt><dd>" . nl2br($e->entities1((string) $value)) . '</dd>';
        }
        $out .= '</dl>';
        $original = $page->si_duplicate_of ? $this->pages->get("id=$page->si_duplicate_of, include=all") : new NullPage();
        if ($original->id) $out .= "<p><a href=\"./?id=$original->id\">Open the earlier submission</a></p>";
        if ($intake->isDecided($page)) return $out;

        /** @var InputfieldForm $form */
        $form = $this->modules->get('InputfieldForm');
        $form->action = "./?id=$page->id";
        $form->method = 'post';
        $note = $this->modules->get('InputfieldTextarea');
        $note->attr('name', 'note');
        $note->label = 'Note for the record';
        $note->rows = 3;
        $form->add($note);
        $missing = (bool) $intake->issues($page);
        foreach (['approved' => 'Approve', 'declined' => 'Decline'] as $decision => $label) {
            if ($decision === 'approved' && $missing) continue;
            $button = $this->modules->get('InputfieldSubmit');
            $button->attr('name', "submit_$decision");
            $button->attr('value', $label);
            if ($decision === 'declined') $button->setSecondary();
            $form->add($button);
        }
        return $out . ($missing ? '<p>It can be approved once the founder has sent the missing information.</p>' : '') . $form->render();
    }

    private function reasons(Page $page): array
    {
        $out = [];
        foreach ($this->intake()->issues($page) as $issue) $out[] = $this->words($issue['field']) . ' ' . $issue['problem'];
        if ($page->si_duplicate_of) {
            $first = $this->pages->get("id=$page->si_duplicate_of, include=all");
            $out[] = 'same company or website as "' . ($first->title ?: $page->si_duplicate_of) . '"';
        }
        return $out;
    }

    private function words(string $key): string
    {
        return $key === 'mvp' ? 'MVP' : ucfirst(str_replace('_', ' ', $key));
    }
}
