<?php

namespace TueFind\MetadataVocabulary;

use Psr\Container\ContainerInterface;

class OpenGraphFactory
{
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null)
    {
        if ($options !== null) {
            throw new \Exception('Unexpected options passed to factory.');
        }

        $configManager = $container->get(\VuFind\Config\ConfigManagerInterface::class);
        $viewHelperManager = $container->get('ViewHelperManager');
        return new $requestedName($configManager, $viewHelperManager);
    }
}
