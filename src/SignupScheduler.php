<?php

namespace Drupal\constant_contact_mailout;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;

/**
 * Spreads an email's signups across Constant Contact accounts over time.
 *
 * Constant Contact blocks an email address that signs up to too many
 * different Constant Contact accounts in a short period, reporting the signup
 * as "Email address is invalid". The limit counts accounts, not contact lists,
 * and includes accounts outside this site.
 *
 * Every signup is stored per email and connection (account). A signup is sent
 * immediately when its account was already used within the window, or while
 * the email has fewer accounts than the limit within the window. Otherwise it
 * stays pending and cron sends it once a slot frees up. A signup Constant
 * Contact blocks anyway, for example because of accounts outside this site,
 * is held back for a full window.
 */
class SignupScheduler {

  /**
   * The signup table.
   */
  const TABLE = 'constant_contact_mailout_signup';

  /**
   * Default number of different accounts per email within the window.
   */
  const DEFAULT_ACCOUNT_LIMIT = 4;

  /**
   * Default window in hours, Constant Contact's 72 hours plus a margin.
   */
  const DEFAULT_WINDOW_HOURS = 73;

  /**
   * Default failed attempts before a signup is given up on.
   */
  const DEFAULT_MAX_ATTEMPTS = 3;

  /**
   * Default emails processed per cron run.
   */
  const DEFAULT_CRON_BATCH_SIZE = 25;

  /**
   * Delay before retrying a signup that failed for a reason other than a block.
   */
  const ERROR_RETRY_DELAY = 3600;

  /**
   * How long sent rows are kept beyond the window, for the admin overview.
   */
  const SENT_RETENTION = 604800;

  /**
   * How long failed rows are kept, for the admin overview.
   */
  const FAILED_RETENTION = 2592000;

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The API service.
   *
   * @var \Drupal\constant_contact_mailout\ApiService
   */
  protected $api;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected $time;

  /**
   * The lock backend.
   *
   * @var \Drupal\Core\Lock\LockBackendInterface
   */
  protected $lock;

  /**
   * The logger channel.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * Constructs a SignupScheduler object.
   */
  public function __construct(Connection $database, ApiService $api, ConfigFactoryInterface $config_factory, TimeInterface $time, LockBackendInterface $lock, LoggerChannelFactoryInterface $logger_factory) {
    $this->database = $database;
    $this->api = $api;
    $this->configFactory = $config_factory;
    $this->time = $time;
    $this->lock = $lock;
    $this->logger = $logger_factory->get('constant_contact_mailout');
  }

  /**
   * Normalizes an email address so the same address is always one key.
   *
   * @param string $email
   *   The email address.
   *
   * @return string
   *   The trimmed, lowercase email address.
   */
  public static function normalizeEmail($email) {
    return mb_strtolower(trim((string) $email));
  }

  /**
   * Gets the number of different accounts allowed per email, 0 for no limit.
   */
  public function getAccountLimit() {
    return $this->getSetting('signup_account_limit', self::DEFAULT_ACCOUNT_LIMIT);
  }

  /**
   * Gets the window in seconds.
   */
  public function getWindow() {
    return $this->getSetting('signup_window_hours', self::DEFAULT_WINDOW_HOURS) * 3600;
  }

  /**
   * Gets the failed attempts before a signup is given up on.
   */
  public function getMaxAttempts() {
    return max(1, $this->getSetting('signup_max_attempts', self::DEFAULT_MAX_ATTEMPTS));
  }

  /**
   * Gets an integer setting, falling back to the default when unset.
   */
  protected function getSetting($name, $default) {
    $value = $this->configFactory->get('constant_contact_mailout.settings')->get($name);

    return ($value === NULL || $value === '') ? $default : (int) $value;
  }

  /**
   * Subscribes an email to contact lists across connections.
   *
   * Queues every selection, then sends what the account limit allows now.
   *
   * @param string $email
   *   The email address.
   * @param array $connection_lists
   *   Contact list ids keyed by connection id, in priority order.
   * @param array $data
   *   The submitted values, first_name and last_name are used when present.
   *
   * @return array
   *   The outcome, contact list names keyed by:
   *   - subscribed: sent to Constant Contact now, including earlier queued
   *     signups for this email that a slot was free for.
   *   - queued: held back, cron sends them later.
   *   - failed: could not be subscribed and will not be retried.
   */
  public function submit($email, array $connection_lists, array $data) {
    $email = self::normalizeEmail($email);
    $outcome = ['subscribed' => [], 'queued' => [], 'failed' => []];
    $lock_name = $this->getLockName($email);

    // Serialize submissions and cron for the same email, otherwise both could
    // count the same free slot.
    if (!$this->lock->acquire($lock_name) && ($this->lock->wait($lock_name, 10) || !$this->lock->acquire($lock_name))) {
      foreach ($connection_lists as $connection_id => $list_ids) {
        $outcome['failed'] = array_merge($outcome['failed'], $this->getListNames($connection_id, $list_ids));
      }

      $this->logger->error('Constant Contact: Could not subscribe @email_address, another signup for this email is still being processed.', [
        '@email_address' => $email,
      ]);

      return $outcome;
    }

    try {
      $ids = [];

      foreach ($connection_lists as $connection_id => $list_ids) {
        $ids[] = $this->enqueue($email, $connection_id, $list_ids, $data);
      }

      $rows = $this->processLocked($email);

      // Only this submission's own selections are reported. Older queued
      // signups sent in this run were reported when they were submitted.
      $map = [
        'sent' => 'subscribed',
        'pending' => 'queued',
        'failed' => 'failed',
      ];

      foreach ($map as $status => $key) {
        foreach ($rows[$status] as $row) {
          if (in_array($row->id, $ids)) {
            $outcome[$key] = array_merge($outcome[$key], $this->getListNames($row->connection_id, $row->list_ids));
          }
        }
      }
    }
    finally {
      $this->lock->release($lock_name);
    }

    return array_map('array_values', array_map('array_unique', $outcome));
  }

  /**
   * Sends the queued signups that are due, called from cron.
   *
   * @return int
   *   The number of emails processed.
   */
  public function processQueue() {
    $now = $this->time->getRequestTime();
    $batch_size = $this->getSetting('signup_cron_batch_size', self::DEFAULT_CRON_BATCH_SIZE);

    $query = $this->database->select(self::TABLE, 's')
      ->fields('s', ['email'])
      ->condition('status', 'pending')
      ->condition('retry_after', $now, '<=')
      ->groupBy('email');
    $query->addExpression('MIN(created)', 'first_created');
    $query->orderBy('first_created');
    $query->range(0, $batch_size);

    $emails = $query->execute()->fetchCol();
    $processed = 0;

    foreach ($emails as $email) {
      if ($this->process($email) !== NULL) {
        $processed++;
      }
    }

    $this->prune();

    return $processed;
  }

  /**
   * Sends an email's due signups.
   *
   * @param string $email
   *   The email address.
   *
   * @return array|null
   *   The rows by status as returned by processLocked(), NULL when the email
   *   is being processed elsewhere.
   */
  public function process($email) {
    $email = self::normalizeEmail($email);
    $lock_name = $this->getLockName($email);

    if (!$this->lock->acquire($lock_name)) {
      return NULL;
    }

    try {
      return $this->processLocked($email);
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Makes signups due now and processes their emails, for the admin overview.
   *
   * Failed signups are reset to pending with no attempts. The account limit
   * still applies, a signup beyond it would be blocked anyway.
   *
   * @param array $ids
   *   The signup ids.
   */
  public function retry(array $ids) {
    if (empty($ids)) {
      return;
    }

    $this->database->update(self::TABLE)
      ->fields([
        'status' => 'pending',
        'attempts' => 0,
        'retry_after' => 0,
        'changed' => $this->time->getRequestTime(),
      ])
      ->condition('id', $ids, 'IN')
      ->condition('status', ['pending', 'failed'], 'IN')
      ->execute();

    $emails = $this->database->select(self::TABLE, 's')
      ->fields('s', ['email'])
      ->condition('id', $ids, 'IN')
      ->distinct()
      ->execute()
      ->fetchCol();

    foreach ($emails as $email) {
      $this->process($email);
    }
  }

  /**
   * Deletes signups, for the admin overview.
   *
   * @param array $ids
   *   The signup ids.
   */
  public function delete(array $ids) {
    if (!empty($ids)) {
      $this->database->delete(self::TABLE)
        ->condition('id', $ids, 'IN')
        ->execute();
    }
  }

  /**
   * Adds a selection to the email's pending signup for the connection.
   *
   * @return int
   *   The signup id.
   */
  protected function enqueue($email, $connection_id, array $list_ids, array $data) {
    $now = $this->time->getRequestTime();
    $list_ids = array_values(array_unique(array_map('strval', $list_ids)));

    $existing = $this->database->select(self::TABLE, 's')
      ->fields('s', ['id', 'list_ids'])
      ->condition('email', $email)
      ->condition('connection_id', $connection_id)
      ->condition('status', 'pending')
      ->orderBy('id')
      ->range(0, 1)
      ->execute()
      ->fetchObject();

    $fields = [
      'first_name' => array_key_exists('first_name', $data) ? (string) $data['first_name'] : NULL,
      'last_name' => array_key_exists('last_name', $data) ? (string) $data['last_name'] : NULL,
      'changed' => $now,
    ];

    if ($existing) {
      // One pending signup per account, merge the lists into it. It keeps its
      // place in the queue.
      $merged = array_values(array_unique(array_merge(json_decode($existing->list_ids, TRUE) ?: [], $list_ids)));
      $fields['list_ids'] = json_encode($merged);

      $this->database->update(self::TABLE)
        ->fields($fields)
        ->condition('id', $existing->id)
        ->execute();

      return (int) $existing->id;
    }

    return (int) $this->database->insert(self::TABLE)
      ->fields($fields + [
        'email' => $email,
        'connection_id' => $connection_id,
        'list_ids' => json_encode($list_ids),
        'status' => 'pending',
        'created' => $now,
      ])
      ->execute();
  }

  /**
   * Sends an email's due signups, the caller holds the email's lock.
   *
   * Pending signups are sent oldest first. A signup to an account already used
   * within the window is always sent, it does not count again. Any other
   * signup is sent only while there is a free slot. Signups without a slot are
   * held until the oldest account in the window falls out of it.
   *
   * @param string $email
   *   The normalized email address.
   *
   * @return array
   *   The email's signup rows keyed by their status after processing: sent
   *   (sent in this run), failed (given up on in this run) and pending.
   */
  protected function processLocked($email) {
    $now = $this->time->getRequestTime();
    $window = $this->getWindow();
    $limit = $this->getAccountLimit();
    $max_attempts = $this->getMaxAttempts();

    // Accounts used within the window, with when each was first used in it.
    $query = $this->database->select(self::TABLE, 's')
      ->fields('s', ['connection_id'])
      ->condition('email', $email)
      ->condition('status', 'sent')
      ->condition('sent', $now - $window, '>')
      ->groupBy('connection_id');
    $query->addExpression('MIN(sent)', 'first_sent');
    $used = $query->execute()->fetchAllKeyed();

    $pending = $this->database->select(self::TABLE, 's')
      ->fields('s')
      ->condition('email', $email)
      ->condition('status', 'pending')
      ->orderBy('created')
      ->orderBy('id')
      ->execute()
      ->fetchAll();

    $rows = ['sent' => [], 'failed' => [], 'pending' => []];
    $blocked = FALSE;
    $waiting = [];

    foreach ($pending as $row) {
      $row->list_ids = json_decode($row->list_ids, TRUE) ?: [];
      $is_used = array_key_exists($row->connection_id, $used);
      $has_slot = $limit <= 0 || count($used) < $limit;

      if ($row->retry_after > $now || (!$is_used && ($blocked || !$has_slot))) {
        if (!$is_used && $row->retry_after <= $now) {
          $waiting[] = $row;
        }

        $rows['pending'][] = $row;
        continue;
      }

      $connection = $this->getConnection($row->connection_id);

      if (empty($connection)) {
        $this->fail($row, 'The connection no longer exists.');
        $rows['failed'][] = $row;
        continue;
      }

      $result = $this->api->subscribe($connection, $row->list_ids, $this->getData($row));

      if (!empty($result['success'])) {
        $this->database->update(self::TABLE)
          ->fields([
            'status' => 'sent',
            'sent' => $now,
            'changed' => $now,
            'retry_after' => 0,
            'last_error' => NULL,
          ])
          ->condition('id', $row->id)
          ->execute();

        if (!$is_used) {
          $used[$row->connection_id] = $now;
        }

        $rows['sent'][] = $row;
        continue;
      }

      $error = implode('. ', $result['errors'] ?? []);
      $row->attempts++;

      if (!empty($result['blocked'])) {
        // Constant Contact is blocking the email, likely because of accounts
        // outside this site. Do not try other new accounts now, every one of
        // them would be blocked as well.
        $blocked = TRUE;
        $row->retry_after = $now + $window;
      }
      else {
        $row->retry_after = $now + self::ERROR_RETRY_DELAY;
      }

      if ($row->attempts >= $max_attempts) {
        $this->fail($row, $error);
        $rows['failed'][] = $row;
        continue;
      }

      $this->database->update(self::TABLE)
        ->fields([
          'attempts' => $row->attempts,
          'retry_after' => $row->retry_after,
          'last_error' => $error,
          'changed' => $now,
        ])
        ->condition('id', $row->id)
        ->execute();

      $rows['pending'][] = $row;
    }

    // Hold the signups that had no slot until one frees up, so cron does not
    // pick this email again on every run before then.
    if (!empty($waiting)) {
      if ($blocked) {
        $retry_after = $now + $window;
      }
      else {
        $retry_after = empty($used) ? $now : min($used) + $window;
      }

      foreach ($waiting as $row) {
        $row->retry_after = $retry_after;
      }

      $this->database->update(self::TABLE)
        ->fields(['retry_after' => $retry_after])
        ->condition('id', array_map(function ($row) {
          return $row->id;
        }, $waiting), 'IN')
        ->execute();

      $this->logger->notice('Constant Contact: Queued the @email_address email for @count account(s) until @date, it reached the limit of @limit accounts within the window.', [
        '@email_address' => $email,
        '@count' => count($waiting),
        '@date' => date('Y-m-d H:i', $retry_after),
        '@limit' => $limit,
      ]);
    }

    return $rows;
  }

  /**
   * Marks a signup as failed, it will not be retried.
   */
  protected function fail($row, $error) {
    $this->database->update(self::TABLE)
      ->fields([
        'status' => 'failed',
        'attempts' => $row->attempts,
        'last_error' => $error,
        'changed' => $this->time->getRequestTime(),
      ])
      ->condition('id', $row->id)
      ->execute();

    $this->logger->error('Constant Contact: Gave up subscribing @email_address to the @connection_id connection after @attempts attempt(s). @error', [
      '@email_address' => $row->email,
      '@connection_id' => $row->connection_id,
      '@attempts' => $row->attempts,
      '@error' => $error,
    ]);
  }

  /**
   * Deletes sent and failed rows that are no longer needed.
   *
   * Sent rows must outlive the window, they are what accounts are counted on.
   */
  protected function prune() {
    $now = $this->time->getRequestTime();

    $this->database->delete(self::TABLE)
      ->condition('status', 'sent')
      ->condition('sent', $now - $this->getWindow() - self::SENT_RETENTION, '<')
      ->execute();

    $this->database->delete(self::TABLE)
      ->condition('status', 'failed')
      ->condition('changed', $now - self::FAILED_RETENTION, '<')
      ->execute();
  }

  /**
   * Gets a connection, read fresh as access tokens rotate when refreshed.
   */
  protected function getConnection($connection_id) {
    $connections = $this->configFactory->get('constant_contact_mailout.settings')->get('connections') ?: [];

    return $connections[$connection_id] ?? NULL;
  }

  /**
   * Gets contact list names for display.
   */
  protected function getListNames($connection_id, array $list_ids) {
    $connection = $this->getConnection($connection_id);

    if (empty($connection)) {
      return array_values($list_ids);
    }

    return array_values($this->api->getContactListNames($connection, $list_ids));
  }

  /**
   * Rebuilds the submitted values for ApiService::subscribe().
   */
  protected function getData($row) {
    $data = ['email' => $row->email];

    if ($row->first_name !== NULL) {
      $data['first_name'] = $row->first_name;
    }

    if ($row->last_name !== NULL) {
      $data['last_name'] = $row->last_name;
    }

    return $data;
  }

  /**
   * Gets the lock name for an email.
   */
  protected function getLockName($email) {
    return 'constant_contact_mailout_signup:' . hash('sha256', $email);
  }

}
