<?php

namespace Drupal\constant_contact_mailout;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Messenger\MessengerInterface;
use GuzzleHttp\Client;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Upanupstudios\ConstantContact\Php\Client\Config;
use Upanupstudios\ConstantContact\Php\Client\ConstantContact;

/**
 * The ApiService class.
 */
class ApiService implements ContainerInjectionInterface {

  /**
   * The config factory interface.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The logger channel instance.
   *
   * @var \Drupal\Core\Logger\LoggerChannel
   */
  protected $logger;

  /**
   * The messenger service.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface
   */
  protected $messenger;

  /**
   * The config instance.
   *
   * @var \Drupal\Core\Config\ImmutableConfig
   */
  protected $settings;

  /**
   * The Constant Contact API instance.
   *
   * @var \Upanupstudios\ConstantContact\Php\Client\ConstantContact
   */
  protected $constantContact;

  /**
   * Constructs a new ApiService object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory interface.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $logger_factory
   *   The logger channel factory interface.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger service.
   */
  public function __construct(ConfigFactoryInterface $config_factory, LoggerChannelFactoryInterface $logger_factory, MessengerInterface $messenger) {
    $this->configFactory = $config_factory;
    $this->logger = $logger_factory->get('constant_contact_mailout');
    $this->messenger = $messenger;

    // Get settings.
    $this->settings = $this->configFactory->get('constant_contact_mailout.settings');

    // Instanciate constant contact.
    $httpClient = new Client();
    $this->constantContact = new ConstantContact($httpClient);

    // @todo use function to get instance, we have multiple connections
    // therefore we can't pass configs here
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory'),
      $container->get('logger.factory'),
      $container->get('messenger'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getAuthorizationUrl($api_key, $redirect_url, $scope, $state) {
    $authorizationUrl = $this->constantContact->getAuthorizationUrl($api_key, $redirect_url, $scope, $state);

    return $authorizationUrl;
  }

  /**
   * {@inheritdoc}
   */
  public function getAccessToken($redirect_uri, $api_key, $secret, $code) {
    $httpClient = new Client();
    $constantContact = new ConstantContact($httpClient);

    return $constantContact->getAccessToken($redirect_uri, $api_key, $secret, $code);
  }

  /**
   * {@inheritdoc}
   */
  public function getRefreshToken($refreshToken, $api_key, $secret) {
    $httpClient = new Client();
    $constantContact = new ConstantContact($httpClient);

    return $constantContact->getRefreshToken($refreshToken, $api_key, $secret);
  }

  /**
   * {@inheritdoc}
   */
  public function refreshAccessToken($connection, $forceRefresh = FALSE) {
    // A connection that has never been authorized has nothing to refresh.
    if (empty($connection['refresh_token'])) {
      return $connection;
    }

    // Cast explicitly: passing NULL to abs() is deprecated as of PHP 8.1.
    $expires = abs((int) ($connection['expires'] ?? 0));

    if ($forceRefresh || empty($connection['access_token']) || time() >= $expires) {
      // Get connections.
      $connections = $this->settings->get('connections');

      // Refresh token.
      $response = $this->getRefreshToken($connection['refresh_token'], $connection['api_key'], $connection['secret']);

      if (!empty($response) && !empty($response['access_token'])) {
        $connection['access_token'] = $response['access_token'];
        $connection['refresh_token'] = $response['refresh_token'];
        $connection['expires'] = time() + abs((int) ($response['expires_in'] ?? 0));

        // Get all contact lists. The token was just refreshed, so call the
        // client directly to avoid recursing back into this method.
        // @todo There's a 1000 retrieve list limit, which we likely won't go over?
        $contact_lists = $this->getConstantContact($connection)->contactLists()->getAll([
          'include_count' => 'true',
          'status' => 'active',
          'include_membership_count' => 'all',
        ]);

        if (!empty($contact_lists['lists'])) {
          $connection['lists'] = $contact_lists['lists'];
        }

        $connections[$connection['id']] = $connection;

        // Save connections.
        $settings = $this->configFactory->getEditable('constant_contact_mailout.settings');
        $settings->set('connections', $connections)
          ->save();
      }
      else {
        // The refresh token is rotated on every use, so a failure here means
        // the connection has to be re-authorized from the connections page.
        $message = t('Constant Contact: Could not refresh the access token for the @name connection. @errors The connection may need to be re-authorized.', [
          '@name' => $connection['name'],
          '@errors' => !empty($response['error_description']) ? $response['error_description'] : implode('. ', $this->processErrorResponse($response)),
        ]);

        $this->logger->error($message);
      }
    }

    return $connection;
  }

  /**
   * Creates a Constant Contact client for a connection.
   *
   * @param array $connection
   *   The connection.
   *
   * @return \Upanupstudios\ConstantContact\Php\Client\ConstantContact
   *   The Constant Contact client.
   */
  protected function getConstantContact($connection) {
    $config = new Config((string) $connection['access_token']);
    $httpClient = new Client();

    return new ConstantContact($httpClient, $config);
  }

  /**
   * Performs an API request, refreshing the access token when required.
   *
   * The access token is refreshed when it has expired, but it can also be
   * revoked or invalidated before then. Force a refresh and retry once when
   * the API responds with an unauthorized error.
   *
   * @param array $connection
   *   The connection.
   * @param callable $callback
   *   Callback that receives the Constant Contact client and returns the
   *   decoded API response.
   * @param bool $retry_transient
   *   Retry once when the API reports a transient failure such as a timeout.
   *   Only pass TRUE for a request that is safe to repeat, a call that times
   *   out can still have been applied on the Constant Contact side.
   *
   * @return mixed
   *   The decoded API response.
   */
  protected function request($connection, callable $callback, $retry_transient = FALSE) {
    $connection = $this->refreshAccessToken($connection);

    $response = $callback($this->getConstantContact($connection));

    if ($this->isUnauthorized($response)) {
      $connection = $this->refreshAccessToken($connection, TRUE);

      $response = $callback($this->getConstantContact($connection));
    }

    if ($retry_transient && $this->isTransientError($response)) {
      $this->logger->warning('Constant Contact (@name): @errors Retrying.', [
        '@name' => $connection['name'],
        '@errors' => implode('. ', $this->processErrorResponse($response)),
      ]);

      $response = $callback($this->getConstantContact($connection));
    }

    return $response;
  }

  /**
   * Checks if an API response is a transient failure worth retrying.
   *
   * @param mixed $response
   *   The decoded API response.
   *
   * @return bool
   *   TRUE if the response is a transient error.
   */
  protected function isTransientError($response) {
    foreach ($this->processErrorKeys($response) as $key) {
      if (preg_match('/timeout|temporarily|unavailable/i', $key)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Checks if an API response is an unauthorized error.
   *
   * @param mixed $response
   *   The decoded API response.
   *
   * @return bool
   *   TRUE if the response is an unauthorized error.
   */
  protected function isUnauthorized($response) {
    if (empty($response) || !is_array($response)) {
      return FALSE;
    }

    // Errors are returned either as a single error or a list of errors.
    $errors = isset($response['error_key']) || isset($response['error_message']) ? [$response] : $response;

    foreach ($errors as $error) {
      if (!is_array($error)) {
        continue;
      }

      if (!empty($error['error_key']) && $error['error_key'] == 'unauthorized') {
        return TRUE;
      }

      if (!empty($error['error_message']) && strcasecmp(trim($error['error_message'], ' .'), 'Unauthorized') === 0) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function getAllContactLists($connection, $params = []) {
    return $this->request($connection, function ($constantContact) use ($params) {
      return $constantContact->contactLists()->getAll($params);
    }, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function findByNameContactLists($connection, $title) {
    return $this->request($connection, function ($constantContact) use ($title) {
      return $constantContact->contactLists()->findByName($title);
    }, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function createContactList($connection, $contact_list_data) {
    return $this->request($connection, function ($constantContact) use ($contact_list_data) {
      return $constantContact->contactLists()->add($contact_list_data);
    });
  }

  /**
   * {@inheritdoc}
   */
  public function createEmailCampaigns($connection, $email_campaign_data) {
    return $this->request($connection, function ($constantContact) use ($email_campaign_data) {
      return $constantContact->emailCampaigns()->create($email_campaign_data);
    });
  }

  /**
   * {@inheritdoc}
   */
  public function updateEmailCampaignActivities($connection, $campaign_activity_id, $email_campaign_acitivity_data) {
    return $this->request($connection, function ($constantContact) use ($campaign_activity_id, $email_campaign_acitivity_data) {
      return $constantContact->emailCampaignActivities()->update($campaign_activity_id, $email_campaign_acitivity_data);
    });
  }

  /**
   * {@inheritdoc}
   */
  public function scheduleEmailCampaignActivities($connection, $campaign_activity_id, $schedule_data) {
    return $this->request($connection, function ($constantContact) use ($campaign_activity_id, $schedule_data) {
      return $constantContact->emailCampaignActivities()->schedule($campaign_activity_id, $schedule_data);
    });
  }

  /**
   * Gets the error keys from an API response.
   *
   * The error message alone is ambiguous, the same text is returned for
   * several different conditions. The error key identifies which one.
   *
   * @param mixed $response
   *   The decoded API response.
   *
   * @return array
   *   The error keys.
   */
  protected function processErrorKeys($response) {
    $keys = [];

    if (empty($response) || !is_array($response)) {
      return $keys;
    }

    // Errors are returned either as a single error or a list of errors.
    $errors = isset($response['error_key']) || isset($response['error_message']) ? [$response] : $response;

    foreach ($errors as $error) {
      if (is_array($error) && !empty($error['error_key'])) {
        $keys[] = $error['error_key'];
      }
    }

    return $keys;
  }

  /**
   * Checks if a signup was rejected because Constant Contact blocks the email.
   *
   * Constant Contact blocks an email address that signs up to several
   * Constant Contact accounts in a short period. The signup is rejected with a
   * generic validation error that reads "Email address is invalid", the same
   * as a malformed address. The form validates the address format before
   * subscribing, so this response is treated as the block.
   *
   * @param mixed $response
   *   The decoded API response.
   *
   * @return bool
   *   TRUE if the response is the block.
   */
  public function isBlockedResponse($response) {
    if (!in_array('contacts.api.validation.error', $this->processErrorKeys($response))) {
      return FALSE;
    }

    foreach ($this->processErrorResponse($response) as $error) {
      if (preg_match('/email.*address.*invalid/i', (string) $error)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Gets the contact list names for a connection's contact list ids.
   *
   * @param array $connection
   *   The connection.
   * @param array $contact_list_ids
   *   The contact list ids.
   *
   * @return array
   *   The contact list names, keyed by contact list id. Falls back to the id
   *   when the list is not in the connection's cached lists.
   */
  public function getContactListNames($connection, array $contact_list_ids) {
    $contact_list_ids = array_values($contact_list_ids);
    $names = array_combine($contact_list_ids, $contact_list_ids);

    if (!empty($connection['lists'])) {
      foreach ($connection['lists'] as $list) {
        if (isset($names[$list['list_id']])) {
          $names[$list['list_id']] = $list['name'];
        }
      }
    }

    return $names;
  }

  /**
   * Subscribes an email address to a connection's contact lists.
   *
   * @param array $connection
   *   The connection.
   * @param array $contact_list_ids
   *   The contact list ids to subscribe to.
   * @param array $data
   *   The submitted values, keyed by field name.
   *
   * @return array
   *   The outcome, with keys:
   *   - success: TRUE when the contact was subscribed.
   *   - contact_list_names: the names of the contact lists attempted.
   *   - errors: the API error messages, empty when successful.
   *   - blocked: TRUE when Constant Contact is blocking the email for signing
   *     up to too many accounts, see isBlockedResponse().
   *   The caller composes the visitor facing message, a single submission can
   *   span several connections and should not report each one separately.
   */
  public function subscribe($connection, $contact_list_ids, $data) {
    // Required data.
    $subscribe_data = [
      'email_address' => $data['email'],
      'list_memberships' => $contact_list_ids,
    ];

    // Optional data.
    if (array_key_exists('first_name', $data)) {
      $subscribe_data['first_name'] = $data['first_name'];
    }

    if (array_key_exists('last_name', $data)) {
      $subscribe_data['last_name'] = $data['last_name'];
    }

    // Not retried on a transient failure. Constant Contact caps how often an
    // address may attempt to subscribe, and a signup that times out has often
    // been applied anyway, so a retry can spend an attempt to no benefit.
    $contact_response = $this->request($connection, function ($constantContact) use ($subscribe_data) {
      return $constantContact->contacts()->signup($subscribe_data);
    });

    $contact_list_names = $this->getContactListNames($connection, $contact_list_ids);
    $success = !empty($contact_response) && !empty($contact_response['contact_id']);
    $errors = $success ? [] : $this->processErrorResponse($contact_response);

    // The connection is never named in what the caller returns to the visitor,
    // so log the account here to keep failures traceable to a connection.
    if ($success) {
      // Pass the variables as logger context rather than rendering them into
      // the message. Drupal rewrites "{...}" in a log message as a PSR-3
      // placeholder, which would mangle any JSON rendered in early.
      $this->logger->notice('Constant Contact (@name): The @email_address email is now subscribed to contact lists @contact_list_names.', [
        '@name' => $connection['name'],
        '@email_address' => $data['email'],
        '@contact_list_names' => implode(', ', $contact_list_names),
      ]);
    }
    else {
      $error_keys = $this->processErrorKeys($contact_response);

      // The error message on its own is generic, the key identifies which
      // condition the API rejected the request on.
      $this->logger->error('Constant Contact (@name): Could not subscribe @email_address to contact lists @contact_list_names. @errors @error_keys', [
        '@name' => $connection['name'],
        '@email_address' => $data['email'],
        '@contact_list_names' => implode(', ', $contact_list_names),
        '@errors' => implode('. ', $errors) . '.',
        '@error_keys' => !empty($error_keys) ? '[' . implode(', ', $error_keys) . ']' : '',
      ]);
    }

    return [
      'success' => $success,
      'contact_list_names' => array_values($contact_list_names),
      'errors' => $errors,
      'blocked' => !$success && $this->isBlockedResponse($contact_response),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function sendMailout($connection, $contact_list_ids, $subject, $html_content, $schedule_data) {
    // Get connections.
    $connections = $this->settings->get('connections');

    // Decode subject to convert to special characters.
    $subject = htmlspecialchars_decode($subject);

    // Sender settings.
    $sender_from_name = $connection['sender_from_name'];
    $sender_from_email = $connection['sender_from_email'];
    $sender_replyto_email = $connection['sender_replyto_email'];

    if (empty($sender_replyto_email)) {
      $sender_replyto_email = $sender_from_email;
    }

    // Create date.
    $datetime = new DrupalDateTime('now');

    // Prepare email campaign data.
    $email_campaign_data = [
      'name' => $subject . ' @ ' . $datetime->format('Y-m-d H:i:s'),
      'email_campaign_activities' => [
        [
          // Use 5 to create a custom code email.
          'format_type' => 5,
          'from_email' => $sender_from_email,
          'from_name' => $sender_from_name,
          'reply_to_email' => $sender_replyto_email,
          'subject' => $subject,
          'html_content' => $html_content,
        ],
      ],
    ];

    // Create an email campaign and campaign activities.
    // Returns primary email and email campaign activity id.
    $email_campaign_response = $this->createEmailCampaigns($connection, $email_campaign_data);

    if (!empty($email_campaign_response) && !empty($email_campaign_response['campaign_id'])) {
      // Get email campaign data.
      $email_campaign_acitivity_data = $email_campaign_data['email_campaign_activities'][0];

      // Update the email campaign activity and add recipients.
      $campaign_activity_id = $email_campaign_response['campaign_activities'][0]['campaign_activity_id'];

      // Add campaign activity id, role and contact list ids.
      $email_campaign_acitivity_data['campaign_activity_id'] = $campaign_activity_id;
      $email_campaign_acitivity_data['role'] = $email_campaign_response['campaign_activities'][0]['role'];
      $email_campaign_acitivity_data['contact_list_ids'] = array_values($contact_list_ids);

      $email_campaign_activity_response = $this->updateEmailCampaignActivities($connection, $campaign_activity_id, $email_campaign_acitivity_data);

      if (!empty($email_campaign_activity_response) && !empty($email_campaign_activity_response['campaign_activity_id'])) {
        $email_campaign_activity_schedule_response = $this->scheduleEmailCampaignActivities($connection, $campaign_activity_id, $schedule_data);

        if (!empty($email_campaign_activity_schedule_response) && !empty($email_campaign_activity_schedule_response[0]['scheduled_date'])) {
          $contact_list_names = [];

          if (!empty($connections)) {
            foreach ($connections as $connection) {
              if (!empty($connection['lists'])) {
                foreach ($connection['lists'] as $list) {
                  if (in_array($list['list_id'], $contact_list_ids)) {
                    $contact_list_names[$list['list_id']] = $list['name'];
                  }
                }
              }
            }
          }

          if (empty($schedule_data['scheduled_date'])) {
            $message = t('The "@subject" has been sent now to @contact_list_names contact lists.', [
              '@subject' => $subject,
              '@date' => $datetime->format('F j, Y g:ia'),
              '@contact_list_names' => implode(', ', $contact_list_names),
            ]);
          }
          else {
            $scheduled_date = new DrupalDateTime($schedule_data['scheduled_date']);

            $message = t('The "@subject" will be sent on @date to @contact_list_names contact lists.', [
              '@subject' => $subject,
              '@date' => $scheduled_date->format('F j, Y g:ia'),
              '@contact_list_names' => implode(', ', $contact_list_names),
            ]);
          }

          // @todo Get total number of subscribers.
          $this->logger->notice($message);
          $this->messenger->addStatus($message);
        }
        else {
          // Additional message for clarity.
          $message = t('Constant Contact: Unable to schedule the email campaign activity.');
          $this->logger->error($message);

          // Return actual response for debugging.
          $message = t('Constant Contact: @errors', [
            '@errors' => print_r($email_campaign_activity_schedule_response, TRUE),
          ]);
          $this->logger->error($message);

          $errors = $this->processErrorResponse($email_campaign_activity_schedule_response);

          $message = t('@errors', [
            '@errors' => implode('. ', $errors),
          ]);

          $this->logger->error($message);
          $this->messenger->addError($message);
        }
      }
      else {
        // Additional message for clarity.
        $message = t('Constant Contact: Unable to update the email campaign activity.');
        $this->logger->error($message);

        $errors = $this->processErrorResponse($email_campaign_activity_response);

        $message = t('@errors', [
          '@errors' => implode('. ', $errors),
        ]);

        $this->logger->error($message);
        $this->messenger->addError($message);
      }
    }
    else {
      // Additional message for clarity.
      $message = t('Constant Contact: Unable to create the email campaign.');
      $this->logger->error($message);

      $errors = $this->processErrorResponse($email_campaign_response);

      $message = t('@errors', [
        '@errors' => implode('. ', $errors),
      ]);

      $this->logger->error($message);
      $this->messenger->addError($message);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function processErrorResponse($reponse) {
    $errors = [];

    if (empty($reponse) || !is_array($reponse)) {
      $errors[] = t('No response from the Constant Contact API.');
    }
    elseif (!empty($reponse['error_message'])) {
      $errors[] = $reponse['error_message'];
    }
    else {
      foreach ($reponse as $field_errors) {
        if (!empty($field_errors['error_message'])) {
          $errors[] = $field_errors['error_message'];
        }
      }
    }

    return $errors;
  }

}
