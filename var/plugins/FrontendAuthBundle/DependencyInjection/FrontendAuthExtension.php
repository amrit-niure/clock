<?php

namespace KimaiPlugin\FrontendAuthBundle\DependencyInjection;

use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\HttpKernel\DependencyInjection\Extension;

final class FrontendAuthExtension extends Extension implements PrependExtensionInterface
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config'));
        $loader->load('services.yaml');
    }

    /**
     * Registers the rate limiters for the login endpoint, so Kimai's own config files stay untouched.
     */
    public function prepend(ContainerBuilder $container): void
    {
        $container->prependExtensionConfig('framework', [
            'rate_limiter' => [
                // failed and successful attempts per username: matches Kimai's web login (5 per 5 minutes)
                'frontend_login_user' => [
                    'policy' => 'sliding_window',
                    'limit' => 5,
                    'interval' => '5 minutes',
                    'lock_factory' => null,
                ],
                // attempts per IP address, across all usernames
                'frontend_login_ip' => [
                    'policy' => 'sliding_window',
                    'limit' => 30,
                    'interval' => '15 minutes',
                    'lock_factory' => null,
                ],
            ],
        ]);
    }
}
