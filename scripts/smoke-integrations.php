<?php
use Drupal\bc_borgerforslag\Identity\IntegrationReadiness as Readiness;
use Drupal\bc_borgerforslag\Identity\Os2Identity;
use Drupal\Core\Session\AnonymousUserSession;
foreach (['621' => '0621', '0706' => '0706', '0' => NULL, '' => NULL, 'abcd' => NULL, '12345' => NULL] as $input => $expected) {
  if (Readiness::municipality($input) !== $expected) {
    throw new RuntimeException('Kommunekodekontrol fejlede.');
  }
}
if (Readiness::demoBlocked() && (Readiness::liveAllowed() || Readiness::companyAllowed() || (new Os2Identity())->verifiedIdentity() !== NULL)) {
  throw new RuntimeException('Live-integration er mulig i demo.');
}
$manager = \Drupal::service('access_manager');
foreach (['bc_admin' => TRUE, 'bc_moderator' => FALSE, 'demo_borger1' => FALSE, 'anonymous' => FALSE] as $name => $allow) {
  $account = $name === 'anonymous' ? new AnonymousUserSession() : user_load_by_name($name);
  if (!$account || $manager->checkNamedRoute('bc_borgerforslag.integrations', [], $account) !== $allow) {
    throw new RuntimeException('Forkert integrationsadgang: ' . $name);
  }
}
echo "Kommunekoder, demospærring og adgangskontrol: OK. Ingen eksterne opslag.\n";
foreach (Readiness::modules() as $name => $enabled) {
  echo $name . ': ' . ($enabled ? 'aktiveret' : 'ikke aktiveret') . "\n";
}

if (!\Drupal::database()->schema()->tableExists('bc_borgerforslag_identity')) {
  throw new RuntimeException('Identity mapping table missing.');
}
foreach ([
  [['cpr' => '0101011234'], 'person'],
  [['cpr' => '010101-1234', 'cvr' => '12345678'], 'organisation'],
  [['cpr' => '0101011234', 'cvr' => 'invalid'], NULL],
  [['cvr' => '12345678'], 'organisation'],
  [[], NULL],
] as [$claims, $expected]) {
  if (\Drupal\bc_borgerforslag\Identity\NemloginSession::claimType($claims) !== $expected) {
    throw new RuntimeException('Identity type check failed.');
  }
}
if (\Drupal\bc_borgerforslag\Controller\NemloginController::returnPath('//external.invalid') !== '/borgerforslag/mine' || \Drupal\bc_borgerforslag\Controller\NemloginController::returnPath('/borgerforslag/12') !== '/borgerforslag/12') {
  throw new RuntimeException('Return URL validation failed.');
}
if (Readiness::demoBlocked()) {
  try {
    (new \Drupal\bc_borgerforslag\Identity\AccountProvisioner())->account(['type' => 'person', 'subject' => str_repeat('a', 64)]);
    throw new LogicException('Demo allowed automatic account provisioning.');
  }
  catch (\RuntimeException $e) {
    if ($e->getMessage() !== 'Identity provisioning not allowed.') { throw $e; }
  }
}
echo "Identity mapping, claim types, return URL and demo provisioning block: OK.\n";

if (\Drupal\bc_borgerforslag\Identity\NemloginSession::subject('person', '0101011234') === \Drupal\bc_borgerforslag\Identity\NemloginSession::subject('organisation', '0101011234')) {
  throw new RuntimeException('Identity types must have distinct subject keys.');
}
if (Readiness::demoBlocked()) {
  $switcher = \Drupal::service('account_switcher');
  $switcher->switchTo(new AnonymousUserSession());
  try {
    try {
      (new \Drupal\bc_borgerforslag\Controller\NemloginController())->start(\Symfony\Component\HttpFoundation\Request::create('/borgerforslag/nemlogin'));
      throw new LogicException('Demo allowed external login.');
    }
    catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) {}
  }
  finally { $switcher->switchBack(); }
}
echo "Subject separation and external login block: OK.\n";
