<?php

namespace Drupal\bc_borgerforslag\Controller;

use Drupal\bc_borgerforslag\Identity\IntegrationReadiness as Readiness;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;

/** Customer-facing status without exposing secrets or register data. */
final class IntegrationsController extends ControllerBase {

  public function overview(): array {
    $modules = Readiness::modules();
    $demo = Readiness::demoBlocked();
    $live = Readiness::liveAllowed();
    $test = Readiness::testAllowed();
    $environment = $demo ? 'test' : 'live';
    $cpr = Readiness::registerConfigured('cpr_lookup', Readiness::CPR, $environment);
    $cvr = Readiness::registerConfigured('cvr_lookup', Readiness::CVR, $environment);
    $build = [
      '#cache' => ['max-age' => 0],
      '#attached' => ['library' => ['bc_borgerforslag/admin']],
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-bf-integrations']],
    ];
    $build['intro'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-bf-case']],
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $demo ? ($test ? 'Demotilstand og integrationstest – live spærret' : 'Demotilstand – live spærret') : ($live ? 'Live-login tilladt' : 'Live-integrationer spærret')],
      'text' => ['#plain_text' => $demo ? 'Demoen kan bruges med godkendte testidentiteter, når testgateway, testendpoints og tilladte identiteter er angivet i serverkonfigurationen. Produktionsopslag er spærret.' : 'Live kræver godkendt providerflow, registeraftaler og serverkonfiguration.'],
      'note' => ['#plain_text' => 'Status nedenfor kontrollerer lokal konfiguration, ikke forbindelsen til eksterne tjenester. Der foretages ingen CPR- eller CVR-opslag.'],
    ];
    $rows = [];
    foreach ([
      ['NemLog-in / MitID', 'os2web_nemlogin', Readiness::providerConfigured(), 'os2web_nemlogin.settings', 'administer nemlogin configuration'],
      ['CPR – SF1520', 'os2web_datalookup', $cpr, 'os2web_datalookup.status_list', 'administer os2web datalookup configuration'],
      ['CVR – virksomheder', 'os2web_datalookup', $cvr, 'os2web_datalookup.status_list', 'administer os2web datalookup configuration'],
      ['Certifikater og nøgler', 'os2web_key', NULL, '', ''],
      ['Auditlog', 'os2web_audit', NULL, '', ''],
    ] as [$label, $module, $configured, $route, $permission]) {
      $enabled = $modules[$module];
      $status = !$enabled ? 'Ikke aktiveret' : ($configured === NULL ? 'Aktiveret – opsætning ikke testet' : ($configured ? 'Lokal konfiguration fundet' : 'Mangler konfiguration'));
      $action = ['#plain_text' => 'Teknisk administrator'];
      if ($enabled && $route && $this->currentUser()->hasPermission($permission)) {
        $action = ['#type' => 'link', '#title' => 'Konfigurér', '#url' => Url::fromRoute($route), '#attributes' => ['class' => ['button']]];
      }
      $rows[] = [$label, $module, ['data' => ['#type' => 'container', '#attributes' => ['class' => ['bc-bf-admin-status', $enabled && $configured ? 'bc-bf-admin-status--active' : 'bc-bf-admin-status--pending']], 'text' => ['#plain_text' => $status]]], ['data' => $action]];
    }
    $build['table'] = ['#type' => 'table', '#header' => ['Integration', 'Modul', 'Status', 'Handling'], '#rows' => $rows];
    $config = $this->config('bc_borgerforslag.settings');
    $build['rules'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-bf-case']],
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => 'Kommunens deltagelsesregler'],
      'rules' => ['#theme' => 'item_list', '#items' => [
        'Kommunekode: ' . $config->get('municipality_code'),
        'Minimumsalder: ' . $config->get('minimum_age') . ' år',
        'Virksomhedsforslag: ' . ($config->get('allow_organisations') ? 'Tilladt' : 'Ikke tilladt'),
        'Lokalt CVR-adressekrav: ' . ($config->get('local_organisations') ? 'Ja' : 'Nej'),
        'Virksomheder kan aldrig afgive stemmer.',
        'Aktiv NemLog-in-provider: ' . (Readiness::activeProvider() ?: 'Ingen'),
        'Integrationstest: ' . ($test ? 'Tilladt' : 'Afventer godkendt testkonfiguration'),
        'Virksomhedslogin: ' . (($test && Readiness::testRegisterAllowed('organisation')) || Readiness::companyAllowed() ? 'Tilladt i serverkonfiguration' : 'Spærret'),
      ]],
      'edit' => ['#type' => 'link', '#title' => 'Rediger deltagelsesregler', '#url' => Url::fromRoute('bc_borgerforslag.settings'), '#attributes' => ['class' => ['button']]],
    ];
    return $build;
  }
}
