<?php

namespace Drupal\Tests\constant_contact_mailout\Kernel;

use Drupal\constant_contact_mailout\SignupConfirmation;
use Drupal\KernelTests\KernelTestBase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the subscription confirmation page.
 *
 * @group constant_contact_mailout
 * @coversDefaultClass \Drupal\constant_contact_mailout\SignupConfirmation
 */
class SignupConfirmationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'node', 'field', 'constant_contact_mailout'];

  /**
   * Block settings as on the site, lists grouped on ":".
   *
   * @var array
   */
  protected $settings = [
    'group_contact_lists' => 1,
    'group_contact_lists_delimiter' => ':',
    'subscribed_message' => '',
  ];

  /**
   * The service under test.
   *
   * @var \Drupal\constant_contact_mailout\SignupConfirmation
   */
  protected $confirmation;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->confirmation = $this->container->get('constant_contact_mailout.signup_confirmation');
  }

  /**
   * Some lists sent now, some queued: the requested wording.
   */
  public function testSubscribedAndQueued() {
    $settings = ['subscribed_message' => '<p>Your [lists] emails start right away.</p>'] + $this->settings;

    $result = $this->confirmation->build([
      'subscribed' => [
        'T-Alert Community Notifications: Thornton Water',
        'T-Alert Community Notifications: Thornton Police Weekly Briefing',
        'T-Alert Community Notifications: Business',
        'T-Alert Community Notifications: Trash & Recycling',
        // A name with the delimiter in it keeps everything after the first.
        'T-Alert Community Notifications: Traffic: Cone Zone Alerts',
      ],
      'queued' => ['T-Alert Community Notifications: Recreation'],
    ], $settings);

    $this->assertSame('Thanks for subscribing!', $result['title']);
    $this->assertSame('<p>Your Thornton Water, Thornton Police Weekly Briefing, Business, Trash &amp; Recycling and Traffic: Cone Zone Alerts emails start right away. Other email lists may take up to a week to get started. We’ll send you a confirmation email as each subscription becomes active.</p>', $result['message']);
  }

  /**
   * Nothing queued: the message as entered, without the later sentence.
   */
  public function testNothingQueued() {
    $result = $this->confirmation->build([
      'subscribed' => ['T-Alert Community Notifications: Thornton Water'],
      'queued' => [],
    ], ['subscribed_message' => '<p>Your [lists] emails start right away.</p>'] + $this->settings);

    $this->assertSame('<p>Your Thornton Water emails start right away.</p>', $result['message']);

    // An empty Subscribed Message gets the same default.
    $result = $this->confirmation->build([
      'subscribed' => ['T-Alert Community Notifications: Thornton Water'],
      'queued' => [],
    ], $this->settings);
    $this->assertSame('<p>Your Thornton Water emails start right away.</p>', $result['message']);
  }

  /**
   * Everything queued: [lists] would be empty, a standard message is shown.
   */
  public function testAllQueued() {
    $result = $this->confirmation->build([
      'subscribed' => [],
      'queued' => ['T-Alert Community Notifications: Thornton Water'],
    ], ['subscribed_message' => '<h2>Welcome!</h2><p>Your [lists] emails start right away.</p>'] + $this->settings);

    $this->assertSame('Welcome!', $result['title']);
    $this->assertSame('<p>Your emails may take up to a week to start, and you’ll get a confirmation email as each one begins.</p>', $result['message']);
  }

  /**
   * A heading at the start of the Subscribed Message is the page title.
   */
  public function testTitleFromMessage() {
    $outcome = ['subscribed' => ['A', 'B <i>'], 'queued' => []];

    $result = $this->confirmation->build($outcome, [
      'subscribed_message' => "<h2 class=\"x\">Thanks &amp; <strong>welcome</strong>!</h2>\r\n<p>You're on [lists].</p>",
    ]);
    $this->assertSame('Thanks & welcome!', $result['title']);
    $this->assertSame("<p>You're on A and B &lt;i&gt;.</p>", $result['message']);

    // A heading further down is part of the message.
    $result = $this->confirmation->build($outcome, ['subscribed_message' => '<p>Hi</p><h2>More</h2>']);
    $this->assertSame('Thanks for subscribing!', $result['title']);
    $this->assertSame('<p>Hi</p><h2>More</h2>', $result['message']);

    // Without paragraphs the later sentence is appended.
    $result = $this->confirmation->build(['subscribed' => ['A'], 'queued' => ['C']], ['subscribed_message' => 'You are on [lists].']);
    $this->assertSame('You are on A. Other email lists may take up to a week to get started. We’ll send you a confirmation email as each subscription becomes active.', $result['message']);
  }

  /**
   * Stored confirmations are found by token and expire.
   */
  public function testSaveAndLoad() {
    $token = $this->confirmation->save(['title' => 'T', 'message' => 'M']);

    $this->assertGreaterThanOrEqual(32, strlen($token));
    $this->assertSame(['title' => 'T', 'message' => 'M'], $this->confirmation->load($token));
    $this->assertNull($this->confirmation->load('unknown'));
    $this->assertNull($this->confirmation->load(NULL));
    $this->assertNotSame($token, $this->confirmation->save(['title' => 'T', 'message' => 'M']));

    $this->container->get('keyvalue.expirable')->get(SignupConfirmation::COLLECTION)
      ->setWithExpire('old', ['title' => 'T', 'message' => 'M'], -1);
    $this->assertNull($this->confirmation->load('old'));
  }

  /**
   * The page shows the visitor's message, filtered, and is never cached.
   */
  public function testPage() {
    $token = $this->confirmation->save($this->confirmation->build([
      'subscribed' => ['T-Alert Community Notifications: Trash & Recycling'],
      'queued' => [],
    ], ['subscribed_message' => '<p>Your [lists] emails start right away.</p><script>alert(1)</script>'] + $this->settings) + ['back' => '/subscribe']);

    $route = $this->container->get('router.route_provider')->getRouteByName('constant_contact_mailout.signup_confirmation');
    $this->assertSame('/subscribe/thank-you', $route->getPath());
    $this->assertTrue($route->getOption('no_cache'));

    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition('Drupal\constant_contact_mailout\Controller\SignupConfirmationController');

    $request = Request::create('/subscribe/thank-you', 'GET', ['id' => $token]);
    $build = $controller->page($request);
    $this->assertSame('Thanks for subscribing!', $controller->title($request));
    $this->assertSame(0, $build['#cache']['max-age']);

    $html = (string) $this->container->get('renderer')->renderInIsolation($build['message']);
    $this->assertStringContainsString('<p>Your Trash &amp; Recycling emails start right away.</p>', $html);

    $back = (string) $this->container->get('renderer')->renderInIsolation($build['back']);
    $this->assertStringContainsString('href="/subscribe"', $back);
    $this->assertStringContainsString('Back to subscriptions', $back);
    $this->assertStringNotContainsString('&amp;amp;', $html);
    $this->assertStringNotContainsString('<script>', $html);

    // Unknown or expired tokens get a general message.
    $request = Request::create('/subscribe/thank-you', 'GET', ['id' => 'nope']);
    $html = (string) $this->container->get('renderer')->renderInIsolation($controller->page($request)['message']);
    $this->assertStringContainsString('Your subscription has been received.', $html);

    // No back path, or one off the site, links to the home page.
    foreach ([NULL, '//evil.example/x', 'https://evil.example/x', 'javascript:alert(1)'] as $path) {
      $token = $this->confirmation->save(['title' => 'T', 'message' => 'M', 'back' => $path]);
      $build = $controller->page(Request::create('/subscribe/thank-you', 'GET', ['id' => $token]));
      $back = (string) $this->container->get('renderer')->renderInIsolation($build['back']);
      $this->assertStringContainsString('Back to the home page', $back);
      $this->assertStringNotContainsString('evil', $back);
      $this->assertStringNotContainsString('javascript', $back);
    }
  }

}
