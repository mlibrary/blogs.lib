<?php

namespace Drupal\viewsreference\Plugin\ViewsReferenceSetting;

use Drupal\Component\Plugin\PluginBase;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Routing\CurrentRouteMatch;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Utility\Token;
use Drupal\views\Views;
use Drupal\views\ViewExecutable;
use Drupal\viewsreference\Plugin\ViewsReferenceSettingInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The views reference setting argument plugin.
 *
 * @ViewsReferenceSetting(
 *   id = "argument",
 *   label = @Translation("Argument"),
 *   default_value = "",
 * )
 */
class ViewsReferenceArgument extends PluginBase implements ViewsReferenceSettingInterface, ContainerFactoryPluginInterface {

  use StringTranslationTrait;

  /**
   * Drupal\Core\Routing\CurrentRouteMatch definition.
   *
   * @var \Drupal\Core\Routing\CurrentRouteMatch
   */
  protected $routeMatch;

  /**
   * Drupal token service container.
   *
   * @var Drupal\Core\Utility\Token
   */
  protected $tokenService;

  /**
   * Constructs a ViewsReferenceArgument object.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    CurrentRouteMatch $current_route_match,
    Token $token,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->routeMatch = $current_route_match;
    $this->tokenService = $token;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    /** @phpstan-ignore-next-line */
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('current_route_match'),
      $container->get('token')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function alterFormField(array &$form_field) {
    $form_field['#weight'] = 40;
    $multiple_values_help = $this->t('If a filter has "Allow multiple values" enabled in the view, enter several values for it separated by "+" to match any of them (1+2+3) or by "," to match all of them (1,2,3).');

    $handlers = $this->getContextualFilters();
    if ($handlers === NULL) {
      // The view or display is not known yet, so explain the format generally.
      $form_field['#description'] = [
        'help' => [
          '#markup' => $this->t('Values for the contextual filters of the view, in order, separated by "/". For example, %example sets the first filter to 40, the second to 12 and the third to 10. Enter "all" to skip a filter.', ['%example' => '40/12/10'])
          . ' ' . $multiple_values_help,
        ],
      ];
      return;
    }

    if (!$handlers) {
      $form_field['#description'] = [
        'help' => [
          '#markup' => $this->t('This display has no contextual filters, so any value entered here is ignored.'),
        ],
      ];
      return;
    }

    $labels = [];
    foreach ($handlers as $filter_id => $handler) {
      $label = $handler->adminLabel() . ' (' . ($handler->options['field'] ?? $filter_id) . ')';
      if (!empty($handler->options['break_phrase'])) {
        $label = $this->t('@label, multiple values allowed', ['@label' => $label]);
      }
      $labels[] = $label;
    }

    $tips = $this->t('For example, %example sets the first filter to 40 and the second to 12. Enter "all" to skip a filter, and leave out any at the end that are not needed.', ['%example' => '40/12'])
      . ' ' . $multiple_values_help;

    $form_field['#description'] = [
      'help' => [
        '#markup' => $this->t('Enter a value for each contextual filter of this display, in this order, separated by "/":'),
      ],
      'filters' => [
        '#theme' => 'item_list',
        '#list_type' => 'ol',
        '#items' => $labels,
      ],
      'tips' => [
        '#markup' => $tips,
      ],
    ];
  }

  /**
   * Gets the contextual filters of the configured view display.
   *
   * @return \Drupal\views\Plugin\views\argument\ArgumentPluginBase[]|null
   *   The contextual filter handlers in the order the view applies them, or
   *   NULL if the view or display is not known.
   */
  protected function getContextualFilters(): ?array {
    $view_id = $this->configuration['view_name'] ?? NULL;
    $display_id = $this->configuration['display_id'] ?? NULL;
    if (!$view_id || !$display_id) {
      return NULL;
    }

    $view = Views::getView($view_id);
    if (!$view || !$view->setDisplay($display_id)) {
      return NULL;
    }

    return $view->getDisplay()->getHandlers('argument');
  }

  /**
   * {@inheritdoc}
   */
  public function alterView(ViewExecutable $view, $value) {
    if (!empty($value)) {
      $arguments = [$value];
      if (preg_match('/\//', $value)) {
        $arguments = explode('/', $value);
      }

      $node = $this->routeMatch->getParameter('node');
      if (is_array($arguments)) {
        foreach ($arguments as $index => $argument) {
          if (!empty($this->tokenService->scan($argument))) {
            $arguments[$index] = $this->tokenService->replace($argument, ['node' => $node]);
          }
        }
      }

      $view->setArguments($arguments);
    }
  }

}
