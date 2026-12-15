<?php declare(strict_types = 1);

namespace MailPoet\API\JSON\v1;

use MailPoet\API\JSON\Endpoint as APIEndpoint;
use MailPoet\Config\AccessControl;
use MailPoet\InvalidStateException;
use MailPoet\UnexpectedValueException;

class APITestNamespacedEndpointStubV1 extends APIEndpoint {
  public $permissions = [
    'global' => AccessControl::NO_ACCESS_RESTRICTION,
    'methods' => [
      'test' => AccessControl::NO_ACCESS_RESTRICTION,
      'restricted' => AccessControl::PERMISSION_MANAGE_SETTINGS,
    ],
  ];

  public function test($data) {
    return $this->successResponse($data);
  }

  public function testBadRequest($data) {
    throw UnexpectedValueException::create()->withErrors(['key' => 'value']);
  }

  public function restricted($data) {
    return $this->successResponse($data);
  }

  public function testErrorWithoutDetails($data) {
    throw new InvalidStateException('Some broken state');
  }

  public function testError($data) {
    throw new \Exception('Some Error');
  }

  public function returnsArray($data) {
    return ['not' => 'a response'];
  }

  /** @phpstan-ignore method.unused (dispatch-rejection fixture for testItDoesNotDispatchNonPublicEndpointMethods) */
  private function privateHelper($data) {
    return $this->successResponse($data);
  }
}
