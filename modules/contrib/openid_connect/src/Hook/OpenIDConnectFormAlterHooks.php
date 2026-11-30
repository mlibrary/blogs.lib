<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Hook;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\openid_connect\Form\OpenIDConnectLoginForm;
use Drupal\openid_connect\OpenIDConnect;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Form alter hook implementations for OpenID Connect.
 */
class OpenIDConnectFormAlterHooks {

  public function __construct(
    private readonly OpenIDConnect $openIDConnect,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly AccountProxyInterface $currentUser,
    private readonly RequestStack $requestStack,
    private readonly RendererInterface $renderer,
    private readonly FormBuilderInterface $formBuilder,
  ) {}

  /**
   * Implements hook_form_FORM_ID_alter() for user_form.
   */
  #[Hook('form_user_form_alter')]
  public function formUserFormAlter(array &$form, FormStateInterface $form_state): void {
    $account = $form_state->getFormObject()->getEntity();

    // Do not act when creating account for another user
    // or when editing another user account.
    if ($account->isNew() || $account->id() !== $this->currentUser->id()) {
      return;
    }
    // Whether the current user is allowed to change its password.
    if ($this->openIDConnect->hasSetPasswordAccess($this->currentUser)) {
      return;
    }

    if (isset($form['account'])) {
      // phpcs:ignore DrupalPractice.CodeAnalysis.VariableAnalysis.UnusedVariable
      $account_form = &$form['account'];
    }
    else {
      $account_form = &$form;
    }

    $account_form['current_pass']['#access'] = FALSE;
    $account_form['current_pass_required_values']['#value'] = [];
    $account_form['pass']['#access'] = FALSE;
    $account_form['pass']['#required'] = FALSE;
  }

  /**
   * Implements hook_form_FORM_ID_alter().
   */
  #[Hook('form_user_pass_alter')]
  public function formUserPassAlter(array &$form, FormStateInterface $form_state): void {
    $form['#validate'][] = [self::class, 'userPassFormValidate'];
  }

  /**
   * Validate user password reset form on existing connections with openid.
   *
   * @param array $form
   *   An associative array containing the structure of the form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   */
  public static function userPassFormValidate(array &$form, FormStateInterface $form_state): void {
    $name = $form_state->getValue('name');

    if (empty($name)) {
      return;
    }

    // Static to avoid DependencySerializationTrait problems.
    /** @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection */
    $storage = \Drupal::entityTypeManager()->getStorage('user');
    // Try to load by email.
    $users = $storage->loadByProperties(['mail' => $name]);
    $user = reset($users);
    if (empty($user)) {
      // No success, try to load by name.
      $users = $storage->loadByProperties(['name' => $name]);
      $user = reset($users);
    }

    if (!empty($user) && !\Drupal::service(OpenIDConnect::class)->hasSetPasswordAccess($user)) {
      $form_state->setErrorByName('name', new TranslatableMarkup('%name is connected to an external authentication system.', ['%name' => $name]));
    }
  }

  /**
   * Implements hook_form_FORM_ID_alter() for user_login_form.
   */
  #[Hook('form_user_login_form_alter')]
  public function formUserLoginFormAlter(array &$form, FormStateInterface $form_state): void {
    $openIdConfig = $this->configFactory->get('openid_connect.settings');

    // Add cacheable dependency on the form.
    $this->renderer->addCacheableDependency($form, $openIdConfig);
    $user_login_display = $openIdConfig->get('user_login_display');

    if ($user_login_display != 'hidden') {
      $openid_form = $this->formBuilder->getForm(OpenIDConnectLoginForm::class);
      switch ($user_login_display) {
        case 'above':
          $form['#prefix'] = $this->renderer->renderRoot($openid_form);
          // The rendered markup does not carry the OpenID Connect form's cache
          // metadata, so add it to the user login form.
          $this->renderer->addCacheableDependency($form, CacheableMetadata::createFromRenderArray($openid_form));
          break;

        case 'below':
          $form['#suffix'] = $this->renderer->renderRoot($openid_form);
          $this->renderer->addCacheableDependency($form, CacheableMetadata::createFromRenderArray($openid_form));
          break;

        case 'replace':
          // Do nothing in case the query contains the 'showcore' parameter.
          $query = $this->requestStack->getCurrentRequest()->query;
          if (!$query->has('showcore')) {
            // Replace the user login form with the IDP login button.
            $form = $openid_form;
          }

          $form = $this->renderer->mergeBubbleableMetadata($form, [
            '#cache' => [
              'contexts' => ['url.query_args:showcore'],
            ],
          ]);
          break;

        case 'force_replace':
          // Replace the user login form with the IDP login button.
          $form = $openid_form;
          break;
      }
    }
  }

}
