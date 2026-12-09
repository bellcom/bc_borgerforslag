<?php
use Drupal\bc_borgerforslag\Form\ModerationForm;
use Drupal\bc_borgerforslag\ModerationActions;
use Drupal\Core\Form\FormState;
$store = \Drupal::service('bc_borgerforslag.store');
$rows = $store->all(FALSE);
$pending = array_values(array_filter($rows, static fn($r) => $r['status'] === 'pending'));
$closed = array_values(array_filter($rows, static fn($r) => $r['status'] === 'closed'));
if (!$pending || !$closed) { throw new RuntimeException('Kræver mindst ét afventende og ét afsluttet demoforslag.'); }
$form = ModerationForm::create(\Drupal::getContainer());
$state = new FormState();
$build = $form->buildForm([], $state, $pending[0]['id']);
if (!isset($build['review']['next']['#options']['active'], $build['review']['next']['#options']['rejected'], $build['review']['actions']['save'])) {
  throw new RuntimeException('Godkendelseshandlinger mangler.');
}
$operations = ModerationActions::operations($pending[0]);
if ($operations['#type'] !== 'dropbutton' || !isset($operations['#links']['active'], $operations['#links']['rejected'])) {
  throw new RuntimeException('Dropbutton mangler godkendelse eller afvisning.');
}
$state = new FormState();
$build = $form->buildForm([], $state, $closed[0]['id']);
if (isset($build['review']) || !isset($build['closed'])) {
  throw new RuntimeException('Afsluttet forslag skal være skrivebeskyttet.');
}
foreach (['bc_admin', 'bc_moderator'] as $name) {
  $account = user_load_by_name($name);
  if (!$account || (int) $account->id() === 1) { throw new RuntimeException('Forkert konto: ' . $name); }
  $switcher = \Drupal::service('account_switcher');
  $switcher->switchTo($account);
  try {
    $state = new FormState();
    $dummy = [];
    bc_borgerforslag_staff_login_submit($dummy, $state);
    if (!$state->getIgnoreDestination() || $state->getRedirect()->getRouteName() !== 'bc_borgerforslag.admin') {
      throw new RuntimeException('Forkert loginredirect: ' . $name);
    }
  }
  finally { $switcher->switchBack(); }
}
echo "Godkendelse, afvisning, dropbutton, afsluttet status og loginredirect: OK\n";
