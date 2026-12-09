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
    $form['mode']['test_address'] = ['#type' => 'item', '#title' => 'Fast testadresse', '#plain_text' => $address ?: 'Ikke konfigureret af teknisk administrator.'];
    $form['general'] = ['#type' => 'fieldset', '#title' => 'Generelle mailindstillinger', '#attributes' => ['class' => ['bc-bf-review']]];
    $general = &$form['general'];
    $general['enabled'] = ['#type' => 'checkbox', '#title' => 'Aktivér automatiske mails i live-tilstand', '#default_value' => $config->get('enabled'), '#description' => 'Har ingen virkning på en database med demodata.', '#disabled' => $mode !== 'live'];
    $general['demo_enabled'] = ['#type' => 'checkbox', '#title' => 'Aktivér automatiske demomails til testadressen', '#default_value' => $config->get('demo_enabled'), '#disabled' => $mode !== 'demo' || !$address];
    $general['moderator_email'] = ['#type' => 'email', '#title' => 'Moderatorens fælles mailadresse', '#default_value' => $config->get('moderator_email')];
    $general['admin_email'] = ['#type' => 'email', '#title' => 'Administrativ mailadresse', '#default_value' => $config->get('admin_email')];
    $general['reminder_days'] = ['#type' => 'number', '#title' => 'Påmindelse før afstemningsfrist (dage)', '#default_value' => $config->get('reminder_days'), '#min' => 1, '#max' => 30, '#required' => TRUE, '#step' => 1];
    $general['actions'] = ['#type' => 'actions'];
    $general['actions']['save'] = ['#type' => 'submit', '#value' => 'Gem mailindstillinger', '#button_type' => 'primary'];
    $form['templates_heading'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => 'Mailskabeloner'];
    $rows = [];
    foreach (NotificationService::EVENTS as $event => $label) {
      $template = $config->get('templates.' . $event) ?? [];
      $recipients = [];
      foreach (['proposer' => 'Forslagsstiller', 'moderator' => 'Moderator', 'administrator' => 'Administration'] as $key => $name) {
        if (!empty($template[$key])) { $recipients[] = $name; }
      }
      $rows[] = [
        $label,
        ['data' => ['#type' => 'container', '#attributes' => ['class' => ['bc-bf-admin-status', !empty($template['enabled']) ? 'bc-bf-admin-status--active' : 'bc-bf-admin-status--closed']], 'value' => ['#plain_text' => !empty($template['enabled']) ? 'Aktiveret' : 'Deaktiveret']]],
        implode(', ', $recipients) ?: 'Ingen',
        ['data' => ['#type' => 'link', '#title' => 'Rediger / test', '#url' => Url::fromRoute('bc_borgerforslag.notification_template', ['event' => $event]), '#attributes' => ['class' => ['button', 'bc-bf-mail-edit']]]],
      ];
    }
    $form['templates'] = ['#type' => 'table', '#header' => ['Hændelse', 'Status', 'Modtagere', 'Handling'], '#rows' => $rows, '#attributes' => ['class' => ['bc-bf-mail-table']]];
    $form['history_heading'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => 'Mailhistorik'];
    $form['history_help'] = ['#type' => 'html_tag', '#tag' => 'p', '#value' => 'De seneste 100 køposter. Accepteret af mailtransport betyder ikke dokumenteret levering i modtagerens indbakke. Mailindhold og modtageradresse gemmes ikke her.'];
    $history = [];
    foreach ($service->history() as $item) {
      $format = static fn($time) => \Drupal::service('date.formatter')->format((int) $time, 'custom', 'd.m.Y H:i', 'Europe/Copenhagen');
      $history[] = [
        $format($item['created']),
        (int) $item['proposal_id'] ? '#' . $item['proposal_id'] : 'Test',
        NotificationService::EVENTS[$item['event']] ?? $item['event'],
        match ($item['audience']) {'proposer' => 'Forslagsstiller', 'moderator' => 'Moderator', 'administrator' => 'Administration', default => 'Testadresse'},
        match ($item['mode']) {'live' => 'Live', 'demo' => 'Demo', default => 'Test'},
        NotificationService::STATES[$item['status']] ?? $item['status'],
        (int) $item['attempts'],
        $format($item['changed']),
      ];
    }
    $form['history'] = ['#type' => 'table', '#header' => ['Oprettet', 'Forslag', 'Hændelse', 'Modtager', 'Tilstand', 'Status', 'Forsøg', 'Opdateret'], '#rows' => $history, '#empty' => 'Der er endnu ingen registrerede mails.', '#attributes' => ['class' => ['bc-bf-mail-table']]];
    return $form;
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
