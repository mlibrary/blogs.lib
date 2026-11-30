<?php

namespace Drupal\Tests\glightbox\Kernel;

use Drupal\file\Entity\File;
use Drupal\glightbox\Hook\GlightboxHooks;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\responsive_image\Entity\ResponsiveImageStyle;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests GLightbox formatter rendering through the field API.
 *
 * @group glightbox
 */
#[Group('glightbox')]
#[RunTestsInSeparateProcesses]
class FormatterRenderingTest extends KernelTestBase {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'image',
    'media',
    'breakpoint',
    'responsive_image',
    'responsive_image_test_module',
    'glightbox',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests normal and responsive formatter rendering.
   *
   * @dataProvider formatterCases
   */
  #[DataProvider('formatterCases')]
  public function testFormatterRendering(array $case): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installConfig(['system', 'media', 'image', 'glightbox']);

    ResponsiveImageStyle::create([
      'id' => 'fixture_responsive',
      'label' => 'Fixture responsive',
      'breakpoint_group' => 'responsive_image_test_module',
      'fallback_image_style' => 'thumbnail',
      'image_style_mappings' => [
        [
          'breakpoint_id' => 'responsive_image_test_module.empty',
          'multiplier' => '1x',
          'image_mapping_type' => 'image_style',
          'image_mapping' => 'thumbnail',
        ],
      ],
    ])->save();

    $uri = 'public://fixture.png';
    $bytes = file_get_contents(DRUPAL_ROOT . '/core/tests/fixtures/files/image-test.png');
    $this->assertNotFalse($bytes);
    $this->assertNotFalse(file_put_contents($uri, $bytes));
    $file = File::create(['uri' => $uri, 'status' => 1]);
    $file->save();
    $dimensions = getimagesize($uri);
    $this->assertNotFalse($dimensions);

    $media_type = $this->createMediaType('image', [
      'id' => 'fixture_image',
      'label' => 'Fixture image',
    ]);
    $source_field = $media_type->getSource()
      ->getSourceFieldDefinition($media_type)
      ->getName();
    $media = Media::create([
      'bundle' => $media_type->id(),
      'name' => 'Fixture media',
      $source_field => [
        'target_id' => $file->id(),
        'alt' => 'Fixture alt',
        'title' => 'Fixture title',
        'width' => $dimensions[0],
        'height' => $dimensions[1],
      ],
    ]);

    $settings = [
      'glightbox_node_style' => '',
      'glightbox_image_style' => '',
      'glightbox_gallery' => 'none',
      'glightbox_caption' => 'entity_title',
      'glightbox_caption_description' => 'none',
    ];
    if ($case['formatter'] === 'glightbox_responsive') {
      $settings['glightbox_responsive_node_style'] = 'fixture_responsive';
      $settings['glightbox_responsive_image_style'] = '';
    }
    $expected_href = $this->container->get('file_url_generator')
      ->generateAbsoluteString($uri);
    $renderer = $this->container->get('renderer');
    $render = function () use ($media, $source_field, $case, $settings, $renderer): string {
      $build = $media->get($source_field)->view([
        'type' => $case['formatter'],
        'label' => 'hidden',
        'settings' => $settings,
      ]);
      return (string) $renderer->renderInIsolation($build);
    };

    $output = $render();
    $this->assertStringContainsString('href="' . $expected_href . '"', $output);
    $this->assertStringContainsString('<img', $output);
    $this->assertStringContainsString('data-glightbox="title: Fixture media"', $output);
    $this->assertStringContainsString('class="glightbox"', $output);
    $this->assertStringContainsString('alt="Fixture alt"', $output);
    $this->assertStringContainsString('title="Fixture title"', $output);
    if ($case['formatter'] === 'glightbox_responsive') {
      $this->assertStringContainsString('srcset=', $output);
    }

    $this->container->get('theme.registry')->reset();
    $second_output = $render();
    $this->assertStringContainsString($expected_href, $second_output);
    $this->assertStringContainsString('class="glightbox"', $second_output);

    $hooks = $this->container->get(GlightboxHooks::class)->theme();
    if (version_compare(\Drupal::VERSION, '11.2', '>=')) {
      foreach (['glightbox_formatter', 'glightbox_responsive_formatter'] as $hook) {
        $this->assertArrayNotHasKey('file', $hooks[$hook]);
        $this->assertArrayHasKey('initial preprocess', $hooks[$hook]);
        $this->assertIsCallable($hooks[$hook]['initial preprocess']);
      }
    }
    else {
      $this->assertSame('glightbox.theme.inc', $hooks['glightbox_formatter']['file']);
      $this->assertSame('glightbox.theme.inc', $hooks['glightbox_responsive_formatter']['file']);
    }
  }

  /**
   * Provides the formatter cases.
   */
  public static function formatterCases(): array {
    return [
      'normal' => [
        [
          'formatter' => 'glightbox',
        ],
      ],
      'responsive' => [
        [
          'formatter' => 'glightbox_responsive',
        ],
      ],
    ];
  }

}
