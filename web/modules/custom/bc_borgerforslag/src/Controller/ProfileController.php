<?php

namespace Drupal\bc_borgerforslag\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Staff self-service profile using Drupal's standard account form. */
final class ProfileController extends ControllerBase {

  public function edit(): array {
    $current = $this->currentUser();
    if (!$current->isAuthenticated() || (!$current->hasPermission('moderate bc borgerforslag') && !$current->hasPermission('administer bc borgerforslag'))) {
      throw new AccessDeniedHttpException();
    }
    $account = $this->entityTypeManager()->getStorage('user')->load($current->id());
    if (!$account || !$account->access('update', $current)) {
      throw new AccessDeniedHttpException();
    }
    // Never accept a target user ID from a URL or submitted values.
    return $this->entityFormBuilder()->getForm($account, 'default');
  }

}
