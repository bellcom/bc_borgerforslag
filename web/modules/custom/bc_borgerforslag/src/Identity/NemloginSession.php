<?php

namespace Drupal\bc_borgerforslag\Identity;

use Drupal\Core\Site\Settings;

/** Short-lived, isolated participation identity, never a staff credential. */
final class NemloginSession {

  public const TTL = 900;
  public const PENDING = 'bc_borgerforslag.nemlogin_pending';
  private const IDENTITY = 'bc_borgerforslag.nemlogin_identity';

  public static function claimType(array $claims): ?string {
    $cvr = $claims['cvr'] ?? '';
    $cpr = $claims['cpr'] ?? '';
    // Presence of any nonempty CVR takes precedence. Malformed CVR must
    // not turn a company context into a private person.
    if ($cvr !== '' && $cvr !== NULL) {
      return is_string($cvr) && preg_match('/^[0-9]{8}$/D', $cvr) ? 'organisation' : NULL;
    }
    return is_string($cpr) && preg_match('/^[0-9]{6}-?[0-9]{4}$/D', $cpr) ? 'person' : NULL;
  }

  public static function subject(string $type, string $identifier, string $environment = 'live'): string {
    if (!in_array($type, ['person', 'organisation'], TRUE) || !in_array($environment, ['live', 'test'], TRUE)) {
      throw new \InvalidArgumentException('Invalid identity type.');
    }
    return hash_hmac('sha256', ($environment === 'test' ? 'bc_borgerforslag:external-test:v1:' : 'bc_borgerforslag:external:v1:') . $type . ':' . $identifier, Settings::getHashSalt());
  }

  public static function bind(int $uid, array $identity): void {
    \Drupal::request()->getSession()->remove('bc_borgerforslag.privacy_ack');
    \Drupal::request()->getSession()->set(self::IDENTITY, ['uid' => $uid, 'identity' => $identity, 'issued' => time()]);
  }

  /** Register-verified participation identity, distinct from authentication. */
  public static function identity(): ?array {
    $identity = self::authenticatedIdentity();
    if ($identity === NULL || ($identity['register_verified'] ?? FALSE) !== TRUE
      || !IntegrationReadiness::typeAllowed($identity['type'], $identity['environment'])) {
      return NULL;
    }
    if ($identity['environment'] === 'test') {
      // Removing an approved register-test identifier revokes participation
      // even though the user's authenticated session is still valid.
      foreach (IntegrationReadiness::testIds($identity['type']) as $id) {
        if (hash_equals(self::subject($identity['type'], $id, 'test'), $identity['subject'])) {
          return $identity;
        }
      }
      return NULL;
    }
    return $identity;
  }

  public static function authenticatedIdentity(): ?array {
    $account = \Drupal::currentUser();
    if (!$account->isAuthenticated() || $account->hasPermission('moderate bc borgerforslag') || $account->hasPermission('administer bc borgerforslag')) {
      return NULL;
    }
    // AccountProxyInterface has no isActive(); check the user entity.
    $user = \Drupal::entityTypeManager()->getStorage('user')->load($account->id());
    if (!$user || !$user->isActive() || $user->getRoles(TRUE) !== []) {
      return NULL;
    }
    $session = \Drupal::request()->getSession();
    $entry = $session->get(self::IDENTITY);
    if (!is_array($entry) || ($entry['uid'] ?? 0) !== (int) $account->id() || !is_int($entry['issued'] ?? NULL) || time() < $entry['issued'] || time() - $entry['issued'] >= self::TTL) {
      return NULL;
    }
    $identity = $entry['identity'] ?? NULL;
    if (!is_array($identity) || !is_string($identity['subject'] ?? NULL) || !preg_match('/^[a-f0-9]{64}$/D', $identity['subject']) || !in_array($identity['type'] ?? '', ['person', 'organisation'], TRUE)) {
      return NULL;
    }
    $environment = $identity['environment'] ?? NULL;
    if (!is_string($environment) || IntegrationReadiness::environment() !== $environment) { return NULL; }
    if ($environment === 'test'
      ? !IntegrationReadiness::testSubjectAllowed($identity['type'], $identity['subject'])
      : !IntegrationReadiness::typeAllowed($identity['type'], $environment)) {
      return NULL;
    }
    $uid = \Drupal::database()->select('bc_borgerforslag_identity', 'i')->fields('i', ['uid'])->condition('subject', $identity['subject'])->condition('type', $identity['type'])->execute()->fetchField();
    return (int) $uid === (int) $account->id() ? $identity : NULL;
  }

  public static function clear(): void {
    $session = \Drupal::request()->getSession();
    $session->remove(self::IDENTITY);
    $session->remove(self::PENDING);
  }
}
