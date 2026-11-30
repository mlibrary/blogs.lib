<?php

namespace Drupal\views_contextual_filters_or_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;
use Drupal\views\Plugin\views\query\Sql;
use Drupal\views\ViewExecutable;

/**
 * Hook implementations for views_contextual_filters_or_test.
 */
class ViewsContextualFiltersOrTestHooks {

  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * Implements hook_views_query_alter().
   *
   * Simulates a third-party module (such as Trash, which adds a
   * "deleted IS NULL" condition) injecting an extra condition into the default
   * WHERE group during the query alter phase. The condition is on a column that
   * is not one of the contextual filter fields, so it must remain AND-combined
   * with the (OR'd) contextual filters rather than being swept into the OR.
   *
   * The excluded value is read from state so individual tests can toggle the
   * behavior on and off.
   */
  #[Hook('views_query_alter')]
  public function viewsQueryAlter(ViewExecutable $view, $query): void {
    if ($view->id() !== 'test_contextual_filters_or' || !$query instanceof Sql) {
      return;
    }

    $excluded_name = $this->state->get('views_contextual_filters_or_test.excluded_name');
    if ($excluded_name !== NULL) {
      // Added to group 0, exactly like Trash's TrashViewsHooks does with
      // $query->addWhere(0, "{$alias}.deleted", NULL, 'IS NULL').
      $query->addWhere(0, 'views_test_data.name', $excluded_name, '<>');
    }
  }

}
