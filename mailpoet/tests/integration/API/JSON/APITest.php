<?php declare(strict_types = 1);

namespace MailPoet\Test\API\JSON;

use Codeception\Stub;
use Codeception\Stub\Expected;
use MailPoet\API\JSON\API as JSONAPI;
use MailPoet\API\JSON\Endpoint;
use MailPoet\API\JSON\ErrorHandler;
use MailPoet\API\JSON\Response;
use MailPoet\API\JSON\Response as APIResponse;
use MailPoet\API\JSON\SuccessResponse;
use MailPoet\API\JSON\v1\APITestNamespacedEndpointStubV1;
use MailPoet\API\JSON\v2\APITestNamespacedEndpointStubV2;
use MailPoet\Captcha\CaptchaConstants;
use MailPoet\Config\AccessControl;
use MailPoet\DI\ContainerConfigurator;
use MailPoet\DI\ContainerFactory;
use MailPoet\Entities\LogEntity;
use MailPoet\Logging\LoggerFactory;
use MailPoet\Logging\LogRepository;
use MailPoet\Settings\SettingsController;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Symfony\Component\DependencyInjection\Container;

require_once('APITestNamespacedEndpointStubV1.php');
require_once('APITestNamespacedEndpointStubV2.php');

class APITest extends \MailPoetTest {
  /** @var JSONAPI */
  public $api;
  public $wpUserId;
  /** @var Container */
  private $container;

  /** @var ErrorHandler */
  private $errorHandler;

  /** @var SettingsController */
  private $settings;

  /** @var LoggerFactory */
  private $loggerFactory;

  public function _before() {
    parent::_before();
    // create WP user
    $this->wpUserId = null;
    $wpUserId = wp_create_user('WP User', 'pass', 'wp_user@mailpoet.com');
    if (is_wp_error($wpUserId)) {
      // user already exists
      $this->wpUserId = email_exists('wp_user@mailpoet.com');
    } else {
      $this->wpUserId = $wpUserId;
    }
    $containerFactory = new ContainerFactory(new ContainerConfigurator());
    $this->container = $containerFactory->getConfiguredContainer();
    $this->container->autowire(APITestNamespacedEndpointStubV1::class)->setPublic(true);
    $this->container->autowire(APITestNamespacedEndpointStubV2::class)->setPublic(true);
    $this->container->compile();
    $this->errorHandler = $this->container->get(ErrorHandler::class);
    $this->settings = $this->container->get(SettingsController::class);
    $this->loggerFactory = $this->container->get(LoggerFactory::class);
    $this->api = new JSONAPI(
      $this->container,
      $this->container->get(AccessControl::class),
      $this->errorHandler,
      $this->settings,
      $this->loggerFactory,
      new WPFunctions
    );
  }

  public function testItCallsAPISetupAction() {
    $called = false;
    (new WPFunctions)->addAction(
      'mailpoet_api_setup',
      function($api) use (&$called) {
        $called = true;
        verify($api instanceof JSONAPI)->true();
      }
    );
    $wpStub = Stub::make(new WPFunctions, [
      'wpVerifyNonce' => asCallable(function() {
        return true;
      })]);
    $api = Stub::makeEmptyExcept(
      $this->api,
      'setupAjax',
      [
        'wp' => $wpStub,
        'processRoute' => Stub::makeEmpty(new SuccessResponse),
        'settings' => $this->container->get(SettingsController::class),
      ]
    );
    $api->setupAjax();
    verify($called)->true();
  }

  public function testGetTokenReturnsFreshNonceWithNoStoreHeader() {
    $wpStub = Stub::make(new WPFunctions, [
      'wpCreateNonce' => Expected::once(function($action) {
        verify($action)->equals('mailpoet_token');
        return 'fresh-token';
      }),
      'wpDie' => Expected::once(),
    ]);
    $api = Stub::makeEmptyExcept(
      $this->api,
      'getToken',
      ['wp' => $wpStub]
    );

    ob_start();
    $api->getToken();
    $output = ob_get_clean();

    $decoded = json_decode((string)$output, true);
    verify($decoded)->equals([
      'token' => 'fresh-token',
      'api_version' => JSONAPI::CURRENT_VERSION,
    ]);
  }

  public function testItCanAddEndpointNamespaces() {
    verify($this->api->getEndpointNamespaces())->arrayCount(1);

    $namespace = [
      'name' => 'MailPoet\\Dummy\\Name\\Space',
      'version' => 'v2',
    ];
    $this->api->addEndpointNamespace($namespace['name'], $namespace['version']);
    $namespaces = $this->api->getEndpointNamespaces();

    verify($namespaces)->arrayCount(2);
    verify($namespaces[$namespace['version']][0])->equals($namespace['name']);
  }

  public function testItReturns400ErrorWhenAPIVersionIsNotSpecified() {
    $data = [
      'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v1',
      'method' => 'test',
    ];

    $response = $this->api->setRequestData($data, Endpoint::TYPE_POST);
    verify($response->status)->equals(APIResponse::STATUS_BAD_REQUEST);
  }

  public function testItReturns400ErrorWhenInvalidDataTypeInEndpoint() {
    $data = [
      'endpoint' => ['a_p_i_test_namespaced_endpoint_stub_v1'],
      'method' => 'test',
    ];

    $response = $this->api->setRequestData($data, Endpoint::TYPE_POST);
    verify($response->status)->equals(APIResponse::STATUS_BAD_REQUEST);
  }

  public function testItReturns400ErrorWhenInvalidDataTypeInMethod() {
    $data = [
      'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v1',
      'method' => ['test'],
    ];

    $response = $this->api->setRequestData($data, Endpoint::TYPE_POST);
    verify($response->status)->equals(APIResponse::STATUS_BAD_REQUEST);
  }

  public function testItReturns400ErrorWhenInvalidDataTypeInToken() {
    $data = [
      'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v1',
      'method' => 'test',
      'token' => ['test'],
    ];

    $response = $this->api->setRequestData($data, Endpoint::TYPE_POST);
    verify($response->status)->equals(APIResponse::STATUS_BAD_REQUEST);
  }

  public function testItAcceptsAndProcessesAPIVersion() {
    $namespace = [
      'name' => 'MailPoet\API\JSON\v2',
      'version' => 'v2',
    ];
    $this->api->addEndpointNamespace($namespace['name'], $namespace['version']);

    $data = [
      'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v2',
      'api_version' => 'v2',
      'method' => 'test',
    ];
    $this->api->setRequestData($data, Endpoint::TYPE_POST);

    verify($this->api->getRequestedAPIVersion())->equals('v2');
    verify($this->api->getRequestedEndpointClass())->equals(
      'MailPoet\API\JSON\v2\APITestNamespacedEndpointStubV2'
    );
  }

  public function testItCallsAddedEndpoints() {
    $namespace = [
      'name' => 'MailPoet\API\JSON\v1',
      'version' => 'v1',
    ];
    $this->api->addEndpointNamespace($namespace['name'], $namespace['version']);

    $data = [
      'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v1',
      'method' => 'test',
      'api_version' => 'v1',
      'data' => ['test' => 'data'],
    ];
    $this->api->setRequestData($data, Endpoint::TYPE_POST);
    $response = $this->api->processRoute();

    verify($response->getData()['data'])->equals($data['data']);
  }

  public function testWoocommerceSettingsEndpointIsNotAvailable() {
    wp_set_current_user(1);
    $originalColor = get_option('woocommerce_email_base_color');
    $this->api->addEndpointNamespace('MailPoet\API\JSON\v1', 'v1');

    $this->api->setRequestData([
      'endpoint' => 'woocommerce_settings',
      'method' => 'set',
      'api_version' => 'v1',
      'data' => ['woocommerce_email_base_color' => '#123456'],
    ], Endpoint::TYPE_POST);
    $response = $this->api->processRoute();

    verify($response->status)->equals(Response::STATUS_BAD_REQUEST);
    verify(get_option('woocommerce_email_base_color'))->equals($originalColor);
  }

  public function testItConvertsExceptionToErrorResponse() {
    $namespace = [
      'name' => 'MailPoet\API\JSON\v1',
      'version' => 'v1',
    ];
    $this->api->addEndpointNamespace($namespace['name'], $namespace['version']);

    $data = [
      'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v1',
      'method' => 'testBadRequest',
      'api_version' => 'v1',
      'data' => ['test' => 'data'],
    ];
    $this->api->setRequestData($data, Endpoint::TYPE_POST);
    $response = $this->api->processRoute();

    verify($response->errors)->equals([['error' => 'key', 'message' => 'value']]);
  }

  public function testItCallsAddedEndpointsForSpecificAPIVersion() {
    $namespace = [
      'name' => 'MailPoet\API\JSON\v2',
      'version' => 'v2',
    ];
    $this->api->addEndpointNamespace($namespace['name'], $namespace['version']);

    $data = [
      'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v2',
      'api_version' => 'v2',
      'method' => 'testVersion',
    ];
    $this->api->setRequestData($data, Endpoint::TYPE_POST);
    $response = $this->api->processRoute();
    verify($response->getData()['data'])->equals($data['api_version']);
  }

  public function testItValidatesPermissionBeforeProcessingEndpointMethod() {
    $namespace = [
      'name' => 'MailPoet\API\JSON\v1',
      'version' => 'v1',
    ];
    $data = [
      'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v1',
      'method' => 'restricted',
      'api_version' => 'v1',
      'data' => ['test' => 'data'],
    ];
    $api = Stub::make(
      JSONAPI::class,
      [
        'container' => $this->container,
        'validatePermissions' => function($method, $permissions) use ($data) {
          verify($method)->equals($data['method']);
          verify($permissions)->equals(
            [
              'global' => AccessControl::NO_ACCESS_RESTRICTION,
              'methods' => [
                'test' => AccessControl::NO_ACCESS_RESTRICTION,
                'restricted' => AccessControl::PERMISSION_MANAGE_SETTINGS,
              ],
            ]
          );
          return true;
        },
      ]
    );
    $api->addEndpointNamespace($namespace['name'], $namespace['version']);
    $api->setRequestData($data, Endpoint::TYPE_POST);
    $response = $api->processRoute();
    verify($response->getData()['data'])->equals($data['data']);
  }

  public function testItReturnsForbiddenResponseWhenPermissionFailsValidation() {
    $namespace = [
      'name' => 'MailPoet\API\JSON\v1',
      'version' => 'v1',
    ];
    $data = [
      'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v1',
      'method' => 'restricted',
      'api_version' => 'v1',
      'data' => ['test' => 'data'],
    ];
    $accessControl = Stub::make(
      new AccessControl(),
      ['validatePermission' => false]
    );

    $api = new JSONAPI($this->container, $accessControl, $this->errorHandler, $this->settings, $this->loggerFactory, new WPFunctions);
    $api->addEndpointNamespace($namespace['name'], $namespace['version']);
    $api->setRequestData($data, Endpoint::TYPE_POST);
    $response = $api->processRoute();
    verify($response->status)->equals(Response::STATUS_FORBIDDEN);
  }

  public function testItValidatesGlobalPermission() {
    $permissions = [
      'global' => AccessControl::PERMISSION_MANAGE_SETTINGS,
    ];

    $accessControl = Stub::make(
      new AccessControl(),
      [
        'validatePermission' => Expected::once(function($cap) {
          verify($cap)->equals(AccessControl::PERMISSION_MANAGE_SETTINGS);
          return false;
        }),
      ]
    );

    $api = new JSONAPI($this->container, $accessControl, $this->errorHandler, $this->settings, $this->loggerFactory, new WPFunctions);
    verify($api->validatePermissions(null, $permissions))->false();

    $accessControl = Stub::make(
      new AccessControl(),
      [
        'validatePermission' => Expected::once(function($cap) {
          verify($cap)->equals(AccessControl::PERMISSION_MANAGE_SETTINGS);
          return true;
        }),
      ]
    );
    $api = new JSONAPI($this->container, $accessControl, $this->errorHandler, $this->settings, $this->loggerFactory, new WPFunctions);
    verify($api->validatePermissions(null, $permissions))->true();
  }

  public function testItValidatesEndpointMethodPermission() {
    $permissions = [
      'global' => null,
      'methods' => [
        'test' => AccessControl::PERMISSION_MANAGE_SETTINGS,
      ],
    ];

    $accessControl = Stub::make(
      new AccessControl(),
      [
        'validatePermission' => Expected::once(function($cap) {
          verify($cap)->equals(AccessControl::PERMISSION_MANAGE_SETTINGS);
          return false;
        }),
      ]
    );

    $api = new JSONAPI($this->container, $accessControl, $this->errorHandler, $this->settings, $this->loggerFactory, new WPFunctions);
    verify($api->validatePermissions('test', $permissions))->false();

    $accessControl = Stub::make(
      new AccessControl(),
      [
        'validatePermission' => Expected::once(function($cap) {
          verify($cap)->equals(AccessControl::PERMISSION_MANAGE_SETTINGS);
          return true;
        }),
      ]
    );

    $api = new JSONAPI($this->container, $accessControl, $this->errorHandler, $this->settings, $this->loggerFactory, new WPFunctions);
    verify($api->validatePermissions('test', $permissions))->true();
  }

  public function testItDoesNotDispatchMethodNamesWithMismatchedCasing() {
    // PHP resolves method names case-insensitively, so 'Restricted' would otherwise
    // invoke the stub's restricted() action while missing its method-specific
    // permission entry (keyed on the declared 'restricted') and falling back to the
    // laxer global permission. The dispatch guard requires the exact declared casing.
    $this->api->addEndpointNamespace('MailPoet\API\JSON\v1', 'v1');

    foreach (['Restricted', 'RESTRICTED', 'rEsTrIcTeD'] as $methodName) {
      $this->api->setRequestData([
        'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v1',
        'method' => $methodName,
        'api_version' => 'v1',
        'data' => ['test' => 'data'],
      ], Endpoint::TYPE_POST);
      $response = $this->api->processRoute();

      verify($response->status)->equals(Response::STATUS_BAD_REQUEST);
      verify($response->errors[0]['message'])->equals('Invalid API endpoint method.');
    }
  }

  public function testItThrowsExceptionWhenInvalidEndpointMethodIsCalled() {
    $namespace = [
      'name' => 'MailPoet\API\JSON\v2',
      'version' => 'v2',
    ];
    $this->api->addEndpointNamespace($namespace['name'], $namespace['version']);

    $data = [
      'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v2',
      'api_version' => 'v2',
      'method' => 'fakeMethod',
    ];
    $this->api->setRequestData($data, Endpoint::TYPE_POST);
    $response = $this->api->processRoute();

    verify($response->status)->equals(Response::STATUS_BAD_REQUEST);
    verify($response->errors[0]['message'])->equals('Invalid API endpoint method.');
  }

  public function testItDoesNotDispatchInheritedBaseEndpointHelpers() {
    // Response-builder helpers declared on the Endpoint base class must never be
    // reachable as API actions.
    $this->api->addEndpointNamespace('MailPoet\API\JSON\v1', 'v1');

    $baseHelperMethods = [
      'redirect_response',
      'success_response',
      'error_response',
      'bad_request',
      'is_method_allowed',
    ];

    foreach ($baseHelperMethods as $method) {
      $this->api->setRequestData([
        'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v1',
        'method' => $method,
        'api_version' => 'v1',
      ], Endpoint::TYPE_POST);
      $response = $this->api->processRoute();

      verify($response->status)->equals(Response::STATUS_BAD_REQUEST);
      verify($response->errors[0]['message'])->equals('Invalid API endpoint method.');
    }
  }

  public function testItDoesNotDispatchOverriddenBaseEndpointHelpers() {
    // The stub for v2 overrides successResponse(); the override must stay blocked.
    $this->api->addEndpointNamespace('MailPoet\API\JSON\v2', 'v2');
    $this->api->setRequestData([
      'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v2',
      'method' => 'success_response',
      'api_version' => 'v2',
    ], Endpoint::TYPE_POST);
    $response = $this->api->processRoute();

    verify($response->status)->equals(Response::STATUS_BAD_REQUEST);
    verify($response->errors[0]['message'])->equals('Invalid API endpoint method.');
  }

  public function testItDoesNotDispatchNonPublicEndpointMethods() {
    $this->api->addEndpointNamespace('MailPoet\API\JSON\v1', 'v1');
    $this->api->setRequestData([
      'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v1',
      'method' => 'private_helper',
      'api_version' => 'v1',
    ], Endpoint::TYPE_POST);
    $response = $this->api->processRoute();

    verify($response->status)->equals(Response::STATUS_BAD_REQUEST);
    verify($response->errors[0]['message'])->equals('Invalid API endpoint method.');
  }

  public function testItDoesNotDispatchMagicMethods() {
    $this->api->addEndpointNamespace('MailPoet\API\JSON\v1', 'v1');
    // Method names are camel-cased and PHP method names are case-insensitive, so
    // e.g. `___construct` resolves to the endpoint's public `__construct`.
    foreach (['__construct', '___construct', '__call', '__get'] as $method) {
      $this->api->setRequestData([
        'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v1',
        'method' => $method,
        'api_version' => 'v1',
        'data' => 'x',
      ], Endpoint::TYPE_POST);
      $response = $this->api->processRoute();

      verify($response->status)->equals(Response::STATUS_BAD_REQUEST);
      verify($response->errors[0]['message'])->equals('Invalid API endpoint method.');
    }
  }

  public function testItRejectsDispatchedMethodsThatDoNotReturnResponse() {
    $this->api->addEndpointNamespace('MailPoet\API\JSON\v1', 'v1');
    $this->api->setRequestData([
      'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v1',
      'method' => 'returns_array',
      'api_version' => 'v1',
    ], Endpoint::TYPE_POST);
    $response = $this->api->processRoute();

    verify($response->status)->equals(Response::STATUS_BAD_REQUEST);
    verify($response->errors[0]['message'])->equals('Invalid API endpoint method.');
  }

  public function testRedirectResponseValidatesTargetHostAgainstSite() {
    $endpoint = new APITestNamespacedEndpointStubV1();
    $wp = new WPFunctions();

    // An external host is rejected and falls back to the site home URL.
    $external = $endpoint->redirectResponse('https://evil.example.com/phish');
    verify($external->location)->equals($wp->homeUrl());

    // A same-site URL is preserved.
    $internal = $wp->homeUrl('/?mailpoet_router&endpoint=captcha');
    verify($endpoint->redirectResponse($internal)->location)->equals($internal);

    // A host explicitly allowed via WordPress' filter is preserved.
    $allowExternalHost = function ($hosts) {
      $hosts[] = 'allowed.example.com';
      return $hosts;
    };
    $wp->addFilter('allowed_redirect_hosts', $allowExternalHost);
    try {
      $allowed = $endpoint->redirectResponse('https://allowed.example.com/page');
      verify($allowed->location)->equals('https://allowed.example.com/page');
    } finally {
      $wp->removeFilter('allowed_redirect_hosts', $allowExternalHost);
    }
  }

  public function testItLogsExceptionToLogTable() {
    $this->settings->set('logging', 'everything');
    $namespace = [
      'name' => 'MailPoet\API\JSON\v1',
      'version' => 'v1',
    ];
    $this->api->addEndpointNamespace($namespace['name'], $namespace['version']);

    $data = [
      'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v1',
      'method' => 'testError',
      'api_version' => 'v1',
      'data' => ['test' => 'data'],
    ];
    $this->api->setRequestData($data, Endpoint::TYPE_POST);
    $response = $this->api->processRoute();

    /** @var LogRepository $logRepository */
    $logRepository = $this->container->get(LogRepository::class);
    $logs = $logRepository->findAll();
    verify($logs)->arrayCount(1);
    $log = reset($logs);
    $this->assertInstanceOf(LogEntity::class, $log);
    verify($log->getMessage())->stringContainsString('Some Error');
    verify($log->getName())->equals(LoggerFactory::TOPIC_API);
    $this->diContainer->get(SettingsController::class)->set('logging', 'errors');
  }

  public function testItLogsOnlyUnexpectedErrorsAtTheDefaultLevel() {
    $this->api->addEndpointNamespace('MailPoet\API\JSON\v1', 'v1');
    foreach (['testError', 'testErrorWithoutDetails', 'testBadRequest'] as $method) {
      $this->api->setRequestData([
        'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v1',
        'method' => $method,
        'api_version' => 'v1',
      ], Endpoint::TYPE_POST);
      $this->api->processRoute();
    }

    $logs = $this->diContainer->get(LogRepository::class)->findAll();
    verify(array_map(function (LogEntity $log) {
      return [$log->getRawMessage(), $log->getLevel()];
    }, $logs))->equals([
      ['An API request failed: Some Error', 400],
      ['An API request failed: Some broken state', 400],
    ]);
  }

  public function testItReturnsAGenericMessageForAnUnexpectedError() {
    $namespace = [
      'name' => 'MailPoet\API\JSON\v1',
      'version' => 'v1',
    ];
    $this->api->addEndpointNamespace($namespace['name'], $namespace['version']);

    $data = [
      'endpoint' => 'a_p_i_test_namespaced_endpoint_stub_v1',
      'method' => 'testError',
      'api_version' => 'v1',
      'data' => ['test' => 'data'],
    ];
    $this->api->setRequestData($data, Endpoint::TYPE_POST);
    $response = $this->api->processRoute();

    verify($response->status)->equals(Response::STATUS_BAD_REQUEST);
    verify($response->errors)->arrayContains(['error' => 'bad_request', 'message' => 'An unknown error occurred.']);
    verify(json_encode($response->errors))->stringNotContainsString('Some Error');
  }

  /**
   * @dataProvider subscribeTokenProvider
   */
  public function testSubscribeKeepsTheLoggedInUserOnlyWithAValidToken(?string $token, bool $keepsUser) {
    $adminId = $this->tester->createWordPressUser('api-subscribe-admin@example.com', 'administrator');
    wp_set_current_user($adminId);
    $this->settings->set('captcha.type', CaptchaConstants::TYPE_BUILTIN);
    $_POST = [
      'api_version' => 'v1',
      'endpoint' => 'subscribers',
      'method' => 'subscribe',
    ];
    if ($token !== null) {
      $_POST['token'] = $token === 'valid' ? wp_create_nonce('mailpoet_token') : $token;
    }

    $userIdInRoute = null;
    $api = $this->getMockBuilder(JSONAPI::class)
      ->setConstructorArgs([$this->container, $this->container->get(AccessControl::class), $this->errorHandler, $this->settings, $this->loggerFactory, new WPFunctions])
      ->onlyMethods(['processRoute'])
      ->getMock();
    $api->method('processRoute')->willReturnCallback(function () use (&$userIdInRoute) {
      $userIdInRoute = get_current_user_id();
      return Stub::makeEmpty(SuccessResponse::class);
    });

    try {
      $api->setupAjax();
    } finally {
      $_POST = [];
      wp_set_current_user(0);
    }

    $this->assertSame($keepsUser ? $adminId : 0, $userIdInRoute);
  }

  public static function subscribeTokenProvider(): array {
    return [
      'valid token keeps the user' => ['valid', true],
      'invalid token runs as a logged-out visitor' => ['invalid', false],
      'no token runs as a logged-out visitor' => [null, false],
    ];
  }

  public function _after() {
    parent::_after();
    require_once ABSPATH . 'wp-admin/includes/user.php';
    wp_delete_user($this->wpUserId);
  }
}
