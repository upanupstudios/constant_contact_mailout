<?php

namespace Drupal\constant_contact_mailout;

use Drupal\Component\Utility\Crypt;
use Drupal\Component\Utility\Html;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Builds and keeps the message for the subscription confirmation page.
 *
 * The message names the visitor's own contact lists, so it is kept server
 * side under a random token for a short time instead of being put in the URL.
 */
class SignupConfirmation {

  use StringTranslationTrait;

  /**
   * The key value collection.
   */
  const COLLECTION = 'constant_contact_mailout.signup_confirmation';

  /**
   * How long a confirmation can be viewed, in seconds.
   */
  const EXPIRE = 3600;

  /**
   * The placeholder for the contact list names in the messages.
   */
  const LISTS_PLACEHOLDER = '[lists]';

  /**
   * The key value store.
   *
   * @var \Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface
   */
  protected $store;

  /**
   * Constructs a SignupConfirmation object.
   */
  public function __construct(KeyValueExpirableFactoryInterface $key_value_expirable) {
    $this->store = $key_value_expirable->get(self::COLLECTION);
  }

  /**
   * Gets the page title.
   */
  public function getTitle() {
    return (string) $this->t('Thanks for subscribing!');
  }

  /**
   * Builds the confirmation message for a subscription outcome.
   *
   * The block's Subscribed Message is the message, [lists] in it is replaced
   * with the contact lists subscribed straight away. A heading at its start
   * becomes the page title. A sentence about the lists that start later is
   * added when some were queued because of the account limit.
   *
   * @param array $outcome
   *   The outcome from SignupScheduler::submit(), contact list names keyed by
   *   subscribed and queued.
   * @param array $settings
   *   The subscribe block settings.
   *
   * @return array
   *   The title, and the message as HTML.
   */
  public function build(array $outcome, array $settings) {
    $subscribed = $this->getDisplayNames($outcome['subscribed'] ?? [], $settings);
    $later = (string) $this->t('Other email lists may take up to a week to get started. We’ll send you a confirmation email as each subscription becomes active.');
    [$title, $message] = $this->splitTitle(trim((string) ($settings['subscribed_message'] ?? '')));

    if (empty($subscribed)) {
      // Every list was queued, so there are no lists for [lists] and a
      // message about lists starting now does not apply.
      $message = '<p>' . Html::escape((string) $this->t('Your emails may take up to a week to start, and you’ll get a confirmation email as each one begins.')) . '</p>';
    }
    else {
      if ($message === '') {
        $message = '<p>' . Html::escape((string) $this->t('Your [lists] emails start right away.')) . '</p>';
      }

      $message = str_replace(self::LISTS_PLACEHOLDER, Html::escape($this->joinNames($subscribed)), $message);

      if (!empty($outcome['queued'])) {
        // Continue the last paragraph rather than starting a new one.
        $count = 0;
        $message = preg_replace('~</p>\s*$~i', ' ' . Html::escape($later) . '</p>', $message, 1, $count);

        if (!$count) {
          $message .= ' ' . Html::escape($later);
        }
      }
    }

    return [
      'title' => $title ?? $this->getTitle(),
      'message' => $message,
    ];
  }

  /**
   * Takes a heading at the start of a message to use as the page title.
   *
   * @param string $message
   *   The message HTML.
   *
   * @return array
   *   The heading text or NULL, and the message without the heading.
   */
  protected function splitTitle($message) {
    if (preg_match('~^\s*<h[1-6][^>]*>(.*?)</h[1-6]>~is', $message, $matches)) {
      $title = trim(Html::decodeEntities(strip_tags($matches[1])));

      if ($title !== '') {
        return [$title, trim(substr($message, strlen($matches[0])))];
      }
    }

    return [NULL, $message];
  }

  /**
   * Stores a confirmation and returns the token to view it with.
   *
   * @param array $confirmation
   *   The title and message from build().
   *
   * @return string
   *   The token.
   */
  public function save(array $confirmation) {
    $token = Crypt::randomBytesBase64(24);
    $this->store->setWithExpire($token, $confirmation, self::EXPIRE);

    return $token;
  }

  /**
   * Loads a stored confirmation.
   *
   * @param string $token
   *   The token from save().
   *
   * @return array|null
   *   The title and message, NULL when unknown or expired.
   */
  public function load($token) {
    if (!is_string($token) || $token === '' || strlen($token) > 64) {
      return NULL;
    }

    $confirmation = $this->store->get($token);

    return is_array($confirmation) ? $confirmation : NULL;
  }

  /**
   * Gets the names the visitor saw on the form for contact lists.
   *
   * The form shows the part after the group delimiter when lists are grouped,
   * for example "Thornton Water" for "T-Alert Community Notifications:
   * Thornton Water".
   */
  public function getDisplayNames(array $names, array $settings) {
    $delimiter = !empty($settings['group_contact_lists']) ? (string) ($settings['group_contact_lists_delimiter'] ?? '') : '';
    $display = [];

    foreach ($names as $name) {
      $name = (string) $name;

      if ($delimiter !== '' && strpos($name, $delimiter) !== FALSE) {
        [, $name] = explode($delimiter, $name, 2);
      }

      $display[] = trim($name);
    }

    return array_values(array_unique(array_filter($display, 'strlen')));
  }

  /**
   * Joins names as "A, B and C".
   */
  public function joinNames(array $names) {
    $names = array_values($names);

    if (count($names) < 2) {
      return implode('', $names);
    }

    $last = array_pop($names);

    // Plain text, build() escapes it once.
    return implode(', ', $names) . ' ' . $this->t('and') . ' ' . $last;
  }

}
