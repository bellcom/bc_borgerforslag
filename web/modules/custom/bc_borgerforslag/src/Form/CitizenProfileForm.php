<?php

namespace Drupal\bc_borgerforslag\Form;

use Drupal\bc_borgerforslag\Identity\NemloginSession;
use Drupal\bc_borgerforslag\Identity\PrivacyNotice;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Self-service profile for the current authenticated MitID identity only. */
final class CitizenProfileForm extends FormBase {

  public function getFormId(): string { return 'bc_borgerforslag_citizen_profile'; }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $identity = NemloginSession::authenticatedIdentity();
    if (!$identity) { throw new AccessDeniedHttpException(); }
    $verified = NemloginSession::identity();
    $form['#cache']['max-age'] = 0;
    $person = $identity['type'] === 'person';
    $form['profile'] = ['#type' => 'container'];
    $form['profile']['type'] = ['#type' => 'item', '#title' => 'Identitet', '#plain_text' => $person ? 'Borger · MitID' : 'Virksomhed · MitID'];
    $form['profile']['name'] = ['#type' => 'item', '#title' => 'Navn', '#plain_text' => $verified['name'] ?? 'Ikke hentet fra register'];
    $form['profile']['register'] = ['#type' => 'item', '#title' => 'Registerverifikation', '#plain_text' => $verified ? 'Gennemført' : 'Ikke gennemført'];
    $form['profile']['municipality'] = ['#type' => 'item', '#title' => 'Kommunekode', '#plain_text' => $verified['municipality'] ?? 'Ikke verificeret'];
    if ($person) {
      $protected = $verified['name_address_protected'] ?? NULL;
      $form['profile']['protection'] = ['#type' => 'item', '#title' => 'Navne- og adressebeskyttelse', '#plain_text' => $protected === TRUE ? 'Beskyttet' : ($protected === FALSE ? 'Ikke registreret som beskyttet' : 'Ukendt – ikke verificeret')];
      $form['profile']['age'] = ['#type' => 'item', '#title' => 'Alder', '#plain_text' => isset($verified['age']) ? (string) $verified['age'] . ' år' : 'Ikke verificeret'];
    }
    $form['privacy'] = ['#type' => 'fieldset', '#title' => 'Privatlivspolitik (GDPR)'];
    $form['privacy']['version'] = ['#plain_text' => 'Version: ' . PrivacyNotice::version()];
    $form['privacy']['notice'] = ['#plain_text' => PrivacyNotice::text()];
    if (PrivacyNotice::accepted()) {
      $record = PrivacyNotice::record();
      $form['privacy']['accepted'] = ['#type' => 'item', '#title' => 'Bekræftet', '#plain_text' => \Drupal::service('date.formatter')->format((int) $record['accepted_at'], 'short')];
    }
    else {
      $form['fingerprint'] = ['#type' => 'value', '#value' => PrivacyNotice::fingerprint()];
      $form['acknowledge'] = ['#type' => 'checkbox', '#title' => 'Jeg har læst og forstået privatlivspolitikken.', '#required' => TRUE];
      $form['actions'] = ['#type' => 'actions'];
      $form['actions']['submit'] = ['#type' => 'submit', '#value' => 'Bekræft privatlivspolitikken', '#button_type' => 'primary'];
    }
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (!$form_state->getValue('acknowledge') || $form_state->getValue('fingerprint') !== PrivacyNotice::fingerprint()) {
      $form_state->setErrorByName('acknowledge', 'Læs og bekræft den aktuelle privatlivspolitik.');
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    PrivacyNotice::acknowledge((string) $form_state->getValue('fingerprint'));
    $this->messenger()->addStatus('Din bekræftelse er registreret.');
    $form_state->setRedirect('bc_borgerforslag.mine');
  }

}
