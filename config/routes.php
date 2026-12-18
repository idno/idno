<?php

declare(strict_types=1);

use Idno\Http\PluginRouteLoader;
use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\Routing\RouteCollection;

/**
 * The site's route collection. Attribute routes from Idno/Upgrade (the upgrade step, Idno\Upgrade\UpgradeController),
 * Idno/Legacy (the legacy catch-all, Idno\Legacy\LegacyController) and Idno/Http/Controller (the
 * controllers of site pages: a directory that does not exist is skipped), then the routes of the
 * installed plugins' controllers (Idno\Http\PluginRouteLoader: each plugin's Http/ folder, its route
 * names prefixed `plugin_<name>_`, never ahead of core's routes).
 *
 * $loader is the Symfony PhpFileLoader that includes this file. The collection is built by
 * hand so it can record a FileExistenceResource per directory: if a directory is created or
 * removed, the compiled routes are invalidated in debug mode instead of silently going stale.
 *
 * @var \Symfony\Component\Routing\Loader\PhpFileLoader $loader
 */
$collection = new RouteCollection();
foreach ([dirname(__DIR__) . '/Idno/Upgrade', dirname(__DIR__) . '/Idno/Legacy', dirname(__DIR__) . '/Idno/Http/Controller'] as $dir) {
    $collection->addResource(new FileExistenceResource($dir));
    if (is_dir($dir)) {
        $collection->addCollection($loader->import($dir, 'attribute'));
    }
}
$collection->addCollection($loader->import('plugins', PluginRouteLoader::TYPE));

return $collection;
