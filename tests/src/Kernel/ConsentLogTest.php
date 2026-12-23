<?php

namespace Drupal\Tests\constant_contact_mailout\Kernel;

use Drupal\block\Entity\Block;
use Drupal\constant_contact_mailout\ApiService;
use Drupal\constant_contact_mailout\ConsentLog;
use Drupal\constant_contact_mailout\Form\ConsentRecordsForm;
use Drupal\constant_contact_mailout\Form\SubscribeBlockForm;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the record of what each subscribe form submission opted into.
 *
 * @group constant_contact_mailout
 */
#[RunTestsInSeparateProcesses]
class ConsentLogTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'block',
    'constant_contact_mailout',
  ];

  /**
   * The consent log.
   *
   * @var \Drupal\constant_contact_mailout\ConsentLog
   */
  protected $consentLog;

  /**
   * The fake API service.
   *
   * @var \Drupal\Tests\constant_contact_mailout\Kernel\ConsentFakeApiService
   */
  protected $api;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installSchema('constant_contact_mailout', ['constant_contact_mailout_signup']);

    $this->config('constant_contact_mailout.settings')
      ->set('connections', [
        'conn1' => [
          'id' => 'conn1',
          'name' => 'City',
          'lists' => [
            ['list_id' => 'aaa', 'name' => 'Water System - A'],
            ['list_id' => 'bbb', 'name' => 'Water System - B'],
            ['list_id' => 'ccc', 'name' => 'Water System - C'],
          ],
        ],
      ])
      // No flood limit, every test submits from the same address.
      ->set('signup_flood_threshold', 0)
      ->save();

    $this->api = new ConsentFakeApiService(
      $this->container->get('config.factory'),
      $this->container->get('logger.factory'),
      $this->container->get('messenger'),
    );
    $this->container->set('constant_contact_mailout.api', $this->api);
    $this->consentLog = $this->container->get('constant_contact_mailout.consent_log');
  }

  /**
   * Reads the records, oldest first.
   */
  protected function records(): array {
    return array_reverse($this->consentLog->query()->execute()->fetchAll());
  }

  /**
   * Submits the subscribe form of a block that shows three lists.
   *
   * @param string $email
   *   The email address.
   * @param string[] $ticked
   *   The ticked contact list ids.
   */
  protected function submitForm($email, array $ticked): void {
    if (!Block::load('water')) {
      Block::create([
        'id' => 'water',
        'plugin' => 'constant_contact_mailout_subscribe_block',
        'theme' => 'stark',
        'settings' => [
          'label' => 'Subscribe to Water Outages',
          'subscription' => 'select',
          'fields' => ['email' => 'email'],
          'contact_list_ids' => ['conn1:aaa' => 'conn1:aaa', 'conn1:bbb' => 'conn1:bbb', 'conn1:ccc' => 'conn1:ccc'],
          'show_contact_lists' => TRUE,
        ],
      ])->save();
    }

    $boxes = array_fill_keys(['conn1:aaa', 'conn1:bbb', 'conn1:ccc'], 0);

    foreach ($ticked as $id) {
      $boxes[$id] = $id;
    }

    $form_state = new FormState();
    $form_state->setValues([
      'machine_name' => 'water',
      'subscription' => 'select',
      'email' => $email,
      'contact_list_ids-general' => $boxes,
    ]);

    $form = [];
    SubscribeBlockForm::create($this->container)->submitFormCallback($form, $form_state);
  }

  /**
   * The table is created on first use when no update created it.
   */
  public function testTableIsCreatedOnFirstUse() {
    $schema = $this->container->get('database')->schema();
    $this->assertFalse($schema->tableExists(ConsentLog::TABLE));

    $id = $this->consentLog->record('a@example.com', ['conn1:aaa']);

    $this->assertTrue($schema->tableExists(ConsentLog::TABLE));
    $this->assertSame(1, $id);
  }

  /**
   * A submission records only the ticked lists, by id and by name.
   */
  public function testFormRecordsTheTickedLists() {
    $this->submitForm('Resident@Example.com', ['conn1:bbb']);

    $records = $this->records();
    $this->assertCount(1, $records);
    $this->assertSame('Resident@Example.com', $records[0]->email);
    $this->assertSame(['conn1:bbb'], ConsentLog::listIds($records[0]));
    $this->assertSame(['Water System - B'], ConsentLog::listLabels($records[0]));
    $this->assertSame('water', $records[0]->block_id);
    $this->assertSame('Subscribe to Water Outages', $records[0]->block_label);
    $this->assertSame(ConsentLog::STATUS_SUBSCRIBED, $records[0]->status);
    $this->assertNull($records[0]->error);
    $this->assertEqualsWithDelta(time(), (int) $records[0]->created, 120);

    // What was sent to Constant Contact is what was recorded.
    $this->assertSame([['bbb']], $this->api->calls);
  }

  /**
   * Each submission adds a record, an earlier one is never overwritten.
   */
  public function testEverySubmissionAddsARecord() {
    $this->submitForm('resident@example.com', ['conn1:aaa']);
    $this->submitForm('resident@example.com', ['conn1:aaa', 'conn1:ccc']);

    $records = $this->records();
    $this->assertCount(2, $records);
    $this->assertSame(['conn1:aaa'], ConsentLog::listIds($records[0]));
    $this->assertSame(['conn1:aaa', 'conn1:ccc'], ConsentLog::listIds($records[1]));
  }

  /**
   * A refused signup still leaves a record.
   *
   * The scheduler retries it from the queue, so it is recorded as queued, and
   * as failed once the scheduler gives up on it straight away.
   */
  public function testRefusedSignupIsRecorded() {
    $this->api->succeed = FALSE;
    $this->submitForm('resident@example.com', ['conn1:aaa']);

    $records = $this->records();
    $this->assertCount(1, $records);
    $this->assertSame(['conn1:aaa'], ConsentLog::listIds($records[0]));
    $this->assertSame(ConsentLog::STATUS_QUEUED, $records[0]->status);
    $this->assertStringContainsString('Water System - A', $records[0]->error);

    $this->config('constant_contact_mailout.settings')->set('signup_max_attempts', 1)->save();
    $this->submitForm('other@example.com', ['conn1:bbb']);

    $records = $this->records();
    $this->assertCount(2, $records);
    $this->assertSame(ConsentLog::STATUS_FAILED, $records[1]->status);
    $this->assertStringContainsString('Water System - B', $records[1]->error);
  }

  /**
   * A submission with nothing ticked is rejected and leaves no record.
   */
  public function testNothingTickedLeavesNoRecord() {
    $this->submitForm('resident@example.com', []);

    $this->assertFalse($this->container->get('database')->schema()->tableExists(ConsentLog::TABLE));
    $this->assertSame([], $this->api->calls);
  }

  /**
   * Outcomes map to subscribed, queued and failed.
   */
  public function testOutcomeStatus() {
    $cases = [
      ConsentLog::STATUS_SUBSCRIBED => ['subscribed' => ['A']],
      ConsentLog::STATUS_QUEUED => ['subscribed' => ['A'], 'queued' => ['B']],
      ConsentLog::STATUS_FAILED => ['subscribed' => ['A'], 'queued' => ['B'], 'failed' => ['C']],
    ];

    foreach ($cases as $status => $outcome) {
      $id = $this->consentLog->record('a@example.com', ['conn1:aaa']);
      $this->consentLog->setResult($id, $outcome);
      $record = $this->consentLog->query()->condition('c.id', $id)->execute()->fetchObject();
      $this->assertSame($status, $record->status);
    }

    // Nothing sent at all counts as failed.
    $id = $this->consentLog->record('a@example.com', ['conn1:aaa']);
    $this->consentLog->setResult($id, []);
    $this->assertSame(ConsentLog::STATUS_FAILED, $this->consentLog->query()->condition('c.id', $id)->execute()->fetchObject()->status);
  }

  /**
   * The search matches part of an address and treats wildcards literally.
   */
  public function testSearchByEmail() {
    $this->consentLog->record('first@example.com', ['conn1:aaa']);
    $this->consentLog->record('second@example.org', ['conn1:aaa']);
    $this->consentLog->record('under_score@example.org', ['conn1:aaa']);

    $this->assertCount(3, $this->consentLog->query()->execute()->fetchAll());
    $this->assertCount(1, $this->consentLog->query('example.com')->execute()->fetchAll());
    $this->assertCount(1, $this->consentLog->query('r_s')->execute()->fetchAll());
    $this->assertCount(0, $this->consentLog->query('%')->execute()->fetchAll());
  }

  /**
   * A list the stored connections do not know keeps its id as its label.
   */
  public function testUnknownListFallsBackToItsId() {
    $id = $this->consentLog->record('a@example.com', ['conn1:zzz', 'conn1:new'], [], ['conn1:new' => 'Board - New']);
    $record = $this->consentLog->query()->condition('c.id', $id)->execute()->fetchObject();

    $this->assertSame(['conn1:zzz', 'Board - New'], ConsentLog::listLabels($record));
  }

  /**
   * The report and its export are closed to anyone without the permission.
   */
  public function testReportNeedsThePermission() {
    $access_manager = $this->container->get('access_manager');

    foreach (['constant_contact_mailout.consent_records', 'constant_contact_mailout.consent_records_export'] as $route) {
      $this->assertFalse($access_manager->checkNamedRoute($route, [], new AnonymousUserSession()));
    }

    $permissions = $this->container->get('user.permissions')->getPermissions();
    $this->assertTrue($permissions['view constant_contact_mailout consent records']['restrict access']);
  }

  /**
   * The export writes one line per record and defuses spreadsheet formulas.
   */
  public function testCsvExport() {
    $id = $this->consentLog->record('=cmd@example.com', ['conn1:aaa', 'conn1:bbb'], ['block_label' => 'Subscribe', 'path' => '/water']);
    $this->consentLog->setResult($id, ['subscribed' => ['Water System - A', 'Water System - B']]);

    $form = ConsentRecordsForm::create($this->container);
    $response = $form->export();

    ob_start();
    $response->sendContent();
    $lines = explode("\n", trim(ob_get_clean()));

    $this->assertCount(2, $lines);
    $this->assertStringContainsString("'=cmd@example.com", $lines[1]);
    $this->assertStringContainsString('"Water System - A; Water System - B"', $lines[1]);
    $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    $this->assertSame("'-1", $form->csvCell('-1'));
    $this->assertSame('plain@example.com', $form->csvCell('plain@example.com'));
  }

}

/**
 * Records signups instead of calling Constant Contact.
 */
class ConsentFakeApiService extends ApiService {

  /**
   * The contact list ids of each subscribe call.
   *
   * @var array
   */
  public $calls = [];

  /**
   * Whether Constant Contact accepts the signup.
   *
   * @var bool
   */
  public $succeed = TRUE;

  /**
   * {@inheritdoc}
   */
  public function subscribe($connection, $contact_list_ids, $data) {
    $this->calls[] = array_values($contact_list_ids);

    return [
      'success' => $this->succeed,
      'contact_list_names' => array_values($this->getContactListNames($connection, $contact_list_ids)),
      'errors' => $this->succeed ? [] : ['Email address is invalid'],
      'blocked' => FALSE,
    ];
  }

}
