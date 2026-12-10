<?php

namespace Drupal\bc_borgerforslag\Identity;

use Drupal\Core\Site\Settings;

/** Inspect local configuration only. Never call external services from here. */
final class IntegrationReadiness {

  public const PROVIDER = 'bellcom_os2nemlogin';
  public const CPR = 'serviceplatformen_cpr_extended';
  public const CVR = 'serviceplatformen_cvr';

  public static function modules(): array {
    $handler = \Drupal::moduleHandler();
    $result = [];
    foreach (['os2web_nemlogin', 'os2web_datalookup', 'os2web_key', 'os2web_audit'] as $name) {
      $result[$name] = $handler->moduleExists($name);
    }
    return $result;
  }

  public static function activeProvider(): string {
    if (!\Drupal::moduleHandler()->moduleExists('os2web_nemlogin')) {
      return '';
    }
    return (string) \Drupal::config('os2web_nemlogin.settings')->get('active_plugin_id');
  }

  public static function providerOptions(): ?array {
    $id = self::activeProvider();
    if (!in_array($id, ['idp', self::PROVIDER], TRUE)) {
      return NULL;
    }
    $raw = \Drupal::config('os2web_nemlogin.settings')->get($id);
    $options = is_string($raw) ? @unserialize($raw, ['allowed_classes' => FALSE]) : NULL;
    return self::normalizeProvider($id, $options);
  }

  /** Map the upstream SOAP and REST configuration to the BC gateway contract. */
  public static function normalizeProvider(string $id, mixed $options): ?array {
    if (!is_array($options)) { return NULL; }
    [$urlKey, $mnemoKey] = match ($id) {
      'idp' => ['nemlogin_idp_url', 'nemlogin_idp_mnemo'],
      self::PROVIDER => ['idp_base_url', 'mnemo'],
      default => [NULL, NULL],
    };
    if ($urlKey === NULL) { return NULL; }
    $url = $options[$urlKey] ?? NULL;
    $mnemo = $options[$mnemoKey] ?? NULL;
    if (!self::https($url) || !is_string($mnemo) || trim($mnemo) === ''
      || parse_url($url, PHP_URL_QUERY) !== NULL || parse_url($url, PHP_URL_FRAGMENT) !== NULL) {
      return NULL;
    }
    // BC exchanges the token itself; the upstream fetch-once setting is
    // irrelevant to BC's isolated session and is not modified.
    return ['provider' => $id, 'idp_base_url' => $url, 'mnemo' => $mnemo];
  }

  public static function providerConfigured(): bool {
    return self::providerOptions() !== NULL;
  }

  private static function https(mixed $url): bool {
    return is_string($url) && filter_var($url, FILTER_VALIDATE_URL) !== FALSE
      && parse_url($url, PHP_URL_SCHEME) === 'https'
      && !parse_url($url, PHP_URL_USER) && !parse_url($url, PHP_URL_PASS);
  }

  public static function registerConfigured(string $group, string $expected, string $environment = 'live'): bool {
    if (!\Drupal::moduleHandler()->moduleExists('os2web_datalookup')) {
      return FALSE;
    }
    $manager = \Drupal::service('plugin.manager.os2web_datalookup');
    if ($manager->getGroupDefaultPlugin($group) !== $expected) {
      return FALSE;
    }
    $config = \Drupal::config('os2web_datalookup.' . $expected);
    $mode = $config->get('mode_selector');
    if (!in_array($environment, ['live', 'test'], TRUE)
      || !in_array($mode, $environment === 'test' ? [1, '1'] : [0], TRUE)
      || !empty($config->get('test_mode_fixed_cpr'))) {
      return FALSE;
    }
    $location = $environment === 'test' ? 'location_test' : 'location';
    foreach (['serviceagreementuuid', 'serviceuuid', 'usersystemuuid', 'useruuid', 'accountinginfo', 'wsdl', $location] as $key) {
      if (empty($config->get($key))) {
        return FALSE;
      }
    }
    // This is a configuration check, not a certificate or endpoint test.
    if (!self::https($config->get($location))) {
      return FALSE;
    }
    if ($environment === 'test') {
      $test = self::testOptions();
      $endpoint = $test[$group . '_endpoint'] ?? NULL;
      return self::https($endpoint) && $config->get($location) === $endpoint;
    }
    return TRUE;
  }

  public static function demoBlocked(): bool {
    return (bool) \Drupal::config('bc_borgerforslag.settings')->get('demo_mode')
      || (bool) \Drupal::state()->get('bc_borgerforslag.demo_used', FALSE);
  }

  public static function liveAllowed(): bool {
    return !self::demoBlocked()
      && Settings::get('bc_borgerforslag_live_enabled', FALSE) === TRUE
      && Settings::get('bc_borgerforslag_provider_flow_verified', FALSE) === TRUE
      && !in_array(FALSE, self::modules(), TRUE)
      && self::providerConfigured();
  }

  public static function companyAllowed(): bool {
    return self::liveAllowed()
      && Settings::get('bc_borgerforslag_company_context_verified', FALSE) === TRUE
      && self::registerConfigured('cvr_lookup', self::CVR);
  }

  /** Deployment-only opt-in. Never store test IDs in exported config. */
  public static function testOptions(): array {
    $options = Settings::get('bc_borgerforslag_integration_test', []);
    return is_array($options) ? $options : [];
  }

  /** Demo is a deployment mode, not a second NemLog-in configuration. */
  public static function testAllowed(): bool {
    return (bool) \Drupal::config('bc_borgerforslag.settings')->get('demo_mode')
      && Settings::get('bc_borgerforslag_live_enabled', FALSE) === FALSE
      && self::providerConfigured();
  }

  /** Only authenticated callback claims may be provisioned by BC.
   * The deployment's configured gateway is sufficient for demo login.
   * Subject identifiers remain separate from production identities.
   */
  public static function testSubjectAllowed(string $type, string $subject): bool {
    return self::testAllowed() && in_array($type, ['person', 'organisation'], TRUE)
      && preg_match('/^[a-f0-9]{64}$/D', $subject) === 1;
  }

  /** Register tests remain explicitly restricted to approved test data. */
  public static function testRegisterAllowed(string $type): bool {
    $test = self::testOptions();
    $provider = self::providerOptions();
    if (!self::testAllowed() || $provider === NULL
      || ($test['enabled'] ?? FALSE) !== TRUE
      || ($test['gateway'] ?? NULL) !== $provider['idp_base_url']
      || ($test['mnemo'] ?? NULL) !== $provider['mnemo']) {
      return FALSE;
    }
    return match ($type) {
      'person' => self::testIds('person') !== [] && self::registerConfigured('cpr_lookup', self::CPR, 'test'),
      'organisation' => self::testIds('organisation') !== [] && self::registerConfigured('cvr_lookup', self::CVR, 'test'),
      default => FALSE,
    };
  }

  public static function testIds(string $type): array {
    $ids = self::testOptions()[match ($type) {
      'person' => 'cpr_ids',
      'organisation' => 'cvr_ids',
      default => '',
    }] ?? [];
    if (!is_array($ids) || !in_array($type, ['person', 'organisation'], TRUE)) { return []; }
    return array_values(array_filter($ids, static fn($id) => is_string($id) && preg_match($type === 'person' ? '/^[0-9]{10}$/D' : '/^[0-9]{8}$/D', $id)));
  }

  public static function testClaimAllowed(string $type, string $id): bool {
    return in_array($id, self::testIds($type), TRUE);
  }

  public static function environment(): ?string {
    if (self::liveAllowed()) { return 'live'; }
    return self::testAllowed() ? 'test' : NULL;
  }

  public static function typeAllowed(string $type, string $environment): bool {
    if (self::environment() !== $environment) { return FALSE; }
    if ($environment === 'test') { return self::testRegisterAllowed($type); }
    return match ($type) {
      'person' => self::registerConfigured('cpr_lookup', self::CPR),
      'organisation' => self::companyAllowed(),
      default => FALSE,
    };
  }

  public static function municipality(mixed $code): ?string {
    if ((!is_string($code) && !is_int($code)) || !preg_match('/^[0-9]{1,4}$/D', (string) $code) || (int) $code === 0) {
      return NULL;
    }
    return str_pad((string) $code, 4, '0', STR_PAD_LEFT);
  }
}
