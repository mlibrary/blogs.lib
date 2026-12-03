<?php

namespace Drupal\viewsreference\Plugin\Validation\Constraint;

use Symfony\Component\Validator\Constraint;

/**
 * Checks if the display id is set.
 *
 * @Constraint(
 *   id = "ViewsReferenceDisplayId",
 *   label = @Translation("Views Reference Display Id", context = "Validation"),
 * )
 */
class ViewsReferenceDisplayIdConstraint extends Constraint {

  /**
   * This message will appear if the display_id is empty.
   *
   * @var string
   */
  public $message = 'Views Reference Display ID is required.';

}
