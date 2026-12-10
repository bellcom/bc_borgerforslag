<?php

namespace Drupal\bc_borgerforslag\Identity;

/** Account-bound acknowledgement of the current notice, not legal consent. */
final class PrivacyNotice {

  private const KEY = 'privacy_acknowledgement';

  public static function version(): string {
    return (string) \Drupal::config('bc_borgerforslag.settings')->get('privacy_version');
  }

  public static function text(): string {
    return (string) \Drupal::config('bc_borgerforslag.settings')->get('privacy_notice');
  }

  public static function fingerprint(): string {
    return hash('sha256', serialize([self::version(), self::text()]));
  }

  public static function record(): ?array {
    if (!NemloginSession::authenticatedIdentity()) { return NULL; }
    $record = \Drupal::service('user.data')->get('bc_borgerforslag', (int) \Drupal::currentUser()->id(), self::KEY);
    return is_array($record) ? $record : NULL;
  }

  public static function accepted(): bool {
    $identity = NemloginSession::authenticatedIdentity();
    if (!$identity || trim(self::text()) === '' || trim(self::version()) === '') { return FALSE; }
    $record = self::record();
    if (!is_string($record['fingerprint'] ?? NULL) || !hash_equals(self::fingerprint(), $record['fingerprint'])) { return FALSE; }
    // A company account is shared by CVR; acknowledge on each login.
    if ($identity['type'] === 'organisation') {
      return \Drupal::request()->getSession()->get('bc_borgerforslag.privacy_ack') === self::fingerprint();
    }
    return TRUE;
  }

  public static function acknowledge(string $fingerprint): void {
    if (!NemloginSession::authenticatedIdentity() || trim(self::text()) === '' || trim(self::version()) === '' || !hash_equals(self::fingerprint(), $fingerprint)) {
      throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
    }
    \Drupal::service('user.data')->set('bc_borgerforslag', (int) \Drupal::currentUser()->id(), self::KEY, [
      'version' => self::version(),
      'fingerprint' => self::fingerprint(),
      'accepted_at' => time(),
    ]);
    \Drupal::request()->getSession()->set('bc_borgerforslag.privacy_ack', self::fingerprint());
  }

}
