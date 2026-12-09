<?php
use Drupal\Core\Session\AnonymousUserSession;
$manager=\Drupal::service('access_manager');
$switcher=\Drupal::service('account_switcher');
$store=\Drupal::service('bc_borgerforslag.store');
$rows=$store->all(FALSE);
if (!$rows) { throw new RuntimeException('Ingen forslag.'); }
$id=(int)$rows[0]['id'];
foreach (['bc_admin'=>[TRUE,TRUE],'bc_moderator'=>[TRUE,FALSE],'demo_borger1'=>[FALSE,FALSE],'demo_virksomhed'=>[FALSE,FALSE],'anonymous'=>[FALSE,FALSE]] as $name=>[$staff,$admin]) {
  $u=$name==='anonymous'?new AnonymousUserSession():user_load_by_name($name);
  if (!$u || (int)$u->id()===1) { throw new RuntimeException('Forkert konto: '.$name); }
  foreach (['bc_borgerforslag.admin'=>[$staff,[]],'bc_borgerforslag.moderate'=>[$staff,['id'=>$id]],'bc_borgerforslag.settings'=>[$admin,[]],'bc_borgerforslag.export'=>[$admin,[]]] as $route=>[$expected,$params]) {
    if ($manager->checkNamedRoute($route,$params,$u)!==$expected) { throw new RuntimeException('Forkert adgang: '.$name.' '.$route); }
  }
  if ($staff && ($u->hasPermission('administer users') || $u->hasPermission('administer modules'))) { throw new RuntimeException('For brede rettigheder: '.$name); }
  echo "$name: adgang OK\n";
}
echo "Alle rolle- og rutetests bestået.\n";
