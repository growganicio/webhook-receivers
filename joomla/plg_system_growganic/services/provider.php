<?php

/**
 * @package     GrowGanic for Joomla
 * @copyright   (C) 2026 CERION SRLS
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

\defined('_JEXEC') or die;

use GrowGanic\Plugin\System\Growganic\Extension\Growganic;
use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(
            PluginInterface::class,
            function (Container $container) {
                $plugin = new Growganic(
                    $container->get(DispatcherInterface::class),
                    (array) PluginHelper::getPlugin('system', 'growganic')
                );
                $plugin->setApplication(Factory::getApplication());

                return $plugin;
            }
        );
    }
};
