<?php

namespace Drupal\constant_contact_mailout\Form;

use Drupal\constant_contact_mailout\SignupScheduler;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Database\Query\TableSortExtender;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists queued and recent signups, and processes or deletes them.
 */
class AdminSignupQueueForm extends FormBase {

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The signup scheduler.
   *
   * @var \Drupal\constant_contact_mailout\SignupScheduler
   */
  protected $signupScheduler;

  /**
   * The date formatter.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  protected $dateFormatter;

  /**
   * Constructs an AdminSignupQueueForm object.
   */
  public function __construct(Connection $database, SignupScheduler $signup_scheduler, DateFormatterInterface $date_formatter) {
    $this->database = $database;
    $this->signupScheduler = $signup_scheduler;
    $this->dateFormatter = $date_formatter;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('database'),
      $container->get('constant_contact_mailout.signup_scheduler'),
      $container->get('date.formatter'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'constant_contact_mailout_signup_queue';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $statuses = [
      'pending' => $this->t('Pending'),
      'failed' => $this->t('Failed'),
      'sent' => $this->t('Sent'),
    ];
    $status = $this->getRequest()->query->get('status', 'pending');
    $status = array_key_exists($status, $statuses) ? $status : 'pending';

    $form['help'] = [
      '#markup' => '<p>' . $this->t('Signups held back because the email reached the limit of @limit Constant Contact accounts within @hours hours, or because Constant Contact blocked them. Cron sends pending signups once a slot frees up. Sent signups are kept while they count towards the limit.', [
        '@limit' => $this->signupScheduler->getAccountLimit(),
        '@hours' => $this->signupScheduler->getWindow() / 3600,
      ]) . '</p>',
    ];

    // Use the theme's own tab markup so these look like other admin tabs.
    $tabs = [];
    foreach ($statuses as $key => $label) {
      $tabs[$key] = [
        '#theme' => 'menu_local_task',
        '#link' => [
          'title' => $label,
          'url' => Url::fromRoute('constant_contact_mailout.signup_queue', [], ['query' => ['status' => $key]]),
        ],
        '#active' => $key == $status,
      ];
    }

    $form['status'] = [
      '#theme' => 'menu_local_tasks',
      '#secondary' => $tabs,
    ];

    $header = [
      'email' => ['data' => $this->t('Email'), 'field' => 'email'],
      'connection' => ['data' => $this->t('Account'), 'field' => 'connection_id'],
      'lists' => $this->t('Contact lists'),
      'created' => ['data' => $this->t('Submitted'), 'field' => 'created', 'sort' => 'asc'],
      'next' => ['data' => $status == 'sent' ? $this->t('Sent') : $this->t('Not before'), 'field' => $status == 'sent' ? 'sent' : 'retry_after'],
      'attempts' => $this->t('Failed attempts'),
      'error' => $this->t('Last error'),
    ];

    $query = $this->database->select(SignupScheduler::TABLE, 's')
      ->extend(PagerSelectExtender::class)
      ->extend(TableSortExtender::class);
    $query->fields('s')
      ->condition('status', $status)
      ->limit(50)
      ->orderByHeader($header);
    $rows = $query->execute()->fetchAll();

    $connections = $this->configFactory()->get('constant_contact_mailout.settings')->get('connections') ?: [];
    $options = [];

    foreach ($rows as $row) {
      $connection = $connections[$row->connection_id] ?? NULL;
      $list_ids = json_decode($row->list_ids, TRUE) ?: [];
      $list_names = $list_ids;

      if (!empty($connection['lists'])) {
        foreach ($connection['lists'] as $list) {
          $key = array_search($list['list_id'], $list_ids);

          if ($key !== FALSE) {
            $list_names[$key] = $list['name'];
          }
        }
      }

      $next = $status == 'sent' ? $row->sent : $row->retry_after;

      $options[$row->id] = [
        'email' => $row->email,
        'connection' => $connection['name'] ?? $row->connection_id,
        'lists' => implode(', ', $list_names),
        'created' => $this->dateFormatter->format($row->created, 'short'),
        'next' => $next ? $this->dateFormatter->format($next, 'short') : $this->t('Next cron run'),
        'attempts' => $row->attempts,
        'error' => $row->last_error ?? '',
      ];
    }

    $form['signups'] = [
      '#type' => 'tableselect',
      '#header' => $header,
      '#options' => $options,
      '#empty' => $this->t('No signups.'),
    ];

    $form['pager'] = ['#type' => 'pager'];

    if ($status != 'sent') {
      $form['actions'] = ['#type' => 'actions'];

      $form['actions']['process'] = [
        '#type' => 'submit',
        '#value' => $this->t('Process selected now'),
        '#submit' => ['::processSubmit'],
      ];

      $form['actions']['delete'] = [
        '#type' => 'submit',
        '#value' => $this->t('Delete selected'),
        '#submit' => ['::deleteSubmit'],
        '#button_type' => 'danger',
      ];
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    if (empty($this->getSelected($form_state))) {
      $form_state->setErrorByName('signups', $this->t('Select at least one signup.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    // Handled by the button submit handlers.
  }

  /**
   * Processes the selected signups now.
   */
  public function processSubmit(array &$form, FormStateInterface $form_state) {
    $this->signupScheduler->retry($this->getSelected($form_state));
    $this->messenger()->addStatus($this->t('Processed the selected signups. Signups beyond the account limit stay pending, see the log for details.'));
  }

  /**
   * Deletes the selected signups.
   */
  public function deleteSubmit(array &$form, FormStateInterface $form_state) {
    $ids = $this->getSelected($form_state);
    $this->signupScheduler->delete($ids);
    $this->messenger()->addStatus($this->formatPlural(count($ids), 'Deleted 1 signup.', 'Deleted @count signups.'));
  }

  /**
   * Gets the selected signup ids.
   */
  protected function getSelected(FormStateInterface $form_state) {
    return array_values(array_map('intval', array_filter((array) $form_state->getValue('signups'))));
  }

}
