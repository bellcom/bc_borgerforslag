<?php

namespace Drupal\bc_borgerforslag;

use Drupal\Core\Url;

/** Available workflow operations, shared by the dashboard and the form. */
final class ModerationActions {

  public static function labels(string $status): array {
    $labels = [
      'active' => 'Godkend og offentliggør',
      'rejected' => 'Afvis forslag',
      'closed' => 'Afslut afstemning',
      'political' => 'Send til politisk behandling',
      'adopted' => 'Registrer som vedtaget',
      'declined' => 'Registrer som politisk afvist',
    ];
    $result = [];
    foreach (ProposalStore::TRANSITIONS[$status] ?? [] as $next) {
      $result[$next] = $labels[$next] ?? ProposalStore::LABELS[$next];
    }
    return $result;
  }

  public static function operations(array $row): array {
    $params = ['id' => $row['id']];
    $actions = self::labels($row['status']);
    $links = ['view' => ['title' => $actions ? 'Behandl' : 'Se forslag', 'url' => Url::fromRoute('bc_borgerforslag.moderate', $params)]];
    // Compact labels in the list; keep the full wording on the confirmation form.
    $short = ['active' => 'Godkend', 'rejected' => 'Afvis', 'closed' => 'Afslut', 'political' => 'Politisk behandling', 'adopted' => 'Vedtag', 'declined' => 'Politisk afvisning'];
    foreach ($actions as $next => $label) {
      $links[$next] = ['title' => $short[$next] ?? $label, 'url' => Url::fromRoute('bc_borgerforslag.moderate', $params, ['query' => ['action' => $next]])];
    }
    if (in_array($row['status'], ProposalStore::PUBLIC_STATUSES, TRUE)) {
      $links['public'] = ['title' => 'Se offentligt', 'url' => Url::fromRoute('bc_borgerforslag.detail', $params)];
    }
    return ['#type' => 'dropbutton', '#links' => $links, '#dropbutton_type' => 'small'];
  }
}
