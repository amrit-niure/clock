<?php

namespace KimaiPlugin\FrontendAuthBundle\Controller;

use App\Constants;
use App\Controller\DoctorController;
use App\Controller\SystemConfigurationController;
use App\Plugin\PluginManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** JSON endpoints for the React pages which mirror Kimai's administration screens. */
final class FrontendAdminController
{
    #[Route(path: '/api/frontend/plugins', name: 'frontend_plugins', methods: ['GET'])]
    #[IsGranted('plugins')]
    public function plugins(PluginManager $manager, HttpClientInterface $client, CacheInterface $cache): JsonResponse
    {
        $installed = [];
        foreach ($manager->getPlugins() as $plugin) {
            $metadata = $plugin->getMetadata();
            $installed[$plugin->getId()] = [
                'id' => $plugin->getId(),
                'name' => $metadata->getName(),
                'description' => $metadata->getDescription(),
                'version' => $metadata->getVersion(),
                'homepage' => $metadata->getHomepage(),
                'package' => $metadata->getPackage(),
            ];
        }

        $extensions = $cache->get('kimai.marketplace_extensions', function (ItemInterface $item) use ($client): array {
            try {
                $response = $client->request('GET', 'https://www.kimai.org/plugins.json');
                if ($response->getStatusCode() !== Response::HTTP_OK) {
                    return [];
                }

                $json = $response->toArray();
                $item->expiresAfter(86400);

                return \is_array($json) ? $json : [];
            } catch (\Throwable) {
                return [];
            }
        });

        $marketplace = [];
        foreach ($extensions as $extension) {
            if (!\is_array($extension)) {
                continue;
            }

            $bundle = \is_string($extension['bundle'] ?? null) ? $extension['bundle'] : null;
            $latest = \is_string($extension['latest_release'] ?? null) ? $extension['latest_release'] : null;
            $current = $bundle !== null && isset($installed[$bundle]) ? $installed[$bundle]['version'] : null;
            $marketplace[] = [
                'name' => \is_scalar($extension['name'] ?? null) ? (string) $extension['name'] : ($bundle ?? 'Plugin'),
                'description' => \is_scalar($extension['description'] ?? null) ? (string) $extension['description'] : null,
                'bundle' => $bundle,
                'homepage' => \is_scalar($extension['homepage'] ?? null) ? (string) $extension['homepage'] : null,
                'shop' => \is_scalar($extension['shop'] ?? null) ? (string) $extension['shop'] : null,
                'latestRelease' => $latest,
                'installed' => $current !== null,
                'currentVersion' => $current,
                'updateAvailable' => $current !== null && $latest !== null && version_compare((string) $current, $latest) === -1,
            ];
        }

        return new JsonResponse([
            'installed' => array_values($installed),
            'extensions' => $marketplace,
            'marketplaceUrl' => Constants::HOMEPAGE . '/store/',
        ]);
    }

    #[Route(path: '/api/frontend/settings', name: 'frontend_settings', methods: ['GET'])]
    #[IsGranted('system_configuration')]
    public function settings(SystemConfigurationController $controller, TranslatorInterface $translator): JsonResponse
    {
        $sections = [];
        foreach ($controller->getInitializedConfigurations() as $model) {
            $form = $controller->createConfigurationsForm($model, true, false);
            $configurationForm = $form->get('configuration');
            $title = $translator->trans($model->getTranslation(), [], $model->getTranslationDomain());
            if ($title === $model->getTranslation() && $model->getSection() !== null) {
                $title = $translator->trans($model->getSection());
            }

            $fields = [];
            foreach ($model->getConfiguration() as $index => $configuration) {
                $options = $configuration->getOptions();
                $fieldForm = $configurationForm->get($index)->has('value') ? $configurationForm->get($index)->get('value') : null;
                $fieldOptions = $fieldForm?->getConfig()->getOptions() ?? [];
                $type = $configuration->getType() ?? '';
                $lastSeparator = strrchr($type, '\\');
                $shortType = strtolower($lastSeparator === false ? $type : substr($lastSeparator, 1));
                $fieldType = 'text';
                if ($shortType === 'checkboxtype' || $shortType === 'yesnotype') {
                    $fieldType = 'boolean';
                } elseif (isset($fieldOptions['choices']) && \is_array($fieldOptions['choices'])) {
                    $fieldType = 'select';
                } elseif ($shortType === 'integertype' || $shortType === 'minuteincrementtype') {
                    $fieldType = 'number';
                }

                $choices = [];
                if ($fieldType === 'select') {
                    $domain = \is_string($fieldOptions['choice_translation_domain'] ?? null) ? $fieldOptions['choice_translation_domain'] : $configuration->getTranslationDomain();
                    foreach ($fieldOptions['choices'] as $label => $value) {
                        if (\is_scalar($value) && \is_scalar($label)) {
                            $choices[] = [
                                'label' => $translator->trans((string) $label, [], $domain),
                                'value' => $value,
                            ];
                        }
                    }
                }

                $label = $configuration->getLabel() ?? $configuration->getName();
                $help = $options['help'] ?? null;
                if (\is_string($help)) {
                    $helpDomain = \is_string($options['help_translation_domain'] ?? null) ? $options['help_translation_domain'] : $configuration->getTranslationDomain();
                    $parameters = \is_array($options['help_translation_parameters'] ?? null) ? $options['help_translation_parameters'] : [];
                    $help = $translator->trans($help, $parameters, $helpDomain);
                } else {
                    $help = null;
                }

                $fields[] = [
                    'name' => $configuration->getName(),
                    'label' => $translator->trans($label, [], $configuration->getTranslationDomain()),
                    'value' => $fieldForm?->getViewData() ?? $configuration->getValue(),
                    'type' => $fieldType,
                    'required' => $configuration->isRequired(),
                    'enabled' => $configuration->isEnabled(),
                    'help' => $help,
                    'choices' => $choices,
                    'multiple' => (bool) ($fieldOptions['multiple'] ?? false),
                ];
            }

            $sections[] = [
                'id' => $model->getSection(),
                'title' => $title,
                'fields' => $fields,
            ];
        }

        return new JsonResponse(['sections' => $sections]);
    }

    #[Route(path: '/api/frontend/settings/{section}', name: 'frontend_settings_update', methods: ['PATCH'])]
    #[IsGranted('system_configuration')]
    public function updateSettings(Request $request, string $section, SystemConfigurationController $controller): JsonResponse
    {
        try {
            $body = json_decode($request->getContent(), true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new JsonResponse(['message' => 'The request body is not valid JSON.'], Response::HTTP_BAD_REQUEST);
        }

        $values = \is_array($body) && \is_array($body['values'] ?? null) ? $body['values'] : null;
        if ($values === null) {
            return new JsonResponse(['message' => 'Send a values object.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $controller->saveApiConfiguration($section, $values);
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse(['ok' => true]);
    }

    #[Route(path: '/api/frontend/doctor', name: 'frontend_doctor', methods: ['GET'])]
    #[IsGranted('system_information')]
    public function doctor(DoctorController $controller): JsonResponse
    {
        return new JsonResponse($controller->getApiData());
    }

    #[Route(path: '/api/frontend/doctor/log', name: 'frontend_doctor_log_delete', methods: ['DELETE'])]
    #[IsGranted('system_configuration')]
    public function deleteDoctorLog(DoctorController $controller): JsonResponse
    {
        try {
            $controller->clearApiLog();
        } catch (\RuntimeException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse(['ok' => true]);
    }
}
