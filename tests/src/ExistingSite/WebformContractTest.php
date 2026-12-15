<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Tests\ExistingSite;

use Drupal\webform\Entity\Webform;
use Iqual\IcmsTestSuite\ExistingSite\IcmsGraphQlExistingSiteBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the shipped `contact` webform is exposed to the frontend.
 *
 * The frontend renders forms from `webformById(id:) { form { elements } }`:
 * every element's metadata (key, type, title, required) drives the Vue form.
 * A webform that stops being exposed through graphql_webform (access, schema
 * extension, a renamed element property) leaves the contact page with an
 * empty form. Only the webform ICMS ships is asserted, and the test skips
 * itself where a project deleted or closed it.
 *
 * Projects rework the contact form, so the elements are not compared to a
 * fixed list and not every element has to be found: one a project nests
 * deeper than the query reaches, restricts or removes in a form alter is
 * tolerated. What must hold is that the form resolves for a visitor, that its
 * input elements are exposed at all, and that each exposed one carries intact
 * metadata.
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
      $this->skipDeviation("The GraphQL server does not enable the 'webform' schema extension.");
    }
    if (!Webform::load('contact')) {
      $this->skipDeviation("The 'contact' webform does not exist on this site.");
    }
    $this->setUpVisitor(['access content']);
  }

  /**
   * The contact webform resolves with the metadata of its input elements.
   */
  public function testContactWebformResolvesItsElements(): void {
    $webform = Webform::load('contact');
    if (!$webform->isOpen()) {
      $this->skipDeviation("The 'contact' webform is closed on this site, so the frontend does not render it.");
    }

    $result = $this->getQueryResult(<<<GQL
query webformById(\$id: String!) {
  webformById(id: \$id) {
    label
    id
    form {
      elements {
        {$this->elementsSelection(4)}
      }
    }
  }
}
GQL, ['id' => 'contact']);
    $this->assertSame([], $result->errors, 'GraphQL errors: ' . json_encode($result->errors));

    $data = $result->data['webformById'] ?? NULL;
    $this->assertNotNull($data, 'The contact webform is returned to visitors.');
    $this->assertSame('contact', $data['id']);
    $this->assertNotEmpty($data['label'], 'The webform has a label.');
    $this->assertNotEmpty($data['form']['elements'] ?? NULL, 'The webform exposes its elements.');

    // The input elements reach the frontend with their metadata, wherever a
    // project nests them (fieldset, flexbox, wizard page): the children of a
    // container are exposed under that container, not at the top level.
    $inputs = $webform->getElementsInitializedFlattenedAndHasValue();
    if (!$inputs) {
      return;
    }
    $exposed = [];
    $this->collectExposedElements($data['form']['elements'], $exposed);
    $found = array_intersect_key($inputs, $exposed);
    $this->assertNotEmpty($found, 'At least one input element of the contact webform (' . implode(', ', array_keys($inputs)) . ') is exposed; exposed: ' . (implode(', ', array_keys($exposed)) ?: 'none') . '.');

    foreach ($found as $key => $element) {
      // graphql_webform exposes the id of the element plugin, which is the
      // `#type` for the elements webform knows and its fallback plugin for a
      // type only the project knows.
      $this->assertSame($element['#webform_plugin_id'] ?? $element['#type'], $exposed[$key]['type'], "The element '$key' is exposed with its element type.");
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
