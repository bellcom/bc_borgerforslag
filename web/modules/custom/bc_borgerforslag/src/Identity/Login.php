<?php
namespace Drupal\bc_borgerforslag\Identity;
use Drupal\Core\Url;
final class Login {
  public static function url(Url $destination): string {
    if (IntegrationReadiness::liveAllowed()) {
      return Url::fromRoute('os2web_nemlogin.login', [], ['query' => ['destination' => $destination->toString()]])->toString();
    }
    return Url::fromRoute('user.login', [], ['query' => ['destination' => $destination->toString()]])->toString();
  }
}
