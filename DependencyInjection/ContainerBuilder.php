<?php

/*
 * Copyright (c) 2011-2021 Lp Digital
 *
 * This file is part of BackBee Standalone.
 *
 * BackBee is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with BackBee Standalone. If not, see <https://www.gnu.org/licenses/>.
 */

namespace BackBee\DependencyInjection;

use BackBee\ApplicationInterface;
use BackBee\DependencyInjection\Exception\MissingBootstrapParametersException;
use BackBee\DependencyInjection\Util\ServiceLoader;
use BackBee\Logging\DebugStackLogger;
use BackBee\Logging\Logger;
use BackBee\Util\Resolver\ConfigDirectory;
use Exception;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use function array_key_exists;
use function count;

/**
 * Class ContainerBuilder
 *
 * This class build and hydrate a BackBee\DependencyInjection\Container for any class
 * which implements BackBee\ApplicationInterface; it will first hydrate container with application
 * default value (data directory, repository directory, cache directory, etc.);.
 *
 * ContainerBuilder also manage container dump to not reload and parse every xml and yml.
 *
 * @package BackBee\DependencyInjection
 *
 * @author  e.chau <eric.chau@lp-digital.fr>
 * @author  Djoudi Bensid <djoudi.bensid@lp-digital.fr>
 */
class ContainerBuilder
{
    /**
     * Define default name for data folder.
     */
    public const DATA_FOLDER_NAME = 'Data';

    /**
     * Define default name for media folder.
     */
    public const MEDIA_FOLDER_NAME = 'Media';

    /**
     * Define default name for cache folder.
     */
    public const CACHE_FOLDER_NAME = 'cache';

    /**
     * Define default name for log folder.
     */
    public const LOG_FOLDER_NAME = 'log';

    /**
     * Define service filename (without extension).
     */
    public const SERVICE_FILENAME = 'services';

    /**
     * Current application which we are building a container for.
     *
     * @var ApplicationInterface
     */
    private $application;

    /**
     * The container we are building.
     *
     * @var Container
     */
    private $container;

    /**
     * Application's default repository directory.
     *
     * @var string
     */
    private $repository_directory;

    /**
     * Application's context.
     *
     * @var string
     */
    private $context;

    /**
     * Application's environment.
     *
     * @var string
     */
    private $environment;

    /**
     * ContainerBuilder's constructor;.
     *
     * @param ApplicationInterface $application the application we want to build a container for
     */
    public function __construct(ApplicationInterface $application, \Symfony\Component\DependencyInjection\Container $container)
    {
        $this->application = $application;
        $this->repository_directory = $application->getBaseRepository();
        $this->context = $application->getContext();
        $this->environment = $application->getEnvironment();
        $this->container = $container;
    }

    /**
     * Remove container dump.
     *
     * @return bool
     */
    public function removeContainerDump(): bool
    {
        $success = false;
        if (
            false === $this->container->getParameter('debug')
            && true === $this->container->getParameter('container.autogenerate')
        ) {
            $dump_filepath = $this->container->getParameter('container.dump_directory');
            $dump_filepath .= DIRECTORY_SEPARATOR . $this->container->getParameter('container.filename') . '.php';

            if (true === is_file($dump_filepath) && true === is_readable($dump_filepath)) {
                $success = false !== @unlink($dump_filepath);
            }
        }

        return $success;
    }

    /**
     * Hydrate container with bootstrap.yml parameter.
     *
     * @throws MissingBootstrapParametersException|Exception\BootstrapFileNotFoundException
     * raises if we are not able to find bootstrap.yml file
     */
    public function hydrateContainerWithBootstrapParameters(): void
    {
        $parameters = (
        new BootstrapResolver(
            $this->repository_directory,
            $this->context,
            $this->environment
        )
        )->getBootstrapParameters();

        $missing_parameters = array();
        $this->tryAddParameter('debug', $parameters, $missing_parameters);
        $this->tryAddParameter('bootstrap_filepath', $parameters, $missing_parameters);
        if (true === array_key_exists('container', $parameters)) {
            $this->tryAddParameter('dump_directory', $parameters['container'], $missing_parameters, 'container.');
            $this->tryAddParameter('autogenerate', $parameters['container'], $missing_parameters, 'container.');
        } else {
            $missing_parameters[] = 'container.dump_directory';
            $missing_parameters[] = 'container.autogenerate';
        }

        if (0 < count($missing_parameters)) {
            throw new MissingBootstrapParametersException($missing_parameters);
        }
    }

    /**
     * Try to add $parameters[$key] into container with "$prefix + $key" as container key;
     * add $key into missing_parameters if it does not exist as key in $parameter.
     *
     * @param string $key                key we are looking for
     * @param array  $parameters         array from where we are looking for $key
     * @param array  $missing_parameters key will be pushed into this array if key does not exist in parameters
     * @param string $prefix             prefix to add to key when we set it into container
     */
    private function tryAddParameter(
        string $key,
        array $parameters,
        array &$missing_parameters,
        string $prefix = ''
    ): void {
        if (false !== array_key_exists($key, $parameters)) {
            $this->container->setParameter($prefix . $key, $parameters[$key]);
        } else {
            $missing_parameters[] = $prefix . $key;
        }
    }

    /**
     * Hydrates container with application core parameters (like bbapp.context, bbapp.environement, etc.).
     */
    public function hydrateContainerWithApplicationParameters(): void
    {
        $this->container->setParameter('bbapp.context', $this->context);
        $this->container->setParameter('bbapp.environment', $this->environment);
        $this->container->setParameter('environment', $this->environment);

        // set default backbee base directory, config directory and repository directory
        $this->container->setParameter('bbapp.root.dir', $this->application->getBaseDir());
        $this->container->setParameter('bbapp.base.dir', $this->application->getBBDir());
        $this->container->setParameter('bbapp.config.dir', $this->application->getConfigDir());
        $this->container->setParameter('bbapp.repository.dir', $this->application->getRepository());

        // set default cache directory and cache autogenerate value
        $cache_directory = $this->application->getBaseDir() . DIRECTORY_SEPARATOR . self::CACHE_FOLDER_NAME;
        if (ApplicationInterface::DEFAULT_ENVIRONMENT !== $this->environment) {
            $cache_directory .= DIRECTORY_SEPARATOR . $this->environment;
        }

        $this->container->setParameter('bbapp.cache.dir', $cache_directory);
        $this->container->setParameter('bbapp.cache.autogenerate', '%container.autogenerate%');

        // define log directory
        $this->container->setParameter(
            'bbapp.log.dir',
            $this->application->getBaseDir() . DIRECTORY_SEPARATOR . self::LOG_FOLDER_NAME
        );

        // define data directory
        $this->container->setParameter(
            'bbapp.data.dir',
            $this->application->getRepository() . DIRECTORY_SEPARATOR . self::DATA_FOLDER_NAME
        );

        // define media directory
        $this->container->setParameter(
            'bbapp.media.dir',
            $this->container->getParameter('bbapp.data.dir') . DIRECTORY_SEPARATOR . self::MEDIA_FOLDER_NAME
        );
    }

    /**
     * Load and override services into container; the load order is from the most global to the most specific
     * depends on context and environment.
     */
    public function loadApplicationServices(): void
    {
        // setting default services
        $this->container->set('bbapp', $this->application);
        //$this->container->set('container.builder', $this);

        $services_directory = $this->application->getBBDir() . '/Config/services';

        foreach (scandir($services_directory) as $file) {
            if (1 === preg_match('#(\w+)\.(yml|xml)$#', $file, $matches)) {
                if ('yml' === $matches[2]) {
                    ServiceLoader::loadServicesFromYamlFile($this->container, $services_directory, $matches[1]);
                } else {
                    ServiceLoader::loadServicesFromXmlFile($this->container, $services_directory, $matches[1]);
                }
            }
        }

        // define in which directory we have to looking for services yml or xml
        $directories = ConfigDirectory::getDirectories(
            null,
            $this->repository_directory,
            $this->context,
            $this->environment
        );

        // Loop into every directory where we can potentially found a services.yml or services.xml
        foreach ($directories as $directory) {
            if (true === is_readable($directory . DIRECTORY_SEPARATOR . self::SERVICE_FILENAME . '.yml')) {
                ServiceLoader::loadServicesFromYamlFile($this->container, $directory);
            }

            if (true === is_readable($directory . DIRECTORY_SEPARATOR . self::SERVICE_FILENAME . '.xml')) {
                ServiceLoader::loadServicesFromXmlFile($this->container, $directory);
            }
        }

        $this->loadLoggerDefinition();
    }

    /**
     * Load on the fly logging service definition, depends on debug value.
     */
    private function loadLoggerDefinition(): void
    {
        $logger_class = Logger::class;
        if (true === $this->container->getParameter('debug')) {
            $logger_class = DebugStackLogger::class;
        }

        $this->container->setDefinition('logging', new Definition($logger_class, array(new Reference('bbapp'))));
    }

    public function loadBackBeeBundles(): void
    {
        $bundleLoader = $this->container->get('bundle.loader');

        try {
            $bundles = $this->container->getParameter('bundles');

            // Init BackBee bundles.
            if (null !== $bundles && !$bundleLoader->isRestored()) {
                $bundleLoader->load($bundles, $this->container);
            }
        } catch (Exception $exception) {
            dump($exception);
        }
    }
}
