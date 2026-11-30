<?php

namespace Drupal\views_contextual_filters_or\Hook;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Hook implementations for views_contextual_filters_or.
 */
class ViewsContextualFiltersOrHooks {

  public function __construct(
    protected ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Implements hook_config_schema_info_alter().
   */
  #[Hook('config_schema_info_alter')]
  public function configSchemaInfoAlter(&$definitions) {
    $definitions['views.query.views_query']['mapping']['contextual_filters_or'] = [
      'type' => 'boolean',
      'label' => 'Contextual filters OR',
    ];
    if ($this->moduleHandler->moduleExists('search_api')) {
      $definitions['views.query.search_api_query']['mapping']['contextual_filters_or'] = $definitions['views.query.views_query']['mapping']['contextual_filters_or'];
    }
  }

}
