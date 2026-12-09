<?php
use Drupal\Core\Session\AnonymousUserSession;
$manager = \Drupal::service('access_manager');
$switcher = \Drupal::service('account_switcher');
foreach (['bc_admin' => TRUE, 'bc_moderator' => TRUE, 'demo_borger1' => FALSE, 'anonymous' => FALSE] as $name => $allow) {
  $account = $name === 'anonymous' ? new AnonymousUserSession() : user_load_by_name($name);
  if (!$account || $manager->checkNamedRoute('bc_borgerforslag.profile', [], $account) !== $allow) {
    throw new RuntimeException('Forkert profiladgang: ' . $name);
  }
  $switcher->switchTo($account);
  try {
    $controller = \Drupal\bc_borgerforslag\Controller\ProfileController::create(\Drupal::getContainer());
    try {
      $form = $controller->edit();
      if (!$allow || !isset($form['account']['mail'], $form['actions']['submit'])) {
        throw new RuntimeException('Forkert profilformular: ' . $name);
      }
    }
    catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $e) {
      if ($allow) { throw $e; }
    }
  }
  finally { $switcher->switchBack(); }
  echo "$name: OK\n";
}
echo "Profiladgang og formular: OK. Ingen brugerdata ændret.\n";
