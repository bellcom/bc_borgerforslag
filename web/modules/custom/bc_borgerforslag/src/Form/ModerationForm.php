<?php

namespace Drupal\bc_borgerforslag\Form;

use Drupal\bc_borgerforslag\ModerationActions;
use Drupal\bc_borgerforslag\ProposalStore;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ModerationForm extends FormBase {

  public function __construct(protected ProposalStore $store) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('bc_borgerforslag.store'));
  }

  public function getFormId(): string {
    return 'bc_borgerforslag_moderation';
  }

  public function buildForm(array $form, FormStateInterface $form_state, $id = NULL): array {
    $row = $this->store->find((int) $id);
    if (!$row) {
      throw new NotFoundHttpException();
    }
    $id = (int) $row['id'];
    $form_state->set('proposal_id', $id);
    $form['#cache']['max-age'] = 0;
    $form['#attached']['library'][] = 'bc_borgerforslag/admin';
    $form['#attributes']['class'][] = 'bc-bf-moderation';
    $form['back'] = ['#type' => 'link', '#title' => '← Tilbage til alle forslag', '#url' => Url::fromRoute('bc_borgerforslag.admin'), '#attributes' => ['class' => ['bc-bf-back']]];
    $form['case'] = ['#type' => 'container', '#attributes' => ['class' => ['bc-bf-case']]];
    $case = &$form['case'];
    $case['meta'] = ['#type' => 'container', '#attributes' => ['class' => ['bc-bf-case-meta']]];
    $case['meta']['id'] = ['#plain_text' => 'Forslag #' . $id];
    $case['meta']['status'] = ['#type' => 'container', '#attributes' => ['class' => ['bc-bf-admin-status', 'bc-bf-admin-status--' . $row['status']]], 'text' => ['#plain_text' => ProposalStore::LABELS[$row['status']]]];
    $case['title'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => \Drupal\Component\Utility\Html::escape($row['title'])];
    $case['author'] = ['#type' => 'item', '#title' => 'Forslagsstiller', '#plain_text' => $row['author_name'] . ' · ' . ($row['author_type'] === 'organisation' ? 'Virksomhed' : 'Borger')];
    $case['votes'] = ['#type' => 'item', '#title' => 'Støtter', '#plain_text' => $row['votes'] . ' / ' . $row['threshold']];
    $case['body'] = ['#type' => 'item', '#title' => 'Forslag', '#plain_text' => $row['body'], '#wrapper_attributes' => ['class' => ['bc-bf-case-body']]];
    if ($row['decision'] !== '') {
      $case['decision'] = ['#type' => 'item', '#title' => 'Seneste beslutningsnote', '#plain_text' => $row['decision']];
    }
    $actions = ModerationActions::labels($row['status']);
    if ($actions) {
      $requested = \Drupal::request()->query->get('action', '');
      $default = isset($actions[$requested]) ? $requested : '';
      $form['review'] = ['#type' => 'fieldset', '#title' => 'Behandl forslag', '#tree' => TRUE, '#attributes' => ['class' => ['bc-bf-review']]];
      $review = &$form['review'];
      $review['intro'] = ['#type' => 'html_tag', '#tag' => 'p', '#value' => 'Kontrollér personoplysninger og kommunalt ansvarsområde før offentliggørelse. Offentlige noter må ikke indeholde fortrolige oplysninger.'];
      $review['next'] = ['#type' => 'select', '#title' => 'Handling', '#options' => $actions, '#empty_option' => '- Vælg handling -', '#default_value' => $default, '#required' => TRUE];
      $review['note'] = ['#type' => 'textarea', '#title' => 'Beslutningsnote / begrundelse', '#description' => 'Påkrævet ved afvisning. Noten bliver offentlig, hvis forslaget offentliggøres.', '#default_value' => $row['decision'], '#rows' => 4];
      $review['meeting'] = ['#type' => 'date', '#title' => 'Dato for politisk behandling', '#default_value' => $row['meeting_date']];
      $review['agenda'] = ['#type' => 'url', '#title' => 'Link til dagsorden eller referat (HTTPS)', '#default_value' => $row['agenda_url'], '#maxlength' => 1024];
      $review['actions'] = ['#type' => 'actions'];
      $review['actions']['save'] = ['#type' => 'submit', '#value' => 'Bekræft og gem handling', '#button_type' => 'primary'];
    }
    else {
      $form['closed'] = ['#type' => 'container', '#attributes' => ['class' => ['bc-bf-readonly']], 'text' => ['#plain_text' => 'Forslaget har en afsluttende status. Det kan læses, men kan ikke godkendes eller ændre status igen.']];
    }
    $form['history'] = ['#type' => 'container', '#attributes' => ['class' => ['bc-bf-case']]];
    $form['history']['heading'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => 'Statushistorik'];
    $history = [];
    foreach ($this->store->historyFor($id) as $entry) {
      $actor = (int) $entry['uid'] ? \Drupal\user\Entity\User::load((int) $entry['uid']) : NULL;
      $name = $actor ? $actor->getAccountName() : ((int) $entry['uid'] ? 'UID ' . $entry['uid'] : 'System');
      $history[] = ['#plain_text' => \Drupal::service('date.formatter')->format((int) $entry['created'], 'custom', 'd.m.Y H:i', 'Europe/Copenhagen') . ' – ' . (ProposalStore::LABELS[$entry['from_status']] ?? $entry['from_status']) . ' → ' . (ProposalStore::LABELS[$entry['to_status']] ?? $entry['to_status']) . ' (' . $name . ')'];
    }
    $form['history']['entries'] = $history ? ['#theme' => 'item_list', '#items' => $history] : ['#plain_text' => 'Ingen statusændringer endnu.'];
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $row = $this->store->find((int) $form_state->get('proposal_id'));
    $values = $form_state->getValue('review') ?? [];
    $next = (string) ($values['next'] ?? '');
    if (!$row || !isset(ModerationActions::labels($row['status'])[$next])) {
      $form_state->setErrorByName('review][next', 'Handlingen er ikke længere mulig. Genindlæs siden.');
    }
    $url = trim((string) ($values['agenda'] ?? ''));
    if ($url !== '' && (!str_starts_with($url, 'https://') || !\Drupal\Component\Utility\UrlHelper::isValid($url, TRUE))) {
      $form_state->setErrorByName('review][agenda', 'Anvend et gyldigt HTTPS-link.');
    }
    $note = trim((string) ($values['note'] ?? ''));
    if (in_array($next, ['rejected', 'declined'], TRUE) && $note === '') {
      $form_state->setErrorByName('review][note', 'Angiv afvisningsbegrundelsen.');
    }
    if (mb_strlen($note) > 5000) {
      $form_state->setErrorByName('review][note', 'Beslutningsnoten må højst være 5.000 tegn.');
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if (!$this->currentUser()->hasPermission('moderate bc borgerforslag') && !$this->currentUser()->hasPermission('administer bc borgerforslag')) {
      throw new AccessDeniedHttpException();
    }
    $id = (int) $form_state->get('proposal_id');
    $values = $form_state->getValue('review') ?? [];
    if ($this->store->transition($id, (string) ($values['next'] ?? ''), trim((string) ($values['note'] ?? '')), (int) $this->currentUser()->id(), (string) ($values['meeting'] ?? ''), trim((string) ($values['agenda'] ?? '')))) {
      $this->messenger()->addStatus('Forslagets status er opdateret.');
    }
    else {
      $this->messenger()->addError('Status kunne ikke ændres. Genindlæs og prøv igen.');
    }
    $form_state->setRedirect('bc_borgerforslag.admin');
  }
}
