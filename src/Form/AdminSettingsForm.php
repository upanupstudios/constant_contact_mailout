<?php

namespace Drupal\constant_contact_mailout\Form;

use Drupal\constant_contact_mailout\SignupScheduler;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Configure Constant Contact Mailout settings.
 */
class AdminSettingsForm extends ConfigFormBase {

  /**
   * The current request.
   *
   * @var \Symfony\Component\HttpFoundation\Request
   */
  protected $request;

  /**
   * The messenger service.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface
   */
  protected $messenger;

  /**
   * Messenger service.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected $logger;

  /**
   * The config factory interface.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The config instance.
   *
   * @var \Drupal\Core\Config\ImmutableConfig
   */
  protected $settings;

  /**
   * Constructs a new AdminSettingsForm object.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request stack object.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger service.
   * @param \Drupal\Core\Logger\LoggerChannelInterface $logger
   *   The logger channel factory.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory interface.
   * @param \Drupal\Core\Config\TypedConfigManagerInterface $typed_config_manager
   *   The typed config manager.
   */
  public function __construct(Request $request, MessengerInterface $messenger, LoggerChannelInterface $logger, ConfigFactoryInterface $config_factory, TypedConfigManagerInterface $typed_config_manager) {
    parent::__construct($config_factory, $typed_config_manager);

    $this->request = $request;
    $this->messenger = $messenger;
    $this->logger = $logger;

    // Get settings.
    $this->settings = $this->configFactory->get('constant_contact_mailout.settings');
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('request_stack')->getCurrentRequest(),
      $container->get('messenger'),
      $container->get('logger.factory')->get('constant_contact_mailout'),
      $container->get('config.factory'),
      $container->get('config.typed')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'constant_contact_mailout_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return ['constant_contact_mailout.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $connections = $this->settings->get('connections');
    $debug_render_template = $this->settings->get('debug_render_template');
    $debug_sendto_contact_list = $this->settings->get('debug_sendto_contact_list');
    $default_base_url = $this->settings->get('default_base_url');

    $form['settings'] = [
      '#type' => 'details',
      '#title' => $this->t('Settings'),
      '#open' => (!empty($default_base_url)),
    ];

    $form['settings']['default_base_url'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Default base URL'),
      '#default_value' => !empty($default_base_url) ? $default_base_url : NULL,
    ];

    $form['signup'] = [
      '#type' => 'details',
      '#title' => $this->t('Signup limits'),
      '#description' => $this->t('Constant Contact blocks an email address that signs up to too many different Constant Contact accounts in a short period, reporting it as "Email address is invalid". Signups beyond the limit are queued and sent by cron once the window has passed.'),
      '#open' => TRUE,
    ];

    $form['signup']['signup_account_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Accounts per email'),
      '#description' => $this->t('The number of different Constant Contact accounts (connections) an email is subscribed to within the window, regardless of how many contact lists. Enter 0 for no limit, a block reported by Constant Contact is still queued.'),
      '#min' => 0,
      '#required' => TRUE,
      '#default_value' => $this->settings->get('signup_account_limit') ?? SignupScheduler::DEFAULT_ACCOUNT_LIMIT,
    ];

    $form['signup']['signup_window_hours'] = [
      '#type' => 'number',
      '#title' => $this->t('Window (hours)'),
      '#description' => $this->t('How long Constant Contact blocks further accounts for, plus a margin. Constant Contact blocks for 72 hours.'),
      '#min' => 1,
      '#required' => TRUE,
      '#default_value' => $this->settings->get('signup_window_hours') ?? SignupScheduler::DEFAULT_WINDOW_HOURS,
    ];

    $form['signup']['signup_max_attempts'] = [
      '#type' => 'number',
      '#title' => $this->t('Attempts'),
      '#description' => $this->t('Failed attempts before a queued signup is given up on. A signup Constant Contact blocks is retried after the window, any other failure after an hour.'),
      '#min' => 1,
      '#required' => TRUE,
      '#default_value' => $this->settings->get('signup_max_attempts') ?? SignupScheduler::DEFAULT_MAX_ATTEMPTS,
    ];

    $form['signup']['signup_cron_batch_size'] = [
      '#type' => 'number',
      '#title' => $this->t('Emails per cron run'),
      '#min' => 1,
      '#required' => TRUE,
      '#default_value' => $this->settings->get('signup_cron_batch_size') ?? SignupScheduler::DEFAULT_CRON_BATCH_SIZE,
    ];

    $form['signup']['signup_flood_threshold'] = [
      '#type' => 'number',
      '#title' => $this->t('Subscriptions per visitor per hour'),
      '#description' => $this->t('Limits subscriptions from one IP address. Enter 0 for no limit.'),
      '#min' => 0,
      '#required' => TRUE,
      '#default_value' => $this->settings->get('signup_flood_threshold') ?? SubscribeBlockForm::DEFAULT_FLOOD_THRESHOLD,
    ];

    $form['debug'] = [
      '#type' => 'details',
      '#title' => $this->t('Debug'),
      '#open' => (!empty($debug_render_template) || !empty($debug_sendto_contact_list)),
    ];
    $form['debug']['debug_render_template'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Render email template on screen when publishing a content node'),
      '#default_value' => $debug_render_template,
    ];

    $options[0] = $this->t('- Use field settings -');

    if (!empty($connections)) {
      foreach ($connections as $connection_id => $connection) {
        if (!empty($connection['lists'])) {
          foreach ($connection['lists'] as $list) {
            $id = $connection['id'] . ':' . $list['list_id'];
            $options[$connection['name']][$id] = $list['name'];
          }

          asort($options[$connection['name']]);
        }
      }

      ksort($options);
    }

    $form['debug']['debug_sendto_contact_list'] = [
      '#type' => 'select',
      '#title' => $this->t('Send to contact list'),
      '#description' => $this->t('Send all mailings to the selected contact list for testing.'),
      '#options' => $options,
      '#default_value' => $debug_sendto_contact_list,
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    // Save settings.
    $this->config('constant_contact_mailout.settings')
      ->set('debug_render_template', $form_state->getValue('debug_render_template'))
      ->set('debug_sendto_contact_list', $form_state->getValue('debug_sendto_contact_list'))
      ->set('default_base_url', $form_state->getValue('default_base_url'))
      ->set('signup_account_limit', (int) $form_state->getValue('signup_account_limit'))
      ->set('signup_window_hours', (int) $form_state->getValue('signup_window_hours'))
      ->set('signup_max_attempts', (int) $form_state->getValue('signup_max_attempts'))
      ->set('signup_cron_batch_size', (int) $form_state->getValue('signup_cron_batch_size'))
      ->set('signup_flood_threshold', (int) $form_state->getValue('signup_flood_threshold'))
      ->save();

    return parent::submitForm($form, $form_state);
  }

}
