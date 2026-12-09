<?php

namespace Drupal\bc_borgerforslag\Controller;

use Drupal\bc_borgerforslag\ProposalStore;
use Drupal\bc_borgerforslag\ModerationActions;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/** Overview of proposals for municipal staff. */
final class ModerationController extends ControllerBase {

  public function __construct(protected ProposalStore $store) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('bc_borgerforslag.store'));
  }

  public function overview(): array {
    $request = \Drupal::request();
    $status = $request->query->get('status', 'all');
    $type = $request->query->get('type', 'all');
    $q = mb_substr(trim($request->query->get('q', '')), 0, 100);
    $statuses = ['all' => 'Alle statusser'] + ProposalStore::LABELS;
    if (!isset($statuses[$status])) {
      $status = 'all';
    }
    if (!in_array($type, ['all', 'person', 'organisation'], TRUE)) {
      $type = 'all';
    }
    $counts = array_fill_keys(array_keys(ProposalStore::LABELS), 0);
    $rows = [];
    foreach ($this->store->all(FALSE) as $row) {
      $counts[$row['status']] = ($counts[$row['status']] ?? 0) + 1;
      if (($status !== 'all' && $row['status'] !== $status) || ($type !== 'all' && $row['author_type'] !== $type)) {
        continue;
      }
      if ($q !== '' && !str_contains(mb_strtolower($row['title'] . ' ' . $row['author_name'] . ' #' . $row['id']), mb_strtolower($q))) {
        continue;
      }
      $rows[] = [
        'id' => $row['id'],
        'title' => $row['title'],
        'author_name' => $row['author_name'],
        'type' => $row['author_type'] === 'organisation' ? 'Virksomhed' : 'Borger',
        'status' => $row['status'],
        'status_label' => ProposalStore::LABELS[$row['status']],
        'votes' => $row['votes'],
        'threshold' => $row['threshold'],
        'created' => \Drupal::service('date.formatter')->format((int) $row['created'], 'custom', 'd.m.Y', 'Europe/Copenhagen'),
        'url' => Url::fromRoute('bc_borgerforslag.moderate', ['id' => $row['id']])->toString(),
        'operations' => ModerationActions::operations($row),
      ];
    }
    // Keep the newest order within each group, but surface unreviewed work first.
    usort($rows, static fn(array $a, array $b): int => (int) ($b['status'] === 'pending') <=> (int) ($a['status'] === 'pending'));
    $total = count($rows);
    $pager = \Drupal::service('pager.manager')->createPager($total, 20);
    $stats = [];
    foreach (['pending', 'active', 'reached', 'political', 'rejected', 'closed', 'adopted', 'declined'] as $key) {
      $stats[] = ['label' => ProposalStore::LABELS[$key], 'count' => $counts[$key], 'status' => $key, 'url' => Url::fromRoute('bc_borgerforslag.admin', [], ['query' => ['status' => $key]])->toString()];
    }
    $admin = $this->currentUser()->hasPermission('administer bc borgerforslag');
    return [
      '#theme' => 'bc_borgerforslag_admin_dashboard',
      '#stats' => $stats,
      '#rows' => array_slice($rows, $pager->getCurrentPage() * 20, 20),
      '#total' => $total,
      '#statuses' => $statuses,
      '#status' => $status,
      '#author_type' => $type,
      '#q' => $q,
      '#dashboard_url' => Url::fromRoute('bc_borgerforslag.admin')->toString(),
      '#settings_url' => $admin ? Url::fromRoute('bc_borgerforslag.settings')->toString() : '',
      '#export_url' => $admin ? Url::fromRoute('bc_borgerforslag.export')->toString() : '',
      '#pager' => ['#type' => 'pager'],
      '#attached' => ['library' => ['bc_borgerforslag/admin']],
      '#cache' => ['max-age' => 0],
    ];
  }
}
