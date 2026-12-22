<?php

namespace Drupal\constant_contact_mailout\Controller;

use Drupal\constant_contact_mailout\SignupConfirmation;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Shows the confirmation page after subscribing.
 */
class SignupConfirmationController extends ControllerBase {

  /**
   * The signup confirmation service.
   *
   * @var \Drupal\constant_contact_mailout\SignupConfirmation
   */
  protected $signupConfirmation;

  /**
   * Constructs a SignupConfirmationController object.
   */
  public function __construct(SignupConfirmation $signup_confirmation) {
    $this->signupConfirmation = $signup_confirmation;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('constant_contact_mailout.signup_confirmation'),
    );
  }

  /**
   * Builds the confirmation page.
   */
  public function page(Request $request) {
    $confirmation = $this->getConfirmation($request);

    $build = [
      '#cache' => [
        // The message belongs to one visitor. This only affects this page, the
        // route's no_cache option keeps it out of the anonymous page cache.
        'max-age' => 0,
      ],
      '#attached' => [
        'html_head' => [
          [
            [
              '#tag' => 'meta',
              '#attributes' => ['name' => 'robots', 'content' => 'noindex'],
            ],
            'constant_contact_mailout_confirmation_robots',
          ],
        ],
      ],
      'message' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['subscribe-confirmation__message']],
        // Editor HTML from the block settings, #markup filters it for XSS.
        'content' => ['#markup' => $confirmation['message']],
      ],
      'back' => $this->getBackLink($confirmation),
    ];

    return $build;
  }

  /**
   * Gets the page title.
   */
  public function title(Request $request) {
    return $this->getConfirmation($request)['title'];
  }

  /**
   * Gets the visitor's confirmation, or a general one.
   */
  protected function getConfirmation(Request $request) {
    $confirmation = $this->signupConfirmation->load($request->query->get('id'));

    return $confirmation ?? [
      'title' => $this->signupConfirmation->getTitle(),
      'message' => '<p>' . $this->t('Your subscription has been received.') . '</p>',
    ];
  }

  /**
   * Builds the link back to the page the form was on, or the home page.
   */
  protected function getBackLink(array $confirmation) {
    $url = NULL;
    $path = $confirmation['back'] ?? '';

    // Only a path on this site, never a full or protocol relative URL.
    if (is_string($path) && preg_match('~^/(?!/)~', $path)) {
      try {
        $url = Url::fromUserInput($path);
      }
      catch (\InvalidArgumentException $e) {
        $url = NULL;
      }
    }

    return [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#attributes' => ['class' => ['subscribe-confirmation__back']],
      'link' => [
        '#type' => 'link',
        '#title' => $url ? $this->t('Back to subscriptions') : $this->t('Back to the home page'),
        '#url' => $url ?? Url::fromRoute('<front>'),
      ],
    ];
  }

}
