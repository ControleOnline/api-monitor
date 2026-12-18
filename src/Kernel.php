<?php

namespace App;

use App\DependencyInjection\Compiler\DoctrineMigrationsComparatorPass;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    private const CONFIG_EXTS = '.{php,xml,yaml,yml}';
    private const MODULE_CONFIG_DIR_PATTERNS = [
        // modules/ removed — Packagist packages only
        '/vendor/controleonline/*/config',
    ];

    /**
     * Packages whose services and routes are loaded (api-monitor#10). controleonline/mcp and
     * controleonline/integration are installed as Composer dependencies only: the monitor wires the /mcp
     * server itself (config/services.yaml) and the few integration services the kept packages need, so the
     * business endpoints, chat AI and marketplace services of those packages are not part of the monitor.
     */
    private const MODULE_PACKAGES = [
        'controleonline/common',
        'controleonline/multi-tenancy',
        'controleonline/people',
        'controleonline/tasks',
        'controleonline/users',
    ];

    public function boot(): void
    {
        parent::boot();
        !defined('APP_NAME') ? define('APP_NAME', $this->getContainer()->getParameter('app_name')) : false;
        date_default_timezone_set($this->getContainer()->getParameter('timezone'));
    }

    public function registerBundles(): iterable
    {
        $contents = require $this->getProjectDir() . '/config/bundles.php';
        foreach ($contents as $class => $envs) {
            if ($envs[$this->environment] ?? $envs['all'] ?? false) {
                yield new $class();
            }
        }
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new DoctrineMigrationsComparatorPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__);
    }

    protected function configureContainer(ContainerBuilder $container, LoaderInterface $loader): void
    {
        $container->addResource(new FileResource($this->getProjectDir() . '/config/bundles.php'));
        $container->setParameter('container.dumper.inline_class_loader', true);
        $confDir = $this->getProjectDir() . '/config';

        $loader->load($confDir . '/{packages}/*' . self::CONFIG_EXTS, 'glob');
        $loader->load($confDir . '/{packages}/' . $this->environment . '/**/*' . self::CONFIG_EXTS, 'glob');
        $loader->load($confDir . '/{services}' . self::CONFIG_EXTS, 'glob');
        $loader->load($confDir . '/{services}_' . $this->environment . self::CONFIG_EXTS, 'glob');

        foreach ($this->getModuleConfigDirs() as $configDir) {
            // Load package services only. Do NOT load package config.yaml /
            // packages/doctrine.yaml / packages/api_platform.yaml — those still
            // point at modules/controleonline/* (removed). Paths come from
            // zz_vendor_*.yaml below.
            if (is_dir($configDir . '/services')) {
                $loader->load($configDir . '/services/*' . self::CONFIG_EXTS, 'glob');
            }
            $loader->load($configDir . '/services' . self::CONFIG_EXTS, 'glob');
        }

        // Entity + API Platform resource paths under vendor/controleonline/*
        $loader->load($confDir . '/packages/zz_vendor_entity_paths.yaml');
        $loader->load($confDir . '/packages/zz_vendor_api_platform_paths.yaml');
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $confDir = $this->getProjectDir() . '/config';

        $routes->import($confDir . '/{routes}/' . $this->environment . '/**/*' . self::CONFIG_EXTS, 'glob');
        // Register explicit module actions before API Platform's generic /{id} routes.
        // Otherwise /products/purchasing-suggestion is treated as a product identifier.
        foreach ($this->getModuleConfigDirs() as $configDir) {
            $routes->import($configDir . '/routes/*' . self::CONFIG_EXTS, 'glob');
        }

        $routes->import($confDir . '/{routes}/*' . self::CONFIG_EXTS, 'glob');
        $routes->import($confDir . '/{routes}' . self::CONFIG_EXTS, 'glob');
    }

    /**
     * Modules may be installed as local path repositories in modules/ or as
     * regular Composer packages in vendor/. Each module owns its config.
     */
    private function getModuleConfigDirs(): array
    {
        $configDirs = [];
        $packageNames = [];

        foreach (self::MODULE_CONFIG_DIR_PATTERNS as $pattern) {
            $matches = glob($this->getProjectDir() . $pattern, GLOB_ONLYDIR) ?: [];
            sort($matches);

            foreach ($matches as $configDir) {
                $packageDir = \dirname($configDir);
                $packageName = $this->getComposerPackageName($packageDir);

                if (!in_array($packageName, self::MODULE_PACKAGES, true) || isset($packageNames[$packageName])) {
                    continue;
                }

                $packageNames[$packageName] = true;
                $configDirs[] = $configDir;
            }
        }

        return $configDirs;
    }

    private function getComposerPackageName(string $packageDir): ?string
    {
        $composerFile = $packageDir . '/composer.json';
        if (!is_file($composerFile)) {
            return null;
        }

        $composer = json_decode((string) file_get_contents($composerFile), true);

        return is_array($composer) && is_string($composer['name'] ?? null) ? $composer['name'] : null;
    }
}
