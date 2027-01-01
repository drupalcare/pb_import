<?php

declare(strict_types=1);

namespace Drupal\Tests\pb_import\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Every import page asks for a permission a site builder can grant.
 *
 * A route that names a permission no module defines is closed to everyone but
 * administrators, and the Permissions page offers nothing to open it with.
 */
#[Group('pb_import')]
#[RunTestsInSeparateProcesses]
class PbImportRoutePermissionTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'file',
    'image',
    'link',
    'options',
    'taxonomy',
    'node',
    'views',
    'media',
    'media_library',
    'entity_reference_revisions',
    'paragraphs',
    'field_group',
    'paragraphs_bundles',
    'paragraph_bundle_slideshow',
    'paragraph_bundle_accordion',
    'paragraph_bundle_tabs',
    'pb_import',
    'pb_import_node',
    'pb_import_para',
  ];

  /**
   * The project's routes.
   *
   * @return array<string, array{string, string}>
   *   Module and route name.
   */
  public static function routeProvider(): array {
    return [
      'register uploaded files' => ['pb_import', 'pb_import.register_uploaded_files'],
      'import nodes' => ['pb_import_node', 'pb_import_node.import_node'],
      'import paragraphs' => ['pb_import_para', 'pb_import_para.import_para'],
    ];
  }

  /**
   * The permissions a route requires exist on the site.
   */
  #[DataProvider('routeProvider')]
  public function testRoutePermissionIsDefined(string $module, string $route): void {
    $path = $this->container->get('extension.list.module')->getPath($module);
    $routes = Yaml::decode((string) file_get_contents($this->root . "/$path/$module.routing.yml"));
    $required = preg_split('/[,+]/', $routes[$route]['requirements']['_permission']) ?: [];
    $this->assertNotSame([], $required);

    $defined = array_keys($this->container->get('user.permissions')->getPermissions());
    $this->assertSame(
      [],
      array_values(array_diff(array_map('trim', $required), $defined)),
      "$route requires only permissions that a module defines.",
    );
  }

  /**
   * The import permission, and only that one, opens the paragraph import.
   */
  public function testPermissionOpensParagraphImport(): void {
    $this->installEntitySchema('user');
    // The first user bypasses every access check.
    $this->createUser();

    $access = $this->container->get('access_manager');
    $route = 'pb_import_para.import_para';
    $this->assertTrue($access->checkNamedRoute($route, [], $this->createUser(['import paragraphs bundles content'])));
    $this->assertFalse($access->checkNamedRoute($route, [], $this->createUser(['administer nodes'])));
    $this->assertTrue($access->checkNamedRoute($route, [], $this->createUser([], NULL, TRUE)), 'An administrator keeps access.');
    $this->assertTrue($this->container->get('user.permissions')->getPermissions()['import paragraphs bundles content']['restrict access']);
  }

  /**
   * The update that rebuilds the caches is found and runs.
   */
  public function testPostUpdateRuns(): void {
    $registry = $this->container->get('update.post_update_registry');
    $this->assertContains('pb_import_post_update_import_permission', $registry->getUpdateFunctions('pb_import'));
    pb_import_post_update_import_permission();
  }

}
