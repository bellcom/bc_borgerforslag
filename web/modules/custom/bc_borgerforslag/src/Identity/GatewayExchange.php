<?php

namespace Drupal\bc_borgerforslag\Identity;

/** BC adapter for the two existing OS2web NemLog-in gateway protocols. */
final class GatewayExchange {

  public function exchange(array $options, string $token): array {
    $base = rtrim($options['idp_base_url'], '/');
    $params = ['token' => $token, 'mnemo' => $options['mnemo']];
    if ($options['provider'] === 'idp') {
      // Same SOAP operation and response contract as OS2web's Idp plugin.
      // No shared provider session and no modifications to upstream code.
      $context = stream_context_create([
        'ssl' => ['verify_peer' => TRUE, 'verify_peer_name' => TRUE, 'allow_self_signed' => FALSE],
        'http' => ['timeout' => 15, 'follow_location' => 0, 'max_redirects' => 0],
      ]);
      $client = new \SoapClient($base . '/service/loginservice.wsdl', [
        'stream_context' => $context,
        'connection_timeout' => 5,
        'exceptions' => TRUE,
        'trace' => FALSE,
        'cache_wsdl' => WSDL_CACHE_NONE,
      ]);
      $response = $client->LogIn($params);
      if (!is_object($response) || !is_object($response->LogInResult ?? NULL)) {
        throw new \RuntimeException('Gateway refused SOAP callback.');
      }
      $claims = get_object_vars($response->LogInResult);
    }
    elseif ($options['provider'] === IntegrationReadiness::PROVIDER) {
      $response = \Drupal::httpClient()->post($base . '/service/LoginService.php', [
        'form_params' => $params,
        'allow_redirects' => FALSE,
        'connect_timeout' => 5,
        'timeout' => 15,
        'http_errors' => TRUE,
        'verify' => TRUE,
      ]);
      if ($response->getStatusCode() !== 200) { throw new \RuntimeException('Gateway refused REST callback.'); }
      $body = $response->getBody()->read(65537);
      if (strlen($body) > 65536 || !$response->getBody()->eof()) { throw new \RuntimeException('Gateway response too large.'); }
      $claims = json_decode($body, TRUE, 16, JSON_THROW_ON_ERROR);
    }
    else {
      throw new \RuntimeException('Unsupported gateway provider.');
    }
    if (!is_array($claims)) { throw new \RuntimeException('Invalid gateway response.'); }
    // Only the two required identifiers pass through this boundary.
    // Malformed CVR values must not be interpreted as a private person.
    return array_intersect_key($claims, ['cpr' => TRUE, 'cvr' => TRUE]);
  }

}
