<?php

namespace Drupal\bc_borgerforslag\Identity;

use Drupal\user\Entity\User;
use Drupal\user\UserInterface;

/** Create a dedicated, unprivileged account; never match by name or email. */
final class AccountProvisioner {

  public function account(array $identity): UserInterface {
    if (!is_string($identity['environment'] ?? NULL) || IntegrationReadiness::environment() !== $identity['environment'] || !is_string($identity['subject'] ?? NULL) || !preg_match('/^[a-f0-9]{64}$/D', $identity['subject']) || !in_array($identity['type'] ?? '', ['person', 'organisation'], TRUE)) {
      throw new \RuntimeException('Identity provisioning not allowed.');
    }
    if (!IntegrationReadiness::typeAllowed($identity['type'], $identity['environment'])) {
      throw new \RuntimeException('Identity provisioning not allowed.');
    }
    if ($identity['environment'] === 'test') {
      $allowed = FALSE;
      foreach (IntegrationReadiness::testIds($identity['type']) as $id) {
        if (hash_equals(NemloginSession::subject($identity['type'], $id, 'test'), $identity['subject'])) {
          $allowed = TRUE;
          break;
        }
      }
      if (!$allowed) { throw new \RuntimeException('Identity provisioning not allowed.'); }
    }
    $subject = $identity['subject'];
    $type = $identity['type'];
    $lock = \Drupal::lock();
    $lockName = 'bc_borgerforslag.identity.' . $subject;
    if (!$lock->acquire($lockName, 30)) {
      throw new \RuntimeException('Identity provisioning busy.');
    }
    try {
      $db = \Drupal::database();
      $mapping = $db->select('bc_borgerforslag_identity', 'i')->fields('i', ['uid', 'type'])->condition('subject', $subject)->execute()->fetchAssoc();
      if ($mapping) {
        $account = User::load((int) $mapping['uid']);
        if ($mapping['type'] !== $type || !$account || !$this->safeAccount($account)) {
          throw new \RuntimeException('Mapped account cannot be used.');
        }
        return $account;
      }
      // Never link a pre-existing account automatically, even if email/name
      // matches. Use an opaque random username and unusable random password.
      $transaction = $db->startTransaction();
      try {
        $account = User::create(['name' => 'bf_' . bin2hex(random_bytes(16)), 'pass' => bin2hex(random_bytes(32)), 'status' => 1, 'langcode' => 'da', 'preferred_langcode' => 'da']);
        $account->save();
        if (!$this->safeAccount($account)) {
          throw new \RuntimeException('Account received unexpected privileges.');
        }
        $db->insert('bc_borgerforslag_identity')->fields(['subject' => $subject, 'uid' => (int) $account->id(), 'type' => $type, 'created' => time()])->execute();
        unset($transaction);
        return $account;
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        throw $e;
      }
    }
    finally {
      $lock->release($lockName);
    }
  }

  private function safeAccount(UserInterface $account): bool {
    return (int) $account->id() > 1 && $account->isActive()
      && $account->getRoles(TRUE) === []
      && !$account->hasPermission('moderate bc borgerforslag')
      && !$account->hasPermission('administer bc borgerforslag')
      && !$account->hasPermission('administer users')
      && !$account->hasPermission('administer permissions')
      && !$account->hasPermission('administer modules');
  }
}
