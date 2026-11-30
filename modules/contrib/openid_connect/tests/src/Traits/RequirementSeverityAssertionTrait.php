<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Traits;

use Drupal\Core\Extension\Requirement\RequirementSeverity;

/**
 * Asserts requirement severities on every supported core version.
 *
 * The expected values are spelled out here rather than taken from the module,
 * so a regression to integer severities on Drupal 11.2+ fails.
 *
 * Remove once the minimum supported core version is 11.2, and compare against
 * RequirementSeverity cases directly.
 */
trait RequirementSeverityAssertionTrait {

  /**
   * Asserts the severity of a requirement.
   *
   * @param string $case
   *   The expected RequirementSeverity case name: "Info", "OK", "Warning" or
   *   "Error".
   * @param array $requirement
   *   The requirement.
   */
  protected function assertRequirementSeverity(string $case, array $requirement): void {
    $this->assertArrayHasKey('severity', $requirement);
    if (enum_exists(RequirementSeverity::class)) {
      // Drupal 11.2+ deprecates integer severities.
      $expected = match ($case) {
        'Info' => RequirementSeverity::Info,
        'OK' => RequirementSeverity::OK,
        'Warning' => RequirementSeverity::Warning,
        'Error' => RequirementSeverity::Error,
      };
    }
    else {
      // Older core versions only know the REQUIREMENT_* integers.
      $expected = match ($case) {
        'Info' => -1,
        'OK' => 0,
        'Warning' => 1,
        'Error' => 2,
      };
    }
    $this->assertSame($expected, $requirement['severity']);
  }

}
