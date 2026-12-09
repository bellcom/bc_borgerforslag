<?php

namespace Drupal\bc_borgerforslag\Form;

use Drupal\bc_borgerforslag\NotificationService;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Edit, preview and safely test an individual mail template. */
final class NotificationTemplateForm extends FormBase {

  public function getFormId(): string {
    return 'bc_borgerforslag_notification_template';
  }

  public function buildForm(array $form, FormStateInterface $form_state, $event = NULL): array {
    if (!is_string($event) || !isset(NotificationService::EVENTS[$event])) {
      throw new NotFoundHttpException();
    }
    $form_state->set('event', $event);
    $template = $this->config('bc_borgerforslag.notifications')->get('templates.' . $event) ?? [];
    $service = \Drupal::service('bc_borgerforslag.notifications');
    $address = $service->currentTestAddress();
    $form['#cache']['max-age'] = 0;
    $form['#attached']['library'][] = 'bc_borgerforslag/admin';
    $form['#attributes']['class'][] = 'bc-bf-moderation';
    $form['back'] = ['#type' => 'link', '#title' => '← Tilbage til notifikationer', '#url' => Url::fromRoute('bc_borgerforslag.notifications'), '#attributes' => ['class' => ['bc-bf-back']]];
    $form['settings'] = ['#type' => 'fieldset', '#title' => NotificationService::EVENTS[$event], '#attributes' => ['class' => ['bc-bf-review']]];
    $fields = &$form['settings'];
    $fields['enabled'] = ['#type' => 'checkbox', '#title' => 'Aktivér denne mailtype', '#default_value' => $template['enabled'] ?? FALSE];
    foreach (['proposer' => 'Forslagsstiller', 'moderator' => 'Moderator', 'administrator' => 'Administration'] as $key => $label) {
      $fields[$key] = ['#type' => 'checkbox', '#title' => 'Send til ' . mb_strtolower($label), '#default_value' => $template[$key] ?? FALSE];
    }
    $fields['subject'] = ['#type' => 'textfield', '#title' => 'Emne', '#maxlength' => 200, '#required' => TRUE, '#default_value' => $template['subject'] ?? ''];
    $fields['body'] = ['#type' => 'textarea', '#title' => 'Mailtekst', '#rows' => 10, '#required' => TRUE, '#default_value' => $template['body'] ?? '', '#description' => 'Tilgængelige pladsholdere: [forslag-id], [kommune], [frist], [portal-url]. Brug almindelig tekst og undlad fortrolige personoplysninger.'];
    $fields['actions'] = ['#type' => 'actions'];
    $fields['actions']['save'] = ['#type' => 'submit', '#value' => 'Gem skabelon', '#button_type' => 'primary'];
    $fields['actions']['preview'] = ['#type' => 'submit', '#value' => 'Forhåndsvis', '#submit' => ['::preview']];
    $fields['actions']['test'] = ['#type' => 'submit', '#value' => 'Send test af gemt skabelon', '#submit' => ['::testMail'], '#disabled' => $address === ''];
    $fields['test_help'] = ['#type' => 'item', '#plain_text' => $address !== '' ? 'Testmail sendes straks til din brugeradresse: ' . $address . '. Den gemte skabelon bruges med fiktive data. Gem ændringer først.' : 'Din brugerkonto skal have en rigtig mailadresse, før du kan sende en testmail. Ret adressen på din brugerprofil.'];
    if ($preview = $form_state->get('preview')) {
      $form['preview'] = ['#type' => 'container', '#attributes' => ['class' => ['bc-bf-case']]];
      $form['preview']['heading'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => 'Forhåndsvisning (fiktive data)'];
      $form['preview']['subject'] = ['#type' => 'item', '#title' => 'Emne', '#plain_text' => $preview['subject']];
      $form['preview']['body'] = ['#type' => 'container', '#attributes' => ['class' => ['bc-bf-mail-preview']], 'text' => ['#plain_text' => $preview['body']]];
    }
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (mb_strlen((string) $form_state->getValue('body')) > 10000) {
      $form_state->setErrorByName('body', 'Mailteksten må højst være 10.000 tegn.');
    }
    if (mb_strlen((string) $form_state->getValue('subject')) > 200 || preg_match('/[\r\n]/', (string) $form_state->getValue('subject'))) {
      $form_state->setErrorByName('subject', 'Emnet skal være én linje på højst 200 tegn.');
    }
  }

  private function values(FormStateInterface $form_state): array {
    $data = [];
    foreach (['enabled', 'proposer', 'moderator', 'administrator'] as $key) {
      $data[$key] = (bool) $form_state->getValue($key);
    }
    foreach (['subject', 'body'] as $key) {
      $data[$key] = trim((string) $form_state->getValue($key));
    }
    return $data;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    \Drupal::configFactory()->getEditable('bc_borgerforslag.notifications')->set('templates.' . $form_state->get('event'), $this->values($form_state))->save();
    $this->messenger()->addStatus('Mailskabelonen er gemt.');
    $form_state->setRedirect('bc_borgerforslag.notifications');
  }

  public function preview(array &$form, FormStateInterface $form_state): void {
    $message = \Drupal::service('bc_borgerforslag.notifications')->render($form_state->get('event'), ['id' => 123, 'deadline' => \Drupal::time()->getCurrentTime() + 604800], TRUE, $this->values($form_state));
    $form_state->set('preview', $message)->setRebuild();
  }

  public function testMail(array &$form, FormStateInterface $form_state): void {
    $service = \Drupal::service('bc_borgerforslag.notifications');
    try {
      $result = $service->sendTest($form_state->get('event'));
      if ($result === 'sent') {
        $this->messenger()->addStatus('Testmail til ' . $service->currentTestAddress() . ' er accepteret af mailtransporten.');
      }
      else {
        $this->messenger()->addError(match ($result) {
          'denied' => 'Du mangler adgang eller en gyldig mailadresse på din brugerkonto.',
          'limited' => 'Grænsen på 10 testmails pr. time er nået.',
          'busy' => 'En anden testmail er ved at blive oprettet. Prøv igen.',
          'uncertain' => 'Mailtransportens resultat er ukendt. Se mailhistorikken, før du prøver igen.',
          default => 'Mailtransporten afviste testmailen. Se mailhistorikken.',
        });
      }
    }
    catch (\Throwable $e) {
      \Drupal::logger('bc_borgerforslag')->error('Testmail kunne ikke behandles.');
      $this->messenger()->addError('Testmail kunne ikke behandles. Kontrollér serverloggen og mailhistorikken.');
    }
    $form_state->setRedirect('bc_borgerforslag.notifications');
  }
}
