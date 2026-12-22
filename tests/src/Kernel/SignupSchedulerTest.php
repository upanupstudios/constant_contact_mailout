<?php

namespace Drupal\Tests\constant_contact_mailout\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\constant_contact_mailout\ApiService;
use Drupal\constant_contact_mailout\SignupScheduler;
use Drupal\KernelTests\KernelTestBase;

/**
 * Tests the account limit queue of the signup scheduler.
 *
 * @group constant_contact_mailout
 * @coversDefaultClass \Drupal\constant_contact_mailout\SignupScheduler
 */
class SignupSchedulerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['field', 'constant_contact_mailout'];

  /**
   * The fake API.
   *
   * @var \Drupal\Tests\constant_contact_mailout\Kernel\FakeApiService
   */
  protected $api;

  /**
   * The fake clock.
   *
   * @var \Drupal\Tests\constant_contact_mailout\Kernel\FakeTime
   */
  protected $time;

  /**
   * The scheduler under test.
   *
   * @var \Drupal\constant_contact_mailout\SignupScheduler
   */
  protected $scheduler;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installSchema('constant_contact_mailout', [SignupScheduler::TABLE]);

    $connections = [];
    foreach (range(1, 6) as $i) {
      $connections["account_$i"] = [
        'id' => "account_$i",
        'name' => "Account $i",
        'lists' => [
          ['list_id' => 'l1', 'name' => "A$i list 1 2020"],
          ['list_id' => 'l2', 'name' => "A$i list 2 2021"],
          ['list_id' => 'l3', 'name' => "A$i list 3 2022"],
        ],
      ];
    }

    $this->config('constant_contact_mailout.settings')
      ->set('connections', $connections)
      ->save();

    $this->api = new FakeApiService();
    $this->time = new FakeTime(1000000);
    $this->scheduler = new SignupScheduler(
      $this->container->get('database'),
      $this->api,
      $this->container->get('config.factory'),
      $this->time,
      $this->container->get('lock'),
      $this->container->get('logger.factory'),
    );
  }

  /**
   * The example: six accounts in one submission, four sent, two queued.
   */
  public function testSixAccountsInOneSubmission() {
    $outcome = $this->scheduler->submit(' Visitor@Example.com ', [
      'account_1' => ['l1'],
      'account_2' => ['l2', 'l3'],
      'account_3' => ['l3'],
      'account_4' => ['l1', 'l2'],
      'account_5' => ['l2'],
      'account_6' => ['l3'],
    ], ['email' => 'Visitor@Example.com', 'first_name' => 'Pat']);

    $this->assertSame(['account_1', 'account_2', 'account_3', 'account_4'], $this->api->connections());
    $this->assertSame(['l2', 'l3'], $this->api->calls[1]['list_ids']);
    $this->assertSame('visitor@example.com', $this->api->calls[0]['data']['email']);
    $this->assertSame('Pat', $this->api->calls[0]['data']['first_name']);
    $this->assertSame(['A5 list 2 2021', 'A6 list 3 2022'], $outcome['queued']);
    $this->assertCount(6, $outcome['subscribed']);
    $this->assertSame([], $outcome['failed']);

    // Cron before the window has passed sends nothing.
    $this->time->advance(72 * 3600);
    $this->scheduler->processQueue();
    $this->assertCount(4, $this->api->calls);

    // Once the window has passed, both queued accounts are sent.
    $this->time->advance(3600 + 1);
    $this->scheduler->processQueue();
    $this->assertSame(['account_5', 'account_6'], array_slice($this->api->connections(), 4));
    $this->assertSame(0, $this->countRows('pending'));
  }

  /**
   * Queued accounts are released up to the limit per window.
   */
  public function testQueueReleasesFourPerWindow() {
    $this->setModuleSetting('signup_account_limit', 2);
    $lists = array_fill_keys(['account_1', 'account_2', 'account_3', 'account_4', 'account_5', 'account_6'], ['l1']);
    $this->scheduler->submit('a@example.com', $lists, ['email' => 'a@example.com']);
    $this->assertSame(['account_1', 'account_2'], $this->api->connections());

    $this->time->advance(73 * 3600 + 1);
    $this->scheduler->processQueue();
    $this->assertSame(['account_1', 'account_2', 'account_3', 'account_4'], $this->api->connections());

    $this->time->advance(73 * 3600 + 1);
    $this->scheduler->processQueue();
    $this->assertSame(['account_5', 'account_6'], array_slice($this->api->connections(), 4));
  }

  /**
   * A returning visitor within the window.
   */
  public function testReturningVisitorWithinWindow() {
    $this->scheduler->submit('a@example.com', array_fill_keys(['account_1', 'account_2', 'account_3', 'account_4'], ['l1']), ['email' => 'a@example.com']);
    $this->assertCount(4, $this->api->calls);

    // A day later, a new account is queued.
    $this->time->advance(86400);
    $outcome = $this->scheduler->submit('a@example.com', ['account_5' => ['l1']], ['email' => 'a@example.com']);
    $this->assertCount(4, $this->api->calls);
    $this->assertSame(['A5 list 1 2020'], $outcome['queued']);

    // Another list in the queued account is merged into the queued signup.
    $this->scheduler->submit('A@example.com', ['account_5' => ['l2']], ['email' => 'A@example.com']);
    $this->assertSame(1, $this->countRows('pending'));

    // Another list in an account already used is sent now, it does not count
    // again.
    $outcome = $this->scheduler->submit('a@example.com', ['account_2' => ['l3']], ['email' => 'a@example.com']);
    $this->assertSame('account_2', $this->api->calls[4]['connection_id']);
    $this->assertSame(['A2 list 3 2022'], $outcome['subscribed']);

    // The queued account is sent with both lists once the first signups fall
    // out of the window, counted from the first signup.
    $this->time->advance(72 * 3600 + 1);
    $this->scheduler->processQueue();
    $this->assertSame('account_5', $this->api->calls[5]['connection_id']);
    $this->assertSame(['l1', 'l2'], $this->api->calls[5]['list_ids']);
  }

  /**
   * A returning visitor after the window is sent straight away.
   */
  public function testReturningVisitorAfterWindow() {
    $this->scheduler->submit('a@example.com', array_fill_keys(['account_1', 'account_2', 'account_3', 'account_4'], ['l1']), ['email' => 'a@example.com']);

    $this->time->advance(73 * 3600 + 1);
    $outcome = $this->scheduler->submit('a@example.com', ['account_5' => ['l1']], ['email' => 'a@example.com']);
    $this->assertSame(['A5 list 1 2020'], $outcome['subscribed']);
    $this->assertSame([], $outcome['queued']);
  }

  /**
   * Constant Contact blocks the email below the limit.
   */
  public function testBlockedBelowLimit() {
    $this->api->responses['account_2'] = 'blocked';

    $outcome = $this->scheduler->submit('a@example.com', array_fill_keys(['account_1', 'account_2', 'account_3'], ['l1']), ['email' => 'a@example.com']);

    // No other new account is tried after the block.
    $this->assertSame(['account_1', 'account_2'], $this->api->connections());
    $this->assertSame(['A1 list 1 2020'], $outcome['subscribed']);
    $this->assertSame(['A2 list 1 2020', 'A3 list 1 2020'], $outcome['queued']);

    // Both wait for the full window.
    unset($this->api->responses['account_2']);
    $this->time->advance(72 * 3600);
    $this->scheduler->processQueue();
    $this->assertCount(2, $this->api->calls);

    $this->time->advance(3600);
    $this->scheduler->processQueue();
    $this->assertSame(['account_2', 'account_3'], array_slice($this->api->connections(), 2));
  }

  /**
   * Other errors are retried hourly and given up on after the attempts.
   */
  public function testErrorsGiveUpAfterAttempts() {
    $this->api->responses['account_1'] = 'error';

    $outcome = $this->scheduler->submit('a@example.com', ['account_1' => ['l1']], ['email' => 'a@example.com']);
    $this->assertSame(['A1 list 1 2020'], $outcome['queued']);

    $this->scheduler->processQueue();
    $this->assertCount(1, $this->api->calls);

    $this->time->advance(3600);
    $this->scheduler->processQueue();
    $this->time->advance(3600);
    $this->scheduler->processQueue();
    $this->assertCount(3, $this->api->calls);
    $this->assertSame(1, $this->countRows('failed'));

    $this->time->advance(3600);
    $this->scheduler->processQueue();
    $this->assertCount(3, $this->api->calls);
  }

  /**
   * No limit sends every account.
   */
  public function testNoLimit() {
    $this->setModuleSetting('signup_account_limit', 0);
    $accounts = ['account_1', 'account_2', 'account_3', 'account_4', 'account_5', 'account_6'];
    $this->scheduler->submit('a@example.com', array_fill_keys($accounts, ['l1']), ['email' => 'a@example.com']);
    $this->assertCount(6, $this->api->calls);
  }

  /**
   * The block is recognized from the API response.
   *
   * @covers \Drupal\constant_contact_mailout\ApiService::isBlockedResponse
   */
  public function testIsBlockedResponse() {
    $api = $this->container->get('constant_contact_mailout.api');

    $this->assertTrue($api->isBlockedResponse([
      ['error_key' => 'contacts.api.validation.error', 'error_message' => 'Email address is invalid.'],
    ]));
    $this->assertFalse($api->isBlockedResponse([
      ['error_key' => 'contacts.api.validation.error', 'error_message' => 'List memberships is required.'],
    ]));
    $this->assertFalse($api->isBlockedResponse([
      ['error_key' => 'unauthorized', 'error_message' => 'Unauthorized'],
    ]));
    $this->assertFalse($api->isBlockedResponse(NULL));
  }

  /**
   * Sets a module setting.
   */
  protected function setModuleSetting($name, $value) {
    $this->config('constant_contact_mailout.settings')->set($name, $value)->save();
  }

  /**
   * Counts signup rows by status.
   */
  protected function countRows($status) {
    return (int) $this->container->get('database')
      ->select(SignupScheduler::TABLE)
      ->condition('status', $status)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

}

/**
 * Records signups instead of calling Constant Contact.
 */
class FakeApiService extends ApiService {

  /**
   * The subscribe calls.
   *
   * @var array
   */
  public $calls = [];

  /**
   * Responses by connection id: blocked or error, success otherwise.
   *
   * @var array
   */
  public $responses = [];

  /**
   * No dependencies.
   */
  public function __construct() {}

  /**
   * {@inheritdoc}
   */
  public function subscribe($connection, $contact_list_ids, $data) {
    $this->calls[] = [
      'connection_id' => $connection['id'],
      'list_ids' => array_values($contact_list_ids),
      'data' => $data,
    ];
    $response = $this->responses[$connection['id']] ?? 'success';

    return [
      'success' => $response == 'success',
      'contact_list_names' => array_values($this->getContactListNames($connection, $contact_list_ids)),
      'errors' => $response == 'success' ? [] : ['Email address is invalid'],
      'blocked' => $response == 'blocked',
    ];
  }

  /**
   * Gets the connection ids called, in order.
   */
  public function connections() {
    return array_column($this->calls, 'connection_id');
  }

}

/**
 * A clock the test moves forward.
 */
class FakeTime implements TimeInterface {

  /**
   * The current time.
   *
   * @var int
   */
  protected $now;

  /**
   * Constructs a FakeTime object.
   */
  public function __construct($now) {
    $this->now = $now;
  }

  /**
   * Moves the clock forward.
   */
  public function advance($seconds) {
    $this->now += $seconds;
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestTime() {
    return $this->now;
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestMicroTime() {
    return (float) $this->now;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime() {
    return $this->now;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentMicroTime() {
    return (float) $this->now;
  }

}
