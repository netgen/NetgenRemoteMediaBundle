<?php

declare(strict_types=1);

namespace Netgen\Bundle\RemoteMediaBundle\DependencyInjection;

use Netgen\RemoteMedia\Core\Provider\Cloudinary\CloudinaryProvider;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

use function array_keys;
use function count;
use function is_array;
use function is_string;
use function preg_match;

final class Configuration implements ConfigurationInterface
{
    #[\Override]
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('netgen_remote_media');
        $this->addProviderSection($treeBuilder->getRootNode());
        $this->addImageConfiguration($treeBuilder->getRootNode());
        $this->addCacheConfiguration($treeBuilder->getRootNode());
        $this->addCloudinaryConfiguration($treeBuilder->getRootNode());
        $this->addNamedObjectsConfiguration($treeBuilder->getRootNode());
        $this->addTemplateConfiguration($treeBuilder->getRootNode());
        $this->addCsrfProtectionConfiguration($treeBuilder->getRootNode());

        return $treeBuilder;
    }

    private function addProviderSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->enumNode('provider')
                    ->values(['cloudinary'])
                    ->defaultValue('cloudinary')
                ->end()
                ->scalarNode('account_name')
                    ->isRequired()
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('account_key')
                    ->isRequired()
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('account_secret')
                    ->isRequired()
                ->end()
                ->scalarNode('upload_prefix')
                    ->cannotBeEmpty()
                    ->defaultValue('https://api.cloudinary.com')
                ->end()
                ->booleanNode('remove_unused')
                    ->defaultValue(false)
                ->end()
            ->end();
    }

    private function addImageConfiguration(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('image_variations')
                    ->info('Configuration for your image variations (aka "image aliases")')
                    ->example(
                        [
                            'variation_name' => [
                                'transformations' => [
                                    [
                                        'name' => 'resize',
                                        'params' => [400, 350],
                                    ],
                                ],
                            ],
                            'my_cropped_variation' => [
                                'transformations' => [
                                    [
                                        'name' => 'fill',
                                        'params' => [300, 200],
                                    ],
                                    [
                                        'name' => 'crop',
                                        'params' => [300, 300, 0, 0],
                                    ],
                                ],
                            ],
                        ],
                    )
                    ->useAttributeAsKey('variation_name')
                    ->normalizeKeys(false)
                    ->prototype('array')
                        ->useAttributeAsKey('group')
                        ->normalizeKeys(false)
                        ->prototype('array')
                            ->children()
                                ->arrayNode('transformations')
                                    ->info('A list of transformations to apply to the image')
                                    ->useAttributeAsKey('name')
                                    ->normalizeKeys(false)
                                    ->prototype('array')
                                    ->info('Array/Hash of parameters to pass to the filter')
                                        ->useAttributeAsKey('options')
                                        ->beforeNormalization()
                                            ->ifTrue(
                                                // Check if passed array only contains a "params" key
                                                static fn ($v): bool => is_array($v) && count($v) === 1 && isset($v['params']),
                                            )
                                            ->then(
                                                // If we have the "params" key, just use the value.
                                                static fn ($v) => $v['params'],
                                            )
                                        ->end()
                                        ->prototype('variable')->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function addCacheConfiguration(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('cache')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('pool')
                            ->cannotBeEmpty()
                            ->defaultValue('cache.app')
                        ->end()
                        ->integerNode('ttl')
                            ->min(1)
                            ->defaultValue(7200)
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function addCloudinaryConfiguration(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('cloudinary')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('cache_requests')
                            ->defaultValue(true)
                        ->end()
                        ->booleanNode('log_requests')
                            ->defaultValue(false)
                        ->end()
                        ->booleanNode('append_extension')
                            ->defaultValue(true)
                        ->end()
                        ->booleanNode('unique_filenames')
                            ->defaultValue(false)
                        ->end()
                        ->booleanNode('use_asset_folder_as_public_id_prefix')
                            ->defaultValue(false)
                        ->end()
                        ->scalarNode('encryption_key')
                            ->defaultNull()
                        ->end()
                        ->enumNode('folder_mode')
                            ->values([CloudinaryProvider::FOLDER_MODE_DYNAMIC, CloudinaryProvider::FOLDER_MODE_FIXED])
                            ->defaultValue(CloudinaryProvider::FOLDER_MODE_DYNAMIC)
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function addNamedObjectsConfiguration(ArrayNodeDefinition $rootNode): void
    {
        $keyValidator = static function ($v): bool {
            foreach (array_keys($v) as $key) {
                if (!is_string($key) || !preg_match('/[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*$/A', $key)) {
                    return true;
                }
            }

            return false;
        };

        $rootNode
            ->children()
                ->arrayNode('named_objects')
                    ->info('Named objects configuration')
                    ->children()
                        ->arrayNode('remote_resource')
                            ->useAttributeAsKey('name')
                            ->normalizeKeys(false)
                            ->validate()
                                ->ifTrue($keyValidator)
                                ->thenInvalid('Remote resource name must be a string conforming to a valid Twig variable name.')
                            ->end()
                            ->scalarPrototype()
                                ->info('Remote ID')
                                ->validate()
                                    ->ifTrue(static fn ($v): bool => !is_string($v))
                                    ->thenInvalid('Remote ID value must be string.')
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('remote_resource_location')
                            ->useAttributeAsKey('name')
                            ->normalizeKeys(false)
                            ->validate()
                                ->ifTrue($keyValidator)
                                ->thenInvalid('Remote resource location name must be a string conforming to a valid Twig variable name.')
                            ->end()
                            ->arrayPrototype()
                                ->children()
                                    ->scalarNode('resource_remote_id')
                                        ->validate()
                                            ->ifTrue(static fn ($v): bool => !is_string($v))
                                            ->thenInvalid('Remote ID value must be string.')
                                        ->end()
                                    ->end()
                                    ->scalarNode('source')
                                        ->defaultValue(null)
                                    ->end()
                                    ->scalarNode('watermark_text')
                                        ->defaultValue(null)
                                    ->end()
                                    ->scalarNode('alt_text')
                                        ->info('Alt text override local to the location')
                                        ->defaultValue(null)
                                    ->end()
                                    ->scalarNode('caption')
                                        ->info('Caption override local to the location')
                                        ->defaultValue(null)
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function addCsrfProtectionConfiguration(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('csrf_protection')
                    ->info('Requires a CSRF token for the AJAX endpoints which change something (upload, folder create, location create, update and delete), needs "framework.csrf_protection"')
                    ->canBeEnabled()
                ->end()
            ->end();
    }

    private function addTemplateConfiguration(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('templates')
                    ->children()
                        ->scalarNode('view_resource')
                            ->cannotBeEmpty()
                        ->end()
                ->end()
            ->end();
    }
}
