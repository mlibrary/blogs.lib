<?php

namespace Drupal\views_contextual_filters_or\Plugin\views\query;

use Drupal\Core\Form\FormStateInterface;
use Drupal\views\Plugin\views\query\Sql;
use Drupal\views\ViewExecutable;

/**
 * Object used to create a SELECT query.
 */
class ExtendedSql extends Sql {

  /**
   * Define the options for the plugin.
   */
  protected function defineOptions() {
    $options = parent::defineOptions();

    $options['contextual_filters_or'] = [
      'default' => FALSE,
    ];

    return $options;
  }

  /**
   * Add settings for the ui.
   */
  public function buildOptionsForm(&$form, FormStateInterface $form_state) {
    parent::buildOptionsForm($form, $form_state);

    $form['contextual_filters_or'] = [
      '#title' => t('Contextual filters OR'),
      '#description' => t('Contextual filters applied to OR logic.'),
      '#type' => 'checkbox',
      '#default_value' => !empty($this->options['contextual_filters_or']),
    ];
  }

  /**
   * {@inheritdoc}
   *
   * Isolates the contextual filter conditions into their own OR group so that
   * conditions other modules add to the default group (for example the Trash
   * module's "deleted IS NULL", added through hook_views_query_alter()) stay
   * AND-combined instead of being swept into the OR.
   *
   * When the contextual_filters_or option is on, group 0 is created as an OR
   * group (see addWhere()), so any condition added to it afterwards would be
   * OR'd with the contextual filters. This override moves only the
   * argument-generated conditions into a dedicated OR group and resets group 0
   * back to AND.
   */
  public function build(ViewExecutable $view) {
    if (!empty($this->options['contextual_filters_or']) && !empty($view->argument) && !empty($this->where[0]['conditions'])) {
      // Collect the field identifiers added by each contextual filter argument.
      $argument_fields = [];
      foreach ($view->argument as $argument) {
        if (!empty($argument->tableAlias) && !empty($argument->realField)) {
          $argument_fields[] = $argument->tableAlias . '.' . $argument->realField;
        }
      }

      if (!empty($argument_fields)) {
        // Separate group 0 conditions into contextual vs. non-contextual.
        // Conditions from addWhere() have field = 'table.field'.
        // Conditions from addWhereExpression() (e.g. NumericArgument) have
        // field = 'table.field = :placeholder', so we match by prefix.
        $contextual_conditions = [];
        $other_conditions = [];
        foreach ($this->where[0]['conditions'] as $condition) {
          $is_contextual = FALSE;
          if (isset($condition['field']) && is_string($condition['field'])) {
            foreach ($argument_fields as $field) {
              if ($condition['field'] === $field || strpos($condition['field'], $field . ' ') === 0) {
                $is_contextual = TRUE;
                break;
              }
            }
          }
          if ($is_contextual) {
            $contextual_conditions[] = $condition;
          }
          else {
            $other_conditions[] = $condition;
          }
        }

        if (!empty($contextual_conditions)) {
          // Create a new OR group for contextual filter conditions only.
          $or_group = max(array_keys($this->where)) + 1;
          $this->setWhereGroup('OR', $or_group);
          $this->where[$or_group]['conditions'] = $contextual_conditions;

          // Reset group 0 to AND so that conditions added later via
          // hook_views_query_alter() (e.g. Trash's "deleted IS NULL") land in
          // their own AND group.
          $this->where[0]['conditions'] = $other_conditions;
          $this->where[0]['type'] = 'AND';
        }
      }
    }

    parent::build($view);
  }

  /**
   * Add a simple WHERE clause to the query.
   *
   * The caller is responsible for
   * ensuring that all fields are fully qualified (TABLE.FIELD) and that
   * the table already exists in the query.
   *
   * The $field, $value and $operator arguments can also be passed in with a
   * single DatabaseCondition object, like this:
   * @code
   * $this->query->addWhere(
   *   $this->options['group'],
   *   db_or()
   *     ->condition($field, $value, 'NOT IN')
   *     ->condition($field, $value, 'IS NULL')
   * );
   * @endcode
   *
   * @param string $group
   *   The WHERE group to add these to; groups are used to create AND/OR
   *   sections. Groups cannot be nested. Use 0 as the default group.
   *   If the group does not yet exist it will be created as an AND group.
   * @param string $field
   *   The name of the field to check.
   * @param string|array|null $value
   *   The value to test the field against. In most cases, this is a scalar.
   *   For more complex options, it is an array. The meaning of each element in
   *   the array is dependent on the $operator.
   * @param string|null $operator
   *   The comparison operator, such as =, <, or >=. It also accepts more
   *   complex options such as IN, LIKE, LIKE BINARY, or BETWEEN. Defaults to =.
   *   If $field is a string you have to use 'formula' here.
   *
   * @see \Drupal\Core\Database\Query\ConditionInterface::condition()
   * @see \Drupal\Core\Database\Query\Condition
   */
  public function addWhere($group, $field, $value = NULL, $operator = NULL) {
    // Ensure all variants of 0 are actually 0. Thus '', 0 and NULL are all
    // the default group.
    if (empty($group)) {
      $group = 0;
    }

    // Check for a group.
    if (!isset($this->where[$group])) {
      $op = $this->options['contextual_filters_or'] ? 'OR' : 'AND';
      $this->setWhereGroup($op, $group);
    }

    $this->where[$group]['conditions'][] = [
      'field' => $field,
      'value' => $value,
      'operator' => $operator,
    ];
  }

  /**
   * Add a complex WHERE clause to the query.
   *
   * The caller is responsible for ensuring that all fields are fully qualified
   * (TABLE.FIELD) and that the table already exists in the query.
   * Internally the dbtng method "where" is used.
   *
   * @param string $group
   *   The WHERE group to add these to; groups are used to create AND/OR
   *   sections. Groups cannot be nested. Use 0 as the default group.
   *   If the group does not yet exist it will be created as an AND group.
   * @param string $snippet
   *   The snippet to check. This can be either a column or
   *   a complex expression like "UPPER(table.field) = 'value'".
   * @param array $args
   *   An associative array of arguments.
   *
   * @see QueryConditionInterface::where()
   */
  public function addWhereExpression($group, $snippet, $args = []) {
    // Ensure all variants of 0 are actually 0. Thus '', 0 and NULL are all
    // the default group.
    if (empty($group)) {
      $group = 0;
    }

    // Check for a group.
    if (!isset($this->where[$group])) {
      $op = $this->options['contextual_filters_or'] ? 'OR' : 'AND';
      $this->setWhereGroup($op, $group);
    }

    $this->where[$group]['conditions'][] = [
      'field' => $snippet,
      'value' => $args,
      'operator' => 'formula',
    ];
  }

  /**
   * Add a complex HAVING clause to the query.
   *
   * The caller is responsible for ensuring that all fields are fully qualified
   * (TABLE.FIELD) and that the table and an appropriate GROUP BY already exist
   * in the query. Internally the dbtng method "having" is used.
   *
   * @param string $group
   *   The HAVING group to add these to; groups are used to create AND/OR
   *   sections. Groups cannot be nested. Use 0 as the default group.
   *   If the group does not yet exist it will be created as an AND group.
   * @param string $snippet
   *   The snippet to check. This can be either a column or
   *   a complex expression like "COUNT(table.field) > 3".
   * @param array $args
   *   An associative array of arguments.
   *
   * @see QueryConditionInterface::having()
   */
  public function addHavingExpression($group, $snippet, $args = []) {
    // Ensure all variants of 0 are actually 0. Thus '', 0 and NULL are all
    // the default group.
    if (empty($group)) {
      $group = 0;
    }

    // Check for a group.
    if (!isset($this->having[$group])) {
      $op = $this->options['contextual_filters_or'] ? 'OR' : 'AND';
      $this->setWhereGroup($op, $group, 'having');
    }

    // Add the clause and the args.
    $this->having[$group]['conditions'][] = [
      'field' => $snippet,
      'value' => $args,
      'operator' => 'formula',
    ];
  }

}
