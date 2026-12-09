<?php

namespace Drupal\bc_borgerforslag;

use Drupal\Core\Site\Settings;
use Drupal\Core\Url;
use Drupal\Core\Database\IntegrityConstraintViolationException;

/**
 * Durable, per-recipient notification outbox. No email addresses or bodies
 * are stored in the history. Transport acceptance is not final delivery.
 */
final class NotificationService {

  public const EVENTS = ['created' => 'Forslag modtaget', 'active' => 'Forslag godkendt', 'rejected' => 'Forslag afvist', 'reached' => 'Stemmemål nået', 'political' => 'Politisk behandling', 'adopted' => 'Forslag vedtaget', 'declined' => 'Forslag politisk afvist', 'closed' => 'Forslag afsluttet', 'expired' => 'Afstemning udløbet', 'reminder' => 'Afstemning udløber snart'];
  public const STATES = ['queued' => 'I kø', 'sending' => 'Afsender', 'retry' => 'Afventer genforsøg', 'sent' => 'Accepteret af mailtransport', 'failed' => 'Fejlet', 'skipped' => 'Sprunget over', 'uncertain' => 'Ukendt resultat'];
  private const TABLE = 'bc_borgerforslag_mail_outbox';

  public function mode(): string {
    $settings = \Drupal::config('bc_borgerforslag.settings');
    if ($settings->get('demo_mode') || \Drupal::state()->get('bc_borgerforslag.demo_used', FALSE)) {
      return 'demo';
    }
    return Settings::get('bc_borgerforslag_live_enabled', FALSE) ? 'live' : 'off';
  }

  public function testAddress(): string {
    $address = (string) Settings::get('bc_borgerforslag_mail_test_address', '');
    return filter_var($address, FILTER_VALIDATE_EMAIL) ? $address : '';
  }

  public function enabled(string $mode): bool {
    $config = \Drupal::config('bc_borgerforslag.notifications');
    return $mode === $this->mode() && match ($mode) {
      'demo' => (bool) $config->get('demo_enabled') && $this->testAddress() !== '',
      'live' => (bool) $config->get('enabled'),
      default => FALSE,
    };
  }

  public function enqueue(int $id, string $event): void {
    $mode = $this->mode();
    $template = \Drupal::config('bc_borgerforslag.notifications')->get('templates.' . $event);
    if (!isset(self::EVENTS[$event]) || !$this->enabled($mode) || empty($template['enabled'])) {
      return;
    }
    $audiences = array_values(array_filter(['proposer', 'moderator', 'administrator'], static fn($key) => !empty($template[$key])));
    if ($mode === 'demo' && $audiences) {
      $audiences = ['test'];
    }
    foreach ($audiences as $audience) {
      $this->insert($id, $event, $audience, $mode, hash('sha256', "$mode:$id:$event:$audience"));
    }
  }

  private function insert(int $id, string $event, string $audience, string $mode, string $key): void {
    $now = \Drupal::time()->getCurrentTime();
    try {
      \Drupal::database()->insert(self::TABLE)->fields([
        'dedupe' => $key, 'proposal_id' => $id, 'event' => $event, 'audience' => $audience,
        'mode' => $mode, 'status' => 'queued', 'created' => $now, 'changed' => $now, 'available' => $now,
      ])->execute();
    }
    catch (IntegrityConstraintViolationException $e) {
      // Ignore only a duplicate event already persisted in the outbox.
      if (!\Drupal::database()->select(self::TABLE, 'm')->fields('m', ['id'])->condition('dedupe', $key)->execute()->fetchField()) {
        throw $e;
      }
    }
  }

  /** Queue a reminder once per proposal, while it is still open. */
  public function reminders(): void {
    $config = \Drupal::config('bc_borgerforslag.notifications');
    $mode = $this->mode();
    if (!$this->enabled($mode) || !$config->get('templates.reminder.enabled') || !($config->get('templates.reminder.proposer') || $config->get('templates.reminder.moderator') || $config->get('templates.reminder.administrator'))) {
      return;
    }
    $days = max(1, min(30, (int) $config->get('reminder_days')));
    $now = \Drupal::time()->getCurrentTime();
    $query = \Drupal::database()->select('bc_borgerforslag_proposal', 'p')->fields('p', ['id'])
      ->condition('status', 'active')->condition('deadline', $now, '>')->condition('deadline', $now + 86400 * $days, '<=');
    foreach ($query->execute()->fetchCol() as $id) {
      $this->enqueue((int) $id, 'reminder');
    }
  }

  /** Resolve the current authorized account's own address. */
  public function currentTestAddress(): string {
    $account = \Drupal::currentUser();
    if (!$account->isAuthenticated() || !$account->hasPermission('administer bc borgerforslag')) {
      return '';
    }
    $address = trim((string) $account->getEmail());
    if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
      return '';
    }
    $domain = strtolower(substr(strrchr($address, '@'), 1));
    if (preg_match('/(?:^|\.)(?:invalid|test|localhost|example)$/D', $domain) || in_array($domain, ['example.com', 'example.net', 'example.org'], TRUE)) {
      return '';
    }
    return $address;
  }

  /** Compatibility wrapper for the previous form. */
  public function queueTest(string $event): bool {
    return $this->sendTest($event) === 'sent';
  }

  /** Send a synthetic test immediately, with no arbitrary recipient input. */
  public function sendTest(string $event): string {
    $to = $this->currentTestAddress();
    if (!isset(self::EVENTS[$event]) || $to === '') {
      return 'denied';
    }
    $lock = \Drupal::lock();
    if (!$lock->acquire('bc_borgerforslag.test_mail', 15)) {
      return 'busy';
    }
    try {
      $now = \Drupal::time()->getCurrentTime();
      $db = \Drupal::database();
      $recent = $db->select(self::TABLE, 'm')->condition('mode', 'test')->condition('created', $now - 3600, '>')->countQuery()->execute()->fetchField();
      if ((int) $recent >= 10) {
        return 'limited';
      }
      $id = (int) $db->insert(self::TABLE)->fields([
        'dedupe' => bin2hex(random_bytes(32)), 'proposal_id' => 0,
        'event' => $event, 'audience' => 'account', 'mode' => 'test',
        'status' => 'sending', 'attempts' => 1,
        'created' => $now, 'changed' => $now, 'available' => $now,
      ])->execute();
    }
    finally {
      $lock->release('bc_borgerforslag.test_mail');
    }
    try {
      $message = $this->render($event, ['id' => 123, 'deadline' => $now + 604800], TRUE);
      $result = \Drupal::service('plugin.manager.mail')->mail('bc_borgerforslag', 'status', $to, 'da', $message, NULL, TRUE);
      $status = !empty($result['result']) ? 'sent' : 'failed';
    }
    catch (\Throwable $e) {
      $status = 'uncertain';
      \Drupal::logger('bc_borgerforslag')->warning('Ukendt resultat for testmail @id.', ['@id' => $id]);
    }
    $this->update($id, ['status' => $status]);
    return $status;
  }

  /** Render plain text only; never interpolate names, email, body or CPR. */
  public function render(string $event, array $row = [], bool $test = FALSE, ?array $template = NULL): array {
    $template ??= \Drupal::config('bc_borgerforslag.notifications')->get('templates.' . $event) ?? [];
    $municipality = (string) \Drupal::config('bc_borgerforslag.settings')->get('municipality');
    $deadline = (int) ($row['deadline'] ?? 0);
    $tokens = [
      '[forslag-id]' => (string) ($row['id'] ?? 123),
      '[kommune]' => $municipality,
      '[frist]' => $deadline ? \Drupal::service('date.formatter')->format($deadline, 'custom', 'd.m.Y', 'Europe/Copenhagen') : 'ikke fastsat',
      '[portal-url]' => Url::fromRoute('bc_borgerforslag.mine', [], ['absolute' => TRUE])->toString(),
    ];
    $subject = str_replace(["\r", "\n"], ' ', strtr((string) ($template['subject'] ?? self::EVENTS[$event]), $tokens));
    return [
      'subject' => ($test ? '[TEST] ' : '') . mb_substr($subject, 0, 250),
      'body' => strtr((string) ($template['body'] ?? ''), $tokens),
    ];
  }

  public function process(): void {
    $lock = \Drupal::lock();
    if (!$lock->acquire('bc_borgerforslag.mail_outbox', 900)) {
      return;
    }
    try {
      $db = \Drupal::database();
      $now = \Drupal::time()->getCurrentTime();
      // An interrupted send has an ambiguous result. Do not blindly resend.
      $db->update(self::TABLE)->fields(['status' => 'uncertain', 'changed' => $now])->condition('status', 'sending')->condition('changed', $now - 900, '<')->execute();
      $rows = $db->select(self::TABLE, 'm')->fields('m')->condition('status', ['queued', 'retry'], 'IN')->condition('available', $now, '<=')->orderBy('id')->range(0, 20)->execute()->fetchAll(\Drupal\Core\Database\Statement\FetchAs::Associative);
      foreach ($rows as $item) {
        $this->send($item);
      }
    }
    finally {
      $lock->release('bc_borgerforslag.mail_outbox');
    }
  }

  private function update(int $id, array $fields): void {
    \Drupal::database()->update(self::TABLE)->fields($fields + ['changed' => \Drupal::time()->getCurrentTime()])->condition('id', $id)->execute();
  }

  private function send(array $item): void {
    $id = (int) $item['id'];
    $event = $item['event'];
    $mode = $item['mode'];
    $config = \Drupal::config('bc_borgerforslag.notifications');
    $template = $config->get('templates.' . $event) ?? [];
    // Old queued manual tests have no authenticated account context.
    if ($mode === 'test') {
      $this->update($id, ['status' => 'skipped']);
      return;
    }
    $test = $mode === 'demo';
    if (!isset(self::EVENTS[$event]) || ($mode !== 'test' && (!$this->enabled($mode) || empty($template['enabled']))) || ($test && !$this->testAddress())) {
      $this->update($id, ['status' => 'skipped']);
      return;
    }
    $row = $mode === 'test' ? [] : \Drupal::service('bc_borgerforslag.store')->find((int) $item['proposal_id']);
    if ($row === NULL || ($event === 'reminder' && $mode !== 'test' && $row['status'] !== 'active')) {
      $this->update($id, ['status' => 'skipped']);
      return;
    }
    if (!$test && empty($template[$item['audience']])) {
      $this->update($id, ['status' => 'skipped']);
      return;
    }
    $to = $test ? $this->testAddress() : match ($item['audience']) {
      'proposer' => $row['contact_email'],
      'moderator' => $config->get('moderator_email'),
      'administrator' => $config->get('admin_email'),
      default => '',
    };
    if (!is_string($to) || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
      $this->update($id, ['status' => 'skipped']);
      return;
    }
    $attempt = (int) $item['attempts'] + 1;
    $this->update($id, ['status' => 'sending', 'attempts' => $attempt]);
    try {
      $message = $this->render($event, $row, $test, $template);
      $result = \Drupal::service('plugin.manager.mail')->mail('bc_borgerforslag', 'status', $to, 'da', $message, NULL, TRUE);
      if (!empty($result['result'])) {
        $this->update($id, ['status' => 'sent']);
        return;
      }
    }
    catch (\Throwable $e) {
      // An exception can occur after acceptance by the transport.
      $this->update($id, ['status' => 'uncertain']);
      \Drupal::logger('bc_borgerforslag')->warning('Ukendt resultat for mailkøpost @id.', ['@id' => $id]);
      return;
    }
    $this->update($id, ['status' => $attempt >= 4 ? 'failed' : 'retry', 'available' => \Drupal::time()->getCurrentTime() + ([1 => 300, 2 => 900, 3 => 3600][$attempt] ?? 0)]);
    \Drupal::logger('bc_borgerforslag')->warning('Mailtransport afviste køpost @id (forsøg @attempt).', ['@id' => $id, '@attempt' => $attempt]);
  }

  public function history(): array {
    return \Drupal::database()->select(self::TABLE, 'm')->fields('m', ['id', 'proposal_id', 'event', 'audience', 'mode', 'status', 'attempts', 'created', 'changed', 'available'])->orderBy('id', 'DESC')->range(0, 100)->execute()->fetchAll(\Drupal\Core\Database\Statement\FetchAs::Associative);
  }
}
