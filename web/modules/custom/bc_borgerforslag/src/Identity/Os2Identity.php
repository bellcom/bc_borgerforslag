<?php

namespace Drupal\bc_borgerforslag\Identity;

use Drupal\os2web_datalookup\Plugin\os2web\DataLookup\ServiceplatformenCPRExtended;
use Drupal\os2web_datalookup\Plugin\os2web\DataLookup\ServiceplatformenCVR;

/** Server-side register verification, with a short account-bound session. */
final class Os2Identity implements IdentityInterface {

  public function verifiedIdentity(): ?array {
    if (IntegrationReadiness::environment() === NULL) {
      return NULL;
    }
    return NemloginSession::identity();
  }

  /**
   * Only the trusted callback calls this with the gateway's HTTPS response.
   * Raw claims are transient; the session and mapping contain a keyed digest.
   */
  public function verifyClaims(array $claims): ?array {
    if (IntegrationReadiness::environment() === NULL) {
      return NULL;
    }
    try {
      $environment = IntegrationReadiness::environment();
      $type = NemloginSession::claimType($claims);
      if ($environment === NULL || $type === NULL || !IntegrationReadiness::typeAllowed($type, $environment)) { return NULL; }
      $identifier = $type === 'person' ? str_replace('-', '', $claims['cpr']) : $claims['cvr'];
      if ($environment === 'test' && !IntegrationReadiness::testClaimAllowed($type, $identifier)) { return NULL; }
      $manager = \Drupal::service('plugin.manager.os2web_datalookup');
      if ($type === 'organisation') {
        $cvr = (string) $claims['cvr'];
        $plugin = $manager->createDefaultInstanceByGroup('cvr_lookup');
        if (!$plugin instanceof ServiceplatformenCVR) { return NULL; }
        $result = $plugin->getInfo($cvr);
        if (empty($result['status']) || (string) ($result['cvr'] ?? '') !== $cvr) { return NULL; }
        $municipality = IntegrationReadiness::municipality($result['company_municipalitycode'] ?? NULL);
        $name = trim((string) ($result['company_name'] ?? ''));
        if ($name === '' || $municipality === NULL) { return NULL; }
        return ['type' => 'organisation', 'subject' => NemloginSession::subject('organisation', $cvr, $environment), 'environment' => $environment, 'name' => $name, 'municipality' => $municipality];
      }
      if ($type !== 'person') { return NULL; }
      $cpr = str_replace('-', '', (string) $claims['cpr']);
      $plugin = $manager->createDefaultInstanceByGroup('cpr_lookup');
      if (!$plugin instanceof ServiceplatformenCPRExtended) { return NULL; }
      $result = $plugin->lookup($cpr, FALSE, FALSE);
      if (!$result->isSuccessful() || !$result->isAlive() || str_replace('-', '', $result->getCpr()) !== $cpr) { return NULL; }
      $municipality = IntegrationReadiness::municipality($result->getMunicipalityCode());
      if ($municipality === NULL) { return NULL; }
      $birth = $result->getBirthDate();
      $now = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Copenhagen'));
      if ($birth->format('Y-m-d') > $now->format('Y-m-d')) { return NULL; }
      $birthday = new \DateTimeImmutable($birth->format('Y-m-d'), new \DateTimeZone('Europe/Copenhagen'));
      $protected = $result->isNameAddressProtected();
      $name = $protected !== FALSE ? 'Navnebeskyttet borger' : trim($result->getName());
      if ($name === '') { return NULL; }
      return ['type' => 'person', 'subject' => NemloginSession::subject('person', $cpr, $environment), 'environment' => $environment, 'name' => $name, 'municipality' => $municipality, 'age' => $birthday->diff($now)->y, 'name_address_protected' => $protected === TRUE ? TRUE : ($protected === FALSE ? FALSE : NULL)];
    }
    catch (\Throwable) {
      \Drupal::logger('bc_borgerforslag')->warning('Identitets- eller registerverifikation mislykkedes.');
      return NULL;
    }
  }

}
