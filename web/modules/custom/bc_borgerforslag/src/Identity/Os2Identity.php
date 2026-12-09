<?php
namespace Drupal\bc_borgerforslag\Identity;

use Drupal\os2web_datalookup\Plugin\os2web\DataLookup\ServiceplatformenCPRExtended;
use Drupal\os2web_datalookup\Plugin\os2web\DataLookup\ServiceplatformenCVR;

/** Delegates authentication and register lookups to existing OS2web modules. */
final class Os2Identity implements IdentityInterface {
  public function verifiedIdentity(): ?array {
    if (!IntegrationReadiness::liveAllowed()) {
      return NULL;
    }
    try {
      $provider = \Drupal::service('os2web_nemlogin.auth_provider')->getActivePlugin();
      if (!$provider->isInitialized() || !$provider->isAuthenticated() || ($provider->getConfiguration()['fetch_once'] ?? FALSE)) {
        return NULL;
      }
      // Require a fresh provider session. No Drupal user fields or POST claims.
      $age = time() - (int) $provider->getSessionInitialized();
      if ($age < 0 || $age > 900) {
        return NULL;
      }
      $manager = \Drupal::service('plugin.manager.os2web_datalookup');
      if ($provider->isAuthenticatedCompany()) {
        // Explicit deployment approval of the provider's organisation context.
        if (!IntegrationReadiness::companyAllowed()) {
          return NULL;
        }
        $cvr = (string) $provider->fetchValue('cvr');
        if (!preg_match('/^[0-9]{8}$/D', $cvr)) { return NULL; }
        $plugin = $manager->createDefaultInstanceByGroup('cvr_lookup');
        if (!$plugin instanceof ServiceplatformenCVR) { return NULL; }
        // lookup() echoes the requested CVR. Check the actual register response.
        $result = $plugin->getInfo($cvr);
        if (empty($result['status']) || (string) ($result['cvr'] ?? '') !== $cvr) { return NULL; }
        $municipality = IntegrationReadiness::municipality($result['company_municipalitycode'] ?? NULL);
        $name = trim((string) ($result['company_name'] ?? ''));
        if ($name === '' || $municipality === NULL) { return NULL; }
        return ['type' => 'organisation', 'subject' => 'cvr:' . $cvr, 'name' => $name, 'municipality' => $municipality];
      }
      if (!$provider->isAuthenticatedPerson() || !IntegrationReadiness::registerConfigured('cpr_lookup', IntegrationReadiness::CPR)) { return NULL; }
      $cpr = str_replace('-', '', (string) $provider->fetchValue('cpr'));
      if (!preg_match('/^[0-9]{10}$/D', $cpr)) { return NULL; }
      $plugin = $manager->createDefaultInstanceByGroup('cpr_lookup');
      // Only the inspected extended plugin supports explicit no-test-replacement.
      if (!$plugin instanceof ServiceplatformenCPRExtended) { return NULL; }
      $result = $plugin->lookup($cpr, FALSE, FALSE);
      if (!$result->isSuccessful() || !$result->isAlive() || str_replace('-', '', $result->getCpr()) !== $cpr) { return NULL; }
      $municipality = IntegrationReadiness::municipality($result->getMunicipalityCode());
      if ($municipality === NULL) { return NULL; }
      $birth = $result->getBirthDate();
      $now = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Copenhagen'));
      if ($birth > $now) { return NULL; }
      return ['type' => 'person', 'subject' => 'cpr:' . $cpr, 'name' => $result->isNameAddressProtected() ? 'Navnebeskyttet borger' : $result->getName(), 'municipality' => $municipality, 'age' => $birth->diff($now)->y];
    }
    catch (\Throwable) {
      // Never log tokens, CPR or register responses.
      \Drupal::logger('bc_borgerforslag')->warning('Identitets- eller registerverifikation mislykkedes.');
      return NULL;
    }
  }
}
