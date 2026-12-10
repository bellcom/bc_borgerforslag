<?php
namespace Drupal\bc_borgerforslag\Identity;
use Drupal\Core\Url;
final class Login {
  public static function url(Url $destination): string {
    if (IntegrationReadiness::environment() !== NULL && \Drupal::currentUser()->isAnonymous()) {
      return Url::fromRoute('bc_borgerforslag.nemlogin_start', [], ['query' => ['return' => $destination->toString()]])->toString();
    }
    return '';
  }
}
