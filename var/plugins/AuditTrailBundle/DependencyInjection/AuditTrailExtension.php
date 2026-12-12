<?php

namespace KimaiPlugin\AuditTrailBundle\DependencyInjection;

use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

final class AuditTrailExtension extends Extension implements PrependExtensionInterface
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config'));
        $loader->load('services.yaml');
    }

    public function prepend(ContainerBuilder $container): void
    {
        $container->prependExtensionConfig('doctrine', [
            'orm' => [
                'entity_managers' => [
                    'default' => [
                        'mappings' => [
                            'AuditTrailBundle' => [
                                'type' => 'attribute',
                                'dir' => __DIR__ . '/../Entity',
                                'prefix' => 'KimaiPlugin\\AuditTrailBundle\\Entity',
                                'alias' => 'AuditTrail',
                                'is_bundle' => false,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $auditPermissions = [
            'audit_logs',
            'audit_customer',
            'audit_project',
            'audit_activity',
            'audit_user',
            'audit_configuration',
            'audit_invoice',
            'audit_own_timesheet',
            'audit_other_timesheet',
        ];

        $container->prependExtensionConfig('kimai', [
            'permissions' => [
                'sets' => ['AUDIT_TRAIL' => $auditPermissions],
                'roles' => [
                    'ROLE_SUPER_ADMIN' => $auditPermissions,
                ],
            ],
        ]);
    }
}
