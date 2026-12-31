# Startup intake exercise

Validates and structures startup submissions before a person reviews them. All data is fictional.

There are three parts:

1. **The exercise:** `intake.php`, a small script for the three sample submissions.
2. **A working ProcessWire module** that uses the same script on a real site: form, review page and access to the badge checkout.
3. **A mobile checkout prototype** for the badge packages, based on the rules on your public website.

Parts 2 and 3 go beyond the 30 minutes you asked for. You can judge the exercise without them.

## 1. The exercise

```bash
php intake.php submissions.json > result.json
php test.php
```

PHP 8.1 or newer, no dependencies.

### Result

| Submission | Status | Why |
|---|---|---|
| S-001 Alpenspore GmbH | `ready_for_review` | Complete |
| S-002 Seeblick Robotics AG | `needs_information` | Development stage is missing |
| S-003 AlpenSpore | `possible_duplicate` | Same website and company name as S-001 |

The full output is in [`result.json`](result.json).

### Approach

- **The script sorts, people decide.** Nothing is rejected, merged or deleted. S-003 also reports a later stage than S-001, so it may be an update rather than a mistake. That is a question for a reviewer.
- **It does not guess.** A missing or unknown stage goes back to the founder. It is not inferred from the pitch.
- **Every status has a reason** that can be shown to the founder or the reviewer.
- **Duplicates are matched on website host and company name**, ignoring `www`, paths, capitals and legal forms such as GmbH.

I assumed five stages (idea, prototype, MVP, first customers, scaling) and five required fields. Both are constants at the top of `intake.php`.

## 2. The ProcessWire module

```mermaid
flowchart LR
  A[ProcessWire form] --> B[Automatic check]
  B -->|needs_information| C[Ask the founder] --> B
  B -->|ready_for_review| D[Reviewer]
  B -->|possible_duplicate| D
  D -->|approved| E[Badge checkout]
```

![Review page in the ProcessWire admin](docs/review.png)

**ProcessWire form.** Each submission is saved as an unpublished page and checked as it is saved. Duplicates are searched for among all earlier submissions. If the same startup is sent several times at the same moment, only one counts as the original.

**Human-reviewed assessment.** Reviewers work through a list by status under *Submissions* in the admin. Approving or declining needs a signed-in person with the `intake-review` permission, and the name and time are recorded. A decision is final. Normal saves from other code cannot change the status, and incomplete submissions cannot be approved.

**Badge checkout.** Only an approved submission gets a checkout link. The link is signed and expires after 14 days. Payment is recorded once, even if the provider reports it twice, and never changes the decision. Reviewers see payment only after they have decided.

### Install on a test site

1. Copy this folder to `/site/modules/StartupIntake/`.
2. In the admin, choose *Modules > Refresh*, then install *Startup Intake*.
3. Give your reviewer role the `intake-review` permission.
4. Adapt [`example/startup-form.php`](example/startup-form.php), or send your existing form to the module:

```php
$modules->get('StartupIntake')->submit([
    'company' => $input->post('company'),
    'website' => $input->post('website'),
    'contact_email' => $input->post('contact_email'),
    'stage' => $input->post('stage'),
    'pitch' => $input->post('pitch'),
]);
```

For the badge:

```php
$intake = $modules->get('StartupIntake');
$link = $intake->checkoutUrl($page, 'https://your-site.example/badge/'); // Approved submissions only
$page = $intake->fromCheckout($_GET);                                    // null if the link is not valid
$intake->badgePaid($page, $paymentReference);                            // From the payment webhook
```

The module adds its own template, fields and a hidden `/submissions/` page. It does not change existing ones, and it refuses to uninstall while submissions exist.

### Tested

On a fresh ProcessWire 3.0.262 with PHP 8.3 and MariaDB, using 30 checks. To repeat them on an empty test site:

```bash
php test-processwire.php /path/to/processwire
```

## 3. The checkout prototype

<img src="docs/checkout.png" alt="Badge checkout on a phone" width="320">

Open [`prototype/checkout.html`](prototype/checkout.html) in a browser, ideally at phone width. It takes no payment and sends no data.

- **One page.** Your terms describe billing details, package and payment method as separate steps. Here they are on one page, with the total always visible.
- **Clear activation.** Card, TWINT and Google Pay activate the badge right away. A bank transfer shows the invoice due date and says that activation follows payment.
- **Independence is stated at the top:** buying a package does not change the result.

The package names, payment methods, 10-day invoice and one-year validity come from your public FAQ and terms. The prices and package contents are examples. I have not seen your current checkout, because it is behind the login.

## Not included yet

- Your real form fields and stages. Your website uses *Early* and *Later*; this exercise assumes five stages.
- Emails to founders
- The payment provider, including checking its webhook signature
- Matching bank transfers to open invoices
- A connection to Airtable
- A rate limit on the form
- Deletion periods for contact data under the Swiss data protection act
