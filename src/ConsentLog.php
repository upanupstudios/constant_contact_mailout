<?php

namespace Drupal\constant_contact_mailout;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;

/**
 * Keeps the record of what each subscribe form submission opted into.
 *
 * Constant Contact only knows a contact's current lists. This is the site's
 * own record of the email address given, the lists ticked and when, written
 * before the signup is sent so it exists whatever Constant Contact answers.
 */
class ConsentLog {

  const TABLE = 'constant_contact_mailout_consent';

  const STATUS_SUBMITTED = 'submitted';
  const STATUS_SUBSCRIBED = 'subscribed';
  const STATUS_QUEUED = 'queued';
  const STATUS_FAILED = 'failed';

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected $time;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The logger channel.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * {@inheritdoc}
   */
  public function __construct(Connection $database, TimeInterface $time, ConfigFactoryInterface $config_factory, LoggerChannelFactoryInterface $logger_factory) {
    $this->database = $database;
    $this->time = $time;
    $this->configFactory = $config_factory;
    $this->logger = $logger_factory->get('constant_contact_mailout');
  }

  /**
   * The table definition, for hook_schema() and for creating it when missing.
   *
   * @return array
   *   A Schema API table definition.
   */
  public static function schemaDefinition() {
    return [
      'description' => 'One row per subscribe form submission: the email address, the contact lists it opted into and when. Rows are only added, never changed after the result is stored.',
      'fields' => [
        'id' => [
          'type' => 'serial',
          'unsigned' => TRUE,
          'not null' => TRUE,
        ],
        'created' => [
          'description' => 'When the form was submitted (Unix timestamp, UTC).',
          'type' => 'int',
          'not null' => TRUE,
          'default' => 0,
        ],
        'email' => [
          'description' => 'The email address as entered.',
          'type' => 'varchar',
          'length' => 254,
          'not null' => TRUE,
        ],
        'lists' => [
          'description' => 'JSON: the contact lists opted into, each with its id and its name at the time.',
          'type' => 'text',
          'size' => 'medium',
          'not null' => TRUE,
        ],
        'block_id' => [
          'description' => 'Machine name of the subscribe block.',
          'type' => 'varchar',
          'length' => 255,
          'not null' => TRUE,
          'default' => '',
        ],
        'block_label' => [
          'description' => 'Title of the subscribe block at the time.',
          'type' => 'varchar',
          'length' => 255,
          'not null' => TRUE,
          'default' => '',
        ],
        'path' => [
          'description' => 'Path of the page the form was submitted from.',
          'type' => 'varchar',
          'length' => 255,
          'not null' => TRUE,
          'default' => '',
        ],
        'status' => [
          'description' => 'submitted (no answer stored), subscribed, queued or failed.',
          'type' => 'varchar',
          'length' => 16,
          'not null' => TRUE,
          'default' => 'submitted',
        ],
        'error' => [
          'description' => 'Which lists were queued or could not be subscribed.',
          'type' => 'text',
          'not null' => FALSE,
        ],
      ],
      'primary key' => ['id'],
      'indexes' => [
        'created' => ['created'],
        'email' => ['email'],
      ],
    ];
  }

  /**
   * Creates the table when it does not exist.
   *
   * The update that creates it does not run on a database whose module schema
   * is already past its number, so the table is also created on first use.
   *
   * @return bool
   *   Whether the table exists now.
   */
  public function ensureTable() {
    try {
      $schema = $this->database->schema();

      if (!$schema->tableExists(self::TABLE)) {
        $schema->createTable(self::TABLE, self::schemaDefinition());
      }

      return TRUE;
    }
    catch (\Throwable $e) {
      // Another request may have created it in the meantime.
      return $this->database->schema()->tableExists(self::TABLE);
    }
  }

  /**
   * Records a submission.
   *
   * Never throws: a problem with the record must not stop the signup. It is
   * logged instead, without the email address.
   *
   * @param string $email
   *   The email address as entered.
   * @param string[] $contact_list_ids
   *   The lists opted into, each as "connection_id:list_id".
   * @param array $source
   *   Where it came from: block_id, block_label and path.
   * @param string[] $list_names
   *   Names for lists the stored connections do not know yet, keyed by
   *   "connection_id:list_id".
   *
   * @return int|null
   *   The record id, or NULL when it could not be stored.
   */
  public function record($email, array $contact_list_ids, array $source = [], array $list_names = []) {
    try {
      $this->ensureTable();
      $names = $list_names + $this->getListNames();
      $lists = [];

      foreach (array_values(array_unique($contact_list_ids)) as $contact_list_id) {
        $lists[] = [
          'id' => $contact_list_id,
          'name' => $names[$contact_list_id] ?? '',
        ];
      }

      return (int) $this->database->insert(self::TABLE)
        ->fields([
          'created' => $this->time->getRequestTime(),
          'email' => mb_substr(trim((string) $email), 0, 254),
          'lists' => json_encode($lists),
          'block_id' => mb_substr((string) ($source['block_id'] ?? ''), 0, 255),
          'block_label' => mb_substr((string) ($source['block_label'] ?? ''), 0, 255),
          'path' => mb_substr((string) ($source['path'] ?? ''), 0, 255),
          'status' => self::STATUS_SUBMITTED,
        ])
        ->execute();
    }
    catch (\Throwable $e) {
      $this->logger->error('Constant Contact: The subscription consent record could not be stored (@type: @message).', [
        '@type' => get_class($e),
        '@message' => $e->getMessage(),
      ]);

      return NULL;
    }
  }

  /**
   * Stores the outcome of a recorded submission.
   *
   * @param int|null $id
   *   The record id from record().
   * @param array $outcome
   *   What SignupScheduler::submit() returned: contact list names keyed by
   *   subscribed, queued and failed.
   */
  public function setResult($id, array $outcome) {
    if (empty($id)) {
      return;
    }

    $outcome += ['subscribed' => [], 'queued' => [], 'failed' => []];
    $detail = [];

    if (!empty($outcome['failed'])) {
      $status = self::STATUS_FAILED;
      $detail[] = 'Not subscribed: ' . implode(', ', $outcome['failed']);
    }
    elseif (!empty($outcome['queued'])) {
      $status = self::STATUS_QUEUED;
    }
    elseif (!empty($outcome['subscribed'])) {
      $status = self::STATUS_SUBSCRIBED;
    }
    else {
      // Nothing was sent, for example every connection was removed.
      $status = self::STATUS_FAILED;
      $detail[] = 'Nothing could be sent';
    }

    if (!empty($outcome['queued'])) {
      $detail[] = 'Queued: ' . implode(', ', $outcome['queued']);
    }

    try {
      $this->database->update(self::TABLE)
        ->fields([
          'status' => $status,
          'error' => !empty($detail) ? implode('. ', $detail) : NULL,
        ])
        ->condition('id', $id)
        ->execute();
    }
    catch (\Throwable $e) {
      $this->logger->error('Constant Contact: The result of subscription consent record @id could not be stored (@type: @message).', [
        '@id' => $id,
        '@type' => get_class($e),
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Builds the query the report and the export share.
   *
   * @param string $email
   *   Optional: only records whose email address contains this text.
   *
   * @return \Drupal\Core\Database\Query\SelectInterface
   *   The query, newest first.
   */
  public function query($email = '') {
    $query = $this->database->select(self::TABLE, 'c')
      ->fields('c')
      ->orderBy('c.created', 'DESC')
      ->orderBy('c.id', 'DESC');

    $email = trim((string) $email);

    if ($email !== '') {
      $query->condition('c.email', '%' . $this->database->escapeLike($email) . '%', 'LIKE');
    }

    return $query;
  }

  /**
   * Whether the table is there to read, creating it when it is missing.
   */
  public function isReady() {
    return $this->ensureTable();
  }

  /**
   * The lists of a record as names, falling back to the id.
   *
   * @param object $record
   *   A row of the table.
   *
   * @return string[]
   *   The list names.
   */
  public static function listLabels($record) {
    $labels = [];

    foreach ((array) json_decode((string) $record->lists, TRUE) as $list) {
      $labels[] = !empty($list['name']) ? $list['name'] : ($list['id'] ?? '');
    }

    return $labels;
  }

  /**
   * The list ids of a record.
   *
   * @param object $record
   *   A row of the table.
   *
   * @return string[]
   *   The ids, each as "connection_id:list_id".
   */
  public static function listIds($record) {
    return array_column((array) json_decode((string) $record->lists, TRUE), 'id');
  }

  /**
   * The names of the contact lists stored with the connections.
   *
   * @return string[]
   *   Names keyed by "connection_id:list_id".
   */
  protected function getListNames() {
    $names = [];
    $connections = $this->configFactory->get('constant_contact_mailout.settings')->get('connections') ?: [];

    foreach ($connections as $connection) {
      if (empty($connection['id']) || empty($connection['lists'])) {
        continue;
      }

      foreach ($connection['lists'] as $list) {
        if (!empty($list['list_id'])) {
          $names[$connection['id'] . ':' . $list['list_id']] = $list['name'] ?? '';
        }
      }
    }

    return $names;
  }

}
