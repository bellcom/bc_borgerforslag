<?php
namespace Drupal\bc_borgerforslag\Plugin\QueueWorker;

use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Queue\QueueWorkerBase;

/** Migrate pending legacy queue items into the durable notification outbox. */
#[QueueWorker(id: 'bc_borgerforslag_mail', title: new TranslatableMarkup('Borgerforslag legacy notifications'), cron: ['time' => 30])]
final class NotificationWorker extends QueueWorkerBase {
  public function processItem($data): void {
    // The old queue could only contain live messages, never demo messages.
    $service = \Drupal::service('bc_borgerforslag.notifications');
    if ($service->mode() === 'live') {
      $service->enqueue((int) $data['id'], (string) $data['event']);
    }
  }
}
