<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Tests\ExistingSite;

use Drupal\Core\File\FileExists;
use Drupal\field\Entity\FieldConfig;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\media\MediaInterface;
use Iqual\IcmsTestSuite\ExistingSite\IcmsGraphQlExistingSiteBase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests that media document links resolve to the file URL over GraphQL.
 *
 * Button links (and every other component using the shared `linkUrl`
 * fragment) rely on links stored as `entity:media/N` resolving to
 * `EntityCanonicalUrl` with a `mediaFileUrl`. Links stored differently
 * (e.g. `internal:/media/N`) silently resolve to a URL type without an
 * entity, and the frontend falls back to the unrouted media path. This
 * locks in the backend half of that contract, and that the media path itself
 * serves the file on the frontend domain.
 *
 * The second half is the media the frontend renders: one media of each type
 * ICMS ships (image, document, video, audio, icon, remote video) must expose
 * the fields of the frontend's media fragments. A project that removed a media
 * type skips its test.
 */
#[Group('icms')]
class MediaLinkResolutionTest extends IcmsGraphQlExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // With standalone media URLs disabled, the media "canonical" route is the
    // edit form, so validating an entity:media/N link checks update access -
    // the same access an editor saving such a link has.
    $this->setUpCurrentUser(permissions: [
      'access content',
      'view media',
      'update any media',
    ]);
  }

  /**
   * A button link stored as entity:media/N resolves to the file URL.
   */
  public function testButtonMediaLinkResolvesToFileUrl(): void {
    $media = $this->createDocumentMedia();
    $file = $media->get('field_media_document')->entity;

    $button = $this->createIcmsParagraph('icms_button_element', [
      'field_icms_link_label' => 'Download',
      'field_icms_link' => [
        'uri' => 'entity:media/' . $media->id(),
      ],
    ]);

    // Give the paragraph its regular hosting chain (button element inside a
    // layout inside a page), since paragraph access is delegated to the
    // parent entity.
    $layout = $this->createIcmsParagraph('icms_layout_call_to_action', [
      'field_icms_buttons' => [$button],
    ]);
    $this->createIcmsNode(['field_icms_paragraphs' => [$layout]]);

    $result = $this->getQueryResult(
      $this->getQueryFromFile('query.get_icms_button_media_link_by_uuid.graphql'),
      ['uuid' => $button->uuid()],
    );

    $this->assertSame([], $result->errors, 'GraphQL errors: ' . json_encode($result->errors));

    $uri = $result->data['entityByUuid']['link']['uri'] ?? NULL;
    $this->assertNotNull($uri, 'The button link resolved to a URL.');
    $this->assertSame(
      $file->createFileUrl(),
      $uri['entity']['mediaFileUrl']['path'] ?? NULL,
      'The media link resolves to the document file URL.',
    );
  }

  /**
   * The media path (stored document links) serves the file on the frontend.
   */
  public function testMediaPathServesFileOnFrontend(): void {
    $media = $this->createDocumentMedia();
    $frontend = \Drupal::service('icms_core_logic.backend_domain')->getFrontendUrl(Request::create($this->baseUrl));
    $url = rtrim((string) $frontend, '/') . $media->toUrl()->toString();

    $options = ['http_errors' => FALSE, 'verify' => FALSE];

    $response = \Drupal::httpClient()->get($url, $options);
    $this->assertSame(200, $response->getStatusCode(), $url);
    $this->assertStringStartsWith('text/plain', $response->getHeaderLine('Content-Type'), $url);
    $this->assertSame('ICMS test document.', (string) $response->getBody());
    $this->assertFalse($response->hasHeader('X-Robots-Tag'), 'Documents are indexable.');

    // `?dl=1` forces a download.
    $response = \Drupal::httpClient()->get("$url?dl=1", $options);
    $this->assertStringStartsWith('attachment', $response->getHeaderLine('Content-Disposition'), "$url?dl=1");
    $this->assertSame('ICMS test document.', (string) $response->getBody());
  }

  /**
   * An image resolves its file URL, dimensions, focal point and a derivative.
   *
   * The frontend builds responsive images from `derivative(style:)` and
   * positions them with the focal point; a missing image style, a lost
   * `graphql_focal_point` extension or a changed crop type turns every image
   * into an unfocused or empty one.
   */
  public function testImageMediaResolvesDerivativeAndFocalPoint(): void {
    if (!function_exists('imagecreatetruecolor')) {
      $this->markTestSkipped('PHP GD is not available to generate the test image.');
    }
    $image = imagecreatetruecolor(40, 40);
    ob_start();
    imagepng($image);
    $data = (string) ob_get_clean();

    $media = $this->createFileMedia('image', $data, 'png');
    $file = $media->get($this->getSourceFieldName('image'))->entity;
    $style = $this->getImageStyleEnumValue();

    // The focal point is a project-optional module: asserted only when the
    // site has it, query and assertions alike.
    $has_focal_point = \Drupal::moduleHandler()->moduleExists('focal_point');
    $focal = NULL;
    $crop_type = \Drupal::config('focal_point.settings')->get('crop_type') ?: 'focal_point';
    if ($has_focal_point && \Drupal::entityTypeManager()->getStorage('crop_type')->load($crop_type)) {
      $width = (int) $media->get($this->getSourceFieldName('image'))->width;
      $height = (int) $media->get($this->getSourceFieldName('image'))->height;
      $manager = \Drupal::service('focal_point.manager');
      $crop = $manager->getCropEntity($file, $crop_type);
      $manager->saveCropEntity(25, 75, $width, $height, $crop);
      $this->markEntityForCleanup($crop);
      $focal = ['xNormalized' => 0.25, 'yNormalized' => 0.75];
    }

    $focal_selection = $has_focal_point ? 'focalPoint { xNormalized yNormalized }' : '';
    $result = $this->getQueryResult(<<<GQL
query image(\$uuid: String!, \$style: ImageStyleId!) {
  entityByUuid(entityType: MEDIA, uuid: \$uuid) {
    ... on MediaImage {
      sourceUrl: mediaFileUrl { path }
      fieldMediaImage {
        width
        height
        derivative(style: \$style) { urlPath }
        $focal_selection
      }
    }
  }
}
GQL, ['uuid' => $media->uuid(), 'style' => $style]);
    $this->assertSame([], $result->errors, 'GraphQL errors: ' . json_encode($result->errors));

    $data = $result->data['entityByUuid'] ?? [];
    $this->assertSame($file->createFileUrl(), $data['sourceUrl']['path'] ?? NULL, 'The image resolves its file URL.');
    $this->assertSame(40, $data['fieldMediaImage']['width'] ?? NULL, 'The image resolves its width.');
    $this->assertSame(40, $data['fieldMediaImage']['height'] ?? NULL, 'The image resolves its height.');
    $this->assertNotEmpty($data['fieldMediaImage']['derivative']['urlPath'] ?? NULL, "The image resolves a derivative URL for the image style '$style'.");
    $this->assertStringContainsString('/styles/', $data['fieldMediaImage']['derivative']['urlPath'], 'The derivative URL is an image style URL.');
    if ($has_focal_point) {
      $this->assertNotNull($data['fieldMediaImage']['focalPoint'] ?? NULL, 'The image resolves a focal point.');
    }
    if ($focal) {
      $this->assertEqualsWithDelta($focal['xNormalized'], $data['fieldMediaImage']['focalPoint']['xNormalized'], 0.001, 'The focal point x is the one saved in the crop.');
      $this->assertEqualsWithDelta($focal['yNormalized'], $data['fieldMediaImage']['focalPoint']['yNormalized'], 0.001, 'The focal point y is the one saved in the crop.');
    }
  }

  /**
   * A document resolves its file URL.
   */
  public function testDocumentMediaResolvesFileUrl(): void {
    $this->assertFileMediaResolvesFileUrl('document', 'MediaDocument', 'ICMS test document.');
  }

  /**
   * A video resolves its file URL.
   */
  public function testVideoMediaResolvesFileUrl(): void {
    $this->assertFileMediaResolvesFileUrl('video', 'MediaVideo', 'ICMS test video.');
  }

  /**
   * An audio file resolves its file URL.
   */
  public function testAudioMediaResolvesFileUrl(): void {
    $this->assertFileMediaResolvesFileUrl('audio', 'MediaAudio', 'ICMS test audio.');
  }

  /**
   * An icon resolves its file URL and alternative text field.
   */
  public function testIconMediaResolvesFileUrl(): void {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"><rect width="8" height="8"/></svg>';
    $media = $this->createFileMedia('icon', $svg, 'svg');
    $file = $media->get($this->getSourceFieldName('icon'))->entity;

    $result = $this->getQueryResult(<<<'GQL'
query icon($uuid: String!) {
  entityByUuid(entityType: MEDIA, uuid: $uuid) {
    ... on MediaIcon {
      title: name
      url: mediaFileUrl { path }
      alt: fieldMediaSvg { alt }
    }
  }
}
GQL, ['uuid' => $media->uuid()]);
    $this->assertSame([], $result->errors, 'GraphQL errors: ' . json_encode($result->errors));
    $this->assertSame($media->label(), $result->data['entityByUuid']['title'] ?? NULL, 'The icon resolves its name.');
    $this->assertSame($file->createFileUrl(), $result->data['entityByUuid']['url']['path'] ?? NULL, 'The icon resolves its file URL.');
  }

  /**
   * A remote video resolves its URL and thumbnail through the frontend fragment.
   *
   * Saving a remote video fetches its oEmbed thumbnail over the network, which
   * a test must not depend on. The frontend's `mediaRemoteVideo` selection is
   * therefore validated against the live schema (a schema change that drops a
   * field breaks the query, even without a media), and a remote video the
   * site already holds is resolved, if there is one.
   */
  public function testRemoteVideoMediaResolvesLinkAndThumbnail(): void {
    $this->requireMediaType('remote_video');
    // The thumbnail override is a field ICMS adds to the media type; a project
    // may have removed it.
    $override = \Drupal::service('entity_field.manager')->getFieldDefinitions('media', 'remote_video')['field_thumbnail_custom'] ?? NULL
      ? 'thumbnailOverride: fieldThumbnailCustom { entity { __typename uri: uriRawField { first { url } } } alt }'
      : '';
    $query = <<<GQL
query remoteVideo(\$uuid: String!) {
  entityByUuid(entityType: MEDIA, uuid: \$uuid) {
    ... on MediaRemoteVideo {
      link: fieldMediaOembedVideo
      title: name
      $override
      thumbnail: thumbnail {
        entity { __typename uri: uriRawField { first { url } } }
        alt
      }
    }
  }
}
GQL;

    $unknown = $this->getQueryResult($query, ['uuid' => '00000000-0000-4000-8000-000000000000']);
    $this->assertSame([], $unknown->errors, 'The remote video selection of the frontend is valid against the schema: ' . json_encode($unknown->errors));

    $source_field = $this->getSourceFieldName('remote_video');
    $ids = \Drupal::entityTypeManager()->getStorage('media')->getQuery()
      ->accessCheck(FALSE)
      ->condition('bundle', 'remote_video')
      ->condition('status', 1)
      ->exists($source_field)
      ->range(0, 1)
      ->execute();
    if (!$ids) {
      $this->markTestSkipped('The site holds no published remote video: only the schema validation of the frontend selection ran.');
    }
    $media = Media::load(reset($ids));
    $result = $this->getQueryResult($query, ['uuid' => $media->uuid()]);
    $this->assertSame([], $result->errors, 'GraphQL errors: ' . json_encode($result->errors));
    $this->assertSame($media->get($source_field)->value, $result->data['entityByUuid']['link'] ?? NULL, 'The remote video resolves its URL.');
    $this->assertNotNull($result->data['entityByUuid']['thumbnail']['entity']['uri']['first']['url'] ?? NULL, 'The remote video resolves its thumbnail.');
  }

  /**
   * Asserts a file-based media resolves `mediaFileUrl` to its file.
   *
   * @param string $bundle
   *   The media type, e.g. `video`.
   * @param string $graphql_type
   *   The GraphQL type of the bundle, e.g. `MediaVideo`.
   * @param string $content
   *   The file content.
   */
  protected function assertFileMediaResolvesFileUrl(string $bundle, string $graphql_type, string $content): void {
    $media = $this->createFileMedia($bundle, $content);
    $file = $media->get($this->getSourceFieldName($bundle))->entity;

    $result = $this->getQueryResult(<<<GQL
query media(\$uuid: String!) {
  entityByUuid(entityType: MEDIA, uuid: \$uuid) {
    __typename
    ... on $graphql_type {
      title: name
      url: mediaFileUrl { path }
    }
  }
}
GQL, ['uuid' => $media->uuid()]);
    $this->assertSame([], $result->errors, 'GraphQL errors: ' . json_encode($result->errors));
    $this->assertSame($graphql_type, $result->data['entityByUuid']['__typename'] ?? NULL, "The $bundle media resolves to $graphql_type.");
    $this->assertSame($media->label(), $result->data['entityByUuid']['title'] ?? NULL, "The $bundle media resolves its name.");
    $this->assertSame($file->createFileUrl(), $result->data['entityByUuid']['url']['path'] ?? NULL, "The $bundle media resolves its file URL.");
  }

  /**
   * Skips the test unless the media type exists on this site.
   */
  protected function requireMediaType(string $bundle): MediaType {
    $type = MediaType::load($bundle);
    if (!$type) {
      $this->markTestSkipped("The media type '$bundle' does not exist on this site.");
    }
    return $type;
  }

  /**
   * Returns the name of the field holding a media type's source.
   */
  protected function getSourceFieldName(string $bundle): string {
    return $this->requireMediaType($bundle)->getSource()->getConfiguration()['source_field'];
  }

  /**
   * Creates a published media of a file-based type, flagged for clean-up.
   *
   * The file gets an extension the source field allows, so the media is valid
   * on projects that narrowed the allowed extensions. Skips the test when the
   * type is missing or the project requires values the suite cannot generate.
   *
   * @param string $bundle
   *   The media type.
   * @param string $data
   *   The file content.
   * @param string|null $extension
   *   The file extension; defaults to the first one the source field allows.
   */
  protected function createFileMedia(string $bundle, string $data, ?string $extension = NULL): MediaInterface {
    $source_field = $this->getSourceFieldName($bundle);
    $allowed = preg_split('/\s+/', trim((string) FieldConfig::loadByName('media', $bundle, $source_field)?->getSetting('file_extensions')), -1, PREG_SPLIT_NO_EMPTY);
    if ($extension !== NULL && $allowed && !in_array($extension, $allowed, TRUE)) {
      $this->markTestSkipped("The '$bundle' media type does not accept '.$extension' files here (allowed: " . implode(', ', $allowed) . ').');
    }
    $extension ??= $allowed[0] ?? 'txt';

    $file = \Drupal::service('file.repository')->writeData(
      $data,
      "public://icms-test-$bundle.$extension",
      FileExists::Rename,
    );
    $this->markEntityForCleanup($file);

    $media = Media::create([
      'bundle' => $bundle,
      'name' => "ICMS test $bundle",
      'status' => TRUE,
      $source_field => ['target_id' => $file->id()] + ($bundle === 'image' || $bundle === 'icon' ? ['alt' => 'ICMS test'] : []),
    ]);
    $this->fillRequiredFields($media);
    $this->skipUnlessValid($media);
    $media->save();
    $this->markEntityForCleanup($media);

    return $media;
  }

  /**
   * Returns an image style of the site as the GraphQL enum value.
   *
   * Prefers `focal_point`, the style the frontend crops with; the enum is
   * generated from the site's image styles.
   */
  protected function getImageStyleEnumValue(): string {
    $result = $this->getQueryResult('{ __type(name: "ImageStyleId") { enumValues { name } } }');
    $values = array_column($result->data['__type']['enumValues'] ?? [], 'name');
    if (!$values) {
      $this->markTestSkipped('The GraphQL schema has no image styles (ImageStyleId).');
    }
    return in_array('FOCAL_POINT', $values, TRUE) ? 'FOCAL_POINT' : reset($values);
  }

  /**
   * Creates a published document media with an attached file.
   */
  protected function createDocumentMedia(): MediaInterface {
    $file = \Drupal::service('file.repository')->writeData(
      'ICMS test document.',
      'public://icms-test-media-link.txt',
      FileExists::Rename,
    );
    $this->markEntityForCleanup($file);

    $media = Media::create([
      'bundle' => 'document',
      'name' => 'ICMS test document',
      'status' => TRUE,
      'field_media_document' => ['target_id' => $file->id()],
    ]);
    $media->save();
    $this->markEntityForCleanup($media);

    return $media;
  }

}
