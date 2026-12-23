<?php

namespace Drupal\constant_contact_mailout\Form;

use Drupal\constant_contact_mailout\ConsentLog;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Lists the subscription consent records, with a search and a CSV export.
 */
class ConsentRecordsForm extends FormBase {

  /**
   * The consent log.
   *
   * @var \Drupal\constant_contact_mailout\ConsentLog
   */
  protected $consentLog;

  /**
   * The date formatter.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  protected $dateFormatter;

  /**
   * {@inheritdoc}
   */
  public function __construct(ConsentLog $consent_log, DateFormatterInterface $date_formatter) {
    $this->consentLog = $consent_log;
    $this->dateFormatter = $date_formatter;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('constant_contact_mailout.consent_log'),
      $container->get('date.formatter'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'constant_contact_mailout_consent_records_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    // Personal data: never cache this page.
    $form['#cache']['max-age'] = 0;

    if (!$this->consentLog->isReady()) {
      $form['missing'] = [
        '#markup' => '<p>' . $this->t('The record table could not be created. See the log.') . '</p>',
      ];

      return $form;
    }

    $email = trim((string) $this->getRequest()->query->get('email', ''));

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('One record per submission of a subscribe form: the email address entered, the contact lists selected and the date and time. Records are added when the form is submitted and are not changed afterwards, so a queued signup stays marked as queued here, see the Signup queue for what happened to it. People subscribed before this record was introduced, or added in Constant Contact directly, are not listed.') . '</p>',
    ];

    $form['filter'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['form--inline', 'clearfix']],
    ];

    $form['filter']['email'] = [
      '#type' => 'search',
      '#title' => $this->t('Email address contains'),
      '#default_value' => $email,
      '#size' => 40,
      '#maxlength' => 254,
    ];

    $form['filter']['actions'] = [
      '#type' => 'actions',
      'submit' => [
        '#type' => 'submit',
        '#value' => $this->t('Search'),
      ],
    ];

    if ($email !== '') {
      $form['filter']['actions']['reset'] = [
        '#type' => 'link',
        '#title' => $this->t('Reset'),
        '#url' => Url::fromRoute('constant_contact_mailout.consent_records'),
        '#attributes' => ['class' => ['button']],
      ];
    }

    $form['filter']['actions']['export'] = [
      '#type' => 'link',
      '#title' => $email !== '' ? $this->t('Download these records (CSV)') : $this->t('Download all records (CSV)'),
      '#url' => Url::fromRoute('constant_contact_mailout.consent_records_export', [], [
        'query' => $email !== '' ? ['email' => $email] : [],
      ]),
      '#attributes' => ['class' => ['button']],
    ];

    $total = (int) $this->consentLog->query($email)->countQuery()->execute()->fetchField();

    $form['count'] = [
      '#markup' => '<p>' . $this->formatPlural($total, '1 record.', '@count records.') . '</p>',
    ];

    $records = $this->consentLog->query($email)
      ->extend('Drupal\Core\Database\Query\PagerSelectExtender')
      ->limit(50)
      ->execute();

    $rows = [];

    foreach ($records as $record) {
      $rows[] = [
        $this->formatTime($record->created),
        $record->email,
        [
          'data' => [
            '#theme' => 'item_list',
            '#items' => ConsentLog::listLabels($record),
          ],
        ],
        $this->formatSource($record),
        $this->formatResult($record),
      ];
    }

    $form['records'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Date and time'),
        $this->t('Email address'),
        $this->t('Lists opted into'),
        $this->t('Form'),
        $this->t('Constant Contact'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No records.'),
    ];

    $form['pager'] = ['#type' => 'pager'];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $email = trim((string) $form_state->getValue('email'));

    $form_state->setRedirect('constant_contact_mailout.consent_records', [], [
      'query' => $email !== '' ? ['email' => $email] : [],
    ]);
  }

  /**
   * Downloads the records as a CSV file.
   */
  public function export() {
    $email = trim((string) $this->getRequest()->query->get('email', ''));
    $filename = 'subscription-consent-records-' . $this->dateFormatter->format($this->getRequestTime(), 'custom', 'Y-m-d-His') . '.csv';

    $response = new StreamedResponse(function () use ($email) {
      $output = fopen('php://output', 'w');

      // Byte order mark, so Excel reads the file as UTF-8.
      fwrite($output, "\xEF\xBB\xBF");

      fputcsv($output, [
        'Record',
        'Date and time',
        'Email address',
        'Lists opted into',
        'List IDs',
        'Form',
        'Page',
        'Constant Contact',
        'Detail',
      ]);

      if ($this->consentLog->isReady()) {
        foreach ($this->consentLog->query($email)->execute() as $record) {
          fputcsv($output, array_map([$this, 'csvCell'], [
            $record->id,
            $this->dateFormatter->format($record->created, 'custom', 'c'),
            $record->email,
            implode('; ', ConsentLog::listLabels($record)),
            implode('; ', ConsentLog::listIds($record)),
            $record->block_label !== '' ? $record->block_label : $record->block_id,
            $record->path,
            (string) $this->formatResult($record, FALSE),
            (string) $record->error,
          ]));
        }
      }

      fclose($output);
    });

    $response->headers->set('Content-Type', 'text/csv; charset=utf-8');
    $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
    $response->headers->set('Cache-Control', 'no-store, private');
    $response->headers->set('X-Robots-Tag', 'noindex');

    return $response;
  }

  /**
   * Stops a spreadsheet from running a cell as a formula.
   *
   * The email address is typed in by the public, so a value starting with
   * =, +, - or @ gets an apostrophe in front.
   */
  public function csvCell($value) {
    $value = (string) $value;

    if ($value !== '' && strpbrk($value[0], "=+-@\t\r") !== FALSE) {
      $value = "'" . $value;
    }

    return $value;
  }

  /**
   * The request time.
   */
  protected function getRequestTime() {
    return $this->getRequest()->server->get('REQUEST_TIME');
  }

  /**
   * Formats a timestamp in the site's time zone, to the second.
   */
  protected function formatTime($timestamp) {
    return $this->dateFormatter->format($timestamp, 'custom', 'Y-m-d H:i:s T');
  }

  /**
   * The form and page a record came from.
   */
  protected function formatSource($record) {
    $label = $record->block_label !== '' ? $record->block_label : $record->block_id;

    return $record->path !== '' ? $label . ' (' . $record->path . ')' : $label;
  }

  /**
   * What Constant Contact answered.
   */
  protected function formatResult($record, $with_error = TRUE) {
    switch ($record->status) {
      case ConsentLog::STATUS_SUBSCRIBED:
        return $this->t('Accepted');

      case ConsentLog::STATUS_QUEUED:
        return $with_error && !empty($record->error) ? $this->t('Queued, sent later by cron. @error', ['@error' => $record->error]) : $this->t('Queued, sent later by cron');

      case ConsentLog::STATUS_FAILED:
        return $with_error && !empty($record->error) ? $this->t('Failed. @error', ['@error' => $record->error]) : $this->t('Failed');

      default:
        return $this->t('No answer recorded');
    }
  }

}
