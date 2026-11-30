<?php

declare(strict_types=1);

namespace Drupal\Tests\views_contextual_filters_or\Kernel;

use Drupal\Tests\views\Kernel\ViewsKernelTestBase;
use Drupal\views\Tests\ViewTestData;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the "Contextual filters OR" option isolates the OR group.
 *
 * The OR must apply only to the contextual filter (argument) conditions. Any
 * condition added to the default WHERE group by another module via
 * hook_views_query_alter() — for example the Trash module's "deleted IS NULL"
 * — must stay AND-combined, otherwise it gets swept into the OR and stops
 * constraining the result set.
 *
 * @see \Drupal\views_contextual_filters_or\Plugin\views\query\ExtendedSql::build()
 */
#[Group('views_contextual_filters_or')]
#[RunTestsInSeparateProcesses]
class ContextualFiltersOrIsolationTest extends ViewsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'views_contextual_filters_or',
    'views_contextual_filters_or_test',
  ];

  /**
   * {@inheritdoc}
   */
  public static $testViews = ['test_contextual_filters_or'];

  /**
   * The column map used to compare result sets.
   *
   * @var array
   */
  protected array $columnMap = ['id' => 'id'];

  /**
   * {@inheritdoc}
   */
  protected function setUp($import_test_views = TRUE): void {
    parent::setUp(FALSE);
    // The test view lives in the test module, not in views_test_config.
    ViewTestData::createTestViews(static::class, ['views_contextual_filters_or_test']);
  }

  /**
   * With OR disabled the two contextual filters are AND-combined.
   *
   * No row has age = 25 AND id = 3 at the same time, so the result is empty.
   * This is the baseline that proves the option actually changes the operator.
   */
  public function testAndIsDefault(): void {
    $view = Views::getView('test_contextual_filters_or');
    $this->setContextualFiltersOr($view, FALSE);
    $this->executeView($view, ['25', '3']);

    $this->assertIdenticalResultset($view, [], $this->columnMap);
    $view->destroy();
  }

  /**
   * With OR enabled the two contextual filters are OR-combined.
   *
   * Passing age = 25 (John, id 1) OR id = 3 (Ringo) returns both rows.
   */
  public function testContextualFiltersAreCombinedOr(): void {
    $view = Views::getView('test_contextual_filters_or');
    $this->executeView($view, ['25', '3']);

    $expected = [
      ['id' => 1],
      ['id' => 3],
    ];
    $this->assertIdenticalResultset($view, $expected, $this->columnMap);
    $view->destroy();
  }

  /**
   * A condition added by another module stays AND-combined, not OR'd.
   *
   * This is the regression test for the Trash incompatibility: a foreign
   * condition added to group 0 during hook_views_query_alter() ("name <>
   * 'Ringo'", standing in for "deleted IS NULL") must keep constraining the
   * result. With OR enabled, the contextual filters return John (age 25) and
   * Ringo (id 3); the foreign AND condition then removes Ringo, leaving only
   * John.
   *
   * Before the fix the foreign condition was swept into the OR group, so it no
   * longer excluded anything and every row matched (here: all five rows).
   */
  public function testForeignConditionStaysAnd(): void {
    \Drupal::state()->set('views_contextual_filters_or_test.excluded_name', 'Ringo');

    $view = Views::getView('test_contextual_filters_or');
    $this->executeView($view, ['25', '3']);

    $expected = [
      ['id' => 1],
    ];
    $this->assertIdenticalResultset($view, $expected, $this->columnMap);
    $this->assertCount(1, $view->result);
    $view->destroy();
  }

  /**
   * Sets the contextual_filters_or query option on the default display.
   *
   * @param \Drupal\views\ViewExecutable $view
   *   The view to configure.
   * @param bool $enabled
   *   Whether the OR option should be enabled.
   */
  protected function setContextualFiltersOr($view, bool $enabled): void {
    $display = $view->storage->get('display');
    $display['default']['display_options']['query']['options']['contextual_filters_or'] = $enabled;
    $view->storage->set('display', $display);
  }

}
