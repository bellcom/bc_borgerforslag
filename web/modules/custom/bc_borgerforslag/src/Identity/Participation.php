<?php

namespace Drupal\bc_borgerforslag\Identity;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Central verification of the currently authenticated citizen.
 */
final class Participation {

  public function __construct(private IdentityInterface $identity, private ConfigFactoryInterface $configFactory) {}

  private bool $loaded = FALSE;
  private ?array $cached = NULL;
  private function identity(): ?array {
    if (!$this->loaded) { $this->cached = $this->identity->verifiedIdentity(); $this->loaded = TRUE; }
    return $this->cached;
  }
  /** A verified external session may participate without register data only
   * when every relevant register-dependent rule has been switched off.
   */
  private function participant(): ?array {
    $external = NemloginSession::authenticatedIdentity();
    if ($external === NULL) { return $this->identity(); }
    if (!PrivacyNotice::accepted()) { return NULL; }
    $verified = NemloginSession::identity();
    if ($verified !== NULL) { return $verified; }
    $config = $this->configFactory->get('bc_borgerforslag.settings');
    if ($config->get('require_register') !== FALSE) { return NULL; }
    // Unknown protection status must never expose an unverified personal name.
    return array_intersect_key($external, array_flip(['type', 'subject', 'environment'])) +
      ['name' => $external['type'] === 'organisation' ? 'Virksomhed' : 'Borger'];
  }

  public function proposer(): ?array {
    $config = $this->configFactory->get('bc_borgerforslag.settings');
    $i = $this->participant();
    return Eligibility::canPropose($i, (string) $config->get('municipality_code'), (int) $config->get('minimum_age'), (bool) $config->get('allow_organisations'), (bool) $config->get('local_organisations'), $config->get('require_residence') !== FALSE, $config->get('require_age') !== FALSE) ? $i : NULL;
  }
  public function isOrganisation(): bool { return ((NemloginSession::authenticatedIdentity() ?? $this->identity())['type'] ?? NULL) === 'organisation'; }
  public function citizen(): ?array {
    $config = $this->configFactory->get('bc_borgerforslag.settings');
    $identity = $this->participant();
    return Eligibility::allows($identity, (string) $config->get('municipality_code'), (int) $config->get('minimum_age'), $config->get('require_residence') !== FALSE, $config->get('require_age') !== FALSE) ? $identity : NULL;
  }

}
