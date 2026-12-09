<?php
use Drupal\bc_borgerforslag\NotificationService;
use Drupal\Core\Session\AnonymousUserSession;
$service = \Drupal::service('bc_borgerforslag.notifications');
$config = \Drupal::config('bc_borgerforslag.notifications');
if (!\Drupal::database()->schema()->tableExists('bc_borgerforslag_mail_outbox')) { throw new RuntimeException('Outbox mangler.'); }
foreach (NotificationService::EVENTS as $event => $label) {
  $template = $config->get('templates.' . $event);
  if (!is_array($template) || !isset($template['enabled'], $template['proposer'], $template['moderator'], $template['administrator'], $template['subject'], $template['body'])) {
    throw new RuntimeException('Skabelon mangler: ' . $event);
  }
  $mail = $service->render($event, ['id' => 123, 'deadline' => 1893456000], TRUE);
  if (!str_starts_with($mail['subject'], '[TEST] ') || str_contains($mail['body'], '[forslag-id]') || str_contains($mail['body'], '[portal-url]')) {
    throw new RuntimeException('Skabelonrendering fejlede: ' . $event);
  }
}
if ($service->mode() === 'demo' && $service->enabled('live')) { throw new RuntimeException('Live-mail er mulig i demo.'); }
$manager = \Drupal::service('access_manager');
foreach (['bc_admin' => TRUE, 'bc_moderator' => FALSE, 'demo_borger1' => FALSE, 'anonymous' => FALSE] as $name => $allow) {
  $account = $name === 'anonymous' ? new AnonymousUserSession() : user_load_by_name($name);
  if (!$account || $manager->checkNamedRoute('bc_borgerforslag.notifications', [], $account) !== $allow || $manager->checkNamedRoute('bc_borgerforslag.notification_template', ['event' => 'created'], $account) !== $allow) {
    throw new RuntimeException('Forkert notifikationsadgang: ' . $name);
  }
}
echo "10 skabeloner, mailspærring og adgangskontrol: OK. Ingen mails afsendt.\n";

$form = \Drupal\bc_borgerforslag\Form\NotificationsForm::create(\Drupal::getContainer());
$state = new \Drupal\Core\Form\FormState();
$build = $form->buildForm([], $state);
foreach (NotificationService::EVENTS as $event => $label) {
  $switch = $build['templates'][$event]['status']['toggle'];
  $enabled = (bool) $config->get('templates.' . $event . '.enabled');
  if ($switch['#type'] !== 'submit' || $switch['#bc_target'] !== !$enabled || $switch['#attributes']['role'] !== 'switch' || $switch['#attributes']['aria-checked'] !== ($enabled ? 'true' : 'false') || $switch['#submit'] !== ['::toggleTemplate']) {
    throw new RuntimeException('Forkert mailkontakt: ' . $event);
  }
}
echo "10 mailkontakter: OK. Ingen indstillinger ændret.\n";
