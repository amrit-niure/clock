<?php

namespace KimaiPlugin\FrontendAuthBundle;

use App\Plugin\PluginInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * Lets the custom frontend sign in with a username (or email) and password.
 * A successful login returns an expiring Kimai API token, which the frontend sends as "Authorization: Bearer <token>".
 *
 * Also renames "Customer" to "Company" in Kimai's English texts (its own pages, exports and invoices), to match the
 * frontend: Job4online tracks time for the owner's own companies, not outside clients.
 */
final class FrontendAuthBundle extends Bundle implements PluginInterface
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new class () implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                if (!$container->hasDefinition('translator.default')) {
                    return;
                }
                // A bundle's normal Resources/translations would lose to Kimai's own translations/ folder. Resources
                // added with addResource() are loaded after Kimai's files, so these win; Kimai's files stay untouched.
                $translator = $container->getDefinition('translator.default');
                foreach (glob(__DIR__ . '/Resources/translation-overrides/*.xlf') ?: [] as $file) {
                    // domain.locale.xlf
                    $parts = explode('.', basename($file));
                    array_pop($parts);
                    $locale = array_pop($parts);
                    $translator->addMethodCall('addResource', ['xlf', $file, $locale, implode('.', $parts)]);
                }
            }
        });
    }
}
