<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Tests\ExistingSite;

use Drupal\webform\Entity\Webform;
use Iqual\IcmsTestSuite\ExistingSite\IcmsGraphQlExistingSiteBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the shipped `contact` webform is exposed to the frontend.
 *
 * The frontend renders forms from `webformById(id:)`: every element's
 * metadata (key, type, title, required) drives the Vue form. A webform that
 * stops being exposed through graphql_webform (access, schema extension, a
 * renamed element property) leaves the contact page with an empty form. Only
 * the webform ICMS ships is asserted; projects delete or replace it and skip
 * this test then.
 */
#[Group('icms')]
#[Group('icms_webform')]
class WebformContractTest extends IcmsGraphQlExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!\Drupal::moduleHandler()->moduleExists('webform')) {
      $this->markTestSkipped('The webform module is not installed on this site.');
    }
    $extensions = $this->getGraphqlServer()->get('schema_configuration')['core_composable']['extensions'] ?? [];
    if (empty($extensions['webform'])) {
      $this->markTestSkipped("The GraphQL server does not enable the 'webform' schema extension.");
    }
    if (!Webform::load('contact')) {
      $this->markTestSkipped("The 'contact' webform does not exist on this site.");
    }
    $this->setUpCurrentUser(permissions: ['access content']);
  }

  /**
   * The contact webform resolves with the metadata of all its elements.
   */
  public function testContactWebformResolvesItsElements(): void {
    $webform = Webform::load('contact');
    if (!$webform->isOpen()) {
      $this->markTestSkipped("The 'contact' webform is not open on this site.");
    }

    $result = $this->getQueryResult(<<<GQL
query webformById(\$id: String!) {
  webformById(id: \$id) {
    label
    id
    elements {
      {$this->elementsSelection(4)}
    }
  }
}
GQL, ['id' => 'contact']);
    $this->assertSame([], $result->errors, 'GraphQL errors: ' . json_encode($result->errors));

    $data = $result->data['webformById'] ?? NULL;
    $this->assertNotNull($data, 'The contact webform is returned to visitors.');
    $this->assertSame('contact', $data['id']);
    $this->assertNotEmpty($data['label'], 'The webform has a label.');
    $this->assertNotEmpty($data['elements'], 'The webform exposes its elements.');

    // Every input element of the webform reaches the frontend with its
    // metadata, wherever a project nests it (fieldset, flexbox, wizard page):
    // the children of a container are exposed under that container, not at
    // the top level. Layout and action elements are exposed differently.
    $exposed = [];
    $this->collectExposedElements($data['elements'], $exposed);
    foreach ($webform->getElementsInitializedFlattenedAndHasValue() as $key => $element) {
      $this->assertArrayHasKey($key, $exposed, "The element '$key' of the contact webform is exposed.");
      $this->assertSame($element['#type'], $exposed[$key]['type'], "The element '$key' keeps its type.");
      // Elements such as `hidden` have no title.
      if (!empty($element['#title'])) {
        $this->assertNotEmpty($exposed[$key]['title'], "The element '$key' has a title.");
      }
    }
  }

  /**
   * Builds the selection set for the elements, nested to the given depth.
   *
   * GraphQL has no recursion: containers (fieldsets, flexboxes, wizard pages)
   * expose their children as `elements`, so the nesting is spelled out.
   */
  protected function elementsSelection(int $depth): string {
    $nested = $depth > 1
      ? '... on WebformElementContainerBase { elements { ' . $this->elementsSelection($depth - 1) . ' } }'
      : '';
    return <<<GQL
... on WebformElement {
  metadata {
    key
    type
    title
    required
  }
}
... on WebformElementWebformActions {
  submitLabel
}
$nested
GQL;
  }

  /**
   * Collects the metadata of all elements, at any depth, keyed by element key.
   *
   * @param array $elements
   *   The GraphQL `elements` result.
   * @param array $exposed
   *   The collected metadata, by reference.
   */
  protected function collectExposedElements(array $elements, array &$exposed): void {
    foreach ($elements as $element) {
      if (!empty($element['metadata']['key'])) {
        $exposed[$element['metadata']['key']] = $element['metadata'];
      }
      if (!empty($element['elements'])) {
        $this->collectExposedElements($element['elements'], $exposed);
      }
    }
  }

}
