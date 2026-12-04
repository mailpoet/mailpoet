<?php declare(strict_types = 1);

namespace MailPoet\Test\Automation\Integrations\MailPoet\SubjectTransformers;

use MailPoet\Automation\Engine\Control\StepHandler;
use MailPoet\Automation\Engine\Control\TriggerHandler;
use MailPoet\Automation\Engine\Data\AutomationRun;
use MailPoet\Automation\Engine\Data\NextStep;
use MailPoet\Automation\Engine\Data\Step;
use MailPoet\Automation\Engine\Data\StepRunArgs;
use MailPoet\Automation\Engine\Data\Subject;
use MailPoet\Automation\Engine\Data\SubjectEntry;
use MailPoet\Automation\Engine\Registry;
use MailPoet\Automation\Engine\Storage\AutomationRunStorage;
use MailPoet\Automation\Integrations\MailPoet\Payloads\SubscriberPayload;
use MailPoet\Automation\Integrations\MailPoet\Subjects\SubscriberSubject;
use MailPoet\Automation\Integrations\MailPoet\SubjectTransformers\OrderSubjectToSubscriberSubjectTransformer;
use MailPoet\Automation\Integrations\WooCommerce\Subjects\OrderSubject;
use MailPoet\Automation\Integrations\WooCommerce\Triggers\Orders\OrderStatusChangedTrigger;
use MailPoet\Test\Automation\Stubs\TestAction;
use MailPoet\Test\DataFactories\Subscriber;

require_once __DIR__ . '/../../../Stubs/TestAction.php';

/**
 * @group woo
 */
class OrderSubjectToSubscriberSubjectTransformerTest extends \MailPoetTest {

  /** @var AutomationRunStorage */
  private $automationRunStorage;

  /** @var Registry */
  private $registry;

  /** @var TriggerHandler */
  private $triggerHandler;

  /** @var StepHandler */
  private $stepHandler;

  /** @var mixed */
  private $expectedSubscriberSubjectEntry = null;

  public function _before() {
    $this->automationRunStorage = $this->diContainer->get(AutomationRunStorage::class);
    $this->registry = $this->diContainer->get(Registry::class);
    $this->stepHandler = $this->diContainer->get(StepHandler::class);
    $this->triggerHandler = $this->diContainer->get(TriggerHandler::class);
    $this->triggerHandler->initialize();
    $this->expectedSubscriberSubjectEntry = null;
  }

  public function testItTransformsAnOrderSubjectToASubscriberSubject() {
    $testAction = new TestAction();
    $testAction->setSubjectKeys(SubscriberSubject::KEY);
    $testAction->setCallback(function(StepRunArgs $args) {
      $this->expectedSubscriberSubjectEntry = $args->getSingleSubjectEntry(SubscriberSubject::KEY);
    });
    $this->registry->addAction($testAction);

    /** @var OrderStatusChangedTrigger $orderChangeTrigger */
    $orderChangeTrigger = $this->diContainer->get(OrderStatusChangedTrigger::class);

    $steps = [
      new Step('trigger', Step::TYPE_TRIGGER, $orderChangeTrigger->getKey(), [
        'from' => 'any',
        'to' => 'any',
      ], [new NextStep('action')]),
      new Step('action', Step::TYPE_ACTION, $testAction->getKey(), [], []),
    ];
    $automation = $this->tester->createAutomation('test', ...$steps);

    /**
     * We need to register the hooks ourselves because the active automation has been created too late
     * and the trigger does not listen to it.
     **/
    $orderChangeTrigger->registerHooks();

    $this->assertEmpty($this->automationRunStorage->getAutomationRunsForAutomation($automation));
    $billingAddress = md5(uniqid()) . '@example.com';
    $order = $this->tester->createWooCommerceOrder([
      'customer_id' => 1,
      'status' => 'pending',
      'billing_email' => $billingAddress,
    ]);

    // Lets make a status change.
    $order->set_status('completed');
    $order->save();

    $runs = $this->automationRunStorage->getAutomationRunsForAutomation($automation);
    $run = current($runs);
    $this->assertInstanceOf(AutomationRun::class, $run);

    // Lets execute the action step.
    $this->stepHandler->handle([
      'automation_run_id' => $run->getId(),
      'step_id' => 'action',
    ]);

    $this->assertInstanceOf(SubjectEntry::class, $this->expectedSubscriberSubjectEntry);
    $subject = $this->expectedSubscriberSubjectEntry->getSubject();
    $payload = $this->expectedSubscriberSubjectEntry->getPayload();
    $this->assertInstanceOf(SubscriberSubject::class, $subject);
    $this->assertInstanceOf(SubscriberPayload::class, $payload);
    $this->assertSame($billingAddress, $payload->getEmail());
  }

  public function testItDoesNotTransformGuestOrderWithoutBillingEmailToZeroWpUserSubscriber() {
    (new Subscriber())->withWpUserId(0)->create();

    $order = new \WC_Order();
    $order->save();

    /** @var OrderSubjectToSubscriberSubjectTransformer $transformer */
    $transformer = $this->diContainer->get(OrderSubjectToSubscriberSubjectTransformer::class);

    $this->assertNull($transformer->transform(new Subject(OrderSubject::KEY, ['order_id' => $order->get_id()])));
  }

  public function testItKeepsNamesOfExistingSubscriber() {
    $email = md5(uniqid()) . '@example.com';
    $subscriber = (new Subscriber())->withEmail($email)->withFirstName('Jane')->withLastName('Doe')->create();
    $order = $this->tester->createWooCommerceOrder(['billing_email' => $email]);
    $order->set_billing_first_name('Anna');
    $order->set_billing_last_name('Smith');
    $order->save();

    /** @var OrderSubjectToSubscriberSubjectTransformer $transformer */
    $transformer = $this->diContainer->get(OrderSubjectToSubscriberSubjectTransformer::class);
    $subject = $transformer->transform(new Subject(OrderSubject::KEY, ['order_id' => $order->get_id()]));

    $this->assertInstanceOf(Subject::class, $subject);
    $this->assertSame(['subscriber_id' => $subscriber->getId()], $subject->getArgs());
    $this->entityManager->refresh($subscriber);
    $this->assertSame('Jane', $subscriber->getFirstName());
    $this->assertSame('Doe', $subscriber->getLastName());
  }

  public function _after() {
    parent::_after();
    $this->expectedSubscriberSubjectEntry = null;
  }
}
