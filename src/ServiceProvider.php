<?php

/**
 * Laravel service provider for registering the routes and publishing the configuration.
 */

namespace ArieTimmerman\Laravel\SCIMServer;

use ArieTimmerman\Laravel\SCIMServer\Exceptions\SCIMException;

class ServiceProvider extends \Illuminate\Support\ServiceProvider
{
    public function boot(\Illuminate\Routing\Router $router)
    {
        $this->publishes([
            __DIR__ . '/../config/scim.php' => config_path('scim.php'),
        ], 'laravel-scim');

        $this->publishes([
            __DIR__ . '/../database/migrations/' => database_path('migrations'),
        ], 'laravel-scim-migrations');

        // Match everything, except the Me routes
        $router->pattern('resourceType', '^((?!Me).)*$');

        $router->bind(
            'resourceType',
            function ($name, $route) {
                $config = resolve(SCIMConfig::class)->getConfigForResource($name);

                if ($config == null) {
                    throw (new SCIMException(sprintf('No resource "%s" found.', $name)))->setCode(404);
                }

                return new ResourceType($name, $config);
            }
        );

        $router->bind(
            'resourceObject',
            function ($id, $route) {
                $resourceType = $route->parameter('resourceType');

                if (!$resourceType) {
                    throw (new SCIMException('ResourceType not provided'))->setCode(404);
                }

                $query = $resourceType->getQuery();

                $resourceObject = $query->with($resourceType->getWithRelations())->find($id);

                if ($resourceObject == null) {
                    throw (new SCIMException(sprintf('Resource "%s" not found', $id)))->setCode(404);
                }

                if (($matchIf = \request()->header('IF-Match'))) {
                    $versionsAllowed = preg_split('/\s*,\s*/', $matchIf);
                    $currentVersion = Helper::getResourceObjectVersion($resourceObject, $resourceType->getMapping());

                    //if as version is '*' it is always ok
                    if (!in_array($currentVersion, $versionsAllowed) && !in_array('*', $versionsAllowed)) {
                        throw (new SCIMException('Failed to update. Resource changed on the server.'))->setCode(412);
                    }
                }

                return $resourceObject;
            }
        );

        $router->middleware('SCIMHeaders', 'ArieTimmerman\Laravel\SCIMServer\Middleware\SCIMHeaders');

        if (config('scim.publish_routes')) {
            $routeOptions = [
                'path' => config('scim.path', '/scim'),
                'domain' => config('scim.domain'),
                'middleware' => config('scim.middleware', []),
                'public_middleware' => config('scim.public_middleware', []),
            ];

            \ArieTimmerman\Laravel\SCIMServer\RouteProvider::routes($routeOptions);
        }
    }

    /**
     * Register the service provider.
     *
     * @return void
     */
    public function register()
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../config/scim.php',
            'scim'
        );
    }
}
