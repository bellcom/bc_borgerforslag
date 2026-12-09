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

  public static function providerOptions(): ?array {
    if (!\Drupal::moduleHandler()->moduleExists('os2web_nemlogin')) {
      return NULL;
    }
    $config = \Drupal::config('os2web_nemlogin.settings');
    if ($config->get('active_plugin_id') !== self::PROVIDER) {
      return NULL;
    }
    $raw = $config->get(self::PROVIDER);
    $options = is_string($raw) ? @unserialize($raw, ['allowed_classes' => FALSE]) : NULL;
    $valid = is_array($options)
      && array_key_exists('fetch_once', $options)
      && in_array($options['fetch_once'], [FALSE, 0, '0'], TRUE)
      && is_string($options['mnemo'] ?? NULL) && trim($options['mnemo']) !== ''
      && self::https($options['idp_base_url'] ?? NULL)
      && !parse_url($options['idp_base_url'], PHP_URL_QUERY)
      && !parse_url($options['idp_base_url'], PHP_URL_FRAGMENT);
    return $valid ? $options : NULL;
  }

  public static function providerConfigured(): bool {
    return self::providerOptions() !== NULL;
  }

  private static function https(mixed $url): bool {
    return is_string($url) && filter_var($url, FILTER_VALIDATE_URL) !== FALSE
      && parse_url($url, PHP_URL_SCHEME) === 'https'
      && !parse_url($url, PHP_URL_USER) && !parse_url($url, PHP_URL_PASS);
  }

  public static function registerConfigured(string $group, string $expected): bool {
    if (!\Drupal::moduleHandler()->moduleExists('os2web_datalookup')) {
      return FALSE;
    }
    $manager = \Drupal::service('plugin.manager.os2web_datalookup');
    if ($manager->getGroupDefaultPlugin($group) !== $expected) {
      return FALSE;
    }
    $config = \Drupal::config('os2web_datalookup.' . $expected);
    $mode = $config->get('mode_selector');
    if (!in_array($mode, [0, '0'], TRUE) || !empty($config->get('test_mode_fixed_cpr'))) {
      return FALSE;
    }
    foreach (['serviceagreementuuid', 'serviceuuid', 'usersystemuuid', 'useruuid', 'wsdl', 'location'] as $key) {
      if (empty($config->get($key))) {
        return FALSE;
      }
    }
    // This is a configuration check, not a certificate or endpoint test.
    return self::https($config->get('location'));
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

  public static function municipality(mixed $code): ?string {
    if ((!is_string($code) && !is_int($code)) || !preg_match('/^[0-9]{1,4}$/D', (string) $code) || (int) $code === 0) {
      return NULL;
    }
    return str_pad((string) $code, 4, '0', STR_PAD_LEFT);
  }
}
