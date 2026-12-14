<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Api;

use Grav\Common\Language\Language;
use Grav\Framework\Flex\FlexDirectoryConfig;
use Grav\Framework\Flex\FlexLabels;
use Grav\Plugin\Api\Controllers\BlueprintController;
use Grav\Plugin\Api\Exceptions\NotFoundException;
use Grav\Plugin\Api\Response\ApiResponse;
use Grav\Plugin\FlexObjects\DirectoryLabels;
use Grav\Plugin\FlexObjects\Flex;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RocketTheme\Toolbox\Event\Event;

class FlexBlueprintController extends BlueprintController
{
    use ResolvesFlexLabels;

    /** @var string[]|null */
    private ?array $flexLanguages = null;

    protected function primeAdminLanguages(ServerRequestInterface $request): array
    {
        return $this->flexLanguages = parent::primeAdminLanguages($request);
    }

    protected function flexLabelLanguages(): ?array
    {
        return $this->flexLanguages;
    }

    /**
     * GET /blueprints/flex-objects/{type} — Serve the flex directory blueprint for form rendering.
     */
    public function flexBlueprint(ServerRequestInterface $request): ResponseInterface
    {
        $this->requirePermission($request, 'api.access');
        $this->primeAdminLanguages($request);

        $type = $this->getRouteParam($request, 'type');

        /** @var Flex $flex */
        $flex = $this->grav['flex_objects'];
        $directory = $flex->getDirectory($type);

        if (!$directory || !$directory->isEnabled()) {
            throw new NotFoundException("Flex directory '{$type}' not found or not enabled.");
        }

        $blueprint = $directory->getBlueprint();
        $data = $this->serializeBlueprint($blueprint, $type);
        if (DirectoryLabels::available()) {
            $data['fields'] = $this->localizeFields($type, $data['fields'], FlexDirectoryConfig::flattenFields($blueprint->fields()));
        }

        // Fire event to allow plugins to modify the serialized blueprint fields
        $event = new Event([
            'fields' => $data['fields'],
            'template' => 'flex-objects/' . $type,
            'user' => $this->getUser($request),
        ]);
        $this->grav->fireEvent('onApiBlueprintResolved', $event);
        $data['fields'] = $event['fields'];

        return ApiResponse::create($data);
    }

    /**
     * Field labels, help, placeholders and option labels under their derived keys (`FLEX_<TYPE>.FIELDS.…`), for the
     * data fields whose blueprint text is plain. The serializer has already translated the ones that are keys.
     *
     * @param list<array<string, mixed>> $fields Serialized fields.
     * @param array<string, array<string, mixed>> $declared Data fields of the blueprint as written, by name.
     * @return list<array<string, mixed>>
     */
    private function localizeFields(string $type, array $fields, array $declared): array
    {
        foreach ($fields as $i => $field) {
            $name = is_string($field['name'] ?? null) ? $field['name'] : '';
            $raw = $declared[$name] ?? null;
            if (is_array($raw)) {
                foreach (DirectoryLabels::FIELD_PARTS as $prop => $part) {
                    $text = $raw[$prop] ?? null;
                    if (is_string($text) && $text !== '') {
                        if (!DirectoryLabels::isKey($text)) {
                            $fields[$i][$prop] = $this->flexFieldLabel($type, $name, $part, $text);
                        }
                    } elseif ($prop === 'label' && !isset($field['label'])) {
                        // No label: Admin2 humanizes the name. A saved translation of that name takes its place.
                        $fallback = DirectoryLabels::humanize($name);
                        $key = DirectoryLabels::fieldKey($type, $name, $part);
                        $language = $this->grav['language'] ?? null;
                        $resolved = $key !== null && $language instanceof Language ? FlexLabels::resolve($key, $fallback, $this->flexLabelLanguages(), $language) : $fallback;
                        if ($resolved !== $fallback) {
                            $fields[$i]['label'] = $resolved;
                        }
                    }
                }

                $options = DirectoryLabels::staticOptions($raw['options'] ?? null);
                if ($options !== null && !isset($raw['data-options@']) && is_array($field['options'] ?? null)) {
                    $labels = $this->flexOptionLabels($type, $name, $options);
                    foreach ($field['options'] as $j => $option) {
                        $value = is_array($option) && is_scalar($option['value'] ?? null) ? (string) $option['value'] : null;
                        if ($value !== null && isset($labels[$value]) && !DirectoryLabels::isKey($options[$value])) {
                            $fields[$i]['options'][$j]['label'] = $labels[$value];
                        }
                    }
                }
            }

            if (is_array($field['fields'] ?? null)) {
                $fields[$i]['fields'] = $this->localizeFields($type, $field['fields'], $declared);
            }
        }

        return $fields;
    }
}
