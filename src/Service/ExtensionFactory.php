<?php

declare(strict_types=1);

namespace MarkupCarve\LaravelCarve\Service;

use InvalidArgumentException;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Name;

class ExtensionFactory
{
    /**
     * @return list<string>
     */
    public static function types(): array
    {
        $types = Name::values();
        sort($types);

        return $types;
    }

    /**
     * @param \MarkupCarve\Carve\Extension\ExtensionDefinition|\MarkupCarve\Carve\Extension\ExtensionProvider|\MarkupCarve\Carve\Extension\Name|array<mixed, mixed>|string $config
     *
     * @throws \InvalidArgumentException
     *
     * @return list<\MarkupCarve\Carve\Extension\ExtensionDefinition|\MarkupCarve\Carve\Extension\ExtensionProvider>
     */
    public function create(ExtensionDefinition|ExtensionProvider|Name|array|string $config): array
    {
        if ($config instanceof ExtensionDefinition || $config instanceof ExtensionProvider) {
            return [$config];
        }
        if ($config instanceof Name) {
            $config = $config->value;
        }
        if (is_string($config)) {
            $config = ['type' => $config];
        }
        $type = $config['type'] ?? null;
        if ($type instanceof Name) {
            $type = $type->value;
        }
        if ($type === 'heading_levels') {
            throw new InvalidArgumentException(
                'Carve 0.2 has no heading level extension; set the profile\'s heading_shift instead.',
            );
        }
        $name = is_string($type) ? Name::tryFrom($type) : null;
        if ($name === null) {
            throw new InvalidArgumentException(sprintf(
                'Carve 0.2 extension "%s" is not available yet.',
                is_string($type) ? $type : get_debug_type($type),
            ));
        }
        unset($config['type']);

        return $name->create($config);
    }
}
