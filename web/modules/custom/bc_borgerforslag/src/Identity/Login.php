<?php
namespace Drupal\bc_borgerforslag\Identity;
use Drupal\Core\Url;
final class Login {
  public static function url(Url $destination): string {
    if (IntegrationReadiness::environment() !== NULL) {
      return Url::fromRoute('bc_borgerforslag.nemlogin_start', [], ['query' => ['return' => $destination->toString()]])->toString();
    }
    return Url::fromRoute('user.login', [], ['query' => ['destination' => $destination->toString()]])->toString();
  }
}
