<?php

namespace Drupal\bc_borgerforslag\Controller;

use Drupal\bc_borgerforslag\Identity\AccountProvisioner;
use Drupal\bc_borgerforslag\Identity\IntegrationReadiness;
use Drupal\bc_borgerforslag\Identity\NemloginSession;
use Drupal\bc_borgerforslag\Identity\Os2Identity;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Routing\LocalRedirectResponse;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Isolated orchestration of the existing Bellcom REST gateway contract.
 * Do not use the upstream controller's shared claim/session state.
 */
final class NemloginController extends ControllerBase {

  public static function returnPath(mixed $path): string {
    return is_string($path) && preg_match('~^/borgerforslag(?:/(?:opret|mine|[0-9]+))?$~D', $path) ? $path : '/borgerforslag/mine';
  }

  public function start(Request $request): TrustedRedirectResponse {
    if (IntegrationReadiness::environment() === NULL || !$this->currentUser()->isAnonymous()) {
      throw new AccessDeniedHttpException();
    }
    $options = IntegrationReadiness::providerOptions();
    $request->query->remove('destination');
    $state = bin2hex(random_bytes(32));
    NemloginSession::clear();
    $request->getSession()->set(NemloginSession::PENDING, ['state' => $state, 'issued' => time(), 'environment' => IntegrationReadiness::environment(), 'provider' => hash('sha256', serialize($options)), 'return' => self::returnPath($request->query->get('return'))]);
    $forward = Url::fromRoute('bc_borgerforslag.nemlogin_callback', ['state' => $state], ['absolute' => TRUE])->toString();
    $url = rtrim($options['idp_base_url'], '/') . '/nemlogin.php?' . http_build_query(['mnemo' => $options['mnemo'], 'forward' => $forward], '', '&', PHP_QUERY_RFC3986);
    return $this->privateRedirect(new TrustedRedirectResponse($url));
  }

  public function callback(Request $request, string $state): LocalRedirectResponse|TrustedRedirectResponse {
    if (IntegrationReadiness::environment() === NULL || !$this->currentUser()->isAnonymous()) {
      throw new AccessDeniedHttpException();
    }
    // The core redirect subscriber must not use a supplied destination.
    $request->query->remove('destination');
    $session = $request->getSession();
    $pending = $session->get(NemloginSession::PENDING);
    if (!is_array($pending) || !is_string($pending['state'] ?? NULL) || !hash_equals($pending['state'], $state) || !is_int($pending['issued'] ?? NULL) || time() < $pending['issued'] || time() - $pending['issued'] >= NemloginSession::TTL) {
      throw new AccessDeniedHttpException();
    }
    // Consume state before exchange. A second callback cannot create a session.
    $session->remove(NemloginSession::PENDING);
    // Persist the consumed nonce separately from the browser session to
    // prevent concurrent requests using the same pending login state.
    $lock = \Drupal::lock();
    $lockName = 'bc_borgerforslag.callback.' . hash('sha256', $state);
    if (!$lock->acquire($lockName, 30)) {
      throw new AccessDeniedHttpException();
    }
    try {
      $used = \Drupal::keyValueExpirable('bc_borgerforslag.callback');
      if ($used->has(hash('sha256', $state))) {
        throw new AccessDeniedHttpException();
      }
      $used->setWithExpire(hash('sha256', $state), TRUE, NemloginSession::TTL);
    }
    finally {
      $lock->release($lockName);
    }
    $options = IntegrationReadiness::providerOptions();
    if (($pending['environment'] ?? NULL) !== IntegrationReadiness::environment() || ($pending['provider'] ?? NULL) !== hash('sha256', serialize($options))) {
      throw new AccessDeniedHttpException();
    }
    try {
      $token = $request->query->get('token');
      $mnemo = $request->query->get('mnemo');
      if (!is_string($token) || $token === '' || strlen($token) > 4096 || !is_string($mnemo) || !hash_equals((string) $options['mnemo'], $mnemo)) {
        throw new \RuntimeException('Invalid gateway callback.');
      }
      $base = rtrim($options['idp_base_url'], '/');
      $claims = (new \Drupal\bc_borgerforslag\Identity\GatewayExchange())->exchange($options, $token);
      $identity = (new Os2Identity())->verifyClaims($claims);
      if ($identity !== NULL) {
        $identity['register_verified'] = TRUE;
      }
      elseif (IntegrationReadiness::environment() === 'test') {
        $type = NemloginSession::claimType($claims);
        if ($type === NULL) { throw new \RuntimeException('Missing identity.'); }
        $id = $type === 'person' ? str_replace('-', '', $claims['cpr']) : $claims['cvr'];
        $subject = NemloginSession::subject($type, $id, 'test');
        unset($id);
        if (!IntegrationReadiness::testSubjectAllowed($type, $subject)) {
          throw new \RuntimeException('Test identity not approved.');
        }
        $identity = ['type' => $type, 'subject' => $subject, 'environment' => 'test',
          'name' => $type === 'person' ? 'Borger' : 'Virksomhed', 'register_verified' => FALSE];
      }
      unset($claims, $token);
      if (!$identity) { throw new \RuntimeException('Register verification failed.'); }
      $account = (new AccountProvisioner())->account($identity);
      user_login_finalize($account);
      NemloginSession::bind((int) $account->id(), $identity);
      if ($identity['environment'] === 'test') {
        \Drupal::state()->set('bc_borgerforslag.demo_used', TRUE);
        $this->messenger()->addStatus(($identity['register_verified'] ?? FALSE)
          ? 'MitID-login gennemført. Registeropslag gennemført.'
          : 'Du er logget ind med MitID.');
      }
      $return = \Drupal\bc_borgerforslag\Identity\PrivacyNotice::accepted()
        ? Url::fromUserInput(self::returnPath($pending['return'] ?? NULL), ['absolute' => TRUE])->toString()
        : Url::fromRoute('bc_borgerforslag.citizen_profile', [], ['absolute' => TRUE])->toString();
      // Same gateway-side logout used by the existing Bellcom provider.
      // The short-lived Drupal participation session remains active.
      return $this->privateRedirect(new TrustedRedirectResponse($base . '/nemlogout.php?' . http_build_query(['RelayState' => $return], '', '&', PHP_QUERY_RFC3986)));
    }
    catch (\Throwable) {
      NemloginSession::clear();
      \Drupal::logger('bc_borgerforslag')->warning('NemLog-in eller registerverifikation kunne ikke gennemføres.');
      $this->messenger()->addError('Login kunne ikke gennemføres. Prøv igen, eller kontakt kommunen.');
      return $this->privateRedirect(new LocalRedirectResponse(Url::fromRoute('bc_borgerforslag.overview')->toString()));
    }
  }

  private function privateRedirect(LocalRedirectResponse|TrustedRedirectResponse $response): LocalRedirectResponse|TrustedRedirectResponse {
    $response->headers->set('Cache-Control', 'no-store, private');
    $response->headers->set('Referrer-Policy', 'no-referrer');
    return $response;
  }
}
