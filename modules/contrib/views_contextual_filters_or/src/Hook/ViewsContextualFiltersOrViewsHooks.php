<?php

namespace Drupal\views_contextual_filters_or\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Hook implementations for views_contextual_filters_or.
 */
class ViewsContextualFiltersOrViewsHooks {

  /**
   * Implements hook_views_plugins_query_alter().
   */
  #[Hook('views_plugins_query_alter')]
  public function viewsPluginsQueryAlter(array &$plugins) {
    if (!empty($plugins['views_query'])) {
      $plugins['views_query']['class'] = 'Drupal\views_contextual_filters_or\Plugin\views\query\ExtendedSql';
    }
    if (!empty($plugins['search_api_query'])) {
      $plugins['search_api_query']['class'] = 'Drupal\views_contextual_filters_or\Plugin\views\query\ExtendedSearchApiQuery';
    }
  }

  /**
   * Implements hook_views_plugins_display_alter().
   */
  #[Hook('views_plugins_display_alter')]
  public function viewsPluginsDisplayAlter(array &$plugins) {
    if (!empty($plugins['entity_reference'])) {
      $plugins['entity_reference']['class'] = 'Drupal\views_contextual_filters_or\Plugin\views\display\ExtendedEntityReference';
    }
  }

}
