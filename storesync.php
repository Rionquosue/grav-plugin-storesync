<?php

declare(strict_types=1);

namespace Grav\Plugin;

use Composer\Autoload\ClassLoader;
use Grav\Common\Grav;
use Grav\Common\Plugin;
use Grav\Plugin\Storesync\StoreSync;
use RocketTheme\Toolbox\Event\Event;

class StoresyncPlugin extends Plugin
{
    public static function getSubscribedEvents(): array
    {
        return [
            'onSchedulerInitialized' => ['onSchedulerInitialized', 0],
            'onTwigSiteVariables' => ['onTwigSiteVariables', 0],
        ];
    }

    public function autoload(): ClassLoader
    {
        $loader = new ClassLoader();
        $loader->addPsr4('Grav\\Plugin\\Storesync\\', __DIR__ . '/classes/');
        $loader->register();

        return $loader;
    }

    /**
     * Refreshes the Jinxxy and itch.io data on the schedule set in the plugin settings.
     */
    public function onSchedulerInitialized(Event $event): void
    {
        $at = trim((string) $this->config->get('plugins.storesync.schedule', ''));
        if ($at === '') {
            return;
        }

        $job = $event['scheduler']->addFunction(StoreSync::class . '::scheduledSync', [], 'storesync');
        $job->at($at);
        $job->output('log://storesync.out');
        $job->backlink('/plugins/storesync');
    }

    /**
     * Templates read a product's store details with `storesync.product(page)`.
     */
    public function onTwigSiteVariables(): void
    {
        if ($this->isAdmin()) {
            return;
        }
        $this->grav['twig']->twig_vars['storesync'] = new StoreSync(Grav::instance());
    }
}
