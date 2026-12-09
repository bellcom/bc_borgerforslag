<?php

namespace Drupal\bc_borgerforslag\Form;

use Drupal\bc_borgerforslag\NotificationService;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;

/** Customer notification settings and recent outbox history. */
final class NotificationsForm extends FormBase {

  public function getFormId(): string {
    return 'bc_borgerforslag_notifications';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $service = \Drupal::service('bc_borgerforslag.notifications');
    $config = $this->config('bc_borgerforslag.notifications');
    $mode = $service->mode();
    $address = $service->testAddress();
    $form['#cache']['max-age'] = 0;
    $form['#attached']['library'][] = 'bc_borgerforslag/admin';
    $form['#attributes']['class'][] = 'bc-bf-notifications';
    $form['mode'] = ['#type' => 'container', '#attributes' => ['class' => ['bc-bf-case', 'bc-bf-notification-mode']]];
    $form['mode']['label'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => match ($mode) {
      'demo' => 'Sikker demotilstand',
      'live' => 'Live-tilstand',
      default => 'Udsendelse til borgere er spærret',
    }];
    $form['mode']['description'] = ['#plain_text' => match ($mode) {
      'demo' => 'Alle automatiske demomails omdirigeres til den faste testadresse. Borgernes og kommunens adresser bruges ikke.',
      'live' => 'Automatiske mails kan sendes til de valgte modtagere, hvis udsendelse er aktiveret.',
      default => 'Live-udsendelse kræver særskilt aktivering i serverens settings.php.',
    }];
    $form['mode']['test_address'] = ['#type' => 'item', '#title' => 'Fast adresse til automatiske demomails', '#plain_text' => $address ?: 'Ikke konfigureret af teknisk administrator. Manuelle testmails bruger din brugeradresse.'];
    $form['general'] = ['#type' => 'details', '#open' => FALSE, '#title' => 'Generelle mailindstillinger', '#attributes' => ['class' => ['bc-bf-review']]];
    $general = &$form['general'];
    $general['enabled'] = ['#type' => 'checkbox', '#title' => 'Aktivér automatiske mails i live-tilstand', '#default_value' => $config->get('enabled'), '#description' => 'Har ingen virkning på en database med demodata.', '#disabled' => $mode !== 'live'];
    $general['demo_enabled'] = ['#type' => 'checkbox', '#title' => 'Aktivér automatiske demomails til testadressen', '#default_value' => $config->get('demo_enabled'), '#disabled' => $mode !== 'demo' || !$address];
    $general['moderator_email'] = ['#type' => 'email', '#title' => 'Moderatorens fælles mailadresse', '#default_value' => $config->get('moderator_email')];
    $general['admin_email'] = ['#type' => 'email', '#title' => 'Administrativ mailadresse', '#default_value' => $config->get('admin_email')];
    $general['reminder_days'] = ['#type' => 'number', '#title' => 'Påmindelse før afstemningsfrist (dage)', '#default_value' => $config->get('reminder_days'), '#min' => 1, '#max' => 30, '#required' => TRUE, '#step' => 1];
    $general['actions'] = ['#type' => 'actions'];
    $general['actions']['save'] = ['#type' => 'submit', '#value' => 'Gem mailindstillinger', '#button_type' => 'primary'];
    $form['templates_heading'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => 'Mailskabeloner'];
    $form['templates_help'] = ['#type' => 'html_tag', '#tag' => 'p', '#value' => 'Slå de enkelte mailtyper til eller fra. Ændringer gemmes straks. De generelle mailindstillinger og sikkerhedsspærringer gælder fortsat.'];
    $form['templates'] = [
      '#type' => 'table',
      '#header' => ['Hændelse', 'Status', 'Modtagere', 'Handling'],
      '#attributes' => ['class' => ['bc-bf-mail-table', 'bc-bf-template-table']],
      '#prefix' => '<div id="bc-bf-mail-templates">',
      '#suffix' => '</div>',
    ];
    foreach (NotificationService::EVENTS as $event => $label) {
      $template = $config->get('templates.' . $event) ?? [];
      $recipients = [];
      foreach (['proposer' => 'Forslagsstiller', 'moderator' => 'Moderator', 'administrator' => 'Administration'] as $key => $name) {
        if (!empty($template[$key])) { $recipients[] = $name; }
      }
      $enabled = !empty($template['enabled']);
      $status = $enabled ? 'Aktiveret' : 'Deaktiveret';
      $form['templates'][$event]['label'] = ['#plain_text' => $label];
      $form['templates'][$event]['status'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-bf-mail-switch-cell']],
        'toggle' => [
          '#type' => 'submit',
          '#name' => 'bc_mail_toggle_' . $event,
          '#value' => $status,
          '#bc_event' => $event,
          '#bc_target' => !$enabled,
          '#attributes' => [
            'class' => ['bc-bf-mail-switch', $enabled ? 'is-on' : 'is-off'],
            'role' => 'switch',
            'aria-checked' => $enabled ? 'true' : 'false',
            'aria-label' => $label . ' – mailnotifikation',
          ],
          '#submit' => ['::toggleTemplate'],
          '#limit_validation_errors' => [],
          '#ajax' => [
            'callback' => '::refreshTemplates',
            'wrapper' => 'bc-bf-mail-templates',
            'event' => 'click',
            'progress' => ['type' => 'none'],
          ],
        ],
        'text' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => $status,
          '#attributes' => ['class' => ['bc-bf-mail-switch-label', $enabled ? 'is-on' : 'is-off']],
        ],
      ];
      $form['templates'][$event]['recipients'] = ['#plain_text' => implode(', ', $recipients) ?: 'Ingen'];
      $form['templates'][$event]['edit'] = ['#type' => 'link', '#title' => 'Rediger / test', '#url' => Url::fromRoute('bc_borgerforslag.notification_template', ['event' => $event]), '#attributes' => ['class' => ['button', 'bc-bf-mail-edit']]];
    }
    $form['history_heading'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => 'Mailhistorik'];
    $form['history_help'] = ['#type' => 'html_tag', '#tag' => 'p', '#value' => 'De seneste 100 køposter. Accepteret af mailtransport betyder ikke dokumenteret levering i modtagerens indbakke. Mailindhold og modtageradresse gemmes ikke her.'];
    $history = [];
    foreach ($service->history() as $item) {
      $format = static fn($time) => \Drupal::service('date.formatter')->format((int) $time, 'custom', 'd.m.Y H:i', 'Europe/Copenhagen');
      $history[] = [
        $format($item['created']),
        (int) $item['proposal_id'] ? '#' . $item['proposal_id'] : 'Test',
        NotificationService::EVENTS[$item['event']] ?? $item['event'],
        match ($item['audience']) {'proposer' => 'Forslagsstiller', 'moderator' => 'Moderator', 'administrator' => 'Administration', 'account' => 'Egen brugeradresse', default => 'Testadresse'},
        match ($item['mode']) {'live' => 'Live', 'demo' => 'Demo', default => 'Test'},
        NotificationService::STATES[$item['status']] ?? $item['status'],
        (int) $item['attempts'],
        $format($item['changed']),
      ];
    }
    $form['history'] = ['#type' => 'table', '#header' => ['Oprettet', 'Forslag', 'Hændelse', 'Modtager', 'Tilstand', 'Status', 'Forsøg', 'Opdateret'], '#rows' => $history, '#empty' => 'Der er endnu ingen registrerede mails.', '#attributes' => ['class' => ['bc-bf-mail-table']]];
    return $form;
  }

  /** Save a single template switch without saving other form values. */
  public function toggleTemplate(array &$form, FormStateInterface $form_state): void {
    if (!$this->currentUser()->hasPermission('administer bc borgerforslag')) {
      throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
    }
    $trigger = $form_state->getTriggeringElement();
    $event = $trigger['#bc_event'] ?? '';
    $target = $trigger['#bc_target'] ?? NULL;
    if (!isset(NotificationService::EVENTS[$event]) || !is_bool($target)) {
      throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException();
    }
    // Read the current config under a shared lock to avoid parallel switches
    // overwriting each other. A repeat click with a stale form is idempotent.
    $lock = \Drupal::lock();
    if (!$lock->acquire('bc_borgerforslag.notification_switch', 15)) {
      $this->messenger()->addError('En anden ændring er i gang. Prøv igen.');
      $form_state->setRebuild();
      return;
    }
    try {
      $factory = \Drupal::configFactory();
      $factory->reset('bc_borgerforslag.notifications');
      $factory->getEditable('bc_borgerforslag.notifications')->set('templates.' . $event . '.enabled', $target)->save();
      $this->messenger()->addStatus(NotificationService::EVENTS[$event] . ': ' . ($target ? 'aktiveret.' : 'deaktiveret.'));
    }
    catch (\Throwable $e) {
      \Drupal::logger('bc_borgerforslag')->error('Kunne ikke gemme mailstatus for @event.', ['@event' => $event]);
      $this->messenger()->addError('Mailstatus kunne ikke gemmes. Prøv igen.');
    }
    finally {
      $lock->release('bc_borgerforslag.notification_switch');
    }
    $form_state->setRebuild();
  }

  /** Refresh the table only, preserving unsaved general settings. */
  public function refreshTemplates(array &$form, FormStateInterface $form_state): array {
    return $form['templates'];
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $service = \Drupal::service('bc_borgerforslag.notifications');
    $mode = $service->mode();
    $config = \Drupal::configFactory()->getEditable('bc_borgerforslag.notifications');
    if ($mode === 'live') {
      $config->set('enabled', (bool) $form_state->getValue('enabled'));
    }
    if ($mode === 'demo' && $service->testAddress()) {
      $config->set('demo_enabled', (bool) $form_state->getValue('demo_enabled'));
    }
    $config->set('moderator_email', trim((string) $form_state->getValue('moderator_email')))
      ->set('admin_email', trim((string) $form_state->getValue('admin_email')))
      ->set('reminder_days', (int) $form_state->getValue('reminder_days'))->save();
    $this->messenger()->addStatus('Mailindstillingerne er gemt.');
  }
}
