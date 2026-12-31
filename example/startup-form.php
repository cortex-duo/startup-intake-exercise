<?php namespace ProcessWire;

/** Example template file: copy to /site/templates/ and adapt the markup to your design. */
$labels = ['company' => 'Company', 'website' => 'Website', 'contact_email' => 'Contact email', 'stage' => 'Development stage', 'pitch' => 'Pitch'];
$values = array_fill_keys(array_keys($labels), '');
$done = false;
$error = '';

if ($input->is('post')) {
    foreach ($values as $name => $_) $values[$name] = (string) $input->post($name);
    if (!$session->CSRF->hasValidToken('startup-form')) $error = 'Please send the form again.';
    elseif ($input->post('company_fax')) $done = true; // Hidden field: only bots fill it in.
    else {
        try {
            $modules->get('StartupIntake')->submit($values);
            $done = true;
        } catch (WireException $e) {
            $error = $e->getMessage();
        }
    }
}
$stages = ['' => 'Please choose', 'idea' => 'Idea', 'prototype' => 'Prototype', 'mvp' => 'MVP', 'first_customers' => 'First customers', 'scaling' => 'Scaling'];
?>
<!doctype html>
<html lang="en">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Submit your startup</title>
<?php if ($done): ?>
<p>Thank you. We have received your submission.</p>
<?php else: ?>
<form method="post">
  <?php if ($error): ?><p role="alert"><?= $sanitizer->entities($error) ?></p><?php endif ?>
  <?= $session->CSRF->renderInput('startup-form') ?>
  <p hidden><label>Leave this empty <input name="company_fax" tabindex="-1" autocomplete="off"></label></p>
  <?php foreach ($labels as $name => $label): ?>
  <p><label><?= $label ?><br>
    <?php if ($name === 'stage'): ?>
    <select name="stage"><?php foreach ($stages as $key => $text): ?><option value="<?= $key ?>"<?= $values[$name] === $key ? ' selected' : '' ?>><?= $text ?></option><?php endforeach ?></select>
    <?php elseif ($name === 'pitch'): ?>
    <textarea name="pitch" rows="4" maxlength="5000"><?= $sanitizer->entities($values[$name]) ?></textarea>
    <?php else: ?>
    <input name="<?= $name ?>" value="<?= $sanitizer->entities($values[$name]) ?>">
    <?php endif ?>
  </label></p>
  <?php endforeach ?>
  <button>Send</button>
</form>
<?php endif ?>
</html>
