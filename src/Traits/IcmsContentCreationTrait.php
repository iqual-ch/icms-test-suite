<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Traits;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\Plugin\Validation\Constraint\ValidReferenceConstraint;
use Drupal\Core\Site\Settings;
use Drupal\Core\Url;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\taxonomy\Entity\Term;

/**
 * Creates content that is cleaned up after the test.
 *
 * Projects add required fields to ICMS bundles (e.g. Domain Access adds
 * `field_domain_access` to every node type). The suite cannot know their
 * values, so a project provides them in its settings, per entity type and
 * bundle (`*` applies to every bundle):
 *
 * @code
 * $settings['icms_test_suite']['content']['node']['*'] = [
 *   'field_domain_access' => ['wks'],
 * ];
 * @endcode
 *
 * Without them a test that needs content skips itself with the validation
 * errors instead of failing.
 *
 * Requires DTT's `markEntityForCleanup()` and `getRandomGenerator()`.
 */
trait IcmsContentCreationTrait {

  /**
   * Creates and saves a node, flagged for clean-up.
   *
   * Pages are moderated (editorial workflow): saving without a moderation
   * state leaves them as an unpublished draft, so `published` is the default
   * wherever the bundle is moderated.
   *
   * @param array $values
   *   Field values; `type` defaults to `icms_page`.
   */
  protected function createIcmsNode(array $values = []): NodeInterface {
    $values += ['type' => 'icms_page'];
    $values += $this->getIcmsContentDefaults('node', $values['type']);
    $values += [
      'title' => $this->getRandomGenerator()->sentences(3),
      'status' => TRUE,
    ];
    if ($this->isIcmsBundleModerated('node', $values['type'])) {
      $values += ['moderation_state' => 'published'];
    }
    $node = Node::create($values);
    $this->fillRequiredFields($node);
    $this->skipUnlessValid($node);
    $node->save();
    $this->markEntityForCleanup($node);
    return $node;
  }

  /**
   * Creates a page with a translation in every site language.
   *
   * The source translation is in the default language. Languages are only
   * added where the content type is translatable, so a monolingual project
   * (or one that disabled translation for pages) gets a single translation;
   * callers iterate over getIcmsNodeLangcodes() instead of the site languages.
   * Every translation gets a unique title, so its alias is unique as well.
   *
   * @param array $values
   *   Field values of the source translation; see createIcmsNode().
   */
  protected function createIcmsNodeWithTranslations(array $values = []): NodeInterface {
    $default = $this->getDefaultLangcode();
    $values += ['langcode' => $default, 'title' => $this->getUniqueIcmsTitle($values['langcode'] ?? $default)];
    $node = $this->createIcmsNode($values);
    $type = $node->bundle();
    if (!\Drupal::moduleHandler()->moduleExists('content_translation') || !\Drupal::service('content_translation.manager')->isEnabled('node', $type)) {
      return $node;
    }
    foreach (array_diff($this->getSiteLangcodes(), [$node->language()->getId()]) as $langcode) {
      // Saved through the translation object: pathauto generates the alias of
      // the translation a save is called on, like the translation form does.
      $this->addIcmsTranslation($node, $langcode, ['title' => $this->getUniqueIcmsTitle($langcode)])->save();
    }
    return $node;
  }

  /**
   * Adds a translation the way the translation form does; does not save it.
   *
   * Content translation keeps the language a translation was made from in
   * `content_translation_source`. Left at its default `und`, saving the
   * translation fails where a translatable field synchronizes columns
   * (`translation_sync`) and has a value, e.g. from a default value: the
   * synchronizer loads the `und` translation ("Invalid translation language
   * (und)"). The source is the entity's original language. The project's
   * settings defaults are set on the translation as well.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity to translate.
   * @param string $langcode
   *   The language of the translation.
   * @param array $values
   *   Field values of the translation.
   */
  protected function addIcmsTranslation(ContentEntityInterface $entity, string $langcode, array $values = []): ContentEntityInterface {
    $source = $entity->getUntranslated()->language()->getId();
    $translation = $entity->addTranslation($langcode, $values + $this->getIcmsContentDefaults($entity->getEntityTypeId(), $entity->bundle()));
    if (\Drupal::moduleHandler()->moduleExists('content_translation')) {
      $manager = \Drupal::service('content_translation.manager');
      if ($manager->isEnabled($entity->getEntityTypeId(), $entity->bundle())) {
        $manager->getTranslationMetadata($translation)->setSource($source);
      }
    }
    return $translation;
  }

  /**
   * Returns the langcodes a node has a translation in.
   *
   * @return string[]
   *   The langcodes, source translation first.
   */
  protected function getIcmsNodeLangcodes(NodeInterface $node): array {
    return array_keys($node->getTranslationLanguages());
  }

  /**
   * Returns the path of a node translation as the frontend requests it.
   *
   * Language prefix and alias included, e.g. `/de/ueber-uns`. Always a path:
   * see getIcmsUrlPath().
   */
  protected function getIcmsNodePath(NodeInterface $node, string $langcode): string {
    $language = \Drupal::languageManager()->getLanguage($langcode);
    $url = Url::fromRoute('entity.node.canonical', ['node' => $node->id()], ['language' => $language])
      ->toString(TRUE)
      ->getGeneratedUrl();
    return $this->getIcmsUrlPath($url);
  }

  /**
   * Returns the path of a URL Drupal generated, without scheme and host.
   *
   * Drupal generates absolute URLs where a project binds content or languages
   * to hosts (Domain Source, domain-based language negotiation). The frontend
   * routes by path, and so do the suite's comparisons.
   */
  protected function getIcmsUrlPath(string $url): string {
    return (string) (parse_url($url, PHP_URL_PATH) ?: '/');
  }

  /**
   * Returns a title that is unique per call, safe to use in an alias.
   */
  protected function getUniqueIcmsTitle(string $langcode): string {
    return 'ICMS contract ' . $langcode . ' ' . strtolower($this->randomMachineName(8));
  }

  /**
   * Creates and saves a paragraph, flagged for clean-up.
   *
   * @param string $type
   *   The paragraph type, e.g. `icms_layout_text`.
   * @param array $values
   *   Additional field values.
   */
  protected function createIcmsParagraph(string $type, array $values = []): ParagraphInterface {
    $values += ['type' => $type];
    $values += $this->getIcmsContentDefaults('paragraph', $type);
    $paragraph = Paragraph::create($values);
    $this->fillRequiredFields($paragraph);
    $this->skipUnlessValid($paragraph);
    $paragraph->save();
    $this->markEntityForCleanup($paragraph);
    return $paragraph;
  }

  /**
   * Returns the project's default values for a bundle from the settings.
   */
  protected function getIcmsContentDefaults(string $entity_type_id, string $bundle): array {
    $content = Settings::get('icms_test_suite', [])['content'][$entity_type_id] ?? [];
    return ($content[$bundle] ?? []) + ($content['*'] ?? []);
  }

  /**
   * Whether a bundle is under content moderation.
   */
  protected function isIcmsBundleModerated(string $entity_type_id, string $bundle): bool {
    if (!\Drupal::moduleHandler()->moduleExists('content_moderation')) {
      return FALSE;
    }
    return \Drupal::service('content_moderation.moderation_information')
      ->shouldModerateEntitiesOfBundle(\Drupal::entityTypeManager()->getDefinition($entity_type_id), $bundle);
  }

  /**
   * Fills empty required fields with generated values where that is safe.
   *
   * Bundles require fields the suite doesn't care about (e.g. `icms_news`
   * requires topics): required plain string/text fields get random text,
   * required taxonomy references get a fresh term in the first allowed
   * vocabulary (flagged for clean-up). Anything else is left to the project's
   * settings defaults.
   */
  protected function fillRequiredFields(ContentEntityInterface $entity): void {
    foreach ($entity->getFieldDefinitions() as $name => $definition) {
      if (!$definition->isRequired() || !$entity->get($name)->isEmpty() || $definition->isComputed()) {
        continue;
      }
      $type = $definition->getType();
      if (in_array($type, ['string', 'string_long', 'text', 'text_long', 'text_with_summary'], TRUE)) {
        $entity->set($name, $this->getRandomGenerator()->sentences(2));
      }
      elseif ($type === 'entity_reference' && $definition->getSetting('target_type') === 'taxonomy_term') {
        $vocabularies = array_keys($definition->getSetting('handler_settings')['target_bundles'] ?? []);
        if (!$vocabularies) {
          continue;
        }
        $term = Term::create([
          'vid' => reset($vocabularies),
          'name' => $this->getRandomGenerator()->word(12),
          'langcode' => $entity->language()->getId(),
        ]);
        $term->save();
        $this->markEntityForCleanup($term);
        $entity->set($name, $term);
      }
    }
  }

  /**
   * Skips the test when an entity built from the suite defaults is invalid.
   *
   * A violation on a project-added field (Domain Access, a custom required
   * field) skips the test and names the setting that provides the value. So
   * does a required product field (`field_icms_*`) left empty: a project may
   * make an optional product field required, and the suite cannot tell that
   * from a product requirement it misses (in the monorepo, where the product
   * is as shipped, such a skip means the test has to provide the value). Any
   * other violation on a product field is a gap in the suite and fails, so a
   * bundle contract never goes untested behind a green skip. Tests that don't
   * depend on product fields can ignore them.
   */
  protected function skipUnlessValid(ContentEntityInterface $entity, bool $ignore_product_fields = FALSE): void {
    $product = [];
    $project = [];
    $required = [];
    $configured = $this->getIcmsContentDefaults($entity->getEntityTypeId(), $entity->bundle());
    foreach ($entity->validate() as $violation) {
      $path = $violation->getPropertyPath();
      // Moderation transitions are access-checked against the current user,
      // which is anonymous in the test process; saving is unaffected.
      if (str_starts_with($path, 'moderation_state')) {
        continue;
      }
      // So are the references a project configured in its settings: selection
      // handlers offer only what the current user may pick (Domain Access: an
      // editor's assigned domains, none to anonymous). The entity exists; a
      // reference to a missing one still counts.
      $constraint = $violation->getConstraint();
      if ($constraint instanceof ValidReferenceConstraint
        && $violation->getMessageTemplate() === $constraint->message
        && array_key_exists(explode('.', $path, 2)[0], $configured)) {
        continue;
      }
      $message = ($path ? "$path: " : '') . strip_tags((string) $violation->getMessage());
      $field = explode('.', $path, 2)[0];
      if (!str_starts_with($field, 'field_icms_')) {
        $project[] = $message;
      }
      elseif ($ignore_product_fields) {
        continue;
      }
      elseif ($entity->hasField($field) && $entity->getFieldDefinition($field)->isRequired() && $entity->get($field)->isEmpty()) {
        $project[] = $message;
        $required[$field] = $field;
      }
      else {
        $product[] = $message;
      }
    }
    if ($product) {
      $this->fail(sprintf(
        "Cannot create a valid %s '%s': a product field has an invalid value (%s). The test has to provide a valid one.",
        $entity->getEntityTypeId(),
        $entity->bundle(),
        implode('; ', $product),
      ));
    }
    if (!$project) {
      return;
    }
    $key = sprintf("\$settings['icms_test_suite']['content']['%s']['%s']", $entity->getEntityTypeId(), $entity->bundle());
    $this->markTestSkipped(sprintf(
      "Cannot create a valid %s '%s' with the suite defaults (%s). Provide the project's values via %s.%s",
      $entity->getEntityTypeId(),
      $entity->bundle(),
      implode('; ', $project),
      $key,
      $required ? sprintf(
        " That includes the product fields the project made required (%s). In the ICMS monorepo this skip means the product requires them and the test has to provide the values.",
        implode(', ', $required),
      ) : '',
    ));
  }

}
